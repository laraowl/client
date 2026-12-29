<?php

namespace Laraowl\Client\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as IngestResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\SessionGuard;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider as AuthProvider;
use Illuminate\Contracts\Session\Session;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laraowl\Client\Clock;
use Laraowl\Client\Core;
use Laraowl\Client\Hooks\SecurityEventListener;
use Laraowl\Client\HttpIngest;
use Laraowl\Client\RecordsBuffer;
use Laraowl\Client\SensorManager;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\Support\Uuid;
use Laraowl\Client\UserProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid as BaseUuid;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use function array_column;
use function config;
use function gzdecode;
use function hash_hmac;
use function json_decode;
use function json_encode;
use function str_repeat;

final class SecurityEventsTest extends TestCase
{
    private Core $core;

    private HttpIngest $ingest;

    private Dispatcher $events;

    private Container $previous;

    private Request $request;

    private Authenticatable $user;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new Repository(['laraowl' => ['token' => 'secret-project-token']]));
        $this->request = Request::create('/login', 'POST', ['password' => 'secret-password'], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer secret-credential', 'REMOTE_ADDR' => '192.0.2.41',
        ]);
        $app->instance('request', $this->request);
        $state = new RequestState(0, str_repeat('a', 32), 'execution', 'dev', 'host', 0,
            new UserProvider(fn () => '', fn () => null, fn () => null));
        $this->ingest = new HttpIngest('https://example.invalid', 'secret-project-token', 1, new RecordsBuffer(100));
        $this->core = new Core($this->ingest, (new ReflectionClass(SensorManager::class))->newInstanceWithoutConstructor(),
            $state, new Clock, new Uuid(fn () => BaseUuid::uuid4()->toString()), ['enabled' => true]);
        $this->events = new Dispatcher($app);
        (new SecurityEventListener($this->core))->register($this->events);
        $this->user = $this->createStub(Authenticatable::class);
        $this->user->method('getAuthIdentifier')->willReturn('secret-identifier');
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    /** Run the SDK serializer and Guzzle, replacing only the network transport. */
    private function deliveredRecords(bool $gzip = false): array
    {
        $mock = new MockHandler([new IngestResponse(200)]);
        (new ReflectionProperty(HttpIngest::class, 'client'))->setValue($this->ingest, new Client([
            'handler' => $mock, 'base_uri' => 'https://example.invalid',
        ]));
        $this->ingest->digest();
        $request = $mock->getLastRequest();
        self::assertNotNull($request);
        self::assertSame('/api/records', $request->getUri()->getPath());
        self::assertSame($gzip ? 'gzip' : '', $request->getHeaderLine('Content-Encoding'));
        $body = (string) $request->getBody();
        $json = $gzip ? gzdecode($body) : $body;
        self::assertStringNotContainsString('secret-', $json);

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR)['records'];
    }

    public function test_laravel_guard_links_only_resolved_accounts_across_login_attempts_on_the_wire(): void
    {
        $provider = $this->createStub(AuthProvider::class);
        $provider->method('retrieveByCredentials')->willReturn(null, $this->user, $this->user);
        $provider->method('validateCredentials')->willReturn(false, true);
        $guard = new SessionGuard('web', $provider, $this->createStub(Session::class), $this->request);
        $guard->setDispatcher($this->events);
        $input = ['email' => 'secret-email@example.invalid', 'password' => 'secret-example'];
        self::assertFalse($guard->attempt($input));
        self::assertFalse($guard->attempt($input));
        self::assertTrue($guard->attempt($input));
        $rows = $this->deliveredRecords();
        self::assertSame(['auth.login_failed', 'auth.login_failed', 'auth.login_success'], array_column($rows, 'security_event'));
        self::assertArrayNotHasKey('subject_key', $rows[0]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $rows[1]['subject_key']);
        self::assertSame($rows[1]['subject_key'], $rows[2]['subject_key']);
        self::assertNotSame($rows[1]['event_id'], $rows[2]['event_id']);
    }

    public function test_logout_requires_an_account_and_dispatch_replay_does_not_duplicate_an_outcome(): void
    {
        $this->events->dispatch(new Logout('web', null));
        $event = new Logout('web', $this->user);
        $this->events->dispatch($event);
        $this->events->dispatch($event);
        $this->events->dispatch(new CurrentDeviceLogout('web', $this->user));
        $response = new Response('', 429);
        $this->events->dispatch(new RequestHandled($this->request, $response));
        $this->events->dispatch(new RequestHandled($this->request, $response));
        self::assertSame(['session.invalidated', 'session.invalidated', 'api.rate_limited'], array_column($this->deliveredRecords(), 'security_event'));
    }

    public function test_response_token_detection_is_optional_and_never_exports_the_header(): void
    {
        $key = 'owl_ing_'.str_repeat('Z', 48);
        config(['laraowl.token' => $key]);
        $event = new RequestHandled($this->request, new Response('private-body', 200, ['X-Debug' => 'trace '.$key]));
        $this->events->dispatch($event);
        self::assertSame([], $this->ingest->buffer->pullRaw());
        config(['laraowl.privacy.detect_token_exposure' => true]);
        $events = new Dispatcher;
        (new SecurityEventListener($this->core))->register($events);
        $events->dispatch(new RequestHandled($this->request, new Response($key, 200, ['X-Debug' => 'owl_ing_'.str_repeat('X', 48)])));
        $events->dispatch($event);
        $events->dispatch($event);
        $rows = $this->deliveredRecords();
        self::assertSame(['response.sensitive_data'], array_column($rows, 'security_event'));
        self::assertStringNotContainsString($key, json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function test_ingestion_tokens_and_secret_metadata_do_not_survive_export(): void
    {
        $this->events->dispatch(new Login('web', $this->user, false));
        $record = $this->ingest->buffer->pullRaw()[0];
        $token = 'owl_ing_'.str_repeat('a', 48);
        $this->ingest->write($record + ['branch' => 'build_'.$token.'_prod', 'environment' => 'https://name:private@example.test']);
        $rows = $this->deliveredRecords();
        self::assertCount(1, $rows);
        self::assertStringNotContainsString($token, json_encode($rows, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('environment', $rows[0]);
    }

    public function test_gzip_delivery_reapplies_privacy_and_strips_unexpected_security_event_data(): void
    {
        $this->events->dispatch(new Login('web', $this->user, false));
        $buffered = $this->ingest->buffer->pullRaw()[0];
        $this->ingest->write($buffered + [
            'payload' => ['note' => 'secret-note'], 'email' => 'secret-email',
            'headers' => ['accept' => ['secret-value']], 'credentials' => ['secret-data'],
        ]);
        config(['laraowl.privacy' => ['capture_user' => false, 'capture_ip' => false, 'capture_execution_ids' => false]]);
        for ($i = 0; $i < 90; $i++) {
            $this->events->dispatch(new Login('web', $this->user, false));
        }
        $rows = $this->deliveredRecords(true);
        self::assertCount(91, $rows);
        foreach (['ip', 'execution_id', 'subject_key', 'payload', 'email', 'headers', 'credentials'] as $field) {
            self::assertSame([], array_column($rows, $field));
        }
    }

    public function test_disabled_and_unrecognized_security_records_never_reach_the_transport(): void
    {
        $mock = new MockHandler;
        (new ReflectionProperty(HttpIngest::class, 'client'))->setValue($this->ingest, new Client([
            'handler' => $mock, 'base_uri' => 'https://example.invalid',
        ]));
        $this->events->dispatch(new Login('web', $this->user, false));
        $pending = $this->ingest->buffer->pullRaw();
        self::assertSame(204, $this->ingest->deliver([['t' => 'security-event', 'security_event' => 'unknown']], null));
        config(['laraowl.privacy.capture_security_events' => false]);
        self::assertSame(204, $this->ingest->deliver($pending, null));
        self::assertNull($mock->getLastRequest());
    }

    public function test_authenticated_outcomes_include_only_allowed_fields_in_the_final_batch(): void
    {
        $this->events->dispatch(new Login('web', $this->user, false));
        $this->events->dispatch(new Failed('web', null, ['email' => 'secret-email', 'password' => 'secret-password']));
        $this->events->dispatch(new Failed('web', $this->user, ['password' => 'secret-password']));
        $this->events->dispatch(new Lockout($this->request));
        $this->events->dispatch(new PasswordReset($this->user));
        $this->events->dispatch(new OtherDeviceLogout('web', $this->user));
        $this->events->dispatch('Laravel\Fortify\Events\TwoFactorAuthenticationFailed', [(object) ['user' => $this->user]]);
        $this->events->dispatch('Spatie\Permission\Events\RoleAttached', [(object) ['model' => $this->user]]);
        $this->events->dispatch(new RequestHandled($this->request, (new Response('', 403))->withException(new AuthorizationException)));
        $this->events->dispatch(new RequestHandled($this->request, new Response('', 429)));
        $this->core->securityEvent('upload.suspicious');
        $this->core->securityEvent('response.sensitive_data');

        $batch = $this->ingest->buffer->pullRaw();
        self::assertStringNotContainsString('secret-', json_encode($batch, JSON_THROW_ON_ERROR));
        $rows = (new ReflectionMethod(HttpIngest::class, 'prepare'))->invoke($this->ingest, $batch);
        self::assertSame(['auth.login_success', 'auth.login_failed', 'auth.login_failed', 'auth.lockout',
            'auth.password_reset', 'session.invalidated', 'auth.mfa_failed', 'user.permission_changed',
            'authorization.denied', 'api.rate_limited', 'upload.suspicious', 'response.sensitive_data'], array_column($rows, 'security_event'));
        foreach ($rows as $row) {
            self::assertSame('security-event', $row['t']);
            self::assertSame(str_repeat('a', 32), $row['trace_id']);
            self::assertSame('192.0.2.41', $row['ip']);
            self::assertArrayNotHasKey('headers', $row);
            self::assertArrayNotHasKey('payload', $row);
        }
        self::assertArrayNotHasKey('subject_key', $rows[1]);
        self::assertSame(hash_hmac('sha256', 'laraowl:security:subject:secret-identifier', 'secret-project-token'), $rows[0]['subject_key']);
        self::assertSame($rows[0]['subject_key'], $rows[2]['subject_key']);
        self::assertStringNotContainsString('secret-', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function test_normal_navigation_redirects_and_denied_ui_checks_do_not_infer_failed_login(): void
    {
        foreach ([200, 302, 401, 403, 404, 422] as $code) {
            $this->events->dispatch(new RequestHandled($this->request, new Response('', $code)));
        }
        $this->events->dispatch('Illuminate\Auth\Access\Events\GateEvaluated', [(object) ['result' => false]]);
        $this->core->securityEvent('unknown');
        $this->core->config['enabled'] = false;
        $this->core->securityEvent('auth.login_success');
        self::assertSame([], $this->ingest->buffer->pullRaw());
    }

    public function test_privacy_and_token_rotation_are_honored_and_capture_can_be_disabled(): void
    {
        $login = new Login('web', $this->user, false);
        $this->events->dispatch($login);
        config(['laraowl.token' => 'other']);
        $this->events->dispatch($login);
        $old = $this->ingest->buffer->pullRaw();
        self::assertNotSame($old[0]['subject_key'], $old[1]['subject_key']);
        foreach ([['capture_user' => false], ['capture_user_id' => false], ['hash_user_id' => true]] as $options) {
            config(['laraowl.privacy' => $options + ['capture_ip' => false]]);
            $this->events->dispatch($login);
            $r = $this->ingest->buffer->pullRaw()[0];
            self::assertArrayNotHasKey('subject_key', $r);
            self::assertArrayNotHasKey('ip', $r);
            $replay = (new ReflectionMethod(HttpIngest::class, 'prepare'))->invoke($this->ingest, $old);
            self::assertArrayNotHasKey('subject_key', $replay[0]);
            self::assertArrayNotHasKey('ip', $replay[0]);
        }
        config(['laraowl.privacy.capture_security_events' => false]);
        $this->events->dispatch($login);
        self::assertSame([], $this->ingest->buffer->pullRaw());
        self::assertSame([], (new ReflectionMethod(HttpIngest::class, 'prepare'))->invoke($this->ingest, $old));
    }

    public function test_sensor_errors_never_interrupt_the_authentication_flow(): void
    {
        $user = $this->createStub(Authenticatable::class);
        $user->method('getAuthIdentifier')->willThrowException(new RuntimeException('secret'));
        $this->events->dispatch(new Login('web', $user, false));
        self::assertSame([], $this->ingest->buffer->pullRaw());
    }
}
