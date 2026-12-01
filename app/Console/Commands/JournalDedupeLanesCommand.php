<?php

namespace App\Console\Commands;

use App\Models\JournalSource;
use App\Services\JournalHarvest\DuplicateLaneMerger;
use Illuminate\Console\Command;

/**
 * Find (and with --apply, settle) the records of a journal whose OpenAlex work id OpenAlex has
 * since merged into another. Dry run by default. See DuplicateLaneMerger for why OpenAlex — and
 * only OpenAlex — decides what is a duplicate.
 *
 *   MERGE      retired id; the survivor is another record of ours → the duplicate copy goes,
 *              its URL redirects to the survivor's
 *   REFRESH    retired id; we don't hold the survivor → the record takes the surviving id
 *   REVIEW     a merge that would lose something (readers used the duplicate's copy, or the
 *              survivor has no copy) — listed, never acted on
 *   UNCHECKED  OpenAlex did not answer — listed, never acted on
 *
 *   php artisan journal:dedupe-lanes <journal-slug>            # report
 *   php artisan journal:dedupe-lanes <journal-slug> --apply    # settle MERGE + REFRESH (asks first)
 */
class JournalDedupeLanesCommand extends Command
{
    protected $signature = 'journal:dedupe-lanes
        {journal : Journal registry slug}
        {--apply : Settle the MERGE and REFRESH rows (after showing them and asking)}
        {--include=* : With --apply, also merge these REVIEW rows (by the duplicate\'s DOI) — a deliberate choice to lose what the review protects}
        {--yes : With --apply, skip the confirmation}';

    protected $description = "Merge a journal's records whose OpenAlex work was merged into another (dry run unless --apply)";

    public function handle(DuplicateLaneMerger $merger): int
    {
        $journal = JournalSource::where('slug', $this->argument('journal'))->first();
        if (! $journal) {
            $this->error("No journal with slug '{$this->argument('journal')}'.");

            return self::FAILURE;
        }

        $this->line('Asking OpenAlex what each record\'s work id stands for now…');
        $rows = $merger->findPairs((string) $journal->id);
        $by = fn (string $v) => array_values(array_filter($rows, fn ($r) => $r['verdict'] === $v));

        foreach ($by('merge') as $r) {
            $this->line(sprintf('  MERGE     %s', mb_substr((string) $r['keeper']->title, 0, 70)));
            $this->line(sprintf('            keep %s  ←  remove %s   (%s)', $r['keeper']->doi, $r['other']->doi, $r['reason']));
        }
        foreach ($by('refresh') as $r) {
            $this->line(sprintf('  REFRESH   %s  (%s)', mb_substr((string) $r['other']->title, 0, 60), $r['reason']));
        }
        foreach (['review' => 'REVIEW   ', 'unchecked' => 'UNCHECKED'] as $verdict => $label) {
            foreach ($by($verdict) as $r) {
                $this->line(sprintf('  %s %s', $label, mb_substr((string) $r['other']->title, 0, 70)));
                $this->line(sprintf('            %s   (%s)', $r['other']->doi, $r['reason']));
            }
        }

        $act = array_merge($by('merge'), $by('refresh'));
        // A REVIEW row merged only when named: the operator has seen what it would lose.
        $include = array_map('strtolower', (array) $this->option('include'));
        foreach ($by('review') as $r) {
            if ($r['keeper'] && in_array(strtolower((string) $r['other']->doi), $include, true)
                && $this->hasCopy($r['keeper'])) {
                $r['verdict'] = 'merge';
                $act[] = $r;
                $this->warn("  including REVIEW row {$r['other']->doi} — {$r['reason']}");
            }
        }
        $this->newLine();
        $this->info(sprintf('%d to merge, %d to re-key, %d for review, %d unchecked, in %s.',
            count($by('merge')), count($by('refresh')), count($by('review')), count($by('unchecked')), $journal->display_name));

        if (! $this->option('apply')) {
            $this->line('Dry run — add --apply to settle the MERGE and REFRESH rows.');

            return self::SUCCESS;
        }
        if (! $act) {
            return self::SUCCESS;
        }
        if (! $this->option('yes') && ! $this->confirm('Settle ' . count($act) . ' record(s)? Removed copies\' URLs will redirect to the kept ones.', false)) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }

        $done = 0;
        foreach ($act as $r) {
            try {
                $merger->apply($r);
                $done++;
            } catch (\Throwable $e) {
                $this->error('  failed: ' . mb_substr((string) $r['other']->title, 0, 60) . ' — ' . $e->getMessage());
            }
        }
        $this->info("{$done} record(s) settled.");

        return self::SUCCESS;
    }

    /** --include may override lost ACTIVITY, never a survivor with no copy (the text would be gone). */
    private function hasCopy(object $canonical): bool
    {
        return \Illuminate\Support\Facades\DB::connection('pgsql_admin')->table('library')
            ->where('canonical_source_id', $canonical->id)
            ->where('book', 'not like', '%/%')
            ->where(fn ($q) => $q->whereNull('visibility')->orWhere('visibility', '!=', 'deleted'))
            ->exists();
    }
}
