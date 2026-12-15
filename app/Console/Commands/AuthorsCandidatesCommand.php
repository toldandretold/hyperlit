<?php

namespace App\Console\Commands;

use App\Services\Authors\AuthorKey;
use App\Services\Authors\AuthorRegistry;
use App\Services\Authors\PrintedCreditScan;
use App\Services\Authors\WikidataAuthorSource;
use Illuminate\Console\Command;

/**
 * Who is worth an author page: public books on no author page yet, grouped by the names their
 * printed credit carries. A name an author we hold already records is marked — `authors:link-credits`
 * will link those. `--lookup` suggests the Wikidata person for the rest; the maintainer checks it
 * and runs `authors:add <slug> --wikidata=Q…`. Writes nothing.
 */
class AuthorsCandidatesCommand extends Command
{
    protected $signature = 'authors:candidates {--min=2 : only names on at least this many books}
                            {--limit=40 : how many names to show}
                            {--creator= : only books this user owns}
                            {--include-system : also harvested system books}
                            {--lookup : suggest a Wikidata person for each name we do not hold}';

    protected $description = 'Report printed author names on public books with no author page (writes nothing).';

    public function handle(AuthorRegistry $registry, WikidataAuthorSource $wikidata): int
    {
        $groups = [];   // key => [name => count, books => n, sample => title]
        $books = 0;
        foreach (PrintedCreditScan::books((bool) $this->option('include-system'), $this->option('creator'), unlinkedOnly: true) as $row) {
            $books++;
            foreach (PrintedCreditScan::names((string) $row->author) as $name) {
                $key = AuthorKey::for($name);
                if (! AuthorKey::isMatchable($key)) {
                    continue;
                }
                $groups[$key] ??= ['spellings' => [], 'books' => 0, 'sample' => (string) $row->title];
                $groups[$key]['spellings'][$name] = ($groups[$key]['spellings'][$name] ?? 0) + 1;
                $groups[$key]['books']++;
            }
        }

        $groups = array_filter($groups, fn ($g) => $g['books'] >= (int) $this->option('min'));
        uasort($groups, fn ($a, $b) => $b['books'] <=> $a['books']);
        $this->line("{$books} public book(s) on no author page; " . count($groups) . ' name(s) on at least ' . (int) $this->option('min') . ' of them.');

        foreach (array_slice($groups, 0, (int) $this->option('limit'), true) as $key => $g) {
            arsort($g['spellings']);
            $name = (string) array_key_first($g['spellings']);
            $held = $registry->findByName($name);
            $line = sprintf('  %4d  %-32s', $g['books'], mb_strimwidth($name, 0, 32, '…'));
            if ($held) {
                $this->line($line . "  → held: /a/{$held->slug}   (authors:link-credits {$held->slug})");
                continue;
            }
            $this->line($line . '  e.g. "' . mb_strimwidth($g['sample'], 0, 50, '…') . '"');
            if ($this->option('lookup')) {
                $people = $wikidata->searchPeople($name);
                if ($people === null) {
                    $this->line('        Wikidata did not answer.');
                }
                foreach (array_slice($people ?? [], 0, 3) as $p) {
                    $this->line("        {$p['qid']}  " . ($p['label'] ?? '?') . ' — ' . ($p['description'] ?? 'no description'));
                }
                usleep(300000);
            }
        }
        $this->line('Add one: php artisan authors:add <slug> --wikidata=Q…   then: php artisan authors:link-credits <slug>');

        return self::SUCCESS;
    }
}
