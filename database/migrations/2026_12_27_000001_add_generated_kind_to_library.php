<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * library.generated_kind — a book the SERVER wrote for a user out of other
 * books' text (today only 'search_results': a saved search, see
 * App\Services\Books\SearchResultsBook). Such a book is a copy of passages
 * that already exist elsewhere, so it must never surface in search (it would
 * echo every query it was saved from) or be embedded.
 *
 * A dedicated column, NOT library.type (that is the citation's bibtex entry
 * type, editable in the source panel) and NOT raw_json.type (the library
 * upsert merges the client's payload — top-level `type` included — over
 * raw_json, so the first edit would erase it). No client write path names
 * this column, so only the server can set or clear it.
 *
 * NULL = an ordinary book. Read via App\Services\SearchableBooks::sql() and
 * EmbeddingEligibility.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('pgsql_admin');
        $db->statement('ALTER TABLE library ADD COLUMN IF NOT EXISTS generated_kind varchar(32) NULL');

        // Saved searches written before the column existed: the private
        // "Search: …" books filed on their owner's "Search results" shelf.
        $db->statement("
            UPDATE library l SET generated_kind = 'search_results'
            FROM shelf_items si JOIN shelves s ON s.id = si.shelf_id
            WHERE si.book = l.book
              AND s.name = 'Search results' AND s.creator = l.creator
              AND l.title LIKE 'Search: %' AND l.generated_kind IS NULL
        ");
        // ...and any vectors they already picked up.
        $db->statement("
            UPDATE nodes SET embedding = NULL
            WHERE embedding IS NOT NULL
              AND book IN (SELECT book FROM library WHERE generated_kind IS NOT NULL)
        ");
    }

    public function down(): void
    {
        DB::connection('pgsql_admin')->statement('ALTER TABLE library DROP COLUMN IF EXISTS generated_kind');
    }
};
