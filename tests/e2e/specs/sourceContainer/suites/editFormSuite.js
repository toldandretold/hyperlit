// @ts-check
//
// Source panel EDIT FORM responsiveness — shared test bodies (desktop, phone,
// tablet wrappers; see stabilitySuite.js for why).
//
// The complaint: on a phone, pressing the edit (library card) button gave no
// sign it had registered, and saving was slow enough that you couldn't tell
// whether it had worked. What used to happen, and what these tests forbid:
//   - the press awaited a permission re-check + an IndexedDB read before ANY
//     visible change;
//   - a save awaited the network upsert, then rebuilt the WHOLE panel and
//     re-fired every status fetch (audiobook, PDF, translation, versions,
//     likes, AI review, reconvert) — twice on the toggle/close path — then
//     blocked on alert();
//   - closing the panel waited for all of that before it started to slide out.
//
// The upsert is slowed on purpose (2s) so "the UI waited for the network" is
// visible as a failure rather than hidden by localhost latency.

import { test, expect } from '../../../fixtures/navigation.fixture.js';
import { openSourcePanel, slowLateEndpoints, throttleCpu } from '../../../helpers/sourcePanel.js';

/** Endpoints a save must NOT re-request (they don't depend on the library card). */
const STATUS_ENDPOINTS = [
  /\/api\/book-audio\/[^/]+\/audiobook$/,
  /\/original\.pdf$/,
  /\/api\/book-translation\/[^/]+$/,
  /\/api\/book-versions\/[^/]+$/,
  /\/api\/books\/[^/]+\/likes$/,
  /\/api\/citation-pipeline\/running\/[^/]+$/,
  /\/api\/books\/[^/]+\/reconvert-info$/,
];

const UPSERT = /\/api\/db\/library\/upsert$/;

/**
 * Wait for THE upsert carrying `title` — a brand-new book also syncs its own
 * library row in the background (title "Untitled"), and the first upsert to
 * answer is not necessarily ours.
 */
const waitForSave = (page, title) => page.waitForResponse((r) =>
  UPSERT.test(new URL(r.url()).pathname) && r.request().method() === 'POST'
  && (r.request().postData() ?? '').includes(title), { timeout: 20_000 });

/**
 * @param {{ touch?: boolean, cpuRate?: number, formBudgetMs?: number }} opts
 */
export function defineEditFormSuite({ touch = false, cpuRate = 4, formBudgetMs = 600 } = {}) {
  test.use({ serviceWorkers: 'block' });

  /** Owner + panel open, every late endpoint answered, upsert slowed. */
  async function setup(page, spa, { upsertDelayMs = 2000 } = {}) {
    const { requests } = await slowLateEndpoints(page, { scenario: 'nothing', delayMs: 100 });
    await page.route(UPSERT, async (route) => {
      await new Promise((r) => setTimeout(r, upsertDelayMs));
      await route.continue();
    });
    const dialogs = [];
    page.on('dialog', (d) => { dialogs.push(d.message()); void d.dismiss(); });
    await spa.createNewBook(page, spa);
    await openSourcePanel(page, { tap: touch });
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(500);
    const restoreCpu = cpuRate > 1 ? await throttleCpu(page, cpuRate) : null;
    return { requests, dialogs, restoreCpu };
  }

  const pressEdit = async (page) => {
    if (touch) await page.tap('#edit-source'); else await page.click('#edit-source');
  };

  test('pressing edit answers at once and the form is up within budget', async ({ page, spa }) => {
    const { restoreCpu } = await setup(page, spa);

    // Same-task feedback: the button changes state BEFORE any await runs.
    const immediate = await page.evaluate(() => {
      const b = document.getElementById('edit-source');
      b?.click();
      return !!b && (b.classList.contains('inverted') || b.getAttribute('aria-busy') === 'true');
    });
    expect(immediate, 'the edit button must show it registered the press synchronously').toBe(true);

    await expect(page.locator('#edit-form-container')).toBeVisible();
    const ms = await page.evaluate(() => performance.getEntriesByName('hyperlit:source-edit-open', 'measure').at(-1)?.duration ?? null);
    expect(ms, 'perf measure hyperlit:source-edit-open missing').not.toBeNull();
    expect(ms, `edit form took ${Math.round(ms ?? 0)}ms to show (CPU ${cpuRate}×)`).toBeLessThan(formBudgetMs);
    await restoreCpu?.();
  });

  test('saving answers at once, never waits on the network, never re-fetches panel status, never alert()s', async ({ page, spa }) => {
    const { requests, dialogs, restoreCpu } = await setup(page, spa);
    await pressEdit(page);
    await expect(page.locator('#edit-form-container')).toBeVisible();

    const title = `Saved title ${Date.now()}`;
    await page.fill('#edit-title', title);

    const mark = requests.length;
    const upsertDone = waitForSave(page, title);

    // Toggle the edit button = save. The form must go away and the button must
    // say "saving" right away — the 2s upsert is still in flight.
    await pressEdit(page);
    await expect(page.locator('#edit-form-container')).toBeHidden({ timeout: 500 });
    await expect(page.locator('#edit-source')).toHaveAttribute('aria-busy', 'true', { timeout: 500 });

    const res = await upsertDone;
    expect(res.ok(), `library upsert HTTP ${res.status()}`).toBeTruthy();
    await expect(page.locator('#source-container .citation')).toContainText(title, { timeout: 5000 });
    await expect(page.locator('#edit-source')).not.toHaveAttribute('aria-busy', 'true', { timeout: 5000 });
    await page.waitForTimeout(800);

    const during = requests.slice(mark).map((r) => r.split(' ')[1]);
    const refetched = during.filter((p) => STATUS_ENDPOINTS.some((re) => re.test(p)));
    expect(refetched, `a save re-requested panel status it didn't change:\n  ${refetched.join('\n  ')}`).toEqual([]);
    expect(dialogs, 'a save must not block on a native dialog').toEqual([]);
    await restoreCpu?.();
  });

  test('closing the panel mid-save slides out at once, and the save still lands', async ({ page, spa }) => {
    const { dialogs, restoreCpu } = await setup(page, spa, { upsertDelayMs: 2500 });
    await pressEdit(page);
    await expect(page.locator('#edit-form-container')).toBeVisible();
    const title = `Closed-while-saving ${Date.now()}`;
    await page.fill('#edit-title', title);

    const upsertDone = waitForSave(page, title);
    const t0 = Date.now();
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('#source-container.open'), null, { timeout: 2000 });
    const closeMs = Date.now() - t0;
    expect(closeMs, `close waited ${closeMs}ms (on the save?)`).toBeLessThan(1000);

    const res = await upsertDone;
    expect(res.ok()).toBeTruthy();
    const body = await res.json();
    expect(body?.library?.title ?? body?.data?.title ?? title).toBe(title);
    expect(dialogs).toEqual([]);
    await restoreCpu?.();
  });

  test('a failed save says so, without a native dialog, and keeps the edit', async ({ page, spa }) => {
    const { dialogs, restoreCpu } = await setup(page, spa);
    await page.unroute(UPSERT);
    await page.route(UPSERT, (route) => route.fulfill({ status: 500, contentType: 'application/json', body: '{"message":"boom"}' }));
    await pressEdit(page);
    await expect(page.locator('#edit-form-container')).toBeVisible();
    const title = `Failed save ${Date.now()}`;
    await page.fill('#edit-title', title);
    await pressEdit(page);

    await expect(page.locator('#source-panel-toast')).toContainText(/couldn.t save|not saved/i, { timeout: 5000 });
    // The local copy keeps the edit (the citation shows it); nothing is lost.
    await expect(page.locator('#source-container .citation')).toContainText(title, { timeout: 5000 });
    expect(dialogs).toEqual([]);
    await restoreCpu?.();
  });
}
