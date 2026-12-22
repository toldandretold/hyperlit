// "Versions" — the source panel's sub-section under Download, next to the
// citation it is about: the other editions of this work (translations, other
// versions of the same canonical source) and the way to make a new one
// (Translate).
//
// Built for the panel's FIRST frame, because nothing in the open panel may
// move (CLAUDE.md "Nothing in the source panel moves after it opens"):
//   - one fixed-height row of pills;
//   - Translate is always there, dimmed until /api/book-translation answers
//     (bookTranslation.ts drives it — a dimmed press explains itself);
//   - the editions pill is drawn from `version_hint` — the server's per-viewer
//     count on the library record (utilities/versionHint.ts) — so a book with
//     other editions shows it at once and a book with none shows nothing. If
//     the hint was unknown or stale, bookVersions.ts may reveal the pill when
//     the list arrives: it is the LAST thing in its row, so that moves nothing;
//   - what each pill controls (the translate offer + price, the editions list)
//     opens BELOW the row on a press, never by itself.
//
// Also here: the MT provenance note under the citation, rendered from the
// record's lineage columns rather than after a fetch.

import type { LibraryRecord, VersionHint } from '../../indexedDB/types';
import { versionHintFor } from '../../utilities/versionHint';
import { TRANSLATE_ICON_SVG, VERSIONS_ICON_SVG, modelLabel, editionsLabel, languageLabel } from './bookVersions';

function esc(s: string): string {
  return s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c] as string));
}

/** The editions pill's label/visibility, from a hint. */
function editionsPill(hint: VersionHint | null | undefined): { show: boolean; label: string } {
  const translations = hint?.translations ?? 0;
  const versions = hint?.versions ?? 0;

  return { show: translations + versions > 0, label: editionsLabel(translations, versions) };
}

/**
 * The Versions section. Rendered for a real, readable root book (a sub-book's
 * footnote/hyperlight text has no editions and is translated with its book).
 */
export function versionsSectionHtml(bookId: string, record: LibraryRecord | null): string {
  const { show, label } = editionsPill(versionHintFor(bookId, record));

  return `
    <div id="versions-section" style="margin-top: 15px; padding-top: 15px;">
      <h3>Versions</h3>
      <div class="versions-row">
        <button type="button" id="translate-toggle" class="versions-pill is-pending"
                data-translate-state="pending" aria-expanded="false" aria-controls="book-translation-section"
                aria-label="Translate this book (checking…)">
          ${TRANSLATE_ICON_SVG}<span class="versions-pill-label">Translate</span>
        </button>
        <!-- LAST in the row: if it has to arrive late (no hint), nothing moves. -->
        <button type="button" id="editions-toggle" class="versions-pill"
                aria-expanded="false" aria-controls="book-versions-section"${show ? '' : ' hidden'}>
          ${VERSIONS_ICON_SVG}<span class="versions-pill-label">${esc(label)}</span>
        </button>
      </div>
      <!-- Translate offer (bookTranslation.ts fills it): opens on a press. -->
      <div id="book-translation-section" hidden>
        <button type="button" class="book-translation-btn"></button>
        <a class="book-translation-open" hidden></a>
        <p class="book-translation-note" aria-live="polite"></p>
      </div>
      <!-- Other editions (bookVersions.ts fills it): opens on a press.
           (Not .version-history-* — that's Creator Tools' snapshots.) -->
      <div id="book-versions-section" hidden>
        <ul class="book-versions-list"></ul>
      </div>
    </div>`;
}

/**
 * The MT provenance line under the CITATION: on a translation copy, the
 * citation (and any Citation Verified badge) describe the ORIGINAL work, so the
 * disclosure belongs where the citation is read. From the record alone, so it
 * is there on the first frame. '' for a book that is not a translation.
 */
export function translationNoteHtml(bookId: string, record: LibraryRecord | null): string {
  if (!record?.translated_from) return '';
  // Top-level on the payload; raw_json only as a fallback for a record
  // stored before the field existed (the client rewrites raw_json on store).
  const raw = (record as { raw_json?: { translation_model?: string } | null }).raw_json;
  const model = modelLabel(record.translation_model ?? (typeof raw === 'object' ? raw?.translation_model : null) ?? null);
  const lang = languageLabel(record.language ?? record.translation_target ?? null);
  const who = record.human_reviewed_at
    ? `co-translated by ${record.creator ?? 'a reader'}`
    : `commissioned by ${record.creator ?? 'a reader'}`;
  const original = versionHintFor(bookId, record)?.original ?? null;
  const link = original ? ` — <a href="/${encodeURIComponent(original)}">read the original</a>` : '';

  return `<p class="citation-translation-note">${esc(`Machine translation${model ? ` (${model})` : ''}${lang ? ` into ${lang}` : ''}, ${who}. The citation and any verification describe the original work`)}${link}.</p>`;
}
