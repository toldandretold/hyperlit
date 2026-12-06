/**
 * Citation-gravity layout for the docuverse — PURE, no three import
 * (unit-tested in tests/javascript/docuverse3d/layout.test.js).
 *
 * Position MEANS something now: works that cite each other are pulled
 * together, and the map settles into the shape of the conversation.
 *   - Every edge is a spring. Strongest → weakest: HYPERCITE (a reader-made,
 *     passage-level link), verified citation, auto-matched citation.
 *   - Optional SHARED-REFERENCE springs (the "Shared-reference pull" toggle):
 *     two works that cite the same things (bibliographic coupling), or are
 *     cited together by the same text (co-citation), get a faint spring of
 *     their own — that is what turns "moons around one famous sun" into
 *     sub-systems of a school. Fractional counting (1/(n-1) per pair) and a
 *     hard cap on list length keep one 300-reference bibliography (or one
 *     work everybody cites) from knotting the whole map together.
 *   - Repulsion + collision (forceSim.ts) stop it collapsing into a blob.
 *
 * Year is NOT an axis any more (the corpus runs 1600 → 2026 with nearly all
 * of it after 2000, which crushed it into a wall) — it is a fade filter in
 * the scene. Same input → same layout: seeded, no Math.random.
 */

import type { DocuversePayload, DocNode, EdgeKind } from './types';
import { createSimulation, phyllotaxis, type Simulation, type SimOptions, type Spring } from './forceSim';

export interface Position {
  x: number;
  y: number;
  z: number;
}

export interface LayoutOptions {
  /** Add the faint shared-reference (coupling + co-citation) springs. */
  shared: boolean;
  /**
   * How far apart UNRELATED groups sit (the "Spread" slider), 1..SPREAD_LEVELS.length.
   * Raises repulsion's strength and reach and loosens the centring pull, so
   * separate sub-systems push each other away instead of packing into one
   * ball. Measured on prod (2026-12): unrelated/linked distance ratio goes
   * 4.4 → 6.9 → 8.6 on the held-only map, at no extra settle time.
   */
  spread?: number;
}

/** charge / reach / centring per Spread step (index = spread - 1). */
export const SPREAD_LEVELS: ReadonlyArray<Pick<SimOptions, 'charge' | 'distanceMax' | 'centerStrength'>> = [
  { charge: -30, distanceMax: 60, centerStrength: 0.03 },
  { charge: -45, distanceMax: 100, centerStrength: 0.02 },
  { charge: -60, distanceMax: 150, centerStrength: 0.015 },
  { charge: -80, distanceMax: 220, centerStrength: 0.012 },
  { charge: -100, distanceMax: 300, centerStrength: 0.01 },
];
export const DEFAULT_SPREAD = 3;

export function spreadOptions(spread: number | undefined): Pick<SimOptions, 'charge' | 'distanceMax' | 'centerStrength'> {
  const i = Math.min(SPREAD_LEVELS.length, Math.max(1, Math.round(spread ?? DEFAULT_SPREAD))) - 1;
  return SPREAD_LEVELS[i]!;
}

/** Spring strength by edge kind — hypercites pull hardest. */
export const SPRING_STRENGTH: Record<EdgeKind, number> = {
  hypercite: 1,
  citation_verified: 0.6,
  citation_auto: 0.35,
};
/** Gap added to the two radii for a spring's rest length, by kind. */
export const SPRING_GAP: Record<EdgeKind, number> = {
  hypercite: 3,
  citation_verified: 5,
  citation_auto: 7,
};
export const SHARED_MAX_STRENGTH = 0.15;
export const SHARED_GAP = 6;
/** A reference list / citer list longer than this contributes no shared pairs. */
export const SHARED_LIST_CAP = 60;
/** Each node keeps only its strongest few shared partners. */
export const SHARED_TOP_K = 8;

/** Small deterministic hash of a string → [-1, 1]. */
export function idHash(id: string): number {
  let h = 0;
  for (let i = 0; i < id.length; i++) {
    h = (h * 31 + id.charCodeAt(i)) | 0;
  }
  return (h % 1000) / 1000;
}

export function numericYear(year: DocNode['year']): number | null {
  if (year === null || year === '') return null;
  const n = typeof year === 'number' ? year : parseInt(year, 10);
  return Number.isFinite(n) ? n : null;
}

/** Edge count per node id (both directions). */
export function degrees(payload: DocuversePayload): Map<string, number> {
  const d = new Map<string, number>();
  payload.edges.forEach((e) => {
    d.set(e.source, (d.get(e.source) ?? 0) + 1);
    d.set(e.target, (d.get(e.target) ?? 0) + 1);
  });
  return d;
}

/** Sphere radius — shared by the renderer and the collision force so they agree. */
export function nodeRadius(node: DocNode, degree: number): number {
  const cited = Math.max(0, node.cited_by_count ?? 0);
  // Size = global citedness, nudged by in-network degree.
  return (1 + 0.55 * Math.log10(1 + cited)) * (1 + 0.12 * Math.log2(1 + degree));
}

export function nodeRadii(payload: DocuversePayload): Float32Array {
  const deg = degrees(payload);
  return Float32Array.from(payload.nodes, (n) => nodeRadius(n, deg.get(n.id) ?? 0));
}

/**
 * The springs for a payload. Edge direction is ignored (hypercite edges run
 * cited→citing while citation edges run citing→cited — gravity is mutual).
 * A pair linked by several kinds keeps its strongest spring.
 */
export function buildSprings(payload: DocuversePayload, opts: LayoutOptions, radii?: Float32Array): Spring[] {
  const index = new Map(payload.nodes.map((n, i) => [n.id, i]));
  const r = radii ?? nodeRadii(payload);
  const n = payload.nodes.length;
  const pairKey = (a: number, b: number): number => (a < b ? a * n + b : b * n + a);

  const direct = new Map<number, Spring>();
  // citing → [cited…] and cited → [citing…], for the shared springs.
  const refsOf = new Map<number, Set<number>>();
  const citersOf = new Map<number, Set<number>>();

  payload.edges.forEach((e) => {
    const s = index.get(e.source);
    const t = index.get(e.target);
    if (s === undefined || t === undefined || s === t) return;
    const strength = SPRING_STRENGTH[e.kind] ?? SPRING_STRENGTH.citation_auto;
    const gap = SPRING_GAP[e.kind] ?? SPRING_GAP.citation_auto;
    const k = pairKey(s, t);
    const existing = direct.get(k);
    if (!existing || existing.strength < strength) {
      direct.set(k, { source: s, target: t, strength, distance: r[s]! + r[t]! + gap });
    }
    const [citing, cited] = e.kind === 'hypercite' ? [t, s] : [s, t];
    (refsOf.get(citing) ?? refsOf.set(citing, new Set()).get(citing)!).add(cited);
    (citersOf.get(cited) ?? citersOf.set(cited, new Set()).get(cited)!).add(citing);
  });

  const springs = [...direct.values()];
  if (!opts.shared) return springs;

  // A LEAF (one neighbour) is never paired: its only tie is to the text that
  // cites it, so co-citing it with its siblings says nothing new — and pulling
  // a 40-reference article's leaves into one another is exactly the tumour
  // (measured on prod: it crushed the map to half its radius and made the
  // collision pass 7× slower). Sub-systems form among texts and works cited
  // more than once, which is where the shared signal lives.
  const neighbourCount = new Map<number, number>();
  direct.forEach((sp) => {
    neighbourCount.set(sp.source, (neighbourCount.get(sp.source) ?? 0) + 1);
    neighbourCount.set(sp.target, (neighbourCount.get(sp.target) ?? 0) + 1);
  });

  // Fractional pair weights from every list short enough to mean something.
  // The weight uses the FULL list length, so dropping leaves doesn't inflate it.
  const weight = new Map<number, number>();
  const addList = (list: Set<number>): void => {
    const len = list.size;
    if (len < 2 || len > SHARED_LIST_CAP) return;
    const items = [...list].filter((i) => (neighbourCount.get(i) ?? 0) > 1);
    const w = 1 / (len - 1);
    for (let a = 0; a < items.length; a++) {
      for (let b = a + 1; b < items.length; b++) {
        const k = pairKey(items[a]!, items[b]!);
        weight.set(k, (weight.get(k) ?? 0) + w);
      }
    }
  };
  refsOf.forEach(addList); // co-citation: cited together by one text
  citersOf.forEach(addList); // coupling: two texts citing the same work

  // At most K shared partners per node, strongest pairs first (greedy, so the
  // cap holds strictly and ties spread out instead of piling onto one node).
  const candidates = [...weight.entries()].filter(([k]) => !direct.has(k)); // a direct tie wins
  candidates.sort((x, y) => y[1] - x[1] || x[0] - y[0]);
  const taken = new Map<number, number>();
  candidates.forEach(([k, w]) => {
    const a = Math.floor(k / n);
    const b = k % n;
    if ((taken.get(a) ?? 0) >= SHARED_TOP_K || (taken.get(b) ?? 0) >= SHARED_TOP_K) return;
    taken.set(a, (taken.get(a) ?? 0) + 1);
    taken.set(b, (taken.get(b) ?? 0) + 1);
    springs.push({
      source: a,
      target: b,
      strength: SHARED_MAX_STRENGTH * Math.min(1, w),
      distance: r[a]! + r[b]! + SHARED_GAP,
      // Pull only: a pair already sitting close (both tied to the same
      // works) must not be pushed apart by a rest length meant for strangers.
      attractOnly: true,
    });
  });
  return springs;
}

/**
 * Starting positions: neighbourhood (BFS) order laid on a phyllotaxis spiral,
 * biggest component first, so linked works start near each other.
 */
export function initialPositions(payload: DocuversePayload): Float32Array {
  const n = payload.nodes.length;
  const index = new Map(payload.nodes.map((nd, i) => [nd.id, i]));
  const adj: number[][] = Array.from({ length: n }, () => []);
  payload.edges.forEach((e) => {
    const s = index.get(e.source);
    const t = index.get(e.target);
    if (s === undefined || t === undefined || s === t) return;
    adj[s]!.push(t);
    adj[t]!.push(s);
  });
  const seen = new Uint8Array(n);
  const components: number[][] = [];
  // Seed each component from its best-connected node (ties → lowest index).
  const bySeed = [...Array(n).keys()].sort((a, b) => adj[b]!.length - adj[a]!.length || a - b);
  bySeed.forEach((root) => {
    if (seen[root]) return;
    const comp: number[] = [root];
    seen[root] = 1;
    for (let h = 0; h < comp.length; h++) {
      adj[comp[h]!]!.forEach((nb) => {
        if (!seen[nb]) {
          seen[nb] = 1;
          comp.push(nb);
        }
      });
    }
    components.push(comp);
  });
  components.sort((a, b) => b.length - a.length);
  const order = components.flat();
  const spiral = phyllotaxis(n);
  const out = new Float32Array(n * 3);
  order.forEach((node, slot) => {
    out[node * 3] = spiral[slot * 3]!;
    out[node * 3 + 1] = spiral[slot * 3 + 1]!;
    out[node * 3 + 2] = spiral[slot * 3 + 2]!;
  });
  return out;
}

export function simOptionsFor(n: number): SimOptions {
  // Bigger maps cool faster per node — the tick budget is the wait.
  return { ticks: n > 8000 ? 200 : 300 };
}

/** A live simulation for the payload (the worker and the scene drive tick()). */
export function createDocuverseSimulation(
  payload: DocuversePayload,
  opts: LayoutOptions,
  start?: Float32Array,
  sim?: SimOptions,
): Simulation {
  const radii = nodeRadii(payload);
  const springs = buildSprings(payload, opts, radii);
  // Leaves (exactly one link) skip repulsion — see forceSim — UNLESS their one
  // neighbour is a leaf too: an isolated pair with no charge at all would be
  // dragged into the middle of the map by centring and sit inside strangers.
  const deg = degrees(payload);
  const soleNeighbour = new Map<string, string>();
  payload.edges.forEach((e) => {
    if ((deg.get(e.source) ?? 0) === 1) soleNeighbour.set(e.source, e.target);
    if ((deg.get(e.target) ?? 0) === 1) soleNeighbour.set(e.target, e.source);
  });
  const repel = Uint8Array.from(payload.nodes, (nd) => {
    const d = deg.get(nd.id) ?? 0;
    if (d !== 1) return 1;
    return (deg.get(soleNeighbour.get(nd.id) ?? '') ?? 0) === 1 ? 1 : 0;
  });
  return createSimulation(start ?? initialPositions(payload), radii, springs, {
    ...simOptionsFor(payload.nodes.length),
    ...spreadOptions(opts.spread),
    repel,
    ...sim,
  });
}

/** Run the layout to rest. Flat x,y,z array in payload.nodes order. */
export function simulateDocuverse(payload: DocuversePayload, opts: LayoutOptions = { shared: false }): Float32Array {
  const sim = createDocuverseSimulation(payload, opts);
  while (!sim.done) sim.tick();
  return sim.positions;
}

/** Convenience map form (tests, small callers). */
export function layoutDocuverse(payload: DocuversePayload, opts: LayoutOptions = { shared: false }): Map<string, Position> {
  const flat = simulateDocuverse(payload, opts);
  const out = new Map<string, Position>();
  payload.nodes.forEach((n, i) => out.set(n.id, { x: flat[i * 3]!, y: flat[i * 3 + 1]!, z: flat[i * 3 + 2]! }));
  return out;
}
