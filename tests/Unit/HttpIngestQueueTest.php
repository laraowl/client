<?php

namespace Laraowl\Client\Tests\Unit;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Utils;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Facade;
use Laraowl\Client\Compatibility;
use Laraowl\Client\Core;
use Laraowl\Client\HttpIngest;
use Laraowl\Client\Jobs\TransmitRecords;
use Laraowl\Client\LazyValue;
use Laraowl\Client\RecordsBuffer;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

use function array_shift;
use function array_slice;
use function array_unique;
use function config;
use function count;
use function gmdate;
use function implode;
use function method_exists;
use function putenv;
use function serialize;
use function time;
use function unserialize;

/**
 * Exercises HttpIngest::digest() without booting a full Laravel application.
 * Only the `config` binding and the Facade application are set up manually,
 * which is enough for the `config()`/`now()` helpers used by digest() to
 * resolve; a fake Bus dispatcher captures whatever job would have been sent
 * to the queue.
 */
final class HttpIngestQueueTest extends TestCase
{
    /** @var array<int, object> */
    public array $dispatchedJobs = [];

    /** @var array<int, string> */
    public array $loggedErrors = [];

    /** @var array<int, bool|null> */
    public array $samplingDuringDispatch = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatchedJobs = [];
        $this->loggedErrors = [];
        $this->samplingDuringDispatch = [];

        $container = new Container;
        Container::setInstance($container);

        $this->rebindConfig();
        $this->bindDispatcher(function ($command) {
            $this->dispatchedJobs[] = $command;
            // Captured here rather than after digest() returns, because
            // dispatchUnsampled() restores the previous value on the way out.
            $this->samplingDuringDispatch[] = Compatibility::getSamplingFromContext(null);
        });

        // HttpIngest::transmitBatch() and the queue-failure branch both log
        // via the Log facade; capture the messages so the tests can assert on
        // them instead of letting the facade fail to resolve.
        $test = $this;
        $container->instance('log', new class($test)
        {
            public function __construct(private HttpIngestQueueTest $test) {}

            public function error($message, array $context = []): void
            {
                $this->test->loggedErrors[] = (string) $message;
            }
        });

        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        // Facade::$app is static: without this it keeps pointing at the
        // container discarded below (fake `log` binding included) for every
        // later test in the same PHPUnit process.
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        Compatibility::removeSamplingFromContext();
        putenv('LARAOWL_QUEUE_CONNECTION');
        putenv('LARAOWL_QUEUE');

        parent::tearDown();
    }

    public function test_it_dispatches_a_queued_job_when_a_queue_connection_is_configured(): void
    {
        putenv('LARAOWL_QUEUE_CONNECTION=redis');
        putenv('LARAOWL_QUEUE=custom-queue');
        $this->rebindConfig();

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertCount(1, $this->dispatchedJobs);
        $job = $this->dispatchedJobs[0];
        $this->assertInstanceOf(TransmitRecords::class, $job);
        $this->assertSame('redis', $job->connection);
        $this->assertSame('custom-queue', $job->queue);
    }

    public function test_it_does_not_dispatch_a_job_by_default_and_falls_back_to_synchronous_transmit(): void
    {
        // No LARAOWL_QUEUE_CONNECTION set: this is the out-of-the-box config,
        // which must keep sending synchronously.
        $this->rebindConfig();

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertCount(0, $this->dispatchedJobs);
    }

    public function test_it_uses_the_connections_default_queue_when_no_queue_name_is_configured(): void
    {
        // Setting only LARAOWL_QUEUE_CONNECTION -- the documented one-variable
        // setup -- must push to the connection's default queue, the one a
        // stock `queue:work <connection>` consumes. A non-empty default here
        // would silently strand every batch on a queue nobody listens on.
        putenv('LARAOWL_QUEUE_CONNECTION=redis');
        $this->rebindConfig();

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertCount(1, $this->dispatchedJobs);
        $this->assertNull($this->dispatchedJobs[0]->queue);
    }

    public function test_an_empty_queue_name_falls_back_to_the_connections_default_queue(): void
    {
        // LARAOWL_QUEUE='' must behave like "not configured" too, not push
        // jobs onto a queue literally named ''.
        putenv('LARAOWL_QUEUE_CONNECTION=redis');
        putenv('LARAOWL_QUEUE=');
        $this->rebindConfig();

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertCount(1, $this->dispatchedJobs);
        $this->assertNull($this->dispatchedJobs[0]->queue);
    }

    public function test_it_delays_the_job_when_a_queue_delay_is_configured(): void
    {
        putenv('LARAOWL_QUEUE_CONNECTION=redis');
        $this->rebindConfig();
        Container::getInstance()->make('config')->set('laraowl.queue.delay', 30);

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertCount(1, $this->dispatchedJobs);
        $this->assertNotNull($this->dispatchedJobs[0]->delay);
    }

    public function test_it_resolves_lazy_values_so_the_job_survives_serialization(): void
    {
        // A LazyValue wraps a Closure, and queued jobs are serialized with
        // serialize(), not json_encode(). Without the JSON round-trip in
        // digest() this blows up with "Serialization of 'Closure' is not
        // allowed" the moment the driver pushes the payload.
        putenv('LARAOWL_QUEUE_CONNECTION=redis');
        $this->rebindConfig();
        Container::getInstance()->make('config')->set('laraowl.environment.name', 'production');
        Container::getInstance()->make('config')->set('laraowl.environment.service_name', 'laravel');

        $ingest = $this->makeIngest();
        $ingest->write([
            't' => 'request',
            'user' => new LazyValue(fn () => ['id' => 'user-1']),
        ]);
        $ingest->digest();

        $this->assertCount(1, $this->dispatchedJobs);
        $job = $this->dispatchedJobs[0];

        $records = new ReflectionProperty(TransmitRecords::class, 'records');
        $this->assertSame(
            [['t' => 'request', 'user' => ['id' => 'user-1'], 'diagnostics_version' => 1, 'service_name' => 'laravel', 'environment' => 'production']],
            $records->getValue($job),
        );

        // The assertion that actually reproduces the bug: no Closure left.
        $this->assertIsString(serialize($job));
    }

    public function test_it_marks_the_queued_payload_as_unsampled(): void
    {
        // Core::prepareForJob() restores sampling from the payload context,
        // and getSamplingFromContext() defaults to TRUE when the key is
        // absent -- so an unmarked transmit job runs sampled, and on a
        // database connection the driver's own SQL then feeds the next
        // digest(), dispatching another transmit job forever.
        putenv('LARAOWL_QUEUE_CONNECTION=database');
        $this->rebindConfig();

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertSame([false], $this->samplingDuringDispatch);
    }

    public function test_it_restores_the_surrounding_sampling_context_after_dispatching(): void
    {
        putenv('LARAOWL_QUEUE_CONNECTION=database');
        $this->rebindConfig();
        Compatibility::addSamplingToContext(true);

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertTrue(Compatibility::getSamplingFromContext(null));
    }

    public function test_it_logs_and_contains_a_queue_backend_failure(): void
    {
        // digest()'s only catching caller hands the exception to
        // LaraowlClient::unrecoverableExceptionOccurred(), a no-op unless the
        // app registered a handler -- so an unguarded throw here drops the
        // batch with nothing in any log. digest() is also reachable
        // mid-request from write() when the buffer fills up.
        putenv('LARAOWL_QUEUE_CONNECTION=nope');
        $this->rebindConfig();
        $this->bindDispatcher(function () {
            throw new RuntimeException('Queue connection [nope] is not configured.');
        });

        $ingest = $this->makeIngest();
        $ingest->write(['type' => 'test']);
        $ingest->digest();

        $this->assertCount(1, $this->loggedErrors);
        $this->assertStringContainsString('failed to queue records', $this->loggedErrors[0]);
        $this->assertStringNotContainsString('Queue connection [nope]', $this->loggedErrors[0]);
        $this->assertStringContainsString('RuntimeException', $this->loggedErrors[0]);
    }

    public function test_delivery_identity_survives_queue_serialization_and_is_unique_per_dispatch(): void
    {
        $record = ['t' => 'log', 'message' => 'same'];
        $job = new TransmitRecords([$record]);
        $property = new ReflectionProperty(TransmitRecords::class, 'batchId');
        $first = $property->getValue($job);

        $this->assertTrue(Uuid::isValid($first));
        $this->assertSame($first, $property->getValue(unserialize(serialize($job))));
        $this->assertNotSame($first, $property->getValue(new TransmitRecords([$record])));
    }

    public function test_http_transport_preserves_explicit_batch_ids_and_assigns_new_ones_for_independent_sends(): void
    {

        $ids = [];
        $handler = static function ($request) use (&$ids) {
            $ids[] = $request->getHeaderLine('X-Laraowl-Batch-Id');

            return new FulfilledPromise(new Response(200));
        };
        $this->handlerFactory(static fn () => $handler);
        try {
            $ingest = $this->makeIngest();
            $record = ['t' => 'log', 'message' => 'same'];
            $batchId = Uuid::uuid4()->toString();
            $ingest->transmitBatch([$record], $batchId);
            $ingest->transmitBatch([$record], $batchId);
            $ingest->writeNow($record);
            $ingest->writeNow($record);
            $this->assertCount(4, $ids);
            $this->assertSame([$batchId, $batchId], array_slice($ids, 0, 2));
            $this->assertTrue(Uuid::isValid($ids[2]));
            $this->assertTrue(Uuid::isValid($ids[3]));
            $this->assertNotSame($ids[2], $ids[3]);
        } finally {
            $this->handlerFactory(null);
        }
    }

    public function test_secrets_are_removed_before_queueing_and_synchronous_transmission(): void
    {
        config(['laraowl.queue.connection' => 'database', 'laraowl.privacy.redact_fields' => ['internal_note'], 'laraowl.privacy.capture_payload' => true, 'laraowl.privacy.payload_fields' => ['amount'], 'laraowl.privacy.capture_query_string' => true]);
        $ingest = $this->makeIngest();
        $record = ['t' => 'request', 'headers' => '{"X-API-Key":["PRIVATE_SENTINEL"]}',
            'url' => 'https://user:PRIVATE_SENTINEL@fixture.invalid/path?access_token=PRIVATE_SENTINEL&page=2',
            'payload' => '{"internal_note":"PRIVATE_SENTINEL","amount":42}',
            'context' => ['accessToken' => 'PRIVATE_SENTINEL'],
        ];
        $ingest->write($record);
        $ingest->digest();
        $job = serialize($this->dispatchedJobs[0]);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', $job);
        $this->assertStringContainsString('amount', $job);
        $body = '';
        $handler = static function ($request) use (&$body) {
            $body = (string) $request->getBody();

            return new FulfilledPromise(new Response(200));
        };
        $this->handlerFactory(static fn () => $handler);
        try {
            $this->attachHandler($ingest)->writeNow($record);
            $this->assertStringNotContainsString('PRIVATE_SENTINEL', $body);
            $this->assertStringContainsString('page=2', $body);
        } finally {
            $this->handlerFactory(null);
        }
    }

    public function test_worker_retries_transient_responses_with_the_same_id_and_fails_permanent_errors(): void
    {
        config(['laraowl.queue.retry' => true]);
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->ingest = $this->makeIngest();
        $ids = [];
        $statuses = [503, 429, 200, 422, 503, 404, 503, 503, 503, 429, 503];
        $handler = static function ($request) use (&$ids, &$statuses) {
            $ids[] = $request->getHeaderLine('X-Laraowl-Batch-Id');

            $headers = match (count($ids)) {
                7 => ['Retry-After' => '45'],
                9 => ['Retry-After' => 'invalid'],
                10 => ['Retry-After' => '9999999999999'],
                default => [],
            };

            return new FulfilledPromise(new Response(array_shift($statuses), $headers, 'PRIVATE_SENTINEL'));
        };
        $this->handlerFactory(static fn () => $handler);
        try {
            $this->attachHandler($core->ingest);
            $serialized = serialize(new TransmitRecords([['t' => 'log']]));
            foreach ([[1, 5, false], [2, 30, false], [3, null, false], [1, null, true], [20, null, true], [1, 5, false], [3, 45, false], [4, 120, false], [5, 240, false], [1, 86400, false], [19, 300, false]] as [$attempt,$delay,$fail]) {
                $job = unserialize($serialized);
                $driver = $this->createMock(Job::class);
                $driver->method('attempts')->willReturn($attempt);
                $driver->expects($delay === null ? $this->never() : $this->once())->method('release')->with($delay);
                $driver->expects($fail ? $this->once() : $this->never())->method('fail');
                $job->setJob($driver);
                $job->handle($core);
                $this->assertFalse($core->paused());
            }
            $this->assertCount(11, $ids);
            $this->assertCount(1, array_unique($ids));
            $this->assertStringNotContainsString('PRIVATE_SENTINEL', implode(' ', $this->loggedErrors));
        } finally {
            $this->handlerFactory(null);
        }
    }

    public function test_retry_after_accepts_http_dates_and_clears_on_success(): void
    {
        $sender = $this->makeIngest();
        $mock = new MockHandler([
            new Response(503, ['Retry-After' => gmdate(DATE_RFC7231, time() + 90)]),
            new Response(200),
        ]);
        (new ReflectionProperty($sender, 'client'))->setValue($sender, new Client([
            'handler' => $mock, 'base_uri' => 'https://example.invalid', 'http_errors' => false,
        ]));
        $this->assertSame(503, $sender->deliver([['t' => 'log']], null));
        $this->assertGreaterThanOrEqual(88, $sender->retryAfter());
        $this->assertLessThanOrEqual(90, $sender->retryAfter());
        $this->assertSame(200, $sender->deliver([['t' => 'log']], null));
        $this->assertNull($sender->retryAfter());
    }

    public function test_403_pauses_only_that_project_without_dispatching_or_failing_jobs(): void
    {
        config(['laraowl.queue.retry' => true, 'laraowl.queue.connection' => 'database']);
        $this->bindDispatcher(fn () => $this->fail('Should not dispatch during pause'));
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $token = Uuid::uuid4()->toString();
        $make = fn () => new HttpIngest('https://test.invalid', $token, 1, new RecordsBuffer(10));
        $core->ingest = $make();
        $count = 0;
        $handler = static function () use (&$count) {
            return new FulfilledPromise(new Response(++$count === 1 ? 403 : 200, ['Retry-After' => '300']));
        };
        $this->handlerFactory(static fn () => $handler);
        try {
            $this->attachHandler($core->ingest);
            $job = new TransmitRecords([['t' => 'log']]);
            $driver = $this->createMock(Job::class);
            $driver->expects($this->never())->method('release');
            $driver->expects($this->never())->method('fail');
            $job->setJob($driver);
            $job->handle($core);
            $job->handle($core);
            $ingest = $this->attachHandler($make());
            $ingest->write(['t' => 'log']);
            $ingest->digest();
            self::assertSame(403, $ingest->deliver([], null));
            self::assertSame(1, $count);
            self::assertSame(200, $this->makeIngest()->deliver([], null));
            self::assertSame(2, $count);
            self::assertFalse($core->paused());
        } finally {
            $this->handlerFactory(null);
        }
    }

    public function test_transport_is_reused_per_sender_but_credentials_and_batch_ids_are_not_shared(): void
    {

        $requests = [];
        $clients = 0;
        $this->handlerFactory(static function () use (&$clients, &$requests) {
            $id = ++$clients;

            return static function ($request) use ($id, &$requests) {
                $requests[] = [$id, $request->getHeaderLine('Authorization'), $request->getHeaderLine('X-Laraowl-Batch-Id')];

                return new FulfilledPromise(new Response(200));
            };
        });

        try {
            $first = $this->attachHandler(new HttpIngest('https://test.invalid', 'first', 1, new RecordsBuffer(10)));
            $second = $this->attachHandler(new HttpIngest('https://test.invalid', 'second', 1, new RecordsBuffer(10)));
            self::assertSame(200, $first->deliver([], 'a'));
            self::assertSame(200, $second->deliver([], 'b'));
            self::assertSame(200, $first->deliver([], 'c'));
            self::assertSame([[1, 'Bearer first', 'a'], [2, 'Bearer second', 'b'], [1, 'Bearer first', 'c']], $requests);
        } finally {
            $this->handlerFactory(null);
        }
    }

    private function bindDispatcher(callable $onDispatch): void
    {
        // Only dispatch() is ever exercised by digest(); a stub leaves every
        // other Dispatcher method as a harmless no-op.
        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback($onDispatch);

        Container::getInstance()->instance(Dispatcher::class, $dispatcher);
    }

    private function rebindConfig(): void
    {
        Container::getInstance()->instance('config', new Repository([
            'laraowl' => require __DIR__.'/../../config/laraowl.php',
        ]));
    }

    private ?Closure $fallbackFactory = null;

    private function handlerFactory(?Closure $factory): void
    {
        if (method_exists(Utils::class, 'setDefaultHandlerFactory')) {
            Utils::setDefaultHandlerFactory($factory);
        } else {
            $this->fallbackFactory = $factory;
        }
    }

    // Guzzle 7 has no global factory. Inject the same mock into this sender only.
    private function attachHandler(HttpIngest $sender): HttpIngest
    {
        if ($this->fallbackFactory !== null) {
            (new ReflectionProperty($sender, 'client'))->setValue($sender, new Client([
                'base_uri' => 'https://example.invalid', 'handler' => ($this->fallbackFactory)(),
                'http_errors' => false, 'allow_redirects' => false,
            ]));
        }

        return $sender;
    }

    private function makeIngest(): HttpIngest
    {
        // Unroutable loopback port: the synchronous fallback path fails fast
        // (connection refused) instead of hitting the network or timing out.
        return $this->attachHandler(new HttpIngest(
            endpoint: 'http://127.0.0.1:1',
            token: 'test-token',
            timeout: 0.5,
            buffer: new RecordsBuffer(10),
        ));
    }
}
