# E2EE: no plaintext ever leaves the client for an encrypted book

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**E2EE: no plaintext ever leaves the client for an encrypted book** → any NEW code path that POSTs book content must route through the existing sync seams (or encrypt via `resources/js/e2ee/transform.ts`); a new content-bearing FIELD must be added to its `FIELD_SPECS`; new server write endpoints for user content need an `App\Services\E2ee\EncryptedBookGuard` 422 backstop. *Guardrails:* `tests/javascript/e2ee/noPlaintextLeaves.test.js` + `tests/Feature/E2ee/*`. Details: `docs/e2ee.md`.
