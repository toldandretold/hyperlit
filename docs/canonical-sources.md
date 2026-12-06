# Canonical Sources & Versions

How Hyperlit distinguishes "the work being cited" from "the particular uploaded version of it," and how the system reasons about how legitimate each piece is.

Related: `docs/journal-harvest.md` — the diamond-OA journal registry (`journal_sources`) and the journal-level harvest that populates canonicals per journal (`canonical_source.journal_source_id`).

## The problem

A single work (say, Marx's *Capital Vol 1*, Penguin/Fowkes 1976) can end up in the database multiple times: one user uploads a scanned PDF, another paste-imports the EPUB, a third lets the auto-pipeline ingest an OpenAlex stub. Pre-canonical-source, those were three unrelated rows in `library`; there was no notion that they referred to the same work, no way to compare a citation against the *most trustworthy* version, no way to express "this PDF was put here by the publisher" vs. "this is some user's sloppy retype."

## The model

```
        ┌────────────────────────────────────┐
        │         canonical_source           │   ← "what the work is" (citation identity)
        │  doi, openalex_id, canonical title │      Established via OpenAlex / Open Library /
        │  abstract, work_license, pdf_url   │      Semantic Scholar / user assertion / admin.
        │                                    │
        │  author_version_book   ──┐         │
        │  publisher_version_book ─┤         │
        │  commons_version_book  ──┤   ← quick-draw pointers to privileged versions
        │  auto_version_book     ──┤         │
        └────────────────────────────────────┘
                                  │
                                  ▼   (canonical_source_id FK)
        ┌────────────────────────────────────┐
        │             library                │   ← "this particular upload/render" (version)
        │  book PK, creator, creator_token   │      Owns content (nodes, hyperlights), conversion
        │  conversion_method, license, ...   │      provenance, engagement metrics, credibility.
        │  canonical_source_id (nullable)    │
        │  canonical_match_score             │   ← identity confidence (did we get the right work?)
        │  canonical_metadata_score          │   ← metadata quality (is this library row sloppy?)
        └────────────────────────────────────┘
```

**One canonical, many versions.** A canonical row is optional — many `library` rows have `canonical_source_id = NULL` because no match has been found (or attempted). When it's set, the library row is "recognised as a version of" that canonical. Existing rows are never disturbed; the canonical layer is purely additive.

## Files & schemas

| Concern | Table | Model |
|---|---|---|
| Canonical identity | `canonical_source` | `App\Models\CanonicalSource` |
| Version (uploaded copy) | `library` | `App\Models\PgLibrary` |

Migrations adding the canonical layer:
- `2026_05_16_000001_create_canonical_source_table.php` — the canonical table.
- `2026_05_16_000002_add_canonical_columns_to_library_table.php` — `canonical_source_id`, version-level provenance.
- `2026_05_16_000003_add_oa_columns_to_canonical_source.php` — `pdf_url`, `oa_url`, `work_license`, `semantic_scholar_id`.
- `2026_05_16_000004_add_match_metadata_and_auto_version.php` — link metadata + `auto_version_book`.
- `2026_05_17_000001_add_canonical_metadata_score_to_library.php` — the second score.
- `2026_05_17_000002_add_authorships_to_canonical_source.php` — structured author list incl. ORCID.

## Canonical legitimacy — verification signals stack

A canonical row is not "verified" or "unverified" — it's "verified by what," and signals accumulate. Each canonical can carry any combination of:

| Signal | Meaning | Set by |
|---|---|---|
| `openalex_id` | Recognised by OpenAlex (academic-publishing authority) | matcher / ingest pipeline |
| `open_library_key` | Recognised by Open Library (books authority) | matcher / ingest pipeline |
| `semantic_scholar_id` | Recognised by Semantic Scholar | matcher |
| `doi` | Has a registered DOI | usually inherited from one of the above |
| `verified_by_publisher` (bool) | Rights-holder / publisher has claimed this canonical | admin (future) |
| `commons_endorsements` (int) | Number of users who've endorsed it as legit | commons system (future) |
| `creator` / `creator_token` | User who first asserted this canonical (NULL if auto-ingested) | API-side or user form |
| `foundation_source` | Origin tag: `openalex_ingest` / `open_library_ingest` / `semantic_scholar_ingest` / `user_asserted` / `admin_curated` | matcher / ingest |
| `authorships` (JSONB) | Structured author list: name, OpenAlex author ID, **ORCID**, position (first/middle/last), corresponding-author flag. GIN-indexed. Populated when canonical is created via OpenAlex API (DOI or title search). NULL for canonicals created via "promote" path, Open Library, or Semantic Scholar (those sources don't return ORCID). | matcher (OpenAlex paths) |

A canonical for a niche book starts as `creator=<user>, foundation_source=user_asserted, openalex_id=NULL`. If it later turns up in OpenAlex, we stamp `openalex_id` onto the existing row — no migration, no merge. The "kind" of canonical is **derivable from which signals are populated**, not a single enum.

## Version legitimacy — what we know about a library row

When a library row has `canonical_source_id` set, six columns describe the link:

| Column | What it means |
|---|---|
| `canonical_source_id` | Which canonical this version is a copy of. |
| `canonical_match_score` (0–1) | **Identity confidence.** Are we sure it's the same work? `1.0` for DOI / openalex_id / open_library_key matches; computed metadata score for title-only matches. |
| `canonical_metadata_score` (0–1) | **Metadata quality.** How well the library row's *own* title/author/year/journal aligns with the canonical's. **Low value here, even when match_score is high, means the library row is sloppy.** |
| `canonical_match_method` | How the link was established (see method values below). |
| `canonical_matched_at` | When. |
| `canonical_matched_by` | What set the link (`canonicalizer_v1` for the automated matcher; admin overrides will use different identifiers). |

Plus version-level provenance, independent of any canonical link:

| Column | What it means |
|---|---|
| `conversion_method` | How the content was produced: `pdf_ocr` / `pdf_ocr_auto_raw` / `epub_import` / `docx` / `html` / `markdown` / `manual` / `openalex_stub`. |
| `human_reviewed_at` | NULL = no human ever opened/edited it (raw pipeline output). Set when a logged-in user saves the editor. |
| `is_publisher_uploaded` | Only true when the uploader's verified identity matches the canonical's publisher/author. |
| `credibility_score` | Reserved. Algorithm ships later (will combine uploader trust + engagement signals). |
| `creator` / `foundation_source` | Who/what created the row in the first place. |

## The two scores in plain English

| Scenario | match_score | metadata_score | What it tells you |
|---|---|---|---|
| Clean OpenAlex-DOI'd upload | 1.00 | 0.85–1.00 | Verified work, clean library data. **Trustworthy.** |
| User typed a citation, DOI is right, title is garbage | 1.00 | 0.00–0.30 | Right work, **sloppy/dishonest library row**. Downgrade credibility. |
| Title search, decent match | 0.65 | 0.65 | Same value by construction — the title search *is* the metadata score. Probably the right work, judge by how close to 1.0. |
| `canonical_source_id` IS NULL | NULL | NULL | Unverified. We have no external truth to compare against. |
| Auto-version (system-generated) | 1.00 | 1.00 | The library row was *created from* the canonical, so by construction the metadata matches. Trust depends on `conversion_method` + downstream credibility. |

**Smoke-tested live**: a library row whose openalex_id matched a canonical was given the title "completely wrong title about cats" — the matcher correctly recorded `match_score = 1.0` (identifier still matches) and `metadata_score = 0.0` (title floor in `OpenAlexService::metadataScore` rejected it). That's the divergence signal in action.

## Privileged version pointers on the canonical

The canonical row holds four FK columns pointing at *which version is privileged* in different ways:

| Pointer | Meaning | Set by |
|---|---|---|
| `author_version_book` | The version uploaded by the verified author | manual / admin once identity verification is wired |
| `publisher_version_book` | The version uploaded by the verified publisher | same |
| `commons_version_book` | The version most endorsed by the community | commons system (future) |
| `auto_version_book` | The system-generated version: vacuum + Mistral OCR of the canonical's `pdf_url`. **"Auto-raw" — untampered but possibly badly formatted.** | `library:create-auto-versions` |

Multiple may be set on the same canonical (an author's version AND a commons-endorsed user version can coexist). Each pointer is a quick-draw shortcut for downstream features (e.g. citation-checking should prefer `author_version_book` → `publisher_version_book` → `commons_version_book` → highest-credibility version).

**The authority layer that owns these pointers** — one modular, testable resolver per pointer, the precedence registry, the best-version resolution service, and the prod runbook (commands, costs, verification queries, failure modes) — lives at `app/Services/CanonicalVersions/` (**see its README.md**). Dedicated test suite: `php artisan test --testsuite=Canonical`.

## The matching tool — `library:canonicalize`

`App\Console\Commands\CanonicalizeLibraryCommand` (service: `App\Services\CanonicalSourceMatcher`).

For each library row, attempts these in order; stops at the first hit:

1. **Existing canonical via identifier** — look up `canonical_source` by the library's `openalex_id` / `doi` / `open_library_key`. (No API call.) `match_score = 1.0`.
2. **Promote OpenAlex metadata** — if the library row already has `openalex_id`, create a canonical directly from its own fields. (No API call.) `match_score = 1.0`.
3. **OpenAlex DOI lookup** — `GET /works/doi:<doi>` via `OpenAlexService::fetchByDoi`. `match_score = 1.0`.
4. **OpenAlex title search** — score candidates with `OpenAlexService::metadataScore`, accept if ≥ 0.5.
5. **Open Library title search** — `OpenLibraryService::search`, same threshold.
6. **Semantic Scholar title search** — `SemanticScholarService::search`, same threshold.
7. **Shortened-title retry** — if title contains `:` (subtitle separator), strip after it and retry OpenAlex → Open Library → Semantic Scholar.

After every successful link, the matcher additionally computes `canonical_metadata_score` (library-vs-canonical metadata comparison) — this is what surfaces sloppy library rows even when identifier matching succeeded.

Usage:
```
php artisan library:canonicalize                    # backfill every unmatched library row
php artisan library:canonicalize --missing-only     # only rows without canonical_source_id
php artisan library:canonicalize --book=<id> -v     # one row, verbose
php artisan library:canonicalize --dry-run --limit=10
php artisan library:canonicalize --force --limit=N  # re-match already-linked rows (e.g. to backfill new columns)
```

Queue wrapper: `App\Jobs\CanonicalizeLibraryJob` (same idiom as `CitationPipelineJob`).

A row whose owner said "not this" (`canonical_match_method` = `user_rejected` or `user_unlinked`, `CanonicalSourceMatcher::HUMAN_REJECTED_METHODS`) is skipped by `match()` unless `--force`: only the owner's own [check source] may link it again.

## A web page is not a version of a book

A WebFetch page (`library.type = 'web_source'`, creator `WebFetch`) is evidence citation review read, stored under the cited reference's own title, author and year. Two paths turned such pages into BOOKS. The citation scan's `LibraryStubWriter::createStubDirect` deduped a stub by title+year against the WHOLE library on `pgsql_admin`, so the Open Library wave adopted the page and `linkStubToCanonical` linked it to the book's canonical. And `library:canonicalize` title-searched web rows against OpenAlex / Open Library and found the book each page was about. The prod dry run on 2026-12-05 found 16 such pages: Wikipedia (*Decoding Reality*), Routledge, MIT Press, Penguin and Duke shop pages, Goodreads, Apple Books and Google Books listings. Citation review checked claims about those books against the pages, and hypercite detection matched quotes against their tables of contents.

**The rule is `App\Support\WorkTypes::mayBeVersionOf`**: a web page is never a version of a BOOK (book, chapter, monograph, thesis and the like). It MAY be the work when the work is web-shaped: an op-ed, a report page, a full text posted as HTML. An untyped canonical is not presumed to be a book. Where the rule is enforced:
- **At link time,** in `CanonicalSourceMatcher::linkLibraryToCanonical`, which every link path goes through.
- **In canonicalize,** whose `match()` no longer title-searches a web row at all (its identity is its URL, via `linkWebSourceToCanonical`).
- **At read time,** in `BestVersionService::bestPublicContentVersion` (citation review, hypercite detection, `SingleWorkImporter`) and `CandidateDetector`.
- **In the stub dedup,** which now matches only public rows (or works `HostingPolicy` holds privately), never a sub-book and never web evidence.

Existing links are repaired by `php artisan library:unlink-web-impostors`, a dry run by default (`--apply`, `--book=`). It unlinks each page linked to a BOOK, clears any version pointer that names it, and repoints each bibliography or footnote row that resolved by an identifier method to a real citation stub of the book (footnotes reach their canonical only through that row). Rows that resolved BY the web fetch keep the page, because there it is honestly what was read. Pages linked to non-book works are listed and left alone: they may be the work, or a repository record page, and that takes a human, who unlinks one by naming it with `--book=`. Guardrails: the web cases in `tests/Canonical/BestVersionServiceTest.php`.

## Undoing a wrong link — "Not the right source?"

"Citation Verified" can be wrong, and until 2026-12-04 it had no undo. The case that forced it: Benkler's *The Wealth of Networks* was verified against a Semantic Scholar record that carried `10.2307/20455766`, which is actually Lior Strahilevitz's REVIEW of the book in the Yale Law Journal. `verifyAndLink()` overwrote the row's title/author/DOI/OA fields with nothing kept, and the [check source] button only renders for an UNLINKED book, so the owner had no way back.

- **The snapshot.** `verifyAndLink()` writes `library.source_verify_undo`: `{canonical_source_id, previous_link, before, after, verified_at}`, where `before` / `after` are the identity + licence fields it overwrote.
- **The undo.** `POST /api/library/{book}/source/unlink` → `CanonicalSourceMatcher::unlinkVerified()` (owner-gated, its own `source-unlink` limiter). It clears the link (`canonical_match_method = 'user_unlinked'`, `human_reviewed_at` stamped), drops the `book_authors` rows a canonical asserted (`AuthorLinker::unlinkCanonicalDerived` — manifest/maintainer/import links are left alone), and restores fields from `before`. Each field is restored ONLY while it still holds the value the verify wrote, so an edit the owner made since is kept.
- **A link with no snapshot** (verified before snapshots existed, or linked automatically) has no `before`. Only the identifiers/OA fields that equal the rejected canonical's are cleared: a review's DOI left on the row would just re-match it. Title/author/year stay for the owner to fix in the edit form, and the panel says so.
- **Never offered again.** The rejected work's identifiers are appended to `library.source_rejected_ids`. `preview()` skips them in every wave (existing canonical, promote, DOI, shortlist), and `verify` refuses them, including via its DOI fallback.
- **Front end.** The "Citation Verified" pill's explanation carries "Not the right source? Unlink it" for the owner (`checkSource.ts`, confirm dialog → `sourceVerify/verify.ts::unlinkSource`, which mirrors the restored fields into IDB and clears the stale joined `canonical`). [check source] then reappears. Both buttons are wired by delegation on `#check-source-section` (`wireSourceActions`), because both flows re-render its innerHTML.

**Preventing the cause.**
- **Borrowed DOIs.** Aggregators attach DOIs that belong to other works. In the [check source] shortlist, a non-OpenAlex candidate's DOI is checked against OpenAlex's record for that DOI (one pooled `fetchByDoiBatch`). If that record is plainly another work (none of the candidate's authors, or a journal piece where the candidate is a book), the DOI is dropped from the candidate and described in `doi_conflict`. The confirm list shows "DOI … not used — it belongs to …".
- **Reviews share the book's title.** When the row is a book (its `type` or a `@book` bibtex), a candidate typed `article`/`review`/… is ORDERED below the book by `BOOK_VS_JOURNAL_PIECE_PENALTY` (×0.6). Its displayed match % is unchanged, and it stays pickable. The autonomous `pickBestCandidate` applies the same penalty before its 0.5 threshold.
- **The confirm list labels each candidate's work type** ("journal article", "book", …), so a review is visible before "This one" is clicked.

Tests: the undo/rejection/cross-check/ranking cases in `tests/Canonical/SourcePreviewVerifyTest.php`, the endpoint contract in `tests/Feature/Api/SourceVerificationTest.php`, the author-link case in `tests/Feature/Api/AuthorIdentitiesTest.php`, and `tests/javascript/sourceVerify/unlinkSource.test.js`.

## The auto-version tool — `library:create-auto-versions`

`App\Console\Commands\CreateAutoVersionsCommand` — a thin CLI loop around `App\Services\CanonicalVersions\AutoVersionCreator`, the per-canonical body (also driven by the Source Network Harvester job, below).

For each canonical with `pdf_url IS NOT NULL AND auto_version_book IS NULL`, `AutoVersionCreator::create()`:

1. Finds or creates a stub library row carrying the canonical's metadata + `pdf_url`, marked `conversion_method = 'pdf_ocr_auto_raw'`, `foundation_source = 'canonical_pdf_vacuum'`, `creator = 'canonicalizer_v1'`, `listed = false`.
2. Calls `ContentFetchService::fetch()` directly (the same acquisition ladder `citation:vacuum` wraps) to download the PDF or import JATS/HTML.
3. Calls `ContentFetchService::processLocalPdf()` (what `citation:ocr` wraps) to Mistral-OCR a downloaded PDF into nodes; JATS/HTML lanes arrive already imported and skip OCR.
4. Only after content lands (`has_nodes = true`), sets `canonical.auto_version_book = newBookId`.

**Idempotent on retry.** If a stub already exists from a failed previous run, it's reused (no duplicate stubs). If the stub already has `has_nodes = true` (OCR completed elsewhere), the canonical pointer is wired and the command moves on.

**Pointer-setting goes through `AutoVersionResolver` (2026-06-11).** The pointer is only ever set once the stub has real content (`has_nodes = true`) — `--skip-ocr` runs leave the pointer NULL (`deferred` in the summary) so the canonical stays eligible for a later OCR pass. Operational details, costs, and failure modes: `app/Services/CanonicalVersions/README.md`.

Usage:
```
php artisan library:create-auto-versions --canonical=<id>   # one canonical
php artisan library:create-auto-versions --limit=10         # batch
php artisan library:create-auto-versions --skip-ocr         # vacuum only, OCR later
php artisan library:create-auto-versions --dry-run
```

## The Source Network Harvester — "Harvest the Knowledge Commons"

The user-facing orchestrator that chains the pieces above from a single button in a book's creator tools panel (owner-only). One run: scan the book's bibliography/footnotes to canonicals (`citation:scan-bibliography`), select every reached canonical that is open access, unharvested, and fetchable (`pdf_url`/`oa_url`/`doi`), then fetch + convert each into its `auto_version_book` via `AutoVersionCreator` — most-cited first, under a hard per-run work cap. The flow is estimate → confirm → queued job → status polling; once a work is harvested, the book's citation display automatically links it as a held best-version.

State lives in `source_network_harvests` (frontier + depth make it recursion-ready: raising `source_harvest.max_depth` walks the citation network outward, harvesting the harvested texts' own citations). A live-progress overlay renders the four-stage chain (scan → select → harvest → shelf) from the run's telemetry, an opt-in emails the owner when it finishes, every imported source is collected onto a per-book "Harvested from: <Title>" shelf on the owner's page, and a living "Source Yield Report" book on that shelf lists — as formatted citations with links — the open-access texts the automation could NOT pull (Cloudflare walls, unverifiable copies) so a human can chase them by hand. Full design, eligibility rules, idempotency guarantees, and API surface: `app/Services/SourceHarvest/README.md`.

## Importing ONE work — `SingleWorkImporter`

The harvester imports a whole citation network; `App\Services\SourceImport\SingleWorkImporter` is the one-off: a user (web URL importer) or their AI client (MCP `import_document`) hands over a DOI or an OpenAlex id. It chains `OpenAlexService::fetchByDoi` / `fetchByOpenAlexId` → `CanonicalSourceMatcher::ingestExternal` → a queued `ImportWorkJob` → `AutoVersionCreator::create`, so the result is an ordinary system auto version, not a second kind of row.

- **Reuse first.** If the canonical already has a public version with content (or the requester owns a copy), nothing is fetched.
- **Closed is not refused on OpenAlex's word.** A work is turned away only when OpenAlex says closed AND `OaLocationResolver` finds no candidate — repository pre-prints are exactly what `is_oa` misses.
- **Two legs, split at the cost.** `create($canonical, skipOcr: true)` first; a downloaded PDF then needs OCR, which over MCP waits for an explicit confirm and on the web needs a positive balance. `AutoVersionCreator` treats a `downloaded` row with its PDF on disk as already fetched, so the second leg OCRs that file instead of re-running the ladder.
- **Commons if hostable, else the importer's own.** A public system version goes on the importer's private "Imported works" shelf. A version `HostingPolicy` holds gets a private, user-owned `PersonalCopyMaker` copy linked to the same canonical (`conversion_method = 'personal_copy'`, deliberately outside `AutoVersionResolver::SYSTEM_CONVERSION_METHODS`), built by replaying the converted artifacts (`ContentFetchService::adoptConvertedArtifacts`) — no re-fetch, no re-OCR, no second charge.
- **A re-imported vault note is a version too.** When a user drops a vault exported from Hyperlit and chooses to import their OWN versions, each upload carries `version_of` and is linked to the original's canonical with `canonical_match_method = 'vault_reimport'` (`CanonicalSourceMatcher::linkToExistingCanonical` — link only, the row's citation columns are not rewritten). See `docs/vault-reimport.md`.
- **State and polling.** One `work_imports` row per request (worker-only, via `pgsql_admin`); progress is mirrored to `resources/markdown/{import id}/progress.json`, so `/api/import-progress/{id}` and MCP `import_status` follow it with no new endpoint.

Not built yet: editing a commons copy into "my version" (`PersonalCopyMaker` is the primitive for it) and version labels such as machine import / commoner-maintained; `CommonsVersionResolver` is still a stub.

Tests: `tests/Feature/Import/SingleWorkImportTest.php`, the ladder cases in `tests/Feature/Api/ImportUrlCitationApiTest.php`, and the resume case in `tests/Canonical/AutoVersionCreatorTest.php`.

## Authorships & identity verification

Canonicals created via the OpenAlex API carry an `authorships` JSONB column holding a structured author list:

```json
[
  {"name": "John Wieczorek",  "openalex_author_id": "A5001880405", "orcid": "0000-0003-1144-0290", "position": "first",  "is_corresponding": false},
  {"name": "David Bloom",     "openalex_author_id": "A5021961456", "orcid": "0000-0003-1273-1807", "position": "middle", "is_corresponding": true},
  {"name": "Stan Blum",       "openalex_author_id": "A5066048686", "orcid": null,                  "position": "middle", "is_corresponding": false}
]
```

Coverage: OpenAlex returns ORCID where the author has registered one (typically 70–90% of authors on recent works; lower for older works). When ORCID is missing, `name` and `openalex_author_id` are still useful identity anchors.

GIN-indexed, so future ORCID lookups can be efficient — e.g.:

```sql
SELECT id, title FROM canonical_source
WHERE authorships @> '[{"orcid": "0000-0003-1144-0290"}]'::jsonb;
```

**Future identity-verification flow this enables:**
1. User connects ORCID to their Hyperlit profile (e.g. via ORCID OAuth).
2. When that user uploads a library row that matches a canonical, the matcher cross-checks the canonical's `authorships[].orcid` against the user's verified ORCID.
3. If a hit: set `library.is_publisher_uploaded = true` and `canonical.author_version_book = newBookId`. The version is now the "official author's version" without manual admin action.
4. UI badge: "Verified author upload."

Until ORCID OAuth ships, the column sits dormant but pre-populated for the canonicals that came through OpenAlex.

## What's still in flight

These are documented here as anchors, not promises:

- **Credibility scoring algorithm.** The `credibility_score` column exists but no algorithm fills it yet. Expected inputs: uploader's commoner score (when users get that), `is_publisher_uploaded`, `human_reviewed_at`, engagement signals (highlights, citations, views), divergence between `canonical_match_score` and `canonical_metadata_score`.
- **Commoner score on users.** `users.commoner_score` ("hectares of the commons tilled") exists and is filled by `App\Services\Commoner\CommonerScoreService` — the single definition of its sources and weights, in five dimensions: HOSTING (published book 1 ha, +9 if it is user-verified as a published work under an open-access licence — `Licenses::openAccessCodes()`, someone else's like 5, every 10 reader-days 1), BEING CITED (hypercited 25, bibliography reference resolved to your work 15 — `ConnectionCountQuery::edgesByCreator('in')`), CITING OTHERS (distinct text you hypercite 2, distinct work your references resolve to 1 — `edgesByCreator('out')`), EDITING (suggestion left 1, accepted +10, liked +3, someone else's suggestion you accepted on your book 2) and ANNOTATING (highlight on someone else's book 1). System accounts (`LicenseDiscovery::SYSTEM_CREATORS` — the harvester's `canonicalizer_v1` is a real users row) never earn. `commonsTotal()` sums the stored column for the whole-Hyperlit total. Each user's snapshot — total, per-source counts (`users.commoner_breakdown`) and `commoner_computed_at` — is written daily by `commoner:recompute` and after the response on suggestion resolve; the Stats overlay's Tillage chart reads that snapshot and never recounts (a never-computed user is computed once on first read). Private own-view only so far. Not yet read by credibility scoring — library rows' credibility will look it up via `creator` when that lands.
- **ORCID OAuth on user profiles.** Once users can connect their ORCID, the matcher can cross-reference `canonical_source.authorships[].orcid` against the uploader's verified ORCID and auto-set `is_publisher_uploaded` + `author_version_book` (see *Authorships & identity verification* above).
- **Authorships backfill on "promote"-path canonicals.** Canonicals created via `promote_openalex_metadata` (i.e., the library row already had `openalex_id`, no API call was made) currently have `authorships = NULL`. A follow-up command can iterate those, refetch from OpenAlex by `openalex_id`, and populate `authorships`. Same goes for refreshing Open Library / Semantic Scholar canonicals via their DOI when available.
- **Publisher-verification flow.** `is_publisher_uploaded` and `verified_by_publisher` are columns waiting for a verification UI. For now, admin-set only.
- **Source-container UX.** Currently the book page's source panel does not surface canonical_source / version distinction. Once the data is dense enough, the UI can show "Other versions of this work" and "this version's credibility."
- **Home-page dedup by canonical.** Today two library rows for the same work both appear in listings. A follow-up pass to `HomePageServerController` can collapse by `canonical_source_id` and surface the best version per canonical.
- ~~**Bibliography pipeline integration.**~~ **Done (2026-06-11).** `CitationScanBibliographyJob` now registers identifier-backed stubs as canonical versions and writes `bibliography.canonical_source_id`; the pipeline's post-OCR step wires `auto_version_book`; the citation review reads provenance through the canonical layer. See `app/Services/CanonicalVersions/README.md`.
- ~~**Duplicate-canonical merge tool.**~~ **Done (2026-12-06).** `php artisan canonical:merge {duplicate} {survivor}` (`App\Services\CanonicalVersions\CanonicalMerger`; dry run by default, `--apply` to write, `--clear-doi` / `--set-doi=` / `--set-openalex-id=` to correct the survivor's identity in the same pass). It moves the duplicate's versions (`library.canonical_source_id`), every bibliography entry and hypercite candidate resolved to it, and its run / import / harvest bookkeeping to the survivor in one transaction, flattens any record already marked a duplicate of it, hands over version pointers the survivor lacks, then re-sweeps the pointers. No book is deleted. Following `DuplicateLaneMerger`'s convention the duplicate row is KEPT, stamped `duplicate_of`, with its identifiers left on file as the work's alternate DOI / OpenAlex id — and `BestVersionService` follows `duplicate_of`, because identifier lookups (`CanonicalSourceMatcher`, `CanonicalRegistry`) do not, so a citation that still resolves to the duplicate opens the survivor's copy. There are still no UNIQUE constraints on `canonical_source.doi` / `openalex_id`, so duplicates still accumulate; merging is manual. Locked by `tests/Canonical/CanonicalMergeTest.php`.
- **Library column cleanup.** Display-only columns duplicated in `bibtex` (`note`, `school`, `pages`, `url`, `volume`, `issue`) are candidates for deletion in a separate audit-then-drop PR.
