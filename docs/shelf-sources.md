# Shelves that include other shelves

A shelf can include whole other shelves. Their public books join it and stay in step with them, and the books added by hand stay put. The use it was built for (2026-12-13): a topic page like /a/marxism made of /a/marxists-org, the author pages /a/amin and /a/dos-santos, and critiques added by hand. Because an author page is a shelf, "this author belongs here" is just "include their shelf". `/a/marxists-org` itself stays what it is: where copies came from, not what they are about.

## The model

- **`shelf_sources`** — `(shelf_id, source_shelf_id)`: which shelves a shelf includes. Written only by `App\Services\Shelves\ShelfSources`; the app role reads it.
- **`shelf_items.via_shelf`** — the included shelf a row came through; `NULL` means added by hand.

Membership is MATERIALISED into `shelf_items`, so every reader of a shelf (the render, full-text and semantic search, the vault export, cited texts, the archive page's "Authors so far") sees included books with no change of its own. The cost is keeping it current, and there are a dozen writers of `shelf_items` (likes, author pages, the marxists.org and journal importers, harvests, the shelf endpoints). So a row-level trigger does it, `shelf_items_follow_sources` (migration `2026_12_13_000002`):

- **A book added to a shelf** joins every shelf that includes it, if the book is public, with `via_shelf` set to the shelf it came through.
- **A book removed** leaves each shelf that held it through that shelf, unless another included shelf still holds it, in which case the row is handed to that one.
- **Chains** (A includes B includes C) follow naturally, because the trigger's own inserts and deletes fire it again on the next shelf up.
- **A cycle** (A includes B includes A) stops because `ON CONFLICT DO NOTHING` fires no trigger for a row that is already there.
- **`SECURITY DEFINER`**, because the writer's RLS context (a user liking a book) may not be allowed to write the shelf that includes theirs.

What the trigger cannot see is a book changing VISIBILITY. `ShelfSources::sync()` recomputes one shelf set-based; it runs on every include and exclude, and nightly for every shelf (`shelves:sync-sources`, 06:05, after `authors:reconcile`).

**Renders.** `ShelfCacheInvalidator::flush($id)` also flushes every shelf that includes `$id`, walking up `shelf_sources` with a visited set, so a writer that flushes the shelf it changed keeps the including shelves' cached renders honest too.

## Rules

- Only an included shelf's PUBLIC books join, whoever owns it.
- Only the shelf's owner may include shelves; an admin may also do it for a system-owned collection shelf, as `ShelfController::addItem` allows.
- A shelf may include a public shelf, or one of the owner's own private ones. It cannot include itself.
- A shelf whose membership a system writer owns (likes, licence review, author pages: `ShelfKinds::SYSTEM`) can be INCLUDED but cannot include anything.
- A book that came through an included shelf can't be removed from the including shelf by hand: it would come back on the next sync. The endpoint says which shelf it comes from.
- Adding such a book by hand makes it a hand-added one (`via_shelf` cleared), so it stays if that shelf is later excluded.

## Where it is used

- **API** — `GET/POST /api/shelves/{id}/sources` (`{source}`: a shelf uuid, or an /a/ address with or without the host), `DELETE /api/shelves/{id}/sources/{sourceId}`. Named limiter `shelf-sources`. `ShelfSourcesController`.
- **Shelf header** — the "Include other shelves" button (`components/shelves/shelfSourcesButton.ts`, owner's ordinary shelves only). It opens an inline row under the title, like the archive picker, so there is no modal and no focus trap.
- **MCP** — `modify_shelf` actions `include_shelf` / `exclude_shelf` (`source`).
- **Console** — `php artisan shelves:include <shelf> <source>… [--remove]`, both named by /a/ slug or id; `php artisan shelves:sync-sources`.

Building /a/marxism: make a public shelf, give it an archive page (the shelf header's "View as archive"), then `php artisan shelves:include marxism marxists-org amin dos-santos`.

## Not built

Related works by meaning (book vectors, shelf relatedness, a semantic network of an archive) is a separate design discussion.

## Tests

`tests/Feature/Api/ShelfSourcesTest.php` (public only, the trigger following adds and removes, a shared book handed over, chains and a cycle, the refusals, the endpoints, the console) + the include case in `tests/Feature/Mcp/McpAnnotationToolsTest.php` + `tests/javascript/components/shelfSourcesButton.test.js`.
