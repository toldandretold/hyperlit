/**
 * The full-text "open highlighted at the match" hand-off has ONE writer
 * (search/pendingHighlight.ts), used by the search dropdown, the shelf header
 * AND the global link handler — the last is what makes a link inside a saved
 * "Search results" book open its source highlighted, like the live dropdown.
 */
import { describe, it, expect, beforeEach } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { stashPendingHighlight } from '../../../resources/js/search/pendingHighlight';

function link(html) {
    const div = document.createElement('div');
    div.innerHTML = html;
    return div.firstElementChild;
}

beforeEach(() => sessionStorage.clear());

describe('stashPendingHighlight', () => {
    it('stores the query and the data-start-line', () => {
        expect(stashPendingHighlight(link('<a href="/b#4500" data-highlight-query="equal work" data-start-line="4500">x</a>'))).toBe(true);
        expect(sessionStorage.getItem('pendingHighlightQuery')).toBe('equal work');
        expect(sessionStorage.getItem('pendingHighlightStartLine')).toBe('4500');
    });

    it('falls back to the #startLine in the href, and clears a stale startLine when there is none', () => {
        stashPendingHighlight(link('<a href="/b#12" data-highlight-query="q">x</a>'));
        expect(sessionStorage.getItem('pendingHighlightStartLine')).toBe('12');
        stashPendingHighlight(link('<a href="/b" data-highlight-query="q2">x</a>'));
        expect(sessionStorage.getItem('pendingHighlightQuery')).toBe('q2');
        expect(sessionStorage.getItem('pendingHighlightStartLine')).toBeNull();
    });

    it('does nothing for a link without a query (semantic links)', () => {
        expect(stashPendingHighlight(link('<a href="/b#12">x</a>'))).toBe(false);
        expect(sessionStorage.getItem('pendingHighlightQuery')).toBeNull();
    });
});

describe('single writer', () => {
    const root = resolve(__dirname, '../../../resources/js');
    it('every stasher goes through the helper (no raw pendingHighlightQuery writes)', () => {
        for (const file of ['search/searchBox.ts', 'components/shelves/shelfHeader.ts', 'SPA/navigation/LinkNavigationHandler.ts']) {
            const src = readFileSync(resolve(root, file), 'utf8');
            expect(src, file).not.toMatch(/sessionStorage\.setItem\(\s*['"]pendingHighlight/);
            expect(src, file).toContain('stashPendingHighlight');
        }
    });

    it('the global link handler stashes for data-highlight-query links', () => {
        const src = readFileSync(resolve(root, 'SPA/navigation/LinkNavigationHandler.ts'), 'utf8');
        expect(src).toMatch(/hasAttribute\('data-highlight-query'\)\)\s*stashPendingHighlight\(link\)/);
    });
});
