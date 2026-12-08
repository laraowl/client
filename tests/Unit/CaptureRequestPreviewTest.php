<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Http\Request;
use Laraowl\Client\Concerns\CapturesState;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\UserProvider;
use PHPUnit\Framework\TestCase;

final class CaptureRequestPreviewTest extends TestCase
{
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
