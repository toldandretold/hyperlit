/**
 * Citation-gravity layout for the docuverse (resources/js/docuverse3d/layout.ts
 * + forceSim.ts). Position means "cited together": springs per edge (hypercite
 * strongest), optional shared-reference springs, repulsion + collision so it
 * never clumps. Year is no longer an axis (it's a fade filter — focusStyle).
 * No three import anywhere in this chain — it must stay unit-testable.
 */
import { describe, it, expect } from 'vitest';
import {
  layoutDocuverse,
  buildSprings,
  nodeRadii,
  simulateDocuverse,
  SHARED_LIST_CAP,
  SHARED_TOP_K,
  SPRING_STRENGTH,
} from '../../../resources/js/docuverse3d/layout';
import { createSimulation, phyllotaxis } from '../../../resources/js/docuverse3d/forceSim';

const node = (id, over = {}) => ({
  id,
  kind: 'held',
  title: id,
  author: null,
  year: null,
  cited_by_count: 0,
  book: null,
  versions: [],
  url: null,
  ...over,
});

const edge = (source, target, kind = 'citation_auto') => ({ source, target, kind });
const payloadOf = (nodes, edges) => ({ nodes, edges, layers: [], focus: null });
const dist = (a, b) => Math.hypot(a.x - b.x, a.y - b.y, a.z - b.z);

describe('layoutDocuverse — citation gravity', () => {
  it('is deterministic: same payload, identical positions', () => {
    const p = payloadOf(
      ['a', 'b', 'c', 'd', 'e'].map((id) => node(id)),
      [edge('a', 'b'), edge('b', 'c', 'hypercite'), edge('d', 'e'), edge('a', 'd')],
    );
    const one = layoutDocuverse(p);
    const two = layoutDocuverse(p);
    expect([...one.entries()]).toEqual([...two.entries()]);
  });

  it('pulls linked works closer than unlinked ones', () => {
    // Two separate pairs: a–b and c–d, nothing between the pairs.
    const p = payloadOf(
      ['a', 'b', 'c', 'd'].map((id) => node(id)),
      [edge('a', 'b'), edge('c', 'd')],
    );
    const pos = layoutDocuverse(p);
    const linked = dist(pos.get('a'), pos.get('b'));
    const unlinked = Math.min(dist(pos.get('a'), pos.get('c')), dist(pos.get('a'), pos.get('d')));
    expect(linked).toBeLessThan(unlinked);
  });

  it('hypercites pull harder than auto-matched citations', () => {
    // A hub with two satellites — one tied by a hypercite, one by an auto
    // citation. Everything else symmetric.
    const p = payloadOf(
      ['hub', 'hc', 'auto', 'x1', 'x2'].map((id) => node(id)),
      [
        edge('hub', 'hc', 'hypercite'),
        edge('hub', 'auto', 'citation_auto'),
        // give both satellites a second tie so they repel (leaves don't)
        edge('hc', 'x1'),
        edge('auto', 'x2'),
      ],
    );
    const pos = layoutDocuverse(p);
    expect(dist(pos.get('hub'), pos.get('hc'))).toBeLessThan(dist(pos.get('hub'), pos.get('auto')));
    expect(SPRING_STRENGTH.hypercite).toBeGreaterThan(SPRING_STRENGTH.citation_verified);
    expect(SPRING_STRENGTH.citation_verified).toBeGreaterThan(SPRING_STRENGTH.citation_auto);
  });

  it('never lets spheres overlap (collision — the "not a tumour" rule)', () => {
    // One text citing 30 works: a dense star that wants to collapse.
    const ids = Array.from({ length: 30 }, (_, i) => `ref${i}`);
    const p = payloadOf(
      [node('citer'), ...ids.map((id) => node(id, { cited_by_count: 50 }))],
      ids.map((id) => edge('citer', id)),
    );
    const flat = simulateDocuverse(p);
    const radii = nodeRadii(p);
    let worst = Infinity;
    for (let i = 0; i < p.nodes.length; i++) {
      for (let j = i + 1; j < p.nodes.length; j++) {
        const d = Math.hypot(
          flat[i * 3] - flat[j * 3],
          flat[i * 3 + 1] - flat[j * 3 + 1],
          flat[i * 3 + 2] - flat[j * 3 + 2],
        );
        worst = Math.min(worst, d / (radii[i] + radii[j]));
      }
    }
    expect(worst).toBeGreaterThan(0.9); // within a small solver tolerance
  });

  it('shared-reference pull draws two texts with common references together', () => {
    // A and B share three references; each also has its own private work,
    // and each reference is cited by one OTHER text so it isn't a leaf.
    const shared = ['r1', 'r2', 'r3'];
    const nodes = ['A', 'B', 'pa', 'pb', 'o1', 'o2', 'o3', ...shared].map((id) => node(id));
    const edges = [
      ...shared.flatMap((r) => [edge('A', r), edge('B', r)]),
      edge('A', 'pa'),
      edge('B', 'pb'),
      edge('o1', 'r1'), edge('o2', 'r2'), edge('o3', 'r3'),
      edge('pa', 'o1'), edge('pb', 'o2'),
    ];
    const p = payloadOf(nodes, edges);
    const without = layoutDocuverse(p, { shared: false });
    const withShared = layoutDocuverse(p, { shared: true });
    expect(dist(withShared.get('A'), withShared.get('B'))).toBeLessThan(
      dist(without.get('A'), without.get('B')),
    );
  });

  it('a higher Spread pushes unrelated groups further apart', () => {
    // Two separate triangles: no link between them.
    const p = payloadOf(
      ['a1', 'a2', 'a3', 'b1', 'b2', 'b3'].map((id) => node(id)),
      [edge('a1', 'a2'), edge('a2', 'a3'), edge('a3', 'a1'), edge('b1', 'b2'), edge('b2', 'b3'), edge('b3', 'b1')],
    );
    const gap = (spread) => {
      const pos = layoutDocuverse(p, { shared: false, spread });
      return dist(pos.get('a1'), pos.get('b1'));
    };
    expect(gap(5)).toBeGreaterThan(gap(1));
  });

  it('handles an empty payload', () => {
    expect(layoutDocuverse(payloadOf([], [])).size).toBe(0);
  });
});

describe('buildSprings', () => {
  it('is undirected and keeps the strongest spring for a doubly-linked pair', () => {
    const p = payloadOf(
      [node('a'), node('b')],
      [edge('a', 'b', 'citation_auto'), edge('b', 'a', 'hypercite')],
    );
    const springs = buildSprings(p, { shared: false });
    expect(springs).toHaveLength(1);
    expect(springs[0].strength).toBe(SPRING_STRENGTH.hypercite);
  });

  it('drops self-loops and edges to unknown nodes', () => {
    const p = payloadOf([node('a'), node('b')], [edge('a', 'a'), edge('a', 'ghost'), edge('a', 'b')]);
    expect(buildSprings(p, { shared: false })).toHaveLength(1);
  });

  it('a text with more references than the cap contributes no shared pairs', () => {
    const n = SHARED_LIST_CAP + 40;
    const refs = Array.from({ length: n }, (_, i) => `r${i}`);
    // Each ref also cited by a second text so none is a leaf.
    const p = payloadOf(
      [node('big'), node('other'), ...refs.map((id) => node(id))],
      [...refs.map((r) => edge('big', r)), ...refs.map((r) => edge('other', r))],
    );
    const direct = buildSprings(p, { shared: false }).length;
    const withShared = buildSprings(p, { shared: true });
    // The only shared pair possible is big↔other (coupling via each ref,
    // whose citer list is 2 long) — the 100-long reference lists add none.
    expect(withShared.length - direct).toBe(1);
  });

  it('never pairs leaves (a work with only one link)', () => {
    // One text citing five works nobody else cites: pure siblings.
    const p = payloadOf(
      [node('t'), ...['a', 'b', 'c', 'd', 'e'].map((id) => node(id))],
      ['a', 'b', 'c', 'd', 'e'].map((id) => edge('t', id)),
    );
    expect(buildSprings(p, { shared: true })).toHaveLength(5);
  });

  it('keeps at most the top-K shared partners per node', () => {
    // One work cited by many texts (each text also cites a private second
    // work so the texts are not leaves) → many coupling pairs per text.
    const texts = Array.from({ length: 30 }, (_, i) => `t${i}`);
    const p = payloadOf(
      [node('hub'), ...texts.map((t) => node(t)), ...texts.map((t) => node(`own_${t}`))],
      [...texts.map((t) => edge(t, 'hub')), ...texts.map((t) => edge(t, `own_${t}`))],
    );
    const index = new Map(p.nodes.map((nd, i) => [nd.id, i]));
    const springs = buildSprings(p, { shared: true });
    const sharedOnly = springs.filter((s) => s.strength < SPRING_STRENGTH.citation_auto);
    // Greedy strongest-first assignment: the cap holds strictly, and equal
    // weights spread over everyone instead of piling onto the first texts.
    const perNode = new Map();
    sharedOnly.forEach((s) => {
      perNode.set(s.source, (perNode.get(s.source) ?? 0) + 1);
      perNode.set(s.target, (perNode.get(s.target) ?? 0) + 1);
    });
    expect(Math.max(...perNode.values())).toBeLessThanOrEqual(SHARED_TOP_K);
    expect(texts.every((t) => (perNode.get(index.get(t)) ?? 0) > 0)).toBe(true);
    expect(perNode.has(index.get('hub'))).toBe(false); // the hub is tied directly
  });
});

describe('forceSim', () => {
  it('phyllotaxis spreads points without coincidences', () => {
    const pts = phyllotaxis(50);
    const seen = new Set();
    for (let i = 0; i < 50; i++) seen.add(`${pts[i * 3].toFixed(3)},${pts[i * 3 + 1].toFixed(3)},${pts[i * 3 + 2].toFixed(3)}`);
    expect(seen.size).toBe(50);
  });

  it('separates coincident starting points deterministically', () => {
    const start = new Float32Array(4 * 3); // all at the origin
    const radii = new Float32Array([1, 1, 1, 1]);
    const run = () => {
      const sim = createSimulation(start, radii, [], { ticks: 100 });
      while (!sim.done) sim.tick();
      return [...sim.positions];
    };
    const a = run();
    expect(a).toEqual(run());
    expect(a.some((v) => v !== 0)).toBe(true);
  });
});
