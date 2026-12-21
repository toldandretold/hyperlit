/**
 * wheelScrollForwarder — make the mouse wheel scroll the home / user / reader page from the
 * "dead zones" outside the centered content column.
 *
 * The only scrollable element on these pages is the content wrapper
 * (`.home-content-wrapper` / `.user-content-wrapper` / `.reader-content-wrapper`), which on
 * desktop is a narrow centered column (`max-width: var(--content-width, 38ch); margin: 0 auto`).
 * Two regions therefore have no scroll target under the pointer:
 *   1. The `position:fixed` `.fixed-header` (its containing block is the viewport, so a wheel
 *      over it targets the root scroller — `html`/`body`, which are `overflow:hidden`). It must
 *      stay fixed for the homepage hero's transform-docking animation, so this can't be a CSS fix.
 *      (Home / user only — the reader has no `.fixed-header`.)
 *   2. The viewport margins beside the column, which belong to `#app-container` (no overflow).
 *      On the reader these are the `.spacer`s flanking the centered `.reader-content-wrapper`.
 * Touch is NOT covered by this file and does not need to be: under `@media (pointer: coarse)`
 * layout.css makes the wrapper full-width (the column is made with padding instead), so a finger
 * anywhere on the page is over the scroller. Do not "fix" touch here with a touchmove forwarder —
 * that would lose native momentum. (The old note here said touch was fine "because at ≤400px
 * `--content-width` becomes 100%" — true for phones, false for tablets: an iPad got the narrow
 * column and dead side margins, and the fixed header card was clipped by the scroller on iPadOS.)
 *
 * Fix: a single document capture-phase `wheel` listener. When the pointer is in a dead zone
 * (over `.fixed-header`, or NOT over the scrollable reading content), forward the delta to the
 * wrapper and preventDefault. Over the reading content itself (anywhere inside a wrapper —
 * `CONTENT_SEL` matches the whole `.reader-content-wrapper`) it does nothing, so native scroll
 * (momentum / overscroll) is preserved there. Forwarding `scrollTop` fires a `scroll` event, so
 * the homepage hero's own scroll handler still drives its docking/parallax/copy-fade.
 *
 * Listener-bearing component → registered via ButtonRegistry (components/utilities/
 * registerComponents.ts) for pages ['home','user','reader'], NOT a @vite side-effect or a top-level
 * global singleton. It listens on `document`, so one session instance survives SPA navigation;
 * init just no-ops if already created.
 */

let wheelHandler: ((e: WheelEvent) => void) | null = null;

const WRAPPER_SEL = '.home-content-wrapper, .user-content-wrapper, .reader-content-wrapper';
// scrollable reading content — native scroll already works here, leave it alone
const CONTENT_SEL =
  '.home-content-wrapper .main-content, .user-content-wrapper .main-content, .welcome-copy, .reader-content-wrapper';
// overlays that are their own scrollers but sit outside the content wrapper, so the
// dead-zone rule below would forward their wheel to the page — exempt them explicitly:
// the search-results dropdowns (by CLASS — home's and every journal's searchBox
// instance has its own id, inside .fixed-header), the newbook/import form, the glass
// panels (TOC / user auth / source), each of which scrolls via its own inner .scroller,
// the citation-mode results panel (sibling of #edit-toolbar, scrolls its own result list
// via overflow-y:auto), the shelf-preview overlay (appended to document.body), the
// money overlay (any-page account panel, scrolls its .money-panel-body), the shelf
// picker menu (body-mounted, capped + scrolling since a long shelf list ran off the
// bottom), the integrity report modal, the import
// queue panel and the vibe gallery (its .vibe-gallery-content scrolls inside the
// settings panel). Without these the capture-phase handler steals the wheel from the
// panel and scrolls the page behind it. ⚠️ ANY new self-scrolling thing outside the
// content wrapper MUST be added here — DROPDOWNS AND MENUS COUNT, not just big panels;
// a `closest()` match on an ancestor is enough, so listing the outer overlay covers an
// inner scroller. The mega-reader's in-frame connections rail (#mega-rail) scrolls its
// cards independently of the text, like /q/. See CLAUDE.md §"Overlay surfaces" check 5.
const SCROLLABLE_OVERLAY_SEL =
  '.search-results, #newbook-container, #toc-container, #user-container, #openbook-container, #source-container, #archive-container, #citation-toolbar-results, .shelf-preview-overlay, #money-overlay, #stats-overlay, #data-sovereignty-overlay, #api-tokens-overlay, #notifications-overlay, #user-page-edit-panel, #shelf-picker-dropdown, .library-filter-dropdown, .integrity-overlay, .import-queue-panel, .vibe-gallery, .add-to-shelf-menu, #figure-viewer-overlay, .code-expand-sheet, .code-lang-menu, .lava-adjuster, #mega-rail';

export function initWheelScrollForwarder(): void {
  if (wheelHandler) return; // document-delegated singleton — create once
  wheelHandler = (e: WheelEvent) => {
    // this class deliberately locks wrapper scroll (containers.css) — don't fight it
    if (document.body.classList.contains('hyperlit-container-open')) return;
    const wrapper = document.querySelector<HTMLElement>(WRAPPER_SEL);
    if (!wrapper) return;
    // Paginated reading mode: the wrapper is overflow:hidden and a scrollTop
    // write would corrupt the page geometry. Don't forward — pageNav's own
    // wheel handler (components/pageNav) turns pages instead, dead zones included.
    if (wrapper.classList.contains('paginated-active')) return;
    const target = e.target instanceof Element ? e.target : null;
    // scrollable overlay inside the fixed header (search results) → let it scroll natively
    if (target && target.closest(SCROLLABLE_OVERLAY_SEL)) return;
    // the search-box textarea (home + journal pages) scrolls internally once
    // its auto-grow hits max-height — exempt it ONLY while it actually
    // overflows, so a wheel over a short query still forwards to the page
    // instead of dying on the field
    if (target) {
      const searchField = target.closest<HTMLElement>('textarea.search-input');
      if (searchField && searchField.scrollHeight > searchField.clientHeight) return;
    }
    // over the reading content (and not the fixed card): let native scroll run
    if (target && target.closest(CONTENT_SEL) && !target.closest('.fixed-header')) return;
    // dead zone (fixed header or side margins) → forward the wheel to the scroller
    const delta = e.deltaMode === 1 ? e.deltaY * 16 : e.deltaY; // line-mode → ~px
    if (delta === 0) return; // ignore pure-horizontal wheels
    wrapper.scrollTop += delta;
    e.preventDefault();
  };
  document.addEventListener('wheel', wheelHandler, { capture: true, passive: false });
}

export function destroyWheelScrollForwarder(): void {
  if (wheelHandler) document.removeEventListener('wheel', wheelHandler, true);
  wheelHandler = null;
}
