<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Laraowl\Client\AutoDelivery;
use Laraowl\Client\Console\DoctorCommand;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Tester\CommandTester;

use function bin2hex;
use function config;
use function extension_loaded;
use function fclose;
use function fgets;
use function flock;
use function fopen;
use function function_exists;
use function fwrite;
use function glob;
use function hash;
use function hash_file;
use function is_executable;
use function json_decode;
use function microtime;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rmdir;
use function str_repeat;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

final class DeliveryDoctorTest extends TestCase
{
    private const URL = 'http://127.0.0.1:1';

    private const TOKEN = 'synthetic-token';

    private string $base;

    private string $dir;

    protected function setUp(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires SQLite');
        }
        $this->base = sys_get_temp_dir().'/owl-'.bin2hex(random_bytes(12));
        $this->dir = $this->base.'/php-'.hash('sha256', self::URL."\0".self::TOKEN);
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            foreach (glob($this->dir.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->dir);
            rmdir($this->base);
        }
    }

    public function test_sender_pauses_new_batches_and_recovers_without_duplicate_delivery(): void
    {
        if (! extension_loaded('curl') || ! is_executable('/bin/sh') || ! function_exists('proc_open')) {
            self::markTestSkipped('Requires local sender prerequisites.');
        }
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $endpoint = 'http://'.stream_socket_get_name($server, false);
        rmdir($this->dir);
        $this->dir = $this->base.'/php-'.hash('sha256', $endpoint."\0".self::TOKEN);
        $enqueue = fn () => AutoDelivery::enqueue($this->base, $endpoint, self::TOKEN, 4, 1000, false, [['t' => 'log']]);
        $status = fn () => AutoDelivery::status($this->base, $endpoint, self::TOKEN);
        $respond = static function (int $code) use ($server): string {
            $conn = stream_socket_accept($server, 6);
            self::assertIsResource($conn);
            stream_set_timeout($conn, 3);
            $header = '';
            while (($line = fgets($conn)) !== false && $line !== "\r\n") {
                $header .= $line;
            }
            self::assertSame(1, preg_match('/Content-Length: (\d+)/i', $header, $len));
            stream_get_contents($conn, (int) $len[1]);
            self::assertSame(1, preg_match('/X-Laraowl-Batch-Id: ([a-f0-9-]+)/i', $header, $id));
            $retry = $code === 429 ? "Retry-After: 2\r\n" : '';
            fwrite($conn, "HTTP/1.1 {$code} Test\r\n".$retry."Content-Length: 0\r\nConnection: close\r\n\r\n");
            fclose($conn);

            return $id[1];
        };
        try {
            self::assertTrue($enqueue());
            $first = $respond(429);
            $start = microtime(true);
            self::assertTrue($enqueue());
            for ($i = 0; $i < 50 && ! $status()['cooldown_seconds']; $i++) {
                usleep(10000);
            }
            self::assertGreaterThan(0, $status()['cooldown_seconds']);
            self::assertSame(2, $status()['pending']);
            $ids = [$respond(200), $respond(200)];
            self::assertGreaterThanOrEqual(1.8, microtime(true) - $start);
            self::assertContains($first, $ids);
            self::assertNotSame($ids[0], $ids[1]);
            self::assertTrue($enqueue());
            $respond(401);
            for ($i = 0; $i < 100 && $status()['pending']; $i++) {
                usleep(10000);
            }
            $state = $status();
            self::assertSame(0, $state['pending']);
            self::assertSame(2, $state['sent']);
            self::assertSame(1, $state['dropped']);
            self::assertSame(0, $state['cooldown_seconds']);
        } finally {
            fclose($server);
        }
    }

    public function test_exact_byte_limit_overflow_and_oversized_records(): void
    {
        if (! extension_loaded('curl') || ! is_executable('/bin/sh') || ! function_exists('proc_open')) {
            self::markTestSkipped('Requires sender');
        }
        self::assertSame(16777216, AutoDelivery::byteLimit(0));
        $lock = fopen($this->dir.'/sender.lock', 'c');
        try {
            self::assertTrue(flock($lock, LOCK_EX));
            $row = ['t' => 'log'];
            $send = fn (array $rows) => AutoDelivery::enqueue($this->base, self::URL, self::TOKEN, 1, 5, false, $rows, 22);
            self::assertTrue($send([$row]));
            self::assertTrue($send([$row]));
            self::assertTrue($send([$row]));
            self::assertTrue($send([['t' => str_repeat('a', 100)], $row]));
            $report = AutoDelivery::status($this->base, self::URL, self::TOKEN);
            self::assertSame(2, $report['pending']);
            self::assertSame(22, $report['bytes']);
            self::assertSame(3, $report['dropped']);
            self::assertSame(0, AutoDelivery::status($this->base, self::URL, 'another-token')['pending']);
        } finally {
            fclose($lock);
        }
    }

    public function test_shared_backoff_is_bounded_honours_retry_after_and_resets(): void
    {
        $db = (new ReflectionMethod(AutoDelivery::class, 'open'))->invoke(null, $this->dir);
        $backoff = new ReflectionMethod(AutoDelivery::class, 'backoff');
        $now = microtime(true);
        foreach ([1, 2, 4, 8, 16, 32, 60, 60] as $seconds) {
            self::assertEqualsWithDelta($now + $seconds, $backoff->invoke(null, $db, 0, $now), 0.01);
        }
        self::assertSame(0, AutoDelivery::status($this->base, self::URL, self::TOKEN)['pending']);
        self::assertEqualsWithDelta($now + 90, $backoff->invoke(null, $db, 90, $now), 0.01);
        self::assertGreaterThan(80, AutoDelivery::status($this->base, self::URL, self::TOKEN)['cooldown_seconds']);
        self::assertEqualsWithDelta($now + 300, $backoff->invoke(null, $db, 99999, $now), 0.01);
        self::assertSame(0.0, $backoff->invoke(null, $db, null, $now));
        self::assertSame(0, AutoDelivery::status($this->base, self::URL, self::TOKEN)['cooldown_seconds']);
        self::assertSame($now + 1, $backoff->invoke(null, $db, 0, $now));
    }

    public function test_doctor_is_read_only_and_does_not_expose_payloads_or_credentials(): void
    {
        $prior = Container::getInstance();
        try {
            $app = new Application($this->base);
            $app->instance('config', $config = new Repository(['laraowl' => ['server_url' => self::URL, 'token' => self::TOKEN, 'ingest' => ['spool' => $this->base]]]));
            $command = new DoctorCommand;
            $command->setLaravel($app);
            $tester = new CommandTester($command);
            $read = function () use ($tester) {
                self::assertSame(config('laraowl.enabled', true) ? 0 : 1, $tester->execute(['--json' => true]));
                self::assertStringNotContainsString(self::TOKEN, $tester->getDisplay());
                self::assertStringNotContainsString('private-event', $tester->getDisplay());

                return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            };
            self::assertSame(0, $read()['pending']);
            $file = $this->dir.'/outbox.sqlite';
            self::assertFileDoesNotExist($file);
            $db = (new ReflectionMethod(AutoDelivery::class, 'open'))->invoke(null, $this->dir);
            $db->prepare('INSERT INTO events(payload,bytes,created) VALUES(?,?,?)')->execute(['private-event', 13, microtime(true) - 20]);
            $db->exec('UPDATE counters SET sent=4, dropped=2, requests=3, last_status=429');
            $hash = hash_file('sha256', $file);
            $status = $read();
            self::assertSame($hash, hash_file('sha256', $file));
            self::assertSame(1, $status['pending']);
            self::assertSame(13, $status['bytes']);
            self::assertSame(429, $status['last_status']);
            self::assertGreaterThanOrEqual(20, $status['oldest_seconds']);
            self::assertSame(4, $status['sent']);
            self::assertSame(2, $status['dropped']);
            $config->set('laraowl.ingest.async', false);
            self::assertSame('direct', $read()['mode']);
            $config->set('queue.connections.redis', ['driver' => 'redis']);
            $config->set('laraowl.queue.connection', 'redis');
            self::assertSame('queue', $read()['mode']);
            $config->set('laraowl.enabled', false);
            self::assertSame('disabled', $read()['mode']);
        } finally {
            Container::setInstance($prior);
        }
    }
}
