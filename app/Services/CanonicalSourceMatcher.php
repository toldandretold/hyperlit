<?php

namespace App\Services;

use App\Models\CanonicalSource;
use App\Models\PgLibrary;
use App\Services\Licensing\LicenseDiscovery;
use App\Services\Licensing\WorkLicenseResolver;
use App\Support\Licenses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Matches a library row to a canonical_source via existing identifiers or external APIs
 * (OpenAlex → Open Library → Semantic Scholar, plus shortened-title retry). Always writes
 * both an identity-confidence score and a metadata-quality score on the link so sloppy
 * library rows are detectable even when identifier matches succeed.
 *
 * See docs/canonical-sources.md for the wave order, scoring semantics, and method values.
 */
class CanonicalSourceMatcher
{
    public const STATUS_ALREADY_LINKED = 'already_linked';
    public const STATUS_LINKED_EXISTING = 'linked_existing';
    public const STATUS_LINKED_NEW = 'linked_new';
    public const STATUS_NO_MATCH = 'no_match';

    public const TITLE_SEARCH_MIN_SCORE = 0.5;

    /**
     * The [check source] confirm flow is a HUMAN-confirmation UI (the user picks from a shortlist),
     * NOT the autonomous match() path — so it uses its own, looser thresholds. We surface anything
     * above the garbage floor (so weak-but-plausible titles still show, the user filters by eye) and
     * cap the shortlist. These deliberately diverge from TITLE_SEARCH_MIN_SCORE, which stays strict
     * for the autonomous match()/library:canonicalize path. See docs/canonical-sources.md.
     */
    public const PREVIEW_MIN_SCORE = 0.15;   // matches metadataScore's title_floor: drops only junk
    public const PREVIEW_MAX_CANDIDATES = 3;  // top-N shown as "is it one of these?"

    /** Sentinel method written to library.canonical_match_method on no_match,
     *  so subsequent --missing-only runs can skip recently-tried rows. */
    public const NO_MATCH_METHOD = 'no_match_v1';

    /**
     * Identifier for the matcher version. Stored on library.canonical_matched_by
     * so future runs (or manual admin overrides) can be distinguished.
     */
    public const MATCHER_IDENTITY = 'canonicalizer_v1';

    public function __construct(
        private OpenAlexService $openAlex,
        private OpenLibraryService $openLibrary,
        private SemanticScholarService $semanticScholar,
    ) {
    }

    /**
     * Find or create a canonical_source for the given library row and link
     * library.canonical_source_id. Idempotent.
     *
     * @return array{
     *   status: string,
     *   canonical_source_id: ?string,
     *   method: ?string,
     *   score: ?float,
     *   reason: string
     * }
     */
    public function match(PgLibrary $library, bool $force = false, bool $dryRun = false): array
    {
        if (!empty($library->canonical_source_id) && !$force) {
            return $this->result(self::STATUS_ALREADY_LINKED, $library->canonical_source_id, null, null, 'library row already linked');
        }

        // A human looked and said "not this" (rejected the suggestion, or unlinked a wrong verify):
        // the autonomous sweep must not re-link the row behind their back. Only their own
        // [check source] (preview → verify) may link it again. No stamp — keep their method.
        if (!$force && in_array($library->canonical_match_method, self::HUMAN_REJECTED_METHODS, true)) {
            return $this->result(self::STATUS_NO_MATCH, null, null, null, 'owner rejected a match — left for [check source]');
        }

        // A WebFetch page's identity is its URL (linkWebSourceToCanonical). Title-searching it
        // against OpenAlex / Open Library finds the BOOK the page is about — Goodreads' and Apple
        // Books' pages became their books this way.
        if (\App\Support\WorkTypes::isWebEvidence($library->type ?? null, $library->creator ?? null)) {
            return $this->result(self::STATUS_NO_MATCH, null, null, null, 'web page — linked only to its URL canonical');
        }

        // 1. Existing canonical via identifier match
        if ($existing = $this->findExistingCanonical($library)) {
            $method = $this->identifierMethod($library, $existing);
            $this->linkLibraryToCanonical($library, $existing, 1.0, $method, $dryRun);
            return $this->result(self::STATUS_LINKED_EXISTING, $existing->id, $method, 1.0, 'matched existing canonical via identifier');
        }

        // 2. Library already carries OpenAlex metadata — promote without API
        if (!empty($library->openalex_id)) {
            $canonical = $this->createCanonicalFromLibraryRow($library, $dryRun);
            $this->linkLibraryToCanonical($library, $canonical, 1.0, 'promote_openalex_metadata', $dryRun);
            return $this->result(self::STATUS_LINKED_NEW, $canonical->id ?? null, 'promote_openalex_metadata', 1.0, 'created canonical from library row\'s existing openalex_id');
        }

        // 3. OpenAlex DOI lookup (instant if DOI present — incl. a DOI that only lives in url/bibtex)
        $resolvedDoi = $this->resolveDoi($library);
        if (!empty($resolvedDoi)) {
            if ($result = $this->tryOpenAlexDoi($library, $resolvedDoi, $dryRun)) return $result;
        }

        // Title-search waves (4 & 5) need BOTH a usable title and an author to be
        // worth the API spend. Without an author, the matcher's metadataScore can't
        // disambiguate which of several candidates is actually the right work, and
        // we end up either burning calls for no reason or risking false positives.
        // Identifier waves (1–3) are unaffected — DOI / openalex_id / open_library_key
        // are authoritative on their own.
        if ($this->hasUsableTitleAndAuthor($library)) {
            // 4. Primary title-search pass: OpenAlex → Open Library → Semantic Scholar
            if ($result = $this->tryTitleSearch($library, $library->title, 'full', $dryRun)) return $result;

            // 5. Retry with shortened title (strip subtitle after ":")
            $shortened = $this->shortenTitle($library->title);
            if ($shortened !== null && $shortened !== $library->title) {
                if ($result = $this->tryTitleSearch($library, $shortened, 'short', $dryRun)) return $result;
            }
        }

        $this->stampNoMatch($library, $dryRun);
        return $this->result(self::STATUS_NO_MATCH, null, null, null, 'no canonical or external match found');
    }

    /**
     * Read-only sibling of match(): runs the same wave order but RETURNS the candidate citation
     * data (the normalised work) WITHOUT writing anything, so the frontend can show the user
     * "is this the source?" before committing. match(dryRun:true) is no good for this — it discards
     * the candidate and returns no id. Used by the [check source] flow (SourceVerificationController).
     *
     * @return array{
     *   status: string,
     *   method: ?string,
     *   score: ?float,
     *   candidate: ?array,        // normalised-work shape (OpenAlexService::normaliseWork)
     *   alternates: array,        // other ranked title-search hits (for a future "not this one?")
     *   alreadyLinked: bool,
     *   current: ?array           // the currently-linked canonical, if any
     * }
     */
    /**
     * Read-only candidate preview for the [check source] confirm flow. Waves 0–3 (identifier/DOI)
     * return a single confident candidate at score 1.0; waves 4/5 (title + ISBN) return a ranked
     * SHORTLIST for the user to pick from. When $forVerify is true the shortlist is NOT truncated
     * to PREVIEW_MAX_CANDIDATES, so verify() can re-resolve any candidate the user was shown even
     * if the ranking shifted between the lookup and the confirm click.
     */
    public function preview(PgLibrary $library, bool $forVerify = false): array
    {
        // Already linked — report the current canonical (a re-check can still be forced by the
        // caller passing a fresh row, but by default we surface what it's linked to).
        if (!empty($library->canonical_source_id)) {
            $current = CanonicalSource::find($library->canonical_source_id);
            return $this->previewResult(
                self::STATUS_ALREADY_LINKED,
                $library->canonical_match_method,
                $library->canonical_match_score !== null ? (float) $library->canonical_match_score : null,
                null,
                [],
                true,
                $current ? $this->canonicalToCandidate($current) : null,
            );
        }

        // Works the owner has unlinked as "not this book" are never offered again, by any wave.
        $rejected = self::rejectedIdentifiers($library);

        // 1. Existing canonical via identifier
        $existing = $this->findExistingCanonical($library);
        if ($existing && !self::isRejectedWork($rejected, $existing->toArray())) {
            return $this->previewResult(
                self::STATUS_LINKED_EXISTING,
                $this->identifierMethod($library, $existing),
                1.0,
                $this->canonicalToCandidate($existing),
            );
        }

        // 2. Library already carries OpenAlex metadata — promote without an API call
        if (!empty($library->openalex_id) && !self::isRejectedWork($rejected, ['openalex_id' => $library->openalex_id])) {
            return $this->previewResult(
                self::STATUS_LINKED_NEW,
                'promote_openalex_metadata',
                1.0,
                $this->libraryRowAsCandidate($library),
            );
        }

        // 3. OpenAlex DOI lookup (incl. a DOI that only lives in url/bibtex).
        // userFacing: preview() is only ever called from the interactive
        // check-source controllers — fail fast on 429 rather than sleep-retry
        // while the person watches "Checking…".
        $resolvedDoi = $this->resolveDoi($library);
        if (!empty($resolvedDoi) && !self::isRejectedWork($rejected, ['doi' => $resolvedDoi])) {
            try {
                $normalised = $this->openAlex->fetchByDoi($resolvedDoi, userFacing: true);
                if ($normalised && !self::isRejectedWork($rejected, $normalised)) {
                    return $this->previewResult(self::STATUS_LINKED_NEW, 'openalex_doi', 1.0, $normalised);
                }
            } catch (\Throwable $e) {
                $this->logFail('openalex_doi', $library, $e);
            }
        }

        // 4 & 5. Broad shortlist search (title + ISBN, full then shortened). Confirm-flow only:
        // author is NOT required (the human disambiguates), we only gate on a usable title.
        if ($this->hasUsableTitle($library)) {
            $limit = $forVerify ? PHP_INT_MAX : self::PREVIEW_MAX_CANDIDATES;
            $isbnCandidates = $this->previewIsbnCandidates($library);

            if ($found = $this->previewBroadSearch($library, $library->title, 'full', $isbnCandidates, $limit)) return $found;

            $shortened = $this->shortenTitle($library->title);
            if ($shortened !== null && $shortened !== $library->title) {
                if ($found = $this->previewBroadSearch($library, $shortened, 'short', $isbnCandidates, $limit)) return $found;
            }
        }

        return $this->previewResult(self::STATUS_NO_MATCH, null, null, null);
    }

    /**
     * Read-only candidate preview seeded from arbitrary citation METADATA (a bibliography reference's
     * llm_metadata) rather than a saved library row — the reference-level [check source] flow. Builds
     * an in-memory (unsaved) PgLibrary from the metadata and runs the exact same preview() waves, so
     * all the search/scoring/dedupe logic is reused verbatim. Never writes.
     *
     * @param array $meta {title, authors?: string[], author?: string, year?, journal?, publisher?, type?, doi?, url?}
     */
    public function previewFromMetadata(array $meta, bool $forVerify = false): array
    {
        $author = $meta['author'] ?? null;
        if (!$author && !empty($meta['authors']) && is_array($meta['authors'])) {
            $author = implode('; ', array_filter($meta['authors']));
        }

        // Unsaved row — preview() only READS these fields; nothing is persisted. canonical_source_id
        // is deliberately left null so we always search for candidates (a re-check).
        $library = new PgLibrary([
            'title'     => $meta['title'] ?? null,
            'author'    => $author,
            'year'      => $meta['year'] ?? null,
            'journal'   => $meta['journal'] ?? null,
            'publisher' => $meta['publisher'] ?? null,
            'type'      => $meta['type'] ?? null,
            'doi'       => $meta['doi'] ?? null,
            'url'       => $meta['url'] ?? null,
        ]);

        return $this->preview($library, $forVerify);
    }

    /**
     * Apply a user-confirmed match: upsert the canonical from the (server-resolved) normalised work,
     * link the library row to it, AND overwrite the library row's IDENTITY citation fields from the
     * canonical (the user confirmed this IS the source). Version-specific fields the canonical does
     * not model (volume/issue/pages/booktitle/chapter/editor/url/note) are left untouched. Stamps the
     * verified state: method='user_verified' + human_reviewed_at. Library writes use pgsql_admin
     * (RLS bypass) — the CALLER must have already authorised the edit.
     */
    public function verifyAndLink(PgLibrary $library, array $normalised, string $matchedBy): CanonicalSource
    {
        $foundation = $this->foundationFromSource($normalised['source'] ?? null);
        $canonical = $this->upsertCanonicalFromNormalised($normalised, $foundation, false);

        $now = now();
        $metadataScore = $this->scoreLibraryAgainstCanonical($library, $canonical);

        // The identity fields we overwrite from the canonical (the user confirmed this IS the
        // source) + any licence replacement. Kept separate from the link/verified-state columns
        // so the undo snapshot below records exactly what a verify changed.
        $identity = [
            'title'               => $canonical->title,
            'author'              => $canonical->author,
            'year'                => $canonical->year,
            'journal'             => $canonical->journal,
            'publisher'           => $canonical->publisher,
            'doi'                 => $canonical->doi,
            'type'                => $canonical->type,
            'abstract'            => $canonical->abstract,
            'language'            => $canonical->language,
            'openalex_id'         => $canonical->openalex_id,
            'open_library_key'    => $canonical->open_library_key,
            // (library has no semantic_scholar_id column — it lives only on canonical_source)
            'is_oa'               => $canonical->is_oa,
            'oa_status'           => $canonical->oa_status,
            'oa_url'              => $canonical->oa_url,
            'pdf_url'             => $canonical->pdf_url,
            'work_license'        => $canonical->work_license,
            'cited_by_count'      => $canonical->cited_by_count,
            // refresh the display bibtex so the source panel's citation reflects the verified work
            'bibtex'              => $normalised['bibtex'] ?? $library->bibtex,
        ] + self::licenceOnVerify($library, $canonical);

        // Undo snapshot: a verify can be wrong (a review of the book, a different edition), and
        // unlinkVerified() must be able to put the row back. If the row is ALREADY carrying a
        // snapshot for a still-linked verify (re-verify after a rename), keep its ORIGINAL
        // `before` — undoing should return to the pre-verification row, not an intermediate one.
        $previous = self::decodeJson($library->source_verify_undo ?? null);
        $before = [];
        foreach (array_keys($identity) as $field) {
            $before[$field] = $library->getAttribute($field);
        }
        if (is_array($previous['before'] ?? null) && !empty($library->canonical_source_id)
            && ($previous['canonical_source_id'] ?? null) === $library->canonical_source_id) {
            $before = $previous['before'] + $before;
        }
        $undo = [
            'canonical_source_id' => $canonical->id,
            'previous_link'       => [
                'canonical_source_id'    => $library->canonical_source_id,
                'canonical_match_method' => $library->canonical_match_method,
            ],
            'before'      => $before,
            'after'       => $identity,
            'verified_at' => $now->toIso8601String(),
        ];

        DB::connection('pgsql_admin')
            ->table('library')
            ->where('book', $library->book)
            ->update([
                // link + verified state
                'canonical_source_id'      => $canonical->id,
                'canonical_match_score'    => 1.0,
                'canonical_metadata_score' => $metadataScore,
                'canonical_match_method'   => 'user_verified',
                'canonical_matched_at'     => $now,
                'canonical_matched_by'     => $matchedBy,
                'human_reviewed_at'        => $now,
                'source_verify_undo'       => json_encode($undo),
                'updated_at'               => $now,
            ] + $identity);

        // A verified work names its authors: link the ones we hold, and queue a
        // Wikidata lookup for ids we don't (docs/authors.md). Never fatal to the verify.
        try {
            app(\App\Services\Authors\AuthorLinker::class)
                ->linkFromCanonical($library->book, canonical: $canonical, method: 'user_verified');
        } catch (\Throwable $e) {
            Log::warning('Author linking failed after verify', ['book' => $library->book, 'error' => $e->getMessage()]);
        }

        return $canonical;
    }

    /**
     * The user just confirmed this book IS a published work, so the site default (CC BY-SA No-AI —
     * the licence for a user's OWN writing) cannot be its licence. Replace an untouched default
     * with what the work's metadata says (WorkLicenseResolver), or "Licence unknown" so
     * `library:discover-licenses` looks it up. A licence the owner actually chose
     * (license_source = user, or any non-default code) is never touched.
     */
    private static function licenceOnVerify(PgLibrary $library, CanonicalSource $canonical): array
    {
        $current = trim((string) $library->license);
        if (($current !== '' && $current !== Licenses::DEFAULT_USER) || $library->license_source === LicenseDiscovery::SOURCE_USER) {
            return [];
        }
        $candidates = [$canonical->work_license, WorkLicenseResolver::journalLicense($canonical->journal_source_id ?? null)];
        $hasEvidence = array_filter($candidates, fn ($c) => trim((string) $c) !== '') || trim((string) $canonical->oa_status) !== '';
        $new = $hasEvidence
            ? WorkLicenseResolver::resolve($candidates, $canonical->oa_status)
            : ['license' => Licenses::UNKNOWN, 'custom_license_text' => null, 'license_url' => null];

        return [
            'license' => $new['license'],
            'custom_license_text' => $new['custom_license_text'] ?? null,
            'license_url' => $new['license_url'] ?? null,
            'license_source' => $new['license'] === Licenses::UNKNOWN ? null : LicenseDiscovery::SOURCE_REMAP,
            // NOT library.timestamp: the owner is mid-session, and moving their content clock
            // would make their next node sync look stale (409). The verify response carries the
            // licence back to their local record instead.
        ];
    }

    /**
     * Record that the user looked the source up and rejected the suggestion (or none was found),
     * so the UI can show "checked — no match" and not re-prompt. Mirrors stampNoMatch but credits
     * the human and sets human_reviewed_at.
     */
    public function stampUserRejected(PgLibrary $library, string $matchedBy): void
    {
        $now = now();
        DB::connection('pgsql_admin')
            ->table('library')
            ->where('book', $library->book)
            ->update([
                'canonical_match_method' => 'user_rejected',
                'canonical_matched_at'   => $now,
                'canonical_matched_by'   => $matchedBy,
                'human_reviewed_at'      => $now,
                'updated_at'             => $now,
            ]);
    }

    /** Method stamped when the owner unlinks a verified source ("this isn't the right source"). */
    public const USER_UNLINKED_METHOD = 'user_unlinked';

    /**
     * Methods recording that a HUMAN looked and said "not this" — the autonomous matcher must not
     * re-link such a row behind their back (match() and `library:canonicalize --missing-only`).
     */
    public const HUMAN_REJECTED_METHODS = ['user_rejected', self::USER_UNLINKED_METHOD];

    /** The identifier keys a work can be rejected by (library row ↔ canonical ↔ candidate). */
    private const REJECTABLE_ID_KEYS = ['doi', 'openalex_id', 'open_library_key', 'semantic_scholar_id'];

    /**
     * Undo a source link — "this isn't the right source". Clears the canonical link, removes the
     * author links that came from it, remembers the work's identifiers so it is never offered again,
     * and restores what verifyAndLink() overwrote.
     *
     * Restore is per field and conservative: a field goes back to its pre-verify value only while it
     * still holds the value the verify wrote — anything the owner edited since is THEIRS and kept.
     * A link with no snapshot (verified before snapshots existed, or linked automatically) has no
     * `before` to return to, so only the identifiers/OA fields that came FROM the rejected canonical
     * are cleared (leaving the review's DOI behind would just re-match it); title/author/year stay
     * for the owner to correct in the edit form.
     *
     * Library writes use pgsql_admin — the CALLER must have authorised the edit.
     *
     * @return array{restored: list<string>, cleared: list<string>, kept: list<string>, had_snapshot: bool}
     */
    public function unlinkVerified(PgLibrary $library, string $matchedBy): array
    {
        $canonicalId = $library->canonical_source_id;
        if (empty($canonicalId)) {
            throw new \DomainException('This book is not linked to a source.');
        }
        $canonical = CanonicalSource::find($canonicalId);

        $update = [];
        $report = ['restored' => [], 'cleared' => [], 'kept' => [], 'had_snapshot' => false];

        $undo = self::decodeJson($library->source_verify_undo ?? null);
        if (is_array($undo) && ($undo['canonical_source_id'] ?? null) === $canonicalId
            && is_array($undo['before'] ?? null) && is_array($undo['after'] ?? null)) {
            $report['had_snapshot'] = true;
            foreach ($undo['after'] as $field => $written) {
                if (!array_key_exists($field, $undo['before'])) continue;
                if (self::sameValue($library->getAttribute($field), $written)) {
                    $update[$field] = $undo['before'][$field];
                    $report['restored'][] = $field;
                } else {
                    $report['kept'][] = $field;
                }
            }
        } elseif ($canonical) {
            foreach (['doi', 'openalex_id', 'open_library_key', 'is_oa', 'oa_status', 'oa_url', 'pdf_url', 'work_license', 'cited_by_count'] as $field) {
                $current = $library->getAttribute($field);
                if ($current !== null && $current !== '' && self::sameValue($current, $canonical->getAttribute($field))) {
                    $update[$field] = null;
                    $report['cleared'][] = $field;
                }
            }
        }

        // Never offer this work again: its identifiers join the row's rejected set.
        $rejected = self::rejectedIdentifiers($library);
        if ($canonical) {
            $ids = [];
            foreach (self::REJECTABLE_ID_KEYS as $k) {
                $v = trim((string) ($canonical->getAttribute($k) ?? ''));
                if ($v !== '') $ids[$k] = $v;
            }
            if ($ids !== []) {
                $rejected[] = $ids + ['title' => $canonical->title, 'rejected_at' => now()->toIso8601String()];
            }
        }

        $now = now();
        DB::connection('pgsql_admin')
            ->table('library')
            ->where('book', $library->book)
            ->update([
                'canonical_source_id'      => null,
                'canonical_match_score'    => null,
                'canonical_metadata_score' => null,
                'canonical_match_method'   => self::USER_UNLINKED_METHOD,
                'canonical_matched_at'     => $now,
                'canonical_matched_by'     => $matchedBy,
                'human_reviewed_at'        => $now,
                'source_verify_undo'       => null,
                'source_rejected_ids'      => json_encode(array_values($rejected)),
                'updated_at'               => $now,
            ] + $update);

        // The author links a canonical asserted have no basis once it's gone (docs/authors.md).
        try {
            app(\App\Services\Authors\AuthorLinker::class)->unlinkCanonicalDerived($library->book);
        } catch (\Throwable $e) {
            Log::warning('Author unlinking failed after source unlink', ['book' => $library->book, 'error' => $e->getMessage()]);
        }

        Log::info('source unlinked', ['book' => $library->book, 'canonical' => $canonicalId, 'by' => $matchedBy] + $report);

        return $report;
    }

    /** The row's rejected-work identifier sets (see unlinkVerified). */
    public static function rejectedIdentifiers(PgLibrary $library): array
    {
        $raw = self::decodeJson($library->source_rejected_ids ?? null);
        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /** True when a candidate/canonical shares any identifier with a work the owner rejected. */
    public static function isRejectedWork(array $rejected, array $work): bool
    {
        foreach ($rejected as $ids) {
            foreach (self::REJECTABLE_ID_KEYS as $k) {
                $a = strtolower(trim((string) ($ids[$k] ?? '')));
                $b = strtolower(trim((string) ($work[$k] ?? '')));
                if ($a !== '' && $a === $b) return true;
            }
        }
        return false;
    }

    private static function decodeJson(mixed $v): mixed
    {
        if (is_string($v) && $v !== '') {
            return json_decode($v, true);
        }
        return $v;
    }

    /** Loose equality for snapshot comparison: DB round-trips turn 2006 into "2006", true into 1. */
    private static function sameValue(mixed $a, mixed $b): bool
    {
        $norm = function ($v) {
            if ($v === null || $v === '') return '';
            if (is_bool($v)) return $v ? '1' : '0';
            if ($v instanceof \DateTimeInterface) return $v->format(DATE_ATOM);
            return trim((string) $v);
        };
        return $norm($a) === $norm($b);
    }

    /**
     * Title-search guard. Both title and author must be present and non-junk for the
     * matcher to have enough signal to disambiguate candidates. Junk titles ("Untitled",
     * very short strings, all-numeric) silently waste API calls and can produce dodgy
     * matches when a candidate happens to score above threshold by coincidence.
     */
    /**
     * Confirm-flow title guard: the same junk/length checks as hasUsableTitleAndAuthor but WITHOUT
     * the author requirement — the [check source] UI shows a shortlist and the human disambiguates,
     * so a title alone is enough signal. Gate is "is there a real title at all?".
     */
    private function hasUsableTitle(PgLibrary $library): bool
    {
        $title = trim((string) ($library->title ?? ''));

        if ($title === '') return false;
        if (strlen($title) < 5) return false;
        if (preg_match('/^(untitled|new (book|document)|test|sample|draft)$/i', $title)) return false;
        if (preg_match('/^[\d\s]+$/', $title)) return false;
        if (preg_match('/^(.)\1+$/', $title)) return false;

        return true;
    }

    private function hasUsableTitleAndAuthor(PgLibrary $library): bool
    {
        $title  = trim((string) ($library->title  ?? ''));
        $author = trim((string) ($library->author ?? ''));

        if ($title === '' || $author === '') return false;
        if (strlen($title) < 5) return false;

        // The placeholder title we ship with the "new book" form, plus common junk
        // patterns. Anchored at the start so legitimate titles containing the word
        // (e.g. an art-history reference to "Untitled (1948)") still pass — provided
        // they have more after it.
        if (preg_match('/^(untitled|new (book|document)|test|sample|draft)$/i', $title)) return false;
        // All-numeric or repeating-single-char titles are degenerate.
        if (preg_match('/^[\d\s]+$/', $title)) return false;
        if (preg_match('/^(.)\1+$/', $title)) return false;

        return true;
    }

    /**
     * Record that the matcher tried this row and failed all waves. Lets future
     * `--missing-only` runs skip rows tried recently, instead of re-burning
     * three external API calls per row every run.
     */
    private function stampNoMatch(PgLibrary $library, bool $dryRun): void
    {
        if ($dryRun) return;

        $now = now();
        DB::connection('pgsql_admin')
            ->table('library')
            ->where('book', $library->book)
            ->update([
                'canonical_match_method' => self::NO_MATCH_METHOD,
                'canonical_matched_at'   => $now,
                'canonical_matched_by'   => self::MATCHER_IDENTITY,
                'updated_at'             => $now,
            ]);

        $library->canonical_match_method = self::NO_MATCH_METHOD;
        $library->canonical_matched_at   = $now;
        $library->canonical_matched_by   = self::MATCHER_IDENTITY;
    }

    /**
     * Promote an already-normalised work (OpenAlexService::normaliseWork shape) into
     * a canonical_source row and link the given library row to it.
     *
     * Used by import flows that *already have* OpenAlex metadata in hand (e.g. the
     * URL-import path resolves metadata during inspect), so we don't re-fetch what
     * we already fetched. Returns the upserted CanonicalSource.
     *
     * @param array $normalised  Same shape as OpenAlexService::normaliseWork()
     */
    public function linkFromNormalisedWork(
        PgLibrary $library,
        array $normalised,
        string $foundationSource = 'openalex_ingest',
        string $method = 'openalex_doi'
    ): CanonicalSource {
        $canonical = $this->upsertCanonicalFromNormalised($normalised, $foundationSource, false);
        $this->linkLibraryToCanonical($library, $canonical, 1.0, $method, false);
        return $canonical;
    }

    /**
     * Link a library row to a canonical that ALREADY exists, as another version
     * of the same work. Link only: unlike verifyAndLink() the row's own citation
     * columns are left exactly as they are, and unlike match() no identifier is
     * searched for — the caller already knows which work this is (e.g. a user
     * re-importing their own copy of a book they exported from Hyperlit;
     * method `vault_reimport`).
     */
    public function linkToExistingCanonical(PgLibrary $library, CanonicalSource $canonical, string $method): void
    {
        $this->linkLibraryToCanonical($library, $canonical, 1.0, $method, false);
    }

    /**
     * Find-or-create a WEB canonical, identity-keyed on the URL, and link the
     * library row to it. This is the version-grouping canonical for a
     * non-academic source whose page content has been VERIFIED against the
     * citation (caller's responsibility — never call this for an unverified or
     * title-only match). It carries NO academic signals: type='web',
     * foundation_source='web_verified', no DOI/openalex_id — the honest claim
     * is "a URL that had this content", not "a legitimate authored work".
     * Multiple library rows for the same URL group under one such canonical.
     */
    public function linkWebSourceToCanonical(
        PgLibrary $library,
        string $url,
        ?string $title = null,
        ?string $author = null,
        ?int $year = null
    ): CanonicalSource {
        $canonical = CanonicalSource::where('source_url', $url)->first();
        if (!$canonical) {
            $canonical = CanonicalSource::create([
                'source_url'        => $url,
                'title'             => $title,
                'author'            => $author,
                'year'              => $year,
                'type'              => 'web',           // NOT 'article' — honest marking
                'foundation_source' => 'web_verified',
            ]);
        }
        // match_score 1.0 = URL+content identity confirmed; method names the route.
        $this->linkLibraryToCanonical($library, $canonical, 1.0, 'web_url_verified', false);
        return $canonical;
    }

    // ──────────────────────────────────────────────────────────────────
    // Wave: external API attempts
    // ──────────────────────────────────────────────────────────────────

    private function tryOpenAlexDoi(PgLibrary $library, string $doi, bool $dryRun): ?array
    {
        try {
            $normalised = $this->openAlex->fetchByDoi($doi);
        } catch (\Throwable $e) {
            $this->logFail('openalex_doi', $library, $e);
            return null;
        }
        if (!$normalised) return null;

        $canonical = $this->upsertCanonicalFromNormalised($normalised, 'openalex_ingest', $dryRun);
        $this->linkLibraryToCanonical($library, $canonical, 1.0, 'openalex_doi', $dryRun);
        return $this->result(self::STATUS_LINKED_NEW, $canonical->id ?? null, 'openalex_doi', 1.0, 'matched via OpenAlex DOI');
    }

    private function tryTitleSearch(PgLibrary $library, string $title, string $variant, bool $dryRun): ?array
    {
        // OpenAlex
        if ($best = $this->bestOpenAlexCandidate($library, $title)) {
            $canonical = $this->upsertCanonicalFromNormalised($best['normalised'], 'openalex_ingest', $dryRun);
            $method = "openalex_title_{$variant}";
            $this->linkLibraryToCanonical($library, $canonical, $best['score'], $method, $dryRun);
            return $this->result(self::STATUS_LINKED_NEW, $canonical->id ?? null, $method, $best['score'], 'matched via OpenAlex title search');
        }

        // Open Library
        if ($best = $this->bestOpenLibraryCandidate($library, $title)) {
            $canonical = $this->upsertCanonicalFromNormalised($best['normalised'], 'open_library_ingest', $dryRun);
            $method = "open_library_{$variant}";
            $this->linkLibraryToCanonical($library, $canonical, $best['score'], $method, $dryRun);
            return $this->result(self::STATUS_LINKED_NEW, $canonical->id ?? null, $method, $best['score'], 'matched via Open Library search');
        }

        // Semantic Scholar
        if ($best = $this->bestSemanticScholarCandidate($library, $title)) {
            $canonical = $this->upsertCanonicalFromNormalised($best['normalised'], 'semantic_scholar_ingest', $dryRun);
            $method = "semantic_scholar_{$variant}";
            $this->linkLibraryToCanonical($library, $canonical, $best['score'], $method, $dryRun);
            return $this->result(self::STATUS_LINKED_NEW, $canonical->id ?? null, $method, $best['score'], 'matched via Semantic Scholar search');
        }

        return null;
    }

    private function bestOpenAlexCandidate(PgLibrary $library, string $title): ?array
    {
        try {
            $candidates = $this->openAlex->fetchFromOpenAlex($title, 5);
        } catch (\Throwable $e) {
            $this->logFail('openalex_title', $library, $e);
            return null;
        }
        return $this->pickBestCandidate($library, $candidates);
    }

    private function bestOpenLibraryCandidate(PgLibrary $library, string $title): ?array
    {
        try {
            $candidates = $this->searchOpenLibrary($title, $library->author ?: null);
        } catch (\Throwable $e) {
            $this->logFail('open_library_title', $library, $e);
            return null;
        }
        return $this->pickBestCandidate($library, $candidates);
    }

    private function bestSemanticScholarCandidate(PgLibrary $library, string $title): ?array
    {
        try {
            $candidates = $this->semanticScholar->search($title, $library->author ?: null, 5);
        } catch (\Throwable $e) {
            $this->logFail('semantic_scholar_title', $library, $e);
            return null;
        }
        return $this->pickBestCandidate($library, $candidates);
    }

    // ──────────────────────────────────────────────────────────────────
    // Lookup helpers
    // ──────────────────────────────────────────────────────────────────

    private function findExistingCanonical(PgLibrary $library): ?CanonicalSource
    {
        if (!empty($library->openalex_id)) {
            if ($cs = CanonicalSource::where('openalex_id', $library->openalex_id)->first()) return $cs;
        }
        $doi = $this->resolveDoi($library);
        if (!empty($doi)) {
            if ($cs = CanonicalSource::where('doi', $doi)->first()) return $cs;
        }
        if (!empty($library->open_library_key)) {
            if ($cs = CanonicalSource::where('open_library_key', $library->open_library_key)->first()) return $cs;
        }
        return null;
    }

    private function identifierMethod(PgLibrary $library, CanonicalSource $canonical): string
    {
        if (!empty($library->openalex_id) && $library->openalex_id === $canonical->openalex_id) return 'existing_openalex_id';
        if (!empty($library->doi) && $library->doi === $canonical->doi) return 'existing_doi';
        if (!empty($library->open_library_key) && $library->open_library_key === $canonical->open_library_key) return 'existing_open_library_key';
        return 'existing_unknown';
    }

    private function pickBestCandidate(PgLibrary $library, array $candidates): ?array
    {
        if (empty($candidates)) return null;

        $authors = array_filter(array_map('trim', explode(';', (string) $library->author)));
        $libMeta = [
            'title'     => $library->title,
            'authors'   => array_values($authors),
            'year'      => $library->year,
            'journal'   => $library->journal,
            'publisher' => $library->publisher,
        ];

        $isBook = self::libraryIsBook($library);
        $rowType = strtolower(trim((string) ($library->type ?? '')));
        $best = null;
        foreach ($candidates as $normalised) {
            $score = self::bookTypeAdjusted($this->subtitleAwareScore($libMeta, $normalised), $isBook, $normalised, $rowType);
            if ($best === null || $score > $best['score']) {
                $best = ['normalised' => $normalised, 'score' => $score];
            }
        }

        return ($best && $best['score'] >= self::TITLE_SEARCH_MIN_SCORE) ? $best : null;
    }

    /**
     * The DOI to match on: the `doi` column if set, otherwise one extracted from the `url` or
     * `bibtex` (uploads frequently put the DOI in the URL — e.g. https://doi.org/10.x/… — and
     * never normalise it into the `doi` column, which silently skipped the instant DOI wave).
     */
    private function resolveDoi(PgLibrary $library): ?string
    {
        if (!empty($library->doi)) return $library->doi;
        foreach ([(string) ($library->url ?? ''), (string) ($library->bibtex ?? '')] as $text) {
            if ($text === '') continue;
            $doi = $this->openAlex->extractDoi($text);
            if ($doi) return $doi;
        }
        return null;
    }

    private function shortenTitle(?string $title): ?string
    {
        if (!$title) return null;
        // Strip a trailing subtitle after the first ":" (common BibTeX pattern).
        $colon = strpos($title, ':');
        if ($colon === false || $colon < 8) return null; // ignore titles that are mostly subtitle
        return trim(substr($title, 0, $colon));
    }

    // ──────────────────────────────────────────────────────────────────
    // canonical_source writes
    // ──────────────────────────────────────────────────────────────────

    private function createCanonicalFromLibraryRow(PgLibrary $library, bool $dryRun): CanonicalSource
    {
        $data = [
            'title'             => $library->title,
            'author'            => $library->author,
            'year'              => $library->year,
            'journal'           => $library->journal,
            'publisher'         => $library->publisher,
            'abstract'          => $library->abstract,
            'type'              => $library->type,
            'language'          => $library->language,
            'doi'               => $library->doi,
            'openalex_id'       => $library->openalex_id,
            'open_library_key'  => $library->open_library_key ?? null,
            'is_oa'             => $library->is_oa,
            'oa_status'         => $library->oa_status,
            'oa_url'            => $library->oa_url ?? null,
            'pdf_url'           => $library->pdf_url ?? null,
            'work_license'      => $library->work_license ?? null,
            'cited_by_count'    => $library->cited_by_count,
            'foundation_source' => 'openalex_ingest',
        ];

        return $dryRun ? new CanonicalSource($data) : CanonicalSource::create($data);
    }

    /**
     * Public entry-point used by the citation search path. Wraps the private
     * upsert so the CitationSearchService can write external API results
     * (OpenAlex/Open Library) into canonical_source without going through the
     * library-row-first canonicalize pipeline. Idempotent — repeat calls with the
     * same identifier return the existing canonical.
     */
    public function ingestExternal(array $normalised, string $foundationSource): CanonicalSource
    {
        return $this->upsertCanonicalFromNormalised($normalised, $foundationSource, false);
    }

    /**
     * Upsert a canonical_source row from a normalised work array (compatible with
     * OpenAlexService::normaliseWork / OpenLibraryService::normaliseDoc / SemanticScholarService normalised result).
     */
    private function upsertCanonicalFromNormalised(array $n, string $foundationSource, bool $dryRun): CanonicalSource
    {
        // Idempotency: re-use any existing canonical that shares an identifier. Backfill missing OA
        // fields from the fresh candidate (a work first canonicalised without OA data — e.g. a
        // DOI-only pipeline match — gains its readable oa_url/pdf_url when re-resolved by title).
        if (!empty($n['openalex_id'])) {
            if ($existing = CanonicalSource::where('openalex_id', $n['openalex_id'])->first()) return $this->backfillOaFields($existing, $n, $dryRun);
        }
        if (!empty($n['doi'])) {
            if ($existing = CanonicalSource::where('doi', $n['doi'])->first()) return $this->backfillOaFields($existing, $n, $dryRun);
        }
        if (!empty($n['open_library_key'])) {
            if ($existing = CanonicalSource::where('open_library_key', $n['open_library_key'])->first()) return $this->backfillOaFields($existing, $n, $dryRun);
        }
        if (!empty($n['semantic_scholar_id'])) {
            if ($existing = CanonicalSource::where('semantic_scholar_id', $n['semantic_scholar_id'])->first()) return $this->backfillOaFields($existing, $n, $dryRun);
        }

        $data = [
            'title'               => $n['title'] ?? null,
            'author'              => $n['author'] ?? null,
            'year'                => $n['year'] ?? null,
            'journal'             => $n['journal'] ?? null,
            'publisher'           => $n['publisher'] ?? null,
            'abstract'            => $n['abstract'] ?? null,
            'type'                => $n['type'] ?? null,
            'language'            => $n['language'] ?? null,
            'doi'                 => $n['doi'] ?? null,
            'openalex_id'         => $n['openalex_id'] ?? null,
            'open_library_key'    => $n['open_library_key'] ?? null,
            'is_oa'               => $n['is_oa'] ?? null,
            'oa_status'           => $n['oa_status'] ?? null,
            'oa_url'              => $n['oa_url'] ?? null,
            'pdf_url'             => $n['pdf_url'] ?? null,
            'work_license'        => $n['work_license'] ?? null,
            'first_page'          => $n['first_page'] ?? null,
            'last_page'           => $n['last_page'] ?? null,
            'volume'              => $n['volume'] ?? null,
            'issue'               => $n['issue'] ?? null,
            'cited_by_count'      => $n['cited_by_count'] ?? null,
            'semantic_scholar_id' => $n['semantic_scholar_id'] ?? null,
            'authorships'         => !empty($n['authorships']) ? $n['authorships'] : null,
            'foundation_source'   => $foundationSource,
        ];

        return $dryRun ? new CanonicalSource($data) : CanonicalSource::create($data);
    }

    /**
     * Fill in OA/full-text fields on an existing canonical that lacks them, from a fresh normalised
     * candidate. Only writes columns that are currently null/empty — never overwrites curated data.
     */
    private function backfillOaFields(CanonicalSource $existing, array $n, bool $dryRun): CanonicalSource
    {
        if ($dryRun) return $existing;

        $fill = [];
        // volume/issue ride the same only-fill-nulls contract: journal-harvest
        // re-enumeration is the heal path for canonicals created before the
        // columns existed (publication-order sorting needs them).
        foreach (['oa_url', 'pdf_url', 'oa_status', 'work_license', 'volume', 'issue'] as $f) {
            if (($existing->$f === null || $existing->$f === '') && !empty($n[$f])) {
                $fill[$f] = $n[$f];
            }
        }
        if ($existing->is_oa === null && array_key_exists('is_oa', $n) && $n['is_oa'] !== null) {
            $fill['is_oa'] = $n['is_oa'];
        }
        // Author IDS, same only-fill-nulls contract: a canonical first stored with a name
        // string alone gains the ids a later lookup of the same work carries (docs/authors.md).
        if (empty($existing->authorships) && !empty($n['authorships']) && is_array($n['authorships'])) {
            $fill['authorships'] = $n['authorships'];
        }

        if ($fill) {
            $existing->forceFill($fill)->save();
        }
        return $existing;
    }

    private function linkLibraryToCanonical(
        PgLibrary $library,
        CanonicalSource $canonical,
        float $score,
        string $method,
        bool $dryRun
    ): void {
        if ($dryRun || !$canonical->exists) return;

        // A web page is never recorded as a BOOK's version (App\Support\WorkTypes). Every link
        // path comes through here: the citation scan's stub link, canonicalize's title search,
        // verify, vault re-import.
        if (!\App\Support\WorkTypes::mayBeVersionOf($library->type ?? null, $library->creator ?? null, $canonical->type ?? null)) {
            Log::warning('Refused to link a web page as a version of a book', [
                'book' => $library->book, 'canonical' => $canonical->id, 'method' => $method,
            ]);
            return;
        }

        $metadataScore = $this->scoreLibraryAgainstCanonical($library, $canonical);
        $now = now();

        DB::connection('pgsql_admin')
            ->table('library')
            ->where('book', $library->book)
            ->update([
                'canonical_source_id'      => $canonical->id,
                'canonical_match_score'    => $score,
                'canonical_metadata_score' => $metadataScore,
                'canonical_match_method'   => $method,
                'canonical_matched_at'     => $now,
                'canonical_matched_by'     => self::MATCHER_IDENTITY,
                'updated_at'               => $now,
            ]);

        $library->canonical_source_id      = $canonical->id;
        $library->canonical_match_score    = $score;
        $library->canonical_metadata_score = $metadataScore;
        $library->canonical_match_method   = $method;
        $library->canonical_matched_at     = $now;
        $library->canonical_matched_by     = self::MATCHER_IDENTITY;
    }

    /**
     * Score the library row's metadata against the canonical's metadata. Used to detect
     * sloppy library rows whose identifier matches but whose title/author/year do not.
     *
     * Returns null only when there's nothing to compare (no title on either side).
     */
    private function scoreLibraryAgainstCanonical(PgLibrary $library, CanonicalSource $canonical): ?float
    {
        if (empty($library->title) || empty($canonical->title)) return null;

        $authors = array_filter(array_map('trim', explode(';', (string) $library->author)));
        $libMeta = [
            'title'     => $library->title,
            'authors'   => array_values($authors),
            'year'      => $library->year,
            'journal'   => $library->journal,
            'publisher' => $library->publisher,
        ];

        $canonicalMeta = [
            'title'     => $canonical->title,
            'author'    => $canonical->author,
            'year'      => $canonical->year,
            'journal'   => $canonical->journal,
            'publisher' => $canonical->publisher,
        ];

        $result = $this->openAlex->metadataScore($libMeta, $canonicalMeta);
        return (float) ($result['score'] ?? 0);
    }

    // ──────────────────────────────────────────────────────────────────
    // Utility
    // ──────────────────────────────────────────────────────────────────

    // ──────────────────────────────────────────────────────────────────
    // Preview helpers (read-only; no DB writes)
    // ──────────────────────────────────────────────────────────────────

    private function previewResult(
        string $status,
        ?string $method,
        ?float $score,
        ?array $candidate,
        array $alternates = [],
        bool $alreadyLinked = false,
        ?array $current = null,
    ): array {
        return [
            'status'        => $status,
            'method'        => $method,
            'score'         => $score,
            'candidate'     => $candidate,
            'alternates'    => $alternates,
            'alreadyLinked' => $alreadyLinked,
            'current'       => $current,
        ];
    }

    /**
     * Broad shortlist search for the confirm flow. Unlike the autonomous tryTitleSearch (first
     * provider to clear 0.5 wins), this AGGREGATES all providers + any ISBN hits into one pool,
     * ranks + dedupes them, keeps everything above the loose PREVIEW_MIN_SCORE floor, and returns
     * the top $limit as candidate + alternates for the user to pick from. No writes.
     */
    private function previewBroadSearch(PgLibrary $library, string $title, string $variant, array $isbnCandidates, int $limit): ?array
    {
        $pool = $isbnCandidates;

        // userFacing/failFast: the preview path is only reached from the
        // interactive check-source controllers. On a provider 429, skip the
        // sleep-retry ladders (they stack across the cascade into a minutes-long
        // "Checking…") — the other providers' candidates still fill the pool.
        // The autonomous path (tryTitleSearch, via the scan job) keeps retries.
        $providers = [
            ['openalex',         fn() => $this->openAlex->fetchFromOpenAlex($title, 5, 1, userFacing: true)],
            ['open_library',     fn() => $this->searchOpenLibrary($title, $library->author ?: null)],
            ['semantic_scholar', fn() => $this->semanticScholar->search($title, $library->author ?: null, 5, failFast: true)],
        ];
        foreach ($providers as [$name, $fetch]) {
            try {
                $pool = array_merge($pool, $fetch());
            } catch (\Throwable $e) {
                $this->logFail("{$name}_title", $library, $e);
            }
        }

        $rejected = self::rejectedIdentifiers($library);
        if ($rejected !== []) {
            $pool = array_values(array_filter($pool, fn ($c) => is_array($c) && !self::isRejectedWork($rejected, $c)));
        }

        if (empty($pool)) return null;

        $ranked = $this->dedupeRanked($this->rankCandidates($library, $pool));
        $ranked = array_values(array_filter($ranked, fn($r) => $r['score'] >= self::PREVIEW_MIN_SCORE));
        if (empty($ranked)) return null;

        $top = array_slice($ranked, 0, $limit);
        $top = $this->crossCheckBorrowedDois($top);
        $src = (string) ($top[0]['normalised']['source'] ?? 'external');

        // Annotate each candidate with its own score so the confirm UI can show per-row confidence.
        // match_score is a transient display field — the canonical write-path ignores unknown keys.
        $annotate = fn($r) => $r['normalised'] + ['match_score' => round((float) $r['score'], 4)];

        return $this->previewResult(
            self::STATUS_LINKED_NEW,
            "{$src}_{$variant}",
            $top[0]['score'],
            $annotate($top[0]),
            array_map($annotate, array_slice($top, 1)),
        );
    }

    /**
     * ISBN candidates for the pool: extract an ISBN from bibtex/url (there is no isbn column) and
     * look it up on Open Library. A correct-ISBN edition scores high via the normal scorer, so it
     * needs no special-casing — it just enters the ranked pool. Returns [] when there's no ISBN.
     */
    private function previewIsbnCandidates(PgLibrary $library): array
    {
        $isbn = $this->resolveIsbn($library);
        if ($isbn === null) return [];
        try {
            return $this->openLibrary->searchByIsbn($isbn, 5);
        } catch (\Throwable $e) {
            $this->logFail('open_library_isbn', $library, $e);
            return [];
        }
    }

    /** The ISBN to look up: extracted from `bibtex` or `url` (mirrors resolveDoi; no isbn column). */
    private function resolveIsbn(PgLibrary $library): ?string
    {
        foreach ([(string) ($library->bibtex ?? ''), (string) ($library->url ?? '')] as $text) {
            if ($text === '') continue;
            $isbn = $this->openAlex->extractIsbn($text);
            if ($isbn) return $isbn;
        }
        return null;
    }

    /**
     * Collapse candidates that are the same work (same identifier, else same title+year). Input is
     * already sorted best-first, so the first occurrence of each key is the highest-scoring — keep it.
     */
    private function dedupeRanked(array $ranked): array
    {
        $seen = [];
        $out = [];
        foreach ($ranked as $r) {
            $n = $r['normalised'];
            $key = $n['doi'] ?? $n['openalex_id'] ?? $n['open_library_key'] ?? $n['semantic_scholar_id'] ?? null;
            if (!$key) {
                $title = strtolower(trim((string) ($n['title'] ?? '')));
                if ($title === '') { $out[] = $r; continue; }  // no signal to dedupe on — keep it
                $key = $title . '|' . (string) ($n['year'] ?? '');
            }
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $r;
        }
        return $out;
    }

    /** How many shortlist candidates the borrowed-DOI cross-check looks at (one pooled OpenAlex call). */
    private const DOI_CROSSCHECK_MAX = 8;

    /** Candidate types that are journal pieces — never the record OF a book. */
    private const JOURNAL_PIECE_TYPES = ['article', 'journal-article', 'review', 'book-review', 'peer-review', 'editorial', 'letter', 'erratum'];

    /**
     * Types that are a review OF another work and carry its title — OpenAlex/Crossref `book-review`
     * (Choice Reviews Online files one for nearly every academic book: "The wealth of networks…",
     * 2006, 90% match, ranked above the book itself) and `peer-review`. Demoted whatever the row's
     * type, because most uploads have NO type and the book-only rule never fires for them. Plain
     * `review` is NOT here: in OpenAlex that is a review ARTICLE (a survey), a legitimate source.
     */
    private const REVIEW_OF_WORK_TYPES = ['book-review', 'peer-review'];

    /**
     * Aggregators attach DOIs that belong to OTHER works. Semantic Scholar tags Benkler's *The Wealth
     * of Networks* (type null, no venue) with 10.2307/20455766 — a review of the book by Lior
     * Strahilevitz in the Yale Law Journal — and verifying it linked the book to the review. The DOI
     * is the strongest identifier we write, so a non-OpenAlex candidate's DOI is checked against
     * OpenAlex's record FOR THAT DOI: if that record is plainly a different work (none of the
     * candidate's authors, or a journal article where the candidate is a book), the DOI is dropped
     * from the candidate and described in `doi_conflict`, so the confirm list can say so and verify
     * links the work without it. One pooled request; a failed lookup leaves candidates untouched.
     *
     * @param  list<array{normalised: array, score: float}>  $ranked
     * @return list<array{normalised: array, score: float}>
     */
    private function crossCheckBorrowedDois(array $ranked): array
    {
        $dois = [];
        foreach ($ranked as $i => $r) {
            if (count($dois) >= self::DOI_CROSSCHECK_MAX) break;
            $n = $r['normalised'];
            $doi = trim((string) ($n['doi'] ?? ''));
            if ($doi === '' || ($n['source'] ?? null) === 'openalex') continue; // OpenAlex's own DOI is its record
            $dois[$i] = $doi;
        }
        if ($dois === []) return $ranked;

        try {
            $records = $this->openAlex->fetchByDoiBatch($dois);
        } catch (\Throwable $e) {
            Log::warning('borrowed-DOI cross-check failed', ['error' => $e->getMessage()]);
            return $ranked;
        }

        foreach ($dois as $i => $doi) {
            $record = $records[$i] ?? null;
            if (!is_array($record) || empty($record['title'])) continue;
            $candidate = $ranked[$i]['normalised'];
            if (!self::doiRecordIsAnotherWork($candidate, $record, $this->openAlex)) continue;

            unset($ranked[$i]['normalised']['doi']);
            $ranked[$i]['normalised']['doi_conflict'] = [
                'doi'     => $doi,
                'title'   => $record['title'] ?? null,
                'author'  => $record['author'] ?? null,
                'journal' => $record['journal'] ?? null,
                'type'    => $record['type'] ?? null,
                'year'    => $record['year'] ?? null,
            ];
        }

        return $ranked;
    }

    /** Is OpenAlex's record for a candidate's DOI a different work from the candidate? */
    public static function doiRecordIsAnotherWork(array $candidate, array $record, OpenAlexService $openAlex): bool
    {
        $candAuthors = array_values(array_filter(array_map('trim', explode(';', (string) ($candidate['author'] ?? '')))));
        $recordAuthor = trim((string) ($record['author'] ?? ''));

        // Both name people and none of them match → another work (a review is by its reviewer).
        if ($candAuthors !== [] && $recordAuthor !== '') {
            $s = $openAlex->metadataScore(
                ['title' => $candidate['title'] ?? '', 'authors' => $candAuthors, 'year' => $candidate['year'] ?? null],
                $record,
            );
            if (($s['reason'] ?? null) === 'author_hard_reject') return true;
        }

        $recordIsJournalPiece = in_array(strtolower((string) ($record['type'] ?? '')), self::JOURNAL_PIECE_TYPES, true)
            && trim((string) ($record['journal'] ?? '')) !== '';

        // The DOI's record is a journal piece whose FIRST author is none of the candidate's people →
        // a review of the candidate's work. A review's DOI registration often names the REVIEWED
        // author after the reviewer: OpenAlex has 10.2307/20455766 as "Lior Strahilevitz; Yochai
        // Roberts Benkler", so the any-author check above passes it, and that is exactly how
        // Semantic Scholar's Benkler record (which kept only Benkler) slipped through. A genuine
        // article's own author list includes its first author, so this leaves it alone.
        $recordAuthors = array_values(array_filter(array_map('trim', explode(';', $recordAuthor))));
        if ($recordIsJournalPiece && $candAuthors !== [] && count($recordAuthors) >= 2) {
            $s = $openAlex->metadataScore(
                ['title' => $candidate['title'] ?? '', 'authors' => $candAuthors, 'year' => $candidate['year'] ?? null],
                ['author' => $recordAuthors[0]] + $record,
            );
            if (($s['reason'] ?? null) === 'author_hard_reject') return true;
        }

        // The candidate is a book and the DOI's record is a piece in a journal → a review of it.
        $candIsBook = in_array(strtolower((string) ($candidate['type'] ?? '')), ['book', 'monograph', 'edited-book'], true)
            || ($candidate['source'] ?? null) === 'openlibrary';

        return $candIsBook && $recordIsJournalPiece;
    }

    /**
     * Open Library keeps a book's subtitle in a separate field and matches `title=` against the main
     * title only, and its `author=` filter misses an initialled name: "The wealth of networks: how
     * social production…" by "Y. Benkler" finds NOTHING, while "The wealth of networks" by "Benkler"
     * finds the 2006 Yale book. So an empty answer is retried once with the main title and the first
     * author's surname. One extra request, only when the first came back empty.
     */
    private function searchOpenLibrary(string $title, ?string $author): array
    {
        $found = $this->openLibrary->search($title, $author, 5);
        if ($found !== []) return $found;

        $main = self::mainTitle($title);
        $surname = self::firstAuthorSurname($author);
        if ($main === null && $surname === $author) return [];

        return $this->openLibrary->search($main ?? $title, $surname, 5);
    }

    /**
     * The part of "Main: Subtitle" before the colon, or null when there is no subtitle or the main
     * part is too thin to identify a work on its own (fewer than two words of 3+ letters —
     * "Introduction: …", "Capital: …" would match anything).
     */
    public static function mainTitle(string $title): ?string
    {
        if (!preg_match('/^(.+?)\s*[:–—]\s*\S/u', $title, $m)) return null;
        $main = trim($m[1]);
        preg_match_all('/\p{L}{3,}/u', $main, $words);
        return count($words[0]) >= 2 ? $main : null;
    }

    /** "Y. Benkler" / "Benkler, Yochai" / "Yochai Benkler; Other" → "Benkler". */
    public static function firstAuthorSurname(?string $author): ?string
    {
        $first = trim(explode(';', (string) $author)[0]);
        if ($first === '') return null;
        if (str_contains($first, ',')) return trim(explode(',', $first)[0]) ?: null;
        $parts = preg_split('/\s+/', $first);
        return end($parts) ?: null;
    }

    /**
     * A candidate that carries only a book's MAIN title (Open Library's "The wealth of networks")
     * scored 0.21 on title against the row's "The wealth of networks: how social production…" —
     * the subtitle words count as missing. When the row has a subtitle and the candidate has none,
     * it is also scored against the row's main title, discounted a little because the subtitle is
     * unconfirmed, and the better score is kept. Here, not in WorkScorer: that scorer also serves
     * citation resolution and harvest, which this change has not been measured against.
     */
    private const MAIN_TITLE_ONLY_DISCOUNT = 0.9;

    private function subtitleAwareScore(array $libMeta, array $candidate): float
    {
        $score = (float) ($this->openAlex->metadataScore($libMeta, $candidate)['score'] ?? 0);

        $main = self::mainTitle((string) ($libMeta['title'] ?? ''));
        $candTitle = (string) ($candidate['title'] ?? '');
        if ($main === null || $candTitle === '' || self::mainTitle($candTitle) !== null || preg_match('/[:–—]/u', $candTitle)) {
            return $score;
        }

        $mainScore = (float) ($this->openAlex->metadataScore(['title' => $main] + $libMeta, $candidate)['score'] ?? 0);
        return max($score, $mainScore * self::MAIN_TITLE_ONLY_DISCOUNT);
    }

    /** Does the library row describe a book (its type, or a @book bibtex entry)? */
    private static function libraryIsBook(PgLibrary $library): bool
    {
        $type = strtolower(trim((string) ($library->type ?? '')));
        if (in_array($type, ['book', 'monograph', 'edited-book'], true)) return true;
        return (bool) preg_match('/^\s*@book\s*\{/i', (string) ($library->bibtex ?? ''));
    }

    /**
     * A book's title is shared by every review of it, and reviews are separate works in OpenAlex /
     * Crossref (typed `article`/`review`, published in a journal). When the row is a book, such a
     * candidate stays in the [check source] list (the human can still pick it, and its match % is
     * unchanged) but is ORDERED below the book; the autonomous match() needs it to clear
     * TITLE_SEARCH_MIN_SCORE after the penalty.
     */
    private const BOOK_VS_JOURNAL_PIECE_PENALTY = 0.6;

    /** Score every candidate against the library row and return them sorted best-first. */
    private function rankCandidates(PgLibrary $library, array $candidates): array
    {
        if (empty($candidates)) return [];

        $authors = array_filter(array_map('trim', explode(';', (string) $library->author)));
        $libMeta = [
            'title'     => $library->title,
            'authors'   => array_values($authors),
            'year'      => $library->year,
            'journal'   => $library->journal,
            'publisher' => $library->publisher,
        ];

        $isBook = self::libraryIsBook($library);
        $rowType = strtolower(trim((string) ($library->type ?? '')));
        $scored = [];
        foreach ($candidates as $normalised) {
            $score = $this->subtitleAwareScore($libMeta, $normalised);
            // `score` stays the honest metadata match (shown as "N% match", tested against the
            // junk floor); `rank` only decides ORDER, so a review can't outrank the book it reviews.
            $scored[] = ['normalised' => $normalised, 'score' => $score, 'rank' => self::bookTypeAdjusted($score, $isBook, $normalised, $rowType)];
        }
        usort($scored, fn($a, $b) => $b['rank'] <=> $a['rank']);
        return $scored;
    }

    /**
     * Apply BOOK_VS_JOURNAL_PIECE_PENALTY when the candidate is a review of a work (unless the row is
     * itself one), or when the row is a book and the candidate a journal piece.
     */
    private static function bookTypeAdjusted(float $score, bool $libraryIsBook, array $candidate, string $rowType = ''): float
    {
        $type = strtolower(trim((string) ($candidate['type'] ?? '')));
        $reviewOfWork = in_array($type, self::REVIEW_OF_WORK_TYPES, true) && !in_array($rowType, self::REVIEW_OF_WORK_TYPES, true);
        $pieceVsBook = $libraryIsBook && in_array($type, self::JOURNAL_PIECE_TYPES, true);
        return ($reviewOfWork || $pieceVsBook) ? $score * self::BOOK_VS_JOURNAL_PIECE_PENALTY : $score;
    }

    /** Present a stored canonical as a normalised-work-shaped candidate (carries the identifiers). */
    private function canonicalToCandidate(CanonicalSource $c): array
    {
        return [
            'title'               => $c->title,
            'author'              => $c->author,
            'year'                => $c->year,
            'journal'             => $c->journal,
            'publisher'           => $c->publisher,
            'abstract'            => $c->abstract,
            'type'                => $c->type,
            'language'            => $c->language,
            'doi'                 => $c->doi,
            'openalex_id'         => $c->openalex_id,
            'open_library_key'    => $c->open_library_key,
            'semantic_scholar_id' => $c->semantic_scholar_id,
            'is_oa'               => $c->is_oa,
            'oa_status'           => $c->oa_status,
            'oa_url'              => $c->oa_url,
            'pdf_url'             => $c->pdf_url,
            'work_license'        => $c->work_license,
            'cited_by_count'      => $c->cited_by_count,
            'source'              => 'canonical',
        ];
    }

    /** Build a candidate from a library row that already carries OpenAlex metadata (wave 2). */
    private function libraryRowAsCandidate(PgLibrary $library): array
    {
        return [
            'title'            => $library->title,
            'author'           => $library->author,
            'year'             => $library->year,
            'journal'          => $library->journal,
            'publisher'        => $library->publisher,
            'abstract'         => $library->abstract,
            'type'             => $library->type,
            'language'         => $library->language,
            'doi'              => $library->doi,
            'openalex_id'      => $library->openalex_id,
            'open_library_key' => $library->open_library_key ?? null,
            'is_oa'            => $library->is_oa,
            'oa_status'        => $library->oa_status,
            'oa_url'           => $library->oa_url ?? null,
            'pdf_url'          => $library->pdf_url ?? null,
            'work_license'     => $library->work_license ?? null,
            'cited_by_count'   => $library->cited_by_count,
            'source'           => 'openalex',
        ];
    }

    /** Map a normalised work's `source` to the canonical foundation_source provenance value. */
    private function foundationFromSource(?string $source): string
    {
        return match ($source) {
            // OpenLibraryService::normaliseDoc emits 'openlibrary' (no underscore); accept both so
            // OL-verified works aren't mislabelled openalex_ingest (which mis-attributes the provider).
            'openlibrary', 'open_library' => 'open_library_ingest',
            'semantic_scholar'            => 'semantic_scholar_ingest',
            default                       => 'openalex_ingest',
        };
    }

    private function result(string $status, ?string $csId, ?string $method, ?float $score, string $reason): array
    {
        return [
            'status'              => $status,
            'canonical_source_id' => $csId,
            'method'              => $method,
            'score'               => $score,
            'reason'              => $reason,
        ];
    }

    private function logFail(string $where, PgLibrary $library, \Throwable $e): void
    {
        Log::warning("CanonicalSourceMatcher: {$where} failed", [
            'book'  => $library->book,
            'title' => $library->title,
            'err'   => $e->getMessage(),
        ]);
    }
}
