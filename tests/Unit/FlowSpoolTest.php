<?php

namespace Laraowl\Client\Tests\Unit;

use Laraowl\Client\FlowSpool;
use PHPUnit\Framework\TestCase;

use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class FlowSpoolTest extends TestCase
{
    public function test_spool_survives_restart_counts_loss_and_never_persists_unknown_fields(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'owl-');
        try {
            $spool = new FlowSpool($file, 1);
            $event = ['run_id' => 'r', 'event_id' => 'e', 'environment' => 'test', 'service' => 'laravel', 'step' => 'paid', 'occurred_ms' => 1700000000000, 'secret' => 'PRIVATE_SENTINEL'];
            self::assertTrue($spool->append($event));
            self::assertTrue($spool->append($event));
            self::assertFalse($spool->append(['event_id' => 'new'] + $event));
            self::assertFalse($spool->append(['step' => 'queued'] + $event));
            unset($spool);
            $reopened = new FlowSpool($file, 1);
            $body = '';
            self::assertSame(1, $reopened->drain(function ($v) use (&$body) {
                $body = $v;

                return 200;
            }));
            self::assertStringNotContainsString('PRIVATE_SENTINEL', $body);
            self::assertSame(2, $reopened->stats()['lost']);
            self::assertTrue($reopened->append($event));
            $reopened->drain(fn () => 422);
            self::assertSame(1, $reopened->stats()['quarantined']);
            self::assertSame(1, $reopened->retryQuarantined());
            self::assertSame(1, $reopened->drain(fn ($retry) => $retry === $body ? 200 : 409));
            self::assertSame(0, $reopened->stats()['quarantined']);
        } finally {
            unlink($file);
        }
    }

    public function test_transient_failures_delay_retries(): void
    {
        $spool = new FlowSpool(':memory:');
        $spool->append(['run_id' => 'r', 'event_id' => 'e', 'environment' => 'test', 'service' => 'laravel', 'step' => 'paid', 'occurred_ms' => 1700000000000]);
        $spool->drain(fn () => 503);
        self::assertSame(1, $spool->stats()['pending']);
        self::assertSame(1, $spool->stats()['retried']);
        self::assertSame(0, $spool->drain(fn () => 200));
    }
}
