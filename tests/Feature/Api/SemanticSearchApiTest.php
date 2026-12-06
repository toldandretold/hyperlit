<?php

/**
 * /api/search/semantic (SearchController::searchSemantic) — public, throttled,
 * read-only, free (no billing path; guests search too).
 *
 * The embedding provider is mocked (constructor-injected EmbeddingService, so
 * $this->mock() swaps it in the container) — these tests never hit Fireworks.
 * Visibility scoping for the underlying SQL is locked separately in
 * tests/Feature/AiBrain/RetrievalScopeTest.php.
 */

use App\Services\EmbeddingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function semanticAdminDb()
{
    return DB::connection('pgsql_admin');
}

function seedSemanticBook(array $opts = []): string
{
    $book = 'book_semtest_' . Str::random(8);
    semanticAdminDb()->table('library')->insert([
        'book'       => $book,
        'title'      => $opts['title'] ?? 'Semantic test book',
        'author'     => $opts['author'] ?? 'Semantic author',
        'visibility' => $opts['visibility'] ?? 'public',
        'listed'     => $opts['listed'] ?? true,
        'type'       => 'book',
        'has_nodes'  => true,
        'raw_json'   => '[]',
        'timestamp'  => 0,
    ]);

    $vector = '[' . implode(',', array_fill(0, 768, 0.1)) . ']';
    semanticAdminDb()->table('nodes')->insert([
        'book'       => $book,
        'chunk_id'   => 0,
        'startLine'  => 1,
        'node_id'    => $book . '_node_1',
        'content'    => '<p>capitalist accumulation on a world scale</p>',
        'plainText'  => 'capitalist accumulation on a world scale',
        'embedding'  => semanticAdminDb()->raw("'{$vector}'::halfvec"),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $book;
}

// pgsql_admin inserts aren't rolled back by RefreshDatabase; array cache would
// otherwise leak the 60s payload cache between tests in the same process.
beforeEach(function () {
    Cache::flush();
    semanticAdminDb()->table('nodes')->whereRaw("book LIKE 'book_semtest_%'")->delete();
    semanticAdminDb()->table('library')->whereRaw("book LIKE 'book_semtest_%'")->delete();
});

afterEach(fn () => $this->cleanupApiFixtures());

test('GET /api/search/semantic returns the envelope with a seeded hit', function () {
    $book = seedSemanticBook();

    // Query vector identical to the seeded node vector → distance 0, passes
    // any sane cutoff.
    $this->mock(EmbeddingService::class)
        ->shouldReceive('embedSearchQuery')
        ->once()
        ->andReturn(array_fill(0, 768, 0.1));

    $response = $this->getJson('/api/search/semantic?q=accumulation of capital')
        ->assertStatus(200)
        ->assertJsonStructure(['success', 'results', 'query', 'mode', 'count'])
        ->assertJson(['success' => true, 'mode' => 'semantic']);

    $results = collect($response->json('results'));
    $hit = $results->firstWhere('book', $book);
    expect($hit)->not->toBeNull()
        ->and($hit['title'])->toBe('Semantic test book')
        ->and($hit['author'])->toBe('Semantic author')
        ->and($hit['startLine'])->toEqual(1) // numeric PG column serializes as a string, same as /nodes
        ->and($hit['excerpt'])->toContain('capitalist accumulation')
        ->and($hit['similarity'])->toBeGreaterThan(0.9)
        // identical vectors → similarity 1.0 → floor-rescaled match = 100 (a
        // TRUE 100: the scale's top is unclamped, only the floor is shifted)
        ->and($hit['match'])->toBe(100);
});

test('short query returns empty results without embedding', function () {
    $this->mock(EmbeddingService::class)
        ->shouldReceive('embedSearchQuery')
        ->never();

    $this->getJson('/api/search/semantic?q=ab')
        ->assertStatus(200)
        ->assertJson(['success' => true, 'mode' => 'semantic', 'results' => []]);
});

test('embedding provider outage returns 503, and the failure is not cached', function () {
    // Partial mock: embedSearchQuery runs for real (exercising its vector
    // cache), only the underlying provider call is faked.
    $mock = $this->partialMock(EmbeddingService::class);
    $mock->shouldReceive('embed')->once()->andReturn(null);

    $this->assertApiError($this->getJson('/api/search/semantic?q=provider outage probe'), 503);

    // A second request must re-attempt the embed (nulls are never cached) and
    // succeed once the provider recovers.
    $mock->shouldReceive('embed')->once()->andReturn(array_fill(0, 768, 0.1));
    $this->getJson('/api/search/semantic?q=provider outage probe')
        ->assertStatus(200)
        ->assertJson(['success' => true, 'mode' => 'semantic']);
});

test('results under the shared match-% cutoff are dropped', function () {
    seedSemanticBook();

    // Orthogonal-ish query vector: node vectors are uniform 0.1s, so embed a
    // vector concentrated elsewhere → cosine distance ~1, i.e. 0%, under the cutoff.
    $far = array_fill(0, 768, 0.0);
    $far[0] = 1.0;
    $this->mock(EmbeddingService::class)
        ->shouldReceive('embedSearchQuery')
        ->once()
        ->andReturn($far);

    $this->getJson('/api/search/semantic?q=totally unrelated far query')
        ->assertStatus(200)
        ->assertJson(['success' => true, 'results' => [], 'count' => 0]);
});

test('one long book cannot fill the semantic page: the other book still appears within the limit', function () {
    // The long book: 12 embedded paragraphs identical to the query vector; the
    // short one: a single paragraph, equally close. Page of 10 → cap 2.
    $long = seedSemanticBook(['title' => 'Semantic long book']);
    $vector = '[' . implode(',', array_fill(0, 768, 0.1)) . ']';
    for ($i = 2; $i <= 12; $i++) {
        semanticAdminDb()->table('nodes')->insert([
            'book' => $long, 'chunk_id' => 0, 'startLine' => $i, 'node_id' => $long . '_node_' . $i,
            'content' => "<p>accumulation paragraph {$i}</p>", 'plainText' => "accumulation paragraph {$i}",
            'embedding' => semanticAdminDb()->raw("'{$vector}'::halfvec"),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $short = seedSemanticBook(['title' => 'Semantic short book']);

    $this->mock(EmbeddingService::class)
        ->shouldReceive('embedSearchQuery')
        ->once()
        ->andReturn(array_fill(0, 768, 0.1));

    $res = $this->getJson('/api/search/semantic?q=accumulation&limit=10')->assertOk();
    $books = array_column($res->json('results'), 'book');

    // The homepage corpus is EVERY visible book on this database, so real
    // books may share the page; the contract is about the two seeded ones.
    $longHits = count(array_filter($books, fn ($b) => $b === $long));
    expect($res->json('count'))->toBe(10)
        ->and($books)->toContain($short)->toContain($long)
        // Backfill lets the long book keep most of the page — never all of it.
        ->and($longHits)->toBeGreaterThanOrEqual(\App\Services\SearchService::perBookCap(10))
        ->and($longHits)->toBeLessThanOrEqual(9);
});

test('the homepage applies the SAME 10% cutoff as the find bar: a 7% hit is not shown', function () {
    // Reported 2026-12-06: a "7% match" card on the homepage. One scale and one
    // cutoff for every semantic surface, so anything under 10% never appears.
    config(['services.llm.semantic_match_floor' => 0.55]);
    $book = seedSemanticBook();

    // Mid-range vector (~0.77 cosine to the uniform node, ~49%).
    $vec = array_fill(0, 768, 0.1);
    $vec[0] = 2.5;
    $this->mock(EmbeddingService::class)->shouldReceive('embedSearchQuery')->andReturn($vec);

    config(['services.llm.semantic_min_match' => 0]);
    $match = collect($this->getJson('/api/search/semantic?q=homepage cutoff probe one')->json('results'))
        ->firstWhere('book', $book)['match'] ?? null;
    expect($match)->toBeGreaterThan(20)->toBeLessThan(80);

    config(['services.llm.semantic_min_match' => $match + 1]);
    expect(collect($this->getJson('/api/search/semantic?q=homepage cutoff probe two')->json('results'))
        ->firstWhere('book', $book))->toBeNull();
});
