<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\TelemetryPrivacy;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function json_encode;

final class PrivacyDefaultsTest extends TestCase
{
    public function test_activity_privacy_before_delivery(): void
    {
        $privacy = new TelemetryPrivacy;
        $cache = ['t' => 'cache-event', 'key' => 'orders:42', 'server' => 'web', 'worker_id' => '7', 'execution_id' => 'a'];
        self::assertSame($cache, $privacy->diagnostics($cache, []));
        self::assertSame(['t' => 'cache-event', 'key' => '[REDACTED]'], $privacy->diagnostics($cache, [
            'capture_cache_keys' => false, 'capture_server' => false, 'capture_execution_ids' => false,
        ]));
        self::assertSame('[REDACTED]', $privacy->diagnostics(['t' => 'cache-event', 'key' => 'session:private'], [])['key']);
        self::assertSame(['t' => 'query', 'sql' => '[REDACTED]'], $privacy->diagnostics([
            't' => 'query', 'sql' => 'select ?', 'bindings' => ['private'],
        ], ['capture_sql' => false]));
    }

    public function test_capture_defaults_exclude_only_source_code(): void
    {
        $options = (require __DIR__.'/../../config/laraowl.php')['privacy'];
        foreach (['stack', 'exception_messages', 'log_messages', 'user', 'ip', 'context', 'query_string', 'headers', 'payload'] as $name) {
            self::assertTrue($options['capture_'.$name], $name);
        }
        self::assertFalse($options['capture_source_code']);

        $privacy = new TelemetryPrivacy;
        $error = ['t' => 'exception', 'message' => 'Stock unavailable', 'trace' => [['line' => 4, 'code' => [4 => 'private source']]]];
        $result = $privacy->diagnostics($error, $options);
        self::assertSame('Stock unavailable', $result['message']);
        self::assertSame(4, $result['trace'][0]['line']);
        self::assertArrayNotHasKey('code', $result['trace'][0]);
        $options['capture_stack'] = $options['capture_exception_messages'] = false;
        $result = $privacy->diagnostics($error, $options);
        self::assertArrayNotHasKey('trace', $result);
        self::assertSame('[redacted]', $result['message']);
    }

    public function test_user_identity_is_filtered_before_delivery(): void
    {
        $privacy = new TelemetryPrivacy;
        $profile = ['t' => 'user', 'id' => '42', 'name' => 'Ada', 'username' => 'ada@example.test'];
        $request = ['t' => 'request', 'user' => '42'];
        self::assertSame($profile, $privacy->diagnostics($profile, []));
        self::assertArrayNotHasKey('username', $privacy->diagnostics($profile, ['capture_user_email' => false]));
        self::assertArrayNotHasKey('name', $privacy->diagnostics($profile, ['capture_user_name' => false]));
        foreach ([['capture_user' => false], ['capture_user_id' => false], ['hash_user_id' => true]] as $policy) {
            self::assertSame(['t' => 'user'], $privacy->diagnostics($profile, $policy));
            self::assertArrayNotHasKey('user', $privacy->diagnostics($request, $policy));
        }
        $policy = ['hash_user_id' => true, 'user_hash_key' => 'fixture'];
        $masked = $privacy->diagnostics($profile, $policy);
        self::assertSame(['t', 'id'], array_keys($masked));
        self::assertSame($masked, $privacy->diagnostics($masked, $policy));
        self::assertSame($masked['id'], $privacy->diagnostics($request, $policy)['user']);
        self::assertNotSame('42', $masked['id']);
    }

    public function test_nested_payment_and_login_secrets(): void
    {
        $privacy = new TelemetryPrivacy;
        $data = $privacy->clean([
            'context' => json_encode(['payment' => ['card_number' => '4111111111111111', 'cvv' => 765, 'cvc' => 765], 'otp' => 987654, 'pin' => 765, 'mfa_code' => 987654]),
            'message' => 'payment 4111 1111 1111 1111 cvv=765 otp:987654 passphrase=CANARY',
            'extra' => ['password' => 'CANARY', 'cookie' => 'CANARY', 'Authorization' => 'Bearer CANARY'],
            'url' => '/checkout?cvv=765&page=2',
            'label' => 'shopping cart pinned cardinality',
            'body' => '{"pan":"4111111111111111","passphrase":"CANARY"}',
            'note' => 'input {"password":"CANARY"}',
        ]);
        foreach (['4111', '765', '987654', 'CANARY'] as $needle) {
            self::assertStringNotContainsString($needle, (string) json_encode($data));
        }
        $request = $privacy->diagnostics([
            't' => 'request',
            'payload' => ['page' => 2, 'pin' => 765, 'cvc' => 765, 'otp' => 987654, 'mfa_code' => 987654],
        ], ['payload_fields' => ['page', 'pin', 'cvc', 'otp', 'mfa_code']]);
        self::assertSame(['page' => 2], $request['payload']);
        self::assertSame('payment [REDACTED]', $privacy->clean(['message' => 'payment 4111 1111 1111 1111'])['message']);
        self::assertStringContainsString('page=2', $data['url']);
        self::assertSame('shopping cart pinned cardinality', $data['label']);
    }

    public function test_custom_properties_are_filtered(): void
    {
        $props = ['currency' => 'USD', 'card_number' => 'example', 'cvv' => 123, 'otp' => '123456', 'passphrase' => 'example', 'nested' => ['other' => 4242424242424242]];
        $clean = (new TelemetryPrivacy)->clean([['t' => 'custom-event', 'properties' => $props]]);
        $expected = ['currency' => 'USD', 'card_number' => '[REDACTED]', 'cvv' => '[REDACTED]', 'otp' => '[REDACTED]', 'passphrase' => '[REDACTED]', 'nested' => ['other' => '[REDACTED]']];
        self::assertSame($expected, $clean[0]['properties']);
    }

    public function test_private_aliases_and_prefixed_account_ids(): void
    {
        $privacy = new TelemetryPrivacy;
        $fields = ['cardCvv', 'loginOtp', 'otp_code', 'verificationCode', 'verification-code', 'one_time_code'];
        foreach ($fields as $key) {
            self::assertSame('[REDACTED]', $privacy->clean(['properties' => [$key => 'sample']])['properties'][$key]);
        }
        self::assertSame('/callback?code=[REDACTED]&%73ignature=[REDACTED]&otp_code=[REDACTED]&page=2',
            $privacy->clean(['url' => '/callback?code=sample&%73ignature=sample&otp_code=sample&page=2'])['url']);
        $policy = ['hash_user_id' => true, 'user_hash_key' => 'fixture'];
        foreach (['guest_member_1', 'guest_abcdef123456'] as $id) {
            $masked = $privacy->diagnostics(['t' => 'user', 'id' => $id], $policy);
            self::assertNotSame($id, $masked['id']);
            self::assertSame($masked['id'], $privacy->diagnostics(['t' => 'request', 'user' => $id], $policy)['user']);
            self::assertSame($masked, $privacy->diagnostics($masked, $policy));
        }
    }
}
