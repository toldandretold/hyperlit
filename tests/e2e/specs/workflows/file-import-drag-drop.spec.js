import { test, expect } from '../../fixtures/navigation.fixture.js';
import { dropFileOnWindow } from '../../helpers/dropFile.js';
import { probeBookActionsMenu, probeDropListenerBalance } from '../../helpers/elementProbes.js';

/**
 * File-import drag-and-drop workflow.
 *
 * Exercises:
 *   - Page-level drop overlay registration via buttonRegistry
 *   - Synthetic file drop via DataTransfer (the same path an OS drag triggers)
 *   - Auto-open of the import form with the dropped file pre-attached
 *   - Inline dropzone "File ready" green state
 *   - Form submission → SPA transition to the imported book's reader page
 *   - Post-import editing (matches the patterns used by authoring-workflow.spec.js)
 *   - SPA navigation back to home → drop target re-initializes cleanly
 *   - Suppression of the page-level overlay while the form is already open
 *   - Reader pages do not register the drop target (registry filtering works)
 */

const SAMPLE_MD = `# Drag Drop Test Book

This paragraph was created via the e2e drag-and-drop import test.

A second paragraph for content.
`;

test.describe('File import via drag-and-drop (SPA flow)', () => {
  test('drop .md on home → import → edit → home → drop target re-inits', async ({ page, spa }) => {
    test.setTimeout(180_000);

    // ──────────────────────────────────────────────────────────
    // Phase 1: Home loads, drop target is registered
    // ──────────────────────────────────────────────────────────
    await page.goto('/');
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('home');

    let registry = await spa.getRegistryStatus(page);
    expect(registry?.activeComponents).toContain('fileDropTarget');

    // Overlay element exists but is hidden by default
    const overlayInitiallyHidden = await page.evaluate(() => {
      const el = document.getElementById('page-drop-overlay');
      return el && window.getComputedStyle(el).display === 'none';
    });
    expect(overlayInitiallyHidden).toBe(true);

    // ──────────────────────────────────────────────────────────
    // Phase 2: Drop a .md file via synthetic DataTransfer
    // ──────────────────────────────────────────────────────────
    await dropFileOnWindow(page, {
      name: 'drag-drop-test.md',
      type: 'text/markdown',
      content: SAMPLE_MD,
    });

    // Form opens (the click on #importBook is fired internally by handleAcceptedDrop)
    await page.waitForSelector('#cite-form', { timeout: 10000 });

    // File landed in the input
    const attachedName = await page.evaluate(() => {
      const input = document.getElementById('markdown_file');
      return input && input.files && input.files[0] ? input.files[0].name : null;
    });
    expect(attachedName).toBe('drag-drop-test.md');

    // Inline dropzone reflects the file-ready state
    await page.waitForFunction(() => {
      const text = document.getElementById('markdown-file-dropzone')?.textContent || '';
      return text.includes('File ready') && text.includes('drag-drop-test.md');
    }, null, { timeout: 5000 });

    // Page-level overlay is hidden (we're past the drag, in the form now)
    const overlayHiddenPostDrop = await page.evaluate(() => {
      const el = document.getElementById('page-drop-overlay');
      return !el || window.getComputedStyle(el).display === 'none';
    });
    expect(overlayHiddenPostDrop).toBe(true);

    // ──────────────────────────────────────────────────────────
    // Phase 3: Submit the import form → SPA transition to reader
    // ──────────────────────────────────────────────────────────
    await page.click('#createButton');

    // The import is NOT a synchronous transition: #createButton kicks off ImportBookTransition,
    // which POLLS /api/import-progress/{book} (server-side conversion job) until it reports
    // complete, and only THEN swaps to the reader (data-page=reader). Its polling phase shows its
    // OWN progress panel — not #initial-navigation-overlay — so waitForTransition returns early and
    // races the import. Under a loaded server (full suite) the assert then reads 'home'. Wait for the
    // real completion signal: the reader swap. Import time is unbounded, so allow a generous ceiling.
    await page.waitForFunction(
      () => document.body.getAttribute('data-page') === 'reader',
      null,
      { timeout: 120_000 }
    );
    // The import DOES drive #initial-navigation-overlay after all (the comment
    // above is half-right: ImportBookTransition renders "Import complete!"
    // through that overlay, then hides it at the END of its book-open execute —
    // chunk render + enter-edit-mode). data-page flips to reader EARLY in that
    // execute, so the overlay lingers AFTER the wait above. Under full-suite
    // load (embeddings worker + accumulated jobs contending for CPU/DB) that
    // tail exceeds waitForTransition's default 15s ceiling — reproduced 4/5 as
    // a `waitForFunction: Timeout 15000ms` here with the reader fully rendered
    // behind a still-visible "Import complete!" overlay. Give it an
    // import-pathway ceiling (solo it hides in <1s, so this never slows a
    // healthy run; it only absorbs the loaded-server tail).
    await spa.waitForTransition(page, { timeout: 60_000 });
    expect(await spa.getStructure(page)).toBe('reader');

    const importedBookId = await spa.getCurrentBookId(page);
    expect(importedBookId).toBeTruthy();
    expect(page.url()).toContain(`/${importedBookId}`);

    // Imported content rendered. NOT waitForSelector + one-shot textContent():
    // .main-content exists as an empty container before the chunk render lands,
    // and under full-suite load that gap is long enough to read "" (same
    // loaded-server tail as the overlay wait above). toContainText auto-retries.
    await expect(page.locator('.main-content')).toContainText('drag-and-drop import test', { timeout: 30_000 });

    // ──────────────────────────────────────────────────────────
    // Phase 4: Post-import edit — same shape as authoring-workflow does
    // after creating a new book (proves both pathways converge cleanly)
    // ──────────────────────────────────────────────────────────
    // Imports DO auto-enter edit mode — ImportBookTransition.execute() calls
    // enableEditMode itself, but only AFTER the overlay hides and its
    // waitForContentReady (≤10s) returns. Never click #editButton here: it is
    // a TOGGLE, so a click that reads "not editing" and is dispatched after
    // the auto-entry lands switches edit mode straight back OFF. Traced under
    // 7× CPU throttle (2026-11-29, full-suite failure): click read
    // isEditing=false, Playwright's actionability wait delivered it ~800ms
    // later with editingAtDispatch=true → disableEditMode. Wait for — and so
    // assert — the auto-entry instead.
    await page.waitForFunction(() => window.isEditing === true, null, { timeout: 45_000 });

    // Move cursor to end of the document and type a new paragraph
    await page.evaluate(() => {
      const blocks = document.querySelectorAll('.main-content p, .main-content h1, .main-content h2, .main-content h3, .main-content h4, .main-content h5, .main-content h6, .main-content li, .main-content blockquote');
      const lastBlock = blocks[blocks.length - 1];
      if (!lastBlock) return;
      const range = document.createRange();
      range.selectNodeContents(lastBlock);
      range.collapse(false);
      const sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(range);
      lastBlock.focus();
    });
    await page.waitForTimeout(200);
    await page.keyboard.press('Enter');
    await page.keyboard.type('Added by the drag-drop e2e test');
    await page.waitForTimeout(500);

    // Wait for the cloud-sync indicator to go green (best effort — fall back
    // to a generous timeout if the icon class isn't immediately readable).
    try {
      await page.waitForFunction(() => {
        const btn = document.getElementById('cloudRef');
        return !!btn && btn.getAttribute('data-last-sync') === 'success' && btn.getAttribute('data-save-state') !== 'saving';
      }, null, { timeout: 8000 });
    } catch {
      await page.waitForTimeout(3000);
    }

    // Exit edit mode — this is the path that fires the integrity verifier on save
    await page.click('#editButton');
    await page.waitForFunction(() => window.isEditing === false, null, { timeout: 5000 });

    // ──────────────────────────────────────────────────────────
    // Phase 5: Navigate home → drop target re-initialises
    // ──────────────────────────────────────────────────────────
    // The post-import conversion-feedback toast is a full-width top bar (z-index
    // 99999) that overlaps #logoContainer and only dismisses on a user click.
    // navigateToHome opens the logo nav menu by clicking #logoContainer, so the
    // toast would intercept that click and hang the test — dismiss it first, as a
    // real user would via the toast's × button (clicks it, doesn't nuke the node).
    await spa.dismissConversionFeedbackToast(page);
    await spa.navigateToHome(page);
    await spa.waitForTransition(page);
    expect(await spa.getStructure(page)).toBe('home');

    registry = await spa.getRegistryStatus(page);
    expect(registry?.activeComponents).toContain('fileDropTarget');

    // Overlay element is fresh (not the leftover from before navigation) and hidden
    const freshOverlayHidden = await page.evaluate(() => {
      const el = document.getElementById('page-drop-overlay');
      return el && window.getComputedStyle(el).display === 'none';
    });
    expect(freshOverlayHidden).toBe(true);

    // CRITICAL: actually drop a file AFTER SPA navigation. Just checking the
    // registry says we're "active" isn't enough — listeners can fail to re-attach
    // while the registry still reports the component. The form must open and the
    // file must attach.
    await dropFileOnWindow(page, {
      name: 'after-spa-nav.md',
      type: 'text/markdown',
      content: '# Post-SPA-Nav Drop\n\nTesting drop after SPA reader→home transition.',
    });
    await page.waitForSelector('#cite-form', { timeout: 5000 });
    const postNavFileName = await page.evaluate(() => {
      const input = document.getElementById('markdown_file');
      return input && input.files && input.files[0] ? input.files[0].name : null;
    });
    expect(postNavFileName).toBe('after-spa-nav.md');

    // Close the form so we don't try to submit a second book in this test
    await page.evaluate(() => document.getElementById('clearButton')?.click());

    // ──────────────────────────────────────────────────────────
    // Phase 6: SPA + console health on final state
    // ──────────────────────────────────────────────────────────
    spa.assertHealthy(await spa.healthCheck(page));
    await spa.assertRegistryHealthy(page, 'home');
    // The import must not have left home's interactive components dead or
    // doubled: the book-actions menu still opens, and exactly one drop overlay
    // with a bound window::drop listener (no leak across the reader round trip).
    // (Folded in from the former spa-pathways-heavy.spec.js, which ran the same
    // import pathway a second time just to run these two probes.)
    await probeBookActionsMenu(page, spa, { expectPage: 'home', clickPreview: false });
    await probeDropListenerBalance(page);
    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });

  test('drop while import form already open → page-level overlay stays hidden', async ({ page, spa }) => {
    test.setTimeout(60_000);
    await page.goto('/');
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('home');

    // Open the import form via the button (NOT via drop). The perimeter button
    // can be off-viewport on the home page, so click it programmatically — same
    // path our drop handler uses internally.
    await page.evaluate(() => document.getElementById('importBook')?.click());
    await page.waitForSelector('#cite-form', { timeout: 5000 });

    // Drop a file on window — overlay should NOT appear because the form is open;
    // the file should still attach to the form's existing input as a convenience.
    await dropFileOnWindow(page, {
      name: 'while-form-open.md',
      type: 'text/markdown',
      content: '# Test\n\nForm-open drop.',
    });

    // Overlay never flips to display: flex
    const overlayHidden = await page.evaluate(() => {
      const el = document.getElementById('page-drop-overlay');
      return !el || window.getComputedStyle(el).display === 'none';
    });
    expect(overlayHidden).toBe(true);

    // File auto-attached to existing input
    await page.waitForFunction(() => {
      const input = document.getElementById('markdown_file');
      return input && input.files && input.files[0] && input.files[0].name === 'while-form-open.md';
    }, null, { timeout: 3000 });

    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });

  test('reader page does not register drop target', async ({ page, spa }) => {
    const bookSlug = process.env.E2E_READER_BOOK;
    test.skip(!bookSlug, 'E2E_READER_BOOK not set in .env.e2e');
    test.setTimeout(60_000);

    await page.goto(`/${bookSlug}`);
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('reader');

    // Registry filter prevents fileDropTarget from being active
    const registry = await spa.getRegistryStatus(page);
    expect(registry?.activeComponents || []).not.toContain('fileDropTarget');

    // No overlay element exists in the DOM
    const overlayPresent = await page.evaluate(() => !!document.getElementById('page-drop-overlay'));
    expect(overlayPresent).toBe(false);

    // A drop on window does nothing visible — no overlay flashes into existence
    await dropFileOnWindow(page, {
      name: 'reader-drop.md',
      type: 'text/markdown',
      content: '# Should be ignored',
    });

    const overlayStillAbsent = await page.evaluate(() => !!document.getElementById('page-drop-overlay'));
    expect(overlayStillAbsent).toBe(false);

    // Form must NOT have opened either
    const formExists = await page.evaluate(() => !!document.getElementById('cite-form'));
    expect(formExists).toBe(false);

    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });
});
