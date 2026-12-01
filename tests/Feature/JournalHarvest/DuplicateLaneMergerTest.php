<?php

/**
 * One article registered under two DOIs (tripleC's early volumes) became two canonicals and two
 * complete copies. journal:dedupe-lanes merges a pair only when its PDFs are byte-identical and
 * at most one copy carries reader activity; the removed copy's URL 301s to the kept one, and the
 * duplicate record is never harvested again.
 */

use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\JournalHarvest\DuplicateLaneMerger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function dupDb()
{
    return DB::connection('pgsql_admin');
}

function dupCleanup(): void
{
    $books = dupDb()->table('library')->where('book', 'like', 'book_dupt_%')->pluck('book');
    foreach ($books as $b) {
        File::deleteDirectory(resource_path("markdown/{$b}"));
    }
    dupDb()->table('hyperlights')->where('book', 'like', 'book_dupt_%')->delete();
    dupDb()->table('nodes')->where('book', 'like', 'book_dupt_%')->delete();
    dupDb()->table('canonical_source')->where('title', 'like', 'DupT %')->update(['duplicate_of' => null]);
    dupDb()->table('library')->where('book', 'like', 'book_dupt_%')->delete();
    dupDb()->table('canonical_source')->where('title', 'like', 'DupT %')->delete();
    dupDb()->table('journal_sources')->where('display_name', 'like', 'DupT %')->delete();
}

beforeEach(fn () => dupCleanup());

function dupJournal(): object
{
    $row = [
        'id' => (string) Str::uuid(), 'openalex_source_id' => 'SDUPT' . Str::upper(Str::random(6)),
        'display_name' => 'DupT Journal', 'slug' => 'dupt-' . Str::lower(Str::random(8)),
        'is_diamond' => true, 'created_at' => now(), 'updated_at' => now(),
    ];
    dupDb()->table('journal_sources')->insert($row);

    return (object) $row;
}

/** A canonical with one PDF lane whose original.pdf holds `$pdf`. */
function dupWork(string $journalId, string $doi, string $pdf, array $canonical = []): array
{
    $id = (string) Str::uuid();
    $book = 'book_dupt_' . Str::lower(Str::random(10));
    dupDb()->table('canonical_source')->insert(array_merge([
        'id' => $id, 'title' => 'DupT For the Lulz: Anonymous, Aesthetics and Affect', 'year' => 2014,
        'doi' => $doi, 'journal_source_id' => $journalId, 'is_oa' => true, 'cited_by_count' => 3,
        'auto_version_book' => $book, 'created_at' => now(), 'updated_at' => now(),
    ], $canonical));
    dupDb()->table('library')->insert([
        'book' => $book, 'title' => 'DupT copy', 'visibility' => 'public', 'listed' => false,
        'has_nodes' => true, 'type' => 'book', 'raw_json' => '[]', 'timestamp' => 1,
        'canonical_source_id' => $id, 'foundation_source' => AutoVersionResolver::FOUNDATION_SOURCE,
        'creator' => AutoVersionResolver::CREATOR, 'created_at' => now(),
    ]);
    File::ensureDirectoryExists(resource_path("markdown/{$book}"));
    File::put(resource_path("markdown/{$book}/original.pdf"), $pdf);

    return ['id' => $id, 'book' => $book];
}

test('an identical pair merges into the current-scheme DOI, and the removed copy redirects', function () {
    $j = dupJournal();
    $old = dupWork($j->id, '10.31269/vol12iss1pp238-264', '%PDF same bytes');
    $new = dupWork($j->id, '10.31269/triplec.v12i1.503', '%PDF same bytes');

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug])
        ->expectsOutputToContain('1 pair(s) to merge, 0 for review')
        ->assertSuccessful();
    expect(dupDb()->table('library')->where('book', $old['book'])->value('visibility'))->toBe('public');

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug, '--apply' => true, '--yes' => true])
        ->expectsOutputToContain('1 pair(s) merged')
        ->assertSuccessful();

    $removed = dupDb()->table('library')->where('book', $old['book'])->first();
    expect($removed->visibility)->toBe('deleted')->and($removed->merged_into)->toBe($new['book']);
    // Default connection: the merge writes the record there, inside this test's transaction.
    $dup = DB::table('canonical_source')->where('id', $old['id'])->first();
    expect($dup->duplicate_of)->toBe($new['id'])->and($dup->auto_version_book)->toBe($new['book']);
    expect(dupDb()->table('library')->where('book', $new['book'])->value('visibility'))->toBe('public');

    $this->get('/' . $old['book'])->assertStatus(301)->assertRedirect('/' . $new['book']);

    // …and the duplicate record is never offered to the harvest again.
    $eligible = app(\App\Services\SourceHarvest\HarvestEligibility::class)->eligibleCanonicalsForJournal($j->id);
    expect($eligible->pluck('id'))->not->toContain($old['id']);
});

test('different PDFs, or reader activity on both copies, are left for a person', function () {
    $j = dupJournal();
    dupWork($j->id, '10.31269/vol11iss2pp428-443', '%PDF one');
    dupWork($j->id, '10.31269/triplec.v11i2.502', '%PDF two');

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug, '--apply' => true, '--yes' => true])
        ->expectsOutputToContain('the PDFs differ')
        ->expectsOutputToContain('0 pair(s) to merge, 1 for review')
        ->assertSuccessful();
    expect(dupDb()->table('library')->where('book', 'like', 'book_dupt_%')->where('visibility', 'deleted')->count())->toBe(0);

    dupCleanup();
    $j = dupJournal();
    $a = dupWork($j->id, '10.31269/vol9iss2pp444-453', '%PDF same', ['title' => 'DupT Towards an Ontology of Information']);
    $b = dupWork($j->id, '10.31269/triplec.v9i2.297', '%PDF same', ['title' => 'DupT Towards an Ontology of Information']);
    foreach ([$a, $b] as $w) {
        dupDb()->table('hyperlights')->insert([
            'book' => $w['book'], 'hyperlight_id' => 'HL_dupt_' . Str::random(6), 'highlightedText' => 'x',
            'creator' => 'someone', 'raw_json' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $pairs = app(DuplicateLaneMerger::class)->findPairs($j->id);
    expect($pairs)->toHaveCount(1)->and($pairs[0]['verdict'])->toBe('review')
        ->and($pairs[0]['reason'])->toContain('reader activity on both copies');
});

test('at enumeration a second DOI for a work already held is marked before it is harvested', function () {
    $j = dupJournal();
    $kept = dupWork($j->id, '10.31269/triplec.v12i1.503', '%PDF');
    $fresh = (string) Str::uuid();
    dupDb()->table('canonical_source')->insert([
        'id' => $fresh, 'title' => 'DupT For the Lulz: Anonymous, Aesthetics and Affect', 'year' => 2014,
        'doi' => '10.31269/vol12iss1pp238-264', 'journal_source_id' => $j->id, 'is_oa' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(DuplicateLaneMerger::class)->markIfDuplicate($fresh))->toBe($kept['id']);
    $row = dupDb()->table('canonical_source')->where('id', $fresh)->first();
    expect($row->duplicate_of)->toBe($kept['id'])->and($row->auto_version_book)->toBe($kept['book']);

    // A generic title identifies nothing, so two "Editorial"s of one year are left alone.
    $e1 = (string) Str::uuid();
    $e2 = (string) Str::uuid();
    foreach ([[$e1, '10.31269/x.1'], [$e2, '10.31269/x.2']] as [$id, $doi]) {
        dupDb()->table('canonical_source')->insert([
            'id' => $id, 'title' => 'DupT Editorial', 'year' => 2014, 'doi' => $doi,
            'journal_source_id' => $j->id, 'is_oa' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    expect(app(DuplicateLaneMerger::class)->markIfDuplicate($e2))->toBeNull();
});
