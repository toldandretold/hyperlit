# The service-worker cache version is DERIVED, never hand-bumped

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**The service-worker cache version is DERIVED, never hand-bumped** → the worker is registered as `/sw.js?v=<App\Support\BuildVersion>` (the published manifest's mtime), so a new build is a new script URL → a new worker → every old `hyperlit-*` cache deleted. Do not reintroduce a literal `CACHE_VERSION` constant: the last manual bump was missed for 41 front-end commits and clients sat wedged on poisoned CacheFirst assets for a month. *Guardrail:* `tests/javascript/architecture/swCacheVersionAuto.test.js`. Details: `docs/deploy.md` §"The three defenses".
