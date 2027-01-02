<?php

namespace Laraowl\Client\Console;

use Illuminate\Console\Command;
use Laraowl\Client\AutoDelivery;
use RuntimeException;
use Throwable;

use function config;
use function extension_loaded;
use function is_int;
use function is_string;
use function json_encode;
use function storage_path;
use function str_replace;
use function ucfirst;

final class DoctorCommand extends Command
{
    protected $signature = 'laraowl:doctor {--json : Print the local delivery report as JSON}';

    protected $description = 'Inspect local LaraOwl delivery without sending records';

    public function handle(): int
    {
        try {
            $report = $this->report();
            if ($this->option('json')) {
                $this->line(json_encode($report, JSON_THROW_ON_ERROR));
            } else {
                foreach ($report as $key => $value) {
                    $this->line(ucfirst(str_replace('_', ' ', $key)).': '.($value ?? 'n/a'));
                }
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error($this->option('json') ? '{"error":"outbox_unavailable"}' : 'Cannot read the local outbox. Check configuration, permissions and PDO SQLite.');

            return self::FAILURE;
        }
    }

    /** @return array<string,int|string|null> */
    private function report(): array
    {
        if (! config('laraowl.enabled', true)) {
            return ['mode' => 'disabled'];
        }
        if (config('laraowl.queue.connection')) {
            return ['mode' => 'queue'];
        }
        if (! config('laraowl.ingest.async', true)) {
            return ['mode' => 'direct'];
        }
        $base = config('laraowl.ingest.spool') ?: storage_path('framework/laraowl');
        $endpoint = config('laraowl.server_url') ?? 'https://app.laraowl.com';
        $token = config('laraowl.token');
        $limit = config('laraowl.ingest.max_bytes');
        if (! is_string($base) || ! is_string($endpoint) || ! is_string($token) || $token === '' || ! extension_loaded('pdo_sqlite')) {
            throw new RuntimeException;
        }

        return ['mode' => 'automatic', 'max_bytes' => AutoDelivery::byteLimit(is_int($limit) ? $limit : 0)] + AutoDelivery::status($base, $endpoint, $token);
    }
}
