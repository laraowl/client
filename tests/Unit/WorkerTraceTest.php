<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Contracts\Queue\Job;
use Laraowl\Client\Clock;
use Laraowl\Client\Contracts\Ingest;
use Laraowl\Client\Core;
use Laraowl\Client\SensorManager;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\Support\Uuid;
use Laraowl\Client\UserProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function microtime;
use function str_repeat;

final class WorkerTraceTest extends TestCase
{
    public function test_retry_keeps_producer_but_rotates_local_span_and_clears_next_job(): void
    {
        $state = new CommandState(microtime(true), 'old', 'id', '', '', microtime(true), (new ReflectionClass(UserProvider::class))->newInstanceWithoutConstructor());
        $core = new Core($this->createStub(Ingest::class), (new ReflectionClass(SensorManager::class))->newInstanceWithoutConstructor(), $state, new Clock, new Uuid(fn () => \Ramsey\Uuid\Uuid::uuid4()->toString()), []);
        $job = $this->createStub(Job::class);
        $job->method('payload')->willReturn(['laraowl' => ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01']], ['laraowl' => ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01']], []);
        $job->method('resolveName')->willReturn('Worker');
        $job->method('attempts')->willReturn(1, 2, 1);
        $previous = null;
        foreach ([1, 2] as $attempt) {
            $core->prepareForNextJob();
            $core->prepareForJob($job);
            self::assertSame('aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', $state->trace);
            self::assertSame(str_repeat('b', 16), $state->parentSpan);
            self::assertSame($attempt, $state->attempts);
            self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $state->localSpan);
            self::assertSame($previous, $state->retryOfSpan);
            self::assertNotSame($previous, $state->localSpan);
            $previous = $state->localSpan;
        }
        $core->prepareForNextJob();
        self::assertNull($state->parentSpan);
        self::assertSame(0, $state->attempts);
        self::assertNull($state->retryOfSpan);
        $core->prepareForJob($job);
        self::assertNotSame('aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', $state->trace);
        self::assertNull($state->parentSpan);
    }
}
