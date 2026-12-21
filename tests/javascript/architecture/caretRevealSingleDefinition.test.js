/**
 * Caret reveal is ONE function (review gate).
 *
 * "Keep the caret visible" lives in resources/js/scrolling/caretVisibility.ts: it measures the
 * reader's VISIBLE band (clip insets, edit toolbar, visual viewport / keyboard) and scrolls only
 * when the caret is outside it, by the overshoot. There used to be three copies with three wrong
 * bands — window-based (the wrapper is the scroller), toolbar-blind (caret under the toolbar on a
 * phone), and parent-rect fallbacks that scrolled by a whole chunk — so the page jumped on desktop
 * while typing with the caret plainly visible, and on a phone the caret slid behind the keyboard.
 *
 * This gate fails on:
 *   1. a new scrollIntoView / scrollBy / scrollTo / scrollTop write in divEditor/ or editToolbar/
 *      (call ensureCaretVisible / ensureElementVisible instead);
 *   2. a bare `.focus()` in those folders — focusing the editable WITHOUT `{ preventScroll: true }`
 *      runs the browser's own reveal, which is how toolbar buttons jumped the page.
 * The allowlist is the iOS toolbar-input scroll locks and the toolbar's own text inputs (they sit
 * in the fixed toolbar, not in the reader).
 */
import { describe, it, expect } from 'vitest';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';

const ROOT = resolve(__dirname, '../../..');
const FOLDERS = ['resources/js/divEditor', 'resources/js/editToolbar'];

/** `file:snippet` pairs that are allowed. Keep this short — every entry is reviewed debt. */
const ALLOW = new Set([
    // iOS: lock the WINDOW (not the reader) while a toolbar input owns the keyboard.
    'resources/js/editToolbar/linkMode.ts:window.scrollTo(',
    'resources/js/editToolbar/citationMode/index.ts:window.scrollTo(',
    // Focusing the toolbar's own text inputs (fixed in the toolbar, not in the reader).
    'resources/js/editToolbar/linkMode.ts:this.linkInput!.focus()',
    'resources/js/editToolbar/citationMode/index.ts:this.citationInput.focus()',
]);

function walk(dir) {
    const out = [];
    for (const name of readdirSync(dir)) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) out.push(...walk(p));
        else if (/\.(ts|js)$/.test(name)) out.push(p);
    }
    return out;
}

/** Strip comments (block + line) so prose about the old code never trips the gate. */
function stripComments(src) {
    return src
        .replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '))
        .replace(/(^|[^:'"`\\])\/\/[^\n]*/g, (m, pre) => pre + ' '.repeat(m.length - pre.length));
}

const PATTERNS = [
    { re: /[\w$.!\])]*\.scrollIntoView\(/g, what: 'scrollIntoView' },
    { re: /[\w$.!\])]*\.scrollBy\(/g, what: 'scrollBy' },
    { re: /[\w$.!\])]*\.scrollTo\(/g, what: 'scrollTo' },
    { re: /[\w$.!\])]*\.scrollTop\s*[+-]?=(?!=)/g, what: 'scrollTop write' },
    { re: /[\w$.!\])]*\.focus\(\s*\)/g, what: 'bare .focus()' },
];

describe('caret reveal is one function', () => {
    const offenders = [];
    for (const folder of FOLDERS) {
        for (const file of walk(join(ROOT, folder))) {
            const rel = relative(ROOT, file);
            const src = stripComments(readFileSync(file, 'utf8'));
            for (const { re, what } of PATTERNS) {
                for (const m of src.matchAll(re)) {
                    const key = `${rel}:${m[0]}`;
                    if (ALLOW.has(key)) continue;
                    const line = src.slice(0, m.index).split('\n').length;
                    offenders.push(`${rel}:${line}  ${what}  \`${m[0]}\``);
                }
            }
        }
    }

    it('no editor code scrolls or focuses-with-reveal outside scrolling/caretVisibility.ts', () => {
        expect(
            offenders,
            `Editor code must not scroll the reader itself or focus the editable with the browser's reveal.\n` +
            `Use ensureCaretVisible()/ensureElementVisible() from scrolling/caretVisibility.ts (scrolls ONLY when the ` +
            `caret is outside the visible band) and .focus({ preventScroll: true }).\nOffenders:\n  ${offenders.join('\n  ')}`,
        ).toEqual([]);
    });

    it('the allowlist has no stale entries', () => {
        const stale = [];
        for (const key of ALLOW) {
            const idx = key.indexOf(':');
            const file = key.slice(0, idx);
            const snippet = key.slice(idx + 1);
            const src = stripComments(readFileSync(join(ROOT, file), 'utf8'));
            if (!src.includes(snippet)) stale.push(key);
        }
        expect(stale, 'remove these ALLOW entries — the code they excused is gone').toEqual([]);
    });
});
