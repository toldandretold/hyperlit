<?php

/**
 * "Save search results as a book" — POST /api/search-results/book
 * (SearchResultsBookController → App\Services\Books\SearchResultsBook).
 *
 * Contract:
 *   - a PRIVATE, unlisted standalone book owned by the caller, on their own
 *     "Search results" shelf (find-or-create: a second save reuses it)
 *   - passage text is re-read from the DATABASE by ref, never taken from the
 *     payload (the client sends identities only)
 *   - each source goes through BookAccess: a ref to someone else's private
 *     book is dropped; nothing accessible left = 422
 *   - full-text links carry data-highlight-query (the reader opens highlighted);
 *     semantic links don't (they land on #startLine only, like the dropdown)
 *   - the search's SCOPE is sent by identity and resolved server-side into a
 *     linked label (header line + library publisher/publisher_url); a shelf
 *     the caller can't see reads as "All of Hyperlit", never its name
 *   - anonymous = 401; the route has its own NAMED limiter
 *   - the saved book is marked library.generated_kind = 'search_results' and
 *     so NEVER surfaces in title / full-text search (even the owner's) and is
 *     never embedded — it is a copy of passages that already exist
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

function srbAdmin()
{
    return DB::connection('pgsql_admin');
}

function srbUser(string $name): User
{
    $unique = $name . '_' . Str::random(8);
    $id = srbAdmin()->table('users')->insertGetId([
        'name'       => $unique,
        'email'      => $unique . '@srbtest.test',
        'password'   => bcrypt('x'),
        'user_token' => (string) Str::uuid(),
        'status'     => 'premium',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    return User::on('pgsql_admin')->find($id);
}

function srbShelf(string $creator, string $name, string $visibility): string
{
    $id = (string) Str::uuid();
    srbAdmin()->table('shelves')->insert([
        'id' => $id, 'creator' => $creator, 'name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4),
        'visibility' => $visibility, 'kind' => 'user', 'created_at' => now(), 'updated_at' => now(),
    ]);
    return $id;
}

/** @return array{0: string, 1: string} [bookId, nodeId] */
function srbSourceBook(string $visibility = 'public', string $creator = 'srb_source_creator', string $text = 'Equal wages for equal work to either sex are demanded.'): array
{
    $bookId = 'book_srbsource_' . Str::random(8);
    $nodeId = (string) Str::uuid();
    srbAdmin()->table('library')->insert([
        'book'       => $bookId,
        'creator'    => $creator,
        'visibility' => $visibility,
        'listed'     => $visibility === 'public',
        'title'      => 'Letters: 1885',
        'author'     => 'Frederick Engels',
        'type'       => 'book',
        'has_nodes'  => true,
        'raw_json'   => json_encode([]),
        'timestamp'  => 0,
    ]);
    srbAdmin()->table('nodes')->insert([
        'book'       => $bookId,
        'chunk_id'   => 0,
        'startLine'  => 4500,
        'node_id'    => $nodeId,
        'content'    => '<p data-node-id="' . $nodeId . '">' . e($text) . '</p>',
        'plainText'  => $text,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    return [$bookId, $nodeId];
}

function srbSavedBooks(string $creator): array
{
    return srbAdmin()->table('library')->where('creator', $creator)->pluck('book')->all();
}

beforeEach(function () {
    $admin = srbAdmin();
    foreach ($admin->table('users')->whereRaw("email LIKE '%@srbtest.test'")->pluck('name') as $name) {
        foreach ($admin->table('library')->where('creator', $name)->pluck('book') as $b) {
            $admin->table('nodes')->where('book', $b)->delete();
            $admin->table('library')->where('book', $b)->delete();
        }
        foreach ($admin->table('shelves')->where('creator', $name)->pluck('id') as $sid) {
            $admin->table('shelf_items')->where('shelf_id', $sid)->delete();
        }
        $admin->table('shelves')->where('creator', $name)->delete();
    }
    $admin->table('users')->whereRaw("email LIKE '%@srbtest.test'")->delete();
    $admin->table('nodes')->whereRaw("book LIKE 'book_srbsource_%'")->delete();
    $admin->table('library')->whereRaw("book LIKE 'book_srbsource_%'")->delete();
});

test('a semantic save writes a private book from DB text onto a find-or-create Search results shelf', function () {
    $user = srbUser('srb_happy');
    [$bookId, $nodeId] = srbSourceBook();

    $payload = [
        'query' => 'women and equal pay',
        'mode'  => 'semantic',
        'refs'  => [['book' => $bookId, 'node_id' => $nodeId, 'startLine' => '4500', 'match' => 22]],
    ];
    $res = $this->actingAs($user)->postJson('/api/search-results/book', $payload);
    $res->assertOk()->assertJson(['success' => true, 'count' => 1, 'shelf' => ['name' => 'Search results']]);
    $saved = $res->json('book');
    expect($saved)->toMatch('/^book_\d+$/');

    $lib = srbAdmin()->table('library')->where('book', $saved)->first();
    expect($lib->visibility)->toBe('private');
    expect((bool) $lib->listed)->toBeFalse();
    expect($lib->creator)->toBe($user->name);
    expect($lib->type)->toBe('book');
    expect($lib->title)->toBe('Search: women and equal pay');
    expect($lib->created_at)->not->toBeNull();

    $html = srbAdmin()->table('nodes')->where('book', $saved)->orderBy('startLine')->pluck('content')->implode("\n");
    expect($html)->toContain('Equal wages for equal work to either sex are demanded.');
    expect($html)->toContain('href="/' . $bookId . '#4500"');
    expect($html)->toContain('22% match');
    expect($html)->toContain('Semantic search');
    // No scope sent = everything, linked home; it's the book's publisher too.
    expect($html)->toContain('<a href="/">All of Hyperlit</a>');
    expect($lib->publisher)->toBe('All of Hyperlit');
    expect($lib->bibtex)->toContain('publisher_url = {/}');
    // Passages carry the dropdown-look class.
    expect($html)->toMatch('/<blockquote [^>]*class="search-saved-passage"/');
    // Semantic hits land on the paragraph only — no highlight hand-off.
    expect($html)->not->toContain('data-highlight-query');
    // Every node carries its own data-node-id.
    $nodes = srbAdmin()->table('nodes')->where('book', $saved)->get();
    foreach ($nodes as $n) expect($n->content)->toContain('data-node-id="' . $n->node_id . '"');

    $shelf = srbAdmin()->table('shelves')->where('creator', $user->name)->where('name', 'Search results')->first();
    expect($shelf)->not->toBeNull();
    expect($shelf->visibility)->toBe('private');
    expect(srbAdmin()->table('shelf_items')->where('shelf_id', $shelf->id)->where('book', $saved)->exists())->toBeTrue();

    // Second save reuses the same shelf.
    $res2 = $this->actingAs($user)->postJson('/api/search-results/book', $payload);
    $res2->assertOk();
    expect(srbAdmin()->table('shelves')->where('creator', $user->name)->where('name', 'Search results')->count())->toBe(1);
    expect(srbAdmin()->table('shelf_items')->where('shelf_id', $shelf->id)->count())->toBe(2);
});

test('full-text links carry the highlight hand-off and text comes from the DB, not the payload', function () {
    $user = srbUser('srb_fulltext');
    [$bookId, $nodeId] = srbSourceBook();

    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'equal work',
        'mode'  => 'fulltext',
        'scope' => ['kind' => 'shelf', 'id' => srbShelf($user->name, 'Marxists', 'private')],
        // A payload can't smuggle text: excerpt/headline fields are ignored.
        'refs'  => [['book' => $bookId, 'node_id' => $nodeId, 'excerpt' => 'FORGED WORDS']],
    ]);
    $res->assertOk();
    $html = srbAdmin()->table('nodes')->where('book', $res->json('book'))->pluck('content')->implode("\n");
    expect($html)->not->toContain('FORGED WORDS');
    // The query words are bolded in the preview, as the dropdown <mark>s them.
    expect($html)->toContain('<b>Equal</b> wages for <b>equal</b> <b>work</b> to either sex');
    expect($html)->toContain('data-highlight-query="equal work"');
    expect($html)->toContain('data-start-line="4500"');
    // The caller's own (private) shelf: named and linked, here and as publisher.
    $shelf = srbAdmin()->table('shelves')->where('creator', $user->name)->where('name', 'Marxists')->first();
    $shelfUrl = '/u/' . \App\Support\UsernameKey::forUrl($user->name) . '/shelf/' . $shelf->slug;
    expect($html)->toContain('<a href="' . $shelfUrl . '">Shelf: Marxists</a>');
    $lib = srbAdmin()->table('library')->where('book', $res->json('book'))->first();
    expect($lib->publisher)->toBe('Shelf: Marxists');
    expect($lib->bibtex)->toContain('publisher_url = {' . $shelfUrl . '}');
    // "open ↗" ends the passage itself — no separate paragraph.
    expect($html)->toMatch('/<blockquote [^>]*class="search-saved-passage"[^>]*>[^<]*(?:<b>[^<]*<\/b>[^<]*)*<a class="search-saved-open" href="[^"]+" data-highlight-query="equal work" data-start-line="4500">open ↗<\/a><\/blockquote>/s');
    expect($html)->not->toContain('open in text');
    expect($html)->toContain('<h2');

    // The contents list is built from headings carrying id=startLine, like any book's.
    $saved = $res->json('book');
    $headings = $this->actingAs($user)->getJson("/api/database-to-indexeddb/books/{$saved}/headings")->assertOk()->json();
    expect($headings)->toHaveCount(1);
    expect($headings[0]['type'])->toBe('h2');
    $h2 = srbAdmin()->table('nodes')->where('book', $saved)->where('content', 'like', '<h2%')->first();
    expect($headings[0]['id'])->toBe((string) (int) $h2->startLine);
});

test('saved passages are previews like the dropdown, not whole paragraphs', function () {
    $user = srbUser('srb_preview');
    $filler = str_repeat('The working day is divided into necessary labour and surplus labour. ', 12);
    $long = $filler . 'Here <script>x</script> the cotton spinner appears. ' . $filler;
    [$bookId, $nodeId] = srbSourceBook('public', 'srb_source_creator', $long);

    // Semantic: the paragraph's opening ~300 chars, cut on a word, with an ellipsis.
    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'labour time', 'mode' => 'semantic',
        'refs' => [['book' => $bookId, 'node_id' => $nodeId, 'match' => 40]],
    ])->assertOk();
    $quote = srbAdmin()->table('nodes')->where('book', $res->json('book'))->where('content', 'like', '%<blockquote%')->value('plainText');
    expect(mb_strlen($quote))->toBeLessThanOrEqual(301);
    expect($quote)->toStartWith('The working day')->toEndWith('…');
    expect($quote)->not->toContain('cotton spinner');

    // Full text: the window AROUND the match, query word in bold, cut both ends, still escaped.
    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'cotton spinner', 'mode' => 'fulltext',
        'refs' => [['book' => $bookId, 'node_id' => $nodeId]],
    ])->assertOk();
    $html = srbAdmin()->table('nodes')->where('book', $res->json('book'))->where('content', 'like', '%<blockquote%')->value('content');
    expect($html)->toContain('<b>cotton</b> <b>spinner</b>');
    expect($html)->not->toContain('<script>');
    expect(mb_strlen(strip_tags($html)))->toBeLessThan(400);
    expect(strip_tags($html))->toStartWith('…')->toEndWith('… open ↗');
});

test("a stranger's private shelf never names itself in the saved book", function () {
    $user = srbUser('srb_scope');
    $other = srbUser('srb_scope_other');
    [$bookId, $nodeId] = srbSourceBook();
    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'equal', 'mode' => 'fulltext',
        'scope' => ['kind' => 'shelf', 'id' => srbShelf($other->name, 'Secret Shelf Name', 'private')],
        'refs' => [['book' => $bookId, 'node_id' => $nodeId]],
    ])->assertOk();
    $html = srbAdmin()->table('nodes')->where('book', $res->json('book'))->pluck('content')->implode("\n");
    expect($html)->not->toContain('Secret Shelf Name');
    expect($html)->toContain('All of Hyperlit');

    // A user's library: "Library: name", linked to their page.
    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'equal', 'mode' => 'fulltext',
        'scope' => ['kind' => 'user', 'name' => $other->name],
        'refs' => [['book' => $bookId, 'node_id' => $nodeId]],
    ])->assertOk();
    $html = srbAdmin()->table('nodes')->where('book', $res->json('book'))->pluck('content')->implode("\n");
    expect($html)->toContain('<a href="/u/' . \App\Support\UsernameKey::forUrl($other->name) . '">Library: ' . $other->name . '</a>');
});

test('a library-mode save is a linked reading list', function () {
    $user = srbUser('srb_library');
    [$bookId] = srbSourceBook();

    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'engels',
        'mode'  => 'library',
        'refs'  => [['book' => $bookId]],
    ]);
    $res->assertOk();
    $html = srbAdmin()->table('nodes')->where('book', $res->json('book'))->pluck('content')->implode("\n");
    expect($html)->toContain('<a href="/' . $bookId . '"><i>Letters: 1885</i></a> — Frederick Engels');
});

test('refs to a stranger\'s private book are dropped; nothing accessible is a 422', function () {
    $user = srbUser('srb_private');
    [$privateBook, $privateNode] = srbSourceBook('private', 'someone_else', 'SECRET PRIVATE PASSAGE');
    [$publicBook, $publicNode] = srbSourceBook();

    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'equal',
        'mode'  => 'semantic',
        'refs'  => [
            ['book' => $privateBook, 'node_id' => $privateNode],
            ['book' => $publicBook, 'node_id' => $publicNode],
        ],
    ]);
    $res->assertOk()->assertJson(['count' => 1]);
    $html = srbAdmin()->table('nodes')->where('book', $res->json('book'))->pluck('content')->implode("\n");
    expect($html)->not->toContain('SECRET PRIVATE PASSAGE');
    expect($html)->not->toContain($privateBook);

    $before = count(srbSavedBooks($user->name));
    $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'secret',
        'mode'  => 'semantic',
        'refs'  => [['book' => $privateBook, 'node_id' => $privateNode]],
    ])->assertStatus(422);
    expect(count(srbSavedBooks($user->name)))->toBe($before);
});

test('anonymous callers get 401', function () {
    [$bookId, $nodeId] = srbSourceBook();
    $this->postJson('/api/search-results/book', [
        'query' => 'x', 'mode' => 'semantic', 'refs' => [['book' => $bookId, 'node_id' => $nodeId]],
    ])->assertStatus(401);
});

test('the save route has its own named limiter', function () {
    $user = srbUser('srb_limit');
    RateLimiter::clear('search-results-book|' . $user->id);
    $key = md5('search-results-book' . 'search-results-book|' . $user->id);
    for ($i = 0; $i < 20; $i++) RateLimiter::hit($key, 60);

    [$bookId, $nodeId] = srbSourceBook();
    $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => 'x', 'mode' => 'semantic', 'refs' => [['book' => $bookId, 'node_id' => $nodeId]],
    ])->assertStatus(429);
    RateLimiter::clear($key);
});

test('a saved search never shows up in later searches, even the owner\'s own', function () {
    $user = srbUser('srb_exclude');
    $word = 'zqx' . strtolower(Str::random(10)); // unique: dodges the endpoints' 60s result cache
    [$bookId, $nodeId] = srbSourceBook('public', 'srb_source_creator', "The {$word} passage about equal wages for equal work.");

    $res = $this->actingAs($user)->postJson('/api/search-results/book', [
        'query' => $word,
        'mode'  => 'fulltext',
        'refs'  => [['book' => $bookId, 'node_id' => $nodeId]],
    ]);
    $res->assertOk();
    $saved = $res->json('book');

    $lib = srbAdmin()->table('library')->where('book', $saved)->first();
    expect($lib->generated_kind)->toBe('search_results');
    expect(\App\Services\EmbeddingEligibility::bookEligible($lib, $saved, true))->toBeFalse();
    // The SQL twin agrees with the PHP one.
    $eligibleSql = srbAdmin()->selectOne(
        'SELECT ' . \App\Services\EmbeddingEligibility::bookSql('l') . ' AS ok FROM library l WHERE l.book = ?', [$saved]
    );
    expect((bool) $eligibleSql->ok)->toBeFalse();

    // Full text: the saved copy holds the same paragraph, but only the SOURCE is a hit.
    $nodes = $this->actingAs($user)->getJson('/api/search/nodes?q=' . $word)->assertOk()->json('results');
    $hitBooks = array_column($nodes, 'book');
    expect($hitBooks)->toContain($bookId);
    expect($hitBooks)->not->toContain($saved);

    // Titles: "Search: <word>" must not match the owner's title search.
    $titles = $this->actingAs($user)->getJson('/api/search/library?q=' . $word)->assertOk()->json('results');
    expect(array_column($titles ?? [], 'book'))->not->toContain($saved);
});

test('no client write path can set or clear generated_kind', function () {
    // The marker's whole point is that a library upsert (which merges the
    // client payload into raw_json, top-level `type` included) can't erase
    // it: no controller may read it from a request.
    foreach (glob(app_path('Http/Controllers') . '/{,*/}*.php', GLOB_BRACE) as $file) {
        if (str_ends_with($file, 'SearchResultsBookController.php')) continue;
        expect(file_get_contents($file), basename($file))->not->toContain('generated_kind');
    }
});
