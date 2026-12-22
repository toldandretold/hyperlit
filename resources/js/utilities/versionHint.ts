// "How many other editions of this book can I see" — the source panel's
// first-frame answer for its Versions row (a zero-import leaf).
//
// The server sends it as `version_hint` on every library payload (RLS-counted
// per viewer, App\Services\Books\BookVersionsQuery::hint). The IndexedDB copy
// of the record is only rewritten when the server's TIMESTAMP is newer, so a
// cached record can carry an old hint — a new translation doesn't edit the
// original. The reader's per-load freshness check therefore records the hint
// it just read HERE, and the panel prefers it over the stored record's.

import type { VersionHint } from '../indexedDB/types';

const hints = new Map<string, VersionHint | null>();

/** Record the server's answer for a book (freshness check, panel fallbacks). */
export function rememberVersionHint(bookId: string, hint: VersionHint | null | undefined): void {
  if (hint === undefined) return; // an old server / a payload without the field says nothing
  hints.set(String(bookId), hint);
}

/**
 * The freshest hint known for a book: this page-load's server answer first,
 * then whatever the stored record carries. `undefined` = unknown.
 */
export function versionHintFor(bookId: string, record?: { version_hint?: VersionHint | null } | null): VersionHint | null | undefined {
  const id = String(bookId);
  if (hints.has(id)) return hints.get(id) ?? null;

  return record?.version_hint;
}

/** Test seam. */
export function _resetVersionHints(): void {
  hints.clear();
}
