<?php

namespace Laraowl\Client;

use stdClass;

use function abs;
use function array_flip;
use function array_intersect_key;
use function array_slice;
use function basename;
use function explode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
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
     * @param array<string, mixed> $record
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function diagnostics(array $record, array $options): array
    {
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
        if (! ($options['capture_user'] ?? true)) {
            unset($record['user'], $record['user_id']);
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
        return isset($this->keys[$key]) || (bool) preg_match('/(?:password|passwordconfirmation|passwd|passphrase|authorization|cookie|cookies|token|apikey|secret|privatekey|phpauthpw|sessionid|webhookurl)$/D', $key);
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<array-key,mixed>
     */
    public function clean(array $data, int $depth = 0): array
    {
        foreach ($data as $key => $value) {
            $field = is_string($key) ? $this->canonical($key) : '';
            if ($depth > 48 || $this->sensitive($field)) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->clean($value, $depth + 1);
            } elseif ($value instanceof stdClass) {
                $data[$key] = (object) $this->clean((array) $value, $depth + 1);
            } elseif (is_string($value)) {
                $data[$key] = $this->text($field, $value, $depth);
            }
        }

        return $data;
    }

    private function text(string $field, string $value, int $depth): string
    {
        // Native sensors encode these structures inside the outer JSON record.
        if (in_array($field, ['headers', 'payload', 'context', 'extra', 'trace', 'body', 'attributes'], true)
            && preg_match('/^\s*[\[{]/', $value)) {
            $decoded = json_decode($value, false, 48);
            if (! is_array($decoded) && ! $decoded instanceof stdClass) {
                return self::MASK;
            }

            $clean = $this->clean((array) $decoded, $depth + 1);

            return (string) json_encode($decoded instanceof stdClass ? (object) $clean : $clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        if (str_contains($value, '://')) {
            $value = preg_replace('~(https?://)[^/?#\s@]+@~i', '$1', $value) ?? self::MASK;
        }
        if (str_contains($value, '=')) {
            $value = preg_replace_callback('~([?&;])([^&;=#\s]+)=([^&;#\s]*)~', function (array $parts): string {
                $key = $this->canonical(urldecode($parts[2]));

                return $this->sensitive($key) ? $parts[1].$parts[2].'='.self::MASK : $parts[0];
            }, $value) ?? self::MASK;
        }

        return preg_replace([
            '/\bBearer\s+[^\s,;]+/i',
            '/\bowl_ing_[A-Za-z0-9]{48}\b/',
            '/\b((?:password|passwd|secret|api[_-]?key|(?:access[_-]?|refresh[_-]?)?token)\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)/i',
        ], ['Bearer '.self::MASK, self::MASK, '$1'.self::MASK], $value) ?? self::MASK;
    }
}
