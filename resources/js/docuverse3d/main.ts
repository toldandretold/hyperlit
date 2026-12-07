/**
 * Entry for the standalone docuverse page (docuverse.blade.php — non-SPA).
 * Fetches the graph for the CURRENTLY SELECTED connection layers, then
 * dynamically imports the Three.js scene. Changing a layer checkbox
 * (`input[data-layer]` — the "Shared-reference pull" box is layout-only and
 * handled inside scene.ts without a refetch) refetches
 * from the server (the graph is rebuilt per selection server-side — a longish
 * load on toggle is accepted) and tears down + rebuilds the scene.
 */

import { log } from '../utilities/logger';
import type { DocuversePayload } from './types';
import { heldOnly } from './heldOnly';
import { brainLoaderSvg } from '../components/aiArchivist/stepManager';

declare global {
  interface Window {
    __docuverse?: { focus: string | null; journal?: string | null };
  }
}

let disposeScene: (() => void) | null = null;
let fetchSeq = 0;
let lastPayload: DocuversePayload | null = null;
// "Only texts in Hyperlit" is a client-side view of the SAME fetch: derived
// once and memoised, so toggling it (or the theme) never refetches, and the
// scene's settled-layout cache (keyed on payload identity) still hits.
let heldOnlyPayload: DocuversePayload | null = null;
const heldOnlyBox = document.getElementById('dv-held-only') as HTMLInputElement | null;

function viewPayload(): DocuversePayload | null {
  if (!lastPayload) return null;
  if (!heldOnlyBox?.checked) return lastPayload;
  heldOnlyPayload ??= heldOnly(lastPayload);
  return heldOnlyPayload;
}

function rebuildFromCache(): void {
  const stage = document.getElementById('dv-stage');
  if (!stage || !lastPayload) return;
  disposeScene?.();
  disposeScene = null;
  const view = viewPayload();
  if (!view || view.nodes.length === 0) {
    setStatus('None of these works link to another text held in Hyperlit yet.');
    return;
  }
  setStatus(null);
  void import('./scene').then(({ startScene }) => {
    const current = viewPayload();
    if (current && !disposeScene) disposeScene = startScene(stage, current);
  });
}

// ── Theme (shared with the reader: same storage key + body classes) ──
const THEME_KEY = 'hyperlit_theme_preference';
const THEMES = ['dark', 'light', 'sepia'];

function applyTheme(theme: string): void {
  document.body.classList.remove('theme-dark', 'theme-light', 'theme-sepia', 'theme-vibe');
  document.body.classList.add(`theme-${theme}`);
  try {
    localStorage.setItem(THEME_KEY, theme);
  } catch { /* storage may be unavailable; theme still applies this visit */ }
  markActiveTheme();
  // The WebGL scene can't read CSS live — rebuild it from the cached payload
  // (no refetch) so background/axis/palette re-resolve under the new theme.
  if (lastPayload && disposeScene) rebuildFromCache();
}

function markActiveTheme(): void {
  const current = THEMES.find((t) => document.body.classList.contains(`theme-${t}`)) ?? 'dark';
  document.querySelectorAll<HTMLButtonElement>('#dv-theme-picker button').forEach((el) => {
    el.setAttribute('aria-pressed', String(el.dataset.theme === current));
  });
}

function wireThemePicker(): void {
  const toggle = document.getElementById('dv-theme-toggle');
  const picker = document.getElementById('dv-theme-picker');
  if (!toggle || !picker) return;
  toggle.addEventListener('click', () => {
    picker.hidden = !picker.hidden;
    toggle.setAttribute('aria-expanded', String(!picker.hidden));
  });
  picker.querySelectorAll<HTMLButtonElement>('button[data-theme]').forEach((el) => {
    el.addEventListener('click', () => {
      applyTheme(el.dataset.theme!);
      picker.hidden = true;
      toggle.setAttribute('aria-expanded', 'false');
    });
  });
  // Click elsewhere closes the picker.
  document.addEventListener('pointerdown', (event) => {
    if (!picker.hidden && !(event.target as Element).closest?.('#dv-theme')) {
      picker.hidden = true;
      toggle.setAttribute('aria-expanded', 'false');
    }
  });
  markActiveTheme();
}

// ?layers=… presets the checkboxes (the yield report links here with all
// layers on — a fresh harvest's links are auto-matched citations, so the
// default hypercite+verified view would land empty).
// A checkbox may carry a COMPOUND value ("citation_verified,citation_auto" —
// the single Citations toggle requests both API kinds), so always split on ','.
const presetLayers = new URLSearchParams(window.location.search).get('layers');
if (presetLayers) {
  const wanted = new Set(presetLayers.split(','));
  document.querySelectorAll<HTMLInputElement>('.dv-layers input[data-layer]').forEach((el) => {
    el.checked = el.value.split(',').some((v) => wanted.has(v));
  });
}

function selectedLayers(): string[] {
  return [...document.querySelectorAll<HTMLInputElement>('.dv-layers input[data-layer]:checked')]
    .flatMap((el) => el.value.split(','));
}

/**
 * Centre-screen status. `busy` adds the AI Archivist's goo blob (the same
 * loader as the brain query — brainMode.css) so a long fetch visibly works.
 * `detail` is a quieter second line naming the CURRENT STAGE of the load —
 * only facts the client actually has (elapsed time while the server builds,
 * bytes received, node/link counts once parsed), never an invented percent.
 */
function setStatus(text: string | null, busy = false, detail: string | null = null): void {
  stopElapsedTicker();
  const status = document.getElementById('dv-status');
  if (!status) return;
  status.textContent = '';
  if (text) {
    const lines = document.createElement('span');
    lines.className = 'dv-status-lines';
    const main = document.createElement('span');
    main.className = 'dv-status-main';
    main.textContent = text;
    lines.appendChild(main);
    if (busy) {
      const sub = document.createElement('span');
      sub.className = 'dv-status-detail';
      sub.id = 'dv-status-detail';
      sub.textContent = detail ?? '';
      lines.appendChild(sub);
    }
    status.appendChild(lines);
    if (busy) status.insertAdjacentHTML('beforeend', brainLoaderSvg(false));
  }
  status.style.display = text ? 'flex' : 'none';
}

function setStatusDetail(detail: string): void {
  const sub = document.getElementById('dv-status-detail');
  if (sub) sub.textContent = detail;
}

// While the server builds the graph the browser has NOTHING to count (one
// request, no bytes yet), so the honest signal is that time is passing.
let elapsedTimer: number | null = null;
function startElapsedTicker(label: string): void {
  stopElapsedTicker();
  const t0 = performance.now();
  const paint = (): void => {
    const s = Math.round((performance.now() - t0) / 1000);
    setStatusDetail(s >= 2 ? `${label} · ${s}s` : label);
  };
  paint();
  elapsedTimer = window.setInterval(paint, 1000);
}
function stopElapsedTicker(): void {
  if (elapsedTimer !== null) window.clearInterval(elapsedTimer);
  elapsedTimer = null;
}

const fmtCount = (n: number): string => n.toLocaleString();
const fmtBytes = (n: number): string => n >= 1048576
  ? `${(n / 1048576).toFixed(1)} MB`
  : `${Math.max(1, Math.round(n / 1024))} KB`;

/** Read a JSON body chunk by chunk so the received size can be shown. */
async function readJsonWithProgress(resp: Response, onBytes: (received: number) => void): Promise<unknown> {
  if (!resp.body) return resp.json();
  const reader = resp.body.getReader();
  const chunks: Uint8Array[] = [];
  let received = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    chunks.push(value);
    received += value.length;
    onBytes(received);
  }
  const all = new Uint8Array(received);
  let offset = 0;
  for (const chunk of chunks) {
    all.set(chunk, offset);
    offset += chunk.length;
  }
  return JSON.parse(new TextDecoder().decode(all));
}

async function loadAndRender(): Promise<void> {
  const stage = document.getElementById('dv-stage');
  if (!stage) return;
  const seq = ++fetchSeq;
  const layers = selectedLayers();

  disposeScene?.();
  disposeScene = null;

  if (layers.length === 0) {
    setStatus('Pick at least one connection layer.');
    return;
  }
  setStatus('Charting the docuverse…', true);
  startElapsedTicker('Gathering every connected text');

  try {
    const focus = window.__docuverse?.focus;
    const journal = window.__docuverse?.journal;
    const params = new URLSearchParams({ layers: layers.join(',') });
    if (focus) params.set('focus', focus);
    if (journal) params.set('journal', journal); // lit-up set, graph unscoped
    // DEV ONLY: ?payload=<same-origin url> renders a saved snapshot (e.g. a
    // prod payload) instead of the local API — local data lacks the citation
    // matching that gives the real map its shape. Local (.test) hosts only.
    const devPayload = window.location.hostname.endsWith('.test')
      ? new URLSearchParams(window.location.search).get('payload')
      : null;
    const resp = await fetch(
      devPayload && devPayload.startsWith('/') ? devPayload : `/api/docuverse/data?${params}`,
    );
    if (seq !== fetchSeq) { await resp.body?.cancel(); return; }
    if (!resp.ok) {
      await resp.text(); // drain (CLAUDE.md §"Fetch responses get drained")
      throw new Error(`data fetch failed (${resp.status})`);
    }
    stopElapsedTicker();
    setStatusDetail('Receiving the map');
    const payload = (await readJsonWithProgress(resp, (received) => {
      if (seq === fetchSeq) setStatusDetail(`Receiving the map · ${fmtBytes(received)}`);
    })) as DocuversePayload;
    if (seq !== fetchSeq) return; // a newer toggle superseded this fetch

    if (payload.nodes.length === 0) {
      setStatus(focus
        ? 'This book isn’t linked into the docuverse on these layers yet — verify citations, hypercite across books, or add a layer.'
        : 'No connected works on these layers yet — link some texts, or add a layer.');
      return;
    }

    setStatusDetail(`Placing ${fmtCount(payload.nodes.length)} texts and ${fmtCount(payload.edges.length)} links`);
    const { startScene } = await import('./scene');
    if (seq !== fetchSeq) return;
    setStatus(null);
    lastPayload = payload; // theme switches rebuild from this, no refetch
    heldOnlyPayload = null;
    const view = viewPayload()!;
    if (view.nodes.length === 0) {
      setStatus('None of these works link to another text held in Hyperlit yet.');
      return;
    }
    disposeScene = startScene(stage, view);
  } catch (error) {
    log.error(`Docuverse failed to load: ${(error as Error).message}`, 'docuverse3d');
    if (seq === fetchSeq) setStatus('The docuverse could not be loaded. Try refreshing.');
  }
}

document.querySelectorAll<HTMLInputElement>('.dv-layers input[data-layer]').forEach((el) => {
  el.addEventListener('change', () => void loadAndRender());
});

// Legend + "Connected by" collapse to their title. Phones start collapsed
// (screen space is the scene's); desktop starts open but can tuck them away.
function wireCollapsibles(): void {
  const compact = !!window.matchMedia?.('(max-width: 700px)').matches
    || !!window.matchMedia?.('(pointer: coarse)').matches;
  document.querySelectorAll<HTMLButtonElement>('.dv-collapse-toggle').forEach((btn) => {
    const target = document.getElementById(btn.dataset.target ?? '');
    if (!target) return;
    const set = (open: boolean): void => {
      target.hidden = !open;
      btn.setAttribute('aria-expanded', String(open));
    };
    btn.addEventListener('click', () => set(!!target.hidden)); // !! — `hidden` types as boolean|'until-found'
    if (compact) set(false);
  });
}

heldOnlyBox?.addEventListener('change', () => rebuildFromCache());

wireCollapsibles();
wireThemePicker();
void loadAndRender();
