<?php

/**
 * canonical:merge / CanonicalMerger — two records for one work become one. The shape that
 * motivated it (tripleC, 2026-12-06): a user's verified upload of The Wealth of Networks sat
 * under a record carrying a REVIEW's DOI, while the one article quoting Benkler resolved to a
 * twin record with no readable copy, so hypercite detection found nothing to match against.
 */

use App\Models\CanonicalSource;
use App\Services\CanonicalVersions\BestVersionService;
use App\Services\CanonicalVersions\CanonicalMerger;
use Illuminate\Support\Str;

require_once __DIR__ . '/CanonicalSeedHelpers.php';

function canonvMergeCleanup(): void
{
    canonvDb()->table('hypercite_candidates')->whereRaw("citing_book LIKE 'book_canonv_%'")->delete();
    canonvDb()->table('work_imports')->where('identifier', 'like', 'canonv-%')->delete();
}

beforeEach(function () {
    canonvMergeCleanup();
    canonvCleanup();
});

afterEach(function () {
    canonvMergeCleanup();
    canonvCleanup();
});

/** Two records for one work: the survivor holds the copy, the duplicate holds the citations. */
function canonvMergePair(): array
{
    $survivor = canonvSeedCanonical([
        'title' => 'CanonV Wealth of Networks', 'doi' => '10.2307/canonv-review',
    ]);
    $dup = canonvSeedCanonical([
        'title' => 'CanonV Wealth of Networks (twin)', 'openalex_id' => 'W_canonv_twin',
    ]);
    $copy = canonvSeedLibrary(['title' => 'CanonV Upload', 'canonical_source_id' => $survivor, 'visibility' => 'public']);
    $stub = canonvSeedLibrary(['title' => 'CanonV Twin Stub', 'canonical_source_id' => $dup, 'has_nodes' => false]);
    canonvDb()->table('canonical_source')->where('id', $dup)->update(['auto_version_book' => $stub]);

    $citing = 'book_canonv_citing_' . Str::random(6);
    canonvDb()->table('bibliography')->insert([
        'book' => $citing, 'referenceId' => 'benkler2006', 'content' => '<p>Benkler 2006</p>',
        'canonical_source_id' => $dup, 'created_at' => now(), 'updated_at' => now(),
    ]);
    canonvDb()->table('hypercite_candidates')->insert([
        'id' => (string) Str::uuid(), 'cited_canonical_source_id' => $dup, 'citing_book' => $citing,
        'cited_book' => $stub, 'reference_id' => 'benkler2006', 'occurrence_index' => 0,
        'citing_node_id' => 'n1', 'marker_offset' => 0, 'citing_content_hash' => 'h',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    canonvDb()->table('harvest_attempts')->insert([
        ['canonical_source_id' => $dup, 'lane' => 'pdf'],
        ['canonical_source_id' => $dup, 'lane' => 'html'],
        ['canonical_source_id' => $survivor, 'lane' => 'pdf'],
    ]);

    return compact('survivor', 'dup', 'copy', 'stub', 'citing');
}

test('a dry run reports the moves and writes nothing', function () {
    $p = canonvMergePair();

    $this->artisan('canonical:merge', ['duplicate' => $p['dup'], 'survivor' => $p['survivor']])
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();

    expect(canonvDb()->table('bibliography')->where('book', $p['citing'])->value('canonical_source_id'))->toBe($p['dup'])
        ->and(canonvDb()->table('canonical_source')->where('id', $p['dup'])->value('duplicate_of'))->toBeNull();

    $plan = app(CanonicalMerger::class)->plan($p['dup'], $p['survivor']);
    expect($plan['moves']['library.canonical_source_id'])->toBe(1)
        ->and($plan['moves']['bibliography.canonical_source_id'])->toBe(1)
        ->and($plan['moves']['hypercite_candidates.cited_canonical_source_id'])->toBe(1)
        ->and($plan['moves']['harvest_attempts.canonical_source_id'])->toBe(2)
        ->and($plan['pointers'])->toBe(['auto_version_book' => $p['stub']]);
});

test('apply moves every reference to the survivor and keeps the duplicate as an alternate identifier', function () {
    $p = canonvMergePair();

    $this->artisan('canonical:merge', [
        'duplicate' => $p['dup'], 'survivor' => $p['survivor'], '--apply' => true, '--clear-doi' => true,
    ])->assertSuccessful();

    $db = canonvDb();
    expect($db->table('library')->where('book', $p['stub'])->value('canonical_source_id'))->toBe($p['survivor'])
        ->and($db->table('bibliography')->where('book', $p['citing'])->value('canonical_source_id'))->toBe($p['survivor'])
        ->and($db->table('hypercite_candidates')->where('citing_book', $p['citing'])->value('cited_canonical_source_id'))->toBe($p['survivor']);

    // The lane both tried keeps the survivor's attempt; the duplicate's other lane moves over.
    expect($db->table('harvest_attempts')->where('canonical_source_id', $p['survivor'])->orderBy('lane')->pluck('lane')->all())
        ->toBe(['html', 'pdf'])
        ->and($db->table('harvest_attempts')->where('canonical_source_id', $p['dup'])->count())->toBe(0);

    $dup = $db->table('canonical_source')->where('id', $p['dup'])->first();
    $survivor = $db->table('canonical_source')->where('id', $p['survivor'])->first();
    expect($dup->duplicate_of)->toBe($p['survivor'])
        ->and($dup->openalex_id)->toBe('W_canonv_twin')      // kept: the work's alternate id
        ->and($dup->auto_version_book)->toBeNull()           // its version moved with the pointer
        ->and($survivor->doi)->toBeNull()                    // --clear-doi: the review's DOI is gone
        ->and($survivor->duplicate_of)->toBeNull();
});

test('a citation still resolving to the duplicate finds the survivor\'s public copy', function () {
    $p = canonvMergePair();
    $best = app(BestVersionService::class);

    expect($best->bestPublicContentVersion(CanonicalSource::on('pgsql_admin')->find($p['dup'])))->toBeNull();

    app(CanonicalMerger::class)->apply($p['dup'], $p['survivor']);

    $resolved = $best->bestPublicContentVersion(CanonicalSource::on('pgsql_admin')->find($p['dup']));
    expect($resolved['book'] ?? null)->toBe($p['copy']);
});

test('records already marked a duplicate of the duplicate are flattened onto the survivor', function () {
    $p = canonvMergePair();
    $older = canonvSeedCanonical(['title' => 'CanonV Older twin', 'duplicate_of' => $p['dup']]);

    app(CanonicalMerger::class)->apply($p['dup'], $p['survivor']);

    expect(canonvDb()->table('canonical_source')->where('id', $older)->value('duplicate_of'))->toBe($p['survivor']);
});

test('set-doi and set-openalex-id correct the survivor\'s identity', function () {
    $p = canonvMergePair();

    app(CanonicalMerger::class)->apply($p['dup'], $p['survivor'], [
        'set_doi' => 'https://doi.org/10.9999/CanonV-Book', 'set_openalex_id' => 'W_canonv_book',
    ]);

    $s = canonvDb()->table('canonical_source')->where('id', $p['survivor'])->first();
    expect($s->doi)->toBe('10.9999/canonv-book')->and($s->openalex_id)->toBe('W_canonv_book');
});

test('refuses merges that must not happen', function () {
    $p = canonvMergePair();
    $merger = app(CanonicalMerger::class);

    expect(fn () => $merger->plan($p['dup'], $p['dup']))->toThrow(InvalidArgumentException::class, 'same record');
    expect(fn () => $merger->plan($p['dup'], $p['survivor'], ['clear_doi' => true, 'set_doi' => '10.1/x']))
        ->toThrow(InvalidArgumentException::class, 'not both');
    expect(fn () => $merger->plan('not-a-uuid', $p['survivor']))->toThrow(InvalidArgumentException::class, 'not a canonical_source uuid');

    // A survivor that is itself a duplicate: merge into ITS survivor instead.
    $third = canonvSeedCanonical(['title' => 'CanonV Third']);
    canonvDb()->table('canonical_source')->where('id', $p['survivor'])->update(['duplicate_of' => $third]);
    expect(fn () => $merger->plan($p['dup'], $p['survivor']))->toThrow(InvalidArgumentException::class, 'itself marked a duplicate');

    $this->artisan('canonical:merge', ['duplicate' => $p['dup'], 'survivor' => $p['survivor'], '--apply' => true])
        ->assertFailed();
    expect(canonvDb()->table('bibliography')->where('book', $p['citing'])->value('canonical_source_id'))->toBe($p['dup']);
});
