/**
 * Undoing a wrong "Citation Verified" link. Locks: unlinkSource POSTs to the owner-gated unlink
 * endpoint and mirrors the server's restored citation fields into the local IDB library record
 * (clearing the stale joined canonical, so the panel reverts to [check source]); and the confirm
 * list's small print shows a candidate's work type and a DOI that was dropped because it belongs to
 * another work (the Benkler case: a book carrying its review's DOI). Real fake-indexeddb harness.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { installFreshIndexedDB, seedStore } from '../indexedDB/idbHarness.js';
import { openDatabase } from '../../../resources/js/indexedDB/index';
import { unlinkSource } from '../../../resources/js/sourceVerify/verify';
import { candidateNotesHtml } from '../../../resources/js/sourceVerify/prompt';

const json = (status, body) => ({ ok: status < 400, status, json: async () => body });

async function readLibrary(book) {
  const db = await openDatabase();
  return new Promise((resolve) => {
    const req = db.transaction('library', 'readonly').objectStore('library').get(book);
    req.onsuccess = () => resolve(req.result || null);
    req.onerror = () => resolve(null);
  });
}

describe('unlinkSource', () => {
  beforeEach(() => {
    installFreshIndexedDB();
    document.head.innerHTML = '<meta name="csrf-token" content="test-csrf">';
    vi.stubGlobal('fetch', vi.fn());
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
  });

  it('POSTs to the unlink endpoint and mirrors the restored fields into IDB', async () => {
    await seedStore('library', [{
      book: 'bookA', title: 'Review Of The Book', doi: '10.2307/review',
      canonical_source_id: 'c1', canonical_match_method: 'user_verified', canonical: { id: 'c1', doi: '10.2307/review' },
    }]);
    fetch.mockResolvedValueOnce(json(200, {
      success: true, had_snapshot: true, restored: ['title', 'doi'],
      library: { book: 'bookA', title: 'The Wealth of Networks', doi: null, canonical_source_id: null, canonical_match_method: 'user_unlinked' },
    }));

    const res = await unlinkSource('bookA');
    expect(res.success).toBe(true);

    const [url, opts] = fetch.mock.calls[0];
    expect(url).toBe('/api/library/bookA/source/unlink');
    expect(opts.method).toBe('POST');
    expect(opts.headers['X-CSRF-TOKEN']).toBe('test-csrf');

    const rec = await readLibrary('bookA');
    expect(rec.title).toBe('The Wealth of Networks');
    expect(rec.doi).toBeNull();
    expect(rec.canonical_source_id).toBeNull();
    expect(rec.canonical).toBeNull();   // the stale joined canonical would keep "view on DOI" pointing at the review
  });

  it('leaves IDB alone and returns the server message on failure', async () => {
    await seedStore('library', [{ book: 'bookB', title: 'Kept', canonical_source_id: 'c2' }]);
    fetch.mockResolvedValueOnce(json(409, { success: false, message: 'This book is not linked to a source.' }));

    const res = await unlinkSource('bookB');
    expect(res).toEqual({ success: false, message: 'This book is not linked to a source.' });
    expect((await readLibrary('bookB')).canonical_source_id).toBe('c2');
  });
});

describe('candidateNotesHtml', () => {
  it('labels the work type so a journal article cannot pass for a book', () => {
    expect(candidateNotesHtml({ title: 'X', type: 'article' })).toContain('journal article');
    expect(candidateNotesHtml({ title: 'X', type: 'book' })).toContain('book');
  });

  it('says whose DOI was dropped, escaped', () => {
    const html = candidateNotesHtml({
      title: 'The Wealth of Networks',
      doi_conflict: { doi: '10.2307/20455766', title: '<b>Review</b>', journal: 'The Yale Law Journal' },
    });
    expect(html).toContain('DOI 10.2307/20455766 not used');
    expect(html).toContain('The Yale Law Journal');
    expect(html).toContain('&lt;b&gt;Review&lt;/b&gt;');
    expect(html).not.toContain('<b>');
  });

  it('renders nothing when there is nothing to say', () => {
    expect(candidateNotesHtml({ title: 'X' })).toBe('');
  });
});
