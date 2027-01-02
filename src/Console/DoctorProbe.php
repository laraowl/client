<?php

namespace Laraowl\Client\Console;

use Throwable;

use function curl_errno;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function extension_loaded;
use function filter_var;
use function is_array;
use function json_decode;
use function preg_match;
use function rtrim;
use function strlen;

/** @internal Only synthetic, empty envelopes reach the receiver. */
final class DoctorProbe
{
    public static function validOrigin(string $url): bool
    {
        // Automatic delivery appends /api/records. Reject ambiguous host and path syntax.
        if (preg_match('~^https://(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?(?:/[a-z0-9._/-]*)?$~iD', $url)) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }

        return (bool) preg_match('~^http://(?:localhost|127\\.0\\.0\\.1|\\[::1\\])(?::[0-9]{1,5})?/?$~iD', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** @return array<string,string|int> */
    public static function check(string $url, string $token): array
    {
        if (! self::validOrigin($url) || ! preg_match('/^[!-~]{1,64}$/D', $token)) {
            return ['credentials' => 'unverified', 'problem_probe' => 'Check the server origin and token before testing.'];
        }
        if (! extension_loaded('curl')) {
            return ['credentials' => 'unverified', 'problem_probe' => 'Enable PHP cURL for the connection test.'];
        }
        try {
            $body = '';
            $ch = curl_init(rtrim($url, '/').'/api/records');
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer '.$token, 'X-Laraowl-Batch-Id: doctor'],
                CURLOPT_POSTFIELDS => '{"records":[]}',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 4096) {
                        return 0;
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $result = ['http_status' => $code, 'latency_ms' => (int) (curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000)];
            $data = json_decode($body, true);
            if ($ok && $code === 422 && is_array($data) && ($data['message'] ?? null) === 'Invalid batch ID.') {
                return $result + ['credentials' => 'verified', 'next' => 'If the dashboard is empty, check the project, time range, intake limits and workers.'];
            }
            $fix = match (true) {
                $code === 401 => 'Check the project ingestion token and refresh cached config.',
                $code === 403 => 'Check project access, intake restrictions and the reverse proxy.',
                $code === 429 => 'Wait for the receiver rate limit to reset.',
                $code >= 500 => 'Check receiver health and proxy logs.',
                $code >= 300 && $code < 400 => 'Use the final HTTPS URL without redirects.',
                $code !== 0 => 'Check the server URL and receiver version. The response was not recognized.',
                default => match (curl_errno($ch)) {
                    6 => 'Check DNS resolution for the server.',
                    28 => 'Check network latency and firewall timeouts.',
                    35,60,77 => 'Check the TLS certificate, hostname and CA trust store.',
                    default => 'Check server reachability and firewall rules.',
                }
            };

            return $result + ['credentials' => $code === 401 ? 'rejected' : 'unverified', 'problem_probe' => $fix];
        } catch (Throwable) {
            return ['credentials' => 'unverified', 'problem_probe' => 'Check network connectivity and PHP cURL.'];
        }
    }
}
