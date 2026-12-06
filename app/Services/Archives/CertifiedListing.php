<?php

namespace App\Services\Archives;

use App\Models\ArchiveSource;
use App\Models\JournalSource;
use App\Services\CanonicalVersions\AutoVersionResolver;
use Illuminate\Support\Facades\DB;

/**
 * Certifying a collection LISTS its texts. A certified journal or archive is a
 * person vouching "these conversions are worth a visitor's time" — so its texts
 * belong in homepage search and the homepage feeds (`library.listed`), not only
 * on its own page. Before this, certify only put the collection's NAME on the
 * homepage: tripleC was certified with 8 of its 693 articles listed (prod,
 * 2026-12-06), because listing happened only per article on approve / ★
 * promote, and the marxists bulk import mints every book unlisted.
 *
 * ONE TEXT PER WORK. The collection is its SHELF: a journal's shelf holds the
 * one chosen version per article (canonical_source.auto_version_book — the
 * first lane imported unless ★ promoted another; JournalVersionPromoter swaps
 * shelf membership to match), an archive's shelf holds its works. As a
 * backstop, a member linked to a canonical is listed only if it IS that
 * canonical's chosen version, so a stray second lane on the shelf is never
 * listed beside the first.
 *
 * WHAT IS LISTED: public, content-bearing, unencrypted, SYSTEM-owned members
 * (harvested / imported works). A user's own book on a shelf is theirs to list.
 *
 * REVERSIBLE: rows listed here carry `listed_by_certify`; un-certifying unlists
 * exactly those, never a book listed for another reason. Idempotent and
 * set-based, so `collections:sync-certified-listing` can re-run it daily to
 * pick up texts that joined a certified collection after the certify press.
 */
class CertifiedListing
{
    /** List a certified collection's texts. @return int rows newly listed */
    public function listShelf(string $shelfId): int
    {
        return $this->listable($shelfId)
            ->update(['listed' => true, 'listed_by_certify' => true, 'updated_at' => now()]);
    }

    /** How many texts listShelf would list now (dry run). */
    public function countListable(string $shelfId): int
    {
        return $this->listable($shelfId)->count();
    }

    private function listable(string $shelfId): \Illuminate\Database\Query\Builder
    {
        $db = DB::connection('pgsql_admin');

        return $db->table('library')
            ->whereIn('book', $db->table('shelf_items')->where('shelf_id', $shelfId)->select('book'))
            ->where('visibility', 'public')
            ->where('has_nodes', true)
            ->where('listed', false)
            ->where('encrypted', false)
            ->where('creator', AutoVersionResolver::CREATOR)
            ->where(function ($q) {
                $q->whereNull('canonical_source_id')
                    ->orWhereExists(function ($c) {
                        $c->from('canonical_source')
                            ->whereColumn('canonical_source.id', 'library.canonical_source_id')
                            ->whereColumn('canonical_source.auto_version_book', 'library.book');
                    });
            });
    }

    /** Un-certify: unlist exactly what certification listed. @return int rows unlisted */
    public function unlistShelf(string $shelfId): int
    {
        $db = DB::connection('pgsql_admin');

        return $db->table('library')
            ->whereIn('book', $db->table('shelf_items')->where('shelf_id', $shelfId)->select('book'))
            ->where('listed_by_certify', true)
            ->update(['listed' => false, 'listed_by_certify' => false, 'updated_at' => now()]);
    }

    /** Apply a collection's certification state: list when certified, unlist when not. */
    public function apply(?string $shelfId, bool $certified): int
    {
        if (! $shelfId) {
            return 0;
        }

        return $certified ? $this->listShelf($shelfId) : $this->unlistShelf($shelfId);
    }

    /**
     * Every certified collection's shelf: certified journals and certified
     * archives. @return array<string, string> shelf_id => label
     */
    public function certifiedShelves(): array
    {
        $shelves = [];
        foreach (JournalSource::whereNotNull('certified_at')->whereNotNull('shelf_id')->get(['slug', 'shelf_id']) as $j) {
            $shelves[(string) $j->shelf_id] = 'journal ' . $j->slug;
        }
        foreach (ArchiveSource::whereNotNull('certified_at')->get(['slug', 'shelf_id']) as $a) {
            $shelves[(string) $a->shelf_id] = 'archive ' . $a->slug;
        }

        return $shelves;
    }
}
