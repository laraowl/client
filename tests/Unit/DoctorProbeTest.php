<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\Console\DoctorProbe;
use PHPUnit\Framework\TestCase;

use function dirname;
use function extension_loaded;
use function fclose;
use function fgets;
use function function_exists;
use function fwrite;
use function json_decode;
use function proc_close;
use function proc_open;
use function str_repeat;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;

final class DoctorProbeTest extends TestCase
{
    public function test_rejects_unsafe_destinations_before_contact(): void
    {
        foreach (['http://example.org', 'https://me@example.org', 'https://example.org?token=x', 'http://localhost.evil', 'https://example.org/#test'] as $url) {
            self::assertFalse(DoctorProbe::validOrigin($url));
        }
        self::assertSame('unverified', DoctorProbe::check('https://example.org', "bad\nkey")['credentials']);
    }

    public function test_probe_requires_the_authenticated_response_and_never_echoes_private_data(): void
    {
        if (! extension_loaded('curl') || ! function_exists('proc_open')) {
            self::markTestSkipped('Requires cURL and proc_open');
        }
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $url = 'http://'.stream_socket_get_name($server, false);
        $accepted = '{"message":"Invalid batch ID."}';
        foreach ([[422, $accepted, 'verified'], [422, $accepted.str_repeat(' ', 4096), 'unverified'], [422, '{"message":"private-test-key"}', 'unverified'], [401, '', 'rejected'], [200, '', 'unverified'], [307, '', 'unverified'], [503, '', 'unverified']] as [$code,$body,$expected]) {
            $proc = proc_open([PHP_BINARY, '-r', 'require "vendor/autoload.php"; echo json_encode(Laraowl\Client\Console\DoctorProbe::check($argv[1],"private-test-key"));', $url], [1 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
            self::assertIsResource($proc);
            $conn = stream_socket_accept($server, 6);
            self::assertIsResource($conn);
            stream_set_timeout($conn, 3);
            $header = '';
            while (($line = fgets($conn)) !== false && $line !== "\r\n") {
                $header .= $line;
            }
            self::assertStringContainsString('POST /api/records ', $header);
            self::assertStringContainsString('Authorization: Bearer private-test-key', $header);
            self::assertStringContainsString('X-Laraowl-Batch-Id: doctor', $header);
            self::assertSame('{"records":[]}', stream_get_contents($conn, 14));
            fwrite($conn, "HTTP/1.1 {$code} Test\r\nLocation: /redirect\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
            fclose($conn);
            $raw = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($proc));
            self::assertStringNotContainsString('private-test-key', $raw);
            self::assertStringNotContainsString($url, $raw);
            $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($expected, $result['credentials']);
            self::assertSame($code, $result['http_status']);
        }
        fclose($server);
    }
}
