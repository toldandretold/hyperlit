/**
 * "Only texts in Hyperlit" — PURE (tests/javascript/docuverse3d/heldOnly.test.js).
 *
 * Drops every CITATION node (kind 'canonical': a verified reference with no
 * source material here) and the edges that touch them, leaving the map of
 * texts we actually hold and how they link to each other. Works left with no
 * link are dropped too — the docuverse only ever draws connected works
 * (DocuverseController), and a citations-only article would float alone.
 * The journal's lit set is narrowed to what survives.
 */

import type { DocuversePayload } from './types';

export function heldOnly(payload: DocuversePayload): DocuversePayload {
  const held = new Set(payload.nodes.filter((n) => n.kind !== 'canonical').map((n) => n.id));
  const edges = payload.edges.filter((e) => held.has(e.source) && held.has(e.target));
  const connected = new Set<string>();
  edges.forEach((e) => {
    connected.add(e.source);
    connected.add(e.target);
  });
  // The single focused book (/3d/{book}) always stays, even if isolated here.
  if (payload.focus && held.has(payload.focus)) connected.add(payload.focus);
  return {
    ...payload,
    nodes: payload.nodes.filter((n) => connected.has(n.id)),
    edges,
    focusSet: payload.focusSet?.filter((id) => connected.has(id)),
  };
}
