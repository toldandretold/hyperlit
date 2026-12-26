/**
 * Page Helpers — SPA navigation wait, structure detection, health assertions.
 */

/** Third-party error patterns to ignore in console error checks */
const IGNORED_ERROR_PATTERNS = [
  'cloudflareinsights.com',
  'cdn-cgi/rum',
  'net::ERR_FAILED',
  // Resource-load noise from real book content (missing images / transient 5xx).
  // This is asset-availability, not SPA-navigation correctness — genuinely broken
  // JS/CSS/structure still surfaces via the structure + registry verifiers, not here.
  // (e.g. "Failed to load resource: the server responded with a status of 404/503".)
  'Failed to load resource',
];

/**
 * Filter console errors, removing known third-party noise.
 * Also drops empty / whitespace-only messages — Playwright's `msg.text()`
 * returns empty strings for `console.error(someObject)` calls (the actual
 * payload is a JSHandle the test can't easily resolve), and those carry
 * no signal for failure reporting.
 */
export function filterConsoleErrors(errors) {
  return errors.filter(msg => {
    if (!msg || !msg.trim()) return false;
    return !IGNORED_ERROR_PATTERNS.some(pattern => msg.includes(pattern));
  });
}

/**
 * Wait for an SPA transition to complete.
 * Watches for the navigation overlay to appear and then hide.
 */
export async function waitForSpaTransitionComplete(page, { timeout = 15000 } = {}) {
  // Wait for the overlay to become visible (transition started)
  try {
    await page.waitForFunction(
      () => {
        const overlay = document.getElementById('initial-navigation-overlay');
        if (!overlay) return false;
        const style = window.getComputedStyle(overlay);
        return style.display !== 'none' && style.visibility !== 'hidden';
      },
      null,
      { timeout: 5000 }
    );
  } catch {
    // Overlay may never appear for very fast transitions — that's OK
  }

  // Wait for the overlay to hide (transition finished)
  await page.waitForFunction(
    () => {
      const overlay = document.getElementById('initial-navigation-overlay');
      if (!overlay) return true; // no overlay means transition done
      const style = window.getComputedStyle(overlay);
      return style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0';
    },
    null,
    { timeout }
  );

  // Give the page a beat to finish initialization
  await page.waitForTimeout(300);
}

/**
 * Detect what page structure is currently loaded.
 * Returns 'reader' | 'home' | 'user' | 'unknown'.
 */
export async function getPageStructure(page) {
  return page.evaluate(() => {
    // Most reliable signal: body[data-page] is set by the server layout
    const dataPage = document.body.getAttribute('data-page');
    if (dataPage === 'reader' || dataPage === 'home' || dataPage === 'user' || dataPage === 'journal') {
      return dataPage;
    }
    // Fallback heuristics
    if (window.isUserPage) return 'user';
    if (document.querySelector('.home-grid') || document.querySelector('.homepageShelf')) return 'home';
    if (document.querySelector('main.main-content')) return 'reader';
    return 'unknown';
  });
}

/**
 * Run the built-in navigation health check and return results.
 */
export async function runHealthCheck(page) {
  return page.evaluate(() => {
    if (typeof window.checkNavigationHealth === 'function') {
      return window.checkNavigationHealth();
    }
    return { issues: [], warnings: [], info: ['Health check not available'] };
  });
}

/**
 * Assert that health check found no issues.
 */
export function assertHealthy(result) {
  if (result.issues.length > 0) {
    throw new Error(`Health check issues:\n${result.issues.join('\n')}`);
  }
}

/**
 * Every "Couldn't find 'X' — showing start of book" toast recorded so far, across navigations.
 * Installed for ALL specs by the navigation fixture (helpers/targetNotFoundCapture.js), which
 * also asserts this is empty at the end of each test.
 */
export async function getTargetNotFoundToasts(page) {
  return page.evaluate(() => (
    typeof window.__getTargetNotFoundToasts === 'function' ? window.__getTargetNotFoundToasts() : []
  ));
}

/** Throw if any target-not-found toast has fired. Call mid-test to localise one to a step. */
export async function assertNoTargetNotFoundToasts(page, label = '') {
  const toasts = await getTargetNotFoundToasts(page);
  if (toasts.length) {
    throw new Error(
      `${label ? label + ': ' : ''}navigation target(s) not found — the reader was dumped at the `
      + `start of a book instead of the requested position:\n${JSON.stringify(toasts, null, 2)}`
    );
  }
}

/**
 * Does the URL's hash name something that exists in the RENDERED book?
 *
 * The book SEGMENT of the URL matching the rendered book is not enough — the hash can still name
 * another book's annotation (a parent's `#HL_…` stamped onto a sub-book's URL during a
 * back/forward burst). That resolves to nothing: a container opens over text with no matching
 * mark, and the next hash navigation toasts "showing start of book". Only annotation-shaped
 * hashes are judged; `#ref_…`, heading anchors and the like are left alone because they have no
 * ownership semantics.
 */
export async function getHashProvenance(page) {
  return page.evaluate(() => {
    const hash = location.hash.replace(/^#/, '').replace(/^citation_/, '');
    const isAnnotationHash = /^(HL_|hypercite_)/.test(hash);
    let resolves = true;
    if (isAnnotationHash) {
      let el = null;
      try {
        el = document.getElementById(hash)
          || document.querySelector(`.main-content mark.${CSS.escape(hash)}`);
      } catch { /* malformed id */ }
      resolves = !!el;
    }
    return {
      hash,
      isAnnotationHash,
      resolves,
      href: location.href,
      renderedBook: document.querySelector('.main-content')?.id || null,
    };
  });
}

/** Throw if the URL names an annotation that isn't in the rendered book. */
export async function assertHashNamesRenderedBook(page, label = '') {
  const p = await getHashProvenance(page);
  if (p.isAnnotationHash && !p.resolves) {
    throw new Error(
      `${label ? label + ': ' : ''}URL hash names an annotation absent from the rendered book `
      + `(url=${p.href} rendered=${p.renderedBook}) — a container would open over text with no `
      + `matching mark`
    );
  }
}

/**
 * Get buttonRegistry status.
 */
export async function getRegistryStatus(page) {
  return page.evaluate(() => {
    if (window.buttonRegistry && typeof window.buttonRegistry.getStatus === 'function') {
      return window.buttonRegistry.getStatus();
    }
    return null;
  });
}

/**
 * Container-manager listeners that are attached to elements which are no
 * longer the live ones.
 *
 * "The registry says ACTIVE" is not the same as "the component works". A
 * ContainerManager singleton can survive an SPA body swap with its outer
 * elements refreshed — so the registry, and every `is the button in the DOM`
 * probe, report perfect health — while a listener still sits on the DETACHED
 * node from the previous page. The button renders, and clicking it does
 * nothing.
 *
 * That cost a full debugging session: the tour failed at "#cite-form never
 * opened after a synthetic drop" (the page-level file drop opens the import
 * form by CLICKING #importBook) while the diagnostic reported every link in
 * the chain present. Asserting this alongside the registry means the NEXT one
 * is named at the point of failure instead of inferred from a symptom three
 * steps downstream.
 */
export async function getStaleBindings(page) {
  return page.evaluate(() => {
    const out = [];
    for (const name of ['newBookManager', 'userManager', 'openBookManager']) {
      const mgr = window[name];
      if (typeof mgr?.checkBindings !== 'function') continue;
      try {
        for (const entry of mgr.checkBindings()) {
          // Plain `detached` (no live element with that id) is normally just a
          // page-type change — not a fault. The other reasons mean a live
          // element is sitting there and it is NOT the one we're wired to.
          if (entry.reason === 'detached') continue;
          out.push({ manager: name, ...entry });
        }
      } catch { /* mid-teardown */ }
    }
    return out;
  });
}

/**
 * Get globals relevant to page state.
 */
export async function getPageGlobals(page) {
  return page.evaluate(() => ({
    isUserPage: !!window.isUserPage,
    isOwner: !!window.isOwner,
    csrfToken: !!window.csrfToken,
    dataPage: document.body.getAttribute('data-page'),
  }));
}

/**
 * Get the listener monitor snapshot.
 */
export async function getListenerSnapshot(page) {
  return page.evaluate(() => {
    if (window.__listenerMonitor) {
      return window.__listenerMonitor.snapshot();
    }
    return {};
  });
}

/**
 * Get delta between a previous snapshot and current state.
 */
export async function getListenerDelta(page, prevSnapshot) {
  return page.evaluate((prev) => {
    if (window.__listenerMonitor) {
      return window.__listenerMonitor.delta(prev);
    }
    return {};
  }, prevSnapshot);
}

/**
 * Expected components per page type (mirrors registerComponents.js).
 */
const EXPECTED_COMPONENTS = {
  reader: [
    'logoNav', 'userContainer', 'perimeterButtons', 'settings', 'searchToolbar',
    'editButton', 'sourceButton', 'toc', 'footnoteCitationListeners', 'footnoteTapExtender',
  ],
  home: [
    'logoNav', 'userContainer', 'perimeterButtons', 'settings', 'searchToolbar',
    'newBookButton', 'homepageSearch', 'homepageDisplayUnit', 'homepageBookActions',
    'lavaLampBackground', 'homepageHero',
  ],
  user: [
    'logoNav', 'userContainer', 'perimeterButtons', 'settings', 'searchToolbar',
    'newBookButton', 'archivePanel', 'homepageDisplayUnit', 'homepageBookActions',
    'userProfilePage', 'shelfTabs',
  ],
  journal: [
    'logoNav', 'userContainer', 'perimeterButtons', 'settings', 'searchToolbar',
    'newBookButton', 'archivePanel', 'journalSearch', 'homepageDisplayUnit', 'homepageBookActions',
    'lavaLampBackground', 'homepageHero',
  ],
};

/**
 * Assert that the buttonRegistry is healthy for the given page type.
 * Checks currentPage, isInitializing, and that all expected components are active.
 *
 * POLLS rather than sampling once, because "the transition finished" does not
 * mean "the registry is up". Two things make a one-shot read racy:
 *   - the registry is populated at the END of a page's boot — for the reader
 *     `viewManager.ts` calls `initializeAll('reader')` only after the content
 *     load promise resolves, so mid-boot the registry is legitimately empty;
 *   - `waitForSpaTransitionComplete` keys on #initial-navigation-overlay, and
 *     a DifferentTemplate hop (user → reader) swaps that overlay element out
 *     during the body swap (contentSwapHelpers). The instant with no overlay
 *     reads as "transition done", so we can be handed a still-booting page.
 * A registry that never comes up still fails — just after the timeout, with
 * the last observed state in the message.
 */
export async function assertRegistryHealthy(page, expectedPageType, { timeout = 20000 } = {}) {
  const expected = EXPECTED_COMPONENTS[expectedPageType] || [];
  const deadline = Date.now() + timeout;
  let errors = [];

  let navigations = 0;

  for (;;) {
    let status;
    let stale;
    try {
      status = await getRegistryStatus(page);
      // "Active" is not "working" — see getStaleBindings. A component wired to a
      // detached node passes every registry check, so it is asserted here, at
      // the same moment and in the same message as the registry's own verdict.
      stale = await getStaleBindings(page);
    } catch (err) {
      // The page navigated under the probe — in practice the layout's deploy
      // self-heal reloading after a module failed to load (user-page phase 6,
      // 2026-12-24, which died here as a bare "Execution context was
      // destroyed"). A reload is "not up yet", not a verdict: keep polling the
      // NEW document. Whatever caused the reload is not hidden — the heal logs
      // "[boot] chunk load failed — reloading to heal: <module>", which the
      // caller's console gate reports.
      if (!/Execution context was destroyed|navigat/i.test(String(err?.message))) throw err;
      navigations++;
      await page.waitForLoadState('domcontentloaded').catch(() => {});
      if (Date.now() >= deadline) {
        errors = [`page kept navigating during the poll (${navigations} navigation(s))`];
        break;
      }
      continue;
    }
    errors = [];

    if (!status) {
      errors.push('buttonRegistry not available');
    } else {
      if (status.currentPage !== expectedPageType) {
        errors.push(`Registry currentPage is "${status.currentPage}", expected "${expectedPageType}"`);
      }
      if (status.isInitializing) {
        errors.push('Registry is still initializing');
      }
      const missing = expected.filter(name => !status.activeComponents.includes(name));
      if (missing.length > 0) {
        errors.push(`Missing active components: ${missing.join(', ')}`);
      }
    }

    if (stale.length > 0) {
      errors.push(
        `Stale listener bindings (component reports ACTIVE but its buttons are dead): `
        + stale.map(b => `${b.manager}#${b.id} [${b.reason}]`).join(', ')
        + ' — the owning manager needs a rebindElements() override that re-runs its own wiring.'
      );
    }

    if (errors.length === 0) return;
    if (Date.now() >= deadline) break;
    await page.waitForTimeout(250);
  }

  const navNote = navigations > 0 ? ` — the page navigated ${navigations} time(s) during the poll` : '';
  throw new Error(`Registry health check failed (still unhealthy after ${timeout}ms${navNote}):\n${errors.join('\n')}`);
}

/**
 * Open the deferred feed on a hero page if it isn't already showing cards.
 *
 * BOTH the lava-lamp homepage and the user page (/u/{name}) defer content:
 * nothing loads until an arranger tab is pressed (no `.arranger-button.active`,
 * no `.main-content` at boot — the contract comment at the top of home.blade.php
 * and user.blade.php). The user page used to server-render its cards, so this
 * was historically a home-only concern; since it gained the hero it needs the
 * same tab press, just on a different tab:
 *   - home  → "Most Recent"  (`data-content="most-recent"`, no data-filter)
 *   - user  → "Library"      (`data-filter="library"`, the only page with it)
 * Once a feed is open cards are already present, so this stays a no-op there.
 * Safe to call before any `.libraryCard` interaction on `/` or `/u/{name}`.
 */
export async function openHomeFeed(page) {
  if (await page.locator('.libraryCard a').count()) return; // cards already present
  // Preference order matters — a comma-joined locator resolves in DOM order,
  // not in the order written, so try each page's default tab in turn.
  for (const selector of [
    '.arranger-button[data-content="most-recent"]', // home
    '.arranger-button[data-filter="library"]',      // user page
  ]) {
    const tab = page.locator(selector);
    if (await tab.count()) {
      await tab.first().click();
      await page.waitForSelector('.libraryCard a', { timeout: 10000 });
      return;
    }
  }
}

/**
 * Click the first available book link on a home or user page.
 * Book entries are .libraryCard elements containing an <a> with an arrow icon.
 */
export async function clickFirstBookLink(page) {
  // Homepage defers its feed — press the tab first if no cards are shown yet.
  await openHomeFeed(page);
  // Wait for at least one book card to be rendered
  await page.waitForSelector('.libraryCard a', { timeout: 10000 });
  // Prefer a canonical /book_<ts> link: callers assert the landed book id has
  // that shape, and with parallel workers the top of the feed can transiently
  // be another spec's slugged public book (e.g. the stored-xss spec's
  // rt_xss_* throwaway) — clicking that fails the caller's sanity assert.
  const canonical = page.locator('.libraryCard a[href^="/book_"]');
  if (await canonical.count()) {
    await canonical.first().click();
    return;
  }
  // Fall back to the first card of any shape.
  await page.locator('.libraryCard a').first().click();
}

/**
 * Open the logo nav menu if it's currently hidden.
 * On reader/user pages, nav buttons are inside #logoNavMenu which is toggled by #logoContainer.
 */
async function ensureLogoNavOpen(page) {
  const isOpen = () => page.locator('#logoNavMenu:not(.hidden)').isVisible().catch(() => false);
  if (await isOpen()) return;
  // The logo-nav toggle handler re-binds on every reader/user entry. Under the
  // back/forward stress loop a click can land in the brief window before the
  // listener is (re)attached — the button goes `[active]` but the menu never
  // opens. A single click + 3s wait then times out. Retry the toggle a few times,
  // only re-clicking while the menu is still hidden, so we never toggle it shut.
  for (let attempt = 0; attempt < 3; attempt++) {
    await page.click('#logoContainer');
    try {
      await page.waitForSelector('#logoNavMenu:not(.hidden)', { state: 'visible', timeout: 3000 });
      return;
    } catch {
      if (await isOpen()) return; // opened just after the wait elapsed
    }
  }
  // Final attempt — surface the real timeout if it genuinely never opens.
  await page.waitForSelector('#logoNavMenu:not(.hidden)', { timeout: 3000 });
}

/**
 * Dismiss the post-import conversion-feedback toast the way a real user would — by clicking one
 * of its buttons — rather than force-removing the node from the DOM (which tests nothing and
 * masks regressions). The toast is a full-width top bar (`#conversion-feedback-toast`,
 * z-index 99999) pinned across the top over `#logoContainer`, and it ONLY leaves on a user
 * click. So any later `navigateToHome`/`navigateToUserPage` — which click `#logoContainer` to
 * open the logo nav menu — get their click intercepted by the toast and hang until the test's
 * own timeout (the cross-book-hypercite tour's 900s timeout came from exactly this).
 *
 * The toast is shown ASYNCHRONOUSLY, after the reader lands, once conversion stats resolve — so
 * a one-shot "click it if it's present right now" check races it and misses (that stale attempt
 * is what let the toast survive in its initial state and block the nav). Wait for it
 * (best-effort — a plain-markdown import with no stats never shows one), click its × (a pure
 * dismiss with no feedback POST), then wait for it to detach so its 200ms fade-out can't still
 * intercept the following click.
 *
 * @returns {Promise<boolean>} true if a toast was found and dismissed, false if none appeared.
 */
export async function dismissConversionFeedbackToast(page, { timeout = 6000 } = {}) {
  const toast = page.locator('#conversion-feedback-toast');
  try {
    await toast.waitFor({ state: 'visible', timeout });
  } catch {
    return false; // no toast for this import — nothing to dismiss
  }
  // × cancel = dismiss only (no network); fall back to "Looks good" if the markup ever changes.
  const cancel = toast.locator('button', { hasText: '×' });
  if (await cancel.count()) {
    await cancel.first().click();
  } else {
    await toast.locator('button', { hasText: /Looks good/i }).first().click();
  }
  await toast.waitFor({ state: 'detached', timeout: 4000 });
  return true;
}

/**
 * Navigate to the home page via #homeButtonNav.
 * On reader/user pages this is inside the logo nav menu (hidden by default).
 * On home pages the logo itself links home.
 */
export async function navigateToHome(page) {
  const homeButtonVisible = await page.locator('#homeButtonNav').isVisible().catch(() => false);

  if (!homeButtonVisible) {
    // Try opening logo nav menu first (reader/user pages)
    await ensureLogoNavOpen(page);
  }

  await page.click('#homeButtonNav');
}

/**
 * Navigate to the user's own page via the userButton → My Books flow.
 * This is the real SPA path — there's no direct <a> link to /u/username on reader pages.
 *
 * On reader pages, #userButton is hidden inside #logoNavMenu.
 * Must click #logoContainer first to expand the nav menu.
 */
export async function navigateToUserPage(page) {
  const userButtonVisible = await page.locator('#userButton').isVisible().catch(() => false);

  if (!userButtonVisible) {
    await ensureLogoNavOpen(page);
  }

  // Click the user button to open the user container
  await page.click('#userButton');

  // Wait for the "My Books" button to appear in the user container
  await page.waitForSelector('#myBooksBtn', { timeout: 5000 });

  // ...and for the flyout to STOP MOVING. #user-container animates
  // width/height/opacity over 0.3s, and the panel is present (so
  // waitForSelector / toBeVisible are satisfied) from the first frame. Clicking
  // into that window is a click at a moving target: Playwright's own stability
  // check retries and eventually reports "element is not stable". Same rule as
  // elementProbes.js probeResizeHandle — wait for the animation to REST, not
  // merely to have started.
  await waitForFlyoutAtRest(page, '#user-container');

  // Click "My Books" to trigger SPA navigation to /u/username
  await page.click('#myBooksBtn');
}

/**
 * Resolve once a container's box has been identical for two consecutive frames.
 *
 * Reads the geometry rather than the transition state on purpose: the panels
 * animate several properties, some transitions are interrupted and restarted
 * mid-flight, and `transitionend` is unreliable when a property never actually
 * changes. "Has it stopped moving" is the question the caller actually has.
 *
 * Soft: resolves on timeout instead of throwing, so it can be dropped in front
 * of any click without becoming a new way for a test to fail.
 */
export async function waitForFlyoutAtRest(page, selector, { timeout = 3000 } = {}) {
  await page
    .waitForFunction(
      (sel) => {
        const el = document.querySelector(sel);
        if (!el) return true; // nothing to settle
        const r = el.getBoundingClientRect();
        const now = `${r.x},${r.y},${r.width},${r.height}`;
        const prev = el.dataset.e2eRestProbe;
        el.dataset.e2eRestProbe = now;
        return prev === now;
      },
      selector,
      { timeout, polling: 'raf' },
    )
    .catch(() => {});
  await page.evaluate((sel) => {
    delete document.querySelector(sel)?.dataset.e2eRestProbe;
  }, selector).catch(() => {});
}

/**
 * Programmatically select text within an element using Range/Selection APIs.
 * More reliable than click-and-drag in contenteditable.
 * @param {import('@playwright/test').Page} page
 * @param {string} selector - CSS selector for the element containing the text
 * @param {number} startOffset - Character offset where selection starts
 * @param {number} endOffset - Character offset where selection ends
 */
export async function selectTextInElement(page, selector, startOffset, endOffset) {
  await page.evaluate(({ selector, startOffset, endOffset }) => {
    const element = document.querySelector(selector);
    if (!element) throw new Error(`Element not found: ${selector}`);

    // Walk text nodes to find correct start/end positions
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT, null, false);
    let charCount = 0;
    let startNode = null, startNodeOffset = 0;
    let endNode = null, endNodeOffset = 0;
    let node;

    while ((node = walker.nextNode())) {
      const nodeLength = node.textContent.length;
      if (!startNode && charCount + nodeLength > startOffset) {
        startNode = node;
        startNodeOffset = startOffset - charCount;
      }
      if (!endNode && charCount + nodeLength >= endOffset) {
        endNode = node;
        endNodeOffset = endOffset - charCount;
        break;
      }
      charCount += nodeLength;
    }

    if (!startNode || !endNode) {
      throw new Error(`Could not find text nodes for offsets ${startOffset}-${endOffset} in "${element.textContent.substring(0, 80)}"`);
    }

    const range = document.createRange();
    range.setStart(startNode, startNodeOffset);
    range.setEnd(endNode, endNodeOffset);

    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);

    // Dispatch mouseup to trigger handleSelection (shows hyperlight buttons)
    element.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
  }, { selector, startOffset, endOffset });
}

/**
 * Wait for edit mode to be active.
 * Checks window.isEditing === true and #edit-toolbar visibility.
 */
export async function waitForEditMode(page) {
  await page.waitForFunction(() => window.isEditing === true, null, { timeout: 10000 });
  await page.waitForSelector('#edit-toolbar', { state: 'visible', timeout: 5000 });
}

/**
 * Get the current book ID from the page.
 * Returns window.book or falls back to .main-content id.
 */
export async function getCurrentBookId(page) {
  return page.evaluate(() => {
    return window.book || document.querySelector('.main-content')?.id || null;
  });
}

/**
 * Wait for hyperlight buttons to become visible (display: flex).
 * They are hidden with display: none by default and shown when text is selected.
 */
export async function waitForHyperlightButtons(page) {
  await page.waitForFunction(() => {
    const buttons = document.getElementById('hyperlight-buttons');
    return buttons && window.getComputedStyle(buttons).display === 'flex';
  }, null, { timeout: 5000 });
}

/**
 * Close the hyperlit container.
 * Uses JavaScript to click the overlay (bypasses Playwright actionability checks
 * since the overlay may have visibility:hidden timing issues).
 * Falls back to direct DOM class manipulation if click doesn't work.
 */
export async function closeHyperlitContainer(page) {
  // Try clicking the overlay via JavaScript (bypasses visibility check)
  await page.evaluate(() => {
    const overlay = document.getElementById('ref-overlay');
    if (overlay) overlay.click();
  });

  // Wait for the container to lose .open class
  try {
    await page.waitForFunction(() => {
      const container = document.getElementById('hyperlit-container');
      return container && !container.classList.contains('open');
    }, null, { timeout: 5000 });
  } catch {
    // Fallback: force-close via DOM manipulation
    await page.evaluate(() => {
      const container = document.getElementById('hyperlit-container');
      if (container) {
        container.classList.remove('open');
        container.classList.add('hidden');
      }
      const overlay = document.getElementById('ref-overlay');
      if (overlay) overlay.classList.remove('active');
      document.body.classList.remove('hyperlit-container-open');
    });
    await page.waitForTimeout(300);
  }
}

/**
 * Dispatch a synthetic paste event with custom clipboard data.
 * Bypasses system clipboard issues in headless Chromium.
 * @param {import('@playwright/test').Page} page
 * @param {string} htmlContent - HTML content for text/html
 * @param {string} textContent - Plain text content for text/plain
 */
export async function pasteHyperciteContent(page, htmlContent, textContent, opts = {}) {
  await page.evaluate(({ htmlContent, textContent, caretElementId }) => {
    // Resolve the editor the paste should land in: the deepest OPEN stacked
    // sub-book that is contenteditable, then the base sub-book, then
    // .main-content. Mirrors resolveActiveEditTargetHandle() in
    // helpers/nestedAuthoring.js. We can't rely on document.activeElement —
    // the collapsed caret set on edit-mode entry is cleared asynchronously
    // (container open/focus churn) well before this synthetic paste, leaving
    // no Selection range. The product paste handler inserts at the current
    // range and falls back to execCommand('insertHTML'), which silently
    // no-ops without a caret. So re-establish a live collapsed caret at the
    // end of the target right before dispatching — exactly what a real user
    // has when they paste.
    const stacked = Array.from(document.querySelectorAll('.hyperlit-container-stacked.open'));
    let target = null;
    for (let i = stacked.length - 1; i >= 0; i--) {
      const sb = stacked[i].querySelector('.sub-book-content[contenteditable="true"]');
      if (sb) { target = sb; break; }
    }
    if (!target) {
      target = document.querySelector('#hyperlit-container.open .sub-book-content[contenteditable="true"]')
        || document.querySelector('.main-content');
    }
    if (!target) throw new Error('pasteHyperciteContent: no editable target found');

    // Place a collapsed caret. Default: END of the last block (append) — what most callers
    // want. Opt-in `caretElementId`: collapse to the START of that specific element, so the
    // paste lands MID-document (used by the chunk-overflow test to wedge a fractional chunk
    // between existing ones). Either way we set a LIVE range right before dispatch, because the
    // edit-mode-entry caret is cleared asynchronously and the product paste handler no-ops
    // (execCommand insertHTML) without one.
    const midTarget = caretElementId ? document.getElementById(caretElementId) : null;
    const blocks = target.querySelectorAll('p, h1, h2, h3, h4, h5, h6, li, blockquote');
    const caretHost = midTarget || (blocks.length ? blocks[blocks.length - 1] : target);
    const range = document.createRange();
    range.selectNodeContents(caretHost);
    range.collapse(!!midTarget); // start for a mid-document target, end otherwise
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
    (caretHost.focus ? caretHost : target).focus();

    const dataTransfer = new DataTransfer();
    dataTransfer.setData('text/html', htmlContent);
    dataTransfer.setData('text/plain', textContent);

    const pasteEvent = new ClipboardEvent('paste', {
      bubbles: true,
      cancelable: true,
      clipboardData: dataTransfer,
    });

    target.dispatchEvent(pasteEvent);
  }, { htmlContent, textContent, caretElementId: opts.caretElementId || null });
}

/**
 * Click reader CONTENT reliably in BOTH reading modes.
 *
 * In paginated mode the book body is a CSS multicol layout, and Chromium's
 * CDP DOM.getContentQuads returns broken coordinates for content in multicol
 * overflow columns (verified: getBoundingClientRect says (842,167) while the
 * quad says (-695,738)). Playwright's locator.click() targets by quads, so it
 * retries "element is outside of the viewport" forever on any element past
 * the first column. This helper reveals the element (native scrollIntoView —
 * the paginator snaps it to a page), then fires a REAL mouse click at the
 * JS-computed rect center: same input fidelity, correct coordinates.
 * In scroll mode it's a plain locator.click() — byte-identical behavior.
 */
export async function clickReaderContent(page, locator) {
  const paginated = await page.evaluate(() => !!document.querySelector('.reader-content-wrapper.paginated-active'));
  if (!paginated) {
    await locator.click();
    return;
  }
  const handle = await locator.elementHandle();
  await handle.evaluate((el) => el.scrollIntoView({ block: 'nearest' }));
  await page.waitForTimeout(650); // let the paginator's settle-snap land (450ms debounce)
  const point = await handle.evaluate((el) => {
    const r = el.getBoundingClientRect();
    return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
  });
  await page.mouse.click(point.x, point.y);
  await handle.dispose();
}

/**
 * Navigate reader→reader via a hypercite link.
 * Clicks a hypercite open-icon (↗) or underlined .couple text to open the
 * hyperlit container, then clicks the citation-link inside it to navigate
 * to the linked book.
 */
export async function navigateViaHypercite(page) {
  // Click the first hypercite arrow link or underlined coupled text (pages-mode
  // safe — CDP quads are broken for multicol fragments, see clickReaderContent)
  const hyperciteLink = page.locator('a.open-icon[id^="hypercite_"], u.couple[id^="hypercite_"]').first();
  await clickReaderContent(page, hyperciteLink);

  // Wait for the hyperlit container to open and the "See in source text" button to appear
  await page.waitForSelector('#hyperlit-container a.see-in-source-btn', { timeout: 10000 });

  // Click "See in source text" to navigate to the other book
  await page.locator('#hyperlit-container a.see-in-source-btn').first().click();
}
