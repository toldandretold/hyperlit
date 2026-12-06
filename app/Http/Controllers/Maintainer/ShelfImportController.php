<?php

namespace App\Http\Controllers\Maintainer;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Maintainer\Concerns\BuildsImportLanes;
use App\Http\Controllers\Maintainer\Concerns\ServesConversionLint;
use App\Jobs\JournalImportActionJob;
use App\Models\ArchiveSource;
use App\Services\Archives\ShelfSlugResolver;
use App\Services\Conversion\ImportConsoleScope;
use App\Services\Conversion\ReconvertQueue;
use App\Services\JournalHarvest\HtmlLaneCreator;
use App\Services\SourceHarvest\HarvestShelf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * /maintainer/shelf-import — the journal-import console generalized to a SHELF:
 * assess the works collected on any public shelf (above all the "Cited by:"
 * shelves the hypercite console's bulk import fills) with the same three-pane
 * workflow — article list with sibling LANES nested, the produced book framed
 * beside its original source, promote / reconvert / flag actions.
 *
 * A thin sibling of JournalImportController: the lane payload, the run
 * machinery (collision guard, run row, re-attach, drain count) and the
 * conversion-lint endpoints all come from the shared BuildsImportLanes and
 * ServesConversionLint traits, written against an ImportConsoleScope, and the
 * actions dispatch the SAME JournalImportActionJob. promote/resolve/runStatus
 * are book- or run-keyed, so the frontend keeps calling the journal-import
 * endpoints for those. What is the shelf's own: which books are in scope, how
 * a target is validated, the archive page record. Journal-registry actions
 * (enumerate, import_all) have no meaning here and are refused.
 *
 * URL identity: `/maintainer/shelf-import/{uuid}` — shelf slugs are only
 * unique per creator, same reasoning as the hypercite console. A journal slug
 * is accepted as a convenience alias and redirects to that journal's
 * "Cited by:" shelf when one exists.
 *
 * Web routes: admin gated by the `admin.page` route middleware, non-admins 404 (house pattern).
 * API routes sit behind auth:sanctum + admin in routes/api.php.
 */
class ShelfImportController extends Controller
{
    use BuildsImportLanes;
    use ServesConversionLint;

    /** The article actions a shelf scope can fire — no journal-registry actions. */
    private const ACTIONS = ['import', 'reconvert_html', 'refetch_html', 'reconvert_all'];

    /**
     * Actions scoped to the whole SHELF rather than one article.
     *
     * Only one so far, and it is the reason this concept exists here at all: `reconvert_all`
     * rewrites the nodes of every book on the shelf, so unlike every other action here it cannot
     * be allowed to interleave with a per-article action on the same shelf.
     */
    private const SHELF_ACTIONS = ['reconvert_all'];

    /** Public shelf by uuid, or null. Same rule as HyperciteConsoleController::shelfScope. */
    private function publicShelf(string $id): ?object
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return DB::connection('pgsql_admin')->table('shelves')
            ->where('id', $id)
            ->where('visibility', 'public')
            ->first();
    }

    protected function consoleScope(string $key): ?ImportConsoleScope
    {
        $shelf = $this->publicShelf($key);

        return $shelf ? ImportConsoleScope::shelf($shelf) : null;
    }

    protected function scopeNotFound(): JsonResponse
    {
        return response()->json(['message' => 'Shelf not found (or not public).'], 404);
    }

    /** GET /maintainer/shelf-import — pick a shelf. */
    public function index(Request $request)
    {
        return view('maintainer-shelf-import', ['shelfId' => null, 'shelfName' => null]);
    }

    /**
     * GET /maintainer/shelf-import/{id} — work one shelf. `{id}` is a shelf
     * uuid; slugs redirect as a readable-URL convenience, tried in order:
     * an ARCHIVE slug (archive_sources → its shelf), a public SHELF slug
     * (only when exactly one public shelf carries it — shelf slugs are
     * unique per creator, not globally), then a journal SLUG (that
     * journal's "Cited by:" shelf, when the hypercite console made one).
     */
    public function show(Request $request, string $id)
    {
        $shelf = $this->publicShelf($id);
        if (! $shelf) {
            $shelfId = app(ShelfSlugResolver::class)->shelfIdFor($id);
            if ($shelfId) {
                return redirect("/maintainer/shelf-import/{$shelfId}");
            }
            abort(404);
        }

        return view('maintainer-shelf-import', ['shelfId' => $shelf->id, 'shelfName' => $shelf->name]);
    }

    /**
     * GET /api/maintainer/shelf-import/shelves — the index payload: every
     * public shelf with its size and how much of it is canonical-linked
     * (assessable). System collection shelves float to the top — they are what
     * this console exists for — then by size.
     */
    public function shelves(Request $request)
    {
        $db = DB::connection('pgsql_admin');
        $systemPrefixes = [HarvestShelf::CITED_NAME_PREFIX, HarvestShelf::JOURNAL_NAME_PREFIX, HarvestShelf::NAME_PREFIX, HarvestShelf::CASE_NAME_PREFIX];

        $rows = $db->table('shelves as s')
            ->leftJoin('shelf_items as si', 'si.shelf_id', '=', 's.id')
            ->leftJoin('library as l', 'l.book', '=', 'si.book')
            ->where('s.visibility', 'public')
            ->groupBy('s.id', 's.name', 's.slug', 's.creator')
            ->select([
                's.id', 's.name', 's.slug', 's.creator',
                $db->raw('COUNT(si.book) as item_count'),
                $db->raw('COUNT(l.canonical_source_id) as linked_count'),
            ])
            ->get()
            ->map(fn ($s) => [
                'id'           => $s->id,
                'name'         => $s->name,
                'slug'         => $s->slug,
                'creator'      => $s->creator,
                'item_count'   => (int) $s->item_count,
                'linked_count' => (int) $s->linked_count,
                'is_system'    => (bool) collect($systemPrefixes)->first(fn ($p) => str_starts_with((string) $s->name, $p)),
            ])
            ->sortBy([['is_system', 'desc'], ['item_count', 'desc']])
            ->values();

        return response()->json(['shelves' => $rows]);
    }

    /**
     * GET /api/maintainer/shelf-import/{id}/articles — the shelf's works with
     * every imported LANE nested, same payload shape as journal-import's
     * `articles` (main.ts renders both). The work-list is the DISTINCT
     * canonicals behind the shelf's books; the lane query then joins on
     * canonical_source_id so siblings that are NOT on the shelf still appear —
     * comparing lanes is the workflow. Canonical-less shelf items (the normal
     * case for book:import-cases vacuum shelves) are appended as synthetic
     * standalone articles — one per book, nothing to fetch, no promote — so
     * the batch is still reviewable here lane by lane.
     */
    public function articles(Request $request, string $id, ReconvertQueue $queue)
    {
        $shelf = $this->publicShelf($id);
        if (! $shelf) {
            return response()->json(['message' => 'Shelf not found (or not public).'], 404);
        }

        $db = DB::connection('pgsql_admin');

        $itemCount = $db->table('shelf_items')->where('shelf_id', $shelf->id)->count();
        $canonicalIds = $this->shelfCanonicalIds($shelf->id);
        $unlinked = $itemCount - $db->table('shelf_items as si')
            ->join('library as l', 'l.book', '=', 'si.book')
            ->where('si.shelf_id', $shelf->id)
            ->whereNotNull('l.canonical_source_id')
            ->count();

        $rows = $db->table('canonical_source as cs')
            ->leftJoin('library as l', 'l.canonical_source_id', '=', 'cs.id')
            ->whereIn('cs.id', $canonicalIds)
            ->orderByRaw('cs.cited_by_count DESC NULLS LAST')
            ->orderBy('cs.id')
            ->select($this->laneSelectColumns())
            ->get();

        // Canonical-less shelf books (case bundles, hand imports): synthesize one
        // standalone "article" per book so a book:import-cases vacuum shelf is
        // reviewable here. canonical_id 'book:<id>' is deliberately NOT a uuid —
        // run()'s import validation refuses it, exactly right for a book with
        // nothing to re-fetch (fetchable computes false from the null doi/urls).
        // auto_version_book = the book itself: no false "needs approval" flag,
        // and ★ promote (canonical-only) stays disabled via is_version.
        $standalone = $db->table('shelf_items as si')
            ->join('library as l', 'l.book', '=', 'si.book')
            ->where('si.shelf_id', $shelf->id)
            ->whereNull('l.canonical_source_id')
            ->where('l.visibility', '!=', 'deleted')
            ->orderBy('si.added_at')
            ->get([
                'l.book', 'l.title', 'l.author', 'l.year', 'l.volume', 'l.issue',
                'l.has_nodes', 'l.listed', 'l.visibility', 'l.conversion_method',
                'l.foundation_source', 'l.completeness', 'l.completeness_reason',
                'l.pdf_url_status', 'l.created_at as lane_created_at',
            ])
            ->map(fn ($l) => (object) [
                'canonical_id'        => 'book:' . $l->book,
                'title'               => $l->title ?: $l->book,
                'author'              => $l->author,
                'year'                => $l->year,
                'volume'              => $l->volume,
                'issue'               => $l->issue,
                'doi'                 => null,
                'cited_by_count'      => null,
                'is_oa'               => false,
                'oa_url'              => null,
                'pdf_url'             => null,
                'auto_version_book'   => $l->book,
                'book'                => $l->book,
                'has_nodes'           => $l->has_nodes,
                'listed'              => $l->listed,
                'visibility'          => $l->visibility,
                'conversion_method'   => $l->conversion_method,
                'foundation_source'   => $l->foundation_source,
                'completeness'        => $l->completeness,
                'completeness_reason' => $l->completeness_reason,
                'pdf_url_status'      => $l->pdf_url_status,
                'lane_created_at'     => $l->lane_created_at,
            ]);

        $articles = $this->foldArticles($rows->concat($standalone), $this->openFlagCountsByBook(), $queue);

        return response()->json([
            // The in-flight shelf-wide run (so a reloaded page re-attaches its poll) and the
            // count of conversions still draining behind a finished reconvert_all — the same
            // two signals the journal console carries, from the same definition.
            ...$this->scopePayload(ImportConsoleScope::shelf($shelf)),
            'shelf' => [
                'id'             => $shelf->id,
                'name'           => $shelf->name,
                'slug'           => $shelf->slug,
                'creator'        => $shelf->creator,
                'item_count'     => $itemCount,
                'unlinked_count' => max(0, $unlinked),
                'public_page'    => "/u/{$shelf->creator}/shelf/{$shelf->slug}",
            ],
            'articles' => $articles,
        ]);
    }

    /** The distinct canonicals behind a shelf's books. */
    private function shelfCanonicalIds(string $shelfId): \Illuminate\Support\Collection
    {
        return DB::connection('pgsql_admin')->table('shelf_items as si')
            ->join('library as l', 'l.book', '=', 'si.book')
            ->where('si.shelf_id', $shelfId)
            ->whereNotNull('l.canonical_source_id')
            ->distinct()
            ->pluck('l.canonical_source_id');
    }

    /**
     * POST /api/maintainer/shelf-import/{id}/run — fire one ARTICLE action and
     * return its run id. Same validation, collision guard and job as
     * journal-import's run(); the run row carries shelf_id instead of
     * journal_source_id (the job is null-journal-safe for all three actions).
     * Journal-registry actions are refused: a shelf has no OpenAlex source to
     * enumerate and no eligibility queue to walk.
     */
    public function run(Request $request, string $id)
    {
        $shelf = $this->publicShelf($id);
        if (! $shelf) {
            return response()->json(['message' => 'Shelf not found (or not public).'], 404);
        }

        $action = (string) $request->input('action', 'import');
        if (in_array($action, ['enumerate', 'import_all'], true)) {
            return response()->json([
                'message' => "\"{$action}\" is a journal-registry action — not available for a shelf.",
            ], 422);
        }
        if (! in_array($action, self::ACTIONS, true)) {
            return response()->json(['message' => "Unknown action \"{$action}\"."], 422);
        }

        $lanes = (string) $request->input('lanes', 'both');
        if (! in_array($lanes, ['pdf', 'html', 'both'], true)) {
            return response()->json(['message' => 'lanes must be pdf, html or both.'], 422);
        }

        $db = DB::connection('pgsql_admin');
        $canonicalId = $request->input('canonical_id');
        $book = $request->input('book');
        $shelfScoped = in_array($action, self::SHELF_ACTIONS, true);

        // Validate the target up front so the operator gets a real error instead of a run row
        // that fails a second later on the worker.
        if ($shelfScoped) {
            // A shelf action names no article; its target IS the shelf, already resolved above.
            $canonicalId = null;
            $book = null;
        } elseif ($action === 'import') {
            $onShelf = $canonicalId
                && Str::isUuid((string) $canonicalId)
                && $this->shelfCanonicalIds($shelf->id)->contains($canonicalId);
            if (! $onShelf) {
                return response()->json(['message' => 'canonical_id must be a work of this shelf.'], 422);
            }
        } else {
            $lane = $book ? $db->table('library')->where('book', $book)->first() : null;
            if (! $lane) {
                return response()->json(['message' => 'Lane not found.'], 404);
            }
            if ($lane->foundation_source !== HtmlLaneCreator::FOUNDATION_SOURCE) {
                return response()->json([
                    'message' => 'Reconvert/re-fetch here is the HTML lane\'s path; a PDF lane reconverts from its own source.',
                ], 422);
            }
            $canonicalId = $lane->canonical_source_id;
        }

        // Per-target collision guard; a shelf-wide run excludes and is excluded by everything
        // else on the shelf — the same rule, from the same code, as the journal console.
        $scope = ImportConsoleScope::shelf($shelf);
        if ($inFlight = $this->inFlightRun($scope, self::SHELF_ACTIONS, $shelfScoped, $canonicalId, $book)) {
            return $this->joinedRunResponse($inFlight);
        }
        if ($refusal = $this->drainingRefusal($scope, $action)) {
            return $refusal;
        }

        return $this->startRun($scope, $request, $action, $lanes, $canonicalId, $book);
    }

    /**
     * GET /api/maintainer/shelf-import/{id}/archive — this shelf's archive
     * page record (archive_sources), or archive:null when it has none yet.
     */
    public function archive(Request $request, string $id)
    {
        $shelf = $this->publicShelf($id);
        if (! $shelf) {
            return response()->json(['message' => 'Shelf not found (or not public).'], 404);
        }

        $archive = ArchiveSource::where('shelf_id', $shelf->id)->first();

        return response()->json(['archive' => $archive ? $this->archivePayload($archive) : null]);
    }

    /**
     * POST /api/maintainer/shelf-import/{id}/archive — create or update the
     * archive page record: slug + display name + hand-written about copy +
     * the certified ★ (the homepage-listing human signal). Synchronous
     * one-row write, following the journal certify precedent. The shelf must
     * be public — same gate as the console itself, and the /a page's feed
     * only exists for a public shelf anyway.
     */
    public function saveArchive(Request $request, string $id)
    {
        $shelf = $this->publicShelf($id);
        if (! $shelf) {
            return response()->json(['message' => 'Shelf not found (or not public).'], 404);
        }

        $validated = $request->validate([
            'slug'         => 'required|string|max:100|regex:/^[a-z0-9-]+$/',
            'display_name' => 'required|string|max:255',
            'about'        => 'nullable|string|max:20000',
            'certified'    => 'boolean',
            'homepage_group' => 'nullable|string|in:' . implode(',', ArchiveSource::HOMEPAGE_GROUPS),
            'source_url'   => ['nullable', 'string', 'max:2048', 'url:http,https'],
        ]);

        // Authors share the /a/ namespace, and an author's page row is minted
        // lazily — so the authors table is checked as well as archive_sources.
        $slugTaken = ArchiveSource::where('slug', $validated['slug'])
            ->where('shelf_id', '!=', $shelf->id)
            ->exists()
            || DB::table('authors')->where('slug', $validated['slug'])->exists();
        if ($slugTaken) {
            return response()->json(['message' => "Slug \"{$validated['slug']}\" already names another archive."], 422);
        }

        $archive = ArchiveSource::firstOrNew(['shelf_id' => $shelf->id]);
        $identity = app(\App\Services\Archives\ArchiveIdentity::class);
        // An OWNER-minted archive stores NULL and borrows its shelf's live name
        // (ArchiveIdentity). The editor prefills that borrowed name, so saving
        // it back unchanged (e.g. only to certify or set the homepage section)
        // must not pin it — or the owner's later shelf renames stop showing.
        $keepBorrowedName = $archive->exists
            && $identity->isOwnerMinted($archive)
            && $validated['display_name'] === $identity->name($archive);
        $archive->slug = $validated['slug'];
        if (! $keepBorrowedName) {
            $archive->display_name = $validated['display_name'];
        }
        // Where the texts came from; blank clears it.
        if ($request->has('source_url')) {
            $archive->source_url = ($validated['source_url'] ?? '') !== '' ? $validated['source_url'] : null;
        }
        if (! empty($validated['homepage_group'])) {
            $archive->homepage_group = $validated['homepage_group'];
        }
        // About copy may carry real HTML (links to the scraped source) — it
        // renders UNESCAPED on /a/{slug}, so the write path sanitizes (house
        // pattern: NodeHtmlSanitizer on every user-text field).
        $about = ($validated['about'] ?? '') !== '' ? $validated['about'] : null;
        $archive->about = \App\Services\Security\NodeHtmlSanitizer::clean($about);
        $archive->certified_at = $request->boolean('certified')
            ? ($archive->certified_at ?? now())
            : null;
        $archive->save();

        // The homepage's certified-archive list is cached (stale-while-
        // revalidate); busting it keeps this toggle live on the next request.
        \Illuminate\Support\Facades\Cache::forget(\App\Services\Archives\CertifiedArchivesQuery::CACHE_KEY);

        // Certifying LISTS the archive's works into homepage search and feeds;
        // un-certifying unlists exactly those (CertifiedListing). Idempotent, so
        // a plain re-save is harmless.
        $certified = $archive->certified_at !== null;
        $changed = app(\App\Services\Archives\CertifiedListing::class)->apply((string) $shelf->id, $certified);

        return response()->json([
            'archive' => $this->archivePayload($archive),
            ($certified ? 'listed' : 'unlisted') => $changed,
        ]);
    }

    /** @return array<string, mixed> */
    private function archivePayload(ArchiveSource $archive): array
    {
        return [
            'slug'         => $archive->slug,
            // Owner-minted archives store NULL and borrow the shelf's live
            // name; prefill the console with it (saving then pins it).
            'display_name' => app(\App\Services\Archives\ArchiveIdentity::class)->name($archive),
            'about'        => $archive->about,
            'certified'    => $archive->certified_at !== null,
            'homepage_group' => $archive->homepage_group ?? 'archive',
            'source_url'   => $archive->source_url,
            'public_page'  => '/a/' . $archive->slug,
        ];
    }
}
