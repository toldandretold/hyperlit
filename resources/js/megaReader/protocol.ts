/**
 * Mega-reader frame ⇄ host message protocol (zero-import leaf).
 *
 * The host (`/mega/{book}`, `megaReader/main.ts`) frames N real readers; each frame runs the
 * connections rail (`megaReader/rail.ts`). They talk only through these messages, always
 * same-origin, always validated with `isMegaMessage` before use.
 */

/**
 * Frame → host: connect the sender to `book` at `target`. The HOST decides how: when that book is
 * already open in a column beside the sender (left or right), the two are paired and the band
 * lit — nothing new opens; otherwise `book` opens in a new column to the right of the sender.
 */
export interface MegaOpenMessage {
  type: 'mega:open';
  book: string;
  target: string | null;
  /** Selector (in the sender's document) for the element the cross-column band starts from. */
  fromSelector: string | null;
  /** Fallback selector (in the opened book) for the band's end, when `target` is not an element id. */
  toSelector: string | null;
  /** The hypercite being followed — its band is lit between the two books. */
  hyperciteId?: string | null;
  /** Only light the band if the book is already open in a column — never open a new one. */
  connectOnly?: boolean;
  /**
   * connectOnly with several candidates (an underline cited by several books): the host connects
   * the first whose book is open. The HOST decides — a frame's idea of what is open can be stale.
   */
  alternatives?: Array<{ book: string; target: string | null; hyperciteId: string | null; toSelector: string | null }>;
  /** connectOnly: the host answers with `mega:connected` carrying this id. */
  requestId?: string;
}

/** Host → frame: the answer to a connectOnly `mega:open` — was a book already open connected? */
export interface MegaConnectedMessage {
  type: 'mega:connected';
  requestId: string;
  connected: boolean;
}

/** Frame → host: the reader in this frame rendered / navigated to `book`. */
export interface MegaReadyMessage {
  type: 'mega:ready';
  book: string;
}

/** Host → frame: collapse (or restore) the connections rail; which books are open now. */
export interface MegaRailMessage {
  type: 'mega:rail';
  /**
   * Set the frame's rail open / collapsed. Omitted = leave it as the reader has it: after a frame's
   * first load the rail is the READER's (opening a book from a card never collapses that card's
   * column), and the host only says so when one book is left.
   */
  collapsed?: boolean;
  /** Books open in any column (a hypercite with several citers prefers one already open). */
  openBooks?: string[];
}

/** Host → frame: bring an element into view (the other end of a cross-column band). */
export interface MegaRevealMessage {
  type: 'mega:reveal';
  elementId?: string | null;
  /** Used when there is no element id (a citing `a[href*="#hypercite_…"]`). */
  selector?: string | null;
}

/**
 * Frame → host: the width (CSS px) this column needs so its text keeps its minimum AND its open
 * rail (every rail column) fits beside it; minimised, the text alone (+ its strip). The host widens the
 * column to it and the page scrolls sideways — the rail is never squeezed off the frame's edge.
 */
export interface MegaNeedMessage {
  type: 'mega:need';
  width: number;
}

/**
 * Frame → host: a SIDEWAYS wheel / trackpad swipe over this frame that nothing in it can scroll —
 * the host scrolls its row of columns by `dx` px. A frame never passes it on by itself: its rail
 * scrollers contain overscroll, so a swipe over a nested note column moved nothing at all.
 */
export interface MegaScrollMessage {
  type: 'mega:scroll';
  dx: number;
}

export type MegaMessage = MegaOpenMessage | MegaReadyMessage | MegaRailMessage | MegaRevealMessage | MegaNeedMessage | MegaScrollMessage | MegaConnectedMessage;

const TYPES = new Set(['mega:open', 'mega:ready', 'mega:rail', 'mega:reveal', 'mega:need', 'mega:scroll', 'mega:connected']);

export function isMegaMessage(data: unknown): data is MegaMessage {
  return !!data && typeof data === 'object' && TYPES.has((data as { type?: unknown }).type as string);
}

/** Anchor kinds the rail draws bands for — also the filter-chip vocabulary. */
export type AnchorKind = 'footnote' | 'highlight' | 'hypercite' | 'citation';

export const ANCHOR_KINDS: AnchorKind[] = ['footnote', 'highlight', 'hypercite', 'citation'];

export const ANCHOR_LABELS: Record<AnchorKind, string> = {
  footnote: 'Footnotes',
  highlight: 'Highlights',
  hypercite: 'Hypercites',
  citation: 'Citations',
};

/**
 * Classify a rendered reader element as a rail anchor, returning its kind and a stable key
 * (fragments of one highlight share a key, so they band to ONE card). Null = not an anchor.
 */
export function classifyAnchor(el: Element): { kind: AnchorKind; key: string } | null {
  const tag = el.tagName;
  if (tag === 'SUP' && el.hasAttribute('fn-count-id')) {
    const id = el.id || el.getAttribute('fn-count-id') || '';
    return id ? { kind: 'footnote', key: `fn:${id}` } : null;
  }
  if (tag === 'MARK') {
    const ids = Array.from(el.classList).filter((c) => c.startsWith('HL_') && c !== 'HL_overlap').sort();
    return ids.length ? { kind: 'highlight', key: `hl:${ids.join('+')}` } : null;
  }
  if (tag === 'U' && el.id && (el.classList.contains('couple') || el.classList.contains('poly') || el.classList.contains('single'))) {
    return { kind: 'hypercite', key: `hc:${el.id}` };
  }
  if (tag === 'A') {
    const href = el.getAttribute('href') || '';
    if (href.includes('#hypercite_')) return { kind: 'hypercite', key: `hcc:${href}` };
    if (el.classList.contains('in-text-citation') && href.startsWith('#')) {
      return { kind: 'citation', key: `cit:${href.slice(1)}` };
    }
    if (el.id && (el.id.startsWith('Ref') || el.classList.contains('citation-ref'))) {
      return { kind: 'citation', key: `cit:${el.id}` };
    }
  }
  return null;
}

/** The selector that finds every candidate anchor in a rendered book. */
export const ANCHOR_SELECTOR =
  'sup[fn-count-id], mark[class*="HL_"], u.couple[id], u.poly[id], u.single[id], a[href*="#hypercite_"], a.in-text-citation, a[id^="Ref"], a.citation-ref[id]';

export interface AnchorKey {
  kind: AnchorKind;
  /** Rail key — one card per key. */
  key: string;
  /** The annotation's own id (highlight id, footnote id, hypercite id) or the link target. */
  id: string;
}

/**
 * Every rail key a rendered element anchors. Unlike `classifyAnchor`, a mark carrying several
 * highlights yields one key PER highlight (one card each, like /q/), and an overlapping
 * hypercite underline yields each of its hypercites.
 */
export function anchorKeys(el: Element): AnchorKey[] {
  const tag = el.tagName;
  if (tag === 'SUP' && el.hasAttribute('fn-count-id')) {
    const id = el.id || el.getAttribute('fn-count-id') || '';
    return id ? [{ kind: 'footnote', key: `fn:${id}`, id }] : [];
  }
  if (tag === 'MARK') {
    return Array.from(el.classList)
      .filter((c) => c.startsWith('HL_') && c !== 'HL_overlap')
      .map((id) => ({ kind: 'highlight' as const, key: `hl:${id}`, id }));
  }
  if (tag === 'U' && el.id && (el.classList.contains('couple') || el.classList.contains('poly') || el.classList.contains('single'))) {
    const overlapping = el.getAttribute('data-overlapping');
    const ids = overlapping ? overlapping.split(',').map((s) => s.trim()).filter(Boolean) : [el.id];
    return ids.map((id) => ({ kind: 'hypercite' as const, key: `hc:${id}`, id }));
  }
  const one = classifyAnchor(el);
  if (!one) return [];
  const id = one.key.slice(one.key.indexOf(':') + 1);
  if (one.kind === 'citation') {
    const at = citationOccurrence(el, one.key);
    if (at) return [{ kind: 'citation', key: `${one.key}@${at}`, id }];
  }
  return [{ kind: one.kind, key: one.key, id }];
}

/**
 * Where THIS citation of a work sits: `<node id>~<n>` (the nth citation of the same work in that
 * node). A work cited ten times gets ten cards, each banded to — and taking you to — its own
 * place: keyed by the work alone, all ten collapsed into one card tied to whichever occurrence
 * rendered first, often far away, and the bands criss-crossed. Null outside a node.
 * `CITATION_OCCURRENCE_SEP` parses it back.
 */
function citationOccurrence(el: Element, workKey: string): string | null {
  const node = el.closest('[data-node-id][id]');
  if (!node) return null;
  let n = 0;
  for (const other of node.querySelectorAll('a.in-text-citation, a[id^="Ref"], a.citation-ref[id]')) {
    if (other === el) return `${node.id}${CITATION_OCCURRENCE_SEP}${n}`;
    if (classifyAnchor(other)?.key === workKey) n++;
  }
  return null;
}

export const CITATION_OCCURRENCE_SEP = '~';

/** The node id a per-occurrence citation key (`cit:<work>@<node id>~<n>`) sits in, or null. */
export function citationNodeOf(key: string): string | null {
  const at = key.lastIndexOf('@');
  if (!key.startsWith('cit:') || at < 0) return null;
  const rest = key.slice(at + 1);
  const sep = rest.lastIndexOf(CITATION_OCCURRENCE_SEP);
  return sep > 0 ? rest.slice(0, sep) : null;
}

/**
 * Every rendered part of a hypercite's underlined (cited) passage, in document order. A passage
 * spanning paragraphs renders one `<u id="hypercite_…">` per paragraph, and where several
 * hypercites overlap the segment is `<u id="hypercite_overlapping_…" data-overlapping="a,b">` —
 * the id alone finds none of those (lazyLoader/chunkRender.ts).
 */
export function hyperciteParts(root: ParentNode, hyperciteId: string): Element[] {
  const out: Element[] = [];
  for (const u of root.querySelectorAll('u[id^="hypercite_"]')) {
    if (u.id === hyperciteId) { out.push(u); continue; }
    const over = u.getAttribute('data-overlapping');
    if (over && over.split(',').map((x) => x.trim()).includes(hyperciteId)) out.push(u);
  }
  return out;
}

/**
 * Is this a PHONE? The wide reader is for desktops and tablets; a phone gets the ordinary
 * reader. Decided by the screen's SHORT side (so a phone held sideways still counts — a large
 * phone in landscape is ~930px wide) under 600px: every iPad's short side is 744px or more, and
 * a narrow desktop window is not a phone (its screen is large).
 */
export function isPhoneScreen(screen: { width: number; height: number }): boolean {
  const short = Math.min(screen.width, screen.height);
  return short > 0 && short < 600;
}
