<?php

namespace App\Services\JournalHarvest;

use App\Models\CanonicalSource;
use App\Services\BookDeletionService;
use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\OpenAlex\OpenAlexMergeResolver;
use App\Services\Shelves\ShelfKinds;
use App\Services\SourceHarvest\HarvestShelf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One article, two canonicals, two complete copies — merged into one, on OpenAlex's say-so.
 *
 * How it happened (investigated 2026-12-01, confirmed on prod): when tripleC was enumerated on
 * 2026-08-17, OpenAlex listed each of its early articles TWICE — one work per DOI, the current
 * `10.31269/triplec.v12i1.503` (W2169505014) and the old page-range `10.31269/vol12iss1pp238-264`
 * (W4239293103). Enumeration keys records on DOI / OpenAlex id, so each became its own canonical
 * (all 252 old-style records date from that one run), and the harness fetched both — nearly always
 * the same file from triple-c.at. OpenAlex has since MERGED its duplicates: W4239293103 now answers
 * as W2169505014. Nothing on our side ever noticed, so the retired record and its copy stayed.
 *
 * So OpenAlex decides, never the PDF bytes, the text or the title. For each record in a journal:
 *   - its id still live → nothing to do;
 *   - retired, and the survivor is ANOTHER record of ours → a duplicate: the survivor is kept;
 *   - retired, survivor not held → `refresh`: the record takes the surviving id, nothing deleted;
 *   - the lookup failed → `unchecked`, never acted on.
 * A duplicate is merged only when nothing is lost: if readers have used its copy (highlights,
 * hypercites, a person's shelf, likes), or the survivor has no copy of its own, it goes to review.
 *
 * The merge, for the duplicate:
 *   - each of its lanes is deleted the ordinary way (BookDeletionService) and stamped
 *     `library.merged_into` = the survivor's lane, so its URL 301s instead of answering 410;
 *   - the canonical is stamped `duplicate_of` = survivor — the harvest skips it from then on — and
 *     its `auto_version_book` points at the survivor's book, so a citation resolved through the
 *     second DOI still opens the text. The DOI row stays, as the work's alternate identifier.
 */
class DuplicateLaneMerger
{
    public function __construct(private OpenAlexMergeResolver $resolver) {}

    /**
     * Every record in the journal whose OpenAlex id is retired, with a verdict.
     *
     * @return list<array{verdict: string, reason: string, keeper: ?object, other: object, current: ?string}>
     */
    public function findPairs(string $journalSourceId): array
    {
        $records = DB::connection('pgsql_admin')->table('canonical_source')
            ->where('journal_source_id', $journalSourceId)
            ->whereNull('duplicate_of')
            ->whereNotNull('openalex_id')
            ->get(['id', 'doi', 'title', 'year', 'openalex_id', 'auto_version_book', 'created_at']);

        $byId = [];
        foreach ($records as $r) {
            $byId[OpenAlexMergeResolver::shortId((string) $r->openalex_id)] = $r;
        }
        $current = $this->resolver->currentIds(array_keys($byId));

        $out = [];
        foreach ($byId as $id => $record) {
            $now = $current[$id] ?? null;
            if ($now === $id) {
                continue;
            }
            $out[] = $this->judge($record, $now, $now !== null ? ($byId[$now] ?? null) : null);
        }

        return $out;
    }

    /** @return array{verdict: string, reason: string, keeper: ?object, other: object, current: ?string} */
    private function judge(object $record, ?string $now, ?object $survivor): array
    {
        $base = ['keeper' => $survivor, 'other' => $record, 'current' => $now];
        if ($now === null) {
            return ['verdict' => 'unchecked', 'reason' => 'OpenAlex did not answer for ' . $record->openalex_id] + $base;
        }
        if (! $survivor) {
            return ['verdict' => 'refresh', 'reason' => "OpenAlex merged {$record->openalex_id} into {$now}, which we do not hold"] + $base;
        }
        $merged = "OpenAlex merged {$record->openalex_id} into {$now}";
        if ($this->lanes($record->id)->isEmpty()) {
            return ['verdict' => 'merge', 'reason' => "{$merged}; the duplicate has no copy"] + $base;
        }
        if ($this->lanes($survivor->id)->isEmpty()) {
            return ['verdict' => 'review', 'reason' => "{$merged}, but the surviving record has no copy of its own"] + $base;
        }
        if (($n = $this->activity($record->id)) > 0) {
            return ['verdict' => 'review', 'reason' => "{$merged}, but readers have used the duplicate's copy ({$n})"] + $base;
        }

        return ['verdict' => 'merge', 'reason' => $merged] + $base;
    }

    /**
     * Act on one judged record: merge a `merge`, re-key a `refresh`. Nothing else is ever touched.
     *
     * @return array{merged: list<string>, redirects: array<string,string>}
     */
    public function apply(array $pair): array
    {
        return match ($pair['verdict']) {
            'merge' => $this->merge($pair),
            'refresh' => $this->refresh($pair),
            default => throw new \LogicException('Not acted on: ' . $pair['reason']),
        };
    }

    private function refresh(array $pair): array
    {
        CanonicalSource::where('id', $pair['other']->id)->update(['openalex_id' => $pair['current'], 'updated_at' => now()]);

        return ['merged' => [], 'redirects' => []];
    }

    private function merge(array $pair): array
    {
        $db = DB::connection('pgsql_admin');
        $keeper = $pair['keeper'];
        $other = $pair['other'];

        $keeperLanes = $this->lanes($keeper->id);
        $keeperBook = $keeper->auto_version_book ?: ($keeperLanes->first()->book ?? null);

        $redirects = [];
        foreach ($this->lanes($other->id) as $lane) {
            // The survivor's lane of the same kind when there is one (a pdf lane to a pdf lane),
            // else its promoted version.
            $target = optional($keeperLanes->firstWhere('foundation_source', $lane->foundation_source))->book ?? $keeperBook;
            (new BookDeletionService())->useConnection($db)->deleteBook($lane->book);
            $db->table('library')->where('book', $lane->book)->update(['merged_into' => $target]);
            $redirects[$lane->book] = $target;
        }

        // Through the model's (default) connection: deleteBook has just re-resolved this record's
        // pointer there (CanonicalVersionSync), and an admin-connection write behind that open
        // write blocks on its row lock. canonical_source has no RLS.
        CanonicalSource::where('id', $other->id)->update([
            'duplicate_of'      => $keeper->id,
            'auto_version_book' => $keeperBook,
            'updated_at'        => now(),
        ]);

        Log::info('Duplicate lanes merged (OpenAlex merge)', [
            'keeper' => $keeper->id, 'keeper_openalex' => $keeper->openalex_id, 'keeper_doi' => $keeper->doi,
            'duplicate' => $other->id, 'duplicate_openalex' => $other->openalex_id, 'duplicate_doi' => $other->doi,
            'redirects' => $redirects,
        ]);

        return ['merged' => array_keys($redirects), 'redirects' => $redirects];
    }

    /**
     * The prevention half, after enumeration: the records of this journal that the enumeration did
     * NOT return are the ones whose id may have been retired since. Check just those; re-key the
     * ones whose survivor we don't hold, mark copy-less duplicates, and count the duplicates WITH
     * a copy for the merge command — deleting a copy is never a side effect of enumerating.
     *
     * @param  list<string>  $seenIds  OpenAlex ids the enumeration just returned
     * @return array{refreshed: int, marked: int, to_merge: int}
     */
    public function reconcileAfterEnumeration(string $journalSourceId, array $seenIds): array
    {
        $seen = array_flip(array_map([OpenAlexMergeResolver::class, 'shortId'], $seenIds));
        $stats = ['refreshed' => 0, 'marked' => 0, 'to_merge' => 0];

        $records = DB::connection('pgsql_admin')->table('canonical_source')
            ->where('journal_source_id', $journalSourceId)
            ->whereNull('duplicate_of')
            ->whereNotNull('openalex_id')
            ->get(['id', 'doi', 'title', 'year', 'openalex_id', 'auto_version_book', 'created_at']);
        $byId = [];
        foreach ($records as $r) {
            $byId[OpenAlexMergeResolver::shortId((string) $r->openalex_id)] = $r;
        }
        $unseen = array_values(array_filter(array_keys($byId), fn ($id) => ! isset($seen[$id])));
        if (! $unseen) {
            return $stats;
        }

        foreach ($this->resolver->currentIds($unseen) as $id => $now) {
            if ($now === null || $now === $id) {
                continue;
            }
            $pair = $this->judge($byId[$id], $now, $byId[$now] ?? null);
            if ($pair['verdict'] === 'refresh') {
                $this->refresh($pair);
                $stats['refreshed']++;
            } elseif ($pair['verdict'] === 'merge' && $this->lanes($byId[$id]->id)->isEmpty()) {
                $this->merge($pair);   // no copy: marking it deletes nothing
                $stats['marked']++;
            } else {
                $stats['to_merge']++;
            }
        }

        return $stats;
    }

    private function lanes(string $canonicalId)
    {
        return DB::connection('pgsql_admin')->table('library')
            ->where('canonical_source_id', $canonicalId)
            ->where('book', 'not like', '%/%')
            ->where(fn ($q) => $q->whereNull('visibility')->orWhere('visibility', '!=', 'deleted'))
            ->orderBy('created_at')
            ->get(['book', 'foundation_source']);
    }

    /**
     * What a merge would throw away: highlights and hypercites on any of the copy's lanes (in both
     * directions), a place on a PERSON's shelf (the journal's own shelf is the harvest's), likes.
     * Reads are not counted — visitors read both copies, and a read survives a redirect.
     */
    private function activity(string $canonicalId): int
    {
        $books = $this->lanes($canonicalId)->pluck('book')->all();
        if (! $books) {
            return 0;
        }
        $db = DB::connection('pgsql_admin');
        $count = fn (string $table) => $db->table($table)->whereIn('book', $books)->count();
        $n = $count('hyperlights') + $count('hypercites') + $count('book_likes')
            // A person's shelf — not a journal's own shelf (journal_sources.shelf_id, owned by
            // whoever harvested it, and holding every lane of both copies) nor a system kind.
            + $db->table('shelf_items as si')->join('shelves as s', 's.id', '=', 'si.shelf_id')
                ->whereIn('si.book', $books)
                ->where('s.creator', '!=', AutoVersionResolver::CREATOR)
                ->whereNotIn('s.kind', ShelfKinds::SYSTEM)
                ->whereNotIn('s.id', $db->table('journal_sources')->whereNotNull('shelf_id')->select('shelf_id'))
                // …nor an import-cases review shelf (a maintainer's local triage list).
                ->where('s.name', 'not like', HarvestShelf::CASE_NAME_PREFIX . '%')
                ->count();
        foreach ($books as $book) {
            $n += $db->table('hypercites')->where('citedIN', 'like', '%' . addcslashes($book, '%_\\') . '%')->count();
        }

        return $n;
    }
}
