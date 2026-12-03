// renderSourceMatchPrompt — the container-agnostic "Is this the source?" card. Mounts into any
// element and wires Yes/No, so both the source panel and (later) the post-conversion toast reuse it.
import type { SourceCandidate } from './types';

export interface MatchPromptHandlers {
  onYes: () => void;
  onNo: () => void;
}

export interface MatchListHandlers {
  onSelect: (candidate: SourceCandidate) => void;
  onNone: () => void;
}

function escapeHtml(s: string): string {
  return s
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/** A one-line human citation for a candidate: "Title — Author, Year, Journal/Publisher". */
export function formatCandidateCitation(c: SourceCandidate): string {
  const title = (c.title ?? '').toString().trim();
  const meta = [c.author, c.year, c.journal || c.publisher]
    .map((v) => (v == null ? '' : String(v).trim()))
    .filter(Boolean)
    .join(', ');
  if (title && meta) return `${title} — ${meta}`;
  return title || meta || 'Unknown source';
}

export function renderSourceMatchPrompt(
  mount: HTMLElement,
  candidate: SourceCandidate,
  handlers: MatchPromptHandlers,
  score?: number | null,
): void {
  const confidence = typeof score === 'number' ? ` <span style="opacity:0.7;">(${Math.round(score * 100)}% match)</span>` : '';

  mount.innerHTML = `
    <div class="source-match-prompt" style="margin-top: 10px; padding: 10px; border: 1px solid var(--border-subtle); border-radius: 6px;">
      <p style="font-size: 12px; color: var(--color-label); margin: 0 0 6px 0;">Is this the source?</p>
      <p class="source-match-citation" style="font-size: 13px; color: var(--color-text-secondary); margin: 0 0 10px 0; line-height: 1.4;">${escapeHtml(formatCandidateCitation(candidate))}${confidence}</p>
      <div style="display: flex; gap: 8px;">
        <button type="button" class="source-match-yes" style="flex: 1; padding: 6px 10px; font-size: 12px; color: #221F20; background: var(--hyperlit-aqua); border: none; border-radius: 4px; cursor: pointer; font-family: inherit;">Yes, that's it</button>
        <button type="button" class="source-match-no" style="flex: 0 0 auto; padding: 6px 12px; font-size: 12px; color: var(--color-label); background: transparent; border: 1px solid var(--border-subtle); border-radius: 4px; cursor: pointer; font-family: inherit;">No</button>
      </div>
    </div>`;

  mount.querySelector('.source-match-yes')?.addEventListener('click', (e) => {
    e.preventDefault();
    e.stopPropagation();
    handlers.onYes();
  });
  mount.querySelector('.source-match-no')?.addEventListener('click', (e) => {
    e.preventDefault();
    e.stopPropagation();
    handlers.onNo();
  });
}

const CONF_STYLE = 'opacity:0.7;';
const NOTE_STYLE = 'display:block; margin-top:3px; font-size:11px; color: var(--color-label); line-height:1.4;';

/** Human label for a work type, so a journal article can't pass for the book it reviews. */
const TYPE_LABELS: Record<string, string> = {
  book: 'book', monograph: 'book', 'edited-book': 'edited book', 'book-chapter': 'book chapter',
  article: 'journal article', 'journal-article': 'journal article', review: 'review',
  'peer-review': 'review', 'proceedings-article': 'conference paper', dissertation: 'thesis',
  report: 'report', 'posted-content': 'preprint', preprint: 'preprint', editorial: 'editorial',
};

/**
 * The small print under a candidate: its work type, and — when the server found the candidate's DOI
 * belongs to a different work (Semantic Scholar pinning a review's DOI on the book it reviews) —
 * whose DOI it really is. Both exist so a wrong match is visible BEFORE "This one" is clicked.
 */
export function candidateNotesHtml(c: SourceCandidate): string {
  const notes: string[] = [];
  const type = typeof c.type === 'string' ? TYPE_LABELS[c.type.toLowerCase()] : undefined;
  if (type) notes.push(escapeHtml(type));
  const conflict = c.doi_conflict;
  if (conflict && conflict.doi) {
    const whose = [conflict.title, conflict.author, conflict.journal].filter(Boolean).map((v) => String(v)).join(', ');
    notes.push(
      `DOI ${escapeHtml(conflict.doi)} not used — it belongs to ${whose ? `“${escapeHtml(whose)}”` : 'a different work'}`,
    );
  }
  return notes.length ? `<span class="source-match-notes" style="${NOTE_STYLE}">${notes.join(' · ')}</span>` : '';
}

/**
 * "Is it one of these?" — a ranked shortlist of candidate sources, each selectable, plus a single
 * "None of these" escape. Used by the [check source] flow, which now shows up to N plausible matches
 * (including weak ones) for the user to disambiguate, rather than a single best guess. Scores align
 * with candidates by index; a missing/non-number score just omits the match %.
 */
export function renderSourceMatchList(
  mount: HTMLElement,
  candidates: SourceCandidate[],
  handlers: MatchListHandlers,
  scores?: Array<number | null | undefined>,
): void {
  if (!candidates.length) return;

  const heading = candidates.length === 1 ? 'Is this the source?' : 'Is it one of these?';

  const rows = candidates
    .map((c, i) => {
      const score = scores?.[i];
      const confidence = typeof score === 'number' ? ` <span style="${CONF_STYLE}">(${Math.round(score * 100)}% match)</span>` : '';
      return `
      <div class="source-match-row" data-idx="${i}" style="display: flex; align-items: flex-start; gap: 8px; padding: 8px 0; ${i > 0 ? 'border-top: 1px solid var(--border-subtle);' : ''}">
        <p class="source-match-citation" style="flex: 1; font-size: 13px; color: var(--color-text-secondary); margin: 0; line-height: 1.4;">${escapeHtml(formatCandidateCitation(c))}${confidence}${candidateNotesHtml(c)}</p>
        <button type="button" class="source-match-select" data-idx="${i}" style="flex: 0 0 auto; padding: 5px 10px; font-size: 12px; color: #221F20; background: var(--hyperlit-aqua); border: none; border-radius: 4px; cursor: pointer; font-family: inherit;">This one</button>
      </div>`;
    })
    .join('');

  mount.innerHTML = `
    <div class="source-match-prompt" style="margin-top: 10px; padding: 10px; border: 1px solid var(--border-subtle); border-radius: 6px;">
      <p style="font-size: 12px; color: var(--color-label); margin: 0 0 4px 0;">${heading}</p>
      ${rows}
      <div style="margin-top: 8px;">
        <button type="button" class="source-match-none" style="padding: 6px 12px; font-size: 12px; color: var(--color-label); background: transparent; border: 1px solid var(--border-subtle); border-radius: 4px; cursor: pointer; font-family: inherit;">None of these</button>
      </div>
    </div>`;

  mount.querySelectorAll('.source-match-select').forEach((btn) => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      const idx = Number((btn as HTMLElement).getAttribute('data-idx'));
      const chosen = candidates[idx];
      if (chosen) handlers.onSelect(chosen);
    });
  });
  mount.querySelector('.source-match-none')?.addEventListener('click', (e) => {
    e.preventDefault();
    e.stopPropagation();
    handlers.onNone();
  });
}
