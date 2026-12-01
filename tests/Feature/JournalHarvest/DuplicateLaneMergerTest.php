<?php

/**
 * OpenAlex listed tripleC's early articles twice when the journal was enumerated (one work per DOI)
 * and has since merged the duplicates. journal:dedupe-lanes acts on exactly that verdict: a record
 * whose OpenAlex id now answers as ANOTHER record's id is a duplicate, its copy is removed and its
 * URL redirects to the survivor's. Nothing is decided from PDF bytes, text or titles.
 */

use App\Services\CanonicalVersions\AutoVersionResolver;
use App\Services\JournalHarvest\DuplicateLaneMerger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function dupDb()
{
    return DB::connection('pgsql_admin');
}

function dupCleanup(): void
{
    foreach (dupDb()->table('library')->where('book', 'like', 'book_dupt_%')->pluck('book') as $b) {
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

/** A canonical carrying an OpenAlex id, with one PDF lane unless $withLane is false. */
function dupWork(string $journalId, string $doi, string $openalexId, bool $withLane = true): array
{
    $id = (string) Str::uuid();
    $book = $withLane ? 'book_dupt_' . Str::lower(Str::random(10)) : null;
    dupDb()->table('canonical_source')->insert([
        'id' => $id, 'title' => 'DupT For the Lulz: Anonymous, Aesthetics and Affect', 'year' => 2014,
        'doi' => $doi, 'openalex_id' => $openalexId, 'journal_source_id' => $journalId, 'is_oa' => true,
        'cited_by_count' => 3, 'auto_version_book' => $book, 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($book) {
        dupDb()->table('library')->insert([
            'book' => $book, 'title' => 'DupT copy', 'visibility' => 'public', 'listed' => false,
            'has_nodes' => true, 'type' => 'book', 'raw_json' => '[]', 'timestamp' => 1,
            'canonical_source_id' => $id, 'foundation_source' => AutoVersionResolver::FOUNDATION_SOURCE,
            'creator' => AutoVersionResolver::CREATOR, 'created_at' => now(),
        ]);
    }

    return ['id' => $id, 'book' => $book];
}

/**
 * Fake OpenAlex: `$merged` maps a retired id to its survivor (null = the lookup fails). The batch
 * filter returns only live ids; a single lookup answers with the survivor, as
 * /works/W4239293103 really does.
 */
function dupFakeOpenAlex(array $merged): void
{
    Http::fake(function ($request) use ($merged) {
        $url = urldecode($request->url());
        if (preg_match('~/works\?.*ids\.openalex:([W0-9|]+)~', $url, $m)) {
            $live = array_values(array_filter(explode('|', $m[1]), fn ($id) => ! array_key_exists($id, $merged)));

            return Http::response(['results' => array_map(fn ($id) => ['id' => "https://openalex.org/{$id}"], $live)]);
        }
        if (preg_match('~/works/(W\d+)~', $url, $m)) {
            $to = array_key_exists($m[1], $merged) ? $merged[$m[1]] : $m[1];

            return $to === null ? Http::response([], 500) : Http::response(['id' => "https://openalex.org/{$to}"]);
        }

        return Http::response([], 404);
    });
}

test('a record whose OpenAlex work was merged into another of ours is merged, and its URL redirects', function () {
    $j = dupJournal();
    $old = dupWork($j->id, '10.31269/vol12iss1pp238-264', 'W4239293103');
    $new = dupWork($j->id, '10.31269/triplec.v12i1.503', 'W2169505014');
    dupFakeOpenAlex(['W4239293103' => 'W2169505014']);

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug])
        ->expectsOutputToContain('OpenAlex merged W4239293103 into W2169505014')
        ->expectsOutputToContain('1 to merge, 0 to re-key, 0 for review, 0 unchecked')
        ->assertSuccessful();
    expect(dupDb()->table('library')->where('book', $old['book'])->value('visibility'))->toBe('public');

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug, '--apply' => true, '--yes' => true])
        ->expectsOutputToContain('1 record(s) settled')
        ->assertSuccessful();

    $removed = dupDb()->table('library')->where('book', $old['book'])->first();
    expect($removed->visibility)->toBe('deleted')->and($removed->merged_into)->toBe($new['book']);
    // Default connection: the merge writes the record there, inside this test's transaction.
    $dup = DB::table('canonical_source')->where('id', $old['id'])->first();
    expect($dup->duplicate_of)->toBe($new['id'])->and($dup->auto_version_book)->toBe($new['book']);
    expect(dupDb()->table('library')->where('book', $new['book'])->value('visibility'))->toBe('public');

    $this->get('/' . $old['book'])->assertStatus(301)->assertRedirect('/' . $new['book']);

    $eligible = app(\App\Services\SourceHarvest\HarvestEligibility::class)->eligibleCanonicalsForJournal($j->id);
    expect($eligible->pluck('id'))->not->toContain($old['id']);
});

test('a merge that would lose something is left for a person, and an unanswered lookup is never acted on', function () {
    $j = dupJournal();
    $used = dupWork($j->id, '10.31269/vol9iss2pp444-453', 'W4253372821');
    dupWork($j->id, '10.31269/triplec.v9i2.297', 'W1518771518');
    dupDb()->table('hyperlights')->insert([
        'book' => $used['book'], 'hyperlight_id' => 'HL_dupt_' . Str::random(6), 'highlightedText' => 'x',
        'creator' => 'someone', 'raw_json' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $orphan = dupWork($j->id, '10.31269/vol4iss1pp40-99', 'W4243453050');
    dupWork($j->id, '10.31269/triplec.v4i1.25', 'W1892870219', withLane: false);
    $silent = dupWork($j->id, '10.31269/vol7iss2pp125-141', 'W4249055528');
    dupFakeOpenAlex([
        'W4253372821' => 'W1518771518',   // readers used the duplicate's copy
        'W4243453050' => 'W1892870219',   // the survivor has no copy
        'W4249055528' => null,            // OpenAlex does not answer
    ]);

    $rows = collect(app(DuplicateLaneMerger::class)->findPairs($j->id))->keyBy(fn ($r) => $r['other']->id);
    expect($rows[$used['id']]['verdict'])->toBe('review')
        ->and($rows[$used['id']]['reason'])->toContain("readers have used the duplicate's copy")
        ->and($rows[$orphan['id']]['verdict'])->toBe('review')
        ->and($rows[$orphan['id']]['reason'])->toContain('surviving record has no copy')
        ->and($rows[$silent['id']]['verdict'])->toBe('unchecked');

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug, '--apply' => true, '--yes' => true])->assertSuccessful();
    expect(dupDb()->table('library')->where('book', 'like', 'book_dupt_%')->where('visibility', 'deleted')->count())->toBe(0);
});

test('a retired id whose survivor we do not hold is re-keyed, and nothing is deleted', function () {
    $j = dupJournal();
    $w = dupWork($j->id, '10.31269/vol5iss2pp75-81', 'W4200000001');
    dupFakeOpenAlex(['W4200000001' => 'W2000000009']);

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug, '--apply' => true, '--yes' => true])
        ->expectsOutputToContain('0 to merge, 1 to re-key')
        ->assertSuccessful();
    expect(DB::table('canonical_source')->where('id', $w['id'])->value('openalex_id'))->toBe('W2000000009')
        ->and(dupDb()->table('library')->where('book', $w['book'])->value('visibility'))->toBe('public');
});

test('after enumeration, records it did not see are checked: copy-less duplicates marked, copies only counted', function () {
    $j = dupJournal();
    $survivor = dupWork($j->id, '10.31269/triplec.v12i1.503', 'W2169505014');
    $bare = dupWork($j->id, '10.31269/vol12iss1pp238-264', 'W4239293103', withLane: false);
    $withCopy = dupWork($j->id, '10.31269/vol9iss2pp444-453', 'W4253372821');
    dupWork($j->id, '10.31269/triplec.v9i2.297', 'W1518771518');
    dupFakeOpenAlex(['W4239293103' => 'W2169505014', 'W4253372821' => 'W1518771518']);

    $stats = app(DuplicateLaneMerger::class)->reconcileAfterEnumeration($j->id, ['W2169505014', 'W1518771518']);

    expect($stats)->toBe(['refreshed' => 0, 'marked' => 1, 'to_merge' => 1]);
    expect(DB::table('canonical_source')->where('id', $bare['id'])->value('duplicate_of'))->toBe($survivor['id']);
    expect(dupDb()->table('library')->where('book', $withCopy['book'])->value('visibility'))->toBe('public');
});

test('--include merges a named REVIEW row on purpose, and only that one', function () {
    $j = dupJournal();
    $used = dupWork($j->id, '10.31269/vol1iss1pp1-52', 'W4238658381');
    $keep = dupWork($j->id, '10.31269/triplec.v1i1.1', 'W1515375022');
    $other = dupWork($j->id, '10.31269/vol9iss2pp444-453', 'W4253372821');
    dupWork($j->id, '10.31269/triplec.v9i2.297', 'W1518771518');
    foreach ([$used, $other] as $w) {
        dupDb()->table('hyperlights')->insert([
            'book' => $w['book'], 'hyperlight_id' => 'HL_dupt_' . Str::random(6), 'highlightedText' => 'x',
            'creator' => 'someone', 'raw_json' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    dupFakeOpenAlex(['W4238658381' => 'W1515375022', 'W4253372821' => 'W1518771518']);

    $this->artisan('journal:dedupe-lanes', ['journal' => $j->slug, '--apply' => true, '--yes' => true,
        '--include' => ['10.31269/vol1iss1pp1-52']])
        ->expectsOutputToContain('including REVIEW row 10.31269/vol1iss1pp1-52')
        ->expectsOutputToContain('1 record(s) settled')
        ->assertSuccessful();

    expect(dupDb()->table('library')->where('book', $used['book'])->value('merged_into'))->toBe($keep['book'])
        ->and(dupDb()->table('library')->where('book', $other['book'])->value('visibility'))->toBe('public');
});
