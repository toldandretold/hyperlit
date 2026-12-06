/**
 * The archive panel's plus (keeper only) and the shelf target it sets
 * (utilities/newBookShelfTarget; server half: canAdd/addShelfId in
 * tests/Feature/ArchiveExport/ArchivePanelTest.php + ShelfOverviewTest.php).
 *
 * Pinned: the plus renders only with canAdd; the target is read ONCE; it ages
 * out; a real click on the ordinary New button clears it (the plus's own
 * click is synthetic and must not); adding POSTs the book to the shelf.
 */
import { describe, it, expect, beforeEach, vi } from 'vitest';

vi.mock('../../../resources/js/utilities/bibtexProcessor', async (importOriginal) => ({
  ...(await importOriginal()),
  formatBibtexToCitation: vi.fn(async () => 'A citation'),
}));

import { buildArchiveHtml } from '../../../resources/js/components/archivePanel/buildArchiveHtml';
import {
  setNewBookShelfTarget, takeNewBookShelfTarget, addBookToShelf,
} from '../../../resources/js/utilities/newBookShelfTarget';

const SHELF = '11111111-2222-4333-8444-555555555555';
const base = {
  displayName: 'Course', noun: 'archive', pageUrl: 'https://x.test/a/course', bibtex: '',
  librarian: { label: 'Kept by', name: 'sam', url: null }, audience: 'public', shelfId: SHELF,
  counts: { public_books: 2, export_books: 2, e2ee_skipped: 0 },
};

describe('archive panel plus', () => {
  beforeEach(() => { sessionStorage.clear(); document.body.innerHTML = ''; });

  it('renders only for the keeper', async () => {
    document.body.innerHTML = await buildArchiveHtml({ ...base });
    expect(document.getElementById('archive-add-book')).toBeNull();
    document.body.innerHTML = await buildArchiveHtml({ ...base, canAdd: true, addShelfId: SHELF });
    expect(document.getElementById('archive-add-book')).not.toBeNull();
  });

  it('Creator Tools (with the hypercite workbench) renders only when the server grants curateUrl', async () => {
    document.body.innerHTML = await buildArchiveHtml({ ...base, canAdd: true, addShelfId: SHELF });
    expect(document.getElementById('creator-tools-section')).toBeNull();
    expect(document.getElementById('archive-hypercite-workbench')).toBeNull();

    document.body.innerHTML = await buildArchiveHtml({ ...base, curateUrl: '/a/course/hypercites' });
    // The book panel's collapsible section, collapsed by default, inside the scroller.
    const section = document.querySelector('#archive-content #creator-tools-section');
    expect(section).not.toBeNull();
    expect(section.querySelector('#creator-tools-toggle').textContent).toContain('Creator Tools');
    expect(section.querySelector('#creator-tools-content').style.display).toBe('none');
    const btn = section.querySelector('#creator-tools-content #archive-hypercite-workbench');
    expect(btn.dataset.href).toBe('/a/course/hypercites');
    expect(btn.textContent).toContain('Hypercite workbench');
    // It is a tool row, not an action-bar icon any more.
    expect(document.querySelector('#source-action-bar #archive-hypercite-workbench')).toBeNull();
  });

  it('an admin gets the import + hypercite consoles in Creator Tools, without the owner workbench', async () => {
    document.body.innerHTML = await buildArchiveHtml({
      ...base,
      maintainer: { importUrl: `/maintainer/shelf-import/${SHELF}`, hypercitesUrl: `/maintainer/hypercites/shelf/${SHELF}` },
    });
    const content = document.querySelector('#creator-tools-section #creator-tools-content');
    expect(content).not.toBeNull();
    expect(content.querySelector('#archive-hypercite-workbench')).toBeNull();
    expect(content.querySelector('#archive-maintainer-import').dataset.href).toBe(`/maintainer/shelf-import/${SHELF}`);
    expect(content.querySelector('#archive-maintainer-hypercites').dataset.href).toBe(`/maintainer/hypercites/shelf/${SHELF}`);
  });

  it('a private shelf shows the admin a note instead of console links', async () => {
    document.body.innerHTML = await buildArchiveHtml({ ...base, maintainer: { note: 'Make this shelf public' } });
    expect(document.getElementById('archive-maintainer-import')).toBeNull();
    expect(document.querySelector('#creator-tools-content .archive-maintainer-note').textContent).toContain('public');
  });

  it('a librarian link to an external source site opens in a new tab; an internal one does not', async () => {
    document.body.innerHTML = await buildArchiveHtml({
      ...base, librarian: { label: 'Maintained by', name: 'Marxists Internet Archive maintainers', url: 'https://www.marxists.org/' },
    });
    const ext = document.querySelector('.archive-librarian a');
    expect(ext.getAttribute('href')).toBe('https://www.marxists.org/');
    expect(ext.getAttribute('target')).toBe('_blank');
    expect(ext.getAttribute('rel')).toBe('noopener');

    document.body.innerHTML = await buildArchiveHtml({ ...base, librarian: { label: 'Curated by', name: 'sam', url: '/u/sam' } });
    expect(document.querySelector('.archive-librarian a').hasAttribute('target')).toBe(false);
  });

  it('the plus is an in-panel popover (Blank / Import) that blurs the panel, like Share', async () => {
    const { wirePanelPopover } = await import('../../../resources/js/components/sourceContainer/readerActions');
    document.body.innerHTML = `<div id="archive-container">${await buildArchiveHtml({ ...base, canAdd: true, addShelfId: SHELF })}</div>`;
    const container = document.getElementById('archive-container');
    const control = container.querySelector('#add-control');
    const picked = vi.fn();
    wirePanelPopover(container, control, control.querySelector('#archive-add-book'), (opt) => picked(opt.dataset.add));

    const panel = control.querySelector('.share-panel');
    expect(panel.style.display).toBe('none');
    control.querySelector('#archive-add-book').click();
    expect(panel.style.display).toBe('block');
    expect(control.classList.contains('share-open')).toBe(true); // drives the content blur
    expect([...panel.querySelectorAll('.share-option')].map((o) => o.dataset.add)).toEqual(['blank', 'import']);
    panel.querySelector('[data-add="import"]').click();
    expect(picked).toHaveBeenCalledWith('import');
    container.querySelector('.share-overlay').click(); // click on the blurred content closes it
    expect(panel.style.display).toBe('none');
  });

  it('the shelf target is read once', () => {
    setNewBookShelfTarget(SHELF);
    expect(takeNewBookShelfTarget()).toBe(SHELF);
    expect(takeNewBookShelfTarget()).toBeNull();
  });

  it('an old target is ignored', () => {
    sessionStorage.setItem('pending_new_book_shelf', JSON.stringify({ shelfId: SHELF, at: Date.now() - 60 * 60 * 1000 }));
    expect(takeNewBookShelfTarget()).toBeNull();
  });

  it('a REAL click on the New button clears it; the plus\'s synthetic click does not', () => {
    document.body.innerHTML = '<button id="newBookButton"></button>';
    const btn = document.getElementById('newBookButton');
    setNewBookShelfTarget(SHELF);
    btn.click(); // synthetic: isTrusted false
    expect(sessionStorage.getItem('pending_new_book_shelf')).not.toBeNull();
    const real = new MouseEvent('click', { bubbles: true });
    Object.defineProperty(real, 'isTrusted', { value: true });
    btn.dispatchEvent(real);
    expect(sessionStorage.getItem('pending_new_book_shelf')).toBeNull();
  });

  it('adding POSTs the book to the shelf', async () => {
    globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{"success":true}', { status: 200 })));
    expect(await addBookToShelf(SHELF, 'book_1')).toBe(true);
    const [url, init] = fetch.mock.calls[0];
    expect(url).toBe(`/api/shelves/${SHELF}/items`);
    expect(JSON.parse(init.body)).toEqual({ book: 'book_1' });
  });
});
