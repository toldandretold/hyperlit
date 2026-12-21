/**
 * Tablet (iPad-shaped) touch layout — runs ONLY under the `tablet-touch` projects.
 * npm run test:e2e -- --project=tablet-touch --project=tablet-touch-landscape
 *
 * Guards two iPad bugs no other project could see (phones are ≤400px wide, where
 * --content-width is 100% and the scroller already fills the screen; desktop has a mouse wheel):
 *   1. Side margins were dead to touch: the only scroller was a narrow centred column and
 *      html/body are overflow:hidden, so a finger beside the text scrolled nothing.
 *   2. iPadOS WebKit clipped the homepage's position:fixed header card to that narrow scroller
 *      (the card overhangs the column by design), cutting off pills / brain / ×.
 * Fix: under `pointer: coarse`, layout.css makes the wrapper full-width and builds the column
 * with padding. The WebKit paint clip itself is iOS-only (Chromium never clips fixed children),
 * so (2) is asserted by its PRECONDITION: every header control lies inside the scroller's box.
 *
 * REAL touch is required for (1): synthetic TouchEvents don't scroll, so the drag goes through
 * CDP Input.dispatchTouchEvent — the path a finger takes.
 */
import { execSync } from 'node:child_process';
import { resolve } from 'node:path';
import { test, expect } from '../../fixtures/navigation.fixture.js';

// 20 long public paragraphs — overflows any viewport (same fixture as mobile/scrollbar-touch).
const READER_BOOK = 'book_e2e_foreign_single';

test.beforeAll(() => {
  execSync('php artisan e2e:seed-foreign-single', { cwd: resolve(import.meta.dirname, '../../../..'), stdio: 'pipe' });
});

/** One finger dragging UP from (x, y) by `dy` px — a native scroll of whatever is under it. */
async function touchDrag(page, x, y, dy) {
  const cdp = await page.context().newCDPSession(page);
  const send = (type, py) => cdp.send('Input.dispatchTouchEvent', {
    type,
    touchPoints: type === 'touchEnd' ? [] : [{ x, y: py }],
  });
  await send('touchStart', y);
  const steps = 12;
  for (let i = 1; i <= steps; i++) await send('touchMove', y - (dy * i) / steps);
  await send('touchEnd', y - dy);
  await cdp.detach();
}

async function wrapperGeometry(page, selector) {
  return page.evaluate((sel) => {
    const w = document.querySelector(sel);
    const r = w.getBoundingClientRect();
    const cs = getComputedStyle(w);
    return {
      left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width,
      viewport: window.innerWidth,
      padL: parseFloat(cs.paddingLeft), padR: parseFloat(cs.paddingRight),
      scrollTop: w.scrollTop, scrollable: w.scrollHeight > w.clientHeight + 50,
      coarse: matchMedia('(pointer: coarse)').matches,
    };
  }, selector);
}

test.describe('tablet: touch layout', () => {
  test('reader: the scroller fills the screen and a drag in the side margin scrolls the text', async ({ page }) => {
    test.setTimeout(60_000);
    await page.goto(`/${READER_BOOK}`);
    await page.waitForSelector('.chunk[data-chunk-id]', { timeout: 25_000 });
    await page.waitForTimeout(1500);

    const g = await wrapperGeometry(page, '.reader-content-wrapper');
    expect(g.coarse, 'tablet project must emulate a coarse (touch) pointer').toBe(true);
    expect(Math.abs(g.width - g.viewport), 'reader scroller must be full-width on touch').toBeLessThan(2);
    // The column is kept by padding, so there IS a margin to drag in (the old dead zone).
    expect(g.padL, 'the text column should still be centred by padding').toBeGreaterThan(40);
    expect(g.scrollable, `${READER_BOOK} must overflow the viewport`).toBe(true);

    // Column text unchanged: main-content sits inside the padding, not stretched to the edges.
    const main = await page.evaluate(() => document.querySelector('.main-content').getBoundingClientRect().left);
    expect(main).toBeGreaterThan(40);

    // The reader restores the saved reading position, which a previous run may have left at the
    // very end of the book (nothing left to scroll down). Start from the top so the drag has room.
    await page.evaluate(() => { document.querySelector('.reader-content-wrapper').scrollTop = 0; });
    await page.waitForTimeout(300);
    const start = await page.evaluate(() => {
      const w = document.querySelector('.reader-content-wrapper');
      return { top: w.scrollTop, room: w.scrollHeight - w.clientHeight - w.scrollTop };
    });
    expect(start.room, 'the drag needs room below to scroll into').toBeGreaterThan(200);

    await touchDrag(page, 20, Math.round(g.top + (g.bottom - g.top) * 0.6), 300);
    await page.waitForTimeout(600);
    const after = await page.evaluate(() => document.querySelector('.reader-content-wrapper').scrollTop);
    expect(after, 'a finger in the side margin must scroll the reader').toBeGreaterThan(start.top + 50);
  });

  test('home: header controls lie inside the scroller (iPadOS clips fixed children to it), margins scroll', async ({ page }) => {
    test.setTimeout(60_000);
    await page.goto('/');
    await page.waitForLoadState('networkidle');
    await page.waitForSelector('.fixed-header .arranger-button', { timeout: 15_000 });

    const g = await wrapperGeometry(page, '.home-content-wrapper');
    expect(g.coarse).toBe(true);
    expect(Math.abs(g.width - g.viewport), 'home scroller must be full-width on touch').toBeLessThan(2);

    const checkHeader = async (label) => {
      const bad = await page.evaluate(() => {
        const w = document.querySelector('.home-content-wrapper').getBoundingClientRect();
        const ids = [
          '.arranger-button[data-content="most-recent"]',
          '.arranger-button[data-content="most-connected"]',
          '.arranger-button[data-content="most-lit"]',
          '#archivist-brain-button',
          '#homepage-search-input',
          '#top',
        ];
        const out = [];
        for (const sel of ids) {
          const el = document.querySelector(sel);
          if (!el) { out.push(`${sel}: missing`); continue; }
          const r = el.getBoundingClientRect();
          if (r.width === 0) continue; // not rendered in this pose
          if (r.left < w.left - 0.5 || r.right > w.right + 0.5) out.push(`${sel}: [${r.left},${r.right}] outside scroller [${w.left},${w.right}]`);
          const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
          if (!hit || !(hit === el || el.contains(hit))) out.push(`${sel}: centre not hit-testable`);
        }
        return out;
      });
      expect(bad, `${label}: header controls clipped/occluded`).toEqual([]);
    };

    await checkHeader('resting hero');
    // Feed mode docks the card at its widest (+148px overhang) — the pose that was cut off.
    await page.click('.arranger-button[data-content="most-recent"]');
    await page.waitForTimeout(1200);
    await checkHeader('feed mode');

    const before = await page.evaluate(() => document.querySelector('.home-content-wrapper').scrollTop);
    const top = await page.evaluate(() => window.innerHeight * 0.7);
    await touchDrag(page, 20, Math.round(top), 300);
    await page.waitForTimeout(600);
    const after = await page.evaluate(() => document.querySelector('.home-content-wrapper').scrollTop);
    expect(after, 'a finger in the side margin must scroll the feed').toBeGreaterThan(before + 50);
  });
});
