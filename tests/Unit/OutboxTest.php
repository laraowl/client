<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\Outbox;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function glob;
use function is_file;
use function random_bytes;
use function range;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

final class OutboxTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'laraowl-outbox-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path.DIRECTORY_SEPARATOR.'{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        @rmdir($this->path);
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

    public function test_drain_respects_the_limit(): void
    {
        $outbox = new Outbox($this->path);

        foreach (range(1, 3) as $n) {
            $outbox->store([['n' => $n]]);
        }

        $this->assertSame(2, $outbox->drain(fn () => true, 2));
        $this->assertSame(1, $outbox->count());
    }

    public function test_it_drops_the_oldest_batches_past_the_limit(): void
    {
        $outbox = new Outbox($this->path, maxFiles: 2);

        foreach (range(1, 3) as $n) {
            $outbox->store([['n' => $n]]);
            usleep(2000);
        }

        $seen = [];
        $outbox->drain(function (array $records) use (&$seen) {
            $seen[] = $records[0]['n'];

            return true;
        });

        $this->assertSame([2, 3], $seen);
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
        $outbox->store([]);

        $this->assertTrue($outbox->isEmpty());
    }
}
