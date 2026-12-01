<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A work listed as an article that has no text to harvest: tripleC publishes recorded talks as
 * its "articles" (an mp3 / mpg / mp4 galley and nothing else), lists works whose page carries no
 * file at all, has DOIs that now resolve to a 404, and once leaked an OJS test record into
 * OpenAlex. Each was enumerated, fetched, refused as "landing page, no body" and then counted as
 * a failure forever — the harvest would retry it and the console listed it as broken.
 *
 * `canonical_source.no_text_reason` records why (`recording`, `no_file`, `gone`,
 * `not_an_article`). Set only by a person (`journal:mark-no-text`); the harvest skips the work
 * and the console no longer counts it. The record stays, so a citation of it still resolves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canonical_source', function (Blueprint $table) {
            $table->string('no_text_reason', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('canonical_source', function (Blueprint $table) {
            $table->dropColumn('no_text_reason');
        });
    }
};
