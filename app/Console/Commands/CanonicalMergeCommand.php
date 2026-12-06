<?php

namespace App\Console\Commands;

use App\Services\CanonicalVersions\CanonicalMerger;
use Illuminate\Console\Command;

/**
 * Merge a duplicate canonical_source record into the one that stands for the work.
 * Dry run by default. See App\Services\CanonicalVersions\CanonicalMerger and
 * docs/canonical-sources.md §"Merging duplicate canonicals".
 */
class CanonicalMergeCommand extends Command
{
    protected $signature = 'canonical:merge
                            {duplicate : canonical_source id to retire (kept as an alternate identifier, marked duplicate_of)}
                            {survivor : canonical_source id that stands for the work}
                            {--apply : Write the merge (default is a dry run)}
                            {--clear-doi : Remove the survivor\'s DOI (it names a different work)}
                            {--set-doi= : Give the survivor this DOI}
                            {--set-openalex-id= : Give the survivor this OpenAlex work id (e.g. W1234567890)}';

    protected $description = 'Merge two canonical_source records for one work: move versions, bibliography links and candidates to the survivor.';

    public function handle(CanonicalMerger $merger): int
    {
        $identity = [
            'clear_doi'       => (bool) $this->option('clear-doi'),
            'set_doi'         => $this->option('set-doi') ?: null,
            'set_openalex_id' => $this->option('set-openalex-id') ?: null,
        ];
        $apply = (bool) $this->option('apply');

        try {
            $plan = $apply
                ? $merger->apply($this->argument('duplicate'), $this->argument('survivor'), $identity)
                : $merger->plan($this->argument('duplicate'), $this->argument('survivor'), $identity);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->printRecord('DUPLICATE (retired, kept as alternate identifier)', $plan['duplicate']);
        $this->printRecord('SURVIVOR', $plan['survivor']);

        $this->line('<options=bold>Moves to the survivor</>');
        foreach ($plan['moves'] as $col => $n) {
            $this->line(sprintf('  %-45s %d', $col, $n));
        }
        if ($plan['pointers']) {
            $this->line('<options=bold>Version pointers the survivor takes over</>');
            foreach ($plan['pointers'] as $col => $book) {
                $this->line("  {$col} = {$book}");
            }
        }
        if ($plan['identity']) {
            $this->line('<options=bold>Survivor identity changes</>');
            foreach ($plan['identity'] as $col => [$old, $new]) {
                $this->line(sprintf('  %s: %s → %s', $col, $old ?? '(none)', $new ?? '(none)'));
            }
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('Dry run — nothing written. Re-run with --apply to merge.');

            return self::SUCCESS;
        }

        if (! empty($plan['assigned'])) {
            $this->line('<options=bold>Pointers assigned by the sweep</>');
            foreach ($plan['assigned'] as $col => $book) {
                $this->line("  {$col} = {$book}");
            }
        }
        $this->newLine();
        $this->info('Merged. Re-run hypercite detection on the citing collection to pick up the moved references.');

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $r */
    private function printRecord(string $label, array $r): void
    {
        $this->line("<options=bold>{$label}</> {$r['id']}");
        $this->line("  {$r['title']} — {$r['author']} ({$r['year']})" . ($r['type'] ? " [{$r['type']}]" : ''));
        foreach (['doi', 'openalex_id', 'open_library_key', 'semantic_scholar_id',
                  'author_version_book', 'publisher_version_book', 'commons_version_book', 'auto_version_book'] as $col) {
            if (! empty($r[$col])) {
                $this->line("  {$col}: {$r[$col]}");
            }
        }
        $this->line('  versions: ' . ($r['versions'] ? implode(', ', $r['versions']) : '(none)'));
        $this->newLine();
    }
}
