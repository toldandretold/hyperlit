<?php

namespace App\Console\Commands;

use App\Services\Shelves\ShelfSources;
use Illuminate\Console\Command;

/** Re-sync every shelf that includes other shelves (docs/shelf-sources.md). Scheduled daily. */
class ShelvesSyncSourcesCommand extends Command
{
    protected $signature = 'shelves:sync-sources';

    protected $description = 'Recompute the books every shelf gets from the shelves it includes.';

    public function handle(): int
    {
        $synced = ShelfSources::syncAll();
        $this->line(count($synced) . ' shelf(s) synced, ' . array_sum($synced) . ' book(s) added.');

        return self::SUCCESS;
    }
}
