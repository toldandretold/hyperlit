<?php

namespace App\Console\Commands;

use App\Models\JournalSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Mark a journal's works that have no text to harvest — a recorded talk published as an article
 * (tripleC's mp3 / mpg / mp4 galleys), a page carrying no file at all, a DOI that now 404s, a
 * test record — so the harvest stops retrying them and the import console stops counting their
 * empty lanes as failures. Decided by a person who has looked at the page; never inferred.
 * Dry run by default.
 *
 *   php artisan journal:mark-no-text <slug> <doi>... --reason=recording           # report
 *   php artisan journal:mark-no-text <slug> <doi>... --reason=recording --apply
 *   php artisan journal:mark-no-text <slug> <doi>... --clear --apply              # undo
 */
class JournalMarkNoTextCommand extends Command
{
    public const REASONS = ['recording', 'no_file', 'gone', 'not_an_article'];

    protected $signature = 'journal:mark-no-text
        {journal : Journal registry slug}
        {doi* : DOI(s) of the works}
        {--reason= : recording | no_file | gone | not_an_article}
        {--clear : Remove the mark instead}
        {--apply : Write it (dry run otherwise)}';

    protected $description = 'Mark works with no text to harvest (recordings, missing files) so harvest and console skip them';

    public function handle(): int
    {
        $journal = JournalSource::where('slug', $this->argument('journal'))->first();
        if (! $journal) {
            $this->error("No journal with slug '{$this->argument('journal')}'.");

            return self::FAILURE;
        }
        $clear = (bool) $this->option('clear');
        $reason = (string) $this->option('reason');
        if (! $clear && ! in_array($reason, self::REASONS, true)) {
            $this->error('--reason must be one of: ' . implode(', ', self::REASONS));

            return self::FAILURE;
        }

        $db = DB::connection('pgsql_admin');
        $mark = [];
        foreach ((array) $this->argument('doi') as $doi) {
            $doi = strtolower(trim(preg_replace('#^https?://(dx\.)?doi\.org/#i', '', (string) $doi)));
            $work = $db->table('canonical_source')->where('journal_source_id', $journal->id)
                ->whereRaw('lower(doi) = ?', [$doi])->first(['id', 'title', 'no_text_reason']);
            if (! $work) {
                $this->warn("  not found   {$doi}");
                continue;
            }
            // A work with a lane holding content HAS text — refuse, whatever the reason says.
            $withContent = $db->table('library')->where('canonical_source_id', $work->id)
                ->where('book', 'not like', '%/%')->where('has_nodes', true)
                ->where(fn ($q) => $q->whereNull('visibility')->orWhere('visibility', '!=', 'deleted'))
                ->pluck('book')->all();
            if (! $clear && $withContent) {
                $this->warn("  refused     {$doi} — it has a copy with content (" . implode(', ', $withContent) . ')');
                continue;
            }
            $this->line(sprintf('  %-11s %s  %s', $clear ? 'unmark' : $reason, $doi, mb_substr((string) $work->title, 0, 60)));
            $mark[] = $work->id;
        }

        if (! $this->option('apply')) {
            $this->line(count($mark) . ' work(s). Dry run — add --apply to write.');

            return self::SUCCESS;
        }
        if ($mark) {
            $db->table('canonical_source')->whereIn('id', $mark)->update(['no_text_reason' => $clear ? null : $reason, 'updated_at' => now()]);
        }
        $this->info(count($mark) . ' work(s) ' . ($clear ? 'unmarked.' : "marked {$reason}."));

        return self::SUCCESS;
    }
}
