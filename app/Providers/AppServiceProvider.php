<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;
use App\Services\DocumentImport\ValidationService;
use App\Services\DocumentImport\SanitizationService;
use App\Services\DocumentImport\FileHelpers;
use App\Services\DocumentImport\Processors\MarkdownProcessor;
use App\Services\DocumentImport\Processors\HtmlProcessor;
use App\Services\DocumentImport\Processors\EpubProcessor;
use App\Services\DocumentImport\Processors\ZipProcessor;
use App\Services\DocumentImport\Processors\DocxProcessor;
use App\Services\SourceImport\ImportOrchestrator;
use App\Services\SourceImport\Content\Ar5ivFetcher;
use App\Services\SourceImport\Content\GutenbergEpubFetcher;
use App\Services\SourceImport\Content\OpenAccessPdfFetcher;
use App\Services\SourceImport\Content\PlaywrightPdfFetcher;
use App\Services\SourceImport\Metadata\ArxivMetadataResolver;
use App\Services\SourceImport\Metadata\GutenbergMetadataResolver;
use App\Services\SourceImport\Metadata\OpenAlexMetadataResolver;
use App\Models\PgLibrary;
use App\Models\PgHyperlight;
use App\Models\PgHypercite;
use App\Policies\LibraryPolicy;
use App\Policies\HyperlightPolicy;
use App\Policies\HypercitePolicy;
use App\Auth\RlsUserProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // LlmService holds mutable per-review usage counters ($usageByModel /
        // $totalRequests). The citation-review pipeline splits its LLM-calling
        // phases into separate autowired collaborators; binding LlmService as a
        // singleton keeps them all sharing ONE instance, so getLlm()->getUsageStats()
        // (the appendix table + billReview credit charge) sees every request.
        // Without this, each phase gets its own instance and billing reads $0.
        $this->app->singleton(\App\Services\LlmService::class);

        // Same reason, same shape: BraveSearchService counts BILLABLE web-search
        // requests ($5/1k, charged like OCR pages). The requests are issued deep
        // in CitationScanBibliographyJob's wave 8 while the charge is assembled
        // later in CitationReviewCommand::billReview — with a fresh instance per
        // resolve, the billing read would be 0 and every web search would be on us.
        $this->app->singleton(\App\Services\BraveSearchService::class);

        // Third instance of the same pattern: WebTextAcquirer counts BILLABLE
        // browser escalations (a headless browser + residential proxy per
        // unreadable page). The escalations happen inside the bibliography
        // scan's fetch waves; the charge is assembled later in
        // CitationReviewCommand::billReview. Per-resolve instances would each
        // report 0 and every escalation would be on us.
        $this->app->singleton(\App\Services\WebContent\WebTextAcquirer::class);

        // Server-Timing collector: scoped (fresh per request) so one request's
        // spans can never leak into another's header. See app/Support/ServerTiming.php.
        $this->app->scoped(\App\Support\ServerTiming::class);

        // TTS provider seam — config-selected so a self-hosted Kokoro service
        // can swap in without touching GenerateBookAudioJob.
        $this->app->bind(\App\Services\Tts\TtsProviderInterface::class, function () {
            return match (config('services.tts.provider', 'deepinfra')) {
                default => new \App\Services\Tts\DeepInfraKokoroProvider,
            };
        });

        // Translation provider seam. The three arms are the three real deployment
        // shapes for a translation model (see config/services.php 'translation'):
        // a hosted general model, a local specialised one, and an endpoint you
        // run yourself. Which one answers is ONE env var, which is what keeps the
        // "rent a GPU / buy a Mac Studio?" decision out of the code.
        //
        // The registry and prompt builder are singletons: both are stateless and
        // the registry holds a large constant catalogue worth building once.
        $this->app->singleton(\App\Services\Translation\LanguageRegistry::class);
        $this->app->singleton(\App\Services\Translation\TranslationPrompt::class);

        $this->app->bind(\App\Services\Translation\TranslationProviderInterface::class, function ($app) {
            $registry = $app->make(\App\Services\Translation\LanguageRegistry::class);
            $prompt = $app->make(\App\Services\Translation\TranslationPrompt::class);

            return match (config('services.translation.provider', 'hosted')) {
                'ollama' => new \App\Services\Translation\Providers\OllamaProvider($registry, $prompt),
                'dedicated' => new \App\Services\Translation\Providers\DedicatedProvider($registry, $prompt),
                // HostedProvider takes LlmService (the SINGLETON — so its usage
                // counters feed billing and a BYO transport set by the caller is
                // honoured) rather than its own HTTP client.
                default => new \App\Services\Translation\Providers\HostedProvider(
                    $app->make(\App\Services\LlmService::class),
                    $registry,
                    $prompt,
                ),
            };
        });

        // Register DocumentImport services as singletons
        $this->app->singleton(ValidationService::class);
        $this->app->singleton(SanitizationService::class);
        $this->app->singleton(FileHelpers::class);
        $this->app->singleton(MarkdownProcessor::class);
        $this->app->singleton(HtmlProcessor::class);
        $this->app->singleton(EpubProcessor::class);
        $this->app->singleton(ZipProcessor::class);
        $this->app->singleton(DocxProcessor::class);

        // SourceImport — URL/identifier-based imports (arXiv URL, DOI, etc.).
        // Resolvers and fetchers are tagged so adding a new identifier type or
        // content source later only means tagging the new class.
        $this->app->tag([
            OpenAlexMetadataResolver::class,
            ArxivMetadataResolver::class,
            GutenbergMetadataResolver::class,
            \App\Services\SourceImport\Metadata\MarxistsMetadataResolver::class,
        ], 'source-import.resolvers');

        // Order matters: orchestrator iterates and falls through on failure.
        // arXiv fast-path first, then cheap PHP probe at metadata pdf_url, then
        // headless-browser fallback that can handle Cloudflare / JS-gated sites.
        $this->app->tag([
            Ar5ivFetcher::class,
            GutenbergEpubFetcher::class,
            \App\Services\SourceImport\Content\MarxistsWorkFetcher::class,
            OpenAccessPdfFetcher::class,
            PlaywrightPdfFetcher::class,
        ], 'source-import.fetchers');

        $this->app->singleton(ImportOrchestrator::class, function ($app) {
            return new ImportOrchestrator(
                $app->make(\App\Services\SourceImport\Identifier\IdentifierNormalizer::class),
                $app->make(\App\Services\SourceImport\CanonicalRegistry::class),
                $app->make(\App\Services\SourceImport\Policy\AccessPolicy::class),
                $app->tagged('source-import.resolvers'),
                $app->tagged('source-import.fetchers'),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every 401 from /mcp must name the protected-resource metadata
        // (`WWW-Authenticate: Bearer realm="mcp", resource_metadata=…`): it is the
        // ONLY trigger Claude's client acts on to start OAuth discovery, and on an
        // expired token it is what lets Claude refresh without asking the user.
        // laravel/mcp 1.x finds that route by the name `…protected-resource.nested`;
        // ours is `mcp.oauth.protected-resource` (routes/oauth.php), so say where it
        // is. Set here, not in the route file: a cached route table never runs it.
        \Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(
            fn (\Illuminate\Http\Request $request) => route('mcp.oauth.protected-resource', ['path' => $request->path()])
        );

        // RLS-aware token model: stock Sanctum resolves a bearer token's user
        // through the RLS-bound users table before app.current_user is set,
        // which 401s every token. See HyperlitPersonalAccessToken.
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(
            \App\Models\HyperlitPersonalAccessToken::class
        );

        // SEO hardening: absolute URLs (canonical, og:url, the cached sitemap) must
        // always be built on the canonical host, never the request host — one crawl
        // of www.hyperlit.io/sitemap.xml would otherwise poison the 1h sitemap cache
        // with www URLs. Production-only so http://hyperlit.test is untouched.
        if ($this->app->isProduction()) {
            \Illuminate\Support\Facades\URL::forceRootUrl(config('app.url'));
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // E2EE lock/publish byte-swaps (image + audio blobs): one PUT per FILE,
        // so an audiobook lock legitimately fires hundreds of owner-authed
        // requests in a minute. Inline `throttle:X,1` middlewares all share ONE
        // per-user bucket (the key is just sha1(user id)), so the swaps starved
        // against the tree pull/push and 429'd the lock — a NAMED limiter gets
        // its own bucket. (Registered HERE: RouteServiceProvider is vestigial —
        // not in bootstrap/providers.php — so nothing in it ever runs.)
        \Illuminate\Support\Facades\RateLimiter::for('blob-swap', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(600)
                ->by($request->user()?->id ?: $request->ip());
        });

        // Archive-export panel/status/build: each export button polls /status
        // every 2s while a build runs (two buttons = 60/min on their own), so
        // on the shared inline bucket the poll starved against normal traffic.
        \Illuminate\Support\Facades\RateLimiter::for('archive-export', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(180)
                ->by('archive-export|' . ($request->user()?->id ?: $request->ip()));
        });

        // Import status traffic (the /api/import-progress poll, its notify
        // opt-in, and the /api/my-imports aggregate) shares the same
        // shared-bucket failure mode as blob-swap: N concurrent import cards
        // polling every 2s starved the rest of the SPA's 120/min bucket and a
        // "Email me when done" click 429'd with a raw "Too Many Attempts."
        // in the card. Own bucket, generous ceiling.
        \Illuminate\Support\Facades\RateLimiter::for('import-progress', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(300)
                ->by($request->user()?->id ?: $request->ip());
        });

        // The folder-drop pre-flight (POST /api/import-batches/resolve): one
        // call per dropped folder, up to 300 lookups each. Own bucket so it is
        // neither starved by nor able to starve the SPA's shared one.
        \Illuminate\Support\Facades\RateLimiter::for('import-resolve', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(20)
                ->by('import-resolve|' . ($request->user()?->id ?: $request->ip()));
        });

        // Reading-depth telemetry beacons (own bucket for the same reason):
        // a reader flushes at most every 15s per book, so 30/min is generous
        // while still bounding hostile clients.
        \Illuminate\Support\Facades\RateLimiter::for('reading-telemetry', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                ->by($request->user()?->id ?: $request->ip());
        });

        // Client-built export download beacons (md/docx/epub). One per export
        // press; the server dedupes per person/book/format/day anyway.
        \Illuminate\Support\Facades\RateLimiter::for('download-telemetry', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(20)
                ->by('download-telemetry|' . ($request->user()?->id ?: $request->ip()));
        });

        // Account-deletion password gate. MUST be a named (route-scoped)
        // bucket: inline `throttle:5,1` shares its key with every other
        // inline-throttled route for the same user, so ordinary sync/telemetry
        // traffic filled it and the user's FIRST deletion POST 429'd (caught
        // by the account-deletion e2e). 5/min still blunts password guessing.
        \Illuminate\Support\Facades\RateLimiter::for('account-deletion', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(5)
                ->by('account-deletion|'.($request->user()?->id ?: $request->ip()));
        });

        // Shelf → archive page (availability check is debounced keystrokes,
        // the mint is one POST). Named so typing a slug can't fill the shared
        // inline bucket, and vice versa.
        // The shelf-owner workbench (/api/shelf-workbench): its own bucket, so the
        // review loop's reads and run polls (one every 2.5s) are not spent by — and
        // do not spend — the SPA's shared inline-throttle counter.
        \Illuminate\Support\Facades\RateLimiter::for('shelf-workbench', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('shelf-workbench|'.($request->user()?->id ?: $request->ip()));
        });

        // Including other shelves in a shelf (ShelfSourcesController): a few presses, and the
        // list the panel reads when it opens.
        \Illuminate\Support\Facades\RateLimiter::for('shelf-sources', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('shelf-sources|'.($request->user()?->id ?: $request->ip()));
        });
        \Illuminate\Support\Facades\RateLimiter::for('shelf-archive', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('shelf-archive|'.($request->user()?->id ?: $request->ip()));
        });

        // "Make all books within this shelf public / private" — one press
        // changes many books, in calls of at most
        // ShelfController::BULK_VISIBILITY_CHUNK that the client loops over
        // (a big shelf is dozens of calls, hence 60 not 10). Its own bucket,
        // so ordinary SPA traffic can't 429 the press mid-loop.
        \Illuminate\Support\Facades\RateLimiter::for('shelf-publish-books', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('shelf-publish-books|'.($request->user()?->id ?: $request->ip()));
        });

        // Shelf likes (like/unlike + the public count read) — own bucket, so
        // ordinary SPA traffic can't 429 a heart press.
        \Illuminate\Support\Facades\RateLimiter::for('shelf-likes', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('shelf-likes|'.($request->user()?->id ?: $request->ip()));
        });

        // API-token management (list/mint/revoke). Named for the same
        // shared-bucket reason as account-deletion; 10/min is plenty for a
        // settings panel and blunts token-mint spam.
        \Illuminate\Support\Facades\RateLimiter::for('api-tokens', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)
                ->by('api-tokens|'.($request->user()?->id ?: $request->ip()));
        });

        // Notification mute/unmute (the panel's per-row "Mute" + the settings
        // list's "Unmute"). Named so the shared inline bucket can't 429 a mute.
        \Illuminate\Support\Facades\RateLimiter::for('notification-mute', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                ->by('notification-mute|'.($request->user()?->id ?: $request->ip()));
        });

        // The editor's unified sync (POST /api/db/unified-sync) — its own bucket so page reads
        // can never starve a save.
        \Illuminate\Support\Facades\RateLimiter::for('unified-sync', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('unified-sync|'.($request->user()?->id ?: $request->ip()));
        });

        // New-book create handshake (POST /api/db/library/bulk-create) — ONE call per book
        // created, and the only thing that puts a new book's library row on the server. In the
        // shared throttle:120,1 bucket it 429'd whenever the same user's page reads had filled
        // the counter (nested-authoring-stress e2e beside licenses.spec, 2026-11-09).
        \Illuminate\Support\Facades\RateLimiter::for('book-create', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('book-create|'.($request->user()?->id ?: $request->ip()));
        });

        // "Save search results as a book" (POST /api/search-results/book) — each call writes a
        // whole book + up to ~100 node reads; a human presses it a few times a minute at most.
        \Illuminate\Support\Facades\RateLimiter::for('search-results-book', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(20)
                ->by('search-results-book|'.($request->user()?->id ?: $request->ip()));
        });

        // Content writes (node/annotation/footnote/sub-book upserts, the full-book push, the
        // unload beacon) — their OWN bucket, so page READS can't starve a save. Same 120/min
        // ceiling they had in the shared group bucket.
        \Illuminate\Support\Facades\RateLimiter::for('content-write', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('content-write|'.($request->user()?->id ?: $request->ip()));
        });

        // Library-card saves (POST /api/db/library/upsert) — the source panel's edit form and
        // the bulk library sync. Same ceiling as before, but its OWN bucket.
        \Illuminate\Support\Facades\RateLimiter::for('library-upsert', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('library-upsert|'.($request->user()?->id ?: $request->ip()));
        });

        // Undoing a source link (POST /api/library/{book}/source/unlink) — a deliberate, rare owner
        // action; its own bucket so ordinary SPA traffic can never 429 the first click.
        \Illuminate\Support\Facades\RateLimiter::for('source-unlink', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(20)
                ->by('source-unlink|'.($request->user()?->id ?: $request->ip()));
        });

        // Custom-licence book READS (picker list, usage count) — fired on every edit-form open.
        \Illuminate\Support\Facades\RateLimiter::for('license-books-read', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('license-books-read|'.($request->user()?->id ?: $request->ip()));
        });

        // Custom-licence book WRITES (mint / re-apply) — a settings-panel rate.
        \Illuminate\Support\Facades\RateLimiter::for('license-books', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                ->by('license-books|'.($request->user()?->id ?: $request->ip()));
        });

        // Public time-machine reads (/api/books/{book}/timemachine-data).
        \Illuminate\Support\Facades\RateLimiter::for('timemachine-read', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('timemachine-read|'.($request->user()?->id ?: $request->ip()));
        });

        // The source panel's own READS (book-audio status/progress/manifest/audiobook,
        // book-translation status/estimate/map, book-versions) — fired as a burst on
        // every panel open, plus progress polling. They used to share the bare
        // `throttle:120,1` bucket with every other inline-throttled route, so ordinary
        // page traffic 429'd the panel (translation status, caught by licenses.spec.js
        // after it moved onto the console-error gate, 2026-11-29).
        // One panel open is FOUR reads from this group (translation status + estimate,
        // versions, audio status), so the ceiling is 240 = 60 panel opens a minute.
        \Illuminate\Support\Facades\RateLimiter::for('source-panel-read', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(240)
                ->by('source-panel-read|'.($request->user()?->id ?: $request->ip()));
        });

        // Public licence-book lookup from the reader's source panel.
        \Illuminate\Support\Facades\RateLimiter::for('license-book-info', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('license-book-info|'.($request->user()?->id ?: $request->ip()));
        });

        // The MCP endpoint (/mcp, Streamable HTTP). An agent doing bulk work
        // (highlight sweeps, paginated reads) must not contend with the
        // user's own browser tab in the shared inline bucket — own bucket,
        // same ceiling as the SPA's sync lane.
        \Illuminate\Support\Facades\RateLimiter::for('mcp', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('mcp|'.($request->user()?->id ?: $request->ip()));
        });

        // OAuth endpoints for MCP connectors (routes/oauth.php). Four named
        // buckets per the named-limiter gate. authorize is the only one with
        // a session, so it keys user-else-IP; the stateless three key by IP.
        // NOTE oauth-token is per-IP and Anthropic's egress IPs are SHARED
        // across many claude.ai users — 60/min is ample at current scale, but
        // if prod logs show legitimate refresh traffic 429ing, raise it here
        // (keying by client_id instead is NOT an option: it's client-supplied,
        // i.e. attacker-chosen).
        \Illuminate\Support\Facades\RateLimiter::for('oauth-authorize', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                ->by('oauth-authorize|'.($request->user()?->id ?: $request->ip()));
        });
        \Illuminate\Support\Facades\RateLimiter::for('oauth-token', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('oauth-token|'.$request->ip());
        });
        \Illuminate\Support\Facades\RateLimiter::for('oauth-register', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)
                ->by('oauth-register|'.$request->ip());
        });
        \Illuminate\Support\Facades\RateLimiter::for('oauth-metadata', function ($request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                ->by('oauth-metadata|'.$request->ip());
        });

        // Register authorization policies
        Gate::policy(PgLibrary::class, LibraryPolicy::class);
        Gate::policy(PgHyperlight::class, HyperlightPolicy::class);
        Gate::policy(PgHypercite::class, HypercitePolicy::class);

        // Prevent destructive migration commands everywhere
        \Illuminate\Database\Console\Migrations\FreshCommand::prohibit();
        \Illuminate\Database\Console\Migrations\RefreshCommand::prohibit();
        \Illuminate\Database\Console\Migrations\ResetCommand::prohibit();

        // Register custom RLS-aware user provider for authentication
        // This uses a SECURITY DEFINER function to bypass RLS during login
        Auth::provider('rls-eloquent', function ($app, array $config) {
            return new RlsUserProvider($app['hash'], $config['model']);
        });

        // Inject user preferences into layout for synchronous frontend access
        View::composer('layout', function ($view) {
            $user = Auth::user();
            if ($user) {
                $view->with('userPreferences', $user->preferences ?? []);
            }
        });

        // Register custom session handler that bypasses RLS for session reads.
        // StartSession reads the session BEFORE SetDatabaseSessionContext sets
        // app.session_id, so a SECURITY DEFINER function is needed for the read.
        Session::extend('rls-database', function ($app) {
            $connection = $app['db']->connection(config('session.connection'));
            $table = config('session.table', 'sessions');
            $lifetime = config('session.lifetime');
            return new \App\Extensions\RlsSessionHandler($connection, $table, $lifetime, $app);
        });
    }
}
