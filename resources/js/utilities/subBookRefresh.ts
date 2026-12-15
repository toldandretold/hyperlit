/**
 * "Is this sub-book being refreshed from the server right now?" — ONE signal (zero-import leaf).
 *
 * Opening a footnote / annotation loads its sub-book from local data at once, then
 * `enrichSubBookFromDB` (hyperlitContainer/subBookLoader.ts) asks the server whether it holds
 * newer data and, if so, REWRITES the sub-book's IndexedDB rows (nodes, highlights) and
 * re-renders it. Anything written locally inside that window is wiped by the rewrite: a
 * highlight made in a just-opened footnote vanished from IndexedDB ("Node data not found",
 * "No highlight data found") and its card came up empty — whenever the server already held an
 * annotation for that footnote. Writers into a sub-book wait for the refresh to land first.
 *
 * Contract: always settles, never rejects, retires itself on settle (the newBookEstablished
 * pattern).
 */
const inFlight = new Map<string, Promise<void>>();

/** Register a refresh of `subBookId` (the enrichment promise). */
export function trackSubBookRefresh(subBookId: string, work: Promise<unknown>): void {
  const settled: Promise<void> = work.then(() => undefined, () => undefined);
  inFlight.set(subBookId, settled);
  void settled.then(() => {
    if (inFlight.get(subBookId) === settled) inFlight.delete(subBookId);
  });
}

export function isSubBookRefreshing(subBookId: string): boolean {
  return inFlight.has(subBookId);
}

/** Resolves when the refresh in flight (if any) has landed, or after `capMs`. */
export async function whenSubBookRefreshed(subBookId: string, capMs = 8000): Promise<void> {
  const p = inFlight.get(subBookId);
  if (!p) return;
  let timer: ReturnType<typeof setTimeout> | undefined;
  await Promise.race([p, new Promise<void>((resolve) => { timer = setTimeout(resolve, capMs); })]);
  if (timer) clearTimeout(timer);
}
