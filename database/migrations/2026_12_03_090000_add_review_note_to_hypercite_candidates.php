<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reviewer's reason for a verdict on a hypercite candidate: a free-text note
 * and, for a reject, the quotation it SHOULD have matched. `rejected` alone says
 * "wrong"; this says how — which is what turns the row into labelled data for
 * the matcher (and what the downloaded hypercite case carries as its expected
 * answer, see `hypercite:replay`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hypercite_candidates', function (Blueprint $table) {
            $table->jsonb('review_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hypercite_candidates', function (Blueprint $table) {
            $table->dropColumn('review_note');
        });
    }
};
