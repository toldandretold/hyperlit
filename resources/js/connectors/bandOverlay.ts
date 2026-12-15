/**
 * Band overlay — the "cascading annotation" connector extracted from the /q/ Quantizer.
 *
 * Draws a filled S-curve band (plus its two edge strokes) from an ANCHOR rect on the
 * left to a TARGET rect on the right, inside an <svg> that sits between them. One
 * module serves three surfaces:
 *   - /q/ (book pane ↔ card pane, and each cascade level),
 *   - the mega-reader's in-frame connections rail (text ↔ rail card),
 *   - the mega-reader parent page (an anchor in one framed book ↔ the cited passage in
 *     another), where the rects come from two different iframes' documents.
 *
 * The caller supplies a `provide()` function returning rects in VIEWPORT coordinates
 * of the svg's own document (for an iframe rect, add the iframe's own rect first);
 * the overlay converts to svg coordinates, culls pairs that are entirely off-screen,
 * and rebuilds the svg once per animation frame. Unlike the original it can be torn
 * down: `destroy()` removes every listener and observer it installed.
 */

export interface RectLike {
  top: number;
  bottom: number;
  left?: number;
  right?: number;
}

export type BandState = '' | 'active' | 'muted';

export interface BandPair {
  id: string;
  a: RectLike;
  b: RectLike;
  state?: BandState;
  /**
   * The anchor's own line box, when the anchor sits left of leftX (the last line of a mark, a
   * footnote marker). The band then GROWS OUT OF IT: one ribbon, flat along that line from its
   * end `x` to leftX, then the same S-curve on to the target — no separate connector line.
   */
  leader?: LineBox | null;
  /** The mirror on the right: the target passage's first line, when it sits right of rightX
   *  (a cited passage inside the next book's column) — the ribbon runs on into it. */
  trailer?: LineBox | null;
}

/** A line of text: where it ends (leader) or starts (trailer), and its vertical extent. */
export interface LineBox {
  x: number;
  top: number;
  bottom: number;
}

export interface BandFrame {
  /** x (viewport) where the bands start — usually the anchor column's right edge. */
  leftX: number;
  /** x (viewport) where the bands end — usually the target column's left edge. */
  rightX: number;
  pairs: BandPair[];
  /** Horizontal window (viewport x) bands may occupy; a band whose start or end is outside
   *  it is not drawn (a column scrolled out of a horizontally scrolling rail). */
  clipX?: { min: number; max: number } | null;
}

export interface BandOverlayOptions {
  /** Class prefix: bands get `${prefix}-band`, edges `${prefix}-path`. */
  classPrefix?: string;
  /** Vertical inset (px) applied to each end so adjacent bands don't touch. */
  inset?: number;
  /** Hard cap of bands drawn per frame. */
  maxBands?: number;
  /** Scroll sources (elements, windows — iframe windows included) that move the rects. */
  listenTo?: Array<EventTarget | null | undefined>;
  /** Elements whose size changes move the rects. */
  observe?: Array<Element | null | undefined>;
  /**
   * Runs at the start of each draw, BEFORE any rect is measured — for whatever moves one end
   * in response to the other (a rail following the text). Moving it here puts the move and the
   * bands in the SAME frame; moving it in a separate rAF drew every band one frame stale and the
   * card end jittered on every text scroll.
   */
  beforeDraw?: () => void;
}

export interface BandOverlay {
  redraw(): void;
  destroy(): void;
}

export interface BandGeometry {
  band: string;
  top: string;
  bottom: string;
}

const SVG_NS = 'http://www.w3.org/2000/svg';
const MIN_GAP = 12;
/** Smallest band end (px). A footnote marker is ~10px tall: insetting both sides of it used
 *  to leave under 2px, and the band was silently dropped as degenerate. */
export const MIN_END = 6;

/** Inset an end by `inset` on both sides, but never below MIN_END tall (grown about its centre). */
export function insetEnd(top: number, bottom: number, inset: number): [number, number] {
  const t = top + inset;
  const b = bottom - inset;
  if (b - t >= MIN_END) return [t, b];
  const mid = (top + bottom) / 2;
  return [mid - MIN_END / 2, mid + MIN_END / 2];
}

/**
 * Pure path geometry for one band, in svg coordinates. Returns null when the band
 * would be degenerate (gap too narrow, or an end collapsed to under 2px).
 */
export function bandGeometry(
  leftX: number,
  rightX: number,
  lTop: number,
  lBot: number,
  rTop: number,
  rBot: number,
  ext: { leadX?: number | null; trailX?: number | null } = {},
): BandGeometry | null {
  const dx = rightX - leftX;
  if (dx < MIN_GAP || Math.abs(lBot - lTop) < 2 || Math.abs(rBot - rTop) < 2) return null;
  const c1x = leftX + dx * 0.38;
  const c2x = rightX - dx * 0.38;
  // Flat runs before / after the curve. The curve leaves leftX and reaches rightX horizontally
  // (control points level with its ends), so a flat run joins it without a kink.
  const lx = ext.leadX != null && ext.leadX < leftX ? ext.leadX : leftX;
  const rx = ext.trailX != null && ext.trailX > rightX ? ext.trailX : rightX;
  const flatL = (y: number): string => (lx < leftX ? ` L ${leftX} ${y}` : '');
  const flatR = (y: number): string => (rx > rightX ? ` L ${rx} ${y}` : '');
  const topCurve = `C ${c1x} ${lTop}, ${c2x} ${rTop}, ${rightX} ${rTop}`;
  const botCurveBack = `C ${c2x} ${rBot}, ${c1x} ${lBot}, ${leftX} ${lBot}`;
  return {
    band: `M ${lx} ${lTop}${flatL(lTop)} ${topCurve}${flatR(rTop)} L ${rx} ${rBot}${rx > rightX ? ` L ${rightX} ${rBot}` : ''} ${botCurveBack}${lx < leftX ? ` L ${lx} ${lBot}` : ''} Z`,
    top: `M ${lx} ${lTop}${flatL(lTop)} ${topCurve}${flatR(rTop)}`,
    bottom: `M ${lx} ${lBot}${flatL(lBot)} C ${c1x} ${lBot}, ${c2x} ${rBot}, ${rightX} ${rBot}${flatR(rBot)}`,
  };
}

/** True when both ends of a pair are wholly above, or wholly below, the visible band [0, height]. */
export function isPairOffscreen(aTop: number, aBot: number, bTop: number, bBot: number, height: number): boolean {
  if (aBot < 0 && bBot < 0) return true;
  if (aTop > height && bTop > height) return true;
  return false;
}


export function createBandOverlay(
  svg: SVGSVGElement,
  provide: () => BandFrame | null,
  options: BandOverlayOptions = {},
): BandOverlay {
  const prefix = options.classPrefix || 'band';
  const inset = options.inset ?? 4;
  const maxBands = options.maxBands ?? 50;
  const view: Window = svg.ownerDocument.defaultView || window;

  let rafId = 0;
  let destroyed = false;

  const path = (d: string, cls: string): SVGPathElement => {
    const node = svg.ownerDocument.createElementNS(SVG_NS, 'path') as SVGPathElement;
    node.setAttribute('d', d);
    node.setAttribute('class', cls);
    return node;
  };

  const redrawNow = (): void => {
    rafId = 0;
    if (destroyed || !svg.isConnected) return;
    options.beforeDraw?.();
    const root = svg.getBoundingClientRect();
    const width = Math.max(1, Math.round(root.width));
    const height = Math.max(1, Math.round(root.height));
    svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
    while (svg.firstChild) svg.removeChild(svg.firstChild);

    const frame = provide();
    if (!frame) return;
    const leftX = frame.leftX - root.left;
    const rightX = frame.rightX - root.left;
    if (rightX <= leftX + MIN_GAP) return;

    if (frame.clipX && (frame.leftX < frame.clipX.min - 1 || frame.rightX > frame.clipX.max + 1)) return;

    let drawn = 0;
    for (const pair of frame.pairs) {
      if (drawn >= maxBands) break;
      const aTop = pair.a.top - root.top;
      const aBot = pair.a.bottom - root.top;
      const bTop = pair.b.top - root.top;
      const bBot = pair.b.bottom - root.top;
      if (isPairOffscreen(aTop, aBot, bTop, bBot, height)) continue;

      // A leader / trailer replaces that end's extent with its own line box (a ribbon out of
      // the text line itself, not the whole anchor block).
      const lead = pair.leader && pair.leader.x - root.left < leftX - 2 ? pair.leader : null;
      const trail = pair.trailer && pair.trailer.x - root.left > rightX + 2 ? pair.trailer : null;
      const [lTop, lBot] = lead
        ? insetEnd(lead.top - root.top, lead.bottom - root.top, Math.min(inset, 2))
        : insetEnd(aTop, aBot, inset);
      const [rTop, rBot] = trail
        ? insetEnd(trail.top - root.top, trail.bottom - root.top, Math.min(inset, 2))
        : insetEnd(bTop, bBot, inset);
      // NOT clamped to the svg: an end that is off-screen keeps its real position and the band
      // runs off the edge towards it (the svg clips). Clamping collapsed such an end to 0px, so
      // every connection to a passage scrolled out of view silently vanished.
      const geom = bandGeometry(
        leftX,
        rightX,
        lTop,
        lBot,
        rTop,
        rBot,
        { leadX: lead ? lead.x - root.left : null, trailX: trail ? trail.x - root.left : null },
      );
      if (!geom) continue;

      const state = pair.state ? ` is-${pair.state}` : '';
      const band = path(geom.band, `${prefix}-band${state}`);
      band.setAttribute('data-band-id', pair.id);
      svg.append(band, path(geom.top, `${prefix}-path${state}`), path(geom.bottom, `${prefix}-path${state}`));
      drawn++;
    }
  };

  const redraw = (): void => {
    if (destroyed || rafId) return;
    rafId = view.requestAnimationFrame(redrawNow);
  };

  const sources: EventTarget[] = [view, ...(options.listenTo || [])].filter(
    (t): t is EventTarget => !!t,
  );
  for (const src of sources) {
    src.addEventListener('scroll', redraw, { passive: true, capture: true });
    src.addEventListener('resize', redraw);
  }

  let resizeObserver: ResizeObserver | null = null;
  const RO = (view as Window & { ResizeObserver?: typeof ResizeObserver }).ResizeObserver;
  if (RO) {
    resizeObserver = new RO(redraw);
    resizeObserver.observe(svg);
    for (const el of options.observe || []) if (el) resizeObserver.observe(el);
  }

  redraw();

  return {
    redraw,
    destroy(): void {
      destroyed = true;
      if (rafId) view.cancelAnimationFrame(rafId);
      rafId = 0;
      for (const src of sources) {
        src.removeEventListener('scroll', redraw, { capture: true } as EventListenerOptions);
        src.removeEventListener('resize', redraw);
      }
      resizeObserver?.disconnect();
      resizeObserver = null;
      while (svg.firstChild) svg.removeChild(svg.firstChild);
    },
  };
}
