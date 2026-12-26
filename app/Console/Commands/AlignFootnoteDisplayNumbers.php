<?php

namespace App\Console\Commands;

use App\Services\Footnotes\FootnoteDisplayNumberAligner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Store footnote numbers in REFERENCE order — the numbers every reader's browser
 * already computes and displays — for books imported before the importer did so.
 *
 * Until this runs, a book stored out of reference order (the importer's definition or
 * printed order) is renumbered by EVERY reader's browser on load; that used to be
 * synced back and refused for anyone but the owner (security log, 2026-12-23). Readers
 * no longer sync heals, but the server copy still disagrees with what readers see, so
 * crawlers and the first paint show different numbers. See FootnoteDisplayNumberAligner.
 *
 *   php artisan footnotes:align-display-numbers                 # dry run, every book
 *   php artisan footnotes:align-display-numbers --book=lenin-1901-what-is-to-be-done --apply
 *   php artisan footnotes:align-display-numbers --limit=50 --apply
 */
class AlignFootnoteDisplayNumbers extends Command
{
    protected $signature = 'footnotes:align-display-numbers
        {--book= : Only this book}
        {--limit=0 : Stop after this many CHANGED books (0 = no limit)}
        {--apply : Write the changes (default is a dry run)}
        {--samples=5 : How many before/after samples to print}';

    protected $description = 'Rewrite stored footnote numbers to reference order (the reader\'s rule); dry run unless --apply';

    public function handle(FootnoteDisplayNumberAligner $aligner): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(0, (int) $this->option('limit'));
        $samplesWanted = max(0, (int) $this->option('samples'));

        // Root books whose nodes carry numeric footnote markers. Sub-books (`x/Fn…`) and
        // feed renders have their own numbering scope and are not reader-renumbered here.
        $books = $this->option('book')
            ? collect([(string) $this->option('book')])
            : DB::connection('pgsql_admin')->table('nodes')
                ->where('book', 'not like', '%/%')
                ->where('book', 'not like', 'shelf\_%')
                ->where('content', 'like', '%fn-count-id%')
                ->distinct()->orderBy('book')->pluck('book');

        $this->info(($apply ? 'APPLYING' : 'DRY RUN').' over '.$books->count().' candidate book(s)');

        $changedBooks = 0;
        $nodes = 0;
        $plainKept = 0;
        $moved = 0;
        $samples = [];
        foreach ($books as $book) {
            $r = $aligner->alignBook($book, $apply);
            if ($r['nodes_changed'] === 0) {
                continue;
            }
            $changedBooks++;
            $nodes += $r['nodes_changed'];
            $plainKept += $r['plaintext_kept'];
            $moved += $r['annotations_moved'];
            if (count($samples) < $samplesWanted && $r['sample']) {
                $samples[] = $r;
            }
            if ($limit && $changedBooks >= $limit) {
                break;
            }
        }

        $this->newLine();
        $this->line("Books whose stored numbers differ from reference order: {$changedBooks}");
        $this->line("Nodes rewritten: {$nodes}");
        $this->line("plainText left as stored (not a derivation we can reproduce): {$plainKept}");
        if ($apply) {
            $this->line("Annotations re-anchored: {$moved}");
        }
        foreach ($samples as $s) {
            $this->newLine();
            $this->line("<comment>{$s['book']}</comment> ({$s['nodes_changed']} nodes) @ {$s['sample']['startLine']}");
            $this->line('  before: '.$s['sample']['before']);
            $this->line('  after:  '.$s['sample']['after']);
        }
        if (! $apply) {
            $this->newLine();
            $this->info('Dry run — nothing written. Re-run with --apply.');
        }

        return self::SUCCESS;
    }
}
