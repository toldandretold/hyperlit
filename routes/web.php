<?php

use App\Http\Controllers\HomeController;
use App\Http\Controllers\QuantizerController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TextController;
use App\Models\User;
use App\Support\UsernameKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

require __DIR__.'/auth.php';

// Homepage
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/home', [HomeController::class, 'index']);

// Sitemap
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

// /books — the crawlable index of the public library. The sitemap's human
// twin, and the only path a crawler has from / into the corpus (the homepage
// feed tabs are <button>s). See BookIndexController. The `books` segment was
// already reserved in config/reserved-routes.php, so no book is shadowed.
Route::get('/books', [\App\Http\Controllers\BookIndexController::class, 'index'])
    ->name('books.index');

// Per-book Open Graph card (link-preview image)
Route::get('/og/{book}.png', [\App\Http\Controllers\OgImageController::class, 'show'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->name('og.image');

// Offline fallback page - now served as static /public/offline.html by Service Worker

// Standalone sub-book route: /based/{subBookId} loads sub-book as full-screen
Route::get('/based/{subBookId}', [TextController::class, 'showStandalone'])
    ->where('subBookId', '.+')
    ->name('book.standalone');

// Hyperlights routes
Route::get('/{book}/hyperlights', [TextController::class, 'showHyperlightsHTML'])->name('hyperlights.show');

// AI Citation Review sub-book route
Route::get('/{book}/AIreview', function (Request $request, $book) {
    $book = \App\Helpers\BookSlugHelper::resolve($book);
    $subBookId = "{$book}/AIreview";
    // Existence is checked on pgsql_admin because the DEFAULT connection is RLS-subject: for an
    // anonymous visitor a private book's nodes are invisible, so this exists() was false and a
    // review that EXISTS 404'd — where the parent book's route correctly renders the reader and
    // lets the access screen ("you can't see this — home or log in") do its job when the content
    // API refuses. This check answers only "is there an AIreview at all"; ACCESS stays with RLS
    // downstream, exactly like every other private book. Same trap as the /{identifier} user
    // redirect below (an RLS-subject probe reading as nonexistence).
    if (! DB::connection('pgsql_admin')->table('nodes')->where('book', $subBookId)->exists()) {
        abort(404, 'AI Review not found for this book.');
    }

    return view('reader', [
        'html' => '',
        'book' => $subBookId,
        'editMode' => false,
        'dataSource' => 'database',
        'pageType' => 'reader',
        // A generated review OF a book's citations, not a work. It was
        // crawlable with a bare <title>Hyperlit</title> and a self-canonical;
        // noindex+follow keeps its links to the book walkable.
        'noindex' => true,
    ]);
})->where('book', '[A-Za-z0-9_-]+')->name('book.aireview');

// Conversion test dashboard (dev tool, admin-only — auth handled in controller)
Route::get('/dev/conversion-tests', [App\Http\Controllers\ConversionTestController::class, 'dashboard'])
    ->name('conversion-tests.dashboard');

// /maintainer/* — the reserved namespace for operator triage pages (admin-only:
// the `admin.page` middleware 404s guests and non-admins so the pages aren't
// advertised. It is on the GROUP so a new page cannot forget it — pinned by
// tests/Feature/Architecture/MaintainerRoutesAdminOnlyTest.php).
// PREFIXED for the same reason as /3d/ below: every one-segment root route
// shadows a book of that name via the /{identifier} catch-all, so only the bare
// word "maintainer" is spent (and it's reserved in config/reserved-routes.php)
// while the pages themselves live one segment deeper, out of book-URL space.
Route::prefix('maintainer')->middleware('admin.page')->group(function () {
    // Bare /maintainer is the INDEX of every workbench (config/workbenches.php)
    // — several were linked from nowhere and got forgotten. A ?book=<id> deep
    // link still lands on the conversion page: already-sent flag emails and
    // library:flag-sweep output carry it, and Route::redirect() would DROP
    // the query string — so re-append it. (302, not the old 301: the bare URL
    // is a real page now, and a cached permanent redirect would hide it.)
    Route::get('/', function (Request $request) {
        if ($request->query('book') !== null) {
            return redirect('/maintainer/conversion?' . $request->getQueryString());
        }

        return view('maintainer-index', ['groups' => config('workbenches')]);
    })->name('maintainer.show');

    // Flagged books | live reader iframe | original PDF, side by side.
    Route::get('/conversion', [App\Http\Controllers\MaintainerController::class, 'show'])
        ->name('maintainer.conversion');

    // Failed queue jobs, grouped by what actually broke.
    Route::get('/jobs', [App\Http\Controllers\Maintainer\JobsController::class, 'show'])
        ->name('maintainer.jobs');

    // What we're storing, and how much of it is waste.
    Route::get('/storage', [App\Http\Controllers\Maintainer\StorageController::class, 'show'])
        ->name('maintainer.storage');

    // Site-wide reading analytics: views, likes, depth over the corpus.
    Route::get('/stats', [App\Http\Controllers\Maintainer\StatsController::class, 'show'])
        ->name('maintainer.stats');

    // Journal pipeline console: pick a journal, then import + compare its lanes.
    Route::get('/journal-import', [App\Http\Controllers\Maintainer\JournalImportController::class, 'index'])
        ->name('maintainer.journal-import');
    Route::get('/journal-import/{slug}', [App\Http\Controllers\Maintainer\JournalImportController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')
        ->name('maintainer.journal-import.show');

    // Shelf-import console: journal-import's assessment workflow over any
    // PUBLIC shelf — above all the "Cited by:" shelves the hypercite console's
    // bulk import fills. `{id}` is a shelf uuid; a journal slug redirects to
    // that journal's "Cited by:" shelf when one exists.
    Route::get('/shelf-import', [App\Http\Controllers\Maintainer\ShelfImportController::class, 'index'])
        ->name('maintainer.shelf-import');
    Route::get('/shelf-import/{id}', [App\Http\Controllers\Maintainer\ShelfImportController::class, 'show'])
        ->where('id', '[a-z0-9-]+')
        ->name('maintainer.shelf-import.show');

    // Citation-graph review console: a scope's (journal OR public shelf)
    // detected hypercite candidates, citing and cited books side by side;
    // approve mints the hypercite. The shelf route registers FIRST — "shelf"
    // itself matches the slug pattern.
    // Ambiguous-citation review queue: the converter's "which entry did this bare year
    // mean?" questions, answered once and re-applied across reconverts.
    Route::get('/citations', [App\Http\Controllers\Maintainer\CitationConsoleController::class, 'index'])
        ->name('maintainer.citations');

    Route::get('/hypercites', [App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'index'])
        ->name('maintainer.hypercites');
    Route::get('/hypercites/shelf/{id}', [App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'showShelf'])
        ->where('id', '[0-9a-f-]{36}')
        ->name('maintainer.hypercites.shelf');
    Route::get('/hypercites/{slug}', [App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')
        ->name('maintainer.hypercites.show');

    // Citation-study reviewer-review workbench: the human adjudicates the AI
    // citation review per corpus book (study/corpora/{corpus}).
    Route::get('/study', [App\Http\Controllers\Maintainer\StudyConsoleController::class, 'index'])
        ->name('maintainer.study');
    Route::get('/study/{slug}', [App\Http\Controllers\Maintainer\StudyConsoleController::class, 'show'])
        ->where('slug', '[a-zA-Z0-9_-]+')
        ->name('maintainer.study.show');
});

// Public journal pages (diamond-OA registry) — PREFIXED like /maintainer
// above: one reserved word ('j' in config/reserved-routes.php), pages live a
// segment deeper, out of book-URL space. See docs/journal-harvest.md.
Route::prefix('j')->group(function () {
    Route::get('/', [App\Http\Controllers\JournalPageController::class, 'index'])
        ->name('journal.index');
    Route::get('/{slug}', [App\Http\Controllers\JournalPageController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')
        ->name('journal.show');
});

// Public archive pages (archive_sources registry over public shelves) — same
// prefix pattern ('a' in config/reserved-routes.php). An archive's feed IS its
// shelf; this page is the hero shell + hand-written about copy. See
// docs/web-scrape-import.md.
Route::prefix('a')->group(function () {
    Route::get('/', [App\Http\Controllers\ArchivePageController::class, 'index'])
        ->name('archive.index');
    Route::get('/{slug}', [App\Http\Controllers\ArchivePageController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')
        ->name('archive.show');
    // The shelf OWNER's hypercite workbench for this archive (404 for anyone
    // else — gated in-controller via ShelfWorkbenchAccess, the same check that
    // decides whether the archive panel shows the link). Two segments under the
    // already-reserved 'a', so it spends no new root word.
    Route::get('/{slug}/hypercites', [App\Http\Controllers\ShelfWorkbench\HyperciteController::class, 'page'])
        ->where('slug', '[a-z0-9-]+')
        ->name('archive.hypercites');
});

// File import route - requires authentication (logged in or valid anonymous session)
Route::post('/import-file', [App\Http\Controllers\ImportController::class, 'store'])
    ->middleware('author')
    ->name('import.file');

// URL-based import (arXiv URL, DOI, etc.). Two-phase: inspect (preview) + commit.
Route::post('/import-url/inspect', [App\Http\Controllers\UrlImportController::class, 'inspect'])
    ->middleware('author')
    ->name('import.url.inspect');
Route::post('/import-url', [App\Http\Controllers\UrlImportController::class, 'commit'])
    ->middleware('author')
    ->name('import.url');

// JSON book route
Route::get('/{book}/main-text-footnotes.json', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: Check authorization
    if (! \App\Services\BookAccess::canAccessBookContent($book, $request)) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/main-text-footnotes.json");

    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    return response()->file($filePath, ['Content-Type' => 'application/json']);
})->where('book', '[a-zA-Z0-9\-_]+');

// Main text markdown file route
Route::get('/{book}/main-text.md', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: Check authorization
    if (! \App\Services\BookAccess::canAccessBookContent($book, $request)) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/main-text.md");

    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    return response()->file($filePath, ['Content-Type' => 'text/markdown']);
})->where('book', '[a-zA-Z0-9\-_]+');

// Latest update JSON route
Route::get('/{book}/latest_update.json', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: Check authorization
    if (! \App\Services\BookAccess::canAccessBookContent($book, $request)) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/latest_update.json");

    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    return response()->file($filePath, ['Content-Type' => 'application/json']);
})->where('book', '[a-zA-Z0-9\-_]+');

// JSON routes for nodes, footnotes, references (fallback file access)
Route::get('/{book}/nodes.json', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: Check authorization
    if (! \App\Services\BookAccess::canAccessBookContent($book, $request)) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/nodes.json");
    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    return response()->file($filePath, ['Content-Type' => 'application/json']);
})->where('book', '[a-zA-Z0-9\-_]+');

Route::get('/{book}/footnotes.json', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: Check authorization
    if (! \App\Services\BookAccess::canAccessBookContent($book, $request)) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/footnotes.json");
    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    return response()->file($filePath, ['Content-Type' => 'application/json']);
})->where('book', '[a-zA-Z0-9\-_]+');

Route::get('/{book}/references.json', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: Check authorization
    if (! \App\Services\BookAccess::canAccessBookContent($book, $request)) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/references.json");
    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    return response()->file($filePath, ['Content-Type' => 'application/json']);
})->where('book', '[a-zA-Z0-9\-_]+');

// Download all book data as ZIP (owner-only)
Route::get('/{book}/download-all', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // Check ownership (not just read access)
    $user = $request->user();
    $anonTok = $request->cookie('anon_author');

    $record = DB::table('library')->where('book', $book)->first();
    if (! $record) {
        abort(404, 'Book not found.');
    }

    $isOwner = false;
    if ($user && $record->creator === $user->name) {
        $isOwner = true;
    } elseif (! $user && $anonTok && $record->creator_token && hash_equals($record->creator_token, $anonTok)) {
        $isOwner = true;
    }
    if (! $isOwner) {
        abort(403, 'Only the book owner can download all data.');
    }

    $zipPath = tempnam(sys_get_temp_dir(), 'hyperlit_').'.zip';
    $zip = new \ZipArchive;
    if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
        abort(500, 'Could not create ZIP archive.');
    }

    // --- PostgreSQL data export ---
    $prefix = "{$book}/postgresql_data";

    // Library record (strip creator_token)
    $libraryData = clone $record;
    unset($libraryData->creator_token);
    $zip->addFromString("{$prefix}/library.json", json_encode($libraryData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Nodes
    $nodes = DB::table('nodes')->where('book', $book)->get();
    $zip->addFromString("{$prefix}/nodes.json", json_encode($nodes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Sub-book nodes (footnotes/hyperlights have book IDs like book_123/Fn456)
    $subBookNodes = DB::table('nodes')->where('book', 'like', $book.'/%')->get();
    $zip->addFromString("{$prefix}/sub_book_nodes.json", json_encode($subBookNodes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Footnotes
    $footnotes = DB::table('footnotes')->where('book', $book)->get();
    $zip->addFromString("{$prefix}/footnotes.json", json_encode($footnotes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Hyperlights (strip creator_token from each record)
    $hyperlights = DB::table('hyperlights')->where('book', $book)->get()->map(function ($row) {
        unset($row->creator_token);

        return $row;
    })->values();
    $zip->addFromString("{$prefix}/hyperlights.json", json_encode($hyperlights, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Hypercites
    $hypercites = DB::table('hypercites')->where('book', $book)->get();
    $zip->addFromString("{$prefix}/hypercites.json", json_encode($hypercites, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Bibliography
    $bibliography = DB::table('bibliography')->where('book', $book)->get();
    $zip->addFromString("{$prefix}/bibliography.json", json_encode($bibliography, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // --- Original files (markdown dir) if they exist ---
    $bookDir = resource_path("markdown/{$book}");
    if (is_dir($bookDir)) {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($bookDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if ($file->isFile()) {
                $realPath = $file->getRealPath();
                $relativePath = "{$book}/original_files/".substr($realPath, strlen($bookDir) + 1);
                $zip->addFile($realPath, $relativePath);
            }
        }
    }

    $zip->close();

    return response()->download($zipPath, "{$book}_all_data.zip")->deleteFileAfterSend(true);
})->where('book', '[a-zA-Z0-9\-_]+');

// Media serving — unified private image store, RLS-gated (docs/e2ee.md).
Route::get('/{book}/media/{filename}', [\App\Http\Controllers\BookMediaController::class, 'show'])
    ->where([
        'book' => '[a-zA-Z0-9\-_]+',
        'filename' => '[a-zA-Z0-9\-_.]+\.(jpg|jpeg|png|gif|webp|svg)',
    ]);

// Per-node TTS audio — same RLS-gated serving model; BinaryFileResponse
// handles Range natively (required for <audio> seeking).
Route::get('/{book}/audio/{filename}', [\App\Http\Controllers\BookAudioController::class, 'serve'])
    ->where([
        'book' => '[a-zA-Z0-9\-_]+',
        'filename' => '[a-zA-Z0-9\-_.]+\.mp3',
    ]);

// The packaged .m4b audiobook (one file, chapters from the book's headings).
// Attachment, not inline — this is a download, unlike the per-node audio above.
Route::get('/{book}/audiobook.m4b', [\App\Http\Controllers\BookAudioController::class, 'downloadAudiobook'])
    ->where(['book' => '[a-zA-Z0-9\-_]+']);

// The original PDF a book was imported from (resources/markdown/{book}/original.pdf).
// PDF only, deliberately: an original .epub/.docx would read as a confusing
// duplicate of our epub/docx EXPORTS (those originals stay in the owner's
// download-all zip). Anyone who can read the book may download it; the reader's
// "PDF phile" button probes this route with HEAD (Laravel serves HEAD for GET
// routes automatically), so 200/403/404 here is also the availability signal.
Route::get('/{book}/original.pdf', function (Request $request, $book) {
    $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

    // SECURITY: gate on the library row read RLS-BLIND (pgsql_admin), the
    // BookMediaController::canAccessLegacy pattern — NOT canAccessBookContent,
    // whose "no visible row → allow" default would serve a private book's
    // whole original PDF to any stranger once RLS hid the row from them.
    $row = DB::connection('pgsql_admin')->table('library')->where('book', $book)
        ->first(['visibility', 'creator', 'creator_token', 'title', 'author']);
    if (! $row) {
        abort(404, 'Book not found.'); // an orphaned markdown dir is not public
    }
    $user = $request->user();
    $anon = \App\Support\AnonToken::fromRequest($request);
    $allowed = $row->visibility === 'public'
        || ($user && $row->creator && $row->creator === $user->name)
        || ($anon && $row->creator_token && hash_equals((string) $row->creator_token, (string) $anon));
    if (! $allowed) {
        abort(403, 'Access denied.');
    }

    $filePath = resource_path("markdown/{$book}/original.pdf");

    if (! file_exists($filePath)) {
        abort(404, 'File not found.');
    }

    // "Author - Title.pdf", mirroring BookAudioController::audiobookFilename.
    // response()->download() supplies its own ASCII fallback filename, so
    // non-ASCII titles are safe in the Content-Disposition header.
    $clean = fn (?string $s) => trim(preg_replace('/[<>:"\/\\\\|?*]+/', '', (string) $s) ?? '');
    $title = $clean($row->title ?? '') ?: $book;
    $author = $clean($row->author ?? $row->creator ?? '');
    $filename = ($author !== '' ? "{$author} - {$title}" : $title).'.pdf';

    // GET only — the source panel HEADs this URL on every open to decide
    // whether to show the button; DownloadRecorder skips HEAD itself.
    app(\App\Services\Stats\DownloadRecorder::class)
        ->record($request, \App\Services\Stats\DownloadRecorder::TYPE_BOOK, $book, 'pdf');

    $response = response()->download($filePath, $filename, [
        'Content-Type' => 'application/pdf',
    ]);
    // Via Symfony's API, not a raw header: a raw Cache-Control string gets
    // MERGED with the response's default `public` directive (the trap
    // BookMediaController::applyCachePosture documents), and a private book's
    // PDF must never read as publicly cacheable.
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');

    return $response;
})->where('book', '[a-zA-Z0-9\-_]+');

// Archive export artifacts (the #archiveRef panel's markdown vault / SQLite
// downloads). 'exports' is declared in config/reserved-routes.php. Audience
// (public vs owner-with-private) is recomputed inside the controller from the
// sanctum session — never from the URL — so a visitor can't fetch an owner
// artifact.
Route::get('/exports/{scopeType}/{scopeId}/{kind}', [\App\Http\Controllers\ArchiveExportController::class, 'download'])
    ->whereIn('scopeType', \App\Services\Export\ArchiveCorpusResolver::SCOPE_TYPES)
    ->whereIn('kind', \App\Services\Export\ArchiveExportStore::KINDS);

// Password reset page
Route::get('/reset-password/{token}', function (Request $request, $token) {
    return view('reset-password', [
        'token' => $token,
        'email' => $request->query('email', ''),
    ]);
})->name('password.reset');

// Email verification link (clicked from email)
Route::get('/email/verify/{id}/{hash}', [\App\Http\Controllers\AuthController::class, 'verifyEmail'])
    ->middleware('signed')
    ->name('verification.verify');

// Mega-reader — wide-screen multi-column reader (library rail + framed real readers, each
// with its own connections rail). Standalone, non-SPA; see MegaReaderController.
Route::get('/mega/{book?}', [\App\Http\Controllers\MegaReaderController::class, 'show'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->name('mega-reader');

// Quantizer view — experimental two-column annotation visualization
Route::get('/q/{book}', [QuantizerController::class, 'show'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->name('book.quantizer');
Route::get('/q/{parentBook}/{subId}/data', [QuantizerController::class, 'subBookData'])
    ->where('subId', '.+')
    ->name('quantizer.sub-book-data');

// /3d/* — the reserved namespace for standalone non-SPA 3D views. Prefixed so
// no user book id can ever shadow (or be shadowed by) a viz route — a book
// named "docuverse" stays reachable at /docuverse. Must precede the
// /{identifier} and /{book}/{rest} catch-alls.
// The full map is declared FIRST: a book literally named "docuverse" forfeits
// its focused-3D URL (tiny blast radius, deliberate).
Route::get('/3d/docuverse', [\App\Http\Controllers\DocuverseController::class, 'show'])
    ->name('docuverse.show');
// The whole docuverse with a journal's articles LIT UP (not scoped) — the
// journal hero links here. Two segments, so it can never collide with the
// single-segment {rootBook} route below.
Route::get('/3d/j/{slug}', [\App\Http\Controllers\DocuverseController::class, 'showJournal'])
    ->where('slug', '[a-z0-9-]+')
    ->name('docuverse.journal');
// One book's corner of the docuverse — the connected component around it
// (the yield report links here: the harvest confirmed it into a network).
Route::get('/3d/{rootBook}', [\App\Http\Controllers\DocuverseController::class, 'show'])
    ->where('rootBook', '[A-Za-z0-9_-]+')
    ->name('docuverse.focus');

// Time machine route (must come before /{book}/edit catch)
Route::get('/{book}/timemachine', [TextController::class, 'showTimeMachine'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->name('book.timemachine');

// Deep-section pages: the crawlable form of chunks 2..N (?page=N, 1-based
// manifest ordinal). Placed before the /{book}/{rest|hl|fn} catch-alls as
// defence in depth — today their constraints cannot match a literal "text"
// (rest needs [0-9]+/, hl needs HL_, fn needs a literal Fn), but a loosened
// constraint must not silently swallow this. `text` thereby joins
// timemachine/edit/hyperlights as second-segment words a sub-book item id can
// never be (item ids are Fn…/HL_…, so that is already true).
Route::get('/{book}/text', [TextController::class, 'showTextPage'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->name('book.text');

// Book edit route
Route::get('/{book}/edit', [TextController::class, 'show'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->name('book.edit');

// User pages - /u/{username}/shelf/{shelfId} (must be before /u/{username})
Route::get('/u/{username}/shelf/{shelfId}', function ($username, $shelfId) {
    return app(\App\Http\Controllers\UserHomeServerController::class)->show($username, $shelfId);
})->where(['username' => '[A-Za-z0-9_-]+', 'shelfId' => '[a-zA-Z0-9_-]+'])->name('user.shelf');

// User pages - /u/{username}
Route::get('/u/{username}', function ($username) {
    return app(\App\Http\Controllers\UserHomeServerController::class)->show($username);
})->where('username', '[A-Za-z0-9_-]+')
    ->middleware(\App\Http\Middleware\AddServerTiming::class)
    ->name('user.home');

// Legacy user page route - redirects to new /u/{username} format
Route::get('/{identifier}', function (Request $request, $identifier) {
    // ONE lookup, through the SECURITY DEFINER function (indexed on
    // lower(replace(name,' ',''))), which handles casing and spaces together.
    //
    // This used to be two Eloquent queries on the DEFAULT connection — and
    // that connection is RLS-subject, with users_select_policy limiting SELECT
    // to your OWN row. So for an anonymous visitor both found nothing and this
    // whole redirect was dead: /James fell through and was looked up as a
    // book. findByNamePublic bypasses RLS deliberately, returning public
    // fields only.
    $user = User::findByNamePublic($identifier);

    // If we found a user, redirect to their canonical /u/ URL.
    if ($user) {
        return redirect(UsernameKey::profileUrl($user->name), 301);
    }

    // Otherwise it's a regular book - show reader.blade.php
    return app(TextController::class)->show($request, $identifier);
})->where('identifier', '[A-Za-z0-9_-]+');

// Deep nesting route: /book/2/Fn.../HL_... loads parent book with auto-open chain
Route::get('/{book}/{rest}', [TextController::class, 'showNested'])
    ->where([
        'book' => '[A-Za-z0-9_-]+',
        'rest' => '[0-9]+/.+',
    ])
    ->name('book.nested');

// Book with hyperlight route
Route::get('/{book}/{hl?}', [TextController::class, 'show'])
    ->where([
        'book' => '[A-Za-z0-9_-]+',
        'hl' => 'HL_[A-Za-z0-9_-]+',
    ])
    ->name('book.show');

// Book with footnote route
// Matches all known footnote ID formats:
//   Fn1766534896037_2ksr                        (starts with Fn)
//   asdf324_Fn1766385828280_2zhg                (_Fn in middle)
//   ahumada2025_section_1_Fn1766534896037_2ksr  (_Fn in middle)
//   book_1757846828811Fn175784683098524         (Fn in middle, no preceding _)
Route::get('/{book}/{fn}', [TextController::class, 'show'])
    ->where([
        'book' => '[A-Za-z0-9_-]+',
        'fn' => '[A-Za-z0-9_-]*Fn[A-Za-z0-9_-]+',
    ])
    ->name('book.footnote');
