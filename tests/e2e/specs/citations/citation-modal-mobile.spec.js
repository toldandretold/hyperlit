/**
 * Citation modal — mobile viewport regressions.
 *
 * Two bugs the user kept hitting:
 *   1. On mobile, opening the modal showed the chips behind / cut off by the
 *      bottom of the viewport — `keyboardManager.moveToolbarAboveKeyboard`
 *      was forcing the panel to `height: 0px` when `data-state="hidden"`
 *      using the old pre-rewrite height table.
 *   2. Tapping Shelf without a keyboard up did not surface the picker —
 *      same root cause, panel collapsed to nothing.
 *
 * These tests use Playwright's viewport emulation (iPhone-sized) to verify
 * the chip bar and the shelf picker are actually visible (inside the
 * viewport rect) after each interaction.
 */

import { test, expect } from '../../fixtures/navigation.fixture.js';
import {
  findCitableParagraph,
  openCitationModal,
  setCitationScope,
} from '../../helpers/citationModal.js';

const READER_BOOK = process.env.E2E_READER_BOOK || 'book_1777271888985';

// iPhone 13 viewport — narrow enough to trigger mobile CSS and the panel
// positioning code path used on phones.
test.use({
  viewport: { width: 390, height: 844 },
  hasTouch: true,
});

test.describe('Citation modal — mobile viewport', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto(`/${READER_BOOK}`);
    await page.evaluate(() => {
      try {
        localStorage.removeItem('hyperlit:citation:scope');
        localStorage.removeItem('hyperlit:citation:shelfId');
      } catch {}
    });
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForSelector('.main-content', { timeout: 20_000 });

    const sel = await findCitableParagraph(page, 40);
    expect(sel, `no citable paragraph in ${READER_BOOK}`).toBeTruthy();
    await openCitationModal(page, sel, 10);
  });

  test('chip bar is inside the visible viewport rect', async ({ page }) => {
    const viewport = page.viewportSize();
    const chipBarBox = await page.locator('.citation-scope-bar').boundingBox();

    expect(chipBarBox).not.toBeNull();
    // Must be within the visible viewport (not pushed off-screen by panel
    // collapse). Top edge must be ≥ 0; bottom edge must be ≤ viewport height.
    expect(chipBarBox.y).toBeGreaterThanOrEqual(0);
    expect(chipBarBox.y + chipBarBox.height).toBeLessThanOrEqual(viewport.height);
    // Bar height must reflect the 38px CSS — was 0 in the bug.
    expect(chipBarBox.height).toBeGreaterThan(20);
  });

  test('panel itself has non-zero rendered height on mobile open', async ({ page }) => {
    const panelBox = await page.locator('#citation-toolbar-results').boundingBox();
    expect(panelBox).not.toBeNull();
    // Was collapsing to height: 0 via the stale keyboard-manager rule.
    expect(panelBox.height).toBeGreaterThan(30);
  });

  test('tapping Shelf without keyboard reveals the picker inside the panel', async ({ page }) => {
    // Make sure shelf picker is currently hidden before the tap
    await expect(page.locator('.citation-shelf-picker')).toBeHidden();

    await setCitationScope(page, 'shelf');

    // Picker must become visible AND have non-zero height (was rendering
    // inside a collapsed-to-0 panel before the fix).
    await expect(page.locator('.citation-shelf-picker')).toBeVisible();
    const pickerBox = await page.locator('.citation-shelf-picker').boundingBox();
    expect(pickerBox).not.toBeNull();
    expect(pickerBox.height).toBeGreaterThan(15);

    // Picker must also sit within the visible viewport — not below it
    const viewport = page.viewportSize();
    expect(pickerBox.y + pickerBox.height).toBeLessThanOrEqual(viewport.height);
  });

  test('REAL touch on Shelf chip fires the scope change (no preventDefault eating the click)', async ({ page }) => {
    // Bug regression: handleResultsScroll preventDefault'd every touchstart
    // inside the panel when it wasn't overflowing, swallowing the synthesized
    // click on the chip. Using page.tap() (real touch sequence) instead of
    // page.click() catches that — click() injects a synthetic click event
    // directly and bypasses the touchstart-preventDefault path.
    const chip = page.locator('.citation-scope-btn[data-scope="shelf"]');
    await expect(chip).toBeVisible();
    await chip.tap();

    // If the tap actually reached the click handler, the chip is now active
    // AND the shelf picker is visible.
    await expect(chip).toHaveClass(/active/);
    await expect(page.locator('.citation-shelf-picker')).toBeVisible();
  });

  test('tapping the shelf TRIGGER does NOT blur the input (keyboard stays up) — custom dropdown contract', async ({ page }) => {
    // This is the user-facing guarantee that the native <select> was breaking:
    // tapping the shelf dropdown must keep the input focused so iOS keyboard
    // stays up. Now that the dropdown is a custom <button>, mousedown.preventDefault
    // keeps focus on the input the same way the scope chips do.
    await page.evaluate(() => {
      document.getElementById('edit-toolbar')?.classList.add('visible');
      document.getElementById('citation-search-input')?.focus();
    });
    await page.waitForFunction(() => document.activeElement?.id === 'citation-search-input', null, { timeout: 2000 });

    // Open the shelf picker
    await setCitationScope(page, 'shelf');
    await expect(page.locator('.citation-shelf-trigger')).toBeVisible();

    // Refocus the input (setCitationScope may have moved focus)
    await page.evaluate(() => document.getElementById('citation-search-input')?.focus());
    await page.waitForFunction(() => document.activeElement?.id === 'citation-search-input', null, { timeout: 2000 });

    // REAL touch on the custom dropdown trigger
    await page.locator('.citation-shelf-trigger').tap();

    // Input must STILL be the active element. With the native <select> this
    // assertion always failed on iOS — the picker opening blurred the input.
    // With the custom <button>-based dropdown + mousedown.preventDefault, it
    // stays put.
    expect(await page.evaluate(() => document.activeElement?.id)).toBe('citation-search-input');

    // And the dropdown popup opened
    await expect(page.locator('.citation-shelf-options')).toBeVisible();
  });

  test('tapping a chip does NOT blur the search input (keyboard stays up)', async ({ page }) => {
    // The edit-toolbar has `visibility: hidden` by default — the `.visible`
    // class is added by EditToolbar's selection logic which doesn't fire
    // reliably under Playwright's synthetic touch. Force the class so the
    // input is actually focusable for this assertion.
    await page.evaluate(() => {
      document.getElementById('edit-toolbar')?.classList.add('visible');
      document.getElementById('citation-search-input')?.focus();
    });
    await page.waitForFunction(() => document.activeElement?.id === 'citation-search-input', null, { timeout: 2000 });

    // Tap Mine via real touch sequence
    await page.locator('.citation-scope-btn[data-scope="mine"]').tap();

    // After the chip tap the input must STILL be the active element.
    // If it isn't, the chip stole focus — on real mobile that dismisses the
    // on-screen keyboard, which was the user's complaint.
    expect(await page.evaluate(() => document.activeElement?.id)).toBe('citation-search-input');

    // And the click side-effect (scope change) still happened.
    await expect(page.locator('.citation-scope-btn[data-scope="mine"]')).toHaveClass(/active/);
  });

  test('FULL FLOW: open modal → focus input → tap shelf chip → tap dropdown → tap option — modal must stay open at every step', async ({ page }) => {
    // End-to-end mobile flow with REAL touch events at every step.
    // Captures any close() call AND any change to citation-mode-container.hidden
    // so we know exactly which step (if any) breaks.

    const logs = [];
    page.on('console', msg => {
      const t = msg.text();
      if (t.includes('close') || t.includes('Close') || t.includes('Closing') || t.includes('FOCUSOUT') || t.includes('hidden')) {
        logs.push(`[${msg.type()}] ${t}`);
      }
    });

    // Stub /api/shelves so the dropdown has something to render
    await page.route('**/api/shelves', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        { id: 'shelf-fake-1', name: 'Test Shelf One', item_count: 2 },
        { id: 'shelf-fake-2', name: 'Test Shelf Two', item_count: 5 },
      ]),
    }));

    // Make the toolbar visible (Playwright synthetic touches don't always
    // trigger the .visible class via selection logic)
    await page.evaluate(() => document.getElementById('edit-toolbar')?.classList.add('visible'));
    await page.evaluate(() => document.getElementById('citation-search-input')?.focus());
    await page.waitForFunction(() => document.activeElement?.id === 'citation-search-input', null, { timeout: 2000 });

    // Watch for the `.hidden` class being added to the container — that's
    // what close() does and what would visually "close" the modal.
    await page.evaluate(() => {
      window.__hideEvents = [];
      const container = document.getElementById('citation-mode-container');
      const mo = new MutationObserver(muts => {
        muts.forEach(m => {
          if (m.type === 'attributes' && m.attributeName === 'class') {
            const hidden = container.classList.contains('hidden');
            window.__hideEvents.push({ hidden, at: performance.now() });
          }
        });
      });
      mo.observe(container, { attributes: true, attributeFilter: ['class'] });
    });

    const snapshot = async (label) => {
      const s = await page.evaluate(() => ({
        containerHidden: document.getElementById('citation-mode-container')?.classList.contains('hidden'),
        toolbarHasMode: document.getElementById('edit-toolbar')?.classList.contains('citation-mode-active'),
        activeId: document.activeElement?.id,
        activeTag: document.activeElement?.tagName,
        popupHidden: document.querySelector('.citation-shelf-options')?.hidden,
        hideEvents: window.__hideEvents,
      }));
      console.log(`[${label}]`, JSON.stringify(s));
      return s;
    };

    await snapshot('start');

    // STEP 1: tap Shelf chip
    await page.locator('.citation-scope-btn[data-scope="shelf"]').tap();
    await page.waitForTimeout(200);
    const afterShelfChip = await snapshot('after-shelf-chip');
    expect(afterShelfChip.containerHidden).toBe(false);

    // STEP 2: tap the custom shelf dropdown trigger
    await page.locator('.citation-shelf-trigger').tap();
    await page.waitForTimeout(300);
    const afterTriggerTap = await snapshot('after-trigger-tap');
    expect(afterTriggerTap.containerHidden).toBe(false);
    expect(afterTriggerTap.popupHidden).toBe(false);

    // STEP 3: tap an option (need to wait for shelves to render)
    await page.waitForSelector('li.citation-shelf-option', { timeout: 3000 });
    await page.locator('li.citation-shelf-option').first().tap();
    await page.waitForTimeout(200);
    const afterOptionTap = await snapshot('after-option-tap');
    expect(afterOptionTap.containerHidden).toBe(false);
    expect(afterOptionTap.popupHidden).toBe(true);

    console.log('\nRelevant logs:');
    logs.slice(-15).forEach(l => console.log(' ', l));
  });

  test('chip bar stays visible after switching Public → Mine → Shelf cycles', async ({ page }) => {
    const initialBox = await page.locator('.citation-scope-bar').boundingBox();

    await setCitationScope(page, 'mine');
    const afterMineBox = await page.locator('.citation-scope-bar').boundingBox();
    expect(afterMineBox.height).toBeCloseTo(initialBox.height, 0);

    await setCitationScope(page, 'shelf');
    const afterShelfBox = await page.locator('.citation-scope-bar').boundingBox();
    // Height must NOT change when picker appears — pinned to 38px in CSS.
    expect(afterShelfBox.height).toBeCloseTo(initialBox.height, 0);

    await setCitationScope(page, 'public');
    const afterPublicBox = await page.locator('.citation-scope-bar').boundingBox();
    expect(afterPublicBox.height).toBeCloseTo(initialBox.height, 0);
  });
});
