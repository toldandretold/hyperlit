<?php

namespace App\Console\Commands;

use App\Services\Archives\CertifiedListing;
use Illuminate\Console\Command;

/**
 * Re-applies "certifying lists the collection" (CertifiedListing) to every
 * certified journal and archive: texts that joined a certified collection
 * after the certify press (a marxists:import batch, a newly harvested article)
 * get listed. Idempotent; scheduled daily. The first run after deploy is also
 * the backfill for collections certified before this rule existed.
 */
class SyncCertifiedListingCommand extends Command
{
    protected $signature = 'collections:sync-certified-listing {--dry-run : Count what would be listed, change nothing}';

    protected $description = 'List the texts of every certified journal and archive (one chosen version per work)';

    public function handle(CertifiedListing $listing): int
    {
        $total = 0;
        foreach ($listing->certifiedShelves() as $shelfId => $label) {
            $n = $this->option('dry-run') ? $listing->countListable($shelfId) : $listing->listShelf($shelfId);
            $total += $n;
            $this->line(sprintf('%-60s %d %s', $label, $n, $this->option('dry-run') ? 'would be listed' : 'listed'));
        }
        $this->info(($this->option('dry-run') ? 'Would list ' : 'Listed ') . $total . ' text(s).');

        return self::SUCCESS;
    }
}
