<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Where an archive's texts were taken FROM (marxists.org, ris.org.in …). The
 * archive panel's Librarian line links to it ("Maintained by Marxists Internet
 * Archive maintainers" → marxists.org), consistent with every text linking back
 * to its own source page. Set in the shelf-import console's archive-page
 * editor; NULL for curated shelves and author pages, which have no one origin.
 *
 * Backfills the marxists.org archive, whose origin is a fact of how it is built
 * (MarxistsArchive::SOURCE_URL).
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('pgsql_admin');
        $db->statement('ALTER TABLE archive_sources ADD COLUMN IF NOT EXISTS source_url varchar(2048) NULL');
        $db->table('archive_sources')->where('slug', 'marxists-org')->whereNull('source_url')
            ->update(['source_url' => 'https://www.marxists.org/']);
    }

    public function down(): void
    {
        DB::connection('pgsql_admin')->statement('ALTER TABLE archive_sources DROP COLUMN IF EXISTS source_url');
    }
};
