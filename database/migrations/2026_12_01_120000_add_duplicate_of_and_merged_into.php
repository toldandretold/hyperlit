<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One work registered under two DOIs (tripleC deposited every early article twice: an old
 * "vol12iss1pp238-264" scheme and the later "triplec.v12i1.503") became two canonicals and so two
 * full copies — the versioning system groups copies of a work by its canonical, and a second DOI
 * reads as a second work.
 *
 * - `canonical_source.duplicate_of`: this record is the same work as that one. The harvest skips
 *   it, and its `auto_version_book` points at the keeper's book, so a citation resolved through
 *   the duplicate DOI still lands on the text. The DOI itself stays, as an alternate identifier.
 * - `library.merged_into`: a lane removed in such a merge — its URL 301s to the keeper's lane
 *   instead of answering 410 Gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canonical_source', function (Blueprint $table) {
            $table->uuid('duplicate_of')->nullable()->index();
            $table->foreign('duplicate_of')->references('id')->on('canonical_source')->nullOnDelete();
        });
        Schema::table('library', function (Blueprint $table) {
            $table->string('merged_into')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('library', function (Blueprint $table) {
            $table->dropColumn('merged_into');
        });
        Schema::table('canonical_source', function (Blueprint $table) {
            $table->dropForeign(['duplicate_of']);
            $table->dropColumn('duplicate_of');
        });
    }
};
