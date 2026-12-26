# Author identities have ONE writer per table, and never rewrite the printed credit

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Author identities have ONE writer per table, and never rewrite the printed credit** → `authors` is written only by `App\Services\Authors\AuthorRegistry`, `book_authors` only by `AuthorLinker`, an author's `/a/{slug}` shelf only by `App\Services\Shelves\AuthorShelf` (a `ShelfKinds::SYSTEM` kind — no hand curation); the app DB role holds SELECT only on both tables. `library.author` is the credit as printed and is never derived from a link. An author is created from an id only when Wikidata agrees on that same id (`AuthorResolver`); a NAME alone never creates or merges anyone, and names are compared only through `AuthorKey`. *Guardrails (PHP suite, `php artisan test`):* `tests/Feature/Architecture/AuthorSingleWriterTest.php` + `tests/Feature/Api/AuthorIdentitiesTest.php`. Details: `docs/authors.md`.
