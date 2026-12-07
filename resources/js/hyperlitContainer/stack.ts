/**
 * Hyperlit Container Stack Manager
 *
 * Manages a stack of hyperlit container layers for nested navigation.
 * Clicking a hyperlight/footnote/citation inside an already-open container
 * pushes a new layer on top instead of replacing it.
 */

import { book } from '../app';
import { destroySubBook, restoreSubBookState } from './subBookActions';
import { flushPendingEdits } from '../utilities/pendingEditsRegistry';
import { log, verbose } from '../utilities/logger';
import { isEmbeddedReader } from '../utilities/embeddedReader';
import { getPanelMaxHeight } from '../utilities/viewportMetrics';

// ============================================================================
// STACK DATA STRUCTURE
// ============================================================================

/**
 * Each layer in the stack stores:
 * @typedef {Object} StackLayer
 * @property {number} depth
 * @property {HTMLElement} container - DOM element
 * @property {HTMLElement} overlay - DOM element
 * @property {HTMLElement} scroller - .scroller inside container
 * @property {boolean} isDynamic - false for layer 0 (existing DOM), true for created layers
 * @property {Object} savedModuleState - snapshot from index.js saveModuleState()
 * @property {Map} savedSubBookState - snapshot from subBookLoader.js saveSubBookState()
 * @property {boolean} savedEditMode - isHyperlitEditMode for this layer
 */

const layers: any[] = [];

let isPopping = false;

export function isStackPopping() {
  return isPopping;
}

// Re-entrancy guard for saveAndPopTopLayer (prevents double-close)
let isPopPending = false;
export function isStackPopPending() { return isPopPending; }

const SHRINK_FACTOR = 0.98;    // each level is 98% of previous width
const LEVELS_PER_FLIP = 5;     // alternates gap side every 5 levels
let cachedBaseWidthPx: any = null;
let cachedBaseRightPx: any = null;

// ============================================================================
// CASCADE POSITIONING
// ============================================================================

/**
 * Read the base #hyperlit-container computed dimensions once and cache them.
 */
function getBaseContainerMetrics() {
  if (cachedBaseWidthPx !== null && cachedBaseRightPx !== null) {
    return { baseWidthPx: cachedBaseWidthPx, baseRightPx: cachedBaseRightPx };
  }

  const base = document.getElementById('hyperlit-container');
  if (base) {
    const rect = base.getBoundingClientRect();
    cachedBaseWidthPx = rect.width;  // width is NOT affected by translateX

    // Use getComputedStyle for right — getBoundingClientRect().right is
    // displaced by CSS transform transitions and returns wrong values mid-animation.
    // getComputedStyle().right returns the CSS layout value, unaffected by transform.
    const computedRight = parseFloat(getComputedStyle(base).right);
    cachedBaseRightPx = (!isNaN(computedRight) && computedRight >= 0)
      ? computedRight
      : (window.innerWidth - rect.right);
  } else {
    cachedBaseWidthPx = window.innerWidth * 0.6;
    cachedBaseRightPx = 12;
  }

  return { baseWidthPx: cachedBaseWidthPx, baseRightPx: cachedBaseRightPx };
}

/**
 * Calculate pixel-based cascade position for a given depth.
 *
 * Width resets every LEVELS_PER_FLIP levels — each group starts at 98% of
 * base and shrinks to 98^5 of base, then the next group resets to 98% again
 * but from the opposite side:
 *   - Even groups (0, 2, 4…): right edges aligned, gap grows on LEFT
 *   - Odd groups  (1, 3, 5…): left edges aligned, gap grows on RIGHT
 *
 * @param {number} depth
 * @returns {{ widthPx: number, rightPx: number }}
 */
function calculateCascadePosition(depth: any) {
  const { baseWidthPx, baseRightPx } = getBaseContainerMetrics();

  const group = Math.floor((depth - 1) / LEVELS_PER_FLIP);
  const localDepth = ((depth - 1) % LEVELS_PER_FLIP) + 1;
  const widthPx = baseWidthPx * Math.pow(SHRINK_FACTOR, localDepth);

  let rightPx: any;
  if (group % 2 === 0) {
    // Even group: right edge aligned with base, gap on LEFT
    rightPx = baseRightPx;
  } else {
    // Odd group: left edge aligned with base, gap on RIGHT
    rightPx = baseRightPx + baseWidthPx - widthPx;
  }

  return { widthPx, rightPx, group };
}

// ============================================================================
// STACK ACCESSORS
// ============================================================================

export function getDepth() {
  return layers.length;
}

// ── Which book does an open stack belong to, and where was it opened? ──
// A history entry's stack is stamped with its owner (`containerStackBookId`)
// so a close can tell "this entry is mine — step back off it" from "this entry
// belongs to some other book — close in place, don't teleport".
//
// On a READER page the owner is the `book` global, as it always was. On the
// hero pages (home, /j, /a, /u) that global is stale by design — it names
// whatever was read at boot, not the feed or AI answer mounted in the slot —
// so every hero container was stamped with a book that was not on screen,
// every close therefore read as "not mine" and closed IN PLACE, and each
// open+close left a spare history entry behind. There the owner is the
// occupant of the feed slot: the rendered `.main-content`.
export function isReaderPage(): boolean {
  return document.body?.getAttribute('data-page') === 'reader';
}

/** The id a NEW stack entry is stamped with (see above). */
export function stackOwnerBookId(): string | null {
  if (isReaderPage()) return book;
  return document.querySelector('.main-content')?.id || book || null;
}

/**
 * The id a close / back-forward step compares an entry's stamp against: the
 * book actually rendered. Readers keep their historical selector; hero pages
 * mount feeds and answers as `<div class="main-content">`, not `<main>`.
 */
export function renderedStackBookId(): string | null {
  const el = isReaderPage()
    ? document.querySelector('main.main-content')
    : document.querySelector('.main-content');
  return el?.id || null;
}

// The pathname the currently OPEN stack was first opened on. A hero URL names
// no book, so this is the only way a popstate can tell "Back off my own
// container entry, on the page I am still on" from a move to another page of
// the same structure (/j/x → /j/y).
let stackOriginPath: string | null = null;

// The pathname a container-stack RESTORE (restoreContainerStack) began on. A restore is async
// (sub-book loads, a 300ms wait per stacked layer) and every layer it opens writes the stack into
// the CURRENT history entry via replaceState. Under a rapid back/forward burst the browser moves
// to another entry mid-restore — the cross-book hypercite tour's back(book B, container open) →
// forward(book A) — and the still-running book-B restore then stamped book B's containerStack +
// `?cs=1` onto book A's entry. Back/forward then reopened a book-B container over whatever was
// rendered, and the desync left `#ref-overlay` blocking every click. The book is the first path
// segment (`/based/…` stays `based`), so a cross-book move is what reads as stale.
let restoreOriginPath: string | null = null;
const firstPathSegment = (p: string): string => p.split('/').filter(Boolean)[0] || '';

/** Open a restore scope; call the returned function (in a finally) to close it. */
export function beginStackRestore(): () => void {
  const prev = restoreOriginPath;
  restoreOriginPath = window.location.pathname;
  return () => { restoreOriginPath = prev; };
}

/** True when a restore is in progress but the URL has since moved to a different book. */
export function isStackRestoreStale(): boolean {
  return restoreOriginPath !== null
    && firstPathSegment(window.location.pathname) !== firstPathSegment(restoreOriginPath);
}
export function getStackOriginPath(): string | null {
  return layers.length > 0 ? stackOriginPath : null;
}

export function getTopLayer() {
  return layers.length > 0 ? layers[layers.length - 1] : null;
}

export function getLayerBelow() {
  return layers.length >= 2 ? layers[layers.length - 2] : null;
}

export function isEmpty() {
  return layers.length === 0;
}

export function isStacked() {
  return layers.length > 1;
}

/**
 * Get the container element for the current (top) layer.
 * Falls back to the base #hyperlit-container if stack is empty.
 *
 * Self-heal: a state-DOM desync (the zombie class closeHyperlitContainer's
 * safety sweep documents) can leave layer entries whose container is DETACHED.
 * Returning one silently redirects every consumer — postOpen mounts sub-books
 * into invisible DOM ("annotation editor missing" on an otherwise-fine
 * container), edit toggles no-op, etc. Drop disconnected entries instead.
 */
export function getCurrentContainer() {
  while (layers.length > 0) {
    const top = layers[layers.length - 1];
    if (top.container && top.container.isConnected) return top.container;
    layers.pop();
    log.error(
      `[stack] getCurrentContainer: dropped stale layer with a detached container (depth now ${layers.length}) — state-DOM desync self-heal`,
      '/hyperlitContainer/stack.ts'
    );
  }
  return document.getElementById('hyperlit-container');
}

/**
 * Get the scroller element for the current (top) layer.
 */
export function getCurrentScroller() {
  const container = getCurrentContainer();
  return container?.querySelector('.scroller') ?? null;
}

// ============================================================================
// STACK MUTATIONS
// ============================================================================

export function pushLayer(layerData: any) {
  layers.push(layerData);
  verbose.nav(`📚 Stack push → depth ${layers.length}`, 'hyperlitContainer/stack.ts');
}

export function popLayer() {
  const popped = layers.pop();
  verbose.nav(`📚 Stack pop → depth ${layers.length}`, 'hyperlitContainer/stack.ts');
  return popped;
}

export function clear() {
  // Clear stale pointer-events from stack operations
  const base = document.getElementById('hyperlit-container');
  if (base) base.style.pointerEvents = '';

  // Drop ref-overlay's active class — the closeContainer path that normally
  // removes it can race with rapid back/forward, leaving the overlay active
  // while no container is open. That blocks clicks on logo/toc buttons.
  const refOverlay = document.getElementById('ref-overlay');
  if (refOverlay) refOverlay.classList.remove('active');

  layers.length = 0;
  stackOriginPath = null;
  cachedBaseWidthPx = null;
  cachedBaseRightPx = null;
  verbose.nav('📚 Stack cleared', 'hyperlitContainer/stack.ts');
}

// ============================================================================
// DYNAMIC DOM CREATION
// ============================================================================

/**
 * Create overlay + container DOM elements for a stacked layer.
 *
 * @param {number} depth - The depth index (1-based for dynamic layers)
 * @returns {{ container: HTMLElement, overlay: HTMLElement, scroller: HTMLElement }}
 */
export function createStackedContainerDOM(depth: any) {
  // --- Overlay ---
  const overlay = document.createElement('div');
  overlay.className = 'hyperlit-overlay-stacked';
  overlay.setAttribute('data-layer', depth);
  // Interleaved z-index: overlays sit between containers
  // Layer 1 overlay: 1003 (between base container 1002 and stacked container 1004)
  overlay.style.zIndex = String(1001 + (depth * 2));
  // First 2 overlays dim noticeably; deeper ones stay subtle
  // so page edges remain visible without compounding darkness
  const opacity = depth <= 2 ? 0.15 : 0.06;
  overlay.style.backgroundColor = `rgba(0, 0, 0, ${opacity})`;

  // --- Container ---
  const container = document.createElement('div');
  container.className = 'hyperlit-container-stacked';
  container.setAttribute('data-layer', depth);
  // Interleaved z-index: containers sit above their preceding overlay
  // Layer 1 container: 1004 (above overlay 1003)
  container.style.zIndex = String(1002 + (depth * 2));

  // Pixel-based cascade: each level is 2% narrower, gap side alternates
  const { widthPx, rightPx, group } = calculateCascadePosition(depth);
  container.style.width = `${widthPx}px`;
  container.style.right = `${rightPx}px`;
  // Shadow on the gap side: even groups gap left, odd groups gap right
  const shadowX = group % 2 === 0 ? -4 : 4;
  container.style.boxShadow = `${shadowX}px 0 12px rgba(0, 0, 0, 0.3)`;

  // Build inner structure matching #hyperlit-container
  container.innerHTML = `
    <div class="mask-top"></div>
    <div class="scroller"></div>
    <div class="mask-bottom"></div>
    <div class="resize-edge resize-left" title="Resize width"></div>
  `;

  const scroller = container.querySelector('.scroller');

  // Set initial max-height same as base container logic
  container.style.maxHeight = `${getPanelMaxHeight()}px`;

  // Append to body
  document.body.appendChild(overlay);
  document.body.appendChild(container);

  return { container, overlay, scroller };
}

/**
 * Remove dynamic DOM elements for a stacked layer.
 */
export function removeStackedContainerDOM(container: any, overlay: any) {
  container?.remove();
  overlay?.remove();
}

/**
 * Forensic snapshot of the live layers array for desync diagnostics.
 * Reports, per layer: depth, isDynamic, and whether the tracked container/
 * overlay DOM refs are still connected to the document. A layer whose refs
 * are disconnected while same-class nodes exist in the DOM is the signature
 * of the state↔DOM desync behind closeHyperlitContainer's safety sweep.
 */
export function dumpLayersForDiagnostics() {
  return layers.map((l: any) => ({
    depth: l.depth,
    isDynamic: !!l.isDynamic,
    containerConnected: !!l.container?.isConnected,
    overlayConnected: !!l.overlay?.isConnected,
    containerLayerAttr: l.container?.getAttribute?.('data-layer') ?? null,
  }));
}

// ============================================================================
// PROPORTIONAL RESIZE
// ============================================================================

/**
 * Resize all containers (base + every stacked layer) from a new base width.
 * Called by drag.js when the user resizes any container in the stack.
 *
 * @param {number} newBaseWidthPx - The new width for #hyperlit-container
 */
export function resizeAllLayers(newBaseWidthPx: any) {
  const base = document.getElementById('hyperlit-container');
  if (!base) return;

  // Update base container width
  base.style.setProperty('width', `${newBaseWidthPx}px`, 'important');

  // Update cached value so subsequent stack operations use the new width
  cachedBaseWidthPx = newBaseWidthPx;

  // Read current base right offset (doesn't change during resize)
  const baseRightPx = cachedBaseRightPx ?? (parseFloat(getComputedStyle(base).right) || 0);
  cachedBaseRightPx = baseRightPx;

  // Recalculate every stacked layer
  for (const layer of layers) {
    if (!layer.isDynamic || !layer.container) continue;

    const depth = layer.depth;
    const group = Math.floor((depth - 1) / LEVELS_PER_FLIP);
    const localDepth = ((depth - 1) % LEVELS_PER_FLIP) + 1;
    const widthPx = newBaseWidthPx * Math.pow(SHRINK_FACTOR, localDepth);

    let rightPx: any;
    if (group % 2 === 0) {
      rightPx = baseRightPx;
    } else {
      rightPx = baseRightPx + newBaseWidthPx - widthPx;
    }

    layer.container.style.setProperty('width', `${widthPx}px`, 'important');
    layer.container.style.setProperty('right', `${rightPx}px`, 'important');
  }
}

/**
 * Get depth info needed to reverse-derive base width from a stacked container's width.
 */
(window as any).resizeAllLayers = resizeAllLayers;
(window as any).getStackDepthInfo = (depth: any) => ({
  localDepth: ((depth - 1) % LEVELS_PER_FLIP) + 1,
  shrinkFactor: SHRINK_FACTOR
});

// ============================================================================
// STACK SERIALIZATION
// ============================================================================

/**
 * Serialize the stack to a plain array suitable for history.state.
 * Only stores metadata needed to rebuild layers — no DOM references.
 */
export function serializeStack() {
  if (layers.length === 0) return null;
  return layers.map((layer: any) => ({
    depth: layer.depth,
    contentMetadata: layer.contentMetadata || null,
    savedUrl: layer.savedUrl || null,
    savedEditMode: layer.savedEditMode ?? false,
  }));
}

/**
 * Write the current stack state into history.state.
 * Also updates the URL with a ?cs=<depth> param so refresh/back-nav
 * know containers are open even if the URL path didn't change.
 * Called after every push/pop.
 *
 * @param {Object} [opts]
 * @param {boolean} [opts.pushHistoryEntry=false] - When true, calls
 *   `history.pushState` to create a NEW history entry for this state
 *   change. Used by fresh container opens so back-button unwinds one
 *   level at a time and the "book with nothing open" entry is preserved.
 *   Default `false` keeps the legacy `replaceState` behaviour for stack
 *   mutations that *aren't* a fresh open (pop, restore-from-state,
 *   mutate-in-place).
 */
export function syncStackToHistoryState({ pushHistoryEntry = false, urlOverride = null }: any = {}) {
  const serialized = serializeStack();
  const depth = serialized?.length ?? 0;

  // A restore that the browser has walked away from must not write into the entry it now sits
  // on — see beginStackRestore. The DOM it built is torn down by the popstate reconcile.
  if (isStackRestoreStale()) {
    verbose.nav(`📚 Stack history write SKIPPED — restore began on ${restoreOriginPath}, URL is now ${window.location.pathname}`, 'hyperlitContainer/stack.ts');
    return;
  }

  // Build the URL we'll write to the (new or current) history entry.
  // When `urlOverride` is supplied, the caller has already computed the
  // target URL (e.g. the cascade path for a fresh container open). Use it
  // as the base — this lets us PUSH the new entry with the new URL in a
  // single step, without first replacing the *previous* entry's URL
  // (which would destroy the "book with nothing open" identity).
  const baseHref = urlOverride
    ? new URL(urlOverride, window.location.origin)
    : new URL(window.location.href);
  if (depth > 0) {
    baseHref.searchParams.set('cs', String(depth));
  } else {
    baseHref.searchParams.delete('cs');
  }
  const newUrl = baseHref.pathname + baseHref.search + baseHref.hash;

  if (depth === 0) stackOriginPath = null;
  else if (stackOriginPath === null) stackOriginPath = baseHref.pathname;

  const newState = {
    ...history.state,
    containerStack: serialized,
    containerStackBookId: depth > 0 ? stackOwnerBookId() : null,
    // Keep legacy field for backward compat
    hyperlitContainer: serialized && serialized.length > 0
      ? serialized[serialized.length - 1]!.contentMetadata
      : null,
  };

  // Embedded readers never PUSH: the entry would land in the host page's joint history, so the
  // host's Back button would walk through our container states instead of leaving the page — and
  // the matching back() on close would step one of the host's frames. replaceState still records
  // the state, so restoration and the book-identity checks are unaffected.
  if (pushHistoryEntry && !isEmbeddedReader()) {
    history.pushState(newState, '', newUrl);
    verbose.nav(`📚 Stack PUSHED to new history entry (${depth} layers), URL: ${newUrl}`, 'hyperlitContainer/stack.ts');
  } else {
    history.replaceState(newState, '', newUrl);
  }
}

// ============================================================================
// SAVE-AND-POP (mirrors saveAndCloseHyperlitContainer for stacked layers)
// ============================================================================

/**
 * Close the topmost stacked layer with proper save semantics.
 * Mirrors saveAndCloseHyperlitContainer(): shows progress overlay, flushes
 * input debounce + save queue, saves preview_nodes, then pops the layer.
 *
 * In read mode, skips the save and pops immediately.
 */
export async function saveAndPopTopLayer() {
  if (isPopPending) {
    return;
  }
  isPopPending = true;

  try {
    const { getHyperlitEditMode }: any = await import('./core.js');

    if (!getHyperlitEditMode()) {
      // Read mode — just pop, no save needed
      return popTopLayer();
    }

    // Show progress overlay (same as saveAndCloseHyperlitContainer)
    const { ProgressOverlayConductor }: any = await import('../SPA/navigation/ProgressOverlayConductor.js');
    ProgressOverlayConductor.showSPATransition(50, 'Saving your changes...', true);

    try {
      // prepareContainerClose equivalent: flush + save preview_nodes
      await flushPendingEdits();

      // Save preview_nodes for active sub-books (same as prepareContainerClose)
      const { savePreviewNodes }: any = await import('./core.js');
      await savePreviewNodes();

      ProgressOverlayConductor.updateProgress(100, 'Save complete');
      await new Promise((resolve: any) => setTimeout(resolve, 150));
      await ProgressOverlayConductor.hide();

      // Now pop the layer (saves already flushed — popTopLayer's internal flush is a no-op)
      await popTopLayer();
    } catch (error) {
      log.error('Error during save-and-pop', 'hyperlitContainer/stack.ts', error as any);
      await ProgressOverlayConductor.hide();
      await popTopLayer(); // still try to pop even if save failed
    }
  } finally {
    isPopPending = false;
  }
}

// ============================================================================
// POP TOP LAYER (full lifecycle)
// ============================================================================

let popQueue = Promise.resolve();

/**
 * Close and clean up only the topmost stacked layer.
 * Restores the layer beneath it.
 * Queued so concurrent calls never overlap.
 */
export async function popTopLayer() {
  popQueue = popQueue.then(() => _popTopLayerImpl());
  return popQueue;
}

async function _popTopLayerImpl() {
  const top = getTopLayer();
  if (!top) return;

  verbose.nav(`📚 Popping layer ${top.depth}...`, 'hyperlitContainer/stack.ts');

  // Set flag FIRST to prevent handleSelection() from firing during flush
  isPopping = true;

  // Only run the save path when actually in edit mode. A plain read-mode close
  // has no pending user changes and must NOT flush/save (mirrors the read-mode
  // early-returns in prepareContainerClose() and saveAndPopTopLayer()). Running
  // the save path in reader mode wrote sub-book preview_nodes to IndexedDB on
  // every highlight/hypercite close — a save the user never triggered.
  // Lazy import of ./core.js (not static) to avoid the core↔stack TDZ cycle.
  const { getHyperlitEditMode }: any = await import('./core.js');
  const inEditMode = getHyperlitEditMode();

  try {

  // Flush pending saves BEFORE clearing selection (edit mode only).
  // The debounced input handler uses window.getSelection() to locate the
  // target node — clearing ranges first makes the flush silently skip the save.
  if (inEditMode) {
    await flushPendingEdits();
  }

  // NOW safe to clear selection (saves already captured)
  try {
    window.getSelection()?.removeAllRanges();
  } catch (_) {}
  const btns = document.getElementById('hyperlight-buttons');
  if (btns) btns.style.display = 'none';

  // 1. Detach noteListeners FIRST while DOM is still intact (flushes pending saves) — lazy import
  const { detachNoteListeners }: any = await import('./noteListener.js');
  detachNoteListeners();

  // 2. Flush saves + cleanup on current layer (skip editor restore — layer below handles it)
  const { cleanupContainerListeners }: any = await import('./containerListeners');
  await cleanupContainerListeners({ stackPop: true });

  // 2.5 Save preview_nodes for active sub-books BEFORE destroying them (edit mode only)
  if (inEditMode) {
    const { savePreviewNodes }: any = await import('./core.js');
    await savePreviewNodes();
  }

  // 3. Destroy ONLY the sub-books that live inside the layer being popped.
  // Previously this called `destroyAllSubBooks` which wiped every sub-book —
  // including ones mounted in the layer BELOW that's about to become the
  // visible top again. With the new pop-not-rebuild flow, no later step
  // re-mounts those, so the underlying layer would render as an empty
  // shell. Scoping the destroy to the popped layer's container keeps the
  // layer-below's DOM intact.
  // Read the shared Map from the zero-import leaf (TDZ-proof); only pull destroySubBook
  // from the heavy module. Importing subBookLoaders via subBookLoader.js's re-export
  // while that module is mid circular-import was throwing "Cannot access 'subBookLoaders'
  // before initialization", which made this fast-path pop fall back to full close+restore
  // (the source of the on-close scroll jump).
  const { subBookLoaders }: any = await import('./subBookState.js');
  const idsInTopLayer = [];
  for (const [id, entry] of subBookLoaders) {
    if (top.container && entry.containerDiv && top.container.contains(entry.containerDiv)) {
      idsInTopLayer.push(id);
    }
  }
  for (const id of idsInTopLayer) destroySubBook(id);

  // 4. Remove DOM elements for dynamic layers
  if (top.isDynamic) {
    // Desync probe: a pop whose tracked refs are already detached removes
    // NOTHING from the live DOM — any same-class node still on the page is
    // an untracked zombie that closeHyperlitContainer's safety sweep will
    // have to reap. Log it here so the creation side of the desync is
    // attributable (which depth, which pop) rather than only the symptom.
    if (top.container && !top.container.isConnected) {
      log.error(`[popTopLayer] desync probe: popping layer depth=${top.depth} whose tracked container is DISCONNECTED (live stacked nodes in DOM: ${document.querySelectorAll('.hyperlit-container-stacked').length})`, 'hyperlitContainer/stack.ts');
    }
    removeStackedContainerDOM(top.container, top.overlay);
  }

  // 5. Pop from stack
  popLayer();

  // 6. If stack is now empty, do full close
  if (isEmpty()) {
    try {
      // Restore module state before full close
      const { restoreModuleState }: any = await import('./containerState');
      restoreModuleState(top.savedModuleState);
      restoreSubBookState(top.savedSubBookState);
    } catch (err) {
      log.error('Error restoring state during close (non-fatal)', 'hyperlitContainer/stack.ts', err as any);
    }

    // Full close sequence — always reached even if restore above threw
    const { closeHyperlitContainer }: any = await import('./core.js');
    await closeHyperlitContainer();
    return;
  }

  // 7. Restore the layer below (now the new top)
  const newTop = getTopLayer();
  if (!newTop) return;

  // Restore module state + sub-book state (always needed, even during bulk close)
  const { restoreModuleState }: any = await import('./containerState');
  restoreModuleState(newTop.savedModuleState);
  restoreSubBookState(newTop.savedSubBookState);

  // Reset saved state — this layer is now active, not paused.
  // pushStackedLayer uses savedModuleState === null to detect the active layer.
  newTop.savedModuleState = null;
  newTop.savedSubBookState = null;

  // Delay re-enabling pointer events by one frame to flush queued click events.
  // Without this, rapid overlay clicks pass through to the restored container content
  // (because the stacked overlay is gone), triggering handleMarkClick → pushStackedLayer.
  requestAnimationFrame(() => {
    if (newTop.container) newTop.container.style.pointerEvents = '';
  });

  // Apply the current global edit mode to the restored layer's DOM.
  // Skip during bulk close (closeHyperlitContainer unwinds the stack —
  // no need for heavyweight observer/toolbar work on each intermediate layer).
  const { isContainerClosing }: any = await import('./core.js');
  const closingNow = isContainerClosing();
  if (!closingNow) {
    // Dynamic: stack↔editMode↔core is an irreducible intra-orchestrator triangle — one edge stays
    // deferred. This is a lazy edge (not masking a cross-layer cycle), so the cycle scan stays clean.
    const { applyCurrentEditModeToLayer }: any = await import('./editMode');
    await applyCurrentEditModeToLayer();
  }

  // Restore URL from the now-visible layer's saved state
  // Skip when closeHyperlitContainer is bulk-unwinding — it handles URL cleanup itself
  try {
    if (!closingNow) {
      if (newTop.savedUrl) {
        history.replaceState(history.state, '', newTop.savedUrl);
      }
      // Sync stack to history.state after pop
      syncStackToHistoryState();
    }
  } catch (err) {
    log.error('URL restore on pop failed (non-fatal)', 'hyperlitContainer/stack.ts', err as any);
    syncStackToHistoryState(); // fallback: sync anyway if import failed
  }

  } finally {
    isPopping = false;
  }
}
