<?php

/**
 * Book-scoped full-text node search (journal / archive / shelf page box, the
 * owner's shelf search, the /u/ page search) must be able to use the GIN
 * expression indexes.
 *
 * It used to run on the RLS-subject default connection, where those indexes
 * are unusable (ts_match_vq is not LEAKPROOF), so Postgres computed
 * to_tsvector for every node in scope. That is invisible on small data, and
 * on a journal it cost 43s for a word with no match: the box sat on
 * "Searching..." and never said "no matches" (prod, 2026-12-06).
 *
 * The plan check is deterministic, with no timing involved. With seq scans
 * disabled, a GIN-capable query names the index. Under RLS it cannot,
 * whatever the planner settings.
 */

use App\Services\SearchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

function bookScopedSearchPlan(string $connection, string $config): string
{
    $search = app(SearchService::class);
    [$sql, $params] = $search->buildBookScopedNodeSearchQuery(
        $search->buildTsQuery('xylophone'),
        $config,
        // Journal-sized: triple-C is ~900 articles. With a handful of books the
        // planner rightly probes the book btree instead, which is fine and
        // not what this guards.
        array_map(fn (int $i) => "book_gin_probe_{$i}", range(1, 1000)),
        50,
    );

    $conn = DB::connection($connection);

    return $conn->transaction(function () use ($conn, $sql, $params) {
        $conn->statement('SET LOCAL enable_seqscan = off');

        return collect($conn->select('EXPLAIN ' . $sql, $params))
            ->map(fn ($r) => $r->{'QUERY PLAN'})
            ->implode("\n");
    });
}

test('on the production search connection the plan drives from the GIN expression index', function (string $config) {
    // phpunit.xml points DB_SEARCH_CONNECTION at the RLS-subject `pgsql` so
    // search reads share RefreshDatabase's transaction. Production uses the
    // config default, the BYPASSRLS admin connection, so that is what the plan
    // is checked on.
    expect(bookScopedSearchPlan('pgsql_admin', $config))->toContain("nodes_fts_{$config}_idx");
})->with(['simple', 'english']);

test('control: under RLS the same query cannot use the index, which is the bug this guards', function () {
    // If this ever starts passing with the index, RLS no longer blocks GIN
    // (ts_match_vq became LEAKPROOF) and the whole search-connection split
    // can be revisited. Until then it proves the check above means something.
    expect(bookScopedSearchPlan('pgsql', 'simple'))->not->toContain('nodes_fts_simple_idx');
});

test('the runner executes on the search connection, not the default one', function () {
    $src = File::get(app_path('Services/SearchService.php'));
    $body = \Illuminate\Support\Str::between($src, 'public function runBookScopedNodeSearch(', "\n    }\n");

    expect($body)->toContain('$this->searchConnection()->select(')
        ->and($body)->not->toContain('DB::select(');
});

test('ShelfController builds no node full-text SQL of its own; it delegates to SearchService', function () {
    $src = File::get(app_path('Http/Controllers/ShelfController.php'));

    expect($src)->not->toContain('nodeTsExpression(')
        ->and($src)->not->toContain('to_tsvector(')
        ->and($src)->toContain('runBookScopedNodeSearch(');
});
