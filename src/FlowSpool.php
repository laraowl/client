<?php

namespace Laraowl\Client;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

use function array_flip;
use function array_intersect_key;
use function bin2hex;
use function hash;
use function in_array;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function min;
use function preg_match;
use function random_bytes;
use function time;

/** Optional application-owned SQLite file. One file per project and environment. */
final class FlowSpool
{
    private PDO $db;

    public function __construct(string $path, private int $limit = 10000)
    {
        if ($path === '' || $limit < 1) {
            throw new InvalidArgumentException('Configure a dedicated spool file and positive capacity.');
        }
        $this->db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=100');
        $this->db->exec('CREATE TABLE IF NOT EXISTS pending (id INTEGER PRIMARY KEY AUTOINCREMENT, identity TEXT UNIQUE, body TEXT, attempts INTEGER DEFAULT 0, available INTEGER, lease TEXT)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS pending_ready ON pending(available)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS stats (name TEXT PRIMARY KEY, count INTEGER NOT NULL)');
    }

    private function increment(string $stat): void
    {
        $this->db->prepare('INSERT INTO stats VALUES (?,1) ON CONFLICT(name) DO UPDATE SET count=count+1')->execute([$stat]);
    }

    /**
     * Call after a business transition with a stable event ID. No calls to the network.
     *
     * @param  array<string, mixed>  $event
     */
    public function append(array $event): bool
    {
        try {
            $data = array_intersect_key($event, array_flip(['run_id', 'event_id', 'service', 'step', 'attempt', 'trace_id', 'environment', 'release', 'occurred_ms']));
            foreach (['event_id', 'run_id', 'service', 'step', 'environment', 'occurred_ms'] as $key) {
                if (! isset($data[$key])) {
                    throw new InvalidArgumentException;
                }
            }
            foreach ($data as $value) {
                if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', (string) $value)) {
                    throw new InvalidArgumentException;
                }
            }
            ksort($data);
            $body = json_encode(['definition' => 'fulfilment', 'version' => 1] + $data, JSON_THROW_ON_ERROR);
            $id = hash('sha256', json_encode([$data['environment'], $data['run_id'], $data['event_id']], JSON_THROW_ON_ERROR));
            $write = $this->db->prepare('INSERT OR IGNORE INTO pending(identity,body,available) SELECT ?,?,? WHERE (SELECT COUNT(*) FROM pending) < ?');
            $write->bindValue(1, $id);
            $write->bindValue(2, $body);
            $write->bindValue(3, time(), PDO::PARAM_INT);
            $write->bindValue(4, $this->limit, PDO::PARAM_INT);
            $write->execute();
            if ($write->rowCount() === 1) {
                return true;
            }
            $existing = $this->db->prepare('SELECT body FROM pending WHERE identity=?');
            $existing->execute([$id]);
            if ($existing->fetchColumn() === $body) {
                return true;
            }
        } catch (Throwable) {
            // A monitoring failure must not interrupt business processing.
        }
        try {
            $this->increment('lost');
        } catch (Throwable) {
        }

        return false;
    }

    /** @param callable(string):int $send */
    public function drain(callable $send, int $limit = 100): int
    {
        $delivered = 0;
        for ($i = 0; $i < $limit; $i++) {
            $now = time();
            $read = $this->db->prepare('SELECT id,body,attempts FROM pending WHERE available<=? ORDER BY available,id LIMIT 1');
            $read->execute([$now]);
            /** @var array{id:int,body:string,attempts:int}|false $row */
            $row = $read->fetch(PDO::FETCH_ASSOC);
            $read->closeCursor();
            if (! $row) {
                break;
            }
            $lease = bin2hex(random_bytes(12));
            $claim = $this->db->prepare('UPDATE pending SET available=?,lease=? WHERE id=? AND available<=?');
            $claim->execute([$now + 60, $lease, $row['id'], $now]);
            if (! $claim->rowCount()) {
                continue;
            }
            try {
                $status = $send($row['body']);
            } catch (Throwable) {
                $status = 0;
            }
            if ($status >= 200 && $status < 300) {
                $this->db->prepare('DELETE FROM pending WHERE id=? AND lease=?')->execute([$row['id'], $lease]);
                $delivered++;

                continue;
            }
            if ($status === 403) {
                // Keep the original identity and retry budget until the project can receive telemetry.
                $this->db->prepare('UPDATE pending SET available=?,lease=NULL WHERE id=? AND lease=?')
                    ->execute([$now, $row['id'], $lease]);
                break;
            }
            $n = $row['attempts'] + 1;
            $retry = $n < 8 && ($status >= 500 || in_array($status, [0, 404, 408, 429], true));
            $this->db->prepare('UPDATE pending SET available=?,lease=NULL,attempts=? WHERE id=? AND lease=?')
                ->execute([$retry ? $now + min(300, 5 * 2 ** $n) : null, $n, $row['id'], $lease]);
            $this->increment($retry ? 'retried' : 'rejected');
        }

        return $delivered;
    }

    public function retryQuarantined(): int
    {
        $retry = $this->db->prepare('UPDATE pending SET attempts=0,available=? WHERE available IS NULL');
        $retry->execute([time()]);

        return $retry->rowCount();
    }

    private function query(string $sql): PDOStatement
    {
        return $this->db->query($sql) ?: throw new RuntimeException('Unable to read flow spool.');
    }

    /** @return array<string,int> */
    public function stats(): array
    {
        /** @var array<string,int> $stats */
        $stats = $this->query('SELECT name,count FROM stats')->fetchAll(PDO::FETCH_KEY_PAIR);
        $stats['pending'] = (int) $this->query('SELECT count(*) FROM pending WHERE available IS NOT NULL')->fetchColumn();
        $stats['quarantined'] = (int) $this->query('SELECT count(*) FROM pending WHERE available IS NULL')->fetchColumn();

        return $stats + ['lost' => 0, 'retried' => 0, 'rejected' => 0];
    }
}
