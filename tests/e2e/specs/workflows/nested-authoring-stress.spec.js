import { test, expect } from '../../fixtures/navigation.fixture.js';

/**
 * Nested authoring stress.
 *
 * Builds a 4-level nest:
 *   main → footnote (L1)
 *   L1 → hyperlight on its text (L2)
 *   L2 → footnote (L3)
 *   L3 → hyperlight on its text (L4)
 *
 * At each level: type a known sentence, wait ~400ms (mid-debounce — forces
 * save-on-close to race against the debounced IndexedDB write), then close
 * the container. After each close, snapshot integrity events.
 *
 * Then navigate away (home) and back to the book, re-open every level
 * through the rendered sup / hyperlight anchors, and verify every typed
 * sentence is still present — proving no data loss in the
 * DOM→IndexedDB→Postgres path.
 *
 * Final assertion: no integrity mismatches recorded, all sentences round-tripped.
 */

const LEVEL_PHRASES = {
  base: 'baseLevelSentenceXX',
  L1: 'levelOneFootnoteSentenceXX',
  L2: 'levelTwoHyperlightSentenceXX',
  L3: 'levelThreeFootnoteSentenceXX',
  L4: 'levelFourHyperlightSentenceXX',
};

test.describe('Nested authoring stress', () => {
  test('build 4-level nest, close-soon-after-type at each level, verify no data loss', async ({ page, spa }) => {
    test.setTimeout(180_000);

    const timeline = [];
    const snap = async (label) => {
      const s = await spa.snapshotPageState(page, label);
      timeline.push(s);
      // eslint-disable-next-line no-console
      console.log(spa.summariseSnapshot(s));
      return s;
    };

    // Helper: type → wait 400ms (mid-debounce) → close → snapshot integrity
    const checkpointAndClose = async (levelLabel) => {
      await page.waitForTimeout(400);
      const integrityBefore = await spa.snapshotIntegrity(page, { reset: false });
      await spa.closeTopContainer(page);
      await page.waitForTimeout(300); // allow flushAllPendingSaves to land
      const integrityAfter = await spa.snapshotIntegrity(page, { reset: false });
      const newEvents = integrityAfter.slice(integrityBefore.length);
      await snap(`${levelLabel} closed (+${newEvents.length} integrity events)`);
      return newEvents;
    };

    // ── Setup: new book + base sentence ────────────────────────────────
    const { bookId } = await spa.createNewBook(page, spa);
    await snap(`bookCreated ${bookId}`);

    // Type a heading + the base sentence in main content
    await page.click('h1[id="100"]');
    await page.keyboard.type('Nested Stress Test');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(200);
    await page.keyboard.type(LEVEL_PHRASES.base);
    await page.waitForTimeout(400);
    await snap('base sentence typed');

    // Reset integrity log — start clean for the nest
    await page.evaluate(() => window.__resetIntegrityEvents?.());

    // ── L1: footnote on main ───────────────────────────────────────────
    // Cursor is at end of the base sentence after typing
    await spa.insertFootnoteAtCaret(page);
    await snap('L1 footnote opened');
    expect(await spa.getStackDepth(page)).toBe(1);

    await spa.typeAtEndOfActiveEditor(page, LEVEL_PHRASES.L1);
    await snap('L1 typed');

    // ── L2: hyperlight inside L1 ───────────────────────────────────────
    await spa.selectInActiveEditor(page, LEVEL_PHRASES.L1);
    await spa.hyperlightSelection(page);
    await snap('L2 hyperlight opened');
    expect(await spa.getStackDepth(page)).toBe(2);

    await spa.typeAtEndOfActiveEditor(page, LEVEL_PHRASES.L2);
    await snap('L2 typed');

    // ── L3: footnote inside L2 ─────────────────────────────────────────
    await spa.insertFootnoteAtCaret(page);
    await snap('L3 footnote opened');
    expect(await spa.getStackDepth(page)).toBe(3);

    await spa.typeAtEndOfActiveEditor(page, LEVEL_PHRASES.L3);
    await snap('L3 typed');

    // ── L4: hyperlight inside L3 ───────────────────────────────────────
    await spa.selectInActiveEditor(page, LEVEL_PHRASES.L3);
    await spa.hyperlightSelection(page);
    await snap('L4 hyperlight opened');
    expect(await spa.getStackDepth(page)).toBe(4);

    await spa.typeAtEndOfActiveEditor(page, LEVEL_PHRASES.L4);
    await snap('L4 typed');

    // ── Close all levels in reverse, snapshotting integrity at each ────
    const integrityPerLevel = {};
    integrityPerLevel.L4 = await checkpointAndClose('L4');
    integrityPerLevel.L3 = await checkpointAndClose('L3');
    integrityPerLevel.L2 = await checkpointAndClose('L2');
    integrityPerLevel.L1 = await checkpointAndClose('L1');

    expect(await spa.getStackDepth(page)).toBe(0);

    // Wait for cloud sync to go green so all writes have flushed to backend
    await page.waitForFunction(() => {
      const btn = document.getElementById('cloudRef');
      return !!btn && btn.getAttribute('data-last-sync') === 'success' && btn.getAttribute('data-save-state') !== 'saving';
    }, null, { timeout: 20000 }).catch(() => { /* fallback to time wait */ });
    await page.waitForTimeout(500);

    // Exit edit mode (fires the integrity verifier on commit)
    await page.click('#editButton');
    await page.waitForFunction(() => window.isEditing === false, null, { timeout: 5000 });
    await snap('exited edit mode');

    // ── Navigate away, then a FULL page load of the book ──────────────
    // (A new book is private, so it never appears in home's public feed — the
    // old card-click "back" always fell through to this goto anyway.)
    await spa.navigateToHome(page);
    await spa.waitForTransition(page);
    await snap('home');
    await page.goto(`/${bookId}`);
    await page.waitForLoadState('networkidle');
    await snap('re-entered book (fresh load)');

    // ── Re-open every level through rendered sup / hyperlight anchors ─
    // L1: click the footnote ref in main content
    const fnRefs = await page.locator('.main-content sup[fn-count-id], .main-content sup.footnote-ref, .main-content a.footnote-ref').count();
    expect(fnRefs, 'expected at least one footnote ref in main content').toBeGreaterThan(0);
    await page.locator('.main-content sup[fn-count-id], .main-content sup.footnote-ref, .main-content a.footnote-ref').first().click();
    await page.waitForFunction(() => !!document.querySelector('#hyperlit-container.open'), null, { timeout: 8000 });
    await page.waitForTimeout(400);
    await snap('re-opened L1');

    let nestText = await spa.readNestText(page);
    expect(nestText.find(n => n.text.includes(LEVEL_PHRASES.L1)),
      `L1 should contain "${LEVEL_PHRASES.L1}" after re-open. Got: ${JSON.stringify(nestText)}`).toBeTruthy();

    // Each deeper level is entered from the TOP open layer's own content.
    const openNext = async (anchorSel, wantStacked, label, phrase) => {
      // Search the topmost layer first (stacked layers are appended in order).
      const anchor = await page.evaluateHandle((sel) => {
        const layers = [...document.querySelectorAll('.hyperlit-container-stacked.open')];
        const top = layers.length ? layers[layers.length - 1] : document.querySelector('#hyperlit-container.open');
        return top ? top.querySelector(sel) : null;
      }, anchorSel);
      const el = anchor.asElement();
      expect(el, `${label}: no "${anchorSel}" in the top open layer — the nested ${label} anchor did not survive the round trip`).not.toBeNull();
      await el.click();
      await page.waitForFunction(
        (n) => document.querySelectorAll('.hyperlit-container-stacked.open').length >= n,
        wantStacked, { timeout: 8000 }
      );
      await page.waitForTimeout(400);
      await snap(`re-opened ${label}`);
      const t = await spa.readNestText(page);
      expect(t.some(n => n.text.includes(phrase)),
        `${label} should contain "${phrase}" after re-open. Got: ${JSON.stringify(t)}`).toBeTruthy();
    };

    const MARK = 'mark.user-highlight, mark.highlight, .sub-book-content mark';
    const FN = 'sup[fn-count-id], sup.footnote-ref, a.footnote-ref';
    // L2: the hyperlight mark inside L1 → L3: the footnote inside L2 → L4: the
    // hyperlight inside L3. All four sentences must have round-tripped.
    await openNext(MARK, 1, 'L2', LEVEL_PHRASES.L2);
    await openNext(FN, 2, 'L3', LEVEL_PHRASES.L3);
    await openNext(MARK, 3, 'L4', LEVEL_PHRASES.L4);

    // ── Final assertions ───────────────────────────────────────────────
    const allIntegrity = await spa.snapshotIntegrity(page);
    const integrityIssues = allIntegrity.filter(e =>
      e.kind === 'integrityWarn' && e.msg.includes('MISMATCH DETECTED')
    );
    const integrityModalShown = allIntegrity.some(e => e.kind === 'integrityModalShown');
    const integrityReports = allIntegrity.filter(e => e.kind === 'integrityReportSent');

    await test.info().attach('state-timeline.json', {
      body: JSON.stringify(timeline, null, 2),
      contentType: 'application/json',
    });
    await test.info().attach('integrity-events.json', {
      body: JSON.stringify(allIntegrity, null, 2),
      contentType: 'application/json',
    });
    await test.info().attach('per-level-integrity.json', {
      body: JSON.stringify(integrityPerLevel, null, 2),
      contentType: 'application/json',
    });

    if (integrityIssues.length || integrityModalShown || integrityReports.length) {
      // eslint-disable-next-line no-console
      console.log('\n=== INTEGRITY REPORT ===');
      // eslint-disable-next-line no-console
      console.log(`MISMATCH DETECTED: ${integrityIssues.length}`);
      integrityIssues.forEach(e => console.log('  ', e.msg.slice(0, 300)));
      // eslint-disable-next-line no-console
      console.log(`Modal shown: ${integrityModalShown}`);
      // eslint-disable-next-line no-console
      console.log(`Backend reports sent: ${integrityReports.length}`);
      // eslint-disable-next-line no-console
      console.log('========================\n');
    }

    expect(integrityIssues, `Integrity mismatches detected: ${JSON.stringify(integrityIssues)}`).toEqual([]);
    expect(integrityModalShown, 'Integrity modal appeared (mismatch + bug-report prompt)').toBe(false);

    // Known-and-deferred: every sub-book's first <p> uses id="1", which
    // collides when sub-books stack. Fixing this is a large refactor
    // (would require migrating numeric ids to use the data-node-id space).
    // Tracked separately; suppress the noise here so the rest of the
    // assertions remain meaningful.
    const isKnownIdOneCollision = (e) =>
      /Duplicate IDs found:[^a-zA-Z]*1\(\d+\)[^a-zA-Z]*$/.test(e)
      || /Duplicate IDs found:[^a-zA-Z]*1\(\d+\)\s*$/.test(e);
    const errors = spa.filterConsoleErrors(page.consoleErrors)
      .filter(e => !/429.*Too Many Requests/i.test(e))
      .filter(e => !/^🔴 ISSUES FOUND:$/.test(e))           // banner-only line
      .filter(e => !isKnownIdOneCollision(e));
    expect(errors, `Console errors: ${JSON.stringify(errors)}`).toEqual([]);
  });
});
