/**
 * Versions row (versionsSection.ts) + editions list (bookVersions.ts).
 *
 * Locks: the editions pill is drawn from the record's version_hint on the
 * FIRST frame (no pill when the hint says none); the list opens only on a
 * press; a pill the hint didn't know about is revealed when the list arrives,
 * LAST in its row; the pill names what kind of editions there are; an MT
 * entry always names the model and its commissioner, upgraded to
 * co-translator once human_reviewed; the edited-since note renders; the
 * current book is never listed; a sub-book id resolves to its root; destroy()
 * before the response renders nothing. The MT provenance note under the
 * citation renders from the record alone (translationNoteHtml).
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

vi.mock('../../../resources/js/utilities/logger', () => ({
  log: { error: vi.fn() },
  verbose: { init: vi.fn() },
}));

import { initBookVersions, modelLabel, editionsLabel } from '../../../resources/js/components/sourceContainer/bookVersions';
import { versionsSectionHtml, translationNoteHtml } from '../../../resources/js/components/sourceContainer/versionsSection';
import { rememberVersionHint, _resetVersionHints } from '../../../resources/js/utilities/versionHint';

const entry = (over = {}) => ({
  book: 'book_x', title: 'A Title', language: 'en', creator: 'reader',
  created_at: '2026-10-07T00:00:00Z', kind: 'translation', is_current: false,
  translation: { target: 'en', model: 'accounts/fireworks/models/kimi-k3', human_reviewed: false, original_edited_since: false },
  ...over,
});

const ORIGINAL = entry({ book: 'book_1', title: '长相思', language: 'zh-Hans', creator: 'owner', kind: 'original', is_current: true, translation: null });

let container;
let fetchMock;
let handle;

const section = () => container.querySelector('#book-versions-section');
const pill = () => container.querySelector('#editions-toggle');
const pillLabel = () => pill().querySelector('.versions-pill-label').textContent;
const entries = () => [...container.querySelectorAll('.book-version-entry:not(.book-version-loading)')];

function reply(versions) {
  return { ok: true, status: 200, json: async () => ({ success: true, book: 'book_1', versions }) };
}

/** Mount the REAL first-frame markup for a record carrying `hint`. */
function mount(bookId, hint) {
  container.innerHTML = `<p class="citation">Someone, "A Title", Journal (2026).</p>${versionsSectionHtml(bookId, { book: bookId, version_hint: hint })}`;
}

beforeEach(() => {
  _resetVersionHints();
  container = document.createElement('div');
  document.body.appendChild(container);
  fetchMock = vi.fn();
  vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
  handle?.destroy();
  container.remove();
  vi.unstubAllGlobals();
});

describe('modelLabel', () => {
  it('names Kimi K3 and falls back to the id tail', () => {
    expect(modelLabel('accounts/fireworks/models/kimi-k3')).toBe('Kimi K3');
    expect(modelLabel('some/other-model')).toBe('other-model');
    expect(modelLabel(null)).toBeNull();
  });
});

describe('editionsLabel', () => {
  it('names what kind of editions there are', () => {
    expect(editionsLabel(1, 0)).toBe('Translation (1)');
    expect(editionsLabel(2, 0)).toBe('Translations (2)');
    expect(editionsLabel(0, 1)).toBe('Other version (1)');
    expect(editionsLabel(0, 3)).toBe('Other versions (3)');
    expect(editionsLabel(1, 2)).toBe('Versions & translations (3)');
  });
});

describe('versionsSectionHtml (first frame)', () => {
  it('draws the editions pill from the hint, list closed', () => {
    mount('book_1', { translations: 2, versions: 0, original: null });
    expect(pill().hidden).toBe(false);
    expect(pillLabel()).toBe('Translations (2)');
    expect(section().hidden).toBe(true);
    // Translate is always there, dimmed until its status answers.
    const translate = container.querySelector('#translate-toggle');
    expect(translate.classList.contains('is-pending')).toBe(true);
    // Editions is LAST in the row: a late reveal moves nothing.
    expect(pill().parentElement.lastElementChild).toBe(pill());
  });

  it('draws no editions pill when the hint says none', () => {
    mount('book_1', { translations: 0, versions: 0, original: null });
    expect(pill().hidden).toBe(true);
  });

  it("prefers this page-load's server answer over a stale stored hint", () => {
    rememberVersionHint('book_1', { translations: 1, versions: 0, original: null });
    mount('book_1', { translations: 0, versions: 0, original: null });
    expect(pill().hidden).toBe(false);
    expect(pillLabel()).toBe('Translation (1)');
  });
});

describe('translationNoteHtml', () => {
  const zh = {
    book: 'book_zh', translated_from: 'book_1', translation_target: 'zh-Hans', language: 'zh-Hans',
    creator: 'reader', human_reviewed_at: null,
    translation_model: 'accounts/fireworks/models/kimi-k3',
  };
  const note = (html) => { const d = document.createElement('div'); d.innerHTML = html; return d.querySelector('.citation-translation-note'); };

  it('discloses MT provenance from the record, linking a visible original', () => {
    const el = note(translationNoteHtml('book_zh', { ...zh, version_hint: { translations: 0, versions: 1, original: 'book_1' } }));
    expect(el.textContent).toContain('Machine translation (Kimi K3) into 简体中文, commissioned by reader');
    expect(el.textContent).toContain('describe the original work');
    expect(el.querySelector('a').getAttribute('href')).toBe('/book_1');
  });

  it('still discloses when the original is invisible to this viewer — just without the link', () => {
    const el = note(translationNoteHtml('book_zh', { ...zh, version_hint: { translations: 0, versions: 0, original: null } }));
    expect(el.textContent).toContain('Machine translation');
    expect(el.querySelector('a')).toBeNull();
  });

  it('says co-translated once a person has edited the copy', () => {
    const el = note(translationNoteHtml('book_zh', { ...zh, human_reviewed_at: '2026-12-01' }));
    expect(el.textContent).toContain('co-translated by reader');
  });

  it('falls back to raw_json for a record stored before the model field existed', () => {
    const { translation_model, ...old } = zh;
    const el = note(translationNoteHtml('book_zh', { ...old, raw_json: { translation_model } }));
    expect(el.textContent).toContain('Machine translation (Kimi K3)');
  });

  it('renders nothing on an original', () => {
    expect(translationNoteHtml('book_1', { book: 'book_1', translated_from: null })).toBe('');
  });

  it('escapes user data', () => {
    const el = note(translationNoteHtml('book_zh', { ...zh, creator: '<img src=x onerror=1>' }));
    expect(el.querySelector('img')).toBeNull();
  });
});

describe('initBookVersions', () => {
  it('opens the list only on a press, and lists OTHER editions compactly', async () => {
    mount('book_1', { translations: 2, versions: 0, original: null });
    fetchMock.mockResolvedValue(reply([
      ORIGINAL,
      entry({ book: 'book_en', title: '长相思 (English)' }),
      entry({
        book: 'book_en2', title: 'Edited (English)', creator: 'editor',
        translation: { target: 'en', model: 'accounts/fireworks/models/kimi-k3', human_reviewed: true, original_edited_since: true },
      }),
    ]));
    handle = initBookVersions(container, 'book_1');

    await vi.waitFor(() => expect(entries()).toHaveLength(2));
    expect(section().hidden).toBe(true); // never by itself
    pill().click();
    expect(section().hidden).toBe(false);
    expect(pill().getAttribute('aria-expanded')).toBe('true');
    expect(section().textContent).not.toContain('长相思');

    const mtLink = entries()[0].querySelector('a.book-version-title');
    expect(mtLink.getAttribute('href')).toBe('/book_en');
    expect(mtLink.textContent).toBe('English'); // the language, not the title
    expect(entries()[0].textContent).toContain('machine translation (Kimi K3), commissioned by reader');
    expect(entries()[1].textContent).toContain('co-translated by editor');
    expect(entries()[1].textContent).toContain('The original has been edited since this translation was made.');

    pill().click();
    expect(section().hidden).toBe(true);
  });

  it('says "Loading…" when opened before the list lands', async () => {
    mount('book_1', { translations: 1, versions: 0, original: null });
    fetchMock.mockReturnValue(new Promise(() => {}));
    handle = initBookVersions(container, 'book_1');
    pill().click();
    expect(section().textContent).toContain('Loading');
  });

  it('names the original by language with an obvious link, when viewed from a translation', async () => {
    mount('book_zh', { translations: 0, versions: 1, original: 'book_1' });
    fetchMock.mockResolvedValue(reply([
      entry({ book: 'book_1', title: '长相思', language: 'zh-Hans', creator: 'owner', kind: 'original', is_current: false, translation: null }),
      entry({ book: 'book_zh', language: 'en', is_current: true }),
    ]));
    handle = initBookVersions(container, 'book_zh');

    await vi.waitFor(() => expect(entries()).toHaveLength(1));
    const original = entries()[0].querySelector('a.book-version-title');
    expect(original.getAttribute('href')).toBe('/book_1');
    expect(original.textContent).toContain('Original');
    expect(original.textContent).toContain('简体中文');
  });

  it('a canonical sibling is listed by its TITLE', async () => {
    mount('book_1', { translations: 0, versions: 1, original: null });
    fetchMock.mockResolvedValue(reply([
      ORIGINAL,
      entry({ book: 'book_v2', kind: 'canonical_version', creator: 'librarian', translation: null }),
    ]));
    handle = initBookVersions(container, 'book_1');

    await vi.waitFor(() => expect(entries()).toHaveLength(1));
    expect(pillLabel()).toBe('Other version (1)');
    expect(entries()[0].querySelector('a.book-version-title').textContent).toBe('A Title');
    expect(entries()[0].textContent).toContain('another version · by librarian');
  });

  it('reveals a pill the hint did not know about once the list lands (last in its row)', async () => {
    mount('book_1', undefined);
    expect(pill().hidden).toBe(true);
    fetchMock.mockResolvedValue(reply([ORIGINAL, entry({ book: 'book_en' })]));
    handle = initBookVersions(container, 'book_1');

    await vi.waitFor(() => expect(pill().hidden).toBe(false));
    expect(pillLabel()).toBe('Translation (1)');
  });

  it('keeps a pill with no editions hidden', async () => {
    mount('book_1', { translations: 0, versions: 0, original: null });
    fetchMock.mockResolvedValue(reply([ORIGINAL]));
    handle = initBookVersions(container, 'book_1');

    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    await new Promise((r) => setTimeout(r, 0));
    expect(pill().hidden).toBe(true);
    expect(section().hidden).toBe(true);
  });

  it('says so when the editions the hint promised are gone', async () => {
    mount('book_1', { translations: 1, versions: 0, original: null });
    fetchMock.mockResolvedValue(reply([ORIGINAL]));
    handle = initBookVersions(container, 'book_1');

    await vi.waitFor(() => expect(section().textContent).toContain('No other editions'));
    expect(pill().hidden).toBe(false); // stays: nothing moves
  });

  it('asks about the ROOT book from a sub-book overlay', async () => {
    mount('book_1', { translations: 0, versions: 0, original: null });
    fetchMock.mockResolvedValue(reply([ORIGINAL]));
    handle = initBookVersions(container, 'book_1/book_1Fn3');

    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    expect(fetchMock.mock.calls[0][0]).toBe('/api/book-versions/book_1');
  });

  it('renders nothing after destroy(), even once the response lands', async () => {
    mount('book_1', undefined);
    let release;
    fetchMock.mockReturnValue(new Promise((resolve) => { release = resolve; }));
    handle = initBookVersions(container, 'book_1');
    handle.destroy();
    handle = null;

    release(reply([ORIGINAL, entry({ book: 'book_en' })]));
    await Promise.resolve();
    await Promise.resolve();
    expect(pill().hidden).toBe(true);
    expect(entries()).toHaveLength(0);
  });
});
