// "Versions / Translations" — the source container's rail of other visible
// editions of this work, from GET /api/book-versions/{book}: the translation
// family (translated_from lineage) plus other library versions of the same
// canonical_source. Nothing at all when there is nothing but the book itself.
//
// It lives in the panel's Versions section (versionsSection.ts), as a pill
// drawn on the FIRST frame from the server's per-viewer `version_hint`; the
// list opens below the pill on a press, never by itself. When the hint was
// unknown or stale, the pill is revealed here once the list arrives — it is
// the last thing in its row, so that moves nothing. The list used to reveal
// itself when the fetch answered, which on a short panel (tablets, phones)
// grew the panel and dropped the whole action bar out from under the
// reader's finger.
//
// Labelling is the safety mechanism for machine translations: every MT entry
// names the model and its commissioner, upgraded to "co-translated by" once
// the owner has actually edited the copy (human_reviewed), and a muted note
// says when the original has been edited since the translation was made.
//
// Mirrors bookTranslation.ts's lifecycle: initBookVersions returns a handle
// destroyed by SourceContainerManager when the panel closes or rebuilds.

import { verbose } from '../../utilities/logger';
import { LANGUAGES } from '../../hyperlights/translateSelection';

const SECTION_ID = 'book-versions-section';
const PILL_ID = 'editions-toggle';

/** The "other editions" glyph (stacked layers). */
export const VERSIONS_ICON_SVG = '<svg class="versions-pill-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="pointer-events: none;" aria-hidden="true"><path d="m12 2 9 5-9 5-9-5 9-5z"></path><path d="m3 12 9 5 9-5"></path><path d="m3 17 9 5 9-5"></path></svg>';

interface VersionEntry {
  book: string;
  title: string | null;
  language: string | null;
  creator: string | null;
  created_at: string | null;
  kind: 'original' | 'translation' | 'canonical_version';
  is_current: boolean;
  translation: {
    target: string | null;
    model: string | null;
    human_reviewed: boolean;
    original_edited_since: boolean;
  } | null;
}

export interface BookVersionsHandle {
  destroy(): void;
}

/**
 * The app's translate glyph (a→文), stroke currentColor so it follows the
 * link color. One line with no inter-tag whitespace: stray text nodes inside
 * the svg would leak into the link's textContent.
 */
export const TRANSLATE_ICON_SVG = '<svg class="versions-pill-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 8 6 6"></path><path d="m4 14 6-6 2-3"></path><path d="M2 5h12"></path><path d="M7 2h1"></path><path d="m22 22-5-10-5 10"></path><path d="M14 18h6"></path></svg>';

/** 'zh-Hans' → '简体中文'; an unknown code shows as itself. */
export function languageLabel(code: string | null | undefined): string | null {
  if (!code) return null;

  return LANGUAGES.find((l) => l.code === code)?.label ?? code;
}

/**
 * 'zh-Hans' → 'Simplified Chinese · 简体中文' (English name + endonym), so a
 * reader who doesn't read the target script still knows what the link is.
 */
function languageDisplay(code: string | null | undefined): string | null {
  const endonym = languageLabel(code);
  if (!code) return endonym;
  let exonym: string | null = null;
  try {
    exonym = new Intl.DisplayNames(['en'], { type: 'language' }).of(code) ?? null;
  } catch {
    // Unknown code — the endonym (or the code itself) will do.
  }
  if (exonym && endonym && exonym !== endonym && exonym !== code) return `${exonym} · ${endonym}`;

  return endonym ?? exonym;
}

/** 'accounts/fireworks/models/kimi-k3' → 'Kimi K3'; unknown ids keep their last segment. */
export function modelLabel(model: string | null): string | null {
  if (!model) return null;
  if (model.includes('kimi-k3')) return 'Kimi K3';
  const tail = model.split('/').pop() ?? model;

  return tail.length > 0 ? tail : null;
}

/**
 * One compact list row for an OTHER edition (the current book is never
 * listed), built with textContent — creators are user data. The LINK is the
 * edition's identity (its language, or its title for a same-work version);
 * the full citation lives one click away on the book itself.
 */
function renderEntry(entry: VersionEntry): HTMLLIElement {
  const li = document.createElement('li');
  li.className = 'book-version-entry';

  const name = document.createElement('a');
  name.className = 'book-version-title';
  name.href = `/${encodeURIComponent(entry.book)}`;

  const meta = document.createElement('p');
  meta.className = 'book-version-meta';
  const lang = languageDisplay(entry.language);
  if (entry.kind === 'translation' && entry.translation) {
    name.textContent = lang ?? 'Translation';
    const model = modelLabel(entry.translation.model);
    meta.textContent = entry.translation.human_reviewed
      ? `machine translation${model ? ` (${model})` : ''}, co-translated by ${entry.creator ?? 'a reader'}`
      : `machine translation${model ? ` (${model})` : ''}, commissioned by ${entry.creator ?? 'a reader'}`;
  } else if (entry.kind === 'original') {
    name.textContent = lang ? `Original · ${lang}` : 'Original';
    meta.textContent = '';
  } else {
    // Same work, same language — the title is what distinguishes versions.
    name.textContent = entry.title || entry.book;
    meta.textContent = ['another version', entry.creator ? `by ${entry.creator}` : null].filter(Boolean).join(' · ');
  }
  li.appendChild(name);
  if (meta.textContent) li.appendChild(meta);

  if (entry.translation?.original_edited_since) {
    const stale = document.createElement('p');
    stale.className = 'book-version-stale';
    stale.textContent = 'The original has been edited since this translation was made.';
    li.appendChild(stale);
  }

  return li;
}

/** The editions pill's words: what kind of editions, and how many. */
export function editionsLabel(translations: number, versions: number): string {
  const n = translations + versions;
  if (translations > 0 && versions > 0) return `Versions & translations (${n})`;
  if (translations > 0) return translations === 1 ? 'Translation (1)' : `Translations (${n})`;

  return versions === 1 ? 'Other version (1)' : `Other versions (${n})`;
}

export function initBookVersions(container: HTMLElement, bookId: string): BookVersionsHandle | null {
  const section = container.querySelector<HTMLElement>(`#${SECTION_ID}`);
  const list = section?.querySelector<HTMLUListElement>('.book-versions-list');
  const pill = container.querySelector<HTMLButtonElement>(`#${PILL_ID}`);
  if (!section || !list || !pill) return null;

  // Sub-book overlays share the source card; versions are of the root book.
  const rootBook = String(bookId).split('/')[0] ?? String(bookId);
  let destroyed = false;
  let loaded = false;

  const setOpen = (open: boolean): void => {
    section.hidden = !open;
    pill.setAttribute('aria-expanded', String(open));
    pill.classList.toggle('inverted', open);
    if (open && !loaded) list.innerHTML = '<li class="book-version-entry book-version-loading">Loading…</li>';
  };
  const onPill = (event: Event): void => {
    event.preventDefault();
    event.stopPropagation();
    setOpen(section.hidden !== false); // closed (hidden) → open it
  };
  pill.addEventListener('click', onPill);

  void (async () => {
    let versions: VersionEntry[] = [];
    try {
      const resp = await fetch(`/api/book-versions/${encodeURIComponent(rootBook)}`, {
        credentials: 'include',
        headers: { Accept: 'application/json' },
      });
      const data: any = await resp.json().catch(() => ({}));
      if (resp.ok && Array.isArray(data.versions)) versions = data.versions;
    } catch {
      // A rail is never worth an error; an open list says so.
    }
    if (destroyed) return;
    loaded = true;

    // Only OTHER editions are listed — the reader is already on this book.
    const others = versions.filter((v) => !v.is_current);
    list.textContent = '';
    if (others.length === 0) {
      // The hint promised editions that are gone (deleted since) — say so
      // rather than show an empty box; the pill stays, nothing moves.
      const li = document.createElement('li');
      li.className = 'book-version-entry book-version-loading';
      li.textContent = 'No other editions are visible right now.';
      list.appendChild(li);

      return;
    }
    for (const entry of others) list.appendChild(renderEntry(entry));

    const translations = others.filter((v) => v.kind === 'translation').length;
    const label = editionsLabel(translations, others.length - translations);
    const labelEl = pill.querySelector('.versions-pill-label');
    if (labelEl) labelEl.textContent = label;
    pill.setAttribute('aria-label', `Other editions of this work: ${label}`);
    // Revealed late only when the first-frame hint didn't know — LAST in its
    // row, so arriving moves nothing.
    pill.hidden = false;
    verbose.init('book versions ready', '/components/sourceContainer/bookVersions');
  })();

  return {
    destroy(): void {
      destroyed = true;
      pill.removeEventListener('click', onPill);
    },
  };
}
