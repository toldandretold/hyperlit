<?php

/**
 * BestVersionService — read-side resolution: precedence walk + per-caller
 * visibility + fallback to any visible linked version. Endpoint-contract
 * coverage lives in tests/Feature/Citations/CanonicalBestVersionTest.php;
 * this exercises the service directly, including pointer→pointer skipping
 * (an invisible higher authority falls through to the next pointer, not
 * straight to the linked-version fallback).
 */

use App\Models\CanonicalSource;
use App\Services\CanonicalVersions\BestVersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/CanonicalSeedHelpers.php';

beforeEach(function () {
    canonvCleanup();
    $this->service = new BestVersionService();
});

function canonvBest(string $canonicalId, ?object $user = null, ?string $anonToken = null): ?string
{
    // The service reads library via the default connection, which is RLS'd.
    // Mirror SetDatabaseSessionContext so the policies see the caller —
    // in production the middleware does this before the service runs.
    DB::statement("SELECT set_config('app.current_user', ?, false)", [$user->name ?? '']);
    DB::statement("SELECT set_config('app.current_token', ?, false)", [$user->user_token ?? $anonToken ?? '']);

    return app(BestVersionService::class)->bestVisibleVersion(
        CanonicalSource::find($canonicalId),
        $user,
        $anonToken,
    );
}

test('walks the full precedence order', function () {
    $author    = canonvSeedLibrary(['title' => 'CanonV Author Ed']);
    $publisher = canonvSeedLibrary(['title' => 'CanonV Publisher Ed']);
    $commons   = canonvSeedLibrary(['title' => 'CanonV Commons Ed']);
    $auto      = canonvSeedLibrary(['title' => 'CanonV Auto Ed']);

    $id = canonvSeedCanonical([
        'title'                  => 'CanonV Full Precedence',
        'author_version_book'    => $author,
        'publisher_version_book' => $publisher,
        'commons_version_book'   => $commons,
        'auto_version_book'      => $auto,
    ]);

    expect(canonvBest($id))->toBe($author);

    // Knock out the winner each round; the next authority takes over.
    canonvDb()->table('canonical_source')->where('id', $id)->update(['author_version_book' => null]);
    expect(canonvBest($id))->toBe($publisher);

    canonvDb()->table('canonical_source')->where('id', $id)->update(['publisher_version_book' => null]);
    expect(canonvBest($id))->toBe($commons);

    canonvDb()->table('canonical_source')->where('id', $id)->update(['commons_version_book' => null]);
    expect(canonvBest($id))->toBe($auto);
});

test('an invisible higher authority falls through to the NEXT pointer, not the fallback', function () {
    $owner = canonvSeedUser('canonv_owner');
    $privateAuthor = canonvSeedLibrary([
        'title'      => 'CanonV Private Author Ed',
        'creator'    => $owner->name,
        'visibility' => 'private',
        'listed'     => false,
    ]);
    $publicAuto = canonvSeedLibrary(['title' => 'CanonV Public Auto Ed']);

    $id = canonvSeedCanonical([
        'title'               => 'CanonV Skip To Next',
        'author_version_book' => $privateAuthor,
        'auto_version_book'   => $publicAuto,
    ]);

    // Anonymous caller: skips the private author edition, lands on auto.
    expect(canonvBest($id))->toBe($publicAuto);

    // The owner still gets their private author edition.
    expect(canonvBest($id, $owner))->toBe($privateAuthor);
});

test('public UNLISTED versions are resolvable (auto stubs are created public+unlisted)', function () {
    // `listed` only governs homepage listings — requiring it here would make
    // every auto version invisible to anonymous callers (regression: all
    // library:create-auto-versions output is public + listed=false).
    $autoStub = canonvSeedLibrary([
        'title'  => 'CanonV Unlisted Auto Ed',
        'listed' => false,
    ]);
    $id = canonvSeedCanonical([
        'title'             => 'CanonV Unlisted Pointer',
        'auto_version_book' => $autoStub,
    ]);
    expect(canonvBest($id))->toBe($autoStub);

    // Same rule on the fallback path (linked but no pointer).
    $id2 = canonvSeedCanonical(['title' => 'CanonV Unlisted Fallback']);
    $linked = canonvSeedLibrary([
        'title'               => 'CanonV Unlisted Linked',
        'listed'              => false,
        'canonical_source_id' => $id2,
    ]);
    expect(canonvBest($id2))->toBe($linked);
});

test('falls back to any visible linked version when no pointer resolves', function () {
    $id = canonvSeedCanonical(['title' => 'CanonV Fallback']);
    $linked = canonvSeedLibrary([
        'title'               => 'CanonV Linked Only',
        'canonical_source_id' => $id,
    ]);

    expect(canonvBest($id))->toBe($linked);
});

test('returns null for a citation-only canonical (no versions at all)', function () {
    $id = canonvSeedCanonical(['title' => 'CanonV Citation Only']);

    expect(canonvBest($id))->toBeNull();
});

test('bestPublicContentVersion prefers pointers with content, skips contentless and private ones', function () {
    $id = canonvSeedCanonical(['title' => 'CanonV Content Resolution']);

    $contentlessAuthor = canonvSeedLibrary(['title' => 'CanonV Author NoNodes', 'has_nodes' => false]);
    $privateCommons    = canonvSeedLibrary(['title' => 'CanonV Commons Private', 'visibility' => 'private', 'has_nodes' => true]);
    $publicAuto        = canonvSeedLibrary(['title' => 'CanonV Auto Content', 'has_nodes' => true, 'listed' => false]);

    canonvDb()->table('canonical_source')->where('id', $id)->update([
        'author_version_book'  => $contentlessAuthor,
        'commons_version_book' => $privateCommons,
        'auto_version_book'    => $publicAuto,
    ]);

    $best = app(BestVersionService::class)->bestPublicContentVersion(CanonicalSource::find($id));

    expect($best['book'])->toBe($publicAuto);
    expect($best['pointer'])->toBe('auto_version_book');
});

test('bestPublicContentVersion falls back to any public linked version, else null', function () {
    $id = canonvSeedCanonical(['title' => 'CanonV Content Fallback']);
    $linked = canonvSeedLibrary([
        'title'               => 'CanonV Linked Content',
        'canonical_source_id' => $id,
        'has_nodes'           => true,
    ]);

    $best = app(BestVersionService::class)->bestPublicContentVersion(CanonicalSource::find($id));
    expect($best['book'])->toBe($linked);
    expect($best['pointer'])->toBeNull();

    $empty = canonvSeedCanonical(['title' => 'CanonV Content None']);
    expect(app(BestVersionService::class)->bestPublicContentVersion(CanonicalSource::find($empty)))->toBeNull();
});

test('never leaks another user\'s private fallback version', function () {
    $owner = canonvSeedUser('canonv_private_owner');
    $id = canonvSeedCanonical(['title' => 'CanonV Private Fallback']);
    canonvSeedLibrary([
        'title'               => 'CanonV Private Linked',
        'canonical_source_id' => $id,
        'creator'             => $owner->name,
        'visibility'          => 'private',
        'listed'              => false,
    ]);

    $stranger = canonvSeedUser('canonv_stranger');
    expect(canonvBest($id))->toBeNull();
    expect(canonvBest($id, $stranger))->toBeNull();
    expect(canonvBest($id, $owner))->not->toBeNull();
});

test('a WebFetch page is never the content version of a book, only of a web canonical', function () {
    // tripleC 2026-12-04: Decoding Reality resolved to its Wikipedia article.
    $book = canonvSeedCanonical(['title' => 'CanonV Decoding Reality', 'type' => 'book']);
    canonvSeedLibrary(['title' => 'CanonV Decoding Reality', 'type' => 'web_source', 'creator' => 'WebFetch', 'canonical_source_id' => $book]);
    expect(app(BestVersionService::class)->bestPublicContentVersion(CanonicalSource::find($book)))->toBeNull();

    // ...even when it sits in a precedence pointer.
    $pointed = canonvSeedCanonical(['title' => 'CanonV Pointed Book', 'type' => 'book']);
    $page = canonvSeedLibrary(['title' => 'CanonV Pointed Page', 'type' => 'web_source', 'creator' => 'WebFetch']);
    canonvDb()->table('canonical_source')->where('id', $pointed)->update(['auto_version_book' => $page]);
    expect(app(BestVersionService::class)->bestPublicContentVersion(CanonicalSource::find($pointed)))->toBeNull();

    // A web canonical's version IS a web page — and so may an untyped work's be
    // (an op-ed, a full text posted as HTML): only a BOOK is ruled out.
    foreach (['web', null, 'article'] as $type) {
        $web = canonvSeedCanonical(['title' => 'CanonV News Page ' . $type, 'type' => $type]);
        $news = canonvSeedLibrary(['title' => 'CanonV News Page ' . $type, 'type' => 'web_source', 'creator' => 'WebFetch', 'canonical_source_id' => $web]);
        expect(app(BestVersionService::class)->bestPublicContentVersion(CanonicalSource::find($web))['book'])->toBe($news);
    }
});

test('a citation stub never adopts a WebFetch page, a private book or a sub-book by title+year', function () {
    $writer = app(\App\Services\OpenAlex\LibraryStubWriter::class);
    $work = ['title' => 'CanonV Times of the Technoculture', 'author' => 'Robins, Kevin', 'year' => 1999,
        'type' => 'book', 'source' => 'open_library', 'open_library_key' => null];

    $page = canonvSeedLibrary(['title' => 'CanonV Times of the Technoculture', 'type' => 'web_source', 'creator' => 'WebFetch']);
    $private = canonvSeedLibrary(['title' => 'CanonV Times of the Technoculture', 'type' => 'book', 'visibility' => 'private']);
    $sub = canonvSeedLibrary(['book' => 'book_canonv_x/Fn1', 'title' => 'CanonV Times of the Technoculture']);
    canonvDb()->table('library')->whereIn('book', [$page, $private, $sub])->update(['year' => 1999]);

    $stub = $writer->createOrFindStub($work);
    expect($stub)->not->toBeIn([$page, $private, $sub]);
    expect(canonvDb()->table('library')->where('book', $stub)->value('type'))->toBe('book');

    // A real stub of the same work IS reused.
    expect($writer->createOrFindStub($work))->toBe($stub);
});

test('linkFromNormalisedWork returns the canonical but never links a WebFetch page to a BOOK', function () {
    $page = canonvSeedLibrary(['title' => 'CanonV Wikipedia Page', 'type' => 'web_source', 'creator' => 'WebFetch']);
    $canonical = app(\App\Services\CanonicalSourceMatcher::class)->linkFromNormalisedWork(
        \App\Models\PgLibrary::on('pgsql_admin')->where('book', $page)->first(),
        canonvNormalisedWork(['title' => 'CanonV Wikipedia Linked Work', 'type' => 'book', 'openalex_id' => 'W_canonv_web_1', 'doi' => '10.9999/canonv-web']),
        'open_library',
        'citation_scan_open_library',
    );

    expect($canonical->id)->not->toBeNull();
    expect(canonvDb()->table('library')->where('book', $page)->value('canonical_source_id'))->toBeNull();
});

test('library:unlink-web-impostors unlinks the page and repoints identifier-resolved citations to a real stub', function () {
    $cid = canonvSeedCanonical(['title' => 'CanonV Decoding Reality', 'author' => 'Vedral, Vlatko', 'year' => 2010, 'type' => 'book', 'foundation_source' => 'open_library_ingest']);
    $page = canonvSeedLibrary(['title' => 'CanonV Decoding Reality', 'type' => 'web_source', 'creator' => 'WebFetch', 'canonical_source_id' => $cid]);
    canonvDb()->table('canonical_source')->where('id', $cid)->update(['auto_version_book' => $page]);
    $citing = 'book_canonv_' . Str::random(8);
    foreach ([['vedral2011', 'open_library'], ['webcite', 'web_fetch']] as [$ref, $method]) {
        canonvDb()->table('bibliography')->insert([
            'book' => $citing, 'referenceId' => $ref, 'content' => $ref, 'canonical_source_id' => $cid,
            'foundation_source' => $page, 'match_method' => $method, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $this->artisan('library:unlink-web-impostors')->assertSuccessful();
    expect(canonvDb()->table('library')->where('book', $page)->value('canonical_source_id'))->toBe($cid); // dry run

    $this->artisan('library:unlink-web-impostors', ['--apply' => true])->assertSuccessful();
    expect(canonvDb()->table('library')->where('book', $page)->value('canonical_source_id'))->toBeNull();
    expect(canonvDb()->table('canonical_source')->where('id', $cid)->value('auto_version_book'))->toBeNull();

    $bib = canonvDb()->table('bibliography')->where('book', $citing)->get()->keyBy('referenceId');
    $stub = $bib['vedral2011']->foundation_source;
    expect($stub)->not->toBe($page);
    expect(canonvDb()->table('library')->where('book', $stub)->first(['type', 'canonical_source_id']))
        ->type->toBe('book')->canonical_source_id->toBe($cid);
    expect($bib['webcite']->foundation_source)->toBe($page); // resolved BY the fetch: the page is honest there

    // A page linked to a NON-book work may be that work: listed, never touched.
    $oped = canonvSeedCanonical(['title' => 'CanonV Occupy Roots', 'type' => null]);
    $alj = canonvSeedLibrary(['title' => 'CanonV Occupy Roots', 'type' => 'web_source', 'creator' => 'WebFetch', 'canonical_source_id' => $oped]);
    $this->artisan('library:unlink-web-impostors', ['--apply' => true])->assertSuccessful();
    expect(canonvDb()->table('library')->where('book', $alj)->value('canonical_source_id'))->toBe($oped);

    // ...unless a human names it.
    $this->artisan('library:unlink-web-impostors', ['--apply' => true, '--book' => [$alj]])->assertSuccessful();
    expect(canonvDb()->table('library')->where('book', $alj)->value('canonical_source_id'))->toBeNull();
});

test('canonicalize never title-searches a WebFetch page into a book', function () {
    $page = canonvSeedLibrary(['title' => 'CanonV The Marbled Swarm', 'author' => 'Cooper, Dennis', 'type' => 'web_source', 'creator' => 'WebFetch']);
    $result = app(\App\Services\CanonicalSourceMatcher::class)->match(\App\Models\PgLibrary::on('pgsql_admin')->where('book', $page)->first());
    expect($result['status'])->toBe(\App\Services\CanonicalSourceMatcher::STATUS_NO_MATCH);
    expect(canonvDb()->table('library')->where('book', $page)->value('canonical_source_id'))->toBeNull();
});
