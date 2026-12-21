/**
 * selectionAutoScroll — stop drag-select from racing because of scroll-padding-top.
 *
 * Root cause (measured, not guessed): `.reader-content-wrapper` carries
 * `scroll-padding-top: 192px` (needed for fragment-nav alignment — keep in sync with
 * headerOffset=192 in scrolling). The browser treats that top scroll-padding band as the
 * scrollport's out-of-bounds zone for every native scroll-into-view. For DRAG-SELECT that
 * means the native text-selection auto-scroll scrolls UP whenever the pointer sits anywhere
 * in the top ~192px of the scrollport, with velocity proportional to how deep into the band
 * the pointer is. Verified empirically: |Δ per tick| === scrollPaddingTop − pointerY
 * (e.g. 192 − 95 = 97; 192 − 170 = 22). Fires even on a sideways drag.
 *
 * Fix: zero scroll-padding-top on the wrapper via an inline override while a selection drag
 * is active (pointerdown → pointerup), and restore it afterwards so fragment navigation keeps
 * its 192px alignment. Our own JS navigation (scrollElementWithConsistentMethod) does manual
 * scrollTop math and never reads the CSS padding, so it is unaffected either way.
 *
 * TYPING is NOT handled here any more. The same band made the UA's caret reveal jump the page
 * while typing; this module used to zero the padding for 250ms after each KEYDOWN, which missed
 * every input with no keydown (paste, IME commit, dictation, spellcheck replacement) and every
 * toolbar `.focus()` — so the page still jumped. Edit mode is now a CSS STATE rule in
 * layout.css (`.reader-content-wrapper:has(.main-content[contenteditable="true"])`) that sets
 * the padding to what is genuinely hidden (clip insets + edit toolbar) for the whole session.
 *
 * Listener-bearing component → registered via ButtonRegistry (components/utilities/
 * registerComponents.ts), NOT a @vite side-effect or a top-level global singleton. It listens
 * on `document`, so one session instance survives SPA navigation; init just clears stale state.
 */

let initialized = false;
let overriddenEl: HTMLElement | null = null;
let dragActive = false;

function readerWrapperFrom(target: any): HTMLElement | null {
  if (!target || typeof target.closest !== 'function') return null;
  return target.closest('.reader-content-wrapper');
}

function applyOverride(wrapper: HTMLElement): void {
  wrapper.style.scrollPaddingTop = '0px';
  overriddenEl = wrapper;
}

/** Restore the stylesheet padding once the drag is over. */
function restoreIfIdle(): void {
  if (dragActive) return;
  if (overriddenEl) {
    overriddenEl.style.scrollPaddingTop = ''; // revert to the stylesheet value (192px, or the edit-mode rule)
    overriddenEl = null;
  }
}

function onPointerDown(e: PointerEvent): void {
  // Primary button / primary pointer only (ignore right-click, middle-click).
  if (e.button !== 0) return;
  const wrapper = readerWrapperFrom(e.target);
  if (!wrapper) return;
  // Collapse the native selection auto-scroll's oversized top trigger band for the duration
  // of this drag.
  dragActive = true;
  applyOverride(wrapper);
}

function onPointerEnd(): void {
  dragActive = false;
  restoreIfIdle();
}

function onWindowBlur(): void {
  // Safety net: a lost pointerup (pointer left the window) must not leave the padding zeroed
  // indefinitely.
  dragActive = false;
  restoreIfIdle();
}

/**
 * Is a text-selection drag currently active inside the reader? True between a primary-button
 * `pointerdown` in `.reader-content-wrapper` and the matching `pointerup`/cancel. Reused by the
 * chunk-windowing logic so it never removes a chunk out from under a live cross-chunk selection.
 */
export function isSelectionDragActive(): boolean {
  return dragActive;
}

export function initSelectionAutoScroll(): void {
  // ButtonRegistry re-runs init on every reader entry. The document-level listeners survive
  // SPA navigation, so attach them once and just clear any stale override on re-entry.
  dragActive = false;
  restoreIfIdle();
  if (initialized) return;
  document.addEventListener('pointerdown', onPointerDown, true);
  document.addEventListener('pointerup', onPointerEnd, true);
  document.addEventListener('pointercancel', onPointerEnd, true);
  window.addEventListener('blur', onWindowBlur);
  initialized = true;
}

export function destroySelectionAutoScroll(): void {
  // Keep the page-agnostic document listeners alive across SPA nav (inert outside the reader
  // wrapper); just clear any stale override so the next reader entry starts clean.
  dragActive = false;
  restoreIfIdle();
}
