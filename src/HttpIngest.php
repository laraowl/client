<?php

namespace Laraowl\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Log;
use Laraowl\Client\Contracts\Ingest as IngestContract;
use Laraowl\Client\Jobs\TransmitRecords;
use Throwable;

use function app;
use function config;
use function count;
use function json_decode;
use function json_encode;
use function now;

/**
 * @internal
 */
final class HttpIngest implements IngestContract
{
    private bool $shouldDigestWhenBufferIsFull = true;

    public function __construct(
        private string $endpoint,
        private string $token,
        private float $timeout,
        public RecordsBuffer $buffer,
        private ?string $app_url = null,
        private ?Outbox $outbox = null,
        private int $drainPerRequest = 5,
    ) {
        //
    }

    public function write(array $record): void
    {
        $this->buffer->write($record);

        if ($this->shouldDigestWhenBufferIsFull && $this->buffer->full) {
            $this->digest();
        }
    }

    /**
     * Deliberately synchronous even when queueing is enabled: the callers of
     * this path (Core::record() and the FatalError branch of report()) need
     * the record on the wire before the process can go away, which a queued
     * job cannot guarantee. It still blocks for up to LARAOWL_INGEST_TIMEOUT.
     */
    public function writeNow(array $record): void
    {
        $this->transmitBatch([$record]);
    }

    public function flush(): void
    {
        $this->buffer->flush();
    }

    public function ping(): void
    {
        // Ping could be a health check or just ignored for HTTP
    }

    public function shouldDigest(bool $bool = true): void
    {
        $this->shouldDigestWhenBufferIsFull($bool);
    }

    public function shouldDigestWhenBufferIsFull(bool $bool = true): void
    {
        $this->shouldDigestWhenBufferIsFull = $bool;
    }

    public function digest(): void
    {
        $records = $this->buffer->pullRaw();

        if (empty($records)) {
            return;
        }

        /** @var array{connection?: ?string, queue?: ?string, delay?: int} $queueConfig */
        $queueConfig = config('laraowl.queue', []);
        $connection = $queueConfig['connection'] ?? null;

        if ($connection) {
            // Queued jobs are serialized with PHP's native serialize(), not
            // json_encode(). Some record fields (e.g. the request record's
            // "user" key, RequestState::$user->id()) are LazyValue instances
            // -- JsonSerializable wrappers around a Closure, meant to be
            // resolved lazily by json_encode() on the synchronous transmit
            // path (see transmitBatch()/Payload::json()). A Closure can
            // never be serialize()'d, so constructing the job with these
            // still-lazy records throws "Serialization of 'Closure' is not
            // allowed" the moment it's actually pushed onto the queue --
            // and that exception is swallowed silently by
            // Core::finishExecution(), losing the record with no error
            // anywhere. Round-tripping through JSON here resolves every
            // LazyValue (and anything else JsonSerializable) into a plain,
            // natively serializable value -- exactly what would happen
            // anyway once the batch is eventually sent over HTTP.
            //
            // json_encode() is also what *invokes* those closures, so this
            // has to catch Throwable and not just JsonException: a resolver
            // can fail with anything -- e.g. a QueryException out of the
            // "user" resolver when digest() runs from terminate() with the
            // database connection already torn down. On the synchronous path
            // that encode happened inside Guzzle, inside the catch-all in
            // transmitBatch(), so it was always contained and logged.
            try {
                /** @var array<int, array<mixed>> $records */
                $records = json_decode(
                    json_encode($records, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE),
                    true,
                    flags: JSON_THROW_ON_ERROR
                );
            } catch (Throwable $e) {
                Log::error('Laraowl Ingest Error: failed to prepare records for queueing: '.$e->getMessage());

                return;
            }

            $job = (new TransmitRecords($records))
                ->onConnection($connection)
                // The inner `?? null` only covers the key being absent (per
                // the array-shape above) so PHPStan can see the offset is
                // safe; the outer `?: null` is what actually matters here --
                // it also treats an explicit LARAOWL_QUEUE='' as "not
                // configured" instead of pushing to a queue literally named
                // '', which most workers don't listen on by default.
                ->onQueue(($queueConfig['queue'] ?? null) ?: null);

            if ($delay = $queueConfig['delay'] ?? 0) {
                $job->delay(now()->addSeconds($delay));
            }

            $this->dispatchUnsampled($job);

            return;
        }

        // No queue connection configured: fall back to the synchronous
        // transmit, same as Telescope falling back to sync when
        // TELESCOPE_QUEUE is empty. LARAOWL_QUEUE only takes effect once
        // LARAOWL_QUEUE_CONNECTION opts into queueing.
        $this->transmitBatch($records);
    }

    /**
     * Push the transmit job with sampling explicitly turned off in the
     * context Laravel dehydrates into the job payload, and never let a queue
     * failure escape.
     *
     * Sampling: Core::prepareForJob() restores the sampling flag from the
     * payload, and Compatibility::getSamplingFromContext() defaults to *true*
     * when the key is absent -- so the transmit job would otherwise run
     * sampled. On a database queue connection the driver's own SQL (the
     * reserve/pop on the way in, the delete on the way out) is captured by
     * QuerySensor like any other query, so the next Looping event would
     * digest those records and dispatch another transmit job, whose own
     * driver SQL would do the same: an endless chain of jobs with no
     * application traffic behind it. Marking the payload unsampled makes
     * Core::finishExecution() flush() that buffer instead of digest()ing it,
     * cutting the chain at the source. The TransmitRecords guards in
     * QueuedJobSensor and JobAttemptSensor remain as a second line of
     * defence for setups where the context never reaches the payload.
     *
     * Failures: a missing or misconfigured connection ("Queue connection [x]
     * is not configured") and an unreachable queue backend both throw out of
     * dispatch(). digest()'s only catching caller is Core::finishExecution(),
     * which hands the exception to LaraowlClient::unrecoverableExceptionOccurred()
     * -- a no-op unless the application registered a handler -- so the batch
     * would vanish with nothing in any log, while the synchronous path always
     * logs. Log it the same way instead.
     */
    private function dispatchUnsampled(TransmitRecords $job): void
    {
        $cachedSampling = Compatibility::getSamplingFromContext(null);

        try {
            Compatibility::addSamplingToContext(false);

            // Dispatch explicitly through the bus instead of the fluent
            // TransmitRecords::dispatch(...) static helper: that helper
            // returns a PendingDispatch which only actually pushes the job
            // in its __destruct(), when the local variable goes out of
            // scope. That's unreliable this late in the request lifecycle
            // (digest() is invoked from the very last hook Laravel's HTTP
            // kernel runs in Kernel::terminate(), right before script
            // shutdown). Dispatching explicitly pushes immediately and
            // removes that timing dependency entirely.
            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            Log::error('Laraowl Ingest Error: failed to queue records: '.$e->getMessage()."\n".$e->getTraceAsString());
        } finally {
            if ($cachedSampling === null) {
                Compatibility::removeSamplingFromContext();
            } else {
                Compatibility::addSamplingToContext($cachedSampling);
            }
        }
    }

    /**
     * Send every batch kept in the outbox now, ignoring the offline pause.
     *
     * @return int the number of batches sent
     */
    public function sync(?int $limit = null): int
    {
        if ($this->outbox === null) {
            return 0;
        }

        $sent = $this->outbox->drain(fn (array $records) => $this->send($records), $limit);

        if ($this->outbox->isEmpty()) {
            $this->outbox->markOnline();
        }

        return $sent;
    }

    public function outbox(): ?Outbox
    {
        return $this->outbox;
    }

    /**
     * @internal Used by {@see TransmitRecords} to send an already-bufferred
     * batch from the queue worker, and by the synchronous fallback in
     * {@see digest()}. Keeps the batch in the outbox when the server cannot
     * be reached.
     */
    public function transmitBatch(array $records): void
    {
        if ($this->outbox === null) {
            $this->send($records);

            return;
        }

        // Offline a moment ago: keep the records locally without waiting on the network.
        if ($this->outbox->isOffline()) {
            $this->keep($records);

            return;
        }

        if (! $this->send($records)) {
            $this->keep($records);

            return;
        }

        // Back online: send a few kept batches too, the rest on later requests or laraowl:sync.
        if (! $this->outbox->isEmpty()) {
            $this->sync($this->drainPerRequest);
        }
    }

    /**
     * @param  list<array<mixed>>  $records
     * @return bool false when the batch should be kept and sent again later
     */
    private function send(array $records): bool
    {
        $client = new Client([
            'base_uri' => $this->endpoint,
            'timeout' => $this->timeout,
            'connect_timeout' => $this->timeout,
        ]);

        try {
            $client->post('/api/records', [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->token,
                    'Accept' => 'application/json',
                ],
                'json' => [
                    'app_url' => $this->app_url,
                    'records' => $records,
                ],
            ]);

            return true;
        } catch (BadResponseException $e) {
            $status = $e->getResponse()->getStatusCode();

            // Server busy or down: keep and retry. Anything else (bad token, bad data) will never pass.
            if ($status >= 500 || $status === 408 || $status === 429) {
                $this->wentOffline($e);

                return false;
            }

            $this->log('error', 'Laraowl Ingest Error: '.$e->getMessage());

            return true;
        } catch (GuzzleException|Throwable $e) {
            $this->wentOffline($e);

            return $this->outbox === null;
        }
    }

    /**
     * @param  array<mixed>  $records
     */
    private function keep(array $records): void
    {
        /** @var Outbox $outbox */
        $outbox = $this->outbox;

        /** @var list<array<mixed>> $records */
        if (! $outbox->store($records)) {
            $this->log('warning', 'Laraowl could not keep a batch of '.count($records).' records offline: it is larger than the outbox byte limit or the outbox is not writable.');
        }
    }

    private function wentOffline(Throwable $e): void
    {
        $outbox = $this->outbox;

        if ($outbox === null) {
            $this->log('error', 'Laraowl Ingest Error: '.$e->getMessage());

            return;
        }

        // Log once per offline period, not on every request.
        if (! $outbox->isOffline()) {
            $this->log('warning', 'Laraowl is offline, records are kept locally: '.$e->getMessage());
        }

        $outbox->markOffline();
    }

    private function log(string $level, string $message): void
    {
        try {
            Log::log($level, $message);
        } catch (Throwable) {
            // Logging must never break the app.
        }
    }
}
