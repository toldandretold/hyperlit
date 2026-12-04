<?php

/**
 * CanonicalSourceMatcher::preview() + verifyAndLink() — the read-only candidate preview and the
 * user-confirmed apply that power the [check source] flow. preview must surface the candidate's
 * citation WITHOUT writing; verifyAndLink must link the canonical, OVERWRITE the library row's
 * identity fields, and stamp the verified state. External API services are mocked.
 */

use App\Models\PgLibrary;
use App\Services\CanonicalSourceMatcher;
use App\Services\OpenAlexService;
use App\Services\OpenLibraryService;
use App\Services\SemanticScholarService;

require_once __DIR__ . '/CanonicalSeedHelpers.php';

beforeEach(function () {
    canonvCleanup();
});

function spvLibrary(array $update = []): PgLibrary
{
    $book = canonvSeedLibrary(['title' => 'CanonV Old Title', 'author' => 'Old, Author']);
    if ($update) {
        canonvDb()->table('library')->where('book', $book)->update($update);
    }
    return PgLibrary::on('pgsql_admin')->where('book', $book)->firstOrFail();
}

test('preview returns the DOI candidate and writes nothing', function () {
    $lib = spvLibrary(['doi' => '10.1/spv']);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('fetchByDoi')->once()->andReturn(
            canonvNormalisedWork(['title' => 'CanonV Real Work', 'doi' => '10.1/spv'])
        );
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['status'])->toBe('linked_new');
    expect($res['method'])->toBe('openalex_doi');
    expect($res['candidate']['title'])->toBe('CanonV Real Work');
    expect($res['alreadyLinked'])->toBeFalse();
    // No canonical row was created by a preview.
    expect(canonvDb()->table('canonical_source')->where('doi', '10.1/spv')->exists())->toBeFalse();
});

test('preview extracts a DOI from the url when the doi column is empty', function () {
    // doi column null, but the DOI lives in the url (a very common upload shape).
    $lib = spvLibrary(['url' => 'https://doi.org/10.1080/13563467.2020.1841143']);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractDoi')->andReturnUsing(
            fn ($text) => preg_match('#(10\.\d{4,9}/[^\s]+)#', (string) $text, $mm) ? $mm[1] : null,
        );
        // preview() fetches with userFacing: true (fail fast on 429 while a
        // human waits), so the arg list is (doi, true) — a one-arg `with()`
        // silently stops matching, the DOI step returns null, and the flow
        // falls through to the broad search. Match both args so this test keeps
        // proving the DOI extracted from the url is the one fetched.
        $m->shouldReceive('fetchByDoi')->with('10.1080/13563467.2020.1841143', true)->once()
            ->andReturn(canonvNormalisedWork(['title' => 'CanonV Real Title', 'doi' => '10.1080/13563467.2020.1841143']));
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['status'])->toBe('linked_new');
    expect($res['method'])->toBe('openalex_doi');
    expect($res['candidate']['title'])->toBe('CanonV Real Title');
});

test('preview reports an already-linked book as such', function () {
    $canonicalId = canonvSeedCanonical(['title' => 'CanonV Linked', 'doi' => '10.1/linked']);
    $lib = spvLibrary([
        'canonical_source_id'    => $canonicalId,
        'canonical_match_method' => 'openalex_doi',
        'canonical_match_score'  => 1.0,
    ]);

    // No API mock needed — already-linked short-circuits before any external call.
    $this->mock(OpenAlexService::class);

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['status'])->toBe('already_linked');
    expect($res['alreadyLinked'])->toBeTrue();
    expect($res['current']['title'])->toBe('CanonV Linked');
});

test('verifyAndLink links the canonical, overwrites identity fields, and stamps user_verified', function () {
    $lib = spvLibrary();

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]);
    });

    $normalised = canonvNormalisedWork([
        'title'       => 'CanonV Verified Title',
        'author'      => 'Verified, Author',
        'openalex_id' => 'W_canonv_test_1',
        'doi'         => '10.9999/canonv-test-doi',
    ]);

    $canonical = app(CanonicalSourceMatcher::class)->verifyAndLink($lib, $normalised, 'tester');

    // Canonical created (read via the DEFAULT connection — Eloquent writes inside the txn).
    expect(canonvCanonicalValue($canonical->id, 'title'))->toBe('CanonV Verified Title');

    // Library row updated via pgsql_admin: linked + verified + identity overwritten.
    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($row->canonical_source_id)->toBe($canonical->id);
    expect($row->canonical_match_method)->toBe('user_verified');
    expect($row->canonical_match_score)->toEqual(1.0);
    expect($row->human_reviewed_at)->not->toBeNull();
    expect($row->title)->toBe('CanonV Verified Title');   // overwritten from canonical
    expect($row->openalex_id)->toBe('W_canonv_test_1');
});

test('preview surfaces a ranked shortlist for a title-only row (no author needed)', function () {
    // No author on the row — the old gate would skip title search entirely.
    $lib = spvLibrary(['title' => 'CanonV Broad Match Title', 'author' => null]);

    // Score by candidate title so ranking is deterministic; 0.10 is below the 0.15 floor → dropped.
    $scores = [
        'CanonV Strong'  => 0.90,
        'CanonV Medium'  => 0.55,
        'CanonV Weak'    => 0.20,
        'CanonV TooWeak' => 0.10,
    ];
    $this->mock(OpenAlexService::class, function ($m) use ($scores) {
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->once()->andReturn([
            canonvNormalisedWork(['title' => 'CanonV Strong', 'openalex_id' => 'W_strong', 'doi' => null]),
            canonvNormalisedWork(['title' => 'CanonV TooWeak', 'openalex_id' => 'W_tooweak', 'doi' => null]),
        ]);
        $m->shouldReceive('metadataScore')->andReturnUsing(
            fn ($lib, $cand) => ['score' => $scores[$cand['title']] ?? 0.0],
        );
    });
    $this->mock(OpenLibraryService::class, function ($m) {
        $m->shouldReceive('search')->once()->andReturn([
            canonvNormalisedWork(['title' => 'CanonV Medium', 'open_library_key' => '/works/OLmed', 'openalex_id' => null, 'doi' => null, 'source' => 'openlibrary']),
        ]);
    });
    $this->mock(SemanticScholarService::class, function ($m) {
        $m->shouldReceive('search')->once()->andReturn([
            canonvNormalisedWork(['title' => 'CanonV Weak', 'openalex_id' => null, 'doi' => null, 'source' => 'semanticscholar', 'semantic_scholar_id' => 'S_weak']),
        ]);
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['status'])->toBe('linked_new');
    expect($res['candidate']['title'])->toBe('CanonV Strong');      // top by score
    // Aggregated across all 3 providers, floor drops the 0.10 candidate → 3 remain (candidate + 2).
    expect($res['alternates'])->toHaveCount(2);
    expect($res['alternates'][0]['title'])->toBe('CanonV Medium');  // next by score
    expect($res['alternates'][1]['title'])->toBe('CanonV Weak');
    // Per-candidate confidence is annotated for the UI.
    expect($res['candidate']['match_score'])->toEqual(0.9);
    // A preview writes nothing.
    expect(canonvDb()->table('canonical_source')->whereRaw("title LIKE 'CanonV %'")->exists())->toBeFalse();
});

test('preview folds an ISBN hit (from bibtex) into the shortlist', function () {
    $lib = spvLibrary([
        'title'  => 'CanonV ISBN Book',
        'author' => null,
        'bibtex' => '@book{x, title={CanonV ISBN Book}, isbn={9780306406157}}',
    ]);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractDoi')->andReturn(null);   // wave-3 DOI scan of the bibtex
        $m->shouldReceive('extractIsbn')->andReturn('9780306406157');
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([]);
        $m->shouldReceive('metadataScore')->andReturnUsing(
            fn ($lib, $cand) => ['score' => $cand['open_library_key'] === '/works/OLisbn' ? 0.95 : 0.2],
        );
    });
    $this->mock(OpenLibraryService::class, function ($m) {
        // The ISBN wave hits searchByIsbn; the title wave hits search (empty here).
        $m->shouldReceive('searchByIsbn')->with('9780306406157', 5)->once()->andReturn([
            canonvNormalisedWork(['title' => 'CanonV ISBN Edition', 'open_library_key' => '/works/OLisbn', 'openalex_id' => null, 'doi' => null, 'source' => 'openlibrary']),
        ]);
        $m->shouldReceive('search')->andReturn([]);
    });
    $this->mock(SemanticScholarService::class, function ($m) {
        $m->shouldReceive('search')->andReturn([]);
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['status'])->toBe('linked_new');
    expect($res['candidate']['open_library_key'])->toBe('/works/OLisbn');
});

test('preview gate: a junk/empty title returns no_match without any API call', function () {
    $lib = spvLibrary(['title' => 'a', 'author' => null]);  // below the 5-char floor

    // Fully mocked with NO provider expectations — a call would fail the strict mock.
    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractIsbn')->andReturn(null);  // resolveIsbn tolerated, nothing else
    });
    $this->mock(OpenLibraryService::class);
    $this->mock(SemanticScholarService::class);

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['status'])->toBe('no_match');
    expect($res['candidate'])->toBeNull();
});

test('verifyAndLink labels an Open Library work open_library_ingest (source="openlibrary")', function () {
    $lib = spvLibrary();

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]);
    });

    // Open Library candidates carry source='openlibrary' (no underscore) — must not fall through
    // to the openalex_ingest default, which would mis-attribute the provider in the UI.
    $normalised = canonvNormalisedWork([
        'title'            => 'CanonV OL Verified',
        'source'           => 'openlibrary',
        'open_library_key' => '/works/OLcanonv',
        'openalex_id'      => null,
        'doi'              => null,
    ]);

    $canonical = app(CanonicalSourceMatcher::class)->verifyAndLink($lib, $normalised, 'tester');

    expect(canonvCanonicalValue($canonical->id, 'foundation_source'))->toBe('open_library_ingest');
    // And the row keeps the OL key so the client can build the "view on Open Library" link.
    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($row->open_library_key)->toBe('/works/OLcanonv');
});

test('stampUserRejected marks the row reviewed without linking', function () {
    $lib = spvLibrary();

    app(CanonicalSourceMatcher::class)->stampUserRejected($lib, 'tester');

    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($row->canonical_match_method)->toBe('user_rejected');
    expect($row->canonical_source_id)->toBeNull();
    expect($row->human_reviewed_at)->not->toBeNull();
});

test('ingestExternal backfills missing OA fields on an existing canonical (no overwrite of curated data)', function () {
    // Seed + read via the model (the same default connection the matcher's identifier lookup uses),
    // so the idempotency check actually finds the existing row (a pgsql_admin seed would be invisible
    // to the RLS'd default connection). A canonical first created WITHOUT a readable OA url.
    $existing = \App\Models\CanonicalSource::create([
        'title' => 'CanonV Backfill Work', 'openalex_id' => 'W_backfill_1',
        'oa_url' => null, 'pdf_url' => null, 'work_license' => 'cc-by', // curated license stays
        'foundation_source' => 'openalex_ingest',
    ]);

    // Re-resolving by title surfaces the same work WITH its OA locations.
    app(CanonicalSourceMatcher::class)->ingestExternal(
        canonvNormalisedWork([
            'openalex_id'  => 'W_backfill_1',
            'oa_url'       => 'https://socialistregister.com/download/5594/2492',
            'work_license' => 'cc0', // should NOT overwrite the existing 'cc-by'
        ]),
        'user_verified',
    );

    $row = \App\Models\CanonicalSource::find($existing->id);
    expect($row->oa_url)->toBe('https://socialistregister.com/download/5594/2492'); // backfilled
    expect($row->pdf_url)->toBe('https://example.org/canonv.pdf');                  // backfilled from candidate
    expect($row->work_license)->toBe('cc-by');                                      // curated value preserved
});

test('verifying an upload as a published work replaces the untouched site-default licence, never a chosen one', function () {
    $this->mock(OpenAlexService::class, fn ($m) => $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]));
    $matcher = app(CanonicalSourceMatcher::class);

    // Untouched default + work metadata names a licence → that licence.
    $lib = spvLibrary(['license' => 'CC-BY-SA-4.0-NO-AI', 'license_source' => null]);
    $matcher->verifyAndLink($lib, canonvNormalisedWork(['openalex_id' => 'W_canonv_lic_1', 'doi' => '10.9999/canonv-lic-1', 'title' => 'CanonV Licence Case 1', 'work_license' => 'cc-by-nc']), 'tester');
    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($row->license)->toBe('CC-BY-NC');
    expect($row->license_source)->toBe('remap');

    // Untouched default, no licence evidence at all → Unknown (discovery will look it up).
    $lib2 = spvLibrary(['license' => 'CC-BY-SA-4.0-NO-AI', 'license_source' => null]);
    $matcher->verifyAndLink($lib2, canonvNormalisedWork(['openalex_id' => 'W_canonv_lic_2', 'doi' => '10.9999/canonv-lic-2', 'title' => 'CanonV Licence Case 2', 'work_license' => null, 'oa_status' => null]), 'tester');
    expect(canonvDb()->table('library')->where('book', $lib2->book)->value('license'))->toBe('Unknown');

    // The owner chose the default themselves → left alone.
    $lib3 = spvLibrary(['license' => 'CC-BY-SA-4.0-NO-AI', 'license_source' => 'user']);
    $matcher->verifyAndLink($lib3, canonvNormalisedWork(['openalex_id' => 'W_canonv_lic_3', 'doi' => '10.9999/canonv-lic-3', 'title' => 'CanonV Licence Case 3', 'work_license' => 'cc-by']), 'tester');
    expect(canonvDb()->table('library')->where('book', $lib3->book)->value('license'))->toBe('CC-BY-SA-4.0-NO-AI');

    // Any other stored licence → left alone.
    $lib4 = spvLibrary(['license' => 'All-Rights-Reserved', 'license_source' => null]);
    $matcher->verifyAndLink($lib4, canonvNormalisedWork(['openalex_id' => 'W_canonv_lic_4', 'doi' => '10.9999/canonv-lic-4', 'title' => 'CanonV Licence Case 4', 'work_license' => 'cc-by']), 'tester');
    expect(canonvDb()->table('library')->where('book', $lib4->book)->value('license'))->toBe('All-Rights-Reserved');
});

// ── Undo: "this isn't the right source" ───────────────────────────────────────
// The shape that motivated it: Benkler's *The Wealth of Networks* verified against a record
// carrying the DOI of a REVIEW of the book, with nothing kept to go back to.

function spvVerifyAgainstReview(PgLibrary $lib): PgLibrary
{
    app(CanonicalSourceMatcher::class)->verifyAndLink($lib, canonvNormalisedWork([
        'title'       => 'CanonV Review Of The Book',
        'author'      => 'Reviewer, Lior',
        'doi'         => '10.2307/canonv-review',
        'openalex_id' => 'W_canonv_review',
        'journal'     => 'CanonV Law Journal',
        'type'        => 'article',
    ]), 'tester');

    return PgLibrary::on('pgsql_admin')->where('book', $lib->book)->firstOrFail();
}

test('unlinkVerified restores what the verify overwrote, clears the link, and remembers the work', function () {
    $lib = spvLibrary(['journal' => null, 'doi' => null]);
    $this->mock(OpenAlexService::class, fn ($m) => $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]));

    $linked = spvVerifyAgainstReview($lib);
    expect($linked->title)->toBe('CanonV Review Of The Book');   // the damage
    expect($linked->source_verify_undo)->not->toBeNull();          // …but now with a way back

    $report = app(CanonicalSourceMatcher::class)->unlinkVerified($linked, 'tester');

    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($report['had_snapshot'])->toBeTrue();
    expect($row->canonical_source_id)->toBeNull();
    expect($row->canonical_match_method)->toBe('user_unlinked');
    expect($row->human_reviewed_at)->not->toBeNull();
    expect($row->title)->toBe('CanonV Old Title');
    expect($row->author)->toBe('Old, Author');
    expect($row->doi)->toBeNull();
    expect($row->openalex_id)->toBeNull();
    expect($row->journal)->toBeNull();
    expect($row->source_verify_undo)->toBeNull();

    $rejected = json_decode($row->source_rejected_ids, true);
    expect($rejected)->toHaveCount(1);
    expect($rejected[0]['doi'])->toBe('10.2307/canonv-review');
    expect($rejected[0]['openalex_id'])->toBe('W_canonv_review');
});

test('unlinkVerified keeps a field the owner edited after the verify', function () {
    $lib = spvLibrary();
    $this->mock(OpenAlexService::class, fn ($m) => $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]));

    $linked = spvVerifyAgainstReview($lib);
    canonvDb()->table('library')->where('book', $lib->book)->update(['title' => 'CanonV Owner Fixed Title']);
    $linked->refresh();

    $report = app(CanonicalSourceMatcher::class)->unlinkVerified($linked, 'tester');

    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($row->title)->toBe('CanonV Owner Fixed Title');   // theirs — kept
    expect($row->author)->toBe('Old, Author');               // still the verify's — restored
    expect($report['kept'])->toContain('title');
    expect($report['restored'])->toContain('author');
});

test('unlinkVerified on a link with no snapshot clears only the identifiers that came from it', function () {
    // Verified before snapshots existed (or linked automatically): there is no `before` to restore.
    $canonicalId = canonvSeedCanonical([
        'title' => 'CanonV Legacy Review', 'doi' => '10.2307/canonv-legacy', 'openalex_id' => 'W_canonv_legacy',
    ]);
    $lib = spvLibrary([
        'canonical_source_id'    => $canonicalId,
        'canonical_match_method' => 'user_verified',
        'doi'                    => '10.2307/canonv-legacy',
        'openalex_id'            => 'W_canonv_legacy',
        'year'                   => 2006,
    ]);

    $report = app(CanonicalSourceMatcher::class)->unlinkVerified($lib, 'tester');

    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($report['had_snapshot'])->toBeFalse();
    expect($row->canonical_source_id)->toBeNull();
    expect($row->doi)->toBeNull();                  // left behind it would just re-match the review
    expect($row->openalex_id)->toBeNull();
    expect($row->title)->toBe('CanonV Old Title');  // no evidence it came from the canonical — kept
    expect(json_decode($row->source_rejected_ids, true)[0]['doi'])->toBe('10.2307/canonv-legacy');
});

test('preview never offers a work the owner unlinked — not by its DOI, not in the shortlist', function () {
    $lib = spvLibrary([
        'title'               => 'CanonV Wealth Of Networks',
        'author'              => null,
        'doi'                 => '10.2307/canonv-review',   // the unlinked review's DOI is still on the row
        'source_rejected_ids' => json_encode([['doi' => '10.2307/canonv-review', 'semantic_scholar_id' => 'S_review']]),
    ]);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldNotReceive('fetchByDoi');                  // the DOI wave is skipped
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([]);
        $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]);
    });
    $this->mock(OpenLibraryService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));
    $this->mock(SemanticScholarService::class, function ($m) {
        $m->shouldReceive('search')->andReturn([
            canonvNormalisedWork(['title' => 'CanonV Wealth Of Networks', 'source' => 'semanticscholar', 'semantic_scholar_id' => 'S_review', 'openalex_id' => null, 'doi' => null]),
            canonvNormalisedWork(['title' => 'CanonV Wealth Of Networks (book)', 'source' => 'semanticscholar', 'semantic_scholar_id' => 'S_book', 'openalex_id' => null, 'doi' => null]),
        ]);
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['candidate']['semantic_scholar_id'])->toBe('S_book');
    expect($res['alternates'])->toBe([]);
});

test('the autonomous matcher leaves a row the owner unlinked alone', function () {
    $lib = spvLibrary(['canonical_match_method' => 'user_unlinked', 'doi' => '10.2307/canonv-review']);

    // Strict mocks with no expectations: any API call fails the test.
    $this->mock(OpenAlexService::class);
    $this->mock(OpenLibraryService::class);
    $this->mock(SemanticScholarService::class);

    $res = app(CanonicalSourceMatcher::class)->match($lib);

    expect($res['status'])->toBe('no_match');
    $row = canonvDb()->table('library')->where('book', $lib->book)->first();
    expect($row->canonical_source_id)->toBeNull();
    expect($row->canonical_match_method)->toBe('user_unlinked');   // not overwritten by a no_match stamp
});

test('a candidate carrying ANOTHER work\'s DOI has it dropped and described (the Benkler review)', function () {
    $lib = spvLibrary(['title' => 'CanonV The Wealth Of Networks', 'author' => 'Benkler, Yochai']);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('extractDoi')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([]);
        // OpenAlex's record for the DOI Semantic Scholar attached: a review — and, as the real
        // record does, it names the REVIEWED author after the reviewer, so Benkler is on both sides.
        $m->shouldReceive('fetchByDoiBatch')->once()->andReturn([0 => [
            'title'   => 'CanonV The Wealth Of Networks',
            'author'  => 'Lior Strahilevitz; Yochai Roberts Benkler',
            'journal' => 'CanonV Yale Law Journal',
            'type'    => 'article',
            'year'    => 2007,
        ]]);
        // Hard-reject only when the record's author side has no Benkler — i.e. the reviewer alone.
        $m->shouldReceive('metadataScore')->andReturnUsing(fn ($meta, $cand) =>
            (string) ($cand['author'] ?? '') === 'Lior Strahilevitz'
                ? ['score' => 0.0, 'reason' => 'author_hard_reject']
                : ['score' => 0.9]);
    });
    $this->mock(OpenLibraryService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));
    $this->mock(SemanticScholarService::class, function ($m) {
        $m->shouldReceive('search')->andReturn([canonvNormalisedWork([
            'title' => 'CanonV The Wealth Of Networks', 'author' => 'Y. Benkler', 'year' => 2006,
            'type' => null, 'journal' => null, 'openalex_id' => null,
            'doi' => '10.2307/canonv-20455766', 'source' => 'semanticscholar', 'semantic_scholar_id' => 'S_wealth',
        ])]);
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['candidate']['semantic_scholar_id'])->toBe('S_wealth');
    expect($res['candidate'])->not->toHaveKey('doi');
    expect($res['candidate']['doi_conflict']['doi'])->toBe('10.2307/canonv-20455766');
    expect($res['candidate']['doi_conflict']['journal'])->toBe('CanonV Yale Law Journal');
});

test('a candidate whose DOI record IS the same work keeps its DOI', function () {
    $lib = spvLibrary(['title' => 'CanonV Some Article', 'author' => 'Author, Real']);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('extractDoi')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([]);
        $m->shouldReceive('fetchByDoiBatch')->once()->andReturn([0 => [
            'title' => 'CanonV Some Article', 'author' => 'Real Author', 'journal' => 'CanonV Journal', 'type' => 'article',
        ]]);
        $m->shouldReceive('metadataScore')->andReturn(['score' => 0.9]);
    });
    $this->mock(OpenLibraryService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));
    $this->mock(SemanticScholarService::class, function ($m) {
        $m->shouldReceive('search')->andReturn([canonvNormalisedWork([
            'title' => 'CanonV Some Article', 'author' => 'Real Author', 'type' => 'journal-article', 'openalex_id' => null,
            'doi' => '10.9999/canonv-same', 'source' => 'semanticscholar', 'semantic_scholar_id' => 'S_same',
        ])]);
    });

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['candidate']['doi'])->toBe('10.9999/canonv-same');
    expect($res['candidate'])->not->toHaveKey('doi_conflict');
});

test('for a book, a same-titled journal article ranks below the book but keeps its match %', function () {
    $lib = spvLibrary(['title' => 'CanonV Wealth Of Networks', 'author' => null, 'type' => 'book']);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([
            canonvNormalisedWork(['title' => 'CanonV Wealth Of Networks', 'type' => 'article', 'journal' => 'CanonV Law Journal', 'openalex_id' => 'W_rev', 'doi' => null]),
        ]);
        $m->shouldReceive('metadataScore')->andReturnUsing(fn ($meta, $cand) => ['score' => ($cand['type'] ?? null) === 'article' ? 0.9 : 0.8]);
    });
    $this->mock(OpenLibraryService::class, fn ($m) => $m->shouldReceive('search')->andReturn([
        canonvNormalisedWork(['title' => 'CanonV Wealth Of Networks', 'type' => 'book', 'journal' => null, 'source' => 'openlibrary', 'open_library_key' => '/works/OLwealth', 'openalex_id' => null, 'doi' => null]),
    ]));
    $this->mock(SemanticScholarService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['candidate']['open_library_key'])->toBe('/works/OLwealth');
    expect($res['alternates'][0]['openalex_id'])->toBe('W_rev');
    expect($res['alternates'][0]['match_score'])->toEqual(0.9);   // honest score, just ordered lower
});

test('a book review ranks below the work it reviews even when the row has no type (Choice Reviews)', function () {
    $lib = spvLibrary(['title' => 'CanonV Wealth Of Networks', 'author' => 'Benkler, Yochai', 'type' => null, 'bibtex' => null]);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('extractDoi')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([
            canonvNormalisedWork(['title' => 'CanonV Wealth Of Networks', 'type' => 'book-review', 'journal' => 'CanonV Choice Reviews Online', 'openalex_id' => 'W_choice', 'doi' => null]),
            canonvNormalisedWork(['title' => 'CanonV Wealth Of Networks', 'type' => 'book', 'journal' => 'CanonV Yale University Press eBooks', 'openalex_id' => 'W_book', 'doi' => null]),
        ]);
        $m->shouldReceive('metadataScore')->andReturnUsing(fn ($meta, $cand) => ['score' => ($cand['type'] ?? null) === 'book-review' ? 0.9 : 0.8]);
    });
    $this->mock(OpenLibraryService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));
    $this->mock(SemanticScholarService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['candidate']['openalex_id'])->toBe('W_book');
    expect($res['alternates'][0]['openalex_id'])->toBe('W_choice');
    expect($res['alternates'][0]['match_score'])->toEqual(0.9);
});


test('Open Library is retried with the main title and surname when the full title finds nothing', function () {
    $lib = spvLibrary(['title' => 'CanonV The Wealth Of Networks: How Social Production Transforms Markets', 'author' => 'Y. Benkler']);

    $this->mock(OpenAlexService::class, function ($m) {
        $m->shouldReceive('extractIsbn')->andReturn(null);
        $m->shouldReceive('extractDoi')->andReturn(null);
        $m->shouldReceive('fetchFromOpenAlex')->andReturn([]);
        // The main-title-only candidate scores well only against the main title.
        $m->shouldReceive('metadataScore')->andReturnUsing(fn ($meta) =>
            ['score' => str_contains((string) $meta['title'], 'How Social') ? 0.46 : 0.9]);
    });
    $this->mock(OpenLibraryService::class, function ($m) {
        $m->shouldReceive('search')->once()
            ->with('CanonV The Wealth Of Networks: How Social Production Transforms Markets', 'Y. Benkler', 5)->andReturn([]);
        $m->shouldReceive('search')->once()->with('CanonV The Wealth Of Networks', 'Benkler', 5)->andReturn([
            canonvNormalisedWork(['title' => 'CanonV The Wealth Of Networks', 'type' => 'book', 'journal' => null, 'source' => 'openlibrary',
                'open_library_key' => '/works/OL5836132W', 'openalex_id' => null, 'doi' => null, 'year' => 2006]),
        ]);
    });
    $this->mock(SemanticScholarService::class, fn ($m) => $m->shouldReceive('search')->andReturn([]));

    $res = app(CanonicalSourceMatcher::class)->preview($lib);

    expect($res['candidate']['open_library_key'])->toBe('/works/OL5836132W');
    expect($res['candidate']['match_score'])->toEqual(0.81);   // 0.9 against the main title, × 0.9 for the unconfirmed subtitle
});

test('mainTitle and firstAuthorSurname', function () {
    expect(CanonicalSourceMatcher::mainTitle('The wealth of networks: how social production'))->toBe('The wealth of networks');
    expect(CanonicalSourceMatcher::mainTitle('Capital: A Critique of Political Economy'))->toBeNull();   // too thin alone
    expect(CanonicalSourceMatcher::mainTitle('No subtitle here'))->toBeNull();
    expect(CanonicalSourceMatcher::firstAuthorSurname('Y. Benkler'))->toBe('Benkler');
    expect(CanonicalSourceMatcher::firstAuthorSurname('Benkler, Yochai; Nissenbaum, Helen'))->toBe('Benkler');
    expect(CanonicalSourceMatcher::firstAuthorSurname('Yochai Benkler'))->toBe('Benkler');
    expect(CanonicalSourceMatcher::firstAuthorSurname(null))->toBeNull();
});

test('a multi-author journal article whose first author IS the candidate\'s keeps its DOI', function () {
    $openAlex = Mockery::mock(OpenAlexService::class);
    $openAlex->shouldReceive('metadataScore')->andReturnUsing(fn ($meta, $rec) =>
        str_contains((string) ($rec['author'] ?? ''), 'LeCun') ? ['score' => 0.9] : ['score' => 0.0, 'reason' => 'author_hard_reject']);

    $record = ['title' => 'Deep learning', 'author' => 'Yann LeCun; Yoshua Bengio; Geoffrey E. Hinton', 'journal' => 'Nature', 'type' => 'review'];
    $candidate = ['title' => 'Deep learning', 'author' => 'Y. LeCun; Yoshua Bengio', 'type' => null, 'source' => 'semanticscholar'];

    expect(CanonicalSourceMatcher::doiRecordIsAnotherWork($candidate, $record, $openAlex))->toBeFalse();
});

