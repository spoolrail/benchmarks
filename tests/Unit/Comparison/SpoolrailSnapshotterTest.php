<?php

declare(strict_types=1);

use App\Benchmarks\Comparison\SpoolrailSnapshotter;
use Symfony\Component\Process\Process;

function makeTempDir(string $prefix): string
{
    $dir = rtrim(sys_get_temp_dir(), '/').'/'.$prefix.'-'.bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);

    return $dir;
}

function removeTree(string $path): void
{
    if (! is_dir($path) && ! is_link($path)) {
        return;
    }

    if (is_link($path)) {
        @unlink($path);

        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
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

    @rmdir($path);
}

test('stages local directories excluding .git and vendor, swaps symlinks, rebuilds autoloader, and restores cleanly', function (): void {
    $root = makeTempDir('snapshotter-local');

    try {
        $originalTarget = $root.'/original-spoolrail';
        $baseSource = $root.'/base-src';
        $candidateSource = $root.'/candidate-src';
        $benchmarksDir = $root.'/benchmarks';

        mkdir($originalTarget.'/src', 0755, true);
        mkdir($baseSource.'/src', 0755, true);
        mkdir($baseSource.'/.git', 0755, true);
        mkdir($baseSource.'/vendor', 0755, true);
        mkdir($candidateSource.'/src', 0755, true);
        mkdir($benchmarksDir.'/vendor/spoolrail', 0755, true);

        file_put_contents($originalTarget.'/src/Marker.php', 'original');
        file_put_contents($baseSource.'/src/Marker.php', 'base-version');
        file_put_contents($baseSource.'/.git/HEAD', 'ref: refs/heads/main');
        file_put_contents($baseSource.'/vendor/ignore.txt', 'ignored');
        file_put_contents($candidateSource.'/src/Marker.php', 'candidate-version');

        $vendorLink = $benchmarksDir.'/vendor/spoolrail/spoolrail';
        symlink($originalTarget, $vendorLink);

        $rebuilds = 0;
        $snapshotter = new SpoolrailSnapshotter(
            benchmarksPath: $benchmarksDir,
            autoloadRebuilder: function (string $dir) use (&$rebuilds, $benchmarksDir): void {
                expect($dir)->toBe($benchmarksDir);
                $rebuilds++;
            },
        );

        $snapshotter->prepare($baseSource, $candidateSource);
        $stagingRoot = $snapshotter->stagingRoot();

        expect($stagingRoot)->not->toBeNull();
        expect(is_dir($stagingRoot.'/base/.git'))->toBeFalse();
        expect(is_dir($stagingRoot.'/base/vendor'))->toBeFalse();

        $snapshotter->activate('base');
        expect(file_get_contents($vendorLink.'/src/Marker.php'))->toBe('base-version');

        $snapshotter->activate('candidate');
        expect(file_get_contents($vendorLink.'/src/Marker.php'))->toBe('candidate-version');

        $snapshotter->restore();
        // Second restore call is safely idempotent.
        $snapshotter->restore();

        expect(is_link($vendorLink))->toBeTrue();
        expect(readlink($vendorLink))->toBe($originalTarget);
        expect(file_get_contents($vendorLink.'/src/Marker.php'))->toBe('original');
        expect(is_dir((string) $stagingRoot))->toBeFalse();
        expect($rebuilds)->toBe(3);
    } finally {
        removeTree($root);
    }
});

test('stages git refs via git archive from the sibling spoolrail repo and restores original symlink', function (): void {
    $root = makeTempDir('snapshotter-git');

    try {
        $repoDir = $root.'/spoolrail';
        $benchmarksDir = $root.'/benchmarks';
        mkdir($repoDir.'/src', 0755, true);
        mkdir($benchmarksDir.'/vendor/spoolrail', 0755, true);

        $runGit = static function (array $args) use ($repoDir): string {
            $process = new Process(['git', ...$args], $repoDir);
            $process->mustRun();

            return trim($process->getOutput());
        };

        $runGit(['init', '-b', 'main']);
        $runGit(['config', 'user.email', 'bench@example.com']);
        $runGit(['config', 'user.name', 'Benchmark Test']);

        file_put_contents($repoDir.'/src/Version.php', 'v1');
        $runGit(['add', '.']);
        $runGit(['commit', '-m', 'base']);
        $baseSha = $runGit(['rev-parse', 'HEAD']);

        file_put_contents($repoDir.'/src/Version.php', 'v2');
        $runGit(['add', '.']);
        $runGit(['commit', '-m', 'candidate']);
        $candidateSha = $runGit(['rev-parse', 'HEAD']);

        $vendorLink = $benchmarksDir.'/vendor/spoolrail/spoolrail';
        symlink($repoDir, $vendorLink);

        $snapshotter = new SpoolrailSnapshotter(
            benchmarksPath: $benchmarksDir,
            spoolrailRepoPath: $repoDir,
            autoloadRebuilder: static function (string $_dir): void {},
        );

        $snapshotter->prepare($baseSha, $candidateSha);
        $stagingRoot = $snapshotter->stagingRoot();

        try {
            $snapshotter->activate('base');
            expect(file_get_contents($vendorLink.'/src/Version.php'))->toBe('v1');

            $snapshotter->activate('candidate');
            expect(file_get_contents($vendorLink.'/src/Version.php'))->toBe('v2');
        } finally {
            $snapshotter->restore();
        }

        expect(readlink($vendorLink))->toBe($repoDir);
        expect(is_dir((string) $stagingRoot))->toBeFalse();
    } finally {
        removeTree($root);
    }
});
