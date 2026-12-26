# Front-end data layer has a generated map — read it first, keep it fresh

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Front-end data-layer changes** (`indexedDB` / `hyperlights` / `hypercites` / `divEditor` / `editToolbar` / `footnotes` / `citations` / `hyperlitContainer`) → orient via the generated map first (`visualisation/generated/FLOWMAP.generated.md`); new code in TypeScript; `npm run viz:idb` + commit the regenerated `visualisation/generated/`. *Guardrails:* `tests/javascript/visualisation/flowViz.generate.test.js` + `tests/javascript/indexedDB/flowMap.drift.test.js`. Details: §"Front-end data layer has a generated map".

## Details

The front-end **data layer** (`resources/js/indexedDB`, `hyperlights`, `hypercites`, `divEditor`, `editToolbar`, `footnotes`, `citations`, `hyperlitContainer`) is auto-mapped by a generator at `visualisation/js/collect.ts` (TypeScript-AST analysis; run `npm run viz:idb`). See `visualisation/README.md`.

**Orienting before you edit (agents: do this — it's cheaper than tracing imports):**
- Read **`visualisation/generated/FLOWMAP.generated.md`** — a flat table of *every function → its module, the stores it reads/writes, whether it touches the DOM, and the Postgres table it hits*. This tells you what a file does and what else lives in its data neighbourhood.
- Query **`visualisation/generated/flowViz.generated.json`** (the raw graph) for dependencies — e.g. "what writes the `hyperlights` store?", "what is coupled to this file?".
- Do NOT feed the `.html` to an LLM — it's a heavy interactive cytoscape page for *humans*. Use the `.md` / `.json`.
- **Caveats:** covers the data-layer folders plus the ~40 roots listed in `EXTRA_ROOTS` in `visualisation/js/collect.ts` and the API seam (not all of `resources/js`); it's *function-level data flow*, not business logic (what connects to what, not why); and it is only trustworthy because CI byte-checks it — a hand-stale copy would mislead.

**When adding or changing data-layer code, check:**
1. Write it in **TypeScript** (the whole data layer is `.ts`; the generator's analysis and the map depend on it — a stray `.js` still gets scanned but breaks the migration's invariant).
2. You do NOT hand-author graph nodes — the generator **auto-discovers exported functions** in the scanned folders. A brand-new *data-relevant top-level folder* must be added to `EXTRA_ROOTS` (+ `FOLDER_ORDER`/`FCOLOR`) in `collect.ts`; a new `indexedDB/` module must be placed in `resources/js/indexedDB/flowMap.ts` (its drift gate enforces this).
3. After any change to scanned code, run `npm run viz:idb` and **commit the regenerated artifacts** under `visualisation/generated/`.

Guardrails (run in `npm run test:run`, no server): `tests/javascript/visualisation/flowViz.generate.test.js` byte-compares the committed artifacts (a stale map fails CI) + asserts edge-direction invariants; `tests/javascript/indexedDB/flowMap.drift.test.js` fails if an `indexedDB/` module isn't placed in `flowMap.ts`.
