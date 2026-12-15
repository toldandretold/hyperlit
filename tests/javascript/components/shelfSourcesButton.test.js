/**
 * "Include other shelves" shelf-header control (server half pinned in
 * tests/Feature/Api/ShelfSourcesTest.php; docs/shelf-sources.md).
 *
 * What's pinned: opening lists the included shelves from GET …/sources; the
 * form POSTs the pasted address and re-renders the list and the shelf; a
 * refusal is shown and nothing re-renders; Remove DELETEs that shelf; Escape
 * and a second press collapse the row.
 */
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createShelfSourcesButton } from '../../../resources/js/components/shelves/shelfSourcesButton';

const SHELF = '11111111-2222-4333-8444-555555555555';
const SRC = '99999999-2222-4333-8444-555555555555';
const archive = { id: SRC, name: 'Marxists Internet Archive', url: '/a/marxists-org', books: 312 };

function json(body, status = 200) {
  return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
}

const flush = () => new Promise((r) => setTimeout(r, 0));

function mount() {
  const header = document.createElement('div');
  const titleRow = document.createElement('div');
  header.appendChild(titleRow);
  document.body.appendChild(header);
  const onChanged = vi.fn();
  const api = createShelfSourcesButton({ shelfId: SHELF, mountRow: (row) => titleRow.after(row), onChanged });
  titleRow.appendChild(api.el);
  return { api, header, onChanged };
}

describe('shelfSourcesButton', () => {
  beforeEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
    globalThis.fetch = vi.fn();
  });

  it('lists what the shelf includes when opened', async () => {
    fetch.mockReturnValueOnce(json({ sources: [archive] }));
    const { api, header } = mount();
    api.el.click();
    await flush();
    expect(fetch).toHaveBeenCalledWith(`/api/shelves/${SHELF}/sources`, expect.objectContaining({ method: 'GET' }));
    expect(api.el.getAttribute('aria-expanded')).toBe('true');
    expect(header.querySelector('.shelf-sources-list a').getAttribute('href')).toBe('/a/marxists-org');
    expect(header.querySelector('.shelf-sources-list').textContent).toContain('312 books');
  });

  it('includes a pasted address, then re-renders the list and the shelf', async () => {
    fetch.mockReturnValueOnce(json({ sources: [] }))
      .mockReturnValueOnce(json({ success: true, added: 312, sources: [archive] }));
    const { api, header, onChanged } = mount();
    api.el.click();
    await flush();
    expect(header.querySelector('.shelf-sources-empty')).not.toBeNull();

    header.querySelector('.shelf-sources-input').value = '/a/marxists-org';
    header.querySelector('.shelf-sources-form').dispatchEvent(new Event('submit', { cancelable: true }));
    await flush();
    const [url, init] = fetch.mock.calls[1];
    expect(url).toBe(`/api/shelves/${SHELF}/sources`);
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body)).toEqual({ source: '/a/marxists-org' });
    expect(header.querySelector('.shelf-sources-status').textContent).toBe('312 book(s) added.');
    expect(header.querySelector('.shelf-sources-list a').textContent).toBe('Marxists Internet Archive');
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  it('shows a refusal and leaves the shelf alone', async () => {
    fetch.mockReturnValueOnce(json({ sources: [] }))
      .mockReturnValueOnce(json({ error: 'That shelf is private.' }, 422));
    const { api, header, onChanged } = mount();
    api.el.click();
    await flush();
    header.querySelector('.shelf-sources-input').value = 'someone-private';
    header.querySelector('.shelf-sources-form').dispatchEvent(new Event('submit', { cancelable: true }));
    await flush();
    expect(header.querySelector('.shelf-sources-status').textContent).toBe('That shelf is private.');
    expect(header.querySelector('.shelf-sources-status').dataset.state).toBe('bad');
    expect(onChanged).not.toHaveBeenCalled();
  });

  it('removes an included shelf', async () => {
    fetch.mockReturnValueOnce(json({ sources: [archive] }))
      .mockReturnValueOnce(json({ success: true, removed: 312, sources: [] }));
    const { api, header, onChanged } = mount();
    api.el.click();
    await flush();
    header.querySelector('.shelf-sources-remove').click();
    await flush();
    expect(fetch.mock.calls[1][0]).toBe(`/api/shelves/${SHELF}/sources/${SRC}`);
    expect(fetch.mock.calls[1][1].method).toBe('DELETE');
    expect(header.querySelector('.shelf-sources-empty')).not.toBeNull();
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  it('collapses on Escape and on a second press', async () => {
    fetch.mockReturnValue(json({ sources: [] }));
    const { api, header } = mount();
    api.el.click();
    await flush();
    header.querySelector('.shelf-header-sources-row').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect(header.querySelector('.shelf-header-sources-row')).toBeNull();
    expect(api.el.getAttribute('aria-expanded')).toBe('false');
    api.el.click();
    await flush();
    api.el.click();
    expect(header.querySelector('.shelf-header-sources-row')).toBeNull();
  });
});
