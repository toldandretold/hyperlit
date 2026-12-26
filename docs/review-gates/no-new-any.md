# No new `: any` (ratchet)

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**No NEW `: any`** in the type-tightened folders (`divEditor` / `editToolbar` / `paste` / `components/editButton` / `utilities/idHelpers.ts`) → type it properly; the per-folder count is a ratchet that may only go down. Use the id vocabulary `LineId` / `DataNodeId` / `BookId` (+ `asLineId` / `asDataNodeId` / `isLineId`) from `utilities/idHelpers.ts` at DOM→id boundaries. *Guardrail:* `tests/javascript/architecture/noNewAny.test.js` (baseline `anyBaseline.json`). Details: §"No new `: any` (ratchet)".

## Details

The editor write-path folders (`resources/js/divEditor`, `editToolbar`, `paste`, `components/editButton`) plus the id-vocabulary leaf (`utilities/idHelpers.ts`) have been type-tightened. `: any` disables every downstream check, so a per-folder `: any` **ratchet** keeps the gains: the count may only go DOWN.

**The id vocabulary (use it instead of stringly-typed ids):**
- **`LineId`** — a node's positional id (the DOM `id=""`, a decimal-shaped string like `"100.5"`, = `NodeRecord.startLine`). Branded **string**; brand a raw string with `asLineId()` (validates the numeric shape), guard with `isLineId()`.
- **`DataNodeId`** — a node's stable id (the `data-node-id` attr / PG `node_id`, `${bookId}_${ts}_${rand}` from `generateDataNodeId()`). Branded **string**; brand with `asDataNodeId()`.
- **`BookId`** — a book / sub-book identity (`"latest"`, a numeric id, or `book_<parent>/Fn<id>`). Branded **string**; brand with `asBookId()`, guard with `isBookId()`.
- **`ChunkId`** — a content chunk's id: the `.chunk[data-chunk-id]` group that batches ~100 nodes for lazy loading (`= NodeRecord.chunk_id`). Branded **NUMBER** (decimal-capable via fractional indexing), NOT a string — its canonical form is the numeric record field; the DOM `data-chunk-id` attribute is just its serialization. Brand a raw number with `asChunkId()`, parse a DOM `data-chunk-id` string with `parseChunkId()` (= parseFloat, NEVER parseInt — truncating loses a fractional chunk), guard with `isChunkId()`. Branded-number arithmetic drops the brand (yields plain `number`) — re-brand only when storing back into a `ChunkId` slot. `ChunkId` prevents the `chunk_id = startLine` mixup that `number` alone can't catch (the deleted `updateNodeHighlight` bug).

All live in `resources/js/utilities/idHelpers.ts` (`LineId`/`DataNodeId` defined there; `BookId`/`ChunkId` defined in `indexedDB/types.ts` and re-exported from `idHelpers`). Wrap raw DOM values (`el.id`, `getAttribute('data-node-id')`, `getAttribute('data-chunk-id')`) at the boundary with the `as*`/`parse*` helpers — don't thread bare `string`s/`number`s through id-typed slots.

**When tightening:** type the value properly; if tsc surfaces a null/shape error, fix it (that's the point) — never silence with a fresh `: any` or `as any`. After REMOVING anys, lower the matching number in `tests/javascript/architecture/anyBaseline.json` (the test prints the new count). Raising a baseline is a deliberate, reviewed exception.

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/noNewAny.test.js` fails if any folder's `: any` count exceeds its baseline.
