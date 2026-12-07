/**
 * A container-stack restore the browser has walked away from must not write into the entry it
 * now sits on.
 *
 * Bug (cross-book-hypercite-tour e2e, 2026-12-07): back to book B (an entry with a hypercite
 * container open) → forward to book A, repeated rapidly. Book B's restoreContainerStack was still
 * opening its layer when the URL moved to book A, and syncStackToHistoryState replaceState'd book
 * B's containerStack + `?cs=1` into BOOK A's entry. The next back/forward / close reopened a book-B
 * container over the wrong page, and the stuck #ref-overlay blocked the home button for 30s.
 *
 * Drives the REAL stack.ts writer under a restore scope.
 */
import { describe, it, expect, beforeEach, vi } from 'vitest';

vi.mock('../../../resources/js/app', () => ({ book: 'book_B' }));
vi.mock('../../../resources/js/hyperlitContainer/subBookActions', () => ({
  destroySubBook: vi.fn(),
  restoreSubBookState: vi.fn(),
}));
vi.mock('../../../resources/js/utilities/pendingEditsRegistry', () => ({
  flushPendingEdits: vi.fn(async () => {}),
}));

const stack = await import('../../../resources/js/hyperlitContainer/stack');

const LAYER = { depth: 1, contentMetadata: { bookId: 'book_B', contentTypes: [{ type: 'hypercite' }] } };

beforeEach(() => {
  while (stack.getDepth() > 0) stack.popLayer();
  document.body.setAttribute('data-page', 'reader');
  document.body.innerHTML = '<main class="main-content" id="book_B" data-slug="book_B"></main>';
  history.replaceState({ entry: 'B' }, '', '/book_B#hypercite_b');
});

describe('syncStackToHistoryState under a restore scope', () => {
  it('writes the stack while the URL still names the book the restore began on (positive control)', () => {
    const end = stack.beginStackRestore();
    try {
      stack.pushLayer(LAYER);
      stack.syncStackToHistoryState();
    } finally { end(); }
    expect(history.state.containerStack).toHaveLength(1);
    expect(history.state.containerStackBookId).toBe('book_B');
    expect(location.search).toBe('?cs=1');
  });

  it('does NOT stamp book B\'s stack onto book A\'s entry when the browser moved mid-restore', () => {
    const end = stack.beginStackRestore(); // began on /book_B
    try {
      // The browser forwards to book A while the restore is still awaiting.
      history.pushState({ entry: 'A' }, '', '/book_A#hypercite_a');
      expect(stack.isStackRestoreStale()).toBe(true);
      stack.pushLayer(LAYER);
      stack.syncStackToHistoryState();
    } finally { end(); }
    expect(history.state).toEqual({ entry: 'A' });
    expect(location.pathname + location.search + location.hash).toBe('/book_A#hypercite_a');
  });

  it('a same-book URL change (cascade segment) is not a stale restore', () => {
    const end = stack.beginStackRestore();
    try {
      history.replaceState(history.state, '', '/book_B/Fn123_0001');
      expect(stack.isStackRestoreStale()).toBe(false);
    } finally { end(); }
  });

  it('outside a restore scope the writer is unaffected', () => {
    history.pushState({ entry: 'A' }, '', '/book_A');
    expect(stack.isStackRestoreStale()).toBe(false);
    stack.pushLayer(LAYER);
    stack.syncStackToHistoryState();
    expect(history.state.containerStack).toHaveLength(1);
  });
});
