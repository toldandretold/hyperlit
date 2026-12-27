/**
 * searchBox — the ONE search-box behavior, instantiated per page.
 *
 * The homepage (`homepageSearch.ts`) and journal pages (`journalSearch.ts`)
 * used to be parallel forks of the same component; they drifted (the journal
 * missed the semantic mode, textarea auto-grow, match badges) and the fork's
 * original rationale — shared ids/localStorage state causing stale-binding
 * bugs — is solved properly here by per-instance closures over a config:
 * every page keeps its OWN element ids, storage keys, and endpoints, while
 * the behavior (three modes, mutually exclusive toggles, debounce, bfcache
 * restore, renderers) is single-sourced.
 *
 * Modes: 'library' (titles & authors), 'fulltext' (node content), 'semantic'
 * (embedding search; opt-in, never default). The two toggles are mutually
 * exclusive — checking one unchecks the other.
 *
 * Optional fourth mode: 'archivist' (the AI Archivist takeover, hero pages
 * only). Entered/exited via the brain button, NOT a toggle: applyMode stamps
 * `archivist-mode` on the surrounding .arranger-buttons-container and CSS does
 * the header takeover (toggles + feed buttons hide, the Ask button appears).
 * The mode is SUBMIT-driven — typing/focus/restore never fire anything; only
 * Enter or the Ask button call config.archivist.onSubmit. Instances without
 * archivist config behave exactly as before (a persisted 'archivist' mode
 * falls back to 'library').
 *
 * Optional NARROWING sub-scope (`config.subScope`, user pages): the page
 * context (the username) picks the corpus, an open shelf tab narrows it. The
 * sub-scope is re-read from the DOM at query/submit time — see the config
 * field's doc block for why it is never cached.
 */

import DOMPurify from 'dompurify';
import { log, verbose } from '../utilities/logger';
import { searchCacheGet, searchCacheSet } from './searchResultCache';
import { stashPendingHighlight } from './pendingHighlight';
import { navigateByStructure } from '../SPA/navigation/navigationRegistry';

export type SearchMode = 'library' | 'fulltext' | 'semantic' | 'archivist';

/** A narrowing scope inside the page context — today always an open shelf tab. */
export interface SearchSubScope {
    /** stable id passed to the endpoint / the archivist ask (a shelf uuid) */
    id: string;
    /** display name, for the placeholder and the empty-state copy */
    name: string;
}

export interface SearchBoxConfig {
    ids: {
        container: string;
        input: string;
        results: string;
        fulltextToggle: string;
        semanticToggle: string;
        /** the brain button that toggles archivist mode (requires `archivist`) */
        brainButton?: string;
        /** the submit button shown in archivist mode (requires `archivist`) */
        askButton?: string;
    };
    storage: {
        modeKey: string;
        /** old boolean key migrated into modeKey on first read */
        legacyFulltextKey?: string;
        /** query persistence key; ctx is the page context id ('' on home, shelfId on journals) */
        queryKey: (ctx: string) => string;
    };
    placeholders: Record<'library' | 'fulltext' | 'semantic', string> & { archivist?: string };
    /** empty-state copy for library/fulltext ('semantic' has shared copy) */
    noResultsMessage: (mode: SearchMode, sub: SearchSubScope | null) => string;
    /** full request URL for a mode + query (include any limit/scope params) —
     *  never called in archivist mode (that mode has no search endpoint) */
    endpointFor: (mode: Exclude<SearchMode, 'archivist'>, query: string, ctx: string, sub: SearchSubScope | null) => string;
    /**
     * Context requirement (journal pages): read this dataset key off the
     * container; when absent the box is disabled with the given placeholder.
     */
    context?: { datasetKey: string; missingPlaceholder: string };
    /**
     * Optional narrowing scope INSIDE the context (user pages: the open shelf
     * tab). Deliberately re-read from the DOM on every query/submit rather
     * than cached at init: the tab row's `active` class is flipped by four
     * unrelated modules (shelfTabs' activate/close, homepageDisplayUnit's
     * restore + click handler, homepageHero's close-back-to-hero), and a
     * cached copy would silently search the wrong corpus. `watchSelector` is
     * observed ONLY to keep the placeholder + a visible result list honest.
     */
    subScope?: {
        /** current sub-scope, or null when the whole context is in play */
        read: () => SearchSubScope | null;
        /**
         * Where the sub-scope is visible in the DOM. One MutationObserver
         * watches every entry; keep the options as NARROW as each target
         * allows — a `subtree` watch on a feed container would re-fire the
         * callback for every chunk render.
         */
        watch: Array<{ selector: string; options: MutationObserverInit }>;
        /** per-mode placeholder while a sub-scope is active */
        placeholders: Partial<Record<SearchMode, (name: string) => string>>;
    };
    /** AI Archivist wiring — submit-driven, no search endpoint involved */
    archivist?: { onSubmit: (query: string, contextId: string, sub: SearchSubScope | null) => void };
    /**
     * A NON-blocking disclosure for semantic mode: when it returns a notice,
     * one line renders above the semantic results (and the empty state) with
     * an action button. The user page uses it for "your private books aren't
     * included — embeddings are off", linking the Data-settings walkthrough.
     * Semantic search itself is never blocked: partial coverage is disclosed,
     * not refused. Re-evaluated on every render, so flipping the preference
     * updates the next search without a reload.
     */
    semanticNotice?: () => { text: string; actionLabel: string; onAction: () => void } | null;
    /**
     * WHAT this box searches, for a SAVED results book ("Save as a book"),
     * by identity: the server resolves the name + link ("Archive: …", "Shelf:
     * …", "Library: …") itself. Read at save time. Omitted (home) = all of
     * Hyperlit.
     */
    saveScope?: (contextId: string) => SaveScope | null;
    /** false = no "Save as a book" button (the Open flyout's quick picker) */
    saveable?: boolean;
    /** source tag for logger lines */
    logSource: string;
}

/** What a saved search covered, by identity (SearchResultsBook::resolveScope). */
export type SaveScope = { kind: 'all' } | { kind: 'shelf'; id: string } | { kind: 'user'; name: string };

/** A hit, by identity, for POST /api/search-results/book (the server re-reads the text). */
interface SaveRef { book: string; node_id?: string; startLine?: string; match?: number }

// Floppy-disk "save" glyph for the bottom-right save button.
// Floppy: body + label are separate shapes so hover can fill the body solid
// and leave the label blank (search.css) — same ink-fill idiom as the edit pen.
const SAVE_GLYPH = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<path class="save-glyph-body" d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>'
    + '<rect class="save-glyph-label" x="7" y="13" width="10" height="8"/>'
    + '<polyline class="save-glyph-shutter" points="7 3 7 8 15 8"/></svg>';

const SAVE_REF_CAP = 100; // server's refs max

/** The rendered results → identity refs. Shelf rows (library mode) are not books — skipped. */
export function buildSaveRefs(results: any[], mode: string): SaveRef[] {
    const refs: SaveRef[] = [];
    const str = (v: unknown) => (v === null || v === undefined || v === '' ? undefined : String(v));
    for (const r of results || []) {
        if (!r || typeof r.book !== 'string' || !r.book) continue;
        if (mode === 'library') {
            if (r.type === 'shelf') continue;
            refs.push({ book: r.book });
        } else if (mode === 'semantic') {
            refs.push({
                book: r.book,
                node_id: str(r.node_id),
                startLine: str(r.startLine),
                match: typeof r.match === 'number' ? r.match : undefined,
            });
        } else {
            // Full text: EVERY match (the dropdown shows 3 per book; the saved copy keeps all).
            for (const m of r.matches || []) {
                refs.push({ book: r.book, node_id: str(m?.node_id), startLine: str(m?.startLine) });
            }
        }
        if (refs.length >= SAVE_REF_CAP) break;
    }
    return refs.slice(0, SAVE_REF_CAP);
}

// Longer debounce + higher minimum for semantic: every uncached keystroke is
// an embedding API round-trip, and 2-char fragments embed to near-noise.
const DEBOUNCE_MS = 300;
const DEBOUNCE_SEMANTIC_MS = 500;
const MIN_QUERY_LENGTH = 2;
const MIN_QUERY_LENGTH_SEMANTIC = 3;

const SEMANTIC_UNAVAILABLE = 'Semantic search is temporarily unavailable';

// Archivist asks are real prompts, not incremental queries — same floor as the
// server's `question` min:3.
const MIN_QUERY_LENGTH_ARCHIVIST = 3;

function isSearchMode(value: string | null): value is SearchMode {
    return value === 'library' || value === 'fulltext' || value === 'semantic' || value === 'archivist';
}

function escapeHtml(text: any): string {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

// The My Library "books on a shelf" glyph (userContainer's ICON_LIBRARY, the
// add-to-shelf button minus its plus) — what tells a shelf row from a text.
const SHELF_GLYPH = '<svg class="search-result-shelf-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4v16"/><path d="M8 8v12"/><path d="M12 6v14"/><path d="m16 6 4 14"/></svg>';

const SHELF_KIND_LABEL: Record<string, string> = { archive: 'Archive', journal: 'Journal', shelf: 'Shelf' };

/** A `type: 'shelf'` library-mode result: links the shelf's public page. */
function shelfResultHtml(result: { url?: string; name?: string; creator?: string; count?: number; kind?: string }): string {
    // Root-relative only — the url is server-built, but it lands in an href.
    const url = typeof result.url === 'string' && /^\/(?!\/)/.test(result.url) ? result.url : '#';
    const count = typeof result.count === 'number' ? result.count : 0;
    const meta = [
        SHELF_KIND_LABEL[result.kind ?? 'shelf'] ?? 'Shelf',
        result.creator && result.kind === 'shelf' ? escapeHtml(result.creator) : '',
        count > 0 ? `${count} text${count === 1 ? '' : 's'}` : '',
    ].filter(Boolean).join(' · ');
    return `
                    <li class="search-result-item search-result-shelf">
                        <a href="${escapeHtml(url)}" class="search-result-link">
                            ${SHELF_GLYPH}
                            <span class="search-result-headline">${escapeHtml(result.name ?? '')}</span>
                            <span class="search-result-shelf-meta">${meta}</span>
                        </a>
                    </li>
                `;
}

export function createSearchBox(config: SearchBoxConfig) {
    // ---- per-instance state (closure-scoped — nothing shared across pages)
    let searchInput: HTMLTextAreaElement | null = null;
    let fulltextToggle: HTMLInputElement | null = null;
    let semanticToggle: HTMLInputElement | null = null;
    let brainButton: HTMLButtonElement | null = null;
    let askButton: HTMLButtonElement | null = null;
    let resultsContainer: HTMLElement | null = null;
    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let abortController: AbortController | null = null;
    let searchMode: SearchMode = 'library';
    /** where the brain button returns to when archivist mode is switched off */
    let lastNonArchivistMode: SearchMode = 'library';
    let currentSearchQuery = '';
    let contextId = '';
    let pageshowHandler: ((e: PageTransitionEvent) => void) | null = null;
    let outsideClickHandler: ((e: MouseEvent) => void) | null = null;
    let modeRefreshHandler: (() => void) | null = null;
    let subScopeObserver: MutationObserver | null = null;
    /** last sub-scope id the UI was synced to ('' = none); dedupes observer bursts */
    let lastSubScopeId = '';
    /** what the dropdown currently shows — the save button saves exactly this */
    let lastRendered: { results: any[]; mode: string; query: string } | null = null;
    let saving = false;

    const hasArchivist = () => !!(config.archivist && config.ids.brainButton);
    const minLen = () => (searchMode === 'semantic' ? MIN_QUERY_LENGTH_SEMANTIC : MIN_QUERY_LENGTH);
    const debounceMs = () => (searchMode === 'semantic' ? DEBOUNCE_SEMANTIC_MS : DEBOUNCE_MS);
    /** The live narrowing scope. Read fresh — never cached (see config.subScope). */
    const readSubScope = (): SearchSubScope | null => config.subScope?.read() ?? null;
    const placeholderFor = (mode: SearchMode, sub: SearchSubScope | null): string => {
        const base = (mode === 'archivist' ? config.placeholders.archivist : config.placeholders[mode])
            ?? config.placeholders.library;
        if (!sub) return base;
        const scoped = config.subScope?.placeholders[mode];
        return scoped ? scoped(sub.name) : base;
    };

    /** Read the persisted mode, migrating the legacy fulltext boolean key. */
    function readStoredMode(): SearchMode {
        const stored = localStorage.getItem(config.storage.modeKey);
        // A persisted 'archivist' only counts on an instance that has the
        // wiring — anywhere else it degrades to the default mode.
        if (stored === 'archivist') return hasArchivist() ? 'archivist' : 'library';
        if (isSearchMode(stored)) return stored;
        if (config.storage.legacyFulltextKey) {
            const legacy = localStorage.getItem(config.storage.legacyFulltextKey);
            if (legacy !== null) {
                const migrated: SearchMode = legacy === 'true' ? 'fulltext' : 'library';
                localStorage.setItem(config.storage.modeKey, migrated);
                localStorage.removeItem(config.storage.legacyFulltextKey);
                return migrated;
            }
        }
        return 'library';
    }

    /**
     * Grow the textarea to fit its content (CSS min/max-height clamp the
     * range; beyond the cap it scrolls internally). Runs on every input —
     * including pastes — and after programmatic value restores.
     */
    function autosize() {
        if (!searchInput) return;
        searchInput.style.height = 'auto';
        searchInput.style.height = `${searchInput.scrollHeight}px`;
    }

    /**
     * Sync toggles + placeholder to a mode. The two toggles are mutually
     * exclusive (three effective modes), so both checkboxes are always set.
     */
    function applyMode(mode: SearchMode) {
        if (mode !== 'archivist') lastNonArchivistMode = mode;
        searchMode = mode;
        if (fulltextToggle) fulltextToggle.checked = mode === 'fulltext';
        if (semanticToggle) semanticToggle.checked = mode === 'semantic';
        if (searchInput) searchInput.placeholder = placeholderFor(mode, readSubScope());

        // The archivist takeover is pure CSS keyed off this class: the
        // .arranger-buttons-container hides the toggle stack + feed buttons,
        // widens the input anchor and reveals the Ask button.
        const row = document.getElementById(config.ids.container)?.closest('.arranger-buttons-container');
        if (row) row.classList.toggle('archivist-mode', mode === 'archivist');
        if (askButton) askButton.hidden = mode !== 'archivist';
        if (brainButton) brainButton.classList.toggle('active', mode === 'archivist');
        if (mode === 'archivist') hideResults(); // a stale dropdown under a submit-driven mode lies
    }

    /** Persist + apply a mode change, re-running the search if long enough. */
    function changeMode(mode: SearchMode) {
        const wasArchivist = searchMode === 'archivist';
        applyMode(mode);
        localStorage.setItem(config.storage.modeKey, mode);
        verbose.content(`Search mode changed to: ${mode}`, config.logSource);
        // Announce archivist boundary crossings (USER-driven only — restores
        // go through applyMode and stay silent): the archivist panel hides its
        // answer when the mode flips off and reshows it when flipped back on.
        const isArchivist = mode === 'archivist';
        if (wasArchivist !== isArchivist) {
            window.dispatchEvent(new CustomEvent('hyperlit:archivist-mode-changed', { detail: { active: isArchivist } }));
        }
        // Archivist is submit-driven: entering it must never auto-fire.
        if (mode === 'archivist') return;
        const query = searchInput?.value.trim() ?? '';
        if (query.length >= minLen()) {
            performSearch(query);
        } else {
            hideResults();
        }
    }

    function handleFulltextToggleChange(event: Event) {
        changeMode((event.target as HTMLInputElement).checked ? 'fulltext' : 'library');
    }

    function handleSemanticToggleChange(event: Event) {
        changeMode((event.target as HTMLInputElement).checked ? 'semantic' : 'library');
    }

    /** The semanticNotice line (empty string when none applies). */
    function semanticNoticeHtml(mode: SearchMode): string {
        if (mode !== 'semantic' || !config.semanticNotice) return '';
        const notice = config.semanticNotice();
        if (!notice) return '';
        return `<div class="search-semantic-notice">${escapeHtml(notice.text)} `
            + `<button type="button" class="search-semantic-notice-action">${escapeHtml(notice.actionLabel)}</button></div>`;
    }

    /** Wire the notice's action button after an innerHTML render. */
    function bindSemanticNoticeAction(): void {
        const btn = resultsContainer?.querySelector('.search-semantic-notice-action');
        if (!btn || !config.semanticNotice) return;
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            config.semanticNotice?.()?.onAction();
        });
    }

    /** Brain button: toggle between archivist mode and the previous mode. */
    function handleBrainClick() {
        changeMode(searchMode === 'archivist' ? lastNonArchivistMode : 'archivist');
    }

    function submitArchivist() {
        if (!config.archivist) return;
        const query = searchInput?.value.trim() ?? '';
        if (query.length < MIN_QUERY_LENGTH_ARCHIVIST) {
            searchInput?.focus();
            return;
        }
        config.archivist.onSubmit(query, contextId, readSubScope());
    }

    /**
     * The sub-scope changed (a shelf tab was pressed or closed, or the feed
     * was closed back to the hero). Keep the placeholder honest, and re-run a
     * VISIBLE result list — results computed against the previous corpus are
     * now a lie about what the box is searching.
     */
    function handleSubScopeChange() {
        const sub = readSubScope();
        const id = sub?.id ?? '';
        if (id === lastSubScopeId) return;
        lastSubScopeId = id;
        if (searchInput) searchInput.placeholder = placeholderFor(searchMode, sub);
        if (searchMode === 'archivist') return; // submit-driven — nothing to re-run
        if (!resultsContainer || resultsContainer.classList.contains('hidden')) return;
        const query = searchInput?.value.trim() ?? '';
        if (query.length < minLen()) return;
        showLoading();
        performSearch(query);
    }

    function handleAskClick() {
        submitArchivist();
    }

    function handleSearchInput(event: Event) {
        autosize();
        const query = (event.target as HTMLTextAreaElement).value.trim();

        if (debounceTimer) clearTimeout(debounceTimer);
        if (abortController) abortController.abort();

        // Archivist: persist the draft prompt, but NEVER fire on keystrokes.
        if (searchMode === 'archivist') {
            if (query.length === 0) {
                localStorage.removeItem(config.storage.queryKey(contextId));
            } else {
                localStorage.setItem(config.storage.queryKey(contextId), query);
            }
            return;
        }

        if (query.length < minLen()) {
            hideResults();
            if (query.length === 0) {
                localStorage.removeItem(config.storage.queryKey(contextId));
            }
            return;
        }

        localStorage.setItem(config.storage.queryKey(contextId), query);
        showLoading();
        debounceTimer = setTimeout(() => performSearch(query), debounceMs());
    }

    function handleKeyDown(event: KeyboardEvent) {
        // Archivist: Enter submits the prompt; Shift+Enter keeps its newline
        // (the textarea is multiline by design).
        if (searchMode === 'archivist' && event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            submitArchivist();
            return;
        }
        if (event.key === 'Escape') {
            hideResults();
            searchInput?.blur();
        }
    }

    function handleFocus() {
        if (searchMode === 'archivist') return; // submit-driven — focus never searches
        const query = searchInput?.value.trim() ?? '';
        if (query.length < minLen() || !resultsContainer) return;
        if (!resultsContainer.innerHTML || resultsContainer.classList.contains('hidden')) {
            performSearch(query);
        } else {
            resultsContainer.classList.remove('hidden');
            resultsContainer.classList.add('visible');
        }
    }

    async function performSearch(query: string) {
        if (searchMode === 'archivist') return; // submit-driven — no search endpoint
        currentSearchQuery = query;
        // Sub-scope read HERE, not at keystroke time: the tab can change while
        // a debounce is pending. The URL carries it, so the result cache keys
        // on it too and a scope switch can't serve the other shelf's hits.
        const url = config.endpointFor(searchMode, query, contextId, readSubScope());
        // The mode THIS request asked for — the fallback when a response
        // doesn't name one (it changes under us if the toggle flips mid-await).
        const requestedMode = searchMode;

        // Client-side cache (URL key encodes endpoint/mode/scope/query) —
        // backspacing or retyping an identical query renders instantly.
        const cached = searchCacheGet<{ results: any; mode: any }>(url);
        if (cached) {
            renderResults(cached.results, cached.mode || requestedMode);
            return;
        }

        abortController = new AbortController();
        try {
            const response = await fetch(url, {
                method: 'GET',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as any)?.content,
                },
                credentials: 'include',
                signal: abortController.signal,
            });

            if (!response.ok) {
                // The semantic endpoints 503 when the embedding provider is
                // down — a dependency outage worth naming.
                if (response.status === 503) {
                    showError(SEMANTIC_UNAVAILABLE);
                    return;
                }
                throw new Error(`Search failed: ${response.status}`);
            }

            const data = await response.json();
            if (data.success) {
                searchCacheSet(url, data);
                renderResults(data.results, data.mode || requestedMode);
            } else {
                showError('Search failed. Please try again.');
            }
        } catch (error) {
            if ((error as any).name === 'AbortError') return;
            log.error('Search error', config.logSource, error);
            showError('Search failed. Please try again.');
        }
    }

    /**
     * A shelf-scoped endpoint marks a hit `cited: true` when the book is not a
     * member of the collection but is hypercited by one (ShelfCitedTexts) —
     * the search reaches those texts because the page's map draws them, and
     * the label keeps a passage of Capital from reading as a shelf reading.
     * Endpoints without the field (homepage, /u/) render nothing here.
     */
    function citedTagHtml(result: any): string {
        return result && result.cited === true
            ? '<span class="search-result-cited-tag">cited by this collection</span>'
            : '';
    }

    function renderResults(results: any, mode: any) {
        if (!resultsContainer) return;
        if (!results || results.length === 0) {
            showNoResults();
            return;
        }

        let html = '<ul class="search-results-list">';

        if (mode === 'library') {
            // Library results: simple list of books — plus, where the endpoint
            // was asked for them (`shelves=1`), public SHELVES, which lead to a
            // collection page rather than a text and say so (glyph + label).
            results.forEach((result: any) => {
                if (result.type === 'shelf') {
                    html += shelfResultHtml(result);
                    return;
                }
                html += `
                    <li class="search-result-item${result.cited === true ? ' search-result-cited' : ''}">
                        <a href="/${encodeURIComponent(result.book)}" class="search-result-link">
                            <span class="search-result-headline">${DOMPurify.sanitize(result.headline, { ALLOWED_TAGS: ['b', 'mark'] })}</span>${citedTagHtml(result)}
                        </a>
                    </li>
                `;
            });
        } else if (mode === 'semantic') {
            // Semantic results: flat ranked list (rank IS the signal — no book
            // grouping), plain excerpts (no exact matched term to <mark>).
            // `match` is the server's floor-rescaled percentage: 0% = the
            // measured cosine noise floor (unrelated English), 100% =
            // identical — the top of the scale is real, not clamped.
            // NO data-highlight-query handoff: the matched paragraph doesn't
            // contain the query words, so the reader's in-text search would
            // hunt for a literal string that isn't there and fail. The
            // #startLine anchor alone lands on the paragraph.
            results.forEach((result: any) => {
                const nodeAnchor = result.startLine ? `#${result.startLine}` : '';
                const matchPct = typeof result.match === 'number'
                    ? `<span class="search-result-similarity">${result.match}% match</span>`
                    : '';
                html += `
                    <li class="search-result-semantic${result.cited === true ? ' search-result-cited' : ''}">
                        <a href="/${encodeURIComponent(result.book)}${nodeAnchor}"
                           class="search-result-match-link">
                            <span class="search-result-snippet">${escapeHtml(result.excerpt)}</span>
                            <span class="search-result-semantic-source">
                                <span class="search-result-semantic-attrib">
                                    <span class="search-result-book-author">${escapeHtml(result.author || 'Unknown')}</span>
                                    <span class="search-result-book-title">${escapeHtml(result.title || 'Untitled')}</span>
                                </span>
                                <span class="search-result-semantic-meta">${matchPct}${citedTagHtml(result)}</span>
                            </span>
                        </a>
                    </li>
                `;
            });
        } else {
            // Full-text results: grouped by book with match snippets. Sub-book
            // fields only exist on the homepage endpoint; absent they render
            // as a plain book row.
            results.forEach((bookResult: any) => {
                const isSubbook = !!bookResult.is_subbook;
                const displayTitle = isSubbook
                    ? (bookResult.parent_title || 'Untitled')
                    : (bookResult.title || 'Untitled');
                const displayAuthor = isSubbook
                    ? (bookResult.parent_author || 'Unknown')
                    : (bookResult.author || 'Unknown');
                const kindLabel = isSubbook
                    ? (bookResult.subbook_kind === 'highlight' ? 'Highlight in ' : 'Footnote in ')
                    : '';

                html += `
                    <li class="search-result-book${isSubbook ? ' search-result-subbook' : ''}${bookResult.cited === true ? ' search-result-cited' : ''}">
                        <div class="search-result-book-header">
                            <a href="/${encodeURIComponent(bookResult.book)}" class="search-result-book-title">
                                ${kindLabel ? `<span class="search-result-subbook-label">${kindLabel}</span>` : ''}${escapeHtml(displayTitle)}
                            </a>
                            <span class="search-result-book-author">${escapeHtml(displayAuthor)}</span>${citedTagHtml(bookResult)}
                        </div>
                        <ul class="search-result-matches">
                `;

                bookResult.matches.slice(0, 3).forEach((match: any) => {
                    const nodeAnchor = match.startLine ? `#${match.startLine}` : '';
                    html += `
                        <li class="search-result-match">
                            <a href="/${encodeURIComponent(bookResult.book)}${nodeAnchor}"
                               class="search-result-match-link"
                               data-highlight-query="${escapeHtml(currentSearchQuery)}">
                                <span class="search-result-snippet">${DOMPurify.sanitize(match.headline, { ALLOWED_TAGS: ['b', 'mark'] })}</span>
                            </a>
                        </li>
                    `;
                });

                if (bookResult.matches.length > 3) {
                    html += `<li class="search-result-more">+${bookResult.matches.length - 3} more matches</li>`;
                }

                html += '</ul></li>';
            });
        }

        html += '</ul>';

        lastRendered = { results, mode, query: currentSearchQuery };
        const saveRow = config.saveable === false ? '' : `<div class="search-results-save-row">`
            + `<span class="search-results-save-status" role="status" aria-live="polite"></span>`
            + `<button type="button" class="search-results-save" aria-label="Save these results as a book" title="Save as a book">${SAVE_GLYPH}</button>`
            + `</div>`;

        // Save row FIRST: it sticks to the dropdown's top-right, which stays
        // on screen even when the list runs past the bottom of the viewport.
        resultsContainer.innerHTML = saveRow + semanticNoticeHtml(mode) + html;
        resultsContainer.classList.remove('hidden');
        resultsContainer.classList.add('visible');
        bindSemanticNoticeAction();
        bindSaveButton();

        // Clicking a match stashes the query + startLine so the reader opens
        // highlighted at the match (sessionStorage-driven, not URL-driven).
        resultsContainer.querySelectorAll<HTMLElement>('[data-highlight-query]').forEach((link) => {
            link.addEventListener('click', () => stashPendingHighlight(link));
        });
    }

    function bindSaveButton(): void {
        const btn = resultsContainer?.querySelector<HTMLButtonElement>('.search-results-save');
        if (!btn) return;
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            void saveResultsAsBook(btn);
        });
    }

    function setSaveStatus(btn: HTMLButtonElement, text: string): void {
        const status = btn.parentElement?.querySelector('.search-results-save-status');
        if (status) status.textContent = text;
    }

    /**
     * Save what the dropdown shows as a private book on the user's "Search
     * results" shelf, then open it in the reader. Anonymous → login prompt
     * (a saved copy needs an account to live on).
     */
    async function saveResultsAsBook(btn: HTMLButtonElement): Promise<void> {
        if (saving || !lastRendered) return;
        const snapshot = lastRendered;
        const refs = buildSaveRefs(snapshot.results, snapshot.mode);
        if (refs.length === 0) return;

        const { isLoggedIn } = await import('../utilities/auth/index');
        if (!(await isLoggedIn())) {
            const { promptLogin } = await import('../utilities/auth/promptLogin');
            await promptLogin();
            return;
        }

        saving = true;
        btn.disabled = true;
        btn.classList.add('saving');
        setSaveStatus(btn, 'Saving…');
        try {
            const response = await fetch('/api/search-results/book', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as any)?.content,
                },
                credentials: 'include',
                body: JSON.stringify({
                    query: snapshot.query,
                    mode: snapshot.mode,
                    scope: config.saveScope?.(contextId) || { kind: 'all' },
                    refs,
                }),
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || !data?.success || typeof data.book !== 'string') {
                throw new Error(data?.message || `Save failed: ${response.status}`);
            }
            verbose.content(`Saved search results as ${data.book}`, config.logSource);
            hideResults();
            try {
                await navigateByStructure({ toBook: data.book, targetUrl: `/${data.book}`, targetStructure: 'reader', hash: '' });
            } catch (navError) {
                log.error('Saved results: SPA nav failed — falling back to reload', config.logSource, navError);
                window.location.href = `/${encodeURIComponent(data.book)}`;
            }
        } catch (error) {
            log.error('Save search results failed', config.logSource, error);
            if (btn.isConnected) setSaveStatus(btn, 'Couldn’t save — try again');
        } finally {
            saving = false;
            if (btn.isConnected) {
                btn.disabled = false;
                btn.classList.remove('saving');
            }
        }
    }

    function showLoading() {
        if (!resultsContainer) return;
        // Semantic gets its own copy: the query-embedding round-trip adds
        // ~100-300ms on cache miss, so set the expectation.
        const text = searchMode === 'semantic' ? 'Searching by meaning...' : 'Searching...';
        resultsContainer.innerHTML = `<div class="search-loading">${text}</div>`;
        resultsContainer.classList.remove('hidden');
        resultsContainer.classList.add('visible');
    }

    function showNoResults() {
        if (!resultsContainer) return;
        // Semantic "no results" usually means nothing cleared the similarity
        // cutoff — distinguish that from a keyword miss.
        const message = searchMode === 'semantic'
            ? 'No sufficiently similar passages found'
            : config.noResultsMessage(searchMode, readSubScope());
        resultsContainer.innerHTML = semanticNoticeHtml(searchMode)
            + `<div class="search-no-results">${escapeHtml(message)}</div>`;
        resultsContainer.classList.remove('hidden');
        resultsContainer.classList.add('visible');
        bindSemanticNoticeAction();
    }

    function showError(message: string) {
        if (!resultsContainer) return;
        resultsContainer.innerHTML = `<div class="search-error">${escapeHtml(message)}</div>`;
        resultsContainer.classList.remove('hidden');
        resultsContainer.classList.add('visible');
    }

    function hideResults() {
        lastRendered = null;
        if (!resultsContainer) return;
        resultsContainer.classList.remove('visible');
        resultsContainer.classList.add('hidden');
        resultsContainer.innerHTML = '';
    }

    /** Apply saved mode + query onto the DOM (init AND bfcache pageshow). */
    function restorePersistedState() {
        applyMode(readStoredMode());
        if (searchInput) {
            searchInput.value = localStorage.getItem(config.storage.queryKey(contextId)) || '';
            autosize();
        }
    }

    function init() {
        const container = document.getElementById(config.ids.container);
        searchInput = document.getElementById(config.ids.input) as HTMLTextAreaElement | null;
        fulltextToggle = document.getElementById(config.ids.fulltextToggle) as HTMLInputElement | null;
        semanticToggle = document.getElementById(config.ids.semanticToggle) as HTMLInputElement | null;
        brainButton = hasArchivist()
            ? document.getElementById(config.ids.brainButton as string) as HTMLButtonElement | null
            : null;
        askButton = hasArchivist() && config.ids.askButton
            ? document.getElementById(config.ids.askButton) as HTMLButtonElement | null
            : null;
        resultsContainer = document.getElementById(config.ids.results);

        if (!container || !searchInput || !resultsContainer) {
            verbose.init('Search elements not found, skipping initialization', config.logSource);
            return;
        }

        if (config.context) {
            contextId = container.dataset[config.context.datasetKey] || '';
            if (!contextId) {
                // e.g. journal not harvested yet — leave the box inert but
                // honest about it.
                searchInput.disabled = true;
                searchInput.placeholder = config.context.missingPlaceholder;
                if (fulltextToggle) fulltextToggle.disabled = true;
                if (semanticToggle) semanticToggle.disabled = true;
                if (brainButton) brainButton.disabled = true;
                return;
            }
        }

        if (config.subScope) {
            lastSubScopeId = readSubScope()?.id ?? '';
            // Observe the DOM instead of subscribing to the several modules
            // that mutate it (tab activate/close, feed restore, hero close,
            // the archivist takeover) — one seam no future caller can forget
            // to notify. The callback exits on a string compare, so churn is
            // cheap; targets that never appear are simply skipped.
            const observer = new MutationObserver(handleSubScopeChange);
            let watching = false;
            for (const { selector, options } of config.subScope.watch) {
                const target = document.querySelector(selector);
                if (!target) continue;
                observer.observe(target, options);
                watching = true;
            }
            if (watching) subScopeObserver = observer;
        }

        restorePersistedState();

        searchInput.addEventListener('input', handleSearchInput);
        searchInput.addEventListener('keydown', handleKeyDown);
        searchInput.addEventListener('focus', handleFocus);
        if (fulltextToggle) fulltextToggle.addEventListener('change', handleFulltextToggleChange);
        if (semanticToggle) semanticToggle.addEventListener('change', handleSemanticToggleChange);
        if (brainButton) brainButton.addEventListener('click', handleBrainClick);
        if (askButton) askButton.addEventListener('click', handleAskClick);

        outsideClickHandler = (e: MouseEvent) => {
            const area = document.getElementById(config.ids.container);
            if (area && !area.contains(e.target as Node)) hideResults();
        };
        document.addEventListener('click', outsideClickHandler);

        // Safari bfcache: Back resumes the frozen page — NO init re-runs, the
        // stale results dropdown is still open, and Safari clears
        // autocomplete="off" inputs on restore (possibly AFTER pageshow, so
        // re-apply again a beat later). Empty the dropdown so a focus can't
        // resurrect stale results.
        pageshowHandler = (e: PageTransitionEvent) => {
            if (!e.persisted || !searchInput) return;
            if (resultsContainer) resultsContainer.innerHTML = '';
            hideResults();
            restorePersistedState();
            setTimeout(restorePersistedState, 150);
        };
        window.addEventListener('pageshow', pageshowHandler);

        // The archivist panel re-syncs the persisted mode after restoring an
        // answer (per-entry truth beats the global preference) — re-apply
        // without firing anything.
        modeRefreshHandler = () => applyMode(readStoredMode());
        window.addEventListener('hyperlit:refresh-search-mode', modeRefreshHandler);

        verbose.init('Search box initialized', config.logSource);
    }

    function destroy() {
        if (searchInput) {
            searchInput.removeEventListener('input', handleSearchInput);
            searchInput.removeEventListener('keydown', handleKeyDown);
            searchInput.removeEventListener('focus', handleFocus);
        }
        if (fulltextToggle) fulltextToggle.removeEventListener('change', handleFulltextToggleChange);
        if (semanticToggle) semanticToggle.removeEventListener('change', handleSemanticToggleChange);
        if (brainButton) brainButton.removeEventListener('click', handleBrainClick);
        if (askButton) askButton.removeEventListener('click', handleAskClick);
        if (outsideClickHandler) {
            document.removeEventListener('click', outsideClickHandler);
            outsideClickHandler = null;
        }
        if (pageshowHandler) {
            window.removeEventListener('pageshow', pageshowHandler);
            pageshowHandler = null;
        }
        if (modeRefreshHandler) {
            window.removeEventListener('hyperlit:refresh-search-mode', modeRefreshHandler);
            modeRefreshHandler = null;
        }
        if (subScopeObserver) {
            subScopeObserver.disconnect();
            subScopeObserver = null;
        }
        if (debounceTimer) clearTimeout(debounceTimer);
        if (abortController) abortController.abort();

        searchInput = null;
        fulltextToggle = null;
        semanticToggle = null;
        brainButton = null;
        askButton = null;
        resultsContainer = null;
        searchMode = 'library';
        lastNonArchivistMode = 'library';
        currentSearchQuery = '';
        contextId = '';
        lastSubScopeId = '';
        lastRendered = null;
        saving = false;

        verbose.init('Search box destroyed', config.logSource);
    }

    return { init, destroy };
}
