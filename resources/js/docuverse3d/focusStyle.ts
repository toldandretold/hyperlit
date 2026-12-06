/**
 * Who stands out and who fades — PURE (tests/javascript/docuverse3d/focusStyle.test.js).
 *
 * Two independent reasons to fade a work:
 *   - JOURNAL FOCUS (/3d/j/{slug}): the journal's articles are lit, everything
 *     else ghosts out ("Fade others", default on) — the old highlight only
 *     brightened members in their own colour, which read as nothing at all.
 *   - YEAR FILTER: works outside the slider's range fade. Yearless works are
 *     never filtered (we don't know, so we don't hide).
 * An edge stays strong only if both ends are inside the year range and, under
 * journal focus, at least one end is a member — so the journal's own
 * citations draw in full, the rest of the docuverse as a faint web.
 */

import { numericYear } from './layout';
import type { DocNode } from './types';

export type NodeState = 'lit' | 'normal' | 'faded';

export interface FocusState {
  focusSet: ReadonlySet<string>;
  fadeOthers: boolean;
  yearMin: number | null; // null = unbounded
  yearMax: number | null;
}

export interface NodeVisual {
  state: NodeState;
  inYear: boolean;
  /** Draw the glow shell (a journal member inside the year range). */
  halo: boolean;
}

export function inYearRange(node: Pick<DocNode, 'year'>, s: Pick<FocusState, 'yearMin' | 'yearMax'>): boolean {
  const y = numericYear(node.year);
  if (y === null) return true;
  if (s.yearMin !== null && y < s.yearMin) return false;
  if (s.yearMax !== null && y > s.yearMax) return false;
  return true;
}

export function nodeVisual(node: Pick<DocNode, 'id' | 'year'>, s: FocusState): NodeVisual {
  const inYear = inYearRange(node, s);
  const member = s.focusSet.has(node.id);
  if (!inYear) return { state: 'faded', inYear, halo: false };
  if (s.focusSet.size === 0) return { state: 'normal', inYear, halo: false };
  if (member) return { state: 'lit', inYear, halo: true };
  return { state: s.fadeOthers ? 'faded' : 'normal', inYear, halo: false };
}

export function edgeFaded(a: NodeVisual, b: NodeVisual, s: FocusState): boolean {
  if (!a.inYear || !b.inYear) return true;
  if (s.focusSet.size === 0 || !s.fadeOthers) return false;
  return a.state !== 'lit' && b.state !== 'lit';
}

/** Min/max publication year on the map (null when nothing is dated). */
export function yearExtent(nodes: Pick<DocNode, 'year'>[]): { min: number; max: number } | null {
  let min = Infinity;
  let max = -Infinity;
  nodes.forEach((n) => {
    const y = numericYear(n.year);
    if (y === null) return;
    if (y < min) min = y;
    if (y > max) max = y;
  });
  return Number.isFinite(min) ? { min, max } : null;
}
