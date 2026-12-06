/**
 * "Only texts in Hyperlit" (resources/js/docuverse3d/heldOnly.ts): citation
 * nodes with no source material go, with their edges; works left unlinked go;
 * the journal's lit set narrows to what survives.
 */
import { describe, it, expect } from 'vitest';
import { heldOnly } from '../../../resources/js/docuverse3d/heldOnly';

const node = (id, kind) => ({ id, kind, title: id, author: null, year: null, cited_by_count: 0, book: null, versions: [], url: null });
const edge = (source, target, kind = 'citation_auto') => ({ source, target, kind });

describe('heldOnly', () => {
  const payload = {
    nodes: [node('a', 'held'), node('b', 'book'), node('c', 'canonical'), node('lonely', 'held')],
    edges: [edge('a', 'b', 'hypercite'), edge('a', 'c'), edge('lonely', 'c')],
    layers: [],
    focus: null,
    focusSet: ['a', 'lonely', 'c'],
  };

  it('drops citation-only nodes, their edges, and works left unlinked', () => {
    const out = heldOnly(payload);
    expect(out.nodes.map((n) => n.id)).toEqual(['a', 'b']);
    expect(out.edges).toEqual([edge('a', 'b', 'hypercite')]);
    expect(out.focusSet).toEqual(['a']);
  });

  it('keeps the single focused book even when it is left unlinked', () => {
    const out = heldOnly({ ...payload, focus: 'lonely' });
    expect(out.nodes.map((n) => n.id)).toContain('lonely');
  });

  it('does not mutate the original payload', () => {
    heldOnly(payload);
    expect(payload.nodes).toHaveLength(4);
    expect(payload.edges).toHaveLength(3);
  });
});
