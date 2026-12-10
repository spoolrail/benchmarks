<?php

declare(strict_types=1);

namespace App\Benchmarks\Comparison;

use Closure;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;

class SpoolrailSnapshotter
{
    /**
     * @var list<string>
     */
    private const array EXCLUDED_DIRECTORY_NAMES = [
        '.git',
        'vendor',
        'node_modules',
        '.phpunit.cache',
    ];

    /**
     * @var array{
     *     staging_root: string,
     *     base_path: string,
     *     candidate_path: string,
     *     vendor_package_path: string,
     *     original_was_symlink: bool,
     *     original_link_target: string|null,
     *     backup_path: string|null
     * }|null
     */
    private ?array $session = null;

    private bool $shutdownRegistered = false;

    /**
     * @param  Closure(string): void|null  $autoloadRebuilder
     */
    public function __construct(
        private readonly ?string $benchmarksPath = null,
        private readonly ?string $spoolrailRepoPath = null,
        private readonly ?Closure $autoloadRebuilder = null,
    ) {}

    /**
     * Stage isolated base and candidate copies and return their resolved ref labels.
     *
     * @return array{base_ref: string, candidate_ref: string}
     */
    public function prepare(string $baseRefOrPath, string $candidateRefOrPath): array
    {
        if ($this->session !== null) {
            throw new RuntimeException('A snapshot session is already active; restore it before preparing another.');
        }

        $benchmarksDir = rtrim($this->benchmarksPath ?? dirname(__DIR__, 3), '/');
        $vendorPackagePath = $benchmarksDir.'/vendor/spoolrail/spoolrail';

        if (! is_link($vendorPackagePath) && ! is_dir($vendorPackagePath)) {
            throw new RuntimeException("Could not locate Spoolrail package at [{$vendorPackagePath}].");
        }

        $resolvedPackagePath = realpath($vendorPackagePath);
        $defaultRepoPath = $resolvedPackagePath !== false
            ? $resolvedPackagePath
            : dirname($benchmarksDir).'/spoolrail';
        $spoolrailRepo = rtrim($this->spoolrailRepoPath ?? $defaultRepoPath, '/');

        $stagingRoot = rtrim(sys_get_temp_dir(), '/').'/spoolrail-bench-compare-'.bin2hex(random_bytes(6));

        if (! mkdir($stagingRoot, 0755, true) && ! is_dir($stagingRoot)) {
            throw new RuntimeException("Could not create comparison staging directory [{$stagingRoot}].");
        }

        try {
            $baseDir = $stagingRoot.'/base';
            $candidateDir = $stagingRoot.'/candidate';

            $baseResolved = $this->materialize($baseRefOrPath, $baseDir, $spoolrailRepo);
            $candidateResolved = $this->materialize($candidateRefOrPath, $candidateDir, $spoolrailRepo);

            $originalWasSymlink = is_link($vendorPackagePath);
            $originalLinkTarget = null;
            $backupPath = null;

            if ($originalWasSymlink) {
                $target = readlink($vendorPackagePath);
                if (! is_string($target)) {
                    throw new RuntimeException("Could not read existing symlink target at [{$vendorPackagePath}].");
                }
                $originalLinkTarget = $target;
            } else {
                $backupPath = $stagingRoot.'/original-package-backup';
                if (! rename($vendorPackagePath, $backupPath)) {
                    throw new RuntimeException("Could not move original package directory [{$vendorPackagePath}] to backup.");
                }
            }

            $this->session = [
                'staging_root' => $stagingRoot,
                'base_path' => $baseDir,
                'candidate_path' => $candidateDir,
                'vendor_package_path' => $vendorPackagePath,
                'original_was_symlink' => $originalWasSymlink,
                'original_link_target' => $originalLinkTarget,
                'backup_path' => $backupPath,
            ];

            $this->registerSafetyHandlers();

            return [
                'base_ref' => $baseResolved,
                'candidate_ref' => $candidateResolved,
            ];
        } catch (Throwable $e) {
            $this->deleteDirectory($stagingRoot);

            throw $e;
        }
    }

    public function activate(string $side): void
    {
        if ($this->session === null) {
            throw new RuntimeException('No prepared snapshot session is active.');
        }

        $targetPath = match ($side) {
            'base' => $this->session['base_path'],
            'candidate' => $this->session['candidate_path'],
            default => throw new InvalidArgumentException("Invalid comparison side [{$side}]. Expected 'base' or 'candidate'."),
        };

        if (! is_dir($targetPath)) {
            throw new RuntimeException("Snapshot directory [{$targetPath}] for [{$side}] does not exist.");
        }

        $vendorPackagePath = $this->session['vendor_package_path'];
        $this->pointSymlink($vendorPackagePath, $targetPath);

        $resolvedLink = realpath($vendorPackagePath);
        $resolvedTarget = realpath($targetPath);

        if ($resolvedLink === false || $resolvedTarget === false || $resolvedLink !== $resolvedTarget) {
            throw new RuntimeException(sprintf(
                'Symlink canary check failed for [%s]: expected [%s], got [%s].',
                $side,
                (string) $resolvedTarget,
                (string) $resolvedLink,
            ));
        }

        $this->rebuildAutoloader(dirname($vendorPackagePath, 3));
    }

    public function restore(): void
    {
        if ($this->session === null) {
            return;
        }

        $session = $this->session;
        $this->session = null;

        try {
            $vendorPackagePath = $session['vendor_package_path'];

            if ($session['original_was_symlink']) {
                if ($session['original_link_target'] !== null) {
                    $this->pointSymlink($vendorPackagePath, $session['original_link_target']);
                }
            } elseif ($session['backup_path'] !== null && is_dir($session['backup_path'])) {
                if (is_link($vendorPackagePath)) {
                    @unlink($vendorPackagePath);
                } elseif (is_dir($vendorPackagePath)) {
                    $this->deleteDirectory($vendorPackagePath);
                }

                rename($session['backup_path'], $vendorPackagePath);
            }

            $benchmarksDir = dirname($vendorPackagePath, 3);
            if (is_dir($benchmarksDir)) {
                $this->rebuildAutoloader($benchmarksDir);
            }
        } finally {
            $this->deleteDirectory($session['staging_root']);
        }
    }

    public function stagingRoot(): ?string
    {
        return $this->session['staging_root'] ?? null;
    }

    private function materialize(string $refOrPath, string $destination, string $spoolrailRepo): string
    {
        if (! mkdir($destination, 0755, true) && ! is_dir($destination)) {
            throw new RuntimeException("Could not create snapshot directory [{$destination}].");
        }

        if (is_dir($refOrPath)) {
            $realSource = realpath($refOrPath);
            if ($realSource === false) {
                throw new RuntimeException("Could not resolve local path [{$refOrPath}].");
            }

            $this->copyDirectory($realSource, $destination);

            return $realSource;
        }

        if (! is_dir($spoolrailRepo)) {
            throw new RuntimeException(
                "Reference [{$refOrPath}] is not a local directory and Spoolrail repo [{$spoolrailRepo}] does not exist.",
            );
        }

        $revParse = new Process(['git', 'rev-parse', '--verify', "{$refOrPath}^{commit}"], $spoolrailRepo);
        $revParse->setTimeout(15);
        $revParse->run();

        if (! $revParse->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'Could not resolve Spoolrail git ref [%s] in [%s]: %s',
                $refOrPath,
                $spoolrailRepo,
                trim($revParse->getErrorOutput()),
            ));
        }

        $commitSha = trim($revParse->getOutput());
        $archiveFile = $destination.'.tar';

        $archive = new Process(['git', 'archive', '--format=tar', '--output='.$archiveFile, $commitSha], $spoolrailRepo);
        $archive->setTimeout(60);
        $archive->run();

        if (! $archive->isSuccessful()) {
            @unlink($archiveFile);

            throw new RuntimeException(sprintf(
                'Could not archive git ref [%s]: %s',
                $refOrPath,
                trim($archive->getErrorOutput()),
            ));
        }

        try {
            $extract = new Process(['tar', '-xf', $archiveFile, '-C', $destination]);
            $extract->setTimeout(60);
            $extract->run();

            if (! $extract->isSuccessful()) {
                throw new RuntimeException(sprintf(
                    'Could not extract git archive for [%s]: %s',
                    $refOrPath,
                    trim($extract->getErrorOutput()),
                ));
            }
        } finally {
            @unlink($archiveFile);
        }

        return sprintf('%s (%s)', $refOrPath, substr($commitSha, 0, 12));
    }

    private function pointSymlink(string $linkPath, string $target): void
    {
        $parent = dirname($linkPath);
        if (! is_dir($parent) && ! mkdir($parent, 0755, true) && ! is_dir($parent)) {
            throw new RuntimeException("Could not create parent directory [{$parent}].");
        }

        $tempLink = $parent.'/.spoolrail-swap-'.bin2hex(random_bytes(4));

        if (! symlink($target, $tempLink)) {
            throw new RuntimeException("Could not create temporary symlink [{$tempLink}] -> [{$target}].");
        }

        if (is_dir($linkPath) && ! is_link($linkPath)) {
            $this->deleteDirectory($linkPath);
        }

        if (! rename($tempLink, $linkPath)) {
            @unlink($tempLink);

            throw new RuntimeException("Could not replace symlink [{$linkPath}] -> [{$target}].");
        }
    }

    private function rebuildAutoloader(string $benchmarksDir): void
    {
        if ($this->autoloadRebuilder !== null) {
            ($this->autoloadRebuilder)($benchmarksDir);

            return;
        }

        $process = new Process(
            ['composer', 'dump-autoload', '--optimize', '--no-interaction', '--no-scripts'],
            $benchmarksDir,
        );
        $process->setTimeout(60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(
                'Failed to rebuild Composer autoloader after swapping Spoolrail snapshot: '
                .trim($process->getErrorOutput().' '.$process->getOutput()),
            );
        }
    }

    private function registerSafetyHandlers(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;

        register_shutdown_function(function (): void {
            $this->restore();
        });

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = function (int $signal): void {
                $this->restore();

                exit(128 + $signal);
            };

            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }
    }

    private function copyDirectory(string $source, string $destination): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $relative = ltrim(substr($item->getPathname(), strlen($source)), '/');
            $segments = explode('/', $relative);

            foreach ($segments as $segment) {
                if (in_array($segment, self::EXCLUDED_DIRECTORY_NAMES, true)) {
                    continue 2;
                }
            }

            $targetPath = $destination.'/'.$relative;

            if ($item->isDir()) {
                if (! is_dir($targetPath) && ! mkdir($targetPath, 0755, true) && ! is_dir($targetPath)) {
                    throw new RuntimeException("Could not create directory [{$targetPath}].");
                }
            } elseif ($item->isLink()) {
                $linkTarget = readlink($item->getPathname());
                if (is_string($linkTarget)) {
                    symlink($linkTarget, $targetPath);
                }
            } else {
                if (! copy($item->getPathname(), $targetPath)) {
                    throw new RuntimeException("Could not copy [{$item->getPathname()}] to [{$targetPath}].");
                }
            }
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! is_link($directory)) {
            return;
        }

        if (is_link($directory)) {
            @unlink($directory);

            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
