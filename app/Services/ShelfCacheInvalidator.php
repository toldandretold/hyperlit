<?php

namespace App\Services;

use App\Support\UserHomeBookNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ShelfCacheInvalidator
{
    /**
     * Flush all synthetic book nodes for a given shelf.
     * Deletes nodes for all sort variants (shelf_{id}_recent, shelf_{id}_views, etc.)
     */
    public function flush(string $shelfId): void
    {
        // A shelf that INCLUDES this one (shelf_sources) holds its books too, through the
        // shelf_items trigger, so its renders are stale whenever this one's are.
        $seen = [];
        $queue = [$shelfId];
        while ($queue) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $this->flushOne($id);
            foreach (DB::connection('pgsql_admin')->table('shelf_sources')->where('source_shelf_id', $id)->pluck('shelf_id') as $parent) {
                $queue[] = (string) $parent;
            }
        }
    }

    private function flushOne(string $shelfId): void
    {
        $pattern = 'shelf_' . $shelfId . '_%';

        $deleted = DB::connection('pgsql_admin')->table('nodes')
            ->where('book', 'LIKE', $pattern)
            ->delete();

        // Also delete the library records for synthetic books
        DB::connection('pgsql_admin')->table('library')
            ->where('book', 'LIKE', $pattern)
            ->delete();

        if ($deleted > 0) {
            Log::info('ShelfCacheInvalidator: flushed shelf cache', [
                'shelf_id' => $shelfId,
                'nodes_deleted' => $deleted,
            ]);
        }
    }

    /**
     * Flush system shelf synthetic books for a user (public/private/All home
     * pages). Called when a book is deleted to ensure the home page reflects
     * the change.
     */
    public function flushUserHomeShelves(string $username): void
    {
        $sanitized = UserHomeBookNames::sanitize($username);

        // Regeneration is handled by UserHomeServerController on next visit,
        // but we bump the timestamp to signal staleness. {u}All included —
        // it used to be missed, leaving the owner's default Library view
        // stale while public/private refreshed.
        DB::connection('pgsql_admin')->table('library')
            ->whereIn('book', [$sanitized, $sanitized . 'Private', $sanitized . 'All'])
            ->update(['timestamp' => round(microtime(true) * 1000)]);

        $this->flushUserHomeSortedVariants($username);
    }

    /**
     * Delete the rendered sorted-feed variants ({u}_{vis}_{sort}) for a user,
     * so the next sorted render rebuilds from live data. Set-based, explicit
     * names (never LIKE — a real book containing underscores must not match).
     * renderSortedFeed's cache check is nodes-existence, but the library rows
     * go too so a stale row can never be mistaken for a feed member.
     */
    public function flushUserHomeSortedVariants(string $username, ?array $visibilities = null): void
    {
        $sanitized = UserHomeBookNames::sanitize($username);
        $names = $visibilities === null
            ? UserHomeBookNames::sortedVariantNames($sanitized)
            : UserHomeBookNames::sortedVariantNamesFor($sanitized, $visibilities);

        DB::connection('pgsql_admin')->table('nodes')->whereIn('book', $names)->delete();
        DB::connection('pgsql_admin')->table('library')->whereIn('book', $names)->delete();
    }

    /**
     * Flush the render cache of every shelf that CONTAINS this book, without
     * removing the book from any shelf. Use when a book's library metadata
     * (title/author/visibility/…) changes: shelf synthetic books cache the
     * rendered cards, so without this they keep showing stale metadata until the
     * shelf is otherwise mutated. The cards regenerate (joining `library` afresh)
     * on the next render.
     *
     * Returns the affected shelf IDs.
     */
    public function flushShelvesContaining(string $book): array
    {
        $shelfIds = DB::connection('pgsql_admin')->table('shelf_items')
            ->where('book', $book)
            ->distinct()
            ->pluck('shelf_id')
            ->toArray();

        foreach ($shelfIds as $shelfId) {
            $this->flush($shelfId);
        }

        return $shelfIds;
    }

    /**
     * Remove a book from all shelves it belongs to.
     * Returns the shelf IDs that were affected so callers can flush them.
     */
    public function removeBookFromAllShelves(string $book): array
    {
        $affectedShelfIds = DB::connection('pgsql_admin')->table('shelf_items')
            ->where('book', $book)
            ->pluck('shelf_id')
            ->toArray();

        if (!empty($affectedShelfIds)) {
            DB::connection('pgsql_admin')->table('shelf_items')
                ->where('book', $book)
                ->delete();

            foreach ($affectedShelfIds as $shelfId) {
                $this->flush($shelfId);
            }
        }

        // Also remove from shelf_pins
        DB::connection('pgsql_admin')->table('shelf_pins')
            ->where('book', $book)
            ->delete();

        return $affectedShelfIds;
    }
}
