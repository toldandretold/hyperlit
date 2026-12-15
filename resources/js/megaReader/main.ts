/**
 * Mega-reader host page — /mega/{book?}  (MegaReaderController → mega-reader.blade.php)
 *
 * Columns, left to right:
 *   [library rail] [book A] [book B] [book C] …
 * Each book column is the REAL reader in a same-origin iframe marked `data-mega-frame`, driven
 * by the workbench `ReaderPane`. Inside, the reader renders its own connections rail
 * (megaReader/rail.ts). Following a hypercite in column i posts `mega:open`. If that book is
 * already open in ANY column, the host scrolls it to the passage and lights the band — a book is
 * never open twice. Otherwise it drops the columns right of i, appends the book, and collapses
 * every column's rail. Between two side-by-side books EVERY hypercite is banded, in both
 * directions (an ↗ in either book ↔ its underlined passage in the other), matched by hypercite
 * id; the one just followed is lit. ✕ on a column closes it and everything right of it; back to
 * one book, the rails come back.
 *
 * Framed-reader rules (docs/workbenches.md): frames are navigated with `.src` only and are
 * REMOVED on close (never blanked — that writes joint-history entries); the host never
 * pushState's — the open stack is mirrored into the query with replaceState.
 */

import { createBandOverlay, type BandOverlay, type LineBox } from '../connectors/bandOverlay';
import { ReaderPane } from '../workbenches/hypercites/panes';
import { followFrameTheme } from '../workbenches/shared/frameTheme';
import { makeSplitter, loadWidth, saveWidth } from '../workbenches/shared/panelResizer';
import { log } from '../utilities/logger';
import { hyperciteParts, isMegaMessage, isPhoneScreen, type MegaOpenMessage } from './protocol';

const FILE = 'megaReader/main.ts';
/**
 * BOOK columns shown in full; older ones fold to a spine (still loaded — folding is layout, not
 * memory). Counts books only: footnote / highlight / citation panels live inside a book's frame
 * and are cheap. Measured (headless Chromium, books of 200–3,000 nodes): ~0.35–0.4s to open a
 * column, ~1.2 GB for the whole browser at 12 expanded, scrolling smooth throughout — 8 is
 * comfortable on a laptop.
 */
const MAX_EXPANDED = 8;
const LIB_PREFS_KEY = 'mega_library_prefs';
const LIB_WIDTH_KEY = 'mega_library_width';
const MIN_COL = 280;

interface Boot {
  start: { book: string; slug: string | null; title: string } | null;
  userName: string | null;
}

interface Column {
  id: number;
  book: string;
  target: string | null;
  el: HTMLElement;
  frame: HTMLIFrameElement;
  title: HTMLElement;
  /** Created at mount: ReaderPane finds its iframe by id, so the frame must be in the DOM. */
  pane: ReaderPane | null;
  /** The link that opened this column from the one to its left (null for the root). */
  link: { fromSelector: string | null; toSelector: string | null } | null;
  /** The hypercite lit between this column and the one on its left (the last one followed). */
  activeHc: string | null;
  /** Rail state sent when this frame (re)loads: a book opened beside another starts compact. */
  startCollapsed: boolean;
  /** Hypercite pairs between this column and its left neighbour, re-scanned at most every 500ms. */
  pairCache: { at: number; pairs: CrossPair[] };
  gutter: HTMLElement | null;
  svg: SVGSVGElement | null;
  overlay: BandOverlay | null;
  cleanups: Array<() => void>;
}

/** One hypercite between two side-by-side books: its element(s) in the left and in the right. */
interface CrossPair { hc: string; left: Element[]; right: Element[] }

const boot: Boot = (window as unknown as { __megaReader?: Boot }).__megaReader || { start: null, userName: null };

// A phone gets the ordinary reader for the same book (and place) instead — side-by-side columns
// don't fit a phone screen. Tablets and desktops (however narrow the window) stay.
const ON_PHONE = isPhoneScreen(window.screen);
if (ON_PHONE) {
  const start = boot.start;
  window.location.replace(start ? `/${encodeURIComponent(start.slug || start.book)}${window.location.hash}` : '/');
}
const columnsEl = document.getElementById('mega-columns') as HTMLElement;
const emptyEl = document.getElementById('mega-empty') as HTMLElement | null;
let columns: Column[] = [];
let nextId = 1;

// ─── columns ────────────────────────────────────────────────

function createColumn(book: string, target: string | null, label: string, link: Column['link']): Column {
  const id = nextId++;
  const el = document.createElement('section');
  el.className = 'mega-col';
  el.dataset.colId = String(id);

  const head = document.createElement('header');
  head.className = 'mega-col-head';
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'mega-col-close';
  close.setAttribute('aria-label', 'Close this book');
  close.title = 'Close';
  close.textContent = '✕';
  const title = document.createElement('span');
  title.className = 'mega-col-title';
  title.textContent = label;
  const open = document.createElement('a');
  open.className = 'mega-col-open';
  open.href = `/${book}`;
  open.target = '_blank';
  open.rel = 'noopener';
  open.title = 'Open in the normal reader';
  open.setAttribute('aria-label', 'Open in the normal reader');
  open.textContent = '↗';
  head.append(close, title, open);

  const frame = document.createElement('iframe');
  frame.id = `mega-frame-${id}`;
  frame.className = 'mega-frame';
  frame.setAttribute('data-mega-frame', '');
  frame.title = label;

  el.append(head, frame);

  let gutter: HTMLElement | null = null;
  let svg: SVGSVGElement | null = null;
  if (link) {
    gutter = document.createElement('div');
    gutter.className = 'mega-gutter';
    gutter.setAttribute('aria-hidden', 'true');
    svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg') as SVGSVGElement;
    svg.setAttribute('class', 'mega-cross-svg');
    svg.setAttribute('aria-hidden', 'true');
    document.body.appendChild(svg);
  }

  const col: Column = {
    id, book, target, el, frame, title,
    pane: null,
    link, gutter, svg, overlay: null, cleanups: [],
    activeHc: null, pairCache: { at: 0, pairs: [] },
    startCollapsed: columns.length > 0,
  };
  close.addEventListener('click', () => closeFrom(col));
  el.addEventListener('click', (e) => {
    if (el.classList.contains('is-spine') && !(e.target as Element).closest('.mega-col-close')) {
      const next = columns[columns.indexOf(col) + 1];
      if (next) closeFrom(next);
    }
  });
  frame.addEventListener('load', () => onFrameLoad(col));
  if (gutter) {
    // The gutter between two books doubles as their drag handle: it sizes the book on its left.
    let left: Column | undefined;
    let startW = 0;
    col.cleanups.push(makeSplitter(gutter, {
      label: 'Resize book columns',
      begin: () => {
        left = columns[columns.indexOf(col) - 1];
        startW = left ? left.el.getBoundingClientRect().width : 0;
      },
      drag: (dx) => {
        if (!left) return;
        const avail = columnsEl.getBoundingClientRect().width;
        const w = Math.max(MIN_COL, Math.min(avail - MIN_COL, startW + dx));
        left.el.style.flex = `0 0 ${Math.round(w)}px`;
        rebuildCrossBands();
      },
      reset: () => {
        const l = columns[columns.indexOf(col) - 1];
        if (l) l.el.style.flex = '';
        rebuildCrossBands();
      },
    }));
  }
  return col;
}

function mount(col: Column): void {
  if (col.gutter) columnsEl.appendChild(col.gutter);
  columnsEl.appendChild(col.el);
  col.pane = new ReaderPane(col.frame.id, '', '');
  // The page wears the first book's theme (the reader resolves it from the user's settings).
  if (columns[0] === col) col.cleanups.push(followFrameTheme(col.frame));
  col.pane.show(col.book, col.target, col.title.textContent || col.book);
}

function disposeColumn(col: Column): void {
  col.cleanups.forEach((fn) => fn());
  col.overlay?.destroy();
  col.overlay = null;
  col.svg?.remove();
  col.gutter?.remove();
  col.pane?.dispose();
  col.el.remove();
}

export function openRoot(book: string, label: string, target: string | null = null): void {
  columns.forEach(disposeColumn);
  columns = [];
  const col = createColumn(book, target, label, null);
  columns.push(col);
  mount(col);
  afterChange();
}

/**
 * A hypercite clicked in `source` names `msg.book`. If that book is already open BESIDE the
 * source — either side — pair the two (the band between them now runs between these two
 * passages), light it, and scroll the other book to its end; nothing new opens. Otherwise open
 * it to the right of the source.
 */
function connectOrOpen(source: Column, msg: MegaOpenMessage): void {
  const i = columns.indexOf(source);
  if (i < 0) return;
  // A connectOnly ask is answered either way: the frame shows the card only when nothing connected.
  const answer = (connected: boolean): void => {
    if (!msg.connectOnly || typeof msg.requestId !== 'string') return;
    try {
      source.frame.contentWindow?.postMessage({ type: 'mega:connected', requestId: msg.requestId, connected }, window.location.origin);
    } catch {
      // frame gone
    }
  };
  if (msg.connectOnly && Array.isArray(msg.alternatives) && msg.alternatives.length) {
    // Several candidates (an underline cited by several books): the first one open is the one.
    const alt = msg.alternatives.find((a) => a && typeof a.book === 'string' && columns.some((c) => c !== source && c.book === a.book));
    if (!alt) return answer(false);
    msg = { ...msg, book: alt.book, target: alt.target, hyperciteId: alt.hyperciteId, toSelector: alt.toSelector, alternatives: undefined };
  }
  const hc = msg.hyperciteId || msg.target || null;
  const j = columns.findIndex((c) => c !== source && c.book === msg.book);
  if (j >= 0) {
    // Already open: never a second copy. Light the band on the boundary between them (when
    // they are side by side) and bring the other end into view.
    const other = columns[j]!;
    const boundary = j === i + 1 ? other : j === i - 1 ? source : null;
    if (boundary) boundary.activeHc = hc;
    connected(boundary, other, msg.target, msg.toSelector);
    answer(true);
    return;
  }
  if (msg.book === source.book) {
    connected(null, source, msg.target, msg.toSelector);
    answer(true);
    return;
  }
  // A click in the text opens its card first; only a link in that card opens a new column.
  if (msg.connectOnly) return answer(false);
  openAfter(source, msg);
}

/** A band was re-paired: redraw, flash the boundary's bands, scroll `revealIn` to its end. */
function connected(col: Column | null, revealIn: Column, elementId: string | null, selector: string | null): void {
  try {
    revealIn.frame.contentWindow?.postMessage({ type: 'mega:reveal', elementId, selector }, window.location.origin);
  } catch {
    // frame gone
  }
  rebuildCrossBands();
  writeUrl();
  if (col?.svg) {
    col.svg.classList.remove('is-flash');
    void col.svg.getBoundingClientRect(); // restart the animation
    col.svg.classList.add('is-flash');
  }
  log.user(`Mega: connected ${revealIn.book} (already open)`, FILE);
}

function openAfter(source: Column, msg: MegaOpenMessage): void {
  const idx = columns.indexOf(source);
  if (idx < 0) return;
  // Re-clicking the citation that opened the next column just re-targets it.
  const existing = columns[idx + 1];
  if (existing && existing.book === msg.book) {
    existing.target = msg.target;
    existing.link = { fromSelector: msg.fromSelector, toSelector: msg.toSelector };
    existing.activeHc = msg.hyperciteId || msg.target || null;
    columns.slice(idx + 2).forEach(disposeColumn);
    columns = columns.slice(0, idx + 2);
    existing.pane?.show(existing.book, existing.target, existing.title.textContent || existing.book);
    afterChange();
    return;
  }
  columns.slice(idx + 1).forEach(disposeColumn);
  columns = columns.slice(0, idx + 1);
  const col = createColumn(msg.book, msg.target, msg.book, { fromSelector: msg.fromSelector, toSelector: msg.toSelector });
  col.activeHc = msg.hyperciteId || msg.target || null;
  columns.push(col);
  mount(col);
  afterChange();
}

function closeFrom(col: Column): void {
  const idx = columns.indexOf(col);
  if (idx < 0) return;
  columns.slice(idx).forEach(disposeColumn);
  columns = columns.slice(0, idx);
  afterChange();
}

function afterChange(): void {
  const multi = columns.length > 1;
  // The rails are the READER's: opening a book never collapses the panels it was opened from
  // (book → footnote → citation → "Open source" keeps all three, the book joins to the right).
  // Only a lone book gets its rail back.
  if (!multi && columns[0]) columns[0].startCollapsed = false;
  columns.forEach((c, i) => {
    c.el.classList.toggle('is-spine', i < columns.length - MAX_EXPANDED);
    postRail(c, multi ? undefined : false);
  });
  if (emptyEl) emptyEl.hidden = columns.length > 0;
  document.body.classList.toggle('mega-multi', multi);
  rebuildCrossBands();
  writeUrl();
}

function postRail(col: Column, collapsed?: boolean): void {
  try {
    const msg: Record<string, unknown> = { type: 'mega:rail', openBooks: columns.map((c) => c.book) };
    if (typeof collapsed === 'boolean') msg.collapsed = collapsed;
    col.frame.contentWindow?.postMessage(msg, window.location.origin);
  } catch {
    // frame not ready — mega:ready re-sends
  }
}

function onFrameLoad(col: Column): void {
  try {
    const t = col.frame.contentDocument?.title;
    if (t && t !== 'about:blank') {
      const clean = t.replace(/\s+[—|-]\s+Hyperlit\s*$/i, '');
      col.title.textContent = clean;
      col.frame.title = clean;
    }
  } catch {
    // never cross-origin, but stay defensive
  }
  rebuildCrossBands();
}

// ─── cross-column bands ─────────────────────────────────────

/** The union of `els` (one passage's parts), in host coordinates. */
function frameRect(frame: HTMLIFrameElement, els: Element[]): DOMRect {
  const f = frame.getBoundingClientRect();
  let top = Infinity; let bottom = -Infinity; let left = Infinity; let right = -Infinity;
  for (const el of els) {
    const r = el.getBoundingClientRect();
    top = Math.min(top, r.top); bottom = Math.max(bottom, r.bottom);
    left = Math.min(left, r.left); right = Math.max(right, r.right);
  }
  return new DOMRect(left + f.left, top + f.top, right - left, bottom - top);
}

/** A passage's last line (end) or first line (start), in host coordinates. */
function lineBox(frame: HTMLIFrameElement, el: Element, which: 'start' | 'end'): LineBox | null {
  const rects = el.getClientRects();
  const r = which === 'end' ? rects[rects.length - 1] : rects[0];
  if (!r) return null;
  const f = frame.getBoundingClientRect();
  return { x: f.left + (which === 'end' ? r.right : r.left), top: f.top + r.top, bottom: f.top + r.bottom };
}

/** Where a frame's hypercites can be: its text, plus (left book, rail open) every loaded note. */
function bandRoots(doc: Document, withRail: boolean): Element[] {
  const main = doc.querySelector('.main-content');
  const roots = main ? [main] : [];
  if (withRail && !doc.body.classList.contains('mega-rail-collapsed')) {
    for (const sub of doc.querySelectorAll('#mega-rail .sub-book-content')) {
      // Nested sub-books are reached through their outermost one.
      if (!sub.parentElement?.closest('#mega-rail .sub-book-content')) roots.push(sub);
    }
  }
  return roots;
}

/** An element inside a rail card is drawn only while it shows in its column's scroller. */
function shownInRail(frame: HTMLIFrameElement, el: Element): boolean {
  const scroller = el.closest('.mega-rail-cards');
  if (!scroller) return true;
  const r = el.getBoundingClientRect();
  const s = scroller.getBoundingClientRect();
  const h = frame.contentWindow?.innerHeight || s.bottom;
  return r.bottom > Math.max(0, s.top) && r.top < Math.min(h, s.bottom) && r.right > s.left && r.left < s.right;
}

/**
 * The rail card standing for this end of a hypercite in `frame` — the ↗'s card (`hcc:<href>`) or
 * the cited passage's (`hc:<id>`) — when that frame's rail is OPEN and lists it. Null otherwise.
 */
function railCardFor(frame: HTMLIFrameElement, el: Element, hc: string): Element | null {
  const doc = frame.contentDocument;
  if (!doc || doc.body.classList.contains('mega-rail-collapsed')) return null;
  const key = el.tagName === 'A' ? `hcc:${el.getAttribute('href') || ''}` : `hc:${hc}`;
  for (const card of doc.querySelectorAll('.mega-rail-col[data-level="0"] .mega-card')) {
    if ((card as HTMLElement).dataset.megaKey === key) return (card as HTMLElement).offsetParent ? card : null;
  }
  return null;
}

function cardOnScreen(frame: HTMLIFrameElement, card: Element): boolean {
  const r = card.getBoundingClientRect();
  const h = frame.contentWindow?.innerHeight || frame.getBoundingClientRect().height;
  return r.bottom > 0 && r.top < h;
}

/** A card's right edge as the band's leader, clipped to what the frame shows. */
function cardEdge(frame: HTMLIFrameElement, card: Element): LineBox {
  const r = card.getBoundingClientRect();
  const f = frame.getBoundingClientRect();
  const h = frame.contentWindow?.innerHeight || f.height;
  const top = Math.max(0, r.top);
  const bottom = Math.max(top + 1, Math.min(h, r.bottom));
  return { x: f.left + r.right, top: f.top + top, bottom: f.top + bottom };
}

/**
 * Open notes sit ON TOP of the cross-column bands. The left book's rail lies between the two
 * books, and once a footnote / highlight is open in it (an expanded card, or a column opened
 * from one) the bands leaving column 0's cards ran straight over that content. The band layer is
 * the host's (above every frame), so it is clipped instead: an even-odd clip path with a hole
 * for each open note in `frame`, recomputed on every redraw. Hypercite / citation cards are not
 * cut out — the bands start from them.
 */
function cutOutOpenNotes(svg: SVGSVGElement, frame: HTMLIFrameElement): void {
  const doc = frame.contentDocument;
  const holes: DOMRect[] = [];
  if (doc && !doc.body.classList.contains('mega-rail-collapsed')) {
    const f = frame.getBoundingClientRect();
    // A nested column's hole runs the column's full height, its header row included.
    const colTop = (frame.closest('.mega-col') as HTMLElement | null)?.getBoundingClientRect().top ?? f.top;
    const open = doc.querySelectorAll(
      '.mega-rail-col:not([data-level="0"]), .mega-rail-col[data-level="0"] .mega-card.is-expanded:is(.mega-kind-footnote, .mega-kind-highlight)',
    );
    for (const el of open) {
      const r = el.getBoundingClientRect();
      // A nested column is cut out top to bottom (the rail's chip row above it included), and
      // with the gap on its left, where its own bands run.
      const whole = el.classList.contains('mega-rail-col');
      const gap = whole ? parseFloat(getComputedStyle(el).marginLeft) || 0 : 0;
      const left = Math.max(f.left, f.left + r.left - gap);
      const right = Math.min(f.right, f.left + r.right);
      const top = whole ? colTop : Math.max(f.top, f.top + r.top);
      const bottom = whole ? f.bottom : Math.min(f.bottom, f.top + r.bottom);
      if (right > left && bottom > top) holes.push(new DOMRect(left, top, right - left, bottom - top));
    }
  }
  if (!holes.length) {
    if (svg.style.clipPath) svg.style.clipPath = '';
    return;
  }
  const o = svg.getBoundingClientRect();
  const W = Math.ceil(o.width);
  const H = Math.ceil(o.height);
  const box = (r: DOMRect): string =>
    `M${Math.round(r.left - o.left)} ${Math.round(r.top - o.top)}h${Math.round(r.width)}v${Math.round(r.height)}h${-Math.round(r.width)}Z`;
  svg.style.clipPath = `path(evenodd, "M0 0H${W}V${H}H0Z${holes.map(box).join('')}")`;
}

/** The hypercite id an ↗ points at (`…#hypercite_…`), or null. */
function hcFromHref(a: Element): string | null {
  const m = (a.getAttribute('href') || '').match(/#(hypercite_[^?#&/]+)/);
  return m ? decodeURIComponent(m[1]!) : null;
}

/**
 * Every hypercite between `left` and `right`, both directions: an ↗ in one book whose target
 * id is an underlined passage rendered in the other. Matched by hypercite id (unique across
 * books), so it does not matter which book cites which, or whether the href names the book by
 * id or by slug. Only rendered chunks take part; the heartbeat picks up chunks as they load.
 *
 * The LEFT book's open notes count too: a hypercite (↗ or cited passage) can live in a footnote
 * or a highlight's note, shown in a card of the left book's rail — which sits between the two
 * books, so the band runs straight out of that card. (The right book's rail is on its far side;
 * only its text takes part.)
 */
function scanPairs(left: Column, right: Column): CrossPair[] {
  const now = performance.now();
  if (now - right.pairCache.at < 500) return right.pairCache.pairs;
  const lDoc = left.frame.contentDocument;
  const rDoc = right.frame.contentDocument;
  const pairs: CrossPair[] = [];
  if (lDoc && rDoc) {
    const seen = new Set<string>();
    const lRoots = bandRoots(lDoc, true);
    const rRoots = bandRoots(rDoc, false);
    const collect = (citingRoots: Element[], citedRoots: Element[], citingIsLeft: boolean): void => {
      if (!citedRoots.length) return;
      for (const root of citingRoots) {
        for (const a of root.querySelectorAll('a[href*="#hypercite_"]')) {
          const hc = hcFromHref(a);
          if (!hc || seen.has(hc)) continue;
          const passage = citedRoots.flatMap((r) => hyperciteParts(r, hc));
          if (!passage.length) continue;
          seen.add(hc);
          pairs.push(citingIsLeft ? { hc, left: [a], right: passage } : { hc, left: passage, right: [a] });
        }
      }
    };
    collect(lRoots, rRoots, true);
    collect(rRoots, lRoots, false);
  }
  right.pairCache = { at: now, pairs };
  return pairs;
}

function rebuildCrossBands(): void {
  columns.forEach((col, i) => {
    col.overlay?.destroy();
    col.overlay = null;
    col.pairCache = { at: 0, pairs: [] };
    const from = columns[i - 1];
    if (!from || !col.svg) return;
    if (from.el.classList.contains('is-spine')) {
      while (col.svg.firstChild) col.svg.removeChild(col.svg.firstChild);
      return;
    }
    const svg = col.svg;
    col.overlay = createBandOverlay(svg, () => {
      cutOutOpenNotes(svg, from.frame);
      const pairs = scanPairs(from, col).filter((p) => p.left[0]!.isConnected && p.right[0]!.isConnected);
      if (!pairs.length) return null;
      return {
        leftX: from.frame.getBoundingClientRect().right,
        rightX: col.frame.getBoundingClientRect().left,
        pairs: pairs.flatMap((p) => {
          // The left book's notes rail sits BETWEEN the two books: while it is open the band
          // leaves from this hypercite's CARD (the frame's own band already runs text → card),
          // never across the rail over its footnotes and notes. Rail minimised → text to text.
          // A card scrolled out of the rail has no band (one from the frame's edge points nowhere).
          // An end that is itself IN the rail (a hypercite in a footnote / note) is the start.
          const inRail = !!p.left[0]!.closest('#mega-rail');
          if (inRail && !shownInRail(from.frame, p.left[p.left.length - 1]!)) return [];
          const card = inRail ? null : railCardFor(from.frame, p.left[0]!, p.hc);
          if (card && !cardOnScreen(from.frame, card)) return [];
          return [{
            id: p.hc,
            a: card ? frameRect(from.frame, [card]) : frameRect(from.frame, p.left),
            b: frameRect(col.frame, p.right),
            state: col.activeHc ? (p.hc === col.activeHc ? 'active' : 'muted') : 'active',
            leader: card ? cardEdge(from.frame, card) : lineBox(from.frame, p.left[p.left.length - 1]!, 'end'),
            trailer: lineBox(col.frame, p.right[0]!, 'start'),
          }];
        }),
      };
    }, {
      classPrefix: 'mega-cross',
      inset: 2,
      listenTo: [from.frame.contentWindow, col.frame.contentWindow, columnsEl],
      observe: [from.el, col.el],
    });
  });
}

// Content arrives after load (lazy chunks), so the anchors appear late — a slow heartbeat
// keeps the cross bands converging without per-frame polling.
window.setInterval(() => { columns.forEach((c) => c.overlay?.redraw()); }, 750);

// ─── messages from frames ───────────────────────────────────

window.addEventListener('message', (e: MessageEvent) => {
  if (e.origin !== window.location.origin || !isMegaMessage(e.data)) return;
  const col = columns.find((c) => c.frame.contentWindow === e.source);
  if (!col) return;
  if (e.data.type === 'mega:open') {
    const msg = e.data;
    if (typeof msg.book !== 'string' || !/^[A-Za-z0-9_\-/]+$/.test(msg.book)) return;
    log.user(`Mega: connect ${msg.book} to column ${col.id}`, FILE);
    connectOrOpen(col, msg);
  } else if (e.data.type === 'mega:ready') {
    postRail(col, col.startCollapsed && columns.length > 1);
    rebuildCrossBands();
  } else if (e.data.type === 'mega:need') {
    fitColumn(col, Number(e.data.width) || 0);
  } else if (e.data.type === 'mega:scroll') {
    const dx = Number(e.data.dx);
    // Instant, not smooth: a trackpad sends a stream of small deltas and each must land at once.
    if (Number.isFinite(dx) && dx) columnsEl.scrollBy({ left: Math.max(-2000, Math.min(2000, dx)), behavior: 'instant' as ScrollBehavior });
  }
});

/**
 * A frame's rail opened (or grew a column): give the column the width it asked for, and the row
 * of columns scrolls sideways instead of squeezing the rail off the frame's edge. 0 = back to
 * sharing the row. The newly widened column is brought fully into view.
 */
function fitColumn(col: Column, width: number): void {
  const grew = width > (parseFloat(col.el.style.minWidth) || 0);
  col.el.style.minWidth = width > 0 ? `${Math.max(width, MIN_COL)}px` : '';
  if (grew && width > 0) {
    // What just opened is at the column's RIGHT edge (its newest rail column): bring that edge
    // into view. scrollIntoView('nearest') does nothing once the column is wider than the row.
    // An ABSOLUTE target: the column widens in a few quick rounds (its rail is a share of its
    // width), and a relative scrollBy measured mid-way through the previous smooth scroll fell
    // short — the newest rail column (a citation three deep) opened just off the right edge.
    requestAnimationFrame(() => {
      const r = col.el.getBoundingClientRect();
      const row = columnsEl.getBoundingClientRect();
      const now = columnsEl.scrollLeft;
      let target = now;
      if (r.right > row.right + 1) target = now + (r.right - row.right);
      else if (r.left < row.left - 1 && r.width <= row.width) target = now + (r.left - row.left);
      if (Math.abs(target - now) > 1) columnsEl.scrollTo({ left: target, behavior: 'smooth' });
    });
  }
  columns.forEach((c) => c.overlay?.redraw());
}

// ─── URL state ──────────────────────────────────────────────

function writeUrl(): void {
  const root = columns[0];
  const path = root ? `/mega/${root.book}` : '/mega';
  const rest = columns.slice(1).map((c) => `${c.book}~${c.target || ''}`).join(',');
  const qs = new URLSearchParams();
  if (rest) qs.set('open', rest);
  const url = `${path}${qs.toString() ? `?${qs}` : ''}${root?.target ? `#${root.target}` : ''}`;
  history.replaceState(history.state, '', url);
}

function restoreFromUrl(): void {
  if (ON_PHONE || !boot.start) return;
  const hash = window.location.hash ? decodeURIComponent(window.location.hash.slice(1)) : null;
  // Read the stack BEFORE openRoot: it rewrites the URL (writeUrl), which drops `?open=` — a
  // reload used to come back with only the first book.
  const open = new URLSearchParams(window.location.search).get('open');
  openRoot(boot.start.book, boot.start.title, hash);
  if (!open) return;
  for (const part of open.split(',')) {
    const [book, target] = part.split('~');
    if (!book || !/^[A-Za-z0-9_\-/]+$/.test(book)) continue;
    const last = columns[columns.length - 1];
    if (!last) break;
    openAfter(last, {
      type: 'mega:open',
      book,
      target: target || null,
      fromSelector: target ? `a[href*="#${cssEscape(target)}"], #${cssEscape(target)}` : null,
      toSelector: target ? `#${cssEscape(target)}` : null,
    });
  }
}

function cssEscape(s: string): string {
  return typeof CSS !== 'undefined' && CSS.escape ? CSS.escape(s) : s;
}

// ─── library rail ───────────────────────────────────────────
//
// Scope (top to bottom): Hyperlit — the whole public archive — then the user's library, then
// their shelves. With no query it browses the scope's feed in the chosen sort; with a query it
// searches ONLY that scope, through the same endpoints the homepage (archive) and the /u/ page
// (library, `&shelf=` for a shelf) search boxes use.

const HYPERLIT = 'hyperlit';
const LIBRARY = 'library';

interface LibPrefs { scope: string; sort: string; mode: SearchMode }
type SearchMode = 'library' | 'fulltext' | 'semantic';

function loadLibPrefs(): LibPrefs {
  const fallback: LibPrefs = { scope: boot.userName ? LIBRARY : HYPERLIT, sort: 'recent', mode: 'library' };
  try {
    const p = JSON.parse(localStorage.getItem(LIB_PREFS_KEY) || 'null');
    if (p && typeof p.scope === 'string' && typeof p.sort === 'string') {
      return { scope: p.scope, sort: p.sort, mode: ['library', 'fulltext', 'semantic'].includes(p.mode) ? p.mode : 'library' };
    }
  } catch {
    // defaults
  }
  return fallback;
}

function saveLibPrefs(p: LibPrefs): void {
  try { localStorage.setItem(LIB_PREFS_KEY, JSON.stringify(p)); } catch { /* non-fatal */ }
}

function xsrf(): string {
  return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '');
}

async function getJson(url: string, init: RequestInit = {}): Promise<Record<string, unknown> | null> {
  try {
    const resp = await fetch(url, {
      credentials: 'include',
      ...init,
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), ...(init.headers || {}) },
    });
    const text = await resp.text(); // always consume the body (fetch-drain gate)
    if (!resp.ok) return null;
    return JSON.parse(text);
  } catch (err) {
    log.warn(`Mega library: ${url} failed`, FILE, err);
    return null;
  }
}

const SORTS: Array<{ value: string; label: string; scopes: 'all' | 'personal' | 'shelf' }> = [
  { value: 'recent', label: 'Recently added', scopes: 'all' },
  { value: 'title', label: 'Title (A–Z)', scopes: 'personal' },
  { value: 'author', label: 'Author (A–Z)', scopes: 'personal' },
  { value: 'connected', label: 'Most connected', scopes: 'all' },
  { value: 'lit', label: 'Most lit', scopes: 'all' },
  { value: 'added', label: 'Date added to shelf', scopes: 'shelf' },
];

/** The archive's three ranked feeds — public synthetic books the homepage already maintains. */
const HYPERLIT_FEEDS: Record<string, string> = {
  recent: 'most-recent',
  connected: 'most-connected',
  lit: 'most-lit',
};

const MODE_PLACEHOLDER: Record<SearchMode, string> = {
  library: 'Search titles & authors…',
  fulltext: 'Search the text…',
  semantic: 'Search by meaning…',
};

interface ListItem { book: string; target: string | null; title: string; sub?: string; snippet?: string }

async function initLibrary(): Promise<void> {
  const lib = document.getElementById('mega-library');
  const scopeSel = document.getElementById('mega-lib-shelf') as HTMLSelectElement | null;
  const sortSel = document.getElementById('mega-lib-sort') as HTMLSelectElement | null;
  const query = document.getElementById('mega-lib-q') as HTMLInputElement | null;
  const modeSel = document.getElementById('mega-lib-mode') as HTMLSelectElement | null;
  const list = document.getElementById('mega-lib-list');
  const toggle = document.getElementById('mega-lib-toggle');
  if (!lib || !scopeSel || !sortSel || !list || !query || !modeSel) return;

  const saved = loadWidth(LIB_WIDTH_KEY);
  if (saved) lib.style.flexBasis = `${saved}px`;
  const edge = document.getElementById('mega-lib-resize');
  if (edge) {
    let startW = 0;
    makeSplitter(edge, {
      label: 'Resize library',
      begin: () => { startW = lib.getBoundingClientRect().width; },
      drag: (dx) => {
        const w = Math.max(180, Math.min(window.innerWidth * 0.4, startW + dx));
        lib.style.flexBasis = `${Math.round(w)}px`;
        columns.forEach((c) => c.overlay?.redraw());
      },
      // Save the flex-basis we SET, not the rendered width: the rect includes the 1px border,
      // so restoring it grew the library a pixel on every reload.
      end: () => saveWidth(LIB_WIDTH_KEY, parseFloat(lib.style.flexBasis) || null),
      reset: () => {
        lib.style.flexBasis = '';
        saveWidth(LIB_WIDTH_KEY, null);
      },
    });
  }

  toggle?.addEventListener('click', () => {
    const collapsed = document.body.classList.toggle('mega-lib-collapsed');
    toggle.setAttribute('aria-expanded', String(!collapsed));
  });

  const prefs = loadLibPrefs();

  // Scope options: Hyperlit first, then (logged in) the library and every shelf.
  scopeSel.innerHTML = '';
  scopeSel.add(new Option('Hyperlit — the whole archive', HYPERLIT));
  let shelves: Array<{ id: string; name: string }> = [];
  if (boot.userName) {
    scopeSel.add(new Option('My library', LIBRARY));
    const shelvesData = await getJson('/api/shelves');
    shelves = Array.isArray(shelvesData?.shelves) ? (shelvesData!.shelves as Array<{ id: string; name: string }>) : [];
    for (const sh of shelves) scopeSel.add(new Option(sh.name, sh.id));
  }
  scopeSel.value = [...scopeSel.options].some((o) => o.value === prefs.scope) ? prefs.scope : (boot.userName ? LIBRARY : HYPERLIT);
  modeSel.value = prefs.mode;

  const scopeKind = (): 'all' | 'personal' | 'shelf' =>
    scopeSel.value === HYPERLIT ? 'all' : scopeSel.value === LIBRARY ? 'personal' : 'shelf';

  const fillSorts = (): void => {
    const kind = scopeKind();
    const keep = sortSel.value || prefs.sort;
    sortSel.innerHTML = '';
    for (const o of SORTS) {
      const ok = o.scopes === 'all' || (kind !== 'all' && (o.scopes === 'personal' || (o.scopes === 'shelf' && kind === 'shelf')));
      if (ok) sortSel.add(new Option(o.label, o.value));
    }
    sortSel.value = [...sortSel.options].some((o) => o.value === keep) ? keep : 'recent';
  };

  const scopeLabel = (): string => scopeSel.selectedOptions[0]?.textContent || '';
  const placeholder = (): void => {
    const mode = modeSel.value as SearchMode;
    const where = scopeSel.value === HYPERLIT ? 'Hyperlit' : scopeLabel();
    query.placeholder = `${MODE_PLACEHOLDER[mode].replace('…', '')} in ${where}…`;
  };
  fillSorts();
  placeholder();

  // ── browse ──
  let feedBook: string | null = null;
  let pendingChunks: number[] = [];
  let browseGen = 0;

  const feedFor = async (): Promise<string | null> => {
    const sort = sortSel.value;
    if (scopeSel.value === HYPERLIT) return HYPERLIT_FEEDS[sort] || HYPERLIT_FEEDS.recent!;
    const render = scopeSel.value === LIBRARY
      ? await getJson('/api/user-home/render', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ visibility: 'all', sort }),
      })
      : await getJson(`/api/shelves/${encodeURIComponent(scopeSel.value)}/render?sort=${encodeURIComponent(sort)}`);
    return typeof render?.bookId === 'string' ? render.bookId : null;
  };

  const browse = async (): Promise<void> => {
    const gen = ++browseGen;
    saveLibPrefs({ scope: scopeSel.value, sort: sortSel.value, mode: modeSel.value as SearchMode });
    sortSel.closest('label')?.removeAttribute('hidden');
    busy(list, 'Loading…');
    feedBook = await feedFor();
    const data = feedBook ? await getJson(`/api/database-to-indexeddb/books/${encodeURIComponent(feedBook)}/initial`) : null;
    if (gen !== browseGen) return;
    const nodes = Array.isArray(data?.initial_chunk) ? (data!.initial_chunk as Array<{ content?: string }>) : [];
    const manifest = Array.isArray(data?.chunk_manifest) ? (data!.chunk_manifest as Array<{ chunk_id: number }>) : [];
    const first = typeof data?.target_chunk_id === 'number' ? data.target_chunk_id : 0;
    pendingChunks = manifest.map((m) => m.chunk_id).filter((id) => id !== first).sort((a, b) => a - b);
    renderItems(list, cardsToItems(nodes), 'Nothing here yet.', false);
    addMoreButton();
  };

  const addMoreButton = (): void => {
    list.querySelector('.mega-lib-more')?.remove();
    if (!pendingChunks.length || !feedBook) return;
    const more = document.createElement('button');
    more.type = 'button';
    more.className = 'mega-lib-more';
    more.textContent = 'Show more';
    more.addEventListener('click', async () => {
      const id = pendingChunks.shift();
      if (id === undefined || !feedBook) return;
      more.disabled = true;
      const data = await getJson(`/api/database-to-indexeddb/books/${encodeURIComponent(feedBook)}/chunk/${id}`);
      const nodes = Array.isArray(data?.nodes) ? (data!.nodes as Array<{ content?: string }>) : [];
      more.remove();
      renderItems(list, cardsToItems(nodes), '', true);
      addMoreButton();
    });
    list.appendChild(more);
  };

  // ── search ──
  let searchGen = 0;
  let debounce = 0;

  const searchUrl = (q: string, mode: SearchMode): string => {
    const qs = `q=${encodeURIComponent(q)}`;
    if (scopeSel.value === HYPERLIT) {
      const path = { library: '/api/search/library', fulltext: '/api/search/nodes', semantic: '/api/search/semantic' }[mode];
      return `${path}?${qs}&limit=30`;
    }
    const modeParam = { library: '&mode=library', fulltext: '', semantic: '&mode=semantic' }[mode];
    const shelf = scopeSel.value === LIBRARY ? '' : `&shelf=${encodeURIComponent(scopeSel.value)}`;
    return `/api/public/library/${encodeURIComponent(boot.userName || '')}/search?${qs}${modeParam}${shelf}`;
  };

  const search = async (): Promise<void> => {
    const q = query.value.trim();
    if (!q) { void browse(); return; }
    const gen = ++searchGen;
    browseGen++; // a late browse must not overwrite results
    const mode = modeSel.value as SearchMode;
    saveLibPrefs({ scope: scopeSel.value, sort: sortSel.value, mode });
    sortSel.closest('label')?.setAttribute('hidden', '');
    busy(list, 'Searching…');
    const data = await getJson(searchUrl(q, mode));
    if (gen !== searchGen) return;
    const results = Array.isArray(data?.results) ? (data!.results as SearchResult[]) : [];
    renderItems(list, resultsToItems(results, mode), `No matches in ${scopeSel.value === HYPERLIT ? 'Hyperlit' : scopeLabel()}.`, false);
  };

  query.addEventListener('input', () => {
    window.clearTimeout(debounce);
    debounce = window.setTimeout(() => void search(), 350);
  });
  query.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { window.clearTimeout(debounce); void search(); }
    if (e.key === 'Escape' && query.value) { query.value = ''; void browse(); }
  });
  modeSel.addEventListener('change', () => { placeholder(); if (query.value.trim()) void search(); else saveLibPrefs({ scope: scopeSel.value, sort: sortSel.value, mode: modeSel.value as SearchMode }); });
  scopeSel.addEventListener('change', () => { fillSorts(); placeholder(); if (query.value.trim()) void search(); else void browse(); });
  sortSel.addEventListener('change', () => { void browse(); });

  list.addEventListener('click', (e) => {
    const item = (e.target as Element).closest('.mega-lib-item') as HTMLElement | null;
    if (!item?.dataset.book) return;
    e.preventDefault();
    list.querySelectorAll('.mega-lib-item.is-open').forEach((n) => n.classList.remove('is-open'));
    item.classList.add('is-open');
    openRoot(item.dataset.book, item.dataset.title || item.dataset.book, item.dataset.target || null);
  });

  await browse();
}

function busy(list: HTMLElement, text: string): void {
  list.setAttribute('aria-busy', 'true');
  list.innerHTML = '';
  const p = document.createElement('p');
  p.className = 'mega-lib-note';
  p.textContent = text;
  list.appendChild(p);
}

function textOf(html: string | undefined): string {
  if (!html) return '';
  const doc = new DOMParser().parseFromString(html, 'text/html');
  return (doc.body.textContent || '').replace(/\s+/g, ' ').trim();
}

/** Library-card nodes → list items (citation text only — no card actions). */
function cardsToItems(nodes: Array<{ content?: string }>): ListItem[] {
  const doc = new DOMParser().parseFromString(nodes.map((n) => n.content || '').join(''), 'text/html');
  const items: ListItem[] = [];
  for (const card of doc.querySelectorAll('.libraryCard')) {
    if (card.classList.contains('libraryCard-locked')) continue;
    const book = card.querySelector('.book-actions')?.getAttribute('data-book')
      || (card.querySelector('a[href^="/"]')?.getAttribute('href') || '').replace(/^\//, '').split(/[/#?]/)[0];
    const citation = (card.querySelector('.card-citation')?.textContent || '').replace(/\s+/g, ' ').trim();
    if (!book) continue;
    items.push({ book, target: null, title: citation || book });
  }
  return items;
}

interface SearchResult {
  book?: string;
  title?: string;
  author?: string;
  headline?: string;
  excerpt?: string;
  startLine?: string | number;
  match?: number;
  type?: string;
  matches?: Array<{ startLine?: string | number; headline?: string }>;
}

function resultsToItems(results: SearchResult[], mode: SearchMode): ListItem[] {
  const items: ListItem[] = [];
  for (const r of results) {
    if (!r.book || r.type === 'shelf') continue;
    const who = [r.author, r.title].filter(Boolean).join(' — ');
    if (mode === 'library') {
      items.push({ book: r.book, target: null, title: textOf(r.headline) || who || r.book });
    } else if (mode === 'semantic') {
      items.push({
        book: r.book,
        target: r.startLine != null ? String(r.startLine) : null,
        title: who || r.book,
        sub: typeof r.match === 'number' ? `${r.match}% match` : undefined,
        snippet: r.excerpt ? textOf(r.excerpt) : undefined,
      });
    } else {
      const first = r.matches?.[0];
      items.push({
        book: r.book,
        target: first?.startLine != null ? String(first.startLine) : null,
        title: who || r.book,
        sub: r.matches && r.matches.length > 1 ? `${r.matches.length} matches` : undefined,
        snippet: first?.headline ? textOf(first.headline) : undefined,
      });
    }
  }
  return items;
}

function renderItems(list: HTMLElement, items: ListItem[], empty: string, append: boolean): void {
  list.removeAttribute('aria-busy');
  if (!append) list.innerHTML = '';
  if (!items.length && !append) {
    const p = document.createElement('p');
    p.className = 'mega-lib-note';
    p.textContent = empty;
    list.appendChild(p);
    return;
  }
  for (const it of items) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mega-lib-item';
    btn.dataset.book = it.book;
    btn.dataset.title = it.title;
    if (it.target) btn.dataset.target = it.target;
    const title = document.createElement('span');
    title.className = 'mega-lib-item-title';
    title.textContent = it.title;
    btn.appendChild(title);
    if (it.snippet) {
      const snip = document.createElement('span');
      snip.className = 'mega-lib-item-snippet';
      snip.textContent = it.snippet;
      btn.appendChild(snip);
    }
    if (it.sub) {
      const sub = document.createElement('span');
      sub.className = 'mega-lib-item-sub';
      sub.textContent = it.sub;
      btn.appendChild(sub);
    }
    if (columns[0]?.book === it.book) btn.classList.add('is-open');
    list.appendChild(btn);
  }
}

// ─── boot ───────────────────────────────────────────────────

restoreFromUrl();
if (emptyEl) emptyEl.hidden = columns.length > 0;
void initLibrary();
log.init('Mega-reader host ready', FILE);
