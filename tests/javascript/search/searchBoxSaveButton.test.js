/**
 * "Save as a book" — the floppy in the search dropdown's top-right corner.
 * Pressing it POSTs the shown hits BY IDENTITY (never their text — the server
 * re-reads it) to /api/search-results/book and opens the saved book in the
 * reader. Anonymous → login prompt, no POST. Opt-out instances (the Open
 * flyout's picker) render no button.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

const { navigateByStructure, promptLogin, auth } = vi.hoisted(() => ({
    navigateByStructure: vi.fn().mockResolvedValue(undefined),
    promptLogin: vi.fn().mockResolvedValue(undefined),
    auth: { loggedIn: true },
}));
vi.mock('../../../resources/js/SPA/navigation/navigationRegistry', () => ({ navigateByStructure }));
vi.mock('../../../resources/js/utilities/auth/index', () => ({ isLoggedIn: async () => auth.loggedIn }));
vi.mock('../../../resources/js/utilities/auth/promptLogin', () => ({ promptLogin }));

import { createSearchBox, buildSaveRefs } from '../../../resources/js/search/searchBox';

let box = null;
let fetchMock;
const results = () => document.getElementById('sv-search-results');
const tick = (ms = 0) => new Promise((r) => setTimeout(r, ms));

function makeBox(extra = {}) {
    box = createSearchBox({
        ids: { container: 'sv-search-container', input: 'sv-search-input', results: 'sv-search-results' },
        storage: { modeKey: 'sv_search_mode', queryKey: () => 'sv_search_query' },
        placeholders: { library: 'Titles…', fulltext: 'Text…', semantic: 'Meaning…' },
        noResultsMessage: () => 'No results',
        endpointFor: (mode, query) => `/api/test/${mode}?q=${encodeURIComponent(query)}`,
        logSource: 'searchBoxSaveButton.test',
        ...extra,
    });
    box.init();
}

let seq = 0;
async function search(mode, payload) {
    fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ success: true, mode, results: payload }) });
    const input = document.getElementById('sv-search-input');
    input.value = `women ${mode} ${seq++}`; // distinct: the result cache is keyed by URL
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await tick(900);
    return input.value;
}

const SEMANTIC = [
    { book: 'marx-1885-letters', node_id: 'n1', startLine: 4500, excerpt: 'Equal wages…', match: 22, title: 'Letters', author: 'Engels' },
    { book: 'marx-1847-manifesto', node_id: 'n2', startLine: 22300, excerpt: 'Our bourgeois…', match: 16, title: 'Manifesto', author: 'Marx' },
];

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    auth.loggedIn = true;
    navigateByStructure.mockClear();
    promptLogin.mockClear();
    document.head.innerHTML = '<meta name="csrf-token" content="t">';
    document.body.innerHTML = `
        <div id="sv-search-container" class="search-container">
            <textarea id="sv-search-input" class="search-input"></textarea>
            <div id="sv-search-results" class="search-results hidden"></div>
        </div>`;
    fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    box?.destroy();
    box = null;
    vi.unstubAllGlobals();
});

describe('the save-as-book button', () => {
    it('renders after the results and POSTs identity refs, then opens the saved book', async () => {
        const SHELF = '9b2c6f1e-0d4a-4c1b-9a7e-3f5d2b8c1a00';
        makeBox({ saveScope: () => ({ kind: 'shelf', id: SHELF }) });
        const query = await search('semantic', SEMANTIC);
        const btn = results().querySelector('.search-results-save');
        expect(btn).not.toBeNull();
        expect(btn.getAttribute('aria-label')).toBe('Save these results as a book');

        fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ success: true, book: 'book_123', shelf: { name: 'Search results' } }) });
        btn.click();
        await vi.waitFor(() => expect(navigateByStructure).toHaveBeenCalled(), { timeout: 5000 });

        const [url, init] = fetchMock.mock.calls.at(-1);
        expect(url).toBe('/api/search-results/book');
        expect(init.method).toBe('POST');
        const body = JSON.parse(init.body);
        expect(body).toEqual({
            query,
            mode: 'semantic',
            // By identity — the server names and links it.
            scope: { kind: 'shelf', id: SHELF },
            refs: [
                { book: 'marx-1885-letters', node_id: 'n1', startLine: '4500', match: 22 },
                { book: 'marx-1847-manifesto', node_id: 'n2', startLine: '22300', match: 16 },
            ],
        });
        // No passage text leaves the client — the server re-reads it.
        expect(init.body).not.toContain('Equal wages');
        expect(navigateByStructure).toHaveBeenCalledWith(expect.objectContaining({ toBook: 'book_123', targetUrl: '/book_123', targetStructure: 'reader' }));
        expect(results().classList.contains('hidden')).toBe(true);
    });

    it('sends a logged-out visitor to the login prompt instead of POSTing', async () => {
        auth.loggedIn = false;
        makeBox();
        await search('semantic', SEMANTIC);
        const calls = fetchMock.mock.calls.length;
        results().querySelector('.search-results-save').click();
        await vi.waitFor(() => expect(promptLogin).toHaveBeenCalledOnce(), { timeout: 5000 });
        expect(fetchMock.mock.calls.length).toBe(calls);
        expect(navigateByStructure).not.toHaveBeenCalled();
    });

    it('reports a failure inline and re-enables the button', async () => {
        makeBox();
        await search('semantic', SEMANTIC);
        const before = fetchMock.mock.calls.length;
        const btn = results().querySelector('.search-results-save');
        fetchMock.mockResolvedValueOnce({ ok: false, status: 422, json: async () => ({ success: false, message: 'None of these results can be saved.' }) });
        btn.click();
        await vi.waitFor(() => expect(results().querySelector('.search-results-save-status').textContent).toContain('try again'), { timeout: 5000 });
        // A box with no saveScope (home) saved "all of Hyperlit".
        expect(JSON.parse(fetchMock.mock.calls[before][1].body).scope).toEqual({ kind: 'all' });
        expect(navigateByStructure).not.toHaveBeenCalled();
        expect(btn.disabled).toBe(false);
    });

    it("saves with the box's own mode when the endpoint doesn't name one (the journal full-text response)", async () => {
        localStorage.setItem('sv_search_mode', 'fulltext');
        makeBox();
        fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({
            success: true, // no `mode` — ShelfController::publicSearch's full-text branch used to omit it
            results: [{ book: 'b1', title: 'T', author: 'A', matches: [{ node_id: 'm1', startLine: '700', headline: 'x' }] }],
        }) });
        const input = document.getElementById('sv-search-input');
        input.value = `journal fulltext ${seq++}`;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await tick(900);

        fetchMock.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ success: true, book: 'book_9' }) });
        results().querySelector('.search-results-save').click();
        await vi.waitFor(() => expect(navigateByStructure).toHaveBeenCalled(), { timeout: 5000 });
        const body = JSON.parse(fetchMock.mock.calls.at(-1)[1].body);
        expect(body.mode).toBe('fulltext');
        expect(body.refs).toEqual([{ book: 'b1', node_id: 'm1', startLine: '700' }]);
    });

    it('is absent on an opt-out instance', async () => {
        makeBox({ saveable: false });
        await search('library', [{ book: 'b1', headline: 'Capital' }]);
        expect(results().querySelector('.search-result-item')).not.toBeNull();
        expect(results().querySelector('.search-results-save')).toBeNull();
    });
});

describe('buildSaveRefs', () => {
    it('keeps every full-text match (not just the 3 shown) and skips shelf rows in library mode', () => {
        const matches = Array.from({ length: 5 }, (_, i) => ({ node_id: `m${i}`, startLine: 100 + i, headline: 'x' }));
        expect(buildSaveRefs([{ book: 'b1', matches }], 'fulltext')).toHaveLength(5);
        expect(buildSaveRefs([{ book: 'b1', headline: 'x' }, { type: 'shelf', url: '/u/x/s', name: 'S' }], 'library'))
            .toEqual([{ book: 'b1' }]);
    });

    it('caps at the server limit of 100 refs', () => {
        const matches = Array.from({ length: 80 }, (_, i) => ({ node_id: `m${i}`, startLine: i }));
        expect(buildSaveRefs([{ book: 'a', matches }, { book: 'b', matches }], 'fulltext')).toHaveLength(100);
    });
});
