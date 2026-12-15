<?php

namespace App\Services\Shelves;

use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\ShelfCacheInvalidator;
use Illuminate\Support\Facades\DB;

/**
 * A shelf that includes whole other shelves (docs/shelf-sources.md) — THE single writer of
 * `shelf_sources`, and of `shelf_items` rows that came through one (`via_shelf`).
 *
 * /a/marxism = /a/marxists-org + /a/amin + /a/dos-santos + critiques added by hand. Because an
 * author page is a shelf, "this author belongs here" is just "include their shelf".
 *
 * Only the included shelves' PUBLIC books join. Books added by hand (`via_shelf` NULL) are never
 * touched, and excluding a shelf removes only what came through it (a book another included
 * shelf also holds stays, handed to that shelf). Day to day the `shelf_items_follow_sources`
 * trigger keeps membership current through every other writer; `sync()` is the full
 * recomputation — on include/exclude, and nightly (`shelves:sync-sources`) for books whose
 * visibility changed since.
 */
class ShelfSources
{
    private static function db()
    {
        return DB::connection('pgsql_admin');
    }

    /** Can this shelf RECEIVE included shelves? Not a shelf whose membership a system writer owns. */
    public static function canInclude(object $shelf): bool
    {
        return ! ShelfKinds::isSystem($shelf);
    }

    /**
     * Include $source in $shelf. The caller has already decided $shelf is the user's to edit;
     * here: $source must be readable by them — public, or their own.
     *
     * @return array{ok: bool, error?: string, added?: int}
     */
    public static function include(object $shelf, object $source, ?string $username): array
    {
        if (! self::canInclude($shelf)) {
            return ['ok' => false, 'error' => 'This shelf is kept up to date automatically; it can\'t include other shelves.'];
        }
        if ((string) $source->id === (string) $shelf->id) {
            return ['ok' => false, 'error' => 'A shelf can\'t include itself.'];
        }
        $readable = ($source->visibility ?? null) === 'public'
            || ($username !== null && $source->creator === $username);
        if (! $readable) {
            return ['ok' => false, 'error' => 'That shelf is private.'];
        }

        self::db()->table('shelf_sources')->insertOrIgnore([
            'shelf_id' => $shelf->id, 'source_shelf_id' => $source->id, 'created_at' => now(),
        ]);
        $added = self::sync((string) $shelf->id);

        return ['ok' => true, 'added' => $added];
    }

    /** @return int how many books left the shelf */
    public static function exclude(string $shelfId, string $sourceId): int
    {
        self::db()->table('shelf_sources')->where('shelf_id', $shelfId)->where('source_shelf_id', $sourceId)->delete();
        $before = self::db()->table('shelf_items')->where('shelf_id', $shelfId)->count();
        self::sync($shelfId);

        return max(0, $before - self::db()->table('shelf_items')->where('shelf_id', $shelfId)->count());
    }

    /**
     * Recompute the included part of one shelf, set-based: every public book an included shelf
     * holds is a member; a row that came through a shelf that no longer provides it is handed to
     * one that does, or removed. Hand-added rows are never touched.
     *
     * @return int rows added
     */
    public static function sync(string $shelfId): int
    {
        $db = self::db();
        $provided = '
            SELECT DISTINCT ON (si.book) si.book, si.shelf_id AS via
            FROM shelf_sources s
            JOIN shelf_items si ON si.shelf_id = s.source_shelf_id
            JOIN library l ON l.book = si.book AND l.visibility = \'public\'
            WHERE s.shelf_id = ?
            ORDER BY si.book, s.created_at, si.shelf_id';

        $added = $db->transaction(function () use ($db, $shelfId, $provided) {
            // A row whose source no longer provides it: hand it to one that does…
            $db->statement("
                UPDATE shelf_items t SET via_shelf = p.via
                FROM ({$provided}) p
                WHERE t.shelf_id = ? AND t.book = p.book AND t.via_shelf IS NOT NULL
                  AND NOT EXISTS (
                      SELECT 1 FROM shelf_sources s2
                      JOIN shelf_items h ON h.shelf_id = s2.source_shelf_id AND h.book = t.book
                      JOIN library l2 ON l2.book = t.book AND l2.visibility = 'public'
                      WHERE s2.shelf_id = t.shelf_id AND s2.source_shelf_id = t.via_shelf)", [$shelfId, $shelfId]);
            // …or let it go.
            $db->statement("
                DELETE FROM shelf_items t
                WHERE t.shelf_id = ? AND t.via_shelf IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM ({$provided}) p WHERE p.book = t.book)", [$shelfId, $shelfId]);

            return $db->affectingStatement("
                INSERT INTO shelf_items (shelf_id, book, added_at, via_shelf)
                SELECT ?, p.book, NOW(), p.via FROM ({$provided}) p
                ON CONFLICT DO NOTHING", [$shelfId, $shelfId]);
        });

        (new ShelfCacheInvalidator())->flush($shelfId);
        $db->table('shelves')->where('id', $shelfId)->update(['updated_at' => now()]);

        return $added;
    }

    /** Every shelf that includes another, re-synced (the nightly backstop). @return array<string, int> */
    public static function syncAll(): array
    {
        $out = [];
        foreach (self::db()->table('shelf_sources')->distinct()->pluck('shelf_id') as $id) {
            $out[(string) $id] = self::sync((string) $id);
        }

        return $out;
    }

    /**
     * The shelves $shelfId includes, with how many of its books came through each.
     *
     * @return list<array{id: string, name: string, url: ?string, books: int}>
     */
    public static function listFor(string $shelfId): array
    {
        return self::db()->table('shelf_sources as s')
            ->join('shelves as sh', 'sh.id', '=', 's.source_shelf_id')
            ->leftJoin('archive_sources as a', 'a.shelf_id', '=', 'sh.id')
            ->where('s.shelf_id', $shelfId)
            ->orderBy('s.created_at')
            ->get(['sh.id', 'sh.name', 'a.slug', 'a.display_name'])
            ->map(fn ($r) => [
                'id' => (string) $r->id,
                'name' => (string) ($r->display_name ?: $r->name),
                'url' => $r->slug ? '/a/' . $r->slug : null,
                'books' => self::db()->table('shelf_items')->where('shelf_id', $shelfId)->where('via_shelf', $r->id)->count(),
            ])->all();
    }

    /**
     * A shelf named by its id, an /a/{slug} archive page (with or without the "/a/", or as a full
     * URL). Looked up past RLS: readability is decided by include().
     */
    public static function resolve(string $ref): ?object
    {
        $ref = trim($ref);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $ref)) {
            return self::db()->table('shelves')->where('id', $ref)->first();
        }
        $slug = (string) preg_replace('#^(https?://[^/]+)?/?(a/)?#i', '', $ref);
        $slug = trim(strtok($slug, '?#') ?: '', '/');
        if ($slug === '') {
            return null;
        }
        $shelfId = self::db()->table('archive_sources')->where('slug', $slug)->value('shelf_id');

        return $shelfId ? self::db()->table('shelves')->where('id', $shelfId)->first() : null;
    }

    /**
     * The shelf a user may give sources to: their own, or (an admin) a system-owned collection.
     */
    public static function editableShelf(string $shelfId, ?object $user): ?object
    {
        if (! $user) {
            return null;
        }
        $shelf = self::db()->table('shelves')->where('id', $shelfId)->first();
        if (! $shelf) {
            return null;
        }
        if ($shelf->creator === $user->name) {
            return $shelf;
        }

        return ($user->isAdmin() && $shelf->creator === AutoVersionResolver::CREATOR) ? $shelf : null;
    }
}
