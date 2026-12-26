<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\AutoDelivery;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function bin2hex;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function flock;
use function fopen;
use function function_exists;
use function glob;
use function hash;
use function is_executable;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

final class AutoDeliveryTest extends TestCase
{
    public function test_delayed_partial_batch_full_batch_and_crash_recovery(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Automatic delivery needs PDO SQLite.');
        }
        $dir = sys_get_temp_dir().'/owl-'.bin2hex(random_bytes(10));
        mkdir($dir, 0700);
        try {
            $db = (new ReflectionMethod(AutoDelivery::class, 'open'))->invoke(null, $dir);
            $claim = new ReflectionMethod(AutoDelivery::class, 'claim');
            $insert = $db->prepare('INSERT INTO events(payload,bytes,created) VALUES(?,11,100)');
            $insert->execute(['{"t":"log"}']);
            self::assertNull($claim->invoke(null, $db, 100.9));
            $small = $claim->invoke(null, $db, 101.0);
            self::assertCount(1, json_decode($small[1], true)['records']);
            self::assertNull($claim->invoke(null, $db, 102.0));
            self::assertSame($small, $claim->invoke(null, $db, 167.0));
            $db->beginTransaction();
            for ($i = 0; $i < 1001; $i++) {
                $insert->execute(['{"t":"log"}']);
            }
            $one = $claim->invoke(null, $db, 100.0);
            $two = $claim->invoke(null, $db, 100.0);
            self::assertCount(500, json_decode($one[1], true)['records']);
            self::assertCount(500, json_decode($two[1], true)['records']);
            self::assertNotSame($one[0], $two[0]);
            self::assertNull($claim->invoke(null, $db, 100.0));
            $db->commit();
        } finally {
            unset($db,$insert);
            foreach (glob($dir.'/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function test_request_handoff_is_bounded_and_never_stores_the_token(): void
    {
        if (! extension_loaded('pdo_sqlite') || ! extension_loaded('curl') || ! is_executable('/bin/sh') || ! function_exists('proc_open')) {
            self::markTestSkipped('Requires local sender prerequisites.');
        }
        $base = sys_get_temp_dir().'/owl-'.bin2hex(random_bytes(10));
        $endpoint = 'https://example.invalid';
        $token = 'synthetic-secret';
        $dir = $base.'/php-'.hash('sha256', $endpoint."\0".$token);
        mkdir($dir, 0700, true);
        $lock = fopen($dir.'/sender.lock', 'c');
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            for ($i = 0; $i < 3; $i++) {
                self::assertTrue(AutoDelivery::enqueue($base, $endpoint, $token, 5, 2, false, [['t' => 'log']]));
            }
            $db = new PDO('sqlite:'.$dir.'/outbox.sqlite');
            self::assertSame(2, $db->query('SELECT COUNT(*) FROM events')->fetchColumn());
            self::assertSame(1, $db->query('SELECT dropped FROM counters')->fetchColumn());
            self::assertStringNotContainsString($token, file_get_contents($dir.'/outbox.sqlite'));
        } finally {
            fclose($lock);
            unset($db);
            foreach (glob($dir.'/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
            rmdir($base);
        }
    }
}
