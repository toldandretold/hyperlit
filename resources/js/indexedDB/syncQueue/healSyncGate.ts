/**
 * May a read-mode HEAL be pushed to the server for this book?
 *
 * A heal is content the browser DERIVED, not content anyone wrote: the footnote
 * renumber (`footnotes/FootnoteNumberingService.ts`) and the render heal
 * (`lazyLoader/footnoteSelfHeal.ts`). They run for every reader, so before this
 * gate an anonymous reader of a book whose stored footnote numbers disagreed with
 * the computed ones (about a third of imported books — the importer numbers by
 * definition order, the reader by reference order) queued a node sync the server
 * refused with a 403 on every load. The 403 then sat in historyLog as `failed`,
 * was replayed on every boot, and blocked the replay of every batch behind it.
 * Found through the security event log (`access.book_denied`, op: write).
 *
 * Only heals ask this. An edit session declares `source: 'edit'` and is never
 * gated here: `canUserEditBook` answers `false` on ANY error (and offline when the
 * library record isn't cached), so gating real edits on it would drop an owner's
 * work on a network blip. Skipping a heal's push loses nothing — the local copy
 * keeps the healed content, and the next load derives it again.
 *
 * `permissions.ts` statically imports the indexedDB barrel, so it is loaded
 * dynamically to keep this leaf out of the import cycle.
 */
import type { BookId } from '../types';
import { verbose } from '../../utilities/logger';

const announced = new Set<string>();

export async function mayPushHeal(bookId: BookId | string | null | undefined): Promise<boolean> {
  if (!bookId) return false;
  try {
    const { canUserEditBook } = await import('../../utilities/auth/permissions');
    const allowed = (await canUserEditBook(bookId)) === true;
    if (!allowed && !announced.has(String(bookId))) {
      announced.add(String(bookId));
      verbose.content(
        `Read-mode heal for ${bookId} kept local only: this browser may not edit it`,
        '/indexedDB/syncQueue/healSyncGate.ts',
      );
    }
    return allowed;
  } catch {
    return false;
  }
}

/** Test seam: forget which books were already announced. */
export function __resetHealSyncGateForTests(): void {
  announced.clear();
}
