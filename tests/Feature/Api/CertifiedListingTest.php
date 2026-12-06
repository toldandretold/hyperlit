<?php

/**
 * Certifying a journal or archive LISTS its texts (App\Services\Archives\CertifiedListing):
 * one chosen version per work (the shelf's members, each its canonical's auto_version_book),
 * system-owned, public, content-bearing — and un-certifying unlists exactly what certify
 * listed, never a book listed for another reason.
 *
 * Seeds via pgsql_admin (committed), cleaned before and after (beforeApplicationDestroyed
 * runs after RefreshDatabase's rollback, so the admin deletes cannot deadlock).
 */

use App\Services\CanonicalVersions\AutoVersionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function clDb()
{
    return DB::connection('pgsql_admin');
}

function clCleanup(): void
{
    $shelfIds = clDb()->table('shelves')->where('name', 'LIKE', 'CLT %')->pluck('id');
    clDb()->table('archive_sources')->whereIn('shelf_id', $shelfIds)->delete();
    clDb()->table('journal_sources')->where('display_name', 'LIKE', 'CLT %')->delete();
    clDb()->table('shelf_items')->whereIn('shelf_id', $shelfIds)->delete();
    clDb()->table('shelves')->whereIn('id', $shelfIds)->delete();
    clDb()->table('canonical_source')->where('title', 'LIKE', 'CLT %')->delete();
    clDb()->table('library')->where('book', 'LIKE', 'book_clt%')->delete();
}

beforeEach(function () {
    clCleanup();
    $this->beforeApplicationDestroyed(fn () => clCleanup());
});

function clShelf(): string
{
    $id = (string) Str::uuid();
    clDb()->table('shelves')->insert([
        'id' => $id, 'creator' => AutoVersionResolver::CREATOR, 'name' => 'CLT ' . Str::random(6),
        'slug' => 'clt-' . Str::lower(Str::random(8)), 'visibility' => 'public',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** A library row, optionally shelved. */
function clBook(?string $shelfId, array $opts = []): string
{
    $book = 'book_clt_' . Str::lower(Str::random(8));
    clDb()->table('library')->insert(array_merge([
        'book' => $book, 'title' => 'CLT book', 'visibility' => 'public', 'listed' => false,
        'has_nodes' => true, 'type' => 'book', 'raw_json' => '[]', 'timestamp' => 0,
        'creator' => AutoVersionResolver::CREATOR, 'created_at' => now(),
    ], $opts));
    if ($shelfId) {
        clDb()->table('shelf_items')->insert(['shelf_id' => $shelfId, 'book' => $book, 'added_at' => now()]);
    }

    return $book;
}

/** An article with two lanes; $chosen (0|1) is the canonical's auto_version_book. Both shelved. */
function clArticle(string $shelfId, int $chosen = 0): array
{
    $canonicalId = (string) Str::uuid();
    $lanes = [
        clBook($shelfId, ['canonical_source_id' => $canonicalId]),
        clBook($shelfId, ['canonical_source_id' => $canonicalId]),
    ];
    clDb()->table('canonical_source')->insert([
        'id' => $canonicalId, 'title' => 'CLT article', 'is_oa' => true,
        'auto_version_book' => $lanes[$chosen], 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $lanes;
}

function clListed(string $book): bool
{
    return (bool) clDb()->table('library')->where('book', $book)->value('listed');
}

test('certifying an archive lists its system-owned works; un-certifying unlists only those', function () {
    $this->loginUser(['is_admin' => true]);
    $shelf = clShelf();

    $work = clBook($shelf);                                                  // listed
    $empty = clBook($shelf, ['has_nodes' => false]);                         // nothing to read
    $private = clBook($shelf, ['visibility' => 'private']);                  // not public
    $users = clBook($shelf, ['creator' => 'clt_someone']);                   // a person's own book
    $already = clBook($shelf, ['listed' => true]);                           // listed for another reason
    $elsewhere = clBook(null);                                               // not a member

    $save = fn (bool $certified) => $this->postJson("/api/maintainer/shelf-import/{$shelf}/archive", [
        'slug' => 'clt-arch-' . substr($shelf, 0, 8), 'display_name' => 'CLT Archive', 'certified' => $certified,
    ])->assertOk();

    $save(true)->assertJsonPath('listed', 1);
    expect(clListed($work))->toBeTrue()
        ->and(clListed($empty))->toBeFalse()
        ->and(clListed($private))->toBeFalse()
        ->and(clListed($users))->toBeFalse()
        ->and(clListed($elsewhere))->toBeFalse();

    $save(false)->assertJsonPath('unlisted', 1);
    expect(clListed($work))->toBeFalse()
        ->and(clListed($already))->toBeTrue(); // never unlisted: certify didn't list it
});

test('certifying a journal lists ONE version per article — the chosen one', function () {
    $this->loginUser(['is_admin' => true]);
    $shelf = clShelf();
    $slug = 'clt-j-' . Str::lower(Str::random(6));
    clDb()->table('journal_sources')->insert([
        'id' => (string) Str::uuid(), 'openalex_source_id' => 'SCLT' . Str::upper(Str::random(6)),
        'display_name' => 'CLT Journal', 'slug' => $slug, 'shelf_id' => $shelf,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    [$pdfLane, $htmlLane] = clArticle($shelf, chosen: 1); // the ★ promoted HTML lane

    $this->postJson("/api/maintainer/journal-import/{$slug}/certify", ['certified' => true])
        ->assertOk()->assertJsonPath('listed', 1);

    expect(clListed($htmlLane))->toBeTrue()
        ->and(clListed($pdfLane))->toBeFalse();

    $this->postJson("/api/maintainer/journal-import/{$slug}/certify", ['certified' => false])
        ->assertOk()->assertJsonPath('unlisted', 1);
    expect(clListed($htmlLane))->toBeFalse();
});

test('the daily sync lists texts that joined a certified collection later, and the dry run changes nothing', function () {
    $shelf = clShelf();
    clDb()->table('archive_sources')->insert([
        'id' => (string) Str::uuid(), 'shelf_id' => $shelf, 'slug' => 'clt-sync-' . Str::lower(Str::random(6)),
        'display_name' => 'CLT Sync', 'certified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $late = clBook($shelf);

    $this->artisan('collections:sync-certified-listing', ['--dry-run' => true])->assertSuccessful();
    expect(clListed($late))->toBeFalse();

    $this->artisan('collections:sync-certified-listing')->assertSuccessful();
    expect(clListed($late))->toBeTrue()
        ->and((bool) clDb()->table('library')->where('book', $late)->value('listed_by_certify'))->toBeTrue();
});
