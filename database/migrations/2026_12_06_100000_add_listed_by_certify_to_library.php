<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Certifying a journal or archive now LISTS its texts (homepage search and
 * feeds) — App\Services\Collections\CertifiedListing. This flag records which
 * rows were listed BY a certification, so un-certifying reverses exactly those
 * and never unlists a book someone listed for another reason (a promote, an
 * approve, a user's own listing).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql_admin')->statement(
            'ALTER TABLE library ADD COLUMN IF NOT EXISTS listed_by_certify boolean NOT NULL DEFAULT false'
        );
    }

    public function down(): void
    {
        DB::connection('pgsql_admin')->statement('ALTER TABLE library DROP COLUMN IF EXISTS listed_by_certify');
    }
};
