<?php

namespace Laraowl\Client\Console;

use Illuminate\Console\Command;
use Laraowl\Client\Core;
use Laraowl\Client\HttpIngest;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;

use function max;

class SyncCommand extends Command
{
    protected $signature = 'laraowl:sync {--limit= : Most batches to send now}';

    protected $description = 'Send the records kept offline to the Laraowl server';

    /**
     * @param  Core<RequestState|CommandState>  $core
     */
    public function handle(Core $core): int
    {
        $ingest = $core->ingest;

        if (! $ingest instanceof HttpIngest || $ingest->outbox() === null) {
            $this->line('The offline outbox is turned off.');

            return self::SUCCESS;
        }

        $waiting = $ingest->outbox()->count();

        if ($waiting === 0) {
            $this->line('Nothing waiting to sync.');

            return self::SUCCESS;
        }

        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $sent = $ingest->sync($limit);
        $left = $ingest->outbox()->count();

        $this->info("Sent {$sent} of {$waiting} kept batches, {$left} still waiting.");

        return self::SUCCESS;
    }
}
