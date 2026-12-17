<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Laraowl\Client\HttpIngest;
use Laraowl\Client\Outbox;
use Laraowl\Client\RecordsBuffer;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function glob;
use function is_file;
use function microtime;
use function random_bytes;
use function rmdir;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

final class HttpIngestOfflineTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        // digest() reads config('laraowl.queue'); an empty config keeps it on the synchronous path.
        $container = new Container;
        $container->instance('config', new Repository);
        Container::setInstance($container);

        $this->path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'laraowl-ingest-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path.DIRECTORY_SEPARATOR.'{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        @rmdir($this->path);

        Container::setInstance(null);

        parent::tearDown();
    }

    public function test_records_are_kept_when_the_server_cannot_be_reached(): void
    {
        $outbox = new Outbox($this->path, retryAfter: 60);
        $ingest = new HttpIngest('http://127.0.0.1:1', 'token', 1.0, new RecordsBuffer(10), outbox: $outbox);

        $ingest->write(['t' => 'request']);
        $ingest->digest();

        $this->assertSame(1, $outbox->count());
        $this->assertTrue($outbox->isOffline());

        // While offline, the next batch is kept without trying the network.
        $started = microtime(true);
        $ingest->write(['t' => 'request']);
        $ingest->digest();

        $this->assertSame(2, $outbox->count());
        $this->assertLessThan(0.5, microtime(true) - $started);
    }

    public function test_sync_keeps_batches_while_still_offline(): void
    {
        $outbox = new Outbox($this->path);
        $outbox->store([['t' => 'request']]);
        $ingest = new HttpIngest('http://127.0.0.1:1', 'token', 1.0, new RecordsBuffer(10), outbox: $outbox);

        $this->assertSame(0, $ingest->sync());
        $this->assertSame(1, $outbox->count());
    }

    public function test_a_batch_over_the_byte_limit_is_not_kept_and_does_not_break_the_app(): void
    {
        $outbox = new Outbox($this->path, maxBytes: 10);
        $ingest = new HttpIngest('http://127.0.0.1:1', 'token', 1.0, new RecordsBuffer(10), outbox: $outbox);

        $ingest->write(['t' => 'request', 'data' => str_repeat('x', 1000)]);
        $ingest->digest();

        $this->assertTrue($outbox->isEmpty());
        $this->assertTrue($outbox->isOffline());
    }
}
