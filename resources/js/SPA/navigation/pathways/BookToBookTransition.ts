/**
 * BookToBookTransition - PATHWAY 4
 * Handles navigation between books while already in reader mode
 * Only replaces content, preserves navigation elements and uses specialized progress handling
 *
 * NOTE: Overlay lifecycle managed by NavigationManager
 * This pathway does NOT hide the overlay - NavigationManager handles that
 */
import { ProgressOverlayConductor } from '../ProgressOverlayConductor.js';
import { log, verbose } from '../../../utilities/logger';
import { waitForNavigationTarget, waitForElementReady, waitForElementReadyWithProgress, waitForMultipleElementsReadyWithProgress, waitForLayoutStabilization, waitForContentReady } from '../../domReadiness';
import { cleanupReaderView } from '../../viewManager';
import { resetEditModeState, enforceEditableState } from '../../../components/editButton/index';
import { destroyUserContainer } from '../../../components/userButton/userButton';
import { setCurrentBook, setCurrentBookSlug, bookSlug as _bookSlug } from '../../../app';
import { updateDatabaseBookId } from '../../../indexedDB/index';
import { setSkipScrollRestoration } from '../../../utilities/operationState';
import { universalPageInitializer } from '../../viewManager';
import { initializeLogoNav } from '../../../components/logoNav/logoNav';
import { pendingFirstChunkLoadedPromise, currentLazyLoader, buildChainFromUrl, openContainerChain } from '../../../pageLoad/index';
// hypercites is a reader-only lazy chunk; wrap as lazy importers so this pathway doesn't statically
// pull hypercites into the eager bundle (called during reader navigation; chunk warmed at reader-init).
const navigateToHyperciteTarget = (...a: any[]) => import('../../../hypercites/index').then((m) => (m.navigateToHyperciteTarget as any)(...a));
const navigateToFootnoteTarget = (...a: any[]) => import('../../../hypercites/navigation').then((m) => (m.navigateToFootnoteTarget as any)(...a));
import { navigateToInternalId, resetUserScrollState } from '../../../scrolling/index';
import { primeImageDims } from '../../../lazyLoader/imageDims';
import { rootBookId } from '../../../e2ee/registry';

/**
 * Has the browser moved to a different book since this popstate transition was decided?
 * Compares the book segment (first path segment) of the nav's target URL with the live one; a
 * transition without a target URL never reads as moved.
 */
export function popstateEntryMovedOn(targetUrl: string | null): boolean {
  if (!targetUrl) return false;
  try {
    const seg = (p: string) => p.split('/').filter(Boolean)[0] || '';
    return seg(new URL(targetUrl, window.location.origin).pathname) !== seg(window.location.pathname);
  } catch {
    return false;
  }
}

export class BookToBookTransition {
  static isTransitioning = false;
  static currentTransitionPromise: any = null;
  static abortController: any = null;
  /**
   * Execute book-to-book transition
   */
  static async execute(options: any = {}) {
    // Concurrency model: a new back/forward SUPERSEDES any in-flight transition immediately. We abort
    // the previous one's AbortController; the previous transition then BAILS at its next await boundary
    // (the `myController.signal.aborted` checks in the body). This avoids BOTH (a) the old "wait up to
    // 8s for the previous transition to finish" stall when a prior nav zombied (never resolved), AND
    // (b) two transitions running to completion concurrently and racing the shared reader DOM (which
    // hung the app). Per-transition identity (`myController`) means our finally only releases the lock
    // if a NEWER transition hasn't already taken over. NEVER reintroduce a blocking
    // `await currentTransitionPromise` here, and NEVER drop the abort checks below — together they are
    // what make superseding safe (cancel-and-replace, not run-both).
    if (this.abortController) {
      try { this.abortController.abort(); } catch (e) { /* ignore */ }
    }
    const myController = new AbortController();
    this.abortController = myController;
    this.isTransitioning = true;
    const {
      fromBook,
      toBook,
      hash = '',
      hyperlightId = null,
      hyperciteId = null,
      footnoteId = null,
      targetUrl = null,
      isPopstate = false,
      progressCallback
    } = options;

    // URL will be updated at the end after all initialization is complete
    verbose.nav('📖 BookToBookTransition: Starting book-to-book transition', '/SPA/navigation/pathways/BookToBookTransition.ts', {
      fromBook, toBook, hash, hyperlightId, hyperciteId, footnoteId
    } as any);

    // Create the transition promise for concurrent handling
    this.currentTransitionPromise = (async () => {
      // If a newer back/forward has superseded us (aborted our controller), STOP here. We return
      // cleanly (never throw — the catch below hard-navigates) so the superseding transition, which
      // re-renders the reader from scratch, is the only one mutating the DOM from this point on.
      const supersededBail = (): boolean => {
        if (myController.signal.aborted) {
          console.log(`⏭️ BookToBookTransition: superseded by a newer nav — bailing cleanly (toBook=${toBook})`);
          return true;
        }
        return false;
      };
      try {
        // ALWAYS create and show progress immediately, before any async operations
        const progress = progressCallback || this.createDeterministicProgressCallback(toBook);
        
        // Guarantee immediate visibility
        ProgressOverlayConductor.showBookToBookTransition(5, `Loading ${toBook}...`, toBook);

        // Prime the image-dimension map NOW — as early as possible, before the
        // cleanup/fetch/render below — so it is resolved by the time chunks
        // render and applyImageDims can stamp width/height SYNCHRONOUSLY (which
        // reserves space and prevents the layout shift that shoves the restored
        // reading position). Cold load does this in loadHyperText; the SPA
        // back/forward path (this transition, incl. the client-only re-render)
        // otherwise never primed it, so media images stamped their dims late and
        // the marker drifted on return. Fire-and-forget + deduped per book, so a
        // repeat nav reuses the resolved map for free.
        try { void primeImageDims(rootBookId(String(toBook))); } catch (e) { /* non-fatal */ }

        // Save scroll position before destroying the old reader
        if (currentLazyLoader?.forceSaveScrollPosition) {
          currentLazyLoader.forceSaveScrollPosition();
        }
        resetUserScrollState(); // Clear stale scroll state from old book

        // Clean up current reader state (but preserve navigation)
        await this.cleanupCurrentReader();
        if (supersededBail()) return;

        progress(20, 'Fetching book content...');

        // Compute the nav target BEFORE the fetch so we can forward it as ?target= — that lets the
        // server prerender the TARGET chunk (not the lowest), which the client then adopts (no flash).
        // For multi-level cascades the footnote marker is the parent-book node to target.
        const isMultiLevelCascade = footnoteId && (hyperlightId || hyperciteId);
        const navigationTarget = isMultiLevelCascade
          ? footnoteId
          : (hash?.substring(1) || hyperlightId || hyperciteId || footnoteId || null);

        // 🚀 Real-SPA fast path: a back/forward nav to a book that's already in IndexedDB and NOT
        // stale needs NO server page fetch. Content always renders from IndexedDB anyway (the server
        // HTML only supplied the book-agnostic shell + an instant-paint chunk), so we reuse the in-DOM
        // shell and render from cache — mirroring what the SW already does offline. A hash/hypercite/
        // hyperlight/footnote target IS supported client-only: reuseShell → render from IDB →
        // handleHashNavigation → navigateToInternalId loads the target chunk from IDB (no prerender
        // needed). Without this, pressing back to a hypercite did a full server page fetch
        // ("📥 Fetching reader HTML") — the slow "nothing happens then it fetches" lag, and serialized
        // transitions then timed out on rapid presses. Gated to popstate (browser already restored the
        // URL+slug) and EXCLUDES multi-level cascades (footnote+hypercite nested-container chains),
        // which still need the server-prerendered target chunk to rebuild the chain deterministically.
        let resolvedBookId: any;
        const clientOnly = isPopstate && !isMultiLevelCascade && await this.isBookFreshInIndexedDB(toBook);
        if (clientOnly) {
          verbose.nav(`BookToBookTransition: ${toBook} is fresh in IndexedDB — client-only nav, NO server fetch`, '/SPA/navigation/pathways/BookToBookTransition.ts');
          progress(40, 'Loading from your device...');
          resolvedBookId = this.reuseShellForClientOnly(toBook, targetUrl);
        } else {
          // Fetch the target book's HTML (with the deep-link target so the prerender is the right chunk)
          const readerHtml = await this.fetchReaderPageHtml(toBook, navigationTarget);

          progress(40, 'Updating content...');

          // Replace only the page content (not the entire body)
          await this.replacePageContent(readerHtml, toBook);

          // Resolve real book ID from DOM — toBook may be a slug but the server
          // renders <main id="realBookId">, so read the truth from the new DOM.
          resolvedBookId = document.querySelector('.main-content')?.id || toBook;
        }
        if (supersededBail()) return;

        progress(50, 'Waiting for DOM stabilization...');

        // Wait for DOM to be ready for content insertion
        await waitForLayoutStabilization();
        if (supersededBail()) return;

        progress(60, 'Initializing reader...');

        // (navigationTarget computed above, before the fetch.)
        (window as any)._pendingChunkTarget = navigationTarget;

        // When hash (hypercite) takes priority but a hyperlight/footnote also exists,
        // set it as fallback so the backend can load the right chunk if the hypercite is stale
        if (!isMultiLevelCascade && hash && (hyperlightId || footnoteId)) {
          (window as any)._pendingChunkFallbackTarget = hyperlightId || footnoteId;
        }

        // Initialize the new reader view
        // Pass hash navigation flag to prevent scroll position interference
        const hasHashNavigation = !!(hash || hyperlightId || hyperciteId || footnoteId);
        await this.initializeReader(resolvedBookId, progress, hasHashNavigation);
        if (supersededBail()) return;

        progress(75, 'Ensuring content readiness...');

        // Wait for content to be fully ready after initialization
        await waitForContentReady(resolvedBookId, {
          maxWaitTime: 10000,
          requireLazyLoader: true
        });
        if (supersededBail()) return;

        progress(78, 'Loading initial content...');

        // When hash navigation is pending, skip loading chunk 0 —
        // handleHashNavigation will load the correct chunk directly via
        // resolveTargetChunkId → loadChunk. Loading chunk 0 first is wasted
        // work since _navigateToInternalId clears the container anyway.
        // Exception: multi-level cascades need at least one chunk in the DOM
        // because the chain system uses waitForElement(), not _navigateToInternalId.
        if (!hasHashNavigation || isMultiLevelCascade) {
          await this.ensureInitialContentLoaded(resolvedBookId);
        }

        if (supersededBail()) return;

        progress(80, 'Finalizing navigation...');

        // Update URL early to keep browser history in sync
        // On popstate (back/forward), use replaceState to preserve forward history
        this.updateUrlWithStatePreservation(resolvedBookId, hash, isPopstate, targetUrl);

        // Handle any hash-based navigation (hyperlights, hypercites, footnotes, etc.)
        const hashNavHandled = await this.handleHashNavigation(hash, hyperlightId, hyperciteId, footnoteId, resolvedBookId, progress, targetUrl, isPopstate);
        if (supersededBail()) return;

        // Wait for any container restoration triggered by initializeLazyLoader
        // (happens on back-nav when the restored entry has a matching containerStack)
        const { pendingContainerRestorePromise } = await import('../../../pageLoad/index');
        if (supersededBail()) return;
        if (pendingContainerRestorePromise) {
          await pendingContainerRestorePromise;
        }

        progress(100, 'Complete!');

        verbose.nav('✅ BookToBookTransition: Book-to-book transition complete', '/SPA/navigation/pathways/BookToBookTransition.ts');
        // NOTE: NavigationManager will hide the overlay when this returns

      } catch (error) {
        log.error('❌ BookToBookTransition: Transition failed:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);

        // Fallback to full page navigation
        const fallbackUrl = `/${toBook}${hash}`;
        window.location.href = fallbackUrl;

        throw error;
      }
    })();
    
    try {
      return await this.currentTransitionPromise;
    } finally {
      // Only release the lock if a NEWER transition hasn't superseded us — otherwise we'd null out
      // the in-flight transition's state and let a third nav wrongly think nothing is running.
      if (this.abortController === myController) {
        this.isTransitioning = false;
        this.currentTransitionPromise = null;
        this.abortController = null;
      }
    }
  }

  /**
   * Clean up current reader state while preserving navigation
   */
  static async cleanupCurrentReader() {
    try {
      // AWAIT this. cleanupReaderView() is async — it tears down the container stack via
      // closeHyperlitContainer(true), which pops every layer, clears the layers[] array, and
      // safety-sweeps the stacked DOM (appended to document.body). Left un-awaited, that teardown
      // ran fire-and-forget and RACED the rest of the transition: the DOM got wiped / the container
      // stack got restored while closeHyperlitContainer's pop loop was still running, so popTopLayer
      // popped layers whose container was already detached → the "[popTopLayer] desync probe …
      // DISCONNECTED (live stacked nodes in DOM: 0)" error on cross-book back/forward. Awaiting makes
      // the previous book's stack fully torn down BEFORE the next book loads; back-restore is
      // unaffected because it rebuilds from the preserved history.state containerStack recipe afterward.
      await cleanupReaderView();

      // Explicitly reset all edit mode state flags as a safeguard
      resetEditModeState();

      // 🧹 CRITICAL: Destroy user container to prevent stale button references
      if (typeof destroyUserContainer === 'function') {
        destroyUserContainer();
      }

      // The original cleanup for overlays is still useful here
      this.cleanupNavigationOverlays();

    } catch (error) {
      // Non-fatal: continue the transition
    }
  }

  /**
   * Clean up accumulated navigation overlays
   */
  static cleanupNavigationOverlays() {
    // Remove all navigation overlay elements (except the main one we'll reuse)
    const overlays = document.querySelectorAll('.navigation-overlay');

    overlays.forEach(overlay => {
      // Keep the main initial-navigation-overlay for reuse, remove any duplicates
      if (overlay.id !== 'initial-navigation-overlay') {
        overlay.remove();
      }
    });
  }

  /**
   * Fetch the reader page HTML for target book
   */
  static async fetchReaderPageHtml(bookId: any, target: string | null = null) {
    console.log(`📥 BookToBookTransition: Fetching reader HTML for ${bookId}${target ? ` (target=${target})` : ''}`);

    // Forward the deep-link target as a query param (the browser strips a URL #hash, but a fetch
    // we build can carry it) so TextController::show prerenders the TARGET chunk, not the lowest.
    const url = target ? `/${bookId}?target=${encodeURIComponent(target)}` : `/${bookId}`;
    const response = await fetch(url);
    if (!response.ok) {
      throw new Error(`Failed to fetch reader page HTML: ${response.status}`);
    }
    
    const htmlString = await response.text();

    return htmlString;
  }

  /**
   * True only when the book is already in IndexedDB AND not stale vs the server — the gate for the
   * client-only (no server fetch) nav path. Uses the SAME cheap library-record comparison the
   * post-init timestamp check makes (loadHyperText), NOT a heavy page fetch: getLibraryRecordFromServer
   * hits the ~1-2KB `/api/.../library` endpoint. Any uncertainty (not cached, server unreachable,
   * error) → false, so we fall back to the normal server-fetch path (which the SW also covers offline).
   */
  static async isBookFreshInIndexedDB(bookId: any): Promise<boolean> {
    try {
      const { getNodesFromIndexedDB } = await import('../../../indexedDB/index');
      const nodes = await getNodesFromIndexedDB(bookId);
      if (!nodes || !nodes.length) return false; // not cached → must fetch the shell

      const { getLibraryRecordFromServer, getLibraryObjectFromIndexedDB } =
        await import('../../../indexedDB/core/library');
      const [serverRec, localRec] = await Promise.all([
        getLibraryRecordFromServer(bookId).catch(() => null),
        getLibraryObjectFromIndexedDB(bookId).catch(() => null),
      ]);
      // Can't confirm freshness (offline / server error / no local row) → take the normal path.
      if (!serverRec || !localRec) return false;

      const fresh =
        ((serverRec as any).timestamp || 0) <= ((localRec as any).timestamp || 0) &&
        ((serverRec as any).annotations_updated_at || 0) <= ((localRec as any).annotations_updated_at || 0);
      return fresh;
    } catch (e) {
      return false;
    }
  }

  /**
   * Client-only nav: reuse the reader shell ALREADY in the DOM instead of fetching+swapping it.
   * Repoints the existing `<main>` to the new book (mirrors the SW's offline `<main id>` patch),
   * clears the previous book's chunks, and resets the per-nav globals. Content is then rendered
   * from IndexedDB by the shared initializeReader → universalPageInitializer path (identical to the
   * fetch path), and theme/vibe CSS is re-applied by viewManager on SPA nav. Returns the book id.
   */
  static reuseShellForClientOnly(bookId: any, targetUrl: string | null = null): string {
    const main = document.querySelector('.main-content') as HTMLElement | null;
    if (!main) throw new Error('client-only nav: no existing reader shell to reuse');

    // On popstate the browser already restored the URL, so its first path segment is the slug.
    // Read it from THIS nav's target URL (captured when the popstate was decided), never the live
    // location: under a rapid back/forward burst the browser has often moved on to ANOTHER book by
    // the time a queued transition gets here, and stamping that book's segment as this book's
    // data-slug made the stale DOM read as "the book the URL names" — domMatchesUrl and the
    // popstate cross-book check both said "same book", so the reconcile never re-rendered and the
    // reader stayed on book B (container open, #ref-overlay up) under book A's URL.
    // A two-segment sub-book (e.g. `book_X/AIreview`) has NO vanity slug — the server renders
    // data-slug="" for it — so stamping the first path segment (`book_X`) here would leave a
    // TRUNCATED slug that later mis-writes URLs and defeats the popstate cross-book guard.
    let slugPath = window.location.pathname;
    if (targetUrl) {
      try { slugPath = new URL(targetUrl, window.location.origin).pathname; } catch { /* keep live */ }
    }
    const urlSlug = String(bookId).includes('/')
      ? ''
      : (slugPath.split('/').filter(Boolean)[0] || bookId);
    main.id = bookId;
    main.setAttribute('data-slug', urlSlug);
    main.contentEditable = 'false';
    main.innerHTML = ''; // drop the previous book's chunks + sentinels
    setCurrentBookSlug(urlSlug);

    // Leave the shell as the server would render it. A close only HIDES #hyperlit-container (its
    // 0.3s slide-out needs the card to stay painted), so the fetch path's #page-wrapper swap is
    // what normally empties it — the reused shell kept the previous book's last card (its
    // "See in source text" button and all) hidden inside the new book. cleanupCurrentReader has
    // already closed it and the transition overlay is up, so emptying it here shows nothing.
    const hyperlitContainer = document.getElementById('hyperlit-container');
    const hyperlitScroller = hyperlitContainer?.querySelector('.scroller');
    if (hyperlitScroller && !hyperlitContainer!.classList.contains('open')) {
      hyperlitScroller.innerHTML = '';
    }

    // Conservative globals for a plain in-app book nav (no time-machine, no deep-link cascade).
    (window as any).autoOpenChain = null;
    (window as any).realBook = null;
    (window as any).timeMachineTimestamp = null;

    try { enforceEditableState(); } catch (e) { /* non-fatal */ }
    return bookId;
  }

  /**
   * Replace only the page content, preserving navigation elements
   */
  static async replacePageContent(htmlString: any, bookId: any) {
    const parser = new DOMParser();
    const newDoc = parser.parseFromString(htmlString, 'text/html');
    
    // Try to replace just the #page-wrapper content if it exists
    const currentPageWrapper = document.getElementById('page-wrapper');
    const newPageWrapper = newDoc.getElementById('page-wrapper');
    
    if (currentPageWrapper && newPageWrapper) {
      currentPageWrapper.innerHTML = newPageWrapper.innerHTML;
    } else {
      // Fallback: replace entire body but preserve navigation overlay

      // 🎯 CRITICAL: Preserve the existing navigation overlay
      const existingOverlay = document.getElementById('initial-navigation-overlay');

      // Remove any overlay from fetched HTML (we'll keep the existing one)
      const overlayInFetchedHTML = newDoc.getElementById('initial-navigation-overlay');
      if (overlayInFetchedHTML) {
        overlayInFetchedHTML.remove();
      }

      // Replace body content
      document.body.innerHTML = newDoc.body.innerHTML;

      // 🎯 CRITICAL: Re-insert the preserved overlay if it existed
      if (existingOverlay) {
        document.body.insertBefore(existingOverlay, document.body.firstChild);
      }
    }
    
    // Sync body attributes
    for (const { name, value } of newDoc.body.attributes) {
      document.body.setAttribute(name, value);
    }
    
    // Update document title
    document.title = newDoc.title;

    // Sync <head> meta tags from fetched HTML (SEO + link previews)
    const metaSelectors = [
      'meta[name="description"]',
      'meta[name="keywords"]',
      'meta[property="og:title"]',
      'meta[property="og:description"]',
      'meta[property="og:type"]',
      'meta[property="og:url"]',
      'meta[property="og:image"]',
      'meta[name="twitter:title"]',
      'meta[name="twitter:description"]',
      'meta[name="twitter:image"]',
    ];
    for (const sel of metaSelectors) {
      const newTag = newDoc.head.querySelector(sel);
      const oldTag = document.head.querySelector(sel);
      if (newTag && oldTag) {
        oldTag.setAttribute('content', newTag.getAttribute('content') as any);
      } else if (newTag && !oldTag) {
        document.head.appendChild(newTag.cloneNode(true));
      }
    }
    // Sync citation_* meta tags (replace all)
    document.head.querySelectorAll('meta[name^="citation_"]').forEach(el => el.remove());
    newDoc.head.querySelectorAll('meta[name^="citation_"]').forEach(el => {
      document.head.appendChild(el.cloneNode(true));
    });
    // Sync canonical URL
    const newCanonical = newDoc.head.querySelector('link[rel="canonical"]');
    const oldCanonical = document.head.querySelector('link[rel="canonical"]');
    if (newCanonical && oldCanonical) {
      oldCanonical.setAttribute('href', newCanonical.getAttribute('href') as any);
    }
    // Sync JSON-LD structured data
    const oldJsonLd = document.head.querySelector('script[type="application/ld+json"]');
    const newJsonLd = newDoc.head.querySelector('script[type="application/ld+json"]');
    if (oldJsonLd) oldJsonLd.remove();
    if (newJsonLd) document.head.appendChild(newJsonLd.cloneNode(true));

    // Read slug from new DOM and update global state
    const newMain = document.querySelector('.main-content') as HTMLElement | null;
    const newSlug = newMain?.dataset?.slug || null;
    setCurrentBookSlug(newSlug);

    // Reset contentEditable state
    const editableDiv = document.getElementById(bookId);
    if (editableDiv) {
      editableDiv.contentEditable = "false";
    }

    // Enforce editable state
    try {
      enforceEditableState();
    } catch (error) {
      // Non-fatal
    }
  }

  /**
   * Initialize the reader for the new book
   */
  static async initializeReader(bookId: any, progressCallback: any, hasHashNavigation = false) {
    verbose.nav(`BookToBookTransition: Initializing reader for ${bookId}, hasHashNavigation: ${hasHashNavigation}`, '/SPA/navigation/pathways/BookToBookTransition.ts');

    try {
      // Set the current book
      setCurrentBook(bookId);
      updateDatabaseBookId(bookId);

      // Always clear stale skip flag from previous transitions
      setSkipScrollRestoration(false);

      // 🚀 CRITICAL: If we have hash navigation, set the global skip flag BEFORE universalPageInitializer
      // This persists across lazy loader resets and prevents restoreScrollPosition() from interfering
      if (hasHashNavigation) {
        setSkipScrollRestoration(true);
      }

      // Initialize reader view but skip overlay restoration for book-to-book
      await universalPageInitializer(progressCallback);

      // 🔧 Reinitialize logo navigation toggle
      if (typeof initializeLogoNav === 'function') {
        initializeLogoNav();
      }

      // All UI rebinding is now handled by universalPageInitializer

    } catch (error) {
      log.error('❌ BookToBookTransition: Reader initialization failed:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);
      throw error;
    }
  }

  /**
   * Handle hash-based navigation (hyperlights, hypercites, footnotes, internal links)
   * @returns {boolean} - True if progress bar was hidden during navigation
   */
  static async handleHashNavigation(hash: any, hyperlightId: any, hyperciteId: any, footnoteId: any, bookId: any, progress: any, targetUrl: any = null, isPopstate = false) {
    if (!hash && !hyperlightId && !hyperciteId && !footnoteId) {
      verbose.nav('BookToBookTransition: No hash navigation needed', '/SPA/navigation/pathways/BookToBookTransition.ts');
      return false;
    }

    // If the backend couldn't resolve the target (e.g. stale hypercite),
    // check whether the parent hyperlight/footnote still exists — if so,
    // navigate to that and just toast about the missing citation.
    // For multi-level cascades, _targetResolved === false is expected — the
    // hypercite/hyperlight lives in a sub-book, not the parent book.
    // Let the chain system handle it instead of treating it as "not found".
    const isMultiLevelCascade = footnoteId && (hyperlightId || hyperciteId);

    if ((window as any)._targetResolved === false) {
      (window as any)._targetResolved = undefined; // Consume to prevent staleness

      if (!isMultiLevelCascade) {
        verbose.nav('BookToBookTransition: Target not resolved by backend', '/SPA/navigation/pathways/BookToBookTransition.ts');

        const toastTargetNotFound = () => {
          import('../../../components/toast/toast').then(({ showTargetNotFoundToast }) => {
            showTargetNotFoundToast();
          });
        };

        // Do NOT strip the hash from the URL. `_targetResolved` is false even for a target that
        // simply isn't in the INITIAL chunk (a deep hypercite in a big book) — it can resolve once
        // its chunk loads. Stripping here corrupts the history entry, so back/forward to it lose the
        // target and fall back to a stale saved scroll position (the user-reported forward hang).

        // If there's a parent hyperlight or footnote, navigate to that instead
        if (hyperlightId) {
          toastTargetNotFound();
          await this.navigateToInternalId(hyperlightId, progress);
          return true;
        }
        if (footnoteId) {
          toastTargetNotFound();
          await navigateToFootnoteTarget(footnoteId, null, currentLazyLoader);
          return true;
        }

        // No parent to fall back to — but "the backend didn't resolve it" is NOT "it doesn't
        // exist". By the same reasoning as the comment above, the target may simply live in a
        // chunk this fetch didn't carry, so give the CLIENT resolver its turn: it loads the
        // containing chunk from IndexedDB and waits on the background download when the local
        // copy is still partial. Giving up here instead is what dropped a reader at the top of
        // the AI-review report rather than on the cited claim. internalNav owns the toast on its
        // own failure path, so we must not pre-toast a navigation that is about to succeed.
        const contentTarget = hash ? String(hash).replace(/^#/, '') : null;
        if (contentTarget) {
          const result = await this.navigateToInternalId(contentTarget, progress).catch(() => null);
          if (result?.success) return true;
          // It really wasn't there. internalNav has already toasted and scrolled to its own
          // fallback, but one of its bail paths returns WITHOUT loading a chunk — don't leave
          // the reader staring at an empty book.
          if (!document.querySelector(`#${CSS.escape(bookId)} [data-chunk-id]`)) {
            await this.ensureInitialContentLoaded(bookId);
          }
          return false;
        }

        // No target of any kind — full fallback
        toastTargetNotFound();
        await this.ensureInitialContentLoaded(bookId);
        return false;
      }
    }

    try {
      // POPSTATE RESTORE GUARD: history restoration must never push history
      // entries. When this transition is a back/forward landing on an entry
      // whose saved containerStack is restorable for the rendered book, the
      // lazyLoaderRegistry restore path (replaceState-only restoreContainerStack,
      // awaited via pendingContainerRestorePromise after this returns) owns the
      // container rebuild AND the reading position. Driving the URL-derived
      // cascade below instead goes through the REAL open path, which pushStates
      // one entry per layer — truncating forward history and splicing cs=1..N
      // entries behind the current one, so a later goForward silently no-ops
      // and goBack lands one layer short (the nested-hypercite
      // forward-then-back regression, second edition: the 2026-08-29 fix
      // covered the registry's autoOpenChain, but this cascade branch was a
      // second chain-open entry point).
      if (isPopstate) {
        const savedStack = (history.state as any)?.containerStack;
        const savedStackBookId = (history.state as any)?.containerStackBookId;
        const renderedBookId = document.querySelector('main.main-content[data-slug]')?.id;
        const stackRestorable = (savedStack?.length ?? 0) > 0
          && !!renderedBookId
          && (!savedStackBookId || savedStackBookId === renderedBookId);
        if (stackRestorable) {
          verbose.nav(`BookToBookTransition: popstate entry has a restorable containerStack (${savedStack.length} layers) — skipping hash/cascade navigation, restoreContainerStack owns the rebuild`, '/SPA/navigation/pathways/BookToBookTransition.ts');
          return false;
        }
      }

      // Wait for content to be fully loaded — but only if a chunk was pre-loaded
      // by ensureInitialContentLoaded. When hash navigation is pending we skipped
      // that step (no point loading chunk 0 just to discard it), so the promise
      // won't resolve until _navigateToInternalId loads the correct chunk itself.
      const hasPreloadedChunk = !!document.querySelector(`#${CSS.escape(bookId)} [data-chunk-id]`);
      if (pendingFirstChunkLoadedPromise && hasPreloadedChunk) {
        await pendingFirstChunkLoadedPromise;
      }

      // Multi-level cascade: footnote + hyperlight/hypercite → nested containers
      if (footnoteId && (hyperlightId || hyperciteId) && targetUrl) {
        try {
          const urlObj = new URL(targetUrl, window.location.origin);
          const pathSegments = urlObj.pathname.split('/').filter(Boolean);
          const chain = await buildChainFromUrl(bookId, pathSegments);

          if (chain && chain.length > 0) {
            const finalHash = hyperciteId || null;
            await openContainerChain(chain, currentLazyLoader, finalHash);
            return true;
          }
        } catch (chainError) {
          log.error('🔗 BookToBookTransition: Chain navigation failed, falling through:', '/SPA/navigation/pathways/BookToBookTransition.ts', chainError);
        }
      }

      // Handle different types of navigation
      if (hyperlightId && hyperciteId) {
        // Hyperlight + hypercite navigation - progress will be hidden when elements are ready
        await this.navigateToHyperciteTarget(hyperlightId, hyperciteId, progress);
        return true; // Progress was hidden by the navigation
      } else if (hyperlightId) {
        // Just hyperlight navigation - progress will be hidden when element is ready
        await this.navigateToInternalId(hyperlightId, progress);
        return true; // Progress was hidden by the navigation
      } else if (footnoteId) {
        // Footnote navigation - scroll to footnote marker and open in container
        const internalId = hash ? (hash.startsWith('#') ? hash.substring(1) : hash) : null;
        await navigateToFootnoteTarget(footnoteId, internalId, currentLazyLoader);
        return true;
      } else if (hash) {
        // General hash navigation - progress will be hidden when element is ready
        const targetId = hash.startsWith('#') ? hash.substring(1) : hash;
        await this.navigateToInternalId(targetId, progress);
        return true; // Progress was hidden by the navigation
      }

      return false; // No navigation performed

    } catch (error) {
      log.error('❌ BookToBookTransition: Hash navigation failed:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);
      // Don't throw - navigation failure shouldn't break the entire transition
      return false; // Progress was not hidden due to error
    }
  }

  /**
   * Navigate to a hypercite target with deterministic element detection and progress optimization
   */
  static async navigateToHyperciteTarget(hyperlightId: any, hyperciteId: any, progress: any) {
    try {
      // Let navigateToHyperciteTarget handle all the logic: waiting, scrolling, and opening
      // Don't wait here - it causes double-waiting and prevents proper scrolling
      if (currentLazyLoader) {
        await navigateToHyperciteTarget(hyperlightId, hyperciteId, currentLazyLoader, false);

        // Hide progress indicator once navigation is complete
        if (progress && typeof progress.updateProgress === 'function') {
          progress.updateProgress(100);
          setTimeout(() => progress.hide(), 100);
        }
      } else {
        log.error('currentLazyLoader not available for hypercite navigation', '/SPA/navigation/pathways/BookToBookTransition.ts');
      }
    } catch (error) {
      log.error('Failed to navigate to hypercite target:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);
      // Don't throw - attempt navigation anyway as fallback
      try {
        if (currentLazyLoader) {
          await navigateToHyperciteTarget(hyperlightId, hyperciteId, currentLazyLoader, false);
        }
      } catch (fallbackError) {
        log.error('Fallback hypercite navigation also failed:', '/SPA/navigation/pathways/BookToBookTransition.ts', fallbackError);
      }
    }
  }

  /**
   * Navigate to an internal ID with deterministic element detection and progress optimization
   */
  static async navigateToInternalId(targetId: any, progress: any) {
    try {
      // Get the lazy loader and call navigateToInternalId which handles:
      // 1. Determining which chunk contains the element
      // 2. Loading that chunk (and adjacent chunks)
      // 3. Waiting for the element to be ready
      // 4. Scrolling to it
      if (currentLazyLoader) {
        // 🚀 iOS Safari fix: Properly await navigation completion
        // This prevents iOS scroll restoration from interfering before navigation is done
        const result = await navigateToInternalId(targetId, currentLazyLoader, false);

        // Update progress to show navigation is complete
        if (progress) {
          progress(98, 'Navigation complete');
        }
        return result;
      } else {
        log.error('currentLazyLoader not available for internal navigation', '/SPA/navigation/pathways/BookToBookTransition.ts');
        throw new Error('LazyLoader not available');
      }
    } catch (error) {
      log.error('Failed to navigate to internal ID:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);
      // Re-throw to let NavigationManager handle error cleanup
      throw error;
    }
  }

  /**
   * Update the browser URL while preserving container state for back button
   */
  static updateUrlWithStatePreservation(bookId: any, hash = '', isPopstate = false, targetUrl: string | null = null) {
    // A popstate transition owns ONE history entry — the one the browser was on when it was
    // decided. If a newer back/forward has since moved the browser to another book, the CURRENT
    // entry belongs to that step, and replaceState here would rewrite it to name THIS book: in the
    // cross-book hypercite tour's burst, book A's forward entry was overwritten with book B's URL,
    // after which URL and DOM agreed again (both B), so the queued popstate reconcile saw nothing
    // to fix and book A's entry was simply gone. Leave it alone — handlePopstate's reconcile pass
    // re-renders for the entry the browser is actually on.
    if (isPopstate && popstateEntryMovedOn(targetUrl)) {
      verbose.nav(`BookToBookTransition: browser moved on from ${targetUrl} to ${window.location.pathname} — not touching the current entry`, '/SPA/navigation/pathways/BookToBookTransition.ts');
      return;
    }

    // Use slug in URL bar if available, otherwise use bookId
    const urlSegment = _bookSlug || bookId;
    const newUrl = `/${urlSegment}${hash}`;

    try {
      const currentUrl = window.location.pathname + window.location.hash;

      // Only update URL if we're not already there
      if (currentUrl !== newUrl) {
        verbose.nav(`BookToBookTransition: Navigating to ${newUrl}`, '/SPA/navigation/pathways/BookToBookTransition.ts');

        // For book-to-book navigation, create a new history entry so back/forward works
        const currentState = history.state || {};

        const transitionMeta = {
          fromBook: this.getCurrentBookId(),
          toBook: bookId,
          timestamp: Date.now(),
        };

        if (isPopstate) {
          // Popstate (browser back/forward): PRESERVE the destination entry's
          // saved state. This entry was created when the user was previously
          // here, and may carry containerStack / hyperlitContainer data that
          // needs to drive the deep-stack restoration about to run in
          // initializePage. Nulling those would defeat the whole back-restore
          // mechanism. Only stamp the transition metadata; keep everything
          // else intact.
          const preservedState = {
            ...currentState,
            bookTransition: transitionMeta,
          };
          history.replaceState(preservedState, '', newUrl);
        } else {
          // Normal forward navigation (user clicked a link / hypercite):
          // create a new history entry for the destination. The destination
          // is a fresh visit to this book — start it with an empty stack.
          const newEntryState = {
            ...currentState,
            hyperlitContainer: null,
            containerStack: null,
            containerStackBookId: null,
            bookTransition: transitionMeta,
          };
          history.pushState(newEntryState, '', newUrl);
        }
      } else {
        verbose.nav(`BookToBookTransition: Already at ${newUrl}`, '/SPA/navigation/pathways/BookToBookTransition.ts');
      }
    } catch (error) {
      // Non-fatal
    }
  }

  /**
   * Legacy method for compatibility - now delegates to state-preserving version
   */
  static updateUrl(bookId: any, hash = '') {
    return this.updateUrlWithStatePreservation(bookId, hash);
  }

  /**
   * Get current book ID from DOM or URL
   */
  static getCurrentBookId() {
    // Try to get from current URL first
    const pathSegments = window.location.pathname.split('/').filter(Boolean);
    if (pathSegments.length > 0 && !pathSegments[0]!.startsWith('HL_')) {
      return pathSegments[0];
    }
    
    // Fallback to DOM detection
    const bookElement = document.querySelector('[id]:not([id^="HL_"]):not([id^="hypercite_"])');
    return bookElement ? bookElement.id : 'unknown';
  }

  /**
   * Handle hyperlight URL navigation (special case of book-to-book) with smart progress management
   */
  static async handleHyperlightNavigation(options: any = {}) {
    const { 
      fromBook, 
      toBook, 
      hyperlightId, 
      hyperciteId,
      progressCallback
    } = options;

    // Use deterministic progress callback that shows progress immediately
    const progress = progressCallback || this.createDeterministicProgressCallback(toBook);
    
    // Execute transition with specific hyperlight handling
    return await this.execute({
      fromBook,
      toBook,
      hash: hyperciteId ? `#${hyperciteId}` : '',
      hyperlightId,
      hyperciteId,
      progressCallback: progress
    });
  }

  /**
   * Parse a hyperlight URL and extract components
   */
  static parseHyperlightUrl(url: any) {
    try {
      const urlObj = new URL(url, window.location.origin);
      const pathSegments = urlObj.pathname.split('/').filter(Boolean);
      
      if (pathSegments.length >= 2 && pathSegments[1]!.startsWith('HL_')) {
        return {
          bookId: pathSegments[0],
          hyperlightId: pathSegments[1],
          hyperciteId: urlObj.hash ? urlObj.hash.substring(1) : null
        };
      }
      
      return null;
    } catch (error) {
      log.error('Error parsing hyperlight URL:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);
      return null;
    }
  }

  /**
   * Check if a URL represents a hyperlight navigation
   */
  static isHyperlightUrl(url: any) {
    const parsed = this.parseHyperlightUrl(url);
    return parsed !== null;
  }

  /**
   * Create a deterministic progress callback that shows progress immediately
   */
  static createDeterministicProgressCallback(toBook: any) {
    // Always show progress immediately, never suppress
    const progressCallback = ProgressOverlayConductor.createProgressCallback('book-to-book', toBook);
    
    // Show initial progress immediately
    progressCallback(5, `Loading ${toBook}...`);
    
    return progressCallback;
  }

  /**
   * Ensure initial content is actually loaded into the DOM
   */
  static async ensureInitialContentLoaded(bookId: any) {
    try {
      // Check if content is already in the DOM
      const container = document.getElementById(bookId);
      if (!container) {
        log.error(`Container #${bookId} not found`, '/SPA/navigation/pathways/BookToBookTransition.ts');
        return;
      }

      const existingChunks = container.querySelectorAll('[data-chunk-id]');
      if (existingChunks.length > 0) {
        return;
      }

      // Get the lazy loader and manually load first chunk
      if (!currentLazyLoader) {
        log.error('No lazy loader available for manual chunk loading', '/SPA/navigation/pathways/BookToBookTransition.ts');
        return;
      }
      
      // Find the first chunk to load — prefer chunk 0, but during chunked lazy loading
      // the initial chunk may be a different one (e.g. the chunk containing a navigation target)
      if ((window as any).nodes && (window as any).nodes.length > 0) {
        let targetChunkId = (window as any).nodes[0].chunk_id;

        // Check for saved scroll position to resume at correct chunk
        try {
          const scrollKey = `scrollPosition_${bookId}`;
          const scrollData = sessionStorage.getItem(scrollKey) || localStorage.getItem(scrollKey);
          if (scrollData) {
            const parsed = JSON.parse(scrollData);
            if (parsed?.elementId) {
              const matchingNode = (window as any).nodes.find(
                (n: any) => String(n.startLine) === String(parsed.elementId)
              );
              if (matchingNode) {
                targetChunkId = matchingNode.chunk_id;
              }
            }
          }
        } catch (e) { /* fall back to first chunk */ }

        await currentLazyLoader.loadChunk(targetChunkId, "down");

        // If the loaded chunk has fewer than 20 nodes, load the next chunk too
        const loadedNodeCount = currentLazyLoader.container.querySelectorAll('[data-node-id]').length;
        if (loadedNodeCount < 20) {
          const allChunkIds = currentLazyLoader.chunkManifest
            ? currentLazyLoader.chunkManifest.map((m: any) => m.chunk_id)
            : [...new Set(currentLazyLoader.nodes.map((n: any) => n.chunk_id))].sort((a: any, b: any) => a - b);
          const pos = allChunkIds.indexOf(targetChunkId);
          let nextPos = pos + 1;
          while (nextPos < allChunkIds.length && currentLazyLoader.container.querySelectorAll('[data-node-id]').length < 20) {
            const nextId = allChunkIds[nextPos];
            const hasNodes = currentLazyLoader.nodes.some((n: any) => n.chunk_id === nextId);
            if (!hasNodes) break;
            await currentLazyLoader.loadChunk(nextId, "down");
            nextPos++;
          }
        }

        // Verify content was loaded
        const loadedChunks = container.querySelectorAll('[data-chunk-id]');
        if (loadedChunks.length === 0) {
          log.error(`❌ Initial content load may have failed`, '/SPA/navigation/pathways/BookToBookTransition.ts');
        }
      }

    } catch (error) {
      log.error('Error ensuring initial content loaded:', '/SPA/navigation/pathways/BookToBookTransition.ts', error);
    }
  }

  /**
   * Create regular progress callback for non-cached content
   */
  static createBookToBookProgressCallback(toBook: any) {
    const { ProgressOverlayConductor } = window as any;
    if (!ProgressOverlayConductor) {
      return (_percent: any, _message: any) => {};
    }

    return ProgressOverlayConductor.showBookToBookTransition(toBook);
  }
}