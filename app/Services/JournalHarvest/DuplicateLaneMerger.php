<?php

namespace App\Services\JournalHarvest;

use App\Models\CanonicalSource;
use App\Services\BookDeletionService;
use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\Shelves\ShelfKinds;
use App\Services\SourceHarvest\HarvestShelf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * One article, two canonicals, two complete copies — merged into one.
 *
 * tripleC deposited its early articles at Crossref twice, under an old page-range DOI
 * ("10.31269/vol12iss1pp238-264") and the later scheme ("10.31269/triplec.v12i1.503"). OpenAlex
 * lists both, enumeration made a canonical of each, and the harvest fetched, OCR'd and published
 * the same PDF twice. The versioning system could not see it: it groups copies of a work BY
 * canonical, and a second DOI reads as a second work. Readers met every such article twice, and
 * the conversion lint counted every problem in it twice.
 *
 * A pair is two canonicals of ONE journal with the same title (folded) and year whose PDFs are
 * byte-identical. Anything less certain — different files, a missing PDF, reader activity on both
 * copies — is reported for a person to decide and never merged.
 *
 * The merge keeps one canonical (the keeper) and, for the other:
 *   - each of its lanes is deleted the ordinary way (BookDeletionService) and stamped
 *     `library.merged_into` = the keeper's lane, so its URL 301s instead of answering 410;
 *   - the canonical is stamped `duplicate_of` = keeper — the harvest skips it from then on — and
 *     its `auto_version_book` points at the keeper's book, so a citation resolved through the
 *     second DOI still opens the text. The DOI row stays, as the work's alternate identifier.
 */
class DuplicateLaneMerger
{
    /** A later-scheme DOI, preferred as the keeper when nothing else decides. */
    private const OLD_SCHEME_DOI = '~/vol\d+iss\d+~i';

    /**
     * Every candidate pair in a journal, each with a verdict.
     *
     * @return list<array{verdict: string, reason: string, keeper: ?object, other: ?object, members: list<object>}>
     */
    public function findPairs(string $journalSourceId): array
    {
        $db = DB::connection('pgsql_admin');
        $canonicals = $db->table('canonical_source')
            ->where('journal_source_id', $journalSourceId)
            ->whereNull('duplicate_of')
            ->get(['id', 'doi', 'title', 'year', 'auto_version_book', 'cited_by_count', 'created_at']);

        $groups = [];
        foreach ($canonicals as $c) {
            $key = self::titleKey((string) $c->title);
            if ($key === '') {
                continue;
            }
            $groups[$key . '|' . ($c->year ?? '')][] = $c;
        }

        $out = [];
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            $out[] = $this->judge(array_values($members));
        }

        return $out;
    }

    /**
     * Merge one judged pair. Only a `merge` verdict is ever acted on.
     *
     * @return array{merged: list<string>, redirects: array<string,string>}
     */
    public function merge(array $pair): array
    {
        if ($pair['verdict'] !== 'merge') {
            throw new \LogicException('Only a merge verdict is merged: ' . $pair['reason']);
        }
        $db = DB::connection('pgsql_admin');
        $keeper = $pair['keeper'];
        $other = $pair['other'];

        $keeperLanes = $this->lanes($keeper->id);
        $keeperBook = $keeper->auto_version_book ?: ($keeperLanes->first()->book ?? null);

        $redirects = [];
        foreach ($this->lanes($other->id) as $lane) {
            // The keeper's lane of the same kind when there is one (a pdf lane to a pdf lane),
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

        Log::info('Duplicate lanes merged', [
            'keeper' => $keeper->id, 'keeper_doi' => $keeper->doi,
            'duplicate' => $other->id, 'duplicate_doi' => $other->doi, 'redirects' => $redirects,
        ]);

        return ['merged' => array_keys($redirects), 'redirects' => $redirects];
    }

    /** Below this a title is too generic to identify a work on its own ("Editorial", "Book Review"). */
    public const MIN_TITLE_KEY = 25;

    /**
     * The prevention half, run at enumeration: a record the harvest has not fetched yet that is
     * the same work as one already enumerated — same journal, same DOI registrant, same year, same
     * (non-generic) title, different DOI — is marked `duplicate_of` it, so no lane is ever minted
     * for it. Only a record with NO lanes is touched: marking one that already has a copy would
     * hide it from the harvest without merging it, which is the merge command's job.
     *
     * @return ?string the keeper's id when the record was marked
     */
    public function markIfDuplicate(string $canonicalId): ?string
    {
        $db = DB::connection('pgsql_admin');
        $c = $db->table('canonical_source')->where('id', $canonicalId)
            ->first(['id', 'doi', 'title', 'year', 'journal_source_id', 'duplicate_of']);
        if (! $c || $c->duplicate_of || ! $c->journal_source_id || ! $c->doi
            || $db->table('library')->where('canonical_source_id', $c->id)->exists()) {
            return null;
        }
        $key = self::titleKey((string) $c->title);
        if (mb_strlen($key) < self::MIN_TITLE_KEY) {
            return null;
        }
        $registrant = strtolower(strtok((string) $c->doi, '/'));

        $match = $db->table('canonical_source')
            ->where('journal_source_id', $c->journal_source_id)
            ->where('id', '!=', $c->id)
            ->whereNull('duplicate_of')
            ->when($c->year === null, fn ($q) => $q->whereNull('year'), fn ($q) => $q->where('year', $c->year))
            ->whereRaw('lower(doi) like ?', [$registrant . '/%'])
            ->whereRaw('lower(doi) != ?', [strtolower((string) $c->doi)])
            ->orderBy('created_at')
            ->get(['id', 'title', 'auto_version_book'])
            ->first(fn ($o) => self::titleKey((string) $o->title) === $key);
        if (! $match) {
            return null;
        }

        $db->table('canonical_source')->where('id', $c->id)->update([
            'duplicate_of' => $match->id,
            'auto_version_book' => $match->auto_version_book,
            'updated_at' => now(),
        ]);
        Log::info('Enumerated record marked as a duplicate DOI of an existing work', [
            'duplicate' => $c->id, 'doi' => $c->doi, 'keeper' => $match->id,
        ]);

        return $match->id;
    }

    /** The folded title two records of one work share. Public for the enumeration guard. */
    public static function titleKey(string $title): string
    {
        $t = mb_strtolower(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5));

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $t) ?? '';
    }

    /** @param list<object> $members */
    private function judge(array $members): array
    {
        $base = ['keeper' => null, 'other' => null, 'members' => $members];
        if (count($members) > 2) {
            return ['verdict' => 'review', 'reason' => count($members) . ' records share this title and year'] + $base;
        }
        [$a, $b] = $members;

        $pdfA = $this->pdfHash($a);
        $pdfB = $this->pdfHash($b);
        if ($pdfA === null || $pdfB === null) {
            return ['verdict' => 'review', 'reason' => 'a copy has no PDF on disk to compare'] + $base;
        }
        if ($pdfA !== $pdfB) {
            return ['verdict' => 'review', 'reason' => 'same title and year, but the PDFs differ'] + $base;
        }

        $actA = $this->activity($a->id);
        $actB = $this->activity($b->id);
        if ($actA > 0 && $actB > 0) {
            return ['verdict' => 'review', 'reason' => "reader activity on both copies ({$actA} / {$actB})"] + $base;
        }

        [$keeper, $other, $why] = match (true) {
            $actA > 0 => [$a, $b, 'the copy readers have used'],
            $actB > 0 => [$b, $a, 'the copy readers have used'],
            default   => $this->byDoiScheme($a, $b),
        };

        return ['verdict' => 'merge', 'reason' => "identical PDF; keeping {$why}", 'keeper' => $keeper, 'other' => $other, 'members' => $members];
    }

    /** @return array{0: object, 1: object, 2: string} */
    private function byDoiScheme(object $a, object $b): array
    {
        $oldA = (bool) preg_match(self::OLD_SCHEME_DOI, (string) $a->doi);
        $oldB = (bool) preg_match(self::OLD_SCHEME_DOI, (string) $b->doi);
        if ($oldA !== $oldB) {
            return $oldA ? [$b, $a, 'the current-scheme DOI'] : [$a, $b, 'the current-scheme DOI'];
        }
        if ((int) $a->cited_by_count !== (int) $b->cited_by_count) {
            return (int) $a->cited_by_count > (int) $b->cited_by_count
                ? [$a, $b, 'the more-cited record'] : [$b, $a, 'the more-cited record'];
        }

        return strcmp((string) $a->created_at, (string) $b->created_at) <= 0
            ? [$a, $b, 'the older record'] : [$b, $a, 'the older record'];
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

    private function pdfHash(object $canonical): ?string
    {
        foreach ($this->lanes($canonical->id) as $lane) {
            $pdf = resource_path("markdown/{$lane->book}/original.pdf");
            if (File::exists($pdf)) {
                return md5_file($pdf) ?: null;
            }
        }

        return null;
    }

    /**
     * What a merge would throw away: highlights and hypercites on any of the copy's lanes (in both
     * directions), a place on a PERSON's shelf (the journal's own shelf is the harvest's), pins,
     * likes. Reads are not counted — visitors read both copies, and a read survives a redirect.
     */
    private function activity(string $canonicalId): int
    {
        $books = $this->lanes($canonicalId)->pluck('book')->all();
        if (! $books) {
            return 0;
        }
        $db = DB::connection('pgsql_admin');
        $n = $db->table('hyperlights')->whereIn('book', $books)->count()
            + $db->table('hypercites')->whereIn('book', $books)->count()
            + $db->table('pinned_books')->whereIn('book', $books)->count()
            + $db->table('book_likes')->whereIn('book', $books)->count()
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
