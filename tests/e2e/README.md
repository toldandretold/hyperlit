# End-to-end tests (Playwright)

Browser-driven tests against the real dev server and the real dev Postgres DB. This suite is the post-change regression net: run it after a change to prove nothing in the app broke. It is manual (not in CI), so this file is the inventory of what it covers.

## The one button: `npm run verify:full`

With `npm run dev:all` running in another terminal, `npm run verify:full` (`scripts/verify-full.sh`) runs EVERY automated suite in order and prints one ✓/✗ summary with durations. It never starts its own server or workers, so it can't fight yours.

- **0. Preflight** — refuses to start (exit 2, naming what's missing) unless: `.env.e2e` exists with every required key, the dev server answers at `E2E_BASE_URL`, Vite answers on the `public/hot` port, a `queue:work --queue=imports,default` worker is running, and the Laravel config is NOT cached. A missing Mailpit is a warning only.
- **1. Seed** — every idempotent fixture command: `e2e:seed-fixtures`, `e2e:seed-user-shelves`, `e2e:seed-archivist-answer`, `e2e:seed-hypercite-console`, `e2e:seed-hypercite-soak`, `e2e:seed-journal-lint`, `e2e:seed-shelf-workbench`, `e2e:seed-translation-fixture`, `e2e:seed-foreign-single`.
- **2–7. The unit/feature suites** — `npm run viz:idb` (flow-map + no-cycle gate), `npx tsc --noEmit`, `npx vitest run`, `npm run test:tdz` (production build + TDZ probe), `php artisan test`, `python3 -m pytest`.
- **8. `npm run test:e2e`** — every project below.
- **9. a11y report merge** — `node tests/e2e/scripts/merge-a11y-report.mjs`.

Suites run strictly one at a time (concurrent artisan / pytest / Playwright runs deadlock on the shared Postgres). A failing suite does not stop the run, so one run reports everything; the exit code is non-zero if anything failed.

Deliberately NOT in it: `npm run test:perf` (needs a production build with the Vite dev server off), `tests/conversion/run_regression.py` (the conversion fixture corpus — run it after conversion changes), and the paid live-LLM tests (`RUN_LIVE_SPEND=1`, `RUN_AI_BRAIN_LIVE=1`).

## Running the e2e suite alone

Always use the npm scripts: they pass `--config tests/e2e/playwright.config.js`. A bare `npx playwright test` from the repo root silently uses Playwright's default config (no `baseURL`, no auth setup, no projects) and every `page.goto('/')` fails with "Cannot navigate to invalid URL".

```bash
npm run test:e2e                                   # everything (all projects)
npm run test:e2e:headed                            # watch the browser
npm run test:e2e -- specs/workflows/spa-grand-tour.spec.js     # one file
npm run test:e2e -- --grep "drop .md on home"      # one test by name
npm run test:e2e -- --project=billing              # one project
npm run test:e2e -- --debug specs/smoke/fresh-load.spec.js     # Playwright Inspector
npm run test:e2e:pages                             # whole suite in paginated reading mode
npm run test:a11y                                  # a11y folder + merged report
```

The full run takes about an hour and is serial (`workers: 1`, `fullyParallel: false`) because the tests are stateful — they create real books and some flows assume ordering. Reports land in `tests/e2e/report/` (HTML) and `tests/e2e/test-results/` (traces, screenshots, videos for failures).

### Projects (all run by `npm run test:e2e`)

- **`setup`** — `fixtures/auth.setup.js` logs in as `E2E_USER_EMAIL` once and saves `fixtures/.auth-state.json`; the projects that need a session depend on it.
- **`chromium`** — every folder under `specs/` except `mobile/`, `tablet/`, `stripe/`, `security/`, `setup/` and `performance/`, with the saved session.
- **`mobile-chromium`** — `specs/mobile/` at a 390×844 touch viewport (real touch via CDP).
- **`tablet-touch`** / **`tablet-touch-landscape`** — `specs/tablet/` at an iPad-shaped touch viewport, 834×1194 and 1194×834 (the width band neither phones nor desktop can see).
- **`scroll-restore-mobile`** — `specs/scroll-restore/` a second time at the phone viewport (the reported glitch class is mobile return-to-page). Five viewport-independent arms skip here and run on desktop only.
- **`billing`** — `specs/stripe/`, 90s timeout, no stored session (each spec provisions throwaway accounts).
- **`security`** — `specs/security/`, 60s timeout, no stored session.

### The skip summary

`reporters/skipSummary.js` prints, at the end of every run, each skipped test grouped by its reason, plus the side suites that are not in the run. A skipped test reads as green in the HTML report, and this suite once carried tests that had silently never run for months; the summary makes every gap visible. On a healthy machine the only skips are the deliberate ones: the paid live-LLM tests, `citation-external-supplement`'s real-API loop (`E2E_EXTERNAL=1`), the journal specs when the GSCJ journal isn't in the registry, the semantic-search test when the embedding provider is down, and the mobile-only skips above.

### Side scripts (not in `test:e2e`)

- **`npm run test:perf`** — `specs/performance/`: bundle-size and user-page latency measurements. Meaningless against the Vite dev server; run with a production build (`npm run build`, Vite off). `npm run test:perf:user-page` runs just the latency dashboard.
- **`npm run test:e2e:seed-crossbook`** — `specs/setup/seed-crossbook-fixture.spec.js`, a seeding script (not a test): rebuilds the cross-book hypercite pair that `E2E_READER_BOOK` → `E2E_READER_BOOK_2` navigation depends on and rewrites `E2E_READER_BOOK_2` in `.env.e2e`. Run it only when the grand tour's book-to-book step says the hypercite is gone.
- **`RUN_LIVE_SPEND=1 npm run test:e2e -- --project=billing spend-live`** and **`RUN_AI_BRAIN_LIVE=1 npm run test:e2e -- specs/ai-brain`** — real paid LLM calls.
- **`npx playwright test -c tests/e2e/playwright.webkit.config.js <spec>`** — WebKit (Safari engine) variant for specs whose behaviour differs in Safari (it exists because the hypercite console's panes shipped Chromium-green and Safari-blank).
- **`playwright.stripe.config.js` / `playwright.security.config.js`** — the older standalone configs for those two folders; they still work, but both folders now run inside `test:e2e` as the `billing` and `security` projects.

## Prerequisites

1. **`npm run dev:all` running** — PHP, Vite, Mailpit and every queue worker. The import worker (`--queue=imports,default`) is load-bearing: every import-driven spec waits on it and would otherwise hang. `verify:full` preflights all of this.
2. **Laravel config NOT cached** — `php artisan config:clear` if `bootstrap/cache/config.php` exists (the translation-billing worker's `LLM_BASE_URL` override would be ignored).
3. **The e2e user exists** in the dev DB (auth setup logs in, it doesn't register). Register it through the UI once.
4. **`tests/e2e/.env.e2e`** with:
   - `E2E_BASE_URL` — `https://hyperlit.test` (Herd).
   - `E2E_USER_EMAIL`, `E2E_USER_PASSWORD`, `E2E_TEST_USERNAME` — the e2e user and its `/u/` slug.
   - `E2E_READER_BOOK`, `E2E_READER_BOOK_2` — a book carrying a hypercite to the second book (rebuild with `npm run test:e2e:seed-crossbook`). `E2E_READER_BOOK` must serve `<html lang>` (the axe scans assert it).
   - `E2E_AIREVIEW_BOOK`, `E2E_AIREVIEW_HYPERCITE` — a book of yours that has had an AI citation review run on it (the grand tour's AI-review round-trip and paginated-reading use it; there is no cheap fixture, a review takes 10–15 minutes).
   - `E2E_ENCRYPTED_BOOK=book_e2e_encrypted_fixture`, `E2E_A11Y_BOOK=book_e2e_a11y_fixture` — from `php artisan e2e:seed-fixtures`.
   - `E2E_TRANSLATION_BOOK=book_e2e_translation_fixture` — from `php artisan e2e:seed-translation-fixture`.
5. **The seed commands** — `verify:full` runs them all; specs that need a fresh fixture per run also seed themselves (`e2e:seed-foreign-single`, `e2e:seed-shelf-workbench`, `e2e:seed-user-shelves`, `e2e:seed-archivist-answer`, `e2e:seed-translation-fixture`, `e2e:seed-license-fixtures`, `e2e:seed-hypercite-console`, `e2e:seed-hypercite-soak`, `e2e:seed-journal-lint`). A seed that FAILS fails its spec — it never skips.
6. **The GSCJ journal** in the registry for `specs/journal/` and the journal arms elsewhere: `php artisan journal:sync-registry --issn=2752-3349` (those specs skip with that hint when `/j/global-social-challenges-journal` 404s).
7. **`tests/conversion/import-samples/dropbox/rockhill.epub`** — the real long EPUB the cross-book tour and citation-walk stress import.
8. **Stripe test-mode keys** in `.env` (`sk_test_…`) and `STRIPE_WEBHOOK_SECRET` for `specs/stripe/` — see `specs/stripe/README.md`.

## What every spec covers

### `specs/smoke/` — fast sanity checks (run these first when something feels broken)

- **`fresh-load.spec.js`** — cold-loads home, reader and user pages: correct `data-page`, registry healthy, no unfiltered console errors.
- **`home-lava-homepage.spec.js`** — the deferred homepage's state machine: lava background, centred glass hero, scrollable intro, feed opens/closes.
- **`home-lava-ceiling.spec.js`** — scrolling the homepage intro grows the lava, but no blob may crest more than its overshoot above the docked hero card.

### `specs/transitions/` — every cross-template SPA hop

Each navigates through the real UI affordance and asserts the new structure, registry health and a clean console. A sentinel planted on `window` before each hop must survive it, so a silent fallback to a full page load fails.

- **`home-to-reader.spec.js`** — book card on `/` → reader.
- **`home-to-user.spec.js`** — userButton → My Books → `/u/{name}`; `isUserPage` true after.
- **`reader-to-home.spec.js`** — logo nav home; `isUserPage` false after.
- **`reader-to-user.spec.js`** — userButton → My Books from a book; `isUserPage` starts false, ends true.
- **`user-to-home.spec.js`** — logo nav home from the user page with its Library feed open; `isUserPage` starts true, ends false. (On a bare user-page hero with no feed opened, header links navigate natively by design.)
- **`user-to-reader.spec.js`** — book card on the user page → reader.
- **`same-template.spec.js`** — reader → reader via a hypercite (must land on `E2E_READER_BOOK_2`, not re-render the first book); home → reader → home with listener counts stable; user → user.

### `specs/regression/` — pinned bug fixes (add a file here when you fix a bug worth pinning)

- **`citation-walk-backforward-stress.spec.js`** — imports rockhill.epub, hypercites a DEEP paragraph (asserted not in chunk 0), walks A↔B through citation links, then back and forward all the way. Every landing on A must be on the hypercite, in view, with its hash; no history entry may lose its hash; a 12-press back burst must settle in under 4s; a cached book must never server-fetch on back/forward.
- **`container-restore-scroll-bigbook.spec.js`** — a ~200-node book with a hyperlight deep in a later chunk: back/forward restoring the open container must scroll the reader to the deep anchor, and so must a fresh reload with the hash stripped and the saved position cleared (only the container restore can put it there).
- **`container-scroll-stability.spec.js`** — opening then closing a container (overlay → `history.back()`) must not jump the reader: `scrollRestoration` is manual while open, auto after, and scrollTop is unchanged.
- **`coordination-listener.spec.js`** — the multi-tab "edited in another tab" overlay: the BroadcastChannel listener doesn't accumulate across SPA navs; a foreign edit raises the overlay only for an EDITING tab; a reading tab is marked stale instead; an echo of the tab's own edit is suppressed. Uses the seeded `E2E_A11Y_BOOK`.
- **`cross-book-forward-anchor.spec.js`** — the fast smoke version of the cross-book journey (two small authored books): forward into the source book lands on the hypercite.
- **`listener-accumulation.spec.js`** — `document` listeners stay stable across home → reader → home cycles.
- **`reading-resume-vs-jump.spec.js`** — a deliberate deep link JUMPs even with a saved position; navigate-then-read-past RESUMEs on reload (and the `#hash` survives the scroll-away, so back/forward still target it); navigate-without-moving stays on the target.
- **`toc-deep-nav.spec.js`** — every TOC entry scrolls its heading into the upper half of the viewport, updates the hash, opens no container and closes the TOC.

### `specs/workflows/` — multi-phase user journeys (the slow, high-value ones)

- **`spa-grand-tour.spec.js`** — the catch-all SPA test. Per-page verifiers in isolation; a three-lap tour through every transition (accumulation); a phase that runs a lap, back and forward replay, same-template, user-to-user and book-to-book and then asserts every SPA pathway was covered; resize edges on the hyperlit, TOC and source containers (real drags, including after an SPA round trip and a real close after resizing); authoring inside the tour (book + hyperlight + hypercite, then a lap); chained new books with a history walk; the AI-review report round-trip.
- **`authoring-workflow.spec.js`** — create a book, format text, hyperlight, hypercite, create a second book, paste the hypercite, navigate back through it, back/forward.
- **`file-import-drag-drop.spec.js`** — drop a `.md` on home → import form opens with the file attached → import → edit → home; the drop target re-initialises, a real drop after the nav still attaches, the book-actions menu works and exactly one drop overlay is bound; plus the form-already-open and reader-page negatives. Also covers the import-book SPA pathway.
- **`import-batch-queue.spec.js`** — dropping several files routes to the batch importer: overlay card, corner queue widget, per-file progress.
- **`nested-authoring-stress.spec.js`** — a 4-level nest (footnote → hyperlight → footnote → hyperlight), each level closed mid-debounce; after a full reload every level is re-opened through its anchor and all four sentences must have round-tripped, with no integrity mismatch.
- **`nested-hypercite-chain.spec.js`** — a 3-deep nest whose levels cite each other; clicking each ↗ asserts URL and depth; back and forward walks are ASSERTED: every landing shows exactly its saved container depth and forward retraces back exactly.
- **`cross-book-navigation-stress.spec.js`** — one two-book setup (A: 3-deep nest left open + hypercite from L3; B: the paste + its own footnote) for two jobs. Strict checkpoints: cross-book back restores the saved stack, the cs=3 entry shows 3 layers and all four phrases, forward-then-back is idempotent, and a forward-leak walk where no container may be bound to the other book. Then a fixed 30-step back/forward/SPA-hop stress walk: zero orphan containers, visible count = saved depth, and anything open must close on its overlay.
- **`cross-book-hypercite-tour.spec.js`** — the "nightmare scenario" with two imported long books: deep hypercite, paste via the TOC, loops of TOC nav → footnote stress → hypercite nav → back/forward bursts, with a restoration spy and forensic attachments.
- **`hypercite-single-deeplink.spec.js`** — a deep link to a FOREIGN `single` hypercite (seeded by `e2e:seed-foreign-single` — a second user's public book): absent from the bulk sync (asserted), yet a fresh load renders it, "See in source text" from a citation arrow lands on it in-SPA (fetch-on-demand + pin), and it survives the gate set to hideAll.
- **`hypercite-cut-repaste.spec.js`** — cutting and re-pasting a citation anchor or source must never strand a dead relation.
- **`hyperlight-annotation-reopen.spec.js`** — reopening a highlight with an empty annotation still mounts the annotation editor.
- **`highlight-nav-arrows.spec.js`** — the container's prev/next arrows swap highlights in place.
- **`nested-highlight-visibility.spec.js`** — the per-highlight visibility pill works inside a stacked layer.
- **`suggested-edit-lifecycle.spec.js`** — suggest an edit → accept (body changes) → revert → like.
- **`chunk-overflow-paste.spec.js`** — a large paste that overflows a chunk keeps chunk ids consistent end to end.
- **`paste-publisher-fixtures.spec.js`** — every captured publisher clipboard payload in `tests/paste/fixtures/clipboard/` pastes into a new book and survives (the longest single file in the run).
- **`post-nav-buttons.spec.js`** — the Preview menu survives user ↔ home navs (real click + bfcache back); drag-drop listeners stay balanced across navs.
- **`resize-after-user-nav.spec.js`** — authors its own footnoted book, reaches it from the user page by card click, and does a REAL mouse drag on the container's resize edge.
- **`library-home-sync.spec.js`** — library changes reach the user page's home book incrementally.
- **`open-book-flyout.spec.js`** — the reader's "Open" flyout (recents + library search), per viewport.
- **`reader-newbook-button.spec.js`** — the reader's "+" new-book button in the logo nav.
- **`new-book-create-handshake-429.spec.js`** — a new book whose create handshake is refused still settles on the server.
- **`source-panel-over-edit-toolbar.spec.js`** — the source panel's action bar stays reachable over the edit toolbar.
- **`licenses.spec.js`** — every built-in licence through the real edit form, checked on the panel line + href, the stored row and the anonymous server `<head>`; the title-edit wipe; legacy and judgement labels; custom text and URLs; the licence-book flow including the logged-out pinned-terms view. Fixtures reset by `e2e:seed-license-fixtures`; console errors fail it.
- **`notifications.spec.js`** — engagement by other identities surfaces for the owner as feed rows and the unread dot.
- **`shelf-hypercite-workbench.spec.js`** — a NON-admin shelf owner's hypercite workbench at `/a/{slug}/hypercites` (`e2e:seed-shelf-workbench`), while `/maintainer/*` stays 404 for them.
- **`account-deletion.spec.js`** — a fresh user signs up, writes a book, deletes their account through the data-sovereignty flow; the aftermath is verified.
- **`mega-reader.spec.js`** — the `/mega/{book}` multi-column reader on a 1,100-paragraph, 733-footnote fixture (`e2e:seed-mega-reader`, books A/B/C, reset every run): the connections rail lists the whole book and bands what is on screen; a work cited several times gets one card PER CITATION (keyed `cit:<work>@<node>~<n>`), each banded from its own link and taking you to its own place when clicked (keyed by the work alone, all of them were one card tied to whichever rendered first); its cards are in TEXT order, within a paragraph too (by character offset — they used to group by kind inside a paragraph, so a highlight opening it sat below a hypercite at its end and the bands crossed); it scrolls independently and only follows a text scroll, mapped continuously onto the cards at a reading line 40% down the screen (that line sits between the cards of the annotations either side of it in the text, and annotations in the middle of the screen have their cards on screen in the rail — matching at the TOP line parked the cards of a long highlight already scrolled past and pushed the on-screen ones off) and never reversing — scrolling the text up, the rail only ever moves up (the old "lock the lead card to its marker" rule bounced up and down at every lead change); clicking a card brings its place in the text level with the card and the card stays put (the rail doesn't follow the scroll the click caused, so the next card is still under the pointer) — for a footnote, a highlight, a footnote not yet rendered (navigated to), and a nested note's card (its parent card's note scrolls instead); a sideways wheel / trackpad swipe over any rail column, three deep included, scrolls the page's row of columns and nothing pulls it back; a footnote card edits in place with the container's pencil and the edit reaches Postgres; highlighting inside a footnote card opens a nested column in edit mode, saved against the footnote's sub-book (also when the footnote already has a highlight on the server: the highlight waits for the sub-book's server refresh instead of being wiped by it — run it with `--repeat-each` to exercise that); a footnote written into that note opens a third column without waiting on the server (sync responses held 3s) and both writes reach Postgres; ✕ closes it; deep nesting never hides a column: the book's text keeps its width, every rail column (book card, the note, the footnote inside it) keeps its full width with no scrolling inside the frame, and the page's row of columns scrolls sideways so the newest is on screen, and a just-created footnote is banded (with a leader from its marker); "Open source" from a citation in a footnote opens the book to the right while the footnote (part of the reading) stays open and the citation card folds away, its compact summary showing the reference itself (the new book starts compact); citations open their reference, on screen, at every depth: in a footnote's own text, book → footnote → highlight → citation, and book → highlight → footnote → citation (each reference keyed by its sub-book, level-2 ids included); a highlight card has the container's exact computed styles (checked against the real container) less the quoted passage, which it leaves out, and its compact summary is the note, not the passage; its delete works; one click on a spot carrying several annotations (overlapping highlights; a footnote marker inside a highlight) opens, pins and lights every one of their cards, and a highlight card has no "Hyperlights" heading (a hypercite card keeps "Cited By", as a small bold label); a hypercite clicked in the text (↗ or underline) opens its card first, like the container (every citer listed, and every card under an overlapped underline), and only the card's link opens another book; a hypercite link clicked before the rail has mounted is ignored rather than navigating the column; the card's link opens the cited book as a second column with a cross band that grows out of the ↗ and into the cited passage, and the hypercite card then folds away and (nothing else open) the rail minimises to a thin strip with its toggle; minimised, the band runs from A's text; opened again with the toggle, the band leaves from the ↗'s card (whose summary is the words before the arrow) instead of crossing the rail, and an open footnote card is cut out of the band layer so it sits on top of the bands; clicking an annotation in the text also opens it; "See in source text" lands on the cited passage even 900 paragraphs deep, with a saved reading position elsewhere, and stays on it while the column changes width; the library keeps its width when a citation carries a long URL (the entry wraps); a passage split into pieces by a partially overlapping hypercite gets one rail band per hypercite, not one per piece, starting at the end of the passage's FIRST line of text (a highlight or cited passage is banded from where you start reading it — the line's own edge, not the column's; markers like footnotes, citations and ↗ still band out of themselves); EVERY hypercite between two side-by-side books is banded, in both directions, including passages fully overlapped by a second hypercite (no `u` carries their id); with two books connected, clicking either end lights the band and scrolls them back together instead of opening a third column — a single citer already open is the answer (no card; the rail minimises, even with a footnote open elsewhere in it), while a passage with several citers still shows every card; a cited underline's card opens its citer to the right; a hypercite INSIDE a footnote is followed with the footnote kept open (the rail never minimises) and its band runs out of that card, at the ↗'s line, into the cited passage; with two books side by side, a card opening in the right one widens that column (the frame asks for text minimum + one rail column, `mega:need`) and the row of columns scrolls sideways, the rail at least 280px and the text never under it; minimising a rail gives back the rail's width but never the text's (every book keeps the reader's one text width, checked side by side with one rail open and one minimised); a passage cited by several books pairs with the citer already open; a book is never opened twice — a citation to one already open two columns away scrolls it; `?open=` restores the whole stack on reload (fixture books A/B/C; the seeder warms their prerender, `--positions-only` forgets saved reading positions before every test, and the suite never saves one, so no test starts mid-book); a lone book's text sits centred in the room left of its notes rail; a theme picked in one column's settings changes every column and the page; the settings panel's MEGA button opens `/mega/{book}` at your place and, lit inside it, leads back to the ordinary reader; on a phone (screen's short side under 600px) `/mega/{book}` opens the ordinary reader for that book instead, while an iPad-sized screen keeps the wide reader; the page follows the framed reader's theme; panels drag-resize and the width persists. It also records SPEED (load, rail lag behind the text, long tasks while scrolling, expand/edit/save/nested latencies) into `test-results/mega-reader-perf.json` (last 20 runs) and asserts generous budgets.

### `specs/divEditor/` — the editor

- **`code-block-gestures.spec.js`** — code blocks through real typing, toolbar clicks and system-clipboard copy/paste.
- **`dom-only-text-mutation.spec.js`** — a text mutation with no `input` event (Safari autocorrect) still persists without an integrity self-heal.
- **`id-collision.spec.js`** — the 2026-05-12 duplicate node-id incident (both code paths).
- **`image-insert-persist.spec.js`** / **`image-insert-anon.spec.js`** — an inserted image survives a reload, for a logged-in and an anonymous creator.
- **`last-node-guard.spec.js`** — deleting a book's last node can never make it unopenable.
- **`list-item-gestures.spec.js`** — list gestures never put block content inside a `<p>`/heading, and DOM order always equals id order.
- **`submenu-geometry.spec.js`** — iPhone viewport: an open toolbar submenu doesn't sit where a thumb aiming at a trigger lands.

### `specs/footnotes/`

- **`footnote-integrity.spec.js`** — scenarios A–H for footnote display numbering and its two self-heal layers; see `specs/footnotes/README.md`.

### `specs/citations/` — the citation modal

- **`citation-modal-scope.spec.js`** — scope chips: default, toggling, persistence, shelf picker, scope-aware fetch URL.
- **`citation-modal-insertion.spec.js`** — choosing a result inserts the (Author Year) marker and the right bibliography pointer (library vs canonical-only), each test in its own fresh book.
- **`citation-modal-mobile.spec.js`** — phone viewport: chips visible, shelf picker reachable, real-touch chips don't blur the input, the full open → focus → chip → dropdown → option flow keeps the modal open.
- **`citation-external-supplement.spec.js`** — the OpenAlex / Open Library supplementation loop against a mocked search endpoint: searching state, polling folds results in and stops, gives up honestly after 3 polls, unreachable databases reported as such, a new query cancels the old poll chain. Its full real-API arm is opt-in (`E2E_EXTERNAL=1`).

### `specs/reader/`

- **`paginated-reading.spec.js`** — pages-mode invariants (drives pages mode itself, so it is meaningful in normal runs too).
- **`reading-position-save.spec.js`** — the reading position is saved to both storages as you scroll, and the synchronous fresh save works.
- **`in-text-semantic.spec.js`** — the in-text search exact/meaning toggle.
- **`translation-ui.spec.js`** — "Translate this book" (the Translate pill in the source panel's Versions row): offer, confirm, running state, live-progress overlay, the existing-translation list opened from the editions pill (mocked API; the money path is `stripe/translation-billing`).

### `specs/sourceContainer/` — the source panel (also run on phone + iPad)

The rule: nothing in the source panel moves or appears after it is on screen. Anything needing a server answer either holds a slot from the first frame (dimmed audiobook / original-PDF buttons), lives in the collapsed **Tools** drawer (AI review, harvester, an admin's reconvert), or is drawn from data the panel already has (the Versions row under Download: its editions pill comes from the library record's per-viewer `version_hint`, and Translate is an always-present dimmed pill). Test bodies live in `suites/`; `specs/mobile/source-panel.spec.js` and `specs/tablet/source-panel.spec.js` run the same bodies with real touch and CPU 4×. Fixture: `php artisan e2e:seed-source-panel-fixture` (a public commons book nobody owns — run in `beforeAll`). Helper: `helpers/sourcePanel.js` (`openSourcePanel`, `armStabilityTracker` / `collectStability`, `slowLateEndpoints`, `throttleCpu`) — use its `openSourcePanel` rather than another retry-click loop.

- **`source-panel-stability.spec.js`** — as owner, logged-in reader and anonymous visitor, with every post-open status read answered LATE (1.2s) and both "everything exists" and "nothing exists": no control moves relative to the panel and none appears outside a drawer; the open itself is within budget (measured from the input event). Plus: the Tools drawer holds the late tools and expanding it moves nothing above it; the Versions row is there on the first frame — the editions pill drawn from the server's hint, its list opening on a press (no pill at all when there are no other editions), Translate dimmed until known and explaining itself when it can't run; the dimmed PDF says "pdf-phile" instead of downloading and goes live on a 200; the unnarrated audiobook hands over to the narration flow. Every run writes its measurements to `test-results/source-panel-audit/<project>--<case>.json` — that is the audit (`moved`, `appearedLate`, `openMs`, the app's `hyperlit:source-*` perf measures).
- **`source-edit-form-responsiveness.spec.js`** — CPU 4×, upsert slowed to 2s: pressing edit answers in the same task and the form is up within budget (`hyperlit:source-edit-open`); saving hides the form and shows the pen pulsing (`aria-busy`) at once, never re-requests panel status, never `alert()`s; closing mid-save slides out at once and the save still lands; a failed save is a toast and keeps the edit.

### `specs/scroll-restore/` — return-to-page (runs on desktop AND phone)

- **`fresh-resume.spec.js`** — cold load with a saved deep position, text-only / images instant / images held past the 4s curtain cap: the marker lands in place without oscillating.
- **`reload.spec.js`** — the same through `page.reload()`, plus a module that fails to load healing by reloading, and Slow-3G emulation.
- **`resume-curtain.spec.js`** — the "Finding your previous position…" curtain holds while images settle, then reveals a STILL reading line at the saved position; "Go to top" escape; a wheel gesture reveals immediately; media images carry width/height at render.
- **`bfcache.spec.js`** — full-navigation back to a book. Under Playwright this exercises the fresh-load back path: Chromium reports `BackForwardCacheDisabledForDelegate` and the reader pages are `no-store`, so the frozen-page branch can't be reached here (documented in the spec).
- **`spa-backforward.spec.js`** — home → back → bursts of forward/back land on the marker without shaking.
- **`refresh-storm.spec.js`** — a server-newer reload's `lazyLoader.refresh()` must not visibly re-scroll after settling.
- **`scroll-during-refresh.spec.js`** — a real gesture during the restore / refresh windows wins; nothing yanks the reader back.
- **`prepend-compensation.spec.js`** — scrolling up into a chunk whose images load late doesn't slide the content.
- **`hero-feed-back-restore.spec.js`** — Back from a book returns to the hero feed tab and scroll position you left (home and journal).

### `specs/user/`

- **`user-page.spec.js`** — the `/u/{name}` interaction suite: shelf pills, feeds, search, the pencil phase (`e2e:seed-user-shelves`).
- **`user-page-content-sync.spec.js`** — "is my book lost?": a file-drop import and a new book both appear on the user page.

### `specs/journal/` — `/j/{slug}` and `/a/{slug}` (needs the GSCJ journal)

- **`journal-hero.spec.js`** — the glass card's rendered geometry, title / full-text search and persistence, docking, feeds; semantic search mode is its own test (it skips when the embedding provider is down).
- **`journal-spa-navigation.spec.js`** — journal ↔ reader ↔ home SPA transitions and popstate; the archive variant uses a certified archive from `/a`, or the seeded `e2e-workbench-shelf` archive.
- **`hypercite-map-links.spec.js`** — the hero's SVG map dots open the right book in every lifecycle state.

### `specs/ai-archivist/` and `specs/ai-brain/`

- **`ai-archivist/home-archivist-spa-nav.spec.js`** — ask → answer book → hypercite → source → back restores the answer → dismiss → feed → book → back stays dismissed; opening and closing citations leaves no spare history entries (mocked ask, real seeded answer book).
- **`ai-brain/brain-modes.spec.js`** — Quick Chat vs AI Archivist mode, scope row, persistence. Selects text in the seeded `book_e2e_foreign_single` (`E2E_BRAIN_BOOK` overrides).
- **`ai-brain/brain-shelf-scope.spec.js`** — the shelf scope picker and its validation.
- **`ai-brain/brain-diagnostic.spec.js`** — a real paid Archivist probe with log/network capture; `RUN_AI_BRAIN_LIVE=1` only, and a failed query fails it.

### `specs/audio/`

- **`audio-start-position.spec.js`** — Listen starts at the paragraph in view, not the top.
- **`audio-playback-continuity.spec.js`** — a chosen speed survives every paragraph boundary, playback runs straight through a book, and the pill stays put.
- **`audio-stall-recovery.spec.js`** — a broken or hung paragraph download recovers instead of going silent.
- **`audio-pill-drag.spec.js`** — dragging the audio pill: persists, stays on screen.

### `specs/save-status/`

- **`save-error-toast.spec.js`** — a failed sync glows the cloud red and explains why, with severity-driven persistence.
- **`lost-ack-recovery.spec.js`** — a sync the server committed but whose response was lost, followed by another edit, recovers through the sync token with no stale-tab overlay (real server).

### `specs/offline/`

- **`offline-persist.spec.js`** — highlights, footnotes, hypercites and pastes made offline land in IndexedDB and queue as pending.
- **`offline-renumber.spec.js`** — an id renumber completes offline and is queued.
- **`offline-online-sync.spec.js`** — all of the above made offline reach Postgres once back online.

### `specs/e2ee/`

- **`encrypted-book-lifecycle.spec.js`** — a PRF passkey (virtual authenticator) → recovery code → born-encrypted book → every outgoing body is ciphertext → the edit is durable and encrypted at rest → fresh-device unlock.

### `specs/a11y/` (also `npm run test:a11y`)

- **`axe-scan.spec.js`** — axe-core WCAG 2.2 AA scan per page state.
- **`keyboard.spec.js`** — keyboard operability and focus management.
- **`modal-surfaces.spec.js`** — every transient surface's keyboard contract (focus inside, Tab trapped, Escape closes, focus returns).
- **`content-hopper.spec.js`** — the reader's n/p hop layer and short Tab loop.
- **`e2ee-unlock-modal.spec.js`** / **`e2ee-unlock-gate.spec.js`** — the E2EE unlock modal's keyboard contract, standalone and through the real open-gate.

### `specs/maintainer/`

- **`hypercite-console.spec.js`** — `/maintainer/hypercites`: walking the candidate list loads both panes, selecting marks the quote in both, approve splices the ↗ outside the brackets, the applied row survives a reload with an enabled revert, and revert restores the text (`e2e:seed-hypercite-console`).
- **`hypercite-review-soak.spec.js`** — `/maintainer/hypercites` worked like a long review session (`e2e:seed-hypercite-soak`: 3 cited books, 6 citing, 10 candidates). Three laps of select → step occurrences → reject (case download) → next, plus flick bursts faster than the panes load. At every stop it checks that the RIGHT book is in each pane (`<main id>`), at the right node, with exactly one evidence mark. Across the session it gates on page/console errors from every frame, 4xx/5xx/429, laravel.log, requests left in flight, the deploy self-heal firing, and growth in documents, listeners, DOM, heap, live timers and time-to-ready. It runs twice (service worker blocked, and on as prod users have it) and under the webkit config too. It caught four bugs that only show after a while: a revisited pane target resuming elsewhere, pane timers revived by A→B→A (double marks), WebKit cancelling the list refetch after a reject download, and the self-heal misreading a re-pointed frame's aborted imports as a broken deploy.
- **`journal-import-lint.spec.js`** — `/maintainer/journal-import` conversion lint (`e2e:seed-journal-lint`).

### `specs/mobile/` (`mobile-chromium` project)

- **`scrollbar-touch.spec.js`** — dragging the custom scrollbar thumb with a real finger scrolls neither the page nor selects text (seeded long book; `E2E_SCROLLBAR_BOOK` overrides).
- **`source-panel.spec.js`** — the `specs/sourceContainer/` suites with real touch taps on a phone (see that section).

### `specs/tablet/` (`tablet-touch` + `tablet-touch-landscape` projects)

- **`tablet-layout.spec.js`** — the reader scroller is full-width under touch (a finger in the side margin scrolls) and every homepage header control is hit-testable.
- **`source-panel.spec.js`** — the `specs/sourceContainer/` suites with real touch taps on an iPad, portrait and landscape. The panel is content-sized here, so anything that arrives late GROWS it and drops the action bar — the case that made Versions a tab.

### `specs/stripe/` (`billing` project) — see `specs/stripe/README.md`

- **`webhook-credit.spec.js`** — signed top-ups credit 1:1 exactly once; forged or malformed webhooks credit nothing.
- **`spend-gates.spec.js`** — every paid feature refuses (402) on an empty balance and records nothing.
- **`failure-no-charge.spec.js`** — work that fails after the balance gate is never charged.
- **`translation-billing.spec.js`** — whole-book translation through the real pipeline against a fake Fireworks; runs alongside `dev:all` because its job rides a private queue.
- **`checkout-ui.spec.js`** — Stripe's real hosted checkout in test mode: success, decline, return-URL constraint.
- **`spend-live.spec.js`** — real paid generation; `RUN_LIVE_SPEND=1` only.

### `specs/security/` (`security` project)

- **`stored-xss-poc.spec.js`** — a stored `<img onerror>` in a highlighted node never executes in an anonymous victim's browser.

### Not in the default run

- **`specs/setup/seed-crossbook-fixture.spec.js`** — `npm run test:e2e:seed-crossbook`.
- **`specs/performance/initial-load-size.spec.js`**, **`user-page-load.spec.js`** — `npm run test:perf`.

## Writing a new spec

Import `test` and `expect` from the navigation fixture, not `@playwright/test`: it captures console errors (`page.consoleErrors`), fails any test that hit the "Target not found" fallback, mutes Vite HMR, and provides the `spa` helper bundle.

```js
import { test, expect } from '../../fixtures/navigation.fixture.js';

test('something', async ({ page, spa }) => {
  await page.goto('/');
  await page.waitForLoadState('networkidle');
  expect(await spa.getStructure(page)).toBe('home');
  await spa.assertRegistryHealthy(page, 'home');
  // ... interactions ...
  spa.assertHealthy(await spa.healthCheck(page));
  expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
});
```

Rules that keep this suite honest:

- **A missing precondition is a failure, not a skip.** If a spec needs data, seed it (an idempotent `php artisan e2e:seed-*` command in `beforeAll`) or create it through the UI. Reserve `test.skip` for genuine environment gaps (a paid provider, an external API, a journal not in the registry) and give it a reason — the skip summary prints it.
- **Never pick a fixture book by "whatever is first".** Point at a seeded or freshly created book, and assert you landed on it.
- **Prove an SPA hop was an SPA hop** with `plantSpaSentinel` / `spaSentinelSurvived` from `helpers/spaTour.js`.
- **Close containers with `spa.closeAllContainers` / `spa.closeTopContainer`** — they target the real overlays (`#ref-overlay`, `.hyperlit-overlay-stacked`) and throw if a layer won't close.
- **Prefer extending an existing spec** over a new file that rebuilds the same setup; a duplicated two-book setup costs minutes per run.

Common `spa.*` helpers (`helpers/pageHelpers.js` and friends, all exposed through the fixture):

- `getStructure`, `waitForTransition`, `healthCheck` / `assertHealthy`, `getRegistryStatus` / `assertRegistryHealthy`.
- `navigateToHome`, `navigateToUserPage`, `clickFirstBookLink`, `openHomeFeed`, `navigateViaHypercite`.
- `createNewBook`, `importMarkdownBook`, `generateLongMarkdown`, `insertFootnoteAtCaret`, `hyperlightSelection`, `copyHyperciteFromActiveEditor`, `pasteHyperciteContent`, `typeAtEndOfActiveEditor`, `selectInActiveEditor`, `selectTextInElement`.
- `getStackDepth`, `closeTopContainer`, `closeAllContainers`, `readNestText`, `snapshotPageState`, `snapshotIntegrity`.
- `getListenerSnapshot` / `getListenerDelta`, `filterConsoleErrors`, `dismissConversionFeedbackToast`.

## Things that randomly break (and how to unfuck)

- **`page.goto('/')` fails with "Cannot navigate to invalid URL"** — you ran `npx playwright test` from the repo root; use `npm run test:e2e`.
- **Import-driven specs hang** — no `queue:work --queue=imports,default` worker. Start `dev:all`.
- **Recent JS changes don't appear** — Vite is down (`public/hot` missing) or Laravel is serving a production bundle from `public/build/`; `dev:all` rewrites `public/hot`.
- **The auth setup times out waiting for the login form** — the app was mid-reload (a source file saved while the run started makes Vite recompile); rerun. If login itself broke, delete `fixtures/.auth-state.json`.
- **Tests pass but the feature looks broken in your browser** — your browser has stale localStorage / service worker / cookies; try a private window.
- **"element is outside of the viewport"** on a perimeter button — use `page.evaluate(() => document.getElementById('…')?.click())`.
- **Drag-and-drop on the homepage dead in Safari** — fully quit Safari (Cmd+Q) and reopen.

## Things to know

- **Tests create real books** in the dev DB and nothing cleans them up; billing specs create `@redteam.local` users (purge recipe in `specs/stripe/README.md`).
- **Runtime console audit** — the fixture writes a per-test console-frequency report to `test-results/console-audit/`; merge with `node tests/e2e/scripts/merge-console-audit.mjs`.
- **Screenshots and videos** are kept only for failures (`use.screenshot` / `use.video` in the config).
