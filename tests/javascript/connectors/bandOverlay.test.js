/**
 * Band overlay (connectors/bandOverlay.ts) — the /q/ connector extracted so /q/, the
 * mega-reader's in-frame rail and its cross-column bands share ONE renderer.
 *
 * Pins: the pure S-curve geometry, off-screen culling, degenerate-band refusal, the
 * per-frame cap, state classes, and that destroy() actually removes what it installed
 * (the original never detached anything — every /q/ cascade collapse leaked listeners).
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { bandGeometry, isPairOffscreen, createBandOverlay, insetEnd, MIN_END } from '../../../resources/js/connectors/bandOverlay';

const rect = (top, bottom, left = 0, right = 0) => ({ top, bottom, left, right, width: right - left, height: bottom - top });

describe('bandGeometry', () => {
  it('builds an S-curve band with control points at 38% of the gap', () => {
    const g = bandGeometry(0, 100, 10, 30, 50, 80);
    expect(g).not.toBeNull();
    expect(g.top).toBe('M 0 10 C 38 10, 62 50, 100 50');
    expect(g.bottom).toBe('M 0 30 C 38 30, 62 80, 100 80');
    expect(g.band.startsWith('M 0 10')).toBe(true);
    expect(g.band.endsWith('Z')).toBe(true);
  });

  it('refuses a gap too narrow to draw in', () => {
    expect(bandGeometry(0, 10, 0, 20, 0, 20)).toBeNull();
  });

  it('refuses an end collapsed to under 2px', () => {
    expect(bandGeometry(0, 100, 10, 11, 0, 20)).toBeNull();
    expect(bandGeometry(0, 100, 0, 20, 5, 6)).toBeNull();
  });
});

describe('insetEnd', () => {
  it('insets a tall end on both sides', () => {
    expect(insetEnd(100, 140, 4)).toEqual([104, 136]);
  });
  it('never shrinks an end below MIN_END — grows it about its centre instead', () => {
    // A ~10px footnote marker: inset 4 left 2px, and the band was dropped as degenerate.
    const [t, b] = insetEnd(300, 310, 4);
    expect(b - t).toBe(MIN_END);
    expect((t + b) / 2).toBe(305);
  });
});

describe('isPairOffscreen', () => {
  it('culls only when BOTH ends are above, or both below', () => {
    expect(isPairOffscreen(-50, -10, -40, -5, 500)).toBe(true);
    expect(isPairOffscreen(600, 650, 700, 720, 500)).toBe(true);
    // one end visible: still drawn (clamped to the edge)
    expect(isPairOffscreen(-50, -10, 100, 140, 500)).toBe(false);
    expect(isPairOffscreen(600, 650, 100, 140, 500)).toBe(false);
  });
});

describe('createBandOverlay', () => {
  let svg;
  let rafQueue;

  beforeEach(() => {
    rafQueue = [];
    vi.spyOn(window, 'requestAnimationFrame').mockImplementation((cb) => { rafQueue.push(cb); return rafQueue.length; });
    vi.spyOn(window, 'cancelAnimationFrame').mockImplementation(() => {});
    svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    document.body.appendChild(svg);
    svg.getBoundingClientRect = () => rect(0, 500, 0, 1000);
  });

  afterEach(() => {
    vi.restoreAllMocks();
    svg.remove();
  });

  const flush = () => { const q = rafQueue.splice(0); q.forEach((cb) => cb(0)); };

  it('draws one band + two edges per visible pair, with state classes', () => {
    const provide = () => ({
      leftX: 100, rightX: 300,
      pairs: [
        { id: 'a', a: rect(10, 40), b: rect(20, 60), state: 'active' },
        { id: 'b', a: rect(-100, -60), b: rect(-80, -50) }, // both above: culled
      ],
    });
    createBandOverlay(svg, provide, { classPrefix: 'x' });
    flush();
    expect(svg.querySelectorAll('path.x-band').length).toBe(1);
    expect(svg.querySelectorAll('path.x-path').length).toBe(2);
    expect(svg.querySelector('path.x-band').getAttribute('class')).toBe('x-band is-active');
    expect(svg.querySelector('path.x-band').getAttribute('data-band-id')).toBe('a');
  });

  it('caps the bands drawn per frame', () => {
    const pairs = Array.from({ length: 10 }, (_, i) => ({ id: String(i), a: rect(i * 40, i * 40 + 20), b: rect(i * 40, i * 40 + 20) }));
    createBandOverlay(svg, () => ({ leftX: 0, rightX: 200, pairs }), { maxBands: 3 });
    flush();
    expect(svg.querySelectorAll('path.band-band').length).toBe(3);
  });

  it('draws nothing when the provider has nothing', () => {
    createBandOverlay(svg, () => null);
    flush();
    expect(svg.childNodes.length).toBe(0);
  });

  it('destroy() removes its scroll/resize listeners and clears the svg', () => {
    const pane = document.createElement('div');
    const add = vi.spyOn(pane, 'addEventListener');
    const remove = vi.spyOn(pane, 'removeEventListener');
    const overlay = createBandOverlay(svg, () => ({ leftX: 0, rightX: 200, pairs: [{ id: 'a', a: rect(0, 30), b: rect(0, 30) }] }), { listenTo: [pane] });
    flush();
    expect(svg.childNodes.length).toBeGreaterThan(0);
    const addedTypes = add.mock.calls.map((c) => c[0]).sort();
    overlay.destroy();
    const removedTypes = remove.mock.calls.map((c) => c[0]).sort();
    expect(removedTypes).toEqual(addedTypes);
    expect(svg.childNodes.length).toBe(0);
    // A redraw after destroy is inert.
    overlay.redraw();
    expect(rafQueue.length).toBe(0);
  });

  it('still draws a band for a ~10px footnote marker', () => {
    createBandOverlay(svg, () => ({ leftX: 100, rightX: 300, pairs: [{ id: 'fn', a: rect(300, 310), b: rect(80, 200) }] }));
    flush();
    expect(svg.querySelectorAll('path.band-band').length).toBe(1);
  });

  it('grows the band out of the anchor\'s own line and on into the target\'s — one ribbon', () => {
    createBandOverlay(svg, () => ({
      leftX: 100, rightX: 300,
      pairs: [{
        id: 'a', a: rect(10, 80), b: rect(20, 160),
        leader: { x: 40, top: 50, bottom: 80 }, // the anchor's LAST line
        trailer: { x: 420, top: 120, bottom: 150 }, // the target's FIRST line
      }],
    }), { classPrefix: 'x', inset: 2 });
    flush();
    expect(svg.querySelectorAll('path.x-leader').length).toBe(0); // no separate connector line
    const d = svg.querySelector('path.x-band').getAttribute('d');
    // Starts at the end of the anchor's line, flat to the column edge, then the curve…
    expect(d.startsWith('M 40 52 L 100 52 C')).toBe(true);
    // …and runs flat on into the target's first line before closing back.
    expect(d).toContain('300 122 L 420 122 L 420 148 L 300 148 C');
    expect(d.endsWith('L 40 78 Z')).toBe(true);
  });

  it('a band whose anchor is scrolled off-screen still runs off the edge towards it', () => {
    createBandOverlay(svg, () => ({ leftX: 100, rightX: 300, pairs: [{ id: 'a', a: rect(600, 640), b: rect(20, 60) }] }));
    flush();
    expect(svg.querySelectorAll('path.band-band').length).toBe(1);
  });

  it('no flat run when the anchor already reaches the band', () => {
    createBandOverlay(svg, () => ({
      leftX: 100, rightX: 300,
      pairs: [{ id: 'a', a: rect(10, 40), b: rect(20, 60), leader: { x: 99, top: 10, bottom: 40 } }],
    }), { classPrefix: 'x' });
    flush();
    expect(svg.querySelector('path.x-band').getAttribute('d').startsWith('M 100 ')).toBe(true);
  });

  it('draws nothing for a column scrolled out of the clip window', () => {
    createBandOverlay(svg, () => ({
      leftX: 100, rightX: 300, clipX: { min: 150, max: 900 },
      pairs: [{ id: 'a', a: rect(10, 40), b: rect(20, 60) }],
    }));
    flush();
    expect(svg.childNodes.length).toBe(0);
  });
});
