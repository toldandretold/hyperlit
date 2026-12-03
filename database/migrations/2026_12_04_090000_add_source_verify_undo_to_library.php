<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Citation Verified" can be wrong, and it had no undo. A user verified Benkler's *The Wealth of
 * Networks* against a Semantic Scholar record carrying the DOI of a REVIEW of the book (Yale Law
 * Journal), and verifyAndLink() overwrote the row's identity fields with nothing kept to go back to.
 *
 *  - source_verify_undo     What verifyAndLink() overwrote: {canonical_source_id, before, after,
 *                           verified_at}. unlinkVerified() restores a field from `before` only if it
 *                           still holds the `after` value (an edit made since is the owner's, kept).
 *  - source_rejected_ids    Identifiers ({doi|openalex_id|open_library_key|semantic_scholar_id}) of
 *                           works the owner unlinked as NOT this book. The [check source] shortlist
 *                           and the autonomous matcher never offer them again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('library', function (Blueprint $table) {
            if (!Schema::hasColumn('library', 'source_verify_undo')) {
                $table->jsonb('source_verify_undo')->nullable();
            }
            if (!Schema::hasColumn('library', 'source_rejected_ids')) {
                $table->jsonb('source_rejected_ids')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('library', function (Blueprint $table) {
            foreach (['source_verify_undo', 'source_rejected_ids'] as $col) {
                if (Schema::hasColumn('library', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
