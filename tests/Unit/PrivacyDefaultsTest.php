<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\TelemetryPrivacy;
use PHPUnit\Framework\TestCase;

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
}
