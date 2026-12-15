// /mega/{book} — the multi-column reader, driven with real gestures:
//
//   the connections rail lists the WHOLE book (from IndexedDB, not just rendered chunks) and
//   bands rendered anchors to their cards · the rail scrolls independently and only follows the
//   TEXT scroll (the /q/ rule) · a footnote card expands to the real sub-book and edits in place
//   with the container's pencil — and the edit reaches Postgres · highlighting inside a footnote
//   card opens a NESTED rail column in edit mode, saved against the footnote's sub-book; a
//   footnote written into that note opens a THIRD column without waiting on the server (sync
//   held 3s) and both writes still reach Postgres, its band is drawn, and the rail scrolls
//   sideways rather than narrowing the text; ✕ closes it · a highlight card has the container's
//   computed styles and a working delete · a hypercite in the TEXT (↗ or underline) opens its
//   card first — the container's content, every citer listed, every card under an overlapped
//   underline — and only the card's link opens another book · two connected books: either end
//   lights the band and never opens a third column; a poly passage pairs with the open citer ·
//   every hypercite between side-by-side books is banded both ways (overlapped underlines too) ·
//   a book already open anywhere is scrolled, never opened twice; ?open= restores · the opened
//   book gets a cross-column band, ✕ restores the rails · the page wears the framed reader's theme · panels drag-resize and the
//   width persists.
//
// Every test also records SPEED into tests/e2e/test-results/mega-reader-perf.json (timings,
// long tasks while scrolling) and asserts generous budgets — loose enough not to flake on a dev
// server, tight enough to catch a regression back to the slow builds this suite was written
// against. Numbers to compare across runs are printed at the end.
//
// Fixture: `php artisan e2e:seed-mega-reader` (beforeAll, idempotent, resets prior runs).
// Server rules: tests/Feature/MegaReader/*. Unit rules: tests/javascript/megaReader/*.
//
// Manual suite (npm run test:e2e) — not CI.

import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { readSubBookData, readAnnotations } from '../../helpers/backendRead.js';

const APP_ROOT = resolve(import.meta.dirname, '../../../..');
const PERF_FILE = resolve(import.meta.dirname, '../../test-results/mega-reader-perf.json');
const BOOK_A = 'book_e2e_mega_a';
const BOOK_B = 'book_e2e_mega_b';
const HYPERCITE = 'hypercite_e2emega';
const HYPERCITE_POLY = 'hypercite_e2emegapoly';
const BOOK_C = 'book_e2e_mega_c';
const HYPERCITE_OVER = 'hypercite_e2emegaover';
const HYPERCITE_BACK = 'hypercite_e2emegaback';
const HYPERCITE_WIDE = 'hypercite_e2emegawide';
const DEEP_CITATION_REF = 'Ref1790000000001_e2ed';
const FN_CITATION_REF = 'Ref1790000000002_e2ef';
const NOTE_FN_CITATION_REF = 'Ref1790000000003_e2eg';
// One work cited FOUR times in A's text: paragraphs 11, 13 (twice), 17 (SeedE2eMegaReader).
const REPEAT_CITATION_REF = 'Ref1790000000004_e2er';
const HYPERCITE_NARROW = 'hypercite_e2emeganarrow';
const HYPERCITE_DEEP = 'hypercite_e2emegadeep';
const HYPERCITE_FN = 'hypercite_e2emegafn';
// Mirrors SeedE2eMegaReader: a footnote on every paragraph divisible by 2 or 3 (lines 2..1100).
const FOOTNOTES = 733;

// Budgets (ms). Generous for a Vite dev server; see the perf report for the real numbers.
const BUDGET = {
  railMounted: 15000,
  wholeBookListed: 20000,
  expandCard: 2500,
  enterEdit: 2000,
  exitEditSaved: 8000,
  nestedOpen: 6000,
  // A footnote inserted in a nested note — with the server held 3s, so a wait on it fails.
  nestedFootnote: 1500,
  // Long tasks (main-thread blocks >50ms) accumulated while scrolling for ~2s.
  scrollLongTaskTotal: 600,
};

test.describe.configure({ mode: 'serial', timeout: 180000 });
test.use({ viewport: { width: 1700, height: 1000 }, serviceWorkers: 'block' });

test.beforeAll(() => {
  execSync('php artisan e2e:seed-mega-reader', { cwd: APP_ROOT, stdio: 'pipe' });
});
// The reader restores the server-saved reading position on load (and holds it while the book
// settles), so a test that scrolled would start the next one mid-book. Forget positions before
// each test AND never save one: a closing page's unload save can land after the reset. Nothing
// here tests reading positions (tests/e2e/specs/reader/reading-position-save.spec.js does).
test.beforeEach(async ({ page }) => {
  execSync('php artisan e2e:seed-mega-reader --positions-only', { cwd: APP_ROOT, stdio: 'pipe' });
  await page.route(/\/reading-position(\?|$)/, (route) => (route.request().method() === 'POST'
    ? route.fulfill({ status: 200, contentType: 'application/json', body: '{"success":true}' })
    : route.continue()));
});

// ── perf report ──────────────────────────────────────────────

const perf = {};
function record(name, ms) {
  perf[name] = Math.round(ms);
  test.info().annotations.push({ type: 'perf', description: `${name}: ${Math.round(ms)}ms` });
}
test.afterAll(() => {
  mkdirSync(resolve(PERF_FILE, '..'), { recursive: true });
  let history = [];
  try { history = JSON.parse(readFileSync(PERF_FILE, 'utf8')); } catch { history = []; }
  history.push({ at: new Date().toISOString(), ...perf });
  writeFileSync(PERF_FILE, JSON.stringify(history.slice(-20), null, 2));
  // eslint-disable-next-line no-console
  console.log('\n[mega-reader perf]', JSON.stringify(perf, null, 2));
});

// ── helpers ──────────────────────────────────────────────────

/**
 * Open /mega/{book}; returns { frame, t0 } once the framed reader's rail exists AND the reader's
 * loading overlay has gone. The overlay (#initial-navigation-overlay) covers the whole frame —
 * the rail included — until the reader settles, and a wheel landing on it is (rightly) handed to
 * the text by the wheel forwarder: gesture before that and you are testing the overlay.
 */
async function openMega(page, book = BOOK_A) {
  const t0 = Date.now();
  await page.goto(`/mega/${book}`, { waitUntil: 'domcontentloaded' });
  let frame = null;
  await expect(async () => {
    frame = page.frames().find((f) => f.parentFrame() && f.url().includes(`/${book}`));
    expect(frame, 'book frame').toBeTruthy();
    expect(await frame.locator('#mega-rail').count()).toBe(1);
  }).toPass({ timeout: BUDGET.railMounted });
  await expect.poll(() => frame.evaluate(() => {
    const o = document.getElementById('initial-navigation-overlay');
    if (!o) return true;
    const cs = getComputedStyle(o);
    return cs.display === 'none' || cs.visibility === 'hidden' || cs.opacity === '0';
  }), { timeout: BUDGET.railMounted, message: 'the reader finished loading' }).toBe(true);
  if (!perf.readerReady) perf.readerReady = Date.now() - t0;
  return { frame, t0 };
}

const cardCount = (frame, kind) => frame.locator(`.mega-rail-col[data-level="0"] .mega-card.mega-kind-${kind}`).count();

/** Install a long-task recorder in a frame; returns a reader for the total/max since install. */
async function trackLongTasks(frame) {
  await frame.evaluate(() => {
    window.__megaLongTasks = [];
    try {
      new PerformanceObserver((list) => {
        for (const e of list.getEntries()) window.__megaLongTasks.push(e.duration);
      }).observe({ type: 'longtask', buffered: false });
    } catch { /* unsupported */ }
  });
  return async () => frame.evaluate(() => {
    const d = window.__megaLongTasks || [];
    window.__megaLongTasks = [];
    return { total: d.reduce((a, b) => a + b, 0), max: d.length ? Math.max(...d) : 0, count: d.length };
  });
}

async function wheelOver(page, frame, selector, deltaY, times) {
  const box = await frame.locator(selector).first().boundingBox();
  const x = box.x + box.width / 2;
  const y = box.y + Math.min(box.height / 2, 400);
  await page.mouse.move(x, y);
  for (let i = 0; i < times; i++) {
    await page.mouse.wheel(0, deltaY);
    await page.waitForTimeout(60);
  }
}

/** Select [start,end) of the first text in `selector` (inside the frame) and fire mouseup. */
async function selectIn(frame, selector, start, end) {
  await frame.evaluate(([sel, s, e]) => {
    const root = document.querySelector(sel);
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    let t = walker.nextNode();
    while (t && t.data.trim().length < e) t = walker.nextNode();
    const r = document.createRange();
    r.setStart(t, s);
    r.setEnd(t, e);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(r);
    document.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
  }, [selector, start, end]);
}

/** Put the caret at the end of the first node inside `selector` (inside the frame). */
async function placeCaretAtEnd(frame, selector) {
  await frame.evaluate((sel) => {
    const root = document.querySelector(sel);
    const p = root.querySelector('[data-node-id]') || root;
    const r = document.createRange();
    r.selectNodeContents(p);
    r.collapse(false);
    const s = window.getSelection();
    s.removeAllRanges();
    s.addRange(r);
  }, selector);
}

/**
 * A hypercite in the TEXT opens its card first (the container's content — every citer listed)
 * and nothing opens yet; the card's own link then opens the other book. Returns that card.
 */
async function viaCard(page, frame, anchor, linkSel) {
  const before = await page.locator('.mega-col').count();
  await anchor.click();
  const card = frame.locator('.mega-card.is-expanded.is-pinned');
  await expect(card).toBeVisible({ timeout: 10000 });
  await expect(card.locator(linkSel).first()).toBeVisible({ timeout: 10000 });
  expect(await page.locator('.mega-col').count(), 'a text click opens the card, not a column').toBe(before);
  await card.locator(linkSel).first().click();
  return card;
}

// ── tests ────────────────────────────────────────────────────

test('the rail lists the whole book and bands what is on screen', async ({ page }) => {
  const { frame, t0 } = await openMega(page);
  record('railMounted', Date.now() - t0);
  const loadTasks = await trackLongTasks(frame);

  // Every footnote of the book — far more than the first rendered chunk holds.
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  record('wholeBookListed', Date.now() - t0);
  expect(await cardCount(frame, 'highlight')).toBe(5);
  await page.waitForTimeout(1500); // let the background download + re-list settle
  const load = await loadTasks();
  record('loadLongTaskTotal', load.total);
  record('loadLongTaskMax', load.max);

  // How far the rail trails the text (User Timing marks from the reader + megaReader/rail.ts).
  const marks = await frame.evaluate(() => {
    const at = (n) => { const e = performance.getEntriesByName(n); return e.length ? e[e.length - 1].startTime : null; };
    const first = (n) => { const e = performance.getEntriesByName(n); return e.length ? e[0].startTime : null; };
    return {
      text: first('hyperlit:feed:first-chunk-rendered'),
      cards: first('mega:cards-first:L0'),
      listed: at('mega:records-end:L0'),
    };
  });
  if (marks.text !== null && marks.cards !== null) {
    record('railLagAfterText', marks.cards - marks.text);
    expect(marks.cards - marks.text, 'cards appear right after the text').toBeLessThan(500);
  }
  if (marks.text !== null && marks.listed !== null) record('wholeListLagAfterText', marks.listed - marks.text);

  // Footnotes are numbered and in reading order.
  const labels = await frame.locator('.mega-rail-col[data-level="0"] .mega-card.mega-kind-footnote .mega-card-kind').allTextContents();
  expect(labels.slice(0, 3)).toEqual(['Footnote 1', 'Footnote 2', 'Footnote 3']);

  // Bands for the anchors on screen.
  await expect.poll(() => frame.locator('.mega-rail-bands path.mega-link-band').count()).toBeGreaterThan(0);
  // The container never opened.
  expect(await frame.locator('#hyperlit-container.open').count()).toBe(0);
});

test('cards are in TEXT order, within a paragraph too (not grouped by kind)', async ({ page }) => {
  const { frame } = await openMega(page);
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  // Paragraph 2: a highlight starts just before footnote 1's marker. Sorted by key ("fn:" < "hl:")
  // the footnote's card came first and the bands crossed.
  const out = await frame.evaluate(() => {
    const cards = [...document.querySelectorAll('.mega-rail-col[data-level="0"] .mega-rail-cards .mega-card')];
    const index = new Map(cards.map((c, i) => [c.dataset.megaKey, i]));
    const keysOf = (el) => el.tagName === 'SUP' ? [`fn:${el.id || el.getAttribute('fn-count-id')}`]
      : el.tagName === 'MARK' ? [...el.classList].filter((c) => c.startsWith('HL_') && c !== 'HL_overlap').map((c) => `hl:${c}`)
      : el.tagName === 'U' ? (el.getAttribute('data-overlapping') || el.id).split(',').map((x) => `hc:${x.trim()}`)
      : el.tagName === 'A' && (el.getAttribute('href') || '').includes('#hypercite_') ? [`hcc:${el.getAttribute('href')}`] : [];
    // Each card at its annotation's FIRST rendered element, in document order.
    const firstEl = new Map();
    for (const el of document.querySelectorAll('.main-content sup[fn-count-id], .main-content mark[class*="HL_"], .main-content u[id^="hypercite_"], .main-content a[href*="#hypercite_"]')) {
      for (const k of keysOf(el)) if (index.has(k) && !firstEl.has(k)) firstEl.set(k, el);
    }
    const seq = [...firstEl.entries()];
    const bad = [];
    for (let i = 1; i < seq.length; i++) {
      const [kPrev, ePrev] = seq[i - 1];
      const [k, e] = seq[i];
      if (e === ePrev) continue; // same element (overlap): either order
      if (index.get(k) < index.get(kPrev)) bad.push(`${k} (card ${index.get(k)}) before ${kPrev} (card ${index.get(kPrev)})`);
    }
    const fn1 = [...document.querySelectorAll('[id="2"] sup[fn-count-id]')][0];
    return { checked: seq.length, bad: bad.slice(0, 5), hlFirst: index.get('hl:HL_e2emega_overfn') < index.get(`fn:${fn1.id || fn1.getAttribute('fn-count-id')}`) };
  });
  expect(out.checked, 'rendered annotations were compared').toBeGreaterThan(20);
  expect(out.hlFirst, "paragraph 2's highlight (starting before footnote 1's marker) is listed before footnote 1").toBe(true);
  expect(out.bad, 'cards out of text order').toEqual([]);
});

test('the rail scrolls on its own and only follows a TEXT scroll', async ({ page }) => {
  const { frame } = await openMega(page);
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  const longTasks = await trackLongTasks(frame);

  const railTop = () => frame.evaluate(() => document.querySelector('.mega-rail-col[data-level="0"] .mega-rail-cards').scrollTop);
  const textTop = () => frame.evaluate(() => document.querySelector('.reader-content-wrapper').scrollTop);

  await wheelOver(page, frame, '.mega-rail-col[data-level="0"] .mega-rail-cards', 400, 10);

  await page.waitForTimeout(300);
  const taken = await railTop();
  expect(taken).toBeGreaterThan(1000);
  expect(await textTop()).toBe(0);
  const railScroll = await longTasks();
  record('railScrollLongTaskTotal', railScroll.total);

  // Nothing moves it back on its own.
  await page.waitForTimeout(2500);
  expect(await railTop()).toBe(taken);

  // A text scroll takes it back.
  await wheelOver(page, frame, '.main-content', 500, 6);
  await page.waitForTimeout(600);
  expect(await textTop()).toBeGreaterThan(1000);
  const textScroll = await longTasks();
  record('textScrollLongTaskTotal', textScroll.total);
  record('textScrollLongTaskMax', textScroll.max);
  expect(await railTop()).not.toBe(taken);

  // The text is mapped onto the cards continuously: at the rail's top line, the annotation just
  // above it (A) and just below it (B) in the text have their cards either side of that line too.
  const straddle = () => frame.evaluate(() => {
    const cards = document.querySelector('.mega-rail-col[data-level="0"] .mega-rail-cards');
    const tb = document.querySelector('.reader-content-wrapper').getBoundingClientRect();
    const cb = cards.getBoundingClientRect();
    const top = Math.max(tb.top, cb.top);
    const bottom = Math.min(tb.bottom, cb.bottom);
    // The reading line: 40% down the screen both share.
    const ref = top + (bottom - top) * 0.4;
    const cardOf = (el) => {
      const keys = el.tagName === 'SUP' ? [`fn:${el.id || el.getAttribute('fn-count-id')}`]
        : el.tagName === 'MARK' ? [...el.classList].filter((c) => c.startsWith('HL_') && c !== 'HL_overlap').map((c) => `hl:${c}`)
        : el.tagName === 'U' ? [`hc:${el.id}`] : [`hcc:${el.getAttribute('href')}`];
      return keys.map((k) => cards.querySelector(`.mega-card[data-mega-key="${CSS.escape(k)}"]`)).find(Boolean);
    };
    let a = null; let b = null;
    const seen = new Set();
    // Annotations starting in the middle of the screen (25–65%, around the reading line): their cards
    // must be on screen in the rail too, not pushed off it.
    const middle = [];
    for (const el of document.querySelectorAll('.main-content sup[fn-count-id], .main-content mark[class*="HL_"], .main-content u[id^="hypercite_"], .main-content a[href*="#hypercite_"]')) {
      const card = cardOf(el);
      if (!card || seen.has(card)) continue;
      seen.add(card);
      const t = el.getBoundingClientRect().top;
      if (t > top + (bottom - top) * 0.25 && t < top + (bottom - top) * 0.65) middle.push(card);
      if (t <= ref) a = card;
      else if (!b) b = card;
    }
    if (!a || !b) return null;
    const offRail = middle.filter((c) => { const r = c.getBoundingClientRect(); return r.bottom <= cb.top || r.top >= cb.bottom; }).length;
    return { aCard: a.getBoundingClientRect().top - ref, bCard: b.getBoundingClientRect().top - ref, offRail, middle: middle.length };
  });
  await expect.poll(async () => {
    const st = await straddle();
    return !!st && st.aCard <= 2 && st.bCard >= -2;
  }, { message: 'the reading line sits between the cards of the annotations either side of it in the text' }).toBe(true);
  const settled = await straddle();
  expect(settled.middle, 'annotations sit in the middle of the screen (else the next check proves nothing)').toBeGreaterThan(0);
  expect(settled.offRail, `cards of annotations in the middle of the screen are on screen in the rail (${settled.middle} there)`).toBe(0);

  // And it never goes BACK: scrolling the text up, the rail only ever moves up (it used to drift
  // down with the text and jump up at every lead change — "doesn't know where to settle").
  await frame.evaluate(() => {
    const cards = document.querySelector('.mega-rail-col[data-level="0"] .mega-rail-cards');
    window.__railTops = [];
    window.__railRec = () => { window.__railTops.push(cards.scrollTop); };
    cards.addEventListener('scroll', window.__railRec, { passive: true });
  });
  const textBefore = await textTop();
  // Over the wrapper (it stays on screen; .main-content's middle is 3000px above it by now).
  await wheelOver(page, frame, '.reader-content-wrapper', -60, 30);
  await page.waitForTimeout(500);
  expect(await textTop(), 'the text scrolled up').toBeLessThan(textBefore - 1000);
  const tops = await frame.evaluate(() => {
    document.querySelector('.mega-rail-col[data-level="0"] .mega-rail-cards').removeEventListener('scroll', window.__railRec);
    return window.__railTops;
  });
  expect(tops.length, 'the rail followed the upward text scroll').toBeGreaterThan(3);
  const reversals = tops.filter((t, i) => i > 0 && t > tops[i - 1] + 1).length;
  expect(reversals, `the rail moved DOWN while the text scrolled up (${JSON.stringify(tops.slice(0, 60))})`).toBe(0);

  expect(railScroll.total, 'long tasks while scrolling the rail').toBeLessThan(BUDGET.scrollLongTaskTotal);
  expect(textScroll.total, 'long tasks while scrolling the text').toBeLessThan(BUDGET.scrollLongTaskTotal);
});

/** Footnote id for footnote number n of book A (the seeder's numbering). */
const fnIdOf = (n) => `Fn${String(1790000000000 + n).padStart(13, '0')}_e2e${String(n).padStart(4, '0')}`;

/**
 * How far (px) the card for `key` sits from its anchor in the text, and whether the card is on
 * screen. `anchorSel` finds the anchor; `colLevel` the card's rail column.
 */
const alignment = (frame, key, anchorSel, colLevel = 0) => frame.evaluate(([k, sel, lvl]) => {
  const card = [...document.querySelectorAll(`.mega-rail-col[data-level="${lvl}"] .mega-card`)].find((c) => c.dataset.megaKey === k);
  const anchor = document.querySelector(sel);
  if (!card || !anchor) return { off: null, onScreen: false };
  const c = card.getBoundingClientRect();
  const a = (anchor.getClientRects()[0] || anchor.getBoundingClientRect());
  return { off: Math.round(Math.abs(a.top - c.top)), onScreen: c.top >= 0 && c.top < innerHeight - 20 };
}, [key, anchorSel, colLevel]);

test('clicking a card brings its place in the text level with it, and the card stays put', async ({ page }) => {
  const { frame } = await openMega(page);
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  const settled = async (key, anchorSel, lvl = 0) => {
    await expect.poll(async () => {
      const r = await alignment(frame, key, anchorSel, lvl);
      return r.onScreen && r.off !== null && r.off <= 12 ? 'level' : JSON.stringify(r);
    }, { timeout: 10000, message: `${key} level with its anchor` }).toBe('level');
    // ...and it STAYS level: the rail does not "follow" the scroll the click itself caused.
    await page.waitForTimeout(1200);
    const r = await alignment(frame, key, anchorSel, lvl);
    expect(r.onScreen && r.off <= 12, `${key} still level after settling: ${JSON.stringify(r)}`).toBe(true);
  };

  // A footnote a few screens down: its head expands it, and the text comes to it.
  const fn12 = fnIdOf(12);
  await frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="fn:${fn12}"] .mega-card-head`).click();
  await settled(`fn:${fn12}`, `.main-content sup#${fn12}`);

  // The very next card clicks straight away (nothing moved under the pointer): a highlight.
  await frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_3"] .mega-card-head').click();
  await settled('hl:HL_e2emega_3', '.main-content mark.HL_e2emega_3');

  // A footnote whose place hasn't been rendered yet (the list is the whole book): navigated to.
  const fn400 = fnIdOf(400);
  const far = frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="fn:${fn400}"]`);
  await far.scrollIntoViewIfNeeded();
  await far.locator('.mega-card-head').click();
  await settled(`fn:${fn400}`, `.main-content sup#${fn400}`);

  // Nested: a footnote in a highlight's note — its column's card brings the NOTE level with it.
  await frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_1"] .mega-card-head').click();
  const note = frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_3"]');
  await note.locator('.mega-card-head').click();
  await note.locator('.mega-card-head').click();
  await expect(note.locator('sup[fn-count-id]')).toBeVisible({ timeout: 10000 });
  await note.locator('sup[fn-count-id]').click();
  const nested = frame.locator('.mega-rail-col[data-level="1"] .mega-card.mega-kind-footnote').first();
  await expect(nested).toBeVisible({ timeout: 10000 });
  const nestedKey = await nested.getAttribute('data-mega-key');
  await nested.locator('.mega-card-head').click(); // collapse
  await nested.locator('.mega-card-head').click(); // expand → align
  await settled(nestedKey, `.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_3"] sup[fn-count-id]`, 1);
});

test('a sideways swipe over any rail column — three deep included — scrolls the row of columns', async ({ page }) => {
  await page.setViewportSize({ width: 1500, height: 950 });
  const { frame } = await openMega(page);
  // book → highlight → the footnote in its note → the citation in that footnote: three columns.
  const hl = frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_3"]');
  await hl.locator('.mega-card-head').click();
  await hl.locator('sup[fn-count-id]').click();
  await openCitation(page, frame, 1, NOTE_FN_CITATION_REF, 'The Great Transformation');
  const row = () => page.evaluate(() => { const c = document.getElementById('mega-columns'); return { left: Math.round(c.scrollLeft), max: c.scrollWidth - c.clientWidth }; });
  await expect.poll(async () => (await row()).max, { message: 'the row overflows sideways' }).toBeGreaterThan(200);
  for (const lvl of [2, 1, 0]) {
    await page.evaluate(() => { const c = document.getElementById('mega-columns'); c.scrollLeft = c.scrollWidth; });
    await page.waitForTimeout(300);
    const box = await frame.locator(`.mega-rail-col[data-level="${lvl}"] .mega-rail-cards`).boundingBox();
    const start = (await row()).left;
    await page.mouse.move(Math.min(box.x + box.width / 2, 1480), box.y + 150);
    for (let i = 0; i < 4; i++) { await page.mouse.wheel(-80, 0); await page.waitForTimeout(30); }
    await expect.poll(async () => start - (await row()).left, { timeout: 3000, message: `swipe over level ${lvl} moves the row` }).toBeGreaterThan(200);
    // ...and nothing pulls it back.
    const moved = (await row()).left;
    await page.waitForTimeout(1200);
    expect(Math.abs((await row()).left - moved), `level ${lvl}: the row stays where the swipe left it`).toBeLessThan(5);
  }
});

test('one click on a spot carrying several annotations opens and lights every one of them', async ({ page }) => {
  const { frame } = await openMega(page);
  const card = (key) => frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="${key}"]`);
  const litBands = () => frame.locator('.mega-rail-bands path.mega-link-band.is-active').count();

  // Overlapping highlights: "Paragraph" on line 3 is under HL_e2emega_1 AND HL_e2emega_over.
  await frame.locator('[id="3"] mark.HL_e2emega_over.HL_e2emega_1').first().click();
  for (const key of ['hl:HL_e2emega_1', 'hl:HL_e2emega_over']) {
    await expect(card(key), key).toHaveClass(/is-expanded/, { timeout: 10000 });
    await expect(card(key), key).toHaveClass(/is-pinned/);
  }
  await expect.poll(litBands, { message: 'both bands lit' }).toBeGreaterThanOrEqual(2);
  // No "Hyperlights" heading: every card here is one annotation, already labelled.
  await expect(card('hl:HL_e2emega_1').locator('.highlights-section > h1')).toBeHidden();

  // A footnote marker inside a highlight: the footnote AND the highlight.
  await frame.locator(`sup#${fnIdOf(1)}`).click();
  for (const key of [`fn:${fnIdOf(1)}`, 'hl:HL_e2emega_overfn']) {
    await expect(card(key), key).toHaveClass(/is-expanded/, { timeout: 10000 });
    await expect(card(key), key).toHaveClass(/is-pinned/);
  }
  // ...and the previous spot's cards are no longer the lit ones.
  await expect(card('hl:HL_e2emega_over')).not.toHaveClass(/is-pinned/);
});

test('a footnote card edits in place with the pencil and the edit reaches Postgres', async ({ page }) => {
  const { frame } = await openMega(page);
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  const card = frame.locator('.mega-rail-col[data-level="0"] .mega-card.mega-kind-footnote').first();
  const key = await card.getAttribute('data-mega-key');
  const fnId = key.replace(/^fn:/, '');

  let t = Date.now();
  await card.locator('.mega-card-head').click();
  await expect(card.locator('.sub-book-content[data-book-id]')).toBeVisible();
  record('expandCard', Date.now() - t);
  expect(Date.now() - t).toBeLessThan(BUDGET.expandCard + 1000);

  const pencil = card.locator('.hyperlit-edit-btn');
  await expect(pencil).toBeVisible();

  t = Date.now();
  await pencil.click();
  await expect(card.locator('.sub-book-content[contenteditable="true"]')).toBeVisible();
  await expect(pencil).toHaveClass(/inverted/);
  record('enterEdit', Date.now() - t);

  const marker = `MEGAE2E${Date.now()}`;
  await frame.evaluate(() => {
    const p = document.querySelector('.mega-card.is-editing .sub-book-content [data-node-id]');
    const r = document.createRange();
    r.selectNodeContents(p);
    r.collapse(false);
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(r);
  });
  await page.keyboard.type(` ${marker}`, { delay: 15 });

  t = Date.now();
  await pencil.click();
  await expect(card.locator('.sub-book-content[contenteditable="false"]')).toBeVisible();
  await expect.poll(async () => {
    const res = await readSubBookData(page, `${BOOK_A}/${fnId}`);
    return JSON.stringify(res.body?.nodes || []).includes(marker);
  }, { timeout: BUDGET.exitEditSaved, message: 'the footnote edit reached Postgres' }).toBe(true);
  record('exitEditSaved', Date.now() - t);
});

test('highlighting inside a footnote card opens a nested column in edit mode; ✕ closes it', async ({ page }) => {
  const { frame } = await openMega(page);
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  const card = frame.locator('.mega-rail-col[data-level="0"] .mega-card.mega-kind-footnote').first();
  const fnId = (await card.getAttribute('data-mega-key')).replace(/^fn:/, '');
  await card.locator('.mega-card-head').click();
  await expect(card.locator('.sub-book-content [data-node-id]')).toBeVisible();
  const textWidth = () => frame.evaluate(() => Math.round(document.querySelector('.reader-content-wrapper').getBoundingClientRect().width));
  const textW0 = await textWidth();

  await selectIn(frame, `.mega-card[data-mega-key="fn:${fnId}"] .sub-book-content [data-node-id]`, 0, 8);
  await expect(frame.locator('#hyperlight-buttons')).toBeVisible();
  const t = Date.now();
  // The highlight button listens for mousedown (addTouchAndClickListener) — press it for real.
  const bb = await frame.locator('#copy-hyperlight').boundingBox();
  await page.mouse.click(bb.x + bb.width / 2, bb.y + bb.height / 2);

  const nested = frame.locator('.mega-rail-col[data-level="1"]');
  await expect(nested).toBeVisible({ timeout: BUDGET.nestedOpen });
  await expect(nested).toHaveAttribute('data-book', `${BOOK_A}/${fnId}`);
  await expect(nested.locator('.mega-rail-col-title')).toHaveText('In footnote 1');
  await expect(nested.locator('.mega-card.is-editing')).toBeVisible({ timeout: BUDGET.nestedOpen });
  record('nestedOpenInEdit', Date.now() - t);
  expect(await frame.locator('#hyperlit-container.open').count()).toBe(0);

  // Every rail column keeps its set width — long content (a footnote URL) never grows one and
  // shoves column 0 off-screen. (Whether two columns fit side by side depends on the text's
  // width, which is kept: past it the rail scrolls sideways.)
  const widths = await frame.evaluate(() => [...document.querySelectorAll('.mega-rail-col')].map((c) =>
    Math.round(c.getBoundingClientRect().width - parseFloat(getComputedStyle(c).maxWidth))));
  expect(widths.every((d) => Math.abs(d) <= 2), `columns off their width by ${widths}`).toBe(true);

  // Saved against the footnote's sub-book, not the main book.
  await expect.poll(async () => {
    const res = await readAnnotations(page, `${BOOK_A}/${fnId}`);
    return (res.body?.hyperlights || []).length;
  }, { timeout: 10000 }).toBeGreaterThan(0);

  // The rest of the chain that felt slow: write the note, then put a footnote in it. The new
  // footnote's column must NOT wait for the note's save to reach the server (it did: a full
  // round trip, up to a 5s cap, before the column could open). Hold every sync response for
  // 3s so waiting on the server would blow the budget deterministically.
  const l1EditSel = '.mega-rail-col[data-level="1"] .mega-card.is-editing .sub-book-content[contenteditable="true"]';
  const hlSubBook = await frame.locator(l1EditSel).getAttribute('data-book-id');
  const noteMarker = `MEGANOTE${Date.now()}`;
  await placeCaretAtEnd(frame, l1EditSel);
  await page.keyboard.type(` ${noteMarker}`, { delay: 15 });
  await page.route('**/api/db/unified-sync', async (route) => {
    await new Promise((r) => setTimeout(r, 3000));
    await route.continue();
  });
  await frame.locator('#insertButton').click();
  await expect(frame.locator('#insert-submenu:not(.hidden)')).toBeVisible();
  let t2 = Date.now();
  await frame.locator('#footnoteButton').click();
  const l2 = frame.locator('.mega-rail-col[data-level="2"]');
  await expect(l2).toBeVisible({ timeout: BUDGET.nestedFootnote });
  await expect(l2).toHaveAttribute('data-book', hlSubBook);
  const l2EditSel = '.mega-rail-col[data-level="2"] .mega-card.mega-kind-footnote.is-editing .sub-book-content[contenteditable="true"]';
  await expect(frame.locator(l2EditSel)).toBeVisible({ timeout: BUDGET.nestedFootnote });
  record('nestedFootnoteInEdit', Date.now() - t2);
  expect(Date.now() - t2).toBeLessThan(BUDGET.nestedFootnote);
  await page.unroute('**/api/db/unified-sync');

  // The just-created footnote is CONNECTED: a band to its card plus a leader from its marker
  // (a ~10px marker used to vanish — the inset left under 2px and the band was dropped).
  // The band GROWS OUT OF the marker: one ribbon starting at the marker, not at the column edge.
  await expect.poll(() => frame.evaluate(() => {
    const svgs = [...document.querySelectorAll('svg.mega-rail-bands')];
    const band = svgs[svgs.length - 1].querySelector('.mega-link-band');
    if (!band) return 'no band';
    const sup = document.querySelector('.mega-rail-col[data-level="1"] .sub-book-content sup[fn-count-id]').getBoundingClientRect();
    const box = band.getBBox();
    return Math.abs(box.x - sup.right) <= 2 ? 'from the marker' : `starts at ${Math.round(box.x)}, marker ends ${Math.round(sup.right)}`;
  }), { timeout: 5000 }).toBe('from the marker');

  // Book, note, footnote: nothing squeezed, nothing hidden. The text keeps its width, every rail
  // column keeps its full width with NO scrolling inside the frame's rail (a nested column used
  // to push the one before it out of sight there), and the PAGE's row of columns scrolls instead
  // — far enough that the newest column is wholly on screen.
  await expect.poll(async () => {
    const tw = await textWidth();
    const inFrame = await frame.evaluate(() => {
      const cols = document.querySelector('.mega-rail-cols');
      const newest = document.querySelector('.mega-rail-col[data-level="2"]').getBoundingClientRect();
      return { overflow: cols.scrollWidth - cols.clientWidth, left: newest.left, right: newest.right };
    });
    const host = await page.evaluate(() => {
      const f = document.querySelector('iframe.mega-frame').getBoundingClientRect();
      const row = document.getElementById('mega-columns').getBoundingClientRect();
      return { fx: f.left, rowL: row.left, rowR: row.right };
    });
    const problems = [];
    if (Math.abs(tw - textW0) > 2) problems.push(`text ${textW0}→${tw}`);
    if (inFrame.overflow > 1) problems.push(`rail scrolls inside the frame by ${inFrame.overflow}`);
    const l = host.fx + inFrame.left; const r = host.fx + inFrame.right;
    if (l < host.rowL - 1 || r > host.rowR + 1) problems.push(`newest column ${Math.round(l)}–${Math.round(r)} outside ${Math.round(host.rowL)}–${Math.round(host.rowR)}`);
    return problems.join('; ') || 'ok';
  }, { timeout: 8000 }).toBe('ok');

  // Both writes still reach Postgres — the note (sent in the background) and the footnote.
  const fnMarker = `MEGAFN${Date.now()}`;
  const l2SubBook = await frame.locator(l2EditSel).getAttribute('data-book-id');
  await placeCaretAtEnd(frame, l2EditSel);
  await page.keyboard.type(` ${fnMarker}`, { delay: 15 });
  t2 = Date.now();
  await l2.locator('.mega-card.is-editing .hyperlit-edit-btn').click();
  await expect(frame.locator(l2EditSel)).toHaveCount(0);
  record('nestedFootnoteExit', Date.now() - t2);
  await expect.poll(async () => JSON.stringify((await readSubBookData(page, hlSubBook)).body?.nodes || []).includes(noteMarker),
    { timeout: BUDGET.exitEditSaved, message: 'the note reached Postgres' }).toBe(true);
  await expect.poll(async () => JSON.stringify((await readSubBookData(page, l2SubBook)).body?.nodes || []).includes(fnMarker),
    { timeout: BUDGET.exitEditSaved, message: 'the nested footnote reached Postgres' }).toBe(true);

  await nested.locator('.mega-rail-col-close').click();
  await expect(frame.locator('.mega-rail-col')).toHaveCount(1);
});

test('a highlight card IS the container\'s content (less the quoted passage): same computed styles, and its delete works', async ({ page, context }) => {
  const PROPS = ['display', 'font-size', 'margin-left', 'padding-top', 'background-color', 'color', 'position', 'border-top-width'];
  const SELECTORS = [
    '.author',
    '.hl-visibility-control',
    '.hl-visibility-control .visibility-trigger',
    '.delete-highlight-btn',
    '.highlight-annotation .sub-book-content .chunk > p',
  ];
  const styles = (root) => root.evaluate((el, [sels, props]) => Object.fromEntries(sels.map((sel) => {
    const n = el.querySelector(sel);
    if (!n) return [sel, null];
    const cs = getComputedStyle(n);
    return [sel, Object.fromEntries(props.map((p) => [p, cs.getPropertyValue(p)]))];
  })), [SELECTORS, PROPS]);

  // The standard reader's container, same highlight.
  const std = await context.newPage();
  await std.goto(`/${BOOK_A}`, { waitUntil: 'domcontentloaded' });
  await expect.poll(() => std.evaluate(() => {
    const o = document.getElementById('initial-navigation-overlay');
    return !o || getComputedStyle(o).display === 'none' || getComputedStyle(o).opacity === '0';
  }), { timeout: 20000 }).toBe(true);
  await std.locator('mark.HL_e2emega_1').first().click();
  const section = std.locator('#hyperlit-container .highlights-section').first();
  await expect(section.locator('.highlight-annotation .sub-book-content .chunk > p')).toBeVisible({ timeout: 15000 });
  const expected = await styles(section);
  await std.close();

  const { frame } = await openMega(page);
  const card = frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_1"]');
  // Compact, the card says what the highlight ADDS — its note — not the passage it marks
  // (that is right there in the text, banded to the card).
  await expect(card.locator('.mega-card-summary')).toHaveText('Annotation on paragraph 3.', { timeout: 15000 });
  await card.locator('.mega-card-head').click();
  await expect(card.locator('.highlight-annotation .sub-book-content .chunk > p')).toBeVisible({ timeout: 15000 });
  const actual = await styles(card.locator('.highlights-section').first());
  for (const sel of SELECTORS) expect(expected[sel], `${sel} renders in the container`).not.toBeNull();
  expect(actual).toEqual(expected);
  // The quoted passage is the container's, but the card leaves it out.
  await expect(card.locator('blockquote.highlight-text')).toBeHidden();

  // Delete from the card: the container's confirm, then the card goes and the server agrees.
  const doomed = frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hl:HL_e2emega_2"]');
  await doomed.locator('.mega-card-head').click();
  await doomed.locator('.delete-highlight-btn').click();
  await frame.locator('.app-dialog-overlay [data-act="confirm"]').click();
  await expect(doomed).toHaveCount(0, { timeout: 10000 });
  await expect.poll(async () => ((await readAnnotations(page, BOOK_A)).body?.hyperlights || [])
    .some((h) => h.hyperlight_id === 'HL_e2emega_2'), { timeout: 10000, message: 'the delete reached Postgres' }).toBe(false);
});

/** The framed reader showing `book` (waits for its content). */
async function frameOf(page, book) {
  let f = null;
  await expect(async () => {
    f = page.frames().find((x) => x.parentFrame() && new URL(x.url()).pathname === `/${book}`);
    expect(f, `frame for ${book}`).toBeTruthy();
    expect(await f.locator('.main-content [data-node-id]').count()).toBeGreaterThan(0);
  }).toPass({ timeout: 20000 });
  return f;
}

const bandCount = (page) => page.locator('.mega-cross-svg path.mega-cross-band').count();

/** Open the reader's settings panel — retrying the cog until its (registry-attached) handler answers. */
async function openSettings(target) {
  await expect(async () => {
    if (!(await target.locator('#settings-container').isVisible())) await target.locator('#settingsButton').click();
    await expect(target.locator('#settings-container')).toBeVisible({ timeout: 1000 });
  }).toPass({ timeout: 15000 });
}

/** Is `selector` (inside `frame`) wholly within the page's visible row of columns? */
async function inViewH(page, frame, selector) {
  const r = await frame.evaluate((sel) => { const b = document.querySelector(sel).getBoundingClientRect(); return { l: b.left, r: b.right }; }, selector);
  return page.evaluate(([sel, box]) => {
    const f = [...document.querySelectorAll('iframe.mega-frame')].find((x) => x.contentDocument && x.contentDocument.querySelector(sel));
    const fx = f.getBoundingClientRect().left;
    const row = document.getElementById('mega-columns').getBoundingClientRect();
    return fx + box.l >= row.left - 1 && fx + box.r <= row.right + 1;
  }, [selector, r]);
}

/** Is `selector` (in `frame`) inside that frame's viewport? */
const inView = (frame, selector) => frame.evaluate((sel) => {
  const el = document.querySelector(sel);
  if (!el) return false;
  const r = el.getBoundingClientRect();
  return r.bottom > 0 && r.top < window.innerHeight;
}, selector);

test('the ↗ opens its card; the card opens the cited book as a column with a cross band and folds away; ✕ closes it', async ({ page }) => {
  const { frame } = await openMega(page);
  const arrow = frame.locator(`a#${HYPERCITE}`);
  await expect(arrow).toBeVisible({ timeout: 15000 });
  const t = Date.now();
  await viaCard(page, frame, arrow, 'a.see-in-source-btn');

  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  await expect(page).toHaveURL(new RegExp(`open=${BOOK_B}`));
  const frameB = await frameOf(page, BOOK_B);
  await expect.poll(() => bandCount(page), { timeout: 15000 }).toBeGreaterThan(0);
  record('bookColumnWithBand', Date.now() - t);
  // The lit band is one ribbon from the ↗ in A to the cited passage in B — into both books.
  await expect.poll(() => page.evaluate(() => {
    const band = document.querySelector('.mega-cross-svg path.mega-cross-band.is-active');
    if (!band) return 'no lit band';
    const [fa, fb] = [...document.querySelectorAll('iframe.mega-frame')].map((f) => f.getBoundingClientRect());
    const box = band.getBBox();
    return box.x < fa.right - 4 && box.x + box.width > fb.left + 4 ? 'into both' : `x ${Math.round(box.x)}–${Math.round(box.x + box.width)}`;
  }), { timeout: 5000 }).toBe('into both');
  // EVERY hypercite between the two books is banded, both directions: A's two ↗ into B, and
  // B's ↗ back into A (its passage on A's line 9) — one lit, the others muted.
  await expect.poll(() => bandCount(page), { timeout: 10000 }).toBe(3);
  await expect(page.locator('.mega-cross-svg path.mega-cross-band.is-active')).toHaveCount(1);

  // The hypercite card has done its job: it folds away, and with no footnote / highlight open
  // A's whole rail folds — the band runs straight from A's text to B's. B starts compact too.
  await expect.poll(() => frame.evaluate(() => document.body.classList.contains('mega-rail-collapsed')), { message: 'A\'s rail folds' }).toBe(true);
  await expect(frame.locator('.mega-card.mega-kind-hypercite.is-expanded')).toHaveCount(0);
  await expect.poll(() => frameB.evaluate(() => document.body.classList.contains('mega-rail-collapsed'))).toBe(true);
  // Every book shows the reader's ONE text width: a minimised column still claims room for its
  // text, so it is never squeezed into whatever the open one leaves (the row scrolls instead).
  const textW = (f) => f.evaluate(() => Math.round(document.querySelector('.reader-content-wrapper').getBoundingClientRect().width));
  await expect.poll(async () => Math.abs((await textW(frame)) - (await textW(frameB))), { timeout: 5000, message: 'A and B text the same width' }).toBeLessThan(3);
  // Minimised is a thin strip at the frame's edge with its toggle, like the library panel.
  const railW = () => frame.evaluate(() => document.getElementById('mega-rail').getBoundingClientRect().width);
  await expect.poll(railW).toBeLessThan(50);
  await expect(frame.locator('.mega-rail-toggle')).toBeVisible();
  // Where the lit band leaves A, relative to A's rail (host px; > 0 = right of the rail's edge).
  const bandStart = () => page.evaluate(() => {
    const band = document.querySelector('.mega-cross-svg path.mega-cross-band.is-active');
    const f = document.querySelector('iframe.mega-frame');
    const rail = f.contentDocument.getElementById('mega-rail').getBoundingClientRect();
    return band ? Math.round(band.getBBox().x - (f.getBoundingClientRect().left + rail.left)) : null;
  });
  await expect.poll(bandStart, { message: 'minimised: the band runs from A\'s text' }).toBeLessThan(-50);
  // Opened again (the toggle, any time): the band leaves from the ↗'s CARD, not across the rail.
  await frame.locator('.mega-rail-toggle').click();
  await expect.poll(railW).toBeGreaterThan(250);
  await expect(frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="hcc:/${BOOK_B}#${HYPERCITE}"] .mega-card-summary`))
    .toContainText('Cited from B.');
  await expect.poll(bandStart, { timeout: 5000, message: 'open: the band runs via the card' }).toBeGreaterThan(0);
  // A's rail open beside B's minimised one: still the same text width in both.
  await expect.poll(async () => Math.abs((await textW(frame)) - (await textW(frameB))), { timeout: 5000, message: 'same text width with A\'s rail open' }).toBeLessThan(3);
  // Nothing open in the rail: the band layer is whole.
  const clip = () => page.evaluate(() => document.querySelector('.mega-cross-svg').style.clipPath || '');
  expect(await clip()).toBe('');
  await frame.locator('.mega-rail-toggle').click();
  await expect.poll(railW).toBeLessThan(50);
  // Clicking an annotation in A's text brings its rail back.
  await frame.locator('.main-content sup[fn-count-id]').first().click();
  await expect.poll(() => frame.evaluate(() => document.body.classList.contains('mega-rail-collapsed'))).toBe(false);
  // An OPEN footnote sits on top of the bands: the band layer gets a hole exactly over its card.
  const fnCard = frame.locator('.mega-rail-col[data-level="0"] .mega-card.mega-kind-footnote.is-expanded').first();
  await expect(fnCard).toBeVisible({ timeout: 10000 });
  await expect.poll(async () => {
    const c = await clip();
    const box = await fnCard.boundingBox();
    if (!box) return 'no card box';
    // The browser normalises the path's spacing ("M 881 126 h 279 v 178 …"); the first box is the page.
    const holes = [...c.matchAll(/M\s*(-?\d+)\s+(-?\d+)\s*h\s*(\d+)\s*v\s*(\d+)/g)].map((h) => h.slice(1).map(Number));
    return holes.some(([x, y, w, h]) => Math.abs(x - box.x) < 3 && Math.abs(x + w - (box.x + box.width)) < 3 && y <= box.y + 3 && y + h >= Math.min(box.y + box.height, 720) - 3)
      ? 'card cut out' : JSON.stringify({ holes, box });
  }, { timeout: 5000 }).toBe('card cut out');

  await page.locator('.mega-col').nth(1).locator('.mega-col-close').click();
  await expect(page.locator('.mega-col')).toHaveCount(1);
  await expect.poll(() => frame.evaluate(() => document.body.classList.contains('mega-rail-collapsed'))).toBe(false);
});

test('a ↗ clicked before the rail is up never turns the column into the other book', async ({ page }) => {
  // The ↗ is in the SERVER prerender (the seeder warms it), so it can be clicked before any
  // script runs; the browser used to follow it natively and the column silently became book B,
  // unknown to the host. Hold the reader's own script so the click lands in exactly that window.
  let release;
  const held = new Promise((r) => { release = r; });
  await page.route(/\/pageLoad\/readerEntry\./, async (route) => { await held; await route.continue(); });
  await page.goto(`/mega/${BOOK_A}`, { waitUntil: 'domcontentloaded' });
  let frame = null;
  await expect(async () => {
    frame = page.frames().find((f) => f.parentFrame() && f.url().includes(`/${BOOK_A}`));
    expect(frame, 'book frame').toBeTruthy();
    expect(await frame.locator(`a#${HYPERCITE}`).count(), 'the ↗ is prerendered').toBe(1);
  }).toPass({ timeout: BUDGET.railMounted });
  expect(await frame.locator('#mega-rail').count(), 'no reader script has run').toBe(0);
  await frame.locator(`a#${HYPERCITE}`).click();
  await page.waitForTimeout(1500);
  expect(new URL(frame.url()).pathname, 'the column still shows A').toBe(`/${BOOK_A}`);

  release();
  await expect(frame.locator('#mega-rail')).toHaveCount(1, { timeout: BUDGET.railMounted });
  await expect(page.locator('.mega-col')).toHaveCount(1);
  // Once the rail is up the same ↗ opens its card, as always.
  await frame.locator(`a#${HYPERCITE}`).click();
  await expect(frame.locator('.mega-card.is-expanded.is-pinned a.see-in-source-btn')).toBeVisible({ timeout: 10000 });
  await page.unroute(/\/pageLoad\/readerEntry\./);
});

test('two books already connected: clicking either end lights the band and minimises the rail, never a third column', async ({ page }) => {
  const { frame } = await openMega(page);
  const minimised = (f) => f.evaluate(() => document.body.classList.contains('mega-rail-collapsed'));
  // A footnote is open in A's rail — following a hypercite from A's TEXT still minimises it:
  // where the hypercite lives decides, not whatever else happens to be open.
  const fn1 = frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="fn:${fnIdOf(1)}"]`);
  await fn1.locator('.mega-card-head').click();
  await expect(fn1).toHaveClass(/is-expanded/);
  await viaCard(page, frame, frame.locator(`a#${HYPERCITE}`), 'a.see-in-source-btn');
  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  await expect.poll(() => minimised(frame), { message: 'A minimised despite the open footnote' }).toBe(true);
  const frameB = await frameOf(page, BOOK_B);
  await expect.poll(() => bandCount(page), { timeout: 15000 }).toBeGreaterThan(0);

  // The cited underline in B (the RIGHT column): its citer A is open to its left.
  const underline = frameB.locator(`u#${HYPERCITE}`);
  await expect(underline).toBeVisible({ timeout: 15000 });
  // Scroll A away from its ↗ so "brought back together" is observable.
  await frame.evaluate(() => document.querySelector('.reader-content-wrapper').scrollBy(0, 4000));
  await expect.poll(() => inView(frame, `a#${HYPERCITE}`)).toBe(false);
  await underline.click();
  // Its citer being open, the two books ARE the answer: the band lights, B's rail stays
  // minimised and no card opens (a card shows only when nothing open is connected).
  await page.waitForTimeout(1200);
  expect(await minimised(frameB), 'B stays minimised').toBe(true);
  await expect(frameB.locator(`.mega-card.is-expanded[data-mega-key="hc:${HYPERCITE}"]`)).toHaveCount(0);
  await expect(page.locator('.mega-col')).toHaveCount(2);
  await expect(page).not.toHaveURL(/open=.*,/);
  await expect.poll(() => inView(frame, `a#${HYPERCITE}`), { timeout: 10000, message: 'A scrolled back to its ↗' }).toBe(true);
  await expect.poll(() => bandCount(page), { timeout: 10000 }).toBeGreaterThan(0);

  // Same again from the LEFT end: A's ↗ with B already beside it re-pairs, no new column.
  await frame.locator('.mega-rail-toggle').click(); // the reader opened A's rail again
  await expect.poll(() => minimised(frame)).toBe(false);
  await frame.locator(`a#${HYPERCITE}`).click();
  await page.waitForTimeout(1000);
  await expect(page.locator('.mega-col')).toHaveCount(2);
  await expect.poll(() => minimised(frame), { message: 'connecting from the text minimises A again' }).toBe(true);
  await expect(frame.locator('.mega-card.mega-kind-hypercite.is-expanded')).toHaveCount(0);
});

test('"See in source text" lands ON the cited passage, even deep in a long book', async ({ page }) => {
  // C cites a passage on A's line 901 (chunk 9 — far outside the first chunk A ships), and
  // the reader has been in A before: a saved place elsewhere (line 300) must not win.
  await page.addInitScript(([book]) => {
    try { localStorage.setItem(`scrollPosition_${book}`, JSON.stringify({ elementId: '300', savedAt: Date.now() })); } catch { /* no storage */ }
  }, [BOOK_A]);
  const { frame: frameC } = await openMega(page, BOOK_C);
  const arrow = frameC.locator(`a#${HYPERCITE_DEEP}`);
  await expect(arrow).toBeVisible({ timeout: 15000 });
  await viaCard(page, frameC, arrow, 'a.see-in-source-btn');
  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  const frameA = await frameOf(page, BOOK_A);
  await expect.poll(() => inView(frameA, `u#${HYPERCITE_DEEP}`), { timeout: 15000, message: 'A opened at the cited passage' }).toBe(true);
  // ...and STAYS there while the columns settle: a column that changes width (a rail opening
  // beside it, mega:need, a window resize) reflows every paragraph above the passage.
  const vp = page.viewportSize();
  await page.setViewportSize({ width: vp.width - 300, height: vp.height });
  await page.waitForTimeout(400);
  await page.setViewportSize(vp);
  await page.waitForTimeout(2500);
  expect(await inView(frameA, `u#${HYPERCITE_DEEP}`), 'still on the passage after settling').toBe(true);
  await expect.poll(() => bandCount(page), { timeout: 10000 }).toBeGreaterThan(0);
});

test('a hypercite INSIDE a footnote: following it keeps the footnote open, and the band runs out of that card', async ({ page }) => {
  const { frame } = await openMega(page);
  const fn5 = frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="fn:${fnIdOf(5)}"]`);
  await fn5.locator('.mega-card-head').click();
  const arrow = fn5.locator(`a[href*="#${HYPERCITE_FN}"]`);
  await expect(arrow).toBeVisible({ timeout: 15000 });
  await arrow.click();
  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  const frameB = await frameOf(page, BOOK_B);
  await expect.poll(() => inView(frameB, `u#${HYPERCITE_FN}`), { timeout: 15000 }).toBe(true);
  // The footnote is the reading: the rail stays open and the card stays expanded.
  await page.waitForTimeout(800);
  expect(await frame.evaluate(() => document.body.classList.contains('mega-rail-collapsed')), 'A keeps its rail').toBe(false);
  await expect(fn5).toHaveClass(/is-expanded/);
  // A band leaves from the ↗ in the CARD (its line, inside A's rail) into B's passage — while
  // that line shows in the rail (scrolled out of it, there is no band).
  await arrow.scrollIntoViewIfNeeded();
  await expect.poll(() => page.evaluate((hc) => {
    const f = document.querySelector('iframe.mega-frame');
    const doc = f.contentDocument;
    const fr = f.getBoundingClientRect();
    const a = doc.querySelector(`#mega-rail a[href*="#${hc}"]`).getBoundingClientRect();
    const rail = doc.getElementById('mega-rail').getBoundingClientRect();
    const fb = document.querySelectorAll('iframe.mega-frame')[1].getBoundingClientRect();
    const y = fr.top + (a.top + a.bottom) / 2;
    const bands = [...document.querySelectorAll('.mega-cross-svg path.mega-cross-band')].map((b) => b.getBBox());
    const hit = bands.find((b) => b.y <= y + 2 && b.y + b.height >= y - 2 && b.x >= fr.left + rail.left - 2 && b.x + b.width >= fb.left);
    return hit ? 'from the card' : JSON.stringify({ y: Math.round(y), railLeft: Math.round(fr.left + rail.left), bands: bands.map((b) => [Math.round(b.x), Math.round(b.y), Math.round(b.width), Math.round(b.height)]) });
  }, HYPERCITE_FN), { timeout: 10000 }).toBe('from the card');
});

test('a cited underline opens its card; the card opens its citer to the right, joined by a band', async ({ page }) => {
  const { frame: frameB } = await openMega(page, BOOK_B);
  const underline = frameB.locator(`u#${HYPERCITE}`);
  await expect(underline).toBeVisible({ timeout: 15000 });
  await viaCard(page, frameB, underline, `a.citation-link[href*="${BOOK_A}"]`);

  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  await expect(page).toHaveURL(new RegExp(`open=${BOOK_A}`));
  const frameA = await frameOf(page, BOOK_A);
  await expect.poll(() => bandCount(page), { timeout: 15000 }).toBeGreaterThan(0);
  await expect.poll(() => inView(frameA, `a#${HYPERCITE}`), { timeout: 15000 }).toBe(true);

  // Now A is on the RIGHT: its ↗ points back at B on the left — connect, don't open.
  await frameA.locator(`a#${HYPERCITE}`).click();
  await page.waitForTimeout(1000);
  await expect(page.locator('.mega-col')).toHaveCount(2);
  await expect.poll(() => bandCount(page)).toBeGreaterThan(0);
});

test('two books side by side: a card opening in the right book widens its column and the row scrolls to it', async ({ page }) => {
  // Each book column is a narrow frame; its rail used to get what was left after the text's
  // minimum — a sliver past the frame's right edge, unreachable. The frame now asks for the
  // width its rail needs (mega:need) and the row of columns scrolls sideways.
  await page.goto(`/mega/${BOOK_A}?open=${BOOK_B}~${HYPERCITE}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 15000 });
  const frameB = await frameOf(page, BOOK_B);
  // A passage of B cited only by C, which is NOT open — so its card opens (one whose citer is
  // already open connects instead, with no card).
  const underline = frameB.locator(`u#${HYPERCITE_WIDE}`).first();
  await expect(underline).toBeVisible({ timeout: 15000 });
  await underline.click();
  await expect(frameB.locator('.mega-card.is-expanded.is-pinned')).toBeVisible({ timeout: 10000 });

  await expect.poll(() => page.evaluate(() => {
    const frame = [...document.querySelectorAll('iframe.mega-frame')][1];
    const f = frame.getBoundingClientRect();
    const row = document.getElementById('mega-columns').getBoundingClientRect();
    const doc = frame.contentDocument;
    const card = doc.querySelector('.mega-card.is-expanded.is-pinned').getBoundingClientRect();
    const rail = doc.getElementById('mega-rail').getBoundingClientRect();
    const text = doc.querySelector('.reader-content-wrapper').getBoundingClientRect();
    const problems = [];
    if (rail.width < 280) problems.push(`rail only ${Math.round(rail.width)}px`);
    if (f.left + card.right > row.right + 1 || f.left + card.left < row.left - 1) problems.push(`card ${Math.round(f.left + card.left)}–${Math.round(f.left + card.right)} outside the row ${Math.round(row.left)}–${Math.round(row.right)}`);
    if (text.right > rail.left + 1) problems.push(`text runs under the rail (${Math.round(text.right)} > ${Math.round(rail.left)})`);
    return problems.join('; ') || 'ok';
  }), { timeout: 10000 }).toBe('ok');

  // Minimising B's rail gives back the RAIL's width — but not its text's: the column keeps room
  // for the reader's text width (every book the same), never squeezed to what A leaves.
  const minW = () => page.locator('.mega-col').nth(1).evaluate((el) => parseFloat(el.style.minWidth) || 0);
  const open = await minW();
  await frameB.evaluate(() => document.body.classList.add('mega-rail-collapsed'));
  await expect.poll(minW, { timeout: 5000 }).toBeLessThan(open - 200);
  const textB = await frameB.evaluate(() => {
    const keep = document.createElement('div');
    keep.style.cssText = 'position:absolute;visibility:hidden;width:var(--mega-text-keep)';
    document.body.appendChild(keep);
    const w = keep.getBoundingClientRect().width;
    keep.remove();
    return { keep: Math.round(w), text: Math.round(document.querySelector('.reader-content-wrapper').getBoundingClientRect().width) };
  });
  expect(Math.abs(textB.text - textB.keep), `B's text keeps the reader's width ${JSON.stringify(textB)}`).toBeLessThan(3);
});

/** Wait until `ref` is in the frame's IndexedDB (a note's references arrive with its sub-book sync). */
async function waitForReference(frame, ref) {
  await expect.poll(() => frame.evaluate((r) => new Promise((resolve) => {
    const req = indexedDB.open('MarkdownDB');
    req.onsuccess = () => {
      const all = req.result.transaction('bibliography', 'readonly').objectStore('bibliography').getAll();
      all.onsuccess = () => resolve(all.result.some((x) => x.referenceId === r));
      all.onerror = () => resolve(false);
    };
    req.onerror = () => resolve(false);
  }), ref), { timeout: 15000, message: `reference ${ref} reached IndexedDB` }).toBe(true);
}

/** Click citation `ref` in rail column `fromLevel`; its reference opens in column fromLevel+1, on screen. */
async function openCitation(page, frame, fromLevel, ref, expectText) {
  const cite = frame.locator(`.mega-rail-col[data-level="${fromLevel}"] a.citation-ref#${ref}`);
  await expect(cite).toBeVisible({ timeout: 15000 });
  await waitForReference(frame, ref);
  await cite.click();
  const level = fromLevel + 1;
  // Keyed per occurrence (cit:<work>@<node>~<n>); a note cites it once.
  const card = frame.locator(`.mega-rail-col[data-level="${level}"] .mega-card[data-mega-key^="cit:${ref}@"]`);
  await expect(card).toBeVisible({ timeout: 10000 });
  await expect(card.locator('.mega-card-body')).toContainText(expectText);
  // It ends up on screen, not somewhere off to the right (the row scrolls smoothly — poll).
  await expect.poll(() => inViewH(page, frame, `.mega-rail-col[data-level="${level}"]`), { timeout: 4000 }).toBe(true);
}

test('a work cited four times gets four cards, each banded to and taking you to ITS place', async ({ page }) => {
  const { frame } = await openMega(page);
  await expect.poll(() => cardCount(frame, 'footnote'), { timeout: BUDGET.wholeBookListed }).toBe(FOOTNOTES);
  const keys = () => frame.evaluate((ref) => [...document.querySelectorAll('.mega-rail-col[data-level="0"] .mega-card')]
    .map((c) => c.dataset.megaKey).filter((k) => k.startsWith(`cit:${ref}`)), REPEAT_CITATION_REF);
  // One card per citation, in text order — keyed by the work alone they were ONE card, tied to
  // whichever occurrence rendered first.
  await expect.poll(keys, { timeout: 15000 }).toEqual(
    ['11~0', '13~0', '13~1', '17~0'].map((at) => `cit:${REPEAT_CITATION_REF}@${at}`));
  for (const card of await frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key^="cit:${REPEAT_CITATION_REF}@"] .mega-card-summary`).all()) {
    await expect(card).toContainText('The Making of the English Working Class');
  }

  // Each band ends at its OWN citation: with paragraph 13 on screen, 13's two cards are banded,
  // each from its own link (the second starts on the second link, not the first).
  await frame.evaluate(() => document.getElementById('13').scrollIntoView({ block: 'center' }));
  const bandStarts = () => frame.evaluate((ref) => {
    const svg = document.querySelector('.mega-rail-bands').getBoundingClientRect();
    const links = [...document.querySelectorAll(`[id="13"] a.in-text-citation[href="#${ref}"]`)].map((a) => {
      const r = a.getClientRects(); const last = r[r.length - 1]; return { right: last.right, top: last.top, bottom: last.bottom };
    });
    return [0, 1].map((n) => {
      const path = document.querySelector(`.mega-rail-bands path.mega-link-band[data-band-id="cit:${ref}@13~${n}"]`);
      if (!path) return 'no band';
      const [, x, y] = /^M\s*([-\d.]+)[\s,]+([-\d.]+)/.exec(path.getAttribute('d'));
      const px = Number(x) + svg.left; const py = Number(y) + svg.top;
      return links.findIndex((l) => Math.abs(l.right - px) <= 4 && py >= l.top - 1 && py <= l.bottom + 1);
    });
  }, REPEAT_CITATION_REF);
  await expect.poll(bandStarts, { timeout: 10000, message: 'each of paragraph 13\'s cards bands from its own link' }).toEqual([0, 1]);

  // Clicking paragraph 17's card brings paragraph 17's citation level with it — not the first.
  await frame.evaluate(() => document.getElementById('1').scrollIntoView({ block: 'start' }));
  const key17 = `cit:${REPEAT_CITATION_REF}@17~0`;
  await frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="${key17}"] .mega-card-head`).click();
  await expect.poll(async () => {
    const r = await alignment(frame, key17, `.main-content [id="17"] a.in-text-citation`);
    return r.onScreen && r.off !== null && r.off <= 12 ? 'level' : JSON.stringify(r);
  }, { timeout: 10000, message: 'paragraph 17\'s citation level with its card' }).toBe('level');
});

test('citations open their reference at every depth: in a footnote, and three columns deep either way round', async ({ page }) => {
  const { frame } = await openMega(page);
  const col0 = (key) => frame.locator(`.mega-rail-col[data-level="0"] .mega-card[data-mega-key="${key}"]`);

  // A citation written in a footnote's own text (its reference keyed by the footnote's sub-book).
  await col0('fn:Fn1790000000003_e2e0003').locator('.mega-card-head').click();
  await openCitation(page, frame, 0, FN_CITATION_REF, 'The Accumulation of Capital');
  await frame.locator('.mega-rail-col[data-level="1"] .mega-rail-col-close').click();

  // book → footnote 2 → the highlight inside it → the citation in that highlight's note
  // (keyed by the level-2 sub-book foundation/2/Fn…/HL_…).
  const fn2 = col0('fn:Fn1790000000002_e2e0002');
  await fn2.locator('.mega-card-head').click();
  await fn2.locator('mark.HL_e2emega_infn').click();
  await openCitation(page, frame, 1, DEEP_CITATION_REF, 'Capital, Volume I');
  await frame.locator('.mega-rail-col[data-level="1"] .mega-rail-col-close').click();
  await expect(frame.locator('.mega-rail-col')).toHaveCount(1);

  // book → highlight → the footnote in its note → the citation in that footnote
  // (keyed by foundation/2/HL_…/Fn…).
  const hl3 = col0('hl:HL_e2emega_3');
  await hl3.locator('.mega-card-head').click();
  await hl3.locator('sup[fn-count-id]').click();
  await openCitation(page, frame, 1, NOTE_FN_CITATION_REF, 'The Great Transformation');
});

test('"Open source" from a citation in a footnote opens the book to the right; the footnote stays, the citation folds', async ({ page }) => {
  // book → footnote 3 → its citation → "Open source": the footnote is part of the reading and
  // stays open (with its column); the citation card has done its job and folds away. The cited
  // book joins to the right.
  const { frame } = await openMega(page);
  const fn3 = frame.locator('.mega-rail-col[data-level="0"] .mega-card[data-mega-key="fn:Fn1790000000003_e2e0003"]');
  await fn3.locator('.mega-card-head').click();
  await openCitation(page, frame, 0, FN_CITATION_REF, 'The Accumulation of Capital');
  const open = frame.locator(`.mega-rail-col[data-level="1"] .mega-card[data-mega-key^="cit:${FN_CITATION_REF}@"] a.citation-source-link`);
  await expect(open).toBeVisible({ timeout: 10000 });
  await open.click();

  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  await frameOf(page, BOOK_B);
  await page.waitForTimeout(800);
  expect(await frame.evaluate(() => document.body.classList.contains('mega-rail-collapsed')), 'A keeps its footnote open').toBe(false);
  await expect(fn3).toHaveClass(/is-expanded/);
  await expect(frame.locator('.mega-rail-col[data-level="1"]')).toBeVisible();
  const citCard = frame.locator(`.mega-rail-col[data-level="1"] .mega-card[data-mega-key^="cit:${FN_CITATION_REF}@"]`);
  await expect(citCard).not.toHaveClass(/is-expanded/);
  // Folded, a citation card shows the reference itself — not just the "1913" the text shows.
  await expect(citCard.locator('.mega-card-summary')).toContainText('Rosa Luxemburg, The Accumulation of Capital (1913).');
  // B sits to the RIGHT of A, and the row scrolls to show it.
  const order = await page.evaluate(() => [...document.querySelectorAll('.mega-col iframe')].map((f) => f.src.split('/').pop().split(/[?#]/)[0]));
  expect(order).toEqual([BOOK_A, BOOK_B]);
  await expect.poll(() => page.evaluate(() => {
    const b = document.querySelectorAll('.mega-col')[1].getBoundingClientRect();
    const row = document.getElementById('mega-columns').getBoundingClientRect();
    return b.left < row.right - 100;
  }), { timeout: 4000, message: 'B is scrolled into view' }).toBe(true);
});

test('a passage split into pieces by a partial overlap gets ONE band per hypercite, from its first line', async ({ page }) => {
  // B line 5 is cited whole (WIDE) with a sentence inside it cited on its own (NARROW): it renders
  // as three <u> — WIDE, the overlap (both ids), WIDE again. The rail used to draw a band per
  // piece: three lines into WIDE's card, which read as three citations.
  const { frame } = await openMega(page, BOOK_B);
  await expect(frame.locator('p[id="5"] u')).toHaveCount(3, { timeout: 15000 });
  const bandsFor = (key) => frame.locator(`.mega-rail-bands path.mega-link-band[data-band-id="${key}"]`);
  await expect.poll(() => bandsFor(`hc:${HYPERCITE_WIDE}`).count(), { timeout: 10000 }).toBe(1);
  await expect(bandsFor(`hc:${HYPERCITE_NARROW}`)).toHaveCount(1);
  // The one WIDE band starts at the END OF THE PASSAGE'S FIRST LINE of text (where you start
  // reading it; the line's own ragged edge, not the column's) — it used to come out of the end
  // of the last piece. The band path opens with "M x y": its first point.
  const start = await frame.evaluate((key) => {
    const first = document.querySelector('p[id="5"] u').getClientRects()[0];
    const svg = document.querySelector('.mega-rail-bands').getBoundingClientRect();
    const d = document.querySelector(`.mega-rail-bands path.mega-link-band[data-band-id="${key}"]`).getAttribute('d');
    const [, x, y] = /^M\s*([-\d.]+)[\s,]+([-\d.]+)/.exec(d);
    return { dx: Math.abs(Number(x) + svg.left - first.right), y: Number(y) + svg.top, top: first.top, bottom: first.bottom };
  }, `hc:${HYPERCITE_WIDE}`);
  expect(start.dx, 'band starts at the end of the first line').toBeLessThanOrEqual(4);
  expect(start.y, 'on the first line').toBeGreaterThanOrEqual(start.top - 1);
  expect(start.y, 'on the first line').toBeLessThanOrEqual(start.bottom + 1);
});

test('a passage cited by several books opens every card and connects to the citer already open', async ({ page }) => {
  const { frame } = await openMega(page);
  await viaCard(page, frame, frame.locator(`a#${HYPERCITE}`), 'a.see-in-source-btn');
  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 10000 });
  const frameB = await frameOf(page, BOOK_B);
  // Fully overlapped by a second hypercite: the segment is u#hypercite_overlapping_…, and no
  // element carries either id — matching by id alone is what left such passages unconnected.
  const poly = frameB.locator(`u[data-overlapping*="${HYPERCITE_POLY}"]`);
  await expect(poly).toBeVisible({ timeout: 15000 });
  await poly.click();
  // Both hypercites under the segment get their card (each lists its citers).
  await expect(frameB.locator(`.mega-card.is-expanded[data-mega-key="hc:${HYPERCITE_POLY}"]`)).toBeVisible({ timeout: 10000 });
  await expect(frameB.locator(`.mega-card.is-expanded[data-mega-key="hc:${HYPERCITE_OVER}"]`)).toBeVisible({ timeout: 10000 });
  // Its "Cited By" stays, as a small bold label rather than the container's big heading.
  const citedBy = frameB.locator('.mega-card.is-expanded .hypercites-section h1').first();
  await expect(citedBy).toHaveText('Cited By');
  const font = await citedBy.evaluate((el) => ({ size: parseFloat(getComputedStyle(el).fontSize), weight: Number(getComputedStyle(el).fontWeight) }));
  expect(font.size, 'small').toBeLessThan(17);
  expect(font.weight, 'bold').toBeGreaterThanOrEqual(600);
  await page.waitForTimeout(1200);
  // Cited by A (open, to the left) and C (not open): pairs with A, C never opens.
  await expect(page.locator('.mega-col')).toHaveCount(2);
  await expect(page).not.toHaveURL(new RegExp(BOOK_C));
  await expect.poll(() => inView(frame, `a#${HYPERCITE_POLY}`), { timeout: 10000 }).toBe(true);
});

test('three books: a citation to a book already open two columns away scrolls it — never a second copy', async ({ page }) => {
  // A | B | C restored from the URL (the openAfter chain a reload replays).
  await page.goto(`/mega/${BOOK_A}?open=${BOOK_B}~${HYPERCITE},${BOOK_C}~${HYPERCITE_OVER}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.mega-col')).toHaveCount(3, { timeout: 15000 });
  const frameA = await frameOf(page, BOOK_A);
  await frameOf(page, BOOK_B);
  const frameC = await frameOf(page, BOOK_C);
  // B ↔ C is banded through B's overlapped underline (C cites it twice, by two ids).
  await expect.poll(() => page.locator('.mega-cross-svg').nth(1).locator('path.mega-cross-band').count(), { timeout: 15000 }).toBeGreaterThan(0);

  await frameA.evaluate(() => document.querySelector('.reader-content-wrapper').scrollBy(0, 6000));
  await expect.poll(() => inView(frameA, `u#${HYPERCITE_BACK}`), { timeout: 5000 }).toBe(false);
  await frameC.locator(`a#${HYPERCITE_BACK}`).click();
  await page.waitForTimeout(1200);
  await expect(page.locator('.mega-col')).toHaveCount(3);
  expect(await page.locator('.mega-col').evaluateAll((cols) => cols.map((c) => c.querySelector('iframe').src.split('/').pop().split('#')[0].split('?')[0])))
    .toEqual([BOOK_A, BOOK_B, BOOK_C]);
  await expect.poll(() => inView(frameA, `u#${HYPERCITE_BACK}`), { timeout: 10000, message: 'A scrolled to the passage C cites' }).toBe(true);
});

test('the page wears the framed reader\'s theme and follows it', async ({ page }) => {
  const { frame } = await openMega(page);
  await frame.evaluate(() => {
    document.body.classList.remove('theme-dark', 'theme-sepia', 'theme-light');
    document.body.classList.add('theme-light');
  });
  await expect.poll(() => page.evaluate(() => document.body.classList.contains('theme-light'))).toBe(true);
  const [hostBg, frameBg] = await Promise.all([
    page.evaluate(() => getComputedStyle(document.body).backgroundColor),
    frame.evaluate(() => getComputedStyle(document.body).backgroundColor),
  ]);
  expect(hostBg).toBe(frameBg);
});

test('the library keeps its width: a citation with a long URL wraps instead of widening it', async ({ page }) => {
  await openMega(page);
  const before = await page.locator('#mega-library').evaluate((el) => el.getBoundingClientRect().width);
  await page.evaluate(() => {
    const list = document.getElementById('mega-lib-list');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mega-lib-item';
    const t = document.createElement('span');
    t.className = 'mega-lib-item-title';
    t.textContent = `Forbes. "Billionaires." http://www.forbes.com/billionaires/#p_1_s_a0_Technology${'%20'.repeat(120)}All%20Countries (accessed 2012).`;
    btn.appendChild(t);
    list.prepend(btn);
  });
  const after = await page.locator('#mega-library').evaluate((el) => el.getBoundingClientRect().width);
  expect(Math.abs(after - before), `library ${before}px → ${after}px`).toBeLessThan(2);
  const item = await page.locator('#mega-lib-list .mega-lib-item').first().evaluate((el) => ({ w: el.scrollWidth, cw: el.clientWidth, h: el.getBoundingClientRect().height }));
  expect(item.w, 'the entry does not overflow sideways').toBeLessThanOrEqual(item.cw + 1);
  expect(item.h, 'it runs onto several lines').toBeGreaterThan(40);
});

test('panels drag-resize and the width persists', async ({ page }) => {
  await openMega(page);
  const lib = page.locator('#mega-library');
  const before = (await lib.boundingBox()).width;
  const edge = (await page.locator('#mega-lib-resize').boundingBox());
  await page.mouse.move(edge.x + edge.width / 2, edge.y + 200);
  await page.mouse.down();
  await page.mouse.move(edge.x + 100, edge.y + 200, { steps: 6 });
  await page.mouse.up();
  const after = (await lib.boundingBox()).width;
  expect(after).toBeGreaterThan(before + 60);

  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect.poll(async () => Math.round((await lib.boundingBox()).width)).toBe(Math.round(after));
});

test('a lone book sits centred in the room left of its notes rail', async ({ page }) => {
  const { frame } = await openMega(page);
  const gaps = await frame.evaluate(() => {
    const w = document.querySelector('.reader-content-wrapper').getBoundingClientRect();
    const rail = document.getElementById('mega-rail').getBoundingClientRect();
    // --mega-gutter is a clamp(): resolve it to px by laying it out.
    const probe = document.createElement('div');
    probe.style.cssText = 'position:absolute;visibility:hidden;height:0;max-width:none;width:var(--mega-gutter)';
    document.body.appendChild(probe);
    const gutter = probe.getBoundingClientRect().width;
    probe.remove();
    const room = rail.left - gutter;
    return { left: Math.round(w.left), right: Math.round(room - w.right), spare: Math.round(room - w.width) };
  });
  expect(gaps.spare, 'this viewport leaves room to centre in').toBeGreaterThan(100);
  expect(Math.abs(gaps.left - gaps.right), `left gap ${gaps.left} vs right gap ${gaps.right}`).toBeLessThanOrEqual(4);
});

test('a theme picked in one column\'s settings changes every column and the page', async ({ page }) => {
  await page.goto(`/mega/${BOOK_A}?open=${BOOK_B}~${HYPERCITE}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.mega-col')).toHaveCount(2, { timeout: 15000 });
  const frameA = await frameOf(page, BOOK_A);
  const frameB = await frameOf(page, BOOK_B);
  const themeOf = (f) => f.evaluate(() => [...document.body.classList].find((c) => c.startsWith('theme-')));
  const start = await themeOf(frameB);
  const target = start === 'theme-dark' ? 'lightModeButton' : 'darkModeButton';
  const want = target === 'darkModeButton' ? 'theme-dark' : 'theme-light';
  try {
    // In B's own settings — a real click on its cog, then the theme.
    await openSettings(frameB);
    await frameB.locator(`#settings-container #${target}`).click();
    await expect.poll(() => themeOf(frameB)).toBe(want);
    await expect.poll(() => themeOf(frameA), { message: 'the OTHER column follows' }).toBe(want);
    await expect.poll(() => page.evaluate(() => [...document.body.classList].find((c) => c.startsWith('theme-'))), { message: 'the page follows' }).toBe(want);
  } finally {
    // Put the user's theme back (it is an account preference).
    const back = { 'theme-dark': 'darkModeButton', 'theme-light': 'lightModeButton', 'theme-sepia': 'sepiaModeButton', 'theme-vibe': 'vibeCSSButton' }[start];
    if (back) {
      await openSettings(frameB);
      await frameB.locator(`#settings-container #${back}`).click();
      await expect.poll(() => themeOf(frameA)).toBe(start);
    }
  }
});

test('the settings MEGA button opens the wide reader at your place, and leads back out', async ({ page }) => {
  await page.goto(`/${BOOK_A}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.main-content p').first()).toBeVisible({ timeout: 20000 });
  await openSettings(page);
  const mega = page.locator('#settings-container #megaModeButton');
  await expect(mega).toBeVisible();
  await expect(mega).toHaveText('MEGA');
  await expect(mega).not.toHaveClass(/active/);
  await mega.click();
  await expect(page).toHaveURL(new RegExp(`/mega/${BOOK_A}`), { timeout: 15000 });
  const frame = await frameOf(page, BOOK_A);
  await expect(frame.locator('#mega-rail')).toHaveCount(1, { timeout: 20000 });

  // Inside the wide reader the button is lit, and takes the PAGE back to the ordinary reader.
  await openSettings(frame);
  const inner = frame.locator('#settings-container #megaModeButton');
  await expect(inner).toBeVisible();
  await expect(inner).toHaveClass(/active/);
  await inner.click();
  await expect.poll(() => new URL(page.url()).pathname, { timeout: 15000 }).toBe(`/${BOOK_A}`);
  await expect(page.locator('.mega-col')).toHaveCount(0);
});

test.describe('on a phone', () => {
  test.use({ viewport: { width: 390, height: 844 }, screen: { width: 390, height: 844 } });
  test('/mega/{book} on a phone opens the ordinary reader for that book instead', async ({ page }) => {
    await page.goto(`/mega/${BOOK_A}`, { waitUntil: 'domcontentloaded' });
    await expect(page).toHaveURL(new RegExp(`/${BOOK_A}(#|$)`), { timeout: 15000 });
    expect(new URL(page.url()).pathname).toBe(`/${BOOK_A}`);
    await expect(page.locator('.main-content').first()).toBeVisible({ timeout: 15000 });
    // …and the settings panel offers no MEGA button there.
    await expect(page.locator('.main-content p').first()).toBeVisible({ timeout: 20000 });
    await openSettings(page);
    await expect(page.locator('#settings-container #scrollModeButton')).toBeVisible();
    await expect(page.locator('#settings-container #megaModeButton')).toBeHidden();
  });
});

test.describe('on a tablet', () => {
  test.use({ viewport: { width: 1024, height: 768 }, screen: { width: 1024, height: 768 } });
  test('/mega/{book} on an iPad-sized screen stays the wide reader', async ({ page }) => {
    await page.goto(`/mega/${BOOK_A}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.mega-col')).toHaveCount(1, { timeout: 15000 });
    expect(new URL(page.url()).pathname).toBe(`/mega/${BOOK_A}`);
  });
});
