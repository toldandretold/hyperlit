<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A shelf that INCLUDES other shelves (docs/shelf-sources.md): /a/marxism = /a/marxists-org +
 * /a/amin + /a/dos-santos + books added by hand.
 *
 *   shelf_sources        which shelves a shelf includes (written only by App\Services\Shelves\ShelfSources)
 *   shelf_items.via_shelf  the included shelf a row came from; NULL = added by hand
 *
 * Membership is materialised, so every reader of shelf_items (render, search, export, the
 * archive's "Authors so far") sees included books with no change. A row-level trigger keeps it
 * current through EVERY writer of shelf_items (there are a dozen): a book added to a source
 * joins each shelf that includes it (if the book is public), and a book removed from the source
 * it came through leaves — unless another included shelf still holds it, in which case the row
 * is handed to that one. SECURITY DEFINER because the writer's RLS context may not be allowed
 * to write the including shelf. ON CONFLICT DO NOTHING is also what stops a cycle (A includes B
 * includes A): a skipped insert fires no trigger. A book changing visibility is caught by the
 * nightly `shelves:sync-sources`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $appUser = env('DB_USERNAME', 'hyperlit_app');
        $db = DB::connection('pgsql_admin');

        $db->statement('ALTER TABLE shelf_items ADD COLUMN IF NOT EXISTS via_shelf uuid NULL');
        $db->statement('
            CREATE TABLE shelf_sources (
                shelf_id uuid NOT NULL REFERENCES shelves(id) ON DELETE CASCADE,
                source_shelf_id uuid NOT NULL REFERENCES shelves(id) ON DELETE CASCADE,
                created_at timestamp DEFAULT NOW(),
                PRIMARY KEY (shelf_id, source_shelf_id),
                CHECK (shelf_id <> source_shelf_id)
            )
        ');
        $db->statement('CREATE INDEX shelf_sources_source_idx ON shelf_sources (source_shelf_id)');
        $db->statement("REVOKE ALL ON shelf_sources FROM {$appUser}");
        $db->statement("GRANT SELECT ON shelf_sources TO {$appUser}");

        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION shelf_items_follow_sources() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
            DECLARE
                parent record;
                other uuid;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF EXISTS (SELECT 1 FROM shelf_sources WHERE source_shelf_id = NEW.shelf_id)
                       AND EXISTS (SELECT 1 FROM library WHERE book = NEW.book AND visibility = 'public') THEN
                        INSERT INTO shelf_items (shelf_id, book, added_at, via_shelf)
                        SELECT s.shelf_id, NEW.book, NOW(), NEW.shelf_id
                        FROM shelf_sources s WHERE s.source_shelf_id = NEW.shelf_id
                        ON CONFLICT DO NOTHING;
                    END IF;
                    RETURN NULL;
                END IF;

                -- DELETE: each shelf that held this book THROUGH the shelf it just left.
                FOR parent IN
                    SELECT si.shelf_id FROM shelf_items si
                    WHERE si.book = OLD.book AND si.via_shelf = OLD.shelf_id
                LOOP
                    SELECT s.source_shelf_id INTO other
                    FROM shelf_sources s
                    JOIN shelf_items held ON held.shelf_id = s.source_shelf_id AND held.book = OLD.book
                    WHERE s.shelf_id = parent.shelf_id AND s.source_shelf_id <> OLD.shelf_id
                    LIMIT 1;
                    IF other IS NOT NULL THEN
                        UPDATE shelf_items SET via_shelf = other WHERE shelf_id = parent.shelf_id AND book = OLD.book;
                    ELSE
                        DELETE FROM shelf_items WHERE shelf_id = parent.shelf_id AND book = OLD.book;
                    END IF;
                END LOOP;
                RETURN NULL;
            END;
            $$
        SQL);
        $db->statement('DROP TRIGGER IF EXISTS shelf_items_follow_sources_trg ON shelf_items');
        $db->statement('CREATE TRIGGER shelf_items_follow_sources_trg AFTER INSERT OR DELETE ON shelf_items
            FOR EACH ROW EXECUTE FUNCTION shelf_items_follow_sources()');
    }

    public function down(): void
    {
        $db = DB::connection('pgsql_admin');
        $db->statement('DROP TRIGGER IF EXISTS shelf_items_follow_sources_trg ON shelf_items');
        $db->statement('DROP FUNCTION IF EXISTS shelf_items_follow_sources()');
        $db->statement('DROP TABLE IF EXISTS shelf_sources');
        $db->statement('ALTER TABLE shelf_items DROP COLUMN IF EXISTS via_shelf');
    }
};
