<?php

/**
 * book:reconvert — reconvert a list of books from cached sources. The property that matters is
 * that nobody else's book is reconverted by accident: dry run by default, and --apply only
 * queues books whose owner was named with --owner.
 */

use App\Jobs\ProcessDocumentImportJob;
use App\Services\CanonicalVersions\AutoVersionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

function rbcSeed(string $book, string $creator): void
{
    DB::connection('pgsql_admin')->table('library')->insert([
        'book' => $book, 'creator' => $creator, 'title' => "Title {$book}",
        'visibility' => 'private', 'timestamp' => 1, 'raw_json' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    File::ensureDirectoryExists(resource_path("markdown/{$book}"));
    File::put(resource_path("markdown/{$book}/original.pdf"), '%PDF-1.4 fake');
    File::put(resource_path("markdown/{$book}/ocr_response.json"), '{"pages":[]}');
}

beforeEach(function () {
    Queue::fake();
    rbcSeed('book_rbctest_sys', AutoVersionResolver::CREATOR);
    rbcSeed('book_rbctest_mine', 'rbcowner');
    rbcSeed('book_rbctest_theirs', 'rbcstranger');
});

afterEach(function () {
    DB::connection('pgsql_admin')->table('library')->where('book', 'like', 'book_rbctest_%')->delete();
    foreach (['sys', 'mine', 'theirs'] as $s) {
        File::deleteDirectory(resource_path("markdown/book_rbctest_{$s}"));
    }
});

test('the default is a dry run that names every owner and queues nothing', function () {
    $this->artisan('book:reconvert', ['books' => ['book_rbctest_sys', 'book_rbctest_mine', 'book_rbctest_theirs']])
        ->expectsOutputToContain('rbcstranger')
        ->expectsOutputToContain('Dry run: 3 would queue')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

test('--apply names the owners and queues nothing unless you say yes', function () {
    $this->artisan('book:reconvert', ['books' => ['book_rbctest_mine', 'book_rbctest_theirs'], '--apply' => true])
        ->expectsOutputToContain('rbcstranger (1)')
        ->expectsConfirmation('Reconvert them?', 'no')
        ->assertFailed();

    Queue::assertNothingPushed();

    $this->artisan('book:reconvert', ['books' => ['book_rbctest_mine', 'book_rbctest_theirs'], '--apply' => true])
        ->expectsConfirmation('Reconvert them?', 'yes')
        ->expectsOutputToContain('2 queued')
        ->assertSuccessful();

    Queue::assertPushed(ProcessDocumentImportJob::class, 2);
});

test('--apply queues only the named owners, and never someone else\'s book', function () {
    $this->artisan('book:reconvert', [
        'books' => ['book_rbctest_sys', 'book_rbctest_mine', 'book_rbctest_theirs'],
        '--owner' => ['system', 'rbcowner'],
        '--apply' => true,
        '--force' => true,
    ])
        ->expectsOutputToContain('2 queued, 1 skipped')
        ->assertSuccessful();

    Queue::assertPushed(ProcessDocumentImportJob::class, 2);
    expect(File::exists(resource_path('markdown/book_rbctest_theirs/ocr_response.json')))->toBeTrue();
});
