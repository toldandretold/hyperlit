<?php

use Illuminate\Support\Str;

uses(\Tests\Support\SeedsRlsFixtures::class);

/**
 * /mega/{book?} — the multi-column reader host page (MegaReaderController).
 *
 * The page itself serves no book content (each column is the real reader, behind its own
 * gates), but it does name the starting book and its title, so it uses the same RLS-blind,
 * fail-closed gate as every content route: a private book is a 404 to anyone who can't read
 * it, never a page that confirms it exists.
 */

function megaBook(): string
{
    return 'megarls_'.Str::lower(Str::random(10));
}

it('renders the empty host page with no book', function () {
    $this->get('/mega')->assertOk()->assertSee('Choose a book from the library', false);
});

it('renders a public book as the starting column', function () {
    $owner = $this->seedUser();
    $book = megaBook();
    $this->seedLibrary(['book' => $book, 'title' => 'Mega Public Title', 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'public']);

    $this->get("/mega/{$book}")
        ->assertOk()
        ->assertSee('Mega Public Title', false)
        ->assertSee($book, false);
});

it('refuses a private book to an anonymous visitor without naming it', function () {
    $owner = $this->seedUser();
    $book = megaBook();
    $this->seedLibrary(['book' => $book, 'title' => 'Secret Mega Title', 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);

    $response = $this->get("/mega/{$book}");
    $response->assertNotFound();
    expect($response->getContent())->not->toContain('Secret Mega Title');
});

it('refuses a private book to a different logged-in user', function () {
    $owner = $this->seedUser();
    $stranger = $this->seedUser();
    $book = megaBook();
    $this->seedLibrary(['book' => $book, 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);

    $this->actingAs($stranger)->get("/mega/{$book}")->assertNotFound();
});

it('opens a private book for its owner', function () {
    $owner = $this->seedUser();
    $book = megaBook();
    $this->seedLibrary(['book' => $book, 'title' => 'Owner Mega Title', 'creator' => $owner->name, 'creator_token' => $owner->user_token, 'visibility' => 'private']);

    $this->actingAs($owner)->get("/mega/{$book}")->assertOk()->assertSee('Owner Mega Title', false);
});

it('404s a book that does not exist', function () {
    $this->get('/mega/'.megaBook())->assertNotFound();
});
