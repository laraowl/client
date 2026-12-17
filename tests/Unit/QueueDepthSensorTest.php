<?php

namespace Laraowl\Client\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Queue;
use Laraowl\Client\Clock;
use Laraowl\Client\Contracts\Ingest;
use Laraowl\Client\Core;
use Laraowl\Client\Location;
use Laraowl\Client\SensorManager;
use Laraowl\Client\Sensors\QueueDepthSensor;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\Support\Uuid;
use Laraowl\Client\UserProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QueueDepthSensorTest extends TestCase
{
    public function test_events_follow_sampling_and_redact_sensitive_properties(): void
    {
        $ingest = $this->createMock(Ingest::class);
        $ingest->expects(self::once())->method('write')->with(self::callback(fn ($row) => $row['trace_id'] === 'trace' && $row['name'] === 'cart.updated' &&
            $row['properties'] === ['cart' => 71, 'api_key' => '[REDACTED]']
        ));
        $clock = new Clock;
        $state = new CommandState(0, 'trace', 'id', 'dev', 'host', 0, new UserProvider(fn () => null, fn () => null, fn () => null));
        $manager = new SensorManager($state, $clock, new Location(__DIR__, __DIR__), false, false, [], [], new Repository);
        $core = new Core($ingest, $manager, $state, $clock, new Uuid(fn () => 'id'), ['enabled' => true]);
        $core->event('cart.updated', ['cart' => 71, 'api_key' => 'example']);
        $core->dontSample();
        $core->event('cart.updated');
    }

    public function test_failed_reads_are_distinct_from_empty_queues(): void
    {
        $previous = Container::getInstance();
        $oldQueue = Queue::getFacadeRoot();
        $config = new Repository(['queue' => ['default' => 'redis']]);
        $app = new Container;
        $app->instance('config', $config);
        Container::setInstance($app);
        Queue::swap(new class
        {
            public function connection()
            {
                return $this;
            }

            public function size($name)
            {
                return $name === 'offline' ? throw new RuntimeException : 3;
            }

            public function pendingSize($name)
            {
                return 0;
            }
        });

        try {
            $ingest = $this->createMock(Ingest::class);
            $ingest->expects(self::once())->method('writeNow')->with(self::callback(fn ($event) => $event['t'] === 'queue-depth' && $event['payload'] === ['connection' => 'redis', 'queues' => [
                ['queue' => 'offline', 'total' => null, 'pending' => null],
                ['queue' => 'orders', 'total' => 3, 'pending' => 0],
            ]]
            ));
            $clock = new Clock;
            $user = new UserProvider(fn () => null, fn () => null, fn () => null);
            $state = new CommandState(0, 'trace', 'id', 'dev', 'host', 0, $user);
            $manager = new SensorManager($state, $clock, new Location(__DIR__, __DIR__), false, false, [], [], $config);
            $core = new Core($ingest, $manager, $state, $clock, new Uuid(fn () => 'id'), []);
            (new QueueDepthSensor($core, ['offline', 'orders']))();
        } finally {
            Container::setInstance($previous);
            Queue::swap($oldQueue);
        }
    }
}
