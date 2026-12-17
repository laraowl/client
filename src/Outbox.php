<?php

namespace Laraowl\Client;

use Throwable;

use function array_merge;
use function bin2hex;
use function chmod;
use function count;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function filesize;
use function flock;
use function fopen;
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
use function strlen;
use function substr;
use function time;
use function touch;
use function unlink;

/**
 * Local store for records that could not be sent (no internet, server down).
 *
 * Each failed batch is kept as one gzipped JSON file. When the server can be
 * reached again, the files are sent oldest first and removed once accepted.
 *
 * Several processes may drain at once (the scheduled laraowl:sync and any
 * request that finds the server back online). A batch is claimed by renaming
 * it to a ".claimed" name before it is read, while holding an exclusive lock
 * (flock) on a ".lock" file shared by every process using the outbox, so only
 * one process can claim a given batch. The lock is held only to claim or
 * release, never while sending. A rename alone is not enough: on Windows,
 * PHP's rename() is not exclusive between processes. A failed send renames
 * the batch back so it is sent later. A claim left behind by a process that
 * died mid-send is released once it is older than $claimTimeout seconds.
 *
 * The outbox holds at most $maxFiles batches and $maxBytes bytes (compressed
 * size on disk). Past either limit the oldest waiting batches are dropped
 * first. A single batch larger than $maxBytes on its own is not stored at all:
 * keeping it would push every other batch out and still break the limit.
 *
 * Files are created with owner-only permissions (0700 for the directory,
 * 0600 for batches, temporary files and the offline marker) because
 * telemetry can hold sensitive data.
 *
 * @internal
 */
final class Outbox
{
    private const OFFLINE_MARKER = '.offline-until';

    private const BATCH_SUFFIX = '.json.gz';

    private const CLAIM_SUFFIX = '.claimed';

    private const LOCK_FILE = '.lock';

    public function __construct(
        private string $path,
        private int $maxFiles = 1000,
        private int $retryAfter = 60,
        private int $maxBytes = 50 * 1024 * 1024,
        private int $directoryPermissions = 0700,
        private int $filePermissions = 0600,
        private int $claimTimeout = 300,
    ) {
        //
    }

    /**
     * @param  list<array<mixed>>  $records
     * @return bool false when the batch was not kept (empty, too large or not writable)
     */
    public function store(array $records): bool
    {
        if ($records === [] || ! $this->ensureDirectory()) {
            return false;
        }

        $json = json_encode($records, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $compressed = $json === false ? false : gzencode($json, 6);

        if ($compressed === false || strlen($compressed) > $this->maxBytes) {
            return false;
        }

        $name = sprintf('%.6f-%s%s', microtime(true), bin2hex(random_bytes(4)), self::BATCH_SUFFIX);
        $file = $this->path.DIRECTORY_SEPARATOR.$name;
        $tmp = $file.'.tmp';

        if (! $this->writePrivateFile($tmp, $compressed) || ! @rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        $this->trim();

        return true;
    }

    /**
     * Send stored batches, oldest first. Stops at the first batch that fails.
     *
     * @param  callable(list<array<mixed>>): bool  $send
     * @return int the number of batches sent
     */
    public function drain(callable $send, ?int $limit = null): int
    {
        $this->releaseStaleClaims();

        $sent = 0;

        foreach ($this->files() as $file) {
            if ($limit !== null && $sent >= $limit) {
                break;
            }

            $claimed = $this->claim($file);

            // Another process claimed it first, or it was evicted.
            if ($claimed === null) {
                continue;
            }

            $records = $this->read($claimed);

            if ($records === null) {
                @unlink($claimed);

                continue;
            }

            try {
                $accepted = $send($records);
            } catch (Throwable $e) {
                $this->release($claimed);

                throw $e;
            }

            if (! $accepted) {
                $this->release($claimed);

                break;
            }

            @unlink($claimed);
            $sent++;
        }

        return $sent;
    }

    /**
     * Batches waiting to be sent, including those being sent right now.
     */
    public function count(): int
    {
        return count($this->files()) + count($this->claimedFiles());
    }

    public function isEmpty(): bool
    {
        return $this->files() === [] && $this->claimedFiles() === [];
    }

    /**
     * Compressed size on disk of every batch kept, in bytes.
     */
    public function size(): int
    {
        $bytes = 0;

        foreach (array_merge($this->files(), $this->claimedFiles()) as $file) {
            $bytes += (int) @filesize($file);
        }

        return $bytes;
    }

    public function markOffline(): void
    {
        if ($this->ensureDirectory()) {
            $this->writePrivateFile($this->marker(), (string) (time() + $this->retryAfter));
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
     * Batches waiting to be sent, oldest first.
     *
     * @return list<string>
     */
    private function files(): array
    {
        return $this->glob('*'.self::BATCH_SUFFIX);
    }

    /**
     * Batches a process is sending right now.
     *
     * @return list<string>
     */
    private function claimedFiles(): array
    {
        return $this->glob('*'.self::BATCH_SUFFIX.self::CLAIM_SUFFIX);
    }

    /**
     * @return list<string>
     */
    private function glob(string $pattern): array
    {
        if (! is_dir($this->path)) {
            return [];
        }

        $files = glob($this->path.DIRECTORY_SEPARATOR.$pattern) ?: [];

        sort($files);

        return $files;
    }

    /**
     * Take a batch for this process. The rename happens under the shared
     * lock, so two processes never claim the same batch.
     */
    private function claim(string $file): ?string
    {
        $claimed = $file.self::CLAIM_SUFFIX;

        $won = $this->locked(static fn (): bool => is_file($file) && @rename($file, $claimed));

        if ($won !== true) {
            return null;
        }

        // Start the claim timeout now: rename keeps the old modification time.
        @touch($claimed);

        return $claimed;
    }

    /**
     * Put a claimed batch back so it is sent again later.
     */
    private function release(string $claimed): void
    {
        $this->locked(fn (): bool => $this->releaseUnlocked($claimed));
    }

    private function releaseUnlocked(string $claimed): bool
    {
        return is_file($claimed) && @rename($claimed, substr($claimed, 0, -strlen(self::CLAIM_SUFFIX)));
    }

    /**
     * Give back batches claimed by a process that stopped before it could
     * finish or release them (killed, crashed, timed out).
     */
    private function releaseStaleClaims(): void
    {
        $claimedFiles = $this->claimedFiles();

        if ($claimedFiles === []) {
            return;
        }

        $staleBefore = time() - $this->claimTimeout;

        $this->locked(function () use ($claimedFiles, $staleBefore): bool {
            foreach ($claimedFiles as $claimed) {
                $modified = @filemtime($claimed);

                if ($modified !== false && $modified < $staleBefore) {
                    $this->releaseUnlocked($claimed);
                }
            }

            return true;
        });
    }

    /**
     * Run the callback while holding the outbox-wide exclusive lock.
     *
     * @param  callable(): bool  $callback
     * @return bool|null null when the lock could not be taken
     */
    private function locked(callable $callback): ?bool
    {
        if (! $this->ensureDirectory()) {
            return null;
        }

        $lock = $this->path.DIRECTORY_SEPARATOR.self::LOCK_FILE;

        if (! is_file($lock) && ! $this->writePrivateFile($lock, '')) {
            // Another process may have created it in the meantime.
            if (! is_file($lock)) {
                return null;
            }
        }

        $handle = @fopen($lock, 'c');

        if ($handle === false) {
            return null;
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                return null;
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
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

    /**
     * Drop the oldest waiting batches until both limits are met. Batches being
     * sent right now count towards the limits but are left alone.
     */
    private function trim(): void
    {
        $files = $this->files();
        $claimed = $this->claimedFiles();

        $sizes = [];
        $bytes = 0;

        foreach (array_merge($files, $claimed) as $file) {
            $sizes[$file] = (int) @filesize($file);
            $bytes += $sizes[$file];
        }

        $remaining = count($files) + count($claimed);

        foreach ($files as $file) {
            if ($remaining <= $this->maxFiles && $bytes <= $this->maxBytes) {
                break;
            }

            if (@unlink($file)) {
                $remaining--;
                $bytes -= $sizes[$file];
            }
        }
    }

    /**
     * Create a file readable and writable by the owner only, then write it.
     * The permissions are set before any data is written, so the content is
     * never readable by others, not even for a moment.
     */
    private function writePrivateFile(string $file, string $contents): bool
    {
        if (! is_file($file)) {
            $handle = @fopen($file, 'x');

            if ($handle === false) {
                return false;
            }

            fclose($handle);
        }

        @chmod($file, $this->filePermissions);

        return @file_put_contents($file, $contents) !== false;
    }

    private function marker(): string
    {
        return $this->path.DIRECTORY_SEPARATOR.self::OFFLINE_MARKER;
    }

    private function ensureDirectory(): bool
    {
        if (is_dir($this->path)) {
            return true;
        }

        if (! @mkdir($this->path, $this->directoryPermissions, true) && ! is_dir($this->path)) {
            return false;
        }

        // mkdir() applies the process umask; set the permissions exactly.
        @chmod($this->path, $this->directoryPermissions);

        return true;
    }
}
