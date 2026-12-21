// @ts-check
//
// Source panel STABILITY — the test bodies, shared by three entry files so
// the same assertions run with a mouse on desktop (specs/sourceContainer/),
// a finger on a phone (specs/mobile/) and a finger on an iPad (specs/tablet/):
// Playwright routes projects by folder, so each folder gets a thin wrapper.
//
// The complaint this exists for: open the source panel, reach for a button,
// and it MOVES — because something above it, or beside it in its row, arrived
// a beat later from a status fetch. The rule the suite enforces:
//
//   nothing in the main panel moves or appears after the panel is on screen.
//   Anything that needs a server answer either has a fixed slot from the first
//   frame (dimmed until known) or lives in the collapsed Tools drawer.
//
// The late endpoints are answered LATE on purpose (slowLateEndpoints, 1.2s) and
// with the worst-case answer ("everything exists": audiobook, original PDF,
// translation offer, another edition, admin reconvert) — on a fast dev box the
// same shifts happen inside one frame and nobody sees them, which is how they
// shipped. Each run writes its measurements to
// test-results/source-panel-audit/<project>--<case>.json (the audit).

import { execSync } from 'node:child_process';
import { resolve } from 'node:path';
import { test, expect } from '../../../fixtures/navigation.fixture.js';
import {
  armStabilityTracker, collectStability, describeInstability, openSourcePanel,
  slowLateEndpoints, throttleCpu,
} from '../../../helpers/sourcePanel.js';

const APP_ROOT = resolve(import.meta.dirname, '../../../../..');
export const COMMONS_BOOK = 'book_e2e_source_panel_commons';

/**
 * @param {{ touch?: boolean, cpuRate?: number, openBudgetMs?: number }} opts
 */
export function defineStabilitySuite({ touch = false, cpuRate = 1, openBudgetMs = 1500 } = {}) {
  test.use({ serviceWorkers: 'block' });

  test.beforeAll(() => {
    execSync('php artisan e2e:seed-source-panel-fixture', { cwd: APP_ROOT, stdio: 'pipe' });
  });

  /** Open + measure. Returns the report; asserts nothing. */
  async function measureOpen(page, testInfo, name) {
    const restoreCpu = cpuRate > 1 ? await throttleCpu(page, cpuRate) : null;
    await armStabilityTracker(page);
    await openSourcePanel(page, { tap: touch, settle: false });
    const report = await collectStability(page, { name, testInfo });
    if (restoreCpu) await restoreCpu();
    return report;
  }

  function expectStable(report) {
    expect(report.moved, `controls moved after the panel opened:\n  ${describeInstability(report)}`).toEqual([]);
    expect(report.appearedLate, `controls appeared after the panel opened (outside the Tools drawer):\n  ${describeInstability(report)}`).toEqual([]);
    expect(report.openMs, 'panel never opened').not.toBeNull();
    expect(report.openMs, `panel took ${report.openMs}ms to open`).toBeLessThan(openBudgetMs);
  }

  async function gotoCommons(page) {
    await page.goto(`/${COMMONS_BOOK}`);
    await page.waitForSelector('.main-content', { timeout: 20_000 });
  }

  for (const scenario of /** @type {const} */ (['everything', 'nothing'])) {
    test.describe(`late answers = ${scenario}`, () => {
      test(`owner (own new book): nothing moves after open`, async ({ page, spa }, testInfo) => {
        await slowLateEndpoints(page, { scenario });
        await spa.createNewBook(page, spa);
        const report = await measureOpen(page, testInfo, `owner-${scenario}`);
        expectStable(report);
      });

      test(`reader (logged in, not the owner): nothing moves after open`, async ({ page }, testInfo) => {
        await slowLateEndpoints(page, { scenario });
        await gotoCommons(page);
        const report = await measureOpen(page, testInfo, `reader-${scenario}`);
        expectStable(report);
      });

      test.describe('anonymous', () => {
        test.use({ storageState: { cookies: [], origins: [] } });
        test(`anonymous visitor: nothing moves after open`, async ({ page }, testInfo) => {
          await slowLateEndpoints(page, { scenario });
          await gotoCommons(page);
          const report = await measureOpen(page, testInfo, `anon-${scenario}`);
          expectStable(report);
        });
      });
    });
  }

  test('Versions: a tab at the END of the action bar, the rail opens on a press', async ({ page }) => {
    await slowLateEndpoints(page, { scenario: 'everything' });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });
    const tab = page.locator('#versions-book');
    await expect(tab).toBeVisible({ timeout: 5000 });
    // Last in its group: arriving there moves nothing already in the row.
    const lastInGroup = await page.evaluate(() => {
      const t = document.getElementById('versions-book');
      return t?.parentElement?.lastElementChild === t;
    });
    expect(lastInGroup).toBe(true);
    // The rail itself waits for the press, then opens at the bottom of the panel.
    const rail = page.locator('#book-versions-section');
    await expect(rail).toBeHidden();
    if (touch) await tab.tap(); else await tab.click();
    await expect(rail).toBeVisible();
    await expect(tab).toHaveAttribute('aria-expanded', 'true');
    await expect(rail.locator('a.book-version-title')).toContainText('Another edition');
    const isLast = await page.evaluate(() => {
      const sc = document.getElementById('source-content');
      const kids = [...(sc?.children ?? [])].filter((el) => !(el instanceof HTMLElement && el.hidden));
      return kids.at(-1)?.id ?? null;
    });
    expect(isLast).toBe('book-versions-section');
  });

  test('no other editions: no Versions tab at all', async ({ page }) => {
    await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 200 });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });
    await page.waitForTimeout(800);
    await expect(page.locator('#versions-book')).toBeHidden();
    await expect(page.locator('#book-versions-section')).toBeHidden();
  });

  test('Tools drawer: late tools live inside it, and opening it moves nothing above', async ({ page }, testInfo) => {
    await slowLateEndpoints(page, { scenario: 'everything' });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(1500); // every late answer is in

    const toggle = page.locator('#tools-toggle');
    await expect(toggle).toBeVisible();
    await expect(toggle).toHaveText(/Tools/);
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');

    // Everything that arrives late is IN the drawer, not loose in the panel.
    for (const sel of ['#book-translation-section', '#ai-review-section', '#harvest-network-section', '#reconvert-section']) {
      await expect(page.locator(`#tools-content ${sel}`), `${sel} should live inside the Tools drawer`).toHaveCount(1);
    }

    // Expanding the drawer must not move anything above it.
    const above = await page.evaluate(() => {
      const c = document.getElementById('source-container');
      const t = document.getElementById('tools-toggle');
      if (!c || !t) return [];
      const cTop = c.getBoundingClientRect().top;
      const tTop = t.getBoundingClientRect().top;
      return [...c.querySelectorAll('#source-content button, #source-content a[href]')]
        .filter((el) => el.getBoundingClientRect().top < tTop && el.getBoundingClientRect().height > 0)
        .map((el) => ({ id: el.id || el.className, y: Math.round(el.getBoundingClientRect().top - cTop) }));
    });
    if (touch) await toggle.tap(); else await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await page.waitForTimeout(400);
    const after = await page.evaluate((ids) => {
      const c = document.getElementById('source-container');
      const cTop = c?.getBoundingClientRect().top ?? 0;
      const sc = document.getElementById('source-content');
      return ids.map(({ id }) => {
        const el = [...(c?.querySelectorAll('#source-content button, #source-content a[href]') ?? [])]
          .find((e) => (e.id || e.className) === id);
        return { id, y: el ? Math.round(el.getBoundingClientRect().top - cTop + (sc?.scrollTop ?? 0)) : null };
      });
    }, above);
    for (let i = 0; i < above.length; i++) {
      expect(after[i].y, `${above[i].id} moved when Tools expanded`).toBe(above[i].y);
    }
    await expect(page.locator('#tools-content .book-translation-btn')).toBeVisible();
    testInfo.annotations.push({ type: 'tools', description: `${above.length} controls above the drawer held still` });
  });

  test('original PDF: dimmed when there is none, and says so instead of downloading', async ({ page }) => {
    const { requests } = await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 200 });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });

    const pdf = page.locator('#download-original-pdf');
    await expect(pdf, 'the PDF button holds its slot from the first frame').toBeVisible();
    await expect(pdf).toHaveAttribute('aria-disabled', 'true', { timeout: 5000 });

    const before = requests.filter((r) => r.startsWith('GET') && r.endsWith('/original.pdf')).length;
    // force: Playwright refuses to act on aria-disabled, but a finger doesn't —
    // the dimmed button is pressable on purpose (it explains itself).
    if (touch) await pdf.tap({ force: true }); else await pdf.click({ force: true });
    await expect(page.locator('#source-panel-toast')).toContainText('pdf-phile');
    await page.waitForTimeout(300);
    const after = requests.filter((r) => r.startsWith('GET') && r.endsWith('/original.pdf')).length;
    expect(after, 'a dimmed PDF button must not start a download').toBe(before);
  });

  test('original PDF: enabled once the file is confirmed', async ({ page }) => {
    await slowLateEndpoints(page, { scenario: 'everything', delayMs: 200 });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });
    const pdf = page.locator('#download-original-pdf');
    await expect(pdf).toBeVisible();
    await expect(pdf).not.toHaveAttribute('aria-disabled', 'true', { timeout: 5000 });
  });

  test('audiobook: dimmed when not narrated, and a press leads to narrating it', async ({ page, spa }) => {
    await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 200 });
    await spa.createNewBook(page, spa);
    await openSourcePanel(page, { tap: touch });

    const audio = page.locator('#download-audiobook');
    await expect(audio, 'the audiobook button holds its slot from the first frame').toBeVisible();
    // Dimmed, but NOT aria-disabled: pressing it is a real action.
    await expect(audio).toHaveAttribute('data-audiobook-state', 'unnarrated', { timeout: 5000 });
    await expect(audio).toHaveClass(/is-pending/);
    await expect(audio).not.toHaveAttribute('aria-disabled', 'true');
    await expect(audio).toHaveAttribute('aria-label', /narrat/i);

    if (touch) await audio.tap(); else await audio.click();
    // The panel steps aside and the narration entry point (the audio player's
    // own create flow) takes over — its confirm dialog names the price.
    await page.waitForFunction(() => !document.querySelector('#source-container.open'), null, { timeout: 5000 });
    await expect(page.locator('.app-dialog-card')).toBeVisible({ timeout: 10_000 });
    await page.click('.app-dialog-card [data-act="cancel"]');
  });
}
