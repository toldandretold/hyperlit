# Interactive components MUST go through ButtonRegistry

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Interactive / UI components** → registered via `ButtonRegistry`, NOT a `@vite` side-effect or a top-level `window.X = new …` (else dead after SPA nav). *Guardrail:* `tests/javascript/architecture/interactiveComponentsRegistry.test.js`. Details: §"Interactive components MUST go through ButtonRegistry".

## Details

Any button / interactive / listener-bearing UI component is initialised by `ButtonRegistry` via `resources/js/components/registerComponents.js` — NOT by a self-instantiating module or a standalone `@vite` side-effect script. `viewManager.js` re-runs `buttonRegistry.initializeAll('reader')` on **every** reader entry (full page load AND in-SPA book open), so registry-managed components survive SPA navigation. Anything loaded only via `reader.blade.php`'s `@vite([...])` runs on full load but is **dead after SPA nav** — that is the class of bug that silently killed the container resize dragger.

**When reviewing or writing a new interactive component, check:**
1. It exports `initX()` / `destroyX()` and is registered in `registerComponents.js` with the right `pages`. For `document`-delegated singletons, make `initX` create-once + reset.
2. It is NOT added to `reader.blade.php`'s `@vite` list and does NOT do `window.X = new SomethingClass()` at module top level.
3. The SPA grand tour actually exercises it — the tour creates footnotes / hypercites (which open containers, mark text, etc.) precisely so these components come alive and can be driven by **real** gestures. A new component should be reachable in that loop.

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/interactiveComponentsRegistry.test.js` fails on a `@vite` component side-effect, a top-level global singleton, or a dropped registration. Live coverage: `tests/e2e/specs/workflows/resize-after-user-nav.spec.js` (real drag) + the grand tour — note e2e is **manual** (`npm run test:e2e` / `npm run verify:full`) and not in CI. A missing precondition must FAIL or be seeded, never silently skip; the run ends with a skip summary (`tests/e2e/reporters/skipSummary.js`) listing every test that didn't run and why — anything there that isn't a deliberate env gap (paid LLM, external API) is a gap to close.
