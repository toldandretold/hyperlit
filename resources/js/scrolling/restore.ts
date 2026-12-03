/**
 * scrolling/restore — restoreScrollPosition(): the main page-load entry point.
 * Resolves a target from URL hash / ?scroll= / saved position, then either loads
 * chunk 0 or delegates to navigateToInternalId.
 *
 * currentLazyLoader is dynamically imported (it lives in the page-load layer,
 * which imports scrolling back) to keep this folder's static graph acyclic.
 */
import { verbose } from '../utilities/logger';
import { book, OpenHyperlightID, OpenFootnoteID } from '../app';
import { getNodesFromIndexedDB, getLocalStorageKey } from '../indexedDB/index.js';
import { parseChunkId } from '../indexedDB/types';
import { parseMarkdownIntoChunksInitial } from '../utilities/convertMarkdown';
import { shouldSkipScrollRestoration as shouldSkipScrollRestorationGlobal, setSkipScrollRestoration } from '../utilities/operationState';
import { isSearchToolbarOpen } from '../search/inTextSearch/searchToolbar';
import { shouldSkipScrollRestoration } from './userScrollDetection';
import { showNavigationLoading } from './navOverlay';
import { navigateToInternalId } from './internalNav';
import { getSavedAnchor } from './readingAnchor';
import { getNavigatedAt } from './navStamp';
// Zero-import leaf — "is this reader framed by a host page?"
import { isEmbeddedReader } from '../utilities/embeddedReader';
import { syncEngagement, isPaginatorEngaged } from './paginator';
// Zero-import leaf — flag-gated forensics (see scrollTrace). Every early
// return below records WHY, so a "restore never positioned the reader" dump
// (the Slow-3G reload storm) names its own cause instead of showing silence.
import { recordNavDecision } from './scrollTrace';
// Static, downward import of the lazy-loader singleton from its zero-import leaf (no cycle —
// the leaf imports nothing). This is the real fix; no dynamic-import cycle-breaker needed.
import { currentLazyLoader } from '../pageLoad/currentLazyLoaderState';
// Resume-curtain hold (see SPA/navigation/RevealGate): armed by viewManager
// (or late-armed below), it keeps the boot overlay up as "Finding your
// previous position…" until the resume navigation SETTLES.
import { RevealGate } from '../SPA/navigation/RevealGate';

export async function restoreScrollPosition(): Promise<void> {
  try {
    await restoreScrollPositionInner();
  } finally {
    // Any path that did NOT hand RevealGate a navigation to watch (bails,
    // chunk-0 top start, throws) must release the curtain hold here — one
    // seam instead of a disarm at every early return above.
    RevealGate.releaseIfUnclaimed();
  }
}

async function restoreScrollPositionInner(): Promise<void> {
  // Convert ?scroll= query param to hash (used by Word doc links to avoid # → %23 encoding)
  const scrollParam = new URLSearchParams(window.location.search).get('scroll');
  if (scrollParam) {
    const cleanUrl = window.location.origin + window.location.pathname;
    history.replaceState(history.state, '', cleanUrl + '#' + scrollParam);
  }

  // 🔍 DIAGNOSTIC: Entry point logging
  verbose.nav('restoreScrollPosition() ENTRY', 'scrolling/restore');
  recordNavDecision({ phase: 'restore-entry' });
  verbose.nav(`URL = ${window.location.href}`, 'scrolling/restore');
  verbose.nav(`URL hash = ${window.location.hash}`, 'scrolling/restore');

  // Skip if content doesn't overflow (nothing to scroll)
  const wrapper = document.querySelector('.home-content-wrapper') ||
                  document.querySelector('.user-content-wrapper') ||
                  document.querySelector('.reader-content-wrapper');

  // 🔍 DIAGNOSTIC: Log current scroll state BEFORE any logic
  if (wrapper) {
    verbose.nav(`Current scrollTop = ${wrapper.scrollTop}`, 'scrolling/restore');
    verbose.nav(`scrollHeight = ${wrapper.scrollHeight}, clientHeight = ${wrapper.clientHeight}`, 'scrolling/restore');
    const existingChunks = wrapper.querySelectorAll('[data-chunk-id]');
    verbose.nav(`Existing chunks in DOM = ${existingChunks.length}`, 'scrolling/restore');
    if (existingChunks.length > 0) {
      const chunkIds = Array.from(existingChunks).map(c => c.getAttribute('data-chunk-id'));
      verbose.nav(`Chunk IDs = ${chunkIds.join(', ')}`, 'scrolling/restore');
    }
  }

  // Only bail early if actual content is loaded but doesn't overflow.
  // When no chunks are in the DOM yet we still need to proceed to load them.
  const hasChunksInDom = wrapper && wrapper.querySelectorAll('[data-chunk-id]').length > 0;
  if (hasChunksInDom && wrapper.scrollHeight <= wrapper.clientHeight && !window.location.hash) {
    verbose.nav('EARLY EXIT - content doesnt overflow and no hash target', 'scrolling/restore');
    recordNavDecision({ phase: 'restore-bail', reason: 'no-overflow' });
    return;
  }

  // Check if user is currently scrolling
  if (shouldSkipScrollRestoration("restoreScrollPosition")) {
    recordNavDecision({ phase: 'restore-bail', reason: 'user-scrolling' });
    return;
  }

  // Skip if search toolbar is blocking navigation
  if ((window as any).searchToolbarBlockingNavigation) {
    verbose.nav('RESTORE SCROLL: Search toolbar blocking navigation, skipping restoration', 'scrolling/restore');
    return;
  }

  // Skip if search toolbar is open - don't interfere with search UX
  if (isSearchToolbarOpen()) {
    verbose.nav('RESTORE SCROLL: Search toolbar is open, skipping restoration', 'scrolling/restore');
    return;
  }

  // 🚀 A book-to-book / hash navigation sets this skip flag; scroll restoration must yield to it.
  // Check it BEFORE touching currentLazyLoader — during a transition the loader is momentarily null
  // (between resetCurrentLazyLoader() and the re-init), and reaching the null-check below would emit
  // a spurious "Lazy loader instance not available!" console.error that trips the e2e console gate
  // even though we were going to skip restoration anyway.
  if (shouldSkipScrollRestorationGlobal()) {
    verbose.nav('RESTORE SCROLL: Skip flag is set, clearing and returning', 'scrolling/restore');
    setSkipScrollRestoration(false); // Clear the flag for next time
    return;
  }

  if (!currentLazyLoader) {
    // NOT an error: during an in-flight BookToBookTransition the loader is briefly null
    // (reset → re-init). There is nothing to restore yet and the transition drives navigation
    // itself, so yield quietly rather than logging an error.
    verbose.nav('restoreScrollPosition: no lazy loader yet — skipping (transition in flight?)', 'scrolling/restore');
    recordNavDecision({ phase: 'restore-bail', reason: 'no-lazy-loader' });
    return;
  }

  // 🚀 FIX: Skip if we're already navigating to a target
  // This prevents race conditions with BookToBookTransition and other navigation pathways
  if (currentLazyLoader.isNavigatingToInternalId) {
    recordNavDecision({ phase: 'restore-bail', reason: 'already-navigating' });
    return;
  }

  // Settle the layout MODE before positioning. Pages-mode engagement and this
  // restore both chain off the first-chunk promise with no ordering guarantee
  // (pageNav registers its .then during component init, restore's is registered
  // at viewManager schedule time) — and when restore wins, the landing below
  // runs in SCROLL mode (vertical scrollTo), then enterPaginatedMode arrives a
  // beat later, resets to page 0 and clears the nav anchor: the cold paginated
  // deep link lands ~15 pages short (paginated-reading e2e, frag [8280,..]
  // wrap [382,..]). syncEngagement is synchronous and idempotent — engaged
  // already / scroll mode / non-reader page are all no-ops — so restore, the
  // one boot-positioning authority, asserts the mode itself before it places.
  // Gated on !engaged so this can only ever ENGAGE — syncEngagement's exit
  // branch (edit-suspension, scroll mode) stays pageNav's call to make.
  // deferToRestore: engagement must sit on page 0 unsaved and let the
  // navigation below position (see enterPaginatedMode).
  if (!isPaginatorEngaged()) {
    syncEngagement({ deferToRestore: true });
  }

  // 🚀 FIX: Check if we're on a hyperlight URL path (like /book/HL_xxxxx)
  // If so, skip scroll restoration - BookToBookTransition will handle navigation
  const pathSegments = window.location.pathname.split('/').filter(Boolean);
  const isHyperlightPath = pathSegments.length >= 2 && pathSegments[1]?.startsWith('HL_');
  const isFootnotePath = pathSegments.length >= 2 && (pathSegments[1]?.includes('_Fn') || pathSegments[1]?.startsWith('Fn'));
  if (isHyperlightPath) {
    verbose.nav(`RESTORE SCROLL: Hyperlight path detected (${pathSegments[1]}), skipping`, 'scrolling/restore');
    return;
  }
  if (isFootnotePath) {
    verbose.nav(`RESTORE SCROLL: Footnote path detected (${pathSegments[1]}), skipping`, 'scrolling/restore');
    return;
  }

  // If we're navigating to an internal ID (like a highlight or footnote), prioritize that
  const targetInternalId = OpenHyperlightID || OpenFootnoteID;
  if (currentLazyLoader.isNavigatingToInternalId && targetInternalId) {
    verbose.nav(`Prioritizing navigation to internal ID: ${targetInternalId}`, 'scrolling/restore');
    navigateToInternalId(targetInternalId, currentLazyLoader, false);
    return; // Exit early, don't proceed with normal scroll restoration
  }

  // Read target id from URL hash first.
  let targetId = window.location.hash.substring(1);
  // Sub-node offset for a reading-position RESUME (px the container top edge sits into the anchor
  // node when it was saved). Stays null for deep-link hash targets → navigateToInternalId uses its
  // default 192px header offset. Set only when we adopt a saved position below.
  let savedOffset: number | null = null;

  // ── Resume-vs-jump for an internal-nav hash (#hypercite_ / #HL_ / #<node>) ──────────────────
  // The URL can carry such a hash for two very different reasons and we must tell them apart:
  //   • a DELIBERATE deep-link (pasted / typed / shared / a clicked internal link) → JUMP to it;
  //   • a RESIDUAL hash the reader's OWN annotate-then-close left behind, that they have since
  //     read past → RESUME the reading position (the "returns later, yanked back to the highlight"
  //     bug). See resources/js/scrolling/README.md.
  // Durable causal discriminator: did the saved reading position move AFTER we last deliberately
  // navigated to THIS target? `savedAt` (position last-moved time) and `navigatedAt` (per-target)
  // both live in localStorage, so this survives the tab closing and a later return — unlike the
  // old ephemeral navigatedHashes/scrolledAway pair. If the reader read past the target
  // (savedAt > navAt) → RESUME; otherwise (a deliberate deep-link has no navAt for this target on
  // this device, OR they navigated here and haven't moved) → JUMP. Back/forward is unaffected: it
  // re-navigates via the popstate handler and never reaches restore.ts.
  const isInternalHash = !!targetId && (
    targetId.startsWith('hypercite_') ||
    targetId.startsWith('HL_') ||
    /^\d+(\.\d+)?$/.test(targetId)
  );
  // EMBEDDED, the rule does not apply: a framed reader's URL is set by its HOST page (the
  // /maintainer/hypercites panes, the journal-import lint pane), and every load is that host
  // deliberately pointing at a target — there is no residual hash a reader left behind. The
  // panes revisit targets constantly (row → row → back), and each visit to ANOTHER target moves
  // savedAt, so under the rule every revisit read as "read past it" and the pane resumed
  // somewhere else — the longer a review session ran, the more panes landed in the wrong place.
  let readPastHashTarget = false;
  if (isInternalHash && !isEmbeddedReader()) {
    const savedForDecision = getSavedAnchor(currentLazyLoader.bookId);
    const navAt = getNavigatedAt(currentLazyLoader.bookId, targetId);
    readPastHashTarget = navAt !== undefined
      && savedForDecision?.savedAt !== undefined
      && savedForDecision.savedAt > navAt;
  }
  const hasExplicitTarget = !!targetId && !readPastHashTarget;

  verbose.nav(`RESTORE SCROLL: URL hash: "${targetId}", readPastHashTarget: ${readPastHashTarget}, explicit: ${hasExplicitTarget}`, 'scrolling/restore');

  // Show overlay for external navigation targets
  let overlayShown = false;
  const existingOverlay = document.getElementById('initial-navigation-overlay');
  const overlayAlreadyVisible = existingOverlay && (
    existingOverlay.style.display !== 'none' &&
    existingOverlay.style.display !== ''
  );

  const isInternalNavigation = hasExplicitTarget && isInternalHash;

  if (hasExplicitTarget && !overlayAlreadyVisible && !isInternalNavigation) {
    showNavigationLoading(targetId);
    overlayShown = true;
  } else if (overlayAlreadyVisible) {
    overlayShown = true;
  }

  // Only use saved scroll position if there's no explicit target in URL
  // AND we're not currently navigating to an internal ID
  if (!hasExplicitTarget && !currentLazyLoader.isNavigatingToInternalId) {
    verbose.nav('RESTORE SCROLL: No explicit target, checking saved positions...', 'scrolling/restore');
    try {
      const scrollKey = getLocalStorageKey("scrollPosition", currentLazyLoader.bookId);
      verbose.nav(`Storage key = ${scrollKey}`, 'scrolling/restore');

      // Try session storage first
      const sessionData = sessionStorage.getItem(scrollKey);
      verbose.nav(`Raw sessionStorage data = ${sessionData}`, 'scrolling/restore');
      if (sessionData && sessionData !== "0") {
        const parsed = JSON.parse(sessionData);
        verbose.nav(`Parsed session data = ${JSON.stringify(parsed)}`, 'scrolling/restore');
        if (parsed?.elementId) {
          targetId = parsed.elementId;
          savedOffset = typeof parsed.offset === 'number' ? parsed.offset : null;
          verbose.nav(`Using saved session position: ${targetId} (offset ${savedOffset})`, 'scrolling/restore');
        }
      }

      // Fallback to localStorage
      if (!targetId) {
        const localData = localStorage.getItem(scrollKey);
        verbose.nav(`Raw localStorage data = ${localData}`, 'scrolling/restore');
        if (localData && localData !== "0") {
          const parsed = JSON.parse(localData);
          verbose.nav(`Parsed local data = ${JSON.stringify(parsed)}`, 'scrolling/restore');
          if (parsed?.elementId) {
            targetId = parsed.elementId;
            savedOffset = typeof parsed.offset === 'number' ? parsed.offset : null;
            verbose.nav(`Using saved local position: ${targetId} (offset ${savedOffset})`, 'scrolling/restore');
          }
        }
      }
    } catch (e) {
      console.warn("Error reading saved scroll position", e);
    }
  } else if (currentLazyLoader.isNavigatingToInternalId) {
    verbose.nav('RESTORE SCROLL: Internal navigation in progress, IGNORING saved scroll positions', 'scrolling/restore');
  } else {
    verbose.nav('RESTORE SCROLL: Explicit target found, IGNORING any saved scroll positions', 'scrolling/restore');
  }

  verbose.nav(`Final targetId after storage check = ${targetId || '(empty)'}`, 'scrolling/restore');

  if (!targetId) {
    // 🔍 DIAGNOSTIC: This is the problematic path
    verbose.nav('NO targetId - entering chunk 0 loading path', 'scrolling/restore');
    recordNavDecision({ phase: 'restore-bail', reason: 'no-target-chunk0-path' });
    verbose.nav('WHY? Check if storage data was null/empty above', 'scrolling/restore');

    // Load first chunk when no saved position.
    // Pin THIS loader: `currentLazyLoader` is a live binding that a navigation nulls (or
    // repoints at the next book's loader) while we sit in an await or a timer. Reading it
    // again afterwards threw "Cannot read properties of null (reading 'saveScrollPosition')"
    // on a quick back-nav — or, with a new loader in place, would clear and refill ANOTHER
    // book's container with this book's nodes.
    const loader = currentLazyLoader;
    const superseded = () => currentLazyLoader !== loader;
    try {
      let cachedNodes = await getNodesFromIndexedDB(loader.bookId);
      if (superseded()) return;
      verbose.nav(`Got cachedNodes from IndexedDB, count = ${cachedNodes?.length || 0}`, 'scrolling/restore');

      if (cachedNodes?.length > 0) {
        // 🛡️ FIX: Check if content already exists in DOM (e.g., from bfcache)
        // If so, preserve it and let browser's scroll restoration work
        const existingChunks = loader.container.querySelectorAll('[data-chunk-id]');
        verbose.nav(`Existing chunks in DOM = ${existingChunks.length}`, 'scrolling/restore');

        if (existingChunks.length > 0) {
          verbose.nav('Content exists in DOM - preserving instead of clearing', 'scrolling/restore');
          verbose.nav(`Current scrollTop = ${loader.scrollableParent?.scrollTop}`, 'scrolling/restore');

          // Sync lazy loader state with existing DOM
          existingChunks.forEach((chunk: any) => {
            const chunkId = parseChunkId(chunk.getAttribute('data-chunk-id'));
            loader.currentlyLoadedChunks.add(chunkId);
          });
          loader.nodes = cachedNodes;

          // Save current scroll position for future restores
          if (loader.saveScrollPosition) {
            setTimeout(() => { if (!superseded()) loader.saveScrollPosition(); }, 100);
          }

          return; // Exit - browser's restored position will be preserved
        }

        // No existing content - safe to clear and load chunk 0
        verbose.nav('No existing content, loading chunk 0', 'scrolling/restore');
        loader.nodes = cachedNodes;
        // ⚠️ DIAGNOSTIC: Log when container is cleared
        const childCount2 = loader.container.children.length;
        if (childCount2 > 0) {
          console.warn(`⚠️ CONTAINER CLEAR (scroll restore): ${childCount2} children removed`, {
            stack: new Error().stack,
            timestamp: Date.now()
          });
        }
        loader.container.innerHTML = "";
        // Load chunk 0 if available, otherwise load the lowest available chunk
        const chunk0Nodes = loader.nodes.filter((node: any) => node.chunk_id === 0);
        let loadedChunkId: number | undefined;
        if (chunk0Nodes.length > 0) {
          loadedChunkId = 0;
          await loader.loadChunk(0, "down");
          if (superseded()) return;
        } else if (loader.nodes.length > 0) {
          // Chunked lazy loading: initial chunk may not be chunk 0
          loadedChunkId = loader.nodes
            .reduce((min: number, n: any) => Math.min(min, n.chunk_id), Infinity);
          await loader.loadChunk(loadedChunkId, "down");
          if (superseded()) return;
        }

        // If the loaded chunk has fewer than 20 nodes, load the next chunk too
        if (loadedChunkId !== undefined) {
          const loadedNodeCount = loader.container.querySelectorAll('[data-node-id]').length;
          if (loadedNodeCount < 20) {
            const allChunkIds = loader.chunkManifest
              ? loader.chunkManifest.map((m: any) => m.chunk_id)
              : [...new Set(loader.nodes.map((n: any) => n.chunk_id))].sort((a: any, b: any) => a - b);
            const pos = allChunkIds.indexOf(loadedChunkId);
            let nextPos = pos + 1;
            while (nextPos < allChunkIds.length && loader.container.querySelectorAll('[data-node-id]').length < 20) {
              const nextId = allChunkIds[nextPos];
              const hasNodes = loader.nodes.some((n: any) => n.chunk_id === nextId);
              if (!hasNodes) break;
              await loader.loadChunk(nextId, "down");
              if (superseded()) return;
              nextPos++;
            }
          }
        }
        return;
      }

      // Fallback to markdown fetch
      const response = await fetch(`/${book}/main-text.md`);
      const markdown = await response.text();
      if (superseded()) return;
      loader.nodes = parseMarkdownIntoChunksInitial(markdown);
      loader.nodes
        .filter((node: any) => node.chunk_id === 0)
        .forEach((node: any) => loader.loadChunk(node.chunk_id, "down"));
    } catch (error) {
      if (superseded()) return;
      console.error("Error loading content:", error);
      loader.container.innerHTML = "<p>Unable to load content. Please refresh the page.</p>";
    }
    return;
  }

  // Navigate to the target position. For a saved-position resume, savedOffset replays the exact
  // sub-node scroll offset (so refresh lands where the reader was); for a hash target it is null and
  // navigateToInternalId falls back to the 192px header offset.
  recordNavDecision({ phase: 'restore-nav', targetId, savedOffset });
  // Resume (not a deliberate deep-link jump): hold the curtain until this
  // navigation settles. Late-arm covers the fresh-device case where the anchor
  // was server-seeded during loadHyperText (viewManager's early arm saw
  // nothing); arm() is idempotent and refuses when the overlay is already
  // gone. Deep-link jumps (hasExplicitTarget) keep their own overlay UX.
  const isResume = !hasExplicitTarget;
  if (isResume) RevealGate.arm(String(currentLazyLoader.bookId));
  const navPromise = navigateToInternalId(targetId, currentLazyLoader, !overlayShown, savedOffset);
  if (isResume) {
    RevealGate.landed(currentLazyLoader.scrollableParent, navPromise);
  }
}
