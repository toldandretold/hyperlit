<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(\Tests\Support\SeedsRlsFixtures::class);

/**
 * The per-book file routes (routes/web.php) serve a book's converted content
 * straight off disk from resources/markdown/{book}/ — main-text.md is the
 * WHOLE book. They are gated by App\Services\BookAccess::canAccessBookContent.
 *
 * That gate used to read the library row under RLS and treat "no visible row"
 * as "allow". A stranger cannot see a private book's row, so the privacy
 * setting itself was what let them in: every private book's full text was
 * downloadable anonymously by URL (found 2026-12-02). These lock the gate shut.
 */

const PBF_FILES = [
    'main-text.md',
    'nodes.json',
    'footnotes.json',
    'references.json',
    'main-text-footnotes.json',
    'latest_update.json',
];

function pbfBook(): string
{
    return 'pbfrls_'.Str::lower(Str::random(10));
}

function pbfPutFiles(string $book): void
{
    $dir = resource_path("markdown/{$book}");
    File::ensureDirectoryExists($dir);
    foreach (PBF_FILES as $f) {
        File::put("{$dir}/{$f}", str_ends_with($f, '.md') ? '# SECRET PRIVATE TEXT' : '{"secret":true}');
    }
}

afterEach(function () {
    foreach (File::directories(resource_path('markdown')) as $dir) {
        if (str_starts_with(basename($dir), 'pbfrls_')) {
            File::deleteDirectory($dir);
        }
    }
});

it('refuses every content file of a private book to an anonymous visitor', function (string $file) {
    $owner = $this->seedUser();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);
    pbfPutFiles($book);

    $response = $this->get("/{$book}/{$file}");
    $response->assertForbidden();
    expect($response->getContent())->not->toContain('SECRET')->not->toContain('"secret"');
})->with(PBF_FILES);

it('refuses a private book\'s files to a different logged-in user', function (string $file) {
    $owner = $this->seedUser();
    $stranger = $this->seedUser();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);
    pbfPutFiles($book);

    $this->actingAs($stranger)->get("/{$book}/{$file}")->assertForbidden();
})->with(PBF_FILES);

it('serves a private book\'s files to its owner', function (string $file) {
    $owner = $this->seedUser();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);
    pbfPutFiles($book);

    $this->actingAs($owner)->get("/{$book}/{$file}")->assertOk();
})->with(PBF_FILES);

it('serves a private book\'s files to its anonymous owner by anon_token', function () {
    $token = Str::uuid()->toString();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => null, 'creator_token' => $token, 'visibility' => 'private']);
    pbfPutFiles($book);

    $this->withCookie('anon_token', $token)->get("/{$book}/main-text.md")->assertOk();
    $this->withCookie('anon_token', Str::uuid()->toString())->get("/{$book}/main-text.md")->assertForbidden();
});

it('serves a public book\'s files to anyone (positive control)', function (string $file) {
    $owner = $this->seedUser();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'public']);
    pbfPutFiles($book);

    $this->get("/{$book}/{$file}")->assertOk();
})->with(PBF_FILES);

it('refuses an orphaned markdown dir with no library row', function () {
    $book = pbfBook();
    pbfPutFiles($book);

    $this->get("/{$book}/main-text.md")->assertForbidden();
});

it('refuses the quantizer view of a private book to a stranger', function () {
    $owner = $this->seedUser();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);

    $this->get("/q/{$book}")->assertForbidden();
    $this->getJson("/q/{$book}/Fn123/data")->assertForbidden();
});

it('governs a sub-book with no row of its own by its parent\'s row', function () {
    $owner = $this->seedUser();
    $book = pbfBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);

    $request = \Illuminate\Http\Request::create('/');
    expect(\App\Services\BookAccess::canAccessBookContent("{$book}/Fn123", $request))->toBeFalse();

    $this->actingAs($owner);
    expect(\App\Services\BookAccess::canAccessBookContent("{$book}/Fn123", $request))->toBeTrue();
});
