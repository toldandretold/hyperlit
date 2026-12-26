<?php

/**
 * footnotes:align-display-numbers stores the footnote numbers a reader's browser computes
 * (reference order) for books imported in definition/printed order — the Lenin shape,
 * where an editor's note numbered 146 stood between notes 4 and 5. Until it runs, every
 * reader's browser "corrects" those numbers on load.
 */

use App\Services\BookCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function alignSeedLeninShape($test): string
{
    $book = 'align-fn-'.Str::lower(Str::random(6));
    // The seeders are protected on the test case; call them bound to it.
    $seed = fn (string $method, array $attrs) => (fn () => $this->{$method}($attrs))->call($test);
    $seed('seedLibrary', ['book' => $book, 'title' => 'T', 'creator' => 'someone', 'visibility' => 'public', 'timestamp' => 1000]);

    $seed('seedNode', [
        'book' => $book, 'startLine' => 100, 'node_id' => "{$book}_n1",
        'content' => '<p id="100">One<sup class="footnote-ref" fn-count-id="1" id="FnA">1</sup></p>',
        'footnotes' => json_encode([['id' => 'FnA', 'marker' => '1']]),
        'plainText' => 'One1',
    ]);
    $seed('seedNode', [
        'book' => $book, 'startLine' => 200, 'node_id' => "{$book}_n2",
        'content' => '<p id="200">Lassalleans<sup class="footnote-ref" fn-count-id="146" id="FnX">146</sup> and the Fabians</p>',
        'footnotes' => json_encode([['id' => 'FnX', 'marker' => '146']]),
        'plainText' => 'Lassalleans146 and the Fabians',
    ]);
    $seed('seedNode', [
        'book' => $book, 'startLine' => 300, 'node_id' => "{$book}_n3",
        'content' => '<p id="300">Two<sup class="footnote-ref" fn-count-id="2" id="FnB">2</sup></p>',
        'footnotes' => json_encode([['id' => 'FnB', 'marker' => '2']]),
        'plainText' => 'Two2',
    ]);

    return $book;
}

function alignNode(string $book, int $startLine): object
{
    return DB::connection('pgsql_admin')->table('nodes')->where('book', $book)->where('startLine', $startLine)->first();
}

afterEach(function () {
    $this->cleanupRlsFixtures();
});

test('a dry run reports the book and writes nothing', function () {
    $book = alignSeedLeninShape($this);

    $this->artisan("footnotes:align-display-numbers --book={$book}")
        ->expectsOutputToContain('Books whose stored numbers differ from reference order: 1')
        ->expectsOutputToContain('Nodes rewritten: 2')
        ->assertSuccessful();

    expect(alignNode($book, 200)->content)->toContain('fn-count-id="146"');
    expect((int) DB::connection('pgsql_admin')->table('library')->where('book', $book)->value('timestamp'))->toBe(1000);
});

test('--apply stores reference order: displayed sup, plainText, timestamp, cache; printed marker kept', function () {
    $book = alignSeedLeninShape($this);
    \Illuminate\Support\Facades\Queue::fake();
    $cache = Mockery::mock(BookCache::class);
    $cache->shouldReceive('invalidate')->once()->with($book);
    $this->app->instance(BookCache::class, $cache);

    $this->artisan("footnotes:align-display-numbers --book={$book} --apply")->assertSuccessful();

    // The prerender only serves from a warm cache, so the rewarm is part of the job.
    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\WarmBookCacheJob::class);

    $n2 = alignNode($book, 200);
    expect($n2->content)->toBe('<p id="200">Lassalleans<sup class="footnote-ref" fn-count-id="2" id="FnX">2</sup> and the Fabians</p>')
        // The printed number survives in the data; only the displayed sup changes.
        ->and(json_decode($n2->footnotes, true))->toBe([['id' => 'FnX', 'marker' => '146']])
        ->and($n2->plainText)->toBe('Lassalleans2 and the Fabians');
    expect(alignNode($book, 300)->content)->toContain('fn-count-id="3"');
    // Untouched node stays byte-identical.
    expect(alignNode($book, 100)->content)->toBe('<p id="100">One<sup class="footnote-ref" fn-count-id="1" id="FnA">1</sup></p>');
    // Open readers must learn of the change.
    expect((int) DB::connection('pgsql_admin')->table('library')->where('book', $book)->value('timestamp'))->toBeGreaterThan(1000);
});

test('a highlight after a renumbered marker keeps covering the same words', function () {
    $book = alignSeedLeninShape($this);
    // "the Fabians" sits after "146" in plainText 'Lassalleans146 and the Fabians'.
    $plain = 'Lassalleans146 and the Fabians';
    $start = mb_strpos($plain, 'the Fabians');
    $this->seedHyperlight([
        'book' => $book, 'hyperlight_id' => 'HL_align_1', 'creator' => 'someone',
        'node_id' => ["{$book}_n2"],
        'charData' => ["{$book}_n2" => ['charStart' => $start, 'charEnd' => $start + mb_strlen('the Fabians')]],
        'highlightedText' => 'the Fabians',
    ]);

    $this->artisan("footnotes:align-display-numbers --book={$book} --apply")
        ->expectsOutputToContain('Annotations re-anchored: 1')
        ->assertSuccessful();

    $hl = DB::connection('pgsql_admin')->table('hyperlights')->where('book', $book)->where('hyperlight_id', 'HL_align_1')->first();
    $range = json_decode($hl->charData, true)["{$book}_n2"];
    $newPlain = 'Lassalleans2 and the Fabians';
    expect(mb_substr($newPlain, $range['charStart'], $range['charEnd'] - $range['charStart']))->toBe('the Fabians');
});

test('an already-aligned book is left alone, and an encrypted one is never touched', function () {
    $book = alignSeedLeninShape($this);
    $this->artisan("footnotes:align-display-numbers --book={$book} --apply")->assertSuccessful();

    $this->artisan("footnotes:align-display-numbers --book={$book}")
        ->expectsOutputToContain('Books whose stored numbers differ from reference order: 0')
        ->assertSuccessful();

    $enc = alignSeedLeninShape($this);
    DB::connection('pgsql_admin')->table('library')->where('book', $enc)->update(['encrypted' => true]);
    \App\Services\E2ee\EncryptedBookGuard::forget();
    $this->artisan("footnotes:align-display-numbers --book={$enc} --apply")
        ->expectsOutputToContain('Books whose stored numbers differ from reference order: 0')
        ->assertSuccessful();
    expect(alignNode($enc, 200)->content)->toContain('fn-count-id="146"');
});
