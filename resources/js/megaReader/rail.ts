/**
 * Mega-reader connections rail — runs INSIDE each framed reader of `/mega/{book}`.
 *
 * In mega mode (`isMegaEmbed()`), annotations never open the hyperlit container over the
 * text. The reader narrows to the left and this rail sits beside it, /q/-style:
 *
 *  - COLUMNS. Column 0 lists the book's annotations. Opening an annotation that lives INSIDE a
 *    card (a highlight or footnote within a footnote / annotation) opens another column to the
 *    right for that sub-book — the /q/ cascade, in place of the container's stacked layers.
 *    Each nested column has its own ✕; closing one closes everything right of it.
 *  - THE WHOLE BOOK. A column lists every annotation of its book from IndexedDB (highlights
 *    through the reader's own gate filter, hidden ones dropped; hypercites; footnotes), in
 *    reading order — not just what is rendered. Rendered anchors are tied to their cards by
 *    bands (`connectors/bandOverlay.ts`).
 *  - COMPACT CARDS. A card shows a short summary; clicking its head expands it to the full
 *    content, built by the container's own builders, with the footnote / annotation text loaded
 *    as a REAL sub-book (`loadSubBook`) — so it can be highlighted, and edited.
 *  - EDITING IN PLACE. An expanded card the reader may edit gets the container's pencil
 *    (`buildEditButtonHtml`) bottom-right. One card edits at a time (the page has ONE divEditor
 *    session); exiting runs the container's save order: flush edits → flush master sync →
 *    save preview nodes → stopObserving → integrity sweep → contenteditable off.
 *  - THE /q/ SCROLL RULE. A text scroll makes column 0 follow the text — mapped continuously
 *    between the annotations either side of the reading line (see `followStep`);
 *    the moment the reader touches a column (wheel, touch, scrollbar, keys) it stays put until
 *    they scroll the text again. Nothing else ever moves a column.
 *
 * Rules this module keeps:
 *  - It NEVER mutates the book's content DOM (no classes, no attributes on marks / sups /
 *    links). A read-mode heal can re-persist DOM HTML, so a stray attribute could leak into
 *    stored content. All visual state lives on rail cards and bands.
 *  - Following a hypercite into ANOTHER book never navigates the frame: it asks the host for a
 *    new book column (`mega:open`); the host draws the cross-column band.
 *
 * Lifecycle: `initMegaRail` / `destroyMegaRail` are registered with ButtonRegistry for the
 * reader page; init is a no-op outside mega mode and a full reset on re-entry (SPA nav).
 * The click choke point (`handleUnifiedContentClick`) hands mega clicks to `routeMegaClick`.
 */

import { createBandOverlay, type BandFrame, type BandOverlay, type BandPair, type LineBox } from '../connectors/bandOverlay';
import { makeSplitter, loadWidth, saveWidth } from '../workbenches/shared/panelResizer';
import { isMegaEmbed, postToMegaHost } from '../utilities/embeddedReader';
import { log, verbose } from '../utilities/logger';
import {
  ANCHOR_KINDS,
  ANCHOR_LABELS,
  ANCHOR_SELECTOR,
  anchorKeys,
  citationNodeOf,
  hyperciteParts,
  isMegaMessage,
  type AnchorKind,
} from './protocol';

const FILE = 'megaReader/rail.ts';

const TOGGLE_SVG = (paths: string): string =>
  `<svg viewBox="0 0 20 16" width="16" height="13" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2v12"/>${paths}</svg>`;
/** ←|→ : open the panel out. */
const TOGGLE_EXPAND_SVG = TOGGLE_SVG('<path d="M7 8H1.5M3.5 5.5 1 8l2.5 2.5M13 8h5.5M16.5 5.5 19 8l-2.5 2.5"/>');
/** →|← : fold it in. */
const TOGGLE_MINIMISE_SVG = TOGGLE_SVG('<path d="M1 8h6M4.5 5.5 7 8l-2.5 2.5M19 8h-6M15.5 5.5 13 8l2.5 2.5"/>');
const FILTER_KEY = 'mega_rail_filters';
const RAIL_WIDTH_KEY = 'mega_rail_width';

type Rec = Record<string, unknown>;

interface ContentTypeLike {
  type: string;
  [k: string]: unknown;
}

interface Entry {
  key: string;
  kind: AnchorKind;
  id: string;
  /** Reading order: the anchor node's startLine (Infinity when unknown). */
  order: number;
  /**
   * ...then the character offset within that node (Infinity when unknown). Without it, cards
   * in one paragraph fell back to KEY order — every citation, then footnotes, hypercites,
   * highlights — so a highlight opening the paragraph sat below a hypercite at its end and
   * the bands criss-crossed.
   */
  at: number;
  /** IndexedDB record, when the annotation has one (highlights, hypercites, footnotes, citations' bibliography entries). */
  record: Rec | null;
  /** Rendered anchor elements in this column's scope. */
  els: Set<Element>;
  card: HTMLElement | null;
  expanded: boolean;
  building: Promise<void> | null;
  /** The real sub-book (footnote text / highlight annotation) loaded into the expanded card. */
  subBookId: string | null;
  subBookEl: HTMLElement | null;
}

interface RailEdit {
  column: Column;
  entry: Entry;
  el: HTMLElement;
  subBookId: string;
  mainWasActive: boolean;
  prevIsEditing: boolean;
}

interface RailState {
  main: HTMLElement;
  scroller: HTMLElement;
  rail: HTMLElement;
  colsEl: HTMLElement;
  columns: Column[];
  filters: Set<AnchorKind>;
  edit: RailEdit | null;
  teardown: Array<() => void>;
}

let state: RailState | null = null;
let cancelPreload: (() => void) | null = null;
let needQueued = 0;
let lastNeed = -1;

function scheduleNeed(): void {
  if (needQueued) return;
  needQueued = requestAnimationFrame(() => {
    needQueued = 0;
    postNeed();
  });
}

/**
 * Post `mega:need`: the column width at which the text keeps the reader's chosen width AND every
 * open rail column (nested highlight / footnote columns included) gets its full --mega-rail-w —
 * the host widens the column to it and scrolls its row, so no rail column is ever scrolled out
 * of sight inside the frame. Resolved by the CSS
 * itself (.mega-need-probe), so it can never disagree with the layout. Minimised rail → the text
 * alone (+ its strip).
 */
function postNeed(): void {
  if (!state) return;
  // Minimised, the column still needs its TEXT at the reader's chosen width (+ the strip): every
  // book shows the user's one text-width setting, and a column that asked for nothing was
  // squeezed to whatever the others left — one book's text half the width of the next.
  const min = document.body.classList.contains('mega-rail-collapsed');
  let width = 0;
  {
    const probe = document.createElement('div');
    probe.className = min ? 'mega-need-probe is-minimised' : 'mega-need-probe';
    probe.setAttribute('aria-hidden', 'true');
    document.body.appendChild(probe);
    width = Math.ceil(probe.getBoundingClientRect().width);
    probe.remove();
  }
  // The rail width is a share of the frame (32vw), so widening the frame nudges it: settle on
  // small changes instead of chasing them.
  if (lastNeed >= 0 && Math.abs(width - lastNeed) < 4) return;
  lastNeed = width;
  postToMegaHost({ type: 'mega:need', width });
}

/** Woken when a rail mounts — a click that lands before it (the reader renders first) waits. */
let railWaiters: Array<() => void> = [];

/** The live rail, waiting up to `ms` for one to mount. */
async function railState(ms = 8000): Promise<RailState | null> {
  if (state || !isMegaEmbed()) return state;
  await new Promise<void>((resolve) => {
    const t = setTimeout(done, ms);
    function done(): void {
      clearTimeout(t);
      railWaiters = railWaiters.filter((w) => w !== done);
      resolve();
    }
    railWaiters.push(done);
  });
  return state;
}

/** The reader's footnote numbering (loaded once, lazily — it is not a leaf module). */
/** Books open in the host's columns (mega:rail) — a hypercite with several citers prefers one. */
let openBooks: string[] = [];
let footnoteNumbering: { getDisplayNumber: (id: string) => unknown } | null = null;

// ─── filters ────────────────────────────────────────────────

function loadFilters(): Set<AnchorKind> {
  try {
    const arr = JSON.parse(localStorage.getItem(FILTER_KEY) || 'null');
    if (Array.isArray(arr)) return new Set(arr.filter((k): k is AnchorKind => ANCHOR_KINDS.includes(k)));
  } catch {
    // private mode / blocked storage — defaults below
  }
  return new Set(ANCHOR_KINDS);
}

function saveFilters(filters: Set<AnchorKind>): void {
  try {
    localStorage.setItem(FILTER_KEY, JSON.stringify([...filters]));
  } catch {
    // non-fatal
  }
}

// ─── a column ───────────────────────────────────────────────

/**
 * One list of cards for one book (the main book, or a sub-book opened from a card).
 * `scopeEl` is where that book's anchors are rendered (the reader's `.main-content`, or the
 * sub-book element inside the parent column's card); `anchorScroller` is what scrolls them.
 */
/** Fraction of a long gap the following rail closes per frame. */
const FOLLOW_EASE = 0.3;
/** Where the text is matched to the cards: this fraction of the way down the screen. */
const FOLLOW_LINE = 0.4;
/** Further than this (px) from where it belongs, the rail glides rather than leaps. */
const FOLLOW_GLIDE_FROM = 120;

class Column {
  readonly el: HTMLElement;
  readonly cards: HTMLElement;
  readonly svg: SVGSVGElement;
  readonly overlay: BandOverlay;
  readonly entries = new Map<string, Entry>();
  /** This book's bibliography (referenceId → record): a citation card shows the reference itself. */
  private readonly bib = new Map<string, Rec>();
  private readonly elKeys = new WeakMap<Element, string[]>();
  private readonly visible = new Set<Element>();
  private readonly io: IntersectionObserver;
  private readonly mo: MutationObserver;
  private readonly cleanups: Array<() => void> = [];
  private renderQueued = 0;
  private rescanTimer = 0;
  /** A text scroll set the rail gliding towards its lead card; cleared once it arrives. */
  private chasing = false;
  private recordsLoaded = false;
  private loadingRecords: Promise<void> | null = null;
  pinned: string | null = null;
  /** Every pinned key — one click on a spot carrying several annotations pins them all. */
  private pinnedSet = new Set<string>();
  following = true;
  /** While the rail itself is moving the text (alignTo), a text scroll is not the reader's. */
  private quiet = false;
  private quietTimer = 0;
  private firstRendered = false;

  constructor(
    readonly level: number,
    readonly bookId: string,
    readonly scopeEl: HTMLElement,
    readonly anchorScroller: HTMLElement,
    readonly parent: { column: Column; entry: Entry } | null,
    title: string,
  ) {
    const s = state!;
    this.el = document.createElement('section');
    this.el.className = 'mega-rail-col';
    this.el.dataset.level = String(level);
    this.el.dataset.book = bookId;

    if (parent) {
      const head = document.createElement('header');
      head.className = 'mega-rail-col-head';
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'mega-rail-col-close';
      close.setAttribute('aria-label', `Close ${title}`);
      close.title = 'Close';
      close.textContent = '✕';
      close.addEventListener('click', () => void closeColumnsFrom(this));
      const label = document.createElement('span');
      label.className = 'mega-rail-col-title';
      label.textContent = title;
      head.append(close, label);
      this.el.appendChild(head);
    }

    this.cards = document.createElement('div');
    this.cards.className = 'mega-rail-cards';
    this.el.appendChild(this.cards);
    s.colsEl.appendChild(this.el);

    this.svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg') as SVGSVGElement;
    this.svg.setAttribute('class', 'mega-rail-bands');
    this.svg.setAttribute('aria-hidden', 'true');
    document.body.appendChild(this.svg);
    this.overlay = createBandOverlay(this.svg, () => this.provideBands(), {
      classPrefix: 'mega-link',
      listenTo: [anchorScroller, this.cards, s.colsEl],
      observe: [scopeEl, this.el],
      beforeDraw: level === 0 ? () => this.followStep() : undefined,
    });

    this.io = new IntersectionObserver((records) => {
      for (const r of records) {
        if (r.isIntersecting) this.visible.add(r.target);
        else this.visible.delete(r.target);
      }
      this.overlay.redraw();
    }, { root: anchorScroller, rootMargin: '10% 0px 10% 0px' });

    this.mo = new MutationObserver(() => this.scheduleRescan());
    this.mo.observe(scopeEl, { childList: true, subtree: true });

    // The reader took this column: stop following until they scroll the text again.
    const take = (): void => { this.following = false; };
    for (const t of ['wheel', 'touchstart', 'pointerdown', 'keydown'] as const) {
      this.cards.addEventListener(t, take, { passive: true });
      this.cleanups.push(() => this.cards.removeEventListener(t, take));
    }
    const onCards = (e: Event): void => { void handleCardsClick(this, e as MouseEvent); };
    this.cards.addEventListener('click', onCards);
    this.cleanups.push(() => this.cards.removeEventListener('click', onCards));
    // A highlight card's delete / hide: the container's handler (same confirm, same calls,
    // same failure dialog); afterwards the card goes instead of a container layer.
    void import('../hyperlitContainer/contentTypes/hyperlightHandler').then(({ attachHighlightDeleteHandler }) => {
      attachHighlightDeleteHandler(this.cards, (id) => this.dropHighlight(id), (el, type, fn) => {
        el.addEventListener(type, fn);
        this.cleanups.push(() => el.removeEventListener(type, fn));
      });
    });

    if (level === 0) {
      const onText = (): void => {
        if (this.quiet) return;
        this.following = true;
        this.chasing = true;
        // The overlay redraws on this scroll too; its beforeDraw takes the follow step.
        this.overlay.redraw();
      };
      anchorScroller.addEventListener('scroll', onText, { passive: true });
      this.cleanups.push(() => anchorScroller.removeEventListener('scroll', onText));
    }

    this.rescan();
    void this.loadRecords();
  }

  destroy(): void {
    clearTimeout(this.quietTimer);
    this.cleanups.forEach((fn) => fn());
    this.io.disconnect();
    this.mo.disconnect();
    this.overlay.destroy();
    if (this.renderQueued) cancelAnimationFrame(this.renderQueued);
    if (this.rescanTimer) clearTimeout(this.rescanTimer);
    for (const entry of this.entries.values()) void unloadSubBook(entry);
    this.svg.remove();
    this.el.remove();
  }

  // ── entries ──

  private ensureEntry(kind: AnchorKind, key: string, id: string): Entry {
    let entry = this.entries.get(key);
    if (!entry) {
      entry = {
        key, kind, id, order: Infinity, at: Infinity, record: null, els: new Set(), card: null,
        expanded: false, building: null, subBookId: null, subBookEl: null,
      };
      this.entries.set(key, entry);
    }
    if (kind === 'citation' && !entry.record) entry.record = this.bib.get(id) || null;
    return entry;
  }

  /** Whole-book entries from IndexedDB, in reading order. */
  async loadRecords(force = false): Promise<void> {
    if (this.recordsLoaded && !force) return;
    if (this.loadingRecords) return this.loadingRecords;
    this.loadingRecords = (async () => {
      mark(`mega:records-start:L${this.level}`);
      try {
        const [{ openDatabase, getNodesFromIndexedDB }, { applyGateFilter }, { asBookId }] = await Promise.all([
          import('../indexedDB/index'),
          import('../components/utilities/gateFilter'),
          import('../utilities/idHelpers'),
        ]);
        const db = await openDatabase();
        mark(`mega:records-modules:L${this.level}`);
        const range = IDBKeyRange.bound([this.bookId, ''], [this.bookId, '\uffff']);
        const [hls, hcs, fns, refs] = await Promise.all([
          idbGetAll(db, 'hyperlights', range),
          idbGetAll(db, 'hypercites', range),
          idbGetAll(db, 'footnotes', range),
          idbGetAll(db, 'bibliography', range),
        ]);
        for (const r of refs) if (typeof r.referenceId === 'string') this.bib.set(r.referenceId, r);
        for (const e of this.entries.values()) if (e.kind === 'citation' && !e.record) e.record = this.bib.get(e.id) || null;
        const visibleHls = (applyGateFilter(hls.filter((h) => !h.hidden), 'hyperlight') as Rec[]) || [];
        const visibleHcs = (applyGateFilter(hcs, 'hypercite') as Rec[]) || [];

        const nodes = (await getNodesFromIndexedDB(asBookId(this.bookId))) as Array<{ startLine?: unknown; node_id?: unknown; footnotes?: unknown; content?: unknown }> | null;
        // node_id → startLine: a highlight / hypercite records its offset per node_id.
        const lineOf = new Map<string, number>();
        for (const n of nodes || []) if (typeof n.node_id === 'string') lineOf.set(n.node_id, num(n.startLine));
        const placeFromRecord = (e: Entry, r: Rec): void => {
          const cd = r.charData as Record<string, { charStart?: unknown }> | undefined;
          let placed = false;
          if (cd && typeof cd === 'object') {
            for (const [nid, cr] of Object.entries(cd)) {
              const line = lineOf.get(nid);
              if (line === undefined) continue;
              place(e, line, num(cr?.charStart));
              placed = true;
            }
          }
          if (!placed) place(e, num(r.startLine), Infinity);
        };

        for (const h of visibleHls) {
          const id = String(h.hyperlight_id || '');
          if (!id) continue;
          const e = this.ensureEntry('highlight', `hl:${id}`, id);
          e.record = h;
          placeFromRecord(e, h);
        }
        for (const h of visibleHcs) {
          const id = String(h.hyperciteId || '');
          if (!id) continue;
          const e = this.ensureEntry('hypercite', `hc:${id}`, id);
          e.record = h;
          placeFromRecord(e, h);
        }

        mark(`mega:records-annotations:L${this.level}`);
        // A footnote's place is the node that cites it, at its marker.
        const fnLine = new Map<string, number>();
        const fnAt = new Map<string, number>();
        for (const n of nodes || []) {
          if (!Array.isArray(n.footnotes)) continue;
          for (const ref of n.footnotes) {
            const fid = typeof ref === 'string' ? ref : (ref as { id?: string })?.id;
            if (fid && !fnLine.has(fid)) {
              fnLine.set(fid, num(n.startLine));
              fnAt.set(fid, typeof n.content === 'string' ? markerOffset(n.content, fid) : Infinity);
            }
          }
        }
        for (const f of fns) {
          const id = String(f.footnoteId || '');
          if (!id) continue;
          // Only footnotes the text actually cites (when we know what it cites).
          if (fnLine.size && !fnLine.has(id) && !this.entries.has(`fn:${id}`)) continue;
          const e = this.ensureEntry('footnote', `fn:${id}`, id);
          e.record = f;
          place(e, fnLine.get(id) ?? Infinity, fnAt.get(id) ?? Infinity);
        }
        this.recordsLoaded = true;
        // Cards built from rendered anchors before their record arrived show a bare number.
        for (const e of this.entries.values()) if (e.card && e.record && !e.expanded) refreshSummary(e);
        mark(`mega:records-end:L${this.level}`);
      } catch (err) {
        log.warn('Mega rail: could not list the book\'s annotations', FILE, err);
      } finally {
        this.loadingRecords = null;
        this.scheduleRender();
      }
    })();
    return this.loadingRecords;
  }

  scheduleRescan(): void {
    if (this.rescanTimer) return;
    this.rescanTimer = window.setTimeout(() => {
      this.rescanTimer = 0;
      this.rescan();
    }, 150);
  }

  /** Track rendered anchors in scope (chunks load and unload; nested scopes render lazily). */
  private rescan(): void {
    for (const entry of this.entries.values()) {
      for (const el of entry.els) {
        if (!el.isConnected || !this.scopeEl.contains(el)) {
          entry.els.delete(el);
          this.visible.delete(el);
          this.io.unobserve(el);
        }
      }
    }
    let added = 0;
    let unknown = false;
    for (const el of this.scopeEl.querySelectorAll(ANCHOR_SELECTOR)) {
      if (this.elKeys.has(el)) continue;
      // Anchors inside a NESTED sub-book belong to that sub-book's column, not this one.
      const owner = el.closest('.sub-book-content[data-book-id]');
      if (owner && owner !== this.scopeEl && this.scopeEl.contains(owner)) continue;
      const keys = anchorKeys(el);
      if (!keys.length) continue;
      const order = nodeOrder(el);
      for (const k of keys) {
        const entry = this.ensureEntry(k.kind, k.key, k.id);
        entry.els.add(el);
        placeAt(entry, order, el);
        if (!entry.record && (k.kind === 'highlight' || k.kind === 'footnote')) unknown = true;
      }
      this.elKeys.set(el, keys.map((k) => k.key));
      this.io.observe(el);
      added++;
    }
    this.followList = null;
    if (added) verbose.content(`Mega rail L${this.level}: tracking ${added} new anchors`, FILE);
    // A new annotation (just created) has no record yet — re-read the store.
    if (unknown && this.recordsLoaded) void this.loadRecords(true);
    this.scheduleRender();
  }

  // ── render ──

  scheduleRender(): void {
    if (this.renderQueued) return;
    this.renderQueued = requestAnimationFrame(() => {
      this.renderQueued = 0;
      this.render();
    });
  }

  private listed(): Entry[] {
    const filters = state?.filters;
    const list = [...this.entries.values()].filter((e) =>
      (!filters || filters.has(e.kind)) && (e.record || [...e.els].some((el) => el.isConnected)));
    list.sort((a, b) => a.order - b.order || a.at - b.at || a.key.localeCompare(b.key));
    return list;
  }

  render(): void {
    this.followList = null;
    const wanted = this.listed().map((entry) => {
      const card = ensureCard(entry);
      card.classList.toggle('is-pinned', this.pinnedSet.has(entry.key));
      return card;
    });
    if (!wanted.length) {
      const empty = document.createElement('p');
      empty.className = 'mega-rail-empty';
      empty.textContent = this.recordsLoaded ? 'Nothing to show here.' : 'Loading…';
      this.cards.replaceChildren(empty);
      this.overlay.redraw();
      return;
    }
    this.cards.querySelector(':scope > .mega-rail-empty')?.remove();
    // Reconcile in place — cards inserted above the reader's view don't move what they are
    // looking at (native scroll anchoring holds the column's position).
    const current = Array.from(this.cards.children) as HTMLElement[];
    const same = current.length === wanted.length && current.every((c, i) => c === wanted[i]);
    if (!same) {
      const keep = new Set(wanted);
      current.forEach((c) => { if (!keep.has(c)) c.remove(); });
      wanted.forEach((card, i) => {
        if (this.cards.children[i] !== card) this.cards.insertBefore(card, this.cards.children[i] || null);
      });
    }
    this.overlay.redraw();
    if (!this.firstRendered) {
      this.firstRendered = true;
      mark(`mega:cards-first:L${this.level}`);
    }
  }

  /** Re-derive card labels (footnote numbers arrive with the numbering service). */
  relabel(): void {
    for (const entry of this.entries.values()) {
      if (entry.kind !== 'footnote' || !entry.card) continue;
      const kind = entry.card.querySelector('.mega-card-kind');
      if (kind) kind.textContent = `Footnote ${footnoteNumber(entry)}`.trim();
    }
  }

  pin(key: string | null): void {
    this.pinAll(key ? [key] : []);
  }

  /** Pin several cards at once (the first is the primary); [] unpins. */
  pinAll(keys: string[]): void {
    this.pinned = keys[0] ?? null;
    this.pinnedSet = new Set(keys);
    for (const entry of this.entries.values()) entry.card?.classList.toggle('is-pinned', this.pinnedSet.has(entry.key));
    this.overlay.redraw();
  }

  /**
   * EVERY annotation at a clicked spot, innermost first: overlapping highlights (one mark, several
   * ids), a footnote marker inside a highlight, a highlight inside a cited passage… The container
   * shows them all in one panel; here each has its card, and all of them open together.
   */
  entriesAt(el: Element): Entry[] {
    const out: Entry[] = [];
    const seen = new Set<string>();
    for (let a: Element | null = el; a && a !== this.scopeEl; a = a.parentElement) {
      if (a !== el && !a.matches(ANCHOR_SELECTOR)) continue;
      for (const k of anchorKeys(a)) {
        if (seen.has(k.key)) continue;
        seen.add(k.key);
        const entry = this.ensureEntry(k.kind, k.key, k.id);
        entry.els.add(a);
        placeAt(entry, nodeOrder(a), a);
        out.push(entry);
      }
    }
    return out;
  }

  // ── align (a card clicked → its anchor in the text comes level with it) ──

  /**
   * Scroll the text this column annotates so `entry`'s anchor sits level with its card — the card
   * stays where the reader clicked it and the text comes to it (the /q/ reading: scroll the notes,
   * click one, see its place in the text). The column must not then "follow" the text scroll it
   * just caused, which used to move the clicked card away and put the next one under the pointer.
   * An anchor not rendered yet (the list holds the whole book) is navigated to first.
   */
  async alignTo(entry: Entry): Promise<void> {
    const card = entry.card;
    if (!card?.isConnected) return;
    this.following = false;
    this.hush();
    let el = [...entry.els].find((x) => x.isConnected && this.scopeEl.contains(x)) || null;
    if (!el && this.level === 0) el = await this.bringIntoText(entry);
    if (!el || !card.isConnected) return;
    const rects = el.getClientRects();
    const top = (rects[0] || el.getBoundingClientRect()).top;
    const delta = top - card.getBoundingClientRect().top;
    if (Math.abs(delta) < 2) return;
    this.hush();
    this.anchorScroller.scrollBy({ top: delta, behavior: 'smooth' });
  }

  /** Quiet until the text has stopped moving (each scroll event pushes the end back). */
  private hush(): void {
    this.quiet = true;
    const settle = (): void => {
      clearTimeout(this.quietTimer);
      this.quietTimer = window.setTimeout(() => {
        this.quiet = false;
        this.anchorScroller.removeEventListener('scroll', settle);
      }, 250);
    };
    this.anchorScroller.addEventListener('scroll', settle, { passive: true });
    this.cleanups.push(() => this.anchorScroller.removeEventListener('scroll', settle));
    settle();
  }

  /** Navigate the reader to an anchor that isn't rendered yet; resolves with it (or null). */
  private async bringIntoText(entry: Entry): Promise<Element | null> {
    // A citation's card is ONE occurrence: go to its paragraph (the work's id is every one).
    const targetId = entry.kind === 'citation'
      ? citationNodeOf(entry.key) || entry.id
      : entry.kind === 'hypercite' && entry.key.startsWith('hcc:') ? null : entry.id;
    if (!targetId) return null;
    try {
      const [{ currentLazyLoader }, { navigateToInternalId }] = await Promise.all([
        import('../pageLoad/currentLazyLoaderState'),
        import('../scrolling/internalNav'),
      ]);
      if (!currentLazyLoader) return null;
      this.hush();
      await navigateToInternalId(targetId, currentLazyLoader, false, null, { suppressContainerOpen: true });
    } catch (err) {
      log.warn('Mega rail: could not bring the annotation into the text', FILE, err);
      return null;
    }
    for (let i = 0; i < 20; i++) {
      this.rescan();
      const el = [...entry.els].find((x) => x.isConnected);
      if (el) return el;
      await new Promise((r) => setTimeout(r, 100));
    }
    return null;
  }

  // ── follow (column 0 only, text scroll only) ──

  /** Anchors (document order) that have a card passing the filters — rebuilt when dirty. */
  private followList: Array<{ el: Element; card: HTMLElement }> | null = null;

  private followAnchors(): Array<{ el: Element; card: HTMLElement }> {
    if (this.followList) return this.followList;
    const filters = state?.filters;
    const list: Array<{ el: Element; card: HTMLElement }> = [];
    const seen = new Set<HTMLElement>();
    for (const el of this.scopeEl.querySelectorAll(ANCHOR_SELECTOR)) {
      const card = (this.elKeys.get(el) || [])
        .map((k) => this.entries.get(k))
        .filter((e): e is Entry => !!e && (!filters || filters.has(e.kind)))
        .map((e) => e.card)
        .find((c) => c?.isConnected);
      // ONE entry per card, at the annotation's START: a highlight split into several marks
      // (across paragraphs, around other annotations) otherwise gave interpolation segments
      // between two pieces of the SAME card, where the card stood still and then leapt.
      if (card && !seen.has(card)) { seen.add(card); list.push({ el, card }); }
    }
    this.followList = list;
    return list;
  }

  /**
   * One step of the rail following the text (called by the overlay before it draws, so the
   * move and the bands land in one frame).
   *
   * The text is MAPPED onto the cards continuously, like a markdown preview: at the reading
   * line, find the annotation just above it (A) and just below it (B), how far the text is from
   * A to B, and put the rail the same fraction of the way from A's card to B's. Cards are packed
   * while annotations in the text are spread out, so the old rule (lock the lead card level with
   * its marker) drifted with the text and then jumped BACK each time the lead changed — the rail
   * went up and down and never settled. This mapping is monotonic (the rail only ever moves the
   * way you scroll) and continuous across a lead change.
   */
  private followStep(): void {
    if (!this.following || !this.chasing) return;
    const list = this.followAnchors();
    if (!list.length) { this.chasing = false; return; }
    // The line both sides are matched at: the READING line, FOLLOW_LINE of the way down the
    // part of the screen both share (the chips row sits above the cards). Matching at the TOP
    // line parked cards for annotations already scrolled past (a long highlight starting above
    // the screen) at the top of the rail and pushed the cards of what is on screen off it.
    const textBox = this.anchorScroller.getBoundingClientRect();
    const cardsBox = this.cards.getBoundingClientRect();
    const top = Math.max(textBox.top, cardsBox.top);
    const ref = top + (Math.min(textBox.bottom, cardsBox.bottom) - top) * FOLLOW_LINE;
    const topOf = (i: number): number => {
      const x = list[i]!;
      if (!x.el.isConnected) this.followList = null;
      return x.el.getBoundingClientRect().top;
    };
    // Last annotation starting at or above the line (binary search — tops ascend in document order).
    let lo = 0;
    let hi = list.length - 1;
    let i = -1;
    while (lo <= hi) {
      const mid = (lo + hi) >> 1;
      if (topOf(mid) <= ref) { i = mid; lo = mid + 1; } else hi = mid - 1;
    }
    let cardY: number;
    if (i < 0) {
      // Above the first annotation: its card stays level with it.
      cardY = list[0]!.card.getBoundingClientRect().top - (topOf(0) - ref);
    } else if (i === list.length - 1) {
      cardY = list[i]!.card.getBoundingClientRect().top - (topOf(i) - ref);
    } else {
      const aTop = topOf(i);
      const bTop = topOf(i + 1);
      const aCard = list[i]!.card.getBoundingClientRect().top;
      const bCard = list[i + 1]!.card.getBoundingClientRect().top;
      const f = bTop > aTop ? Math.min(1, Math.max(0, (ref - aTop) / (bTop - aTop))) : 0;
      cardY = aCard + f * (bCard - aCard);
    }
    const delta = cardY - ref;
    const before = this.cards.scrollTop;
    if (Math.abs(delta) < 1) { this.chasing = false; return; }
    // Tracking is exact; only a long way off (the reader had scrolled the rail elsewhere)
    // does it glide over a few frames instead of leaping.
    this.cards.scrollTop = before + (Math.abs(delta) > FOLLOW_GLIDE_FROM ? delta * FOLLOW_EASE : delta);
    // Hit the end of the rail (it can't scroll further): stop rather than spin.
    if (this.cards.scrollTop === before) { this.chasing = false; return; }
    this.overlay.redraw();
  }

  // ── bands ──

  private provideBands(): BandFrame | null {
    if (document.body.classList.contains('mega-rail-collapsed')) return null;
    // The rail scrolls sideways when nesting runs deep: only columns in view draw bands.
    const cols = state?.colsEl.getBoundingClientRect();
    const leftX = this.parent
      ? this.parent.column.cards.getBoundingClientRect().right
      : this.scopeEl.getBoundingClientRect().right + 6;
    const rightX = this.cards.getBoundingClientRect().left;
    const filters = state?.filters;
    // ONE band per annotation, not per rendered element: where hypercites overlap, one passage
    // renders as several <u> pieces (before / inside / after the overlap — the overlap piece
    // carries every id in data-overlapping), and a band per piece drew three lines into one card.
    // Group the on-screen pieces by key: one band each (a passage from the end of its FIRST line,
    // a marker out of its end).
    const byKey = new Map<string, Element[]>();
    for (const el of this.visible) {
      if (!el.isConnected) continue;
      for (const key of this.elKeys.get(el) || []) {
        const list = byKey.get(key);
        if (list) list.push(el);
        else byKey.set(key, [el]);
      }
    }
    const pairs: BandPair[] = [];
    for (const [key, els] of byKey) {
      const entry = this.entries.get(key);
      const card = entry?.card;
      if (!entry || !card?.isConnected || (filters && !filters.has(entry.kind))) continue;
      els.sort(docOrder);
      const st = this.pinnedSet.size ? (this.pinnedSet.has(key) ? 'active' : 'muted') : '';
      if (key.startsWith('hl:') || key.startsWith('hc:')) {
        // A PASSAGE (highlight, cited underline) can run for lines, paragraphs even: its band
        // reaches the END OF ITS FIRST LINE of text (the ragged right edge of that line, not the
        // column's edge) — where you start reading it — tracked even when that line is in an
        // earlier paragraph than the pieces on screen. It used to grow out of the end of the
        // LAST line, which read as pointing at the passage's end.
        const start = [...entry.els].filter((el) => el.isConnected && this.scopeEl.contains(el)).sort(docOrder)[0] || els[0]!;
        const first = start.getClientRects()[0] || start.getBoundingClientRect();
        pairs.push({
          id: key,
          a: new DOMRect(first.left, first.top, first.width, first.height),
          b: card.getBoundingClientRect(),
          state: st,
          leader: { x: first.right, top: first.top, bottom: first.bottom },
        });
        continue;
      }
      // A marker (footnote, citation, ↗) is a spot on one line: the band runs out of it.
      pairs.push({ id: key, a: unionRect(els), b: card.getBoundingClientRect(), state: st, leader: leaderFor(els[els.length - 1]!) });
    }
    return { leftX, rightX, pairs, clipX: cols ? { min: this.parent ? cols.left : 0, max: cols.right } : null };
  }

  /** A highlight was deleted from its card: close what hangs off it and drop the card. */
  async dropHighlight(id: string): Promise<void> {
    const entry = this.entries.get(`hl:${id}`);
    if (entry) {
      await collapseCard(this, entry);
      entry.card?.remove();
      this.entries.delete(entry.key);
      if (this.pinned === entry.key) this.pin(null);
    }
    this.scheduleRescan();
  }

  /** The entry an anchor element maps to (its first key). */
  entryForElement(el: Element): Entry | null {
    if (!this.elKeys.has(el)) this.rescan();
    const keys = this.elKeys.get(el) || anchorKeys(el).map((k) => k.key);
    for (const k of keys) {
      const e = this.entries.get(k);
      if (e) return e;
    }
    const first = anchorKeys(el)[0];
    if (!first) return null;
    const entry = this.ensureEntry(first.kind, first.key, first.id);
    entry.els.add(el);
    placeAt(entry, nodeOrder(el), el);
    return entry;
  }

  entryFor(kind: AnchorKind, id: string): Entry {
    const prefix = { footnote: 'fn', highlight: 'hl', hypercite: 'hc', citation: 'cit' }[kind];
    return this.ensureEntry(kind, `${prefix}:${id}`, id);
  }
}

// ─── public API ─────────────────────────────────────────────

export function isMegaRailActive(): boolean {
  return !!state;
}

export function initMegaRail(): void {
  if (!isMegaEmbed()) return;
  mark('mega:rail-init');
  destroyMegaRail();

  const main = document.querySelector('.main-content') as HTMLElement | null;
  const scroller = (main?.closest('.reader-content-wrapper') as HTMLElement | null) || null;
  if (!main || !scroller) {
    log.warn('Mega rail: no reader content to attach to', FILE);
    return;
  }

  document.body.classList.add('mega-embed');
  document.body.style.setProperty('--mega-cols', '1');
  void import('../footnotes/FootnoteNumberingService').then((m) => {
    footnoteNumbering = m as unknown as { getDisplayNumber: (id: string) => unknown };
    state?.columns.forEach((c) => c.relabel());
  });
  // What expanding / editing a card needs, fetched while the reader is idle — so the FIRST
  // card, highlight or footnote doesn't wait on a module graph (seconds on an unbundled dev
  // server). All already part of the reader; this only moves when they load.
  const preload = (): void => {
    void Promise.all([
      import('../hyperlitContainer/contentBuild'),
      import('../hyperlitContainer/detection'),
      import('../hyperlitContainer/subBookLoader'),
      import('../hyperlitContainer/editMode'),
      import('../divEditor/index'),
      import('../editToolbar/index'),
      import('../paste/index'),
      import('../integrity/verifier'),
    ]).catch(() => { /* loaded on demand instead */ });
  };
  if ('requestIdleCallback' in window) {
    const h = window.requestIdleCallback(preload, { timeout: 4000 });
    cancelPreload = () => window.cancelIdleCallback(h);
  } else {
    const h = setTimeout(preload, 2000);
    cancelPreload = () => clearTimeout(h);
  }

  const rail = document.createElement('aside');
  rail.id = 'mega-rail';
  rail.setAttribute('aria-label', 'Connections');
  rail.setAttribute('translate', 'no');

  const filters = loadFilters();
  const chips = document.createElement('div');
  chips.className = 'mega-rail-chips';
  chips.setAttribute('role', 'toolbar');
  chips.setAttribute('aria-label', 'Show connections');
  // Minimise / expand the whole rail at any time (a thin strip, like the host's library).
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.className = 'mega-rail-toggle';
  chips.appendChild(toggle);
  const syncToggle = (): void => {
    const min = document.body.classList.contains('mega-rail-collapsed');
    // Not a sidebar arrow (the panel isn't at the page's edge): arrows pointing OUT from a
    // centre line to expand it, IN to it to minimise.
    toggle.innerHTML = min ? TOGGLE_EXPAND_SVG : TOGGLE_MINIMISE_SVG;
    toggle.setAttribute('aria-expanded', String(!min));
    toggle.title = min ? 'Show notes' : 'Minimise notes';
    toggle.setAttribute('aria-label', toggle.title);
  };
  syncToggle();
  const toggleObserver = new MutationObserver(syncToggle);
  toggleObserver.observe(document.body, { attributes: true, attributeFilter: ['class'] });
  toggle.addEventListener('click', () => void setRailMinimised(!document.body.classList.contains('mega-rail-collapsed')));
  for (const kind of ANCHOR_KINDS) {
    const chip = document.createElement('button');
    chip.type = 'button';
    chip.className = `mega-rail-chip mega-kind-${kind}`;
    chip.dataset.kind = kind;
    chip.textContent = ANCHOR_LABELS[kind];
    chip.setAttribute('aria-pressed', String(filters.has(kind)));
    chips.appendChild(chip);
  }

  const colsEl = document.createElement('div');
  colsEl.className = 'mega-rail-cols';
  const edge = document.createElement('div');
  edge.className = 'mega-rail-resize';
  rail.append(edge, chips, colsEl);
  document.body.appendChild(rail);

  state = { main, scroller, rail, colsEl, columns: [], filters, edit: null, teardown: [() => toggleObserver.disconnect()] };
  state.columns.push(new Column(0, main.id, main, scroller, null, ''));
  railWaiters.splice(0).forEach((w) => w());
  // The reader's text-width setting is an inline max-width on the wrapper — mirror it for the
  // mega layout rule (megaRail.css), which must cap it at the room beside the rail.
  // Resolved to px INSIDE the text box, so a `ch` width uses the text's own font.
  const mirrorTextWidth = (): void => {
    const probe = document.createElement('div');
    probe.setAttribute('aria-hidden', 'true');
    probe.style.cssText = `position:absolute;visibility:hidden;height:0;max-width:none;width:${scroller.style.maxWidth || 'var(--content-width, 38ch)'}`;
    scroller.appendChild(probe);
    const px = Math.round(probe.getBoundingClientRect().width);
    probe.remove();
    if (px > 0) document.body.style.setProperty('--mega-text-max', `${px}px`);
    else document.body.style.removeProperty('--mega-text-max');
  };
  mirrorTextWidth();
  const widthObserver = new MutationObserver(mirrorTextWidth);
  widthObserver.observe(scroller, { attributes: true, attributeFilter: ['style'] });
  state.teardown.push(() => {
    widthObserver.disconnect();
    document.body.style.removeProperty('--mega-text-max');
  });

  // Tell the host how wide this column must be whenever the rail opens / closes / gains a column.
  const needObserver = new MutationObserver(() => scheduleNeed());
  needObserver.observe(document.body, { attributes: true, attributeFilter: ['class', 'style'] });
  window.addEventListener('resize', scheduleNeed);
  state.teardown.push(() => {
    needObserver.disconnect();
    window.removeEventListener('resize', scheduleNeed);
    lastNeed = -1;
    postToMegaHost({ type: 'mega:need', width: 0 });
  });
  scheduleNeed();
  // Lifts the reader page's parse-time guard on hypercite links (reader.blade.php).
  (window as unknown as { __megaRailReady?: boolean }).__megaRailReady = true;

  const onChips = (e: Event): void => {
    const chip = (e.target as Element).closest('.mega-rail-chip') as HTMLElement | null;
    if (!chip || !state) return;
    const kind = chip.dataset.kind as AnchorKind;
    if (state.filters.has(kind)) state.filters.delete(kind);
    else state.filters.add(kind);
    chip.setAttribute('aria-pressed', String(state.filters.has(kind)));
    saveFilters(state.filters);
    state.columns.forEach((c) => c.scheduleRender());
  };
  chips.addEventListener('click', onChips);

  const onMessage = (e: MessageEvent): void => {
    if (e.origin !== window.location.origin || !isMegaMessage(e.data)) return;
    if (e.data.type === 'mega:rail') {
      if (typeof e.data.collapsed === 'boolean') document.body.classList.toggle('mega-rail-collapsed', e.data.collapsed);
      state?.columns.forEach((c) => c.overlay.redraw());
      if (Array.isArray(e.data.openBooks)) openBooks = e.data.openBooks.filter((b) => typeof b === 'string');
    } else if (e.data.type === 'mega:reveal') {
      void revealInText(e.data.elementId || null, e.data.selector || null);
    } else if (e.data.type === 'mega:connected') {
      connectAnswers.get(String(e.data.requestId))?.(e.data.connected === true);
    }
  };
  window.addEventListener('message', onMessage);

  // The list is built from IndexedDB, which only holds the whole book once the background
  // download finishes — re-read when THIS book's download reports (filtered by bookId: a
  // download of another book can outlive a navigation).
  const onDownloaded = (e: Event): void => {
    const bookId = (e as CustomEvent<{ bookId?: string }>).detail?.bookId;
    if (state && bookId === state.main.id) void state.columns[0]?.loadRecords(true);
  };
  window.addEventListener('backgroundDownloadComplete', onDownloaded);

  // Column width: drag the rail's left edge (persisted per device; every column shares it).
  const savedW = loadWidth(RAIL_WIDTH_KEY);
  if (savedW) document.body.style.setProperty('--mega-rail-w', `${savedW}px`);
  let startW = 0;
  const stopSplitter = makeSplitter(edge, {
    label: 'Resize connections',
    begin: () => {
      startW = parseFloat(document.body.style.getPropertyValue('--mega-rail-w'))
        || state?.columns[0]?.el.getBoundingClientRect().width || 0;
    },
    drag: (dx) => {
      const n = state?.columns.length || 1;
      const w = Math.max(220, Math.min(window.innerWidth * 0.6, startW - dx / n));
      document.body.style.setProperty('--mega-rail-w', `${Math.round(w)}px`);
      state?.columns.forEach((c) => c.overlay.redraw());
    },
    // Save the value we SET (--mega-rail-w), not a rendered width (borders / the fit-to-screen
    // shrink would creep into the saved preference).
    end: () => saveWidth(RAIL_WIDTH_KEY, parseFloat(document.body.style.getPropertyValue('--mega-rail-w')) || null),
    reset: () => {
      document.body.style.removeProperty('--mega-rail-w');
      saveWidth(RAIL_WIDTH_KEY, null);
      state?.columns.forEach((c) => c.overlay.redraw());
    },
  });

  // If the real container opens (AI-brain answers still use it), save any card edit first;
  // when it closes, what it touched may have changed — re-read every column.
  const container = document.getElementById('hyperlit-container');
  let wasOpen = !!container?.classList.contains('open');
  const containerObserver = new MutationObserver(() => {
    const open = !!container?.classList.contains('open');
    if (!wasOpen && open) void exitCardEdit();
    if (wasOpen && !open) state?.columns.forEach((c) => void c.loadRecords(true));
    wasOpen = open;
  });
  if (container) containerObserver.observe(container, { attributes: true, attributeFilter: ['class'] });

  state.teardown.push(
    stopSplitter,
    () => containerObserver.disconnect(),
    () => chips.removeEventListener('click', onChips),
    () => window.removeEventListener('message', onMessage),
    () => window.removeEventListener('backgroundDownloadComplete', onDownloaded),
  );

  // Sideways swipes belong to the HOST's row of columns (see sidewaysWheel).
  window.addEventListener('wheel', sidewaysWheel, { capture: true, passive: false });
  state.teardown.push(() => window.removeEventListener('wheel', sidewaysWheel, { capture: true }));

  holdHashTarget(main);
  postToMegaHost({ type: 'mega:ready', book: main.id });
  log.init('Mega rail mounted', FILE);
}

/**
 * A mostly-sideways wheel / trackpad swipe anywhere in this frame scrolls the HOST's row of
 * columns (mega:scroll), unless something under the pointer can itself scroll that way (a wide
 * table, a code block). Without it a swipe over the rail — a nested note three columns deep
 * included — moved nothing: the rail's scrollers contain overscroll, so it never chained out of
 * the frame. preventDefault also stops the browser reading the swipe as back / forward.
 */
function sidewaysWheel(e: WheelEvent): void {
  const unit = e.deltaMode === 1 ? 16 : e.deltaMode === 2 ? window.innerWidth : 1;
  const dx = e.deltaX * unit;
  const dy = e.deltaY * unit;
  // Shift+wheel is a sideways scroll on a mouse.
  const sideways = Math.abs(dx) > Math.abs(dy) ? dx : (e.shiftKey && !dx ? dy : 0);
  if (!sideways || e.ctrlKey) return;
  for (let el = e.target instanceof Element ? e.target : null; el; el = el.parentElement) {
    const room = el.scrollWidth - el.clientWidth;
    if (room <= 2) continue;
    const ox = getComputedStyle(el).overflowX;
    if (ox !== 'auto' && ox !== 'scroll') continue;
    if (sideways < 0 ? el.scrollLeft > 0 : el.scrollLeft < room - 1) return;
  }
  e.preventDefault();
  postToMegaHost({ type: 'mega:scroll', dx: sideways });
}

/**
 * A column opened AT a passage (`/book#hypercite_…` — "See in source text", a citer, a
 * restored stack): the reader's own load-time hash navigation lands on it, but the column is
 * still settling — the host widens / narrows it while rails open (mega:need), the row scrolls,
 * and every width change reflows each paragraph above the passage, carrying it off-screen
 * (measured: line 901 of a long book gone after one width change). Once the passage renders,
 * hold it like a reveal: re-centred on resize and when scrolling settles out of view, until the
 * reader takes over or 8s pass.
 */
function holdHashTarget(main: HTMLElement): void {
  let id = '';
  try { id = decodeURIComponent(window.location.hash.slice(1)); } catch { return; }
  if (!/^(hypercite_|HL_)|^\d+(\.\d+)?$/.test(id)) return;
  const started = Date.now();
  let timer = 0;
  const stop = (): void => {
    clearTimeout(timer);
    for (const ev of REVEAL_RELEASE_EVENTS) window.removeEventListener(ev, stop, { capture: true });
  };
  for (const ev of REVEAL_RELEASE_EVENTS) window.addEventListener(ev, stop, { capture: true, passive: true });
  state?.teardown.push(stop);
  const find = (): void => {
    if (!state || state.main !== main) return stop();
    const el = hyperciteParts(main, id)[0] || (main.querySelector(`[id="${cssEscape(id)}"]`) as Element | null);
    if (el) {
      stop();
      const r = el.getBoundingClientRect();
      if (r.bottom <= 0 || r.top >= window.innerHeight) el.scrollIntoView({ block: 'center' });
      holdReveal(el);
      return;
    }
    if (Date.now() - started < 15000) timer = window.setTimeout(find, 200);
    else stop();
  };
  // After the reader's own navigation has had its turn (it scrolls to the target itself).
  timer = window.setTimeout(find, 300);
}

export function destroyMegaRail(): void {
  // A rail torn down before its idle preload ran (a fast nav; a unit test) must not import the
  // reader's module graph afterwards.
  cancelPreload?.();
  cancelPreload = null;
  if (!state) return;
  const s = state;
  s.teardown.forEach((fn) => fn());
  s.columns.slice().reverse().forEach((c) => c.destroy());
  state = null;
  (window as unknown as { __megaRailReady?: boolean }).__megaRailReady = false;
  s.rail.remove();
  document.body.classList.remove('mega-embed', 'mega-rail-collapsed');
  document.body.style.removeProperty('--mega-rail-w');
  document.body.style.removeProperty('--mega-cols');
}

interface RouteOptions {
  newHighlightIds?: string[];
  isNewFootnote?: boolean;
}

/**
 * The mega-mode branch of `handleUnifiedContentClick`. Returns true when it handled the click
 * (the container must then NOT open).
 *  - a ↗ or an underline in the TEXT → its card (the container's content) — a new book column
 *    opens only from a link in that card; if the other end is already open, its band is lit;
 *  - a ↗ or an underline INSIDE a rail card → followed straight to a book column (host);
 *  - anything clicked / created INSIDE a rail card → the card's sub-book column (nested);
 *  - anything in the text → its card in column 0, expanded and pinned;
 *  - a just-created highlight / footnote → its card, expanded, in edit mode.
 */
export async function routeMegaClick(contentTypes: ContentTypeLike[], element: Element, opts: RouteOptions = {}): Promise<boolean> {
  // A click before the rail has mounted waits for it: falling through would open the container
  // (or follow the link) inside the column, which mega mode never does.
  const s = await railState();
  if (!s) return false;
  const isNew = !!opts.isNewFootnote || !!(opts.newHighlightIds && opts.newHighlightIds.length);
  mark('mega:route-start');

  // A hypercite clicked IN THE TEXT opens its card first — the container's own content, which
  // lists every citer (an overlapped underline can carry several) — and a new book column opens
  // only from a link in that card. If the other end is already open in a column, the band is
  // lit and that book scrolled to it as well (nothing new opens). Inside a rail card the card
  // IS the container, so a hypercite there is followed straight away.
  const inRail = !!element.closest('#mega-rail');
  // A text click that is ONLY a hypercite may be answered by the two books alone; one that also
  // lands on a highlight / footnote / citation shows those cards whatever else happens.
  const linksOnly = !inRail && s.columns[0]!.entriesAt(element).every((e) => e.kind === 'hypercite');
  if (!isNew) {
    const citation = contentTypes.find((ct) => ct.type === 'hypercite-citation');
    if (citation && typeof citation.targetBook === 'string' && citation.targetBook) {
      const target = typeof citation.targetHyperciteId === 'string' ? citation.targetHyperciteId : null;
      const msg = {
        type: 'mega:open' as const,
        book: citation.targetBook,
        target,
        hyperciteId: target,
        fromSelector: target ? `a[href*="#${cssEscape(target)}"]` : null,
        toSelector: target ? `#${cssEscape(target)}` : null,
      };
      // In a note (rail card): followed straight away. From the TEXT: connect-only — the host
      // lights the band if that book is open (it knows; this frame's list can be stale) and
      // says so; then the two books ARE the answer (rail minimised, no card). Otherwise the card.
      if (inRail) {
        postToMegaHost(msg);
        return true;
      }
      if (await askHostToConnect(msg) && linksOnly) {
        await clearAfterFollow(s.columns[0]!);
        return true;
      }
    }
    // An underlined (cited) passage: a citer already open in a column is connected.
    const hc = contentTypes.find((ct) => ct.type === 'hypercite');
    if (hc && typeof hc.hyperciteId === 'string' && (hc.relationshipStatus === 'couple' || hc.relationshipStatus === 'poly')) {
      // An overlapping segment carries every hypercite under it.
      const ids = Array.isArray(hc.hyperciteIds) && hc.hyperciteIds.length ? (hc.hyperciteIds as string[]) : [hc.hyperciteId];
      if (inRail) {
        if (await openCiter(ids, element, 'follow')) return true;
      } else {
        // One citer, already open: the books are the answer (rail minimised, no card). Several
        // (an overlapped passage, a passage cited by several books): connected AND every card
        // shown — the card is the only place listing the others.
        const r = await openCiter(ids, element, 'connect-only');
        if (r === 'connected' && ids.length === 1 && linksOnly) {
          await clearAfterFollow(s.columns[0]!);
          return true;
        }
      }
    }
  }

  // Which column does the clicked element belong to?
  let column: Column;
  if (element.closest('#mega-rail')) {
    const subEl = element.closest('.sub-book-content[data-book-id]') as HTMLElement | null;
    const parentCard = element.closest('.mega-card') as HTMLElement | null;
    const parentColumn = s.columns.find((c) => c.el.contains(element));
    if (!subEl || !parentCard || !parentColumn) return false;
    const parentEntry = parentColumn.entries.get(parentCard.dataset.megaKey || '');
    if (!parentEntry) return false;
    // Creating inside a card being edited: save that edit first (one editor session).
    if (isNew && s.edit) await exitCardEdit('pause');
    mark('mega:route-edit-saved');
    column = openNestedColumn(parentColumn, parentEntry, subEl);
    mark('mega:route-column-open');
  } else {
    column = s.columns[0]!;
  }

  // The annotation(s) to focus: a new one, or EVERYTHING at the clicked spot (innermost first).
  let entries: Entry[];
  if (opts.newHighlightIds && opts.newHighlightIds.length) {
    const fresh = column.entryFor('highlight', opts.newHighlightIds[0]!);
    if (!fresh.els.size) fresh.els.add(element);
    placeAt(fresh, nodeOrder(element), element);
    entries = [fresh];
  } else {
    entries = column.entriesAt(element);
    if (!entries.length) {
      const anchor = classifyUp(element);
      const one = anchor ? column.entryForElement(anchor) : null;
      entries = one ? [one] : [];
    }
  }
  const entry = entries[0];
  if (!entry) return false;

  // Two books open (rails collapsed): a card can only be shown by bringing this rail back.
  if (document.body.classList.contains('mega-rail-collapsed')) {
    document.body.classList.remove('mega-rail-collapsed');
    s.columns.forEach((c) => c.overlay.redraw());
  }
  let filtersChanged = false;
  for (const e of entries) {
    if (s.filters.has(e.kind)) continue;
    s.filters.add(e.kind);
    s.rail.querySelector(`.mega-rail-chip[data-kind="${e.kind}"]`)?.setAttribute('aria-pressed', 'true');
    filtersChanged = true;
  }
  if (filtersChanged) saveFilters(s.filters);
  if (isNew) await column.loadRecords(true);
  mark('mega:route-records');
  column.render();
  column.pinAll(entries.map((e) => e.key));
  column.following = false;
  await expandCard(column, entry, isNew ? 'create' : 'read');
  // Everything else at that spot opens too (overlapping highlights, a footnote in a highlight,
  // an overlapped underline's hypercites — each lists its own citers), all lit, all banded.
  for (const other of entries.slice(1)) {
    if (!other.expanded) await expandCard(column, other, 'read');
  }
  mark('mega:route-expanded');
  entry.card?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  if (isNew) await enterCardEdit(column, entry);
  // A nested column is brought fully on screen once it is BUILT (its card expanded, the editor
  // in) — the scroll at creation can land short when the column's content arrives late.
  if (column.level > 0) column.el.scrollIntoView({ inline: 'end', block: 'nearest', behavior: 'smooth' });
  mark('mega:route-end');
  return true;
}

/** Back-compat name for the first rail's entry point: same as routeMegaClick. */
export async function focusMegaRail(contentTypes: ContentTypeLike[], element: Element | null): Promise<boolean> {
  if (!element) return false;
  return routeMegaClick(contentTypes, element);
}

// ─── nested columns ─────────────────────────────────────────

function openNestedColumn(parentColumn: Column, parentEntry: Entry, subEl: HTMLElement): Column {
  const s = state!;
  const bookId = subEl.getAttribute('data-book-id') || '';
  const idx = s.columns.indexOf(parentColumn);
  const existing = s.columns[idx + 1];
  if (existing && existing.bookId === bookId && existing.scopeEl === subEl) return existing;
  if (existing) {
    // Synchronous teardown of what was open to the right (any edit there was saved above).
    s.columns.splice(idx + 1).reverse().forEach((c) => c.destroy());
  }
  const title = parentEntry.kind === 'footnote'
    ? `In footnote ${footnoteNumber(parentEntry)}`.trim()
    : `In ${ANCHOR_LABELS[parentEntry.kind].replace(/s$/, '').toLowerCase()}`;
  const col = new Column(idx + 1, bookId, subEl, parentColumn.cards, { column: parentColumn, entry: parentEntry }, title);
  s.columns.push(col);
  document.body.style.setProperty('--mega-cols', String(s.columns.length));
  requestAnimationFrame(() => {
    s.colsEl.scrollTo({ left: s.colsEl.scrollWidth, behavior: 'smooth' });
    s.columns.forEach((c) => c.overlay.redraw());
  });
  return col;
}

async function closeColumnsFrom(col: Column | null): Promise<void> {
  const s = state;
  if (!s || !col) return;
  const idx = s.columns.indexOf(col);
  if (idx <= 0) return;
  if (s.edit && s.columns.indexOf(s.edit.column) >= idx) await exitCardEdit();
  s.columns.splice(idx).reverse().forEach((c) => c.destroy());
  document.body.style.setProperty('--mega-cols', String(s.columns.length));
  s.columns.forEach((c) => c.overlay.redraw());
}

/** Nested columns hanging off this entry's card. */
async function closeChildrenOf(column: Column, entry: Entry): Promise<void> {
  const s = state;
  if (!s) return;
  const child = s.columns.find((c) => c.parent?.column === column && c.parent.entry === entry);
  if (child) await closeColumnsFrom(child);
}

// ─── cards ──────────────────────────────────────────────────

/** The compact card (kind + summary), created at once; expanded on demand. */
function ensureCard(entry: Entry): HTMLElement {
  if (entry.card) return entry.card;
  const card = document.createElement('article');
  card.className = `mega-card mega-kind-${entry.kind}`;
  card.dataset.megaKey = entry.key;

  const head = document.createElement('button');
  head.type = 'button';
  head.className = 'mega-card-head';
  head.setAttribute('aria-expanded', 'false');
  const kind = document.createElement('span');
  kind.className = 'mega-card-kind';
  kind.textContent = entry.kind === 'footnote'
    ? `Footnote ${footnoteNumber(entry)}`.trim()
    : ANCHOR_LABELS[entry.kind].replace(/s$/, '');
  const summary = document.createElement('span');
  summary.className = 'mega-card-summary';
  summary.textContent = summaryText(entry);
  head.append(kind, summary);

  const body = document.createElement('div');
  body.className = 'mega-card-body';
  body.hidden = true;

  card.append(head, body);
  entry.card = card;
  return card;
}

function refreshSummary(entry: Entry): void {
  const summary = entry.card?.querySelector('.mega-card-summary');
  if (summary) summary.textContent = summaryText(entry);
}

function summaryText(entry: Entry): string {
  const r = entry.record;
  const el = [...entry.els].find((e) => e.isConnected);
  const clip = (t: string, n = 220): string => (t.length > n ? `${t.slice(0, n - 1)}…` : t);
  if (entry.kind === 'highlight' && r) {
    // The highlighted passage is right there in the text, banded to this card — the card says
    // what it ADDS: the note, or (none written) whose highlight it is.
    const note = textOf(String(r.annotation || ''));
    return clip(note || `${textOf(String(r.creator || '')) || 'Anon'}’s highlight`);
  }
  if (entry.kind === 'citation' && r) {
    // The reference itself (author, title, year) — not the "2008" the text shows.
    const ref = textOf(String(r.content || ''));
    if (ref) return clip(ref);
  }
  if (entry.kind === 'footnote' && r) {
    let preview = r.preview_nodes as unknown;
    if (typeof preview === 'string') {
      try { preview = JSON.parse(preview); } catch { preview = null; }
    }
    const fromPreview = Array.isArray(preview)
      ? preview.map((n: { content?: string }) => n?.content || '').join(' ')
      : '';
    return clip(textOf(fromPreview || String(r.content || '')));
  }
  if (entry.kind === 'hypercite' && r) {
    const cited = Array.isArray(r.citedIN) ? r.citedIN.length : 0;
    const quote = textOf(String(r.hypercitedText || ''));
    return clip(`${quote ? `“${quote}”` : ''}${cited ? ` — cited ${cited === 1 ? 'once' : `${cited} times`}` : ''}`);
  }
  if (entry.key.startsWith('hcc:') && el) {
    // An ↗ is a bare arrow: show the words it follows — what this text quotes from the other book.
    const block = el.closest('[data-node-id]') || el.parentElement;
    if (block) {
      const range = document.createRange();
      range.setStart(block, 0);
      range.setEndBefore(el);
      const before = range.toString().replace(/\s+/g, ' ').trim();
      if (before) return before.length > 160 ? `…${before.slice(-159)}` : before;
    }
  }
  return clip(textOf(el?.textContent || ''));
}

function footnoteNumber(entry: Entry): string {
  const el = [...entry.els].find((e) => e.isConnected);
  const rendered = (el?.textContent || '').trim();
  if (rendered) return rendered;
  const n = footnoteNumbering?.getDisplayNumber(entry.id);
  return n === null || n === undefined ? '' : String(n);
}

/** Expand a card: the container's own content, with the real sub-book for footnotes / notes. */
async function expandCard(column: Column, entry: Entry, mode: 'read' | 'create' = 'read'): Promise<void> {
  const card = ensureCard(entry);
  const body = card.querySelector('.mega-card-body') as HTMLElement;
  entry.expanded = true;
  card.classList.add('is-expanded');
  card.querySelector('.mega-card-head')?.setAttribute('aria-expanded', 'true');
  body.hidden = false;
  if (entry.building) return entry.building;
  if (body.childElementCount && mode === 'read') return;

  entry.building = (async () => {
    try {
      const [{ openDatabase }, detection, { buildUnifiedContent }] = await Promise.all([
        import('../indexedDB/index'),
        import('../hyperlitContainer/detection'),
        import('../hyperlitContainer/contentBuild'),
      ]);
      const db = await openDatabase();
      const ct = await contentTypeFor(column, entry, detection, db);
      const newIds = mode === 'create' && entry.kind === 'highlight' ? [entry.id] : [];
      body.innerHTML = ct ? ((await buildUnifiedContent([ct], newIds, db, false)) as string) : '';
      body.querySelectorAll('hr').forEach((hr) => hr.remove());

      // A citation card's link starts muted + spinning until the container's post-open step
      // checks the target (private-book access, a dead book's surviving ancestor) — the same
      // handler, scoped to this card. Footnotes / highlights attach their editor below instead.
      if (ct && (ct.type === 'hypercite-citation' || ct.type === 'citation')) {
        const { getHandler } = await import('../hyperlitContainer/contentTypes/registry');
        void Promise.resolve(getHandler(ct.type)?.postOpen?.(ct, {
          newHighlightIds: [], focusPreserver: null, skipAutoFocus: true, isNewFootnote: false, db,
          editModeEnabled: false, options: { containerEl: body }, subBookEditor: { attached: true },
        })).catch((err: unknown) => log.error('Mega rail: card post-open failed', FILE, err));
      }

      if (entry.kind === 'footnote' || entry.kind === 'highlight') {
        await loadCardSubBook(column, entry, body, mode);
        const canEdit = mode === 'create' || await mayEdit(column, entry, ct, db);
        if (canEdit) await addEditButton(entry, card);
      }
      column.overlay.redraw();
    } catch (err) {
      log.error('Mega rail: card expand failed', FILE, err);
    } finally {
      entry.building = null;
    }
  })();
  return entry.building;
}

async function collapseCard(column: Column, entry: Entry): Promise<void> {
  if (state?.edit?.entry === entry) await exitCardEdit();
  await closeChildrenOf(column, entry);
  const card = entry.card;
  if (!card) return;
  entry.expanded = false;
  card.classList.remove('is-expanded');
  card.querySelector('.mega-card-head')?.setAttribute('aria-expanded', 'false');
  const body = card.querySelector('.mega-card-body') as HTMLElement;
  await unloadSubBook(entry);
  body.replaceChildren();
  body.hidden = true;
  card.querySelector('.hyperlit-edit-btn')?.remove();
  refreshSummary(entry);
  column.overlay.redraw();
}

async function contentTypeFor(
  column: Column,
  entry: Entry,
  detection: typeof import('../hyperlitContainer/detection'),
  db: IDBDatabase,
): Promise<ContentTypeLike | null> {
  const el = [...entry.els].find((e) => e.isConnected) || null;
  if (entry.kind === 'highlight') {
    return (await detection.detectHighlights(el, [entry.id], db)) as ContentTypeLike | null;
  }
  if (entry.kind === 'footnote') {
    return {
      type: 'footnote',
      element: el,
      footnoteId: entry.id,
      elementId: entry.id,
      fnCountId: el?.getAttribute('fn-count-id') || null,
      fnTextContent: el?.textContent?.trim() || null,
      parentBookId: column.bookId,
    };
  }
  if (entry.key.startsWith('hc:')) {
    return (await detection.detectHypercites(el, entry.id, db)) as ContentTypeLike | null;
  }
  if (!el) return null;
  const all = (await detection.detectContentTypes(el, null, null, db)) as ContentTypeLike[];
  return all.find((ct) => (entry.kind === 'citation' ? ct.type === 'citation' : ct.type.startsWith('hypercite'))) || null;
}

/** Load the footnote text / highlight annotation as a real sub-book into the card. */
async function loadCardSubBook(column: Column, entry: Entry, body: HTMLElement, mode: 'read' | 'create'): Promise<void> {
  const [{ loadSubBook }, { buildSubBookId }] = await Promise.all([
    import('../hyperlitContainer/subBookLoader'),
    import('../utilities/subBookIdHelper'),
  ]);
  const r = entry.record || {};
  const parentBook = entry.kind === 'highlight' ? String(r.book || column.bookId) : column.bookId;
  const subBookId = buildSubBookId(parentBook, entry.id);
  let target = entry.kind === 'footnote'
    ? body.querySelector(`.footnotes-section[data-footnote-id="${cssEscape(entry.id)}"]`)
    : body.querySelector(`.highlight-annotation[data-highlight-id="${cssEscape(entry.id)}"]`);
  if (!target && entry.kind === 'highlight' && mode === 'create') {
    // The builder only renders a highlight's annotation slot when it already has an
    // annotation (or is told it is new) — the pencil on a bare highlight creates it here.
    const slot = document.createElement('div');
    slot.className = 'highlight-annotation';
    slot.dataset.highlightId = entry.id;
    (body.querySelector('.highlights-section') || body).appendChild(slot);
    target = slot;
  }
  if (!target) return;
  if (entry.kind === 'highlight' && mode === 'read' && !r.annotation && !r.preview_nodes && !(await hasNodes(subBookId))) {
    return; // nothing written yet — the pencil creates it
  }
  await loadSubBook(subBookId, parentBook, entry.id, entry.kind === 'footnote' ? 'footnote' : 'hyperlight', column.cards, {
    annotationHtml: String(r.annotation || r.content || ''),
    previewNodes: r.preview_nodes || null,
    targetElement: target,
    mode,
    creator: r.creator || null,
  });
  entry.subBookId = subBookId;
  entry.subBookEl = target.querySelector(`.sub-book-content[data-book-id="${cssEscape(subBookId)}"]`) as HTMLElement | null;
}

async function unloadSubBook(entry: Entry): Promise<void> {
  if (!entry.subBookId) return;
  const id = entry.subBookId;
  entry.subBookEl = null;
  entry.subBookId = null;
  try {
    const { destroySubBook } = await import('../hyperlitContainer/subBookLoader');
    destroySubBook(id);
  } catch {
    // already gone
  }
}

async function hasNodes(subBookId: string): Promise<boolean> {
  const [{ getNodesFromIndexedDB }, { asBookId }] = await Promise.all([
    import('../indexedDB/index'),
    import('../utilities/idHelpers'),
  ]);
  const nodes = await getNodesFromIndexedDB(asBookId(subBookId));
  return Array.isArray(nodes) && nodes.length > 0;
}

async function mayEdit(column: Column, entry: Entry, ct: ContentTypeLike | null, db: IDBDatabase): Promise<boolean> {
  try {
    if (entry.kind === 'footnote') {
      const { canUserEditBook } = await import('../utilities/auth/permissions');
      return !!(await canUserEditBook(column.bookId.split('/')[0]));
    }
    if (!ct) return false;
    const { checkIfUserHasAnyEditPermission } = await import('../hyperlitContainer/permissions');
    return !!(await checkIfUserHasAnyEditPermission([ct], [], db));
  } catch {
    return false;
  }
}

// ─── editing in place ───────────────────────────────────────

/** The container's own pencil (same SVG, same CSS), bottom-right of the card. */
async function addEditButton(entry: Entry, card: HTMLElement): Promise<void> {
  if (card.querySelector('.hyperlit-edit-btn')) return;
  const { buildEditButtonHtml } = await import('../hyperlitContainer/editMode');
  const tmp = document.createElement('div');
  tmp.innerHTML = buildEditButtonHtml(state?.edit?.entry === entry).trim();
  const btn = tmp.firstElementChild as HTMLButtonElement | null;
  if (!btn) return;
  btn.type = 'button';
  btn.setAttribute('aria-label', 'Edit');
  btn.setAttribute('aria-pressed', String(state?.edit?.entry === entry));
  card.appendChild(btn);
}

function setEditButton(entry: Entry, active: boolean): void {
  const btn = entry.card?.querySelector('.hyperlit-edit-btn') as HTMLElement | null;
  if (!btn) return;
  btn.classList.toggle('inverted', active);
  btn.title = active ? 'Exit edit mode' : 'Enter edit mode';
  btn.setAttribute('aria-pressed', String(active));
}

/** Make one card's sub-book editable — the container's enable path, pointed at the card. */
async function enterCardEdit(column: Column, entry: Entry): Promise<void> {
  const s = state;
  if (!s || s.edit?.entry === entry) return;
  // Another card was being edited: hand off the way a stacked layer does (no server wait).
  await exitCardEdit('pause');
  if (!entry.subBookEl?.isConnected) {
    // A highlight with no annotation yet: create its sub-book, as the container does.
    const body = entry.card?.querySelector('.mega-card-body') as HTMLElement | null;
    if (body) await loadCardSubBook(column, entry, body, 'create');
  }
  const el = entry.subBookEl;
  const subBookId = entry.subBookId;
  if (!el || !subBookId) return;

  const [{ attachSubBookEditor }, { setActiveBook }, { asBookId }] = await Promise.all([
    import('../hyperlitContainer/editMode'),
    import('../hyperlitContainer/utilities/activeContext'),
    import('../utilities/idHelpers'),
  ]);
  el.dataset.userCanEdit = 'true';
  // The container's own attach: contenteditable, divEditor, paste, toolbar.
  const before = await attachSubBookEditor(el, subBookId);
  s.edit = { column, entry, el, subBookId, mainWasActive: before.wasObserving, prevIsEditing: before.wasEditing };
  setActiveBook(asBookId(subBookId));
  setEditButton(entry, true);
  entry.card?.classList.add('is-editing');
  const first = el.querySelector('[data-node-id]') as HTMLElement | null;
  (first || el).focus({ preventScroll: true });
}

/**
 * Leave card edit mode with the container's own steps:
 *  - 'save'  — the pencil going off / the card or column closing: the container's pencil-off
 *              save (flush, send with a 5s cap, previews, behind the progress overlay);
 *  - 'pause' — something opening on top of it (a nested column, another card's pencil):
 *              what pushStackedLayer does to the layer beneath — local saves flushed, no
 *              server wait.
 * Then the shared detach (observer off if still ours, integrity sweep, contenteditable off)
 * and the main book's editor restored.
 */
export async function exitCardEdit(mode: 'save' | 'pause' = 'save'): Promise<void> {
  const s = state;
  const edit = s?.edit;
  if (!s || !edit) return;
  s.edit = null;
  try {
    const [editMode, divEditor, { getActiveEditSession }] = await Promise.all([
      import('../hyperlitContainer/editMode'),
      import('../divEditor/index'),
      import('../divEditor/editSessionManager'),
    ]);
    // Only restore the main editor if the session was still OURS (the main edit button may
    // have taken it meanwhile).
    const ours = getActiveEditSession()?.divElement === edit.el;
    if (mode === 'save') await editMode.saveEditsWithProgress();
    else await editMode.pauseSubBookEditing();
    await editMode.detachSubBookEditor(edit.el, edit.subBookId, 'mega-rail-edit-off', 'if-ours');

    const [{ getEditToolbar }, { clearActiveBook }, { asBookId }] = await Promise.all([
      import('../editToolbar/index'),
      import('../hyperlitContainer/utilities/activeContext'),
      import('../utilities/idHelpers'),
    ]);
    getEditToolbar()?.setBookId(asBookId(s.main.id));
    if (!edit.prevIsEditing) getEditToolbar()?.setEditMode(false);
    clearActiveBook();
    (window as unknown as { isEditing?: boolean }).isEditing = edit.prevIsEditing;
    if (ours && edit.mainWasActive && s.main.isConnected) {
      await divEditor.startObserving(s.main, asBookId(s.main.id));
    }
  } catch (err) {
    log.error('Mega rail: leaving card edit failed', FILE, err);
  } finally {
    setEditButton(edit.entry, false);
    edit.entry.card?.classList.remove('is-editing');
    void refreshRecord(edit.column, edit.entry);
  }
}

/** Re-read ONE entry's record (its summary after an edit) — not the whole book's list. */
async function refreshRecord(column: Column, entry: Entry): Promise<void> {
  const store = entry.kind === 'footnote' ? 'footnotes' : entry.kind === 'highlight' ? 'hyperlights' : null;
  if (!store) return;
  try {
    const { openDatabase } = await import('../indexedDB/index');
    const db = await openDatabase();
    const book = entry.kind === 'highlight' ? String(entry.record?.book || column.bookId) : column.bookId;
    const rec = await idbGet(db, store, [book, entry.id]);
    if (rec) entry.record = rec;
  } catch {
    // keep the old summary
  }
  refreshSummary(entry);
}

/** Is a rail card being edited right now? */
export function isCardEditing(): boolean {
  return !!state?.edit;
}

// ─── card interaction ───────────────────────────────────────

async function handleCardsClick(column: Column, e: MouseEvent): Promise<void> {
  const target = e.target as Element;
  const card = target.closest('.mega-card') as HTMLElement | null;
  const entry = card ? column.entries.get(card.dataset.megaKey || '') : null;

  // The pencil.
  if (target.closest('.hyperlit-edit-btn') && entry) {
    e.preventDefault();
    e.stopPropagation();
    if (state?.edit?.entry === entry) await exitCardEdit();
    else await enterCardEdit(column, entry);
    return;
  }

  // The container's own row controls (delete, visibility) have their own delegated handlers.
  if (target.closest('.delete-highlight-btn, .hl-visibility-control')) return;

  const inSubBook = target.closest('.sub-book-content');
  const link = target.closest('a[href]') as HTMLAnchorElement | null;

  // The sub-book's own [read more] is handled by the loader.
  if (link?.classList.contains('expand-sub-book')) return;

  if (link) {
    // Never navigate the frame from the rail. A hypercite link inside a sub-book is left to
    // the reader's link handler (→ handleUnifiedContentClick → routeMegaClick → a new book
    // column); everything else is followed here. While editing, a click only places the caret.
    if (inSubBook && link.getAttribute('href')?.includes('#hypercite_') && !card?.classList.contains('is-editing')) return;
    e.preventDefault();
    e.stopPropagation();
    if (!card?.classList.contains('is-editing')) await followLink(link, column, card);
    return;
  }

  // Clicks inside the loaded sub-book belong to the reader (marks, sups, the caret).
  if (inSubBook) return;
  if (!card || !entry) return;

  // The head toggles the card; anywhere else pins it.
  // Either way the text comes level with the card (alignTo).
  if (target.closest('.mega-card-head')) {
    column.following = false;
    if (entry.expanded) await collapseCard(column, entry);
    else {
      column.pin(entry.key);
      void column.alignTo(entry);
      await expandCard(column, entry);
    }
    return;
  }
  column.pin(entry.key);
  await column.alignTo(entry);
}

async function followLink(link: HTMLAnchorElement, column: Column, card: HTMLElement | null): Promise<void> {
  let url: URL;
  try {
    url = new URL(link.getAttribute('href') || '', window.location.origin);
  } catch {
    return;
  }
  if (url.origin !== window.location.origin) {
    window.open(url.href, '_blank', 'noopener');
    return;
  }
  const { parseCitedInLink } = await import('../hyperlitContainer/contentBuilders/displayHypercites/hyperciteLinks');
  const parsed = parseCitedInLink(`${url.pathname}${url.hash}`, null) as { bookID?: string; hyperciteIdFromUrl?: string | null };
  const book = parsed.bookID || url.pathname.split('/').filter(Boolean)[0] || '';
  const hash = url.hash ? decodeURIComponent(url.hash.slice(1)) : null;
  const main = state?.main;
  const self = main?.id || '';
  const selfSlug = main?.getAttribute('data-slug') || '';

  if (!book || book === self || (selfSlug && book === selfSlug)) {
    if (hash) document.getElementById(hash)?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    return;
  }
  const entry = column.entries.get(card?.dataset.megaKey || '');
  const fromEl = entry && [...entry.els].find((x) => x.isConnected);
  postToMegaHost({
    type: 'mega:open',
    book,
    target: parsed.hyperciteIdFromUrl || hash,
    fromSelector: fromEl ? selectorFor(fromEl) : null,
    toSelector: hash ? `#${cssEscape(hash)}` : null,
  });
  await clearAfterFollow(column);
}

/** Minimise (or expand) the rail. A card being edited is saved first — it is about to be hidden. */
async function setRailMinimised(min: boolean): Promise<void> {
  if (min && state?.edit) await exitCardEdit();
  document.body.classList.toggle('mega-rail-collapsed', min);
  state?.columns.forEach((c) => c.overlay.redraw());
}

/**
 * A link followed OUT of a hypercite / citation card into another book: that card has done its
 * job, so hypercite / citation cards in its column fold away (and their pins go). WHERE the
 * hypercite lives decides the rail (user, 2026-12-15):
 *  - in the book's TEXT (a column-0 card) → the rail minimises, so the two books read as directly
 *    linked, text to text — whatever else happens to be open in the rail;
 *  - in a footnote / highlight's note (a nested column's card) → that note IS the book being read
 *    here: the rail stays open, and the band leaves from the note (main.ts bandRoots).
 * The reader can expand a minimised rail at any time (its toggle).
 */
async function clearAfterFollow(column: Column): Promise<void> {
  const s = state;
  if (!s) return;
  for (const e of [...column.entries.values()]) {
    if (e.kind !== 'hypercite' && e.kind !== 'citation') continue;
    if (e.expanded) await collapseCard(column, e);
    if (column.pinned === e.key) column.pin(null);
  }
  if (column.level === 0) await setRailMinimised(true);
}

const connectAnswers = new Map<string, (connected: boolean) => void>();
let connectSeq = 0;

/**
 * Ask the host to connect (never open) — resolves with whether a book already open was
 * connected. No answer (no host, a slow one) within 600ms counts as no: the card shows instead.
 */
function askHostToConnect(msg: { type: 'mega:open' } & Record<string, unknown>): Promise<boolean> {
  const requestId = `mc${++connectSeq}`;
  return new Promise((resolve) => {
    const timer = window.setTimeout(() => {
      connectAnswers.delete(requestId);
      resolve(false);
    }, 600);
    connectAnswers.set(requestId, (connected) => {
      clearTimeout(timer);
      connectAnswers.delete(requestId);
      resolve(connected);
    });
    postToMegaHost({ ...msg, connectOnly: true, requestId });
  });
}

/**
 * Hand an underline's citer to the host. `follow`: one citer is followed (opened, or connected
 * when already open); several prefer one already open. `connect-only`: only a citer already open
 * in a column is acted on (its band lit) — nothing new opens.
 */
async function openCiter(hyperciteIds: string[], element: Element, mode: 'follow' | 'connect-only'): Promise<boolean | 'connected' | 'connected-many'> {
  const book = (element.closest('[data-book-id]') as HTMLElement | null)?.dataset.bookId || state?.main.id || '';
  const [{ openDatabase }, { parseCitedInLink }] = await Promise.all([
    import('../indexedDB/index'),
    import('../hyperlitContainer/contentBuilders/displayHypercites/hyperciteLinks'),
  ]);
  const db = await openDatabase();
  // Every (hypercite, citing book) under this underline.
  const citers: Array<{ hc: string; bookID: string; target: string | null }> = [];
  for (const hc of hyperciteIds) {
    const record = await idbGet(db, 'hypercites', [book, hc]);
    const citedIN = Array.isArray(record?.citedIN) ? (record!.citedIN as string[]) : [];
    for (const link of citedIN) {
      const p = parseCitedInLink(link, hc) as { bookID?: string; hyperciteIdFromUrl?: string | null };
      if (p.bookID) citers.push({ hc, bookID: p.bookID, target: p.hyperciteIdFromUrl || null });
    }
  }
  if (!citers.length) return false;
  if (mode === 'connect-only') {
    // Every citer is a candidate; the host connects the first one open in a column, and says.
    const first = citers[0]!;
    const connected = await askHostToConnect({
      type: 'mega:open',
      book: first.bookID,
      target: first.target,
      hyperciteId: first.hc,
      connectOnly: true,
      fromSelector: `#${cssEscape(first.hc)}`,
      toSelector: null,
      alternatives: citers.map((c) => ({
        book: c.bookID,
        target: c.target,
        hyperciteId: c.hc,
        toSelector: c.target ? `#${cssEscape(c.target)}, a[href*="#${cssEscape(c.hc)}"]` : `a[href*="#${cssEscape(c.hc)}"]`,
      })),
    });
    if (!connected) return false;
    return citers.length === 1 ? 'connected' : 'connected-many';
  }
  // Following (inside a card): one citer is followed; several prefer one already open.
  const chosen = citers.length === 1 ? citers[0] : citers.find((c) => openBooks.includes(c.bookID));
  if (!chosen) return false;
  const { hc, bookID, target } = chosen;
  postToMegaHost({
    type: 'mega:open',
    book: bookID,
    target,
    hyperciteId: hc,
    fromSelector: `#${cssEscape(hc)}`,
    toSelector: target ? `#${cssEscape(target)}, a[href*="#${cssEscape(hc)}"]` : `a[href*="#${cssEscape(hc)}"]`,
  });
  return true;
}

let releaseReveal: (() => void) | null = null;

/**
 * Keep a revealed passage in view while the layout settles. The same click that asked for it
 * often resizes this column (another column's rail opening widens that column and narrows this
 * one — mega:need, which can take a few rounds), and a long jump makes the reader re-render
 * chunks around it — either can carry the passage off-screen just after it arrived (measured:
 * centred, then scrollTop reset to 0 70ms later). Until the reader takes this book over (wheel /
 * touch / key / pointer — at most 8s): re-centre on resize, and whenever scrolling settles with
 * the passage out of view.
 */
const REVEAL_RELEASE_EVENTS = ['wheel', 'touchstart', 'keydown', 'pointerdown'] as const;

function holdReveal(el: Element): void {
  releaseReveal?.();
  const scroller = state?.scroller;
  const recentre = (): void => {
    if (el.isConnected) el.scrollIntoView({ block: 'center' });
  };
  const inView = (): boolean => {
    const r = el.getBoundingClientRect();
    return r.bottom > 0 && r.top < window.innerHeight;
  };
  let settle = 0;
  // Checked once scrolling SETTLES, so a smooth scroll on its way to the passage isn't cut short.
  const onScroll = (): void => {
    clearTimeout(settle);
    settle = window.setTimeout(() => { if (!inView()) recentre(); }, 150);
  };
  const release = (): void => releaseReveal?.();
  window.addEventListener('resize', recentre);
  scroller?.addEventListener('scroll', onScroll, { passive: true });
  for (const ev of REVEAL_RELEASE_EVENTS) window.addEventListener(ev, release, { capture: true, passive: true });
  const timer = window.setTimeout(release, 8000);
  releaseReveal = () => {
    window.removeEventListener('resize', recentre);
    scroller?.removeEventListener('scroll', onScroll);
    for (const ev of REVEAL_RELEASE_EVENTS) window.removeEventListener(ev, release, { capture: true });
    clearTimeout(timer);
    clearTimeout(settle);
    releaseReveal = null;
  };
}

/** Host asked to show the far end of a cross-column band: scroll the text to it. */
async function revealInText(elementId: string | null, selector: string | null): Promise<void> {
  const main = state?.main;
  if (!main) return;
  let el: Element | null = elementId
    ? (hyperciteParts(main, elementId)[0] || document.getElementById(elementId))
    : null;
  if (!el && selector) {
    try { el = main.querySelector(selector); } catch { el = null; }
  }
  if (el && main.contains(el)) {
    el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    holdReveal(el);
    return;
  }
  if (!elementId) return;
  // Not rendered yet (another chunk): the reader's own in-book navigation, container suppressed.
  try {
    const [{ currentLazyLoader }, { navigateToInternalId }] = await Promise.all([
      import('../pageLoad/currentLazyLoaderState'),
      import('../scrolling/internalNav'),
    ]);
    if (currentLazyLoader) await navigateToInternalId(elementId, currentLazyLoader, false, null, { suppressContainerOpen: true });
  } catch (err) {
    log.warn('Mega rail: could not reveal the other end of the band', FILE, err);
  }
}

// ─── tiny helpers ───────────────────────────────────────────

/** The box around every piece of one passage. */
/** Sort comparator: document order. */
function docOrder(x: Element, y: Element): number {
  return x.compareDocumentPosition(y) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1;
}

function unionRect(els: Element[]): DOMRect {
  let top = Infinity; let bottom = -Infinity; let left = Infinity; let right = -Infinity;
  for (const el of els) {
    const r = el.getBoundingClientRect();
    top = Math.min(top, r.top); bottom = Math.max(bottom, r.bottom);
    left = Math.min(left, r.left); right = Math.max(right, r.right);
  }
  return new DOMRect(left, top, right - left, bottom - top);
}

/** An anchor's LAST line box — the band grows out of the end of it. */
function leaderFor(el: Element): LineBox | null {
  const rects = el.getClientRects();
  const last = rects[rects.length - 1];
  if (!last) return null;
  return { x: last.right, top: last.top, bottom: last.bottom };
}

/** A User Timing mark — read by the e2e speed pass (tests/e2e/specs/workflows/mega-reader.spec.js). */
function mark(name: string): void {
  try { performance.mark(name); } catch { /* unsupported */ }
}

function classifyUp(el: Element): Element | null {
  if (anchorKeys(el).length) return el;
  const up = el.closest(ANCHOR_SELECTOR);
  return up && anchorKeys(up).length ? up : null;
}

/** Reading order of an anchor: its node's startLine (the node id IS its position). */
function nodeOrder(el: Element): number {
  return num(el.closest('[data-node-id]')?.id);
}

/** Move an entry to (order, at) if that is EARLIER than where it is — its start. */
function place(e: Entry, order: number, at: number): void {
  if (order < e.order || (order === e.order && at < e.at)) {
    e.order = order;
    e.at = at;
  }
}

/** Place an entry at a rendered anchor: its node, and its character offset in that node. */
function placeAt(e: Entry, order: number, el: Element): void {
  if (order > e.order) return;
  place(e, order, textOffset(el));
}

/** Characters of the node's text before `el` (the offset a highlight's charStart counts). */
function textOffset(el: Element): number {
  const node = el.closest('[data-node-id]');
  if (!node) return Infinity;
  try {
    const r = el.ownerDocument.createRange();
    r.setStart(node, 0);
    r.setEndBefore(el);
    return r.toString().length;
  } catch {
    return Infinity;
  }
}

/** A footnote marker's text offset in a node's stored HTML (tags stripped before it). */
function markerOffset(html: string, footnoteId: string): number {
  const esc = footnoteId.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const m = new RegExp(`<sup[^>]*(?:id|fn-count-id)=["']${esc}["']`).exec(html);
  if (!m) return Infinity;
  const before = html.slice(0, m.index).replace(/<[^>]*>/g, '');
  const tmp = before.replace(/&(?:#\d+|#x[0-9a-f]+|[a-z]+);/gi, '_');
  return tmp.length;
}

function num(v: unknown): number {
  const n = typeof v === 'number' ? v : parseFloat(String(v ?? ''));
  return Number.isFinite(n) ? n : Infinity;
}

function selectorFor(el: Element): string | null {
  if (el.id) return `#${cssEscape(el.id)}`;
  const href = el.getAttribute('href');
  if (href) return `a[href="${cssEscape(href)}"]`;
  return null;
}

function idbGet(db: IDBDatabase, store: string, key: IDBValidKey): Promise<Rec | null> {
  return new Promise((resolve) => {
    try {
      const req = db.transaction(store, 'readonly').objectStore(store).get(key);
      req.onsuccess = () => resolve((req.result as Rec) || null);
      req.onerror = () => resolve(null);
    } catch {
      resolve(null);
    }
  });
}

function idbGetAll(db: IDBDatabase, store: string, range: IDBKeyRange): Promise<Rec[]> {
  return new Promise((resolve) => {
    try {
      const req = db.transaction(store, 'readonly').objectStore(store).getAll(range);
      req.onsuccess = () => resolve((req.result as Rec[]) || []);
      req.onerror = () => resolve([]);
    } catch {
      resolve([]);
    }
  });
}

function cssEscape(s: string): string {
  return typeof CSS !== 'undefined' && CSS.escape ? CSS.escape(s) : s.replace(/["\\#.:/]/g, '\\$&');
}

function textOf(html: string): string {
  return html
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/\s+/g, ' ')
    .trim();
}
