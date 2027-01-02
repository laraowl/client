<?php

namespace Laraowl\Client;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Log;
use Laraowl\Client\Contracts\Ingest as IngestContract;
use Laraowl\Client\Jobs\TransmitRecords;
use Ramsey\Uuid\Uuid;
use Throwable;
use UnexpectedValueException;

use function app;
use function array_filter;
use function array_values;
use function config;
use function ctype_digit;
use function gzencode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function now;
use function strlen;
use function time;
use function trim;

/**
 * @internal
 */
final class HttpIngest implements IngestContract
{
    private bool $shouldDigestWhenBufferIsFull = true;

    // Keep TLS connections local to this sender across batches in long-running workers.
    private ?Client $client = null;

    private ?int $retryAfter = null;

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }

    private static function delay(string $value): ?int
    {
        $value = trim($value);
        if (ctype_digit($value)) {
            return min(86400, (int) $value);
        }
        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new DateTimeZone('GMT'));
        if (! $date || $date->format(DATE_RFC7231) !== $value) {
            return null;
        }

        return max(0, min(86400, $date->getTimestamp() - time()));
    }

    public function __construct(
        private string $endpoint,
        private string $token,
        private float $timeout,
        public RecordsBuffer $buffer,
        private ?string $app_url = null,
        private ?string $autoPath = null,
        private int $capacity = 5000,
        private bool $persist = false,
        private int $maxBytes = AutoDelivery::DEFAULT_MAX_BYTES,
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

        if (empty($records) || DeliveryPause::active($this->endpoint, $this->token)) {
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
                $records = $this->prepare($records);
            } catch (Throwable) {
                Log::error('Laraowl Ingest Error: failed to prepare records for queueing.');

                return;
            }
            if ($records === []) {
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

        if ($this->autoPath !== null && AutoDelivery::enqueue(
            $this->autoPath, $this->endpoint, $this->token, $this->timeout,
            $this->capacity, $this->persist, $this->prepare($records), $this->maxBytes
        )) {
            return;
        }

        // Restricted hosts without CLI or writable storage retain direct delivery.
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
            Log::error('Laraowl Ingest Error: failed to queue records ('.$e::class.').');
        } finally {
            if ($cachedSampling === null) {
                Compatibility::removeSamplingFromContext();
            } else {
                Compatibility::addSamplingToContext($cachedSampling);
            }
        }
    }

    /**
     * @internal Used by {@see TransmitRecords} to send an already-bufferred
     * batch from the queue worker, and by the synchronous fallback in
     * {@see digest()}.
     */
    public function transmitBatch(array $records, ?string $batchId = null): void
    {
        $this->deliver($records, $batchId);
    }

    /**
     * Resolve lazy fields before checking nested structures and queueing.
     *
     * @param  array<int,array<mixed>>  $records
     * @return array<int,array<mixed>>
     */
    private function prepare(array $records): array
    {
        $decoded = json_decode(
            json_encode($records, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            true, flags: JSON_THROW_ON_ERROR
        );
        if (! is_array($decoded)) {
            throw new UnexpectedValueException('Expected a records array.');
        }
        $privacy = new TelemetryPrivacy([
            ...(array) config('laraowl.privacy.redact_fields', []),
            ...(array) config('laraowl.privacy.redact_headers', []),
        ]);
        /** @var array<int,array<mixed>> $clean */
        $clean = $privacy->clean($decoded);

        $service = config('laraowl.environment.service_name');
        $environment = config('laraowl.environment.name');
        $release = (array) config('laraowl.release', []);
        /** @var array<string, mixed> $options */
        $options = (array) config('laraowl.privacy', []);
        foreach ($clean as &$record) {
            $record = $privacy->diagnostics($record, $options);
            if (empty($record['deploy']) && isset($release['deploy'])) {
                $record['deploy'] = $release['deploy'];
            }
            $record += $release;
            if (is_string($service) && $service !== '') {
                $record['service_name'] ??= $service;
            }
            if (is_string($environment) && $environment !== '') {
                $record['environment'] ??= $environment;
            }
            if (($record['t'] ?? null) === 'security-event') {
                $record = SecurityEvent::project($record);
            }
        }
        unset($record);

        return array_values(array_filter($clean, static fn ($r) => match ($r['t'] ?? '') {
            'security-event' => ($options['capture_security_events'] ?? true) && SecurityEvent::supported($r['security_event'] ?? null),
            'user' => isset($r['id']),
            default => true,
        }));
    }

    /**
     * @internal Returns the HTTP status, 204 if all records were filtered, zero on connection failure, or -1 for a local error.
     *
     * @param  array<int,array<mixed>>  $records
     */
    public function deliver(array $records, ?string $batchId): int
    {
        $this->retryAfter = null;
        try {
            if (DeliveryPause::active($this->endpoint, $this->token)) {
                return 403;
            }
            $prepared = $this->prepare($records);
            if ($records !== [] && $prepared === []) {
                // A privacy change can suppress a complete pending batch.
                return 204;
            }
            $client = $this->client ??= new Client([
                'base_uri' => $this->endpoint,
                'timeout' => $this->timeout,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $options = [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->token,
                    'X-Laraowl-Batch-Id' => $batchId ?? Uuid::uuid4()->toString(),
                    'Accept' => 'application/json',
                ],
                'json' => [
                    'app_url' => $this->app_url === null ? null : (new TelemetryPrivacy)->clean(['url' => $this->app_url])['url'],
                    'records' => $prepared,
                ],
            ];
            $body = json_encode($options['json'], JSON_THROW_ON_ERROR);
            if (strlen($body) >= 16384 && ($gzip = gzencode($body, 1)) !== false) {
                $compressed = ['headers' => $options['headers'] + ['Content-Encoding' => 'gzip', 'Content-Type' => 'application/json'], 'body' => $gzip];
                $response = $client->post('/api/records', $compressed);
                if ($response->getStatusCode() === 415) {
                    $response = $client->post('/api/records', $options);
                }
            } else {
                $response = $client->post('/api/records', $options);
            }
            $status = $response->getStatusCode();
            if ($status === 429 || $status >= 500) {
                $this->retryAfter = self::delay($response->getHeaderLine('Retry-After'));
            }
            if ($status === 403) {
                DeliveryPause::start($this->endpoint, $this->token, $response->getHeaderLine('Retry-After'));

                return $status;
            }
        } catch (ConnectException) {
            $status = 0;
        } catch (Throwable) {
            $status = -1;
        }
        if ($status < 200 || $status >= 300) {
            Log::error('Laraowl ingestion failed (status '.$status.').');
        }

        return $status;
    }
}
