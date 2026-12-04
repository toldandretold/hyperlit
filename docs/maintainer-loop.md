# The maintainer loop — triaging and fixing bad conversions

How a badly-converted book goes from "reader complains" to "fixed forever": flag → triage on /maintainer/conversion → pull the case to dev → capture a regression fixture → fix the conversion code → reconvert on prod with annotations preserved → resolve the flag. Each fixed book permanently hardens `tests/conversion/`, so the same failure class cannot come back.

## How books get flagged

- A reader presses "report an issue" on a book (source panel) with a bad rating → an open `conversion_flags` row + a `[flagged]` email to `config('mail.maintainer_alert')` (default fml@hyperlit.io) with a link to `/maintainer/conversion?book=<id>`.
- `php artisan library:flag-sweep` (run it on prod after big harvests; `--dry-run` first) detects garbage signatures — CAPTCHA/block pages saved as books, near-empty conversions, OCR noise — and raises `auto_sweep` flags. One summary email per run, only for NEW flags.
- Manually: `App\Models\ConversionFlag::raise($book, 'manual', 'reason')` in tinker.

## Triage on /maintainer/conversion (admin-only)

Open `/maintainer/conversion` (admins = `users.is_admin`; everyone else gets a 404). Left: the flag queue with suggested actions. Middle: the flagged book in the real reader. Right: the original source file (PDF/MD/HTML render inline). Bottom bar actions:

- **✓ resolve / ✕ dismiss** — the conversion is actually fine, or the flag is noise. Done. For a HARVESTED version this also promotes the book to `listed = true` (homepage / public search / sitemap): the harvester mints auto-versions `public + unlisted` because no human has looked at them, and closing the flag is precisely a human having looked — the same seam applies from the terminal (`library:reconvert-queue --resolve/--dismiss`). Scope guards in `ReconvertQueue::promoteApprovedHarvest`: system-acquired books only (a user's upload is theirs to list), already-public only, never encrypted. Retraction never lists.
- **↻ reconvert** — the conversion code was already fixed (or the book just needs a re-run through current code). Runs with live progress; hyperlights/hypercites re-attach to the new nodes automatically (orphans are kept and stamped, never deleted — see `reattach_report.json` in the book's markdown dir). Then resolve.
- **⤓ conversion glitch** — the conversion CODE needs fixing: downloads `<book>.tar.gz`, the complete case (all DB rows incl. annotations + the whole `resources/markdown/<book>/` artifact dir: `original.*`, `ocr_response.json`, `assessment.json` decision trace, debug files, the user complaint).
- **⤓ harvest glitch** — the ACQUISITION needs fixing: the text isn't a mangled version of the work, it isn't the work at all. Use this when the book is a journal landing page, a "prove you're not a robot" interstitial, an abstract with nothing after it, or the wrong edition. See the section below.
- **🗑 retract** — the harvest-case closer: this version should never have been approved, so it is un-approved. Deletes the version book, clears + re-resolves the canonical's version pointer (BookDeletionService → CanonicalVersionSync), and closes the flags as `retracted`. The canonical becomes harvest-eligible again — safe, because the body gate now rejects the junk that got it in. Two guards (`App\Services\Conversion\HarvestRetraction`): only SYSTEM-acquired books are ever retractable (a user's upload never is, no override), and a body-PRESENT verdict on the stored nodes makes you confirm a second time — a flagged book can be real (a short Nature piece sat in a batch of 56 with 55 genuine junk pages).

## Conversion case vs harvest case — pick the right loop

These are two unrelated failures with two different fix sites, and running one through the other's loop wastes a day. The bundle manifest carries `case_kind` (auto-detected by `book:export` from the book itself; `--kind=` overrides), and `book:import-cases` prints it as `── <book> [kind]`.

- **`conversion`** — a user's own upload converted badly. Fix `app/Python`, lock it with a regression fixture. That's the loop in the next section.
- **`harvest`** — the Source Network Harvester auto-imported a work from OpenAlex and what it FETCHED was already wrong. An OpenAlex `is_oa` flag is a claim about the work, not a promise about the URL: following one can land on a paywalled publisher landing page or a bot wall. The converter then faithfully converted that, so replaying it through `run_regression.py` proves nothing — it just reconverts the junk. These bundles carry two things a conversion bundle never did: `db/canonical_source.json` (what OpenAlex actually claimed — `is_oa`, `oa_status`, every `oa_locations` copy, `pdf_url`, `oa_url`) and `artifacts/fetch_trace.json` (how many OA copies were tried, which host won, and the acquisition-gate verdict). `book:import-cases` skips fixture capture for these and prints the diagnosis instead.

The fix site is `app/Services/ContentFetchService.php` and its two deterministic gates in `app/Services/SourceImport/Content/`: `AccessWallDetector` (captcha/bot interstitials, raw HTML, runs before the paste engine) and `BodyPresenceAssessor` (is the article BODY here at all — the check that catches a paywalled landing page, which passes every identity and completeness signal because publishers paywall the body but never the reference list). A body-absent verdict rejects outright: no book is created. Tests: `php artisan test tests/Canonical/AcquisitionGateTest.php`, with the two real production failures kept as fixtures in `tests/paste/fixtures/walled/`.

After fixing acquisition, sweep what's already in the library — the gate only protects future fetches:

```bash
php artisan harvest:audit-imports --stats   # FIRST: prose distribution over the real corpus
php artisan harvest:audit-imports           # report suspects (free: measures stored nodes, no re-fetch)
php artisan harvest:audit-imports --flag    # queue them into /maintainer/conversion
php artisan harvest:audit-imports --unflag  # UNDO: delete exactly those flags again
```

Always run `--stats` before `--flag`. The audit scores a book by how many genuine prose paragraphs it holds, and that measure is only meaningful for whole harvested works — sub-books (annotations, footnotes) are excluded because a footnote is one paragraph, and user uploads are out of scope entirely. If more than 25% of the audited set comes back body-absent the command refuses to flag without `--force`: at that rate the threshold is wrong, not the library. `--unflag` targets only this audit's flags, so `library:flag-sweep` flags and user reports survive.

Then close the confirmed junk in bulk — retraction deletes each version book, frees its canonical for a legitimate re-fetch, and closes its flags as `retracted`:

```bash
php artisan harvest:retract --flagged --dry-run   # guards + report, deletes nothing
php artisan harvest:retract --flagged             # confirm, then retract
php artisan harvest:retract <book> [<book>…]      # explicit ids (e.g. flags without the body_absent marker)
```

`--flagged` targets every open flag carrying the audit's `body_absent` issue type. A book whose stored text looks body-PRESENT is skipped with a warning (it may be real — resolve its flag instead, or `--force` after eyeballing it on `/maintainer/conversion`); a book that isn't system-acquired is always skipped. `--yes` skips the prompt for scripted runs.

## From bundle to fixed code (on your dev machine)

The drop-folder is `tests/conversion/cases/` (git-ignored except its README). Leave the downloaded tarball in `~/Downloads` or drag it into the drop-folder — then ONE command ingests everything:

```bash
php artisan book:import-cases --downloads
```

That sweeps `~/Downloads` for valid case bundles (it verifies each tarball's manifest, so random tar.gz files are ignored), moves them into the drop-folder, imports each book (opens in your local reader at `/<book>`, artifacts in `resources/markdown/<book>/`), captures a regression fixture named after the book id, and archives the tarball to `cases/ingested/`.

Or skip the commands entirely: tell Claude `@tests/conversion/cases/ new broken conversions to fix`. The folder's README.md is a full contract for the LLM — ingest, compare book vs original, read the complaint + `assessment.json` decision trace, reproduce with `run_regression.py --fixture <book>` (red), fix `app/Python/…`, `--update-golden` (green forever), verify with a local reconvert.

The manual steps, when you want them:

```bash
python3 tests/conversion/run_regression.py --fixture <book>          # reproduce: expect RED
# … fix the conversion code (app/Python/…) …
python3 tests/conversion/run_regression.py --fixture <book> --update-golden
python3 tests/conversion/run_regression.py                            # everything else still green
php artisan library:reconvert-system-version <book>                   # free local dress rehearsal (OCR replay)
```

ssh alternative (no browser download at all): `tests/conversion/pull_case.sh <book> --corpus` does export-over-ssh + import + fixture capture (+ a vibe-eval corpus case with the complaint as `note.txt`) in one command — configure `tests/conversion/.env.pull` with `HYPERLIT_PROD_SSH` and `HYPERLIT_PROD_APP` first.

Fixture auto-capture needs `ocr_response.json` or `debug_converted.html` in the artifacts; EPUB/MD-input cases get a warning and are captured manually per `tests/conversion/README`.

## Search a journal for problems (instead of reading it)

Finding converter bugs one human read at a time does not scale to a 900-article journal. The conversion lint reads every stored lane of a journal and ranks it by structural defects that leave a recognisable shape in the nodes: a paragraph or blockquote that starts mid-sentence (a page-break split), a footnote left in the body, a footnote nothing points to or a marker with no footnote, an unconverted marker, a suspicious heading, a page header repeated across articles. It reads nodes only — offline, free, seconds. A finding is a place to look, not a verdict.

**In the console** (`/maintainer/journal-import/{slug}`):

- **Each lane carries a `N problems` badge**; hover for the breakdown. **problems first** ranks the article list worst first and hides the clean ones. An article is judged by its PROMOTED lane (a losing sibling's problems are why it lost).
- **Select a lane** and its problems are listed above the converted output. Clicking one reloads the pane at that node and rings it.
- **snapshot** records today's problems. `⟲ reconvert all` takes a fresh one automatically every time it is pressed, replacing any older one, so the strip afterwards always measures that run. From then on the strip above the list is a before/after: each kind of problem with `▼` or `▲`, how many are gone, and how many are **new** — problems the reconvert introduced, badged `▲ N new` on their lane, with a **new only** filter. That is how a fix that broke an article nobody opened gets caught.
- **The comparison is safe to read mid-drain.** A reconvert_all clears each book when it is queued, so a queued book has no problems to count; those lanes are reported as "still converting" and left out, never counted as fixed. The strip updates as the drain proceeds. A snapshot is refused while conversions are still queued, for the same reason.
- **Each listed problem takes a verdict: `✓` real, `✗` false alarm.** A false alarm leaves every count and stays dismissed across reconverts (verdicts are keyed by detector + excerpt, not node id); undo it from the "dismissed" line under the list. A confirmed problem is written into the lane's maintainer note as a `✓ [detector:hash] (node N) excerpt` line, which opens a case exactly as a hand-written note does. Review is SAMPLING: a few per kind of problem, not the whole journal.
- **`⤓ reviewed cases`** downloads `lint-cases-<slug>.tar`: one ordinary case bundle per KIND of confirmed problem (the lane with the most confirmed findings of that kind — a fix is per kind, and a bundle is a whole PDF plus its OCR), and `lint-review.json` listing every verdict. `book:import-cases --downloads` unpacks it, ingests the bundles as usual, keeps the review as `tests/conversion/cases/lint-review-<slug>.json`, and prints the false alarms per detector — those are the detectors to tighten in `ConversionLint` (bump `VERSION`).

**The whole loop, prod to prod.** problems first → sample each kind, `✓` / `✗` → `⤓ reviewed cases` → locally `book:import-cases --downloads`, fix the converter (and any noisy detector), regression suite → deploy → `⟲ reconvert all` (snapshots first) → the before/after strip shows the confirmed kinds going `▼` and anything the fix broke as `▲ new`.

**Three things a finding can be.** The lint keeps them apart, so a corpus's list ends up holding only what a converter fix is for:

- **A conversion defect** — the default. Scored, ranked, and what `✓` (real) confirms into the lane's note and case bundle.
- **The source's own doing** — the finding is real and a reader sees it, but the source prints it that way and no converter fix can change it. It stays LISTED, tagged `source`, is counted under `<detector>@source`, and is never scored. Two ways in. The lint decides it itself wherever the book's born-digital source witnesses the same shape (`App\Services\Conversion\SourceWitness`, read from the unpacked EPUB or saved HTML; never for a PDF, whose structure is the converter's reading): a paragraph that opens a block of its own in the source is not a split the converter made, a raised number the source never linked had no link to lose, and a heading the source marks as a heading was not promoted (that last one is not a finding at all). And a person says it with the `src` button, for what only a reader can tell: a marker the source points at the wrong id, a stray character in a transcription.
- **A false alarm** — the detector misread ordinary text. `✗` dismisses it out of every count, for good. A PATTERN of false alarms is a reason to teach the detector instead, which is how these got in: a letter's salutation or sign-off ("Dear Engels,") is not a running head, nor is an archive's publication record ("Source: …; Transcribed: by …") or an editor's note that repeats ("In the manuscript: “the”.—Ed."); a numbered link that lands on a heading is a contents entry however it is punctuated.

The terminal prints the same three groups: "Suspected conversion defects", "As the source prints it", and a count of reviewed false alarms. `--json` rows carry `cause`.

**How it is stored.** `App\Services\Conversion\ConversionLint` is the pure detector; `ConversionLintReport` stores each book's result in `conversion_lint_results` (verdicts in `conversion_lint_reviews`, applied at read time so the page, a snapshot and a comparison all agree) against `library.timestamp`, so only reconverted books are re-read, and a cold journal is computed across several requests (the page polls `GET /api/maintainer/journal-import/{slug}/lint` until `pending` is 0). Page-furniture leaks are decided per journal at read time. The snapshot is one row per journal in `conversion_lint_snapshots`. **Changing a detector means bumping `ConversionLint::VERSION`** — stored results and the cached furniture verdict are keyed on it.

**From the terminal**, the same thing: `php artisan conversion:lint --journal=<slug>`, with `--save=<file>` / `--compare=<file>` for the before/after, `--out=review.md` for every finding with reader links, and `--flag --min-score=N` to queue the worst books into `/maintainer/conversion` (`--unflag` undoes). Also works on `--shelf=` / `--book=` / the whole library, which the console does not.

Tests: `tests/Unit/Services/ConversionLintTest.php` (one per detector, each with a near-miss it must not fire on; the source-witness cases each pair "the source prints it" with "the converter did it"), `tests/Unit/Services/SourceWitnessTest.php`, the lint cases in `tests/Feature/Api/JournalImportConsoleTest.php`, `tests/javascript/journal/lintView.test.js`, and live `tests/e2e/specs/maintainer/journal-import-lint.spec.js` (manual, `npm run test:e2e`; fixture `php artisan e2e:seed-journal-lint`).

## Close the loop (on prod)

Deploy the fix (`migrate` if needed, `queue:restart` always), then back on `/maintainer/conversion`: press **↻ reconvert** on the book, watch it complete, check the annotations survived, press **✓ resolve**. Or from the terminal: `php artisan library:reconvert-system-version <book>` and `php artisan library:reconvert-queue --resolve=<book> --resolution=reconverted`.

## The sibling loop: `/maintainer/jobs`

`/maintainer` is a namespace, not a page — it is prefixed so no book can ever be shadowed by it (see `config/reserved-routes.php` and its gate, `tests/Feature/Routing/ReservedRoutesTest.php`). `/maintainer/conversion` is this loop; `/maintainer/jobs` is the same shape applied to **failed queue jobs**: failures grouped by job class + normalised exception (87 rows are usually ~5 bugs), with per-group retry, forget, and a downloadable case bundle whose README is the prompt. Its drop-folder is `tests/failures/cases/` and its dev command is `php artisan failure:import-cases --downloads` — deliberately the same muscle memory as `book:import-cases`. A data-shaped job failure (one book's content breaks an assumption) hands off to THIS loop via `book:export`.

## The hypercite loop: `/maintainer/hypercites/{slug}`

Same shape again, for hypercite MATCHING. **✕ reject** on a candidate (optionally with "should have matched…" filled in) records the verdict and downloads `hypercite-case-<book>-<id>.json`: the citing paragraph and the exact inputs `QuoteDetector` received, the whole cited book, the reviewer's expected quote, and a trace of what today's matcher does with them. **⤓ case** downloads one without a verdict. On the dev machine `php artisan hypercite:import-cases --downloads` sweeps them into `tests/hypercites/cases/` and replays each offline, printing every quoted span the detector examined (kept or refused, and why), which reading it preferred, what the locator found for each, and PASS/FAIL against the expected quote; `php artisan hypercite:replay <file>` re-runs one while you fix `app/Services/Hypercites/`. Once the fix is deployed, **↻ re-detect** on the candidate (or `php artisan hypercite:redetect <id>`) re-runs the matcher on that one citation in place — no journal re-scan. The contract is `tests/hypercites/cases/README.md`.

A row flagged **stale** points at a citing paragraph that no longer exists, because the book was reconverted or edited after detection. ↻ re-detect can't help there (it refuses `citation_not_found`). Run **detect candidates** instead: a full run re-keys every citation it still finds to its new node id, and deletes every row it didn't produce again. That covers an occurrence the reconvert dropped, a reference that no longer resolves, and a copy that is no longer the work's best version. A row whose ↗ has been minted is never deleted; only a revert releases it. A rejected or applied row whose paragraph came back unchanged keeps its verdict and follows the new node id. A run that stopped early on its time budget, or an owner-restricted shelf walk, deletes rows only on books it actually reached.

A citation carried by a **footnote** (`…"communism of capital".²`, where footnote 2 cites the work) is detected under the bibliography refId the footnote names. Approve puts the ↗ after the footnote marker; until 2026-12-04 it searched only for an inline `<a href="#refId">` and refused every such row `marker_not_found`.

A **web page held for a book** is never a quote target. When the only public copy of a book (by the citing bibliography's `llm_metadata.type`, or the canonical's `type`) is a `web_source`, detect skips that reference. Such pages are Wikipedia articles or publisher shop pages about the book, and their tables of contents match quoted phrases: tripleC's "Information is Physical" landed on Wikipedia's *Decoding Reality*. Web copies stay targets for articles, reports and sites. Case replay can't show this, because it re-runs the matcher against the case's own cited text. The rule is in `CandidateDetector::heldCitedWorksByRefId`. The root cause was upstream: the citation scan's title+year stub dedup adopted the WebFetch page (stored under the reference's own title) as the book's stub and linked it to the book's canonical. That is fixed, and `BestVersionService::bestPublicContentVersion` no longer returns a web page as a version of anything but a web canonical — see `docs/canonical-sources.md` §"A web page is not a version of a book".

## Where things live

- Queue + flags: `conversion_flags` table, `App\Models\ConversionFlag`, `App\Services\Conversion\ReconvertQueue`, `library:reconvert-queue` / `library:flag-sweep` commands.
- Page: `resources/views/maintainer.blade.php` + `resources/js/workbenches/conversion/main.ts` + `resources/css/pages/maintainer.css`; API in `MaintainerController`.
- Bundle: `book:export` / `book:import` commands (`app/Console/Commands/Book{Export,Import}.php`).
- Annotation preservation: `App\Services\Annotations\{AnnotationSnapshotService,AnnotationReattachmentService}` + `App\Services\Import\BookContentClearer`; hooks in `ProcessDocumentImportJob` and `ContentFetchService::processLocalPdf`.
- Regression suite: `tests/conversion/` (see its README for fixture conventions).
