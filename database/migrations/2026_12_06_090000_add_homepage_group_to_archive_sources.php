<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Which homepage section a CERTIFIED archive is listed under: 'archive' (a
 * curated collection — marxists.org, the Non-Aligned Movement documents) or
 * 'course' (a reading list — Decolonising Security). The homepage reads
 * "We are currently importing, and systematically hyperciting:" then one
 * group per kind of collection (journals / archives / courses).
 *
 * A separate column on purpose: `kind` already means collection vs author
 * page, and a course is still a collection archive in every other respect.
 * Set in the shelf-import console's archive-page editor.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql_admin')->statement(
            "ALTER TABLE archive_sources ADD COLUMN IF NOT EXISTS homepage_group varchar(20) NOT NULL DEFAULT 'archive'"
        );
    }

    public function down(): void
    {
        DB::connection('pgsql_admin')->statement('ALTER TABLE archive_sources DROP COLUMN IF EXISTS homepage_group');
    }
};
