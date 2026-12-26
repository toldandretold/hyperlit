# Reading position: one accessor, fresh when acting

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Reading position is read ONLY via `scrolling/readingAnchor.ts`** → never hand-parse `scrollPosition_*` storage; `getFreshAnchor()` for anything acting on the CURRENT position (the raw saved value lags by up to 250ms — the audio jump-to-top bug class), `getSavedAnchor()` for restore-flavoured reads. *Guardrail:* `tests/javascript/architecture/scrollPositionAccessor.test.js` (allowlist of writer/nav files). Details: §"Reading position: one accessor, fresh when acting".

## Details

The reading-position system (`lazyLoader/index.ts` `forceSavePosition`) saves the topmost visible node id to `scrollPosition_<bookId>` storage from a 250ms-throttled scroll handler (+ a 5s-debounced server save). That value therefore LAGS the real position — a consumer that reads it and assumes "this is where the user is" is the audio jump-to-top bug class (a stale/absent anchor fell through to "start at the top"; the search toolbar had the same latent bug).

**Rules:** consumers read the anchor ONLY via `resources/js/scrolling/readingAnchor.ts` — `getFreshAnchor(bookId)` when acting on the CURRENT position (start audio here, center search here, place the caret here, bookmark here; it re-runs the detector synchronously so there is no lag), `getSavedAnchor(bookId)` for restore-flavoured reads where "where they last were" is the point. Never hand-parse `scrollPosition_*` storage and never write a second "which node is visible" detector — the one detector lives in `forceSavePosition` (it handles chunked node tags, the straddling-node case, and the container-relative top edge).

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/scrollPositionAccessor.test.js` fails any file outside its allowlist (the writer, restore path, and navigation machinery) that mentions the `scrollPosition` storage key. Live coverage: `tests/e2e/specs/reader/reading-position-save.spec.js` (save semantics + the synchronous fresh save) and `tests/e2e/specs/audio/audio-start-position.spec.js` (audio starts at the current position) — manual, `npm run test:e2e`.
