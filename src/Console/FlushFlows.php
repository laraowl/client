<?php

namespace Laraowl\Client\Console;

use GuzzleHttp\Client;
use Illuminate\Console\Command;
use Laraowl\Client\Core;
use Laraowl\Client\DeliveryPause;
use Laraowl\Client\FlowSpool;
use Laraowl\Client\State\CommandState;
use Throwable;

use function config;
use function is_file;
use function is_finite;
use function is_numeric;
use function is_string;
use function json_encode;
use function max;
use function min;

final class FlushFlows extends Command
{
    protected $signature = 'laraowl:flows:flush {--retry-quarantined : Requeue rejected events with their original IDs}';

    protected $description = 'Deliver pending flow evidence from the configured SQLite file';

    /** @param Core<CommandState> $core */
    public function handle(Core $core): int
    {
        $file = config('laraowl.flow_spool');
        $endpoint = config('laraowl.server_url');
        $token = config('laraowl.token');
        if (! is_string($file) || ! is_file($file) || ! is_string($endpoint) || ! is_string($token) || $token === '') {
            $this->error('Configure the existing project spool, endpoint and key.');

            return self::FAILURE;
        }
        try {
            if (DeliveryPause::active($endpoint, $token)) {
                $this->line('Delivery paused. Pending flows retained.');

                return self::SUCCESS;
            }
            $spool = new FlowSpool($file);
            if ($this->option('retry-quarantined')) {
                $spool->retryQuarantined();
            }
            $value = config('laraowl.ingest.timeout', 3);
            $timeout = is_numeric($value) && is_finite((float) $value) ? (float) $value : 3.0;
            $http = new Client(['base_uri' => $endpoint, 'timeout' => max(3.0, min(30.0, $timeout)), 'http_errors' => false, 'allow_redirects' => false,
                'headers' => ['Authorization' => 'Bearer '.$token, 'Content-Type' => 'application/json', 'Accept' => 'application/json']]);
            $core->ignore(fn () => $spool->drain(function (string $body) use ($http, $endpoint, $token): int {
                $result = $http->post('/api/flows/events', ['body' => $body]);
                if ($result->getStatusCode() === 403) {
                    DeliveryPause::start($endpoint, $token, $result->getHeaderLine('Retry-After'));
                }

                return $result->getStatusCode();
            }));
            if (DeliveryPause::active($endpoint, $token)) {
                $this->line('Delivery paused. Pending flows retained.');

                return self::SUCCESS;
            }
            $stats = $spool->stats();
            $this->line(json_encode($stats, JSON_THROW_ON_ERROR));

            return $stats['quarantined'] > 0 || $stats['pending'] > 0 ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Flow delivery failed. Inspect local spool health.');

            return self::FAILURE;
        }
    }
}
