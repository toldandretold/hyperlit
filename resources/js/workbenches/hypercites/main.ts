/**
 * /maintainer/hypercites — the citation-graph review console (standalone,
 * non-SPA, admin-only; see Maintainer\HyperciteConsoleController).
 *
 * One entry, two pages, decided by `window.__hyperciteConsole.slug`: the INDEX
 * picks a journal, the DETAIL page reviews one journal's hypercite candidates —
 * citing article framed left, cited article framed right, evidence + verdict in
 * the list column. Approve mints the hypercite; the right pane then reloads at
 * the new anchor so you SEE what you just created.
 */

import { log } from '../../utilities/logger';
import {
  api, isOwnerApi, scopeBase, useOwnerApi,
  type Candidate, type MostCitedRow, type RunStatus, type ScanEstimate,
} from './api';
import { ReaderPane, type MarkSpec } from './panes';
import { purgeBookFromIdb } from './idbPurge';
import { downloadUrl } from '../shared/downloadUrl';
import { followFrameTheme } from '../shared/frameTheme';

interface ConsoleBoot {
  slug: string | null;
  shelfId: string | null;
  scopeLabel: string | null;
  /** Set only on the shelf-owner workbench (/a/{slug}/hypercites): its API base. */
  apiBase: string | null;
}

/** Why a shelf owner may not approve a row — said in the row and on the button. */
const NOT_MINTABLE: Record<string, string> = {
  not_your_book: 'The citing book isn’t yours — a hypercite edits the citing book, so only its owner (or the maintainer) can add one.',
  cited_not_verified: 'The cited book is someone else’s upload — from here you can hypercite your own books and the commons copies of published works.',
};

const scanEstimateText = (e: ScanEstimate): string =>
  `${e.books_to_scan} of this shelf’s ${e.books} book(s) need their references resolved first `
  + `(${e.references} reference(s)). That scan is billed to your credit at metered cost; `
  + 'detection itself is free.';

const bootOf = (): ConsoleBoot => {
  const raw = (window as unknown as { __hyperciteConsole?: Partial<ConsoleBoot> }).__hyperciteConsole ?? {};
  return {
    slug: raw.slug ?? null,
    shelfId: raw.shelfId ?? null,
    scopeLabel: raw.scopeLabel ?? null,
    apiBase: raw.apiBase ?? null,
  };
};

const el = <T extends HTMLElement>(id: string): T | null => document.getElementById(id) as T | null;

/* ────────────────────────────── Index ────────────────────────────── */

function candidateCountsLabel(c: Record<string, number>, fallback: string): string {
  const parts: string[] = [];
  for (const key of ['matched', 'applied', 'pending', 'rejected'] as const) {
    if (c[key]) parts.push(`${c[key]} ${key}`);
  }
  return parts.length ? parts.join(' · ') : fallback;
}

function scopeIndexRow(href: string, nameText: string, countsText: string): HTMLAnchorElement {
  const row = document.createElement('a');
  row.className = 'hx-journal-row';
  row.href = href;
  row.setAttribute('role', 'listitem');

  const name = document.createElement('span');
  name.className = 'hx-jname';
  name.textContent = nameText;
  const counts = document.createElement('span');
  counts.className = 'hx-jcounts';
  counts.textContent = countsText;

  row.append(name, counts);
  return row;
}

async function initIndex(): Promise<void> {
  const journalsList = el<HTMLDivElement>('hx-journals-list');
  const journalsEmpty = el<HTMLParagraphElement>('hx-journals-empty');
  const shelvesList = el<HTMLDivElement>('hx-shelves-list');
  const shelvesEmpty = el<HTMLParagraphElement>('hx-shelves-empty');
  if (!journalsList) return;

  try {
    const { journals, shelves } = await api.journals();
    if (!journals.length && journalsEmpty) journalsEmpty.hidden = false;
    if (!shelves.length && shelvesEmpty) shelvesEmpty.hidden = false;

    for (const j of journals) {
      journalsList.appendChild(scopeIndexRow(
        `/maintainer/hypercites/${encodeURIComponent(j.slug)}`,
        j.display_name,
        candidateCountsLabel(j.candidates || {}, 'no candidates yet'),
      ));
    }
    if (shelvesList) {
      for (const s of shelves) {
        shelvesList.appendChild(scopeIndexRow(
          `/maintainer/hypercites/shelf/${encodeURIComponent(s.shelf_id)}`,
          `${s.name} — ${s.creator}`,
          `${s.item_count} books · ${candidateCountsLabel(s.candidates || {}, 'no candidates yet')}`,
        ));
      }
    }
  } catch (err) {
    log.error('hypercites: index load failed', 'maintainer', err);
    if (journalsEmpty) {
      journalsEmpty.hidden = false;
      journalsEmpty.textContent = 'Failed to load — are you logged in as an admin?';
    }
  }
}

/* ────────────────────────────── Detail ────────────────────────────── */

interface DetailState {
  base: string;
  candidates: Candidate[];
  applied: Candidate[];   // the permanent per-scope record, independent of filters
  selected: Candidate | null;
  pollTimer: number | null;
  pollingRunId: string | null;
}

function initDetail(boot: ConsoleBoot): void {
  const state: DetailState = {
    base: scopeBase(boot.slug, boot.shelfId),
    candidates: [],
    applied: [],
    selected: null,
    pollTimer: null,
    pollingRunId: null,
  };
  const titleEl = el<HTMLHeadingElement>('hx-title');
  if (titleEl && boot.scopeLabel) titleEl.textContent = boot.scopeLabel;
  initColumnResizers();
  followFrameTheme(document.getElementById('hx-citing') as HTMLIFrameElement);
  const citingPane = new ReaderPane('hx-citing', 'hx-citing-placeholder', 'hx-citing-label');
  const citedPane = new ReaderPane('hx-cited', 'hx-cited-placeholder', 'hx-cited-label');

  const runStatusEl = el<HTMLSpanElement>('hx-run-status');
  const setRunStatus = (t: string) => { if (runStatusEl) runStatusEl.textContent = t; };

  /* ── Candidate list ── */

  const filters = (): Record<string, string> => {
    const out: Record<string, string> = {};
    const status = el<HTMLSelectElement>('hx-filter-status')?.value ?? '';
    const method = el<HTMLSelectElement>('hx-filter-method')?.value ?? '';
    if (status) out.status = status;
    if (method) out.match_method = method;
    if (el<HTMLInputElement>('hx-filter-internal')?.checked) out.internal = '1';
    return out;
  };

  const statusBadge = (c: Candidate): string => {
    // Error first, and deliberately not gated on a status: the detector writes
    // content_changed_since_apply on a `pending` row (CandidateDetector::upsert),
    // never on `failed`, so the old status === 'failed' gate meant this badge
    // never appeared for the case it was written for — a still-applied
    // hypercite whose citing node moved underneath it.
    if (c.error === 'content_changed_since_apply') return 'changed';
    if (c.status === 'applied') return 'applied';
    if (c.status === 'rejected') return 'rejected';
    if (c.status === 'failed') return 'failed';
    if (c.status === 'no_match') return 'not found';
    return c.has_quote ? '' : 'no quote';
  };

  async function loadCandidates(): Promise<void> {
    const list = el<HTMLDivElement>('hx-candidates-list');
    const empty = el<HTMLParagraphElement>('hx-candidates-empty');
    const count = el<HTMLSpanElement>('hx-count');
    if (!list) return;

    try {
      // Two fetches: the working list under the current filter, and the
      // PERMANENT record of applied hypercites for this scope — the whole
      // point of approving is that the result outlives the review session,
      // so it must survive a refresh regardless of what the filter shows.
      // `minted` (hypercite_id is set), not status=applied: a re-detect parks
      // an applied row at `pending` while its ↗ is still live, and asking by
      // status hid exactly the rows a reviewer most needs to see.
      const [payload, appliedPayload] = await Promise.all([
        api.candidates(state.base, filters()),
        api.candidates(state.base, { minted: '1' }),
      ]);
      state.candidates = payload.candidates;
      state.applied = appliedPayload.candidates;

      const title = el<HTMLHeadingElement>('hx-title');
      if (title) title.textContent = payload.scope.display_name;
      const meta = el<HTMLSpanElement>('hx-journal-meta');
      if (meta) meta.textContent = payload.scope.publisher ?? '';

      const total = Object.values(payload.status_counts).reduce((a, b) => a + b, 0);
      if (count) {
        count.textContent = `${payload.candidates.length} shown · ${total} total`
          + (payload.status_counts.applied ? ` · ${payload.status_counts.applied} applied` : '');
      }

      if (empty) empty.hidden = payload.candidates.length > 0 || total > 0;

      renderCandidateList();

      // A refreshed page re-attaches to an in-flight detect: the run lives on
      // the queue worker, so without this the status line sits empty and the
      // run looks dead until the operator presses detect again.
      if (payload.active_run && state.pollingRunId !== payload.active_run.id) {
        setRunStatus(payload.active_run.step_detail ?? payload.active_run.status);
        // Paint the panel from the payload we already have rather than waiting on poll()'s first
        // round trip — a reload that shows an empty header for 2.5s is the silence this replaced.
        renderRunProgress({
          id: payload.active_run.id,
          status: payload.active_run.status as RunStatus['status'],
          action: 'detect',
          step_detail: payload.active_run.step_detail,
          counts: {},
          progress: payload.active_run.progress,
          error: null,
        });
        poll(payload.active_run.id);
      }
    } catch (err) {
      log.error('hypercites: candidates load failed', 'maintainer', err);
      if (count) count.textContent = 'failed to load';
    }
  }

  /**
   * Re-render the list from state WITHOUT refetching — after approve/revert
   * the row's status just flips in place, so the operator can still see (and
   * revisit) what they just decided even when the active filter would exclude
   * it on the next fetch.
   */
  function renderCandidateList(): void {
    const list = el<HTMLDivElement>('hx-candidates-list');
    if (!list) return;
    list.textContent = '';

    let lastCiting = '';
    // Titles already headed by a DIFFERENT book: a second library copy of the
    // same work (duplicate journal lanes) — say so instead of repeating the
    // header as if the list had glitched.
    const headedTitles = new Map<string, string>();
    for (const c of state.candidates) {
      if (c.citing_book !== lastCiting) {
        lastCiting = c.citing_book;
        const title = c.citing_title ?? c.citing_book;
        const group = document.createElement('div');
        group.className = 'hx-citing-group';
        const firstBook = headedTitles.get(title);
        const isCopy = firstBook !== undefined && firstBook !== c.citing_book;
        if (!isCopy) headedTitles.set(title, c.citing_book);
        group.textContent = isCopy ? `${title} · another copy` : title;
        group.title = [`${c.citing_author ?? ''} ${c.citing_year ?? ''}`.trim(), `book ${c.citing_book}`,
          isCopy ? `same title as book ${firstBook} — a duplicate copy (php artisan journal:dedupe-lanes)` : '']
          .filter(Boolean).join('\n');
        list.appendChild(group);
      }
      const row = buildRow(c);
      if (state.selected?.id === c.id) row.classList.add('hx-row-selected');
      list.appendChild(row);
    }

    renderAppliedSection();
    updateBatchButton();
  }

  /** The permanent per-scope record: every applied hypercite, always visible. */
  function renderAppliedSection(): void {
    const section = el<HTMLDivElement>('hx-applied-section');
    const list = el<HTMLDivElement>('hx-applied-list');
    const count = el<HTMLSpanElement>('hx-applied-count');
    if (!section || !list) return;

    section.hidden = state.applied.length === 0;
    if (count) count.textContent = String(state.applied.length);
    list.textContent = '';

    for (const c of state.applied) {
      const row = buildRow(c);
      // Flat section, so the row carries BOTH sides (the main list gets the
      // citing side from its group headers).
      const title = row.querySelector('.hx-row-title');
      if (title) title.textContent = `${c.citing_title ?? c.citing_book} → ${c.cited_title ?? c.cited_book}`;
      if (state.selected?.id === c.id) row.classList.add('hx-row-selected');
      list.appendChild(row);
    }
  }

  function buildRow(c: Candidate): HTMLElement {
    const row = document.createElement('div');
    row.className = 'hx-row';
    row.dataset.id = c.id;
    row.setAttribute('role', 'listitem');

    const title = document.createElement('span');
    title.className = 'hx-row-title';
    title.textContent = `→ ${c.cited_title ?? c.cited_book}`;
    row.appendChild(title);

    if (c.has_quote) {
      const q = document.createElement('span');
      q.className = 'hx-badge hx-badge-quote';
      q.textContent = c.quote_kind === 'blockquote' ? '❝ block' : '❝ quote';
      row.appendChild(q);
    }
    if (c.match_method) {
      const m = document.createElement('span');
      m.className = 'hx-badge';
      m.textContent = c.match_method === 'fts_fuzzy'
        ? `fuzzy ${Math.round(Number(c.match_score ?? 0) * 100)}%`
        : c.match_method + ((c.match_occurrences ?? 1) > 1 ? ` ×${c.match_occurrences}` : '');
      row.appendChild(m);
    }
    const s = statusBadge(c);
    if (s) {
      const b = document.createElement('span');
      b.className = `hx-badge hx-badge-${c.status}`;
      b.textContent = s;
      row.appendChild(b);
    }

    if (c.citing_missing) {
      const b = document.createElement('span');
      b.className = 'hx-badge hx-badge-failed';
      b.textContent = 'stale';
      b.title = 'The citing paragraph no longer exists — the book was reconverted or edited since detection. Run “detect candidates”: it re-keys this citation if it still exists and deletes the row if it does not.';
      row.appendChild(b);
    }

    // Owner workbench: a row this viewer may not approve says so up front.
    if (c.mintable === false) {
      const b = document.createElement('span');
      b.className = 'hx-badge';
      b.textContent = 'view only';
      b.title = NOT_MINTABLE[c.not_mintable_reason ?? ''] ?? 'You can’t approve this one.';
      row.appendChild(b);
    }

    row.addEventListener('click', () => select(c));
    return row;
  }

  /**
   * What to MARK in the citing pane: the quote beside the marker (found live,
   * nearest the marker offset — the stored text may have been truncated for
   * transport, and the node's text shifts once a ↗ is spliced in), the whole
   * blockquote, or failing both the claim sentence. APPLIED rows get no marks
   * at all — the real ↗ and the hypercite underline ARE the evidence then.
   */
  function citingMarks(c: Candidate): MarkSpec[] {
    if (c.status === 'applied') return [];
    if (c.quote_kind === 'inline' && c.quote_text) {
      const text = c.quote_text.replace(/\.\.\.$|…$/u, ''); // transport truncation
      return [{ nodeId: c.citing_node_id, search: { text, near: c.marker_offset } }];
    }
    if (c.quote_kind === 'blockquote' && c.quote_node_id) {
      return [{ nodeId: c.quote_node_id, wholeNode: true }];
    }
    if (c.claim_start !== null && c.claim_end !== null) {
      return [{ nodeId: c.citing_node_id, range: { start: c.claim_start, end: c.claim_end } }];
    }
    return [];
  }

  /**
   * What to MARK in the cited pane: the located span(s), exactly as charData
   * would store them. Skipped once applied — the real hypercite underline is
   * the mark then, and the pane deep-links to it.
   */
  function citedMarks(c: Candidate): MarkSpec[] {
    if (c.status === 'applied') return [];
    // Prefer the SELECTED location's spans over the mirrored columns: the
    // arrows update the selection locally and re-render before the server
    // round-trip settles, so reading the mirror here would mark the previous
    // occurrence for one frame.
    const chosen = c.match_locations?.[c.match_location_index]?.char_data ?? c.match_char_data;
    if (!chosen) return [];
    return Object.entries(chosen).map(([nodeId, span]) => ({
      nodeId,
      range: { start: span.charStart, end: span.charEnd },
    }));
  }

  /**
   * Where the cited pane should scroll for the selected occurrence. Falls back
   * to the mirrored `cited_start_line` for rows detected before locations were
   * stored.
   */
  function citedStartLine(c: Candidate): string | null {
    const line = c.location_start_lines?.[c.match_location_index] ?? c.cited_start_line;
    return line !== null && line !== undefined ? String(line) : null;
  }

  /**
   * The `↑ 3 / 9 ↓` picker. Hidden whenever there is nothing to choose between,
   * so the ordinary single-match candidate looks exactly as it did.
   *
   * No wrap-around, ends disabled — matching hyperlitContainer/highlightNav —
   * because with a visible counter the disabled end IS the "that's all of them"
   * signal, and a silent jump from 9 back to 1 reads as a glitch.
   */
  function renderOccurrencePicker(c: Candidate): void {
    const wrap = el<HTMLSpanElement>('hx-occurrence');
    const prev = el<HTMLButtonElement>('hx-occ-prev');
    const next = el<HTMLButtonElement>('hx-occ-next');
    const count = el<HTMLSpanElement>('hx-occ-count');
    if (!wrap || !prev || !next || !count) return;

    const total = c.match_locations?.length ?? 0;
    // An applied row's target is fixed: moving it would leave the minted
    // hypercite pointing at text nobody chose (the server refuses too).
    if (total < 2 || c.hypercite_id) {
      wrap.hidden = true;
      // Disabled as well as hidden, so the arrows can never be BOTH visible and
      // inert — the state a stray author `display` rule put them in once, where
      // they read as live controls that silently do nothing.
      prev.disabled = true;
      next.disabled = true;
      count.textContent = '';
      return;
    }

    const at = c.match_location_index;
    wrap.hidden = false;
    // When the sentence's quotations each matched, say WHICH one this location
    // is — "2 / 3 · quote B" — so the reviewer can tell "same words, another
    // place" from "the other quotation".
    const readings = [...new Set((c.match_locations ?? []).map((l) => l.quote).filter((q): q is string => !!q))];
    const reading = c.match_locations?.[at]?.quote;
    const which = readings.length > 1 && reading
      ? ` · quote ${String.fromCharCode(65 + readings.indexOf(reading))} of ${readings.length}`
      : '';
    count.textContent = `${at + 1} / ${total}${which}`;
    prev.disabled = at <= 0;
    next.disabled = at >= total - 1;
    const label = readings.length > 1 ? 'match' : 'occurrence';
    prev.title = `Previous ${label} (${at + 1} / ${total})`;
    next.title = `Next ${label} (${at + 1} / ${total})`;
  }

  /** Step the selection, persist it, and move the cited pane onto it. */
  async function moveOccurrence(delta: number): Promise<void> {
    const c = state.selected;
    if (!c) return;
    const target = c.match_location_index + delta;
    const location = c.match_locations?.[target];
    if (!location) return;

    const status = el<HTMLSpanElement>('hx-selected-status');
    // Optimistic: the panes reload on the way, and the server is authoritative
    // on the next load. A refusal below puts the WHOLE previous selection back
    // (index, span, and which quotation it was).
    const previous = {
      match_location_index: c.match_location_index,
      match_char_data: c.match_char_data,
      match_node_ids: c.match_node_ids,
      match_method: c.match_method,
      match_score: c.match_score,
      quote_text: c.quote_text,
    };
    c.match_location_index = target;
    c.match_char_data = location.char_data;
    c.match_node_ids = location.node_ids;
    c.match_method = location.method;
    c.match_score = location.score;
    // A sentence with two quotations offers a location per quotation: stepping
    // onto the other one switches the quote (card + citing-pane mark) too.
    if (location.quote) c.quote_text = location.quote;
    select(c, true);

    const restore = (): void => {
      Object.assign(c, previous);
      select(c, true);
    };
    try {
      const { data } = await api.chooseOccurrence(c.id, target);
      if (typeof data.chosen !== 'number') {
        restore();
        if (status) status.textContent = data.message ?? `could not move (${data.refusal ?? 'refused'})`;
      }
    } catch (err) {
      log.error('hypercites: choose occurrence failed', 'maintainer', err);
      restore();
      if (status) status.textContent = 'could not move — see console';
    }
  }

  el<HTMLButtonElement>('hx-occ-prev')?.addEventListener('click', () => void moveOccurrence(-1));
  el<HTMLButtonElement>('hx-occ-next')?.addEventListener('click', () => void moveOccurrence(1));

  let reasonsFor: string | null = null;
  function select(c: Candidate, forcePanes = false): void {
    state.selected = c;
    document.querySelectorAll('.hx-row').forEach((r) =>
      r.classList.toggle('hx-row-selected', (r as HTMLElement).dataset.id === c.id));

    // Hash targets must be what the reader's resolver understands: a NUMERIC
    // startLine (the node's DOM id) or a REAL hypercite record's id — a
    // data-node-id resolves to nothing, and the citing-side ↗ anchor id is a
    // plain <a id>, NOT a hypercite record: hypercite_-prefixed hashes route
    // into store lookups + fetch-on-demand that can never resolve it (flaked
    // the e2e). So the citing pane always targets the paragraph's startLine —
    // the ↗ is right there. forcePanes reloads even under an unchanged URL:
    // approve/revert changed the citing book's CONTENT, not its URL.
    const citingTarget = c.citing_start_line !== null ? String(c.citing_start_line) : null;
    citingPane.show(c.citing_book, citingTarget, `citing — ${c.citing_title ?? c.citing_book}`, citingMarks(c), forcePanes);
    // Ownership, not status: a re-detect parks an applied row at `pending`
    // with its hypercite still live, and that row should still open on the
    // real hypercite rather than falling back to a bare line number.
    const citedTarget = c.hypercite_id ? c.hypercite_id : citedStartLine(c);
    citedPane.show(c.cited_book, citedTarget, `cited — ${c.cited_title ?? c.cited_book}`, citedMarks(c), forcePanes);

    const card = el<HTMLDivElement>('hx-selected');
    const metaEl = el<HTMLDivElement>('hx-selected-meta');
    const quoteEl = el<HTMLQuoteElement>('hx-selected-quote');
    const approve = el<HTMLButtonElement>('hx-approve');
    const status = el<HTMLSpanElement>('hx-selected-status');
    if (!card || !metaEl || !quoteEl || !approve) return;

    card.hidden = false;
    const bits = [
      `ref ${c.reference_id}`,
      c.is_internal ? 'internal' : 'external',
      // Number() first: Postgres floats arrive as STRINGS through PDO/JSON,
      // and "1".toFixed throws — which silently killed select() right here,
      // leaving the revert button permanently hidden (caught by the e2e spec).
      c.match_method ? `${c.match_method} ${Number(c.match_score ?? 0).toFixed(2)}` : null,
      // Still worth saying — but it is now an instruction the reviewer can act
      // on, with the arrows beside the verdict buttons.
      (c.match_occurrences ?? 0) > 1 ? `${c.match_occurrences} occurrences — step through to pick` : null,
      c.error,
    ].filter(Boolean);
    metaEl.textContent = bits.join(' · ');
    quoteEl.textContent = c.quote_text ?? '(no direct quote — citation-only candidate)';
    quoteEl.hidden = false;
    renderOccurrencePicker(c);

    // A candidate that still owns a hypercite is never appliable whatever its
    // status says — the server refuses `already_minted`, because minting again
    // hangs a second ↗ off the same citation and orphans the first.
    const owns = Boolean(c.hypercite_id);
    // `mintable === false` only ever arrives on the shelf-owner workbench: the
    // server will refuse this viewer (403), so the button says why instead.
    const barred = c.mintable === false;
    approve.disabled = c.status !== 'matched' || owns || barred;
    approve.title = barred
      ? (NOT_MINTABLE[c.not_mintable_reason ?? ''] ?? 'You can’t approve this one.')
      : owns
      ? 'Already minted — revert first if this needs re-applying.'
      : c.status === 'matched'
        ? 'Mint the hypercite'
        : `Not appliable from status "${c.status}"${c.has_quote ? '' : ' — no quote was detected'}`;
    // Mirror approve's pattern: always VISIBLE, disabled when inapplicable —
    // a button that only exists in one state is a button nobody can find.
    // Gated on OWNERSHIP, not on status === 'applied': a re-detect parks an
    // applied row at `pending` while its hypercite is still live, and the old
    // status gate left exactly those rows with no way out of the console.
    const revert = el<HTMLButtonElement>('hx-revert');
    if (revert) {
      revert.hidden = false;
      revert.disabled = !owns;
      revert.title = owns
        ? 'Undo this hypercite: the ↗ is removed from the citing article and the link deleted; the candidate returns to matched.'
        : 'Only an applied hypercite can be reverted — select one under “applied hypercites”.';
    }
    if (status) status.textContent = barred ? (NOT_MINTABLE[c.not_mintable_reason ?? ''] ?? '') : '';
    // Reject and revert are writes about the citing book too — same bar.
    const reject = el<HTMLButtonElement>('hx-reject');
    if (reject) reject.disabled = barred;
    const redetect = el<HTMLButtonElement>('hx-redetect');
    if (redetect) {
      redetect.disabled = owns;
      redetect.title = owns
        ? 'This citation owns a minted hypercite — ↩ revert first, then re-detect.'
        : "Re-run today's matcher on THIS citation only and update it in place — no journal re-scan.";
    }
    // Reject reasons belong to ONE candidate: clear them when the selection
    // moves, not when select() re-runs for the same row (occurrence moves).
    if (reasonsFor !== c.id) {
      reasonsFor = c.id;
      const expected = el<HTMLInputElement>('hx-expected-quote');
      if (expected) expected.value = '';
      const note = el<HTMLInputElement>('hx-reject-note');
      if (note) note.value = '';
    }
    if (revert && barred) revert.disabled = true;
  }

  /* ── Verdicts ── */

  el<HTMLButtonElement>('hx-approve')?.addEventListener('click', async () => {
    const c = state.selected;
    const status = el<HTMLSpanElement>('hx-selected-status');
    if (!c) return;
    if (status) status.textContent = 'minting…';
    try {
      const { status: http, data } = await api.approve(c.id);
      if (data.applied) {
        if (status) status.textContent = `✓ hypercited (${data.hyperciteId})`;
        // Flip in place, no refetch — the active filter would drop the row and
        // take the review context with it. select() re-runs so the card shows
        // ↩ revert and the cited pane lands on the real hypercite.
        c.status = 'applied';
        c.error = null;
        c.hypercite_id = data.hyperciteId ?? null;
        c.anchor_id = data.anchorId ?? null;
        if (!state.applied.some((a) => a.id === c.id)) state.applied.unshift(c);
        renderCandidateList();
        // Evict BOTH mutated books from the shared local cache FIRST — a
        // forced pane reload against the stale cache has rendered pre-splice
        // citing content, and the cited pane misses its new underline.
        await Promise.all([purgeBookFromIdb(c.citing_book), purgeBookFromIdb(c.cited_book)]);
        select(c, true); // force: the citing pane's content changed under the same URL
        if (status) status.textContent = `✓ hypercited (${data.hyperciteId})`;
      } else if (http === 409) {
        // already_minted is the OPPOSITE of stale — the row still owns a live
        // hypercite, so re-detecting is exactly the wrong advice. Refetch so
        // the buttons stop offering an approve the server will never accept.
        if (data.refusal === 'already_minted') {
          if (status) status.textContent = 'already minted — ↩ revert first, then re-approve';
          await loadCandidates();
        } else if (status) {
          status.textContent = `stale (${data.refusal}) — re-run detect, then re-review`;
        }
      } else {
        if (status) status.textContent = data.message ?? `refused (${data.refusal ?? http})`;
      }
    } catch (err) {
      log.error('hypercites: approve failed', 'maintainer', err);
      if (status) status.textContent = 'approve failed — see console';
    }
  });

  el<HTMLButtonElement>('hx-revert')?.addEventListener('click', async () => {
    const c = state.selected;
    const status = el<HTMLSpanElement>('hx-selected-status');
    if (!c) return;
    if (status) status.textContent = 'reverting…';
    try {
      const { status: http, data } = await api.revert(c.id);
      if (data.reverted) {
        c.status = 'matched';
        c.error = null;
        c.hypercite_id = null;
        c.anchor_id = null;
        state.applied = state.applied.filter((a) => a.id !== c.id);
        renderCandidateList();
        await Promise.all([purgeBookFromIdb(c.citing_book), purgeBookFromIdb(c.cited_book)]);
        select(c, true);
        if (status) status.textContent = '↩ reverted — back to matched';
      } else if (http === 409) {
        if (status) status.textContent = `stale (${data.refusal}) — the citing text changed since apply; remove by hand in the reader`;
      } else {
        if (status) status.textContent = data.message ?? `refused (${data.refusal ?? http})`;
      }
    } catch (err) {
      log.error('hypercites: revert failed', 'maintainer', err);
      if (status) status.textContent = 'revert failed — see console';
    }
  });

  /** Download a candidate's matching case (operator console only). */
  function downloadCase(id: string): boolean {
    const url = api.caseUrl(id);
    if (!url) return false;
    downloadUrl(url);
    return true;
  }

  el<HTMLButtonElement>('hx-redetect')?.addEventListener('click', async () => {
    const c = state.selected;
    const status = el<HTMLSpanElement>('hx-selected-status');
    const button = el<HTMLButtonElement>('hx-redetect');
    if (!c || !button) return;
    button.disabled = true;
    if (status) status.textContent = '↻ re-detecting…';
    try {
      const { data } = await api.redetect(c.id);
      if (!data.ok) {
        if (status) status.textContent = data.message ?? `refused (${data.refusal ?? 'error'})`;
        return;
      }
      await loadCandidates();
      // Re-select the fresh row; it may have left the current filter (a
      // rejected row comes back matched), in which case say where it went.
      const fresh = state.candidates.find((x) => x.id === c.id);
      if (fresh) select(fresh, true);
      const where = data.readings && data.readings > 1 ? ` · ${data.occurrences} matches across ${data.readings} quotes` : '';
      if (status) {
        status.textContent = `↻ ${data.status}${where}` + (fresh ? '' : ' (now outside this filter)');
      }
    } catch (err) {
      log.error('hypercites: re-detect failed', 'maintainer', err);
      if (status) status.textContent = 're-detect failed — see console';
    } finally {
      button.disabled = false;
    }
  });

  el<HTMLButtonElement>('hx-case')?.addEventListener('click', () => {
    const c = state.selected;
    const status = el<HTMLSpanElement>('hx-selected-status');
    if (c && downloadCase(c.id) && status) status.textContent = '⤓ case downloading';
  });

  el<HTMLButtonElement>('hx-reject')?.addEventListener('click', async () => {
    const c = state.selected;
    const status = el<HTMLSpanElement>('hx-selected-status');
    if (!c) return;
    const expectedEl = el<HTMLInputElement>('hx-expected-quote');
    const noteEl = el<HTMLInputElement>('hx-reject-note');
    const why = {
      expected_quote: expectedEl?.value.trim() || undefined,
      note: noteEl?.value.trim() || undefined,
    };
    try {
      const { data } = await api.reject(c.id, why);
      if (status) status.textContent = data.rejected ? '✕ rejected' : (data.message ?? 'not rejectable');
      if (data.rejected) {
        if (expectedEl) expectedEl.value = '';
        if (noteEl) noteEl.value = '';
        // The case is fetched AFTER the reject lands, so it carries the
        // reviewer's expected quote as its answer.
        if (downloadCase(c.id) && status) status.textContent = '✕ rejected · ⤓ case downloading';
        await loadCandidates();
      }
    } catch (err) {
      log.error('hypercites: reject failed', 'maintainer', err);
      if (status) status.textContent = 'reject failed — see console';
    }
  });

  /* ── Batch approve: offered only when the visible filter is the policy's
        shape (matched + exact), and the server re-checks every row anyway.

        BLOCKQUOTES ARE EXCLUDED HERE TOO — mirroring AutoApprovePolicy, which
        refuses them however exact the match, because their attribution is
        inferred from position rather than written by the author. Without the
        mirror the button offers rows the server will always skip, and the count
        in the confirm prompt is a promise the batch cannot keep. ── */

  const batchEligible = (c: Candidate): boolean =>
    c.status === 'matched' && c.match_method === 'exact'
    && (c.match_occurrences ?? 1) === 1 && c.quote_kind === 'inline'
    && c.mintable !== false;

  function updateBatchButton(): void {
    const btn = el<HTMLButtonElement>('hx-batch-approve');
    if (!btn) return;
    const f = filters();
    const eligible = f.status === 'matched' && f.match_method === 'exact'
      && state.candidates.some(batchEligible);
    btn.hidden = !eligible;
  }

  el<HTMLButtonElement>('hx-batch-approve')?.addEventListener('click', async () => {
    const ids = state.candidates.filter(batchEligible).map((c) => c.id).slice(0, 25);
    if (!ids.length) return;
    if (!window.confirm(`Approve ${ids.length} exact-match candidates? The server re-checks each against the policy.`)) return;
    setRunStatus('batch approving…');
    try {
      const { data } = await api.batchApprove(state.base, ids);
      setRunStatus(`batch: ${data.applied ?? 0} applied, ${data.skipped_policy ?? 0} skipped, ${data.failed ?? 0} failed`
        + (data.skipped_not_mintable ? `, ${data.skipped_not_mintable} not yours to approve` : ''));
      await loadCandidates();
    } catch (err) {
      log.error('hypercites: batch approve failed', 'maintainer', err);
      setRunStatus('batch approve failed');
    }
  });

  /* ── Detect + poll ── */

  /**
   * When this run went (or was found) `pending`. A detect legitimately queues for a few seconds;
   * past that it is nearly always the citation-pipeline worker being down — a real and recurring
   * failure mode that the row's own watchdog does not call for THIRTY MINUTES. The panel says so
   * rather than sweeping silently for half an hour.
   */
  let queuedSince: number | null = null;

  const PHASE_LABELS: Record<string, string> = {
    scanning: 'walking citations',
    resolving: 'resolving bibliographies',
    minting: 'auto-approving',
  };

  /**
   * Paint the run panel from one poll of a run row.
   *
   * Falls back to `step_detail` whenever `progress` is absent — a run dispatched before the
   * progress column shipped, or one still being worked by a pre-deploy worker. That line already
   * carries the same book-in-hand as prose, so the panel degrades to a sentence rather than to
   * nothing. Mirrors `renderRunProgress` on the import console; the two consoles' run panels are
   * deliberately the same object.
   */
  function renderRunProgress(run: RunStatus): void {
    const panel = el<HTMLElement>('hx-run-panel');
    if (!panel) return;   // the index blade has no panel — it has no runs to show

    const p = run.progress ?? null;
    const terminal = run.status === 'completed' || run.status === 'failed';
    const queued = run.status === 'pending';
    // Owned here, not by the press: a page RELOADED onto an already-queued run must start its own
    // clock, or the "no worker picked this up" warning never fires for the operator who refreshed.
    if (queued) queuedSince ??= Date.now();
    else queuedSince = null;

    panel.hidden = false;
    panel.classList.toggle('is-done', run.status === 'completed');
    panel.classList.toggle('is-failed', run.status === 'failed');

    const title = el<HTMLElement>('hx-run-title');
    if (title) {
      title.textContent = 'detect candidates'
        + (p?.phase ? ` · ${PHASE_LABELS[p.phase] ?? p.phase}` : '')
        // Which slice. Without it, a run whose n/total restarted on its second pass looks stuck
        // on its first — and an unattended overnight journal run is a dozen slices deep.
        + ((p?.pass ?? 1) > 1 ? ` · pass ${p?.pass}` : '');
    }

    // Indeterminate whenever there is no honest denominator: queued, or a worker reporting only
    // prose. Never invent a percentage.
    const fill = el<HTMLElement>('hx-run-bar-fill');
    const determinate = !!p && p.total > 0 && !queued;
    if (fill) {
      fill.classList.toggle('is-indeterminate', !determinate && !terminal);
      fill.style.width = determinate ? `${Math.min(100, Math.round((p!.n / p!.total) * 100))}%` : '';
    }

    const count = el<HTMLElement>('hx-run-count');
    const current = el<HTMLElement>('hx-run-current');

    if (terminal) {
      if (count) count.textContent = run.status === 'completed' ? '✓' : '✗';
      if (current) {
        current.textContent = run.status === 'completed'
          ? (run.step_detail ?? 'done')
          : (run.error ?? 'failed');
      }
    } else if (queued) {
      if (count) count.textContent = '';
      const waited = queuedSince ? Date.now() - queuedSince : 0;
      if (current) {
        current.textContent = waited > 15000
          ? 'queued — no worker has picked this up (is the citation-pipeline worker running?)'
          : 'queued — waiting for a worker';
      }
    } else if (p && p.total > 0) {
      if (count) count.textContent = `${p.n} / ${p.total}`;
      if (current) current.textContent = p.title ?? p.book ?? '';
    } else {
      if (count) count.textContent = '';
      if (current) current.textContent = p?.title ?? run.step_detail ?? run.status;
    }

    const tallies = el<HTMLElement>('hx-run-tallies');
    if (tallies) {
      tallies.textContent = p
        ? [
          p.phase === 'minting'
            ? `${p.minted ?? 0} minted`
            : `${p.candidates ?? 0} candidates`,
          p.phase === 'minting' ? '' : `${p.matched ?? 0} quote-matched`,
          p.scanned ? `${p.scanned} bibliograph${p.scanned === 1 ? 'y' : 'ies'} resolved this pass` : '',
        ].filter(Boolean).join(' · ')
        : '';
    }

    // Why this is slow, and that it is continuing itself. Both facts are invisible in the numbers:
    // a `resolving` beat can sit on one book for minutes, and a sliced run's bar restarts.
    const note = el<HTMLElement>('hx-run-note');
    if (note) {
      const lines = [
        p?.phase === 'resolving'
          ? 'First pass over this book: its bibliography is being resolved against an LLM + external lookups. Minutes per article, once per book.'
          : '',
        !terminal && (p?.pass ?? 1) > 1
          ? 'This run hit its 50-minute budget and re-queued itself — it is continuing on the same run row and needs no press.'
          : '',
      ].filter(Boolean);
      note.textContent = lines.join(' ');
      note.hidden = lines.length === 0;
    }

    // Dismissable only once nothing is still moving — closing it mid-run would put the operator
    // straight back in the silence this exists to end.
    const close = el<HTMLButtonElement>('hx-run-close');
    if (close) close.hidden = !terminal;
  }

  el<HTMLButtonElement>('hx-run-close')?.addEventListener('click', () => {
    const panel = el<HTMLElement>('hx-run-panel');
    if (panel) panel.hidden = true;
  });

  el<HTMLButtonElement>('hx-detect')?.addEventListener('click', async () => {
    const auto = el<HTMLInputElement>('hx-auto-approve')?.checked ?? false;
    setRunStatus('starting…');
    // Open the panel on the press, before the first poll has anything to say. A detect can sit
    // `pending` for a while (or forever, if the citation-pipeline worker is down), and a press
    // that paints nothing for 2.5s reads as a press that did not register.
    renderRunProgress({ id: '', status: 'pending', action: 'detect', step_detail: null, counts: {}, error: null });
    try {
      let { status: http, data } = await api.detect(state.base, auto);
      // Owner workbench: a detect that would run paid bibliography scans comes back
      // as an estimate first, and only a yes sends it again with confirm.
      if (data.needs_confirm && data.estimate) {
        if (!window.confirm(`${scanEstimateText(data.estimate)}\n\nRun detection?`)) {
          setRunStatus('');
          const panel = el<HTMLElement>('hx-run-panel');
          if (panel) panel.hidden = true;
          return;
        }
        ({ status: http, data } = await api.detect(state.base, auto, true));
      }
      if (!data.run_id) {
        const why = data.message ?? `refused (${data.refusal ?? http})`;
        setRunStatus(why);
        renderRunProgress({ id: '', status: 'failed', action: 'detect', step_detail: null, counts: {}, error: why });
        return;
      }
      if (data.already_running) setRunStatus('a detect is already running — joining it');
      poll(data.run_id);
    } catch (err) {
      log.error('hypercites: detect failed to start', 'maintainer', err);
      setRunStatus('failed to start — see console');
      renderRunProgress({
        id: '', status: 'failed', action: 'detect', step_detail: null, counts: {},
        error: 'failed to start — see console',
      });
    }
  });

  function poll(runId: string): void {
    if (state.pollTimer !== null) window.clearTimeout(state.pollTimer);
    state.pollingRunId = runId;
    const tick = async (): Promise<void> => {
      if (state.pollingRunId !== runId) return; // a newer poll took over
      try {
        const run: RunStatus = await api.runStatus(runId);
        renderRunProgress(run);
        if (run.status === 'completed') {
          state.pollingRunId = null;
          setRunStatus(`✓ ${run.step_detail ?? 'done'}`);
          await loadCandidates();
          return;
        }
        if (run.status === 'failed') {
          state.pollingRunId = null;
          setRunStatus(`✗ ${run.error ?? 'failed'}`);
          return;
        }
        setRunStatus(run.step_detail ?? run.status);
        state.pollTimer = window.setTimeout(tick, 2500);
      } catch (err) {
        state.pollingRunId = null;
        log.error('hypercites: poll failed', 'maintainer', err);
        setRunStatus('poll failed — refresh to check');
        renderRunProgress({
          id: runId, status: 'failed', action: 'detect', step_detail: null, counts: {},
          error: 'poll failed — refresh to check',
        });
      }
    };
    void tick();
  }

  /* ── Most-cited tab ── */

  let mostCitedLoaded = false;

  async function loadMostCited(): Promise<void> {
    const external = el<HTMLDivElement>('hx-external-list');
    const internal = el<HTMLDivElement>('hx-internal-list');
    const count = el<HTMLSpanElement>('hx-mostcited-count');
    if (!external || !internal) return;

    try {
      const data = await api.mostCited(state.base);
      if (count) count.textContent = `${data.external.length} external · ${data.internal.length} internal`;
      external.textContent = '';
      internal.textContent = '';
      for (const r of data.external) external.appendChild(buildMostCitedRow(r));
      for (const r of data.internal) internal.appendChild(buildMostCitedRow(r));
      const importable = data.external.filter((r) => r.importable).length;
      const bulkBtn = el<HTMLButtonElement>('hx-import-all');
      if (bulkBtn) {
        bulkBtn.textContent = `⇩ import all OA (${importable})`;
        bulkBtn.disabled = importable === 0;
      }
      const dlAll = el<HTMLButtonElement>('hx-download-all');
      if (dlAll) {
        dlAll.textContent = `⇩ download all (${importable})`;
        dlAll.disabled = importable === 0;
      }
      const unchecked = data.external.filter((r) => r.claimed_open && r.open_state === 'unchecked').length;
      const checkAll = el<HTMLButtonElement>('hx-check-all');
      if (checkAll) {
        checkAll.textContent = `check claimed-open (${unchecked})`;
        checkAll.disabled = unchecked === 0;
      }
      if (data.cited_shelf) showAssessLink(data.cited_shelf.id);
      mostCitedLoaded = true;
    } catch (err) {
      log.error('hypercites: most-cited load failed', 'maintainer', err);
      if (count) count.textContent = 'failed to load';
    }
  }

  function showAssessLink(shelfId: string): void {
    const link = el<HTMLAnchorElement>('hx-assess-link');
    if (!link) return;
    link.href = `/maintainer/shelf-import/${encodeURIComponent(shelfId)}`;
    link.hidden = false;
  }

  /* ── Bulk import: the whole importable-external list in one press,
        collected onto the scope's "Cited by:" shelf for assessment. ── */

  el<HTMLButtonElement>('hx-import-all')?.addEventListener('click', async () => {
    const btn = el<HTMLButtonElement>('hx-import-all');
    const status = el<HTMLSpanElement>('hx-mc-status');
    const limit = Number(el<HTMLSelectElement>('hx-bulk-limit')?.value ?? '5');
    if (
      (limit === 0 || limit > 25)
      && !window.confirm(
        `Import ${limit === 0 ? 'ALL listed' : `up to ${limit}`} cited OA works? `
          + 'PDF fetch + OCR is charged to you. Covers the top-150 most-cited list.',
      )
    ) {
      return;
    }
    if (btn) btn.disabled = true;
    if (status) status.textContent = 'starting…';
    try {
      const { data } = await api.importCitedBulk(state.base, limit);
      if (!data.run_id) {
        if (status) status.textContent = data.message ?? 'refused';
        if (btn) btn.disabled = false;
        return;
      }
      if (data.already_running && status) status.textContent = 'an import is already running — joining it';
      pollBulk(data.run_id);
    } catch (err) {
      log.error('hypercites: bulk import failed to start', 'maintainer', err);
      if (status) status.textContent = 'failed to start — see console';
      if (btn) btn.disabled = false;
    }
  });

  function pollBulk(runId: string): void {
    const status = el<HTMLSpanElement>('hx-mc-status');
    const tick = async (): Promise<void> => {
      try {
        const run = await api.runStatus(runId);
        const shelf = (run.counts as { shelf?: { id?: string } }).shelf;
        if (shelf?.id) showAssessLink(shelf.id);
        if (run.status === 'completed') {
          if (status) status.textContent = `✓ ${run.step_detail ?? 'done'}`;
          el<HTMLButtonElement>('hx-import-all')?.removeAttribute('disabled');
          mostCitedLoaded = false;
          void loadMostCited();
          return;
        }
        if (run.status === 'failed') {
          if (status) status.textContent = `✗ ${run.error ?? 'failed'}`;
          el<HTMLButtonElement>('hx-import-all')?.removeAttribute('disabled');
          return;
        }
        if (status) status.textContent = run.step_detail ?? run.status;
        window.setTimeout(tick, 2500);
      } catch (err) {
        log.error('hypercites: bulk import poll failed', 'maintainer', err);
        if (status) status.textContent = 'poll failed — refresh to check';
        el<HTMLButtonElement>('hx-import-all')?.removeAttribute('disabled');
      }
    };
    void tick();
  }

  const OA_KIND_HELP: Record<string, string> = {
    gold: 'Gold: open at the publisher, in an open-access journal.',
    diamond: 'Diamond: open at the publisher, no author fees.',
    hybrid: 'Hybrid: this article is open at the publisher, in a subscription journal.',
    green: 'Green: the publisher page may be paywalled — the open copy is in a repository.',
    bronze: 'Bronze: free to read at the publisher, but with no open licence.',
  };

  /* Check every still-unchecked "claimed open" row, one at a time (each is a few short
     requests to Crossref / a repository — sequential on purpose, never a burst). */
  el<HTMLButtonElement>('hx-check-all')?.addEventListener('click', async () => {
    const all = el<HTMLButtonElement>('hx-check-all');
    const status = el<HTMLSpanElement>('hx-mc-status');
    if (all) all.disabled = true;
    let done = 0;
    for (;;) {
      const btn = document.querySelector<HTMLButtonElement>('#hx-external-list .hx-check-btn[data-unchecked]:not([data-tried])');
      if (!btn) break;
      btn.dataset.tried = '1';
      btn.click();
      await new Promise<void>((resolve) => {
        const wait = (): void => { if (!btn.isConnected || !btn.disabled) resolve(); else window.setTimeout(wait, 200); };
        window.setTimeout(wait, 200);
      });
      done++;
      if (status) status.textContent = `checked ${done}…`;
    }
    if (status) status.textContent = `checked ${done}`;
    mostCitedLoaded = false;
    await loadMostCited();
  });

  /* ── Owner workbench: "add to this shelf" (remembered per shelf) + download all ── */

  const toShelfKey = `hx-to-shelf:${boot.shelfId ?? ''}`;
  const toShelfBox = el<HTMLInputElement>('hx-to-shelf');
  if (toShelfBox) {
    try {
      if (window.localStorage.getItem(toShelfKey) === '0') toShelfBox.checked = false;
    } catch { /* storage unavailable — the box keeps its default */ }
    toShelfBox.addEventListener('change', () => {
      try { window.localStorage.setItem(toShelfKey, toShelfBox.checked ? '1' : '0'); } catch { /* not remembered */ }
    });
  }
  const importsGoToShelf = (): boolean => Boolean(toShelfBox?.checked);

  /* Every confirmed-open work, ONE at a time: the import worker is serial anyway, and a
     burst of status polls is what tripped the limiter before. */
  el<HTMLButtonElement>('hx-download-all')?.addEventListener('click', async () => {
    const all = el<HTMLButtonElement>('hx-download-all');
    const status = el<HTMLSpanElement>('hx-mc-status');
    const queue = Array.from(
      document.querySelectorAll<HTMLButtonElement>('#hx-external-list .hx-import-btn[data-importable]:not(:disabled)'),
    );
    if (queue.length === 0) return;
    if (!window.confirm(
      `Import ${queue.length} confirmed-open work${queue.length === 1 ? '' : 's'}`
        + `${importsGoToShelf() ? ' onto this shelf' : ''}? Any that arrive as a PDF need OCR, which is charged to you.`,
    )) return;
    if (all) all.disabled = true;
    let done = 0;
    for (const btn of queue) {
      if (!btn.isConnected) continue;
      if (status) status.textContent = `importing ${done + 1} of ${queue.length}…`;
      btn.click();
      await new Promise<void>((resolve) => {
        const wait = (): void => {
          if (!btn.isConnected || btn.dataset.settled) resolve(); else window.setTimeout(wait, 500);
        };
        wait();
      });
      done++;
    }
    if (status) status.textContent = `download all: ${done} attempted — re-run detect to match against them`;
    mostCitedLoaded = false;
    await loadMostCited();
  });

  /** An import button has reached an end state (done, failed, refused, or handed off). */
  function settle(btn: HTMLButtonElement, text: string, reenable = false): void {
    btn.textContent = text;
    btn.dataset.settled = '1';
    if (reenable) btn.disabled = false;
  }

  function buildMostCitedRow(r: MostCitedRow): HTMLElement {
    const row = document.createElement('div');
    row.className = 'hx-mc-row';
    row.setAttribute('role', 'listitem');

    const n = document.createElement('span');
    n.className = 'hx-mc-count';
    n.textContent = String(r.citing_count);
    n.title = `cited by ${r.citing_count} article(s) of this journal`;

    // The title opens the work: our held copy when there is one, else its DOI / OA page.
    const href = r.held_url || r.source_url || null;
    const t = document.createElement(href ? 'a' : 'span');
    t.className = 'hx-mc-title';
    t.textContent = `${r.title ?? '(untitled)'}${r.author ? ` — ${r.author}` : ''}${r.year ? ` (${r.year})` : ''}`;
    t.title = r.doi ?? '';
    if (href && t instanceof HTMLAnchorElement) {
      t.href = href;
      t.target = '_blank';
      t.rel = 'noopener';
    }

    // Title on its own line (wrapping), status + actions on the line below — on one
    // no-wrap line the badges squeezed the title to nothing.
    const body = document.createElement('div');
    body.className = 'hx-mc-body';
    const meta = document.createElement('div');
    meta.className = 'hx-mc-meta';
    body.append(t, meta);
    row.append(n, body);

    // The licence the work resolves to (the same resolver every import path uses). Every
    // listed copy is linkable: the badge toggles a list of them, one link per copy.
    if (!r.held && r.is_oa) {
      const copies = r.copies ?? [];
      const expandable = copies.length > 0;
      const oa = document.createElement(expandable ? 'button' : (r.oa_copy_url ? 'a' : 'span'));
      oa.className = 'hx-badge hx-mc-oa';
      const count = copies.length === 0
        ? 'no copy listed'
        : `${copies.length} cop${copies.length === 1 ? 'y' : 'ies'}${r.copies_checked ? '' : ', unchecked'}`;
      oa.textContent = `${r.license_label ?? 'open'} · ${count}${expandable ? ' ▾' : (r.oa_copy_url ? ' ↗' : '')}`;
      // What the claim rests on: the copies the fetch would try, in order. None of them
      // has been opened until an import runs — the badge says so rather than implying it.
      oa.title = [
        (r.oa_status ? OA_KIND_HELP[r.oa_status] : undefined) ?? 'Listed as open access.',
        copies.length
          ? `Copies it would try, best first: ${copies.map((c) => `${c.host} (${c.kind}, via ${c.source})`).join('; ')}.`
          : 'No open copy is listed — an import would have to go through the publisher page.',
        r.copies_checked
          ? 'Listed by the indexes; not opened until you import.'
          : 'Only OpenAlex has been asked so far; Unpaywall, CORE and others are asked when you import.',
      ].join(' ');
      if (oa instanceof HTMLAnchorElement && r.oa_copy_url) {
        oa.href = r.oa_copy_url;
        oa.target = '_blank';
        oa.rel = 'noopener';
      }
      meta.appendChild(oa);

      if (expandable && oa instanceof HTMLButtonElement) {
        oa.type = 'button';
        oa.setAttribute('aria-expanded', 'false');
        const list = document.createElement('ol');
        list.className = 'hx-mc-copies';
        list.hidden = true;
        for (const c of copies) {
          const li = document.createElement('li');
          const a = document.createElement('a');
          a.href = c.url;
          a.target = '_blank';
          a.rel = 'noopener';
          a.textContent = `${c.host} ↗`;
          a.title = c.url;
          const info = document.createElement('span');
          info.className = 'hx-mc-copy-info';
          info.textContent = ` ${c.kind} · via ${c.source}${c.license ? ` · ${c.license}` : ''}`;
          li.append(a, info);
          list.appendChild(li);
        }
        body.appendChild(list);
        oa.addEventListener('click', () => {
          list.hidden = !list.hidden;
          oa.setAttribute('aria-expanded', String(!list.hidden));
          oa.textContent = oa.textContent!.replace(/[▾▴]$/, list.hidden ? '▾' : '▴');
        });
      }
    }

    if (r.held) {
      const b = document.createElement('span');
      b.className = 'hx-badge hx-badge-applied';
      b.textContent = 'held';
      meta.appendChild(b);
    } else if (r.importable) {
      // Confirmed open by something other than an index — say what, then offer the import.
      const ok = document.createElement('span');
      ok.className = 'hx-badge hx-mc-confirmed';
      ok.textContent = '✓ open';
      ok.title = `Confirmed: ${r.open_basis ?? 'open access'}.`;
      meta.appendChild(ok);
      appendImportButton(meta, r, r.import_failed ? '↻ retry import' : '⇩ import');
    } else if (r.claimed_open) {
      // An index (OpenAlex) says this is open; nothing authoritative does. Indexes take a
      // repository RECORD for an open file and one free page for a whole book, so this is
      // shown as a claim, with a check — not as an import.
      const claim = document.createElement('span');
      claim.className = 'hx-badge hx-mc-unconfirmed';
      const checked = r.open_state === 'unconfirmed';
      claim.textContent = checked ? 'not confirmed open' : 'claimed open';
      claim.title = checked
        ? `Checked: ${r.open_basis ?? 'nothing confirmed it'}.`
        : 'An index lists this as open access. Not yet checked against the publisher or the copy itself.';
      meta.appendChild(claim);

      const check = document.createElement('button');
      check.type = 'button';
      check.className = 'hx-import-btn hx-check-btn';
      check.textContent = checked ? 'check again' : 'check';
      if (!checked) check.dataset.unchecked = '1';
      check.title = 'Ask the publisher’s registry deposit and open the repository copies to see whether this is really open.';
      check.addEventListener('click', () => void verifyRow(row, r, check));
      meta.appendChild(check);

      if (checked) appendImportButton(meta, r, 'try anyway');
    } else {
      const b = document.createElement('span');
      b.className = 'hx-badge';
      // Free to read is not free to host: an all-rights-reserved copy is never imported
      // from here (upload your own copy to work with it).
      b.textContent = !r.is_oa ? 'not OA' : r.hostable === false ? 'free to read only' : 'nothing fetchable';
      if (r.is_oa && r.hostable === false) {
        b.title = 'Readable at the publisher, but its licence does not allow a hosted copy. Upload the file yourself to add it.';
      }
      meta.appendChild(b);
    }

    return row;
  }

  /** Run the open-access check for one row and redraw it from the server's answer. */
  async function verifyRow(row: HTMLElement, r: MostCitedRow, btn: HTMLButtonElement): Promise<boolean> {
    btn.disabled = true;
    btn.textContent = 'checking…';
    try {
      const { data } = await api.verifySource(state.base, r.canonical_id);
      if (data.row) {
        row.replaceWith(buildMostCitedRow(data.row));
        return true;
      }
      btn.textContent = data.message ?? 'check failed';
    } catch (err) {
      log.error('hypercites: verify-source failed', 'maintainer', err);
      btn.textContent = 'check failed';
    }
    btn.disabled = false;
    return false;
  }

  function appendImportButton(row: HTMLElement, r: MostCitedRow, label: string): void {
    // `row` is the row's actions line (.hx-mc-meta), where the button and its badge go.
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'hx-import-btn';
    btn.textContent = label;
    if (r.importable) btn.dataset.importable = '1';
    btn.title = 'Fetch this work (may run OCR, charged to you). Re-run detect afterwards to match against it.';
    if (r.import_failed) {
      // A copy that would not fetch last time. Shown so the row stops promising what failed.
      const failed = document.createElement('span');
      failed.className = 'hx-badge hx-mc-failed';
      failed.textContent = '✗ import failed';
      failed.title = r.import_failed;
      row.appendChild(failed);
    }
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      delete btn.dataset.settled;
      btn.textContent = 'importing…';
      try {
        if (isOwnerApi()) {
          // The user-facing importer: billed to you, lands on your "Imported works" shelf
          // (and on this shelf, when "add to this shelf" is ticked).
          const toShelf = importsGoToShelf();
          const { data } = await api.ownerImportSource(state.base, r.canonical_id, toShelf);
          if (data.status === 'already_available') {
            settle(btn, toShelf ? '✓ already in the library — added to this shelf' : '✓ already in the library');
          } else if (data.import) pollOwnerImport(data.import, btn);
          else settle(btn, data.message ?? 'refused');
          return;
        }
        const { data } = await api.importSource(state.base, r.canonical_id);
        if (data.run_id) pollImport(data.run_id, btn);
        else settle(btn, data.message ?? 'refused');
      } catch (err) {
        log.error('hypercites: import-source failed', 'maintainer', err);
        settle(btn, 'failed');
      }
    });
    row.appendChild(btn);
  }

  function pollImport(runId: string, btn: HTMLButtonElement): void {
    let misses = 0;
    const tick = async (): Promise<void> => {
      try {
        const run = await api.runStatus(runId);
        if (run.status === 'completed') {
          settle(btn, '✓ imported');
          return;
        }
        if (run.status === 'failed') {
          settle(btn, `✗ ${run.error ?? 'failed'}`, true);
          return;
        }
        misses = 0;
        window.setTimeout(tick, 4000);
      } catch {
        retryOrGiveUp(++misses, tick, btn);
      }
    };
    void tick();
  }

  /**
   * A failed status poll is not a failed import: several rows importing at once can
   * trip the progress limiter (429), and the work carries on regardless. Back off and
   * ask again; only after a run of misses say so — and leave the button pressable.
   */
  function retryOrGiveUp(misses: number, tick: () => Promise<void>, btn: HTMLButtonElement): void {
    if (misses <= 8) {
      window.setTimeout(tick, Math.min(60000, 5000 * misses));
      return;
    }
    settle(btn, 'still importing? — check your import queue');
    btn.title = 'Status checks kept failing. The import itself may well have finished: reload this page to see.';
  }

  /** Owner import: follow /api/import-progress until the work lands (or fails). */
  function pollOwnerImport(importId: string, btn: HTMLButtonElement): void {
    let misses = 0;
    const tick = async (): Promise<void> => {
      try {
        const p = await api.importProgress(importId);
        if (p.status === 'complete' || p.status === 'completed') {
          settle(btn, '✓ imported — re-run detect');
          return;
        }
        if (p.status === 'failed') {
          settle(btn, `✗ ${p.detail ?? 'failed'}`, true);
          return;
        }
        if (p.status === 'awaiting_confirmation') {
          settle(btn, 'needs your OK — see your import queue');
          return;
        }
        btn.textContent = p.detail ? `importing… ${p.detail}` : 'importing…';
        misses = 0;
        window.setTimeout(tick, 4000);
      } catch {
        retryOrGiveUp(++misses, tick, btn);
      }
    };
    void tick();
  }

  /* ── Tabs, filters, help ── */

  const tabs: Array<[string, string]> = [
    ['hx-tab-candidates', 'hx-candidates-tab'],
    ['hx-tab-mostcited', 'hx-mostcited-tab'],
  ];
  for (const [tabId, panelId] of tabs) {
    el<HTMLButtonElement>(tabId)?.addEventListener('click', () => {
      for (const [t, p] of tabs) {
        const isActive = t === tabId;
        el<HTMLButtonElement>(t)?.classList.toggle('hx-tab-active', isActive);
        el<HTMLButtonElement>(t)?.setAttribute('aria-selected', String(isActive));
        const panel = el<HTMLDivElement>(p);
        if (panel) panel.hidden = !isActive;
      }
      if (panelId === 'hx-mostcited-tab' && !mostCitedLoaded) void loadMostCited();
    });
  }

  for (const id of ['hx-filter-status', 'hx-filter-method', 'hx-filter-internal']) {
    el<HTMLElement>(id)?.addEventListener('change', () => void loadCandidates());
  }

  void loadCandidates();
}

/* ────────────────────────────── Help + boot ────────────────────────────── */

/**
 * The two column dividers: one sets the list's width, the other the citing reader's (the
 * cited reader takes the rest). Widths are px, remembered per browser, double-click resets.
 */
const COLUMN_WIDTHS_KEY = 'hx-column-widths';
const MIN_LIST_PX = 260;
const MIN_PANE_PX = 200;

function initColumnResizers(): void {
  const cols = el<HTMLDivElement>('hx-columns');
  if (!cols) return;
  const vars = { list: '--hx-list-w', citing: '--hx-citing-w' } as const;
  type Which = keyof typeof vars;
  let saved: Partial<Record<Which, number>> = {};
  try { saved = JSON.parse(window.localStorage.getItem(COLUMN_WIDTHS_KEY) ?? '{}') ?? {}; } catch { saved = {}; }

  const list = el<HTMLElement>('hx-list');
  const citing = cols.querySelector<HTMLElement>('.hx-pane');

  /** Clamp so the other columns always keep room. */
  const clamp = (which: Which, px: number): number => {
    const total = cols.clientWidth;
    if (which === 'list') {
      const citingW = citing?.getBoundingClientRect().width ?? MIN_PANE_PX;
      const max = total - 10 - MIN_PANE_PX - Math.max(MIN_PANE_PX, Math.min(citingW, total));
      return Math.round(Math.max(MIN_LIST_PX, Math.min(px, Math.max(MIN_LIST_PX, max))));
    }
    const listW = list?.getBoundingClientRect().width ?? MIN_LIST_PX;
    const max = total - listW - 10 - MIN_PANE_PX;
    return Math.round(Math.max(MIN_PANE_PX, Math.min(px, Math.max(MIN_PANE_PX, max))));
  };
  const apply = (which: Which, px: number | undefined): void => {
    if (px === undefined) cols.style.removeProperty(vars[which]);
    else cols.style.setProperty(vars[which], `${px}px`);
  };
  const persist = (): void => {
    try { window.localStorage.setItem(COLUMN_WIDTHS_KEY, JSON.stringify(saved)); } catch { /* not remembered */ }
  };
  const set = (which: Which, px: number | undefined): void => {
    if (px === undefined) delete saved[which];
    else saved[which] = clamp(which, px);
    apply(which, saved[which]);
    persist();
  };

  if (typeof saved.list === 'number') apply('list', clamp('list', saved.list));
  if (typeof saved.citing === 'number') apply('citing', clamp('citing', saved.citing));

  cols.querySelectorAll<HTMLElement>('.hx-col-resizer').forEach((handle) => {
    const which = handle.dataset.resize as Which | undefined;
    if (!which || !(which in vars)) return;
    const target = which === 'list' ? list : citing;
    if (!target) return;

    handle.addEventListener('pointerdown', (e: PointerEvent) => {
      if (e.button !== 0) return;
      e.preventDefault();
      const startX = e.clientX;
      const startW = target.getBoundingClientRect().width;
      handle.setPointerCapture(e.pointerId);
      handle.classList.add('is-active');
      cols.classList.add('hx-resizing');
      const move = (ev: PointerEvent): void => {
        const px = clamp(which, startW + ev.clientX - startX);
        saved[which] = px;
        apply(which, px);
      };
      const up = (): void => {
        handle.removeEventListener('pointermove', move);
        handle.removeEventListener('pointerup', up);
        handle.removeEventListener('pointercancel', up);
        handle.classList.remove('is-active');
        cols.classList.remove('hx-resizing');
        persist();
      };
      handle.addEventListener('pointermove', move);
      handle.addEventListener('pointerup', up);
      handle.addEventListener('pointercancel', up);
    });
    handle.addEventListener('dblclick', () => set(which, undefined));
    handle.addEventListener('keydown', (e: KeyboardEvent) => {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      e.preventDefault();
      const step = e.shiftKey ? 80 : 20;
      set(which, target.getBoundingClientRect().width + (e.key === 'ArrowRight' ? step : -step));
    });
  });
}

function initHelp(): void {
  const toggle = el<HTMLButtonElement>('hx-help-toggle');
  const panel = el<HTMLDivElement>('hx-help-panel');
  if (!toggle || !panel) return;
  toggle.addEventListener('click', () => {
    panel.hidden = !panel.hidden;
    toggle.setAttribute('aria-expanded', String(!panel.hidden));
  });
  el<HTMLButtonElement>('hx-help-close')?.addEventListener('click', () => {
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
  });
}

initHelp();
const boot = bootOf();
if (boot.apiBase) useOwnerApi(boot.apiBase);
if (boot.slug || boot.shelfId) initDetail(boot);
else void initIndex();
