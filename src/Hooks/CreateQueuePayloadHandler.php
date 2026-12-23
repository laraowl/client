<?php

namespace Laraowl\Client\Hooks;

use Laraowl\Client\Core;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\TraceParent;
use Throwable;

use function is_string;

/**
 * @internal
 */
final class CreateQueuePayloadHandler
{
    /**
     * @param  Core<RequestState|CommandState>  $laraowl
     */
    public function __construct(
        private Core $laraowl,
    ) {
        //
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function __invoke(mixed $connection, mixed $queue, array $payload): array
    {
        try {
            $trace = $this->laraowl->executionState->trace;
            $producer = TraceParent::make(is_string($trace) ? $trace : $trace->jsonSerialize(), $this->laraowl->sampling());

            return [
                ...$payload,
                'laraowl' => [
                    ...($payload['laraowl'] ?? []),  // @phpstan-ignore arrayUnpacking.nonIterable
                    'traceparent' => $producer,
                    'job_id' => $this->laraowl->uuid->make(),
                ],
            ];
        } catch (Throwable $e) {
            $this->laraowl->report($e);

            return $payload;
        }
    }
}
