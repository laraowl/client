<?php

namespace Laraowl\Client;

use function array_filter;
use function array_flip;
use function array_intersect_key;
use function filter_var;
use function in_array;
use function is_string;
use function preg_match;
use function strlen;

/** @internal */
final class SecurityEvent
{
    public static function supported(mixed $name): bool
    {
        return in_array($name, [
            'auth.login_success', 'auth.login_failed', 'auth.lockout', 'auth.password_reset', 'auth.mfa_failed',
            'authorization.denied', 'session.invalidated', 'user.permission_changed', 'api.rate_limited',
            'upload.suspicious', 'response.sensitive_data',
        ], true);
    }

    /**
     * Apply the same closed schema on initial delivery and deserialized retries.
     *
     * @param  array<mixed>  $record
     * @return array<mixed>
     */
    public static function project(array $record): array
    {
        $safe = array_filter(array_intersect_key($record, array_flip([
            't', 'v', 'security_event', 'timestamp', 'event_id', 'trace_id', 'span', 'execution_id',
            'runtime', 'service_name', 'environment', 'deploy', 'commit_sha', 'branch', 'subject_key', 'ip',
        ])), 'is_scalar');
        if (! is_string($safe['subject_key'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $safe['subject_key'])) {
            unset($safe['subject_key']);
        }
        if (! filter_var($safe['ip'] ?? null, FILTER_VALIDATE_IP)) {
            unset($safe['ip']);
        }

        // A queued record can contain metadata added outside the SDK.
        foreach (['service_name', 'environment', 'deploy', 'commit_sha', 'branch', 'execution_id'] as $key) {
            if (isset($safe[$key]) && (! is_string($safe[$key]) || strlen($safe[$key]) > 160
                || preg_match('~(?:owl_ing_|bearer |password[=:]|secret[=:]|token[=:]|private key|://|[\x00-\x1F@])~i', $safe[$key]))) {
                unset($safe[$key]);
            }
        }

        return $safe;
    }
}
