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
//   frame (dimmed until known), is drawn from data the panel already has (the
//   Versions row, from the library record's version_hint), or lives in the
//   collapsed Tools drawer.
//
// The late endpoints are answered LATE on purpose (slowLateEndpoints, 1.2s) and
// with the worst-case answer ("everything exists": audiobook, original PDF,
// translation offer, admin reconvert; the commons fixture also has a real,
// seeded translation, so its Versions row carries an editions pill) — on a fast dev box the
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
/** Its seeded machine translation — the commons book's one other edition. */
export const COMMONS_TRANSLATION = 'book_e2e_source_panel_commons_zh';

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

  const press = (loc) => (touch ? loc.tap() : loc.click());

  test('Versions row: on the first frame, the editions pill comes from the server hint and its list opens on a press', async ({ page }) => {
    // Lists answered 1.2s late: a pill visible before that came from the hint.
    await slowLateEndpoints(page, { scenario: 'everything' });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });

    const row = page.locator('#versions-section .versions-row');
    const translate = row.locator('#translate-toggle');
    const editions = row.locator('#editions-toggle');
    await expect(translate, 'Translate holds its slot from the first frame').toBeVisible();
    await expect(editions, 'the editions pill is drawn from version_hint, not the late list').toBeVisible();
    await expect(editions).toContainText('Translation (1)');
    // Editions is LAST in its row (a stale-hint late reveal then moves nothing).
    expect(await page.evaluate(() => {
      const e = document.getElementById('editions-toggle');
      return e?.parentElement?.lastElementChild === e;
    })).toBe(true);
    // Right under Download, next to the citation it is about.
    expect(await page.evaluate(() => {
      const v = document.getElementById('versions-section');
      return !!v?.previousElementSibling?.querySelector('#download-md');
    })).toBe(true);

    const list = page.locator('#book-versions-section');
    await expect(list).toBeHidden();
    const rowTop = await row.evaluate((el) => el.getBoundingClientRect().top);
    await press(editions);
    await expect(list).toBeVisible();
    await expect(editions).toHaveAttribute('aria-expanded', 'true');
    const link = list.locator('a.book-version-title');
    await expect(link).toContainText('简体中文', { timeout: 5000 });
    await expect(link).toHaveAttribute('href', `/${COMMONS_TRANSLATION}`);
    await expect(list.locator('.book-version-meta')).toContainText('machine translation (Kimi K3)');
    expect(await row.evaluate((el) => el.getBoundingClientRect().top), 'opening the list moved the row').toBe(rowTop);
  });

  test('no other editions: Translate only, no editions pill', async ({ page, spa }) => {
    await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 200 });
    await spa.createNewBook(page, spa);
    await openSourcePanel(page, { tap: touch });
    await page.waitForTimeout(800);
    await expect(page.locator('#translate-toggle')).toBeVisible();
    await expect(page.locator('#editions-toggle')).toBeHidden();
    await expect(page.locator('#book-versions-section')).toBeHidden();
  });

  test('Translate: dimmed until known, a dimmed press explains, a live press opens the offer below', async ({ page }) => {
    await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 600 });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });
    const translate = page.locator('#translate-toggle');
    await expect(translate).toHaveClass(/is-pending/);
    await expect(translate).toHaveAttribute('data-translate-state', 'unavailable', { timeout: 5000 });
    await press(translate);
    await expect(page.locator('#source-panel-toast')).toContainText('unsupported language');
    await expect(page.locator('#book-translation-section')).toBeHidden();
  });

  test('Translate: when offered, the pill goes live and opens the offer (with its price) on a press', async ({ page }) => {
    await slowLateEndpoints(page, { scenario: 'everything', delayMs: 300 });
    await gotoCommons(page);
    await openSourcePanel(page, { tap: touch });
    const translate = page.locator('#translate-toggle');
    await expect(translate).toHaveAttribute('data-translate-state', 'offer', { timeout: 5000 });
    await expect(translate).not.toHaveClass(/is-pending/);
    const section = page.locator('#book-translation-section');
    await expect(section, 'the offer never opens by itself').toBeHidden();
    await press(translate);
    await expect(section).toBeVisible();
    await expect(section.locator('.book-translation-btn')).toHaveText('Translate into Chinese');
    await expect(section.locator('.book-translation-note')).toContainText('$0.02', { timeout: 5000 });
  });

  test('a translation copy says so under its citation, on the first frame', async ({ page }) => {
    await slowLateEndpoints(page, { scenario: 'nothing' });
    await page.goto(`/${COMMONS_TRANSLATION}`);
    await page.waitForSelector('.main-content', { timeout: 20_000 });
    await openSourcePanel(page, { tap: touch });
    const note = page.locator('.citation-translation-note');
    await expect(note).toBeVisible();
    await expect(note).toContainText('Machine translation (Kimi K3) into 简体中文, commissioned by e2e_translator');
    await expect(note).toContainText('describe the original work');
    await expect(note.locator('a')).toHaveAttribute('href', `/${COMMONS_BOOK}`);
    // Its original is its one other edition.
    await expect(page.locator('#editions-toggle')).toContainText('Other version (1)');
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
    for (const sel of ['#ai-review-section', '#harvest-network-section', '#reconvert-section']) {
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
    // Translate is NOT a tool: it lives with the editions, in the Versions row.
    await expect(page.locator('#tools-content #book-translation-section')).toHaveCount(0);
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

  test('audiobook: dimmed when not narrated; a press offers narration OVER the panel, which closes only on yes', async ({ page, spa }) => {
    await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 200 });
    // Never bill a real run: the accept leg's POST is answered here.
    let generatePosts = 0;
    await page.route(/\/api\/book-audio\/[^/]+\/generate$/, (route) => {
      generatePosts++;
      return route.fulfill({ status: 202, contentType: 'application/json', body: '{"queued":true}' });
    });
    await page.route(/\/api\/book-audio\/[^/]+\/progress$/, (route) => route.fulfill({
      status: 200, contentType: 'application/json', body: '{"state":"running","done":0,"total":4}',
    }));
    await spa.createNewBook(page, spa);
    await openSourcePanel(page, { tap: touch });

    const audio = page.locator('#download-audiobook');
    await expect(audio, 'the audiobook button holds its slot from the first frame').toBeVisible();
    // Dimmed, but NOT aria-disabled: pressing it is a real action.
    await expect(audio).toHaveAttribute('data-audiobook-state', 'unnarrated', { timeout: 5000 });
    await expect(audio).toHaveClass(/is-pending/);
    await expect(audio).not.toHaveAttribute('aria-disabled', 'true');
    await expect(audio).toHaveAttribute('aria-label', /narrat/i);

    const panelOpen = () => page.evaluate(() => !!document.querySelector('#source-container.open'));
    const dialog = page.locator('.app-dialog-card');

    // A mis-press: the price dialog opens OVER the panel, and "Cancel" leaves
    // the panel exactly where it was.
    if (touch) await audio.tap(); else await audio.click();
    await expect(dialog).toBeVisible({ timeout: 10_000 });
    expect(await panelOpen(), 'the panel must stay open behind the narration offer').toBe(true);
    const hit = await page.evaluate(() => {
      const btn = document.querySelector('.app-dialog-card [data-act="cancel"]');
      const r = btn?.getBoundingClientRect();
      return !!r && document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)?.closest('.app-dialog-card') != null;
    });
    expect(hit, 'the dialog must sit ABOVE the panel (its buttons hit-testable)').toBe(true);
    if (touch) await dialog.locator('[data-act="cancel"]').tap(); else await dialog.locator('[data-act="cancel"]').click();
    await expect(dialog).toBeHidden();
    await page.waitForTimeout(400);
    expect(await panelOpen(), 'declining must not close the panel').toBe(true);
    expect(generatePosts).toBe(0);

    // A real yes: the panel steps aside and the run starts.
    if (touch) await audio.tap(); else await audio.click();
    await expect(dialog).toBeVisible({ timeout: 10_000 });
    if (touch) await dialog.locator('[data-act="confirm"]').tap(); else await dialog.locator('[data-act="confirm"]').click();
    await page.waitForFunction(() => !document.querySelector('#source-container.open'), null, { timeout: 5000 });
    expect(generatePosts).toBe(1);
  });
}
