/**
 * Lava-lamp background: layered "hills" of overlapping gradient domes (leafs),
 * slowly morphing like a lava lamp. Port of the backgrounds/demo.html playground.
 *
 * - Deterministic: same seed → same leaf shapes every frame, so animating the
 *   hill parameters (H/W/x) reads as smooth liquid, never re-randomising.
 * - Only path `d` attributes change per frame; gradients are static.
 * - Ticks at FRAME_MS (~10fps) off a TIMER, not every requestAnimationFrame:
 *   the loop runs for as long as the page is open (the hills never scroll off
 *   — they rise), and a per-rAF loop woke a 120Hz display 120×/s to redraw 30×,
 *   measured at ~12% of a core on an idle homepage tab, forever. The drift is
 *   slow enough that 10fps reads fine (5 visibly steps; 8–10 tested OK in Safari).
 * - Adapts to the DEVICE by timing its own redraws (see nextLavaTier): 10fps,
 *   8fps on a slow device, frozen on a very slow one. Browsers hide hardware
 *   details (Safari on purpose), so measuring the real cost is the only signal
 *   that works everywhere — and it also catches a fast phone gone slow (hot,
 *   battery saver). Frozen hills still RISE with scroll; they just stop drifting.
 * - Suspended while the tab is hidden (visibilitychange) — independent of the
 *   adjuster's pause, so returning to the tab never un-pauses a user pause.
 * - prefers-reduced-motion → "gentle mode" (slower, smaller morphs), NOT frozen.
 * - Hidden adjuster panel: Shift+L toggles it (tune, then Copy settings and
 *   bake the JSON into DEFAULT_CFG / the fuller playground at backgrounds/demo.html).
 */

import { verbose } from '../../utilities/logger';
import { LavaSmoke } from './lavaSmoke';

interface Cluster {
  x: number;      // apex x of the tallest (back) leaf
  H: number;      // height of the tallest leaf
  W: number;      // half-width of the tallest leaf
  n: number;      // leaf count
  stepDown: number; // size drop per leaf (0 = even row)
  stepX: number;    // sideways march per leaf
  scatter: number;  // random x spread (bumpy horizon)
  riseAmount?: number;  // vb units added to H at rise=1 (overrides the column-overlap heuristic)
  riseCapped?: boolean; // default true: scroll-rise stops at the header ceiling (see setCeiling)
}

export interface LavaCfg {
  seed: number;
  wobble: number;
  scatterMul: number;
  pinkHold: number;
  orangePos: number;
  aquaPos: number;
  phase: number;
  animSpeed: number;
  animAmt: number;
  clusters: Cluster[];
}

const DEFAULT_CFG: LavaCfg = {
  seed: 5,
  wobble: 0.015,
  scatterMul: 1.0,
  pinkHold: 0.05,
  orangePos: 0.6,
  aquaPos: 0.20,
  phase: 0.40,
  animSpeed: 1.0,
  animAmt: 0.6,
  clusters: [
    // the two already-tall masses rise SLOWLY and are exempt from the ceiling
    // (they start above it); everything else caps at the docked header line
    { x: 1040, H: 900, W: 210, n: 10, stepDown: 0.06, stepX: 26,  scatter: 30,  riseAmount: 130, riseCapped: false },
    { x: 860,  H: 320, W: 250, n: 7,  stepDown: 0.02, stepX: -10, scatter: 120 },
    { x: 470,  H: 470, W: 430, n: 9,  stepDown: 0.07, stepX: 30,  scatter: 40 },
    { x: 1390, H: 430, W: 340, n: 6,  stepDown: 0.05, stepX: -25, scatter: 50 },
    { x: 1720, H: 690, W: 520, n: 10, stepDown: 0.06, stepX: -40, scatter: 60,  riseAmount: 110, riseCapped: false },
    { x: 280,  H: 165, W: 480, n: 7,  stepDown: 0.03, stepX: 18,  scatter: 150 },
    { x: 1080, H: 130, W: 440, n: 6,  stepDown: 0.03, stepX: -15, scatter: 160 },
  ],
};

/** Animation tick. Motion is driven by elapsed time (simT), so this changes
 *  smoothness only, never speed. */
const FRAME_MS = 100;

/**
 * How the scroll-rise is drawn, decided once per engine (measured 2026-12-05,
 * phone viewport, scripted scroll):
 *  - Chromium / WebKit: a `transform` on each path — no path text to build or
 *    re-parse, so a CPU-throttled (budget-phone) Chrome scrolls at ~62fps (4×)
 *    / ~45fps (6×) vs ~48 / ~34 rewriting `d`.
 *  - Gecko (Firefox desktop + Android): rewrite `d` — Firefox re-rasterises
 *    transformed SVG paths so expensively that the transform version scrolled
 *    at ~12–20fps there; rewriting `d` holds ~67fps.
 * Engine, not browser NAME: `-moz-appearance` is Gecko-only, and Firefox on iOS
 * is WebKit underneath (and correctly gets the transform path). Measuring
 * instead was rejected — Gecko's cost lands in paint, after our JS returns, so
 * we would only see it as dropped scroll frames the user already felt.
 */
const RISE_BY_TRANSFORM = !(typeof CSS !== 'undefined' && typeof CSS.supports === 'function'
  && CSS.supports('-moz-appearance', 'none'));

/* ---------- device-speed adaptation ---------- */
// Median redraw cost measured 2026-12 (phone viewport): ~2.4ms on an M1 Pro,
// ~10ms with the CPU throttled 4× (mid-range Android), ~15ms at 6× (budget).
export type LavaTier = 'full' | 'reduced' | 'frozen';
export const LAVA_TIER_FRAME_MS: Record<Exclude<LavaTier, 'frozen'>, number> = { full: FRAME_MS, reduced: 125 }; // 10fps, 8fps
export const LAVA_REDUCED_ABOVE_MS = 6;
export const LAVA_FROZEN_ABOVE_MS = 12;
const LAVA_SAMPLE_SIZE = 20;      // draws per verdict (median, so one GC pause can't decide)
const LAVA_SAMPLE_DELAY_MS = 3000; // skip the busy page-load window

const TIER_RANK: Record<LavaTier, number> = { full: 0, reduced: 1, frozen: 2 };

/** Tier for a measured median redraw cost — but only ever DOWN from the current
 *  one, so the lava can't flicker between speeds. */
export function nextLavaTier(current: LavaTier, medianMs: number): LavaTier {
  const measured: LavaTier = medianMs > LAVA_FROZEN_ABOVE_MS ? 'frozen'
    : medianMs > LAVA_REDUCED_ABOVE_MS ? 'reduced' : 'full';
  return TIER_RANK[measured] > TIER_RANK[current] ? measured : current;
}

function median(xs: number[]): number {
  const s = [...xs].sort((a, b) => a - b);
  const m = Math.floor(s.length / 2);
  return s.length % 2 ? (s[m] ?? 0) : ((s[m - 1] ?? 0) + (s[m] ?? 0)) / 2;
}

const BASE_Y = 1001;
const VW = 1600;
const VH = 1000;
const BASE_BLUSH = '#F0A9C9';
// capped blobs may crest at most this far ABOVE the header's bottom edge
const OVERSHOOT_PX = 40;

type Rng = () => number;

function mulberry32(a: number): Rng {
  return function () {
    a |= 0; a = (a + 0x6D2B79F5) | 0;
    let t = Math.imul(a ^ (a >>> 15), 1 | a);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

const clamp = (v: number, a: number, b: number) => Math.max(a, Math.min(b, v));

/**
 * Rise ceiling clamp for one blob. ry0 = the blob's height at the current anim
 * phase WITHOUT scroll-rise, ry1 = the same WITH it, capRy = max allowed height.
 * rise=0 returns ry0 exactly (the resting art is never squashed, even while the
 * header — and therefore the ceiling line — still sits mid-screen); rise=1 is a
 * hard `min(ry1, capRy)` (also compresses anim breathing that would otherwise
 * poke past the line); continuous in every argument in between.
 */
export function capRise(ry0: number, ry1: number, capRy: number | null, rise: number): number {
  if (capRy === null) return ry1;
  return Math.min(ry1, Math.max(capRy, ry0 - rise * Math.max(0, ry0 - capRy)));
}

/**
 * Screen-px ceiling line → max blob ry in viewBox units. The svg renders with
 * preserveAspectRatio="xMidYMax slice": uniform scale, viewBox bottom pinned to
 * rect.bottom (rect already reflects the parallax transform). Blobs may crest
 * OVERSHOOT_PX above the line; the divisor discounts the worst-case wobble
 * swell (≤1.9·wobble of ry) + spline/rounding overshoot so the drawn crest —
 * not just the nominal ry — honours the ceiling.
 */
export function ceilingCapRy(
  rectBottom: number,
  rectWidth: number,
  rectHeight: number,
  linePx: number,
  wobble: number,
): number | null {
  const scale = Math.max(rectWidth / VW, rectHeight / VH);
  if (scale <= 0) return null;
  const yVbCeil = VH - (rectBottom - (linePx - OVERSHOOT_PX)) / scale;
  return Math.max(0, (BASE_Y - yVbCeil) / (1 + 1.9 * wobble + 0.01));
}

interface Blob {
  d: string; id: string; capped: boolean; cx: number; rx: number; ry: number; pink: number; orange: number; aqua: number;
  /** cluster leaves only: scroll-rise grows ry by (1 + rise·riseGain); scatter blobs scale by the shared `lift` */
  riseGain?: number;
  /** the resting dome's control points (see domeShape) — the rise rescales these */
  shape: Float64Array;
}

/** One dome as its spline's control points, RELATIVE to its base centre
 *  (dx = x − cx, dy = BASE_Y − y), unrounded: [M dx dy, then 40 × (c1 c2 p)]. */
function domeShape(rng: Rng, cx: number, rx: number, ry: number, wobble: number): Float64Array {
  const lean = (rng() - 0.5) * 0.20;
  const terms: Array<[number, number, number]> = [
    [wobble * (0.6 + rng() * 0.6), 3 + rng() * 4, rng() * 6.283],
    [wobble * (0.3 + rng() * 0.4), 7 + rng() * 6, rng() * 6.283],
  ];
  const pts: Array<[number, number]> = [];
  const N = 40;
  for (let i = 0; i <= N; i++) {
    const th = (Math.PI * i) / N;
    let nz = 0;
    for (const [a, k, p] of terms) nz += a * Math.sin(k * th + p);
    const w = 1 + nz * Math.sqrt(Math.sin(th));
    const x = cx - rx * Math.cos(th) * w + lean * rx * Math.sin(th);
    const y = Math.min(BASE_Y, BASE_Y - ry * Math.sin(th) * w);
    pts.push([x, y]);
  }
  const at = (i: number): [number, number] => pts[clamp(i, 0, pts.length - 1)] ?? [0, BASE_Y];
  const out = new Float64Array(2 + (pts.length - 1) * 6);
  let o = 0;
  const put = (x: number, y: number) => { out[o++] = x - cx; out[o++] = BASE_Y - y; };
  const start = at(0);
  put(start[0], start[1]);
  for (let i = 0; i < pts.length - 1; i++) {
    const p0 = at(i - 1), p1 = at(i), p2 = at(i + 1), p3 = at(i + 2);
    put(p1[0] + (p2[0] - p0[0]) / 6, p1[1] + (p2[1] - p0[1]) / 6);
    put(p2[0] - (p3[0] - p1[0]) / 6, p2[1] - (p3[1] - p1[1]) / 6);
    put(p2[0], p2[1]);
  }
  return out;
}

/**
 * Path string for a dome shape, stretched by (sx, sy) about its base centre.
 * The dome is linear in rx/ry about (cx, BASE_Y), so this IS the dome built
 * with rx·sx / ry·sy — and rounding still happens last, as it always did.
 * The scroll-rise uses it to avoid recomputing the wobble/spline maths.
 */
function shapePath(sh: Float64Array, cx: number, sx: number, sy: number): string {
  const X = (i: number) => (cx + sx * (sh[i] ?? 0)).toFixed(0);
  const Y = (i: number) => (BASE_Y - sy * (sh[i] ?? 0)).toFixed(0);
  let d = `M ${X(0)} ${Y(1)} `;
  for (let i = 2; i < sh.length; i += 6) {
    d += `C ${X(i)} ${Y(i + 1)} ${X(i + 2)} ${Y(i + 3)} ${X(i + 4)} ${Y(i + 5)} `;
  }
  return d + 'Z';
}

function dome(rng: Rng, cx: number, rx: number, ry: number, wobble: number): { d: string; shape: Float64Array } {
  const shape = domeShape(rng, cx, rx, ry, wobble);
  return { d: shapePath(shape, cx, 1, 1), shape };
}

class LavaLampBackground {
  private cfg: LavaCfg;
  private root: HTMLDivElement;
  private pathEls: SVGPathElement[] = [];
  private lastBlobs: Blob[] = []; // RISEN geometry of the frame on screen (skyline)
  private restingBlobs: Blob[] = []; // this phase's rest-height geometry; applyRise stretches it
  private rise = 0; // 0..1: scroll-driven — hills GROW toward the viewport top
  private capRy: number | null = null; // ceiling for capped blobs, viewBox units (see setCeiling)
  private riseRaf = 0;
  private simT = 0;
  private lastNow = 0;
  private rafId = 0;
  private tickTimer = 0;
  private tier: LavaTier = 'full';
  private drawSamples: number[] = [];
  private sampleFrom = performance.now() + LAVA_SAMPLE_DELAY_MS;
  private running = false; // animation ON (the adjuster's pause turns it off)
  private hiddenHandler: () => void;
  private reducedMotion: boolean;
  private adjuster: HTMLDivElement | null = null;
  private smoke: LavaSmoke; // experimental clouds over the hills, under the copy (Shift+L / ?smoke)
  private keyHandler: (e: KeyboardEvent) => void;

  constructor(mount: HTMLElement, cfg: LavaCfg) {
    this.cfg = cfg;
    this.reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    this.root = document.createElement('div');
    this.root.dataset.lavaTier = 'full';
    this.root.className = 'lava-lamp-bg';
    this.root.setAttribute('aria-hidden', 'true');
    mount.prepend(this.root);
    this.renderFull();
    this.smoke = new LavaSmoke(mount, xs => this.skyline(xs), () => this.toggleAdjuster());
    this.keyHandler = (e: KeyboardEvent) => {
      if (e.key.toLowerCase() === 'l' && e.shiftKey && !e.metaKey && !e.ctrlKey && !e.altKey && !this.isTypingTarget(e.target)) this.toggleAdjuster();
    };
    document.addEventListener('keydown', this.keyHandler);
    // A hidden tab draws nothing — stop ticking rather than burn a core in the
    // background. Resume only if the animation was on (a user pause sticks).
    this.hiddenHandler = () => {
      if (!this.running) return;
      if (document.hidden) this.cancelTick();
      else this.resumeTicking();
    };
    document.addEventListener('visibilitychange', this.hiddenHandler);
    if (this.reducedMotion) {
      // Don't freeze (the deck-art motion IS the page) — go gentle instead:
      // slower cycles, smaller morphs. Shift+L still allows full pause.
      this.cfg.animSpeed *= 0.5;
      this.cfg.animAmt *= 0.4;
      verbose.init('lavaLampBackground: prefers-reduced-motion — gentle mode (Shift+L to pause/adjust)', 'components/homepage/lavaLampBackground');
    }
    this.start();
    // `?smoke` in the URL: switch the smoke layer on and open the adjuster —
    // the no-keyboard door into the experiment (Shift+L is the other one)
    if (new URLSearchParams(window.location.search).has('smoke')) {
      this.smoke.enable();
      if (!this.adjuster) this.toggleAdjuster();
    }
  }

  destroy(): void {
    this.stop();
    cancelAnimationFrame(this.riseRaf);
    document.removeEventListener('keydown', this.keyHandler);
    document.removeEventListener('visibilitychange', this.hiddenHandler);
    this.adjuster?.remove();
    this.adjuster = null;
    this.smoke.destroy();
    this.root.remove();
  }

  /** True if this instance's SVG is still attached inside the given live mount.
   *  SPA body swaps (replaceBodyContent) wipe our root and hand back a fresh,
   *  empty #lava-lamp-mount — a surviving (module-scoped) instance is then stale. */
  isMountedIn(mount: HTMLElement): boolean {
    return this.root.isConnected && mount.contains(this.root);
  }

  private isTypingTarget(t: EventTarget | null): boolean {
    return t instanceof HTMLElement && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable);
  }

  private start(): void {
    if (this.running) return;
    this.running = true;
    if (!document.hidden) this.resumeTicking();
  }

  private stop(): void {
    this.running = false;
    this.cancelTick();
  }

  /** (Re)start the tick from NOW — the time spent hidden/paused is not added to
   *  simT, so the lava carries on where it left off instead of jumping. */
  private resumeTicking(): void {
    this.cancelTick();
    if (this.tier === 'frozen') return; // a frozen device stays frozen (scroll-rise still redraws)
    this.lastNow = performance.now();
    this.scheduleTick();
  }

  /** Timer → one frame-aligned draw → next timer: the page wakes FRAME_MS
   *  apart instead of on every display refresh. */
  private scheduleTick(): void {
    this.tickTimer = window.setTimeout(() => {
      this.tickTimer = 0;
      this.rafId = requestAnimationFrame((now) => {
        this.rafId = 0;
        if (!this.running) return;
        this.simT += ((now - this.lastNow) / 1000) * this.cfg.animSpeed;
        this.lastNow = now;
        const t0 = performance.now();
        this.drawFrame();
        this.recordDrawCost(now, performance.now() - t0);
        if (this.tier !== 'frozen') this.scheduleTick();
      });
    }, this.tier === 'reduced' ? LAVA_TIER_FRAME_MS.reduced : LAVA_TIER_FRAME_MS.full);
  }

  /** Every LAVA_SAMPLE_SIZE ambient draws, re-judge the device from their
   *  median cost (continuously, so a phone that heats up mid-visit still steps
   *  down). Scroll-rise redraws are not sampled — they are the user's action. */
  private recordDrawCost(now: number, ms: number): void {
    if (now < this.sampleFrom) return;
    this.drawSamples.push(ms);
    if (this.drawSamples.length < LAVA_SAMPLE_SIZE) return;
    const med = median(this.drawSamples);
    this.drawSamples = [];
    const next = nextLavaTier(this.tier, med);
    if (next === this.tier) return;
    this.tier = next;
    this.root.dataset.lavaTier = next;
    verbose.init(`lavaLampBackground: redraw median ${med.toFixed(1)}ms → ${next}`, 'components/homepage/lavaLampBackground');
  }

  private cancelTick(): void {
    if (this.tickTimer) clearTimeout(this.tickTimer);
    this.tickTimer = 0;
    if (this.rafId) cancelAnimationFrame(this.rafId);
    this.rafId = 0;
  }

  /** Ambient frame: rebuild the drifting shapes WITHOUT the scroll-rise, then
   *  stretch them for the current rise (see applyRise). */
  private drawFrame(): void {
    const blobs = this.buildRestingBlobs();
    if (blobs.length !== this.pathEls.length) { this.renderFull(); return; }
    this.restingBlobs = blobs;
    this.applyRise();
  }

  /** The current animation phase with rise = 0 (no ceiling squash either —
   *  capRise is the identity at rise 0). */
  private buildRestingBlobs(): Blob[] {
    const rise = this.rise;
    this.rise = 0;
    try { return this.buildBlobs(); } finally { this.rise = rise; }
  }

  /**
   * The scroll-rise never changes a hill's SHAPE, only its height: a cluster
   * leaf is its resting dome stretched up from its base (rx and x are
   * rise-independent), a scatter blob is scaled evenly (its rx ∝ ry), and the
   * ceiling clamp only limits the stretch. So a scroll frame never recomputes
   * the wobble/spline maths (10–15ms a frame on a budget-phone CPU, which
   * halved the homepage's scroll frame rate there): it stretches each dome
   * about its base centre — as a transform, or on Gecko by rescaling the
   * cached control points (see RISE_BY_TRANSFORM). Both give the same hill.
   *
   * shapesChanged: the resting shapes were rebuilt (ambient tick / full render)
   * and the transform path must re-write `d`; scroll frames pass false.
   */
  private applyRise(shapesChanged = true): void {
    const rise = this.rise;
    const lift = 1 + 0.5 * rise;
    const risen: Blob[] = [];
    this.restingBlobs.forEach((b, i) => {
      const el = this.pathEls[i];
      let sx = 1;
      let sy = 1;
      if (rise > 0 && b.ry > 0) {
        if (b.riseGain !== undefined) {
          const ry1 = b.ry * (1 + rise * b.riseGain);
          sy = (b.capped ? capRise(b.ry, ry1, this.capRy, rise) : ry1) / b.ry;
        } else {
          sy = capRise(b.ry, b.ry * lift, this.capRy, rise) / b.ry;
          sx = sy;
        }
      }
      if (el && RISE_BY_TRANSFORM) {
        if (shapesChanged) el.setAttribute('d', b.d);
        if (sx === 1 && sy === 1) el.removeAttribute('transform'); // at rest: the plain path
        else el.setAttribute('transform', `matrix(${sx.toFixed(5)} 0 0 ${sy.toFixed(5)} ${(b.cx * (1 - sx)).toFixed(2)} ${(BASE_Y * (1 - sy)).toFixed(2)})`);
      } else {
        el?.setAttribute('d', sx === 1 && sy === 1 ? b.d : shapePath(b.shape, b.cx, sx, sy));
      }
      risen.push({ ...b, rx: b.rx * sx, ry: b.ry * sy });
    });
    this.lastBlobs = risen; // the skyline (smoke) reads the RISEN geometry
    // optional: the constructor's first renderFull runs before the smoke exists
    (this.smoke as LavaSmoke | undefined)?.follow(); // hills moved → re-clamp the clouds under them
  }

  /** Scroll-driven "rise": like the lava-lamp cycle, but every hill grows
   *  toward filling the viewport so scrolled text always sits over lava. */
  setRise(f: number): void {
    const next = clamp(f, 0, 1);
    if (next === this.rise) return;
    this.rise = next;
    this.smoke.setRise(next);
    this.redrawSoon();
  }

  /** Scroll-driven ceiling: the docked header's bottom edge in screen px.
   *  Capped blobs stop rising OVERSHOOT_PX above it, so the scrolled copy
   *  always sits over lava while a dark band survives at the very top.
   *  null = no ceiling (feed mode). */
  setCeiling(linePx: number | null): void {
    this.smoke.setCeiling(linePx);
    let next: number | null = null;
    if (linePx !== null) {
      const rect = this.root.querySelector('svg')?.getBoundingClientRect();
      if (rect) next = ceilingCapRy(rect.bottom, rect.width, rect.height, linePx, this.cfg.wobble);
    }
    if (next === this.capRy) return;
    this.capRy = next;
    this.redrawSoon();
  }

  /** Scroll-driven changes redraw on the NEXT frame even while animating:
   *  at FRAME_MS the tick alone would make the scroll-rise visibly step. This
   *  only costs anything while the user is actually scrolling. */
  private redrawSoon(): void {
    cancelAnimationFrame(this.riseRaf);
    this.riseRaf = requestAnimationFrame(() => {
      if (this.restingBlobs.length === this.pathEls.length && this.pathEls.length) this.applyRise(false);
      else this.drawFrame();
    });
  }

  private riseCluster(c: Cluster): Cluster {
    if (this.rise === 0) return c; // at rest: pixel-identical to the base art
    return { ...c, H: c.H + this.rise * this.riseDelta(c) };
  }

  /** viewBox units a cluster's height grows by at rise = 1. */
  private riseDelta(c: Cluster): number {
    // Hills BEHIND the text column rise ~1:1 with the scrolling copy (rise=1
    // ≈ 700px of scroll ≈ +760 viewBox units); hills outside the column
    // (e.g. the already-tall right mass) only drift. Weight = how much of
    // the cluster's span overlaps the copy column (~330..1200 viewBox x).
    // A cluster's riseAmount overrides the heuristic outright.
    let delta = c.riseAmount;
    if (delta === undefined) {
      const x0 = c.x - c.W;
      const x1 = c.x + c.W;
      const overlap = Math.max(0, Math.min(x1, 1200) - Math.max(x0, 330));
      const w = Math.min(1, overlap / Math.max(1, x1 - x0));
      delta = 760 * w + 110 * (1 - w);
    }
    return delta;
  }

  private animCluster(c: Cluster, ci: number): Cluster {
    const k = this.cfg.animAmt;
    if (this.simT === 0 || k === 0) return c;
    const per = 24 + (((ci * 9301 + 49297) % 233) / 233) * 26;
    const ph = ci * 1.7;
    const e = Math.sin((this.simT * 2 * Math.PI) / per + ph);
    const sway = Math.sin((this.simT * 2 * Math.PI) / (per * 1.9) + ph * 2.3);
    return {
      ...c,
      H: c.H * (1 + e * 0.55 * k),
      W: c.W * (1 - e * 0.45 * k),
      x: c.x + sway * 90 * k,
      stepX: c.stepX * (1 + sway * 0.4 * k),
    };
  }

  private gradStops(rng: Rng, damp: boolean): { pink: number; orange: number; aqua: number } {
    const ph = this.cfg.phase * (damp ? 0.4 : 1);
    const shift = () => (rng() - 0.5) * 2 * ph;
    const pink = clamp(this.cfg.pinkHold + shift() * 0.6, 0.0, 0.45);
    const orange = clamp(this.cfg.orangePos + shift(), pink + 0.08, 0.85);
    const aqua = clamp(this.cfg.aquaPos + shift() * 0.7, orange + 0.08, 0.985);
    return { pink, orange, aqua };
  }

  private buildBlobs(): Blob[] {
    const cfg = this.cfg;
    const blobs: Blob[] = [];
    const k = cfg.animAmt;
    cfg.clusters.forEach((cBase, ci) => {
      const cRisen = this.riseCluster(cBase);
      // riseCluster only changes H, and animCluster's factor is rng-free, so
      // this one ratio recovers each leaf's no-rise height from its risen one
      // (identical jitter, rng call order untouched)
      const restRatio = cBase.H / cRisen.H;
      const c = this.animCluster(cRisen, ci);
      const capped = cBase.riseCapped !== false;
      const rng = mulberry32(cfg.seed * 7919 + ci * 1013);
      for (let i = 0; i < c.n; i++) {
        const ry1 = c.H * Math.pow(1 - c.stepDown, i) * (1 + (rng() - 0.5) * 0.10);
        // rx from the UNCLAMPED ry1 (ry1/c.H is rise-independent): a blob held
        // at the ceiling keeps its resting width instead of narrowing
        const rx = c.W * Math.pow(ry1 / c.H, 0.75) * (1 + (rng() - 0.5) * 0.20);
        const x = c.x + c.stepX * i + (rng() - 0.5) * 2 * c.scatter;
        const ry = capped ? capRise(ry1 * restRatio, ry1, this.capRy, this.rise) : ry1;
        blobs.push({ ...dome(rng, x, rx, ry, cfg.wobble), id: `c${ci}-${i}`, capped, cx: x, rx, ry, riseGain: this.riseDelta(cBase) / cBase.H, ...this.gradStops(rng, false) });
      }
    });
    const bobX = (i: number) => (this.simT ? Math.sin(this.simT * 0.15 + i * 1.9) * 30 * k : 0);
    // scatter bumps swell only gently with the rise — big swells turned the
    // foreground into one flat mass that hid the layered hills behind
    const lift = 1 + 0.5 * this.rise;
    const bobY = (i: number) =>
      (this.simT ? 1 + 0.08 * k * Math.sin(this.simT * 0.21 + i * 2.7) : 1);
    // scatter blobs honour the ceiling too; rx scales with the clamped ry
    // (proportional — a held blob just stops swelling, never shrinks past rest)
    const capScatter = (ry1: number) => capRise(ry1 / lift, ry1, this.capRy, this.rise);
    const sRng = mulberry32(cfg.seed * 104729 + 17);
    const mid = Math.round(8 * cfg.scatterMul);
    const front = Math.round(12 * cfg.scatterMul);
    const tiny = Math.round(9 * cfg.scatterMul);
    const mids: Blob[] = [];
    for (let i = 0; i < mid; i++) {
      const ry = capScatter((140 + sRng() * 180) * bobY(i) * lift);
      const rx = ry * (1.3 + sRng() * 1.9);
      const x = 560 + sRng() * 390 + bobX(i);
      mids.push({ ...dome(sRng, x, rx, ry, cfg.wobble), id: `m${i}`, capped: true, cx: x, rx, ry, ...this.gradStops(sRng, true) });
    }
    const firstN = cfg.clusters[0] ? cfg.clusters[0].n : 0;
    blobs.splice(firstN, 0, ...mids);
    for (let i = 0; i < front; i++) {
      const ry = capScatter((70 + sRng() * 130) * bobY(i + 40) * lift);
      const rx = ry * (1.3 + sRng() * 1.9);
      const x = -80 + sRng() * 1780 + bobX(i + 40);
      blobs.push({ ...dome(sRng, x, rx, ry, cfg.wobble), id: `f${i}`, capped: true, cx: x, rx, ry, ...this.gradStops(sRng, true) });
    }
    for (let i = 0; i < tiny; i++) {
      const ry = capScatter((45 + sRng() * 65) * bobY(i + 80) * lift);
      const rx = ry * (1.3 + sRng() * 1.9);
      const x = -80 + sRng() * 1780 + bobX(i + 80);
      blobs.push({ ...dome(sRng, x, rx, ry, cfg.wobble), id: `t${i}`, capped: true, cx: x, rx, ry, ...this.gradStops(sRng, true) });
    }
    this.lastBlobs = blobs;
    return blobs;
  }

  /** Screen-px y of the lava's top edge at each screen-px x — the smoke layer
   *  keeps its clouds beneath it. Each blob is a dome (half-ellipse on the
   *  baseline); same viewBox→screen mapping as ceilingCapRy (xMidYMax slice). */
  private skyline(xs: number[]): number[] {
    const rect = this.root.querySelector('svg')?.getBoundingClientRect();
    if (!rect) return xs.map(() => window.innerHeight);
    const scale = Math.max(rect.width / VW, rect.height / VH);
    if (scale <= 0) return xs.map(() => window.innerHeight);
    const mid = rect.left + rect.width / 2;
    return xs.map((sx) => {
      const xv = VW / 2 + (sx - mid) / scale;
      let top = 0;
      for (const b of this.lastBlobs) {
        const t = (xv - b.cx) / b.rx;
        if (t > -1 && t < 1) top = Math.max(top, b.ry * Math.sqrt(1 - t * t));
      }
      return rect.bottom - top * scale;
    });
  }

  private renderFull(): void {
    const blobs = this.buildRestingBlobs();
    let defs = '';
    let paths = '';
    blobs.forEach((b, i) => {
      defs += `<linearGradient id="lava-g${i}" x1="0" y1="0" x2="0" y2="1">`
        + `<stop offset="0" stop-color="var(--hyperlit-pink)"/>`
        + (b.pink > 0.01 ? `<stop offset="${b.pink.toFixed(2)}" stop-color="var(--hyperlit-pink)"/>` : '')
        + `<stop offset="${b.orange.toFixed(2)}" stop-color="var(--hyperlit-orange)"/>`
        + `<stop offset="${b.aqua.toFixed(2)}" stop-color="var(--hyperlit-aqua)"/>`
        + `<stop offset="1" stop-color="${BASE_BLUSH}"/>`
        + `</linearGradient>`;
      paths += `<path d="${b.d}" fill="url(#lava-g${i})" data-lava="${b.id}" data-lava-capped="${b.capped ? 1 : 0}"/>`;
    });
    this.root.innerHTML =
      `<svg viewBox="0 0 ${VW} ${VH}" preserveAspectRatio="xMidYMax slice"><defs>${defs}</defs>${paths}</svg>`;
    this.pathEls = Array.from(this.root.querySelectorAll('path'));
    this.restingBlobs = blobs;
    this.applyRise();
  }

  /* ---------- hidden adjuster (Shift+L) ---------- */

  private toggleAdjuster(): void {
    if (this.adjuster) {
      this.adjuster.remove();
      this.adjuster = null;
      return;
    }
    const panel = document.createElement('div');
    panel.className = 'lava-adjuster';
    panel.innerHTML =
      `<strong>lava${this.reducedMotion ? ' (reduced motion: gentle mode)' : ''}</strong>`
      + this.sliderRow('speed', 0.2, 4, 0.1, this.cfg.animSpeed)
      + this.sliderRow('amount', 0, 1, 0.05, this.cfg.animAmt)
      + this.sliderRow('wobble', 0, 0.06, 0.005, this.cfg.wobble)
      + this.sliderRow('phase', 0, 0.4, 0.02, this.cfg.phase)
      + `<div><button type="button" data-act="animate">${this.running ? '⏸ pause' : '▶ animate'}</button>`
      + `<button type="button" data-act="reroll">🎲 re-roll</button>`
      + `<button type="button" data-act="copy">copy settings</button></div>`;
    document.body.appendChild(panel);
    // lava sliders only — the smoke section (appended below) wires its own
    panel.querySelectorAll('input[type=range]').forEach(el => {
      el.addEventListener('input', () => {
        const input = el as HTMLInputElement;
        const key = input.dataset.key as 'animSpeed' | 'animAmt' | 'wobble' | 'phase';
        this.cfg[key] = parseFloat(input.value);
        if (key === 'wobble' || key === 'phase') this.renderFull();
      });
    });
    const animate = panel.querySelector('[data-act="animate"]');
    animate?.addEventListener('click', () => {
      // explicit user action — overrides prefers-reduced-motion AND a slow-device freeze
      if (this.running) this.stop();
      else { this.tier = 'full'; this.drawSamples = []; this.root.dataset.lavaTier = 'full'; this.start(); }
      animate.textContent = this.running ? '⏸ pause' : '▶ animate';
    });
    const reroll = panel.querySelector('[data-act="reroll"]');
    reroll?.addEventListener('click', () => {
      this.cfg.seed = Math.floor(Math.random() * 100000);
      this.renderFull();
    });
    const copy = panel.querySelector('[data-act="copy"]');
    copy?.addEventListener('click', () => {
      void navigator.clipboard.writeText(JSON.stringify(this.cfg, null, 2));
    });
    this.smoke.appendControls(panel);
    this.adjuster = panel;
  }

  private sliderRow(label: string, min: number, max: number, step: number, value: number): string {
    const key = { speed: 'animSpeed', amount: 'animAmt', wobble: 'wobble', phase: 'phase' }[label];
    return `<label>${label}<input type="range" data-key="${key}" min="${min}" max="${max}" step="${step}" value="${value}"></label>`;
  }
}

let instance: LavaLampBackground | null = null;

export function initLavaLampBackground(cfg: Partial<LavaCfg> = {}): void {
  const mount = document.getElementById('lava-lamp-mount');
  if (!mount) return; // page doesn't want the lava background
  // Re-entrant / self-healing (like containerDragger's "re-init clears stale state"):
  // the singleton survives SPA body swaps, but its SVG doesn't. If the old instance's
  // root was wiped (or the mount replaced), rebuild against the fresh mount instead of
  // no-op'ing — otherwise a return to home ("back button") leaves the mount empty HTML.
  if (instance) {
    if (instance.isMountedIn(mount)) return; // still alive & attached — keep it
    instance.destroy();                      // stale — mount was swapped out from under it
    instance = null;
  }
  instance = new LavaLampBackground(mount, { ...DEFAULT_CFG, ...cfg });
}

export function destroyLavaLampBackground(): void {
  instance?.destroy();
  instance = null;
}

/** Scroll hook (homepageHero): 0 = resting art, 1 = hills fully risen. */
export function setLavaRise(f: number): void {
  instance?.setRise(f);
}

/** Scroll hook (homepageHero): the header's bottom edge in screen px — capped
 *  blobs rise at most OVERSHOOT_PX above it. null clears the ceiling. */
export function setLavaCeiling(linePx: number | null): void {
  instance?.setCeiling(linePx);
}
