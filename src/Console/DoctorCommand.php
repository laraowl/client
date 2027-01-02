<?php

namespace Laraowl\Client\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Foundation\Application;
use Laraowl\Client\AutoDelivery;
use Laraowl\Client\DeliveryPause;
use Throwable;

use function app;
use function assert;
use function config;
use function dirname;
use function extension_loaded;
use function file_exists;
use function function_exists;
use function is_dir;
use function is_executable;
use function is_finite;
use function is_int;
use function is_numeric;
use function is_string;
use function is_writable;
use function json_encode;
use function preg_match;
use function storage_path;
use function str_replace;
use function str_starts_with;
use function strtoupper;
use function ucfirst;

final class DoctorCommand extends Command
{
    protected $signature = 'laraowl:doctor {--test : Check authentication without submitting events} {--json : Print JSON} {--report : Print a shareable JSON report}';

    protected $description = 'Inspect local LaraOwl delivery without sending records';

    public function handle(): int
    {
        try {
            $report = $this->report();
            if ($this->option('json') || $this->option('report')) {
                $this->line(json_encode($report, JSON_THROW_ON_ERROR));
            } else {
                foreach ($report as $key => $value) {
                    $this->line(ucfirst(str_replace('_', ' ', $key)).': '.($value ?? 'n/a'));
                }
            }

            foreach ($report as $key => $_) {
                if (str_starts_with($key, 'problem_')) {
                    return self::FAILURE;
                }
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error(($this->option('json') || $this->option('report')) ? '{"error":"outbox_unavailable"}' : 'Cannot read the local outbox. Check configuration, permissions and PDO SQLite.');

            return self::FAILURE;
        }
    }

    /** @return array<string,int|string|null> */
    private function report(): array
    {

        $version = InstalledVersions::isInstalled('laraowl/client') ? InstalledVersions::getPrettyVersion('laraowl/client') : null;
        $report = ['sdk' => $version && preg_match('/^v?[0-9]+(?:\.[0-9]+){1,3}$/D', $version) ? $version : 'source', 'php' => PHP_VERSION, 'laravel' => Application::VERSION,
            'config_cached' => app()->configurationIsCached() ? 'yes' : 'no',
            'processing' => 'unverified', 'credentials' => 'not tested'];
        $endpoint = config('laraowl.server_url') ?? 'https://app.laraowl.com';
        $token = config('laraowl.token');
        if (! config('laraowl.enabled', true)) {
            return ['mode' => 'disabled', 'problem_enabled' => 'Set LARAOWL_ENABLED=true and refresh config.'] + $report;
        }
        foreach (['requests', 'exceptions', 'commands', 'tasks'] as $key) {
            $rate = config('laraowl.sampling.'.$key, 1);
            if (! is_numeric($rate) || ! is_finite((float) $rate) || $rate <= 0 || $rate > 1) {
                $report['warning_'.$key] = 'Check LARAOWL_SAMPLE_'.strtoupper($key).'. Use 1 to capture every eligible event.';
            } else {
                $report['sample_'.$key] = (string) (float) $rate;
            }
        }
        if (! is_string($endpoint) || ! DoctorProbe::validOrigin($endpoint)) {
            $report['problem_url'] = 'Set LARAOWL_SERVER_URL to an HTTPS URL or local loopback URL.';
        }
        if (! is_string($token) || $token === '0' || ! preg_match('/^[!-~]{1,64}$/D', $token)) {
            $report['problem_token'] = 'Set LARAOWL_TOKEN to the project ingestion key and refresh config.';
        }
        if (isset($report['problem_url']) || isset($report['problem_token'])) {
            return $report;
        }
        assert(is_string($endpoint) && is_string($token));
        if (DeliveryPause::active($endpoint, $token)) {
            $report['warning_paused'] = 'Delivery is paused. Check project access and retry after the pause.';
        }
        if ($this->option('test')) {
            $report = DoctorProbe::check($endpoint, $token) + $report;
        }
        $connection = config('laraowl.queue.connection');
        if ($connection) {
            if (! is_string($connection) || ! config('queue.connections.'.$connection)) {
                $report['problem_queue'] = 'Configure LARAOWL_QUEUE_CONNECTION in queue.php or unset it.';
            } else {
                $report['worker'] = 'Unverified. Check that a worker listens on the selected queue.';
            }

            return ['mode' => 'queue'] + $report;
        }
        if (! config('laraowl.ingest.async', true)) {
            return ['mode' => 'direct'] + $report;
        }
        $base = config('laraowl.ingest.spool') ?: storage_path('framework/laraowl');
        $limit = config('laraowl.ingest.max_bytes');
        $report = ['mode' => 'automatic', 'max_bytes' => AutoDelivery::byteLimit(is_int($limit) ? $limit : 0)] + $report;
        if (! extension_loaded('curl') || ! function_exists('proc_open') || ! is_executable('/bin/sh') || ! is_executable(PHP_BINARY)) {
            $report['warning_sender'] = 'Automatic delivery may fall back to direct HTTP. Check cURL, proc_open, shell and PHP CLI.';
        }
        if (! extension_loaded('pdo_sqlite') || ! is_string($base) || $base === '') {
            return $report + ['warning_outbox' => 'Enable PDO SQLite and configure private local storage for automatic delivery.'];
        }
        $parent = $base;
        while (! file_exists($parent) && dirname($parent) !== $parent) {
            $parent = dirname($parent);
        }
        if (! is_dir($parent) || ! is_writable($parent)) {
            $report['warning_storage'] = 'Allow the application user to write to the outbox directory.';
        }
        try {
            $state = AutoDelivery::status($base, $endpoint, $token);
            $capacity = config('laraowl.ingest.buffer_size');
            if ($state['bytes'] >= $report['max_bytes'] || $state['pending'] >= (is_int($capacity) && $capacity > 0 ? $capacity : 5000)) {
                $report['warning_capacity'] = 'Outbox full. Check network access and receiver health before increasing capacity.';
            }
            if ($state['cooldown_seconds'] > 0) {
                $report['warning_backoff'] = 'Wait for automatic retry and check the last HTTP status.';
            }
            if ($state['dropped'] > 0) {
                $report['warning_dropped'] = 'Historical drops detected. Check delivery limits, expiry and receiver responses.';
            }
            if ($state['oldest_seconds'] > 60) {
                $report['warning_backlog'] = 'Check the sender process and run again with --test.';
            }

            return $report + $state;
        } catch (Throwable) {
            return $report + ['problem_outbox' => 'Check private directory permissions and SQLite availability.'];
        }
    }
}
