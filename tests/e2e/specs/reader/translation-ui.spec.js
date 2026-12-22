// @ts-check
//
// "Translate this book" — the source panel's state machine, driven by REAL
// gestures against MOCKED /api/book-translation + /api/book-versions routes
// (the ai-archivist / audioHarness pattern: fake OUR api, never the provider;
// the money path runs the real pipeline in specs/stripe/translation-billing).
//
// Covered: the offer (commons wording), confirm dialog → POST → running state
// (button text + "See live progress ▸" row), cancel sends nothing, the
// stage-chain overlay renders live stages and closing it never stops the run,
// an EXISTING translation dims the Translate pill and surfaces in the
// editions list instead (language-as-link + MT provenance meta). Translate
// is a pill in the panel's Versions row (versionsSection.ts).
//
// RegExp routes, never globs (the audio harness's silent-no-match lesson);
// service workers blocked or page.route never sees the requests.
//
// Run: npm run test:e2e -- specs/reader/translation-ui.spec.js

import { test, expect } from '@playwright/test';
import { openSourcePanel as openPanel } from '../../helpers/sourcePanel.js';

test.use({ serviceWorkers: 'block' });

const BASE = process.env.E2E_BASE_URL || 'https://hyperlit.test';
const READER_BOOK = process.env.E2E_READER_BOOK;

const OFFER = {
  success: true, available: true, source_lang: 'en', target_lang: 'zh-Hans',
  target_label: 'Chinese', characters: null, estimated_cost: null,
  logged_in: true, will_be_public: true, running: false, progress: null, existing: null,
};

/** The price, on its own request — estimating reads the whole book. */
const ESTIMATE = { success: true, target_lang: 'zh-Hans', characters: 1000, estimated_cost: 0.02 };

const RUNNING = {
  ...OFFER, running: true,
  progress: {
    status: 'running', phase: 'text', percent: 0.42, error: null, stage: 'text',
    stages: {
      queued: { status: 'completed' },
      text: { status: 'progress', section: 2, sections: 5, title: '第二章', chars_done: 420, chars_total: 1000 },
    },
    new_book: null,
  },
  telemetry: [{ t: '2026-01-01T00:00:00Z', stage: 'text', status: 'progress', detail: 'Section 2/5: 第二章' }],
};

const DONE = {
  ...OFFER, running: false,
  existing: { book: 'book_mock_zh', title: 'Mock（中文）', own: true, creator: 'pleaseplease' },
  progress: { status: 'done', phase: 'notes', percent: 1, error: null, stage: 'write', stages: {}, new_book: 'book_mock_zh' },
};

/** versions payload: viewing the ORIGINAL, one finished translation. */
const RAIL_WITH_TRANSLATION = (current) => ({
  success: true, book: current,
  versions: [
    { book: current, title: 'The Original', language: 'en', creator: 'owner', created_at: null, kind: 'original', is_current: true, translation: null },
    {
      book: 'book_mock_zh', title: 'Mock（中文）', language: 'zh-Hans', creator: 'pleaseplease',
      created_at: null, kind: 'translation', is_current: false,
      translation: { target: 'zh-Hans', model: 'accounts/fireworks/models/kimi-k3', human_reviewed: false, original_edited_since: true },
    },
  ],
});

/**
 * Mock the translation/versions API around a mutable state box. The map
 * route stays REAL (static stage descriptions). Returns the POST log.
 */
async function mockTranslationApi(page, state) {
  const posts = [];
  // The price is its own two-segment route, so it is NOT caught by the
  // single-segment status pattern below — mock it first or it escapes to the
  // real server.
  await page.route(/\/api\/book-translation\/[^/?]+\/estimate(\?.*)?$/, async (route) => {
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(ESTIMATE) });
  });
  // Status + start — but NOT /map (negative lookahead), which the overlay
  // fetches for the real TranslationMap stage descriptions.
  await page.route(/\/api\/book-translation\/(?!map($|\?))[^/?]+(\?.*)?$/, async (route) => {
    if (route.request().method() === 'POST') {
      posts.push(route.request().url());
      state.current = state.afterStart ?? state.current;
      await route.fulfill({ status: 202, contentType: 'application/json', body: JSON.stringify({ success: true, target_lang: 'zh-Hans' }) });
      return;
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(state.current) });
  });
  await page.route(/\/api\/book-versions\/[^/?]+(\?.*)?$/, async (route) => {
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(state.rail) });
  });

  return posts;
}

async function openSourcePanel(page) {
  await page.goto(`${BASE}/${READER_BOOK}`);
  await page.waitForSelector('.main-content', { timeout: 15_000 });
  await openPanel(page);
}

/** Translate is a pill in the Versions row; its offer opens below it on a press. */
async function openTranslate(page) {
  const pill = page.locator('#translate-toggle');
  await expect(pill).toHaveAttribute('data-translate-state', /offer|running/);
  if ((await pill.getAttribute('aria-expanded')) !== 'true') await pill.click();
  await expect(pill).toHaveAttribute('aria-expanded', 'true');
}

/** The editions list opens from its pill in the Versions row. */
async function openVersions(page) {
  const pill = page.locator('#editions-toggle');
  await expect(pill).toBeVisible();
  if ((await pill.getAttribute('aria-expanded')) !== 'true') await pill.click();
  await expect(page.locator('#book-versions-section')).toBeVisible();
}

test.beforeEach(() => {
  test.skip(!READER_BOOK, 'E2E_READER_BOOK not set');
});

test('offer → confirm → running: commons wording, live row, overlay narrates the run', async ({ page }) => {
  const state = { current: OFFER, afterStart: RUNNING, rail: { success: true, book: READER_BOOK, versions: [] } };
  const posts = await mockTranslationApi(page, state);
  await openSourcePanel(page);
  await openTranslate(page);

  // The offer, with the commons promise spelled out.
  const button = page.locator('.book-translation-btn');
  await expect(button).toHaveText('Translate into Chinese');
  await expect(page.locator('.book-translation-note')).toContainText('you pay once, nobody pays again');

  // Confirm dialog → POST → optimistic running state.
  await button.click();
  await expect(page.locator('.app-dialog-card')).toContainText('Translate into Chinese?');
  await page.click('.app-dialog-card [data-act="confirm"]');
  await expect(button).toBeDisabled();
  await expect(button).toContainText('Waiting to translate into Chinese');
  expect(posts.length).toBe(1);

  // The live row appears; the overlay opens from it and renders the REAL
  // TranslationMap chain fed by the mocked stage payload.
  const toggle = page.locator('#book-translation-live .book-translation-viz-toggle');
  await expect(toggle).toBeVisible();
  await toggle.click();
  const overlay = page.locator('#translation-viz-overlay');
  await expect(overlay).toBeVisible();
  // First paint is the OPTIMISTIC status (no stages yet); the mocked RUNNING
  // payload arrives on the next poll of the 5s cadence — wait past it.
  await expect(overlay).toContainText('Translating the text', { timeout: 12_000 }); // map title, running stage
  await expect(overlay).toContainText('第二章', { timeout: 12_000 });                // live section signal
  await expect(overlay).toContainText('420');                                        // chars_done

  // Closing the overlay never stops the run: the row survives, and the
  // next poll (5s cadence) still shows the running button text.
  await page.keyboard.press('Escape');
  await expect(overlay).toHaveCount(0);
  await expect(toggle).toBeVisible();
  await expect(button).toContainText('Translating text into Chinese… 42%', { timeout: 10_000 });
});

test('cancel sends nothing and the offer stays armed', async ({ page }) => {
  const state = { current: OFFER, afterStart: RUNNING, rail: { success: true, book: READER_BOOK, versions: [] } };
  const posts = await mockTranslationApi(page, state);
  await openSourcePanel(page);
  await openTranslate(page);

  const button = page.locator('.book-translation-btn');
  await expect(button).toHaveText('Translate into Chinese');
  await button.click();
  await page.click('.app-dialog-card [data-act="cancel"]');

  await expect(button).toBeEnabled();
  await expect(button).toHaveText('Translate into Chinese');
  expect(posts.length).toBe(0);
});

test('an existing translation: Translate dims and points at it; the editions list is the surface', async ({ page }) => {
  const state = { current: DONE, rail: RAIL_WITH_TRANSLATION(READER_BOOK) };
  await mockTranslationApi(page, state);
  await openSourcePanel(page);

  // The offer never shows an open-link of its own: the pill dims, and a press
  // opens the editions list where the translation already is.
  const translate = page.locator('#translate-toggle');
  await expect(translate).toHaveAttribute('data-translate-state', 'existing');
  await expect(page.locator('#book-translation-section')).toBeHidden();
  const editions = page.locator('#editions-toggle');
  await expect(editions).toContainText('Translation (1)');
  await translate.click();
  await expect(editions).toHaveAttribute('aria-expanded', 'true');

  // The list: the LANGUAGE as the link, full MT provenance in the meta line.
  await openVersions(page);
  const rail = page.locator('#book-versions-section');
  const link = rail.locator('a.book-version-title');
  await expect(link).toContainText('简体中文');
  await expect(link).toHaveAttribute('href', '/book_mock_zh');
  await expect(rail.locator('.book-version-meta')).toContainText('machine translation (Kimi K3), commissioned by pleaseplease');
  // The staleness disclosure rides the list's translation entry.
  await expect(rail.locator('.book-version-stale')).toContainText('The original has been edited since this translation was made.');
});

// The translation copy's provenance note renders from the library record's
// lineage (first frame), so it is covered against REAL seeded data in
// specs/sourceContainer (stabilitySuite: "a translation copy says so…").
