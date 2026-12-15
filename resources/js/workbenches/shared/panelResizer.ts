/**
 * Drag-to-resize panels — shared by every multi-pane workbench and the mega-reader.
 *
 * Two entry points:
 *  - `attachGridResizers(grid, key)` — for a CSS-grid pane row (conversion, journal/shelf
 *    import, study…). Puts a handle on every column boundary WITHOUT touching the page's
 *    markup: handles are absolutely positioned over the gaps, measured from the resolved
 *    track sizes. Dragging writes `grid-template-columns` inline (px for every column but the
 *    last, which stays `minmax(0,1fr)` and absorbs window resizes); widths persist per page.
 *  - `makeSplitter(handle, { … })` — the primitive under it, for hand-placed handles (the
 *    mega-reader's library edge, its column gutters, its in-frame rail edge).
 *
 * Every handle is a focusable `role="separator"`: ←/→ nudge 20px (Shift: 80px), double-click
 * or Home resets. While dragging, `body.panel-resizing` switches iframes to
 * `pointer-events: none` — a pointer that crosses into a frame stops reporting to us otherwise,
 * and the drag sticks.
 */

const STYLE_ID = 'panel-resizer-style';
const NUDGE = 20;
const NUDGE_BIG = 80;

function ensureStyle(doc: Document): void {
  if (doc.getElementById(STYLE_ID)) return;
  const style = doc.createElement('style');
  style.id = STYLE_ID;
  style.textContent = `
.panel-resize-handle {
  position: absolute; top: 0; bottom: 0; width: 10px; margin-left: -5px;
  cursor: col-resize; z-index: 30; touch-action: none; background: transparent;
}
.panel-resize-handle::after {
  content: ''; position: absolute; top: 0; bottom: 0; left: 4px; width: 2px;
  background: currentColor; opacity: 0; transition: opacity 120ms ease;
}
.panel-resize-handle:hover::after, .panel-resize-handle:focus-visible::after,
.panel-resize-handle.is-dragging::after { opacity: 0.35; }
.panel-resize-handle:focus-visible { outline: none; }
body.panel-resizing, body.panel-resizing * { cursor: col-resize !important; user-select: none !important; }
body.panel-resizing iframe { pointer-events: none !important; }
@media (prefers-reduced-motion: reduce) { .panel-resize-handle::after { transition: none; } }
`;
  doc.head.appendChild(style);
}

export interface SplitterOptions {
  /** Called once when a drag (or a key nudge) starts; return the state onDrag will receive. */
  begin: () => void;
  /** Total horizontal movement (px) since begin. */
  drag: (dx: number) => void;
  /** Drag / nudge finished — persist here. */
  end?: () => void;
  /** Double-click / Home. */
  reset?: () => void;
  label?: string;
}

/** Wire one handle element. Returns a cleanup. */
export function makeSplitter(handle: HTMLElement, opts: SplitterOptions): () => void {
  const doc = handle.ownerDocument;
  ensureStyle(doc);
  handle.classList.add('panel-resize-handle');
  handle.setAttribute('role', 'separator');
  handle.setAttribute('aria-orientation', 'vertical');
  handle.setAttribute('tabindex', '0');
  handle.setAttribute('aria-label', opts.label || 'Resize panels');
  handle.title = `${opts.label || 'Drag to resize'} — double-click to reset`;

  let startX = 0;
  let active = false;

  const onMove = (e: PointerEvent): void => {
    if (!active) return;
    e.preventDefault();
    opts.drag(e.clientX - startX);
  };
  const onUp = (e: PointerEvent): void => {
    if (!active) return;
    active = false;
    handle.classList.remove('is-dragging');
    doc.body.classList.remove('panel-resizing');
    try { handle.releasePointerCapture(e.pointerId); } catch { /* already released */ }
    opts.end?.();
  };
  const onDown = (e: PointerEvent): void => {
    if (e.button !== 0) return;
    e.preventDefault();
    active = true;
    startX = e.clientX;
    handle.classList.add('is-dragging');
    doc.body.classList.add('panel-resizing');
    try { handle.setPointerCapture(e.pointerId); } catch { /* synthetic event */ }
    opts.begin();
  };
  const onKey = (e: KeyboardEvent): void => {
    if (e.key === 'Home' && opts.reset) {
      e.preventDefault();
      opts.reset();
      return;
    }
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    e.preventDefault();
    const step = (e.shiftKey ? NUDGE_BIG : NUDGE) * (e.key === 'ArrowLeft' ? -1 : 1);
    opts.begin();
    opts.drag(step);
    opts.end?.();
  };
  const onDbl = (): void => opts.reset?.();

  handle.addEventListener('pointerdown', onDown);
  handle.addEventListener('pointermove', onMove);
  handle.addEventListener('pointerup', onUp);
  handle.addEventListener('pointercancel', onUp);
  handle.addEventListener('keydown', onKey);
  handle.addEventListener('dblclick', onDbl);

  return () => {
    handle.removeEventListener('pointerdown', onDown);
    handle.removeEventListener('pointermove', onMove);
    handle.removeEventListener('pointerup', onUp);
    handle.removeEventListener('pointercancel', onUp);
    handle.removeEventListener('keydown', onKey);
    handle.removeEventListener('dblclick', onDbl);
  };
}

function readStore(key: string): number[] | null {
  try {
    const v = JSON.parse(localStorage.getItem(key) || 'null');
    return Array.isArray(v) && v.every((n) => typeof n === 'number' && n >= 0) ? v : null;
  } catch {
    return null;
  }
}

function writeStore(key: string, widths: number[] | null): void {
  try {
    if (widths) localStorage.setItem(key, JSON.stringify(widths));
    else localStorage.removeItem(key);
  } catch {
    // private mode — widths just don't persist
  }
}

export interface GridResizerOptions {
  /** Minimum width of any column while dragging (px). */
  min?: number;
  /** While true, the page's own CSS owns the template (e.g. a collapsed list column). */
  suspended?: () => boolean;
}

/**
 * Handles on every column boundary of `grid`. `storageKey` names the persisted widths —
 * one per page/layout. Returns a cleanup.
 */
export function attachGridResizers(grid: HTMLElement, storageKey: string, options: GridResizerOptions = {}): () => void {
  const min = options.min ?? 160;
  const doc = grid.ownerDocument;
  ensureStyle(doc);
  if (getComputedStyle(grid).position === 'static') grid.style.position = 'relative';

  const handles: HTMLElement[] = [];
  const cleanups: Array<() => void> = [];
  let widths: number[] = [];

  /** Resolved track sizes (px) as the browser lays them out right now. */
  const tracks = (): number[] =>
    getComputedStyle(grid).gridTemplateColumns.split(/\s+/).map((t) => parseFloat(t)).filter((n) => !Number.isNaN(n));

  const gap = (): number => parseFloat(getComputedStyle(grid).columnGap) || 0;

  /** How many columns the page's OWN CSS gives the grid (inline template cleared). */
  const nativeCount = (): number => {
    const inline = grid.style.gridTemplateColumns;
    grid.style.gridTemplateColumns = '';
    const n = tracks().length;
    grid.style.gridTemplateColumns = inline;
    return n;
  };

  const apply = (ws: number[] | null): void => {
    if (!ws || options.suspended?.()) {
      grid.style.gridTemplateColumns = '';
      return;
    }
    grid.style.gridTemplateColumns = [...ws.map((w) => `${Math.round(w)}px`), 'minmax(0, 1fr)'].join(' ');
  };

  const place = (): void => {
    const t = tracks();
    const g = gap();
    const pad = parseFloat(getComputedStyle(grid).paddingLeft) || 0;
    const visible = !options.suspended?.() && t.length > 1;
    let x = pad;
    handles.forEach((h, i) => {
      x += (t[i] ?? 0);
      h.style.left = `${x + g / 2}px`;
      x += g;
      h.hidden = !visible || i >= t.length - 1 || (t[i] ?? 0) < 1;
    });
  };

  let builtFor = 0;
  const build = (): void => {
    handles.forEach((h) => h.remove());
    handles.length = 0;
    cleanups.splice(0).forEach((fn) => fn());
    const count = nativeCount();
    builtFor = count;
    const saved = readStore(storageKey);
    apply(saved && saved.length === count - 1 ? saved : null);

    for (let i = 0; i < count - 1; i++) {
      const h = doc.createElement('div');
      grid.appendChild(h);
      handles.push(h);
      let start: number[] = [];
      cleanups.push(makeSplitter(h, {
        label: 'Resize columns',
        begin: () => {
          start = tracks();
          widths = start.slice(0, -1);
        },
        drag: (dx) => {
          const total = start.reduce((a, b) => a + b, 0);
          const next = start.slice();
          const pair = start[i]! + start[i + 1]!;
          next[i] = Math.max(min, Math.min(pair - min, start[i]! + dx));
          next[i + 1] = pair - next[i]!;
          // Keep the last (1fr) column at least `min`.
          const fixed = next.slice(0, -1);
          const rest = total - fixed.reduce((a, b) => a + b, 0);
          if (rest < min) return;
          widths = fixed;
          apply(widths);
          place();
        },
        end: () => writeStore(storageKey, widths),
        reset: () => {
          writeStore(storageKey, null);
          apply(null);
          place();
        },
      }));
    }
    place();
  };

  build();
  const ro = new ResizeObserver(() => place());
  ro.observe(grid);
  // A class flip (e.g. the conversion page's collapsed list) changes who owns the template.
  const mo = new MutationObserver(() => {
    apply(readStore(storageKey));
    place();
  });
  mo.observe(grid, { attributes: true, attributeFilter: ['class'] });
  // A media query can change the column COUNT (e.g. the narrow two-column layout): rebuild then.
  const onResize = (): void => {
    if (nativeCount() !== builtFor) build();
    else place();
  };
  window.addEventListener('resize', onResize);

  return () => {
    ro.disconnect();
    mo.disconnect();
    window.removeEventListener('resize', onResize);
    cleanups.forEach((fn) => fn());
    handles.forEach((h) => h.remove());
  };
}

/** Read / write a single persisted px value (the mega-reader's library and rail widths). */
export function loadWidth(key: string): number | null {
  const v = readStore(key);
  return v && v.length === 1 ? v[0]! : null;
}

export function saveWidth(key: string, px: number | null): void {
  writeStore(key, px === null ? null : [Math.round(px)]);
}
