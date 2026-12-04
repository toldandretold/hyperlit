<?php

namespace App\Console\Commands;

use App\Services\Marxists\MarxistsArchive;
use App\Services\Marxists\MarxistsBulkImporter;
use Illuminate\Console\Command;

/**
 * Put pages the author's index never links into the import ledger, so `marxists:import` brings
 * them in like the rest — system-owned, onto the archive shelf — rather than a person pasting
 * them into the web import (which makes them that person's books).
 */
class MarxistsAddCommand extends Command
{
    protected $signature = 'marxists:add {author : a key from marxists:list} {urls* : marxists.org page addresses}';

    protected $description = 'Add pages an author\'s index does not link to the marxists.org import ledger (imports nothing).';

    public function handle(MarxistsBulkImporter $importer): int
    {
        $author = (string) $this->argument('author');
        if (! isset(MarxistsArchive::AUTHORS[$author])) {
            $this->error("Unknown author \"{$author}\" — run marxists:list to see the keys.");

            return self::FAILURE;
        }

        $added = 0;
        foreach ($importer->addWorks($author, (array) $this->argument('urls')) as $url => $outcome) {
            $this->line('  ' . str_replace('https://www.marxists.org', '', $url) . "  — {$outcome}");
            $added += $outcome === 'added' ? 1 : 0;
        }
        $this->comment($added ? "Next: php artisan marxists:import {$author}" : 'Nothing added.');

        return self::SUCCESS;
    }
}
