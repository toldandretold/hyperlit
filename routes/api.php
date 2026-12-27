<?php

use App\Http\Controllers\AiBrainController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BeaconSyncController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BookLikeController;
use App\Http\Controllers\CitationScannerController;
use App\Http\Controllers\CreatorStatsController;
use App\Http\Controllers\DatabaseToIndexedDBController;
use App\Http\Controllers\DbFootnoteController;
use App\Http\Controllers\DbHyperciteController;
use App\Http\Controllers\DbHyperlightController;
use App\Http\Controllers\DbLibraryController;
use App\Http\Controllers\DbNodeController;
use App\Http\Controllers\DbReferencesController;
use App\Http\Controllers\E2eeVaultController;
use App\Http\Controllers\HomePageServerController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InferenceTicketController;
use App\Http\Controllers\IntegrityReportController;
use App\Http\Controllers\NodeHistoryController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OpenAlexController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\ReadingTelemetryController;
use App\Http\Controllers\ScrapeController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ShelfController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\SubBookController;
use App\Http\Controllers\UnifiedSyncController;
use App\Http\Controllers\UserHomeServerController;
use App\Http\Controllers\UserPageSettingsController;
use App\Http\Controllers\UserPreferencesController;
use App\Http\Controllers\VibeConvertController;
use App\Http\Controllers\VibeCSSController;
use App\Http\Controllers\VibesController;
use Illuminate\Support\Facades\Route;

// Import progress polling — lightweight, no auth needed (bookId is unguessable).
// Named limiter (own bucket): inline throttle:X,1 shares ONE per-user bucket with
// every other inline-throttled route, so concurrent import pollers starved the
// notify endpoint into a raw 429 "Too Many Attempts." in the card.
Route::get('/import-progress/{bookId}', [ImportController::class, 'importProgress'])
    ->where('bookId', '[a-zA-Z0-9_-]+')
    ->middleware('throttle:import-progress');

// Opt-in email notification for imports
Route::post('/import-progress/{bookId}/notify', [ImportController::class, 'requestEmailNotification'])
    ->where('bookId', '[a-zA-Z0-9_-]+')
    ->middleware('throttle:import-progress');

// Stripe webhook — must be outside auth (Stripe calls it directly)
Route::post('/stripe/webhook', [StripeController::class, 'handleWebhook']);

// Public routes with rate limiting to prevent brute force and spam.
//
// In the LOCAL env — the Herd-served e2e target (http://hyperlit.test) — a single
// full e2e run legitimately registers + logs in ~20 throwaway users from one IP
// (stripe/security/e2ee specs). That blows the production per-IP window and makes
// the suite non-deterministic: `/register` 429s outright (stored-xss-poc) and the
// billing helper's 62s Retry-After backoff overruns the 30s test timeout
// (stripe/spend-gates). Relax the window in `local` ONLY — production keeps the
// strict anti-brute-force limit, and PHPUnit (APP_ENV=testing) still exercises the
// real numbers in tests/Feature/Security/RateLimitingTest.php.
$isLocal = app()->environment('local');
$loginThrottle = $isLocal ? 'throttle:1000,1,login' : 'throttle:20,1,login';
$registerThrottle = $isLocal ? 'throttle:1000,1,register' : 'throttle:10,1,register';

Route::post('/login', [AuthController::class, 'login'])
    ->middleware($loginThrottle) // 20/min in prod; relaxed in local for the e2e suite
    ->name('login');

Route::post('/register', [AuthController::class, 'register'])
    ->middleware($registerThrottle); // 10/min in prod; relaxed in local for the e2e suite

// Search routes - public access with rate limiting
Route::prefix('search')->middleware('throttle:60,1')->group(function () {
    Route::get('/library', [SearchController::class, 'searchLibrary']);
    Route::get('/nodes', [SearchController::class, 'searchNodes']);
    Route::get('/semantic', [SearchController::class, 'searchSemantic']);
    // The reader's in-text find bar in semantic mode — same engine as
    // /semantic, scoped to one book (which is also its access guard).
    Route::get('/in-book', [SearchController::class, 'searchInBook']);
    Route::get('/openalex', [OpenAlexController::class, 'search']);
    Route::get('/combined', [SearchController::class, 'searchWithOpenAlex']);
});

// Canonical-source resolver used by the bibliography click handler to find the
// best library version (or surface a citation-only card when no version exists).
Route::get('/canonical/{id}/best-version', [App\Http\Controllers\CanonicalSourceController::class, 'bestVersion'])
    ->middleware('throttle:120,1')
    ->where('id', '[0-9a-f-]{36}');

// OpenAlex: save a work as a library stub — no auth required (anonymous users can cite too)
Route::post('/openalex/save-to-library', [OpenAlexController::class, 'saveToLibrary'])
    ->middleware('throttle:10,1,save-to-library');

// OpenAlex citation lookup — requires authentication
// Time machine: a book's full data as of a timestamp (for IndexedDB loading). PUBLIC for public
// books — NodeHistoryController::getTimeMachineData already permits reading a public book
// without ownership; behind `author` it 401'd every logged-out reader, which broke the pinned
// licence link ("the terms this work was published under") for exactly the people it is for.
// Private books still require ownership in-controller.
Route::get('/books/{book}/timemachine-data', [NodeHistoryController::class, 'getTimeMachineData'])
    ->middleware('throttle:timemachine-read');

// Public: a reader's licence line resolves the work's licence BOOK (custom licences are books).
Route::get('/license-books/{book}/info', [\App\Http\Controllers\LicenseBookController::class, 'info'])
    ->where('book', '[A-Za-z0-9_-]+')
    ->middleware('throttle:license-book-info');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/openalex/lookup-citation', [OpenAlexController::class, 'lookupCitation']);

    // Account deletion (Data sovereignty menu). Throttled hard — destroy is a
    // password oracle — via the NAMED account-deletion limiter: an inline
    // throttle shares its bucket with other inline-throttled routes for the
    // same user, and ordinary SPA traffic 429'd the first real attempt.
    Route::get('/user/account-deletion/preview', [\App\Http\Controllers\AccountDeletionController::class, 'preview']);
    Route::post('/user/account-deletion', [\App\Http\Controllers\AccountDeletionController::class, 'destroy'])
        ->middleware('throttle:account-deletion');

    // Personal access tokens (MCP / external AI clients). Mint/revoke are
    // additionally session-only inside the controller — a PAT can never mint
    // PATs. NAMED limiter (see the rate-limiters review gate).
    Route::middleware('throttle:api-tokens')->group(function () {
        Route::get('/user/api-tokens', [\App\Http\Controllers\ApiTokenController::class, 'index']);
        Route::post('/user/api-tokens', [\App\Http\Controllers\ApiTokenController::class, 'store']);
        Route::delete('/user/api-tokens/{tokenId}', [\App\Http\Controllers\ApiTokenController::class, 'destroy'])
            ->whereNumber('tokenId');
    });

    // Custom licences are BOOKS (LicenseBookController): the picker's list, minting one from
    // typed terms, a usage count for the delete/re-apply prompts, and re-apply. NAMED limiter.
    // Reads and writes in SEPARATE buckets: every edit-form open fires a usage read, and in
    // one shared bucket those reads 429'd the "Create licence page" button (licenses.spec).
    Route::middleware('throttle:license-books-read')->group(function () {
        Route::get('/license-books', [\App\Http\Controllers\LicenseBookController::class, 'index']);
        Route::get('/license-books/{book}/usage', [\App\Http\Controllers\LicenseBookController::class, 'usage'])
            ->where('book', '[A-Za-z0-9_-]+');
    });
    Route::middleware('throttle:license-books')->group(function () {
        Route::post('/license-books', [\App\Http\Controllers\LicenseBookController::class, 'store']);
        Route::post('/license-books/{book}/reapply', [\App\Http\Controllers\LicenseBookController::class, 'reapply'])
            ->where('book', '[A-Za-z0-9_-]+');
    });

    // Billing
    Route::get('/billing/account-panel', [BillingController::class, 'accountPanel']);
    Route::get('/billing/balance', [BillingController::class, 'balance']);
    Route::get('/billing/ledger', [BillingController::class, 'ledger']);
    Route::get('/billing/ledger/export', [BillingController::class, 'exportLedger']);
    Route::get('/billing/ledger/{id}', [BillingController::class, 'show'])->whereUuid('id');
    Route::post('/billing/credits', [BillingController::class, 'addCredits']);
    Route::post('/billing/checkout', [StripeController::class, 'createCheckoutSession']);
    Route::post('/billing/tier', [UserHomeServerController::class, 'updateTier']);

    // User home sorted rendering
    Route::post('/user-home/render', [UserHomeServerController::class, 'renderSorted']);

    // /u/{username} hero-page customization (owner-only; target row derived
    // from the session, validated by UserPageSettingsValidator)
    Route::put('/user-home/page-settings', [UserPageSettingsController::class, 'update']);

    // Citation scanner
    Route::post('/citation-scanner/scan', [CitationScannerController::class, 'scan']);
    Route::get('/citation-scanner/status/{scanId}', [CitationScannerController::class, 'status'])->whereUuid('scanId');
    Route::get('/citation-scanner/history/{book}', [CitationScannerController::class, 'history']);
    Route::post('/citation-pipeline/trigger', [CitationScannerController::class, 'triggerPipeline']);
    Route::get('/citation-pipeline/status/{pipelineId}', [CitationScannerController::class, 'pipelineStatus'])->whereUuid('pipelineId');
    Route::get('/citation-pipeline/running/{book}', [CitationScannerController::class, 'pipelineRunning']);
    Route::post('/citation-pipeline/resume/{pipelineId}', [CitationScannerController::class, 'resumePipeline'])->whereUuid('pipelineId');
    Route::get('/citation-pipeline/map', [CitationScannerController::class, 'pipelineMap']);

    // AI Brain
    Route::post('/ai-brain/query', [AiBrainController::class, 'query']);
    // Selection-free archivist (hero pages: home / journal / archive) — see AiBrainController::ask
    Route::post('/ai-brain/ask', [AiBrainController::class, 'ask']);
    Route::get('/ai-brain/status/{highlightId}', [AiBrainController::class, 'status']);

    // Vibe CSS
    Route::post('/vibe-css/generate', [VibeCSSController::class, 'generate']);
    Route::post('/vibe-css/complete', [VibeCSSController::class, 'complete']);
    Route::get('/vibe-css/can-proceed', [VibeCSSController::class, 'canProceed']);

    // BYO-key inference tickets — the native client claims parked prompts, runs
    // them with the user's own key, and posts completions back.
    Route::post('/inference/claim', [InferenceTicketController::class, 'claim']);
    Route::post('/inference/{id}/complete', [InferenceTicketController::class, 'complete'])->whereUuid('id');

    // Vibe Conversion — per-document LLM re-conversion (background job + poll + cancel + accept)
    Route::post('/vibe-convert/start', [VibeConvertController::class, 'start']);
    Route::get('/vibe-convert/progress/{book}', [VibeConvertController::class, 'progress']);
    Route::post('/vibe-convert/cancel/{book}', [VibeConvertController::class, 'cancel']);
    Route::post('/vibe-convert/use-now/{book}', [VibeConvertController::class, 'useNow']);
    Route::post('/vibe-convert/notify/{book}', [VibeConvertController::class, 'notify']);
    Route::post('/vibe-convert/accept', [VibeConvertController::class, 'accept']);
    // Post-auto-apply review: the reader polls review/{book} on load; keep clears it, reject reverts.
    Route::get('/vibe-convert/review/{book}', [VibeConvertController::class, 'review']);
    Route::post('/vibe-convert/review/{book}/keep', [VibeConvertController::class, 'keepReview']);
    Route::post('/vibe-convert/review/{book}/reject', [VibeConvertController::class, 'rejectReview']);

    // Book audio (per-node TTS) — the WRITE half: generate is requester-pays,
    // cancel is owner/requester-side. Reads (status/progress/manifest) live in
    // the public throttled block below — anonymous readers of a public book
    // play audio too; RLS gates visibility either way.
    Route::post('/book-audio/{book}/generate', [\App\Http\Controllers\BookAudioController::class, 'generate']);
    Route::post('/book-audio/{book}/cancel', [\App\Http\Controllers\BookAudioController::class, 'cancel']);

    // Translation — synchronous passage translation, requester-pays. Auth'd
    // because it spends credits and because the BYO ticket path has no anonymous
    // arm (inference_tickets RLS keys off app.current_user).
    Route::post('/translate', [\App\Http\Controllers\TranslationController::class, 'translate']);
    Route::get('/translate/languages', [\App\Http\Controllers\TranslationController::class, 'languages']);

    // Whole-book translation into a new private copy (Chinese ↔ English, Kimi K3),
    // requester-pays — queued on the `translation` queue. (Its status read is
    // public, below, so a guest can be shown "Log in to translate".)
    Route::post('/book-translation/{book}', [\App\Http\Controllers\BookTranslationController::class, 'start']);

    // Auto metadata — the AI tier of the source panel's wand: read a document's
    // opening and recover its title/author/year. Owner-only, requester-pays,
    // refuses encrypted books. The FREE tier runs entirely in the browser and
    // never comes here.
    Route::post('/citation-meta/extract', [\App\Http\Controllers\CitationMetadataController::class, 'extract']);

    // User preferences
    Route::get('/user/preferences', [UserPreferencesController::class, 'show']);
    Route::post('/user/preferences', [UserPreferencesController::class, 'update']);

    // Saved vibes
    Route::get('/vibes/mine', [VibesController::class, 'mine']);
    Route::post('/vibes', [VibesController::class, 'store']);
    // F11: constrain UUID params so a malformed id 404s (route miss) instead of
    // reaching the controller and 500ing on a Postgres uuid cast error.
    Route::patch('/vibes/{id}', [VibesController::class, 'update'])->whereUuid('id');
    Route::delete('/vibes/{id}', [VibesController::class, 'destroy'])->whereUuid('id');

    // Shelves — whereUuid('id') on the group constrains the {id} routes; the
    // {shelfKey} (shelf:uuid) and {book} routes are unaffected (F11).
    Route::prefix('shelves')->whereUuid('id')->group(function () {
        Route::get('/', [ShelfController::class, 'index']);
        Route::post('/', [ShelfController::class, 'store']);
        Route::patch('/{id}', [ShelfController::class, 'update']);
        Route::delete('/{id}', [ShelfController::class, 'destroy']);
        Route::post('/{id}/items', [ShelfController::class, 'addItem']);
        Route::delete('/{id}/items/{book}', [ShelfController::class, 'removeItem']);
        Route::post('/{shelfKey}/pins', [ShelfController::class, 'pin']);
        Route::delete('/{shelfKey}/pins/{book}', [ShelfController::class, 'unpin']);
        Route::get('/{id}/render', [ShelfController::class, 'render']);
        Route::get('/{id}/search', [ShelfController::class, 'search']);
        // "Make all books within this shelf public" (the caller's own books only).
        Route::post('/{id}/publish-books', [ShelfController::class, 'publishBooks'])->middleware('throttle:shelf-publish-books');
        // …and its mirror, "make all books within this shelf private" (same bucket: both are the bulk press).
        Route::post('/{id}/unpublish-books', [ShelfController::class, 'unpublishBooks'])->middleware('throttle:shelf-publish-books');
        // Own public shelf → global /a/{slug} archive page (slug set once).
        Route::get('/{id}/archive', [ShelfController::class, 'archiveStatus'])->middleware('throttle:shelf-archive');
        Route::post('/{id}/archive', [ShelfController::class, 'createArchive'])->middleware('throttle:shelf-archive');
        Route::put('/{id}/archive/page-settings', [ShelfController::class, 'updateArchivePageSettings'])->middleware('throttle:shelf-archive');
        // Shelves this shelf includes (docs/shelf-sources.md).
        Route::get('/{id}/sources', [\App\Http\Controllers\ShelfSourcesController::class, 'index'])->middleware('throttle:shelf-sources');
        Route::post('/{id}/sources', [\App\Http\Controllers\ShelfSourcesController::class, 'store'])->middleware('throttle:shelf-sources');
        Route::delete('/{id}/sources/{source}', [\App\Http\Controllers\ShelfSourcesController::class, 'destroy'])
            ->whereUuid('source')->middleware('throttle:shelf-sources');
    });

    // Likes — logged-in only; one per (book, user), rolled up to the root book
    Route::post('/books/{book}/like', [BookLikeController::class, 'like']);
    Route::delete('/books/{book}/like', [BookLikeController::class, 'unlike']);

    // Shelf likes — the same contract for shelves (and so archive / journal
    // pages, whose corpus is a shelf). Named limiter (own bucket).
    Route::post('/shelves/{id}/like', [\App\Http\Controllers\ShelfLikeController::class, 'like'])
        ->whereUuid('id')->middleware('throttle:shelf-likes');
    Route::delete('/shelves/{id}/like', [\App\Http\Controllers\ShelfLikeController::class, 'unlike'])
        ->whereUuid('id')->middleware('throttle:shelf-likes');

    // Creator reading stats (Stats overlay) — aggregates only, own books only
    Route::get('/creator/stats', [CreatorStatsController::class, 'index']);
    // Before {book}, or 'shelves' would be read as a book id.
    Route::get('/creator/stats/shelves', [CreatorStatsController::class, 'shelves']);
    Route::get('/creator/stats/{book}', [CreatorStatsController::class, 'show']);

    // Commoner score ("hectares tilled") — PRIVATE own-view only.
    Route::get('/me/commoner', [\App\Http\Controllers\CommonerController::class, 'me']);

    // Notifications (Notifications overlay) — RLS scopes rows to the recipient
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read', [NotificationController::class, 'markRead']);
    // Recipient controls: mute an actor who has notified you / unmute them.
    Route::middleware('throttle:notification-mute')->group(function () {
        Route::post('/notifications/mute', [NotificationController::class, 'mute']);
        Route::delete('/notifications/mute', [NotificationController::class, 'unmute']);
    });

    // Save the search dropdown's results as a private book on the caller's
    // "Search results" shelf (SearchResultsBook). NAMED limiter.
    Route::post('/search-results/book', [\App\Http\Controllers\SearchResultsBookController::class, 'store'])
        ->middleware('throttle:search-results-book');
});

// Public like count (+ requester's own liked state when authed) — no auth, throttled
Route::get('/books/{book}/likes', [BookLikeController::class, 'show'])
    ->middleware('throttle:60,1');

// Public shelf like count (+ requester's own liked state when authed)
Route::get('/public/shelves/{id}/likes', [\App\Http\Controllers\ShelfLikeController::class, 'show'])
    ->whereUuid('id')->middleware('throttle:shelf-likes');

// Public shelf endpoints — no auth, throttled
Route::prefix('public/shelves')->middleware('throttle:60,1')->whereUuid('id')->group(function () {
    Route::get('/{id}/render', [ShelfController::class, 'publicRender']);
    Route::get('/{id}/search', [ShelfController::class, 'publicSearch']);
});

// Public system shelf endpoints — no auth, throttled
Route::prefix('public/library')->middleware('throttle:60,1')->group(function () {
    Route::get('/{username}/render', [UserHomeServerController::class, 'publicRenderSorted']);
    Route::get('/{username}/search', [ShelfController::class, 'publicSystemSearch']);
});

// Public vibes gallery — no auth, throttled
Route::get('/vibes/public', [VibesController::class, 'publicIndex'])
    ->middleware('throttle:60,1');

// Archive panel (the top-right #archiveRef button on user/journal/archive
// pages) — no auth: audience is computed server-side (sanctum owner check),
// never taken from the client. {scopeId} may be a URL-encoded username.
// NAMED limiter: an export button polls /status every 2s for the length of a
// build, and a bare throttle:60,1 shares ONE per-user bucket with every other
// inline-throttled route — the poll 429'd against ordinary SPA traffic.
Route::prefix('archive-export')->middleware('throttle:archive-export')
    ->whereIn('scopeType', \App\Services\Export\ArchiveCorpusResolver::SCOPE_TYPES)
    ->group(function () {
        Route::get('/{scopeType}/{scopeId}/panel', [\App\Http\Controllers\ArchiveExportController::class, 'panel']);
        Route::get('/{scopeType}/{scopeId}/status', [\App\Http\Controllers\ArchiveExportController::class, 'status']);
        // The per-scope cache lock prevents duplicate builds and the digest
        // cache makes re-presses free, but the build is real CPU — throttle
        // harder than the reads.
        Route::post('/{scopeType}/{scopeId}/build', [\App\Http\Controllers\ArchiveExportController::class, 'build'])
            ->middleware('throttle:10,1,archive-export-build');
    });

// Source-panel reads (audio, translation, versions) — no auth (RLS decides what's
// visible). Their OWN named bucket: on the shared inline bucket, ordinary page traffic
// starved them (see AppServiceProvider 'source-panel-read').
Route::middleware('throttle:source-panel-read')->where(['book' => '[a-zA-Z0-9_-]+'])->group(function () {
    Route::get('/book-audio/{book}/status', [\App\Http\Controllers\BookAudioController::class, 'status']);
    Route::get('/book-audio/{book}/progress', [\App\Http\Controllers\BookAudioController::class, 'progress']);
    Route::get('/book-audio/{book}/manifest', [\App\Http\Controllers\BookAudioController::class, 'manifest']);
    Route::get('/book-audio/{book}/audiobook', [\App\Http\Controllers\BookAudioController::class, 'audiobookStatus']);
    // The translation stage chain for the live-progress overlay. MUST be
    // registered ABOVE /book-translation/{book} — route order is match order,
    // so below it the literal `map` would be captured as a book id.
    Route::get('/book-translation/map', [\App\Http\Controllers\BookTranslationController::class, 'map']);
    // What "Translate this book" should say — public so a guest sees "Log in to
    // translate"; a reader's own copy and progress are only in it when logged in.
    Route::get('/book-translation/{book}', [\App\Http\Controllers\BookTranslationController::class, 'status']);
    // The price, split off `status` because estimating reads the whole book and
    // the Translate section ships hidden until its status read lands. Two
    // segments, so `{book}` above can never shadow it.
    Route::get('/book-translation/{book}/estimate', [\App\Http\Controllers\BookTranslationController::class, 'estimate']);
    // Other visible editions of a work for the source panel's Versions rail:
    // its translation family (translated_from lineage) + other library
    // versions of the same canonical_source. Public; RLS trims the list.
    Route::get('/book-versions/{book}', [\App\Http\Controllers\BookVersionsController::class, 'index']);
});

// Packaging the .m4b: no throttle — the per-book cache lock prevents
// duplicate builds, the digest cache makes re-presses free, and the
// separate audio-package queue contains any flooding to this lane only.
// Still no auth: RLS decides visibility, and the artifact is lock-guarded.
Route::post('/book-audio/{book}/audiobook', [\App\Http\Controllers\BookAudioController::class, 'buildAudiobook'])
    ->where(['book' => '[a-zA-Z0-9_-]+']);

// Password reset routes (throttled to prevent abuse)
Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])
    ->middleware('throttle:5,1,password-forgot');
Route::post('/password/reset', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:5,1,password-reset');

// Email verification routes
Route::post('/email/resend', [AuthController::class, 'resendVerificationEmail'])
    ->middleware(['auth:sanctum', 'throttle:5,1,email-resend']);
Route::post('/email/change', [AuthController::class, 'changeEmail'])
    ->middleware(['auth:sanctum', 'throttle:5,1,email-change']);

Route::post('/auth/associate-content', [AuthController::class, 'associateContent'])->middleware('auth:sanctum');

// E2EE passkeys + vault (docs/e2ee.md) — unlock ceremony for encrypted books.
// Wrapped blobs only; the PRF output / keys never reach the server.
Route::middleware(['auth:sanctum', 'throttle:30,1'])->group(function () {
    Route::get('/passkeys', [PasskeyController::class, 'index']);
    Route::post('/passkeys/registration-options', [PasskeyController::class, 'registrationOptions']);
    Route::post('/passkeys/register', [PasskeyController::class, 'register']);
    Route::post('/passkeys/assertion-options', [PasskeyController::class, 'assertionOptions']);
    Route::post('/passkeys/assert', [PasskeyController::class, 'assert']);
    Route::post('/passkeys/{id}/vault-key', [PasskeyController::class, 'storeVaultKey'])->whereNumber('id');
    Route::patch('/passkeys/{id}', [PasskeyController::class, 'update'])->whereNumber('id');
    Route::delete('/passkeys/{id}', [PasskeyController::class, 'destroy'])->whereNumber('id');
    Route::get('/e2ee/vault', [E2eeVaultController::class, 'show']);
    Route::post('/e2ee/vault/recovery', [E2eeVaultController::class, 'rotateRecovery']);
});

Route::get('/auth/session-info', [AuthController::class, 'getSessionInfo']);

Route::post('/anonymous-session', [AuthController::class, 'createAnonymousSession']);
// Auth check (works for both authenticated and guest)
Route::get('/auth-check', [AuthController::class, 'checkAuth']);

Route::middleware(['author', 'throttle:120,1'])->group(function () {

    /* ----------------  Import batches (the import-queue widget)  ---------------- */
    // The aggregate poll rides the named import-progress limiter (own bucket —
    // it is polled every ~2.5s while imports run; see AppServiceProvider).
    Route::get('/my-imports', [\App\Http\Controllers\ImportBatchController::class, 'index'])
        ->withoutMiddleware('throttle:120,1')
        ->middleware('throttle:import-progress');
    // Mutations are rare clicks — the group's inline 120/min is fine.
    Route::post('/import-batches', [\App\Http\Controllers\ImportBatchController::class, 'store']);
    // Folder-drop pre-flight ("which of these notes are already in Hyperlit?").
    // Own named bucket: one drop = one call, but it must never 429 because the
    // SPA's ordinary traffic filled the group's shared inline bucket.
    Route::post('/import-batches/resolve', [\App\Http\Controllers\ImportBatchController::class, 'resolve'])
        ->withoutMiddleware('throttle:120,1')
        ->middleware('throttle:import-resolve');
    Route::post('/import-batches/{id}/notify', [\App\Http\Controllers\ImportBatchController::class, 'notify'])
        ->whereUuid('id');
    Route::post('/import-batches/{id}/dismiss', [\App\Http\Controllers\ImportBatchController::class, 'dismiss'])
        ->whereUuid('id');
    Route::patch('/import-batches/{id}/items/{book}', [\App\Http\Controllers\ImportBatchController::class, 'updateItem'])
        ->whereUuid('id')
        ->where('book', '[a-zA-Z0-9_-]+');

    /* ----------------  Integrity Report  ---------------- */
    Route::post('/integrity/report', [IntegrityReportController::class, 'report'])
        ->middleware('throttle:120,1');
    Route::post('/integrity/paste-glitch', [IntegrityReportController::class, 'pasteGlitchReport'])
        ->middleware('throttle:120,1');
    Route::post('/integrity/conversion-feedback', [IntegrityReportController::class, 'conversionFeedback'])
        ->middleware('throttle:10,1,conversion-feedback');
    // Auto-fired by the frontend when an import fails — a machine diagnostic, not a
    // user spamming a form. A tight 10/min meant a burst of failures (or a user
    // retrying) got 429'd ("Throttled — try again in a minute") on top of the failure
    // itself. 60/min still bounds abuse while letting the auto-report through.
    Route::post('/integrity/import-failure', [IntegrityReportController::class, 'importFailureReport'])
        ->middleware('throttle:60,1');
    Route::post('/integrity/claim-premium', [IntegrityReportController::class, 'claimPremium'])
        ->middleware(['auth:sanctum', 'throttle:5,1,claim-premium']);

    /* ----------------  Unified Sync Endpoint  ---------------- */
    // The editor's SAVE path gets its own NAMED bucket (rate-limiters review gate): in the
    // group's inline throttle:120,1 it shared one per-user counter with every chunk/library/
    // annotation read, so a reader moving between books could have their next edit 429'd
    // (caught by tests/e2e/specs/workflows/licenses.spec.js). Same ceiling, own counter.
    Route::post(
        '/db/unified-sync',
        [UnifiedSyncController::class, 'sync']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:unified-sync');

    /* ----------------  Homepage / library stats  ---------------- */
    Route::get(
        '/homepage/books',
        [HomePageServerController::class, 'getHomePageBooks']
    );

    Route::post(
        '/homepage/books/update',
        [HomePageServerController::class, 'updateHomePageBooks']
    );

    Route::post(
        '/library/{book}/update-stats',
        [DbLibraryController::class, 'updateBookStats']
    );

    Route::post(
        '/library/update-all-stats',
        [DbLibraryController::class, 'updateAllLibraryStats']
    );

    /* ----------------  Bulk-create  ---------------- */
    // Content WRITES ride their own NAMED bucket `content-write` (rate-limiters review gate).
    // In the group's inline throttle:120,1 they shared one per-user counter with every chunk/
    // library/annotation READ, so a user browsing while writing got 429 on the SAVE: the new
    // book's first content push (/db/nodes/upsert from NewBookTransition) 429'd in
    // nested-authoring-stress (2026-11-09) while licenses.spec hammered reads as the same user.
    Route::post(
        '/db/nodes/bulk-create',
        [DbNodeController::class, 'bulkCreate']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/hyperlights/bulk-create',
        [DbHyperlightController::class, 'bulkCreate']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/hypercites/bulk-create',
        [DbHyperciteController::class, 'bulkCreate']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    // Own NAMED bucket (rate-limiters review gate): the new-book create handshake. A 429 here
    // left the book with no library row on the server, and every later save 500'd.
    Route::post(
        '/db/library/bulk-create',
        [DbLibraryController::class, 'bulkCreate']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:book-create');

    /* ----------------  Upsert / targeted / delete  ---------------- */
    Route::post(
        '/db/nodes/upsert',
        [DbNodeController::class, 'upsert']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/nodes/targeted-upsert',
        [DbNodeController::class, 'targetedUpsert']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/hyperlights/upsert',
        [DbHyperlightController::class, 'upsert']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/hyperlights/delete',
        [DbHyperlightController::class, 'delete']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/hyperlights/hide',
        [DbHyperlightController::class, 'hide']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/hypercites/upsert',
        [DbHyperciteController::class, 'upsert']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    // Own NAMED bucket (rate-limiters review gate): in the group's inline throttle:120,1 it
    // shared one per-user counter with every chunk/library/annotation read, so a user editing
    // their library card (licence, citation) while moving between books got 429 on the SAVE —
    // caught by tests/e2e/specs/workflows/licenses.spec.js.
    Route::post(
        '/db/library/upsert',
        [DbLibraryController::class, 'upsert']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:library-upsert');

    /* ----------------  Source verification ([check source])  ---------------- */
    // Owner-gated in-controller (mirrors /db/library/upsert). Look a book's citation identity up
    // against canonicals + external APIs (lookup), then link + overwrite on confirmation (verify).
    Route::post('/library/{book}/source/lookup', [\App\Http\Controllers\SourceVerificationController::class, 'lookup']);
    Route::post('/library/{book}/source/verify', [\App\Http\Controllers\SourceVerificationController::class, 'verify']);
    Route::post('/library/{book}/source/reject', [\App\Http\Controllers\SourceVerificationController::class, 'reject']);
    // Undo a link ("this isn't the right source"): restores what verify overwrote; never re-offers that work.
    Route::post('/library/{book}/source/unlink', [\App\Http\Controllers\SourceVerificationController::class, 'unlink'])
        ->withoutMiddleware('throttle:120,1')->middleware('throttle:source-unlink');

    // Reference-level (bibliography) "Check source": lookup is read-only (any valid session) so the
    // button works for everyone; verify/reject are owner-gated writes (author confirms a picked
    // candidate or the existing auto match). refIds are authoryear slugs (no '/'), safe as path segs.
    Route::post('/library/{book}/reference/{refId}/source/lookup', [\App\Http\Controllers\ReferenceSourceVerificationController::class, 'lookup']);
    Route::post('/library/{book}/reference/{refId}/source/verify', [\App\Http\Controllers\ReferenceSourceVerificationController::class, 'verify']);
    Route::post('/library/{book}/reference/{refId}/source/reject', [\App\Http\Controllers\ReferenceSourceVerificationController::class, 'reject']);

    /* ----------------  Source Network Harvester ("Import Knowledge Network")  ---------------- */
    // Owner-gated: scan the book's bibliography, then fetch + convert every eligible open-access
    // cited work into its canonical's auto_version_book. estimate/trigger are owner-only (writes
    // happen via pgsql_admin in the job, so the controller check is the authorization boundary);
    // status/running are id-scoped polls. See app/Services/SourceHarvest/README.md.
    Route::post('/library/{book}/harvest/estimate', [\App\Http\Controllers\SourceHarvestController::class, 'estimate']);
    Route::post('/library/{book}/harvest/trigger', [\App\Http\Controllers\SourceHarvestController::class, 'trigger']);
    Route::get('/source-harvest/map', [\App\Http\Controllers\SourceHarvestController::class, 'map']);
    Route::get('/source-harvest/status/{harvestId}', [\App\Http\Controllers\SourceHarvestController::class, 'status']);
    Route::get('/source-harvest/running/{book}', [\App\Http\Controllers\SourceHarvestController::class, 'running']);
    Route::get('/source-harvest/latest/{book}', [\App\Http\Controllers\SourceHarvestController::class, 'latest']);
    Route::post('/source-harvest/{harvestId}/notify', [\App\Http\Controllers\SourceHarvestController::class, 'notify'])
        ->middleware('throttle:10,1,harvest-notify');
    Route::post('/source-harvest/{harvestId}/cancel', [\App\Http\Controllers\SourceHarvestController::class, 'cancel'])
        ->middleware('throttle:10,1,harvest-cancel');
    Route::post('/source-harvest/{harvestId}/finish', [\App\Http\Controllers\SourceHarvestController::class, 'finish'])
        ->middleware('throttle:10,1,harvest-finish');

    Route::post(
        '/db/library/update-timestamp',
        [DbLibraryController::class, 'updateTimestamp']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::post(
        '/db/library/set-slug',
        [DbLibraryController::class, 'setSlug']
    );

    Route::get(
        '/db/library/slug-info',
        [DbLibraryController::class, 'getSlugInfo']
    );

    Route::get(
        '/db/library/slug-check',
        [DbLibraryController::class, 'checkSlug']
    );

    // E2EE transition (docs/e2ee.md): mark a book encrypted (client re-uploads
    // ciphertext) or published (flags off; client re-uploads plaintext).
    Route::post(
        '/db/library/{book}/encryption',
        [DbLibraryController::class, 'setEncryption']
    )->where('book', '.*');

    Route::post(
        '/validate-book-id',
        [DbLibraryController::class, 'validateBookId']
    );

    Route::post(
        '/db/sync/beacon',
        [BeaconSyncController::class, 'handleSync']
    )->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    Route::delete('/books/{book}', [DbLibraryController::class, 'destroy'])->middleware('auth:sanctum');

    Route::get('/books/{book}/reconvert-info', [ImportController::class, 'reconvertInfo']);
    Route::post('/books/{book}/reconvert', [ImportController::class, 'reconvert']);

    // E2EE image blobs (docs/e2ee.md): list images + replace one image's bytes
    // (lock encrypts, publish decrypts). Owner-only + magic guard in-controller.
    // `throttle:blob-swap` REPLACES the group's shared 120/min bucket: the
    // swaps are one PUT per file, and an audiobook lock fires hundreds — on the
    // shared per-user bucket they starved against the tree pull/push and 429'd.
    Route::get('/books/{book}/images', [\App\Http\Controllers\BookImageController::class, 'index'])
        ->withoutMiddleware('throttle:120,1')->middleware('throttle:blob-swap');
    // Editor image upload (drop / toolbar insert): raw body, server mints the
    // filename. Same owner + HLENC1 magic guard as the PUT swap.
    Route::post('/books/{book}/images', [\App\Http\Controllers\BookImageController::class, 'store'])
        ->withoutMiddleware('throttle:120,1')->middleware('throttle:blob-swap');
    Route::put('/books/{book}/images/{filename}', [\App\Http\Controllers\BookImageController::class, 'update'])
        ->where('filename', '[a-zA-Z0-9\-_.]+\.(jpg|jpeg|png|gif|webp|svg)')
        ->withoutMiddleware('throttle:120,1')->middleware('throttle:blob-swap');

    // E2EE audio blobs (docs/audio.md §E2EE): list audio rows + replace one
    // file's bytes (lock encrypts, publish decrypts) — the book_images pattern.
    // Owner-only + HLENC1 magic guard in-controller.
    Route::get('/books/{book}/audio', [\App\Http\Controllers\BookAudioController::class, 'index'])
        ->withoutMiddleware('throttle:120,1')->middleware('throttle:blob-swap');
    Route::put('/books/{book}/audio/{filename}', [\App\Http\Controllers\BookAudioController::class, 'update'])
        ->where('filename', '[a-zA-Z0-9\-_.]+\.mp3')
        ->withoutMiddleware('throttle:120,1')->middleware('throttle:blob-swap');

    // {book} is greedy ('.+') so sub-book ids containing '/' (book_x/Fn1) route; the
    // strictly-constrained trailing {hyperciteId} anchors where the book id ends.
    //
    // withoutMiddleware('author'): this is a READ used by fetch-on-demand when an
    // anonymous reader deep-links to a #hypercite_ that was gate-filtered out of the
    // book's bulk sync (open a PUBLIC book, then paste its own hypercite link — the
    // marker never appeared because this 401'd in a fresh window with no anon_token).
    // The controller's find() already enforces visibility/ownership (public → anyone,
    // private → owner only, non-owner → 403), so RequireAuthor is redundant here and
    // its blanket 401 pre-empts the public-book allowance. Matches the public bulk
    // data endpoint (canAccessBookContent). Throttle from the group is retained.
    Route::get(
        '/db/hypercites/find/{book}/{hyperciteId}',
        [DbHyperciteController::class, 'find']
    )->where('book', '.+')->where('hyperciteId', 'hypercite_[A-Za-z0-9]+')
        ->withoutMiddleware('author');

    // Hyperlight mirror of the find route above (deep-link fetch-on-demand for a
    // #HL_ target gate-filtered out of the bulk sync) — same public-book allowance
    // rationale, controller enforces visibility + the private-sub-book pass.
    Route::get(
        '/db/hyperlights/find/{book}/{hyperlightId}',
        [DbHyperlightController::class, 'find']
    )->where('book', '.+')->where('hyperlightId', 'HL_[A-Za-z0-9]+')
        ->withoutMiddleware('author');

    Route::post('/db/footnotes/upsert', [DbFootnoteController::class, 'upsert'])->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');
    Route::post('/db/references/upsert', [DbReferencesController::class, 'upsertReferences'])->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    /* ----------------  Sub-Books  ---------------- */
    Route::post('/db/sub-books/create', [SubBookController::class, 'create'])->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');
    Route::post('/db/sub-books/migrate-existing', [SubBookController::class, 'migrateExisting'])->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');
    // Per-highlight privacy: flip a hyperlight's annotation sub-book visibility
    // (highlight-creator-only; see SubBookController::setVisibility).
    Route::post('/db/sub-books/visibility', [SubBookController::class, 'setVisibility'])->withoutMiddleware('throttle:120,1')->middleware('throttle:content-write');

    /* ----------------  Node History / Version Control  ---------------- */
    // Get all versions of a specific node
    Route::get(
        '/nodes/{book}/{nodeId}/history',
        [NodeHistoryController::class, 'getNodeHistory']
    );

    // Get node as it was at a specific timestamp
    Route::get(
        '/nodes/{book}/{nodeId}/at/{timestamp}',
        [NodeHistoryController::class, 'getNodeAtTimestamp']
    )->where('timestamp', '.*'); // Allow slashes in timestamp

    // Get entire book state at a specific timestamp
    Route::get(
        '/books/{book}/at/{timestamp}',
        [NodeHistoryController::class, 'getBookAtTimestamp']
    )->where('timestamp', '.*');

    // Get recent changes for undo UI
    Route::get(
        '/books/{book}/changes',
        [NodeHistoryController::class, 'getRecentChanges']
    );

    // Restore a single node to a historical version
    Route::post(
        '/nodes/{book}/{nodeId}/restore',
        [NodeHistoryController::class, 'restoreNodeVersion']
    );

    // Restore entire book to a point in time
    Route::post(
        '/books/{book}/restore',
        [NodeHistoryController::class, 'restoreBookToTimestamp']
    );


    /* ----------------  Scraper  ---------------- */
    Route::post('/scrape/novel/chapters', [ScrapeController::class, 'novelChapters']);
    Route::post('/scrape/novel/chapter', [ScrapeController::class, 'novelChapter']);
});

// Suggested-edit verdict (accept/reject/like) — book-owner only. OUTSIDE the
// author group on purpose: its bare group throttle would be a NEW unprefixed
// inline throttle on this route (CLAUDE.md rate-limiter gate) — a scoped
// three-arg bucket instead.
Route::post(
    '/db/hyperlights/suggestion/resolve',
    [\App\Http\Controllers\DbHyperlightController::class, 'resolveSuggestion']
)->middleware(['author', 'throttle:60,1,suggestion-resolve']);

// Conversion test routes (admin-only)
Route::middleware(['auth:sanctum', 'admin'])->group(function () {
    Route::post('/conversion-tests/run', [\App\Http\Controllers\ConversionTestController::class, 'runTests'])
        ->middleware('throttle:5,1,conversion-tests-run');
    Route::post('/conversion-tests/add-fixture', [\App\Http\Controllers\ConversionTestController::class, 'addFixture'])
        ->middleware('throttle:5,1,conversion-tests-add');
    Route::post('/conversion-tests/upload-fixture', [\App\Http\Controllers\ConversionTestController::class, 'uploadFixture'])
        ->middleware('throttle:5,1,conversion-tests-upload');

    // Maintainer triage APIs, one group per page (/maintainer/conversion,
    // /maintainer/jobs). Same shape as the web routes so the two namespaces
    // stay legible together.

    // Conversion triage: the bad-conversion queue, the original source file
    // for the side-by-side view, the dev case bundle, and flag resolution.
    Route::get('/maintainer/conversion/flags', [\App\Http\Controllers\MaintainerController::class, 'flags']);
    Route::post('/maintainer/conversion/flags/{book}/resolve', [\App\Http\Controllers\MaintainerController::class, 'resolve'])
        ->where('book', '[A-Za-z0-9_-]+');
    Route::post('/maintainer/conversion/flags/{book}/retract', [\App\Http\Controllers\MaintainerController::class, 'retract'])
        ->where('book', '[A-Za-z0-9_-]+');
    Route::post('/maintainer/conversion/flags/{book}/note', [\App\Http\Controllers\MaintainerController::class, 'note'])
        ->where('book', '[A-Za-z0-9_-]+');
    Route::get('/maintainer/conversion/original/{book}', [\App\Http\Controllers\MaintainerController::class, 'original'])
        ->where('book', '[A-Za-z0-9_-]+');
    Route::get('/maintainer/conversion/export/{book}', [\App\Http\Controllers\MaintainerController::class, 'export'])
        ->where('book', '[A-Za-z0-9_-]+')
        ->middleware('throttle:10,1,maintainer-export');
    Route::post('/maintainer/conversion/export/{book}', [\App\Http\Controllers\MaintainerController::class, 'exportStart'])
        ->where('book', '[A-Za-z0-9_-]+')
        ->middleware('throttle:10,1,maintainer-export-start');
    Route::get('/maintainer/conversion/export/{book}/status', [\App\Http\Controllers\MaintainerController::class, 'exportStatus'])
        ->where('book', '[A-Za-z0-9_-]+')
        ->middleware('throttle:120,1,maintainer-export-status');
    Route::post('/maintainer/conversion/golden/{book}', [\App\Http\Controllers\MaintainerController::class, 'approveGolden'])
        ->where('book', '[A-Za-z0-9_-]+')
        ->middleware('throttle:10,1,maintainer-golden');

    // Job-failure triage: failures grouped by what actually broke, queue
    // depth, and the per-group actions (retry / forget / case bundle).
    Route::get('/maintainer/jobs/failures', [\App\Http\Controllers\Maintainer\JobsController::class, 'failures']);
    Route::post('/maintainer/jobs/seen', [\App\Http\Controllers\Maintainer\JobsController::class, 'markSeen']);
    Route::post('/maintainer/jobs/{key}/retry', [\App\Http\Controllers\Maintainer\JobsController::class, 'retry'])
        ->where('key', '[a-f0-9]{12}');
    Route::delete('/maintainer/jobs/{key}', [\App\Http\Controllers\Maintainer\JobsController::class, 'forget'])
        ->where('key', '[a-f0-9]{12}');
    Route::get('/maintainer/jobs/{key}/export', [\App\Http\Controllers\Maintainer\JobsController::class, 'export'])
        ->where('key', '[a-f0-9]{12}')
        ->middleware('throttle:10,1,maintainer-jobs-export');

    // Site-wide reading analytics (/maintainer/stats): corpus totals, the
    // daily series, and the most-read books. Aggregates only.
    Route::get('/maintainer/stats/summary', [\App\Http\Controllers\Maintainer\StatsController::class, 'summary']);
    Route::get('/maintainer/stats/daily', [\App\Http\Controllers\Maintainer\StatsController::class, 'daily']);
    Route::get('/maintainer/stats/top-books', [\App\Http\Controllers\Maintainer\StatsController::class, 'topBooks']);
    Route::get('/maintainer/stats/top-shelves', [\App\Http\Controllers\Maintainer\StatsController::class, 'topShelves']);
    Route::get('/maintainer/stats/top-downloads', [\App\Http\Controllers\Maintainer\StatsController::class, 'topDownloads']);

    // Storage analysis: the latest snapshot, the per-category drill-down, and a
    // manual rescan (throttled — it walks ~70k files).
    Route::get('/maintainer/storage/summary', [\App\Http\Controllers\Maintainer\StorageController::class, 'summary']);
    Route::get('/maintainer/storage/detail/{category}', [\App\Http\Controllers\Maintainer\StorageController::class, 'detail'])
        ->where('category', '[a-z_]+');
    // What a node's bytes are made of (content vs embeddings vs search vectors).
    Route::get('/maintainer/storage/composition', [\App\Http\Controllers\Maintainer\StorageController::class, 'composition']);
    // Footprint per user — the groundwork for quotas.
    Route::get('/maintainer/storage/users', [\App\Http\Controllers\Maintainer\StorageController::class, 'users']);
    // Deleted books that still hold content — invisible to the orphan sweep.
    Route::get('/maintainer/storage/deleted-content', [\App\Http\Controllers\Maintainer\StorageController::class, 'deletedContent']);
    // Orphaned files get their own list, not a flag inside the category views.
    Route::get('/maintainer/storage/orphans', [\App\Http\Controllers\Maintainer\StorageController::class, 'orphans']);
    // Second level: which BOOKS fill one table / one file type.
    Route::get('/maintainer/storage/table/{table}', [\App\Http\Controllers\Maintainer\StorageController::class, 'table'])
        ->where('table', '[a-z0-9_]+')
        ->middleware('throttle:20,1');   // measures live (full table scan)
    Route::get('/maintainer/storage/type/{category}/{subtype}', [\App\Http\Controllers\Maintainer\StorageController::class, 'type'])
        ->where(['category' => '[a-z_]+', 'subtype' => '[A-Za-z0-9_.-]+']);
    Route::post('/maintainer/storage/rescan', [\App\Http\Controllers\Maintainer\StorageController::class, 'rescan'])
        ->middleware('throttle:6,1');
    // The whole snapshot as a JSON file, for analysis off the box.
    Route::get('/maintainer/storage/export', [\App\Http\Controllers\Maintainer\StorageController::class, 'export'])
        ->middleware('throttle:10,1,maintainer-storage-export');

    // Journal import console. `journals` is the picker (registry + per-journal article counts);
    // `articles` is one journal's works with every imported LANE nested under each — the
    // canonical_source_id join, not the pointer join, so PDF and HTML siblings both appear.
    Route::get('/maintainer/journal-import/journals', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'journals']);
    Route::get('/maintainer/journal-import/{slug}/articles', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'articles'])
        ->where('slug', '[a-z0-9-]+');
    // Lightweight drain poll: how many of this journal's queued conversion jobs
    // (a reconvert_all fan-out) are still waiting on the import worker.
    Route::get('/maintainer/journal-import/{slug}/reconvert-backlog', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'reconvertBacklog'])
        ->where('slug', '[a-z0-9-]+');
    // After the drain: which books the last reconvert_all did NOT reconvert, and why.
    Route::get('/maintainer/journal-import/{slug}/reconvert-outcome', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'reconvertOutcome'])
        ->where('slug', '[a-z0-9-]+');
    // Conversion lint: every lane ranked by structural defects in its stored nodes, plus the
    // before/after against a snapshot taken ahead of a reconvert. Computed across several
    // requests when cold (see ConversionLintReport), so the page polls it.
    Route::get('/maintainer/journal-import/{slug}/lint', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'lint'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/journal-import/{slug}/lint/snapshot', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'lintSnapshot'])
        ->where('slug', '[a-z0-9-]+');
    Route::delete('/maintainer/journal-import/{slug}/lint/snapshot', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'lintSnapshotDelete'])
        ->where('slug', '[a-z0-9-]+');
    // A human's verdict on a finding (real / false alarm / withdrawn), and the download that
    // carries the confirmed ones to a dev machine: one example bundle per kind of problem.
    Route::post('/maintainer/journal-import/{slug}/lint/review', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'lintReview'])
        ->where('slug', '[a-z0-9-]+');
    Route::get('/maintainer/journal-import/{slug}/lint/cases', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'lintCases'])
        ->where('slug', '[a-z0-9-]+')
        ->middleware('throttle:60,1,maintainer-lint-cases');
    // Choose which imported lane is THE version (pointer + listing + shelf membership).
    // Article-scoped actions (import a lane / reconvert it from the stored page / re-fetch it) +
    // their status poll. Queued: see JournalImportActionJob.
    Route::get('/maintainer/journal-import/runs/{id}', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'runStatus'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/journal-import/{slug}/run', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'run'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/journal-import/resolve/{book}', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'resolveFlags'])
        ->where('book', '[A-Za-z0-9_-]+');
    Route::post('/maintainer/journal-import/promote/{book}', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'promote'])
        ->where('book', '[A-Za-z0-9_-]+');
    // Vouch for a journal: certified journals are the ones the homepage links out to.
    // Synchronous like promote/resolve — it writes one column, so it must not take the
    // journal's in-flight run lock and stall behind an import.
    Route::post('/maintainer/journal-import/{slug}/certify', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'certify'])
        ->where('slug', '[a-z0-9-]+');
    // The short name the public hero shows instead of OpenAlex's full registered title
    // (which can be a sentence). Same shape as certify: one column, synchronous, no run lock.
    Route::post('/maintainer/journal-import/{slug}/hero-name', [\App\Http\Controllers\Maintainer\JournalImportController::class, 'heroName'])
        ->where('slug', '[a-z0-9-]+');

    // Shelf-import console: journal-import's assessment workflow over any public shelf.
    // Everything SCOPE-keyed has a shelf twin here — the picker, `articles`, `run`, the drain
    // poll and the conversion lint — served by the same shared traits as the journal routes
    // above (App\Services\Conversion\ImportConsoleScope). promote / resolve / runStatus are
    // book- or run-keyed, so the page keeps calling the journal-import routes for those.
    Route::get('/maintainer/shelf-import/shelves', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'shelves']);
    Route::get('/maintainer/shelf-import/{id}/articles', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'articles'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/shelf-import/{id}/run', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'run'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/shelf-import/{id}/reconvert-backlog', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'reconvertBacklog'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/shelf-import/{id}/reconvert-outcome', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'reconvertOutcome'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/shelf-import/{id}/lint', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'lint'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/shelf-import/{id}/lint/snapshot', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'lintSnapshot'])
        ->where('id', '[0-9a-f-]{36}');
    Route::delete('/maintainer/shelf-import/{id}/lint/snapshot', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'lintSnapshotDelete'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/shelf-import/{id}/lint/review', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'lintReview'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/shelf-import/{id}/lint/cases', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'lintCases'])
        ->where('id', '[0-9a-f-]{36}')
        ->middleware('throttle:60,1,maintainer-shelf-lint-cases');
    // Archive page record (archive_sources): give this shelf a public /a/{slug}
    // page — slug + display name + hand-written about copy + the certified ★.
    // Synchronous one-row writes, following the journal certify precedent.
    Route::get('/maintainer/shelf-import/{id}/archive', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'archive'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/shelf-import/{id}/archive', [\App\Http\Controllers\Maintainer\ShelfImportController::class, 'saveArchive'])
        ->where('id', '[0-9a-f-]{36}');

    // Hypercite console. `journals` is the picker (journal registry + public shelves);
    // `candidates` is one scope's detected hypercite candidates (flat — the page groups by
    // citing book); `detect` walks the scope's citation graph on the queue; approve/reject act
    // on one candidate (approve mints the real hypercite, synchronously); `most-cited`
    // aggregates what the scope's books cite so `import-source` can pull the big external OA
    // works into the library. Shelf routes register BEFORE the {slug} routes — "shelf" itself
    // matches the slug pattern.
    // Ambiguous-citation review queue (see Maintainer\CitationConsoleController): `pending`
    // lists the converter's open which-entry-did-this-year-mean questions grouped by book;
    // `resolve` records the human answer and patches the stored nodes immediately.
    Route::get('/maintainer/citations/ambiguous', [\App\Http\Controllers\Maintainer\CitationConsoleController::class, 'pending']);
    Route::post('/maintainer/citations/ambiguous/{id}/resolve', [\App\Http\Controllers\Maintainer\CitationConsoleController::class, 'resolve'])
        ->where('id', '[0-9a-f-]{36}');

    // Citation-study workbench (see Maintainer\StudyConsoleController): the human
    // adjudicates the AI citation review; `apply` folds labels into ground_truth.json.
    Route::get('/maintainer/study/books', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'books']);
    Route::get('/maintainer/study/books/{slug}', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'claims'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::post('/maintainer/study/books/{slug}/adjudicate', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'adjudicate'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::post('/maintainer/study/books/{slug}/retract', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'retract'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    // The quotes backing a verdict, editable WITHOUT re-making the verdict —
    // the only way to backfill evidence onto adjudications recorded before the
    // field existed, since the workbench's other mutation is a destructive Undo.
    Route::post('/maintainer/study/books/{slug}/evidence', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'evidence'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    // "Is the URL we found the right one?" — answered beside the URL, onto an existing verdict.
    Route::post('/maintainer/study/books/{slug}/source-match', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'sourceMatch'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::post('/maintainer/study/books/{slug}/apply', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'apply'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::get('/maintainer/study/pdf-search/{slug}', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'pdfSearch'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::get('/maintainer/study/render/{slug}', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'render'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    // The RESOLVED SOURCE's stored text — what our extraction actually kept from the cited URL,
    // as opposed to the handful of passages the verifier was shown.
    Route::get('/maintainer/study/source/{book}', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'sourceRender'])
        ->where('book', '[A-Za-z0-9_\-\/.]+');
    // A human's judgement of that extraction — the evidence behind "which hosts does our
    // extractor fail on". Read back with `php artisan citation:extraction-flags`.
    Route::post('/maintainer/study/flag-extraction', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'flagExtraction']);
    Route::get('/maintainer/study/node-search/{slug}', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'nodeSearch'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::post('/maintainer/study/books/{slug}/flag-conversion', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'flagConversion'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    // "Re-run this citation": queues citation:study:rerun's engine for one gt_id/refId;
    // the status endpoint is what the workbench polls until the patched run lands.
    Route::post('/maintainer/study/books/{slug}/rerun', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'rerun'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::get('/maintainer/study/books/{slug}/rerun-status', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'rerunStatus'])
        ->where('slug', '[a-zA-Z0-9_-]+');
    Route::get('/maintainer/study/check-link', [\App\Http\Controllers\Maintainer\StudyConsoleController::class, 'checkLink'])
        ->middleware('throttle:30,1');

    Route::get('/maintainer/hypercites/journals', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'journals']);
    Route::get('/maintainer/hypercites/runs/{id}', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'runStatus'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/candidates/{id}/approve', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'approve'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/candidates/{id}/reject', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'reject'])
        ->where('id', '[0-9a-f-]{36}');
    // Re-run today's matcher on ONE citation, in place — no collection re-scan.
    Route::post('/maintainer/hypercites/candidates/{id}/redetect', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'redetect'])
        ->where('id', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1,hypercite-redetect');
    // The candidate as an offline-replayable case file (`hypercite:import-cases`).
    Route::get('/maintainer/hypercites/candidates/{id}/case', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'caseDownload'])
        ->where('id', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1,hypercite-case');
    Route::post('/maintainer/hypercites/candidates/{id}/revert', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'revert'])
        ->where('id', '[0-9a-f-]{36}');
    // Not a verdict — moves which of the quote's occurrences in the cited work
    // the hypercite will land on, before it is minted.
    Route::post('/maintainer/hypercites/candidates/{id}/occurrence', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'chooseOccurrence'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/hypercites/shelf/{id}/candidates', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfCandidates'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/shelf/{id}/detect', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfDetect'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/shelf/{id}/batch-approve', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfBatchApprove'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/hypercites/shelf/{id}/most-cited', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfMostCited'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/shelf/{id}/import-source', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfImportSource'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/shelf/{id}/verify-source', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfVerifySource'])
        ->where('id', '[0-9a-f-]{36}');
    Route::post('/maintainer/hypercites/shelf/{id}/import-cited-bulk', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'shelfImportCitedBulk'])
        ->where('id', '[0-9a-f-]{36}');
    Route::get('/maintainer/hypercites/{slug}/candidates', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'candidates'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/hypercites/{slug}/detect', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'detect'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/hypercites/{slug}/batch-approve', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'batchApprove'])
        ->where('slug', '[a-z0-9-]+');
    Route::get('/maintainer/hypercites/{slug}/most-cited', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'mostCited'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/hypercites/{slug}/import-source', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'importSource'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/hypercites/{slug}/verify-source', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'verifySource'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('/maintainer/hypercites/{slug}/import-cited-bulk', [\App\Http\Controllers\Maintainer\HyperciteConsoleController::class, 'importCitedBulk'])
        ->where('slug', '[a-z0-9-]+');
});

// ── Shelf-owner workbench ───────────────────────────────────────────────────
// The workbench tools a shelf's OWNER may run on their own public shelf — today
// just hypercites (/a/{slug}/hypercites). Deliberately NOT under /api/maintainer:
// that prefix is admin-only by a route-table gate (MaintainerRoutesAdminOnlyTest),
// and this must never be reachable by loosening it. `shelf.owner` resolves and
// authorises the shelf (404 otherwise); the controller reuses the operator
// console's actions under a WorkbenchActor that bounds every read to the shelf
// and every write to the owner's own citing books. No auto-approve, no bulk import.
Route::middleware(['auth:sanctum', 'shelf.owner', 'throttle:shelf-workbench'])
    ->prefix('shelf-workbench/{shelf}/hypercites')
    ->where(['shelf' => '[0-9a-f-]{36}', 'id' => '[0-9a-f-]{36}'])
    ->controller(\App\Http\Controllers\ShelfWorkbench\HyperciteController::class)
    ->group(function () {
        Route::get('/candidates', 'ownerCandidates');
        Route::post('/detect', 'ownerDetect');
        Route::get('/runs/{id}', 'ownerRunStatus');
        Route::post('/candidates/{id}/approve', 'ownerApprove');
        Route::post('/candidates/{id}/reject', 'ownerReject');
        Route::post('/candidates/{id}/revert', 'ownerRevert');
        Route::post('/candidates/{id}/occurrence', 'ownerOccurrence');
        Route::post('/batch-approve', 'ownerBatchApprove');
        Route::get('/most-cited', 'ownerMostCited');
        Route::post('/import-source', 'ownerImportSource');
        Route::post('/verify-source', 'ownerVerifySource');
    });

// Snapshots endpoint — outside author middleware so public book readers can see version history
Route::get('/books/{book}/snapshots', [NodeHistoryController::class, 'getSnapshots']);

// Docuverse graph data (?layers=…&focus={bookId} for one book's connected
// component) — outside author middleware (guests see the public docuverse);
// RLS on the default connection scopes rows to the caller.
Route::get('/docuverse/data', [\App\Http\Controllers\DocuverseController::class, 'data'])
    ->middleware('throttle:30,1');

// Chain resolution for SPA cross-book navigation (level 3+ sub-books)
Route::get('resolve-chain/{book}/{rest}', [\App\Http\Controllers\TextController::class, 'resolveChainApi'])
    ->where(['book' => '[A-Za-z0-9_-]+', 'rest' => '[0-9]+/.+'])
    ->name('api.resolve-chain');

// API routes for transferring data from database to IndexedDB
Route::prefix('database-to-indexeddb')->group(function () {
    // Sub-book routes ({subId} allows slashes for nested IDs like "2/HL_123/HL_456")
    // Must be defined before the single-segment routes to avoid {bookId} swallowing the slash.
    Route::get('books/{parentBook}/{subId}/data', [DatabaseToIndexedDBController::class, 'getSubBookData'])
        ->where('subId', '.+')
        ->name('api.database-to-indexeddb.sub-book-data');
    Route::get('books/{parentBook}/{subId}/initial', [DatabaseToIndexedDBController::class, 'getSubBookInitialChunk'])
        ->where('subId', '.+')
        ->name('api.database-to-indexeddb.sub-book-initial');
    // Sub-book library: a sub-book id ("parentBook/subId") can't go in the single-segment
    // {bookId}/library route (the "/" 404s), so the per-load freshness check 404'd for every
    // footnote/hyperlight sub-book. Split form mirrors the data/initial sub-book routes above.
    Route::get('books/{parentBook}/{subId}/library', [DatabaseToIndexedDBController::class, 'getSubBookLibrary'])
        ->where('subId', '.+')
        ->name('api.database-to-indexeddb.sub-book-library');
    // Sub-book annotations: same slash problem as /library above. The per-load
    // freshness check bumps annotations_updated_at on the sub-book's library row,
    // then syncAnnotationsOnly fetches /annotations — which 404'd for every nested
    // sub-book because only the single-segment {bookId}/annotations route existed.
    Route::get('books/{parentBook}/{subId}/annotations', [DatabaseToIndexedDBController::class, 'getSubBookAnnotations'])
        ->where('subId', '.+')
        ->name('api.database-to-indexeddb.sub-book-annotations');

    // Headings (lightweight TOC data when not fully loaded)
    Route::get('books/{bookId}/headings', [DatabaseToIndexedDBController::class, 'getBookHeadings'])
        ->name('api.database-to-indexeddb.book-headings');

    // Batched data download (chunk_id range)
    Route::get('books/{bookId}/data/batch', [DatabaseToIndexedDBController::class, 'getBookDataBatch'])
        ->middleware(\App\Http\Middleware\AddServerTiming::class)
        ->name('api.database-to-indexeddb.book-data-batch');

    // Chunked lazy loading: initial chunk + manifest
    Route::get('books/{bookId}/initial', [DatabaseToIndexedDBController::class, 'getInitialChunk'])
        ->middleware(\App\Http\Middleware\AddServerTiming::class)
        ->name('api.database-to-indexeddb.book-initial');

    // Chunked lazy loading: fetch a single chunk on demand
    Route::get('books/{bookId}/chunk/{chunkId}', [DatabaseToIndexedDBController::class, 'getSingleChunk'])
        // chunk_id can be a decimal (fractional indexing), e.g. 4.5 — allow an optional
        // fractional part. Still matches plain integers and still 404s non-numeric ids.
        ->where('chunkId', '[0-9]+(\.[0-9]+)?')
        ->name('api.database-to-indexeddb.book-chunk');

    // Reading position (bookmark) endpoints
    Route::post('books/{bookId}/reading-position', [DatabaseToIndexedDBController::class, 'saveReadingPosition'])
        ->name('api.database-to-indexeddb.save-reading-position');
    Route::get('books/{bookId}/reading-position', [DatabaseToIndexedDBController::class, 'getReadingPosition'])
        ->name('api.database-to-indexeddb.get-reading-position');

    // Reading-depth telemetry (views + chunks-on-screen). Lives in this group
    // because the whole prefix is CSRF-exempt — the client flushes via
    // sendBeacon. Named limiter: inline throttle:X,1 shares one bucket.
    Route::post('books/{bookId}/read-telemetry', [ReadingTelemetryController::class, 'record'])
        ->middleware('throttle:reading-telemetry')
        ->name('api.database-to-indexeddb.read-telemetry');

    // Page views for the non-reader surfaces (home). Sits beside the reading
    // telemetry above for the same two reasons: the prefix is CSRF-exempt, and
    // it shares that named limiter's bucket — both are anonymous-writable
    // telemetry from the same client.
    Route::post('page-view', [\App\Http\Controllers\PageViewController::class, 'record'])
        ->middleware('throttle:reading-telemetry')
        ->name('api.database-to-indexeddb.page-view');

    // Downloads of the book exports the browser builds itself (md/docx/epub —
    // the server never sees those bytes). Server-served formats are counted
    // at their own routes. Own named limiter: an export press is rare, and it
    // must not share the telemetry bucket a reader's beacons fill.
    Route::post('download', [\App\Http\Controllers\DownloadTelemetryController::class, 'record'])
        ->middleware('throttle:download-telemetry')
        ->name('api.database-to-indexeddb.download');

    // Get full book data for IndexedDB import
    Route::get('books/{bookId}/data', [DatabaseToIndexedDBController::class, 'getBookData'])
        ->name('api.database-to-indexeddb.book-data');

    // Get just annotations (hyperlights + hypercites) for a book
    Route::get('books/{bookId}/annotations', [DatabaseToIndexedDBController::class, 'getBookAnnotations'])
        ->name('api.database-to-indexeddb.book-annotations');

    // Get just library data for a specific book
    Route::get('books/{bookId}/library', [DatabaseToIndexedDBController::class, 'getBookLibrary'])
        ->name('api.database-to-indexeddb.book-library');
});
