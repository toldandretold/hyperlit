/**
 * caretVisibility — the ONE "keep the caret visible" rule.
 *
 * The user's rule: if the caret is visible, NOTHING moves; otherwise scroll the reader wrapper by
 * the overshoot only. These tests pin the band (clip insets, edit toolbar, visual viewport /
 * keyboard), the no-op when visible, and the empty-caret case that used to scroll by a whole
 * chunk's height (parent-rect fallback).
 *
 * happy-dom has no layout, so rects are stubbed per element.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import {
    overshoot,
    getVisibleBand,
    getCaretSpan,
    ensureCaretVisible,
    CARET_MARGIN,
} from '../../../resources/js/scrolling/caretVisibility';

function rect(top, bottom, left = 0, right = 300) {
    return { top, bottom, left, right, width: right - left, height: bottom - top, x: left, y: top, toJSON() {} };
}

function stubRect(el, r) {
    el.getBoundingClientRect = () => r;
}

let originalVV;

function setVisualViewport(offsetTop, height) {
    Object.defineProperty(window, 'visualViewport', {
        configurable: true,
        value: { offsetTop, height, addEventListener() {}, removeEventListener() {} },
    });
}

function buildReader() {
    document.body.innerHTML = `
        <div class="reader-content-wrapper">
            <main class="main-content" contenteditable="true">
                <div class="chunk"><p id="p1">Hello world</p><p id="empty"><br></p></div>
            </main>
        </div>
        <div id="edit-toolbar"></div>
    `;
    const wrapper = document.querySelector('.reader-content-wrapper');
    wrapper.scrollBy = vi.fn();
    stubRect(wrapper, rect(0, 800));
    return wrapper;
}

beforeEach(() => {
    originalVV = Object.getOwnPropertyDescriptor(window, 'visualViewport');
    setVisualViewport(0, 800);
});

afterEach(() => {
    if (originalVV) Object.defineProperty(window, 'visualViewport', originalVV);
    else delete window.visualViewport;
    document.body.innerHTML = '';
});

describe('overshoot (pure)', () => {
    const band = { top: 15, bottom: 700 };

    it('a visible caret never moves the page — anywhere in the band, including the old 192px zone', () => {
        expect(overshoot({ top: 20, bottom: 40 }, band)).toBe(0);
        expect(overshoot({ top: 100, bottom: 120 }, band)).toBe(0);
        expect(overshoot({ top: 670, bottom: 699 }, band)).toBe(0);
    });

    it('a caret below the band scrolls down by exactly the overshoot (+ margin)', () => {
        expect(overshoot({ top: 710, bottom: 730 }, band)).toBe(730 - (700 - CARET_MARGIN));
    });

    it('a caret above the band scrolls up', () => {
        expect(overshoot({ top: 0, bottom: 20 }, band)).toBe(0 - (15 + CARET_MARGIN));
    });

    it('a span taller than the band only moves when none of it is visible', () => {
        expect(overshoot({ top: -500, bottom: 2000 }, band)).toBe(0);
        expect(overshoot({ top: 900, bottom: 3000 }, band)).toBe(900 - (15 + CARET_MARGIN));
    });
});

describe('getVisibleBand', () => {
    it('is the wrapper minus its clip insets when no toolbar is showing', () => {
        const wrapper = buildReader();
        expect(getVisibleBand(wrapper)).toEqual({ top: 15, bottom: 760 });
    });

    it('stops at the edit toolbar top when the toolbar is visible (phone: pinned on the keyboard)', () => {
        const wrapper = buildReader();
        const toolbar = document.getElementById('edit-toolbar');
        toolbar.classList.add('visible');
        stubRect(toolbar, rect(600, 667, 0, 400));
        expect(getVisibleBand(wrapper).bottom).toBe(600);
    });

    it('ignores a toolbar tapped away (perimeter-hidden)', () => {
        const wrapper = buildReader();
        const toolbar = document.getElementById('edit-toolbar');
        toolbar.classList.add('visible', 'perimeter-hidden');
        stubRect(toolbar, rect(600, 667, 0, 400));
        expect(getVisibleBand(wrapper).bottom).toBe(760);
    });

    it('never extends below the visual viewport (the keyboard edge), even if the wrapper does', () => {
        const wrapper = buildReader(); // wrapper reaches 800 (100vh, before KeyboardManager re-pins it)
        setVisualViewport(0, 450);     // keyboard covers everything below 450
        expect(getVisibleBand(wrapper).bottom).toBe(450);
    });
});

describe('getCaretSpan — empty caret rects', () => {
    it('resolves an empty caret to ONE line of the element at the caret, never a whole chunk', () => {
        const wrapper = buildReader();
        const chunk = wrapper.querySelector('.chunk');
        const empty = document.getElementById('empty');
        stubRect(chunk, rect(0, 5000));   // a chunk is thousands of px tall
        stubRect(empty, rect(300, 330));
        const range = document.createRange();
        range.setStart(chunk, 1);          // caret container = the chunk, pointing at <p id="empty">
        range.collapse(true);
        range.getClientRects = () => [];
        range.getBoundingClientRect = () => rect(0, 0, 0, 0);
        const span = getCaretSpan(range);
        expect(span.top).toBe(300);
        expect(span.bottom).toBeLessThanOrEqual(330);
    });
});

describe('ensureCaretVisible', () => {
    function placeCaret(caretRect) {
        const p = document.getElementById('p1');
        const range = document.createRange();
        range.setStart(p.firstChild, 3);
        range.collapse(true);
        range.getClientRects = () => [caretRect];
        range.getBoundingClientRect = () => caretRect;
        const sel = document.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        // happy-dom may clone the range on addRange; make the stub stick.
        const orig = sel.getRangeAt.bind(sel);
        sel.getRangeAt = (i) => {
            const r = orig(i);
            r.getClientRects = () => [caretRect];
            r.getBoundingClientRect = () => caretRect;
            return r;
        };
    }

    it('does nothing when the caret is visible (desktop: typing near the top must not jump)', () => {
        const wrapper = buildReader();
        placeCaret(rect(100, 120));
        expect(ensureCaretVisible()).toBe(0);
        expect(wrapper.scrollBy).not.toHaveBeenCalled();
    });

    it('scrolls the caret up from behind the toolbar on a phone', () => {
        const wrapper = buildReader();
        setVisualViewport(0, 667);
        const toolbar = document.getElementById('edit-toolbar');
        toolbar.classList.add('visible');
        stubRect(toolbar, rect(600, 667, 0, 400));
        placeCaret(rect(610, 630)); // visible on the page but UNDER the toolbar
        const delta = ensureCaretVisible();
        expect(delta).toBe(630 - (600 - CARET_MARGIN));
        expect(wrapper.scrollBy).toHaveBeenCalledWith({ top: delta, behavior: 'auto' });
    });

    it('ignores a caret outside the reader wrapper (sub-book panels scroll themselves)', () => {
        buildReader();
        const outside = document.createElement('div');
        outside.contentEditable = 'true';
        outside.textContent = 'panel';
        document.body.appendChild(outside);
        const sel = document.getSelection();
        const range = document.createRange();
        range.setStart(outside.firstChild, 1);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
        expect(ensureCaretVisible()).toBe(0);
    });
});

describe('KeyboardManager — follows the caret while the keyboard is up', () => {
    let KeyboardManager;
    let km;

    beforeEach(async () => {
        vi.resetModules();
        // init() is touch-gated (virtual keyboard only).
        Object.defineProperty(navigator, 'maxTouchPoints', { value: 1, writable: true, configurable: true });
        vi.stubGlobal('requestAnimationFrame', (fn) => { fn(); return 1; });
        vi.stubGlobal('cancelAnimationFrame', () => {});
        ({ KeyboardManager } = await import('../../../resources/js/components/utilities/keyboardManager'));
    });

    afterEach(() => {
        km?.destroy();
        km = null;
        vi.unstubAllGlobals();
        Object.defineProperty(navigator, 'maxTouchPoints', { value: 0, writable: true, configurable: true });
    });

    function caretUnderToolbar() {
        const wrapper = buildReader();
        setVisualViewport(0, 667);
        const toolbar = document.getElementById('edit-toolbar');
        toolbar.classList.add('visible');
        stubRect(toolbar, rect(600, 667, 0, 400));
        const p = document.getElementById('p1');
        const caretRect = rect(640, 660);
        const range = document.createRange();
        range.setStart(p.firstChild, 3);
        range.collapse(true);
        const sel = document.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        const orig = sel.getRangeAt.bind(sel);
        sel.getRangeAt = (i) => {
            const r = orig(i);
            r.getClientRects = () => [caretRect];
            r.getBoundingClientRect = () => caretRect;
            return r;
        };
        return { wrapper, main: document.querySelector('.main-content') };
    }

    it('an input event with the keyboard open scrolls the caret out from under the toolbar', () => {
        const { wrapper, main } = caretUnderToolbar();
        km = new KeyboardManager();
        km.isKeyboardOpen = true;
        Object.defineProperty(main, 'isContentEditable', { value: true, configurable: true });
        main.dispatchEvent(new Event('input', { bubbles: true }));
        expect(wrapper.scrollBy).toHaveBeenCalledTimes(1);
        expect(wrapper.scrollBy.mock.calls[0][0].top).toBe(660 - (600 - CARET_MARGIN));
    });

    it('does nothing while the keyboard is closed (desktop / phone at rest: native reveal only)', () => {
        const { wrapper, main } = caretUnderToolbar();
        km = new KeyboardManager();
        km.isKeyboardOpen = false;
        Object.defineProperty(main, 'isContentEditable', { value: true, configurable: true });
        main.dispatchEvent(new Event('input', { bubbles: true }));
        expect(wrapper.scrollBy).not.toHaveBeenCalled();
    });
});
