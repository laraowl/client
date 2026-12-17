<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\Outbox;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

use function array_count_values;
use function array_filter;
use function array_map;
use function array_sum;
use function array_values;
use function base64_encode;
use function basename;
use function bin2hex;
use function chmod;
use function file;
use function file_put_contents;
use function fileperms;
use function filter_var;
use function glob;
use function gzencode;
use function is_dir;
use function is_file;
use function json_encode;
use function proc_close;
use function proc_open;
use function random_bytes;
use function range;
use function rename;
use function rmdir;
use function sort;
use function sprintf;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function time;
use function touch;
use function umask;
use function unlink;
use function usleep;
use function var_export;

final class OutboxTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'laraowl-outbox-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->path);
    }

    public function test_it_keeps_batches_and_sends_them_oldest_first(): void
    {
        $outbox = new Outbox($this->path);
        $outbox->store([['t' => 'request', 'n' => 1]]);
        usleep(2000);
        $outbox->store([['t' => 'request', 'n' => 2]]);

        $this->assertSame(2, $outbox->count());

        $seen = [];
        $sent = $outbox->drain(function (array $records) use (&$seen) {
            $seen[] = $records[0]['n'];

            return true;
        });

        $this->assertSame(2, $sent);
        $this->assertSame([1, 2], $seen);
        $this->assertTrue($outbox->isEmpty());
    }

    public function test_a_failed_send_keeps_the_batch(): void
    {
        $outbox = new Outbox($this->path);
        $outbox->store([['n' => 1]]);
        $outbox->store([['n' => 2]]);

        $this->assertSame(0, $outbox->drain(fn () => false));
        $this->assertSame(2, $outbox->count());
    }

    public function test_a_failed_send_puts_the_batch_back_and_the_next_drain_sends_it(): void
    {
        $outbox = new Outbox($this->path);
        $outbox->store([['n' => 1]]);

        $this->assertSame(0, $outbox->drain(fn () => false));
        $this->assertSame([], $this->claimedFiles(), 'a failed batch must not stay claimed');

        $this->assertSame([1], $this->drainAll($outbox));
        $this->assertTrue($outbox->isEmpty());
    }

    public function test_a_send_that_throws_puts_the_batch_back(): void
    {
        $outbox = new Outbox($this->path);
        $outbox->store([['n' => 1]]);

        try {
            $outbox->drain(fn () => throw new RuntimeException('connection reset'));
            $this->fail('The exception should reach the caller.');
        } catch (RuntimeException) {
            //
        }

        $this->assertSame([], $this->claimedFiles());
        $this->assertSame(1, $outbox->drain(fn () => true));
    }

    public function test_a_batch_claimed_by_a_crashed_process_is_sent_after_the_claim_timeout(): void
    {
        $outbox = new Outbox($this->path, claimTimeout: 60);
        $outbox->store([['n' => 1]]);

        // A process claimed the batch and died before sending or releasing it.
        [$file] = $this->batchFiles();
        rename($file, $file.'.claimed');
        touch($file.'.claimed', time() - 61);

        $this->assertSame(1, $outbox->count());
        $this->assertSame(1, $outbox->drain(fn () => true));
        $this->assertTrue($outbox->isEmpty());
    }

    public function test_a_batch_claimed_by_a_live_process_is_left_alone(): void
    {
        $outbox = new Outbox($this->path, claimTimeout: 60);
        $outbox->store([['n' => 1]]);

        [$file] = $this->batchFiles();
        rename($file, $file.'.claimed');

        $this->assertSame(0, $outbox->drain(fn () => true));
        $this->assertSame(1, $outbox->count());
    }

    public function test_concurrent_drains_never_send_the_same_batch_twice(): void
    {
        $first = new Outbox($this->path);
        $second = new Outbox($this->path);

        foreach (range(1, 6) as $n) {
            $first->store([['n' => $n]]);
            usleep(1000);
        }

        $sent = [];

        // The first worker has listed and claimed a batch; while it is on the
        // wire, a request-triggered drain runs against the same directory.
        $first->drain(function (array $records) use (&$sent, $second) {
            $sent[] = $records[0]['n'];

            $second->drain(function (array $records) use (&$sent) {
                $sent[] = $records[0]['n'];

                return true;
            }, 1);

            return true;
        });

        sort($sent);

        $this->assertSame([1, 2, 3, 4, 5, 6], $sent);
        $this->assertTrue($first->isEmpty());
    }

    public function test_concurrent_drains_from_separate_processes_send_each_batch_once(): void
    {
        $outbox = new Outbox($this->path);

        foreach (range(1, 40) as $n) {
            $outbox->store([['n' => $n]]);
        }

        $log = $this->path.DIRECTORY_SEPARATOR.'sent.log';
        $worker = sprintf(
            'require %s; '.
            '(new Laraowl\Client\Outbox($argv[1]))->drain(function (array $records) use ($argv) { '.
            'usleep(random_int(0, 2000)); '.
            'file_put_contents($argv[2], $records[0]["n"].PHP_EOL, FILE_APPEND | LOCK_EX); '.
            'return true; });',
            var_export(__DIR__.'/../../vendor/autoload.php', true),
        );

        $processes = [];

        foreach (range(1, 4) as $_) {
            // An argument list runs PHP directly, with no shell quoting involved.
            $process = proc_open([PHP_BINARY, '-r', $worker, $this->path, $log], [], $pipes);
            $this->assertNotFalse($process);
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $this->assertSame(0, proc_close($process));
        }

        $sent = array_map('intval', file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);

        $this->assertCount(40, $sent);
        $this->assertSame([], array_filter(array_count_values($sent), fn (int $times) => $times > 1), 'a batch was sent more than once');
        $this->assertTrue($outbox->isEmpty());
    }

    public function test_drain_respects_the_limit(): void
    {
        $outbox = new Outbox($this->path);

        foreach (range(1, 3) as $n) {
            $outbox->store([['n' => $n]]);
        }

        $this->assertSame(2, $outbox->drain(fn () => true, 2));
        $this->assertSame(1, $outbox->count());
    }

    public function test_it_drops_the_oldest_batches_past_the_file_limit(): void
    {
        $outbox = new Outbox($this->path, maxFiles: 2);

        foreach (range(1, 3) as $n) {
            $outbox->store([['n' => $n]]);
            usleep(2000);
        }

        $this->assertSame([2, 3], $this->drainAll($outbox));
    }

    public function test_it_drops_the_oldest_batches_past_the_byte_limit(): void
    {
        $batches = [
            1 => [['n' => 1, 'data' => $this->noise(1500)]],
            2 => [['n' => 2, 'data' => $this->noise(200)]],
            3 => [['n' => 3, 'data' => $this->noise(1500)]],
            4 => [['n' => 4, 'data' => $this->noise(1800)]],
        ];
        $size = array_map($this->compressedSize(...), $batches);

        // Batches 2, 3 and 4 together are one byte too many.
        $limit = $size[2] + $size[3] + $size[4] - 1;
        $this->assertLessThanOrEqual($limit, $size[1] + $size[2] + $size[3]);

        $outbox = new Outbox($this->path, maxBytes: $limit);

        foreach ([1, 2, 3] as $n) {
            $this->assertTrue($outbox->store($batches[$n]));
            usleep(2000);
        }

        $this->assertSame(3, $outbox->count());

        // The large new batch pushes out the oldest batches, large and small
        // alike, until the rest fits.
        $this->assertTrue($outbox->store($batches[4]));

        $this->assertLessThanOrEqual($limit, $outbox->size());
        $this->assertSame([3, 4], $this->drainAll($outbox));
    }

    public function test_only_as_many_batches_as_needed_are_evicted(): void
    {
        $batches = [1 => [['n' => 1, 'data' => $this->noise(2500)]]];

        foreach (range(2, 6) as $n) {
            $batches[$n] = [['n' => $n, 'data' => $this->noise(150)]];
        }

        $batches[7] = [['n' => 7, 'data' => $this->noise(1500)]];
        $size = array_map($this->compressedSize(...), $batches);

        // Everything together is one byte too many.
        $limit = array_sum($size) - 1;
        $outbox = new Outbox($this->path, maxBytes: $limit);

        foreach (range(1, 6) as $n) {
            $outbox->store($batches[$n]);
            usleep(2000);
        }

        $this->assertSame(6, $outbox->count());

        $outbox->store($batches[7]);

        // Evicting the large oldest batch alone frees enough room; the small
        // batches after it all stay.
        $this->assertSame([2, 3, 4, 5, 6, 7], $this->drainAll($outbox));
    }

    public function test_a_batch_larger_than_the_byte_limit_is_not_kept(): void
    {
        $outbox = new Outbox($this->path, maxBytes: 2000);
        $outbox->store([['n' => 1, 'data' => $this->noise(100)]]);

        $this->assertFalse($outbox->store([['n' => 2, 'data' => $this->noise(5000)]]));

        // The batches already waiting are not evicted for it.
        $this->assertSame([1], $this->drainAll($outbox));
        $this->assertSame([], glob($this->path.DIRECTORY_SEPARATOR.'*.tmp') ?: []);
    }

    public function test_files_are_private_to_the_owner(): void
    {
        $this->skipOnWindows();

        // Even a permissive umask must not widen the permissions.
        $umask = umask(0);

        try {
            $outbox = new Outbox($this->path.DIRECTORY_SEPARATOR.'nested');
            $outbox->store([['n' => 1]]);
            $outbox->markOffline();
        } finally {
            umask($umask);
        }

        $this->assertSame(0700, fileperms($this->path) & 0777);
        $this->assertSame(0700, fileperms($this->path.DIRECTORY_SEPARATOR.'nested') & 0777);

        [$batch] = $this->batchFiles('nested');
        $this->assertSame(0600, fileperms($batch) & 0777);
        $this->assertSame(0600, fileperms($this->path.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'.offline-until') & 0777);
    }

    public function test_temporary_files_are_private_before_data_is_written(): void
    {
        $this->skipOnWindows();

        $umask = umask(0);

        try {
            $outbox = new Outbox($this->path);
            $outbox->store([['n' => 1]]);

            // A leftover temporary file with open permissions must be
            // tightened before anything is written to it.
            [$batch] = $this->batchFiles();
            $tmp = $batch.'.tmp';
            file_put_contents($tmp, '');
            chmod($tmp, 0666);

            $method = new ReflectionMethod(Outbox::class, 'writePrivateFile');
            $this->assertTrue($method->invoke($outbox, $tmp, 'secret'));
        } finally {
            umask($umask);
        }

        $this->assertSame(0600, fileperms($tmp) & 0777);
    }

    public function test_permissions_can_be_configured(): void
    {
        $this->skipOnWindows();

        $umask = umask(0);

        try {
            $outbox = new Outbox($this->path, directoryPermissions: 0750, filePermissions: 0640);
            $outbox->store([['n' => 1]]);
        } finally {
            umask($umask);
        }

        $this->assertSame(0750, fileperms($this->path) & 0777);
        [$batch] = $this->batchFiles();
        $this->assertSame(0640, fileperms($batch) & 0777);
    }

    public function test_local_persistence_is_off_by_default(): void
    {
        $config = require __DIR__.'/../../config/laraowl.php';

        $this->assertFalse(filter_var($config['offline']['enabled'], FILTER_VALIDATE_BOOL));
        $this->assertSame('0700', $config['offline']['directory_permissions']);
        $this->assertSame('0600', $config['offline']['file_permissions']);
        $this->assertSame(50 * 1024 * 1024, $config['offline']['max_bytes']);
    }

    public function test_offline_pause(): void
    {
        $outbox = new Outbox($this->path, retryAfter: 60);
        $this->assertFalse($outbox->isOffline());

        $outbox->markOffline();
        $this->assertTrue($outbox->isOffline());

        $outbox->markOnline();
        $this->assertFalse($outbox->isOffline());
    }

    public function test_empty_batches_are_not_kept(): void
    {
        $outbox = new Outbox($this->path);

        $this->assertFalse($outbox->store([]));
        $this->assertTrue($outbox->isEmpty());
    }

    /**
     * @return list<int>
     */
    private function drainAll(Outbox $outbox): array
    {
        $seen = [];

        $outbox->drain(function (array $records) use (&$seen) {
            $seen[] = $records[0]['n'];

            return true;
        });

        return $seen;
    }

    /**
     * Size of a batch as the outbox writes it to disk.
     *
     * @param  list<array<mixed>>  $records
     */
    private function compressedSize(array $records): int
    {
        return strlen((string) gzencode((string) json_encode($records, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), 6));
    }

    /**
     * Text of the given length that barely compresses.
     */
    private function noise(int $length): string
    {
        return substr(base64_encode(random_bytes($length)), 0, $length);
    }

    /**
     * @return list<string>
     */
    private function batchFiles(string $subdirectory = ''): array
    {
        $directory = $subdirectory === '' ? $this->path : $this->path.DIRECTORY_SEPARATOR.$subdirectory;
        $files = glob($directory.DIRECTORY_SEPARATOR.'*.json.gz') ?: [];
        sort($files);

        return array_values($files);
    }

    /**
     * @return list<string>
     */
    private function claimedFiles(): array
    {
        return glob($this->path.DIRECTORY_SEPARATOR.'*.claimed') ?: [];
    }

    private function skipOnWindows(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Unix permissions do not apply on Windows.');
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (glob($directory.DIRECTORY_SEPARATOR.'{,.}*', GLOB_BRACE) ?: [] as $entry) {
            $name = basename($entry);

            if ($name === '.' || $name === '..') {
                continue;
            }

            if (is_dir($entry)) {
                $this->removeDirectory($entry);
            } elseif (is_file($entry)) {
                unlink($entry);
            }
        }

        @rmdir($directory);
    }
}
