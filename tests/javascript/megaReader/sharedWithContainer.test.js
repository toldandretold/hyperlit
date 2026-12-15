/**
 * The mega-reader's rail cards ARE the hyperlit container's content — not a re-implementation.
 * A hand copy is how they drifted before: the card's edit-off waited on the server where the
 * container's layer push does not (a footnote added inside a note opened 0.6–5s late), the
 * cards wore none of the container's content CSS (the visibility picker rendered as a bare
 * button), and the stacked layer's own copy of that CSS had already lost a rule.
 *
 * Source checks (the container's import graph does not load under happy-dom):
 *  - "start / pause / stop editing a sub-book" is defined ONCE (hyperlitContainer/editMode.ts)
 *    and every caller — container pencil, popped layer, highlight + footnote post-open, the
 *    stacked-layer push, and the rail — goes through it;
 *  - the highlight delete handler is one function used by both;
 *  - container content CSS has ONE scope that includes the cards, and no per-surface copy.
 */
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const root = resolve(import.meta.dirname, '../../..');
const read = (p) => readFileSync(resolve(root, p), 'utf8');
const code = (p) => read(p).replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');

describe('mega rail cards share the container\'s code', () => {
  it('the sub-book editor is attached in ONE place', () => {
    // addPasteListener + startObserving on a sub-book = the attach sequence.
    const callers = [
      'resources/js/hyperlitContainer/contentTypes/hyperlightHandler.ts',
      'resources/js/hyperlitContainer/contentTypes/footnoteHandler.ts',
      'resources/js/megaReader/rail.ts',
    ];
    for (const p of callers) {
      const src = code(p);
      expect(src, p).toMatch(/attachSubBookEditor/);
      expect(src, `${p} re-implements the attach`).not.toMatch(/addPasteListener/);
    }
    const editMode = code('resources/js/hyperlitContainer/editMode.ts');
    expect(editMode.match(/addPasteListener\(/g)?.length, 'editMode attaches paste once (inside attachSubBookEditor) + the focus switcher').toBeLessThanOrEqual(2);
  });

  it('a layer push and a nested rail column pause the same way (no server wait)', () => {
    expect(code('resources/js/hyperlitContainer/index.ts')).toMatch(/pauseSubBookEditing\(\)/);
    const rail = code('resources/js/megaReader/rail.ts');
    expect(rail).toMatch(/pauseSubBookEditing\(\)/);
    expect(rail).toMatch(/saveEditsWithProgress\(\)/);
    expect(rail).toMatch(/detachSubBookEditor\(/);
    // No private copy of the sync flush / integrity sweep in the rail.
    expect(rail).not.toMatch(/debouncedMasterSync/);
    expect(rail).not.toMatch(/runIntegritySweep/);
  });

  it('the highlight delete is one handler', () => {
    expect(code('resources/js/megaReader/rail.ts')).toMatch(/attachHighlightDeleteHandler/);
    expect(code('resources/js/hyperlitContainer/contentTypes/hyperlightHandler.ts')).toMatch(/attachHighlightDeleteHandler\(container/);
  });

  it('container content CSS has one scope, and it includes the cards', () => {
    const shared = read('resources/css/components/annotationEditing.css');
    expect(shared).toMatch(/:is\(#hyperlit-container, \.hyperlit-container-stacked, \.mega-card-body\) blockquote/);
    expect(read('resources/css/components/hyperlightVisibility.css')).toMatch(/\.mega-card-body\) \.hl-visibility-control/);
    // No per-surface copy of the content rules.
    expect(read('resources/css/components/stackedContainers.css')).not.toMatch(/\.hyperlit-container-stacked \.(annotation|footnote-text|highlights-section)/);
    expect(read('resources/css/components/containerEditing.css')).not.toMatch(/#hyperlit-container (blockquote|table)/);
    // The rail restyles only card chrome, never the container's content.
    expect(read('resources/css/components/megaRail.css')).not.toMatch(/\.mega-card-body (p|h1|h2|h3|blockquote|\.delete-highlight-btn)\b/);
  });

  it('controls find "the panel I live in" through the shared surface selector', () => {
    expect(read('resources/js/hyperlitContainer/surfaces.ts')).toMatch(/\.mega-card/);
    for (const p of ['resources/js/hyperlitContainer/hyperlightVisibilityControl.ts', 'resources/js/hyperlitContainer/suggestedEditControl.ts']) {
      expect(code(p), p).not.toMatch(/closest<HTMLElement>\('#hyperlit-container, \.hyperlit-container-stacked'\)/);
    }
  });
});
