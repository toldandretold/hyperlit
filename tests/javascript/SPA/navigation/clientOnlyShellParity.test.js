/**
 * The client-only back/forward path (BookToBookTransition.reuseShellForClientOnly) reuses the
 * reader shell already in the DOM instead of fetching the server's. Whatever it leaves behind must
 * look like a freshly rendered shell for the NEW book.
 *
 * Two bugs from the cross-book-hypercite-tour e2e (2026-12-07):
 *  1. data-slug came from the LIVE URL. Under a rapid back/forward burst the browser has already
 *     moved to another book when a queued transition reaches this point, so book B's shell was
 *     stamped with book A's slug — domMatchesUrl then reported "same book" and the reconcile never
 *     re-rendered (book B + open container under book A's URL, #ref-overlay blocking clicks).
 *  2. A close only hides #hyperlit-container, and only the fetch path's #page-wrapper swap emptied
 *     it, so the previous book's last card ("See in source text" etc.) rode along, hidden, into
 *     the next book (the tour's stray `subBooks=1`).
 */
import { describe, it, expect, beforeEach, vi } from 'vitest';

let slug = null;
vi.mock('../../../../resources/js/app', () => ({
  setCurrentBook: vi.fn(),
  setCurrentBookSlug: vi.fn((s) => { slug = s; }),
  get bookSlug() { return slug; },
  book: null,
}));
vi.mock('../../../../resources/js/SPA/navigation/ProgressOverlayConductor.js', () => ({ ProgressOverlayConductor: {} }));
vi.mock('../../../../resources/js/SPA/domReadiness', () => ({}));
vi.mock('../../../../resources/js/SPA/viewManager', () => ({ cleanupReaderView: vi.fn(), universalPageInitializer: vi.fn() }));
vi.mock('../../../../resources/js/components/editButton/index', () => ({ resetEditModeState: vi.fn(), enforceEditableState: vi.fn() }));
vi.mock('../../../../resources/js/components/userButton/userButton', () => ({ destroyUserContainer: vi.fn() }));
vi.mock('../../../../resources/js/indexedDB/index', () => ({ updateDatabaseBookId: vi.fn() }));
vi.mock('../../../../resources/js/utilities/operationState', () => ({ setSkipScrollRestoration: vi.fn() }));
vi.mock('../../../../resources/js/components/logoNav/logoNav', () => ({ initializeLogoNav: vi.fn() }));
vi.mock('../../../../resources/js/pageLoad/index', () => ({}));
vi.mock('../../../../resources/js/scrolling/index', () => ({ navigateToInternalId: vi.fn(), resetUserScrollState: vi.fn() }));
vi.mock('../../../../resources/js/lazyLoader/imageDims', () => ({ primeImageDims: vi.fn() }));
vi.mock('../../../../resources/js/e2ee/registry', () => ({ rootBookId: (b) => b }));

const { BookToBookTransition } = await import('../../../../resources/js/SPA/navigation/pathways/BookToBookTransition');

const CARD = '<div class="hypercite-citation-section"><a class="see-in-source-btn" data-book-id="book_A" href="/book_A#hypercite_x">See in source text</a></div>';

beforeEach(() => {
  slug = null;
  document.body.innerHTML = `
    <main id="book_A" class="main-content" data-slug="book_A"><div class="chunk">old</div></main>
    <div id="hyperlit-container" class="container-panel hidden"><div class="scroller">${CARD}</div></div>`;
});

describe('reuseShellForClientOnly leaves a fresh shell for the new book', () => {
  it('empties the closed hyperlit container (no previous-book card left behind)', () => {
    history.replaceState(null, '', '/book_B');
    BookToBookTransition.reuseShellForClientOnly('book_B', 'https://hyperlit.test/book_B');
    expect(document.querySelector('#hyperlit-container .scroller').innerHTML).toBe('');
    expect(document.querySelectorAll('[data-book-id]')).toHaveLength(0);
  });

  it('never empties a container that is still OPEN', () => {
    document.getElementById('hyperlit-container').classList.replace('hidden', 'open');
    history.replaceState(null, '', '/book_B');
    BookToBookTransition.reuseShellForClientOnly('book_B', 'https://hyperlit.test/book_B');
    expect(document.querySelector('#hyperlit-container .scroller').innerHTML).toBe(CARD);
  });

  it('takes data-slug from the nav\'s target URL, not a live URL that has moved on', () => {
    // The browser already forwarded to book A; this queued transition is for book B.
    history.replaceState(null, '', '/book_A#hypercite_a');
    BookToBookTransition.reuseShellForClientOnly('book_B', 'https://hyperlit.test/book_B#hypercite_b');
    const main = document.querySelector('.main-content');
    expect(main.id).toBe('book_B');
    expect(main.getAttribute('data-slug')).toBe('book_B');
    expect(slug).toBe('book_B');
  });

  it('a vanity slug in the target URL is kept (positive control)', () => {
    history.replaceState(null, '', '/welcome');
    BookToBookTransition.reuseShellForClientOnly('book_123', 'https://hyperlit.test/welcome');
    expect(document.querySelector('.main-content').getAttribute('data-slug')).toBe('welcome');
  });
});

/**
 * 3. The stale transition then wrote the URL: updateUrlWithStatePreservation replaceState'd the
 *    entry the browser had moved ON to (book A's forward entry) into book B's URL. URL and DOM then
 *    agreed (both B), the queued reconcile found nothing to fix, and book A's entry was gone.
 */
describe('updateUrlWithStatePreservation on a popstate the browser has moved on from', () => {
  it('leaves the current (newer) entry untouched', () => {
    history.replaceState({ entry: 'A' }, '', '/book_A#hypercite_a');
    BookToBookTransition.updateUrlWithStatePreservation('book_B', '#hypercite_b', true, 'https://hyperlit.test/book_B?cs=1#hypercite_b');
    expect(location.pathname + location.hash).toBe('/book_A#hypercite_a');
    expect(history.state).toEqual({ entry: 'A' });
  });

  it('still normalises its OWN entry (positive control)', () => {
    slug = 'book_B';
    history.replaceState({ entry: 'B', containerStack: [{}] }, '', '/book_B?cs=1#hypercite_b');
    BookToBookTransition.updateUrlWithStatePreservation('book_B', '#hypercite_b', true, 'https://hyperlit.test/book_B?cs=1#hypercite_b');
    expect(location.pathname + location.hash).toBe('/book_B#hypercite_b');
    expect(history.state.containerStack).toHaveLength(1); // popstate preserves the entry's state
  });
});
