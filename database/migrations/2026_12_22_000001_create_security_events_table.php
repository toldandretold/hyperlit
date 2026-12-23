<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The app-level security event log (deploy/security/README.md §8).
 *
 * Append-only record of every security signal the app emits — failed logins, access
 * denials, token theft, refresh-token reuse, plaintext pushed at an encrypted book,
 * SSRF blocks, admin actions… — written by ONE service,
 * App\Services\Security\SecurityEvent, on pgsql_admin.
 *
 * The app DB role gets NO privileges at all, not even INSERT. The threat this answers is
 * "the attacker has SQL injection under the app role": with zero grants the trail can be
 * neither read (to learn what we saw), forged, nor erased from that position. REVOKE is
 * required, not decorative — this database's default privileges hand the app role full
 * DML on every new table (see create_authors_tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        $appUser = env('DB_USERNAME', 'hyperlit_app');
        $db = DB::connection('pgsql_admin');

        $db->statement("
            CREATE TABLE security_events (
                id bigserial PRIMARY KEY,
                type varchar(64) NOT NULL,
                ip_address inet NULL,
                user_id bigint NULL,
                user_name text NULL,
                book text NULL,
                context jsonb NULL,
                count integer NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT NOW(),
                last_seen_at timestamptz NOT NULL DEFAULT NOW()
            )
        ");
        $db->statement('CREATE INDEX security_events_type_created_idx ON security_events (type, created_at DESC)');
        $db->statement('CREATE INDEX security_events_ip_created_idx ON security_events (ip_address, created_at DESC)');
        $db->statement('CREATE INDEX security_events_created_idx ON security_events (created_at DESC)');
        $db->statement('CREATE INDEX security_events_book_idx ON security_events (book) WHERE book IS NOT NULL');
        $db->statement('CREATE INDEX security_events_user_idx ON security_events (user_name) WHERE user_name IS NOT NULL');

        $db->statement("REVOKE ALL ON security_events FROM {$appUser}");
        $db->statement("REVOKE ALL ON SEQUENCE security_events_id_seq FROM {$appUser}");
    }

    public function down(): void
    {
        DB::connection('pgsql_admin')->statement('DROP TABLE IF EXISTS security_events');
    }
};
