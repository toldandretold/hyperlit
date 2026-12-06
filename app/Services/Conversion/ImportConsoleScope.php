<?php

namespace App\Services\Conversion;

use App\Jobs\ProcessDocumentImportJob;
use App\Models\JournalSource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WHICH set of books an import console is working: one journal's lanes, or one shelf's members.
 *
 * /maintainer/journal-import and /maintainer/shelf-import are one page over two scopes, and every
 * piece of reconvert feedback (the run re-attach, the drain count, the lint and its snapshot) asks
 * the same handful of scope-keyed questions. They used to be private methods of the journal
 * controller, so each new one shipped journal-only and was switched OFF on the shelf console —
 * which is how a shelf-wide reconvert came to report nothing at all. They live here so a question
 * is answered once, for both.
 *
 * The two id spaces never collide (journal_sources.id and shelves.id are both uuids), so `id` is
 * usable as one key wherever a table holds "a scope" (conversion_lint_snapshots.scope_id).
 *
 * Operator-only: everything here reads through pgsql_admin, like journal_import_runs.
 */
final class ImportConsoleScope
{
    public const JOURNAL = 'journal';
    public const SHELF = 'shelf';

    /**
     * The book id inside a queued ProcessDocumentImportJob: its `bookId` property in the
     * serialized command, as it appears JSON-escaped in jobs.payload — `bookId\";s:36:\"<id>\"`.
     *
     * Read from the property rather than by scanning the payload for something id-SHAPED: the
     * payload's first uuid is the job's own `uuid` field, and a shelf's books are not uuids at all
     * (`book_…` for case shelves, marxists imports and user uploads), so a shape match either
     * needs a join to throw the wrong ones away or misses the book entirely.
     */
    private const PAYLOAD_BOOK_ID = 'bookId\\\\";s:[0-9]+:\\\\"([^\\\\"]+)';

    private function __construct(
        public readonly string $kind,
        public readonly string $id,
        /** What to call it in a message or a file name. */
        public readonly string $label,
        public readonly string $slug,
    ) {}

    public static function journal(JournalSource $journal): self
    {
        return new self(self::JOURNAL, (string) $journal->id, (string) $journal->display_name, (string) $journal->slug);
    }

    /** @param object $shelf a `shelves` row */
    public static function shelf(object $shelf): self
    {
        return new self(self::SHELF, (string) $shelf->id, (string) $shelf->name, (string) ($shelf->slug ?: $shelf->id));
    }

    /** The word for this scope in operator-facing copy. */
    public function noun(): string
    {
        return $this->kind;
    }

    /** Which console a case bundle exported from this scope names as its origin. */
    public function origin(): string
    {
        return $this->kind === self::SHELF ? 'shelf-import' : 'journal-import';
    }

    /** The journal_import_runs column that names this scope. */
    public function runColumn(): string
    {
        return $this->kind === self::SHELF ? 'shelf_id' : 'journal_source_id';
    }

    /**
     * The scope's books, as a one-column (`book`) query usable as a subquery.
     *
     * For a shelf this is its MEMBERS — the set JournalImportActionJob::runReconvertAll walks —
     * and not the sibling lanes the console also lists beside them, so every count built on it
     * describes exactly what "reconvert all" touches.
     */
    public function books(): Builder
    {
        $db = DB::connection('pgsql_admin');

        return $this->kind === self::SHELF
            ? $db->table('shelf_items as scope_si')
                ->where('scope_si.shelf_id', $this->id)
                ->select('scope_si.book')
            : $db->table('library as scope_l')
                ->join('canonical_source as scope_cs', 'scope_cs.id', '=', 'scope_l.canonical_source_id')
                ->where('scope_cs.journal_source_id', $this->id)
                // A work marked as having no text (journal:mark-no-text) is not a book this
                // console works: its empty lane would count as a failure on every run.
                ->whereNull('scope_cs.no_text_reason')
                ->select('scope_l.book');
    }

    /**
     * The books that have something to lint: book => content clock. Every lane, not just the
     * promoted one — comparing a PDF lane's problems with its HTML sibling's is half of what the
     * console is for. Sub-books (`{book}/Fn…`) are parts of a page, not lanes.
     *
     * @return array<string, int>
     */
    public function lintableBooks(): array
    {
        return DB::connection('pgsql_admin')->table('library as l')
            ->whereIn('l.book', $this->books())
            ->where('l.has_nodes', true)
            ->where('l.book', 'not like', '%/%')
            ->where(fn ($q) => $q->whereNull('l.visibility')->orWhere('l.visibility', '!=', 'deleted'))
            ->pluck('l.timestamp', 'l.book')
            ->map(fn ($t) => (int) $t)
            ->all();
    }

    /**
     * The scope-WIDE run still in flight, if any, so a reloaded page re-attaches its poll instead
     * of going silent for the rest of it. The poll lives in a promise chain with no persisted run
     * id, so without this a refresh is indistinguishable from a dead worker.
     *
     * Scope-wide only (`canonical_source_id` null): a per-article action reports into its own
     * bar, and re-attaching it to the run panel would put one article's progress where the bulk
     * run's belongs.
     */
    public function activeRun(): ?object
    {
        $run = DB::connection('pgsql_admin')->table('journal_import_runs')
            ->where($this->runColumn(), $this->id)
            ->whereNull('canonical_source_id')
            ->whereIn('status', ['pending', 'running'])
            ->where('updated_at', '>', now()->subHour())
            ->orderByDesc('created_at')
            ->first(['id', 'status', 'action', 'lanes', 'work_limit', 'step_detail', 'progress',
                     'continue_until_done', 'chain_position', 'chain_spend', 'spend_cap']);

        if ($run) {
            $run->progress = json_decode((string) $run->progress, true) ?: null;
        }

        return $run;
    }

    /**
     * How many queued ProcessDocumentImportJobs belong to this scope's books.
     *
     * A reconvert_all run reports `completed` when it has finished QUEUEING; the conversions then
     * drain through the serial import worker for hours, with every queued book content-cleared.
     * This count is the only signal that anything is still happening. Set-based, because a
     * fan-out means ~900 rows, and it counts BOTH import lanes: bulk fan-outs ride `default`, but
     * a book the operator then reconverts by hand rides `imports`.
     */
    public function pendingConversionJobs(): int
    {
        $books = $this->books();

        $row = DB::connection('pgsql_admin')->selectOne(
            "select count(*) as n
             from jobs j
             where j.queue in (?, 'default')
               and j.payload like '%ProcessDocumentImportJob%'
               and (regexp_match(j.payload, ?))[1] in ({$books->toSql()})",
            array_merge(
                [ProcessDocumentImportJob::QUEUE_INTERACTIVE, self::PAYLOAD_BOOK_ID],
                $books->getBindings(),
            ),
        );

        return (int) ($row->n ?? 0);
    }

    /**
     * What to call a lane in the workbench: the FORMAT it was converted from. Everything that is
     * not a journal HTML lane used to read "pdf", so a marxists.org shelf (stitched EPUBs, no PDF
     * anywhere) listed 1,064 "[pdf]" books (2026-12-07).
     */
    public static function laneLabel(?string $foundationSource): string
    {
        return match ($foundationSource) {
            \App\Services\JournalHarvest\HtmlLaneCreator::FOUNDATION_SOURCE => 'html',
            \App\Services\Marxists\MarxistsBulkImporter::FOUNDATION_SOURCE => 'epub',
            default => 'pdf',
        };
    }

    /** Rows in the outcome report: enough for the console's grouped failures panel. */
    public const OUTCOME_MAX_ROWS = 300;

    /**
     * After the last reconvert_all has DRAINED: which of the scope's books were not reconverted
     * by it, and why.
     *
     * "All queued conversions have run" said nothing about books that were never queued, or whose
     * job died, and three tripleC lanes sat on their 28 November conversion through a whole
     * reconvert-all (2026-12-01) with nothing anywhere saying so. A book counts as reconverted
     * when its content clock (`library.timestamp`, bumped by ProcessDocumentImportJob as its
     * nodes land) is at or after the run started. Every other book gets the first reason that
     * fits: still queued, a failed job (with its exception), refused at queueing (the run records
     * every refusal), outside the run's lanes, no content to reconvert, or — the case worth
     * chasing — queued and then nothing.
     *
     * `total` and `not_converted` count only books the run could reach; lanes outside its lane
     * choice and lanes with no content are tallied in `set_aside` and not listed.
     *
     * @return array{run: ?array, total: int, converted: int, not_converted: int,
     *               by_reason: array<string,int>, set_aside: array<string,int>, books: list<array>}
     */
    public function reconvertOutcome(): array
    {
        $db = DB::connection('pgsql_admin');
        $run = $db->table('journal_import_runs')
            ->where($this->runColumn(), $this->id)
            ->whereNull('canonical_source_id')
            ->where('action', 'reconvert_all')
            ->orderByDesc('created_at')
            ->first(['id', 'status', 'lanes', 'counts', 'created_at']);

        $empty = ['run' => null, 'total' => 0, 'converted' => 0, 'not_converted' => 0, 'by_reason' => [], 'set_aside' => [], 'books' => []];
        if (! $run) {
            return $empty;
        }
        // Only a run that FINISHED QUEUEING can be judged. Before that nothing has been queued and
        // no refusal recorded, so every book falls through to "lost": a marxists.org shelf read
        // "1064 not reconverted, and nothing explains it" while its reconvert_all still sat in the
        // citation-pipeline queue behind a harvest slice (2026-12-07).
        if ($run->status !== 'completed') {
            return $empty + ['waiting_on' => ['id' => $run->id, 'status' => $run->status]];
        }

        $startedAt = \Illuminate\Support\Carbon::parse($run->created_at);
        $startMs = $startedAt->getTimestampMs();
        $counts = json_decode((string) $run->counts, true) ?: [];
        $refused = (array) ($counts['skipped_books'] ?? []);
        foreach ((array) ($counts['failures'] ?? []) as $f) {
            if (! empty($f['book'])) {
                $refused[$f['book']] ??= (string) ($f['reason'] ?? 'skipped');
            }
        }

        $books = $this->books();
        $rows = $db->table('library as l')
            ->leftJoin('canonical_source as cs', 'cs.id', '=', 'l.canonical_source_id')
            ->whereIn('l.book', $books)
            ->where('l.book', 'not like', '%/%')
            ->where(fn ($q) => $q->whereNull('l.visibility')->orWhere('l.visibility', '!=', 'deleted'))
            ->get(['l.book', 'l.timestamp', 'l.has_nodes', 'l.foundation_source', 'l.title',
                   'cs.title as canonical_title', 'cs.id as canonical_id']);

        $queued = array_flip(array_map(fn ($r) => $r->book, $db->select(
            "select distinct (regexp_match(j.payload, ?))[1] as book
             from jobs j
             where j.queue in (?, 'default') and j.payload like '%ProcessDocumentImportJob%'",
            [self::PAYLOAD_BOOK_ID, ProcessDocumentImportJob::QUEUE_INTERACTIVE],
        )));

        $failed = [];
        foreach ($db->select(
            "select (regexp_match(f.payload, ?))[1] as book, f.exception
             from failed_jobs f
             where f.failed_at >= ? and f.payload like '%ProcessDocumentImportJob%'
             order by f.failed_at",
            [self::PAYLOAD_BOOK_ID, $startedAt->toDateTimeString()],
        ) as $f) {
            if ($f->book) {
                $failed[$f->book] = trim(strtok((string) $f->exception, "\n") ?: 'failed');
            }
        }

        $htmlSource = \App\Services\JournalHarvest\HtmlLaneCreator::FOUNDATION_SOURCE;
        $out = [];
        $byReason = [];
        $setAside = [];
        $converted = 0;
        foreach ($rows as $r) {
            if ((int) $r->timestamp >= $startMs) {
                $converted++;
                continue;
            }
            // The run's lane choice splits html from everything else; the LABEL names the format.
            $lane = $r->foundation_source === $htmlSource ? 'html' : 'pdf';
            [$status, $reason] = match (true) {
                isset($queued[$r->book])  => ['queued', 'still queued on the import worker'],
                isset($failed[$r->book])  => ['failed', 'conversion failed: ' . mb_substr($failed[$r->book], 0, 200)],
                isset($refused[$r->book]) => ['refused', 'refused at queueing: ' . $refused[$r->book]],
                ($run->lanes === 'pdf' && $lane === 'html') || ($run->lanes === 'html' && $lane === 'pdf')
                                          => ['outside', "not in this run's lanes ({$run->lanes} only)"],
                ! $r->has_nodes           => ['empty', 'no content to reconvert (has_nodes is false), so the run left it out'],
                default                   => ['lost', 'not reconverted, and no refusal, failed job or queued job explains it'],
            };
            // Outside the run's lanes, or nothing to reconvert: the run was never meant to touch
            // these. Counted on their own line, never as misses — a pdf-only run over tripleC
            // otherwise read "295 not reconverted" when it had missed two (2026-12-02).
            if ($status === 'outside' || $status === 'empty') {
                $setAside[$status] = ($setAside[$status] ?? 0) + 1;
                continue;
            }
            $byReason[$status] = ($byReason[$status] ?? 0) + 1;
            if (count($out) < self::OUTCOME_MAX_ROWS) {
                $out[] = [
                    'book' => $r->book, 'lane' => self::laneLabel($r->foundation_source), 'status' => $status, 'reason' => $reason,
                    'title' => mb_substr((string) ($r->canonical_title ?: $r->title ?: $r->book), 0, 90),
                    'canonical_id' => $r->canonical_id,
                ];
            }
        }
        arsort($byReason);

        return [
            'run' => ['id' => $run->id, 'status' => $run->status, 'lanes' => $run->lanes,
                      'started_at' => $startedAt->toIso8601String()],
            'total' => count($rows) - array_sum($setAside),
            'converted' => $converted,
            'not_converted' => array_sum($byReason),
            'by_reason' => $byReason,
            'set_aside' => $setAside,
            'books' => $out,
        ];
    }
}
