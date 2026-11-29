import { test, expect } from '../../fixtures/navigation.fixture.js';

/**
 * Multi-tab "Edited in another tab" overlay regression
 * (BroadcastListener.js / saveQueue.js).
 *
 * Three guards:
 *
 *  1. ACCUMULATION — registerBookOpen() runs on every reader init (it is called
 *     from initializePage.js, which fires on each SPA home→reader navigation).
 *     It used to attach a fresh, never-removed 'message' listener to the
 *     singleton 'hyperlit-tab-coordination' BroadcastChannel each time; the fix
 *     attaches it once for the tab's lifetime. (Teeth-checked: with the guard
 *     removed this grows by one per navigation.)
 *
 *  2. CONTROL — a genuine edit from a *different* tab must still raise the
 *     overlay when THIS tab is itself editing that book (both tabs have edits
 *     at risk), so a regression that disables the feature is caught.
 *
 *  3. READ-ONLY GATE — a tab that is merely READING the book must NOT be
 *     blocked (2026-09 stale-gate change): the book is marked stale for edit
 *     (utilities/staleBookGate.ts) and the overlay is deferred to the write
 *     entry points instead.
 *
 *  4. SUPPRESSION — an echo of an edit this tab made itself must NOT raise the
 *     overlay (saveQueue records it in window.__hyperlitLocalEdits before
 *     broadcasting, 10s TTL), so the editor is never blocked mid-keystroke.
 *
 * Behavioural tests open the reader via a FULL page load so the book id is
 * resolvable and registerBookOpen() has armed the guard.
 */

const CHANNEL = 'hyperlit-tab-coordination';
// A real, seeded book the e2e user owns (`php artisan e2e:seed-fixtures`; verify:full seeds it).
// It used to hard-code book_1755338940, which nothing seeds — the reader shell rendered for a
// book that didn't exist and the behavioural tests passed against an empty page.
const SEED_BOOK = process.env.E2E_A11Y_BOOK || 'book_e2e_a11y_fixture';

// Precisely count 'message' listeners attached to the coordination channel,
// independent of the shared listener monitor's lumped bucket. Must run before
// any app script.
async function instrumentCoordinationChannel(page) {
  await page.addInitScript((channelName) => {
    const OrigBC = window.BroadcastChannel;
    window.__coordMsgListeners = 0;
    window.BroadcastChannel = class extends OrigBC {
      constructor(name) {
        super(name);
        this.__hlChannelName = name;
      }
      addEventListener(type, ...rest) {
        if (this.__hlChannelName === channelName && type === 'message') {
          window.__coordMsgListeners++;
        }
        return super.addEventListener(type, ...rest);
      }
      removeEventListener(type, ...rest) {
        if (this.__hlChannelName === channelName && type === 'message') {
          window.__coordMsgListeners--;
        }
        return super.removeEventListener(type, ...rest);
      }
    };
  }, CHANNEL);
}

// Open the reader by clicking the first book on home (SPA path).
async function openReaderSpa(page, spa) {
  await page.goto('/');
  await page.waitForLoadState('networkidle');
  expect(await spa.getStructure(page)).toBe('home');
  await spa.clickFirstBookLink(page);
  await spa.waitForTransition(page);
  expect(await spa.getStructure(page)).toBe('reader');
}

// Open the reader via a FULL page load so initializePage() runs registerBookOpen()
// and the book id is resolvable.
async function openReaderFullLoad(page) {
  await page.goto(`/${SEED_BOOK}`);
  await page.waitForFunction(
    () => document.body.getAttribute('data-page') === 'reader',
    null,
    { timeout: 15000 }
  );
  await page.waitForTimeout(600); // let initializePage() run registerBookOpen()
  // The book must actually have loaded — a missing book still renders the reader shell.
  await expect(page.locator(`.main-content[id="${SEED_BOOK}"] [data-chunk-id]`).first(),
    `${SEED_BOOK} did not render any content (run: php artisan e2e:seed-fixtures)`).toBeAttached({ timeout: 15000 });
}

// Resolve the book id the reader registered with registerBookOpen().
// The reader root carries the id on .main-content#book_… (window.book may be unset).
async function currentBookId(page) {
  return page.evaluate(() =>
    window.book ||
    document.querySelector('.main-content')?.id ||
    document.querySelector('[data-book-id]')?.getAttribute('data-book-id') ||
    null
  );
}

// Post a BOOK_EDITED for the given book, as if from another tab (foreign TAB_ID).
async function postForeignEdit(page, book, tabId = 'pw-foreign-tab') {
  await page.evaluate(
    ({ book, tabId, channel }) => {
      const bc = new BroadcastChannel(channel);
      bc.postMessage({ type: 'BOOK_EDITED', book, tabId });
      bc.close();
    },
    { book, tabId, channel: CHANNEL }
  );
}

test.describe('Coordination-channel overlay (multi-tab warning)', () => {
  test('coordination listener does not accumulate across home→reader cycles', async ({ page, spa }) => {
    await instrumentCoordinationChannel(page);

    // First reader entry registers the coordination listener once.
    await openReaderSpa(page, spa);
    const baseline = await page.evaluate(() => window.__coordMsgListeners || 0);

    // Cycle reader → home → reader several times via the SPA router.
    for (let i = 0; i < 3; i++) {
      await spa.navigateToHome(page);
      await spa.waitForTransition(page);
      expect(await spa.getStructure(page)).toBe('home');

      await spa.clickFirstBookLink(page);
      await spa.waitForTransition(page);
      expect(await spa.getStructure(page)).toBe('reader');
    }

    const after = await page.evaluate(() => window.__coordMsgListeners || 0);

    // With the leak this grew by one per reader entry (~3). The fix keeps it flat.
    expect(
      after - baseline,
      `coordination 'message' listeners grew by ${after - baseline} across 3 reader entries`
    ).toBeLessThanOrEqual(1);
  });

  test('a foreign edit while EDITING this book raises the overlay (control)', async ({ page }) => {
    await openReaderFullLoad(page);
    const book = await currentBookId(page);
    expect(book, 'reader must expose the seeded book id').toBe(SEED_BOOK);

    // Only a tab that is itself editing has edits at risk — put this tab in
    // edit state, exactly the flag BroadcastListener's BOOK_EDITED branch reads.
    await page.evaluate(() => { window.isEditing = true; });

    await postForeignEdit(page, book);

    await expect(page.locator('#stale-tab-overlay')).toBeVisible({ timeout: 4000 });
  });

  test('a foreign edit while merely READING marks the book stale instead of blocking', async ({ page }) => {
    await openReaderFullLoad(page);
    const book = await currentBookId(page);
    expect(book, 'reader must expose the seeded book id').toBe(SEED_BOOK);

    await postForeignEdit(page, book);

    // The reading tab stays usable: no overlay, ever…
    await page.waitForTimeout(1500);
    await expect(page.locator('#stale-tab-overlay')).toHaveCount(0);

    // …but the book is marked stale so the write entry points (edit mode,
    // highlight create/delete) force a refresh before saving from this DOM.
    const staleMarked = await page.evaluate((book) => {
      const root = String(book).split('/')[0];
      return (window.__hyperlitStaleForEdit || {})[root] === true;
    }, book);
    expect(staleMarked, 'staleBookGate must mark the root stale for edit').toBe(true);
  });

  test('an echo of this tab\'s own edit does NOT interrupt the editor', async ({ page }) => {
    await openReaderFullLoad(page);
    const book = await currentBookId(page);
    expect(book, 'reader must expose the seeded book id').toBe(SEED_BOOK);

    // The echo case only has teeth for an EDITING tab — a reading tab never
    // shows the overlay at all since the 2026-09 stale-gate change.
    await page.evaluate(() => { window.isEditing = true; });

    // Simulate the save path having just recorded a local edit for this book,
    // exactly as saveQueue.markBookEditedLocally() does before broadcasting.
    await page.evaluate((book) => {
      const root = String(book).split('/')[0];
      window.__hyperlitLocalEdits = window.__hyperlitLocalEdits || {};
      window.__hyperlitLocalEdits[root] = Date.now();
    }, book);

    // The echo carries a foreign TAB_ID; the local-edit record must still
    // suppress it so the editing tab is never blocked mid-keystroke.
    await postForeignEdit(page, book);

    await page.waitForTimeout(1500);
    await expect(page.locator('#stale-tab-overlay')).toHaveCount(0);
  });
});
