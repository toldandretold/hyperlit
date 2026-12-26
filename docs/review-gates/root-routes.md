# Root routes are book names

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**New root-level route → reserve its first path segment** in `config/reserved-routes.php`, and prefer a PREFIXED namespace (`/maintainer/…`, `/q/…`, `/3d/…`) over a bare word — every literal root segment is a name a book slug or username can never have, because unmatched single-segment URLs resolve to a book. *Guardrail (PHP suite, `php artisan test`):* `tests/Feature/Routing/ReservedRoutesTest.php`. Details: §"Root routes are book names (review gate)".

## Details

Hyperlit's URL space belongs to books: any unmatched single-segment URL falls through to the `/{identifier}` catch-all in `routes/web.php` and is resolved as a book (or a legacy username). So **every literal first path segment the app registers is a word a book slug or username can never have** — a book slugged `maintainer` was silently shadowed and unreachable, which is exactly what happened before `/maintainer` was moved under a prefix.

**Rules:** prefer a PREFIXED namespace (`/maintainer/conversion`, `/maintainer/jobs`, `/q/…`, `/3d/…`, `/u/…`) over a bare root word — a prefix spends ONE word however many pages live under it, and a two-segment route can't collide with the constrained two-segment book routes at all. Then declare the segment in `config/reserved-routes.php`, which is the single source of truth consumed by book-slug validation (`DbLibraryController::setSlug`) and username validation (`AuthController::register`). Never re-introduce a local reserved-word array — the previous one lived inside the slug controller and never learned about `/q`, `/3d`, `/dev` or `/maintainer`.

Guardrail (runs in the PHP suite — `php artisan test`, not vitest): `tests/Feature/Routing/ReservedRoutesTest.php` walks the real route table and fails on any literal first segment missing from the config, naming it in the failure message. Audit for names already taken before the gate existed: `php artisan routes:check-collisions` (read-only; it reports shadowed slugs/usernames but never renames, since renaming breaks live links).
