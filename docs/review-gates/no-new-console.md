# No new raw console.* (ratchet)

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**No NEW raw `console.*`** in `resources/js` → use `log.*` / `verbose.*` from `resources/js/utilities/logger.ts` or delete the log; per-folder counts are a ratchet that may only go down. *Guardrail:* `tests/javascript/architecture/noNewConsole.test.js` (baseline `consoleBaseline.json`). Details: §"No new raw console.* (ratchet)".

## Details

All front-end logging goes through `resources/js/utilities/logger.ts`: `log.*` (init/nav/content/user/error) for always-shown checkpoints — sparingly — and `verbose.*` for flag-gated debugging (`logger.enableVerbose()` in the console). Raw `console.*` bypasses production silencing and the verbose gate, and console spam in hot paths (scroll handlers, IntersectionObserver/MutationObserver callbacks, per-node loops, comparators) has literally hung the tab under verbose mode. Rules: never log — or build log arguments — per event/entry/mutation/iteration (log state *transitions* or per-flush summaries with counts instead); guard expensive argument construction with `isVerboseEnabled()`; `console.error`-style reporting goes through `log.error` (it emits via `console.error`, so e2e error gates still catch it).

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/noNewConsole.test.js` counts raw `console.*` per top-level `resources/js` folder against `consoleBaseline.json` — a ratchet, counts may only go DOWN (the test prints the new number when you remove calls; copy it in). `utilities/logger.ts` and `archive/` are excluded. Runtime companion: the e2e fixture writes a per-run console-frequency report to `tests/e2e/test-results/console-audit/` (merge with `node tests/e2e/scripts/merge-console-audit.mjs`) — use it to find which log sites actually fire and how often.
