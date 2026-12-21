/**
 * selectionAutoScroll — the drag-select scroll-padding-top override.
 *
 * `.reader-content-wrapper` carries `scroll-padding-top: 192px` (fragment-nav alignment).
 * The browser honours it for every native scroll-into-view, so drag-select's native auto-scroll
 * races up; the component zeroes the padding while a drag is live.
 *
 * TYPING used to be a second, keydown-armed source here. It missed every input with no keydown
 * (paste, IME, dictation, toolbar .focus()) and the page still jumped, so edit mode is now a CSS
 * STATE rule in layout.css — pinned below by a source check, since happy-dom has no layout.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    initSelectionAutoScroll,
    destroySelectionAutoScroll,
    isSelectionDragActive,
} from '../../../resources/js/scrolling/selectionAutoScroll';

function buildDom() {
    document.body.innerHTML = `
        <div class="reader-content-wrapper">
            <div class="main-content">
                <p id="editable-node">Some text</p>
                <p id="readonly-node">Other text</p>
            </div>
        </div>
    `;
    const editable = document.getElementById('editable-node');
    // happy-dom reflects the attribute into isContentEditable; make it explicit either way.
    editable.setAttribute('contenteditable', 'true');
    if (!editable.isContentEditable) {
        Object.defineProperty(editable, 'isContentEditable', { value: true, configurable: true });
    }
    return {
        wrapper: document.querySelector('.reader-content-wrapper'),
        editable,
        readonly: document.getElementById('readonly-node'),
    };
}

function keydownOn(el, key = 'a') {
    el.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
}

function pointerDownOn(el) {
    el.dispatchEvent(new PointerEvent('pointerdown', { button: 0, bubbles: true }));
}

function pointerUp() {
    document.dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
}

let dom;

beforeEach(() => {
    vi.useFakeTimers();
    dom = buildDom();
    initSelectionAutoScroll();
});

afterEach(() => {
    destroySelectionAutoScroll();
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('typing is not a JS concern any more', () => {
    it('keydown in a contentEditable does NOT write an inline override (the CSS state rule owns edit mode)', () => {
        keydownOn(dom.editable);
        expect(dom.wrapper.style.scrollPaddingTop).toBe('');
        expect(isSelectionDragActive()).toBe(false);
    });

    it('layout.css keeps the edit-mode scroll-padding rule (top = clip inset, bottom clears the toolbar)', () => {
        const css = readFileSync(resolve(__dirname, '../../../resources/css/base/layout.css'), 'utf8');
        const m = css.match(/\.reader-content-wrapper:has\(\.main-content\[contenteditable="true"\]\)\s*\{([^}]*)\}/);
        expect(m, 'edit-mode scroll-padding rule missing from layout.css').not.toBeNull();
        expect(m[1]).toMatch(/scroll-padding-top:\s*15px/);
        expect(m[1]).toMatch(/scroll-padding-bottom:[^;]*--edit-toolbar-height/);
    });
});

describe('lifecycle', () => {
    it('drag override still works and reports via isSelectionDragActive()', () => {
        pointerDownOn(dom.editable);
        expect(dom.wrapper.style.scrollPaddingTop).toBe('0px');
        expect(isSelectionDragActive()).toBe(true);

        pointerUp();
        expect(dom.wrapper.style.scrollPaddingTop).toBe('');
        expect(isSelectionDragActive()).toBe(false);
    });

    it('window blur clears a live drag (lost pointerup)', () => {
        pointerDownOn(dom.editable);
        window.dispatchEvent(new Event('blur'));
        expect(dom.wrapper.style.scrollPaddingTop).toBe('');
        expect(isSelectionDragActive()).toBe(false);
    });

    it('init re-entry clears a stale drag override (SPA nav)', () => {
        pointerDownOn(dom.editable);
        expect(dom.wrapper.style.scrollPaddingTop).toBe('0px');

        initSelectionAutoScroll(); // reader re-entry
        expect(dom.wrapper.style.scrollPaddingTop).toBe('');
    });
});
