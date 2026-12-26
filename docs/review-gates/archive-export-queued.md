# A download button never builds its archive in the request

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**A download button never builds its archive in the request** → anything that runs `book:export` or packs a tarball does it in a queued job on `archive-export`, and the request only starts it, reports progress (202) or hands over a finished file (`BookExportBuild`, `LintCasesArchive`). In-request builds outlast Cloudflare's 100s cut: the browser saves the error page as `cases.html` while the server keeps building, once per press — shipped twice (glitch button 2026-11-26, lint-cases buttons 2026-12-09). Size a polled route's throttle for its polling. Never delete the finished file on hand-off: keep it until the page confirms it saved it (or a keep window passes), or one broken transfer costs a full rebuild (lint cases, 2026-12-10). *Guardrail (PHP suite, `php artisan test`):* `tests/Feature/Architecture/NoExportBuildInRequestTest.php`.
