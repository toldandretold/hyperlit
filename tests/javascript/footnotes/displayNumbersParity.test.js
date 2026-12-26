// @vitest-environment jsdom
/**
 * PARITY (reference side): the browser's footnote display-number rule against the
 * shared fixture tests/fixtures/footnotes/display-numbers-parity.json. The PHP
 * (`App\Services\Footnotes\FootnoteDisplayNumbers`) and Python
 * (`digestion/finalize/footnote_display_numbers.py`) twins are held to the SAME
 * file, so the server stores exactly the numbers a reader's browser computes —
 * otherwise every reader renumbers on load (the 2026-12-23 `access.book_denied`
 * write storm, a third of imported books).
 */
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { buildFootnoteMap } from '../../../resources/js/footnotes/footnoteCache';
import { applyFootnoteMapToStoredHTML } from '../../../resources/js/footnotes/footnoteDom';

const fixture = JSON.parse(
  readFileSync(resolve(__dirname, '../../fixtures/footnotes/display-numbers-parity.json'), 'utf8'),
);

/** Compare HTML structurally: DOM serialisation may differ from the string twins only in form. */
function normalise(html) {
  const t = document.createElement('template');
  t.innerHTML = html;
  return t.innerHTML;
}

describe('footnote display numbers — the browser rule matches the shared fixture', () => {
  for (const c of fixture.cases) {
    it(c.name, () => {
      const map = buildFootnoteMap(`parity-${c.name}`, c.nodes);
      expect(Object.fromEntries(map)).toEqual(c.expectedMap);

      c.nodes.forEach((node, i) => {
        const { newContent } = applyFootnoteMapToStoredHTML(node.content);
        expect(normalise(newContent)).toBe(normalise(c.expectedContents[i]));
      });
    });
  }
});
