<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

class HttpRequestCounter
{
    private const int STATE_HEADERS = 0;

    private const int STATE_BODY_LENGTH = 1;

    private const int STATE_CHUNKED_SIZE = 2;

    private const int STATE_CHUNKED_DATA = 3;

    private const int STATE_CHUNKED_TRAILERS = 4;

    /** @var self::STATE_* */
    private int $state = self::STATE_HEADERS;

    private string $buffer = '';

    private int $remainingBodyBytes = 0;

    private int $requests = 0;

    public function feed(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        $this->buffer .= $bytes;

        while ($this->buffer !== '') {
            $progressed = match ($this->state) {
                self::STATE_HEADERS => $this->consumeHeaders(),
                self::STATE_BODY_LENGTH => $this->consumeFixedBody(),
                self::STATE_CHUNKED_SIZE => $this->consumeChunkSize(),
                self::STATE_CHUNKED_DATA => $this->consumeChunkData(),
                self::STATE_CHUNKED_TRAILERS => $this->consumeChunkTrailers(),
            };

            if (! $progressed) {
                break;
            }
        }
    }

    public function count(): int
    {
        return $this->requests;
    }

    private function consumeHeaders(): bool
    {
        while (str_starts_with($this->buffer, "\r\n")) {
            $this->buffer = substr($this->buffer, 2);
        }

        $headerEnd = strpos($this->buffer, "\r\n\r\n");

        if ($headerEnd === false) {
            return false;
        }

        $headerBlock = substr($this->buffer, 0, $headerEnd);
        $this->buffer = substr($this->buffer, $headerEnd + 4);
        $this->requests++;

        [$chunked, $contentLength] = $this->parseFramingHeaders($headerBlock);

        if ($chunked) {
            $this->state = self::STATE_CHUNKED_SIZE;
        } elseif ($contentLength > 0) {
            $this->remainingBodyBytes = $contentLength;
            $this->state = self::STATE_BODY_LENGTH;
        }

        return true;
    }

    private function consumeFixedBody(): bool
    {
        $available = strlen($this->buffer);
        $consume = min($this->remainingBodyBytes, $available);
        $this->remainingBodyBytes -= $consume;
        $this->buffer = $consume === $available ? '' : substr($this->buffer, $consume);

        if ($this->remainingBodyBytes === 0) {
            $this->state = self::STATE_HEADERS;
        }

        return true;
    }

    private function consumeChunkSize(): bool
    {
        $lineEnd = strpos($this->buffer, "\r\n");

        if ($lineEnd === false) {
            return false;
        }

        $sizeLine = substr($this->buffer, 0, $lineEnd);
        $this->buffer = substr($this->buffer, $lineEnd + 2);

        $hex = trim(explode(';', $sizeLine, 2)[0]);
        $chunkSize = (int) hexdec($hex);

        if ($chunkSize > 0) {
            $this->remainingBodyBytes = $chunkSize + 2;
            $this->state = self::STATE_CHUNKED_DATA;
        } else {
            $this->state = self::STATE_CHUNKED_TRAILERS;
        }

        return true;
    }

    private function consumeChunkData(): bool
    {
        $available = strlen($this->buffer);
        $consume = min($this->remainingBodyBytes, $available);
        $this->remainingBodyBytes -= $consume;
        $this->buffer = $consume === $available ? '' : substr($this->buffer, $consume);

        if ($this->remainingBodyBytes === 0) {
            $this->state = self::STATE_CHUNKED_SIZE;
        }

        return true;
    }

    private function consumeChunkTrailers(): bool
    {
        if (str_starts_with($this->buffer, "\r\n")) {
            $this->buffer = substr($this->buffer, 2);
            $this->state = self::STATE_HEADERS;

            return true;
        }

        $trailerEnd = strpos($this->buffer, "\r\n\r\n");

        if ($trailerEnd === false) {
            return false;
        }

        $this->buffer = substr($this->buffer, $trailerEnd + 4);
        $this->state = self::STATE_HEADERS;

        return true;
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function parseFramingHeaders(string $headerBlock): array
    {
        $lines = explode("\r\n", $headerBlock);
        array_shift($lines);

        $chunked = false;
        $contentLength = 0;

        foreach ($lines as $line) {
            $separator = strpos($line, ':');

            if ($separator === false) {
                continue;
            }

            $name = strtolower(trim(substr($line, 0, $separator)));
            $value = trim(substr($line, $separator + 1));

            if ($name === 'transfer-encoding' && stripos($value, 'chunked') !== false) {
                $chunked = true;
            } elseif ($name === 'content-length' && ctype_digit($value)) {
                $contentLength = (int) $value;
            }
        }

        return [$chunked, $contentLength];
    }
}
