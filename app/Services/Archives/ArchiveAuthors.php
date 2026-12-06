<?php

namespace App\Services\Archives;

use App\Models\ArchiveSource;
use App\Services\Shelves\AuthorShelf;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Authors so far" on a COLLECTION archive's hero (/a/marxists-org → Marx,
 * Engels, Lenin, …): the people this archive's public texts are linked to, each
 * linking to their own author page.
 *
 * Reads the identity tables, never the printed credit: a member's
 * `book_authors` row (written only by AuthorLinker) → `authors`, and only an
 * author whose author page EXISTS and is public (an `archive_sources` row of
 * author_id — AuthorShelf mints one once they have a readable book), so
 * every name is a working link. Counts are public, content-bearing books only,
 * matching ArchiveReadableCount::forArchivesPublic, so the result is
 * viewer-independent and safe to cache for everyone.
 *
 * An author page itself never gets the line (it IS one author).
 */
class ArchiveAuthors
{
    public const CACHE_PREFIX = 'archive-authors:v1:';

    private const CACHE_TTL = 900;

    private const CACHE_STALE_TTL = 86400;

    /** @return array<int, array{slug: string, name: string, count: int}> */
    public function forArchive(ArchiveSource $archive): array
    {
        if (AuthorShelf::isAuthorArchive($archive) || ! $archive->shelf_id) {
            return [];
        }

        return Cache::flexible(
            self::CACHE_PREFIX . $archive->id,
            [self::CACHE_TTL, self::CACHE_STALE_TTL],
            fn () => $this->build((string) $archive->shelf_id),
        );
    }

    /** @return array<int, array{slug: string, name: string, count: int}> */
    private function build(string $shelfId): array
    {
        return DB::connection('pgsql_admin')->table('shelf_items as si')
            ->join('library as l', 'l.book', '=', 'si.book')
            ->join('book_authors as ba', 'ba.book', '=', 'l.book')
            ->join('authors as a', 'a.id', '=', 'ba.author_id')
            // Only an author PAGE carries author_id (AuthorShelf, unique), so
            // this join alone means "has an /a/{slug} page".
            ->join('archive_sources as page', 'page.author_id', '=', 'a.id')
            ->join('shelves as ps', function ($j) {
                $j->on('ps.id', '=', 'page.shelf_id')->where('ps.visibility', '=', 'public');
            })
            ->where('si.shelf_id', $shelfId)
            ->where('l.visibility', 'public')
            ->where('l.has_nodes', true)
            ->where('ba.role', 'author')
            ->groupBy('page.slug', 'a.display_name', 'a.sort_name')
            ->orderByRaw('COUNT(DISTINCT l.book) DESC')
            ->orderByRaw('COALESCE(a.sort_name, a.display_name)')
            ->get([
                'page.slug',
                'a.display_name',
                DB::connection('pgsql_admin')->raw('COUNT(DISTINCT l.book) as n'),
            ])
            ->map(fn ($r) => ['slug' => (string) $r->slug, 'name' => (string) $r->display_name, 'count' => (int) $r->n])
            ->all();
    }
}
