# Editor text mutations: no silent bypass

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Editor text ingestion is a catch-all, not just `input` events** → `characterData: true` in the divEditor MutationObserver config must stay enabled (chunkMutationHandler dedupes it per batch) and `inputHandler` keeps its `textInput` listener — DOM text mutations that fire no `input` event (Safari autocorrect, spelling panel) otherwise bypass the save queue silently and surface later as integrity self-heals. *Guardrail:* `tests/javascript/architecture/editorTextMutationCatchall.test.js`. Details: §"Editor text mutations: no silent bypass".

## Details

The editor ingests text changes through TWO channels that must BOTH stay wired: the debounced `input` handler (`divEditor/inputHandler.ts`) for typing, and `characterData` in the divEditor MutationObserver config (`divEditor/index.ts`) as the catch-all for text mutations that fire NO `input` event — Safari autocorrect and spelling-panel replacements mutate the DOM via the legacy `textInput` event (inputHandler listens for that too) or silently. With either channel disabled, an affected node's DOM diverges from IndexedDB until the 10s-debounced full-book integrity scan notices and self-heals (flag: 2026-08-25 `book_1787617675521` node 407 report). `characterData` was removed once as a "typing churn" perf tweak (72a0adb3, Dec 2025) — the churn mitigation now lives in `chunkMutationHandler`'s `queuedCharDataParents` per-batch dedupe, NOT in the observer config. NOTE: characterData mutations carry a Text target (no `.closest`) — `processByChunk` normalizes text targets to the parent Element before container resolution; keep that normalization or the first autocorrect throws and drops the whole RAF batch.

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/editorTextMutationCatchall.test.js` source-checks that the observer config keeps `characterData: true` and the input handler attaches/detaches `textInput`. Live coverage: `tests/e2e/specs/divEditor/dom-only-text-mutation.spec.js` (direct textNode mutation with no input event must persist without the integrity self-heal) — manual, `npm run test:e2e`.
