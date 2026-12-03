// /maintainer/hypercites — a LONG review session, the way a person actually works the
// console: click a row, look at both panes, step occurrences, reject with a reason, click the
// next row, and keep going for laps, then flick between rows faster than the panes can load.
// The complaint it exists for: "after a while I need a full refresh". So it checks, at every
// stop, that the RIGHT TWO BOOKS are in the two panes, scrolled to the right nodes, with the
// evidence marked; and across the session that nothing piles up (frame documents, listeners,
// DOM, heap, outstanding timers, requests that never finish) and nothing errors (page errors,
// console errors from ANY frame, 4xx/5xx/429, laravel.log).
//
// Fixture: `php artisan e2e:seed-hypercite-soak` (reset before each test; prints the candidate
// manifest the assertions read) — 3 cited books, 6 citing books, 10 candidates shaped to make
// the panes do every kind of switch. See the command's docblock.
//
// Two variants: service worker BLOCKED (parity with hypercite-console.spec.js) and service
// worker ON — prod users run with it on, so that one is the real condition, not a bonus.
// CDP metrics (documents/listeners/heap) are Chromium-only; every other gate runs under the
// webkit config too (Safari-blank panes were a prod bug).
//
// Manual suite (npm run test:e2e) — not CI.

import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { resolve } from 'node:path';
import { listenerMonitorScript } from '../../helpers/listenerMonitor.js';
import { snapshotLaravelLog, readLaravelLogSince, findLaravelErrors } from '../../helpers/laravelLog.js';

const APP_ROOT = resolve(import.meta.dirname, '../../../..');
const READING_PACE_MS = 700;
const FLICK_MS = 250;
const PANE_TIMEOUT = 30000; // one pane self-heal cycle (8s watchdog + reload) fits inside

// Console errors that are allowed, each with the reason it is not a defect. Starts empty:
// add an entry only with a reason that would convince a reviewer.
const CONSOLE_ERROR_ALLOWLIST = [
  {
    pattern: /cloudflareinsights\.com\/cdn-cgi\/rum due to access control checks/,
    reason: 'third-party Cloudflare Web Analytics beacon; the local origin is not behind Cloudflare, so WebKit reports its RUM POST as a CORS failure',
  },
];

// Page errors that are allowed. WebKit rejects a document's in-flight module imports when its
// frame is re-pointed mid-boot (every flick does that to a pane), and those rejections surface
// as unhandled in the DYING document. Harmless ONLY because the deploy self-heal no longer acts
// on them — which this spec asserts separately (no heal reload, no budget spent) — and because a
// live pane with a genuinely broken module would fail expectPanes instead.
const PAGE_ERROR_ALLOWLIST = [
  { pattern: /^Unhandled Promise Rejection: TypeError: Importing a module script failed\./, reason: 'WebKit aborts a re-pointed frame\'s imports' },
  ...CONSOLE_ERROR_ALLOWLIST, // the Cloudflare beacon's CORS failure arrives on either channel
];

test.describe.configure({ mode: 'serial', timeout: 15 * 60 * 1000 });

function seed() {
  const out = execSync('php artisan e2e:seed-hypercite-soak', { cwd: APP_ROOT, stdio: 'pipe' }).toString();
  const line = out.split('\n').find((l) => l.startsWith('MANIFEST '));
  if (!line) throw new Error(`seeder printed no manifest:\n${out}`);
  return JSON.parse(line.slice('MANIFEST '.length));
}

/**
 * Top-window timer accounting: outstanding timeouts/intervals by call site, and how many
 * fired. The panes (panes.ts) schedule their watchdogs and mark pollers from the top window,
 * so a selection that leaves timers behind shows up here.
 */
const timerScript = () => {
  if (window.top !== window || window.__hxTimers) return;
  const live = new Map();
  const firedBySite = {};
  let created = 0;
  let fired = 0;
  const site = () => (new Error().stack || '').split('\n').slice(3, 5)
    .map((l) => l.trim().replace(/\?[^:)]*/g, '').replace(/^at /, '')).join(' < ');
  const oST = window.setTimeout.bind(window);
  const oCT = window.clearTimeout.bind(window);
  const oSI = window.setInterval.bind(window);
  const oCI = window.clearInterval.bind(window);
  const note = (where) => { fired++; firedBySite[where] = (firedBySite[where] || 0) + 1; };
  window.setTimeout = function (fn, delay, ...args) {
    created++;
    const where = site();
    let id;
    const wrapped = typeof fn === 'function'
      ? function (...a) { live.delete(id); note(where); return fn.apply(this, a); }
      : fn;
    id = oST(wrapped, delay, ...args);
    live.set(id, { where, kind: 't' });
    return id;
  };
  window.clearTimeout = function (id) { live.delete(id); return oCT(id); };
  window.setInterval = function (fn, delay, ...args) {
    created++;
    const where = site();
    const wrapped = typeof fn === 'function'
      ? function (...a) { note(where); return fn.apply(this, a); }
      : fn;
    const id = oSI(wrapped, delay, ...args);
    live.set(id, { where, kind: 'i' });
    return id;
  };
  window.clearInterval = function (id) { live.delete(id); return oCI(id); };
  window.__hxTimers = {
    snapshot() {
      const bySite = {};
      let intervals = 0;
      for (const { where, kind } of live.values()) {
        bySite[where] = (bySite[where] || 0) + 1;
        if (kind === 'i') intervals++;
      }
      return { created, fired, live: live.size, intervals, bySite, firedBySite: { ...firedBySite } };
    },
  };
};

/** Everything that went wrong during the session, from every frame. */
function startCollectors(page) {
  const c = { pageErrors: [], consoleErrors: [], consoleWarnings: [], badResponses: [], inflight: new Map(), downloads: [] };
  const frameOf = (f) => { try { return f?.url() ?? '?'; } catch { return '?'; } };
  page.on('pageerror', (err) => c.pageErrors.push(String(err.stack || err).slice(0, 600)));
  page.on('console', (msg) => {
    const where = msg.location()?.url ?? '';
    const entry = `${msg.text().slice(0, 400)}  @ ${where}`;
    if (msg.type() === 'error') c.consoleErrors.push(entry);
    else if (msg.type() === 'warning') c.consoleWarnings.push(entry);
  });
  page.on('response', (res) => {
    if (res.status() >= 400) c.badResponses.push(`${res.status()} ${res.request().method()} ${res.url()}  (frame ${frameOf(res.frame())})`);
  });
  page.on('request', (req) => c.inflight.set(req, `${req.method()} ${req.url()}`));
  page.on('requestfinished', (req) => c.inflight.delete(req));
  page.on('requestfailed', (req) => c.inflight.delete(req));
  // A pane replaced mid-load takes its unfinished requests with it, and Playwright reports
  // neither finished nor failed for those — they are gone, not hanging. When a frame commits a
  // new document, forget the requests its previous document left open.
  page.on('framenavigated', (frame) => {
    for (const req of c.inflight.keys()) {
      let same = false;
      try { same = req.frame() === frame; } catch { /* detached */ }
      if (same && !req.isNavigationRequest()) c.inflight.delete(req);
    }
  });
  page.on('download', (d) => c.downloads.push(d.suggestedFilename()));
  return c;
}

function diag(c) {
  return [
    `page errors (${c.pageErrors.length}):\n  ${c.pageErrors.join('\n  ') || '-'}`,
    `console errors (${c.consoleErrors.length}):\n  ${c.consoleErrors.slice(-15).join('\n  ') || '-'}`,
    `bad responses (${c.badResponses.length}):\n  ${c.badResponses.slice(-15).join('\n  ') || '-'}`,
  ].join('\n');
}

async function frameHrefs(page) {
  return page.evaluate(() => ['hx-citing', 'hx-cited'].map((id) => {
    try { return document.getElementById(id).contentWindow.location.href; } catch { return '?'; }
  }));
}

/**
 * The two panes show THIS candidate: the right book in each frame (the reader renders
 * <main id="{book}">), the target nodes present, the evidence marked — and on the cited side
 * exactly ONE mark, on the current occurrence's node (a leftover mark from the previous
 * occurrence or a previous candidate fails here). Returns ms until both panes were ready.
 */
async function expectPanes(page, c, cand, occ) {
  const t0 = Date.now();
  const citing = page.frameLocator('#hx-citing');
  const cited = page.frameLocator('#hx-cited');
  try {
    await expect(page.locator('#hx-citing-label')).toContainText(cand.citing_title);
    await expect(page.locator('#hx-cited-label')).toContainText(cand.cited_title);
    await expect(citing.locator(`main.main-content[id="${cand.citing_book}"]`)).toBeAttached({ timeout: PANE_TIMEOUT });
    await expect(cited.locator(`main.main-content[id="${cand.cited_book}"]`)).toBeAttached({ timeout: PANE_TIMEOUT });

    const citingMark = citing.locator(`[data-node-id="${cand.quote_node_id}"] mark[data-hx-mark]`);
    await expect(citingMark.first()).toBeVisible({ timeout: PANE_TIMEOUT });
    if (cand.quote_kind === 'inline') await expect(citingMark.first()).toContainText(cand.quote);

    const citedMark = cited.locator(`[data-node-id="${cand.cited_nodes[occ]}"] mark[data-hx-mark]`);
    await expect(citedMark).toBeVisible({ timeout: PANE_TIMEOUT });
    await expect(citedMark).toContainText(cand.quote);
    await expect(cited.locator('mark[data-hx-mark]')).toHaveCount(1);
  } catch (err) {
    throw new Error(
      `panes wrong for ${cand.citing_book} → ${cand.cited_book} (occurrence ${occ}).\n`
      + `frame hrefs: ${JSON.stringify(await frameHrefs(page))}\n${diag(c)}`,
      { cause: err },
    );
  }
  return Date.now() - t0;
}

async function metrics(page, cdp, label) {
  // Let the panes' grace-window pollers finish before counting what is LEFT.
  await page.waitForTimeout(3000);
  const out = { label, at: Date.now() };
  if (cdp) {
    await cdp.send('HeapProfiler.collectGarbage');
    const { metrics: m } = await cdp.send('Performance.getMetrics');
    const pick = (n) => m.find((x) => x.name === n)?.value;
    Object.assign(out, {
      documents: pick('Documents'), frames: pick('Frames'), jsEventListeners: pick('JSEventListeners'),
      nodes: pick('Nodes'), heapMB: Math.round((pick('JSHeapUsedSize') ?? 0) / 1048576 * 10) / 10,
    });
  }
  Object.assign(out, await page.evaluate(async () => {
    const l = window.__listenerMonitor?.snapshot() ?? {};
    let idb = [];
    try { idb = (await indexedDB.databases()).map((d) => d.name); } catch { /* webkit */ }
    return {
      timers: window.__hxTimers?.snapshot(),
      topListeners: Object.values(l).reduce((a, b) => a + b, 0),
      historyLength: history.length,
      sessionKeys: sessionStorage.length,
      localKeys: localStorage.length,
      idb,
      topNodes: document.getElementsByTagName('*').length,
    };
  }));
  return out;
}

const median = (xs) => { const s = [...xs].sort((a, b) => a - b); return s.length ? s[Math.floor(s.length / 2)] : 0; };

for (const variant of [
  { name: 'service worker blocked', serviceWorkers: 'block' },
  { name: 'service worker on', serviceWorkers: 'allow' },
]) {
  test.describe(`hypercite review soak — ${variant.name}`, () => {
    test.use({ serviceWorkers: variant.serviceWorkers });

    test('laps of select → occurrences → reject → next keep both panes right, and nothing piles up', async ({ page, browserName }, testInfo) => {
      const manifest = seed();
      const byId = new Map(manifest.candidates.map((x) => [x.id, x]));
      const occIndex = new Map(manifest.candidates.map((x) => [x.id, 0]));
      const rejected = new Set();
      const logMark = snapshotLaravelLog();

      await page.addInitScript(listenerMonitorScript);
      await page.addInitScript(timerScript);
      const c = startCollectors(page);
      const cdp = browserName === 'chromium' ? await page.context().newCDPSession(page) : null;
      if (cdp) await cdp.send('Performance.enable');

      await page.goto(`/maintainer/hypercites/${manifest.slug}`);
      await expect(page.locator('#hx-title')).toContainText('E2E Hypercite Soak Journal');
      const rows = page.locator('#hx-candidates-list .hx-row');
      await expect(rows).toHaveCount(manifest.candidates.length);
      const order = await rows.evaluateAll((els) => els.map((e) => e.dataset.id));

      const timeline = [];
      const readyMs = { 1: [], 2: [], 3: [] };
      const select = async (id) => {
        await page.locator(`#hx-candidates-list .hx-row[data-id="${id}"]`).click();
      };

      // ── Lap 1: reading pace, every row; occurrences stepped; every third row rejected ──
      for (let i = 0; i < order.length; i++) {
        const id = order[i];
        const cand = byId.get(id);
        await select(id);
        readyMs[1].push(await expectPanes(page, c, cand, occIndex.get(id)));
        await page.waitForTimeout(READING_PACE_MS);

        if (cand.cited_nodes.length > 1) {
          for (const delta of [1, 1, -1]) {
            await page.locator(delta > 0 ? '#hx-occ-next' : '#hx-occ-prev').click();
            occIndex.set(id, occIndex.get(id) + delta);
            await expect(page.locator('#hx-occ-count')).toContainText(`${occIndex.get(id) + 1} / ${cand.cited_nodes.length}`);
            readyMs[1].push(await expectPanes(page, c, cand, occIndex.get(id)));
            await page.waitForTimeout(READING_PACE_MS);
          }
        }

        if (i % 3 === 2) {
          const downloadsBefore = c.downloads.length;
          await page.locator('#hx-expected-quote').fill(`soak lap 1 row ${i + 1}`);
          await page.locator('#hx-reject-note').fill('soak test');
          await page.locator('#hx-reject').click();
          await expect(page.locator('#hx-selected-status')).toContainText('✕ rejected', { timeout: 15000 });
          await expect.poll(() => c.downloads.length, { timeout: 15000 }).toBe(downloadsBefore + 1);
          // HyperciteCaseBuilder::filename slugs the book id (Str::slug: `_` → `-`).
          const slug = cand.citing_book.slice(0, 40).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
          expect(c.downloads.at(-1)).toBe(`hypercite-case-${slug}-${id.slice(0, 8)}.json`);
          // The default filter is `matched`: the rejected row leaves the list.
          await expect(page.locator(`#hx-candidates-list .hx-row[data-id="${id}"]`)).toHaveCount(0, { timeout: 15000 });
          rejected.add(id);
          // The panes must survive the reject (list re-render + download navigation).
          await expectPanes(page, c, cand, occIndex.get(id));
        }
      }
      timeline.push(await metrics(page, cdp, 'after lap 1'));

      const remaining = order.filter((id) => !rejected.has(id));
      await expect(rows).toHaveCount(remaining.length);

      // ── Laps 2 and 3: reading pace over what is left, then a flick burst ──
      for (const lap of [2, 3]) {
        for (const id of remaining) {
          await select(id);
          readyMs[lap].push(await expectPanes(page, c, byId.get(id), occIndex.get(id)));
          await page.waitForTimeout(READING_PACE_MS);
        }

        // Flick: alternate cited books faster than a reader can load, then STOP. The panes
        // must converge on the last click and STAY there past every watchdog (2s, 8s) and
        // mark poller (~20s) the earlier clicks started.
        const flick = [];
        for (const id of [...remaining, ...remaining.slice().reverse()]) {
          if (flick.length && byId.get(flick.at(-1)).cited_book === byId.get(id).cited_book) continue;
          flick.push(id);
        }
        for (const id of flick) {
          await select(id);
          await page.waitForTimeout(FLICK_MS);
        }
        const last = byId.get(flick.at(-1));
        await expectPanes(page, c, last, occIndex.get(last.id));
        await page.waitForTimeout(22000);
        await expectPanes(page, c, last, occIndex.get(last.id));

        timeline.push(await metrics(page, cdp, `after lap ${lap}`));
      }

      // ── Quiet: nobody touches anything. Nothing should still be firing or in flight. ──
      await page.waitForTimeout(25000);
      const quietStart = await page.evaluate(() => window.__hxTimers.snapshot());
      await page.waitForTimeout(5000);
      const quietEnd = await page.evaluate(() => window.__hxTimers.snapshot());
      const quietFires = {};
      for (const [where, n] of Object.entries(quietEnd.firedBySite)) {
        const d = n - (quietStart.firedBySite[where] ?? 0);
        if (d > 0) quietFires[where] = d;
      }
      const stillInflight = [...c.inflight.values()];
      const healState = await page.evaluate(() => ({
        n: sessionStorage.getItem('hl_chunk_reload_n'),
        at: sessionStorage.getItem('hl_chunk_reload'),
      }));

      const laravelErrors = findLaravelErrors(readLaravelLogSince(logMark));
      const report = {
        variant: variant.name, timeline, readyMs, quietFires, quietLiveTimers: quietEnd.bySite,
        stillInflight, healState, laravelErrors, consoleWarnings: c.consoleWarnings, badResponses: c.badResponses,
        consoleErrors: c.consoleErrors, pageErrors: c.pageErrors, downloads: c.downloads,
      };
      await testInfo.attach('soak-report.json', { body: JSON.stringify(report, null, 2), contentType: 'application/json' });
      console.log(`[soak ${variant.name}] ${JSON.stringify({ timeline, readyMs, quietFires, quietLiveTimers: quietEnd.bySite, stillInflight })}`);

      // ── Gates ──
      const unexplainedPageErrors = c.pageErrors.filter((e) => !PAGE_ERROR_ALLOWLIST.some((a) => a.pattern.test(e)));
      expect(unexplainedPageErrors, diag(c)).toEqual([]);
      // The deploy self-heal never fired: an aborted import in a re-pointed pane is not a broken
      // deploy. Its budget lives in sessionStorage, which the console and both panes share.
      expect(healState, 'deploy self-heal fired during the session').toEqual({ n: null, at: null });
      const unexplained = c.consoleErrors.filter((e) => !CONSOLE_ERROR_ALLOWLIST.some((a) => a.pattern.test(e)));
      expect(unexplained, diag(c)).toEqual([]);
      expect(c.badResponses, diag(c)).toEqual([]);
      expect(laravelErrors).toEqual([]);
      expect(stillInflight, 'requests still in flight after a 30s quiet').toEqual([]);

      // Accumulation, lap 1 → lap 3.
      const [l1, , l3] = timeline;
      if (cdp) {
        // Two live frames + the top document; anything beyond a little slack is a detached
        // document something still holds (a pane's old reader kept alive by a reference).
        expect(l3.documents, JSON.stringify(timeline)).toBeLessThanOrEqual(l3.frames + 2);
        expect(l3.jsEventListeners, JSON.stringify(timeline)).toBeLessThanOrEqual(l1.jsEventListeners * 1.15 + 20);
        expect(l3.nodes, JSON.stringify(timeline)).toBeLessThanOrEqual(l1.nodes * 1.15 + 200);
        expect(l3.heapMB, JSON.stringify(timeline)).toBeLessThanOrEqual(l1.heapMB * 1.5 + 10);
      }
      expect(l3.topListeners, JSON.stringify(timeline)).toBeLessThanOrEqual(l1.topListeners + 5);
      expect(l3.topNodes, JSON.stringify(timeline)).toBeLessThanOrEqual(l1.topNodes + 50);
      // A settled console leaves no pane timers behind, and nothing keeps firing while idle.
      expect(quietEnd.live, JSON.stringify(quietEnd.bySite)).toBeLessThanOrEqual(5);
      expect(Object.values(quietFires).reduce((a, b) => a + b, 0), JSON.stringify(quietFires)).toBeLessThanOrEqual(5);
      // And it does not get slower the longer you work.
      expect(median(readyMs[3]), JSON.stringify(readyMs)).toBeLessThanOrEqual(median(readyMs[1]) * 2 + 500);
    });
  });
}
