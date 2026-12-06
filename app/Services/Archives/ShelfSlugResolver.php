<?php

namespace App\Services\Archives;

use App\Models\ArchiveSource;
use App\Models\JournalSource;
use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\SourceHarvest\HarvestShelf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Readable slug → PUBLIC shelf uuid, for the operator consoles whose canonical
 * URL names a shelf by uuid (`/maintainer/shelf-import/{uuid}`,
 * `/maintainer/hypercites/shelf/{uuid}`). One resolver so both consoles accept
 * the same slugs — the "one console over two scopes" rule.
 *
 * Tried in order:
 *   1. a bare shelf uuid;
 *   2. an ARCHIVE slug (archive_sources — collection archives AND author pages);
 *   3. a SHELF slug, only when exactly one public shelf carries it (shelf slugs
 *      are unique per creator, not globally);
 *   4. a JOURNAL slug → that journal's "Cited by:" shelf, when one exists.
 *
 * The hypercite console checks for a journal scope BEFORE calling this, so a
 * journal slug there still opens the journal itself; only shelf-import, which
 * has no journal scope, reaches step 4.
 *
 * Reads on pgsql_admin: operator-only callers, and visibility is filtered here.
 */
class ShelfSlugResolver
{
    public function shelfIdFor(string $slug): ?string
    {
        $db = DB::connection('pgsql_admin');

        if (Str::isUuid($slug)) {
            return $db->table('shelves')->where('id', $slug)->where('visibility', 'public')->value('id');
        }

        $archive = ArchiveSource::where('slug', $slug)->first();
        if ($archive) {
            $shelfId = $db->table('shelves')
                ->where('id', $archive->shelf_id)
                ->where('visibility', 'public')
                ->value('id');
            if ($shelfId) {
                return $shelfId;
            }
        }

        $bySlug = $db->table('shelves')
            ->where('slug', $slug)
            ->where('visibility', 'public')
            ->limit(2)
            ->pluck('id');
        if ($bySlug->count() === 1) {
            return $bySlug->first();
        }

        return $this->citedShelfForJournalSlug($slug)?->id;
    }

    /** The "Cited by:" shelf minted for a journal's hypercite-console imports, if any. */
    public function citedShelfForJournalSlug(string $slug): ?object
    {
        $journal = JournalSource::where('slug', $slug)->first();
        if (! $journal) {
            return null;
        }

        return DB::connection('pgsql_admin')->table('shelves')
            ->where('creator', AutoVersionResolver::CREATOR)
            ->where('name', HarvestShelf::CITED_NAME_PREFIX . Str::limit((string) $journal->display_name, 230, '…'))
            ->where('visibility', 'public')
            ->first();
    }
}
