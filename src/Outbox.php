<?php

namespace Laraowl\Client;

use Throwable;

use function array_slice;
use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function gzdecode;
use function gzencode;
use function is_array;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function random_bytes;
use function rename;
use function sort;
use function sprintf;
use function time;
use function unlink;

/**
 * Local store for records that could not be sent (no internet, server down).
 *
 * Each failed batch is kept as one gzipped JSON file. When the server can be
 * reached again, the files are sent oldest first and removed once accepted.
 *
 * @internal
 */
final class Outbox
{
    private const OFFLINE_MARKER = '.offline-until';

    public function __construct(
        private string $path,
        private int $maxFiles = 1000,
        private int $retryAfter = 60,
    ) {
        //
    }

    /**
     * @param  list<array<mixed>>  $records
     */
    public function store(array $records): void
    {
        if ($records === [] || ! $this->ensureDirectory()) {
            return;
        }

        $json = json_encode($records, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if ($json === false) {
            return;
        }

        $name = sprintf('%.6f-%s.json.gz', microtime(true), bin2hex(random_bytes(4)));
        $tmp = $this->path.DIRECTORY_SEPARATOR.$name.'.tmp';

        if (@file_put_contents($tmp, gzencode($json, 6)) === false) {
            return;
        }

        @rename($tmp, $this->path.DIRECTORY_SEPARATOR.$name);

        $this->trim();
    }

    /**
     * Send stored batches, oldest first. Stops at the first batch that fails.
     *
     * @param  callable(list<array<mixed>>): bool  $send
     * @return int the number of batches sent
     */
    public function drain(callable $send, ?int $limit = null): int
    {
        $sent = 0;

        foreach ($this->files() as $file) {
            if ($limit !== null && $sent >= $limit) {
                break;
            }

            $records = $this->read($file);

            if ($records === null) {
                @unlink($file);

                continue;
            }

            if (! $send($records)) {
                break;
            }

            @unlink($file);
            $sent++;
        }

        return $sent;
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function isEmpty(): bool
    {
        return $this->files() === [];
    }

    public function markOffline(): void
    {
        if ($this->ensureDirectory()) {
            @file_put_contents($this->marker(), (string) (time() + $this->retryAfter));
        }
    }

    public function markOnline(): void
    {
        if (is_file($this->marker())) {
            @unlink($this->marker());
        }
    }

    /**
     * True while a recent send failed: records go straight to the outbox
     * without waiting on the network, so an offline app stays fast.
     */
    public function isOffline(): bool
    {
        if (! is_file($this->marker())) {
            return false;
        }

        return time() < (int) @file_get_contents($this->marker());
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        if (! is_dir($this->path)) {
            return [];
        }

        $files = glob($this->path.DIRECTORY_SEPARATOR.'*.json.gz') ?: [];

        sort($files);

        return $files;
    }

    /**
     * @return list<array<mixed>>|null
     */
    private function read(string $file): ?array
    {
        try {
            $raw = @file_get_contents($file);
            $json = $raw === false ? false : @gzdecode($raw);
            $records = $json === false ? null : json_decode($json, true);
        } catch (Throwable) {
            return null;
        }

        return is_array($records) && $records !== [] ? $records : null;
    }

    private function trim(): void
    {
        $files = $this->files();
        $excess = count($files) - $this->maxFiles;

        if ($excess <= 0) {
            return;
        }

        foreach (array_slice($files, 0, $excess) as $file) {
            @unlink($file);
        }
    }

    private function marker(): string
    {
        return $this->path.DIRECTORY_SEPARATOR.self::OFFLINE_MARKER;
    }

    private function ensureDirectory(): bool
    {
        return is_dir($this->path) || @mkdir($this->path, 0755, true) || is_dir($this->path);
    }
}
