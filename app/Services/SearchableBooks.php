<?php

namespace App\Services;

/**
 * THE predicate for "may this book appear in search results at all".
 *
 * A server-generated book (library.generated_kind, e.g. a saved
 * "Search: …" results book) is a copy of passages from other books: in
 * search it would echo back every query it was saved from. Excluded from
 * title, full-text and semantic search alike (semantic also never embeds it —
 * EmbeddingEligibility). Visibility/access is NOT this predicate's job; every
 * caller keeps its own access clause.
 */
class SearchableBooks
{
    /** SQL predicate on the library row aliased $l. */
    public static function sql(string $l = 'library'): string
    {
        return "{$l}.generated_kind IS NULL";
    }
}
