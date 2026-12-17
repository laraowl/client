<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\TraceParent;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class TraceParentTest extends TestCase
{
    public function test_trace_continues_only_to_configured_services_and_keeps_execution_local(): void
    {
        $user = new \Laraowl\Client\UserProvider(static fn ($callback) => null, static fn () => null, static fn () => static function (): void {});
        $state = new \Laraowl\Client\State\RequestState(0, 'local', 'execution', 'release', 'host', 0, $user);
        $clock = new \Laraowl\Client\Clock;
        $sensor = new \Laraowl\Client\SensorManager($state, $clock, new \Laraowl\Client\Location('/app', '/app/public'), false, false, [], [], new \Illuminate\Config\Repository);
        $core = new \Laraowl\Client\Core($this->createStub(\Laraowl\Client\Contracts\Ingest::class), $sensor, $state, $clock, new \Laraowl\Client\Support\Uuid(fn () => 'id'), [
            'enabled' => true, 'sampling' => ['requests' => 1.0], 'filtering' => ['ignore_outgoing_requests' => false],
            'accept_traceparent' => true, 'trace_hosts' => ['billing.test'],
        ]);
        $id = '18cf24af-6414-438b-b271-976d69c80002';
        $header = TraceParent::make($id, true);
        $incoming = \Illuminate\Http\Request::create('/');
        $incoming->headers->set('traceparent', $header);
        (new \Laraowl\Client\Hooks\GlobalMiddleware($core))->handle($incoming, fn () => null);
        self::assertSame($id, $state->trace);
        self::assertSame('execution', $state->id);
        self::assertSame(TraceParent::parse($header)[1], $state->parentSpan);
        $seen = [];
        $send = ($core->guzzleMiddleware())(function ($request) use (&$seen) {
            $seen[] = $request->getHeaderLine('traceparent');

            return new \GuzzleHttp\Promise\Promise;
        });
        $send(new \GuzzleHttp\Psr7\Request('GET', 'https://billing.test'), []);
        $send(new \GuzzleHttp\Psr7\Request('GET', 'https://other.test'), []);
        $send(new \GuzzleHttp\Psr7\Request('GET', 'https://billing.test', ['traceparent' => $header]), []);
        self::assertSame($id, TraceParent::parse($seen[0])[0]);
        self::assertNotSame($header, $seen[0]);
        self::assertSame('', $seen[1]);
        self::assertSame($header, $seen[2]);
    }

    public function test_round_trip_preserves_trace_and_rotates_span(): void
    {
        $id = '18cf24af-6414-438b-b271-976d69c80002';
        $a = TraceParent::make($id, true);
        self::assertSame($id, TraceParent::parse($a)[0]);
        self::assertNotSame($a, TraceParent::make($id, true));
        self::assertNull(TraceParent::parse($a.'x'));
        self::assertNull(TraceParent::parse('00-'.str_repeat('0', 32).'-1122334455667788-01'));
        self::assertNull(TraceParent::parse('00-'.str_repeat('1', 32).'-0000000000000000-01'));
    }
}
