<?php

/**
 * A shelf that includes other shelves (docs/shelf-sources.md): App\Services\Shelves\ShelfSources
 * plus the shelf_items_follow_sources trigger.
 *
 * Fixtures are committed on pgsql_admin (named "SrcTest …", books srctest_…) and cleaned up in
 * beforeEach; the endpoints write on pgsql_admin too.
 */

use App\Services\Shelves\ShelfSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function srcDb()
{
    return DB::connection('pgsql_admin');
}

function srcCleanup(): void
{
    $ids = srcDb()->table('shelves')->where('name', 'LIKE', 'SrcTest %')->pluck('id');
    if ($ids->isNotEmpty()) {
        srcDb()->table('shelf_sources')->whereIn('shelf_id', $ids)->orWhereIn('source_shelf_id', $ids)->delete();
        srcDb()->table('shelf_items')->whereIn('shelf_id', $ids)->delete();
        srcDb()->table('archive_sources')->whereIn('shelf_id', $ids)->delete();
        srcDb()->table('shelves')->whereIn('id', $ids)->delete();
    }
    srcDb()->table('library')->where('book', 'LIKE', 'srctest\_%')->delete();
}

beforeEach(fn () => srcCleanup());
afterEach(fn () => $this->cleanupApiFixtures());

function srcShelf(string $creator, string $visibility = 'public', ?string $kind = null): object
{
    $id = (string) Str::uuid();
    srcDb()->table('shelves')->insert(array_filter([
        'id' => $id, 'creator' => $creator, 'name' => 'SrcTest Shelf ' . Str::lower(Str::random(6)),
        'slug' => 'srctest-' . Str::lower(Str::random(8)), 'visibility' => $visibility, 'kind' => $kind,
        'default_sort' => 'recent', 'created_at' => now(), 'updated_at' => now(),
    ], fn ($v) => $v !== null));

    return srcDb()->table('shelves')->where('id', $id)->first();
}

function srcBook(string $visibility = 'public'): string
{
    $book = 'srctest_' . Str::lower(Str::random(10));
    srcDb()->table('library')->insert([
        'book' => $book, 'title' => 'SrcTest Book', 'visibility' => $visibility, 'has_nodes' => true,
        'creator' => 'srctest_owner', 'timestamp' => round(microtime(true) * 1000), 'raw_json' => '{}',
    ]);

    return $book;
}

function srcPut(object $shelf, string $book): void
{
    srcDb()->table('shelf_items')->insert(['shelf_id' => $shelf->id, 'book' => $book, 'added_at' => now()]);
}

function srcMembers(object $shelf): array
{
    return srcDb()->table('shelf_items')->where('shelf_id', $shelf->id)->orderBy('book')->pluck('via_shelf', 'book')
        ->map(fn ($v) => $v === null ? null : (string) $v)->all();
}

test('an included shelf brings its public books, never its private ones, and keeps them current', function () {
    $topic = srcShelf('srctest_owner');
    $source = srcShelf('someone_else');
    $public = srcBook();
    $private = srcBook('private');
    srcPut($source, $public);
    srcPut($source, $private);

    expect(ShelfSources::include($topic, $source, 'srctest_owner'))->toBe(['ok' => true, 'added' => 1])
        ->and(srcMembers($topic))->toBe([$public => (string) $source->id]);

    // Any writer adding to or removing from the source is followed (the trigger).
    $later = srcBook();
    srcPut($source, $later);
    expect(array_keys(srcMembers($topic)))->toContain($later);
    srcDb()->table('shelf_items')->where('shelf_id', $source->id)->where('book', $later)->delete();
    expect(array_keys(srcMembers($topic)))->not->toContain($later);

    // A book going private later is caught by the nightly sync.
    srcDb()->table('library')->where('book', $public)->update(['visibility' => 'private']);
    ShelfSources::syncAll();
    expect(srcMembers($topic))->toBe([]);
});

test('hand-added books survive excluding a shelf, and a book two shelves hold stays through the other', function () {
    $topic = srcShelf('srctest_owner');
    $a = srcShelf('srctest_owner');
    $b = srcShelf('srctest_owner');
    $hand = srcBook();
    $shared = srcBook();
    $onlyA = srcBook();
    srcPut($topic, $hand);
    srcPut($a, $hand);
    srcPut($a, $shared);
    srcPut($a, $onlyA);
    srcPut($b, $shared);

    ShelfSources::include($topic, $a, 'srctest_owner');
    ShelfSources::include($topic, $b, 'srctest_owner');
    expect(srcMembers($topic)[$hand])->toBeNull();

    // Removing the shared book from A hands its row to B (trigger)…
    srcDb()->table('shelf_items')->where('shelf_id', $a->id)->where('book', $shared)->delete();
    expect(srcMembers($topic)[$shared])->toBe((string) $b->id);
    srcPut($a, $shared);

    // …and excluding B keeps it through A again (sync).
    expect(ShelfSources::exclude($topic->id, $b->id))->toBe(0);
    expect(srcMembers($topic)[$shared])->toBe((string) $a->id);

    expect(ShelfSources::exclude($topic->id, $a->id))->toBe(2);
    expect(srcMembers($topic))->toBe([$hand => null]);
});

test('includes chain, and a cycle terminates', function () {
    $top = srcShelf('srctest_owner');
    $mid = srcShelf('srctest_owner');
    $leaf = srcShelf('srctest_owner');
    ShelfSources::include($top, $mid, 'srctest_owner');
    ShelfSources::include($mid, $leaf, 'srctest_owner');
    ShelfSources::include($leaf, $top, 'srctest_owner');   // a cycle

    $book = srcBook();
    srcPut($leaf, $book);
    expect(array_keys(srcMembers($mid)))->toBe([$book])
        ->and(array_keys(srcMembers($top)))->toBe([$book]);

    srcDb()->table('shelf_items')->where('shelf_id', $leaf->id)->where('book', $book)->delete();
    expect(srcMembers($top))->toBe([])->and(srcMembers($mid))->toBe([]);
});

test('a private shelf of someone else, the shelf itself, and a system shelf are refused', function () {
    $topic = srcShelf('srctest_owner');
    expect(ShelfSources::include($topic, srcShelf('someone_else', 'private'), 'srctest_owner')['ok'])->toBeFalse()
        ->and(ShelfSources::include($topic, $topic, 'srctest_owner')['ok'])->toBeFalse()
        ->and(ShelfSources::include($topic, srcShelf('srctest_owner', 'private'), 'srctest_owner')['ok'])->toBeTrue()
        ->and(ShelfSources::include(srcShelf('srctest_owner', 'public', 'author'), $topic, 'srctest_owner')['ok'])->toBeFalse();
});

test('the endpoints are owner-only, name shelves by /a/ address, and a hand removal of an included book is refused', function () {
    $owner = $this->loginUser();
    $topic = srcShelf($owner->name);
    $source = srcShelf('someone_else');
    $book = srcBook();
    srcPut($source, $book);
    $slug = 'srctest-arch-' . Str::lower(Str::random(6));
    srcDb()->table('archive_sources')->insert(['id' => (string) Str::uuid(), 'shelf_id' => $source->id, 'slug' => $slug,
        'display_name' => 'SrcTest Archive', 'created_at' => now(), 'updated_at' => now()]);

    $this->postJson("/api/shelves/{$topic->id}/sources", ['source' => "https://hyperlit.io/a/{$slug}"])
        ->assertOk()->assertJson(['added' => 1, 'sources' => [['id' => $source->id, 'name' => 'SrcTest Archive', 'url' => "/a/{$slug}", 'books' => 1]]]);
    $this->getJson("/api/shelves/{$topic->id}/sources")->assertOk()->assertJsonPath('sources.0.books', 1);
    $this->postJson("/api/shelves/{$topic->id}/sources", ['source' => 'srctest-no-such-page'])->assertStatus(422);

    $this->deleteJson("/api/shelves/{$topic->id}/items/{$book}")->assertStatus(422);
    // Adding it by hand makes it the owner's to keep.
    $this->postJson("/api/shelves/{$topic->id}/items", ['book' => $book])->assertOk();
    $this->deleteJson("/api/shelves/{$topic->id}/sources/{$source->id}")->assertOk()->assertJson(['removed' => 0]);
    expect(srcMembers($topic))->toBe([$book => null]);

    // Someone else's shelf: 404.
    $this->loginUser();
    $this->getJson("/api/shelves/{$topic->id}/sources")->assertStatus(404);
    $this->postJson("/api/shelves/{$topic->id}/sources", ['source' => $source->id])->assertStatus(404);
});

test('shelves:include builds a topic page from the console', function () {
    $topic = srcShelf('srctest_owner');
    $source = srcShelf('someone_else');
    srcPut($source, srcBook());

    $this->artisan('shelves:include', ['shelf' => $topic->id, 'sources' => [$source->id]])
        ->expectsOutputToContain('included, 1 book(s) added')->assertExitCode(0);
    $this->artisan('shelves:include', ['shelf' => $topic->id, 'sources' => [$source->id], '--remove' => true])
        ->expectsOutputToContain('removed, 1 book(s) left')->assertExitCode(0);
    $this->artisan('shelves:include', ['shelf' => 'srctest-nothing', 'sources' => [$source->id]])->assertExitCode(1);
});
