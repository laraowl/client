<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laraowl\Client\Sensors\RequestSensor;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\UserProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function json_encode;

final class RequestDiagnosticsTest extends TestCase
{
    public function test_reports_versions_and_safe_headers_without_reading_streams(): void
    {
        $state = new RequestState(0, 'trace', 'id', 'dev', 'host', 0, new UserProvider(fn () => '', fn () => null, fn () => null));
        $sensor = new RequestSensor($state, false, [], ['authorization', 'cookie']);
        $request = Request::create('/orders', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer SECRET'], 'body');
        $response = new Response('ok', 200, ['content-type' => 'text/plain; charset=utf-8', 'set-cookie' => 'session=SECRET']);
        [, $serialize] = $sensor($request, $response);
        $data = $serialize();

        self::assertSame('php', $data['runtime']);
        self::assertSame($state->phpVersion, $data['runtime_version']);
        self::assertSame(Application::VERSION, $data['laravel_version']);
        self::assertSame(4, $data['request_size']);
        self::assertSame(2, $data['response_size']);
        self::assertSame(['content-type' => ['text/plain']], $data['response_headers']);
        self::assertStringNotContainsString('SECRET', json_encode($data, JSON_THROW_ON_ERROR));

        [, $serialize] = $sensor(Request::create('/', 'HEAD'), $response);
        self::assertSame(0, $serialize()['response_size']);
        $stream = new StreamedResponse(fn () => self::fail('Telemetry must never render a stream.'));
        [, $serialize] = $sensor($request, $stream);
        self::assertNull($serialize()['response_size']);
        $stream->headers->set('Content-Length', '12');
        [, $serialize] = $sensor($request, $stream);
        self::assertSame(12, $serialize()['response_size']);
    }
}
