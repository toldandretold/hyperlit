<!DOCTYPE html>
{{-- lang comes from the book's own library.language when it has one (see
     TextController::normalizeLang) — this was hardcoded "en", which told every
     crawler and screen reader that a German or Spanish work was English. --}}
{{-- `lang` is emitted ONLY when we actually know the language. It used to
     default to "en", which asserted English for ~10,000 of ~10,600 top-level
     books whose `library.language` is NULL (295k rows if you count annotation
     sub-books) — on no evidence. A WRONG lang is worse than none: it fights
     the browser's own content-based language detection (which is what decides
     whether a translation is offered) and misleads screen readers. "Know"
     means DECLARED (library.language — import metadata / the owner) or
     DETECTED (library.language_detected — BookLanguageDetector, confidence-
     floored, null over a guess); declared wins, and the detected value feeds
     THIS attribute only, never citation_language / inLanguage. Pages that
     genuinely ARE English app chrome declare it for themselves — see
     `@php($htmlLang = 'en')` at the top of home/user/journal/archive/
     reset-password. The reader declares only what it knows of the book. --}}
@php($langAttr = !empty($htmlLang) ? ' lang="' . e($htmlLang) . '"' : '')
<html{!! $langAttr !!}>
<head>
    <script>
        // Console banner
        console.log('%c\n██╗  ██╗██╗   ██╗██████╗ ███████╗██████╗ ██╗     ██╗████████╗\n██║  ██║╚██╗ ██╔╝██╔══██╗██╔════╝██╔══██╗██║     ██║╚══██╔══╝\n███████║ ╚████╔╝ ██████╔╝█████╗  ██████╔╝██║     ██║   ██║   \n██╔══██║  ╚██╔╝  ██╔═══╝ ██╔══╝  ██╔══██╗██║     ██║   ██║   \n██║  ██║   ██║   ██║     ███████╗██║  ██║███████╗██║   ██║   \n╚═╝  ╚═╝   ╚═╝   ╚═╝     ╚══════╝╚═╝  ╚═╝╚══════╝╚═╝   ╚═╝   \n', 'color: #3B82F6; font-family: monospace; line-height: 1;');
        console.log('%cRead, write and publish hypertext literature\n%cGitHub: %chttps://github.com/toldandretold/hyperlit', 'color: #6B7280; font-size: 11px', 'color: #6B7280; font-size: 11px', 'color: #3B82F6; font-size: 11px');
        console.log('%cVerbose logs: logger.enableVerbose()  ·  logger.disableVerbose()  ·  logger.isVerbose()', 'color: #6B7280; font-size: 11px');
    </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <script>
        // Kill iOS Safari's auto-zoom on focusing a text field with font-size
        // under 16px. iOS ignores maximum-scale for USER pinch gestures (since
        // iOS 10), so pinch-zoom accessibility (WCAG 1.4.4) stays intact.
        // iOS-only: Android Chrome WOULD honour the cap and lose pinch-zoom,
        // so it must not get it. (MacIntel + maxTouchPoints catches iPadOS,
        // which masquerades as desktop Safari.)
        if (/iPad|iPhone|iPod/.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)) {
            var viewportMeta = document.querySelector('meta[name="viewport"]');
            if (viewportMeta) {
                viewportMeta.setAttribute('content', viewportMeta.getAttribute('content') + ', maximum-scale=1.0');
            }
        }
    </script>
    <script>
        // Deploy self-heal: when a lazy chunk fails to load (a deploy replaced
        // the hashed /build/assets between this page's HTML and the moment a
        // dynamic import fired, a SW swap blipped, the network dropped), reload
        // to pick up fresh HTML + assets instead of wedging the app.
        // vite:preloadError covers vite's preload helper; unhandledrejection
        // catches bare import() failures (Safari: "Importing a module script
        // failed", Chrome: "Failed to fetch dynamically imported module").
        //
        // Reloads are SPACED (60s) and BUDGETED (4 per episode), but a spent
        // window is never a permanent give-up: the original one-shot guard
        // stopped forever after a single failed reload, which turned a
        // ~30-second transient (Safari failing every load in a tab across a
        // service-worker swap, prod 2026-11-02) into a tab that stayed dead
        // until a human reloaded it. Now a too-soon failure uncovers the page
        // and RE-ARMS: retry when the spacing window reopens or connectivity
        // returns. A boot that stays healthy for 45s closes the episode and
        // refunds the budget.
        (function () {
            var SPACING_MS = 60000;  // min gap between reload attempts
            var MAX_RELOADS = 4;     // attempts per failure episode
            // Dead-man's switch for the loading curtain. Every cap that lifts it
            // (RevealGate's 4s hold cap, the Enactor's hide paths) lives in a
            // MODULE — so the one failure where the curtain matters most, the
            // module graph not loading at all, is the one failure none of them
            // can answer: the opaque resume curtain stays up forever and the
            // reader is a black screen reading "Restoring your reading
            // position…". Seen 2026-10-08 after a deploy: a lazy import threw
            // "Importing a module script failed" and the page never came back.
            // This lives in the inline head script on purpose — it is the only
            // code guaranteed to be running when the module graph is dead.
            window.__hlReleaseCurtain = function (reason) {
                try {
                    var el = document.getElementById('initial-navigation-overlay');
                    if (!el || el.style.display === 'none') return;
                    delete el.dataset.hlHold;
                    el.style.display = 'none';
                    el.style.setProperty('pointer-events', 'none', 'important');
                    console.error('[boot] released stuck loading curtain:', reason);
                } catch (e) { /* nothing left to try */ }
            };
            var retryArmed = false;
            var healFired = false;
            // A page being navigated AWAY aborts its in-flight module imports, and
            // Safari rejects them with "Importing a module script failed" — the
            // exact words of a broken deploy. Healing that reloads a page that is
            // already going: in an iframe the reload races the HOST's new src and
            // can put the pane back on the previous book, and every attempt spends
            // the reload budget in sessionStorage, which the host page and all its
            // frames SHARE (/maintainer/hypercites: two reader panes re-pointed per
            // row — after a few quick clicks no frame could heal a real failure).
            // So a failure is judged a beat later (a document that is gone by then
            // never runs the timer) and not at all while the page is leaving.
            var LEAVE_GRACE_MS = 5000;
            var leftAt = 0;
            var markLeaving = function () { leftAt = Date.now(); };
            window.addEventListener('beforeunload', markLeaving);
            window.addEventListener('pagehide', markLeaving);
            // What failed, kept for the console line below. The reload itself
            // used to be SILENT: an e2e page that healed mid-boot surfaced only as
            // "Execution context was destroyed" with no hint of which module died
            // (user-page phase 6, 2026-12-24), and a prod tab that healed left no
            // trace at all.
            var lastFailure = '';
            function onChunkFailure(what) {
                lastFailure = String(what || 'unknown module');
                setTimeout(function () {
                    if (leftAt && Date.now() - leftAt < LEAVE_GRACE_MS) return;
                    healChunkError();
                }, 150);
            }
            function readNum(key) {
                try { return Number(sessionStorage.getItem(key) || 0); } catch (e) { return 0; }
            }
            function attemptReload() {
                try {
                    sessionStorage.setItem('hl_chunk_reload', String(Date.now()));
                    sessionStorage.setItem('hl_chunk_reload_n', String(readNum('hl_chunk_reload_n') + 1));
                } catch (e) { /* storage unavailable — still better to reload */ }
                console.error('[boot] chunk load failed — reloading to heal:', lastFailure);
                window.location.reload();
            }
            function scheduleRetry(delayMs) {
                if (retryArmed) return;
                retryArmed = true;
                var fired = false;
                var fire = function () {
                    if (fired) return;
                    fired = true;
                    retryArmed = false;
                    healChunkError();
                };
                setTimeout(fire, Math.max(1000, delayMs));
                // Coming back online is the strongest "worth retrying NOW"
                // signal — don't make a reconnected tab sit out the timer.
                window.addEventListener('online', fire, { once: true });
            }
            function healChunkError() {
                healFired = true;
                if (readNum('hl_chunk_reload_n') >= MAX_RELOADS) {
                    // Every reload in the budget came back broken — this is
                    // not transient (the server itself is serving a broken
                    // build). Stop burning reloads; at least uncover the page
                    // instead of holding a black curtain over it.
                    window.__hlReleaseCurtain('chunk load failed and all ' + MAX_RELOADS + ' reload attempts are spent');
                    return;
                }
                if (typeof navigator !== 'undefined' && navigator.onLine === false) {
                    // Offline: a reload now is a guaranteed failure that would
                    // waste budget. Uncover the page and retry on reconnect.
                    window.__hlReleaseCurtain('chunk load failed while offline — retrying on reconnect');
                    scheduleRetry(SPACING_MS);
                    return;
                }
                var sinceLast = Date.now() - readNum('hl_chunk_reload');
                if (sinceLast < SPACING_MS) {
                    // Reloaded moments ago and it failed again. Uncover the
                    // page now, but RE-ARM rather than give up — the next
                    // attempt fires when the spacing window reopens.
                    window.__hlReleaseCurtain('chunk load failed right after a reload — retrying when the 60s window reopens');
                    scheduleRetry(SPACING_MS - sinceLast + 2000);
                    return;
                }
                attemptReload();
            }
            // A boot that stays healthy closes the episode: clear the spacing
            // + budget counters so a chunk failure next week gets its full
            // reload budget instead of inheriting this one's spent attempts.
            setTimeout(function () {
                if (healFired) return;
                try {
                    sessionStorage.removeItem('hl_chunk_reload');
                    sessionStorage.removeItem('hl_chunk_reload_n');
                } catch (e) { /* nothing to clear */ }
            }, 45000);
            // NEVER preventDefault() on vite:preloadError: vite's preload
            // helper treats a cancelled event as "error handled" and lets the
            // failed import RESOLVE AS UNDEFINED — downstream code then dies on
            // `Cannot destructure ... from undefined` half-loaded instead of
            // failing loudly. Let the error throw; just schedule the reload.
            window.addEventListener('vite:preloadError', function (e) {
                onChunkFailure('preload: ' + ((e && e.payload && e.payload.message) || ''));
            });
            window.addEventListener('unhandledrejection', function (e) {
                var msg = String((e.reason && e.reason.message) || e.reason || '');
                if (/Importing a module script failed|dynamically imported module|error loading dynamically imported/i.test(msg)) {
                    onChunkFailure('import(): ' + msg);
                }
            });
            // The STATIC graph. Both listeners above see only lazy import()
            // failures. When any file in an entry module script's static
            // import tree fails to fetch, the browser fires NO window error
            // and NO rejection — only an `error` event on that script
            // element, which does not bubble. Caught in the capture phase here,
            // or the app never boots and nothing retries: the dead-man below
            // only uncovers the page. Seen as the e2e Slow-3G reload (2026-11-29):
            // eight app modules died with net::ERR_NETWORK_CHANGED 2.9s in, the
            // reader stayed unrestored and inert for the rest of the test.
            window.addEventListener('error', function (e) {
                var el = e && e.target;
                if (el && el.tagName === 'SCRIPT' && el.type === 'module') {
                    onChunkFailure('static graph of <script type=module src=' + (el.src || '(inline)') + '>');
                }
            }, true);
        })();
    </script>
    <title>{{ $pageTitle ?? 'Hyperlit' }}</title>
    <meta name="description" content="{{ $pageDescription ?? 'Read, write and publish hypertext literature' }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="canonical" href="{{ $canonicalUrl ?? url()->current() }}">

    {{-- App surfaces that are not content: the time machine, the AI citation
         review and the hyperlights listing are views OF a book, not works, and
         each was crawlable with a bare <title>Hyperlit</title> and a
         self-canonical — spending crawl budget on near-duplicates of the book
         itself. "follow" is deliberate: don't index the view, but DO let the
         crawler walk its links back to the real book. --}}
    @if(!empty($noindex))
    <meta name="robots" content="noindex, follow">
    @endif
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}?v=2">
    <link rel="apple-touch-icon" href="{{ asset('favicon.png') }}?v=2">

    {{-- Open Graph --}}
    <meta property="og:title" content="{{ $ogTitle ?? $pageTitle ?? 'Hyperlit' }}">
    <meta property="og:description" content="{{ $ogDescription ?? $pageDescription ?? 'Read, write and publish hypertext literature' }}">
    <meta property="og:type" content="{{ $ogType ?? 'website' }}">
    <meta property="og:url" content="{{ $ogUrl ?? url()->current() }}">
    <meta property="og:image" content="{{ $ogImage ?? asset('images/og-card.png') . '?v=3' }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:type" content="image/png">
    <meta property="og:site_name" content="Hyperlit">

    {{-- Twitter Card --}}
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $ogTitle ?? $pageTitle ?? 'Hyperlit' }}">
    <meta name="twitter:description" content="{{ $ogDescription ?? $pageDescription ?? 'Read, write and publish hypertext literature' }}">
    <meta name="twitter:image" content="{{ $ogImage ?? asset('images/og-card.png') . '?v=3' }}">

    {{-- Keywords --}}
    @if(!empty($keywords))
    <meta name="keywords" content="{{ $keywords }}">
    @endif

    {{-- The work's licence (TextController via LicenseLink) --}}
    @if(!empty($licenseUrl))
    <link rel="license" href="{{ $licenseUrl }}">
    @endif

    {{-- Google Scholar citation meta tags --}}
    @if(!empty($citationMeta))
    @foreach($citationMeta as $name => $value)
    <meta name="{{ $name }}" content="{{ $value }}">
    @endforeach
    @endif

    @yield('structured_data')
    <style>
        @media screen and (max-width: 768px) {
            html {
                transform: none !important;
            }
            @supports (-webkit-touch-callout: none) {
                /* iOS-specific orientation lock */
                body {
                    -webkit-transform-origin: top left;
                    transform-origin: top left;
                }
            }
        }
    </style>
    <script>
        // Lock screen orientation to portrait on mobile devices
        if (screen.orientation && screen.orientation.lock) {
            screen.orientation.lock('portrait').catch(() => {
                // Orientation lock failed (requires fullscreen on some browsers)
            });
        }
    </script>
    
    @if(isset($userPreferences) && !empty($userPreferences))
    <script>window.__userPreferences = @json($userPreferences);</script>
    @endif
    <script>
        // Prevent white flash by setting background color before CSS loads.
        // Sepia is the first-landing default (kept in sync with themeSwitcher.ts);
        // dark/vibe fall back to the dark background.
        (function() {
            var theme = localStorage.getItem('hyperlit_theme_preference');
            var colors = { light: '#F4ECD8', sepia: '#E8D7B8', dark: '#221F20', vibe: '#221F20' };
            document.documentElement.style.backgroundColor = colors[theme] || colors.sepia;
        })();
    </script>
    <script>
        // Apply the user's text-size preference synchronously, BEFORE first paint.
        // Otherwise the page renders at the CSS default (--font-size-base: 22px) and
        // only shrinks to the user's size once settingsContainer.applyTextAdjustments()
        // runs post-render — the visible "text sinks smaller" reflow on refresh.
        // An inline style on <html> outranks the stylesheet's :root default, so this
        // value wins even though it's set before the CSS files load.
        // Source of truth: server-injected window.__userPreferences (device-scoped),
        // falling back to localStorage (seeded on prior visits by seedFromServer()).
        (function() {
            try {
                var prefs = window.__userPreferences || {};
                var device = window.innerWidth <= 500 ? 'mobile' : 'desktop';
                var size = prefs['text_size_' + device] ?? prefs.text_size
                    ?? localStorage.getItem('hyperlit_text_size');
                if (size != null && size !== '') {
                    document.documentElement.style.setProperty('--font-size-base', parseInt(size, 10) + 'px');
                }
            } catch (e) {}
        })();
    </script>
    @yield('styles')
</head>

{{-- THIS IS THE FIX. THIS ONE LINE. --}}
<body data-page="{{ $pageType ?? 'unknown' }}" data-book="{{ $book ?? '' }}">

    <script>
        // Stamp the theme class before first paint so the default (sepia) and any
        // saved theme apply from the first frame — with no class, the :root
        // variables are the DARK palette and a sepia/light user (or a first-time
        // visitor) got a dark flash until themeSwitcher.initializeTheme() ran.
        // Client-side on purpose: the SPA swap never executes inline scripts and
        // preserves the client-applied theme-* class (pageStylesheets.test.js).
        (function() {
            var t = null;
            try { t = localStorage.getItem('hyperlit_theme_preference'); } catch (e) {}
            if (['dark', 'light', 'sepia', 'vibe'].indexOf(t) === -1) t = 'sepia';
            document.body.classList.add('theme-' + t);
        })();
    </script>

    {{-- Skip link (WCAG 2.4.1): first focusable on every page; visually hidden
         until keyboard focus. Each page template provides the #main-start anchor. --}}
    <a href="#main-start" class="skip-link">Skip to content</a>

    <!-- Navigation overlay for immediate display - show by default, hide for special cases -->
    {{-- translate="no": the loading chrome is app UI, and its strings are
         rewritten from JS as the load progresses — a translator racing those
         writes is churn for no benefit. The BOOK itself (<main>) is never
         marked, so reading-mode translation still works. --}}
    <div id="initial-navigation-overlay" class="navigation-overlay" translate="no" style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.3); z-index: 10000; pointer-events: none; display: block;">
        <div id="progress-overlay-wrapper" style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); background: transparent; padding: 2em; width: 400px; max-width: 70vw;">
            <p class="progress-text" id="page-load-progress-text" style="color: #CBCCCC; text-align: center; margin: 0 0 1em 0; font-size: 16px;">Loading...</p>
            <div class="progress-bar-container" style="width: 100%; height: 20px; background: #ddd; border-radius: 10px; overflow: hidden; margin: 1em 0;">
                <div class="progress-bar" id="page-load-progress-bar" style="width: 5%; height: 100%; background: linear-gradient(to right, #EE4A95, #EF8D34, #4EACAE, #EE4A95); transition: width 0.3s;"></div>
            </div>
            <p class="progress-details" id="page-load-progress-details" style="color: #888; text-align: center; margin: 0.5em 0 0 0; font-size: 12px;">Initializing...</p>
        </div>
    </div>
    
    <script>
        // Hide overlay immediately for non-reader pages and new book creation
        const pageType = document.body.getAttribute('data-page');
        const isNewBookCreation = sessionStorage.getItem('pending_new_book_sync');
        const isImportedBook = sessionStorage.getItem('pending_import_book');
        const overlay = document.getElementById('initial-navigation-overlay');
        
        // Hide overlay for new book creation or imported books, but show for reader and home pages
        if (isNewBookCreation) {
            overlay.style.display = 'none';
            console.log('✅ Overlay hidden for new book creation - content is immediately available');
        } else if (isImportedBook) {
            overlay.style.display = 'none';
            console.log('✅ Overlay hidden for imported book - content is immediately available');
        } else if (pageType === 'reader' || pageType === 'home' || pageType === 'user') {
            // Overlay visible for these page types.
            //
            // Resume curtain at FIRST PAINT: when this reader load will restore
            // a saved position, the server-prerendered chunk must never be
            // glimpsed unpositioned behind the translucent scrim — the pre-JS
            // window was a visible content flash. Escalate to the opaque
            // curtain synchronously (this script runs before any content
            // parses); RevealGate/ProgressOverlayEnactor take over identically
            // once JS boots, and every hide path clears data-hl-hold. Same
            // conditions as RevealGate.arm: reader, no hash, saved position.
            // No transition here — it must be opaque ON the first frame (the
            // Enactor adds the fade for the reveal).
            try {
                const bookId = document.body.getAttribute('data-book');
                if (pageType === 'reader' && bookId && !window.location.hash) {
                    const raw = sessionStorage.getItem('scrollPosition_' + bookId)
                        || localStorage.getItem('scrollPosition_' + bookId);
                    const saved = raw && raw !== '0' ? JSON.parse(raw) : null;
                    if (saved && saved.elementId) {
                        overlay.dataset.hlHold = '1';
                        overlay.style.background = 'rgba(9, 10, 13, 0.98)';
                        // Freeze interaction too: pre-JS, a wheel would scroll
                        // the HIDDEN content underneath (no detector attached
                        // yet to cancel the coming restore).
                        overlay.style.setProperty('pointer-events', 'auto', 'important');
                        const bar = overlay.querySelector('.progress-bar-container');
                        if (bar) bar.style.display = 'none';
                        const text = document.getElementById('page-load-progress-text');
                        if (text) text.textContent = 'Restoring your reading position…';
                        const details = document.getElementById('page-load-progress-details');
                        if (details) details.textContent = '';
                    }
                }
            } catch (e) { /* corrupt saved position — never block paint */ }

            // Last resort, for a boot that fails with no error we recognise
            // (a module that loads but throws, a hung await, an import the
            // self-heal's regexes don't match). A curtain still up this long
            // is not a slow load, it is a broken one: a healthy reader lifts
            // it in under two seconds and RevealGate caps its hold at four.
            // Revealing an unpositioned page costs the restore flash this
            // curtain exists to prevent — worth it against a dead black
            // screen, and only ever paid on a load that already failed.
            // Guarded by the progress text we painted: the Enactor rewrites it
            // as the load advances, so text that is still byte-identical 20s
            // later is evidence that no module ever took ownership of this
            // overlay. Without that check a legitimate SPA navigation happening
            // to be in flight at the 20s mark would have its curtain torn down.
            //
            // FIRST PAINT ONLY. A template-switching SPA nav re-executes this
            // body's inline scripts (contentSwapHelpers.replaceBodyContent),
            // which used to re-arm the watchdog mid-session with paintedText
            // = whatever "Loading… N%" the swap was showing — and navigation
            // stages show FIXED percentages, so any later nav sitting at the
            // same stage 20s on read as "untouched" and had its legitimate
            // curtain torn down (cross-book-navigation-stress, 2026-11-29).
            // readyState is 'loading' only while the parser runs us.
            if (document.readyState === 'loading') (function () {
                var textEl = document.getElementById('page-load-progress-text');
                var paintedText = textEl ? textEl.textContent : null;
                setTimeout(function () {
                    var now = document.getElementById('page-load-progress-text');
                    if (now && now.textContent !== paintedText) return; // JS owns it
                    window.__hlReleaseCurtain('still up 20s after first paint, untouched — boot never finished');
                }, 20000);
            })();
        } else {
            // Hide overlay for other page types
            overlay.style.display = 'none';
            console.log('✅ Overlay hidden for other page types');
        }
        
        // Clear overlay when page is restored from cache (back button)
        window.addEventListener('pageshow', function(event) {
            if (event.persisted) {
                // Page was restored from cache, clear overlay and sessionStorage
                const overlay = document.getElementById('initial-navigation-overlay');
                if (overlay) {
                    overlay.style.display = 'none';
                }
                sessionStorage.removeItem('navigationOverlayActive');
                sessionStorage.removeItem('navigationTargetId');
                sessionStorage.removeItem('pending_import_book');
            }
        });
        
        // Also clear on visibility change as backup. EXCEPT while the resume
        // curtain is holding (data-hl-hold, set by ProgressOverlayEnactor's
        // curtain mode): tabbing away and back mid-restore must not tear the
        // "Finding your previous position…" hold down. The hold is hard-capped
        // at 4s by RevealGate, so this backup's anti-stuck purpose survives.
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) {
                const overlay = document.getElementById('initial-navigation-overlay');
                if (overlay && !overlay.dataset.hlHold) {
                    overlay.style.display = 'none';
                }
                sessionStorage.removeItem('navigationOverlayActive');
                sessionStorage.removeItem('navigationTargetId');
                sessionStorage.removeItem('pending_import_book');
            }
        });
    </script>

    <div id="page-wrapper" class="container">
        @yield('content')
    </div>

    @yield('scripts')
    @if(session('edit_permission_denied'))
    <script>
        window.editPermissionDenied = true;
    </script>
    @endif

    <!-- Cloudflare Web Analytics --><script defer src='https://static.cloudflareinsights.com/beacon.min.js' data-cf-beacon='{"token": "d8043ef8f9484fffa2a00be19173a9ea"}'></script><!-- End Cloudflare Web Analytics -->

    <!-- Service Worker Registration for Offline Support -->
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                // updateViaCache:'none' → sw.js itself always bypasses the HTTP
                // cache, and the explicit update() forces the version check every
                // load — so a new build's worker INSTALLS promptly. It then WAITS
                // (sw.js deliberately has no skipWaiting/claim) and takes over
                // only after the old worker's last tab is gone: swapping workers
                // under a live tab made Safari fail every load in that tab with
                // "TypeError: Load failed" (prod 2026-11-02). An old worker
                // lingering for the session is harmless now — /media/ + /audio/
                // are excluded from the SW, old hashed chunks stay on disk, and
                // HTML is NetworkFirst.
                // The `?v=` is the CACHE BUSTER, and it is derived from the
                // published build (App\Support\BuildVersion = the manifest's
                // mtime) rather than hand-bumped in sw.js — a constant someone
                // has to remember is not a mechanism, and it went unbumped for
                // 41 front-end commits while users sat wedged on poisoned
                // caches. A new build = a new script URL = a new worker =
                // every previous `hyperlit-*` cache deleted on activate.
                // Registration stays at scope '/' so this REPLACES the
                // existing worker; it does not add a second one.
                navigator.serviceWorker.register('/sw.js?v={{ \App\Support\BuildVersion::current() }}', { scope: '/', updateViaCache: 'none' })
                    .then((registration) => {
                        // register() can resolve WITHOUT a registration when the
                        // environment refuses service workers (blocked by policy,
                        // an automated browser context, some private modes) — the
                        // unguarded `.scope` read then threw into the catch below
                        // and logged a scary "Registration failed: Cannot read
                        // properties of undefined".
                        if (!registration) return;
                        console.log('[SW] Registered with scope:', registration.scope);
                        // update() re-fetches sw.js and REJECTS when that fetch
                        // fails (offline, a mid-deploy blip) — unhandled, that
                        // surfaced as a top-level "Unhandled Promise Rejection:
                        // Script …/sw.js load failed". The next page load
                        // retries it anyway; swallow it.
                        registration.update().catch(() => {});
                    })
                    .catch((error) => {
                        console.error('[SW] Registration failed:', error);
                    });
            });
        }
    </script>
</body>
</html>