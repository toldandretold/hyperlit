# A book-access gate reads the library row RLS-BLIND and FAILS CLOSED

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**A book-access gate reads the library row RLS-BLIND and FAILS CLOSED** → `App\Services\BookAccess::canAccessBookContent` looks the row up on `pgsql_admin`; under RLS a stranger can't see a private book's row, so an RLS-subject lookup + "no row → allow" made privacy itself the key — every private book's `main-text.md` / `nodes.json` was served whole to anonymous visitors until 2026-12-02. No row = refuse (a sub-book falls back to its parent's row). New file/content routes use this gate, never a hand-rolled `PgLibrary::where(...)` check. *Guardrail (PHP suite, `php artisan test`):* `tests/Feature/Books/PrivateBookFileRoutesTest.php` + `OriginalPdfDownloadTest.php`.
