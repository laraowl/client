<?php

namespace Laraowl\Client;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laraowl\Client\Contracts\Ingest;
use Laraowl\Client\Facades\LaraowlClient;
use Laraowl\Client\Hooks\GuzzleMiddleware;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\Support\Uuid;
use Throwable;
use WeakMap;

use function app;
use function config;
use function filter_var;
use function hash_hmac;
use function is_int;
use function is_scalar;
use function is_string;
use function preg_match;
use function trim;

/**
 * @template TState of RequestState|CommandState
 */
final class Core
{
    use Concerns\CapturesState,
        Concerns\RedactsRecords,
        Concerns\RejectsRecords;

    /**
     * @internal
     *
     * @var null|(callable(Authenticatable): array{id: mixed, name?: mixed, username?: mixed})
     */
    public $userDetailsResolver = null;

    /**
     * @param  TState  $executionState
     * @param  array{
     *     accept_traceparent?: bool,
     *     trace_hosts?: array<int, string>,
     *     enabled: bool,
     *     sampling: array{
     *         requests: float,
     *         keep_errors?: bool,
     *         slow_ms?: int,
     *         commands: float,
     *         exceptions: float,
     *         scheduled_tasks: float,
     *     },
     *     filtering: array{
     *         ignore_cache_events: bool,
     *         ignore_mail: bool,
     *         ignore_notifications: bool,
     *         ignore_outgoing_requests: bool,
     *         ignore_queries: bool,
     *     },
     * }  $config
     */
    public function __construct(
        /** @internal */
        public Ingest $ingest,
        /** @internal */
        public SensorManager $sensor,
        /** @internal */
        public RequestState|CommandState $executionState,
        /** @internal */
        public Clock $clock,
        /** @internal */
        public Uuid $uuid,
        /** @internal */
        public array $config,
    ) {
        $this->routesWithMiddlewareRegistered = new WeakMap;
        $this->scheduledTasksSampleRates = new WeakMap;
    }

    /**
     * @api
     *
     * @param  array<array-key, mixed>  $properties
     */
    public function event(string $name, array $properties = []): void
    {
        if (! $this->enabled() || $this->paused() || ! $this->sampling()) {
            return;
        }
        if (! preg_match('/^[a-zA-Z0-9_.:-]{1,120}$/D', $name)) {
            throw new InvalidArgumentException('Use a short event name without spaces.');
        }
        foreach ($properties as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Event properties require named keys.');
            }
            if (preg_match('/password|token|secret|authorization|cookie|api[_-]?key/i', $key)) {
                $properties[$key] = '[REDACTED]';
            } elseif ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException('Event properties must be scalar or null.');
            }
        }
        $this->ingest->write([
            't' => 'custom-event', 'v' => 1, 'name' => $name, 'timestamp' => $this->clock->microtime(),
            'trace_id' => $this->executionState->trace, 'execution_id' => $this->executionState->id(),
            'properties' => (new TelemetryPrivacy)->clean($properties, 0, true),
        ]);
    }

    /**
     * @api Record an observed outcome without serializing credentials or the user model.
     */
    public function securityEvent(string $name, Authenticatable|int|string|null $subject = null): void
    {
        if (! $this->enabled() || $this->paused() || ! $this->sampling() || ! SecurityEvent::supported($name)) {
            return;
        }

        try {
            if (! config('laraowl.privacy.capture_security_events', true)) {
                return;
            }

            $event = [
                't' => 'security-event', 'v' => 1, 'security_event' => $name, 'timestamp' => $this->clock->microtime(),
                'event_id' => $this->uuid->make(), 'span' => $this->executionState->localSpan,
                'trace_id' => $this->executionState->trace, 'execution_id' => $this->executionState->id(),
                'runtime' => 'php',
            ];
            if ($this->executionState instanceof RequestState && config('laraowl.privacy.capture_ip', true) && app()->bound('request')) {
                $request = app('request');
                if ($request instanceof Request && ($ip = $request->ip()) !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
                    $event['ip'] = $ip;
                }
            }

            $token = config('laraowl.token');
            $key = config('laraowl.privacy.user_hash_key');
            if ($subject !== null && is_string($token) && $token !== '' && config('laraowl.privacy.capture_user', true)
                && config('laraowl.privacy.capture_user_id', true)
                && (! config('laraowl.privacy.hash_user_id', false) || (is_string($key) && trim($key) !== ''))) {
                $id = $subject instanceof Authenticatable ? $subject->getAuthIdentifier() : $subject;
                if (is_int($id) || (is_string($id) && $id !== '')) {
                    $event['subject_key'] = hash_hmac('sha256', 'laraowl:security:subject:'.$id, $token);
                }
            }
            $this->ingest->write($event);
        } catch (Throwable) {
            // A telemetry failure must not affect authentication or report its sensitive context.
        }
    }

    /** @api */
    public function user(callable $callback): void
    {
        $this->userDetailsResolver = $callback;
    }

    /**
     * @api
     */
    public function guzzleMiddleware(): callable
    {
        return new GuzzleMiddleware($this);
    }

    /**
     * @api
     */
    public function digest(): void
    {
        $this->finishExecution();
    }

    /**
     * @internal
     *
     * @return $this
     */
    public function finishExecution(): self
    {
        try {
            if ($this->sampling) {
                $this->ingest->digest();
            } else {
                $this->ingest->flush();
            }
        } catch (Throwable $e) {
            LaraowlClient::unrecoverableExceptionOccurred($e);
        }

        return $this;
    }

    /**
     * @api
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(string $type, array $payload): void
    {
        $this->ingest->writeNow([
            't' => $type,
            'v' => 1,
            'timestamp' => $this->clock->microtime(),
            'payload' => $payload,
        ]);
    }

    /**
     * @internal
     */
    public function enabled(): bool
    {
        return $this->config['enabled'];
    }
}
