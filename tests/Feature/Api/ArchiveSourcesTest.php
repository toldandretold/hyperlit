<?php

/**
 * Archives: the archive_sources registry (a public /a/{slug} page over a
 * curated public shelf — docs/web-scrape-import.md).
 *
 * Invariants pinned here:
 *  - /a/{slug} renders the hero page (display name + about copy + shelf feed
 *    tabs) for a public shelf; a private shelf renders "Not yet public" with
 *    no feed buttons; an unknown slug 404s.
 *  - /a lists ONLY certified archives with at least one readable document.
 *  - The homepage lists the same slice (certified AND readable > 0) — the
 *    readable floor self-heals, so neither surface can link an empty archive.
 *  - The console endpoints (GET/POST /api/maintainer/shelf-import/{id}/archive)
 *    are admin-only (403), upsert one record per shelf, refuse a slug that
 *    names another archive, and refuse a shelf that is not public.
 *
 * Seeding via pgsql_admin with beforeEach-only cleanup (afterEach admin deletes
 * deadlock against the open RefreshDatabase transaction).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function archDb()
{
    return DB::connection('pgsql_admin');
}

function archCleanup(): void
{
    $authorIds = archDb()->table('authors')->where('display_name', 'LIKE', 'ArchTest %')->pluck('id');
    if ($authorIds->isNotEmpty()) {
        archDb()->table('book_authors')->whereIn('author_id', $authorIds)->delete();
        archDb()->table('archive_sources')->whereIn('author_id', $authorIds)->delete();
        archDb()->table('authors')->whereIn('id', $authorIds)->delete();
    }
    archDb()->table('archive_sources')->where('display_name', 'LIKE', 'ArchTest %')->delete();
    archDb()->table('archive_sources')->where('slug', 'LIKE', 'archtest-%')->delete();
    $shelfIds = archDb()->table('shelves')->where('name', 'LIKE', 'ArchTest %')->pluck('id');
    if ($shelfIds->isNotEmpty()) {
        archDb()->table('shelf_items')->whereIn('shelf_id', $shelfIds)->delete();
        archDb()->table('shelves')->whereIn('id', $shelfIds)->delete();
    }
    archDb()->table('library')->where('book', 'LIKE', 'archtest\_%')->delete();
}

beforeEach(fn () => archCleanup());

/** A committed public (or private) shelf with $readable readable public books. */
function archSeedShelf(int $readable = 1, string $visibility = 'public'): string
{
    $shelfId = (string) Str::uuid();
    archDb()->table('shelves')->insert([
        'id' => $shelfId, 'creator' => 'archtest_creator', 'name' => 'ArchTest shelf ' . Str::random(6),
        'slug' => 'archtest-shelf-' . Str::lower(Str::random(6)), 'visibility' => $visibility,
        'default_sort' => 'recent', 'created_at' => now(), 'updated_at' => now(),
    ]);

    for ($i = 0; $i < $readable; $i++) {
        $book = 'archtest_' . Str::lower(Str::random(10));
        archDb()->table('library')->insert([
            'book' => $book, 'title' => "ArchTest Doc {$i}", 'visibility' => 'public',
            'has_nodes' => true, 'creator' => 'archtest_creator',
            'timestamp' => round(microtime(true) * 1000), 'raw_json' => '{}',
        ]);
        archDb()->table('shelf_items')->insert([
            'shelf_id' => $shelfId, 'book' => $book, 'added_at' => now(),
        ]);
    }

    return $shelfId;
}

function archSeedArchive(string $shelfId, array $opts = []): object
{
    $row = array_merge([
        'id'           => (string) Str::uuid(),
        'shelf_id'     => $shelfId,
        'slug'         => 'archtest-' . Str::lower(Str::random(8)),
        'display_name' => 'ArchTest Archive',
        'about'        => "ArchTest first paragraph.\n\nArchTest second paragraph.",
        'certified_at' => now(),
        'created_at'   => now(),
        'updated_at'   => now(),
    ], $opts);
    archDb()->table('archive_sources')->insert($row);

    return (object) $row;
}

/* ----------------  /a/{slug}  ---------------- */

test('archive page renders name, about copy and shelf feed tabs for a public shelf', function () {
    $shelfId = archSeedShelf(2);
    $archive = archSeedArchive($shelfId, [
        'about' => "ArchTest first paragraph.\n\nArchTest imported from <a href=\"https://example.org/src\">the source</a>.",
    ]);

    $resp = $this->get('/a/' . $archive->slug);
    $resp->assertStatus(200)
        ->assertSee('ArchTest Archive')
        ->assertSee('ArchTest first paragraph.')
        // About copy renders UNESCAPED — links to the scraped source are the point.
        ->assertSee('<a href="https://example.org/src">the source</a>', false)
        ->assertSee('data-shelf-id="' . $shelfId . '"', false)
        ->assertSee('2 documents readable');

    // Auto-load deferral contract, same as home/journal pages.
    $resp->assertDontSee('arranger-button active', false);
});

test('about copy is sanitized: links survive the save and render, scripts do not', function () {
    $shelfId = archSeedShelf(1);
    $this->loginUser(['is_admin' => true]);

    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => 'archtest-xss', 'display_name' => 'ArchTest XSS',
        'about' => 'Docs from <a href="https://example.org/x">here</a>.<script>alert(1)</script>',
    ])->assertStatus(200);

    $stored = (string) DB::table('archive_sources')->where('shelf_id', $shelfId)->value('about');
    expect($stored)->toContain('<a href="https://example.org/x">')
        ->and($stored)->not->toContain('<script');
});

test('archive page over a private shelf says not yet public and offers no feeds', function () {
    $shelfId = archSeedShelf(1, 'private');
    $archive = archSeedArchive($shelfId);

    $this->get('/a/' . $archive->slug)
        ->assertStatus(200)
        ->assertSee('Not yet public')
        ->assertDontSee('data-shelf-id', false);
});

test('unknown archive slug 404s', function () {
    $this->get('/a/archtest-nope')->assertStatus(404);
});

/* ----------------  /a index + homepage list  ---------------- */

test('/a and the homepage list only certified archives holding readable documents', function () {
    $listed = archSeedArchive(archSeedShelf(3), ['display_name' => 'ArchTest Listed']);
    archSeedArchive(archSeedShelf(0), ['display_name' => 'ArchTest Empty']);
    archSeedArchive(archSeedShelf(2), ['display_name' => 'ArchTest Uncertified', 'certified_at' => null]);

    $this->get('/a')->assertStatus(200)
        ->assertSee('ArchTest Listed')
        ->assertDontSee('ArchTest Empty')
        ->assertDontSee('ArchTest Uncertified');

    $this->get('/')->assertStatus(200)
        ->assertSee('/a/' . $listed->slug)
        ->assertSee('ArchTest Listed')
        ->assertDontSee('ArchTest Empty')
        ->assertDontSee('ArchTest Uncertified');
});

/* ----------------  console slug convenience  ---------------- */

test('the console resolves archive and shelf slugs to the shelf uuid, public shelves only', function () {
    $shelfId = archSeedShelf(1);
    $archive = archSeedArchive($shelfId);
    $shelfSlug = archDb()->table('shelves')->where('id', $shelfId)->value('slug');
    $this->loginUser(['is_admin' => true]);

    // Archive slug → redirect to the uuid page.
    $this->get('/maintainer/shelf-import/' . $archive->slug)
        ->assertRedirect("/maintainer/shelf-import/{$shelfId}");

    // The shelf's own slug works too (unique among public shelves here).
    $this->get('/maintainer/shelf-import/' . $shelfSlug)
        ->assertRedirect("/maintainer/shelf-import/{$shelfId}");

    // A private shelf's slug resolves nothing — the console is public-only.
    $privateId = archSeedShelf(0, 'private');
    $privateSlug = archDb()->table('shelves')->where('id', $privateId)->value('slug');
    $this->get('/maintainer/shelf-import/' . $privateSlug)->assertStatus(404);
});

/* ----------------  console endpoints  ---------------- */

test('archive record endpoints are admin-only', function () {
    $shelfId = archSeedShelf(1);
    $this->loginUser();

    $this->getJson("/api/maintainer/shelf-import/{$shelfId}/archive")->assertStatus(403);
    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => 'archtest-x', 'display_name' => 'ArchTest X',
    ])->assertStatus(403);
});

test('admin can create, read back and certify an archive record', function () {
    $shelfId = archSeedShelf(1);
    $this->loginUser(['is_admin' => true]);

    $this->getJson("/api/maintainer/shelf-import/{$shelfId}/archive")
        ->assertStatus(200)->assertJson(['archive' => null]);

    $resp = $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => 'archtest-nam', 'display_name' => 'ArchTest NAM',
        'about' => 'ArchTest copy.', 'certified' => true,
    ]);
    $resp->assertStatus(200)
        ->assertJsonPath('archive.slug', 'archtest-nam')
        ->assertJsonPath('archive.certified', true)
        ->assertJsonPath('archive.public_page', '/a/archtest-nam');

    // Upsert: a second save updates the same record (one per shelf) and
    // un-certifying clears the timestamp.
    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => 'archtest-nam', 'display_name' => 'ArchTest NAM 2', 'certified' => false,
    ])->assertStatus(200)->assertJsonPath('archive.certified', false);

    // Default connection: the POST wrote inside the test transaction, which
    // pgsql_admin (a separate connection) cannot see. archive_sources has no
    // RLS, so the plain read works.
    expect(DB::table('archive_sources')->where('shelf_id', $shelfId)->count())->toBe(1)
        ->and(DB::table('archive_sources')->where('shelf_id', $shelfId)->value('display_name'))->toBe('ArchTest NAM 2');
});

test('a slug naming another archive is refused, as is a non-public shelf', function () {
    $taken = archSeedArchive(archSeedShelf(1));
    $shelfId = archSeedShelf(1);
    $privateShelf = archSeedShelf(1, 'private');
    $this->loginUser(['is_admin' => true]);

    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => $taken->slug, 'display_name' => 'ArchTest Dup',
    ])->assertStatus(422);

    $this->postJson("/api/maintainer/shelf-import/{$privateShelf}/archive", [
        'slug' => 'archtest-priv', 'display_name' => 'ArchTest Priv',
    ])->assertStatus(404);

    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => 'Bad Slug!', 'display_name' => 'ArchTest Bad',
    ])->assertStatus(422);
});

/* ----------------  "Authors so far" on a collection archive  ---------------- */

/** An author with a live (public) author page, linked to $books. Returns the page slug. */
function archSeedAuthor(string $name, array $books, bool $withPage = true): string
{
    $authorId = (string) Str::uuid();
    $slug = 'archtest-au-' . Str::lower(Str::random(6));
    archDb()->table('authors')->insert(['id' => $authorId, 'slug' => $slug, 'display_name' => $name]);
    foreach ($books as $book) {
        archDb()->table('book_authors')->insert(['book' => $book, 'author_id' => $authorId, 'role' => 'author', 'source' => 'import']);
    }
    if ($withPage) {
        $pageShelf = archSeedShelf(0);
        archDb()->table('archive_sources')->insert([
            'id' => (string) Str::uuid(), 'shelf_id' => $pageShelf, 'slug' => $slug, 'display_name' => null,
            'kind' => 'author', 'author_id' => $authorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $slug;
}

test('a collection archive names its authors, each linking to their author page', function () {
    $shelfId = archSeedShelf(3);
    $archive = archSeedArchive($shelfId);
    $books = archDb()->table('shelf_items')->where('shelf_id', $shelfId)->pluck('book')->all();

    $marx = archSeedAuthor('ArchTest Marx', [$books[0], $books[1]]);
    $lenin = archSeedAuthor('ArchTest Lenin', [$books[2]]);
    archSeedAuthor('ArchTest Pageless', [$books[2]], withPage: false); // no page → no link, no name

    $html = $this->get('/a/' . $archive->slug)->assertOk()->getContent();

    expect($html)->toContain('Authors so far:')
        ->toContain('<a href="/a/' . $marx . '" tabindex="-1">ArchTest Marx · 2 texts <span class="open-icon">↗</span></a>')
        ->toContain('<a href="/a/' . $lenin . '" tabindex="-1">ArchTest Lenin · 1 text <span class="open-icon">↗</span></a>')
        ->not->toContain('ArchTest Pageless');
    // Most texts first.
    expect(strpos($html, 'ArchTest Marx'))->toBeLessThan(strpos($html, 'ArchTest Lenin'));
});

test('an author page does not get an authors line', function () {
    $shelfId = archSeedShelf(1);
    $book = archDb()->table('shelf_items')->where('shelf_id', $shelfId)->value('book');
    $authorId = (string) Str::uuid();
    archDb()->table('authors')->insert(['id' => $authorId, 'slug' => 'archtest-solo-' . Str::lower(Str::random(5)), 'display_name' => 'ArchTest Solo']);
    archDb()->table('book_authors')->insert(['book' => $book, 'author_id' => $authorId, 'role' => 'author', 'source' => 'import']);
    $page = archSeedArchive($shelfId, ['kind' => 'author', 'author_id' => $authorId, 'display_name' => null]);

    $this->get('/a/' . $page->slug)->assertOk()->assertDontSee('Authors so far:');
});

/* ----------------  homepage sections: archives vs courses  ---------------- */

test('the homepage groups certified archives into Archives and Courses under one intro', function () {
    archSeedArchive(archSeedShelf(2), ['display_name' => 'ArchTest Collection']);
    archSeedArchive(archSeedShelf(1), ['display_name' => 'ArchTest Reading List', 'homepage_group' => 'course']);

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('We are currently importing, and systematically hyperciting:')
        ->toContain('>Archives</h2>')
        ->toContain('>Courses</h2>')
        ->toContain('ArchTest Collection</span>&nbsp;<span class="open-icon">↗</span> <span class="copy-list-count">· 2 documents</span>')
        ->toContain('ArchTest Reading List</span>&nbsp;<span class="open-icon">↗</span> <span class="copy-list-count">· 1 text</span>');
    // Each lands under its own heading.
    $courses = strpos($html, '>Courses</h2>');
    expect(strpos($html, 'ArchTest Collection'))->toBeLessThan($courses)
        ->and(strpos($html, 'ArchTest Reading List'))->toBeGreaterThan($courses);
});

test('the console sets the homepage section, and saving an owner-minted archive does not pin its borrowed name', function () {
    $shelfId = archSeedShelf(1);
    $shelfName = archDb()->table('shelves')->where('id', $shelfId)->value('name');
    $archive = archSeedArchive($shelfId, ['display_name' => null, 'about' => null, 'certified_at' => null]);
    $this->loginUser(['is_admin' => true]);

    $this->getJson("/api/maintainer/shelf-import/{$shelfId}/archive")->assertOk()
        ->assertJsonPath('archive.display_name', $shelfName)
        ->assertJsonPath('archive.homepage_group', 'archive');

    // Prefilled name sent back unchanged, plus certify + Courses.
    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => $archive->slug, 'display_name' => $shelfName, 'certified' => true, 'homepage_group' => 'course',
    ])->assertOk()->assertJsonPath('archive.homepage_group', 'course');

    $row = DB::table('archive_sources')->where('shelf_id', $shelfId)->first();
    expect($row->display_name)->toBeNull()   // still borrowing the shelf's live name
        ->and($row->homepage_group)->toBe('course')
        ->and($row->certified_at)->not->toBeNull();

    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => $archive->slug, 'display_name' => $shelfName, 'homepage_group' => 'lecture',
    ])->assertStatus(422);
});

/* ----------------  source site: the Librarian line links where the texts came from  ---------------- */

test('the archive editor saves a source site and the panel citation links to it', function () {
    $shelfId = archSeedShelf(1);
    $archive = archSeedArchive($shelfId, ['display_name' => 'ArchTest Sourced']);
    $this->loginUser(['is_admin' => true]);

    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => $archive->slug, 'display_name' => 'ArchTest Sourced', 'source_url' => 'javascript:alert(1)',
    ])->assertStatus(422);

    $this->postJson("/api/maintainer/shelf-import/{$shelfId}/archive", [
        'slug' => $archive->slug, 'display_name' => 'ArchTest Sourced', 'source_url' => 'https://www.example.org/docs/',
    ])->assertOk()->assertJsonPath('archive.source_url', 'https://www.example.org/docs/');

    $panel = $this->getJson("/api/archive-export/archive/{$archive->slug}/panel")->assertOk()
        ->assertJsonPath('librarian.url', null); // one link: the citation title
    // Cited AS the source: the archive's name, the site as title, its url, no year.
    expect($panel->json('bibtex'))->toContain('author = {{ArchTest Sourced}}')
        ->toContain('title = {example.org}')
        ->toContain('url = {https://www.example.org/docs/}')
        ->not->toContain('year =')
        ->not->toContain('maintainers');
});

