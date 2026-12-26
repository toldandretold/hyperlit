// @vitest-environment jsdom
/**
 * GUARDRAIL: a read-mode HEAL is pushed to the server only for a book this browser
 * may edit (syncQueue/healSyncGate.ts).
 *
 * The bug it pins: ~1/3 of imported books store footnote numbers in DEFINITION
 * order while the reader numbers by REFERENCE order, so every reader's browser
 * renumbered, queued a node sync, and got a 403 — on every load, for every reader
 * (found via the security event log: anonymous `access.book_denied`, op: write, on
 * Capital and Lenin). The refused batch then sat as 'failed' and blocked the retry
 * queue. The local heal must still happen (it keeps the integrity check quiet); only
 * the PUSH is gated.
 *
 * And the gate must never touch an edit: `canUserEditBook` says false on any error,
 * so gating `source: 'edit'` would drop an owner's real work on a network blip.
 */
import { describe, it, expect, beforeEach, vi } from 'vitest';

const { canUserEditBook } = vi.hoisted(() => ({ canUserEditBook: vi.fn() }));

vi.mock('../../../resources/js/utilities/auth/permissions', () => ({ canUserEditBook }));
vi.mock('../../../resources/js/postgreSQL.js', () => ({ syncIndexedDBtoPostgreSQL: vi.fn() }));
vi.mock('../../../resources/js/components/editIndicator.js', () => ({ glowCloudOrange: vi.fn() }));
vi.mock('../../../resources/js/integrity/reporter', () => ({
  reportIntegrityFailure: vi.fn(),
  reportServerError: vi.fn(),
}));
vi.mock('../../../resources/js/footnotes/FootnoteNumberingService', () => ({
  rebuildAndRenumber: vi.fn(),
  getDisplayNumber: vi.fn(),
}));
vi.mock('../../../resources/js/utilities/auth', () => ({ refreshCsrfToken: vi.fn() }));

import { installFreshIndexedDB, seedStore, readOne } from './idbHarness.js';
import { batchUpdateIndexedDBRecords, initNodeBatchDependencies } from '../../../resources/js/indexedDB/nodes/batch';
import { pendingSyncs, initSyncQueueDependencies } from '../../../resources/js/indexedDB/syncQueue/queue';
import { mayPushHeal, __resetHealSyncGateForTests } from '../../../resources/js/indexedDB/syncQueue/healSyncGate';

const STORED =
  '<p id="100" data-node-id="bookA-n100">Ein Satz'
  + '<sup fn-count-id="146" id="Fn146"><a class="footnote-ref" href="#Fn146">146</a></sup></p>';
// What the renumber leaves in the DOM: same prose, reference-order number.
const RENUMBERED = 'Ein Satz<sup fn-count-id="5" id="Fn146"><a class="footnote-ref" href="#Fn146">5</a></sup>';

async function seedAndRender() {
  await seedStore('nodes', [{
    book: 'bookA', startLine: 100, chunk_id: 1, node_id: 'bookA-n100',
    content: STORED, footnotes: [], citations: [], hyperlights: [], hypercites: [],
  }]);
  document.body.innerHTML = `
    <div class="main-content" id="bookA"><div class="chunk" data-chunk-id="1">
      <p id="100" data-node-id="bookA-n100">${RENUMBERED}</p>
    </div></div>`;
}

describe('read-mode heals are pushed only for books this browser may edit', () => {
  beforeEach(() => {
    installFreshIndexedDB();
    document.body.innerHTML = '';
    pendingSyncs.clear();
    canUserEditBook.mockReset();
    __resetHealSyncGateForTests();
    initSyncQueueDependencies({ debouncedMasterSync: vi.fn() });
    initNodeBatchDependencies({ book: 'bookA' });
  });

  it('a READER heals locally but queues nothing for the server', async () => {
    canUserEditBook.mockResolvedValue(false);
    await seedAndRender();

    await batchUpdateIndexedDBRecords([{ id: '100' }]); // default source = heal

    // Local copy healed (the integrity check compares DOM to this)…
    expect((await readOne('nodes', ['bookA', 100])).content).toContain('fn-count-id="5"');
    // …but nothing on its way to a server that would 403 it.
    expect(pendingSyncs.has('nodes-bookA-100')).toBe(false);
  });

  it('POSITIVE: the book\'s EDITOR still pushes the heal', async () => {
    canUserEditBook.mockResolvedValue(true);
    await seedAndRender();

    await batchUpdateIndexedDBRecords([{ id: '100' }]);

    expect(pendingSyncs.get('nodes-bookA-100')?.data?.content).toContain('fn-count-id="5"');
  });

  it('an EDIT is never gated, even when the permission answer is no', async () => {
    // canUserEditBook answers false on a network error; an owner's real edit must
    // still queue (the server is the one that decides).
    canUserEditBook.mockResolvedValue(false);
    await seedAndRender();

    await batchUpdateIndexedDBRecords([{ id: '100' }], { source: 'edit' });

    expect(pendingSyncs.has('nodes-bookA-100')).toBe(true);
    expect(canUserEditBook).not.toHaveBeenCalled();
  });

  it('a permission check that throws means "keep it local", never a push', async () => {
    canUserEditBook.mockRejectedValue(new Error('offline'));
    expect(await mayPushHeal('bookA')).toBe(false);
    expect(await mayPushHeal(null)).toBe(false);
  });
});
