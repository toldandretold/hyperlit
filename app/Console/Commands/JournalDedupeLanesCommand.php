<?php

namespace App\Console\Commands;

use App\Models\JournalSource;
use App\Services\JournalHarvest\DuplicateLaneMerger;
use Illuminate\Console\Command;

/**
 * Find (and with --apply, merge) articles a journal holds twice because the publisher registered
 * them under two DOIs. Dry run by default: every pair is listed with its verdict, and only pairs
 * whose PDFs are byte-identical and that carry reader activity on at most one copy are merged.
 * Everything else is listed under REVIEW for a person. See DuplicateLaneMerger.
 *
 *   php artisan journal:dedupe-lanes <journal-slug>            # report
 *   php artisan journal:dedupe-lanes <journal-slug> --apply    # merge the MERGE rows (asks first)
 */
class JournalDedupeLanesCommand extends Command
{
    protected $signature = 'journal:dedupe-lanes
        {journal : Journal registry slug}
        {--apply : Merge the pairs marked MERGE (after showing them and asking)}
        {--yes : With --apply, skip the confirmation}';

    protected $description = 'Find articles a journal holds twice under two DOIs, and merge the identical ones (dry run unless --apply)';

    public function handle(DuplicateLaneMerger $merger): int
    {
        $journal = JournalSource::where('slug', $this->argument('journal'))->first();
        if (! $journal) {
            $this->error("No journal with slug '{$this->argument('journal')}'.");

            return self::FAILURE;
        }

        $pairs = $merger->findPairs((string) $journal->id);
        $merge = array_values(array_filter($pairs, fn ($p) => $p['verdict'] === 'merge'));
        $review = array_values(array_filter($pairs, fn ($p) => $p['verdict'] !== 'merge'));

        foreach ($merge as $p) {
            $this->line(sprintf('  MERGE   %s', mb_substr((string) $p['keeper']->title, 0, 70)));
            $this->line(sprintf('          keep %s  ←  remove %s   (%s)', $p['keeper']->doi, $p['other']->doi, $p['reason']));
        }
        foreach ($review as $p) {
            $this->line(sprintf('  REVIEW  %s', mb_substr((string) $p['members'][0]->title, 0, 70)));
            $this->line('          ' . implode('  /  ', array_map(fn ($m) => $m->doi, $p['members'])) . "   ({$p['reason']})");
        }
        $this->newLine();
        $this->info(count($merge) . ' pair(s) to merge, ' . count($review) . ' for review, in ' . $journal->display_name . '.');

        if (! $this->option('apply')) {
            $this->line('Dry run — add --apply to merge the MERGE pairs.');

            return self::SUCCESS;
        }
        if (! $merge) {
            return self::SUCCESS;
        }
        if (! $this->option('yes') && ! $this->confirm('Merge ' . count($merge) . ' pair(s)? The removed copies\' URLs will redirect to the kept ones.', false)) {
            $this->warn('Nothing merged.');

            return self::FAILURE;
        }

        $done = 0;
        foreach ($merge as $p) {
            try {
                $merger->merge($p);
                $done++;
            } catch (\Throwable $e) {
                $this->error('  failed: ' . mb_substr((string) $p['keeper']->title, 0, 60) . ' — ' . $e->getMessage());
            }
        }
        $this->info("{$done} pair(s) merged.");

        return self::SUCCESS;
    }
}
