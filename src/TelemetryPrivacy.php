<?php

namespace Laraowl\Client;

use stdClass;

use function abs;
use function array_flip;
use function array_intersect_key;
use function array_slice;
use function basename;
use function explode;
use function hash_hmac;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_replace;
use function strlen;
use function strpbrk;
use function strtolower;
use function substr;
use function trim;
use function urldecode;

final class TelemetryPrivacy
{
    private const MASK = '[REDACTED]';

    /** @var array<string,true> */
    private array $keys = [];

    /** @param iterable<mixed> $additional */
    public function __construct(iterable $additional = [])
    {
        foreach ($additional as $key) {
            if (is_string($key) && trim($key) !== '') {
                $this->keys[$this->canonical($key)] = true;
            }
        }
    }

    /**
     * Filter resolved records before queueing and before direct transmission.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function diagnostics(array $record, array $options): array
    {
        if (! ($options['capture_server'] ?? true)) {
            unset($record['server']);
        }
        if (! ($options['capture_execution_ids'] ?? true)) {
            unset($record['execution_id'], $record['worker_id']);
        }
        if (in_array($record['t'] ?? '', ['cache-event', 'cache'], true)) {
            $cacheKey = $record['key'] ?? null;
            if (! ($options['capture_cache_keys'] ?? true) || $this->sensitive('cachekey') || ! is_string($cacheKey)
                || preg_match('~password|passwd|bearer|session|token|secret|api[_-]?key|authorization|cookie|signature|owl_ing_|@|[a-z0-9_-]{40,}~i', $cacheKey)) {
                $record['key'] = self::MASK;
            }
        }
        if (($record['t'] ?? '') === 'query' && ! ($options['capture_sql'] ?? true)) {
            $record['sql'] = self::MASK;
            unset($record['bindings']);
        }
        if (! ($options['capture_headers'] ?? true)) {
            unset($record['headers'], $record['response_headers']);
        } else {
            foreach (['headers', 'response_headers'] as $key) {
                if (! isset($record[$key])) {
                    continue;
                }
                $raw = is_string($record[$key]) ? json_decode($record[$key], true) : $record[$key];
                $headers = [];
                foreach (is_array($raw) ? $raw : [] as $name => $value) {
                    $name = strtolower((string) $name);
                    $value = is_array($value) ? ($value[0] ?? null) : $value;
                    if (in_array($name, ['accept', 'content-type', 'content-length', 'accept-encoding', 'content-encoding'], true)
                        && is_string($value) && strlen($value) <= 256 && ! strpbrk($value, "\r\n")) {
                        $headers[$name] = [trim(explode(';', $value, 2)[0])];
                    }
                }
                $record[$key] = $headers;
            }
        }
        if (! ($options['capture_exception_messages'] ?? true)) {
            unset($record['exception_preview']);
        }
        if (! ($options['capture_context'] ?? true)) {
            unset($record['context'], $record['extra']);
        }
        $profile = ($record['t'] ?? '') === 'user';
        $hash = (bool) ($options['hash_user_id'] ?? false);
        $key = $options['user_hash_key'] ?? null;
        $enabled = ($options['capture_user'] ?? true) && ($options['capture_user_id'] ?? true)
            && (! $hash || (is_string($key) && trim($key) !== ''));
        if (! $enabled) {
            unset($record['user'], $record['user_id'], $record['subject_key']);
            if ($profile) {
                unset($record['id']);
            }
        }
        if ($profile && (! $enabled || $hash || ! ($options['capture_user_name'] ?? true))) {
            unset($record['name']);
        }
        if ($profile && (! $enabled || $hash || ! ($options['capture_user_email'] ?? true) || $this->sensitive('email'))) {
            unset($record['username'], $record['email']);
        }
        foreach ($profile ? ['id'] : ['user', 'user_id'] as $field) {
            if (! isset($record[$field])) {
                continue;
            }
            $id = $record[$field];
            if (is_array($id)) {
                $id = $id['id'] ?? null;
            }
            if (! is_string($id) && ! is_int($id)) {
                unset($record[$field]);

                continue;
            }
            $id = (string) $id;
            // Automatic delivery and queued retries prepare the same records again.
            if ($hash && is_string($key) && $id !== ''
                && ! preg_match('/^h_[a-f0-9]{62}$/D', $id)) {
                $id = 'h_'.substr(hash_hmac('sha256', $id, $key), 0, 62);
            }
            $record[$field] = is_array($record[$field]) ? ['id' => $id] : $id;
        }
        if (! ($options['capture_ip'] ?? true)) {
            unset($record['ip']);
        }
        if (! ($options['capture_query_string'] ?? true) && is_string($record['url'] ?? null)) {
            $record['url'] = explode('?', $record['url'], 2)[0];
        }
        $type = $record['t'] ?? '';
        if (! in_array($type, ['exception', 'request', 'log'], true)) {
            return $record;
        }
        if ($type !== 'request' || ($options['capture_payload'] ?? true)) {
            $record['diagnostics_version'] = 1;
        }
        if ($type === 'exception') {
            if (! ($options['capture_stack'] ?? true)) {
                unset($record['trace'], $record['stack'], $record['file'], $record['line']);
            } else {
                foreach (['trace', 'stack'] as $key) {
                    if (! isset($record[$key])) {
                        continue;
                    }
                    $frames = is_string($record[$key]) ? json_decode($record[$key], true) : $record[$key];
                    $safe = [];
                    foreach (is_array($frames) ? array_slice($frames, 0, 64) : [] as $frame) {
                        if (! is_array($frame)) {
                            continue;
                        }
                        $entry = array_intersect_key($frame, array_flip(['file', 'line', 'vendor']));
                        if (is_string($entry['file'] ?? null) && preg_match('~^(?:/|[a-z]:[\\\\/])~i', $entry['file'])) {
                            $entry['file'] = basename(str_replace('\\', '/', $entry['file']));
                        }
                        $entry['source'] = explode('(', (string) ($frame['source'] ?? ''), 2)[0];
                        if (! empty($options['capture_source_code']) && isset($frame['code'])) {
                            $entry['code'] = $frame['code'];
                        }
                        $safe[] = $entry;
                    }
                    $record[$key] = $safe;
                }
            }
            if (is_string($record['file'] ?? null) && preg_match('~^(?:/|[a-z]:[\\\\/])~i', $record['file'])) {
                $record['file'] = basename(str_replace('\\', '/', $record['file']));
            }
            if (! ($options['capture_exception_messages'] ?? true)) {
                $record['message'] = '[redacted]';
            }
        }
        if ($type === 'log' && ! ($options['capture_log_messages'] ?? true)) {
            $record['message'] = '[redacted]';
            unset($record['context'], $record['extra']);
        }
        if (isset($record['payload'])) {
            $data = is_string($record['payload']) ? json_decode($record['payload'], true) : $record['payload'];
            unset($record['payload']);
            if (($options['capture_payload'] ?? true) && is_array($data)) {
                $fields = $options['payload_fields'] ?? [];
                $payload = [];
                foreach (is_array($fields) ? array_slice($fields, 0, 16) : [] as $field) {
                    if (! is_string($field)) {
                        continue;
                    }
                    $value = $data[$field] ?? null;
                    if (preg_match('/^[a-z][a-z0-9_]{0,39}$/iD', $field) && ! $this->sensitive($this->canonical($field))
                        && ! preg_match('/email|phone|card|credit|pin$|cvv|otp|session|credential|signature/i', $field)
                        && (is_bool($value) || (is_int($value) && abs($value) < 1000000000))) {
                        $payload[$field] = $value;
                    }
                }
                if ($payload !== []) {
                    $record['payload'] = $payload;
                }
            }
        }

        return $record;
    }

    private function canonical(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
    }

    private function sensitive(string $key): bool
    {
        return isset($this->keys[$key]) || in_array($key, ['pan', 'card'], true) || (bool) preg_match('/(?:password|passwordconfirmation|passwd|passphrase|authorization|cookie|cookies|token|apikey|secret|privatekey|phpauthpw|sessionid|webhookurl|cardnumber|creditcard|cardpan|cvv2?|cvc2?|otp|otpcode|otpvalue|verificationcode|onetimecode|onetimepassword|securitycode|recoverycode|passcode|mfacode|twofactorcode|pin|pincode)$/D', $key);
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<array-key,mixed>
     */
    public function clean(array $data, int $depth = 0, bool $properties = false): array
    {
        foreach ($data as $key => $value) {
            $field = is_string($key) ? $this->canonical($key) : '';
            $custom = $properties || $field === 'properties';
            if ($depth > 48 || $this->sensitive($field)
                || ($custom && is_scalar($value) && preg_match('/(?<![a-z0-9])(?:[0-9][ -]?){12,18}[0-9](?![a-z0-9])/i', (string) $value))) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->clean($value, $depth + 1, $custom);
            } elseif ($value instanceof stdClass) {
                $data[$key] = (object) $this->clean((array) $value, $depth + 1, $custom);
            } elseif (is_string($value)) {
                $data[$key] = $this->text($field, $value, $depth);
            }
        }

        return $data;
    }

    private function text(string $field, string $value, int $depth): string
    {
        // Native sensors encode these structures inside the outer JSON record.
        if (in_array($field, ['headers', 'payload', 'context', 'extra', 'trace', 'body', 'attributes', 'properties'], true)
            && preg_match('/^\s*[\[{]/', $value)) {
            $decoded = json_decode($value, false, 48);
            if (! is_array($decoded) && ! $decoded instanceof stdClass) {
                return self::MASK;
            }

            $clean = $this->clean((array) $decoded, $depth + 1, $field === 'properties');

            return (string) json_encode($decoded instanceof stdClass ? (object) $clean : $clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        if (str_contains($value, '://')) {
            $value = preg_replace('~(https?://)[^/?#\s@]+@~i', '$1', $value) ?? self::MASK;
        }
        if (str_contains($value, '=')) {
            $value = preg_replace_callback('~([?&;])([^&;=#\s]+)=([^&;#\s]*)~', function (array $parts): string {
                $key = $this->canonical(urldecode($parts[2]));

                return $this->sensitive($key) || in_array($key, ['code', 'auth', 'key', 'signature', 'xamzsignature', 'xgoogsignature', 'sig'], true) ? $parts[1].$parts[2].'='.self::MASK : $parts[0];
            }, $value) ?? self::MASK;
        }

        if (in_array($field, ['message', 'exceptionpreview', 'key', 'body', 'url', 'description', 'note', 'value'], true) && strlen($value) >= 13) {
            $value = preg_replace('/(?<![a-z0-9])(?:[0-9][ -]?){12,18}[0-9](?![a-z0-9])/i', self::MASK, $value) ?? self::MASK;
        }
        if (in_array($field, ['message', 'exceptionpreview', 'key', 'body', 'description', 'note', 'value'], true)
            && preg_match('/\b(?:password|passwd|api[_ -]?key|secret|(?:access[_ -]?|refresh[_ -]?)?token|cookie|authorization|pan|card[_ -]?number|credit[_ -]?card|cvv2?|cvc2?|otp|pin|passcode|mfa[_ -]?code|two[_ -]?factor[_ -]?code|passphrase)\b["\x27]?\s*[:=]/i', $value)) {
            return self::MASK;
        }

        return preg_replace([
            '/\bBearer\s+[^\s,;]+/i',
            '/owl_ing_[A-Za-z0-9]{48}/',
            '/\b((?:password|passwd|secret|api[_-]?key|(?:access[_-]?|refresh[_-]?)?token)\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)/i',
        ], ['Bearer '.self::MASK, self::MASK, '$1'.self::MASK], $value) ?? self::MASK;
    }
}
