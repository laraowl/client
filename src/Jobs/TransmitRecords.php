<?php

namespace Laraowl\Client\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Laraowl\Client\Core;
use Laraowl\Client\HttpIngest;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;
use Ramsey\Uuid\Uuid;
use RuntimeException;

use function config;
use function in_array;
use function max;

/**
 * Sends an already-bufferred batch of records to the Laraowl server from a
 * queue worker instead of the original request/command, mirroring how
 * laravel/telescope defers `ProcessPendingUpdates` to the queue.
 *
 * @internal
 */
final class TransmitRecords implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 20;

    // Old jobs can be deserialized without this property.
    private ?string $batchId = null;

    /**
     * @param  array<int, array<mixed>>  $records
     */
    public function __construct(
        private array $records,
    ) {
        $this->batchId = Uuid::uuid4()->toString();
    }

    /**
     * @param  Core<RequestState|CommandState>  $core
     */
    public function handle(Core $core): void
    {
        // Nothing this job does is application traffic, so suppress capture
        // for the whole transmit: the batch we are sending must never be
        // able to seed the next one. Concretely, transmitBatch() logs via
        // Log::error when the POST fails, which becomes a `log` record in
        // any app that routes the laraowl channel back through the package
        // -- one failed POST would then queue a job forever. HttpIngest
        // already marks the payload unsampled; this closes the same door
        // from the worker side.
        $core->ignore(function () use ($core): void {
            if ($core->ingest instanceof HttpIngest) {
                $status = $core->ingest->deliver($this->records, $this->batchId);
                if ($status === 403 || ($status >= 200 && $status < 300)) {
                    return;
                }

                // Only opt in after upgrading the server to honor stable batch IDs.
                if ($this->job !== null && $this->batchId !== null && config('laraowl.queue.retry', false)) {
                    $attempt = $this->attempts();
                    $retryable = in_array($status, [-1, 0, 404, 408, 429], true) || $status >= 500;
                    if ($retryable && $attempt < $this->tries) {
                        $backoff = match ($attempt) {
                            1 => 5, 2 => 30, 3 => 60, 4 => 120, 5 => 240, default => 300,
                        };
                        $this->release(max(5, $core->ingest->retryAfter() ?? $backoff));
                    } else {
                        $this->fail(new RuntimeException('Laraowl delivery failed (status '.$status.').'));
                    }
                }

                return;
            }

            $core->ingest->transmitBatch($this->records);
        });
    }
}
