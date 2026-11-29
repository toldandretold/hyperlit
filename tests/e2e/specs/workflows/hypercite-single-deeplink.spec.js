/**
 * Hypercite deep-link fetch-on-demand — the "externally-pasted link to a 'single'
 * hypercite" flow.
 *
 * What this covers: the server's always-on singles filter means a foreign
 * relationshipStatus='single' hypercite is NOT in the bulk sync payloads. A deep link
 * (#hypercite_X) must still render + glow via:
 *   - fresh page load: /initial?target= exemption (server sends the record; the client
 *     pins it in buildInitialChunkParams so applyGateFilter keeps it at render)
 *   - in-SPA nav: internalNav's fetch-on-demand step (find?scope=record → pin →
 *     rebuild embedded arrays → chunk evict/re-render → scroll + glow)
 *   - gate hideAll + re-sync: the pinned= param keeps the target alive server-side
 *
 * FIXTURE (self-seeding): `php artisan e2e:seed-foreign-single` (idempotent) runs in
 * beforeAll and creates a public book owned by a SECOND user, `e2eforeignauthor`,
 * carrying one 'single' hypercite below the fold — the e2e account is never its
 * creator, which is the whole point. E2E_HC_BOOK / E2E_HC_TARGET override it if you
 * want to point at a hand-made row instead.
 */
import { execSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect } from '../../fixtures/navigation.fixture.js';

const APP_ROOT = resolve(import.meta.dirname, '../../../..');
// Defaults mirror App\Console\Commands\SeedE2eForeignSingle::BOOK / HYPERCITE_ID.
const HC_BOOK = process.env.E2E_HC_BOOK || 'book_e2e_foreign_single';
const HC_TARGET = process.env.E2E_HC_TARGET || 'hypercite_e2eforeign1';

// Raw `.ts` imports must target the Vite dev origin (public/hot) — the app
// origin 404s for them (same pattern as reader/reading-position-save.spec.js).
const VITE_ORIGIN = (() => {
  try { return readFileSync(resolve(APP_ROOT, 'public/hot'), 'utf8').trim(); } catch { return null; }
})();

/** Is the hypercite in this page's IndexedDB? Throws if the module can't load. */
const inIdb = (page) => page.evaluate(async ({ book, id, origin }) => {
  const mod = await import(`${origin}/resources/js/indexedDB/hypercites/read.ts`);
  return !!(await mod.getHyperciteFromIndexedDB(book, id));
}, { book: HC_BOOK, id: HC_TARGET, origin: VITE_ORIGIN });

// The target may render as a plain <u id>, an overlapping segment, or a ghost tombstone.
const targetLocator = (page, id) =>
  page.locator(`u[id="${id}"], [data-overlapping*="${id}"], a.open-icon[id="${id}"]`).first();

test.describe('hypercite single deep-link fetch-on-demand', () => {
  test.beforeAll(() => {
    // A failing seed is a real bug — let it throw (fail), never skip.
    if (!process.env.E2E_HC_BOOK) {
      execSync('php artisan e2e:seed-foreign-single', { cwd: APP_ROOT, stdio: 'pipe' });
    }
  });

  test('fresh page load with #hypercite_ hash renders + glows the gated target', async ({ page }) => {
    test.setTimeout(60_000);
    await page.goto(`/${HC_BOOK}#${HC_TARGET}`);
    await page.waitForLoadState('networkidle');

    // The record was gate/singles-filtered from bulk payloads — only the target=
    // exemption can have delivered it. It must be in the DOM…
    await expect(targetLocator(page, HC_TARGET)).toBeAttached({ timeout: 15_000 });
    // …and NOT the "Target not found" fallback toast.
    await expect(page.locator('.toast', { hasText: /target not found|start of book/i })).toHaveCount(0);
  });

  test('in-SPA nav to the hash fetches the record on demand (book opened WITHOUT the hash)', async ({ page }) => {
    test.setTimeout(90_000);
    // Open the book plain — the single is absent from IDB after this sync.
    await page.goto(`/${HC_BOOK}`);
    await page.waitForLoadState('networkidle');
    expect(VITE_ORIGIN, 'public/hot missing — Vite dev server not running').toBeTruthy();
    const inIdbBefore = await inIdb(page);
    // The precondition IS the singles filter: a foreign single must NOT ride the
    // bulk sync. If it did, the rest of this test would prove nothing.
    expect(inIdbBefore, 'foreign single was delivered by the bulk sync (singles filter broken?)').toBe(false);

    // Real gestures, the path a reader actually takes: a citation arrow pointing at the
    // foreign single (injected — an `<a href="#hypercite_…">` in a book is a citation link,
    // which opens the hyperlit container) → "See in source text" → in-SPA nav to the target.
    // Opening the container caches the record in the store for its status line WITHOUT
    // pinning it or rebuilding its node — the trap where internalNav once resolved the
    // target from the store, skipped fetch-on-demand, and landed with no underline.
    await page.evaluate((id) => {
      const a = document.createElement('a');
      a.href = `#${id}`;
      a.className = 'open-icon';
      a.textContent = '↗';
      a.id = 'e2e-deeplink-probe';
      document.querySelector('.main-content p')?.append(a);
    }, HC_TARGET);
    await page.click('#e2e-deeplink-probe');
    const seeInSource = page.locator(`.hypercite-citation-section[data-content-id="${HC_TARGET}"] a.see-in-source-btn`);
    await expect(seeInSource).toBeVisible({ timeout: 15_000 });
    await seeInSource.click();

    await expect(targetLocator(page, HC_TARGET)).toBeAttached({ timeout: 15_000 });
    await expect(targetLocator(page, HC_TARGET)).toBeInViewport({ timeout: 10_000 });
    await expect(page.locator('.toast', { hasText: /target not found/i })).toHaveCount(0);
    expect(await inIdb(page)).toBe(true);
  });

  test('gate hideAll + reload keeps the pinned target rendered (pinned= survives re-sync)', async ({ page }) => {
    test.setTimeout(90_000);
    // Arrive via deep link (pins the id in sessionStorage)…
    await page.goto(`/${HC_BOOK}#${HC_TARGET}`);
    await page.waitForLoadState('networkidle');
    await expect(targetLocator(page, HC_TARGET)).toBeAttached({ timeout: 15_000 });

    // …switch the gate to hideAll (storage write = what the settings panel persists)…
    await page.evaluate(() => {
      localStorage.setItem('hyperlit_gate_filter', JSON.stringify({ mode: 'hideAll', custom: {} }));
    });
    // …reload same tab (sessionStorage pin survives): bulk fetches now carry gate=hideAll
    // AND pinned=<target>, so the target must still arrive and render.
    await page.reload();
    await page.waitForLoadState('networkidle');
    await expect(targetLocator(page, HC_TARGET)).toBeAttached({ timeout: 15_000 });
  });
});
