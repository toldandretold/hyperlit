<?php

namespace App\Services\Books;

use App\Models\PgLibrary;
use Illuminate\Support\Collection;

/**
 * "Which other editions of this work can THIS viewer see" — ONE definition,
 * shared by the rail (BookVersionsController, the full list) and the hint the
 * library payload carries (DatabaseToIndexedDBController::getLibrary, counts
 * only), so the count a panel draws on its first frame and the list it opens
 * can never disagree about what an edition is.
 *
 * Two sets:
 *   - the translation FAMILY, one hop of lineage: the root (the book itself,
 *     or its immediate source when it IS a translation) plus every
 *     translation of that root;
 *   - other library versions of the same canonical_source, excluding the
 *     family.
 *
 * Every query runs on the DEFAULT (RLS) connection on purpose: "what may this
 * caller see" is exactly RLS's question, so a private translation counts and
 * lists only for its owner. Deleted rows are excluded by the visibility
 * column — RLS still shows a tombstone to its own creator, and `has_nodes`
 * stays true on one.
 */
class BookVersionsQuery
{
    /** Canonical siblings shown at most — a heavily-versioned work is a feed, not a rail. */
    public const MAX_CANONICAL_SIBLINGS = 12;

    /** The root of $book's translation family. */
    public static function rootOf(string $book, ?string $translatedFrom): string
    {
        return $translatedFrom ?: $book;
    }

    /** @return Collection<int, PgLibrary> the family, oldest first (root included when visible). */
    public static function family(string $rootId): Collection
    {
        return PgLibrary::where(fn ($q) => $q->where('book', $rootId)->orWhere('translated_from', $rootId))
            ->where('visibility', '!=', 'deleted')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * @param  array<int, string>  $exclude  books already listed (the family)
     * @return Collection<int, PgLibrary>
     */
    public static function canonicalSiblings(?string $canonicalSourceId, array $exclude): Collection
    {
        if (! $canonicalSourceId) {
            return collect();
        }

        return PgLibrary::where('canonical_source_id', $canonicalSourceId)
            ->whereNotIn('book', $exclude)
            ->where('has_nodes', true)
            ->where('visibility', '!=', 'deleted')
            ->orderByDesc('total_views')
            ->limit(self::MAX_CANONICAL_SIBLINGS)
            ->get();
    }

    /**
     * The first-frame hint: how many OTHER editions this viewer can see, split
     * by kind so the panel can name them, plus the original's id when $book is
     * a translation and the original is visible (the provenance note's link).
     * Sub-books have no editions.
     *
     * @return array{translations: int, versions: int, original: ?string}|null
     */
    public static function hint(string $book, ?string $translatedFrom, ?string $canonicalSourceId): ?array
    {
        if (str_contains($book, '/')) {
            return null;
        }
        $rootId = self::rootOf($book, $translatedFrom);
        $family = self::family($rootId)->pluck('book')->all();
        $others = array_values(array_filter($family, fn ($b) => $b !== $book));
        $translations = count(array_filter($others, fn ($b) => $b !== $rootId));
        $rootVisible = $rootId !== $book && in_array($rootId, $family, true);
        $siblings = self::canonicalSiblings($canonicalSourceId, array_unique([...$family, $book]))->count();

        return [
            'translations' => $translations,
            // The original of a translation is listed as a version of the work.
            'versions' => $siblings + ($rootVisible ? 1 : 0),
            'original' => $rootVisible ? $rootId : null,
        ];
    }
}
