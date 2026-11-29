# Footnote integrity tests

End-to-end regression suite for the footnote display-numbering subsystem (`footnote-integrity.spec.js`, scenarios A–H). It was written to diagnose and lock down a user-reported integrity mismatch where the DOM showed `<sup fn-count-id="10">10</sup>` but IndexedDB had stored `<sup fn-count-id="8">8</sup>` for the same footnote. Every scenario asserts zero invariant violations and zero integrity events, so a failure is a real regression.

## Background — the bug

`book_1769036890566`, edit-mode-exit trigger, no edits made that session. The book was fully loaded (272 IDB nodes = 272 PG nodes); the user navigated via the TOC and exited edit mode, and the integrity check flagged node 12000:

```
DOM: becomes far less viable.10 But artificially restr   (length 1034)
IDB: becomes far less viable.8 But artificially restri   (length 1033)
```

The 2-position shift corresponded to exactly 2 footnotes the user had added earlier in the document in prior sessions. Those renumbers only persisted RENDERED nodes; node 12000 was off-screen at the time, so its stored HTML kept `fn-count-id="8"` forever. The map (built fresh on load from `node.footnotes` arrays) correctly said `10`. When the TOC nav re-rendered node 12000's chunk, `applyDynamicFootnoteNumbers` overwrote the DOM sup to `10` but never persisted it, and DOM and IDB diverged in plain sight.

## The invariant being tested

Three independent representations of footnote ordering coexist:

- **Stored HTML** — `node.content` in IDB, e.g. `<sup fn-count-id="8" id="seq1_Fn..._abc">8</sup>`. Written from the DOM at save time by `processNodeContentHighlightsAndCites` (`resources/js/indexedDB/nodes/batch.ts`).
- **The footnotes array** — `node.footnotes` in IDB, e.g. `[{id: "seq1_Fn..._abc", marker: "8"}]`. Written by the same save path, plus the paste-time footnote id extractor.
- **The in-memory map** — `Map<footnoteId, displayNumber>`, built by `buildFootnoteMap` (`resources/js/footnotes/footnoteCache.ts` / `FootnoteNumberingService.ts`), which walks all nodes by startLine and assigns 1, 2, 3…

The renderer (`applyDynamicFootnoteNumbers` in `resources/js/lazyLoader/footnoteSelfHeal.ts`) always overwrites the rendered sup with the map's value, so the DOM equals the map by construction. **The invariant:** for every footnote sup in stored content, the literal `fn-count-id` equals `footnoteMap.get(footnoteId)`. When it holds, the renderer's overwrite is a no-op and the integrity check sees DOM == IDB. Anything that updates the map without updating stored content (a renumber that only persists rendered nodes, cross-device sync, hydration re-deriving `node.footnotes` with a different extractor) breaks it.

## What each scenario tests

- **A. Import-only** — imports a 16-footnote book and checks the invariant immediately. Catches an importer producing inconsistent stored HTML vs `node.footnotes`.
- **B. TOC nav, no edits** — imports a 30-footnote book, fully loads it, TOC-navigates, enters and exits edit mode (the iPhone bug's user action). Catches any divergence from TOC navigation alone.
- **C. Add a footnote near the top, TOC-nav to the bottom** — a 160-footnote, 483-node book (≈50 sups rendered, ≈110 not), one footnote inserted near the top. The original bug: before the reconcile fix this left 111 violations; after it, 0.
- **D. Delete a footnote in the middle, then nav around** — catches a shrinking renumber leaving stale stored content.
- **E. Copy-paste a paragraph containing a footnote ref** — catches the paste-time linker creating array/content mismatches.
- **F. Sub-book footnote cycle** — opens a footnote sub-book, edits inside, closes, reopens. Catches parent/sub-book footnote id bleed.
- **G. Hydration drift** — snapshots `node.footnotes`, reloads (forcing full hydration via `rebuildNodeArrays`), snapshots again and asserts byte-for-byte equality. Catches `indexedDB/hydration/rebuild.ts` disagreeing with what `batch.ts` wrote.
- **H. Render-time self-heal** — corrupts one IDB node's stored sup to `fn-count-id="999"`, reloads, TOC-navigates to render that chunk, and asserts IDB is healed back to the map's value. Proves the renderer writes its fix back to IDB, not just to the DOM.

## The fix — two-layer self-heal

The two layers are independent and complementary.

### Layer 1 — `reconcileStoredFootnoteContent` (batch, on renumber)

In `resources/js/footnotes/FootnoteNumberingService.ts`, every `rebuildAndRenumber` walks every IDB node for the book and rewrites any stored sup whose `fn-count-id` disagrees with the current map; each rewrite is queued for server sync. It fires on every footnote add/delete (the `batch.ts` auto-renumber trigger) and after the background download finishes the full dataset. Verified by scenario C.

### Layer 2 — render-time self-heal (lazy, on chunk render)

In `resources/js/lazyLoader/footnoteSelfHeal.ts`, when `applyDynamicFootnoteNumbers` overwrites a sup whose old value differs from the new one, it queues the node; a deferred flush persists it through `batchUpdateIndexedDBRecords` with `skipFootnoteRenumber: true` (without that flag every chunk render would trigger another `rebuildAndRenumber` — an infinite loop). It fires on any chunk render (TOC nav, scroll lazy-load, sub-book open). Verified by scenario H. Note the read-mode write gate in CLAUDE.md §"The DOM is not a source of truth for content": the heal passes `ignoreFootnoteMarkers` so a renumber is the one read-mode text change it is allowed to persist.

### Why both layers

- **Layer 1** converges the whole book in one pass whenever a renumber fires.
- **Layer 2** catches anything Layer 1 missed — stale IDB inherited from an older session, offline or failed background downloads, edge cases.
- They don't fight: Layer 2's `skipFootnoteRenumber: true` means it can never recursively trigger Layer 1.

## Test helpers

- **`helpers/idbInspect.js`** — page-evaluate functions that dump IDB, extract sups from stored HTML, snapshot the in-memory `footnoteMap`, and cross-check the invariant. Returns typed violations: `map_disagrees_with_html`, `array_missing_id`, `content_missing_id`, `map_missing_id`, `duplicate_id_in_*`.
- **`helpers/sourceFixtures.js`** — `generateFootnoteHeavyMarkdown` and `importFootnoteHeavyBook` build deterministic books with configurable chapter / paragraph / footnote counts. Use `chapters: 15+, paragraphsPerChapter: 12+, footnotesPerChapter: 5+` to force a meaningful rendered-vs-unrendered split.

## Diagnostic instrumentation (in app code)

Gated behind `window.__fnDiag.enabled` — off in production. Tests enable it with `addInitScript(enableFnDiagScript)` from `helpers/idbInspect.js`.

- **`resources/js/footnotes/footnoteCache.ts`** exposes `window.__fnDiag.snapshot()` → `{ bookId, mapEntries, rebuildCount }`; `rebuildCount` increments each time the map is built.
- **`resources/js/lazyLoader/footnoteSelfHeal.ts`** pushes to `window.__fnDiag.domMutations` (capped at 100) whenever the renderer overwrites a sup with a different value.

## Running

```sh
# All footnote scenarios (dev:all running — see tests/e2e/README.md)
npm run test:e2e -- specs/footnotes/footnote-integrity.spec.js

# Just one
npm run test:e2e -- --grep "C\. Add footnote"
```

## If one of these tests fails

1. **The checkpoint output is the diagnostic.** Every scenario logs a `[checkpoint]` summary at each phase boundary with `violationCount`, `domMutationCount`, `rebuildCount` and a `violationsByKind` breakdown.
2. **`violationCount > 0` means the invariant broke.** Read `firstFewViolations`; the `kind` says which representation diverged:
   - `map_disagrees_with_html` — the original bug's signature: stored `fn-count-id` differs from the map. Layer 1 or Layer 2 regressed.
   - `array_missing_id` / `content_missing_id` — stored content and `node.footnotes` drifted apart. Look at `batch.ts` and the paste / hydration paths.
   - `map_missing_id` — a stored sup references a footnote id the map doesn't know. A map-building regression.
   - `duplicate_id_in_*` — the same footnote id appears twice in one node's content or array. A paste-handler or footnote-inserter regression.
3. **`domMutationCount > 0` after a scenario that added or deleted no footnotes** means the renderer is correcting drift the scenario didn't anticipate.
4. Each scenario attaches its snapshot JSON and integrity events to the HTML report (`tests/e2e/report/`).

## Related files

- `resources/js/footnotes/FootnoteNumberingService.ts` — `rebuildAndRenumber`, `reconcileStoredFootnoteContent`.
- `resources/js/footnotes/footnoteCache.ts` — the map and the `__fnDiag.snapshot()` hook.
- `resources/js/lazyLoader/footnoteSelfHeal.ts` — `applyDynamicFootnoteNumbers` and the render-time heal queue.
- `resources/js/integrity/verifier.ts` — the integrity check that exposed the bug (DOM textContent vs the text derived from stored `node.content`).
- `resources/js/indexedDB/nodes/batch.ts` — `processNodeContentHighlightsAndCites`, which writes both `node.content` and `node.footnotes` from the DOM.
- `resources/js/indexedDB/hydration/rebuild.ts` — re-derives `node.footnotes` from content HTML on load (scenario G pins it).
