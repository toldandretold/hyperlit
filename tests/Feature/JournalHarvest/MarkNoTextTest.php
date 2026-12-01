<?php

/**
 * tripleC publishes recorded talks as articles (an mp3 / mpg galley, no text). Each was fetched,
 * refused as a landing page, and then counted as a failure forever. journal:mark-no-text records
 * that the work has no text: the harvest skips it, the console stops counting it, and a work
 * that DOES have a copy with content is never marked.
 */

use App\Services\SourceHarvest\HarvestEligibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function ntDb()
{
    return DB::connection('pgsql_admin');
}

function ntCleanup(): void
{
    ntDb()->table('library')->where('book', 'like', 'book_ntt_%')->delete();
    ntDb()->table('canonical_source')->where('title', 'like', 'NTT %')->delete();
    ntDb()->table('journal_sources')->where('display_name', 'like', 'NTT %')->delete();
}

beforeEach(fn () => ntCleanup());

function ntJournal(): object
{
    $row = [
        'id' => (string) Str::uuid(), 'openalex_source_id' => 'SNTT' . Str::upper(Str::random(6)),
        'display_name' => 'NTT Journal', 'slug' => 'ntt-' . Str::lower(Str::random(8)),
        'is_diamond' => true, 'created_at' => now(), 'updated_at' => now(),
    ];
    ntDb()->table('journal_sources')->insert($row);

    return (object) $row;
}

function ntWork(string $journalId, string $doi, bool $hasNodes): array
{
    $id = (string) Str::uuid();
    $book = 'book_ntt_' . Str::lower(Str::random(10));
    ntDb()->table('canonical_source')->insert([
        'id' => $id, 'title' => "NTT {$doi}", 'year' => 2015, 'doi' => $doi, 'journal_source_id' => $journalId,
        'is_oa' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    ntDb()->table('library')->insert([
        'book' => $book, 'title' => 'NTT lane', 'visibility' => 'public', 'listed' => false,
        'has_nodes' => $hasNodes, 'type' => 'book', 'raw_json' => '[]', 'timestamp' => 1,
        'canonical_source_id' => $id, 'creator' => 'hyperlit', 'created_at' => now(),
    ]);

    return ['id' => $id, 'book' => $book];
}

test('a recording is marked, then neither harvested nor counted; a work with text is refused', function () {
    $j = ntJournal();
    $talk = ntWork($j->id, '10.31269/triplec.v13i1.665', hasNodes: false);
    $text = ntWork($j->id, '10.31269/triplec.v13i1.600', hasNodes: true);

    $eligible = fn () => app(HarvestEligibility::class)->eligibleCanonicalsForJournal($j->id)->pluck('id')->all();
    expect($eligible())->toContain($talk['id']);

    // Dry run writes nothing.
    $this->artisan('journal:mark-no-text', ['journal' => $j->slug, 'doi' => ['10.31269/triplec.v13i1.665'], '--reason' => 'recording'])
        ->expectsOutputToContain('Dry run')->assertSuccessful();
    expect(ntDb()->table('canonical_source')->where('id', $talk['id'])->value('no_text_reason'))->toBeNull();

    $this->artisan('journal:mark-no-text', ['journal' => $j->slug, '--reason' => 'recording', '--apply' => true,
        'doi' => ['https://doi.org/10.31269/TRIPLEC.V13I1.665', '10.31269/triplec.v13i1.600']])
        ->expectsOutputToContain('refused     10.31269/triplec.v13i1.600')
        ->expectsOutputToContain('1 work(s) marked recording.')
        ->assertSuccessful();

    expect(ntDb()->table('canonical_source')->where('id', $talk['id'])->value('no_text_reason'))->toBe('recording')
        ->and(ntDb()->table('canonical_source')->where('id', $text['id'])->value('no_text_reason'))->toBeNull();

    expect($eligible())->not->toContain($talk['id']);
    $books = \App\Services\Conversion\ImportConsoleScope::journal(\App\Models\JournalSource::find($j->id))->books()->pluck('book')->all();
    expect($books)->toContain($text['book'])->not->toContain($talk['book']);
});

test('a bad reason is refused before anything is read', function () {
    $j = ntJournal();
    $this->artisan('journal:mark-no-text', ['journal' => $j->slug, 'doi' => ['10.1/x'], '--reason' => 'podcast'])
        ->expectsOutputToContain('--reason must be one of')
        ->assertFailed();
});
