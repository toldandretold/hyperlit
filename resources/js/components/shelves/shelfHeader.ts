/**
 * Shelf Header Component
 * Shows title, visibility icon, share button, and sort dropdown
 * for both system shelves (Public/Private) and custom shelves.
 */

import { fixHeaderSpacing, transitionToBookContent } from '../homepage/homepageDisplayUnit';
import { drainResponse } from '../../utilities/drainResponse';
import { log } from '../../utilities/logger';
import { HEART_SVG, wireShelfLikeButton } from './shelfLike';
import { createShelfArchiveButton, type ShelfArchiveButton } from './shelfArchiveButton';
import { createShelfSourcesButton, type ShelfSourcesButton } from './shelfSourcesButton';
import DOMPurify from 'dompurify';

let currentHeader: any = null;
let titleDebounceTimer: ReturnType<typeof setTimeout> | null = null;
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null;
let isFullTextMode = false;
let abortController: AbortController | null = null;
let currentIsOwner = true;
let currentShelfId: any = null;
let currentIsSystemShelf = true;
let currentUsername: any = null;
// Set while the (body-mounted) library filter menu machinery exists, so header
// teardown can close it and drop its document-level listeners.
let closeFilterDropdown: (() => void) | null = null;

const LOCK_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1s3.1 1.39 3.1 3.1v2z"/></svg>';
const GLOBE_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 17.93c-3.95-.49-7-3.85-7-7.93 0-.62.08-1.21.21-1.79L9 15v1c0 1.1.9 2 2 2v1.93zm6.9-2.54c-.26-.81-1-1.39-1.9-1.39h-1v-3c0-.55-.45-1-1-1H8v-2h2c.55 0 1-.45 1-1V7h2c1.1 0 2-.9 2-2v-.41c2.93 1.19 5 4.06 5 7.41 0 2.08-.8 3.97-2.1 5.39z"/></svg>';
const COPY_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>';
const DELETE_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>';

// The library filter menu lives on <body> (see openDropdown) — id'd so header
// teardown can reap an orphan it no longer contains.
const FILTER_DROPDOWN_ID = 'library-filter-dropdown';

function getXsrf() {
    return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '');
}

/**
 * Keep the Library pill's data-content in step with the feed a sort change
 * just loaded — without this the NEXT pill click snapped back to the recent
 * snapshot while the dropdown still named the chosen sort.
 */
function updateLibraryPillContent(bookId: string): void {
    const pill = document.querySelector('.arranger-button.active[data-filter="library"]') as HTMLElement | null;
    if (pill) pill.dataset.content = bookId;
}

/**
 * Render the OWNER's Library in a non-recent sort and return the synthetic
 * book id ({u}_{vis}_{sort}), honouring the saved All/Public/Private filter.
 * The one implementation behind both the sort dropdown and the Library
 * boot/click paths in homepageDisplayUnit — before this, the saved sort was
 * applied to the dropdown LABEL only while the content silently loaded the
 * recent snapshot, which is how "Library is missing books that author a-z
 * shows" presented (the recent snapshot was the stale one).
 * Returns null for 'recent' (the base books ARE the recent feeds) or on error.
 */
export async function renderLibrarySorted(sort: string): Promise<string | null> {
    if (!sort || sort === 'recent') return null;
    const visibility = localStorage.getItem('user_library_filter') || 'all';
    try {
        const resp = await fetch('/api/user-home/render', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
            credentials: 'include',
            body: JSON.stringify({ visibility, sort }),
        });
        const data = await resp.json();
        return data.bookId || null;
    } catch (err) {
        log.error('Failed to render sorted library', '/components/shelves/shelfHeader.ts', err as any);
        return null;
    }
}

/**
 * Show the shelf header. Removes any existing header first.
 * @param {Object} opts
 * @param {number|null} opts.shelfId - null for system shelves
 * @param {string} opts.shelfName
 * @param {string} opts.visibility - 'public' or 'private'
 * @param {string} opts.currentSort - 'recent', 'connected', 'lit', 'added'
 * @param {boolean} opts.isSystemShelf
 * @param {boolean} opts.isOwner
 * @param {string} opts.username
 * @param {string|null} opts.slug - URL slug for the shelf
 */
export function showShelfHeader(opts: any) {
    removeShelfHeader();

    const { shelfId, shelfName, currentSort, isSystemShelf, isOwner, username, slug } = opts;
    let visibility = opts.visibility;

    // Track ownership at module level for search/sort routing
    currentIsOwner = isOwner;
    currentShelfId = shelfId;
    currentIsSystemShelf = isSystemShelf;
    currentUsername = username;

    // Determine the API id param for shelf search
    // For owner on system shelf, use 'all' to search both public and private books
    let searchShelfId = isSystemShelf ? (isOwner ? 'all' : visibility) : shelfId;

    const header = document.createElement('div');
    header.id = 'shelf-header';
    header.className = 'shelf-header';
    // Which real shelf is on screen — the archive panel reads this at open
    // time to scope its admin Maintainer links (import / hypercite consoles)
    // to this shelf rather than the whole library. Not the Library/All views.
    if (shelfId && !isSystemShelf) {
        header.dataset.shelfId = String(shelfId);
    }
    // The owner's own ordinary shelf is a DROP TARGET: a file dropped on the
    // page while it's open imports straight onto it (fileDropTarget reads
    // these). Not system shelves (Library/All), and not the derived kinds —
    // Likes mirrors book_likes, licence-review is a server-kept worklist.
    if (isOwner && shelfId && !isSystemShelf && opts.kind === 'user') {
        header.dataset.dropShelfId = String(shelfId);
        header.dataset.dropShelfName = String(shelfName ?? '');
    }

    // --- Title row ---
    const titleRow = document.createElement('div');
    titleRow.className = 'shelf-header-title-row';

    const title = document.createElement('h2');
    title.className = 'shelf-header-title';

    // --- Library filter dropdown for owner on system shelf ---
    if (isSystemShelf && isOwner) {
        const filterLabels = { all: 'All', public: 'Public', private: 'Private' };
        const savedFilter = localStorage.getItem('user_library_filter') || 'all';
        let currentFilter = savedFilter;

        // Update visibility and searchShelfId from saved filter
        visibility = currentFilter;
        searchShelfId = currentFilter;

        title.textContent = filterLabels[currentFilter as keyof typeof filterLabels];
        title.classList.add('clickable');
        title.innerHTML = `${filterLabels[currentFilter as keyof typeof filterLabels]}<span class="filter-indicator">\u25BE</span>`;

        const titleWrapper = document.createElement('span');
        titleWrapper.style.display = 'inline-block';

        let dropdownOpen = false;
        let dropdown: any = null;
        let outsideHandler: ((e: Event) => void) | null = null;
        let scrollHandler: ((e?: Event) => void) | null = null;
        let rafId = 0;

        function closeDropdown() {
            if (dropdown) {
                dropdown.remove();
                dropdown = null;
            }
            if (outsideHandler) {
                document.removeEventListener('click', outsideHandler);
                outsideHandler = null;
            }
            if (scrollHandler) {
                document.removeEventListener('scroll', scrollHandler, true);
                window.removeEventListener('resize', scrollHandler);
                scrollHandler = null;
            }
            if (rafId) { cancelAnimationFrame(rafId); rafId = 0; }
            dropdownOpen = false;
        }

        function openDropdown() {
            if (dropdownOpen) { closeDropdown(); return; }

            dropdown = document.createElement('div');
            dropdown.id = FILTER_DROPDOWN_ID;
            dropdown.className = 'library-filter-dropdown';

            ['all', 'public', 'private'].forEach(filterValue => {
                const btn = document.createElement('button');
                btn.textContent = filterLabels[filterValue as keyof typeof filterLabels];
                if (filterValue === currentFilter) btn.classList.add('active');
                btn.addEventListener('click', async (e) => {
                    e.stopPropagation();
                    currentFilter = filterValue;

                    // Update title text
                    title.innerHTML = `${filterLabels[filterValue as keyof typeof filterLabels]}<span class="filter-indicator">\u25BE</span>`;

                    // Update visibility and searchShelfId for sort/search
                    visibility = filterValue;
                    searchShelfId = filterValue;

                    // Determine book to load
                    let bookId;
                    if (filterValue === 'all') {
                        bookId = (window as any).allBook;
                    } else if (filterValue === 'public') {
                        bookId = (window as any).userPageBook;
                    } else {
                        bookId = (window as any).userPageBook + 'Private';
                    }

                    // Save preference
                    localStorage.setItem('user_library_filter', filterValue);

                    closeDropdown();

                    // Load the book
                    if (bookId) {
                        await transitionToBookContent(bookId, true);
                    }
                });
                dropdown.appendChild(btn);
            });

            // Portal to <body>, NOT into #shelf-header: the header carries a
            // mask-image (homepage.css scroll fade) which both creates a
            // stacking context it can't escape — .main-content is masked too,
            // paints after it, and swallowed the menu — and clips painting to
            // the header's border box (mask-clip defaults to border-box), so
            // an in-header popup was invisible under the feed. Fixed-position
            // off the title's rect, same pattern as .shelf-picker-dropdown.
            document.body.appendChild(dropdown);
            positionDropdown();
            dropdownOpen = true;

            // Close on outside click
            outsideHandler = (e: Event) => {
                const target = e.target as Node | null;
                if (dropdown && !dropdown.contains(target) && !titleWrapper.contains(target)) {
                    closeDropdown();
                }
            };
            setTimeout(() => {
                if (outsideHandler) document.addEventListener('click', outsideHandler);
            }, 0);

            // The title is IN-FLOW in #shelf-header, so it really does scroll
            // with the feed: re-place the menu each frame so it stays glued to
            // it (rAF-coalesced — one measure+write per frame, not per event),
            // and only close once the title has actually left the viewport.
            // Ignore the menu's OWN scroll: capture phase sees it too, and
            // repositioning on it would fight the user's finger.
            scrollHandler = (e?: Event) => {
                if (e?.target instanceof Node && dropdown?.contains(e.target)) return;
                if (rafId) return;
                rafId = requestAnimationFrame(() => {
                    rafId = 0;
                    const rect = title.getBoundingClientRect();
                    if (rect.bottom < 0 || rect.top > window.innerHeight) closeDropdown();
                    else positionDropdown();
                });
            };
            document.addEventListener('scroll', scrollHandler, true);
            window.addEventListener('resize', scrollHandler);
        }

        function positionDropdown() {
            if (!dropdown) return;
            const rect = title.getBoundingClientRect();
            dropdown.style.top = `${Math.round(rect.bottom + 4)}px`;
            // Sized to the space actually below the title, so it can't run off
            // the bottom of the screen (it scrolls internally if it has to).
            dropdown.style.maxHeight = `${Math.max(120, Math.floor(window.innerHeight - rect.bottom - 16))}px`;
            const maxLeft = window.innerWidth - dropdown.offsetWidth - 8;
            dropdown.style.left = `${Math.max(8, Math.min(rect.left, maxLeft))}px`;
        }

        closeFilterDropdown = closeDropdown;

        title.addEventListener('click', (e) => {
            e.stopPropagation();
            openDropdown();
        });

        titleWrapper.appendChild(title);
        titleRow.appendChild(titleWrapper);
    } else {
        title.textContent = shelfName;

        const canEdit = !isSystemShelf && isOwner;
        title.contentEditable = canEdit ? 'true' : 'false';

        if (canEdit) {
            title.addEventListener('input', () => {
                clearTimeout(titleDebounceTimer as any);
                // Enforce max length
                if (title.textContent.length > 100) {
                    title.textContent = title.textContent.slice(0, 100);
                }
                titleDebounceTimer = setTimeout(() => {
                    const newName = title.textContent.trim();
                    if (!newName || !shelfId) return;
                    // Update the tab label
                    const tabName = document.querySelector(`.shelf-tab[data-shelf-id="${shelfId}"] .shelf-tab-name`);
                    if (tabName) tabName.textContent = newName;
                    // Save to API
                    fetch(`/api/shelves/${shelfId}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
                        credentials: 'include',
                        body: JSON.stringify({ name: newName }),
                    }).then(drainResponse).catch(() => { /* rename is best-effort */ });
                }, 1000);
            });
            // Prevent Enter from creating newlines
            title.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    title.blur();
                }
            });
        }
        titleRow.appendChild(title);
    }

    // --- Visibility icon (custom shelves only) ---
    let currentVisibility = visibility;
    let visIcon: any = null;
    let shareBtn: any = null;
    let likeBtn: HTMLButtonElement | null = null;
    let archiveBtn: ShelfArchiveButton | null = null;
    let sourcesBtn: ShelfSourcesButton | null = null;

    if (!isSystemShelf) {
        visIcon = document.createElement('span');
        visIcon.className = 'shelf-header-visibility-icon';
        visIcon.title = currentVisibility === 'public' ? 'Public' : 'Private';
        visIcon.innerHTML = currentVisibility === 'public' ? GLOBE_SVG : LOCK_SVG;

        if (isOwner) {
            visIcon.addEventListener('click', async () => {
                const newVis = currentVisibility === 'public' ? 'private' : 'public';

                const confirmed = await showVisibilityConfirm(title.textContent.trim(), newVis);
                if (!confirmed) return;

                try {
                    const resp = await fetch(`/api/shelves/${shelfId}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
                        credentials: 'include',
                        body: JSON.stringify({ visibility: newVis }),
                    });
                    const data = await resp.json().catch(() => ({})) as {
                        error?: string;
                        non_public_books?: { own: number; encrypted: number; others: number };
                        public_books?: { own: number; others: number };
                    };
                    if (!resp.ok) throw new Error(data.error || `Save failed (${resp.status})`);

                    currentVisibility = newVis;
                    visIcon.innerHTML = newVis === 'public' ? GLOBE_SVG : LOCK_SVG;
                    visIcon.title = newVis === 'public' ? 'Public' : 'Private';
                    // Show/hide share button
                    if (likeBtn) likeBtn.style.display = newVis === 'public' ? '' : 'none';
                    if (shareBtn) {
                        shareBtn.style.display = newVis === 'public' ? '' : 'none';
                    }
                    archiveBtn?.setVisibility(newVis);

                    // The owner's shelf list is read whenever this header is
                    // rebuilt (tab re-activation) — without this it reverts.
                    const listed = ((window as any).userShelves || []).find((s: any) => s.id == shelfId);
                    if (listed) listed.visibility = newVis;

                    // A public shelf shows visitors only its PUBLIC books. If
                    // some of the owner's aren't, ask once whether to publish
                    // them all; "no" leaves them on the shelf, padlocked.
                    // The mirror: a private shelf hides the list, not the
                    // books — ask once whether the owner's still-public ones
                    // should go private with it.
                    const { offerToPublishShelfBooks, offerToUnpublishShelfBooks, refreshShelfTab } = await import('./bookVisibility');
                    let changed = 0;
                    if (newVis === 'public' && data.non_public_books) {
                        changed = await offerToPublishShelfBooks(String(shelfId), data.non_public_books);
                    } else if (newVis === 'private' && data.public_books) {
                        changed = await offerToUnpublishShelfBooks(String(shelfId), data.public_books);
                    }
                    // The visibility change flushed this shelf's cached
                    // renders; re-render when cards changed, else just drop
                    // the tab's remembered (flushed) render.
                    await refreshShelfTab(String(shelfId), title.textContent.trim(), changed > 0);
                } catch (err) {
                    log.error('Failed to toggle shelf visibility', '/components/shelves/shelfHeader.ts', err as Error);
                    const { alertDialog } = await import('../dialog/dialog');
                    await alertDialog({
                        title: "Couldn't change the shelf's visibility",
                        message: err instanceof Error ? err.message : 'Try again.',
                    });
                }
            });
        }
        titleRow.appendChild(visIcon);
    }

    // --- Copy link button (public custom shelves) ---
    if (!isSystemShelf) {
        shareBtn = document.createElement('span');
        shareBtn.className = 'shelf-header-copy-btn';
        shareBtn.title = 'Copy shelf link';
        shareBtn.innerHTML = COPY_SVG;
        shareBtn.style.display = currentVisibility === 'public' ? '' : 'none';
        shareBtn.addEventListener('click', () => {
            const shelfSlug = slug || shelfId;
            const url = `${window.location.origin}/u/${encodeURIComponent(username)}/shelf/${encodeURIComponent(shelfSlug)}`;
            navigator.clipboard.writeText(url).then(() => {
                shareBtn.classList.add('copied');
                setTimeout(() => shareBtn.classList.remove('copied'), 1500);
            });
        });
        titleRow.appendChild(shareBtn);

        // --- Like (public custom shelves, every viewer) ---
        if (shelfId) {
            likeBtn = document.createElement('button');
            likeBtn.type = 'button';
            likeBtn.className = 'shelf-header-like-btn';
            likeBtn.innerHTML = HEART_SVG;
            likeBtn.style.display = currentVisibility === 'public' ? '' : 'none';
            wireShelfLikeButton(likeBtn, String(shelfId));
            titleRow.appendChild(likeBtn);
        }

        // --- View as archive (owner, public custom shelves) → /a/{slug} ---
        if (isOwner && shelfId && opts.kind !== 'licence_review') {
            archiveBtn = createShelfArchiveButton({
                shelfId: String(shelfId),
                visibility: currentVisibility,
                mountPicker: (row) => titleRow.after(row),
            });
            titleRow.appendChild(archiveBtn.el);
        }

        // --- Include other shelves (owner, ordinary custom shelves) — docs/shelf-sources.md ---
        if (isOwner && shelfId && opts.kind === 'user') {
            sourcesBtn = createShelfSourcesButton({
                shelfId: String(shelfId),
                mountRow: (row) => titleRow.after(row),
                // Re-render the shelf's books at the current sort.
                onChanged: () => header.querySelector('.shelf-sort-select')?.dispatchEvent(new Event('change')),
            });
            titleRow.appendChild(sourcesBtn.el);
        }

        // --- Delete button (owner only, custom shelves) ---
        if (isOwner) {
            const deleteBtn = document.createElement('span');
            deleteBtn.className = 'shelf-header-delete-btn';
            deleteBtn.title = 'Delete shelf';
            deleteBtn.innerHTML = DELETE_SVG;
            deleteBtn.addEventListener('click', async () => {
                const confirmed = await showDeleteConfirm(title.textContent.trim());
                if (!confirmed) return;

                try {
                    await drainResponse(await fetch(`/api/shelves/${shelfId}`, {
                        method: 'DELETE',
                        headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
                        credentials: 'include',
                    }));

                    // Invalidate shelf cache so picker refreshes
                    const { invalidateShelfCache, closeTab } = await import('./shelfTabs');
                    invalidateShelfCache();

                    // Close the tab
                    const tab = document.querySelector(`.shelf-tab[data-shelf-id="${shelfId}"]`);
                    if (tab) {
                        closeTab(tab);
                    }
                } catch (err) {
                    console.error('Failed to delete shelf:', err);
                }
            });
            titleRow.appendChild(deleteBtn);
        }
    }

    header.appendChild(titleRow);

    // (No shelf-header search bar: the hero search box atop the user page \u2014
    // components/userProfile/userSearch.ts, library-wide with Full text /
    // Semantic / Archivist \u2014 superseded the forked per-shelf input that
    // used to render here.)

    // --- Controls row (sort dropdown) ---
    const controls = document.createElement('div');
    controls.className = 'shelf-header-controls';

    const sortSelect = document.createElement('select');
    sortSelect.className = 'shelf-sort-select';
    sortSelect.setAttribute('aria-label', 'Sort books');

    const sortOptions = [
        { value: 'recent', label: 'Recently Added' },
        { value: 'title', label: 'Title (A\u2013Z)' },
        { value: 'author', label: 'Author (A\u2013Z)' },
        { value: 'connected', label: 'Most Connected' },
        { value: 'lit', label: 'Most Lit' },
    ];
    if (!isSystemShelf) {
        sortOptions.push({ value: 'added', label: 'Date Added' });
    }

    for (const opt of sortOptions) {
        const option = document.createElement('option');
        option.value = opt.value;
        option.textContent = opt.label;
        if (opt.value === currentSort) option.selected = true;
        sortSelect.appendChild(option);
    }

    sortSelect.addEventListener('change', async () => {
        const newSort = sortSelect.value;

        if (isSystemShelf && !isOwner) {
            // Visitor on system shelf: sort via public API
            try {
                const resp = await fetch(`/api/public/library/${encodeURIComponent(username)}/render?sort=${encodeURIComponent(newSort)}`);
                const data = await resp.json();
                if (data.bookId) {
                    await transitionToBookContent(data.bookId, true);
                    updateLibraryPillContent(data.bookId);
                }
            } catch (err) {
                console.error('Failed to sort system shelf:', err);
            }
        } else if (isSystemShelf) {
            // Owner on system shelf: render sorted via backend. The saved sort
            // is honoured on the next Library load (homepageDisplayUnit calls
            // renderLibrarySorted), so label and content stay in agreement.
            localStorage.setItem('user_shelf_sort_library', newSort);
            if (newSort === 'recent') {
                // The base books ARE the recent feeds — no render round trip.
                const bookId = visibility === 'all'
                    ? (window as any).allBook
                    : visibility === 'private'
                        ? (window as any).userPageBook + 'Private'
                        : (window as any).userPageBook;
                if (bookId) {
                    await transitionToBookContent(bookId, true);
                    updateLibraryPillContent(bookId);
                }
            } else {
                const bookId = await renderLibrarySorted(newSort);
                if (bookId) {
                    await transitionToBookContent(bookId, true);
                    updateLibraryPillContent(bookId);
                }
            }
        } else if (!isOwner) {
            // Visitor on custom shelf: re-render via public API
            try {
                const resp = await fetch(`/api/public/shelves/${encodeURIComponent(shelfId)}/render?sort=${encodeURIComponent(newSort)}`);
                const data = await resp.json();
                if (data.bookId) {
                    await transitionToBookContent(data.bookId, true);
                    // Update the tab's data attributes
                    const tab = document.querySelector(`.visitor-shelf-tab[data-shelf-id="${shelfId}"]`) as HTMLElement | null;
                    if (tab) {
                        tab.dataset.sort = newSort;
                        tab.dataset.content = data.bookId;
                    }
                }
            } catch (err) {
                console.error('Failed to sort public shelf:', err);
            }
        } else {
            // Custom shelf: update default_sort then re-render
            try {
                await drainResponse(await fetch(`/api/shelves/${shelfId}`, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
                    credentials: 'include',
                    body: JSON.stringify({ default_sort: newSort }),
                }));
                // Re-render the shelf by calling openShelf
                const { openShelf } = await import('./shelfTabs');
                // Update the tab's sort data attribute — the tab may be a
                // dynamic .shelf-tab OR a server-rendered .visitor-shelf-tab
                // (openShelf activates the pill when one exists), and a stale
                // sort/content on it would re-render the OLD sort.
                const tab = document.querySelector(
                    `.shelf-tab[data-shelf-id="${shelfId}"], .visitor-shelf-tab[data-shelf-id="${shelfId}"]`
                ) as HTMLElement | null;
                if (tab) {
                    tab.dataset.sort = newSort;
                    tab.dataset.content = ''; // Clear to force re-render
                }
                await openShelf(shelfId, title.textContent.trim(), newSort);
            } catch (err) {
                console.error('Failed to sort custom shelf:', err);
            }
        }
    });

    controls.appendChild(sortSelect);
    header.appendChild(controls);

    // --- Insert into DOM ---
    const fixedHeader = document.querySelector('.fixed-header');
    const mainContent = document.querySelector('.main-content');
    if (fixedHeader && mainContent) {
        fixedHeader.parentNode!.insertBefore(header, mainContent);
    } else if (fixedHeader) {
        fixedHeader.insertAdjacentElement('afterend', header);
    }

    currentHeader = header;
    fixHeaderSpacing();
}

/**
 * Perform full-text search scoped to a shelf via the API.
 */
async function performShelfSearch(query: any, searchShelfId: any) {
    if (abortController) abortController.abort();
    abortController = new AbortController();

    // Use public API for visitors on custom shelves or system shelves
    const usePublicSystemApi = !currentIsOwner && currentIsSystemShelf;
    const usePublicApi = !currentIsOwner && !currentIsSystemShelf && currentShelfId;
    const url = usePublicSystemApi
        ? `/api/public/library/${encodeURIComponent(currentUsername)}/search?q=${encodeURIComponent(query)}`
        : usePublicApi
            ? `/api/public/shelves/${encodeURIComponent(currentShelfId)}/search?q=${encodeURIComponent(query)}`
            : `/api/shelves/${encodeURIComponent(searchShelfId)}/search?q=${encodeURIComponent(query)}`;

    try {
        const response = await fetch(url, {
            method: 'GET',
            headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
            credentials: 'include',
            signal: abortController.signal,
        });

        if (!response.ok) throw new Error(`Search failed: ${response.status}`);

        const data = await response.json();

        if (!data.success || !data.results || data.results.length === 0) {
            showInlineStatus('No results found');
            return;
        }

        renderInlineResults(data.results, query);
    } catch (err: any) {
        if (err.name === 'AbortError') return;
        console.error('Shelf search error:', err);
        showInlineStatus('Search failed');
    }
}

/**
 * Hide all library cards and show a status message in main-content.
 */
function showInlineStatus(message: any) {
    const mainContent = document.querySelector('.main-content');
    if (!mainContent) return;

    // Hide all existing cards
    mainContent.querySelectorAll('[data-node-id]').forEach(card => {
        (card as HTMLElement).style.display = 'none';
    });

    // Remove existing results container
    const existing = mainContent.querySelector('.shelf-fts-results');
    if (existing) existing.remove();

    // Insert status
    const container = document.createElement('div');
    container.className = 'shelf-fts-results';
    container.innerHTML = `<p class="shelf-fts-status">${escapeHtml(message)}</p>`;
    mainContent.prepend(container);
}

/**
 * Render full-text search results inline in main-content.
 */
function renderInlineResults(results: any, query: any) {
    const mainContent = document.querySelector('.main-content');
    if (!mainContent) return;

    // Hide all existing cards
    mainContent.querySelectorAll('[data-node-id]').forEach(card => {
        (card as HTMLElement).style.display = 'none';
    });

    // Remove existing results container
    const existing = mainContent.querySelector('.shelf-fts-results');
    if (existing) existing.remove();

    // Build results container
    const container = document.createElement('div');
    container.className = 'shelf-fts-results';

    results.forEach((bookResult: any) => {
        const displayTitle = bookResult.title || 'Unreferenced';
        const displayAuthor = bookResult.author || 'Anon.';

        // Library card for the book (matches LibraryCardGenerator format)
        const card = document.createElement('p');
        card.className = 'libraryCard';
        card.innerHTML = `<strong>${escapeHtml(displayAuthor)}</strong> <em>${escapeHtml(displayTitle)}</em>. <a href="/${encodeURIComponent(bookResult.book)}"><span class="open-icon">\u2197</span></a>`;
        container.appendChild(card);

        // Snippet paragraphs (up to 3)
        bookResult.matches.slice(0, 3).forEach((match: any) => {
            const nodeAnchor = match.startLine ? `#${match.startLine}` : '';
            const snippet = document.createElement('p');
            snippet.className = 'shelf-fts-snippet';
            snippet.innerHTML = `<a href="/${encodeURIComponent(bookResult.book)}${nodeAnchor}" data-highlight-query="${escapeHtml(query)}" data-start-line="${match.startLine || ''}">${DOMPurify.sanitize(match.headline, { ALLOWED_TAGS: ['mark'] })}</a>`;
            container.appendChild(snippet);
        });
    });

    mainContent.prepend(container);

    // Store highlight query in sessionStorage on snippet click
    container.querySelectorAll('[data-highlight-query]').forEach(link => {
        link.addEventListener('click', () => {
            const q = (link as HTMLElement).dataset.highlightQuery;
            if (q) {
                sessionStorage.setItem('pendingHighlightQuery', q);
                const startLine = (link as HTMLElement).dataset.startLine;
                if (startLine) {
                    sessionStorage.setItem('pendingHighlightStartLine', startLine);
                }
            }
        });
    });
}

/**
 * Remove inline full-text results and restore all library cards.
 */
function clearInlineResults() {
    const mainContent = document.querySelector('.main-content');
    if (!mainContent) return;

    const container = mainContent.querySelector('.shelf-fts-results');
    if (container) container.remove();

    // Restore all hidden cards
    mainContent.querySelectorAll('[data-node-id]').forEach(card => {
        (card as HTMLElement).style.display = '';
    });
}

/**
 * Filter library cards in main-content by matching query against text content.
 */
function filterLibraryCards(query: any) {
    const mainContent = document.querySelector('.main-content');
    if (!mainContent) return;

    const cards = mainContent.querySelectorAll('[data-node-id]');
    const lowerQuery = query.toLowerCase();

    cards.forEach(card => {
        if (!lowerQuery) {
            (card as HTMLElement).style.display = '';
            return;
        }
        const text = card.textContent!.toLowerCase();
        (card as HTMLElement).style.display = text.includes(lowerQuery) ? '' : 'none';
    });
}

/**
 * Remove the shelf header from DOM and clean up.
 */
export function removeShelfHeader() {
    if (titleDebounceTimer) {
        clearTimeout(titleDebounceTimer);
        titleDebounceTimer = null;
    }
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
        searchDebounceTimer = null;
    }
    if (abortController) {
        abortController.abort();
        abortController = null;
    }
    isFullTextMode = false;
    clearInlineResults();
    filterLibraryCards('');
    const existing = document.getElementById('shelf-header');
    if (existing) {
        existing.remove();
    }
    // Body-mounted, so removing the header alone would leave it stranded (and
    // its document listeners live).
    if (closeFilterDropdown) {
        closeFilterDropdown();
        closeFilterDropdown = null;
    }
    document.getElementById(FILTER_DROPDOWN_ID)?.remove();
    currentHeader = null;
}

/**
 * Show a confirmation dialog before changing shelf visibility.
 * Returns a Promise that resolves to true (confirmed) or false (cancelled).
 * Uses the shared app dialog (focus-trapped, Escape=cancel, Enter=confirm).
 */
async function showVisibilityConfirm(shelfName: any, newVis: any) {
    const isGoingPublic = newVis === 'public';
    const { confirmDialog } = await import('../dialog/dialog');
    return confirmDialog({
        message: isGoingPublic
            ? `Make "${shelfName}" public? Anyone with the link will be able to see this shelf.`
            : `Make "${shelfName}" private? Only you will be able to see it.`,
        confirmLabel: isGoingPublic ? 'Make Public' : 'Make Private',
        danger: isGoingPublic,
    });
}

/**
 * Show a confirmation dialog before deleting a shelf.
 * Returns a Promise that resolves to true (confirmed) or false (cancelled).
 */
function showDeleteConfirm(shelfName: any) {
    return import('../dialog/dialog').then(({ confirmDialog }) => confirmDialog({
        message: `Delete "${shelfName}"? This will remove the shelf and unlink all books from it. The books themselves will not be deleted.`,
        confirmLabel: 'Delete',
        danger: true,
    }));
}

function escapeHtml(text: any) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}
