/**
 * Desktop caret reveal: a VISIBLE caret never moves the page.
 * npm run test:e2e -- tests/e2e/specs/divEditor/caret-no-jump.spec.js
 *
 * The reader wrapper carries scroll-padding-top: 192px (fragment-nav alignment). The browser's
 * own caret reveal — after a keystroke, a paste/IME/dictation commit, or any .focus() without
 * preventScroll — treats that band as off-screen, so with the caret in the top 192px the page
 * jumped while typing. The old fix only covered KEYDOWN (a 250ms hold), so insertText-style input
 * and toolbar buttons (which refocus the editable) still jumped. Edit mode is now a CSS state rule
 * (layout.css) plus preventScroll on every editor refocus; this spec drives each input channel
 * with the caret ~100px below the wrapper top and asserts scrollTop is UNCHANGED.
 *
 * It also checks the other half of the rule: a caret pushed below the toolbar DOES get scrolled
 * up, and ends up above the toolbar — not hidden behind it.
 *
 * Happy-dom can't see any of this (no layout, no native reveal) — that's why the old unit test
 * passed while the bug shipped.
 */
import { test, expect } from '../../fixtures/navigation.fixture.js';

const MOD = process.platform === 'darwin' ? 'Meta' : 'Control';

async function scrollTop(page) {
  return page.evaluate(() => document.querySelector('.reader-content-wrapper').scrollTop);
}

/** Put a collapsed caret at the end of node `id`'s text (no scrolling side effects). */
async function caretAtEnd(page, id) {
  await page.evaluate((nid) => {
    const el = document.getElementById(nid);
    const r = document.createRange();
    r.selectNodeContents(el);
    r.collapse(false);
    const s = getSelection();
    s.removeAllRanges();
    s.addRange(r);
  }, id);
}

test.describe('divEditor — a visible caret never moves the page (desktop)', () => {
  test('typing, insertText, toolbar bold and undo near the top of the wrapper leave scrollTop alone', async ({ page, spa }) => {
    test.setTimeout(120_000);

    await page.goto('/');
    await page.waitForLoadState('networkidle');
    await page.click('#newBookButton');
    await page.waitForFunction(() => {
      const c = document.getElementById('newbook-container');
      return c && getComputedStyle(c).opacity !== '0' && getComputedStyle(c).width !== '0px';
    }, null, { timeout: 5000 });
    await page.click('#createNewBook');
    await spa.waitForTransition(page);
    await spa.waitForEditMode(page);
    await page.waitForSelector('h1[id="100"]', { timeout: 5000 });

    // Enough paragraphs to scroll well past one screen.
    await page.click('h1[id="100"]');
    for (let i = 0; i < 40; i++) {
      await page.keyboard.press('Enter');
      await page.keyboard.type(`Paragraph ${i} — some words so each line has real width and height.`);
    }
    await page.waitForTimeout(800);

    // Pick a paragraph and scroll so it sits ~100px below the wrapper's top: inside the old 192px
    // band, but plainly visible.
    const targetId = await page.evaluate(() => {
      const w = document.querySelector('.reader-content-wrapper');
      const ps = Array.from(w.querySelectorAll('.main-content p'));
      const p = ps[Math.floor(ps.length / 2)];
      const wr = w.getBoundingClientRect();
      w.scrollTop += p.getBoundingClientRect().top - (wr.top + 100);
      return p.id;
    });
    await page.waitForTimeout(400);
    await caretAtEnd(page, targetId);
    await page.waitForTimeout(200);

    const visibleTop = await page.evaluate((id) => {
      const w = document.querySelector('.reader-content-wrapper').getBoundingClientRect();
      return document.getElementById(id).getBoundingClientRect().top - w.top;
    }, targetId);
    expect(visibleTop, 'precondition: target sits inside the old 192px band').toBeLessThan(180);
    expect(visibleTop).toBeGreaterThan(20);

    const start = await scrollTop(page);
    const steps = [
      ['keyboard.type', async () => page.keyboard.type(' typed')],
      // insertText fires beforeinput/input but NO keydown — the channel the old hold missed
      // (paste, IME commit, dictation, spellcheck all look like this).
      ['keyboard.insertText', async () => page.keyboard.insertText(' inserted')],
      ['toolbar bold', async () => {
        await page.evaluate((id) => {
          const el = document.getElementById(id);
          const t = Array.from(el.childNodes).reverse().find((n) => n.nodeType === Node.TEXT_NODE && n.data.length > 4);
          const r = document.createRange();
          r.setStart(t, t.data.length - 4);
          r.setEnd(t, t.data.length);
          getSelection().removeAllRanges();
          getSelection().addRange(r);
        }, targetId);
        await page.click('#boldButton');
      }],
      ['undo', async () => page.keyboard.press(`${MOD}+z`)],
    ];
    for (const [label, act] of steps) {
      await act();
      await page.waitForTimeout(500);
      expect(Math.abs((await scrollTop(page)) - start), `${label} moved the page with the caret visible`).toBeLessThan(2);
    }
  });

  test('a caret driven below the toolbar is scrolled up to ABOVE the toolbar', async ({ page, spa }) => {
    test.setTimeout(120_000);

    await page.goto('/');
    await page.waitForLoadState('networkidle');
    await page.click('#newBookButton');
    await page.waitForFunction(() => {
      const c = document.getElementById('newbook-container');
      return c && getComputedStyle(c).opacity !== '0' && getComputedStyle(c).width !== '0px';
    }, null, { timeout: 5000 });
    await page.click('#createNewBook');
    await spa.waitForTransition(page);
    await spa.waitForEditMode(page);
    await page.waitForSelector('h1[id="100"]', { timeout: 5000 });

    await page.click('h1[id="100"]');
    for (let i = 0; i < 40; i++) {
      await page.keyboard.press('Enter');
      await page.keyboard.type(`Line ${i} with enough words to wrap at least once in the column width.`);
    }
    await page.waitForTimeout(800);

    // Scroll so a paragraph's END sits just under the toolbar, caret there, then type.
    const id = await page.evaluate(() => {
      const w = document.querySelector('.reader-content-wrapper');
      const tb = document.getElementById('edit-toolbar').getBoundingClientRect();
      const ps = Array.from(w.querySelectorAll('.main-content p'));
      const p = ps[Math.floor(ps.length / 2)];
      w.scrollTop += p.getBoundingClientRect().bottom - (tb.top + 10);
      return p.id;
    });
    await page.waitForTimeout(400);
    await caretAtEnd(page, id);
    await page.keyboard.type(' more words to push the caret along');
    await page.waitForTimeout(600);

    const g = await page.evaluate(() => {
      const r = getSelection().getRangeAt(0).getClientRects();
      const last = r[r.length - 1];
      return { caretBottom: last ? last.bottom : null, toolbarTop: document.getElementById('edit-toolbar').getBoundingClientRect().top };
    });
    expect(g.caretBottom).not.toBeNull();
    expect(g.caretBottom, 'caret must end ABOVE the edit toolbar, not behind it').toBeLessThanOrEqual(g.toolbarTop);
  });
});
