<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\TelemetryPrivacy;
use PHPUnit\Framework\TestCase;

use function array_keys;

final class PrivacyDefaultsTest extends TestCase
{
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
}
