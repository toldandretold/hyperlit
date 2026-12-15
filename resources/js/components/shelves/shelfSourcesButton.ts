/**
 * "Include shelves" — the shelf header button that lets an owner pull whole
 * other shelves into this one (docs/shelf-sources.md): an author page, the
 * marxists.org archive, a friend's public shelf. Their public books join and
 * stay in step; books added by hand are never touched.
 *
 * Inline row under the title, like the archive picker (shelfArchiveButton):
 * no modal, so no focus trap or overlay entry. Escape and Close collapse it.
 */

import { log } from '../../utilities/logger';

// Three stacked shelves.
export const SOURCES_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true">'
    + '<path d="M3 5h18M3 12h18M3 19h18M7 5v14M17 5v14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>'
    + '</svg>';

export interface IncludedShelf {
    id: string;
    name: string;
    url: string | null;
    books: number;
}

interface SourcesResponse {
    sources?: IncludedShelf[];
    added?: number;
    removed?: number;
    error?: string;
}

export interface ShelfSourcesButton {
    el: HTMLButtonElement;
    destroy(): void;
}

function getXsrf(): string {
    return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '');
}

async function call(method: string, url: string, body?: unknown): Promise<SourcesResponse> {
    const resp = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': getXsrf() },
        credentials: 'include',
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    let data: SourcesResponse = {};
    try {
        data = await resp.json() as SourcesResponse;
    } catch {
        data = {};
    }
    if (!resp.ok && !data.error) data.error = `Request failed (${resp.status})`;
    return data;
}

/**
 * Build the button. `mountRow` places the inline row (under the title row);
 * `onChanged` re-renders the shelf's books after an include or exclude.
 */
export function createShelfSourcesButton(opts: {
    shelfId: string;
    mountRow: (row: HTMLElement) => void;
    onChanged: () => void;
}): ShelfSourcesButton {
    const { shelfId, mountRow, onChanged } = opts;
    const base = `/api/shelves/${shelfId}/sources`;
    let row: HTMLElement | null = null;
    let busy = false;

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'shelf-header-sources-btn';
    btn.title = 'Include other shelves';
    btn.setAttribute('aria-label', 'Include other shelves');
    btn.setAttribute('aria-expanded', 'false');
    btn.innerHTML = SOURCES_SVG;

    function close(): void {
        row?.remove();
        row = null;
        btn.setAttribute('aria-expanded', 'false');
    }

    function onKey(e: KeyboardEvent): void {
        if (e.key === 'Escape') {
            e.stopPropagation();
            close();
            btn.focus();
        }
    }

    function renderList(list: HTMLUListElement, sources: IncludedShelf[], status: HTMLElement): void {
        list.replaceChildren();
        if (sources.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'shelf-sources-empty';
            empty.textContent = 'No shelves included yet.';
            list.appendChild(empty);
            return;
        }
        for (const src of sources) {
            const li = document.createElement('li');
            const name = document.createElement(src.url ? 'a' : 'span');
            name.textContent = src.name;
            if (src.url && name instanceof HTMLAnchorElement) name.href = src.url;
            const count = document.createElement('span');
            count.className = 'shelf-sources-count';
            count.textContent = ` · ${src.books} book${src.books === 1 ? '' : 's'}`;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'shelf-sources-remove';
            remove.textContent = 'Remove';
            remove.setAttribute('aria-label', `Stop including ${src.name}`);
            remove.addEventListener('click', async () => {
                if (busy) return;
                busy = true;
                remove.disabled = true;
                const data = await call('DELETE', `${base}/${src.id}`);
                busy = false;
                if (data.error) {
                    remove.disabled = false;
                    setStatus(status, data.error, 'bad');
                    return;
                }
                renderList(list, data.sources ?? [], status);
                setStatus(status, `${data.removed ?? 0} book(s) left this shelf.`, 'ok');
                onChanged();
            });
            li.append(name, count, remove);
            list.appendChild(li);
        }
    }

    function setStatus(el: HTMLElement, text: string, state: 'ok' | 'bad' | ''): void {
        el.textContent = text;
        el.dataset.state = state;
    }

    async function open(): Promise<void> {
        close();
        const el = document.createElement('div');
        el.className = 'shelf-header-sources-row';
        el.setAttribute('role', 'group');
        el.setAttribute('aria-label', 'Shelves included in this one');
        el.addEventListener('keydown', onKey);

        const list = document.createElement('ul');
        list.className = 'shelf-sources-list';

        const form = document.createElement('form');
        form.className = 'shelf-sources-form';
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'shelf-sources-input';
        input.placeholder = 'Paste a shelf or /a/ page address';
        input.setAttribute('aria-label', 'Shelf or /a/ page address to include');
        const add = document.createElement('button');
        add.type = 'submit';
        add.className = 'shelf-sources-add';
        add.textContent = 'Include';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'shelf-sources-close';
        cancel.textContent = 'Close';
        cancel.addEventListener('click', () => { close(); btn.focus(); });
        form.append(input, add, cancel);

        const status = document.createElement('p');
        status.className = 'shelf-sources-status';
        status.setAttribute('role', 'status');

        const note = document.createElement('p');
        note.className = 'shelf-sources-note';
        note.textContent = 'An included shelf’s public books join this one and follow it as it changes. Books you add by hand stay put.';

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const source = input.value.trim();
            if (!source || busy) return;
            busy = true;
            add.disabled = true;
            setStatus(status, 'Including…', '');
            const data = await call('POST', base, { source });
            busy = false;
            add.disabled = false;
            if (data.error) {
                setStatus(status, data.error, 'bad');
                return;
            }
            input.value = '';
            renderList(list, data.sources ?? [], status);
            setStatus(status, `${data.added ?? 0} book(s) added.`, 'ok');
            onChanged();
        });

        el.append(list, form, status, note);
        row = el;
        mountRow(el);
        btn.setAttribute('aria-expanded', 'true');
        input.focus();

        const data = await call('GET', base);
        if (row !== el) return;   // closed while loading
        if (data.error) {
            setStatus(status, data.error, 'bad');
            return;
        }
        renderList(list, data.sources ?? [], status);
    }

    btn.addEventListener('click', () => {
        if (row) {
            close();
            return;
        }
        open().catch((err) => log.error('shelf sources panel failed', 'shelfSourcesButton', err));
    });

    return {
        el: btn,
        destroy(): void {
            close();
        },
    };
}
