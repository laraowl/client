<?php

namespace Laraowl\Client\Sensors;

use Illuminate\Support\Facades\Queue;
use Laraowl\Client\Core;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;
use Throwable;

use function config;
use function is_string;
use function method_exists;
use function trim;

final class QueueDepthSensor
{
    /**
     * @param  Core<RequestState|CommandState>  $core
     * @param  array<array-key, mixed>  $names
     */
    public function __construct(private Core $core, private array $names) {}

    public function __invoke(): void
    {
        $rows = [];
        foreach ($this->names as $name) {
            if (! is_string($name) || trim($name) === '') {
                continue;
            }
            try {
                $queue = Queue::connection();
                $total = $queue->size($name);
                $pending = method_exists($queue, 'pendingSize') ? $queue->pendingSize($name) : null;
            } catch (Throwable) {
                $total = $pending = null;
            }
            $rows[] = ['queue' => $name, 'total' => $total, 'pending' => $pending];
        }
        if ($rows !== []) {
            $this->core->record('queue-depth', ['connection' => config('queue.default'), 'queues' => $rows]);
        }
    }
}
