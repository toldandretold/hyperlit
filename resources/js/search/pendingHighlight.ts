/**
 * pendingHighlight — the ONE writer of the "open the reader with this
 * full-text match highlighted" hand-off.
 *
 * A link carrying `data-highlight-query` (the search dropdown's full-text
 * matches, a shelf header's snippets, and the links inside a saved
 * "Search results" book) stashes the query + startLine in sessionStorage; the
 * reader's searchToolbar component consumes them on init
 * (`checkHighlightParam`, search/inTextSearch/searchToolbar.ts) and opens the
 * in-text search at the match. Semantic links deliberately carry NO query —
 * the matched paragraph needn't contain the query words — so they only land
 * on the #startLine anchor.
 */

export const PENDING_HIGHLIGHT_QUERY_KEY = 'pendingHighlightQuery';
export const PENDING_HIGHLIGHT_START_LINE_KEY = 'pendingHighlightStartLine';

/** Stash the hand-off for a clicked link. Returns whether anything was stashed. */
export function stashPendingHighlight(link: Element): boolean {
    const query = (link as HTMLElement).dataset?.highlightQuery;
    if (!query) return false;
    const href = link.getAttribute('href') || '';
    const startLine = (link as HTMLElement).dataset.startLine || href.match(/#(\d+(?:\.\d+)?)$/)?.[1] || '';
    try {
        sessionStorage.setItem(PENDING_HIGHLIGHT_QUERY_KEY, query);
        if (startLine) {
            sessionStorage.setItem(PENDING_HIGHLIGHT_START_LINE_KEY, startLine);
        } else {
            sessionStorage.removeItem(PENDING_HIGHLIGHT_START_LINE_KEY);
        }
    } catch {
        return false; // storage blocked — the link still navigates, just unhighlighted
    }
    return true;
}
