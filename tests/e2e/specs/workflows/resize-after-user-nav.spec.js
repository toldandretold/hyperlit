/**
 * Resize edge works after a user → reader SPA navigation — REAL mouse drag.
 *
 * The grand tour's resize phase covers reader → home → reader; this covers
 * the user → reader pathway (DifferentTemplate, full body swap). Unlike
 * probeResizeHandle (which falls back to a synthetic mousedown ON the edge —
 * bypassing hit-testing — and would pass even if a real drag were blocked),
 * this does ONLY a real press-hold-drag, so it fails if anything covers or
 * eats the edge: the "I can't drag it" symptom a user reports.
 *
 * Self-contained: it authors its own book with a footnote, so the card it
 * clicks on the user page is guaranteed to exist and to open a container.
 * (It used to depend on E2E_READER_BOOK — an anonymous book that never shows
 * in the user's library — and skipped on essentially every run.)
 */
import { test, expect } from '../../fixtures/navigation.fixture.js';

test('resize edge works after user → reader SPA nav (real mouse only)', async ({ page, spa }) => {
  test.setTimeout(120_000);

  // ── Author a book the e2e user owns, with a footnote to open a container ──
  const { bookId } = await spa.createNewBook(page, spa);
  await page.click('h1[id="100"]');
  await page.keyboard.type('Resize After User Nav');
  await page.keyboard.press('Enter');
  await page.keyboard.type('A paragraph carrying a footnote so the reader can open a hyperlit container.');
  await page.waitForTimeout(300);
  await spa.insertFootnoteAtCaret(page);
  expect(await spa.getStackDepth(page)).toBe(1);
  await spa.typeAtEndOfActiveEditor(page, 'Footnote body text.');
  await page.waitForTimeout(300);
  await spa.closeAllContainers(page);
  await page.evaluate(() => document.getElementById('editButton')?.click());
  await page.waitForFunction(() => window.isEditing === false, null, { timeout: 5000 }).catch(() => {});
  // Durable on the server before the library feed is asked for it.
  await page.waitForFunction(() => {
    const btn = document.getElementById('cloudRef');
    return !!btn && btn.getAttribute('data-last-sync') === 'success' && btn.getAttribute('data-save-state') !== 'saving';
  }, null, { timeout: 20000 });

  // ── User page via the real SPA path, then its Library feed ──
  await spa.navigateToUserPage(page);
  await spa.waitForTransition(page);
  expect(await spa.getStructure(page)).toBe('user');
  await spa.openHomeFeed(page);

  // ── SPA into the reader by clicking THIS book's card (user → reader) ──
  const card = page.locator(`.libraryCard a[href$="/${bookId}"]`).first();
  await expect(card, `no library card for the freshly authored ${bookId}`).toHaveCount(1, { timeout: 15_000 });
  await card.click();
  await spa.waitForTransition(page);
  await page.waitForFunction(() => document.body.getAttribute('data-page') === 'reader', null, { timeout: 8000 });
  expect(await spa.getCurrentBookId(page)).toBe(bookId);

  // Open a hyperlit-container (footnote / hypercite) so the resize edge exists.
  const trigger = page.locator('sup.footnote-ref, sup[fn-count-id]').first();
  await expect(trigger, 'the authored footnote marker should render in the reader').toHaveCount(1, { timeout: 10_000 });
  await trigger.click();
  // Wait until the container has slid fully in — the panel is right-docked and
  // animates via transform: translateX(100%)→translateX(0), so for the first few
  // hundred ms the resize edge sits partly OFF the right of the viewport and a
  // hit-test at its centre returns null (not "covered" — simply off-screen).
  // Wait for the edge centre to be in-viewport AND the topmost element there
  // before measuring, so we test a settled panel, not a mid-transition one.
  await page.waitForFunction(() => {
    const c = document.querySelector('#hyperlit-container.open, .hyperlit-container-stacked.open');
    const edge = c && c.querySelector('.resize-edge, .resize-handle');
    if (!edge) return false;
    // The slide-in transform must have reached REST (translateX(0)) first — `.open`
    // is set at animation START, so the edge is hit-testable mid-slide on a moving
    // target. Mirror helpers/elementProbes.js probeResizeHandle's settle guard.
    const t = getComputedStyle(c).transform;
    const tx = t && t !== 'none' ? new DOMMatrixReadOnly(t).m41 : 0;
    if (Math.abs(tx) > 1) return false;
    const r = edge.getBoundingClientRect();
    const x = r.x + r.width / 2, y = r.y + r.height / 2;
    if (x < 0 || y < 0 || x >= window.innerWidth || y >= window.innerHeight) return false;
    const top = document.elementFromPoint(x, y);
    return !!(top && top.closest('.resize-edge, .resize-handle'));
  }, null, { timeout: 8000 });

  // Geometry + hit-test of the edge centre (what's actually on top there?).
  const geom = await page.evaluate(() => {
    const c = document.querySelector('#hyperlit-container.open, .hyperlit-container-stacked.open');
    const edge = c.querySelector('.resize-edge, .resize-handle');
    const er = edge.getBoundingClientRect();
    const x = er.x + er.width / 2, y = er.y + er.height / 2;
    const top = document.elementFromPoint(x, y);
    return {
      width: c.getBoundingClientRect().width,
      x, y,
      preResizing: edge.classList.contains('resizing'),
      topEl: top ? `${top.tagName.toLowerCase()}#${top.id || ''}.${(top.className || '').toString().trim().split(/\s+/).join('.')}` : null,
      topIsEdge: !!(top && top.closest('.resize-edge, .resize-handle')),
      isResizingStuck: !!(window.containerDragger && window.containerDragger.isResizing),
    };
  });

  // The reported symptom is "nothing happens on drag" — assert the preconditions
  // a real drag needs, then the drag itself, with the geometry in the message.
  const diag = JSON.stringify(geom);
  expect(geom.preResizing, `edge stuck in .resizing before drag — ${diag}`).toBe(false);
  expect(geom.isResizingStuck, `containerDragger.isResizing stuck true before drag — ${diag}`).toBe(false);
  expect(geom.topIsEdge, `resize edge is NOT the topmost element at its centre (something covers it) — ${diag}`).toBe(true);

  // REAL mouse drag only — exactly what a user does. No synthetic fallback.
  await page.mouse.move(geom.x, geom.y);
  await page.mouse.down();
  await page.mouse.move(geom.x - 80, geom.y, { steps: 10 });
  const midResizing = await page.evaluate(() => !!document.querySelector('.resize-edge.resizing, .resize-handle.resizing'));
  await page.mouse.up();

  const after = await page.evaluate(() => {
    const c = document.querySelector('#hyperlit-container.open, .hyperlit-container-stacked.open');
    return { width: c ? c.getBoundingClientRect().width : null };
  });
  const delta = after.width != null ? Math.abs(after.width - geom.width) : 0;

  expect(
    midResizing || delta >= 6,
    `real-mouse drag on .resize-edge did nothing (midResizing=${midResizing}, width ${geom.width}→${after.width}) — ${diag}`,
  ).toBe(true);
});
