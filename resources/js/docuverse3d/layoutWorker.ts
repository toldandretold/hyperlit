/**
 * Runs the citation-gravity simulation off the main thread (a 20k-node map
 * takes several seconds to cool) and streams position frames back, so the
 * scene can animate the map settling instead of freezing the tab.
 *
 * in:  { payload, shared, spread?, start?: Float32Array, alpha?: number }
 * out: { positions: Float32Array, done: boolean }   (positions transferred)
 */

import { createDocuverseSimulation } from './layout';
import type { DocuversePayload } from './types';

interface LayoutRequest {
  payload: DocuversePayload;
  shared: boolean;
  spread?: number;
  start?: Float32Array;
  alpha?: number;
}

const FRAME_EVERY = 4; // ticks per posted frame

self.onmessage = (event: MessageEvent<LayoutRequest>): void => {
  const { payload, shared, spread, start, alpha } = event.data;
  const sim = createDocuverseSimulation(payload, { shared, spread }, start, alpha !== undefined ? { alpha } : undefined);
  let ticks = 0;
  while (!sim.done) {
    sim.tick();
    if (++ticks % FRAME_EVERY === 0) {
      const frame = sim.positions.slice();
      (self as unknown as Worker).postMessage({ positions: frame, done: false }, [frame.buffer]);
    }
  }
  const final = sim.positions.slice();
  (self as unknown as Worker).postMessage({ positions: final, done: true }, [final.buffer]);
};
