/**
 * Journal focus + year filter styling (resources/js/docuverse3d/focusStyle.ts).
 * The old highlight only brightened a journal's articles in their own colour
 * and read as nothing at all — members must be LIT and, with "Fade others",
 * everything else must fade.
 */
import { describe, it, expect } from 'vitest';
import { nodeVisual, edgeFaded, inYearRange, yearExtent } from '../../../resources/js/docuverse3d/focusStyle';

const state = (over = {}) => ({ focusSet: new Set(), fadeOthers: true, yearMin: null, yearMax: null, ...over });

describe('nodeVisual', () => {
  it('lights journal members with a halo and fades the rest', () => {
    const s = state({ focusSet: new Set(['m']) });
    expect(nodeVisual({ id: 'm', year: 2010 }, s)).toEqual({ state: 'lit', inYear: true, halo: true });
    expect(nodeVisual({ id: 'x', year: 2010 }, s).state).toBe('faded');
  });

  it('"Fade others" off leaves non-members normal (members still lit)', () => {
    const s = state({ focusSet: new Set(['m']), fadeOthers: false });
    expect(nodeVisual({ id: 'x', year: null }, s).state).toBe('normal');
    expect(nodeVisual({ id: 'm', year: null }, s).state).toBe('lit');
  });

  it('an empty focus set fades nothing', () => {
    expect(nodeVisual({ id: 'x', year: 1990 }, state()).state).toBe('normal');
  });

  it('the year filter fades out-of-range works, members included, but never yearless ones', () => {
    const s = state({ focusSet: new Set(['m']), yearMin: 2000, yearMax: 2020 });
    expect(nodeVisual({ id: 'm', year: 1990 }, s)).toEqual({ state: 'faded', inYear: false, halo: false });
    expect(nodeVisual({ id: 'm', year: null }, s).state).toBe('lit');
    expect(inYearRange({ year: '2005' }, s)).toBe(true);
    expect(inYearRange({ year: 2021 }, s)).toBe(false);
  });
});

describe('edgeFaded', () => {
  it('under journal focus, only edges touching a member stay strong', () => {
    const s = state({ focusSet: new Set(['m']) });
    const m = nodeVisual({ id: 'm', year: null }, s);
    const x = nodeVisual({ id: 'x', year: null }, s);
    const y = nodeVisual({ id: 'y', year: null }, s);
    expect(edgeFaded(m, x, s)).toBe(false);
    expect(edgeFaded(x, y, s)).toBe(true);
  });

  it('an edge with an out-of-range end fades even when touching a member', () => {
    const s = state({ focusSet: new Set(['m']), yearMin: 2000 });
    const m = nodeVisual({ id: 'm', year: 2010 }, s);
    const old = nodeVisual({ id: 'o', year: 1850 }, s);
    expect(edgeFaded(m, old, s)).toBe(true);
  });

  it('no focus, no filter: nothing fades', () => {
    const s = state();
    const a = nodeVisual({ id: 'a', year: 1900 }, s);
    const b = nodeVisual({ id: 'b', year: 2000 }, s);
    expect(edgeFaded(a, b, s)).toBe(false);
  });
});

describe('yearExtent', () => {
  it('spans the dated works and is null when nothing is dated', () => {
    expect(yearExtent([{ year: 1867 }, { year: '2014' }, { year: null }])).toEqual({ min: 1867, max: 2014 });
    expect(yearExtent([{ year: null }, { year: '' }])).toBeNull();
  });
});
