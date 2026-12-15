# Instructions

- Following Playwright test failed.
- Explain why, be concise, respect Playwright best practices.
- Provide a snippet of code with the fix, if possible.

# Test info

- Name: tests/e2e/specs/workflows/mega-reader.spec.js >> "See in source text" lands ON the cited passage, even deep in a long book
- Location: tests/e2e/specs/workflows/mega-reader.spec.js:624:1

# Error details

```
Error: page.goto: Protocol error (Page.navigate): Cannot navigate to invalid URL
Call log:
  - navigating to "/mega/book_e2e_mega_c", waiting until "domcontentloaded"

```

# Test source

```ts
  12  | //   card first — the container's content, every citer listed, every card under an overlapped
  13  | //   underline — and only the card's link opens another book · two connected books: either end
  14  | //   lights the band and never opens a third column; a poly passage pairs with the open citer ·
  15  | //   every hypercite between side-by-side books is banded both ways (overlapped underlines too) ·
  16  | //   a book already open anywhere is scrolled, never opened twice; ?open= restores · the opened
  17  | //   book gets a cross-column band, ✕ restores the rails · the page wears the framed reader's theme · panels drag-resize and the
  18  | //   width persists.
  19  | //
  20  | // Every test also records SPEED into tests/e2e/test-results/mega-reader-perf.json (timings,
  21  | // long tasks while scrolling) and asserts generous budgets — loose enough not to flake on a dev
  22  | // server, tight enough to catch a regression back to the slow builds this suite was written
  23  | // against. Numbers to compare across runs are printed at the end.
  24  | //
  25  | // Fixture: `php artisan e2e:seed-mega-reader` (beforeAll, idempotent, resets prior runs).
  26  | // Server rules: tests/Feature/MegaReader/*. Unit rules: tests/javascript/megaReader/*.
  27  | //
  28  | // Manual suite (npm run test:e2e) — not CI.
  29  | 
  30  | import { test, expect } from '@playwright/test';
  31  | import { execSync } from 'node:child_process';
  32  | import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
  33  | import { resolve } from 'node:path';
  34  | import { readSubBookData, readAnnotations } from '../../helpers/backendRead.js';
  35  | 
  36  | const APP_ROOT = resolve(import.meta.dirname, '../../../..');
  37  | const PERF_FILE = resolve(import.meta.dirname, '../../test-results/mega-reader-perf.json');
  38  | const BOOK_A = 'book_e2e_mega_a';
  39  | const BOOK_B = 'book_e2e_mega_b';
  40  | const HYPERCITE = 'hypercite_e2emega';
  41  | const HYPERCITE_POLY = 'hypercite_e2emegapoly';
  42  | const BOOK_C = 'book_e2e_mega_c';
  43  | const HYPERCITE_OVER = 'hypercite_e2emegaover';
  44  | const HYPERCITE_BACK = 'hypercite_e2emegaback';
  45  | const HYPERCITE_WIDE = 'hypercite_e2emegawide';
  46  | const DEEP_CITATION_REF = 'Ref1790000000001_e2ed';
  47  | const FN_CITATION_REF = 'Ref1790000000002_e2ef';
  48  | const NOTE_FN_CITATION_REF = 'Ref1790000000003_e2eg';
  49  | const HYPERCITE_NARROW = 'hypercite_e2emeganarrow';
  50  | const HYPERCITE_DEEP = 'hypercite_e2emegadeep';
  51  | // Mirrors SeedE2eMegaReader: a footnote on every paragraph divisible by 2 or 3 (lines 2..1100).
  52  | const FOOTNOTES = 733;
  53  | 
  54  | // Budgets (ms). Generous for a Vite dev server; see the perf report for the real numbers.
  55  | const BUDGET = {
  56  |   railMounted: 15000,
  57  |   wholeBookListed: 20000,
  58  |   expandCard: 2500,
  59  |   enterEdit: 2000,
  60  |   exitEditSaved: 8000,
  61  |   nestedOpen: 6000,
  62  |   // A footnote inserted in a nested note — with the server held 3s, so a wait on it fails.
  63  |   nestedFootnote: 1500,
  64  |   // Long tasks (main-thread blocks >50ms) accumulated while scrolling for ~2s.
  65  |   scrollLongTaskTotal: 600,
  66  | };
  67  | 
  68  | test.describe.configure({ mode: 'serial', timeout: 180000 });
  69  | test.use({ viewport: { width: 1700, height: 1000 }, serviceWorkers: 'block' });
  70  | 
  71  | test.beforeAll(() => {
  72  |   execSync('php artisan e2e:seed-mega-reader', { cwd: APP_ROOT, stdio: 'pipe' });
  73  | });
  74  | // The reader restores the server-saved reading position on load (and holds it while the book
  75  | // settles), so a test that scrolled would start the next one mid-book. Forget positions before
  76  | // each test AND never save one: a closing page's unload save can land after the reset. Nothing
  77  | // here tests reading positions (tests/e2e/specs/reader/reading-position-save.spec.js does).
  78  | test.beforeEach(async ({ page }) => {
  79  |   execSync('php artisan e2e:seed-mega-reader --positions-only', { cwd: APP_ROOT, stdio: 'pipe' });
  80  |   await page.route(/\/reading-position(\?|$)/, (route) => (route.request().method() === 'POST'
  81  |     ? route.fulfill({ status: 200, contentType: 'application/json', body: '{"success":true}' })
  82  |     : route.continue()));
  83  | });
  84  | 
  85  | // ── perf report ──────────────────────────────────────────────
  86  | 
  87  | const perf = {};
  88  | function record(name, ms) {
  89  |   perf[name] = Math.round(ms);
  90  |   test.info().annotations.push({ type: 'perf', description: `${name}: ${Math.round(ms)}ms` });
  91  | }
  92  | test.afterAll(() => {
  93  |   mkdirSync(resolve(PERF_FILE, '..'), { recursive: true });
  94  |   let history = [];
  95  |   try { history = JSON.parse(readFileSync(PERF_FILE, 'utf8')); } catch { history = []; }
  96  |   history.push({ at: new Date().toISOString(), ...perf });
  97  |   writeFileSync(PERF_FILE, JSON.stringify(history.slice(-20), null, 2));
  98  |   // eslint-disable-next-line no-console
  99  |   console.log('\n[mega-reader perf]', JSON.stringify(perf, null, 2));
  100 | });
  101 | 
  102 | // ── helpers ──────────────────────────────────────────────────
  103 | 
  104 | /**
  105 |  * Open /mega/{book}; returns { frame, t0 } once the framed reader's rail exists AND the reader's
  106 |  * loading overlay has gone. The overlay (#initial-navigation-overlay) covers the whole frame —
  107 |  * the rail included — until the reader settles, and a wheel landing on it is (rightly) handed to
  108 |  * the text by the wheel forwarder: gesture before that and you are testing the overlay.
  109 |  */
  110 | async function openMega(page, book = BOOK_A) {
  111 |   const t0 = Date.now();
> 112 |   await page.goto(`/mega/${book}`, { waitUntil: 'domcontentloaded' });
      |              ^ Error: page.goto: Protocol error (Page.navigate): Cannot navigate to invalid URL
  113 |   let frame = null;
  114 |   await expect(async () => {
  115 |     frame = page.frames().find((f) => f.parentFrame() && f.url().includes(`/${book}`));
  116 |     expect(frame, 'book frame').toBeTruthy();
  117 |     expect(await frame.locator('#mega-rail').count()).toBe(1);
  118 |   }).toPass({ timeout: BUDGET.railMounted });
  119 |   await expect.poll(() => frame.evaluate(() => {
  120 |     const o = document.getElementById('initial-navigation-overlay');
  121 |     if (!o) return true;
  122 |     const cs = getComputedStyle(o);
  123 |     return cs.display === 'none' || cs.visibility === 'hidden' || cs.opacity === '0';
  124 |   }), { timeout: BUDGET.railMounted, message: 'the reader finished loading' }).toBe(true);
  125 |   if (!perf.readerReady) perf.readerReady = Date.now() - t0;
  126 |   return { frame, t0 };
  127 | }
  128 | 
  129 | const cardCount = (frame, kind) => frame.locator(`.mega-rail-col[data-level="0"] .mega-card.mega-kind-${kind}`).count();
  130 | 
  131 | /** Install a long-task recorder in a frame; returns a reader for the total/max since install. */
  132 | async function trackLongTasks(frame) {
  133 |   await frame.evaluate(() => {
  134 |     window.__megaLongTasks = [];
  135 |     try {
  136 |       new PerformanceObserver((list) => {
  137 |         for (const e of list.getEntries()) window.__megaLongTasks.push(e.duration);
  138 |       }).observe({ type: 'longtask', buffered: false });
  139 |     } catch { /* unsupported */ }
  140 |   });
  141 |   return async () => frame.evaluate(() => {
  142 |     const d = window.__megaLongTasks || [];
  143 |     window.__megaLongTasks = [];
  144 |     return { total: d.reduce((a, b) => a + b, 0), max: d.length ? Math.max(...d) : 0, count: d.length };
  145 |   });
  146 | }
  147 | 
  148 | async function wheelOver(page, frame, selector, deltaY, times) {
  149 |   const box = await frame.locator(selector).first().boundingBox();
  150 |   const x = box.x + box.width / 2;
  151 |   const y = box.y + Math.min(box.height / 2, 400);
  152 |   await page.mouse.move(x, y);
  153 |   for (let i = 0; i < times; i++) {
  154 |     await page.mouse.wheel(0, deltaY);
  155 |     await page.waitForTimeout(60);
  156 |   }
  157 | }
  158 | 
  159 | /** Select [start,end) of the first text in `selector` (inside the frame) and fire mouseup. */
  160 | async function selectIn(frame, selector, start, end) {
  161 |   await frame.evaluate(([sel, s, e]) => {
  162 |     const root = document.querySelector(sel);
  163 |     const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  164 |     let t = walker.nextNode();
  165 |     while (t && t.data.trim().length < e) t = walker.nextNode();
  166 |     const r = document.createRange();
  167 |     r.setStart(t, s);
  168 |     r.setEnd(t, e);
  169 |     const selection = window.getSelection();
  170 |     selection.removeAllRanges();
  171 |     selection.addRange(r);
  172 |     document.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
  173 |   }, [selector, start, end]);
  174 | }
  175 | 
  176 | /** Put the caret at the end of the first node inside `selector` (inside the frame). */
  177 | async function placeCaretAtEnd(frame, selector) {
  178 |   await frame.evaluate((sel) => {
  179 |     const root = document.querySelector(sel);
  180 |     const p = root.querySelector('[data-node-id]') || root;
  181 |     const r = document.createRange();
  182 |     r.selectNodeContents(p);
  183 |     r.collapse(false);
  184 |     const s = window.getSelection();
  185 |     s.removeAllRanges();
  186 |     s.addRange(r);
  187 |   }, selector);
  188 | }
  189 | 
  190 | /**
  191 |  * A hypercite in the TEXT opens its card first (the container's content — every citer listed)
  192 |  * and nothing opens yet; the card's own link then opens the other book. Returns that card.
  193 |  */
  194 | async function viaCard(page, frame, anchor, linkSel) {
  195 |   const before = await page.locator('.mega-col').count();
  196 |   await anchor.click();
  197 |   const card = frame.locator('.mega-card.is-expanded.is-pinned');
  198 |   await expect(card).toBeVisible({ timeout: 10000 });
  199 |   await expect(card.locator(linkSel).first()).toBeVisible({ timeout: 10000 });
  200 |   expect(await page.locator('.mega-col').count(), 'a text click opens the card, not a column').toBe(before);
  201 |   await card.locator(linkSel).first().click();
  202 |   return card;
  203 | }
  204 | 
  205 | // ── tests ────────────────────────────────────────────────────
  206 | 
  207 | test('the rail lists the whole book and bands what is on screen', async ({ page }) => {
  208 |   const { frame, t0 } = await openMega(page);
  209 |   record('railMounted', Date.now() - t0);
  210 |   const loadTasks = await trackLongTasks(frame);
  211 | 
  212 |   // Every footnote of the book — far more than the first rendered chunk holds.
```