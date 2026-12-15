<?php

namespace App\Services\Authors;

use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Support\AuthorList;
use Illuminate\Support\Facades\DB;

/**
 * Books whose PRINTED credit (`library.author`) names a person, for the two maintainer commands
 * that put old uploads on author pages (docs/authors.md §"Linking by printed credit"):
 * `authors:candidates` (who is worth adding) and `authors:link-credits` (link them, after a dry
 * run). Never run at import time: a public upload credited "Karl Marx" is not, by that alone,
 * Marx's — the maintainer reads the dry run first.
 *
 * Only public, content-bearing root books; harvested system rows are left out unless asked for
 * (they are linked through their canonical record, not their credit).
 */
class PrintedCreditScan
{
    /**
     * @return \Illuminate\Support\LazyCollection<int, object{book: string, title: ?string, author: string, creator: ?string}>
     */
    public static function books(bool $includeSystem = false, ?string $creator = null, bool $unlinkedOnly = false)
    {
        $q = DB::connection('pgsql_admin')->table('library as l')
            ->where('l.visibility', 'public')->where('l.has_nodes', true)
            ->whereNotNull('l.author')->where('l.author', '!=', '')
            ->where('l.book', 'NOT LIKE', '%/%')
            ->select(['l.book', 'l.title', 'l.author', 'l.creator']);
        if (! $includeSystem) {
            $q->where(fn ($w) => $w->whereNull('l.creator')->orWhere('l.creator', '!=', AutoVersionResolver::CREATOR));
        }
        if ($creator !== null) {
            $q->where('l.creator', $creator);
        }
        if ($unlinkedOnly) {
            $q->whereNotExists(fn ($e) => $e->from('book_authors as ba')->whereColumn('ba.book', 'l.book'));
        }

        return $q->lazyById(500, 'l.book', 'book');
    }

    /** @return list<string> the names a credit prints, in order */
    public static function names(string $credit): array
    {
        if (AuthorList::isUuidAuthor($credit)) {
            return [];
        }
        // "Frank, A. G., et al." — the splitter keeps a trailing "et al." on the last name.
        $credit = (string) preg_replace('/[,;]?\s*\bet\.?\s*al\.?\s*$/iu', '', $credit);

        return array_values(array_filter(array_map('trim', AuthorList::split($credit)),
            fn ($n) => $n !== '' && ! preg_match('/^(et\.?\s*al\.?|anon(ymous)?|various|unknown|n\.?\s*d\.?)$/iu', $n)));
    }
}
