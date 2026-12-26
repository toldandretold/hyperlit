# A shelf that includes other shelves is MATERIALISED, and one writer owns it

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**A shelf that includes other shelves is MATERIALISED, and one writer owns it** → `shelf_sources` and every `shelf_items` row with a `via_shelf` are written only by `App\Services\Shelves\ShelfSources` and the `shelf_items_follow_sources` trigger (which follows EVERY writer of `shelf_items`, so a new writer needs nothing); only public books propagate; a hand-added row (`via_shelf` NULL) is never touched; a system kind can be included but never includes; `ShelfCacheInvalidator::flush` walks up to the including shelves. *Guardrail (PHP suite, `php artisan test`):* `tests/Feature/Api/ShelfSourcesTest.php`. Details: `docs/shelf-sources.md`.
