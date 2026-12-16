<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Http\Request;
use Laraowl\Client\Concerns\CapturesState;
use Laraowl\Client\Contracts\Ingest;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\UserProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function random_bytes;

final class CaptureRequestPreviewTest extends TestCase
{
    public function test_opt_in_sampling_keeps_errors_and_slow_requests_but_respects_explicit_exclusion(): void
    {
        $core = new class($this->createStub(Ingest::class))
        {
            use CapturesState;

            public array $config = ['sampling' => []];

            public function __construct(public Ingest $ingest) {}

            public function decide(int $status, int $duration): bool
            {
                $this->sampling = false;
                $this->canPromoteRequest = true;
                $this->promoteRequest($status, $duration);

                return $this->sampling();
            }

            public function excluded(): bool
            {
                $this->dontSample();
                $this->promoteRequest(500, 1000000);

                return $this->sampling();
            }
        };

        self::assertFalse($core->decide(500, 1000000));
        $core->config['sampling'] = ['keep_errors' => true, 'slow_ms' => 500];
        self::assertFalse($core->decide(200, 499999));
        self::assertTrue($core->decide(200, 500000));
        self::assertTrue($core->decide(400, 100));
        self::assertFalse($core->excluded());
    }

    public function test_reused_worker_resets_request_state(): void
    {
        $user = new UserProvider(static fn ($callback) => null, static fn () => null, static fn () => static function (): void {});
        $state = new RequestState(0, 'old', 'old', 'deploy', 'host', 0, $user);
        $core = new class($state, $this->createStub(Ingest::class))
        {
            use CapturesState;

            public $clock;

            public $uuid;

            public function __construct(public RequestState $executionState, public Ingest $ingest)
            {
                $this->clock = new \Laraowl\Client\Clock;
                $this->uuid = new \Laraowl\Client\Support\Uuid(static fn () => bin2hex(random_bytes(16)));
            }
        };
        $core->prepareForNextRequest();
        $worker = $state->workerId;
        $trace = $state->trace;
        $state->queries = 7;
        $state->parentSpan = 'old';
        $state->peakMemoryResolver = fn () => 1;
        $core->dontSample();
        $core->pause();
        $core->prepareForNextRequest();
        self::assertTrue($core->sampling());
        self::assertFalse($core->paused());
        self::assertNotSame($trace, $state->trace);
        self::assertSame($worker, $state->workerId);
        self::assertNull($state->parentSpan);
        self::assertNull($state->peakMemoryResolver);
        self::assertSame(0, $state->queries);
    }

    public function test_invalid_method_override_uses_the_real_method_in_the_preview(): void
    {
        Request::enableHttpMethodParameterOverride();

        $request = Request::create('/', 'POST', ['_method' => 'GET x']);
        $state = new RequestState(
            timestamp: 0,
            trace: 'trace',
            id: 'id',
            deploy: 'deploy',
            server: 'server',
            currentExecutionStageStartedAtMicrotime: 0,
            user: new UserProvider(
                withAuth: static fn (callable $callback) => null,
                userDetailsResolverResolver: static fn () => null,
                reportResolver: static fn () => static function (): void {},
            ),
        );
        $core = new class($state)
        {
            use CapturesState;

            public function __construct(public RequestState $executionState) {}
        };

        $core->captureRequestPreview($request);

        self::assertSame('POST /', $state->executionPreview);
    }
}
