<?php

namespace App\Http\Controllers;

use App\Jobs\BuildArchiveExportJob;
use App\Services\Export\ArchiveCorpus;
use App\Services\Export\ArchiveCorpusResolver;
use App\Services\Export\ArchiveExportStore;
use App\Services\Stats\DownloadRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The archive panel behind the top-right #archiveRef button on user pages,
 * journal home and archive home: the citation/source container for a WHOLE
 * library or corpus, with bulk downloads (markdown vault zip, SQLite data
 * file) built by BuildArchiveExportJob.
 *
 * All routes are public (the archive ethos: anyone may cite/download the
 * public corpus). The AUDIENCE is computed server-side per request — a
 * signed-in owner of a user scope gets their private books included — and is
 * never accepted as client input: owner artifacts live under a separate
 * server-derived path, so a visitor can never address one.
 */
class ArchiveExportController extends Controller
{
    public function __construct(private readonly ArchiveCorpusResolver $resolver)
    {
    }

    /**
     * GET /api/archive-export/{scopeType}/{scopeId}/panel
     * Panel data: synthesized archive bibtex + counts. Client formats the
     * citation with the same bibtex pipeline as the per-book source panel.
     */
    public function panel(Request $request, string $scopeType, string $scopeId)
    {
        $scopeId = rawurldecode($scopeId);
        $audience = $this->audienceFor($scopeType, $scopeId);
        // Resolved WITH the cited texts so the panel can offer (and count) the
        // vault's "include texts cited by this collection" option; the member
        // counts below read $corpus->books, which never includes them.
        $corpus = $this->resolver->resolve($scopeType, $scopeId, $audience === 'owner', $this->citedTextsOffered($scopeType));

        if (!$corpus) {
            return response()->json(['error' => 'Not found'], 404);
        }

        $publicBooks = count(array_filter($corpus->books, fn ($r) => $r->visibility === 'public'))
            + count(array_filter($corpus->encryptedBooks, fn ($r) => $r->visibility === 'public'));

        return response()->json([
            'displayName' => $corpus->displayName,
            'noun' => $corpus->noun(),
            'pageUrl' => $corpus->pageUrl,
            'bibtex' => $this->archiveBibtex($corpus),
            'librarian' => $this->librarianFor($corpus),
            'audience' => $audience,
            // The PUBLIC shelf behind a journal/archive corpus — what the
            // panel's like button likes (null for a user library: no shelf).
            'shelfId' => $this->publicShelfIdFor($scopeType, $scopeId),
            // The panel's plus ("add a new book here"): the owner of a user
            // library, or whoever keeps the shelf behind a journal/archive.
            // `addShelfId` is the shelf the new book joins (null = a library).
            ...$this->addTargetFor($scopeType, $scopeId, $audience),
            // The shelf OWNER's hypercite workbench for this archive, or null.
            // Decided by ShelfWorkbenchAccess — the same check the page and its
            // API apply — so the button never offers a page that will 404.
            'curateUrl' => $this->curateUrlFor($scopeType, $scopeId),
            // Admins only: the operator consoles for this corpus (or, on a user
            // page, for the shelf on screen — `?shelf=`). Null for everyone else.
            'maintainer' => $this->maintainerLinksFor($scopeType, $scopeId, $request->query('shelf')),
            'counts' => [
                'public_books' => $publicBooks,
                'export_books' => count($corpus->books),
                'e2ee_skipped' => count($corpus->encryptedBooks),
                // Texts the collection cites that a vault can bundle (0 for a
                // user library, which never offers the option).
                'cited_books' => count($corpus->citedBooks),
            ],
        ]);
    }

    /**
     * Whether this scope can bundle the texts it cites at all: shelf-backed
     * collections (journal / archive) only. A user library never pulls in
     * other people's books (ArchiveCorpusResolver::userLibraryQuery's rule).
     */
    private function citedTextsOffered(string $scopeType): bool
    {
        return $scopeType !== 'user';
    }

    /**
     * The "Include texts cited by this collection" option as the client sent
     * it. Default ON — the vault is more useful with its citations resolving
     * to notes — and `cited=0` opts out. Only the vault kinds carry it (the
     * SQLite data file is always the collection alone), and only shelf scopes.
     */
    private function includeCited(Request $request, string $scopeType, string $kind): bool
    {
        if (!$this->citedTextsOffered($scopeType) || !in_array($kind, ArchiveExportStore::VAULT_KINDS, true)) {
            return false;
        }
        $flag = $request->input('cited', $request->query('cited', '1'));

        return !in_array($flag, ['0', 0, false, 'false'], true);
    }

    private function curateUrlFor(string $scopeType, string $scopeId): ?string
    {
        if ($scopeType !== 'archive') {
            return null;
        }
        $archive = \App\Models\ArchiveSource::where('slug', $scopeId)->first(['slug', 'shelf_id']);
        $viewer = Auth::guard('sanctum')->user();

        return $archive && app(\App\Services\Shelves\ShelfWorkbenchAccess::class)
            ->canCurate((string) $archive->shelf_id, $viewer)
            ? "/a/{$archive->slug}/hypercites"
            : null;
    }

    /**
     * The import console (conversion lanes, lint, case downloads, reconvert)
     * and the hypercite console for this scope — ADMINS ONLY, never a
     * shelf owner (the owner's door is `curateUrl`). Both consoles scope only
     * PUBLIC shelves, so a private shelf gets a note instead of links that
     * would 404. A user scope has no consoles of its own: only a shelf open on
     * the page (`?shelf=`, a uuid the client read from #shelf-header) does.
     *
     * @return ?array{importUrl?: string, hypercitesUrl?: string, note?: string}
     */
    private function maintainerLinksFor(string $scopeType, string $scopeId, mixed $shelfParam): ?array
    {
        $viewer = Auth::guard('sanctum')->user();
        if (! $viewer || ! $viewer->isAdmin()) {
            return null;
        }

        if ($scopeType === 'journal') {
            if (! \App\Models\JournalSource::where('slug', $scopeId)->exists()) {
                return null;
            }
            $slug = rawurlencode($scopeId);

            return [
                'importUrl'     => "/maintainer/journal-import/{$slug}",
                'hypercitesUrl' => "/maintainer/hypercites/{$slug}",
            ];
        }

        $shelfId = match ($scopeType) {
            'archive' => \App\Models\ArchiveSource::where('slug', $scopeId)->value('shelf_id'),
            'user'    => is_string($shelfParam) && \Illuminate\Support\Str::isUuid($shelfParam) ? $shelfParam : null,
            default   => null,
        };
        if (! $shelfId) {
            return null;
        }

        $shelf = DB::connection('pgsql_admin')->table('shelves')->where('id', $shelfId)->first(['id', 'visibility']);
        if (! $shelf) {
            return null;
        }
        if ($shelf->visibility !== 'public') {
            return ['note' => 'Make this shelf public to open it in the import and hypercite workbenches.'];
        }

        return [
            'importUrl'     => "/maintainer/shelf-import/{$shelf->id}",
            'hypercitesUrl' => "/maintainer/hypercites/shelf/{$shelf->id}",
        ];
    }

    /** @return array{canAdd: bool, addShelfId: ?string} */
    private function addTargetFor(string $scopeType, string $scopeId, string $audience): array
    {
        if ($scopeType === 'user') {
            return ['canAdd' => $audience === 'owner', 'addShelfId' => null];
        }
        $viewer = Auth::guard('sanctum')->user();
        $shelfId = match ($scopeType) {
            'journal' => \App\Models\JournalSource::where('slug', $scopeId)->value('shelf_id'),
            'archive' => \App\Models\ArchiveSource::where('slug', $scopeId)->value('shelf_id'),
            default => null,
        };
        // The shelf's creator, or an admin (journal and maintainer-archive
        // shelves are system-owned: admins are their maintainers) — the same
        // rule ImportBatchController::store and ShelfController::addItem apply.
        $mine = $viewer && $shelfId && ($viewer->isAdmin() || DB::connection('pgsql_admin')->table('shelves')
            ->where('id', $shelfId)->where('creator', $viewer->name)->exists());

        return ['canAdd' => (bool) $mine, 'addShelfId' => $mine ? $shelfId : null];
    }

    private function publicShelfIdFor(string $scopeType, string $scopeId): ?string
    {
        $shelfId = match ($scopeType) {
            'journal' => \App\Models\JournalSource::where('slug', $scopeId)->value('shelf_id'),
            'archive' => \App\Models\ArchiveSource::where('slug', $scopeId)->value('shelf_id'),
            default => null,
        };
        if (! $shelfId) {
            return null;
        }

        return DB::connection('pgsql_admin')->table('shelves')
            ->where('id', $shelfId)->where('visibility', 'public')->value('id');
    }

    /** A run claiming 'building' with no progress write for this long is dead. */
    private const RUN_STALE_AFTER_SECONDS = 300;

    /**
     * GET /api/archive-export/{scopeType}/{scopeId}/status?kind=markdown|zettlr|sqlite
     * Mirrors the audiobook status contract so the client button state
     * machine ports cleanly: unavailable | buildable | building | ready.
     */
    public function status(Request $request, string $scopeType, string $scopeId)
    {
        $kind = $this->kindOr422($request);
        if (!is_string($kind)) {
            return $kind;
        }

        $scopeId = rawurldecode($scopeId);
        $audience = $this->audienceFor($scopeType, $scopeId);
        $cited = $this->includeCited($request, $scopeType, $kind);
        $corpus = app(ArchiveCorpusResolver::class)->resolve($scopeType, $scopeId, $audience === 'owner', $cited);
        if (!$corpus) {
            return response()->json(['error' => 'Not found'], 404);
        }
        if ($corpus->books === []) {
            return response()->json(['state' => 'unavailable', 'reason' => 'empty']);
        }

        $store = app(ArchiveExportStore::class);
        $digest = $store->digest($corpus, $audience, $kind);
        $path = $store->artifactPath($scopeType, $scopeId, $audience, $kind, $digest, $cited);

        if (is_file($path)) {
            return response()->json([
                'state' => 'ready',
                'bytes' => (int) (filesize($path) ?: 0),
                'audience' => $audience,
            ]);
        }

        // The LOCK, not the progress file, is what says "a build is
        // happening": it's taken before dispatch, so it covers the gap
        // between dispatch and the worker's first progress write (build()
        // deletes stale progress before dispatching). And a stale 'building'
        // record from a killed worker must NOT read as building, or the
        // button spins on a corpse forever (BookAudioController parity).
        $progress = $store->readProgress($scopeType, $scopeId, $audience, $kind, $cited);
        $probe = Cache::lock(ArchiveExportStore::lockKey($scopeType, $scopeId, $audience, $kind, $cited), 1);
        $free = $probe->get();
        if ($free) {
            $probe->release();
        }

        if ((!$free || ($progress['status'] ?? null) === 'building') && !$this->runIsStale($progress)) {
            return response()->json([
                'state' => 'building',
                'progress' => (float) ($progress['progress'] ?? 0),
                'audience' => $audience,
            ]);
        }

        return response()->json([
            'state' => 'buildable',
            'message' => ($progress['status'] ?? null) === 'failed' ? ($progress['message'] ?? null) : null,
            'audience' => $audience,
        ]);
    }

    /**
     * POST /api/archive-export/{scopeType}/{scopeId}/build {kind}
     * Dispatches the packaging job. A second requester joins the build in
     * flight (the per-scope lock); a stale lock from a dead worker is taken
     * over rather than blocking re-presses for the full TTL.
     */
    public function build(Request $request, string $scopeType, string $scopeId)
    {
        $kind = $this->kindOr422($request);
        if (!is_string($kind)) {
            return $kind;
        }

        $scopeId = rawurldecode($scopeId);
        $audience = $this->audienceFor($scopeType, $scopeId);
        $cited = $this->includeCited($request, $scopeType, $kind);
        $corpus = app(ArchiveCorpusResolver::class)->resolve($scopeType, $scopeId, $audience === 'owner', $cited);
        if (!$corpus) {
            return response()->json(['error' => 'Not found'], 404);
        }
        if ($corpus->books === []) {
            return response()->json(['success' => false, 'message' => 'Nothing to export.'], 422);
        }

        $store = app(ArchiveExportStore::class);
        $digest = $store->digest($corpus, $audience, $kind);
        if (is_file($store->artifactPath($scopeType, $scopeId, $audience, $kind, $digest, $cited))) {
            return response()->json(['success' => true, 'state' => 'ready']);
        }

        $lock = Cache::lock(ArchiveExportStore::lockKey($scopeType, $scopeId, $audience, $kind, $cited), 3900);
        if (!$lock->get()) {
            if (!$this->runIsStale($store->readProgress($scopeType, $scopeId, $audience, $kind, $cited))) {
                return response()->json(['success' => true, 'state' => 'building']);
            }
            Log::warning('ArchiveExport: taking over a stale build lock', ['scope' => "{$scopeType}/{$scopeId}", 'kind' => $kind]);
            $lock->forceRelease();
            if (!$lock->get()) {
                return response()->json(['success' => true, 'state' => 'building']);
            }
        }

        // Stamp a FRESH 'building' heartbeat at dispatch (don't just delete the
        // old progress file): if no worker is listening on archive-export, the
        // lock alone would report 'building 0%' for its full TTL with nothing
        // to go stale against — this timestamp lets runIsStale() flip the
        // button back to buildable after RUN_STALE_AFTER_SECONDS, and a
        // re-press takes over the lock.
        try {
            $store->writeProgress($scopeType, $scopeId, $audience, $kind, 'building', 0, includeCited: $cited);
            BuildArchiveExportJob::dispatch($scopeType, $scopeId, $audience, $kind, $cited);
        } catch (\Throwable $e) {
            $lock->forceRelease();
            throw $e;
        }

        return response()->json(['success' => true, 'state' => 'building'], 202);
    }

    /**
     * GET /exports/{scopeType}/{scopeId}/{kind} (web route) — serves the
     * cached artifact. Audience and digest are recomputed HERE, so a visitor
     * can never be handed an owner artifact and a stale digest 404s cleanly.
     */
    public function download(Request $request, string $scopeType, string $scopeId, string $kind)
    {
        if (!in_array($kind, ArchiveExportStore::KINDS, true)) {
            abort(404);
        }

        $scopeId = rawurldecode($scopeId);
        $audience = $this->audienceFor($scopeType, $scopeId);
        $cited = $this->includeCited($request, $scopeType, $kind);
        $corpus = app(ArchiveCorpusResolver::class)->resolve($scopeType, $scopeId, $audience === 'owner', $cited);
        if (!$corpus || $corpus->books === []) {
            abort(404);
        }

        $store = app(ArchiveExportStore::class);
        $digest = $store->digest($corpus, $audience, $kind);
        $path = $store->artifactPath($scopeType, $scopeId, $audience, $kind, $digest, $cited);
        if (!is_file($path)) {
            abort(404);
        }

        $clean = trim(preg_replace('/[<>:"\/\\\\|?*\r\n]+/', ' ', $corpus->displayName) ?? '') ?: $scopeId;
        $ext = ArchiveExportStore::extension($kind);
        // Two vault zips can sit in one Downloads folder — name which is which.
        $flavor = $kind === 'zettlr' ? ' (Zettlr)' : '';

        $this->recordDownload($request, $scopeType, $scopeId, $kind);

        return response()->download($path, "{$clean} — Hyperlit {$corpus->noun()}{$flavor}.{$ext}");
    }

    /**
     * Count the download against what was downloaded: a journal / archive
     * vault counts for its SHELF (by uuid, the key shelf views use too), a
     * user page's export for that user's LIBRARY. Only here — the GET that
     * delivers the bytes — never at /status or /build.
     */
    private function recordDownload(Request $request, string $scopeType, string $scopeId, string $kind): void
    {
        [$type, $subject] = match ($scopeType) {
            'user' => [DownloadRecorder::TYPE_LIBRARY, $scopeId],
            'journal' => [DownloadRecorder::TYPE_SHELF, \App\Models\JournalSource::where('slug', $scopeId)->value('shelf_id')],
            'archive' => [DownloadRecorder::TYPE_SHELF, \App\Models\ArchiveSource::where('slug', $scopeId)->value('shelf_id')],
            default => [null, null],
        };
        if ($type && $subject) {
            app(DownloadRecorder::class)->record($request, $type, (string) $subject, $kind);
        }
    }

    private function kindOr422(Request $request)
    {
        $kind = (string) $request->input('kind', $request->query('kind', ''));
        if (!in_array($kind, ArchiveExportStore::KINDS, true)) {
            return response()->json(['error' => 'kind must be one of: ' . implode(', ', ArchiveExportStore::KINDS)], 422);
        }

        return $kind;
    }

    private function runIsStale(?array $progress): bool
    {
        if (!$progress || ($progress['status'] ?? null) !== 'building') {
            return false;
        }
        $updatedAt = $progress['updated_at'] ?? null;
        if (!is_string($updatedAt)) {
            return true; // claims to be running but can't say since when
        }
        try {
            return now()->diffInSeconds(\Carbon\Carbon::parse($updatedAt), true) > self::RUN_STALE_AFTER_SECONDS;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Owner detection without auth middleware (pattern: publicSystemSearch).
     * Journal/archive corpora are public-shelf-derived, so they only ever
     * have a public audience.
     */
    private function audienceFor(string $scopeType, string $scopeId): string
    {
        if ($scopeType !== 'user') {
            return 'public';
        }

        $viewer = Auth::guard('sanctum')->user();

        return ($viewer && $viewer->name === $scopeId) ? 'owner' : 'public';
    }

    /**
     * The panel's Librarian attribution (book source-panel parity): who keeps
     * this collection. citeAuthor already resolves the right name per scope
     * (username / publisher); only a user scope gets a profile link.
     *
     * @return array{label: string, name: string, url: ?string}
     */
    private function librarianFor(ArchiveCorpus $corpus): array
    {
        return match ($corpus->scopeType) {
            'user' => [
                'label' => 'Curated by',
                'name' => $corpus->citeAuthor,
                'url' => '/u/' . rawurlencode($corpus->citeAuthor),
            ],
            'journal' => ['label' => 'Published by', 'name' => $corpus->citeAuthor, 'url' => null],
            default => ['label' => 'Maintained by', 'name' => $corpus->citeAuthor, 'url' => null],
        };
    }

    /**
     * A whole-archive citation. @misc is the honest entry type for a living
     * collection; the key is URL-ish so pasted bibtex stays legible.
     */
    private function archiveBibtex(ArchiveCorpus $corpus): string
    {
        $key = 'hyperlit-' . $corpus->scopeType . '-' . preg_replace('/[^a-zA-Z0-9_-]+/', '-', $corpus->scopeId);
        $title = $corpus->brandedTitle();
        $year = now()->year;

        // An archive taken from somewhere (archive_sources.source_url) is cited
        // AS that source: the archive's own name as author, its site as the
        // title, linking there — "Marxists Internet Archive, marxists.org." — no
        // "maintainers", no Hyperlit branding, no year (a living site has none).
        // Each of its texts links back to its own source page the same way.
        $sourceUrl = $corpus->scopeType === 'archive'
            ? \App\Models\ArchiveSource::where('slug', $corpus->scopeId)->value('source_url')
            : null;
        if ($sourceUrl) {
            $site = preg_replace('/^www\./i', '', (string) (parse_url($sourceUrl, PHP_URL_HOST) ?: $sourceUrl));

            return "@misc{{$key},\n"
                . "  author = {{{$corpus->displayName}}},\n"
                . "  title = {{$site}},\n"
                . "  url = {{$sourceUrl}}\n"
                . '}';
        }

        return "@misc{{$key},\n"
            . "  author = {{$corpus->citeAuthor}},\n"
            . "  title = {{$title}},\n"
            . "  year = {{$year}},\n"
            . "  url = {{$corpus->pageUrl}}\n"
            . '}';
    }
}
