# Operator routes are admin-gated by the ROUTE TABLE, and a non-admin workbench is a separate door

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Operator routes are admin-gated by the ROUTE TABLE, and a non-admin workbench is a separate door** → every `/maintainer/*` page carries `admin.page` (404) and every `/api/maintainer/*` + `/api/conversion-tests/*` route carries `auth:sanctum` + `admin`, on the group, never per controller; a new workbench is listed in `config/workbenches.php`. A tool opened to non-admins (today: the shelf owner's hypercite workbench, `/a/{slug}/hypercites` + `/api/shelf-workbench/…`) gets its OWN prefix and gate, checks every id against the caller's scope, and enforces "whose book may this write" at the write (`App\Services\Hypercites\WorkbenchActor`, inside `HyperciteMinter`) — never by loosening a maintainer route. *Guardrails (PHP suite, `php artisan test`):* `tests/Feature/Architecture/MaintainerRoutesAdminOnlyTest.php` + `tests/Feature/Api/MaintainerIndexTest.php` + `tests/Feature/Api/ShelfHyperciteWorkbenchTest.php`; live: `tests/e2e/specs/workflows/shelf-hypercite-workbench.spec.js` (manual, `npm run test:e2e`). Details: `docs/workbenches.md`.
