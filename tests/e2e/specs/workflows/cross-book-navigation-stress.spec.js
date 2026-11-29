import { test, expect } from '../../fixtures/navigation.fixture.js';

/**
 * Cross-book navigation: deep-stack back-restore + leak stress.
 *
 * ONE two-book setup drives two complementary checks (they used to be two
 * specs, nested-hypercite-chain "Test 2" and this one, each building the same
 * two books from scratch).
 *
 * Setup: book A gets a 3-deep nest (footnote → hyperlight → footnote) left
 * OPEN, and a hypercite copied from the innermost level; book B gets that
 * hypercite pasted plus its own footnote.
 *
 * ── Part 1: strict checkpoints (the user-reported deep-stack bugs) ──
 *   - cross-book popstate back into A restores the SAVED containerStack
 *     (visible === historyStackDepth, and depth > 0) — guards
 *     BookToBookTransition.updateUrlWithStatePreservation;
 *   - at A's original cs=3 entry all 3 layers are visible AND all four typed
 *     phrases are in the DOM (catches the base container closing mid-restore
 *     while stacked layers float over an empty body);
 *   - a forward-then-back cycle restores depth 3 again (idempotent);
 *   - forward-leak: SPA A→B, open B's panel, back/back to A, forward/forward
 *     to B — at every step no container in the DOM may be bound to the other
 *     book (container ATTRIBUTION by data-book-id), and B's panel must close.
 *
 * ── Part 2: fixed-sequence stress walk (30 steps) ──
 *   Mixed back/forward bursts, direction reversals, SPA hops and hypercite
 *   clicks across both books. After EVERY step: zero orphan stacked
 *   containers, visible count === historyStackDepth, and anything open must
 *   close on its overlay. The sequence is FIXED (not randomised) so a failure
 *   reproduces deterministically.
 */

const PHRASES = {
  L0: 'alphaSourceTextXX',
  L1: 'betaSubBookTextXX',
  L2: 'gammaHyperlightTextXX',
  L3: 'deltaInnerFootnoteXX',
  BL1: 'BfootnoteZetaXX',
};

test.describe('Cross-book navigation', () => {
  test('deep-stack back-restore, no cross-book leaks, then a 30-step stress walk', async ({ page, spa }) => {
    test.setTimeout(420_000);


    const timeline = [];
    const snap = async (label) => {
      const s = await spa.snapshotPageState(page, label);
      timeline.push(s);
      // eslint-disable-next-line no-console
      console.log(spa.summariseSnapshot(s));
      return s;
    };

    // ── Build chain in book A: footnote → hyperlight → footnote ──────
    const { bookId: bookAId } = await spa.createNewBook(page, spa);
    await snap(`A book created ${bookAId}`);

    await page.click('h1[id="100"]');
    await page.keyboard.type('Cross-Book Back Restore Test');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(200);
    await page.keyboard.type(PHRASES.L0);
    await page.waitForTimeout(400);
    await snap('A L0 typed');

    await spa.insertFootnoteAtCaret(page);
    expect(await spa.getStackDepth(page)).toBe(1);
    await spa.typeAtEndOfActiveEditor(page, PHRASES.L1);
    await page.waitForTimeout(300);
    await snap('A L1 typed');

    await spa.selectInActiveEditor(page, PHRASES.L1);
    await spa.hyperlightSelection(page);
    expect(await spa.getStackDepth(page)).toBe(2);
    await spa.typeAtEndOfActiveEditor(page, PHRASES.L2);
    await page.waitForTimeout(300);
    await snap('A L2 typed');

    await spa.insertFootnoteAtCaret(page);
    expect(await spa.getStackDepth(page)).toBe(3);
    await spa.typeAtEndOfActiveEditor(page, PHRASES.L3);
    await page.waitForTimeout(400);
    await snap('A L3 typed (all 3 layers open)');

    // ── Copy hypercite from deepest level ───────────────────────────
    await spa.selectInActiveEditor(page, PHRASES.L3);
    const clipDeepest = await spa.copyHyperciteFromActiveEditor(page);
    expect(clipDeepest.hyperciteId).toMatch(/^hypercite_/);
    await snap(`A clipDeepest copied ${clipDeepest.hyperciteId}`);

    // Wait for sync so the new hypercite is durable, exit edit mode
    await page.waitForFunction(() => {
      const btn = document.getElementById('cloudRef');
      return !!btn && btn.getAttribute('data-last-sync') === 'success' && btn.getAttribute('data-save-state') !== 'saving';
    }, null, { timeout: 20000 }).catch(() => {});
    await page.waitForTimeout(500);

    // Sanity: we should still have all 3 containers open
    const depthAfterCopy = await spa.getStackDepth(page);
    expect(depthAfterCopy, 'all 3 layers should still be open in book A').toBe(3);

    // ── Create book B and paste the hypercite ───────────────────────
    // Closing book A's containers via go-home would tear down our stack.
    // We need book B to be reachable WITHOUT touching A's history entry
    // (which carries the deep stack we want to restore later).
    //
    // Trick: open #newBook directly without using navigation. That
    // pushes a new SPA entry on top of A's deep-stack entry.
    await page.evaluate(() => {
      // Hide the container UI without closing the stack — just navigate
      // home as a real user would (clicking the logo). The logo nav
      // pushes a new history entry.
      const logoNav = document.getElementById('homeButtonNav');
      if (logoNav) logoNav.click();
    });
    await spa.waitForTransition(page);

    // The homeButtonNav SPA transition leaks book A's containerStack into
    // the NEW (home) history entry's state. If we don't clean it, the
    // next book's creation flow inherits a non-null containerStack and
    // tries (and fails) to "restore" it — the symptom is an invisible
    // edit-toolbar in the newly-created book B. Clear it on the home
    // entry only; book A's prior entry keeps its stack untouched.
    await page.evaluate(() => {
      const cur = history.state || {};
      if (cur.containerStack) {
        history.replaceState(
          { ...cur, containerStack: null, containerStackBookId: null, hyperlitContainer: null },
          '',
          window.location.href
        );
      }
    });
    await snap('home (after leaving book A with stack open, state cleaned)');

    // Wait for any in-flight container teardown to settle before opening
    // the new-book overlay.
    await page.waitForFunction(() => {
      return document.querySelectorAll('.hyperlit-container-stacked').length === 0
        && !document.querySelector('#hyperlit-container.open');
    }, null, { timeout: 5000 }).catch(() => {});

    await page.click('#newBookButton');
    await page.waitForFunction(() => {
      const c = document.getElementById('newbook-container');
      return c && window.getComputedStyle(c).opacity !== '0' && window.getComputedStyle(c).width !== '0px';
    }, null, { timeout: 5000 });
    await page.click('#createNewBook');
    await spa.waitForTransition(page);

    // Defensive: if the new book lands with edit-toolbar hidden but
    // isEditing=true (state-leak side-effect we've seen), nudge it by
    // toggling edit mode off-and-on so the toolbar render runs clean.
    try {
      await spa.waitForEditMode(page);
    } catch (e) {
      const isEditing = await page.evaluate(() => window.isEditing === true);
      if (isEditing) {
        await page.click('#editButton');
        await page.waitForFunction(() => window.isEditing === false, null, { timeout: 5000 });
        await page.click('#editButton');
      } else {
        // First enable attempt died silently (isEditing never went true) — do
        // what a real user would: click the pencil. With the product fixes
        // (empty-loader resolves the first-chunk promise; enableEditMode's
        // parked-await timeout) this retry can actually succeed instead of
        // hitting a stuck editModeCheckInProgress.
        await page.click('#editButton');
      }
      await spa.waitForEditMode(page);
    }
    const bookBId = await spa.getCurrentBookId(page);
    expect(bookBId).toMatch(/^book_\d+/);
    expect(bookBId).not.toBe(bookAId);
    await snap(`B book created ${bookBId}`);

    // Type a paste anchor and paste the hypercite
    await page.click('h1[id="100"]');
    await page.keyboard.type('Paste Destination');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(200);
    await page.keyboard.type('paste anchor here');
    await page.waitForTimeout(300);
    await spa.pasteHyperciteContent(page, clipDeepest.html, clipDeepest.text);
    await page.waitForSelector('.main-content a.open-icon[href*="' + clipDeepest.hyperciteId + '"]', { timeout: 10000 });
    await page.waitForTimeout(400);
    await snap('B paste landed');

    // B gets its own footnote too, so the stress walk below swaps one book's
    // containers for another's rather than tearing A down into an empty B.
    await spa.insertFootnoteAtCaret(page);
    expect(await spa.getStackDepth(page)).toBe(1);
    await spa.typeAtEndOfActiveEditor(page, PHRASES.BL1);
    await page.waitForTimeout(300);
    await spa.closeAllContainers(page);

    // Exit edit mode + wait for sync. Programmatic click: a lingering
    // #ref-overlay must not swallow it.
    await page.evaluate(() => document.getElementById('editButton')?.click());
    await page.waitForFunction(() => window.isEditing === false, null, { timeout: 5000 }).catch(() => {});
    await page.waitForFunction(() => {
      const btn = document.getElementById('cloudRef');
      return !!btn && btn.getAttribute('data-last-sync') === 'success' && btn.getAttribute('data-save-state') !== 'saving';
    }, null, { timeout: 20000 }).catch(() => {});

    // ── Click the pasted hypercite link → SPA back to book A ────────
    // Use the existing helper which clicks the open-icon then
    // "See in source text" to perform the navigation.
    //
    // NOTE on assertion depth: the L3 hypercite href encodes the L3
    // sub-book as its target (sourceBookId = `book_X/Fn_L3_id`). When
    // the SPA navigates there, it opens the parent chain up to the
    // PARENT of the hypercite target (typically L2, the hyperlight
    // that contains the L3 footnote ref). The user then clicks the
    // L3 footnote ref to drill in. So we should only expect depth >= 1
    // here, not depth 3.
    await spa.navigateViaHypercite(page);
    // Wait for the SPA transition (loading curtain) to finish — a fixed sleep
    // here raced the book-A load and snapped mid-curtain (80% loading, no
    // containers yet). Then wait for the deferred container restoration itself.
    await spa.waitForTransition(page);
    await page.waitForFunction(() => {
      const main = document.getElementById('hyperlit-container');
      return (main && main.classList.contains('open'))
        || document.querySelectorAll('.hyperlit-container-stacked').length > 0;
    }, null, { timeout: 15000 }).catch(() => {}); // snap() below reports the real state
    await page.waitForTimeout(500); // let post-open layout settle

    const restoredSnap = await snap('A restored via hypercite click from B');
    expect(restoredSnap.bookId, 'cross-book click should land in book A').toBe(bookAId);

    const visibleStack = restoredSnap.stackedContainersOpen
      + (restoredSnap.openMainContainer ? 1 : 0);
    expect(
      visibleStack,
      `cross-book click should open at least 1 container in book A. ` +
      `Got openMainContainer=${restoredSnap.openMainContainer}, ` +
      `stackedContainersOpen=${restoredSnap.stackedContainersOpen}.`
    ).toBeGreaterThanOrEqual(1);

    // ── Browser-back: walk back through entries, capturing two
    //    load-bearing transitions for strict assertions:
    //
    //    (1) CROSS-BOOK BACK: the first step where bookId transitions
    //        from non-A (book B or null/home) back to book A. THIS is
    //        the path the BookToBookTransition.updateUrlWithStatePreservation
    //        fix targets — if popstate nulls the destination entry's
    //        containerStack, the restored depth at this step will be 0
    //        instead of matching the entry's historyStackDepth.
    //
    //    (2) DEEP-STACK ENTRY (cs=3): book A's original cs=3 entry with
    //        saved containerStack=[L1,L2,L3]. Restoration here must
    //        rebuild all 3 layers (catches the closeContainer-mid-
    //        restoration regression).
    //
    // History at this point (approx):
    //   ..., A-cs=3(saved), A-cs=2, A-cs=1, A-cs=0, home, B-edit,
    //   A-via-click(cs=2) (current)
    //
    // We walk back snapshotting each step, cap at 10 as a safety net.
    let crossBookBackSnap = null;
    let deepStackRestoredSnap = null;
    let prevBookId = restoredSnap.bookId;
    for (let i = 0; i < 10; i++) {
      await page.goBack();
      await spa.waitForTransition(page);
      await page.waitForTimeout(700);
      const s = await snap(`browser-back step ${i + 1}`);

      // (1) Detect the cross-book-back transition: previous step was
      // NOT book A (B or home), this step IS book A.
      if (
        crossBookBackSnap === null
        && s.bookId === bookAId
        && prevBookId !== bookAId
      ) {
        crossBookBackSnap = s;
      }

      // (2) Match the deep-stack entry by both URL marker AND saved
      // containerStack depth — that way we know we're at the exact
      // entry where 3 layers were originally saved, not a coincidental
      // cs=3 entry.
      if (
        s.bookId === bookAId
        && /[?&]cs=3\b/.test(s.url)
        && s.historyStackDepth === 3
      ) {
        deepStackRestoredSnap = s;
        break;
      }
      prevBookId = s.bookId;
    }

    expect(
      crossBookBackSnap,
      'should observe a cross-book popstate transition back into book A during back-walk'
    ).not.toBeNull();
    expect(
      deepStackRestoredSnap,
      'should reach book A deep-stack entry (cs=3 + historyStackDepth=3) via successive browser-back presses'
    ).not.toBeNull();

    // ★ CROSS-BOOK POPSTATE ASSERTION ★
    // At the cross-book back step, the destination entry's saved
    // containerStack (historyStackDepth) must equal the visible stack —
    // i.e. popstate restored what was saved, not a nulled value.
    //
    // Without the BookToBookTransition.updateUrlWithStatePreservation
    // fix, the destination state's containerStack would be nulled
    // before restoration, so historyStackDepth would be 0 (or
    // visibleStack would be 0 if state was preserved but restoration
    // skipped). Either failure mode is caught.
    const crossBookVisible = crossBookBackSnap.stackedContainersOpen
      + (crossBookBackSnap.openMainContainer ? 1 : 0);
    expect(
      crossBookVisible,
      `cross-book popstate must restore saved containerStack. ` +
      `Got historyStackDepth=${crossBookBackSnap.historyStackDepth}, ` +
      `visibleStack=${crossBookVisible} ` +
      `(stackedContainersOpen=${crossBookBackSnap.stackedContainersOpen}, ` +
      `openMainContainer=${crossBookBackSnap.openMainContainer}). ` +
      `URL: ${crossBookBackSnap.url}`
    ).toBe(crossBookBackSnap.historyStackDepth);
    expect(
      crossBookBackSnap.historyStackDepth,
      `cross-book back destination entry should have saved containerStack ` +
      `(non-zero historyStackDepth). If this is 0, the fix preserving ` +
      `containerStack on popstate in BookToBookTransition has regressed.`
    ).toBeGreaterThan(0);

    // ★ THE LOAD-BEARING ASSERTION ★
    // At the deep-stack entry, containerStack=[L1,L2,L3] was saved and
    // popstate restoration must rebuild all 3 layers.
    const deepVisible = deepStackRestoredSnap.stackedContainersOpen
      + (deepStackRestoredSnap.openMainContainer ? 1 : 0);
    expect(
      deepVisible,
      `at book A deep-stack entry, expected 3 containers restored from saved containerStack. ` +
      `Got openMainContainer=${deepStackRestoredSnap.openMainContainer}, ` +
      `stackedContainersOpen=${deepStackRestoredSnap.stackedContainersOpen}, ` +
      `historyStackDepth=${deepStackRestoredSnap.historyStackDepth}. ` +
      `Snapshot: ${spa.summariseSnapshot(deepStackRestoredSnap)}`
    ).toBe(3);

    // Verify all 4 typed phrases are present somewhere in the DOM —
    // catches the closeContainer-mid-restoration regression where
    // the base container visually closed while stacked layers floated
    // over an empty body.
    const textPresence = await page.evaluate((phrases) => {
      const surfaces = [
        document.querySelector('.main-content'),
        ...document.querySelectorAll('.sub-book-content'),
      ];
      const out = {};
      for (const [key, phrase] of Object.entries(phrases)) {
        out[key] = surfaces.some(s => s && (s.textContent || '').includes(phrase));
      }
      return out;
    }, PHRASES);
    expect(textPresence.L0, 'L0 text should be visible (base book)').toBe(true);
    expect(textPresence.L1, 'L1 text should be visible (footnote)').toBe(true);
    expect(textPresence.L2, 'L2 text should be visible (hyperlight)').toBe(true);
    expect(textPresence.L3, 'L3 text should be visible (innermost footnote)').toBe(true);

    // ── Round-trip: forward then back should also restore cleanly ──
    // (Once we've reached the deep-stack entry, forward goes to the
    // next entry in history, then back again should re-restore.)
    await page.goForward();
    await spa.waitForTransition(page);
    await page.waitForTimeout(700);
    await snap('forward step after deep-stack restore');

    await page.goBack();
    await spa.waitForTransition(page);
    await page.waitForTimeout(1000);
    const restoredAgain = await snap('back after forward — deep stack again');
    expect(restoredAgain.bookId, 'browser back should land in book A again').toBe(bookAId);

    const visibleStackAgain = restoredAgain.stackedContainersOpen
      + (restoredAgain.openMainContainer ? 1 : 0);
    expect(
      visibleStackAgain,
      `after forward-then-back cycle, expected 3 containers visible again. ` +
      `Got openMainContainer=${restoredAgain.openMainContainer}, ` +
      `stackedContainersOpen=${restoredAgain.stackedContainersOpen}. ` +
      `Snapshot: ${spa.summariseSnapshot(restoredAgain)}`
    ).toBe(3);

    // ── ★ CROSS-BOOK FORWARD-LEAK DETECTION ★ ───────────────────────
    // User-reported bug (2026-05-16): pressing forward from book A
    // (containers open) into book B leaves book A's containers stuck
    // on top of book B's content, AND they can't be closed (zombie
    // overlays whose handlers are bound to a destroyed page context).
    //
    // The bug is the inverse of the back-restore path: we have a
    // working test for "back to A restores stack", but NO test for
    // "forward away from A tears down stack". The hyperlitManager
    // rebind-instead-of-destroy logic added in core.js for in-use
    // detection may be firing in the wrong context (cross-book book
    // switch) and preventing the previous book's containers from
    // being cleaned up.
    //
    // We currently sit at A-cs=3 (depth 3 restored). Forward history
    // here only contains more book-A entries (the original cross-book
    // entries got truncated during all the back-walking), so we can't
    // simply press forward to reach book B. Instead we trigger a
    // fresh SPA navigation A → B by clicking a programmatic anchor —
    // exactly equivalent to clicking a hypercite that points to B.
    //
    // Then the test sequence is:
    //   (a) After A → B SPA nav: assert no A-containers leaked into B.
    //   (b) Press back → A-cs=3 restored to depth 3.
    //   (c) Press forward → B (popstate, cross-book FORWARD): assert
    //       no A-containers leaked. THIS is the path the user
    //       reproduced manually.
    //
    // At every step capture container *attribution* (which book each
    // open container's sub-book content belongs to) so any failure
    // pinpoints exactly which layers are zombies.
    const captureContainerAttribution = async () => {
      return page.evaluate(() => {
        const inspect = (el, layerName) => {
          const subBook = el.querySelector('[data-book-id]');
          const subBookId = subBook?.getAttribute('data-book-id') || null;
          // ownerBook = the parent book this container's content lives in.
          // data-book-id is either `book_<n>` or `book_<n>/<sub>`; the
          // owner is everything before the first `/`.
          const ownerBook = subBookId ? subBookId.split('/')[0] : null;
          return {
            layer: layerName,
            classes: el.className,
            isOpen: el.classList.contains('open'),
            subBookId,
            ownerBook,
          };
        };
        const out = { currentBook: window.book || null, base: null, stacked: [], orphans: [] };
        const base = document.querySelector('#hyperlit-container');
        if (base && base.classList.contains('open')) {
          out.base = inspect(base, 'base');
        }
        const allStacked = [...document.querySelectorAll('.hyperlit-container-stacked')];
        allStacked.forEach((el, i) => {
          const info = inspect(el, `stacked-${i}`);
          if (info.isOpen) out.stacked.push(info);
          else out.orphans.push(info); // present in DOM but not .open = zombie
        });
        return out;
      });
    };

    const assertNoLeak = (snap, attr, label) => {
      const visible = snap.stackedContainersOpen + (snap.openMainContainer ? 1 : 0);
      expect(
        visible,
        `${label}: expected 0 hyperlit containers visible in destination book, ` +
        `got ${visible} (openMainContainer=${snap.openMainContainer}, ` +
        `stackedContainersOpen=${snap.stackedContainersOpen}). ` +
        `Attribution: base=${JSON.stringify(attr.base)}, ` +
        `stacked=${JSON.stringify(attr.stacked)}.`
      ).toBe(0);

      const all = [
        ...(attr.base ? [attr.base] : []),
        ...attr.stacked,
        ...attr.orphans,
      ];
      const zombies = all.filter(
        c => c.ownerBook && c.ownerBook !== snap.bookId
      );
      expect(
        zombies,
        `${label}: no hyperlit container in the DOM should be bound to a ` +
        `different book. Currently in ${snap.bookId} but found ${zombies.length} ` +
        `container(s) bound to other books: ${JSON.stringify(zombies, null, 2)}. ` +
        `This is the "containers persist from book A into book B" bug.`
      ).toEqual([]);
    };

    // The user's manual repro was navigating between two books that
    // *both* have containers open. To genuinely trigger the leak we
    // need B to have its own stack too — otherwise tearing down A
    // into an empty B isn't testing the same code path as swapping
    // one book's stack for another's.
    //
    // Sequence:
    //   (a) A-cs=3 (depth 3) — current
    //   (b) Synthetic anchor click → SPA nav to B (B-cs=0)
    //   (c) Click pasted hypercite in B → opens reference container
    //       in B (B-cs=1). Now both books have stacks in history.
    //   (d) Back to B-cs=0 (close B's container via popstate)
    //   (e) Back to A-cs=3 — assert A's depth 3 restored, NO B
    //       remnants
    //   (f) Forward to B-cs=0 — assert NO A containers leaked
    //   (g) Forward to B-cs=1 — assert B's container restored, NO A
    //       containers leaked
    //
    // At every step `captureContainerAttribution` records *which book*
    // each open/orphan container's content belongs to. Any container
    // whose `ownerBook` ≠ the current page's bookId is a zombie leak.
    const logAttr = (label, attr) => {
      // eslint-disable-next-line no-console
      console.log(
        `  attribution[${label}]: current=${attr.currentBook} ` +
        `base=${attr.base ? attr.base.ownerBook : 'none'} ` +
        `stacked=[${attr.stacked.map(c => c.ownerBook).join(',')}] ` +
        `orphans=${attr.orphans.length}`
      );
    };

    // (b) A-cs=3 → B via synthetic anchor click.
    await page.evaluate((targetBookId) => {
      const a = document.createElement('a');
      a.href = `/${targetBookId}`;
      a.style.display = 'none';
      document.body.appendChild(a);
      a.click();
      a.remove();
    }, bookBId);
    await spa.waitForTransition(page);
    await page.waitForTimeout(1000);
    const inB0 = await snap('B-cs=0 reached via SPA nav from A-cs=3');
    const inB0Attr = await captureContainerAttribution();
    logAttr('B-cs=0', inB0Attr);
    expect(inB0.bookId, 'SPA nav A→B should land in book B').toBe(bookBId);
    assertNoLeak(inB0, inB0Attr, 'A→B SPA nav (A had depth 3, B should be clean)');

    // (c) Click the pasted hypercite in B → opens reference container.
    // This is real user behaviour and gives B its own depth-1 stack
    // pushed onto history.
    await page.click(`.main-content a.open-icon[href*="${clipDeepest.hyperciteId}"]`);
    await page.waitForFunction(() => {
      const base = document.querySelector('#hyperlit-container');
      return base && base.classList.contains('open');
    }, null, { timeout: 5000 });
    await page.waitForTimeout(700);
    const inB1 = await snap('B-cs=1: hypercite ref container opened in B');
    const inB1Attr = await captureContainerAttribution();
    logAttr('B-cs=1', inB1Attr);
    expect(inB1.bookId, 'still in book B').toBe(bookBId);
    const inB1Visible = inB1.stackedContainersOpen + (inB1.openMainContainer ? 1 : 0);
    expect(
      inB1Visible,
      `B-cs=1 should have B's own container open (depth 1). ` +
      `Got visibleStack=${inB1Visible}.`
    ).toBeGreaterThanOrEqual(1);
    // B's container's content should belong to A (the source-text panel
    // shows A's content), but the BOOK we're navigating is still B.
    // The leak check is for ORPHAN containers, not legitimate B
    // containers showing A content. So skip leak check here — both
    // are expected at this state.

    // (d) Back: B-cs=1 → B-cs=0. B's container should close.
    await page.goBack();
    await spa.waitForTransition(page);
    await page.waitForTimeout(800);
    const backB0 = await snap('back B-cs=1 → B-cs=0 (B container should close)');
    const backB0Attr = await captureContainerAttribution();
    logAttr('back B-cs=0', backB0Attr);
    expect(backB0.bookId, 'still in B').toBe(bookBId);
    assertNoLeak(backB0, backB0Attr, 'B-cs=1 → B-cs=0 (same-book popstate close)');

    // (e) Back: B-cs=0 → A-cs=3. THIS is the cross-book back path.
    // A's depth-3 stack must restore from saved containerStack, and
    // there must be no remnants of B's container.
    await page.goBack();
    await spa.waitForTransition(page);
    await page.waitForTimeout(1000);
    const backA3 = await snap('back B-cs=0 → A-cs=3 (★ swap B stack for A stack ★)');
    const backA3Attr = await captureContainerAttribution();
    logAttr('back A-cs=3', backA3Attr);
    expect(backA3.bookId, 'back should land in book A').toBe(bookAId);
    const backA3Visible = backA3.stackedContainersOpen + (backA3.openMainContainer ? 1 : 0);
    expect(
      backA3Visible,
      `back from B-cs=0 to A-cs=3 must restore A's depth-3 stack from ` +
      `saved containerStack. Got visibleStack=${backA3Visible}, ` +
      `historyStackDepth=${backA3.historyStackDepth}.`
    ).toBe(3);
    // Orphan check: no zombies left behind from B's session.
    expect(
      backA3Attr.orphans.length,
      `After cross-book back B → A, no orphan .hyperlit-container-stacked ` +
      `DOM nodes should remain from B's session. Found ${backA3Attr.orphans.length}: ` +
      `${JSON.stringify(backA3Attr.orphans, null, 2)}.`
    ).toBe(0);

    // (f) Forward: A-cs=3 → B-cs=0. ★ THE LOAD-BEARING USER REPRO ★
    // Forward from book A (depth-3 stack visible) to book B (no
    // containers expected). User reported A's containers persisting
    // into B here.
    await page.goForward();
    await spa.waitForTransition(page);
    await page.waitForTimeout(1000);
    const fwdB0 = await snap('forward A-cs=3 → B-cs=0 (★ user-bug repro ★)');
    const fwdB0Attr = await captureContainerAttribution();
    logAttr('fwd B-cs=0', fwdB0Attr);
    expect(fwdB0.bookId, 'forward should land in book B').toBe(bookBId);
    assertNoLeak(fwdB0, fwdB0Attr, '★ A→B forward popstate (A had depth 3) — user-reported leak ★');

    // (g) Forward: B-cs=0 → B-cs=1. B's container should restore.
    //
    // Note: B-cs=1 is B's citation-reference panel for the hypercite
    // pasted from A, so the OPEN container legitimately mounts A's
    // source-text content. We can't distinguish "leaked A container"
    // from "legitimate B reference panel showing A content" by
    // data-book-id alone — both look the same. The catchable invariant
    // is COUNT vs historyStackDepth: containers visible must match the
    // saved state's depth. If B-cs=1 saved depth=1 and 1 container is
    // visible → OK. If 2 are visible → one is leaked.
    await page.goForward();
    await spa.waitForTransition(page);
    await page.waitForTimeout(1000);
    const fwdB1 = await snap('forward B-cs=0 → B-cs=1 (B container should restore)');
    const fwdB1Attr = await captureContainerAttribution();
    logAttr('fwd B-cs=1', fwdB1Attr);
    expect(fwdB1.bookId, 'still in B').toBe(bookBId);
    const fwdB1Visible = fwdB1.stackedContainersOpen + (fwdB1.openMainContainer ? 1 : 0);
    expect(
      fwdB1Visible,
      `B-cs=1 popstate must restore exactly historyStackDepth containers — ` +
      `extra containers indicate a leak from book A. ` +
      `Got visibleStack=${fwdB1Visible}, historyStackDepth=${fwdB1.historyStackDepth}.`
    ).toBe(fwdB1.historyStackDepth);
    // Orphan check: no .hyperlit-container-stacked nodes should exist
    // in the DOM without the .open class. Orphans are zombies left
    // behind from the previous book's session.
    expect(
      fwdB1Attr.orphans.length,
      `After forward popstate, no orphan .hyperlit-container-stacked ` +
      `DOM nodes should remain. Found ${fwdB1Attr.orphans.length}: ` +
      `${JSON.stringify(fwdB1Attr.orphans, null, 2)}.`
    ).toBe(0);

    // (h) The "can't even be closed" symptom: B's restored container must
    // actually close on its overlay (closeAllContainers throws if a layer
    // survives). This also leaves B clean for the stress walk below.
    await spa.closeAllContainers(page);
    const afterClose = await captureContainerAttribution();
    logAttr('after close', afterClose);
    expect(afterClose.orphans.length, 'no orphan stacked containers after closing B\'s panel').toBe(0);

    // ═══════════════════════════════════════════════════════════════
    // Stress-walk invariants (checked after EVERY step):
    //   - zero orphan .hyperlit-container-stacked nodes (zombies)
    //   - visible container count === the entry's historyStackDepth
    //   - anything open can actually be CLOSED by its overlay
    // ═══════════════════════════════════════════════════════════════
    const visibleCount = (s) => s.stackedContainersOpen + (s.openMainContainer ? 1 : 0);
    const assertHealthy = (label, s, attr) => {
      const want = s.historyStackDepth;
      const got = visibleCount(s);
      logAttr(label, attr);
      expect(attr.orphans.length,
        `${label}: orphan zombies found (${attr.orphans.length}) — .hyperlit-container-stacked DOM nodes without .open. ${JSON.stringify(attr.orphans, null, 2)}`
      ).toBe(0);
      expect(got,
        `${label}: visible container count (${got}) ≠ historyStackDepth (${want}). openMainContainer=${s.openMainContainer}, stackedContainersOpen=${s.stackedContainersOpen}. Attribution: base=${JSON.stringify(attr.base)}, stacked=${JSON.stringify(attr.stacked)}.`
      ).toBe(want);
    };
    const tryCloseAll = async (label) => {
      try {
        await spa.closeAllContainers(page);
      } catch (e) {
        throw new Error(`${label}: open container(s) could not be closed by their overlay — the "can't even be closed" zombie symptom. ${e.message}`);
      }
    };

    // Part 2 starts from B, containers closed, read mode.
    // ═══════════════════════════════════════════════════════════════
    // STRESS LOOP — fixed action sequence for reproducibility.
    //
    // Each action either:
    //   - navigates (back/forward/spa-nav-to-other-book)
    //   - opens a container (click hypercite open-icon)
    //   - scrolls
    //
    // After every action: snapshot + assertHealthy (orphans=0 and
    // visible-count = historyStackDepth). Containers are probed for
    // closability on every step where any are open.
    // ═══════════════════════════════════════════════════════════════

    // Action helpers
    const doBack = async () => {
      const beforeUrl = await page.evaluate(() => window.location.href);
      await page.goBack();
      await spa.waitForTransition(page);
      await page.waitForTimeout(700);
      const afterUrl = await page.evaluate(() => window.location.href);
      return beforeUrl !== afterUrl;
    };
    const doForward = async () => {
      const beforeUrl = await page.evaluate(() => window.location.href);
      await page.goForward();
      await spa.waitForTransition(page);
      await page.waitForTimeout(700);
      const afterUrl = await page.evaluate(() => window.location.href);
      return beforeUrl !== afterUrl;
    };
    const doSpaNavToOtherBook = async (targetBookId) => {
      await page.evaluate((id) => {
        const a = document.createElement('a');
        a.href = `/${id}`;
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        a.remove();
      }, targetBookId);
      await spa.waitForTransition(page);
      await page.waitForTimeout(800);
    };
    const doClickHypercite = async (hyperciteId) => {
      const selector = `.main-content a.open-icon[href*="${hyperciteId}"]`;
      const exists = await page.locator(selector).count();
      if (!exists) return false;
      await page.click(selector);
      await page.waitForFunction(() => {
        const base = document.querySelector('#hyperlit-container');
        return base && base.classList.contains('open');
      }, null, { timeout: 5000 }).catch(() => {});
      await page.waitForTimeout(700);
      return true;
    };
    const doScroll = async (px) => {
      await page.evaluate((p) => window.scrollBy(0, p), px);
      await page.waitForTimeout(300);
    };

    // Fixed sequence — design hits the spots most likely to leak:
    //   - direction reversal (back→forward)
    //   - bursts of same direction (back, back, back)
    //   - cross-book transitions inside bursts
    //   - opening containers between transitions
    //   - mixed scroll/open/navigation
    const sequence = [
      { name: 'spa-nav→A', fn: () => doSpaNavToOtherBook(bookAId) },
      { name: 'back', fn: doBack },
      { name: 'forward', fn: doForward },
      { name: 'forward', fn: doForward },
      { name: 'back', fn: doBack },
      { name: 'back', fn: doBack },
      { name: 'spa-nav→B', fn: () => doSpaNavToOtherBook(bookBId) },
      { name: 'click-hypercite-in-B→A', fn: () => doClickHypercite(clipDeepest.hyperciteId) },
      { name: 'back', fn: doBack },
      { name: 'forward', fn: doForward },
      { name: 'back', fn: doBack },
      { name: 'back', fn: doBack },
      { name: 'forward', fn: doForward },
      { name: 'forward', fn: doForward },
      { name: 'forward', fn: doForward },
      { name: 'scroll-down', fn: () => doScroll(400) },
      { name: 'back', fn: doBack },
      { name: 'scroll-up', fn: () => doScroll(-400) },
      { name: 'forward', fn: doForward },
      { name: 'spa-nav→A', fn: () => doSpaNavToOtherBook(bookAId) },
      { name: 'spa-nav→B', fn: () => doSpaNavToOtherBook(bookBId) },
      { name: 'back', fn: doBack },
      { name: 'back', fn: doBack },
      { name: 'back', fn: doBack },
      { name: 'forward', fn: doForward },
      { name: 'forward', fn: doForward },
      { name: 'click-hypercite', fn: () => doClickHypercite(clipDeepest.hyperciteId) },
      { name: 'back', fn: doBack },
      { name: 'back', fn: doBack },
      { name: 'forward', fn: doForward },
    ];

    for (let i = 0; i < sequence.length; i++) {
      const step = sequence[i];
      const advanced = await step.fn();
      const s = await snap(`step ${i + 1}: ${step.name}${advanced === false ? ' (no-op)' : ''}`);
      const attr = await captureContainerAttribution();
      assertHealthy(`step ${i + 1} (${step.name})`, s, attr);
      // Anything open must be closable — and closing it (as a real user
      // would) is part of the walk: the next step starts from that state.
      if (visibleCount(s) > 0) await tryCloseAll(`step ${i + 1} (${step.name})`);
    }

    // ═══════════════════════════════════════════════════════════════
    // Final forensics
    // ═══════════════════════════════════════════════════════════════
    await test.info().attach('cross-book-timeline.json', {
      body: JSON.stringify(timeline, null, 2),
      contentType: 'application/json',
    });

    const isKnownIdOneCollision = (e) => /Duplicate IDs found:[^a-zA-Z]*1\(\d+\)/.test(e);
    const errors = spa.filterConsoleErrors(page.consoleErrors)
      .filter(e => !/429.*Too Many Requests/i.test(e))
      .filter(e => !/^🔴 ISSUES FOUND:$/.test(e))
      .filter(e => !isKnownIdOneCollision(e));
    expect(errors, `Console errors during stress: ${JSON.stringify(errors)}`).toEqual([]);
  });
});
