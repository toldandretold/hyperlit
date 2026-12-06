/**
 * The journal page's full-text box must SAY when nothing matched.
 *
 * Reported 2026-12-06 on the triple-C journal: full-text search "never told
 * the user" there was no match. The server half was a 43s zero-hit query
 * (fixed in SearchService::runBookScopedNodeSearch, guarded by
 * tests/Feature/Architecture/BookScopedSearchUsesGinTest.php). This pins the
 * visible half on the REAL journal search box: the empty envelope the
 * endpoint returns becomes "No matches in this journal.", the request goes
 * to the shelf's public full-text endpoint, and a failure is shown as a
 * failure rather than a page that just goes quiet.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { initializeJournalSearch, destroyJournalSearch } from '../../../resources/js/components/journal/journalSearch';

const SHELF = '32f9466e-30fd-4d78-9ce2-b95f5f00bfe4';

function buildDom() {
    document.body.innerHTML = `
        <div id="journal-search-container" class="search-container" data-shelf-id="${SHELF}">
            <textarea id="journal-search-input" class="search-input"></textarea>
            <button id="journal-fulltext-toggle"></button>
            <button id="journal-semantic-toggle"></button>
            <div id="journal-search-results" class="search-results hidden"></div>
        </div>`;
}

const results = () => document.getElementById('journal-search-results');

async function type(query) {
    const input = document.getElementById('journal-search-input');
    input.value = query;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await new Promise((r) => setTimeout(r, 900));
}

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    localStorage.setItem('journal_search_mode', 'fulltext');
    document.head.innerHTML = '<meta name="csrf-token" content="t">';
    buildDom();
    initializeJournalSearch();
});

afterEach(() => {
    destroyJournalSearch();
    vi.unstubAllGlobals();
});

describe('journal full-text search, no match', () => {
    it('shows "No matches in this journal." for the empty envelope, from the shelf full-text endpoint', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({ success: true, results: [], query: 'zzqxjunkword', search_type: 'stemmed', count: 0 }),
        });
        vi.stubGlobal('fetch', fetchMock);

        await type('zzqxjunkword');

        const url = fetchMock.mock.calls[0][0];
        expect(url).toBe(`/api/public/shelves/${SHELF}/search?q=zzqxjunkword`);
        expect(results().querySelector('.search-no-results')?.textContent).toBe('No matches in this journal.');
        expect(results().classList.contains('visible')).toBe(true);
    });

    it('shows an error, not silence, when the request fails', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
            ok: false,
            status: 504,
            text: async () => '',
            json: async () => ({}),
        }));

        await type('photosynthesis');

        expect(results().querySelector('.search-error')?.textContent).toBe('Search failed. Please try again.');
    });
});
