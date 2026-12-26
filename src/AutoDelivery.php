<?php

namespace Laraowl\Client;

use CurlMultiHandle;
use PDO;
use Throwable;

use function array_column;
use function bin2hex;
use function count;
use function ctype_digit;
use function curl_getinfo;
use function curl_init;
use function curl_multi_add_handle;
use function curl_multi_close;
use function curl_multi_exec;
use function curl_multi_info_read;
use function curl_multi_init;
use function curl_multi_remove_handle;
use function curl_multi_select;
use function curl_setopt_array;
use function end;
use function extension_loaded;
use function fclose;
use function fileperms;
use function flock;
use function fopen;
use function function_exists;
use function fwrite;
use function gzencode;
use function hash;
use function implode;
use function is_dir;
use function is_executable;
use function is_link;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function min;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rtrim;
use function spl_object_id;
use function stripos;
use function strlen;
use function strtotime;
use function substr;
use function time;
use function trim;
use function usleep;

/**
 * Short-lived sender shared by local PHP processes. SQLite is only a bounded
 * handoff for already sanitized JSON. Neither credentials nor PHP objects enter it.
 * The child uses its own PHP CLI and never boots the customer's Laravel app.
 */
final class AutoDelivery
{
    private const BATCH = 500;

    private const BYTES = 4194304;

    private static function open(string $dir): PDO
    {
        $db = new PDO('sqlite:'.$dir.'/outbox.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=250');
        $db->exec('PRAGMA synchronous=NORMAL');
        $db->exec('PRAGMA secure_delete=ON');
        $db->exec('CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, payload TEXT NOT NULL, bytes INTEGER NOT NULL, created REAL NOT NULL, batch TEXT, due REAL DEFAULT 0, attempts INTEGER DEFAULT 0)');

        $db->exec('CREATE TABLE IF NOT EXISTS counters (id INTEGER PRIMARY KEY, sent INTEGER DEFAULT 0, dropped INTEGER DEFAULT 0, requests INTEGER DEFAULT 0, gzip INTEGER DEFAULT 0, max_ms INTEGER DEFAULT 0, last_status INTEGER DEFAULT 0)');
        $db->exec('INSERT OR IGNORE INTO counters(id) VALUES(1)');

        return $db;
    }

    /** @param list<array<mixed>> $records */
    public static function enqueue(string $base, string $endpoint, string $token, float $timeout, int $capacity, bool $persist, array $records): bool
    {
        if (! $records) {
            return true;
        }
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR.'/php';
        if (! function_exists('proc_open') || ! is_executable('/bin/sh') || ! is_executable($php)
            || ! extension_loaded('pdo_sqlite') || ! extension_loaded('curl') || $base === ''
            || ! preg_match('~^https://[^\\s@?#]+$|^http://(?:localhost|127\.0\.0\.1|\[::1\])(?::\d+)?/?$~iD', $endpoint)
            || ! preg_match('/^\S{1,64}$/D', $token)) {
            return false;
        }

        try {
            $dir = rtrim($base, '/').'/php-'.hash('sha256', $endpoint."\0".$token);
            if ((! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) || is_link($dir) || (fileperms($dir) & 0077)) {
                return false;
            }
            $rows = [];
            $size = 0;
            foreach ($records as $record) {
                $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
                if (strlen($json) > self::BYTES || ($size += strlen($json)) > 16777216) {
                    return false;
                }
                $rows[] = $json;
            }
            $db = self::open($dir);
            $db->exec('BEGIN IMMEDIATE');
            $usage = $db->prepare('SELECT COUNT(*), COALESCE(SUM(bytes), 0) FROM events');
            $usage->execute();
            /** @var array{int,int} $totals */
            $totals = $usage->fetch(PDO::FETCH_NUM);
            $usage->closeCursor();
            if ($capacity < $totals[0] + count($rows) || $totals[1] + $size > 16777216) {
                // Avoid moving backpressure into request workers when the sender is full.
                $db->prepare('UPDATE counters SET dropped=dropped+?')->execute([count($rows)]);
                $rows = [];
            }
            $insert = $db->prepare('INSERT INTO events (payload,bytes,created) VALUES (?,?,?)');
            $now = microtime(true);
            foreach ($rows as $row) {
                $insert->execute([$row, strlen($row), $now]);
            }
            $lock = fopen($dir.'/sender.lock', 'c');
            if (! $lock || (flock($lock, LOCK_EX | LOCK_NB) && ! self::launch($php, $lock, [
                'dir' => $dir, 'url' => rtrim($endpoint, '/').'/api/records', 'token' => $token,
                'timeout' => $timeout, 'persist' => $persist,
            ]))) {
                $db->exec('ROLLBACK');

                return false;
            }
            $db->exec('COMMIT');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param resource $lock
     * @param array{dir:string,url:string,token:string,timeout:float,persist:bool} $settings */
    private static function launch(string $php, $lock, array $settings): bool
    {
        // Only the fixed executable and script paths appear in argv. FD 4 holds
        // the exclusive sender lock until the last process closes its copy.
        $process = proc_open(['/bin/sh', '-c', '"$@" <&3 3<&- &', 'laraowl', $php, __DIR__.'/send-batches.php'], [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
            3 => ['pipe', 'r'], 4 => $lock,
        ], $pipes);
        if (! is_resource($process)) {
            return false;
        }
        $json = json_encode($settings, JSON_THROW_ON_ERROR);
        $sent = fwrite($pipes[3], $json);
        fclose($pipes[3]);

        return proc_close($process) === 0 && $sent === strlen($json);
    }

    /** @param array{dir:string,url:string,token:string,timeout:float,persist:bool} $settings */
    public static function run(array $settings): void
    {
        $lock = fopen('php://fd/4', 'r+');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        $db = self::open($settings['dir']);
        $db->exec('PRAGMA busy_timeout=3000');
        $plain = false;
        $multi = curl_multi_init();
        while (true) {
            $db->exec('BEGIN IMMEDIATE');
            $now = microtime(true);
            $expired = $db->prepare('DELETE FROM events WHERE created < ?');
            $expired->execute([$now - ($settings['persist'] ? 86400 : 300)]);
            if ($expired->rowCount()) {
                $db->prepare('UPDATE counters SET dropped=dropped+?')->execute([$expired->rowCount()]);
            }
            $work = [];
            for ($i = 0; $i < 2; $i++) {
                $batch = self::claim($db, $now);
                if ($batch === null) {
                    break;
                }
                $work[] = $batch;
            }
            $pending = $db->prepare('SELECT 1 FROM events LIMIT 1');
            $pending->execute();
            $empty = ! $pending->fetchColumn();
            $pending->closeCursor();
            if (! $work && $empty) {
                // Producers acquire this same transaction before checking the lock.
                flock($lock, LOCK_UN);
                $db->exec('COMMIT');
                break;
            }
            $db->exec('COMMIT');
            if (! $work) {
                usleep(50000);

                continue;
            }
            self::transmit($db, $multi, $settings, $work, $plain);
        }
        curl_multi_close($multi);
    }

    /** @return array{string, string, int}|null */
    private static function claim(PDO $db, float $now): ?array
    {
        $ready = $db->prepare('SELECT batch FROM events WHERE batch IS NOT NULL AND due <= ? ORDER BY id LIMIT 1');
        $ready->execute([$now]);
        $id = $ready->fetchColumn();
        $ready->closeCursor();
        $id = is_string($id) ? $id : null;
        $read = $db->prepare('SELECT * FROM events WHERE batch IS ? ORDER BY id LIMIT '.self::BATCH);
        $read->execute([$id ?: null]);
        $rows = [];
        $bytes = 0;
        $full = false;
        while (true) {
            /** @var array{id:int,bytes:int,payload:string,created:float,attempts:int}|false $row */
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                break;
            }
            if ($rows && $bytes + $row['bytes'] > self::BYTES) {
                $full = true;
                break;
            }
            $bytes += $row['bytes'] + 1;
            $rows[] = $row;
        }
        $read->closeCursor();
        if (! $rows || (! $id && count($rows) < self::BATCH && ! $full && $now - $rows[0]['created'] < 1)) {
            return null;
        }
        if (! $id) {
            $hex = bin2hex(random_bytes(16));
            $id = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-8'.substr($hex, 17, 3).'-'.substr($hex, 20);
            $db->prepare('UPDATE events SET batch=? WHERE batch IS NULL AND id <= ?')->execute([$id, end($rows)['id']]);
        }
        $db->prepare('UPDATE events SET due=? WHERE batch=?')->execute([$now + 65, $id]);

        return [$id, '{"records":['.implode(',', array_column($rows, 'payload')).']}', (int) $rows[0]['attempts']];
    }

    /** @param array{dir:string,url:string,token:string,timeout:float,persist:bool} $settings
     * @param list<array{string,string,int}> $work */
    private static function transmit(PDO $db, CurlMultiHandle $multi, array $settings, array $work, bool &$plain): void
    {
        $handles = [];
        $delays = [];
        foreach ($work as [$id, $body, $attempt]) {
            $headers = ['Authorization: Bearer '.$settings['token'], 'Content-Type: application/json', 'Accept: application/json', 'Expect:', 'X-Laraowl-Batch-Id: '.$id];
            $gzip = ! $plain && strlen($body) >= 16384 && function_exists('gzencode') ? gzencode($body, 1) : false;
            if ($gzip !== false) {
                $headers[] = 'Content-Encoding: gzip';
            }
            $ch = curl_init($settings['url']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $gzip ?: $body,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT_MS => max(10, min(60000, (int) ($settings['timeout'] * 1000))),
                CURLOPT_WRITEFUNCTION => static fn ($handle, $chunk) => strlen($chunk),
                CURLOPT_HEADERFUNCTION => static function ($handle, $line) use (&$delays, $id) {
                    if (stripos($line, 'Retry-After:') === 0) {
                        $value = trim(substr($line, 12));
                        $delays[$id] = ctype_digit($value) ? (int) $value : max(0, (int) strtotime($value) - time());
                    }

                    return strlen($line);
                },
            ]);
            $handles[] = [$ch, $id, $attempt, $gzip !== false];
            curl_multi_add_handle($multi, $ch);
        }
        do {
            $result = curl_multi_exec($multi, $active);
            if ($active) {
                curl_multi_select($multi, 0.2);
            }
        } while ($active && $result === CURLM_OK);
        $results = [];
        while ($info = curl_multi_info_read($multi)) {
            $results[spl_object_id($info['handle'])] = $info['result'];
        }
        foreach ($handles as [$ch, $id, $attempt, $compressed]) {
            $code = ($results[spl_object_id($ch)] ?? null) === CURLE_OK ? curl_getinfo($ch, CURLINFO_RESPONSE_CODE) : 0;
            $elapsed = (int) (curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
            curl_multi_remove_handle($multi, $ch);
            $db->exec('BEGIN IMMEDIATE');
            $db->prepare('UPDATE counters SET requests=requests+1,gzip=gzip+?,last_status=?,max_ms=max(max_ms,CAST(? AS INTEGER))')->execute([(int) $compressed, $code, $elapsed]);
            if ($compressed && $code === 415) {
                $plain = true;
                $db->prepare('UPDATE events SET due=0 WHERE batch=?')->execute([$id]);
            } elseif (($code === 0 || $code === 408 || $code === 429 || $code >= 500) && $attempt + 1 < ($settings['persist'] ? 20 : 3) && ($delays[$id] ?? 0) <= 300) {
                $delay = $delays[$id] ?? min(60, 0.1 * (2 ** $attempt));
                $db->prepare('UPDATE events SET due=?,attempts=attempts+1 WHERE batch=?')->execute([microtime(true) + $delay, $id]);
            } else {
                $column = $code === 200 ? 'sent' : 'dropped';
                $db->prepare("UPDATE counters SET {$column}={$column}+(SELECT COUNT(*) FROM events WHERE batch=?)")->execute([$id]);
                $db->prepare('DELETE FROM events WHERE batch=?')->execute([$id]);
            }
            $db->exec('COMMIT');
        }
    }
}
