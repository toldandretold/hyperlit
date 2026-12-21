/**
 * caretVisibility — the ONE answer to "is the caret visible, and if not, scroll it just enough".
 *
 * Rule (user's, and the only correct one): if the caret is visible, NOTHING moves. Only when it
 * sits outside the genuinely visible band of the reader is the wrapper scrolled — and only by the
 * overshoot, never re-centred.
 *
 * The visible band of `.reader-content-wrapper` is narrower than its box:
 *   - top:    the 15px clip-path inset, and never above the visual viewport's top;
 *   - bottom: the 40px clip-path inset, the edit toolbar's top when it is showing (on a phone it is
 *             pinned ON the keyboard, overlaying the wrapper's foot), and never below the visual
 *             viewport's bottom (`getVisibleBottom` — the keyboard / browser chrome edge).
 *
 * There used to be three copies of this, each with its own wrong idea of the band: the Enter
 * path's helper ignored the toolbar and the keyboard (60px margin, caret slid under the toolbar),
 * KeyboardManager's ran only on keyboard open/close (nothing followed the caret while typing), and
 * chunkManager/the heading path measured against `window`, which is not the scroller. All three
 * also used a PARENT ELEMENT's rect when the collapsed caret had none — for a caret whose
 * container is a chunk or `.main-content`, that is a rect thousands of pixels tall and a huge
 * bogus scroll. Here an empty caret rect is resolved to one LINE at the caret's position.
 *
 * Imports only the zero-import viewportMetrics leaf, so any editor module can use it without
 * risking a circular-import TDZ.
 */
import { getVisibleBottom } from '../utilities/viewportMetrics';

/** clip-path: inset(15px 0 40px 0) on the reader wrapper (layout.css). */
export const WRAPPER_CLIP_TOP = 15;
export const WRAPPER_CLIP_BOTTOM = 40;
/** Breathing room kept between the caret and the band's edges once we DO scroll. */
export const CARET_MARGIN = 12;

export interface VerticalSpan {
  top: number;
  bottom: number;
}

const WRAPPER_SELECTOR = '.reader-content-wrapper';

function readerWrapperFor(node: Node | null): HTMLElement | null {
  const el = node && (node.nodeType === Node.ELEMENT_NODE ? (node as Element) : node.parentElement);
  return (el?.closest(WRAPPER_SELECTOR) as HTMLElement | null) ?? null;
}

/** Top edge of the edit toolbar when it is actually showing over the page, else null. */
function visibleToolbarTop(): number | null {
  const toolbar = document.getElementById('edit-toolbar');
  if (!toolbar || !toolbar.classList.contains('visible')) return null;
  if (toolbar.classList.contains('perimeter-hidden')) return null;
  const r = toolbar.getBoundingClientRect();
  if (r.height <= 0) return null;
  return r.top;
}

/** The part of the wrapper a reader can actually see (viewport coordinates). */
export function getVisibleBand(wrapper: HTMLElement): VerticalSpan {
  const wr = wrapper.getBoundingClientRect();
  const vv = window.visualViewport ?? null;
  const top = Math.max(wr.top + WRAPPER_CLIP_TOP, vv ? vv.offsetTop : -Infinity);
  let bottom = Math.min(wr.bottom - WRAPPER_CLIP_BOTTOM, getVisibleBottom(vv));
  const toolbarTop = visibleToolbarTop();
  if (toolbarTop !== null) bottom = Math.min(bottom, toolbarTop);
  return { top, bottom };
}

function lineHeightOf(el: Element): number {
  const cs = getComputedStyle(el);
  const lh = parseFloat(cs.lineHeight);
  if (lh > 0) return lh;
  const fs = parseFloat(cs.fontSize);
  return fs > 0 ? fs * 1.5 : 24;
}

/**
 * The caret's vertical extent. A collapsed range in an empty line (`<p><br></p>`, the start of an
 * element) often has no rect at all; then the element AT the caret position is used, but only ONE
 * LINE of it from its top — never the whole element, which for a chunk is the whole chunk.
 */
export function getCaretSpan(range: Range): VerticalSpan | null {
  const rects = Array.from(range.getClientRects());
  for (let i = rects.length - 1; i >= 0; i--) {
    const r = rects[i];
    if (r && r.height > 0) return { top: r.top, bottom: r.bottom };
  }
  const br = range.getBoundingClientRect();
  if (br && br.height > 0) return { top: br.top, bottom: br.bottom };

  const container = range.startContainer;
  let el: Element | null;
  if (container.nodeType === Node.ELEMENT_NODE) {
    const kids = container.childNodes;
    const at = kids[range.startOffset] ?? kids[range.startOffset - 1] ?? null;
    el = at && at.nodeType === Node.ELEMENT_NODE ? (at as Element) : (container as Element);
  } else {
    el = container.parentElement;
  }
  if (!el) return null;
  const er = el.getBoundingClientRect();
  if (er.width === 0 && er.height === 0) return null;
  const line = lineHeightOf(el);
  return { top: er.top, bottom: er.top + Math.min(er.height > 0 ? er.height : line, line) };
}

/**
 * How far the wrapper must scroll so `span` sits inside `band` (0 = already visible = do nothing).
 * Pure — exported for the unit test.
 */
export function overshoot(span: VerticalSpan, band: VerticalSpan, margin = CARET_MARGIN): number {
  const top = band.top + margin;
  const bottom = band.bottom - margin;
  if (span.top >= band.top && span.bottom <= band.bottom) return 0;
  if (span.bottom - span.top > bottom - top) {
    // Taller than the band (a long paragraph): it can never fit, so it only moves when NONE of it
    // is on screen — and then to its top.
    const intersects = span.bottom > band.top && span.top < band.bottom;
    return intersects ? 0 : span.top - top;
  }
  if (span.bottom > band.bottom) return span.bottom - bottom;
  if (span.top < band.top) return span.top - top;
  return 0;
}

function scrollWrapperBy(wrapper: HTMLElement, delta: number, behavior: ScrollBehavior): number {
  if (delta === 0) return 0;
  wrapper.scrollBy({ top: delta, behavior });
  return delta;
}

/**
 * Keep the (collapsed) caret visible in the reader. Returns the scroll delta requested (0 when the
 * caret was already visible, when there is no collapsed caret, or when it is not in the reader).
 */
export function ensureCaretVisible(behavior: ScrollBehavior = 'auto'): number {
  if (typeof document === 'undefined') return 0;
  const sel = document.getSelection();
  if (!sel || !sel.rangeCount || !sel.isCollapsed) return 0;
  const range = sel.getRangeAt(0);
  const wrapper = readerWrapperFor(range.startContainer);
  if (!wrapper) return 0;
  const span = getCaretSpan(range);
  if (!span) return 0;
  return scrollWrapperBy(wrapper, overshoot(span, getVisibleBand(wrapper)), behavior);
}

/** Is any part of `el` inside the reader's visible band? (Window-based checks are wrong: the
 *  wrapper is the scroller and its edges are clipped / covered by the toolbar.) */
export function isElementVisibleInReader(el: Element): boolean {
  const wrapper = readerWrapperFor(el);
  const r = el.getBoundingClientRect();
  if (!wrapper) return r.bottom > 0 && r.top < window.innerHeight;
  const band = getVisibleBand(wrapper);
  return r.top >= band.top && r.bottom <= band.bottom;
}

/** Keep an element visible in the reader with a minimal scroll (no-op when it already is). */
export function ensureElementVisible(el: Element, behavior: ScrollBehavior = 'auto'): number {
  const wrapper = readerWrapperFor(el);
  if (!wrapper) return 0;
  const r = el.getBoundingClientRect();
  return scrollWrapperBy(wrapper, overshoot({ top: r.top, bottom: r.bottom }, getVisibleBand(wrapper)), behavior);
}
