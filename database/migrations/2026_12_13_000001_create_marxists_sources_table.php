<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The marxists.org authors the bulk import can list, beyond the ones written into
 * MarxistsArchive::AUTHORS (docs/marxists-import.md). `marxists:add-author` writes a row, so adding
 * Stalin or Bakunin is a command, not a code change.
 *
 * Operator data: written only by `marxists:add-author` on pgsql_admin; the app role reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $appUser = env('DB_USERNAME', 'hyperlit_app');
        $db = DB::connection('pgsql_admin');

        $db->statement('
            CREATE TABLE marxists_sources (
                slug varchar(100) PRIMARY KEY,
                label varchar(255) NOT NULL,
                listing_url varchar(2048) NOT NULL,
                selected_url varchar(2048) NULL,
                default_credit varchar(255) NULL,
                created_at timestamp DEFAULT NOW(),
                updated_at timestamp DEFAULT NOW()
            )
        ');
        $db->statement("REVOKE ALL ON marxists_sources FROM {$appUser}");
        $db->statement("GRANT SELECT ON marxists_sources TO {$appUser}");
    }

    public function down(): void
    {
        DB::connection('pgsql_admin')->statement('DROP TABLE IF EXISTS marxists_sources');
    }
};
