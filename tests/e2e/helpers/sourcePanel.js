// @ts-check
//
// Shared helpers for driving the reader's SOURCE PANEL (#cloudRef →
// #source-container) and for measuring whether its controls MOVE after it
// opens — the "I went to tap a button and it jumped" class of bug.
//
//   openSourcePanel(page, { tap })   — one real gesture, after ButtonRegistry has
//                                      bound #cloudRef (no retry-click loop that
//                                      would hide a deaf button)
//   closeSourcePanel(page, via)      — a REAL close (Escape / overlay), never the
//                                      class edit elementProbes.closeAnyContainer does
//   armStabilityTracker(page)        — call BEFORE the open gesture; records every
//                                      control's position (container-relative) at
//                                      the instant .open lands, then samples every
//                                      animation frame until collected
//   collectStability(page, opts)     — stop sampling, return { openMs, controls,
//                                      appearedLate, moved, shifts }, and write it to
//                                      test-results/source-panel-audit/<name>.json
//   slowLateEndpoints(page, scenario, delayMs) — fulfil the endpoints the panel
//                                      reads AFTER it is visible, late, with a chosen
//                                      answer (so late reveals are deterministic
//                                      rather than hidden by a fast dev box)
//   throttleCpu(page, rate)          — CDP CPU throttling (phone-class device)

import { expect } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'fs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';

const HERE = dirname(fileURLToPath(import.meta.url));
export const AUDIT_DIR = resolve(HERE, '../test-results/source-panel-audit');

/** Wait until ButtonRegistry has bound #cloudRef — the readiness marker cloudRefButton.ts stamps. */
export async function waitForSourceButton(page) {
  await page.waitForSelector('#cloudRef[data-source-listener-attached="true"]', { state: 'attached', timeout: 20_000 });
}

/**
 * Open the panel with ONE gesture. `tap` uses a real touch tap (phone/tablet
 * projects); otherwise a real mouse click. Returns once `.open` is on.
 */
export async function openSourcePanel(page, { tap = false, settle = true } = {}) {
  await waitForSourceButton(page);
  if (tap) await page.tap('#cloudRef');
  else await page.click('#cloudRef');
  await page.waitForSelector('#source-container.open', { timeout: 15_000 });
  // The panel slides in (CSS transform transition). A gesture aimed inside it
  // before the slide ends lands off-screen — wait for the transition to finish.
  // (Stability measurement passes settle:false: it watches the slide itself.)
  if (settle) {
    await page.waitForFunction(() => (document.getElementById('source-container')?.getAnimations?.() ?? []).length === 0, null, { timeout: 5000 });
  }
}

/** A real close. Escape twice when the edit form may be open (first Escape can land in a field). */
export async function closeSourcePanel(page, via = 'escape') {
  if (via === 'overlay') {
    await page.locator('#source-overlay').click({ position: { x: 5, y: 5 } });
  } else {
    await page.keyboard.press('Escape');
  }
  await page.waitForFunction(() => !document.querySelector('#source-container.open'), null, { timeout: 10_000 });
}

/**
 * Install the in-page tracker. Everything is container-relative: the panel
 * SLIDES in (transform), so viewport coordinates move for every control during
 * the animation, which is not the bug. What matters is a control moving
 * RELATIVE TO THE PANEL — content arriving above it, a sibling appearing in its
 * row — or appearing after the panel was already on screen.
 */
export async function armStabilityTracker(page) {
  await page.evaluate(() => {
    const w = /** @type {any} */ (window);
    if (w.__sourcePanelStability?.raf) cancelAnimationFrame(w.__sourcePanelStability.raf);

    const CONTROL_SEL = 'button, a[href], [role="button"], select, input, summary';
    // The first frames after .open: the panel is still off-screen sliding in
    // (0.3s transform), so a control settling then is not under anyone's finger.
    const SETTLE_GRACE_MS = 100;
    const container = document.getElementById('source-container');
    const state = {
      t0: performance.now(),
      // The INPUT time of the gesture (event.timeStamp is when the browser
      // created the event, so a main thread busy booting the page counts
      // against the open — that wait is what a reader feels).
      pressAt: /** @type {number|null} */ (null),
      openAt: /** @type {number|null} */ (null),
      controls: /** @type {Record<string, any>} */ ({}),
      shifts: /** @type {any[]} */ ([]),
      raf: 0,
      stopped: false,
      observer: /** @type {MutationObserver|null} */ (null),
      offPress: /** @type {null|(() => void)} */ (null),
      po: /** @type {PerformanceObserver|null} */ (null),
    };
    w.__sourcePanelStability = state;

    /** A stable name for a control: its id, else a short structural path. */
    const nameOf = (el) => {
      if (el.id) return `#${el.id}`;
      const parts = [];
      let n = el;
      while (n && n !== container && parts.length < 4) {
        let p = n.tagName.toLowerCase();
        if (n.id) { parts.unshift(`#${n.id} ${p}`.trim()); break; }
        const cls = [...n.classList].slice(0, 2).join('.');
        if (cls) p += `.${cls}`;
        const parent = n.parentElement;
        if (parent) {
          const same = [...parent.children].filter((c) => c.tagName === n.tagName);
          if (same.length > 1) p += `:nth-of-type(${same.indexOf(n) + 1})`;
        }
        parts.unshift(p);
        n = parent;
      }
      return parts.join(' > ');
    };

    const visible = (el) => {
      if (el.closest('[hidden]')) return false;
      const r = el.getBoundingClientRect();
      if (r.width === 0 && r.height === 0) return false;
      const cs = getComputedStyle(el);
      return cs.visibility !== 'hidden' && cs.display !== 'none';
    };

    /**
     * May this control arrive late? Inside a COLLAPSED drawer (Tools, Creator
     * Tools), or the Versions tab — the LAST button of the action bar's left
     * group, so its arrival pushes nothing (asserted separately by the suite).
     */
    const inDrawer = (el) => el.id === 'versions-book' || !!el.closest('#tools-content, #creator-tools-content');

    const sample = () => {
      if (!container) return;
      const c = container.getBoundingClientRect();
      const now = performance.now() - (state.openAt ?? state.t0);
      for (const el of container.querySelectorAll(CONTROL_SEL)) {
        if (el.closest('#edit-form-container')) continue; // the edit form is its own screen
        if (!visible(el)) continue;
        const r = el.getBoundingClientRect();
        const key = nameOf(el);
        // Relative to the panel's CONTENT (a scroll of the panel is not a move).
        const sc = el.closest('.scroller');
        const sr = sc ? sc.getBoundingClientRect() : c;
        const top = sc ? sr.top - sc.scrollTop : c.top;
        const pos = { x: Math.round(r.left - c.left), y: Math.round(r.top - top), w: Math.round(r.width), h: Math.round(r.height) };
        const rec = state.controls[key];
        if (rec && now <= SETTLE_GRACE_MS) {
          // Still inside the opening frames (the panel is sliding in from
          // off-screen; nobody can be aiming at it yet) — re-baseline.
          rec.first = pos; rec.last = pos;
          continue;
        }
        if (!rec) {
          state.controls[key] = { first: pos, last: pos, firstAt: Math.round(now), maxDx: 0, maxDy: 0, drawer: inDrawer(el), label: (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40) };
        } else {
          if (rec.movedAt === undefined && (pos.x !== rec.first.x || pos.y !== rec.first.y)) rec.movedAt = Math.round(now);
          rec.maxDx = Math.max(rec.maxDx, Math.abs(pos.x - rec.first.x));
          rec.maxDy = Math.max(rec.maxDy, Math.abs(pos.y - rec.first.y));
          rec.last = pos;
        }
      }
    };

    const loop = () => {
      if (state.stopped) return;
      sample();
      state.raf = requestAnimationFrame(loop);
    };

    const onPress = (e) => {
      if (state.pressAt === null && e.target instanceof Element && e.target.closest('#cloudRef')) state.pressAt = e.timeStamp;
    };
    for (const type of ['pointerdown', 'touchstart', 'click']) document.addEventListener(type, onPress, { capture: true, once: false });
    state.offPress = () => { for (const type of ['pointerdown', 'touchstart', 'click']) document.removeEventListener(type, onPress, { capture: true }); };

    // Snapshot SYNCHRONOUSLY when .open lands — a MutationObserver callback is a
    // microtask after openContainer's synchronous block, i.e. before first paint.
    if (container) {
      state.observer = new MutationObserver(() => {
        if (state.openAt === null && container.classList.contains('open')) {
          state.openAt = performance.now();
          sample();
          state.raf = requestAnimationFrame(loop);
        }
      });
      state.observer.observe(container, { attributes: true, attributeFilter: ['class'] });
    }

    try {
      state.po = new PerformanceObserver((list) => {
        for (const entry of /** @type {any[]} */ (list.getEntries())) {
          const inside = (entry.sources || []).filter((s) => s.node && container?.contains(s.node));
          if (inside.length === 0) continue;
          state.shifts.push({
            at: Math.round(entry.startTime - (state.openAt ?? state.t0)),
            value: entry.value,
            hadRecentInput: entry.hadRecentInput,
            nodes: inside.map((s) => (s.node.id ? `#${s.node.id}` : s.node.nodeName)).slice(0, 5),
          });
        }
      });
      state.po.observe({ type: 'layout-shift', buffered: false });
    } catch { /* layout-shift unsupported — rect sampling still runs */ }
  });
}

/**
 * Stop sampling after the page has settled, and report.
 *   moved        — controls present at open that moved > tolerance relative to the panel
 *   appearedLate — controls OUTSIDE a collapsed drawer that first became visible
 *                  more than `lateAfterMs` after .open
 */
export async function collectStability(page, { name, settleMs = 2500, tolerancePx = 1, lateAfterMs = 100, testInfo } = {}) {
  await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(settleMs);
  const raw = await page.evaluate(() => {
    const s = /** @type {any} */ (window).__sourcePanelStability;
    if (!s) return null;
    s.stopped = true;
    cancelAnimationFrame(s.raf);
    s.observer?.disconnect();
    s.po?.disconnect();
    s.offPress?.();
    // The app's own hyperlit:source-* measures (perfMarks.ts) — where the open time went.
    const measures = {};
    for (const m of performance.getEntriesByType('measure')) {
      if (m.name.startsWith('hyperlit:source-')) measures[m.name.slice(9)] = Math.round(m.duration);
    }
    return { openMs: s.openAt === null ? null : Math.round(s.openAt - (s.pressAt ?? s.t0)),
      armToPressMs: s.pressAt === null ? null : Math.round(s.pressAt - s.t0), controls: s.controls, shifts: s.shifts, measures };
  });
  expect(raw, 'stability tracker was not armed before the open gesture').not.toBeNull();

  const entries = Object.entries(raw.controls);
  const moved = entries
    .filter(([, r]) => r.firstAt <= lateAfterMs && (r.maxDx > tolerancePx || r.maxDy > tolerancePx))
    .map(([sel, r]) => ({ sel, label: r.label, dx: r.maxDx, dy: r.maxDy, at: r.movedAt, from: r.first, to: r.last }));
  const appearedLate = entries
    .filter(([, r]) => r.firstAt > lateAfterMs && !r.drawer)
    .map(([sel, r]) => ({ sel, label: r.label, at: r.firstAt, pos: r.first }));

  const report = { name, project: testInfo?.project?.name, openMs: raw.openMs, armToPressMs: raw.armToPressMs, measures: raw.measures, moved, appearedLate, shifts: raw.shifts, controls: raw.controls };
  if (name) {
    mkdirSync(AUDIT_DIR, { recursive: true });
    const file = resolve(AUDIT_DIR, `${testInfo?.project?.name ?? 'run'}--${name}.json`);
    writeFileSync(file, JSON.stringify(report, null, 2));
    testInfo?.attachments?.push({ name: 'source-panel-audit', path: file, contentType: 'application/json' });
  }
  return report;
}

/** One-line human summary for assertion messages. */
export function describeInstability(report) {
  const m = report.moved.map((x) => `${x.sel} moved dx=${x.dx} dy=${x.dy} at +${x.at}ms`);
  const l = report.appearedLate.map((x) => `${x.sel} ("${x.label}") appeared +${x.at}ms`);
  return [...m, ...l].join('\n  ') || 'stable';
}

// ── Late endpoints ────────────────────────────────────────────────────────────

const AUDIO_READY = {
  supported: true, state: 'ready', progress: 1, message: null, sections: 3, total_nodes: 3,
  audio_nodes: 3, stale_nodes: 0, generating: false, bytes: 3 * 1048576,
};
const AUDIO_EMPTY = { ...AUDIO_READY, state: 'empty', audio_nodes: 0, bytes: 0 };
const TRANSLATION_OFFER = {
  success: true, available: true, source_lang: 'en', target_lang: 'zh-Hans', target_label: 'Chinese',
  characters: null, estimated_cost: null, logged_in: true, will_be_public: true, running: false, progress: null, existing: null,
};
const TRANSLATION_NONE = { ...TRANSLATION_OFFER, available: false, reason: 'unsupported language' };
const versionsFor = (book) => ({
  success: true, book,
  versions: [
    { book, title: 'This edition', language: 'en', creator: 'x', created_at: null, kind: 'original', is_current: true, translation: null },
    { book: 'book_e2e_other_edition', title: 'Another edition', language: 'en', creator: 'y', created_at: null, kind: 'version', is_current: false, translation: null },
  ],
});

/**
 * Answer the panel's post-open reads late. scenario:
 *   'everything' — audiobook ready, original PDF present, translation offered,
 *                  another edition exists, admin may reconvert (worst case for shifts)
 *   'nothing'    — none of those exist
 * Each answer is delayed by `delayMs`. Service workers must be blocked by the
 * spec (test.use({ serviceWorkers: 'block' })) or page.route never sees these.
 */
export async function slowLateEndpoints(page, { scenario = 'everything', delayMs = 1200 } = {}) {
  const all = scenario === 'everything';
  const later = (fn) => async (route) => { await new Promise((r) => setTimeout(r, delayMs)); await fn(route); };
  const json = (route, body, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
  const requests = /** @type {string[]} */ ([]);
  page.on('request', (req) => requests.push(`${req.method()} ${new URL(req.url()).pathname}`));

  await page.route(/\/api\/book-audio\/[^/]+\/audiobook(\?.*)?$/, later((route) => {
    if (route.request().method() !== 'GET') return route.continue();
    return json(route, all ? AUDIO_READY : AUDIO_EMPTY);
  }));
  await page.route(/\/original\.pdf(\?.*)?$/, later((route) => (all
    ? route.fulfill({ status: 200, contentType: 'application/pdf', body: '' })
    : route.fulfill({ status: 404, body: '' }))));
  await page.route(/\/api\/book-translation\/[^/?]+\/estimate(\?.*)?$/, later((route) => json(route, { success: true, target_lang: 'zh-Hans', characters: 1000, estimated_cost: 0.02 })));
  await page.route(/\/api\/book-translation\/(?!map($|\?))[^/?]+(\?.*)?$/, later((route) => {
    if (route.request().method() !== 'GET') return route.continue();
    return json(route, all ? TRANSLATION_OFFER : TRANSLATION_NONE);
  }));
  await page.route(/\/api\/book-versions\/([^/?]+)(\?.*)?$/, later((route) => {
    const book = decodeURIComponent(new URL(route.request().url()).pathname.split('/').pop() || '');
    return json(route, all ? versionsFor(book) : { success: true, book, versions: [] });
  }));
  await page.route(/\/api\/books\/[^/]+\/reconvert-info(\?.*)?$/, later((route) => json(route, all
    ? { canReconvert: true, canAdminReconvert: true, hasOcrCache: false }
    : { canReconvert: false })));
  // Real answers, just late: likes + the AI-review running probe.
  await page.route(/\/api\/books\/[^/]+\/likes(\?.*)?$/, later((route) => route.continue()));
  await page.route(/\/api\/citation-pipeline\/running\/[^/?]+(\?.*)?$/, later((route) => route.continue()));

  return { requests };
}

/** CDP CPU throttling — 4× is the usual "mid-range phone" setting in Lighthouse. */
export async function throttleCpu(page, rate = 4) {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Emulation.setCPUThrottlingRate', { rate });
  return async () => { await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 }); };
}
