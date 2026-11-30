<?php

namespace App\Console\Commands;

use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\Conversion\BookReconverter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reconvert a LIST of books (e.g. the ones a `conversion:audit-lost-text` scan found) from their
 * cached sources — the consoles' reconvert-all, for books that are not one journal or shelf.
 *
 * Someone else's book is never touched by accident: the default is a DRY RUN that prints each
 * book's owner, visibility and title, and `--apply` only queues books whose owner is named with
 * `--owner` (`--owner=system` means the harvested/system-minted rows). Every other book is listed
 * as skipped. Same cost guard as reconvert-all: a PDF with no OCR cache is refused, never re-OCR'd.
 */
class ReconvertBooksCommand extends Command
{
    protected $signature = 'book:reconvert
        {books?* : Book ids}
        {--file= : A file with one book id per line}
        {--owner=* : Only queue books owned by these usernames ("system" = harvested rows)}
        {--apply : Actually queue them (default is a dry run that only lists)}';

    protected $description = 'Reconvert a list of books from their cached sources (dry run unless --apply; only owners named with --owner)';

    public function handle(BookReconverter $reconverter): int
    {
        $ids = $this->argument('books') ?: [];
        if ($file = $this->option('file')) {
            if (! is_readable($file)) {
                $this->error("Cannot read {$file}.");

                return self::FAILURE;
            }
            $ids = array_merge($ids, file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        }
        $ids = array_values(array_unique(array_filter(array_map('trim', $ids))));
        if (! $ids) {
            $this->error('No books given (pass ids or --file=).');

            return self::FAILURE;
        }

        $owners = array_map(
            fn ($o) => $o === 'system' ? AutoVersionResolver::CREATOR : $o,
            $this->option('owner') ?: []
        );
        $apply = (bool) $this->option('apply');
        if ($apply && ! $owners) {
            $this->error('--apply needs at least one --owner (e.g. --owner=system --owner=yourname), so nobody else\'s book is reconverted by accident.');

            return self::FAILURE;
        }

        $rows = DB::connection('pgsql_admin')->table('library')
            ->whereIn('book', $ids)
            ->get(['book', 'creator', 'creator_token', 'visibility', 'title'])
            ->keyBy('book');

        $counts = ['queued' => 0, 'would_queue' => 0, 'skipped' => 0];
        $byOwner = [];
        foreach ($ids as $book) {
            $row = $rows->get($book);
            if (! $row) {
                $this->line("  SKIP    {$book}  (no library row)");
                $counts['skipped']++;

                continue;
            }
            $owner = $row->creator ?: '(anonymous upload)';
            $shown = $owner === AutoVersionResolver::CREATOR ? 'system' : $owner;
            $byOwner[$shown] = ($byOwner[$shown] ?? 0) + 1;
            $label = sprintf('%-40s %-16s %-8s %s', $book, $shown, $row->visibility ?? '?', mb_substr((string) $row->title, 0, 50));

            if ($owners && ! in_array($row->creator, $owners, true)) {
                $this->line("  NOT YOURS  {$label}");
                $counts['skipped']++;

                continue;
            }
            if (! $apply) {
                $this->line("  WOULD   {$label}");
                $counts['would_queue']++;

                continue;
            }
            try {
                $r = $reconverter->queue($book, null,
                    ['creator' => $row->creator, 'creator_token' => $row->creator_token, 'valid' => true],
                    requireCachedSource: true);
            } catch (\Throwable $e) {
                $r = ['queued' => false, 'reason' => 'error: ' . mb_substr($e->getMessage(), 0, 160)];
            }
            if ($r['queued']) {
                $this->line("  QUEUED  {$label}");
                $counts['queued']++;
            } else {
                $this->line("  SKIP    {$label}  ({$r['reason']})");
                $counts['skipped']++;
            }
        }

        $this->newLine();
        arsort($byOwner);
        $this->info('Owners: ' . implode(', ', array_map(fn ($o, $n) => "{$o} {$n}", array_keys($byOwner), $byOwner)));
        $this->info($apply
            ? "{$counts['queued']} queued, {$counts['skipped']} skipped, of " . count($ids)
            : "Dry run: {$counts['would_queue']} would queue, {$counts['skipped']} skipped, of " . count($ids) . ' — add --apply to queue.');

        return self::SUCCESS;
    }
}
