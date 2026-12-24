<?php

namespace Laraowl\Client;

use Throwable;

use function array_shift;
use function clearstatcache;
use function count;
use function ctype_digit;
use function dirname;
use function filemtime;
use function hash;
use function is_file;
use function is_link;
use function is_writable;
use function max;
use function min;
use function storage_path;
use function time;
use function touch;

/** Share a short pause across workers without depending on an instrumented cache or database. */
final class DeliveryPause
{
    /** @var array<string,int> */
    private static array $until = [];

    private static function file(string $key): ?string
    {
        try {
            return storage_path('framework/cache/owl-'.$key.'.pause');
        } catch (Throwable) {
            return null;
        }
    }

    /** @phpstan-impure Reads the current clock and other workers’ pauses. */
    public static function active(string $endpoint, string $token): bool
    {
        $key = hash('sha256', $endpoint."\0".$token);
        $now = time();
        if ((self::$until[$key] ?? 0) > $now) {
            return true;
        }
        unset(self::$until[$key]);
        try {
            $file = self::file($key);
            if ($file === null) {
                return false;
            }
            clearstatcache(true, $file);
            $end = is_file($file) ? filemtime($file) : false;

            return $end !== false && $end > $now && $end <= $now + 900;
        } catch (Throwable) {
            return false;
        }
    }

    public static function start(string $endpoint, string $token, string $retryAfter): void
    {
        $seconds = ctype_digit($retryAfter) ? max(30, min(900, (int) $retryAfter)) : 300;
        $key = hash('sha256', $endpoint."\0".$token);
        if (count(self::$until) >= 128) {
            array_shift(self::$until);
        }
        $end = self::$until[$key] = time() + $seconds;
        try {
            $file = self::file($key);
            if ($file !== null && is_writable(dirname($file)) && ! is_link($file)) {
                @touch($file, $end);
            }
        } catch (Throwable) {
            // Read-only deployments retain the process-local pause.
        }
    }
}
