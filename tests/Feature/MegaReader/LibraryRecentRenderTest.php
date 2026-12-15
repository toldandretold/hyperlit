<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(\Tests\Support\SeedsRlsFixtures::class);

/**
 * POST /api/user-home/render with sort=recent returns the id of the user's DEFAULT home book
 * ({name}All / {name}Private / {name}). Only the /u/ page render used to generate that book,
 * so a caller that never rendered the page — the mega-reader's library rail — was handed an
 * id with no nodes and showed "Nothing on this shelf yet" over a full library. The endpoint
 * now makes sure the book it names exists.
 */

function mlrDb()
{
    return DB::connection('pgsql_admin');
}

function mlrCleanup(string $username): void
{
    $key = str_replace(' ', '', $username);
    foreach ([$key, $key.'All', $key.'Private'] as $home) {
        mlrDb()->table('nodes')->where('book', $home)->delete();
        mlrDb()->table('library')->where('book', $home)->delete();
    }
    mlrDb()->table('library')->where('book', 'LIKE', 'mlr\_%')->delete();
}

it('generates the default library book the recent render names', function () {
    $owner = $this->seedUser();
    mlrCleanup($owner->name);
    $book = 'mlr_'.Str::lower(Str::random(10));
    mlrDb()->table('library')->insert([
        'book' => $book, 'title' => 'Mega Library Fixture', 'visibility' => 'private', 'has_nodes' => true,
        'creator' => $owner->name, 'creator_token' => $owner->user_token, 'timestamp' => 1000, 'raw_json' => '{}',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    try {
        $bookId = $this->actingAs($owner)
            ->postJson('/api/user-home/render', ['visibility' => 'all', 'sort' => 'recent'])
            ->assertOk()
            ->json('bookId');

        expect($bookId)->toBe(str_replace(' ', '', $owner->name).'All');
        $cards = mlrDb()->table('nodes')->where('book', $bookId)->pluck('content')->implode('');
        expect($cards)->toContain('libraryCard')->toContain($book);
    } finally {
        mlrCleanup($owner->name);
    }
});
