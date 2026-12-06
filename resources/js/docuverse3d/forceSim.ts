/**
 * A small deterministic 3D force simulation — PURE, no three, no DOM, no
 * dependency (runs in vitest, on the main thread, and in layoutWorker.ts).
 *
 * The force model is d3-force's, ported to flat typed arrays so a 20k-node
 * docuverse (prod, 2026-12) ticks in tens of milliseconds:
 *   - springs    (d3 forceLink: degree-biased, strength / min(degree))
 *   - repulsion  (d3 forceManyBody, Barnes–Hut over an octree, θ = 0.9)
 *   - collision  (d3 forceCollide, uniform-grid broad phase) — the "not a
 *                 tumour" force: nothing ever overlaps, however strong the pull
 *   - centring   (weak forceX/Y/Z toward the origin, so islands don't drift off)
 * Velocity Verlet with d3's alpha cooling. Every random choice (coincident
 * points need a nudge) comes from a seeded LCG, so the same input always
 * produces the same layout.
 */

export interface Spring {
  source: number; // node index
  target: number;
  strength: number; // (0, 1] — multiplied by d3's 1/min(degree) normalisation
  distance: number; // rest length
  /** Only ever pulls (no push when closer than `distance`) — the shared-reference springs. */
  attractOnly?: boolean;
}

export interface SimOptions {
  charge?: number; // many-body strength (negative = repel)
  theta?: number; // Barnes–Hut accuracy
  distanceMax?: number; // repulsion cutoff
  centerStrength?: number;
  collidePadding?: number;
  velocityDecay?: number;
  ticks?: number; // cooling schedule length
  alpha?: number; // starting heat (1 = from scratch; lower = gentle re-settle)
  /**
   * 1 = takes part in repulsion. Leaves (one link) are 86% of the prod map and
   * need no charge: their spring + collision seat them around their one
   * neighbour like moons, and skipping them makes Barnes–Hut ~6× cheaper.
   */
  repel?: Uint8Array;
}

export interface Simulation {
  /** x0,y0,z0,x1,… — live, mutated in place by tick(). */
  readonly positions: Float32Array;
  tick(): void;
  readonly alpha: number;
  readonly done: boolean;
}

const ALPHA_MIN = 0.001;

/** Park–Miller LCG — tiny, seedable, good enough for jitter. */
function lcg(seed: number): () => number {
  let s = (seed >>> 0) % 2147483647 || 1;
  return () => {
    s = (s * 48271) % 2147483647;
    return s / 2147483647;
  };
}

/**
 * Initial placement: d3-force-3d's 3D phyllotaxis — index i sits at radius
 * ∝ ∛i on a golden-angle spiral. Callers pass nodes in a neighbourhood order
 * (BFS) so linked nodes start close and the cooling has less to undo.
 */
export function phyllotaxis(n: number, spacing = 6): Float32Array {
  const out = new Float32Array(n * 3);
  const roll = Math.PI * (3 - Math.sqrt(5));
  const yaw = (Math.PI * 20) / (9 + Math.sqrt(221));
  for (let i = 0; i < n; i++) {
    const r = spacing * Math.cbrt(0.5 + i);
    const a = i * roll;
    const b = i * yaw;
    out[i * 3] = r * Math.sin(a) * Math.cos(b);
    out[i * 3 + 1] = r * Math.cos(a);
    out[i * 3 + 2] = r * Math.sin(a) * Math.sin(b);
  }
  return out;
}

export function createSimulation(
  start: Float32Array,
  radii: Float32Array,
  springs: Spring[],
  options: SimOptions = {},
): Simulation {
  const n = radii.length;
  const charge = options.charge ?? -30;
  const theta2 = (options.theta ?? 0.9) ** 2;
  const distanceMax2 = (options.distanceMax ?? Infinity) ** 2;
  const localOnly = Number.isFinite(distanceMax2);
  const repel = options.repel;
  const repellers: number[] = [];
  for (let i = 0; i < radii.length; i++) if (!repel || repel[i]) repellers.push(i);
  const center = options.centerStrength ?? 0.03;
  const pad = options.collidePadding ?? 1;
  const vDecay = 1 - (options.velocityDecay ?? 0.4);
  const ticks = options.ticks ?? 300;
  const alphaDecay = 1 - ALPHA_MIN ** (1 / ticks);
  let alpha = options.alpha ?? 1;

  const pos = new Float32Array(start);
  const vel = new Float64Array(n * 3);
  const rnd = lcg(n * 7919 + springs.length);
  const jiggle = (): number => (rnd() - 0.5) * 1e-6;

  // ── Spring precompute (d3 forceLink) ──
  // Degree normalisation counts only the REAL springs: if pull-only extras
  // counted, switching them on would dilute every direct citation's pull
  // (measured: two texts sharing references drifted APART with them on).
  const count = new Int32Array(n);
  springs.forEach((s) => {
    if (s.attractOnly) return;
    count[s.source]!++;
    count[s.target]!++;
  });
  const m = springs.length;
  const sSrc = new Int32Array(m);
  const sTgt = new Int32Array(m);
  const sStr = new Float64Array(m);
  const sDist = new Float64Array(m);
  const sBias = new Float64Array(m);
  const sPullOnly = new Uint8Array(m);
  springs.forEach((s, k) => {
    sPullOnly[k] = s.attractOnly ? 1 : 0;
    const cs = Math.max(1, count[s.source]!);
    const ct = Math.max(1, count[s.target]!);
    sSrc[k] = s.source;
    sTgt[k] = s.target;
    sStr[k] = s.strength / Math.min(cs, ct);
    sDist[k] = s.distance;
    sBias[k] = cs / (cs + ct);
  });

  const applySprings = (): void => {
    for (let k = 0; k < m; k++) {
      const a = sSrc[k]! * 3;
      const b = sTgt[k]! * 3;
      let x = pos[b]! + vel[b]! - pos[a]! - vel[a]! || jiggle();
      let y = pos[b + 1]! + vel[b + 1]! - pos[a + 1]! - vel[a + 1]! || jiggle();
      let z = pos[b + 2]! + vel[b + 2]! - pos[a + 2]! - vel[a + 2]! || jiggle();
      let l = Math.sqrt(x * x + y * y + z * z);
      if (sPullOnly[k] && l <= sDist[k]!) continue;
      l = ((l - sDist[k]!) / l) * alpha * sStr[k]!;
      x *= l;
      y *= l;
      z *= l;
      const bias = sBias[k]!;
      vel[b] = vel[b]! - x * bias;
      vel[b + 1] = vel[b + 1]! - y * bias;
      vel[b + 2] = vel[b + 2]! - z * bias;
      vel[a] = vel[a]! + x * (1 - bias);
      vel[a + 1] = vel[a + 1]! + y * (1 - bias);
      vel[a + 2] = vel[a + 2]! + z * (1 - bias);
    }
  };

  // ── Octree (Barnes–Hut repulsion) — rebuilt every tick in flat arrays ──
  let cap = Math.max(64, n * 4);
  let cX = new Float64Array(cap); // cell centre
  let cY = new Float64Array(cap);
  let cZ = new Float64Array(cap);
  let cH = new Float64Array(cap); // half-width
  let cM = new Float64Array(cap); // mass (point count)
  let cMx = new Float64Array(cap); // centre of mass
  let cMy = new Float64Array(cap);
  let cMz = new Float64Array(cap);
  let cChild = new Int32Array(cap); // first of 8 children, -1 = leaf
  let cPoint = new Int32Array(cap); // leaf's point-list head, -1 = empty
  const pNext = new Int32Array(n); // coincident-point chains at max depth
  let cells = 0;
  const MAX_DEPTH = 24;

  const grow = (): void => {
    const g = (a: Float64Array<ArrayBuffer>): Float64Array<ArrayBuffer> => {
      const b = new Float64Array(cap * 2);
      b.set(a);
      return b;
    };
    const gi = (a: Int32Array<ArrayBuffer>): Int32Array<ArrayBuffer> => {
      const b = new Int32Array(cap * 2);
      b.set(a);
      return b;
    };
    cX = g(cX); cY = g(cY); cZ = g(cZ); cH = g(cH); cM = g(cM);
    cMx = g(cMx); cMy = g(cMy); cMz = g(cMz);
    cChild = gi(cChild); cPoint = gi(cPoint);
    cap *= 2;
  };

  const newCell = (x: number, y: number, z: number, h: number): number => {
    if (cells >= cap) grow();
    const c = cells++;
    cX[c] = x; cY[c] = y; cZ[c] = z; cH[c] = h;
    cM[c] = 0; cMx[c] = 0; cMy[c] = 0; cMz[c] = 0;
    cChild[c] = -1; cPoint[c] = -1;
    return c;
  };

  const octant = (c: number, i: number): number => {
    const p = i * 3;
    return (pos[p]! >= cX[c]! ? 1 : 0) | (pos[p + 1]! >= cY[c]! ? 2 : 0) | (pos[p + 2]! >= cZ[c]! ? 4 : 0);
  };

  const subdivide = (c: number): void => {
    const h = cH[c]! / 2;
    const first = cells;
    for (let o = 0; o < 8; o++) {
      newCell(
        cX[c]! + (o & 1 ? h : -h),
        cY[c]! + (o & 2 ? h : -h),
        cZ[c]! + (o & 4 ? h : -h),
        h,
      );
    }
    cChild[c] = first;
  };

  const insert = (i: number): void => {
    let c = 0;
    let depth = 0;
    for (;;) {
      if (cChild[c]! >= 0) {
        c = cChild[c]! + octant(c, i);
        depth++;
        continue;
      }
      const head = cPoint[c]!;
      if (head < 0) {
        cPoint[c] = i;
        pNext[i] = -1;
        return;
      }
      if (depth >= MAX_DEPTH) {
        pNext[i] = head;
        cPoint[c] = i;
        return;
      }
      // Occupied leaf: split it and re-seat the resident (and its chain).
      subdivide(c);
      cPoint[c] = -1;
      for (let j = head; j >= 0;) {
        const next = pNext[j]!;
        const child = cChild[c]! + octant(c, j);
        pNext[j] = cPoint[child]!;
        cPoint[child] = j;
        j = next;
      }
      // Children were just created; a moved chain sits in ONE child, so the
      // loop continues and re-splits only if `i` lands in that same octant.
    }
  };

  const accumulate = (c: number): void => {
    let mass = 0, mx = 0, my = 0, mz = 0;
    if (cChild[c]! >= 0) {
      const first = cChild[c]!;
      for (let o = 0; o < 8; o++) {
        const ch = first + o;
        accumulate(ch);
        const w = cM[ch]!;
        if (w) {
          mass += w;
          mx += cMx[ch]! * w;
          my += cMy[ch]! * w;
          mz += cMz[ch]! * w;
        }
      }
    } else {
      for (let j = cPoint[c]!; j >= 0; j = pNext[j]!) {
        mass++;
        mx += pos[j * 3]!;
        my += pos[j * 3 + 1]!;
        mz += pos[j * 3 + 2]!;
      }
    }
    cM[c] = mass;
    if (mass) {
      cMx[c] = mx / mass;
      cMy[c] = my / mass;
      cMz[c] = mz / mass;
    }
  };

  const stack = new Int32Array(MAX_DEPTH * 8 + 16);

  const applyRepulsion = (): void => {
    let minX = Infinity, minY = Infinity, minZ = Infinity;
    let maxX = -Infinity, maxY = -Infinity, maxZ = -Infinity;
    if (repellers.length < 2) return;
    for (const i of repellers) {
      const p = i * 3;
      const x = pos[p]!, y = pos[p + 1]!, z = pos[p + 2]!;
      if (x < minX) minX = x; if (x > maxX) maxX = x;
      if (y < minY) minY = y; if (y > maxY) maxY = y;
      if (z < minZ) minZ = z; if (z > maxZ) maxZ = z;
    }
    const half = Math.max(maxX - minX, maxY - minY, maxZ - minZ) / 2 + 1;
    cells = 0;
    newCell((minX + maxX) / 2, (minY + maxY) / 2, (minZ + maxZ) / 2, half);
    for (const i of repellers) insert(i);
    accumulate(0);

    const k = charge * alpha;
    for (const i of repellers) {
      const p = i * 3;
      const px = pos[p]!, py = pos[p + 1]!, pz = pos[p + 2]!;
      let fx = 0, fy = 0, fz = 0;
      let sp = 0;
      stack[sp++] = 0;
      while (sp > 0) {
        const c = stack[--sp]!;
        const mass = cM[c]!;
        if (!mass) continue;
        if (localOnly) {
          // Whole cell beyond the cutoff → nothing in it can push us.
          const h = cH[c]!;
          const ox = Math.max(Math.abs(px - cX[c]!) - h, 0);
          const oy = Math.max(Math.abs(py - cY[c]!) - h, 0);
          const oz = Math.max(Math.abs(pz - cZ[c]!) - h, 0);
          if (ox * ox + oy * oy + oz * oz >= distanceMax2) continue;
        }
        let x = cMx[c]! - px;
        let y = cMy[c]! - py;
        let z = cMz[c]! - pz;
        let d2 = x * x + y * y + z * z;
        const w = cH[c]! * 2;
        const internal = cChild[c]! >= 0;
        if (internal && (w * w) / theta2 < d2) {
          if (d2 < distanceMax2) {
            if (d2 < 1) d2 = Math.sqrt(d2) || 1;
            const f = (k * mass) / d2;
            fx += x * f; fy += y * f; fz += z * f;
          }
          continue;
        }
        if (internal) {
          const first = cChild[c]!;
          for (let o = 0; o < 8; o++) stack[sp++] = first + o;
          continue;
        }
        if (d2 >= distanceMax2) continue;
        for (let j = cPoint[c]!; j >= 0; j = pNext[j]!) {
          if (j === i) continue;
          x = pos[j * 3]! - px || jiggle();
          y = pos[j * 3 + 1]! - py || jiggle();
          z = pos[j * 3 + 2]! - pz || jiggle();
          d2 = x * x + y * y + z * z;
          if (d2 < 1) d2 = Math.sqrt(d2);
          const f = k / d2;
          fx += x * f; fy += y * f; fz += z * f;
        }
      }
      vel[p] = vel[p]! + fx;
      vel[p + 1] = vel[p + 1]! + fy;
      vel[p + 2] = vel[p + 2]! + fz;
    }
  };

  // ── Collision (d3 forceCollide, strength 1, one iteration) ──
  let maxR = 0;
  for (let i = 0; i < n; i++) maxR = Math.max(maxR, radii[i]! + pad);
  const cell = maxR * 2 || 1;
  // Spatial hash: cell → bucket via a fixed power-of-two table with linked
  // lists (allocation-free per tick; a hash clash only costs extra distance
  // checks, never a missed pair, because the distance test is exact).
  let tableBits = 1;
  while ((1 << tableBits) < n * 2) tableBits++;
  const tableMask = (1 << tableBits) - 1;
  const head = new Int32Array(tableMask + 1);
  const next = new Int32Array(n);
  const cellOf = new Int32Array(n * 3);
  const bucketOf = (gx: number, gy: number, gz: number): number =>
    (Math.imul(gx, 73856093) ^ Math.imul(gy, 19349663) ^ Math.imul(gz, 83492791)) & tableMask;

  const applyCollision = (): void => {
    head.fill(-1);
    for (let i = 0; i < n; i++) {
      const p = i * 3;
      const gx = Math.floor((pos[p]! + vel[p]!) / cell);
      const gy = Math.floor((pos[p + 1]! + vel[p + 1]!) / cell);
      const gz = Math.floor((pos[p + 2]! + vel[p + 2]!) / cell);
      cellOf[p] = gx; cellOf[p + 1] = gy; cellOf[p + 2] = gz;
      const b = bucketOf(gx, gy, gz);
      next[i] = head[b]!;
      head[b] = i;
    }
    for (let i = 0; i < n; i++) {
      const p = i * 3;
      const xi = pos[p]! + vel[p]!;
      const yi = pos[p + 1]! + vel[p + 1]!;
      const zi = pos[p + 2]! + vel[p + 2]!;
      const ri = radii[i]! + pad;
      const gx = cellOf[p]!, gy = cellOf[p + 1]!, gz = cellOf[p + 2]!;
      for (let dx = -1; dx <= 1; dx++) {
        for (let dy = -1; dy <= 1; dy++) {
          for (let dz = -1; dz <= 1; dz++) {
            const cx = gx + dx, cy = gy + dy, cz = gz + dz;
            for (let j = head[bucketOf(cx, cy, cz)]!; j >= 0; j = next[j]!) {
              if (j <= i) continue; // each pair once
              const q = j * 3;
              // A hash clash brings strangers along — only true neighbours count.
              if (cellOf[q] !== cx || cellOf[q + 1] !== cy || cellOf[q + 2] !== cz) continue;
              const rj = radii[j]! + pad;
              const r = ri + rj;
              let x = xi - pos[q]! - vel[q]! || jiggle();
              let y = yi - pos[q + 1]! - vel[q + 1]! || jiggle();
              let z = zi - pos[q + 2]! - vel[q + 2]! || jiggle();
              let l = x * x + y * y + z * z;
              if (l >= r * r) continue;
              l = Math.sqrt(l);
              l = (r - l) / l;
              const wj = (rj * rj) / (ri * ri + rj * rj);
              x *= l; y *= l; z *= l;
              vel[p] = vel[p]! + x * wj;
              vel[p + 1] = vel[p + 1]! + y * wj;
              vel[p + 2] = vel[p + 2]! + z * wj;
              vel[q] = vel[q]! - x * (1 - wj);
              vel[q + 1] = vel[q + 1]! - y * (1 - wj);
              vel[q + 2] = vel[q + 2]! - z * (1 - wj);
            }
          }
        }
      }
    }
  };

  const tick = (): void => {
    if (alpha < ALPHA_MIN) return;
    alpha += -alpha * alphaDecay;
    if (n > 1) {
      applySprings();
      applyRepulsion();
    }
    const c = center * alpha;
    for (let i = 0; i < n * 3; i++) vel[i] = vel[i]! - pos[i]! * c;
    if (n > 1) applyCollision();
    for (let i = 0; i < n * 3; i++) {
      vel[i] = vel[i]! * vDecay;
      pos[i] = pos[i]! + vel[i]!;
    }
  };

  return {
    positions: pos,
    tick,
    get alpha() {
      return alpha;
    },
    get done() {
      return alpha < ALPHA_MIN;
    },
  };
}
