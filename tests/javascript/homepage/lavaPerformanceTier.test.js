/**
 * The lava-lamp background adapts to the device by timing its own redraws:
 * 10fps normally, 8fps on a slow device, frozen on a very slow one (frozen hills
 * still rise with scroll). nextLavaTier is the whole decision; these pin its
 * thresholds and the step-down-only rule that keeps it from flickering.
 * Thresholds come from measured medians: ~2.4ms on an M1 Pro, ~10ms with the
 * CPU throttled 4×, ~15ms at 6×.
 */
import { describe, it, expect } from 'vitest';
import {
  nextLavaTier,
  LAVA_REDUCED_ABOVE_MS,
  LAVA_FROZEN_ABOVE_MS,
  LAVA_TIER_FRAME_MS,
} from '../../../resources/js/components/homepage/lavaLampBackground';

describe('nextLavaTier', () => {
  it('keeps a fast device at full speed', () => {
    expect(nextLavaTier('full', 2.4)).toBe('full');
    expect(nextLavaTier('full', LAVA_REDUCED_ABOVE_MS)).toBe('full'); // boundary is inclusive
  });

  it('drops a mid-range device to the reduced (8fps) tier', () => {
    expect(nextLavaTier('full', 10)).toBe('reduced');
    expect(nextLavaTier('full', LAVA_FROZEN_ABOVE_MS)).toBe('reduced');
  });

  it('freezes a very slow device', () => {
    expect(nextLavaTier('full', 15)).toBe('frozen');
    expect(nextLavaTier('reduced', 15)).toBe('frozen');
  });

  it('only ever steps DOWN — a fast sample never speeds a slowed device back up', () => {
    expect(nextLavaTier('reduced', 1)).toBe('reduced');
    expect(nextLavaTier('frozen', 1)).toBe('frozen');
    expect(nextLavaTier('frozen', 8)).toBe('frozen');
  });

  it('runs at 10fps and 8fps — never below the 8fps floor', () => {
    expect(LAVA_TIER_FRAME_MS.full).toBe(100);
    expect(LAVA_TIER_FRAME_MS.reduced).toBe(125);
  });
});
