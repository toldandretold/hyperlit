<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use App\Models\PgLibrary;
use App\Services\Connections\ConnectionCountQuery;
use App\Services\Connections\ConnectionRefresher;
use App\Services\LibraryCardGenerator;
use App\Services\ShelfCacheInvalidator;
use App\Support\UserHomeBookNames;
use App\Support\UsernameKey;
use Illuminate\Http\Request;

/**
 * Manages the four "home books" that back every user profile page.
 *
 * Each user has up to four pre-rendered virtual books — synthetic library
 * rows whose nodes are library-card chunks rather than prose. They are what
 * the user sees when they land on /{username}.
 *
 *   {sanitized}          public shelf — only their public books
 *   {sanitized}Private   private shelf — only their private books (owner-only)
 *   {sanitized}All       combined shelf — every book, each card flagged with
 *                        an `isPrivate` bit so the dropdown UI can style
 *                        private cards differently
 *   {sanitized}Account   billing / ledger view (owner-only)
 *
 * The shelf-header dropdown (resources/js/components/shelves/shelfHeader.js)
 * lets owners flip between All / Public / Private by switching which of these
 * books the page loads — they are not redundant, each is its own pre-rendered
 * chunk list. Sorted variants are cached on demand as
 * `{sanitized}_{visibility}_{sort}` (see renderSorted / publicRenderSorted)
 * and must be invalidated whenever the underlying shelf changes.
 *
 * Lifecycle / how the books stay consistent
 * ------------------------------------------
 * - On every profile visit, show() calls generateUserHomeBookIfNeeded() and
 *   generateAllUserHomeBookIfNeeded(). These act as a failsafe: if the home
 *   book is missing or its node list disagrees with the actual library rows,
 *   they regenerate from scratch. So in the worst case a stale shelf
 *   self-heals on the next page load.
 *
 * - On a write that mutates a single book, the controller does the targeted
 *   update inline so the user sees the right state immediately:
 *
 *     New book created (DbLibraryController::bulkCreate)
 *         → addBookToUserPage()         — inserts the card into the
 *                                         visibility-specific home AND the
 *                                         All book at minStartLine - 1
 *
 *     Book metadata edited (DbLibraryController::upsert, no visibility change)
 *         → updateBookOnUserPage()      — rewrites the card in the
 *                                         visibility-specific home AND the
 *                                         All book in place
 *
 *     Visibility toggled (DbLibraryController::upsert, visibility changed)
 *         → moveBookBetweenHomeBooks()  — deletes the card from the old
 *                                         home, inserts at minStartLine - 1
 *                                         in the new home, flips the
 *                                         isPrivate flag on the All-book card
 *
 *     Book deleted (BookDeletionService::deleteBook)
 *         → removes the card from public, private AND All home books;
 *           inserts an empty-state card into any home that becomes empty
 *
 * In all of the above, sorted variants for the affected visibilities (and
 * 'all') are deleted, and the affected home books' library timestamps are
 * bumped so the client's IndexedDB cache refetches.
 *
 * Tests
 * -----
 * Regression coverage lives in:
 *   tests/Feature/PrivacyToggleHomeBookTest.php   — moveBookBetweenHomeBooks
 *   tests/Feature/CreateAndDeleteHomeBookTest.php — addBookToUserPage + delete
 *   tests/Feature/HomeBookTestHelpers.php         — shared seed/cleanup
 *
 * Run them with:
 *   ./vendor/bin/pest tests/Feature/PrivacyToggleHomeBookTest.php tests/Feature/CreateAndDeleteHomeBookTest.php
 *
 * The tests use the pgsql_admin connection for setup/teardown to bypass RLS,
 * and key all fixtures off the username prefix `hb_test_` so they don't
 * collide with real data.
 */
class UserHomeServerController extends Controller
{
    /**
     * Update the user's billing tier (status) in the database.
     */
    public function updateTier(Request $request)
    {
        $request->validate([
            'tier' => 'required|string|in:budget,solidarity,capitalist',
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        DB::connection('pgsql_admin')->table('users')
            ->where('id', $user->id)
            // updated_at feeds the Account-book freshness guard, so a missed
            // eager regen below still self-heals on the next profile visit.
            ->update(['status' => $request->tier, 'updated_at' => now()]);

        // The tier label/multiplier is baked into the Account book's balance
        // card — regenerate it so the card (and the client, via the library
        // timestamp bump) reflects the new tier. Best-effort: a regen failure
        // must not fail the tier change.
        try {
            $this->generateAccountBook($user->name);
        } catch (\Throwable $e) {
            Log::warning('Account book regeneration failed after tier change', [
                'username' => $user->name,
                'error' => $e->getMessage(),
            ]);
        }

        $tiers = config('services.billing_tiers', []);
        $tier = $tiers[$request->tier] ?? ['multiplier' => 1.5, 'label' => ucfirst($request->tier)];

        return response()->json([
            'success' => true,
            'tier' => $request->tier,
            'label' => $tier['label'],
            'multiplier' => $tier['multiplier'],
        ]);
    }

    /**
     * The URL form of a username: the stored casing with spaces removed.
     *
     * Legacy names may contain spaces (the registration regex forbids them for
     * anything minted since) and the route pattern is `[A-Za-z0-9_-]+`, so the
     * URL form is the only reachable one. This used to claim it made
     * `/u/MrJohns` resolve for a DB name of `Mr Johns` — it never did on this
     * path: `lookup_user_by_name` matched exactly until the normalized index
     * landed, so those users were 301'd by routes/web.php straight into a 404.
     */
    private function sanitizeUsername(string $username): string
    {
        return UsernameKey::forUrl($username);
    }

    /**
     * Show user's homepage (for subdomain routing)
     */
    public function show(string $username, ?string $shelfId = null)
    {
        // Check if user exists using RLS bypass function (returns only public fields)
        // This allows looking up other users' profiles without exposing sensitive data
        $user = \App\Models\User::findByNamePublic($username);

        if (!$user) {
            abort(404, 'User not found');
        }

        // Use the actual DB username for all operations, but sanitized for book IDs
        $actualUsername = $user->name;
        $sanitizedUsername = $this->sanitizeUsername($actualUsername);

        // ONE canonical URL per user. The lookup above is case-insensitive
        // (usernames are case-insensitively unique — users_name_url_unique),
        // so /u/james now RESOLVES for a user stored as `James` instead of
        // 404ing; send it to the stored casing so a profile isn't served at
        // arbitrarily many URLs.
        //
        // 301 rather than 302 is safe ONLY because the target can never
        // change: no code path renames a user (users.name is a de-facto
        // foreign key compared case-sensitively by ~99 RLS policies). If a
        // rename feature is ever added, every one of these permanent
        // redirects cached in the wild becomes wrong.
        //
        // Before the `guards` span deliberately — a tripped freshness guard
        // there does a full inline card rebuild, and a redirect must not pay
        // for a page it isn't going to render.
        if ($username !== $sanitizedUsername) {
            $target = '/u/'.$sanitizedUsername
                .($shelfId !== null ? '/shelf/'.$shelfId : '');
            $qs = request()->getQueryString();

            return redirect($qs ? "{$target}?{$qs}" : $target, 301);
        }

        // Check if viewer is owner (for delete buttons)
        $isOwner = Auth::check() && $this->sanitizeUsername(Auth::user()->name) === $sanitizedUsername;

        // Ensure user home books exist (only regenerate on first visit).
        // Server-Timing span: a tripped freshness guard does a full inline
        // card rebuild here — the header makes that visible per request.
        $timing = app(\App\Support\ServerTiming::class);
        $timing->span('guards', function () use ($actualUsername, $isOwner) {
            $this->generateUserHomeBookIfNeeded($actualUsername, $isOwner, 'public');

            // Only generate private book, all book, and account book if owner
            if ($isOwner) {
                $this->generateUserHomeBookIfNeeded($actualUsername, $isOwner, 'private');
                $this->generateAllUserHomeBookIfNeeded($actualUsername);
                $this->generateAccountBookIfNeeded($actualUsername);
                $this->ensureAboutBook($actualUsername);
            }
        });

        // Fetch library record for title and bio (use sanitized for book ID)
        $libraryRecord = DB::table('library')
            ->where('book', $sanitizedUsername)
            ->first();

        $title = $libraryRecord ? ($libraryRecord->title ?? "{$actualUsername}'s library") : "{$actualUsername}'s library";
        $bio = $libraryRecord ? ($libraryRecord->note ?? '') : '';

        // Hero-page customization (library.page_settings, written only by
        // UserPageSettingsController). Values were validated at write time;
        // emittable() re-validates at render as defense in depth — css vars
        // land in a <style> block, about_html is printed raw, so nothing
        // reaches the blade without passing the validator again here.
        // The About BOOK (real nodes, inline-editable, hyperlightable) — when
        // minted, it IS the about section; the about_html blob below is only
        // the pre-migration legacy fallback for visitors of never-edited pages.
        $aboutBookId = $sanitizedUsername . 'About';
        $aboutNodes = DB::connection('pgsql_admin')->table('nodes')
            ->where('book', $aboutBookId)
            ->orderBy('startLine')
            ->get(['startLine', 'node_id', 'content'])
            ->all();

        $storedSettings = $libraryRecord && ($libraryRecord->page_settings ?? null)
            ? (json_decode($libraryRecord->page_settings, true) ?: [])
            : [];
        $aboutHtml = isset($storedSettings['about_html']) && is_string($storedSettings['about_html'])
            ? \App\Services\Security\NodeHtmlSanitizer::clean($storedSettings['about_html'])
            : null;
        $imageNameOk = fn ($v) => is_string($v) && preg_match('/^[A-Za-z0-9._-]{1,255}$/', $v);
        $logoImage = $imageNameOk($storedSettings['logo_image'] ?? null) ? $storedSettings['logo_image'] : null;
        $backgroundImage = $imageNameOk($storedSettings['background_image'] ?? null) ? $storedSettings['background_image'] : null;
        // Named background art (registry-validated); null/'hills' = default.
        $backgroundArt = in_array($storedSettings['background_art'] ?? null, \App\Services\UserPageSettingsValidator::BACKGROUND_ARTS, true)
            ? $storedSettings['background_art']
            : null;
        // Pill curation: which public shelves render as visitor pills.
        // Checked = shown: NO stored curation = all public shelves; a stored
        // EMPTY list = owner unticked everything = no pills. (css_vars may
        // exist in old rows but are deliberately NOT rendered — color/font
        // theming is a READER preference, not a page-owner one.)
        $hasPillCuration = is_array($storedSettings['pill_shelves'] ?? null);
        $pillShelves = $hasPillCuration
            ? array_values(array_filter(
                $storedSettings['pill_shelves'],
                fn ($v) => is_string($v) && preg_match('/^[0-9a-f-]{36}$/i', $v),
            ))
            : [];
        // Only the re-validated form ever reaches the page (window global +
        // blade) — a tampered stored value must not even ride along as data.
        // show_map defaults ON: only an explicit stored `false` hides the
        // network. (Legacy rows from when it was opt-in stored `true`; those
        // still read as on, so nothing regresses. The sentinel is inverted —
        // "off" is the value worth storing now.)
        $showMap = ($storedSettings['show_map'] ?? null) !== false;
        $pageSettings = array_filter([
            'logo_image' => $logoImage,
            'background_image' => $backgroundImage,
            'background_art' => $backgroundArt,
            'pill_shelves' => $hasPillCuration ? $pillShelves : null,
            // absent = the default (on); the only value worth shipping is the
            // opt-out, which array_filter below keeps (it only drops nulls).
            'show_map' => $showMap ? null : false,
            'about_html' => $aboutHtml,
        ], fn ($v) => $v !== null);

        // The library's hypercite network (opt-in): PUBLIC books only for
        // every viewer — cached per user and served to all. ONE
        // stale-while-revalidate entry covers BOTH the corpus query (a
        // non-indexable raw_json jsonb filter that used to run on EVERY page
        // view even with the SVG cached) and the SVG build (a
        // whole-hypercites-table edge walk that whichever visitor hit the
        // 15-min expiry used to pay inline). Fresh 15 min; between 15 min and
        // a day the stale SVG serves instantly and the rebuild runs deferred
        // after the response. The value is wrapped in an array because an
        // empty corpus builds a null SVG, and a bare cached null would read as
        // a miss and rebuild every request.
        $hyperciteMap = null;
        if ($showMap) {
            $timing->start('map');
            $mapCached = Cache::flexible(
                // v4: the figure wrapper (figcaption + legend + the <details>
                // text alternative). This cache stores RENDERED markup, so a
                // markup change is invisible on every warm page until the key
                // moves.
                "user-hypercite-map:{$sanitizedUsername}:v5",
                [900, 86400],
                function () use ($actualUsername, $sanitizedUsername, $title) {
                    $mapCorpus = DB::connection('pgsql_admin')->table('library')
                        ->where('creator', $actualUsername)
                        ->where('visibility', 'public')
                        ->where('has_nodes', true)
                        ->whereNotIn('book', [
                            $sanitizedUsername,
                            $sanitizedUsername . 'Private',
                            $sanitizedUsername . 'All',
                            $sanitizedUsername . 'Account',
                            $sanitizedUsername . 'About',
                        ])
                        ->where('book', 'NOT LIKE', '%/%')
                        ->where('book', 'NOT LIKE', 'shelf_%')
                        ->whereRaw("COALESCE(raw_json::jsonb->>'type', '') NOT IN ('user_home', 'user_home_sorted', 'user_account', 'user_about')")
                        // slug: the map's text alternative links every node at
                        // its CANONICAL url (BookSlugHelper::canonicalPath), so
                        // a slugged book is never linked from its owner's page
                        // at a URL that canonicalizes elsewhere.
                        ->get(['book', 'title', 'author', 'year', 'slug'])
                        ->keyBy('book')
                        ->map(fn ($r) => [
                            'title' => (string) $r->title,
                            'author' => $r->author,
                            'year' => $r->year,
                            'slug' => $r->slug,
                        ])
                        ->all();

                    return ['svg' => app(\App\Services\JournalHarvest\JournalHyperciteMap::class)->buildSvgForBooks(
                        $mapCorpus,
                        'Hypercite network of ' . $title,
                        // This page's nouns for the figcaption, legend and list.
                        // The legend used to be a hand-copy of the journal one in
                        // user.blade.php with "article" swapped for "book".
                        ['noun' => 'book', 'plural' => 'books', 'beyond' => 'beyond this library'],
                    )];
                },
            );
            $hyperciteMap = $mapCached['svg'] ?? null;
            $timing->stop('map');
        }

        // SEO data for user pages. Em-dash suffix, matching the book, journal,
        // archive and homepage titles — this was the last hyphen, and a mixed
        // separator makes one SERP look like two different sites.
        $pageTitle = "{$title} — Hyperlit";
        $pageDescription = $bio ? \Illuminate\Support\Str::limit(strip_tags($bio), 160) : "{$actualUsername}'s library on Hyperlit";

        // Fetch user's shelves if owner
        $timing->start('shelves');
        $shelves = [];
        if ($isOwner) {
            $shelves = DB::table('shelves')
                ->where('creator', $actualUsername)
                ->orderByDesc('updated_at')
                // `kind` is load-bearing client-side: shelfHeader only marks an
                // ordinary ('user') shelf as a drop target / overview-pinnable,
                // and hides the like button on licence_review. Omitted, every
                // shelf read as kind-less and all three silently never applied.
                ->get(['id', 'name', 'slug', 'description', 'visibility', 'default_sort', 'kind', 'overview_book'])
                ->toArray();
        }

        // Fetch public shelves for visitors (also useful for owner, but primarily for visitors)
        $publicShelves = DB::connection('pgsql_admin')->table('shelves')
            ->where('creator', $actualUsername)
            ->where('visibility', 'public')
            ->orderByDesc('updated_at')
            ->get(['id', 'name', 'slug', 'description', 'visibility', 'default_sort'])
            ->toArray();

        $timing->stop('shelves');

        // Pill curation applied: visitors see only the CHECKED shelves as
        // pills — including none at all; no stored curation = all of them.
        $visitorShelves = $hasPillCuration
            ? array_values(array_filter($publicShelves, fn ($s) => in_array($s->id, $pillShelves, true)))
            : $publicShelves;

        // Validate activeShelfId: resolve by slug first, then fall back to UUID.
        // The OWNER resolves against their full shelf list — private shelves
        // (every auto-created import/harvest shelf) are deep-linkable for them;
        // visitors resolve against public shelves only.
        $activeShelfId = null;
        $activeShelf = null;
        if ($shelfId) {
            $candidates = $isOwner ? collect($shelves) : collect($publicShelves);
            $validShelf = $candidates->firstWhere('slug', $shelfId)
                       ?? $candidates->firstWhere('id', $shelfId);
            $activeShelfId = $validShelf ? $validShelf->id : null;
            // Full row for the owner deep-link path: private shelves have no
            // server-rendered tab, so the frontend opens this one dynamically.
            $activeShelf = $validShelf;

            // A deep-linked PUBLIC shelf outside the pill curation still needs
            // its tab rendered for visitors (public is public; pills are only
            // the default set) — append it.
            if (!$isOwner && $validShelf && !in_array($validShelf, $visitorShelves, true)
                && in_array($validShelf, $publicShelves, true)) {
                $visitorShelves[] = $validShelf;
            }
        }

        // Canonical URL. layout.blade.php falls back to url()->current() when
        // this isn't passed, which self-canonicalized whatever was requested —
        // so a deep link to a shelf the viewer can't see (or a stale slug)
        // advertised itself as canonical. A deep link is only canonical if it
        // actually RESOLVED to a shelf; otherwise the plain profile is.
        $canonicalUrl = ($shelfId !== null && $activeShelfId !== null)
            ? UsernameKey::shelfUrl($actualUsername, $shelfId)
            : UsernameKey::profileUrl($actualUsername);

        // Return user.blade.php with user page data (use sanitized for book ID)
        return view('user', [
            'pageType' => 'user',
            'canonicalUrl' => $canonicalUrl,
            'ogUrl' => $canonicalUrl,
            'book' => $sanitizedUsername,
            'allBook' => $sanitizedUsername . 'All',
            'username' => $actualUsername,
            'isOwner' => $isOwner,
            'libraryTitle' => $title,
            'libraryBio' => $bio,
            // Full library row for the inline title/bio editor (owner only — avoids exposing
            // raw_json to visitors). The editor reads this from a DOM data attribute instead of
            // IndexedDB, so editing works on both full load and SPA nav without a sync race.
            'libraryRecord' => $isOwner ? $libraryRecord : null,
            'pageTitle' => $pageTitle,
            'pageDescription' => $pageDescription,
            'ogType' => 'profile',
            // User pages emitted NO structured data at all, so a profile was
            // just an untyped page to a crawler. ProfilePage + Person is what
            // makes it an identity Google can attach a library to.
            'jsonLd' => $this->buildUserJsonLd(
                $actualUsername, $title, $pageDescription, $canonicalUrl
            ),
            'shelves' => $shelves,
            'publicShelves' => $publicShelves,
            'activeShelfId' => $activeShelfId,
            'activeShelf' => $activeShelf,
            'pageSettings' => $pageSettings,
            'aboutHtml' => $aboutHtml,
            'aboutBookId' => $aboutBookId,
            'aboutNodes' => $aboutNodes,
            'logoImage' => $logoImage,
            'backgroundImage' => $backgroundImage,
            'backgroundArt' => $backgroundArt,
            'hyperciteMap' => $hyperciteMap,
            'visitorShelves' => $visitorShelves,
        ]);
    }

    /**
     * The ONE feed-membership predicate: the user's REAL library books —
     * excludes the generated system books AND the rendered sorted-feed
     * variants (both via UserHomeBookNames), sub-books (`%/%`) and shelf
     * renders. Every home-book generator, sorted render and freshness guard
     * builds on this, so "what belongs in the feed" cannot drift per caller.
     * (The sorted-variant exclusion is load-bearing: a rendered
     * `{u}_all_author` row has creator = username, no slash and no shelf_
     * prefix, so without it the variants showed up as phantom cards AND
     * their fresh timestamps tripped the freshness guards.)
     */
    private function realBooksQuery(string $username): \Illuminate\Database\Query\Builder
    {
        $sanitizedUsername = $this->sanitizeUsername($username);

        return DB::connection('pgsql_admin')->table('library')
            ->where('creator', $username)
            ->whereNotIn('book', UserHomeBookNames::allGeneratedNames($sanitizedUsername))
            ->where('book', 'NOT LIKE', '%/%')
            ->where('book', 'NOT LIKE', 'shelf_%');
    }

    /**
     * Newest CARD-RELEVANT metadata change across the user's real books, in
     * epoch ms. `library.meta_updated_at` is bumped by a Postgres trigger
     * (library_meta_touch) only when one of the seven fields a feed card
     * renders actually changes — unlike `library.timestamp`, which is the
     * client's sync base and bumps on every content-editing session. The
     * freshness guards compare THIS, so a content edit never trips a card
     * rebuild (the cards would be byte-identical, and the rebuild's timestamp
     * bump would force the client to redownload an unchanged feed).
     * COALESCE covers any row minted before the backfill.
     */
    private function maxRealBookMetaTimestamp(string $username, array $visibilities): ?int
    {
        $max = $this->realBooksQuery($username)
            ->whereIn('visibility', $visibilities)
            ->selectRaw('max(COALESCE(meta_updated_at, timestamp)) AS ts')
            ->value('ts');

        return $max !== null ? (int) $max : null;
    }

    /**
     * How many real books the feed SHOULD hold vs how many cards it DOES.
     * The count term of the freshness guards: a creation path that skipped
     * the incremental card insert (or a deletion that skipped the removal)
     * is invisible to the timestamp compare — a future-skewed book timestamp
     * once inflated the home book's timestamp past every later addition, and
     * the missing card was permanent. Card counts are self-maintaining under
     * the incremental paths (they insert/delete card nodes), so this needs
     * no stored signal.
     */
    private function realBookCount(string $username, array $visibilities): int
    {
        return $this->realBooksQuery($username)
            ->whereIn('visibility', $visibilities)
            ->count();
    }

    private function homeBookCardCount(string $bookName): int
    {
        return DB::connection('pgsql_admin')->table('nodes')
            ->where('book', $bookName)
            ->where('node_id', '!=', $bookName . '_empty_card')
            ->count();
    }

    /**
     * Newest billing input for the Account book, in epoch ms: the latest
     * `billing_ledger.created_at` for the user, and `users.updated_at` (which
     * updateTier bumps so tier changes count as billing input too). Backs the
     * Account-book freshness guard the same way maxRealBookMetaTimestamp backs the
     * home-book guards.
     */
    private function maxAccountInputTimestamp(string $username): ?int
    {
        $admin = DB::connection('pgsql_admin');

        $user = $admin->table('users')->where('name', $username)->first(['id', 'updated_at']);
        if (!$user) {
            return null;
        }

        // Floor on the SQL side so the guard and the generator's stored
        // timestamp compare identically (no sub-ms rounding drift).
        $ledgerMs = $admin->table('billing_ledger')
            ->where('user_id', $user->id)
            ->selectRaw('floor(extract(epoch from max(created_at)) * 1000)::bigint AS ts')
            ->value('ts');

        $userMs = $user->updated_at
            ? Carbon::parse($user->updated_at)->getTimestampMs()
            : null;

        if ($ledgerMs === null && $userMs === null) {
            return null;
        }

        return max((int) ($ledgerMs ?? 0), (int) ($userMs ?? 0));
    }

    /**
     * Stale-feed rebuilds queued to run AFTER the response is sent, keyed by
     * book so duplicates collapse. A tripped freshness guard used to rebuild
     * the home book INLINE in the page request — measured at ~3s per book on
     * prod (2026-09-23: private + All back-to-back put ~6-10s on the owner's
     * TTFB), and content edits bump library.timestamp without touching the
     * home books, so the FIRST /u/ visit after any editing session paid it.
     * Serving the current (order-stale for one view) feed and rebuilding in
     * the terminating phase removes the stall; the rebuild bumps the home
     * book's timestamp, so the client's NEXT visit picks up the fresh order.
     *
     * @var array<string, \Closure>
     */
    private array $deferredRegens = [];

    private bool $deferredHookRegistered = false;

    private function deferRegen(string $bookName, \Closure $regen): void
    {
        $this->deferredRegens[$bookName] = $regen;
        if (!$this->deferredHookRegistered) {
            $this->deferredHookRegistered = true;
            app()->terminating(fn () => $this->runDeferredRegens());
        }
    }

    /**
     * Drain the deferred rebuild queue. Runs in the terminating phase in
     * production (after the response is flushed to the client); tests invoke
     * it directly to flush synchronously. Draining makes a double call a
     * no-op, and the per-book lock stops two concurrent requests from
     * rebuilding the same feed twice.
     */
    public function runDeferredRegens(): void
    {
        while ($this->deferredRegens !== []) {
            $bookName = array_key_first($this->deferredRegens);
            $regen = $this->deferredRegens[$bookName];
            unset($this->deferredRegens[$bookName]);

            $lock = Cache::lock("home-regen:{$bookName}", 120);
            if (!$lock->get()) {
                continue; // another request's deferred rebuild is already on it
            }
            try {
                $regen();
            } catch (\Throwable $e) {
                Log::error('Deferred home-book regen failed', ['book' => $bookName, 'error' => $e->getMessage()]);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * The home book is maintained INCREMENTALLY at every library mutation
     * (addBookToUserPage / moveBookBetweenHomeBooks / updateBookOnUserPage, and
     * BookDeletionService removes the card on delete) — all keyed by node_id, no
     * raw_json. So on a normal visit there is nothing to do: serve as-is.
     *
     * This guard only (a) generates on the true first visit — inline, there is
     * nothing to serve stale — and (b) as a failsafe, regenerates once if a
     * real library book is NEWER than the home book (an incremental update was
     * missed, or a content edit changed recency order). The failsafe rebuild is
     * DEFERRED to after the response — see deferRegen. The check itself
     * compares two indexed `timestamp` reads instead of json_decoding every
     * node's raw_json on every visit (which is what used to stall the SPA's
     * fetchHtml('/u/…')).
     */
    private function generateUserHomeBookIfNeeded(string $username, bool $isOwner, string $visibility): void
    {
        $sanitizedUsername = $this->sanitizeUsername($username);
        $bookName = $visibility === 'private' ? $sanitizedUsername . 'Private' : $sanitizedUsername;

        $home = DB::connection('pgsql_admin')->table('library')->where('book', $bookName)->first();
        if (!$home) {
            $this->generateUserHomeBook($username, $isOwner, $visibility);
            return;
        }

        $newest = $this->maxRealBookMetaTimestamp($username, [$visibility]);
        if ($newest !== null && $newest > (int) ($home->timestamp ?? 0)) {
            Log::info('Regenerating ' . $visibility . ' home book after response: a book\'s citation metadata is newer than the home book.', [
                'username' => $username,
                'newest_meta_ts' => $newest,
                'home_book_ts' => $home->timestamp,
            ]);
            $this->deferRegen($bookName, fn () => $this->generateUserHomeBook($username, $isOwner, $visibility));

            return;
        }

        // Count term: catches memberships the timestamp compare cannot see
        // (a creation path that skipped the card insert, a deletion that
        // skipped the removal — see realBookCount).
        if ($this->realBookCount($username, [$visibility]) !== $this->homeBookCardCount($bookName)) {
            Log::info('Regenerating ' . $visibility . ' home book after response: card count does not match the library.', [
                'username' => $username,
            ]);
            $this->deferRegen($bookName, fn () => $this->generateUserHomeBook($username, $isOwner, $visibility));
        }
    }

    private function generateAllUserHomeBookIfNeeded(string $username): void
    {
        $sanitizedUsername = $this->sanitizeUsername($username);
        $bookName = $sanitizedUsername . 'All';

        $home = DB::connection('pgsql_admin')->table('library')->where('book', $bookName)->first();
        if (!$home) {
            $this->generateAllUserHomeBook($username);
            return;
        }

        $newest = $this->maxRealBookMetaTimestamp($username, ['public', 'private']);
        if ($newest !== null && $newest > (int) ($home->timestamp ?? 0)) {
            Log::info('Regenerating All home book after response: a book\'s citation metadata is newer than the home book.', [
                'username' => $username,
                'newest_meta_ts' => $newest,
                'home_book_ts' => $home->timestamp,
            ]);
            $this->deferRegen($bookName, fn () => $this->generateAllUserHomeBook($username));

            return;
        }

        // Count term: catches memberships the timestamp compare cannot see —
        // this is the guard that repairs "book missing from Library but
        // present under author a-z" (the sorted views query live).
        if ($this->realBookCount($username, ['public', 'private']) !== $this->homeBookCardCount($bookName)) {
            Log::info('Regenerating All home book after response: card count does not match the library.', [
                'username' => $username,
            ]);
            $this->deferRegen($bookName, fn () => $this->generateAllUserHomeBook($username));
        }
    }

    public function generateAllUserHomeBook(string $username): array
    {
        $sanitizedUsername = $this->sanitizeUsername($username);
        $bookName = $sanitizedUsername . 'All';

        // Query ALL books (public + private) — realBooksQuery is the one
        // membership predicate (system books, sorted variants, sub-books and
        // shelf renders excluded).
        $records = $this->realBooksQuery($username)
            ->select(['book', 'title', 'author', 'year', 'publisher', 'journal', 'bibtex', 'created_at', 'visibility'])
            ->whereIn('visibility', ['public', 'private'])
            // NULLS LAST: Postgres DESC defaults to NULLS FIRST, so a row a raw
            // insert path forgot to stamp would pin to the top of the feed.
            ->orderByRaw('created_at DESC NULLS LAST')
            ->get();

        // Server clock, NEVER maxed with the members' client-supplied
        // `timestamp`: one future-skewed book used to inflate the home
        // timestamp past every later addition, permanently defeating the
        // timestamp guard (the guard compares server-stamped meta_updated_at,
        // and the count term catches membership drift, so the old inflation
        // no longer buys any stability).
        $homeTs = (int) round(microtime(true) * 1000);

        $chunks = [];
        $positionId = 100;
        $generator = new LibraryCardGenerator();

        foreach ($records as $i => $record) {
            $isPrivate = ($record->visibility === 'private');
            $chunks[] = $generator->generateLibraryCardChunk($record, $bookName, $positionId, true, false, $i, 'public', false, $isPrivate);
            $positionId++;
        }

        if ($records->isEmpty()) {
            $chunks[] = $generator->generateLibraryCardChunk(null, $bookName, 1, true, true, 0, 'public');
        }

        // Cards are built ABOVE; one short transaction swaps the feed so a
        // concurrent reader (the rebuild can run after the response, racing the
        // page's own /initial fetch) never sees it half-deleted.
        DB::connection('pgsql_admin')->transaction(function () use ($bookName, $sanitizedUsername, $username, $homeTs, $chunks) {
            DB::connection('pgsql_admin')->table('library')->updateOrInsert(
                ['book' => $bookName],
                [
                    'author' => null, 'title' => $username . "'s library", 'visibility' => 'private', 'listed' => false, 'creator' => $username,
                    'creator_token' => null,
                    'raw_json' => json_encode(['type' => 'user_home', 'username' => $username, 'sanitized_username' => $sanitizedUsername, 'visibility' => 'all']),
                    'timestamp' => $homeTs, 'updated_at' => now(), 'created_at' => now(),
                ]
            );

            DB::connection('pgsql_admin')->table('nodes')->where('book', $bookName)->delete();

            // Invalidate ALL sorted variants (explicit names, never LIKE): a
            // regen means membership or metadata changed, which stales the
            // public/private variants just as much as the 'all' ones — the
            // old one-directional delete left the others stale forever.
            $variantNames = UserHomeBookNames::sortedVariantNames($sanitizedUsername);
            DB::connection('pgsql_admin')->table('nodes')->whereIn('book', $variantNames)->delete();
            DB::connection('pgsql_admin')->table('library')->whereIn('book', $variantNames)->delete();

            foreach (array_chunk($chunks, 500) as $batch) {
                DB::connection('pgsql_admin')->table('nodes')->insert($batch);
            }
        });

        return ['success' => true, 'count' => count($chunks)];
    }

    /**
     * The Account book is regenerated EAGERLY at every billing mutation
     * (BillingService::charge/addCredits, the Stripe top-up webhook, and
     * updateTier). This guard is the failsafe: it generates on the true first
     * visit, and regenerates once if a billing input (ledger row / tier
     * change) is NEWER than the Account book — i.e. an eager regen was
     * somehow missed. Uses pgsql_admin (not the RLS-scoped connection) so it
     * behaves the same with or without a session.
     */
    /**
     * Public seam for the any-page Money overlay (BillingController::accountPanel):
     * same freshness guard the profile visit uses, callable from outside.
     */
    public function ensureAccountBookFresh(string $username): void
    {
        // inline: the Money overlay reads the Account book straight after this
        // call — a deferred rebuild would hand it a stale balance.
        $this->generateAccountBookIfNeeded($username, inline: true);
    }

    /**
     * The About book (`{sanitized}About`): the user page's about section as a
     * REAL book — nodes edited inline by the full editor stack, hyperlightable
     * like any book. Minted once (owner visit); NEVER regenerated (unlike the
     * other user-home synthetics, its nodes are user-authored content). On
     * first mint, a legacy page_settings.about_html blob is migrated into
     * nodes (one node per top-level block) and removed from page_settings.
     *
     * visibility='public' so visitors' clients can read/annotate it under RLS;
     * kept out of feeds/search/embeddings via the `{s}About` name lists and
     * raw_json type 'user_about' (EmbeddingEligibility::SYNTHETIC_RAW_TYPES,
     * PurgeSystemNodeHistory::GENERATED_TYPES).
     */
    public function ensureAboutBook(string $username): void
    {
        $sanitized = $this->sanitizeUsername($username);
        $bookName = $sanitized . 'About';

        $exists = DB::connection('pgsql_admin')->table('library')->where('book', $bookName)->exists();
        if ($exists) {
            return;
        }

        $now = now();
        DB::connection('pgsql_admin')->table('library')->insert([
            'book' => $bookName,
            'title' => $username . "'s about",
            'author' => null,
            'creator' => $username,
            'creator_token' => null,
            'visibility' => 'public',
            'listed' => false,
            'raw_json' => json_encode(['type' => 'user_about', 'username' => $username, 'sanitized_username' => $sanitized]),
            'timestamp' => (int) round(microtime(true) * 1000),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Seed nodes: migrate the legacy about_html blob if present, else one
        // empty paragraph (the editor's expected empty-book shape).
        $homeRow = DB::connection('pgsql_admin')->table('library')
            ->where('book', $sanitized)->first(['page_settings']);
        $settings = $homeRow && $homeRow->page_settings ? (json_decode($homeRow->page_settings, true) ?: []) : [];
        $legacyHtml = isset($settings['about_html']) && is_string($settings['about_html'])
            ? \App\Services\Security\NodeHtmlSanitizer::clean($settings['about_html'])
            : null;

        $blocks = [];
        if ($legacyHtml) {
            $doc = new \DOMDocument();
            // Fragment parse; sanitized upstream, suppress structural warnings.
            @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $legacyHtml . '</body>');
            $body = $doc->getElementsByTagName('body')->item(0);
            if ($body) {
                foreach ($body->childNodes as $child) {
                    if ($child instanceof \DOMElement) {
                        $blocks[] = $doc->saveHTML($child);
                    } elseif ($child instanceof \DOMText && trim($child->textContent) !== '') {
                        $blocks[] = '<p>' . e(trim($child->textContent)) . '</p>';
                    }
                }
            }
        }
        if (empty($blocks)) {
            $blocks = ['<p><br></p>'];
        }

        $chunks = [];
        $startLine = 1;
        foreach ($blocks as $html) {
            $nodeId = $bookName . '_' . ((int) round(microtime(true) * 1000)) . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
            $type = preg_match('/^<(\w+)/', $html, $m) ? strtolower($m[1]) : 'p';
            $chunks[] = [
                'book' => $bookName,
                'chunk_id' => 0,
                'startLine' => $startLine,
                'node_id' => $nodeId,
                'footnotes' => null,
                'content' => $html,
                'plainText' => trim(strip_tags($html)),
                'type' => in_array($type, ['h1', 'h2', 'h3', 'h4', 'p', 'ul', 'ol', 'blockquote'], true) ? $type : 'p',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $startLine++;
        }
        DB::connection('pgsql_admin')->table('nodes')->insert($chunks);

        // Legacy blob migrated — remove it so the book is the single source.
        if ($legacyHtml !== null && $homeRow) {
            unset($settings['about_html']);
            DB::connection('pgsql_admin')->table('library')
                ->where('book', $sanitized)
                ->update(['page_settings' => $settings ? json_encode($settings) : null]);
        }
    }

    private function generateAccountBookIfNeeded(string $username, bool $inline = false): void
    {
        $sanitizedUsername = $this->sanitizeUsername($username);
        $bookName = $sanitizedUsername . 'Account';

        $account = DB::connection('pgsql_admin')->table('library')->where('book', $bookName)->first();
        if (!$account) {
            $this->generateAccountBook($username);
            return;
        }

        // Existing-but-stale rebuilds run after the response on the page-view
        // path (serve the current render now); ensureAccountBookFresh passes
        // inline because the Money overlay reads the book immediately after.
        $regen = $inline
            ? fn () => $this->generateAccountBook($username)
            : fn () => $this->deferRegen($bookName, fn () => $this->generateAccountBook($username));

        // Markup-version tripwire: the stored render outlives code changes to
        // the balance card's HTML (it only regenerates on billing mutations).
        // 'tier-radio' marks the current markup generation — bump this token
        // when the card's structure changes again.
        $card = DB::connection('pgsql_admin')->table('nodes')
            ->where('book', $bookName)
            ->where('node_id', $bookName . '_balance_card')
            ->value('content');
        if ($card !== null && !str_contains($card, 'tier-radio')) {
            $regen();
            return;
        }

        $newest = $this->maxAccountInputTimestamp($username);
        if ($newest !== null && $newest > (int) ($account->timestamp ?? 0)) {
            Log::info('Regenerating account book' . ($inline ? '' : ' after response') . ': billing data is newer than the account book.', [
                'username' => $username,
                'newest_billing_ts' => $newest,
                'account_book_ts' => $account->timestamp,
            ]);
            $regen();
        }
    }

    public function generateUserHomeBook(string $username, ?bool $currentUserIsOwner = null, string $visibility = 'public'): array
    {
        // Sanitize username for book IDs (removes spaces)
        $sanitizedUsername = $this->sanitizeUsername($username);

        // Determine book name based on visibility - use sanitized username
        $bookName = $visibility === 'private' ? $sanitizedUsername . 'Private' : $sanitizedUsername;

        // Query database using actual username for creator field.
        // realBooksQuery uses the admin connection to bypass RLS - trusted
        // backend operation (RLS blocks private books when called from auth
        // controller after token transfer).
        $records = $this->realBooksQuery($username)
            ->select(['book', 'title', 'author', 'year', 'publisher', 'journal', 'bibtex', 'created_at'])
            ->where('visibility', $visibility)
            // NULLS LAST: Postgres DESC defaults to NULLS FIRST, so a row a raw
            // insert path forgot to stamp would pin to the top of the feed.
            ->orderByRaw('created_at DESC NULLS LAST')
            ->get();

        // (Highlights/cites are now in normalized tables, not preserved from old
        // card nodes — the old raw_json lookup map this built was unused, so it's
        // gone. Regeneration no longer reads raw_json.)

        // User home pages use admin connection - trusted backend operation
        // Safe because: PHP controls book name, only affects user home pages, user verified above
        // Server clock, never maxed with client-supplied member timestamps —
        // see generateAllUserHomeBook for why the old inflation defeated the
        // freshness guard.
        $homeTs = (int) round(microtime(true) * 1000);

        // The public home book row doubles as the user's PROFILE row: its
        // title/note back the editable "{user}'s library" heading and bio, and
        // page_settings the hero customization. Preserve an existing title on
        // regeneration — the default is only for the first mint. (`note` and
        // `page_settings` survive because they are absent from this column
        // list; keep it that way.)
        $existingTitle = DB::connection('pgsql_admin')->table('library')
            ->where('book', $bookName)->value('title');

        $chunks = [];

        $positionId = 100;
        // Use passed parameter if provided, otherwise check current auth state (compare sanitized)
        $isOwner = $currentUserIsOwner !== null ? $currentUserIsOwner : (Auth::check() && $this->sanitizeUsername(Auth::user()->name) === $sanitizedUsername);

        foreach ($records as $i => $record) {
            $newChunk = $this->generateLibraryCardChunk($record, $bookName, $positionId, $isOwner, false, $i);
            // Note: hypercites/hyperlights preservation removed - these are now in normalized tables
            $chunks[] = $newChunk;
            $positionId++;
        }

        if ($records->isEmpty()) {
             $chunks[] = $this->generateLibraryCardChunk(null, $bookName, 1, $isOwner, true, 0, $visibility);
        }

        // Cards are built ABOVE; the swap itself is one short transaction so a
        // concurrent reader (the rebuild can run after the response, racing the
        // page's own /initial fetch) sees the old feed or the new feed — never
        // a half-deleted one.
        DB::connection('pgsql_admin')->transaction(function () use ($bookName, $sanitizedUsername, $visibility, $username, $existingTitle, $homeTs, $chunks) {
            DB::connection('pgsql_admin')->table('library')->updateOrInsert(
                ['book' => $bookName],
                [
                    'author' => null, 'title' => $existingTitle ?: $username . "'s library", 'visibility' => $visibility, 'listed' => false, 'creator' => $username,
                    'creator_token' => null,
                    'raw_json' => json_encode(['type' => 'user_home', 'username' => $username, 'sanitized_username' => $sanitizedUsername, 'visibility' => $visibility]),
                    'timestamp' => $homeTs, 'updated_at' => now(), 'created_at' => now(),
                ]
            );

            DB::connection('pgsql_admin')->table('nodes')->where('book', $bookName)->delete();

            // Invalidate ALL sorted variants when the default book is
            // regenerated (explicit names, never LIKE; a change to this
            // visibility stales the 'all' variants too — the old
            // one-directional delete left them stale forever).
            $variantNames = UserHomeBookNames::sortedVariantNames($sanitizedUsername);
            DB::connection('pgsql_admin')->table('nodes')->whereIn('book', $variantNames)->delete();
            DB::connection('pgsql_admin')->table('library')->whereIn('book', $variantNames)->delete();

            foreach (array_chunk($chunks, 500) as $batch) {
                DB::connection('pgsql_admin')->table('nodes')->insert($batch);
            }
        });

        return ['success' => true, 'count' => count($chunks)];
    }

    public function addBookToUserPage(string $username, PgLibrary $bookRecord)
    {
        $sanitizedUsername = $this->sanitizeUsername($username);
        $visibility = $bookRecord->visibility ?? 'public';
        $bookName = $visibility === 'private' ? $sanitizedUsername . 'Private' : $sanitizedUsername;
        $allBookName = $sanitizedUsername . 'All';
        $admin = DB::connection('pgsql_admin');
        $isOwner = Auth::check() && $this->sanitizeUsername(Auth::user()->name) === $sanitizedUsername;
        $nowMs = round(microtime(true) * 1000);

        // 1. Insert into the visibility-specific home book.
        // Drop any empty-state card AND any pre-existing card for this book so
        // the insert is idempotent (defends against inconsistent prior state).
        $admin->table('nodes')
            ->where('book', $bookName)
            ->whereIn('node_id', [
                $bookName . '_empty_card',
                $bookName . '_' . $bookRecord->book . '_card',
            ])
            ->delete();

        $minStartLine = $admin->table('nodes')
            ->where('book', $bookName)
            ->where('startLine', '>', 0)
            ->min('startLine');
        $newStartLine = ($minStartLine !== null) ? $minStartLine - 1 : 100;

        if ($newStartLine < 1) {
            $this->generateUserHomeBook($username, $isOwner, $visibility);
        } else {
            $chunk = $this->generateLibraryCardChunk($bookRecord, $bookName, $newStartLine, $isOwner, false, -1);
            $admin->table('nodes')->insert($chunk);
            // Server clock only — maxing with the book's client-supplied
            // timestamp let one skewed clock inflate the home timestamp past
            // every later addition (permanently defeating the freshness guard).
            $admin->table('library')->where('book', $bookName)->update(['timestamp' => (int) $nowMs]);
        }

        // 2. Insert into the All book (only if it already exists; otherwise next-visit regen handles it)
        if ($admin->table('library')->where('book', $allBookName)->exists()) {
            $admin->table('nodes')
                ->where('book', $allBookName)
                ->whereIn('node_id', [
                    $allBookName . '_empty_card',
                    $allBookName . '_' . $bookRecord->book . '_card',
                ])
                ->delete();

            $allMinStartLine = $admin->table('nodes')
                ->where('book', $allBookName)
                ->where('startLine', '>', 0)
                ->min('startLine');
            $allNewStartLine = ($allMinStartLine !== null) ? $allMinStartLine - 1 : 100;

            if ($allNewStartLine < 1) {
                $this->generateAllUserHomeBook($username);
            } else {
                $isPrivate = ($visibility === 'private');
                $allChunk = (new LibraryCardGenerator())->generateLibraryCardChunk(
                    $bookRecord, $allBookName, $allNewStartLine, $isOwner, false, -1, 'public', false, $isPrivate
                );
                $admin->table('nodes')->insert($allChunk);
                $admin->table('library')->where('book', $allBookName)->update(['timestamp' => (int) $nowMs]);
            }
        }

        // 3. Invalidate sorted variants for both this visibility and 'all'
        (new ShelfCacheInvalidator())->flushUserHomeSortedVariants($username, [$visibility, 'all']);

        return ['success' => true];
    }

    /**
     * Move a single library card between the user's public and private home books.
     * O(1) replacement for the previous "regenerate both home books" path on visibility toggles.
     */
    public function moveBookBetweenHomeBooks(string $username, PgLibrary $bookRecord, string $oldVisibility, string $newVisibility): array
    {
        if ($oldVisibility === $newVisibility) {
            return ['success' => true, 'noop' => true];
        }

        $sanitizedUsername = $this->sanitizeUsername($username);
        $oldHome = $oldVisibility === 'private' ? $sanitizedUsername . 'Private' : $sanitizedUsername;
        $newHome = $newVisibility === 'private' ? $sanitizedUsername . 'Private' : $sanitizedUsername;
        $allHome = $sanitizedUsername . 'All';
        $admin = DB::connection('pgsql_admin');
        $nowMs = round(microtime(true) * 1000);
        $isOwner = Auth::check() && $this->sanitizeUsername(Auth::user()->name) === $sanitizedUsername;

        // 1. Remove the card from the old home book
        $oldNodeId = $oldHome . '_' . $bookRecord->book . '_card';
        $admin->table('nodes')
            ->where('book', $oldHome)
            ->where('node_id', $oldNodeId)
            ->delete();

        // If old home now has no real cards, drop in an empty-state card
        $oldRealCardCount = $admin->table('nodes')
            ->where('book', $oldHome)
            ->where('node_id', '!=', $oldHome . '_empty_card')
            ->count();
        if ($oldRealCardCount === 0) {
            $admin->table('nodes')
                ->where('book', $oldHome)
                ->where('node_id', $oldHome . '_empty_card')
                ->delete();
            $emptyChunk = $this->generateLibraryCardChunk(null, $oldHome, 1, $isOwner, true, 0, $oldVisibility);
            $admin->table('nodes')->insert($emptyChunk);
        }

        // 2. Insert the card into the new home book at minStartLine - 1
        // Drop any existing empty-state card so it doesn't block placement,
        // and any pre-existing card for this book in the destination so the
        // insert is idempotent (defends against inconsistent prior state).
        $admin->table('nodes')
            ->where('book', $newHome)
            ->whereIn('node_id', [
                $newHome . '_empty_card',
                $newHome . '_' . $bookRecord->book . '_card',
            ])
            ->delete();

        $minStartLine = $admin->table('nodes')
            ->where('book', $newHome)
            ->where('startLine', '>', 0)
            ->min('startLine');
        $newStartLine = ($minStartLine !== null) ? $minStartLine - 1 : 100;

        if ($newStartLine < 1) {
            // Position space exhausted — fall back to full regen of the new home
            $this->generateUserHomeBook($username, $isOwner, $newVisibility);
        } else {
            $newChunk = $this->generateLibraryCardChunk($bookRecord, $newHome, $newStartLine, $isOwner, false, -1);
            $admin->table('nodes')->insert($newChunk);
        }

        // 3. Update the All-book card's isPrivate flag (if the All book exists)
        $allNodeId = $allHome . '_' . $bookRecord->book . '_card';
        $allChunk = $admin->table('nodes')
            ->where('book', $allHome)
            ->where('node_id', $allNodeId)
            ->first();

        if ($allChunk) {
            $isPrivate = ($newVisibility === 'private');
            $newContent = (new LibraryCardGenerator())->generateLibraryCardHtml(
                $bookRecord, $allChunk->startLine, $isOwner, $allNodeId, false, $isPrivate
            );
            $newPlainText = strip_tags($this->generateCitationHtml($bookRecord));
            $admin->table('nodes')->where('id', $allChunk->id)->update([
                'content' => $newContent,
                'plainText' => $newPlainText,
                'updated_at' => now(),
            ]);
        }

        // 4. Bump library timestamps so client IndexedDB caches refetch.
        // Server clock only — see addBookToUserPage.
        $admin->table('library')
            ->whereIn('book', [$oldHome, $newHome, $allHome])
            ->update(['timestamp' => (int) $nowMs]);

        // 5. Invalidate sorted variants for both visibilities and 'all'
        (new ShelfCacheInvalidator())->flushUserHomeSortedVariants($username, [$oldVisibility, $newVisibility, 'all']);

        return ['success' => true];
    }

    /**
     * Does this library row belong in the user's home feeds at all? Mirrors
     * realBooksQuery's predicate for a single record. Guards the upsert arm
     * of updateBookOnUserPage — without it, syncing a sub-book or a generated
     * book would MINT a feed card for it.
     */
    private function qualifiesForUserFeed(string $sanitizedUsername, PgLibrary $bookRecord): bool
    {
        $book = (string) $bookRecord->book;
        $visibility = $bookRecord->visibility ?? 'public';

        return !str_contains($book, '/')
            && !str_starts_with($book, 'shelf_')
            && !in_array($book, UserHomeBookNames::allGeneratedNames($sanitizedUsername), true)
            && in_array($visibility, ['public', 'private'], true);
    }

    public function updateBookOnUserPage(string $username, PgLibrary $bookRecord)
    {
        // Sanitize username for book IDs
        $sanitizedUsername = $this->sanitizeUsername($username);

        // Determine which book to update based on visibility
        $visibility = $bookRecord->visibility ?? 'public';
        $bookName = $visibility === 'private' ? $sanitizedUsername . 'Private' : $sanitizedUsername;

        // Use new node_id pattern to find the card.
        // pgsql_admin like every other home-book path (the {u}All lookup below
        // always was): the RLS-scoped default connection hides {u}Private's
        // nodes outside an owner session, so this lookup silently returned
        // nothing, the timestamp bump below never ran, and the next /u/ page
        // view saw "a library book is newer than the home book" forever —
        // paying the failsafe FULL card rebuild inline on every visit.
        $expectedNodeId = $bookName . '_' . $bookRecord->book . '_card';
        $chunkToUpdate = DB::connection('pgsql_admin')->table('nodes')
            ->where('book', $bookName)
            ->where('node_id', $expectedNodeId)
            ->first();

        // UPSERT: no card yet means this book was created by a path that
        // bypassed addBookToUserPage (imports, URL imports, beacon sync,
        // LibraryService::create — whose syncHomepage lands here and used to
        // no-op). Delegate to addBookToUserPage, which inserts into both home
        // books and flushes the sorted variants. First drop any stray card in
        // the OTHER visibility's home book (a visibility change that skipped
        // moveBookBetweenHomeBooks would otherwise leave a duplicate).
        if (!$chunkToUpdate && $this->qualifiesForUserFeed($sanitizedUsername, $bookRecord)) {
            $otherBook = $visibility === 'private' ? $sanitizedUsername : $sanitizedUsername . 'Private';
            DB::connection('pgsql_admin')->table('nodes')
                ->where('book', $otherBook)
                ->where('node_id', $otherBook . '_' . $bookRecord->book . '_card')
                ->delete();

            return $this->addBookToUserPage($username, $bookRecord);
        }

        if ($chunkToUpdate) {
            $isOwner = Auth::check() && $this->sanitizeUsername(Auth::user()->name) === $sanitizedUsername;
            $newContent = $this->generateLibraryCardHtml($bookRecord, $chunkToUpdate->startLine, $isOwner, $expectedNodeId);
            $newPlainText = strip_tags($this->generateCitationHtml($bookRecord));

            DB::connection('pgsql_admin')->table('nodes')->where('id', $chunkToUpdate->id)->update([
                'content' => $newContent,
                'plainText' => $newPlainText,
                'updated_at' => now(),
            ]);

            // Server clock only — see addBookToUserPage.
            DB::connection('pgsql_admin')->table('library')
                ->where('book', $bookName)
                ->update(['timestamp' => (int) round(microtime(true) * 1000)]);
        }

        // Also update the card in the "All" book if it exists
        $allBookName = $sanitizedUsername . 'All';
        $allNodeId = $allBookName . '_' . $bookRecord->book . '_card';
        $allChunk = DB::connection('pgsql_admin')->table('nodes')
            ->where('book', $allBookName)
            ->where('node_id', $allNodeId)
            ->first();

        if ($allChunk) {
            $isOwner = Auth::check() && $this->sanitizeUsername(Auth::user()->name) === $sanitizedUsername;
            $isPrivate = ($bookRecord->visibility === 'private');
            $newContent = (new LibraryCardGenerator())->generateLibraryCardHtml($bookRecord, $allChunk->startLine, $isOwner, $allNodeId, false, $isPrivate);
            $newPlainText = strip_tags($this->generateCitationHtml($bookRecord));

            DB::connection('pgsql_admin')->table('nodes')->where('id', $allChunk->id)->update([
                'content' => $newContent,
                'plainText' => $newPlainText,
                'updated_at' => now(),
            ]);

            // Server clock only — see addBookToUserPage.
            DB::connection('pgsql_admin')->table('library')
                ->where('book', $allBookName)
                ->update(['timestamp' => (int) round(microtime(true) * 1000)]);
        }

        // A card update means card-relevant metadata changed, and the sorted
        // variants cache rendered cards — flush them or `{u}_all_author`
        // keeps the old title/author (and the old ordering) forever
        // (title/author variants never self-expire; only connected/lit do).
        if ($chunkToUpdate || $allChunk) {
            (new ShelfCacheInvalidator())->flushUserHomeSortedVariants($username, [$visibility, 'all']);
        }

        return ['success' => true];
    }

    /**
     * Generate the Account book with balance, tier, and transaction history.
     */
    public function generateAccountBook(string $username): array
    {
        $sanitizedUsername = $this->sanitizeUsername($username);
        $bookName = $sanitizedUsername . 'Account';
        $now = Carbon::now();
        $admin = DB::connection('pgsql_admin');

        // Account book timestamp must be >= the newest billing input it
        // incorporates, so the freshness guard (maxAccountInputTimestamp >
        // account.timestamp) is self-stable — regenerates once, then settles.
        $accountTs = max((int) round(microtime(true) * 1000), $this->maxAccountInputTimestamp($username) ?? 0);

        // Fetch user billing data
        $user = $admin->table('users')->where('name', $username)->first();
        $credits = (float) ($user->credits ?? 0);
        $debits = (float) ($user->debits ?? 0);
        $balance = $credits - $debits;

        // Tier info
        $status = $user->status ?? 'budget';
        $tiers = config('services.billing_tiers', []);
        $tier = $tiers[$status] ?? $tiers['budget'] ?? ['multiplier' => 1.5, 'label' => 'Budget'];
        $tierLabel = $tier['label'] ?? ucfirst($status);
        $multiplier = $tier['multiplier'] ?? 1.5;

        // Fetch ledger entries
        $ledgerEntries = $admin->table('billing_ledger')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $chunks = [];
        $positionId = 100;

        // Chunk 1 — Balance header
        $balanceClass = $balance >= 0 ? 'balance-positive' : 'balance-negative';
        $balanceFormatted = number_format(abs($balance), 2);
        $balanceSign = $balance < 0 ? '-' : '';
        $creditsFormatted = number_format($credits, 2);
        $debitsFormatted = number_format($debits, 2);
        $balanceNodeId = $bookName . '_balance_card';
        $chunks[] = [
            'book' => $bookName, 'chunk_id' => 0, 'startLine' => $positionId, 'node_id' => $balanceNodeId, 'footnotes' => null,
            'content' => '<p class="totalCredit' . ($balance < 0 ? ' totalCredit-negative' : '') . '" id="' . $positionId . '" data-node-id="' . $balanceNodeId . '">'
                . '<strong class="' . $balanceClass . '">Balance: ' . $balanceSign . '$' . $balanceFormatted . '</strong>'
                . '<br><span>Debits: $' . $debitsFormatted . '</span>'
                . '<br><span>Credits: $' . $creditsFormatted . '</span>'
                . '<br><strong>Tier:</strong> ' . e($tierLabel) . ' (' . e($multiplier) . '&times;)'
                . ' <span class="tier-selector" data-current-tier="' . e($status) . '">&#9660;</span>'
                . '<span class="tier-dropdown hidden">'
                .   '<span class="tier-option' . ($status === 'budget' ? ' active' : '') . '" data-tier="budget">'
                .     '<span class="tier-radio" aria-hidden="true"></span>'
                .     '<span class="tier-option-text"><strong>Budget</strong> (1.5&times;)'
                .     '<br><em>Cover the cost of OCR API for PDF conversion, LLM compute for Citation Reviews, plus some web-hosting.</em></span>'
                .   '</span>'
                .   '<span class="tier-option' . ($status === 'solidarity' ? ' active' : '') . '" data-tier="solidarity">'
                .     '<span class="tier-radio" aria-hidden="true"></span>'
                .     '<span class="tier-option-text"><strong>Solidarity</strong> (2&times;)'
                .     '<br><em>Cover costs and help me eat.</em></span>'
                .   '</span>'
                .   '<span class="tier-option' . ($status === 'capitalist' ? ' active' : '') . '" data-tier="capitalist">'
                .     '<span class="tier-radio" aria-hidden="true"></span>'
                .     '<span class="tier-option-text"><strong>Honest Capitalist (rare)</strong> (5&times;)'
                .     '<br><em>If you are a capitalist firm or large institution, please pay accordingly. Or if you just wanna support more, that&#39;s based AF comrade &#129297;&#129297;&#129297;&#9994;&#9994;&#9994;</em></span>'
                .   '</span>'
                . '</span>'
                . '<br><a href="#" class="stripe-topup" data-topup-amount="5">Top Up</a>'
                . '</p>',
            'plainText' => "Balance: {$balanceSign}\${$balanceFormatted} Credits: \${$creditsFormatted} Debits: \${$debitsFormatted} Tier: {$tierLabel} ({$multiplier}×)",
            'type' => 'p', 'created_at' => $now, 'updated_at' => $now,
        ];
        $positionId++;

        // Chunks 3+ — Transaction history
        if ($ledgerEntries->isEmpty()) {
            $emptyNodeId = $bookName . '_empty_ledger';
            $chunks[] = [
                'book' => $bookName, 'chunk_id' => 0, 'startLine' => $positionId, 'node_id' => $emptyNodeId, 'footnotes' => null,
                'content' => '<p class="ledgerEntry" id="' . $positionId . '" data-node-id="' . $emptyNodeId . '"><em>No transactions yet.</em></p>',
                'plainText' => 'No transactions yet.', 'type' => 'p', 'created_at' => $now, 'updated_at' => $now,
            ];
        } else {
            foreach ($ledgerEntries as $entry) {
                $isCredit = $entry->type === 'credit';
                $sign = $isCredit ? '+' : '-';
                $amt = number_format((float) $entry->amount, 2);
                $desc = e($entry->description);
                $cat = e($entry->category);
                $date = Carbon::parse($entry->created_at)->format('j M Y, H:i');
                $entryNodeId = $bookName . '_' . $entry->id;

                $chunks[] = [
                    'book' => $bookName, 'chunk_id' => floor(count($chunks) / 100), 'startLine' => $positionId, 'node_id' => $entryNodeId, 'footnotes' => null,
                    'content' => '<p class="ledgerEntry" id="' . $positionId . '" data-node-id="' . $entryNodeId . '">'
                        . '<span>' . $sign . '$' . $amt . '</span>'
                        . ' &middot; ' . $desc
                        . ' &middot; ' . $cat
                        . ' &middot; ' . e($date)
                        . '</p>',
                    'plainText' => "{$sign}\${$amt} · {$entry->description} · {$entry->category} · {$date}",
                    'type' => 'p', 'created_at' => $now, 'updated_at' => $now,
                ];
                $positionId++;
            }
        }

        // Nodes are built ABOVE; one short transaction swaps the book so a
        // concurrent reader (the rebuild can run after the response) never
        // sees it half-deleted.
        $admin->transaction(function () use ($admin, $bookName, $sanitizedUsername, $username, $accountTs, $chunks) {
            $admin->table('library')->updateOrInsert(
                ['book' => $bookName],
                [
                    'author' => null, 'title' => $username . "'s account", 'visibility' => 'private', 'listed' => false, 'creator' => $username,
                    'creator_token' => null,
                    'raw_json' => json_encode(['type' => 'user_account', 'username' => $username, 'sanitized_username' => $sanitizedUsername]),
                    'timestamp' => $accountTs, 'updated_at' => now(), 'created_at' => now(),
                ]
            );

            $admin->table('nodes')->where('book', $bookName)->delete();

            foreach (array_chunk($chunks, 500) as $batch) {
                $admin->table('nodes')->insert($batch);
            }
        });

        return ['success' => true, 'count' => count($chunks)];
    }

    private function generateLibraryCardChunk($record, string $bookName, int $positionId, bool $isOwner, bool $isEmpty = false, int $index = 0, string $visibility = 'public', bool $locked = false, bool $isPrivate = false)
    {
        return (new LibraryCardGenerator())->generateLibraryCardChunk($record, $bookName, $positionId, $isOwner, $isEmpty, $index, $visibility, $locked, $isPrivate);
    }

    private function generateLibraryCardHtml($record, int $positionId, bool $isOwner, string $nodeId, bool $locked = false, bool $isPrivate = false): string
    {
        return (new LibraryCardGenerator())->generateLibraryCardHtml($record, $positionId, $isOwner, $nodeId, $locked, $isPrivate);
    }

    private function generateCitationHtml($record)
    {
        return (new LibraryCardGenerator())->generateCitationHtml($record);
    }

    /**
     * Render a sorted view of the user's public or private library.
     * Creates a synthetic book with nodes sorted by the requested criteria.
     */
    public function renderSorted(Request $request)
    {
        $request->validate([
            'visibility' => 'required|string|in:public,private,all',
            'sort' => 'required|string|in:recent,connected,lit,title,author',
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $username = $user->name;
        $sanitizedUsername = $this->sanitizeUsername($username);
        $visibility = $request->visibility;
        $sort = $request->sort;

        // "recent" = the default home book, no synthetic needed — but it must EXIST. Only the
        // /u/ page render used to generate it, so a caller that never rendered that page
        // (the mega-reader's library rail) was handed the id of a book with no nodes.
        if ($sort === 'recent') {
            if ($visibility === 'all') {
                $bookName = $sanitizedUsername . 'All';
                $this->generateAllUserHomeBookIfNeeded($username);
            } elseif ($visibility === 'private') {
                $bookName = $sanitizedUsername . 'Private';
                $this->generateUserHomeBookIfNeeded($username, true, 'private');
            } else {
                $bookName = $sanitizedUsername;
                $this->generateUserHomeBookIfNeeded($username, true, 'public');
            }
            return response()->json(['bookId' => $bookName]);
        }

        return $this->renderSortedFeed($username, $sanitizedUsername, $visibility, $sort, true);
    }

    /**
     * Public sorted render of a user's public library (no auth required).
     * Mirrors renderSorted() but resolves user by username, hardcodes public visibility.
     */
    public function publicRenderSorted(Request $request, string $username)
    {
        $request->validate([
            'sort' => 'required|string|in:recent,connected,lit,title,author',
        ]);

        $user = \App\Models\User::findByNamePublic($username);
        if (!$user) {
            return response()->json(['error' => 'User not found'], 404);
        }

        $actualUsername = $user->name;
        $sanitizedUsername = $this->sanitizeUsername($actualUsername);
        $sort = $request->sort;

        // "recent" = default book, no synthetic needed
        if ($sort === 'recent') {
            return response()->json(['bookId' => $sanitizedUsername]);
        }

        return $this->renderSortedFeed($actualUsername, $sanitizedUsername, 'public', $sort, false);
    }

    /**
     * The shared body of renderSorted()/publicRenderSorted(). Owner and public
     * differ only in: which visibilities are included ('all' is owner-only),
     * the isOwner/isPrivate card flags, and the synthetic row's visibility.
     */
    private function renderSortedFeed(string $username, string $sanitizedUsername, string $visibility, string $sort, bool $isOwner)
    {
        $syntheticBookId = $sanitizedUsername . '_' . $visibility . '_' . $sort;

        // Check cache — a ranking sort's order changes behind the render, so it
        // expires; title/author/recent stay cached as before.
        if (DB::connection('pgsql_admin')->table('nodes')->where('book', $syntheticBookId)->exists()
            && ! ConnectionRefresher::cachedRenderIsStale($syntheticBookId, $sort)) {
            return response()->json(['bookId' => $syntheticBookId]);
        }

        // Fetch + sort — realBooksQuery is the one membership predicate
        // (crucially it also excludes the OTHER sorted-variant rows, which
        // used to render as phantom "…'s library (title)" cards here).
        $query = $this->realBooksQuery($username)
            ->select(['book', 'title', 'author', 'year', 'publisher', 'journal', 'bibtex', 'created_at', 'total_highlights', 'hypercite_connections', 'reference_connections', 'visibility']);

        if ($visibility === 'all') {
            $query->whereIn('visibility', ['public', 'private']);
        } else {
            $query->where('visibility', $visibility);
        }

        $records = $query->get();

        $records = match ($sort) {
            'title' => $records->sortBy(fn($r) => \App\Support\FeedSortKey::for($r->title)),
            'author' => $records->sortBy(fn($r) => \App\Support\FeedSortKey::for($r->author)),
            // Same definition as the shelf feeds — see ConnectionCountQuery.
            'connected' => ConnectionCountQuery::sortConnected($records),
            'lit' => ConnectionCountQuery::sortLit($records),
            default => $records->sortByDesc('created_at'),
        };
        $records = $records->values();

        // Create synthetic library entry + nodes
        DB::connection('pgsql_admin')->table('library')->updateOrInsert(
            ['book' => $syntheticBookId],
            [
                'title' => $username . "'s library ({$sort})",
                'visibility' => $visibility === 'all' ? 'private' : $visibility,
                'listed' => false,
                'creator' => $username,
                'creator_token' => null,
                'raw_json' => json_encode(['type' => 'user_home_sorted', 'username' => $username, 'visibility' => $visibility, 'sort' => $sort]),
                'timestamp' => round(microtime(true) * 1000),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        DB::connection('pgsql_admin')->table('nodes')->where('book', $syntheticBookId)->delete();

        $generator = new LibraryCardGenerator();
        $chunks = [];
        $positionId = 100;
        foreach ($records as $i => $record) {
            $isPrivate = ($isOwner && $visibility === 'all' && ($record->visibility ?? 'public') === 'private');
            $chunks[] = $generator->generateLibraryCardChunk($record, $syntheticBookId, $positionId, $isOwner, false, $i, 'public', false, $isPrivate);
            $positionId++;
        }
        if ($records->isEmpty()) {
            $chunks[] = $generator->generateLibraryCardChunk(null, $syntheticBookId, 1, $isOwner, true, 0, $visibility === 'all' ? 'public' : $visibility);
        }
        foreach (array_chunk($chunks, 500) as $batch) {
            DB::connection('pgsql_admin')->table('nodes')->insert($batch);
        }

        return response()->json(['bookId' => $syntheticBookId]);
    }

    /**
     * ProfilePage wrapping a Person, for a /u/{name} page.
     *
     * User pages carried no structured data at all, so to a crawler a profile
     * was an untyped page that happened to mention a name — nothing tied the
     * person to the texts they published. ProfilePage + Person is the type that
     * does, and it is where a creator's own external links would belong once
     * they exist as a field.
     *
     * `url` is the canonical already computed by the caller, so a shelf deep
     * link never advertises itself as the person's identity; the Person's own
     * @id always points at the bare profile.
     */
    private function buildUserJsonLd(
        string $username,
        ?string $title,
        string $description,
        string $canonicalUrl,
    ): array {
        $profileUrl = url(UsernameKey::profileUrl($username));

        return [
            '@context' => 'https://schema.org',
            '@type' => 'ProfilePage',
            'url' => $canonicalUrl,
            'name' => $title ?: $username,
            'description' => $description,
            'mainEntity' => [
                '@type' => 'Person',
                '@id' => $profileUrl . '#person',
                'name' => $username,
                'url' => $profileUrl,
            ],
            'isPartOf' => [
                '@type' => 'WebSite',
                '@id' => url('/') . '#website',
                'url' => url('/'),
                'name' => 'Hyperlit',
            ],
            'breadcrumb' => [
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    [
                        '@type' => 'ListItem',
                        'position' => 1,
                        'name' => 'Hyperlit',
                        'item' => url('/'),
                    ],
                    [
                        '@type' => 'ListItem',
                        'position' => 2,
                        'name' => $title ?: $username,
                        'item' => $profileUrl,
                    ],
                ],
            ],
        ];
    }

}
