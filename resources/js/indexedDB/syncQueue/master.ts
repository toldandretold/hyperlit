/**
 * Master Sync Module
 * Handles the main synchronization logic from IndexedDB to PostgreSQL
 */

import { openDatabase } from '../core/connection';
import { debounce } from '../../utilities/debounce';
import { toPublicNode, isSyntheticFeedBook } from '../core/utilities';
import { pendingSyncs } from './queue';
import { refreshCsrfToken } from '../../utilities/auth/index';
// Pure helper extracted so the cross-book filter + fallback can be unit-tested
// in isolation. Tests: tests/javascript/indexedDB/master.test.js
import { filterFreshNodesForBook } from './freshNodeFilter';
// Per-book sync serialization, extracted for unit testing (tests/javascript/indexedDB/bookSyncChain.test.js)
import { runSerializedPerKey } from './bookSyncChain';
// Lost-ACK self-conflict content check, extracted for unit testing
// (tests/javascript/indexedDB/selfConflictContentCheck.test.js)
import { isLostAckSelfConflict } from './selfConflictContentCheck';
import type { ConflictNodeInput } from './selfConflictContentCheck';
// Sent sync-token ledger: proves a STALE_DATA 409 is our own committed-but-lost write
// even when local content kept changing after it (where the content check can't).
// Tests: tests/javascript/indexedDB/sentSyncTokens.test.js
import { generateSyncToken, recordSentSyncToken, hasSentSyncToken } from './sentSyncTokens';
import { advanceBaseTimestamp, raiseLocalLibraryTimestamp } from '../core/library';
import { log } from '../../utilities/logger';
import { whenNewBookEstablished } from '../../utilities/newBookEstablished';
import { isPendingNewBook, clearPendingNewBook } from '../../utilities/pendingNewBook';
import { asBookId } from '../types';
// E2EE seam (docs/e2ee.md): registry is a zero-import leaf (cheap sync check);
// the transform module is dynamic-imported only when a book is actually encrypted.
import { isBookEncrypted } from '../../e2ee/registry';

export { filterFreshNodesForBook };

import type {
  BookId,
  HistoryLogEntry,
  LibraryRecord,
  FootnoteRecord,
  BibliographyRecord,
  HyperciteRecord,
  HyperlightRecord,
  NodeRecord,
  PublicNode,
  SyncQueueItem,
  SyncRecordData,
} from '../types';

interface MasterSyncDeps {
  book: BookId | null | undefined;
  glowCloudGreen?: (opts?: unknown) => void;
  glowCloudRed?: (opts?: unknown) => void;
  glowCloudLocalSave?: () => void;
}

/** The updates/deletions payload executeSyncPayload flattens onto the wire. */
export interface SyncPayloadInput {
  book: BookId;
  /** Optimistic-concurrency token — the server version this client last knew. The server
   *  409s if its current timestamp is newer than this. See LibraryRecord.base_timestamp. */
  base_timestamp?: number;
  updates: {
    nodes: Array<NodeRecord | PublicNode>;
    hypercites?: HyperciteRecord[];
    hyperlights?: HyperlightRecord[];
    footnotes?: FootnoteRecord[];
    bibliography?: BibliographyRecord[];
    library?: LibraryRecord | null;
  };
  deletions: {
    nodes: SyncRecordData[];
    hyperlights?: SyncRecordData[];
    hypercites?: SyncRecordData[];
    footnotes?: SyncRecordData[];
    bibliography?: SyncRecordData[];
  };
}

// Dependencies that will be injected
let book: MasterSyncDeps['book'];
let glowCloudGreen: MasterSyncDeps['glowCloudGreen'];
let glowCloudRed: MasterSyncDeps['glowCloudRed'];
let glowCloudLocalSave: MasterSyncDeps['glowCloudLocalSave'];

// Per-book count of CONSECUTIVE 5xx sync failures. A single 5xx usually succeeds on retry
// (→ transient toast), but a persistent run means the backend is genuinely down (→ the
// serious blackBox/report modal). Reset on any success or non-5xx outcome.
const _serverErrorStreak = new Map<BookId, number>();
const SERVER_ERROR_MODAL_THRESHOLD = 2;

// Serialize unified syncs per book. The debounce does NOT await its async body, so a second
// drain can run syncItemsForBook for the same book while the first is still awaiting the network.
// Both would then read base_timestamp before either advances it, and the first to land ratchets
// the server clock past the other's stale base → a false "Book out of date" 409. Chaining each
// book's sync onto the previous guarantees a drain reads base_timestamp only AFTER the prior
// drain wrote it. Keyed by book so different books (and sub-books) still sync in parallel.
const _bookSyncChain = new Map<BookId, Promise<unknown>>();

// Highest server_timestamp this client has been ACKed for, per book (session-scoped).
// Lets a 409 STALE_DATA distinguish a SELF-conflict — the server's current timestamp is one
// WE ourselves produced, our sync's base merely lagged behind a rapid prior sync — from a real
// cross-device conflict (a timestamp we've NEVER seen, > this high-water, could only come from
// another device). Self-conflicts are recovered silently (fast-forward base + retry once);
// unknown/higher timestamps still hard-block, so a genuine remote edit is never clobbered.
const _ackedServerTs = new Map<BookId, number>();

/** Record a server-acknowledged timestamp for a book (monotonic high-water). */
function recordAckedServerTs(bookId: BookId, ts: unknown): void {
  if (typeof ts === 'number' && ts > 0) {
    _ackedServerTs.set(bookId, Math.max(_ackedServerTs.get(bookId) ?? 0, ts));
  }
}

/** Test-only: reset the module-level per-book concurrency state (ack high-water + sync chain)
 *  so unit tests don't leak state into one another. No-op cost in production (never called). */
export function __resetSyncConcurrencyStateForTests(): void {
  _ackedServerTs.clear();
  _bookSyncChain.clear();
}

// Abort a unified-sync POST that never responds, so a hung request can't park the per-book
// chain above. An abort surfaces as a normal sync failure: the node batch is parked in
// historyLog ('failed') and re-sent on the next sync attempt (getFailedBatchesForBook), and
// retried on next online/boot. Nothing is lost — edits are already in IndexedDB.
const SYNC_TIMEOUT_MS = 30000;

// Initialization function to inject dependencies
export function initMasterSyncDependencies(deps: MasterSyncDeps): void {
  book = deps.book;
  glowCloudGreen = deps.glowCloudGreen;
  glowCloudRed = deps.glowCloudRed;
  glowCloudLocalSave = deps.glowCloudLocalSave;
}

/**
 * Update a history log entry in IndexedDB
 *
 * @param {Object} logEntry - History log entry to update
 * @returns {Promise<void>}
 */
export async function updateHistoryLog(logEntry: HistoryLogEntry): Promise<void> {
  const db = await openDatabase();
  const tx = db.transaction("historyLog", "readwrite");
  // .put() works for both creating and updating an entry.
  await tx.objectStore("historyLog").put(logEntry);
  return new Promise<void>((resolve, reject) => {
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error);
  });
}

/**
 * Get all failed history log entries for a specific book.
 * Used to merge failed batch data into the next sync attempt.
 *
 * @param {string} bookId - Book identifier
 * @returns {Promise<Array>} Array of failed log entries (empty on error)
 */
async function getFailedBatchesForBook(bookId: BookId): Promise<HistoryLogEntry[]> {
  try {
    const db = await openDatabase();
    const tx = db.transaction("historyLog", "readonly");
    const store = tx.objectStore("historyLog");
    const index = store.index("status");

    const failedLogs = await new Promise<HistoryLogEntry[]>((resolve, reject) => {
      const request = index.getAll("failed");
      request.onsuccess = () => resolve(request.result || []);
      request.onerror = () => reject(request.error);
    });

    return failedLogs.filter(entry => entry.bookId === bookId);
  } catch (error) {
    log.error('Error fetching failed batches', '/indexedDB/syncQueue/master.ts', error);
    return [];
  }
}

/**
 * Execute a sync payload by sending it to the unified sync API
 *
 * @param {Object} payload - Sync payload with updates and deletions
 * @returns {Promise<Object>} API response
 */
/** The exact JSON body POSTed to /api/db/unified-sync — the IDB→PG wire contract. */
interface UnifiedSyncPayload {
  book: BookId;
  /** Node UPDATES are PublicNode (the wire shape); node DELETIONS carry `_action` and
   *  stay SyncRecordData. The union keeps the update path typed without forcing deletions. */
  nodes: Array<PublicNode | SyncRecordData>;
  hypercites: HyperciteRecord[];
  hyperlights: HyperlightRecord[];
  hyperlightDeletions: SyncRecordData[];
  footnotes: FootnoteRecord[];
  footnoteDeletions: SyncRecordData[];
  bibliography: BibliographyRecord[];
  bibliographyDeletions: SyncRecordData[];
  library: LibraryRecord | null;
  /** Optimistic-concurrency token the server checks against (see SyncPayloadInput). */
  base_timestamp?: number;
  /** Client-generated write id, stored on the library row (last_sync_token) and echoed
   *  in a STALE_DATA 409 so the client can recognize its own committed-but-lost write. */
  sync_token?: string;
}

export async function executeSyncPayload(payload: SyncPayloadInput): Promise<Record<string, unknown>> {
  const bookId = payload.book;

  // Prepare nodes: updates → PublicNode (wire shape), deletions stay as-is.
  const allNodes: Array<PublicNode | SyncRecordData> = [
    ...payload.updates.nodes.map(toPublicNode).filter((c): c is PublicNode => Boolean(c)),
    ...payload.deletions.nodes,
  ];

  // A brand-new book isn't settled on the server yet (marked by `pending_new_book_sync`). Applying
  // the optimistic-concurrency stale check to it is premature: several sync paths (bulk-create, the
  // edit-exit full-book sync, the title auto-sync) bump the server's library.timestamp while the
  // client base lags, so the debounced unified-sync races behind and 409s — hard-blocking a user
  // editing a book they just made. Send a FALSY base so the server (`&& $base`, UnifiedSyncController
  // :107) SKIPS the check for the not-yet-settled book. The server reads both `base_timestamp` AND
  // `library.timestamp` (:104), so we null BOTH on the wire — never mutating the IDB record. Success
  // still returns `server_timestamp`, which advances the base, so the FIRST post-settle sync has a
  // correct base; the flag is cleared once creation truly settles (createNewBook.fireAndForgetSync).
  const pendingNewBook = isPendingNewBook(bookId);

  const wireLibrary: any = payload.updates.library || null;
  const finalLibrary = (pendingNewBook && wireLibrary) ? { ...wireLibrary, timestamp: undefined } : wireLibrary;

  // Prepare the unified sync request payload (typed to the wire contract).
  const unifiedPayload: UnifiedSyncPayload = {
    book: bookId,
    nodes: allNodes,
    hypercites: payload.updates.hypercites || [],
    hyperlights: payload.updates.hyperlights || [],
    hyperlightDeletions: payload.deletions.hyperlights || [],
    footnotes: payload.updates.footnotes || [],
    footnoteDeletions: payload.deletions.footnotes || [],
    bibliography: payload.updates.bibliography || [],
    bibliographyDeletions: payload.deletions.bibliography || [],
    library: finalLibrary,
    // The concurrency token. Prefer the explicit value the caller computed (live sync re-reads
    // it fresh from IDB; replay carries the queue-time base); fall back to the library record's
    // own base_timestamp, then its timestamp (brand-new book never pulled → no base yet). For a
    // pending (not-yet-settled) new book, force it undefined so the server skips the stale check.
    base_timestamp: pendingNewBook
      ? undefined
      : (payload.base_timestamp
        ?? payload.updates.library?.base_timestamp
        ?? payload.updates.library?.timestamp),
  };

  // E2EE seam: an encrypted book's payload leaves the client as ciphertext.
  // encryptUnifiedPayload throws VaultLockedError when the vault key is absent —
  // the sync then follows the ordinary failure path (edits stay local + queued).
  const wirePayload: UnifiedSyncPayload = isBookEncrypted(bookId)
    ? await (await import('../../e2ee/transform')).encryptUnifiedPayload(unifiedPayload)
    : unifiedPayload;

  // Stamp this POST with a write id and remember it BEFORE sending — if the network
  // drops the response after the server commits, the next sync's 409 will echo this
  // token back (server_sync_token) and we can prove the "conflict" is our own write.
  // Set on wirePayload (after the E2EE transform) so it rides outside the ciphertext.
  const syncToken = generateSyncToken();
  recordSentSyncToken(syncToken);
  wirePayload.sync_token = syncToken;

  // Helper: perform the fetch with a fresh CSRF token + a per-call abort timeout (so a hung
  // POST can't stall the per-book chain). The controller/timer are per call because doFetch
  // may run twice (419 retry).
  const doFetch = async () => {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), SYNC_TIMEOUT_MS);
    try {
      return await fetch("/api/db/unified-sync", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "Accept": "application/json",
          "X-Requested-With": "XMLHttpRequest",
          "X-CSRF-TOKEN": document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
        } as HeadersInit,
        credentials: "include",
        body: JSON.stringify(wirePayload),
        signal: controller.signal,
      });
    } finally {
      clearTimeout(timer);
    }
  };

  let res = await doFetch();
  let staleRetried = false; // guards the one-shot self-conflict retry below

  // Handle expired CSRF token (419) — refresh and retry once
  if (res.status === 419) {
    try {
      const stillAuthenticated = await refreshCsrfToken();
      if (!stillAuthenticated) {
        throw new Error("Session expired — please log in again and refresh the page. Your changes are saved locally.");
      }
      res = await doFetch();
    } catch (refreshError) {
      log.error('Failed to refresh CSRF token', '/indexedDB/syncQueue/master.ts', refreshError);
      throw refreshError;
    }
  }

  if (!res.ok) {
    // Handle stale data (409 Conflict) specially
    if (res.status === 409) {
      let errorData = await res.json();
      if (errorData.error === 'STALE_DATA') {
        // ── Self-conflict recovery ──────────────────────────────────────────────
        // Two ways a STALE_DATA 409 is OUR OWN write, not another device — either is safe
        // to fast-forward + retry once silently instead of hard-blocking the user:
        //  1. ack-match (cheap, no network): the conflicting server_timestamp is one this
        //     client was ALREADY ACKed for — a rapid earlier save advanced the server past
        //     this sync's lagging base.
        //  2. token-match (free): the server echoes the sync_token that produced its
        //     current timestamp (library.last_sync_token). If it's in our sent ledger,
        //     that version is provably OUR committed-but-lost write — even when local
        //     content has drifted PAST it (rapid paste-flow saves), which defeats the
        //     content check below. See sentSyncTokens.
        //  3. content-match (one read-only fetch): a NETWORK BLIP committed our write on the
        //     server but lost the response, so our base never advanced and we were never
        //     ACKed for this timestamp — yet the server's CURRENT content for every
        //     conflicting node equals what we tried to write. See selfConflictContentCheck.
        // A server_timestamp we've never seen, whose token isn't ours AND whose content
        // differs could come from another device — that still blocks below, so a genuine
        // remote edit is never clobbered.
        const conflictTs = (errorData as { server_timestamp?: unknown }).server_timestamp;
        const conflictTsNum = typeof conflictTs === 'number' ? conflictTs : null;
        const acked = _ackedServerTs.get(bookId);
        const ackMatch = conflictTsNum != null && acked != null && conflictTsNum <= acked;
        const serverToken = (errorData as { server_sync_token?: unknown }).server_sync_token;
        const tokenMatch = typeof serverToken === 'string' && serverToken.length > 0
          && hasSentSyncToken(serverToken);
        let contentMatch = false;
        if (!staleRetried && conflictTsNum != null && !ackMatch && !tokenMatch) {
          contentMatch = await isLostAckSelfConflict(
            bookId,
            unifiedPayload.nodes as unknown as ConflictNodeInput[],
          );
        }
        if (!staleRetried && conflictTsNum != null && (ackMatch || tokenMatch || contentMatch)) {
          staleRetried = true;
          // Fast-forward the base on the WIRE object — for an E2EE book wirePayload is a
          // different object than unifiedPayload, and doFetch serializes wirePayload, so
          // writing only unifiedPayload would silently re-send the stale base.
          unifiedPayload.base_timestamp = conflictTsNum;
          wirePayload.base_timestamp = conflictTsNum;
          await advanceBaseTimestamp(bookId, conflictTsNum); // persist so the next drain reads the fixed base
          res = await doFetch();
          if (res.ok) {
            const retryResult = await res.json();
            recordAckedServerTs(bookId, (retryResult as { server_timestamp?: unknown }).server_timestamp);
            return retryResult;
          }
          // Retry still failed — re-read the body and fall through to the right error path.
          if (res.status === 409) {
            try { errorData = await res.json(); } catch { errorData = {}; }
            if (errorData.error !== 'STALE_DATA') {
              const t = JSON.stringify(errorData);
              const e = new Error(`Unified sync failed: ${t}`) as Error & { status?: number };
              e.status = res.status; throw e;
            }
            // Still STALE_DATA even after fast-forward → genuinely stuck → hard-block below.
          } else {
            const t = await res.text();
            const e = new Error(`Unified sync failed: ${t}`) as Error & { status?: number };
            e.status = res.status; throw e;
          }
        }

        log.error('Stale data detected - your book is out of date', '/indexedDB/syncQueue/master.ts');
        // Clear pending syncs so a manual refresh won't re-trigger the same stale sync
        pendingSyncs.clear();
        // Capture the about-to-be-discarded edit (the update nodes with content) so the
        // overlay can offer "download my unsaved edit (.md)" — the user sees and keeps
        // the sentence they wrote before it's thrown away. (The historyLog batch is
        // parked 'stale' by the caller's catch so it never replays.)
        const lostNodes = (unifiedPayload.nodes || [])
          .filter((n): n is PublicNode => Boolean(n && (n as PublicNode).content))
          .map(n => ({ id: (n as any).startLine ?? (n as any).id, content: (n as PublicNode).content }));
        // Hard-block via the same overlay used for cross-tab edits — this is the same
        // "you're stale, refresh" situation, just detected cross-device (BroadcastChannel
        // can't see other devices, so the server's 409 is the only signal). Blocking +
        // user-initiated refresh is intentional: the user must SEE why their edit is going.
        import('../../utilities/BroadcastListener')
          .then(({ showStaleTabOverlay }) => showStaleTabOverlay(
            "You edited a stale version of this book. To load the latest, your recent edits must be discarded. Download them first if you want to keep them. Apologies comrade.",
            bookId,
            lostNodes
          ))
          .catch(() => { /* overlay module unavailable — the thrown error still glows red */ });
        // Throw a specific error so callers can identify stale data issues. classifySyncError
        // returns null for STALE_DATA, so glowCloudRed won't also show a toast over the overlay.
        const staleError = new Error(errorData.message || 'Book is out of date') as Error & {
          code?: string; status?: number; serverTimestamp?: unknown; lostNodes?: unknown;
        };
        staleError.code = 'STALE_DATA';
        staleError.status = 409;
        staleError.serverTimestamp = errorData.server_timestamp;
        staleError.lostNodes = lostNodes;
        throw staleError;
      }
    }

    const txt = await res.text();
    log.error('Unified sync error', '/indexedDB/syncQueue/master.ts', txt);
    // Attach the HTTP status so the save-error classifier can tell 5xx/4xx apart.
    const syncError = new Error(`Unified sync failed: ${txt}`) as Error & { status?: number };
    syncError.status = res.status;
    throw syncError;
  }

  const result = await res.json();
  recordAckedServerTs(bookId, (result as { server_timestamp?: unknown }).server_timestamp);
  return result;
}

/**
 * Process sync for a single book's items
 * Handles history logging, failed batch merging, and server sync
 */
async function syncItemsForBook(bookId: BookId, bookItems: Map<string, SyncQueueItem>): Promise<void> {
  const historyLogPayload: HistoryLogEntry['payload'] = {
    book: bookId,
    updates: { nodes: [], hypercites: [], hyperlights: [], footnotes: [], bibliography: [], library: null },
    deletions: { nodes: [], hypercites: [], hyperlights: [], footnotes: [], bibliography: [], library: null },
  };

  // Populate the history payload directly from the queued items
  for (const item of bookItems.values()) {
    // The `item.store === 'x'` checks narrow `item.data`/`item.originalData` to that
    // store's record type (SyncQueueItem is a discriminated union over `store`), so
    // the nodes/library branches need no cast. The `else` branches push into a
    // store-indexed array `historyLogPayload.updates[item.store]`; TS can't prove
    // that the union-typed value matches the union-keyed array element (a correlated
    // index access it cannot express), so a single `as unknown[]` cast remains there.
    if (item.type === "update") {
      // Add the new state to 'updates'
      if (item.store === "nodes") {
        historyLogPayload.updates.nodes.push(toPublicNode(item.data)!);
      } else if (item.store === "library") {
        historyLogPayload.updates.library = item.data;
      } else {
        (historyLogPayload.updates[item.store] as unknown[]).push(item.data);
      }

      // Add the original state (if it exists) to 'deletions'
      if (item.originalData) {
        if (item.store === "nodes") {
          historyLogPayload.deletions.nodes.push(toPublicNode(item.originalData)!);
        } else if (item.store === "library") {
          historyLogPayload.deletions.library = item.originalData;
        } else {
          (historyLogPayload.deletions[item.store] as unknown[]).push(item.originalData);
        }
      }
    } else if (item.type === "delete") {
      // Add the deleted record to 'deletions'
      if (item.data) {
        if (item.store === "nodes") {
          historyLogPayload.deletions.nodes.push(toPublicNode(item.data)!);
        } else {
          (historyLogPayload.deletions[item.store] as unknown[]).push(item.data);
        }
      }
    }
  }

  // --- Optimistic-concurrency base ---
  // The server version this client last knew (set on pull + after each successful sync;
  // NOT bumped by local edits). The server 409s if its current timestamp is newer than this.
  // Read from the book's library record so it's correct even when this batch carries no
  // library update, and stash it on the historyLog payload so a REPLAYED batch keeps the
  // base it had at queue time.
  let baseTimestamp: number | undefined;
  try {
    const baseDb = await openDatabase();
    const libRec = await new Promise<LibraryRecord | undefined>((resolve, reject) => {
      const req = baseDb.transaction("library", "readonly").objectStore("library").get(bookId);
      req.onsuccess = () => resolve(req.result as LibraryRecord | undefined);
      req.onerror = () => reject(req.error);
    });
    baseTimestamp = libRec?.base_timestamp ?? libRec?.timestamp;
  } catch (e) {
    log.error('Could not read base_timestamp for sync', '/indexedDB/syncQueue/master.ts', e);
  }
  historyLogPayload.base_timestamp = baseTimestamp;

  // --- Save to Local History Log (ONLY for node changes) ---
  // History log is ONLY for nodes - footnotes, hyperlights, hypercites are separate
  // Footnote content is stored in nodes anyway
  const hasNodeChanges =
    historyLogPayload.updates.nodes.length > 0 ||
    historyLogPayload.deletions.nodes.length > 0;

  let logEntry: HistoryLogEntry | null = null;

  if (hasNodeChanges) {
    logEntry = {
      timestamp: Date.now(),
      bookId: historyLogPayload.book,
      status: "pending",
      payload: historyLogPayload,
    };

    const db = await openDatabase();
    const tx = db.transaction("historyLog", "readwrite");
    const store = tx.objectStore("historyLog");
    const newId = await new Promise<IDBValidKey>((resolve, reject) => {
      const request = store.add(logEntry);
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    logEntry.id = newId as number;
    await new Promise<void>((resolve, reject) => {
      tx.oncomplete = () => resolve();
      tx.onerror = () => reject(tx.error);
    });
  }

  // --- Handle Offline Mode ---
  if (!navigator.onLine) {
    // Keep status as "pending" - will be retried by retryFailedBatches when online
    if (glowCloudLocalSave) glowCloudLocalSave();
    return; // Exit early - data is safe in historyLog (if it was node changes)
  }

  // --- Attempt to Sync to Backend ---
  try {
    const syncPayload: {
      book: BookId;
      base_timestamp?: number;
      updates: {
        nodes: NodeRecord[]; hypercites: HyperciteRecord[]; hyperlights: HyperlightRecord[];
        footnotes: FootnoteRecord[]; bibliography: BibliographyRecord[]; library: LibraryRecord | null;
      };
      deletions: {
        nodes: Array<SyncRecordData & { _action?: 'delete' | 'hide' }>;
        hyperlights: Array<SyncRecordData & { _action?: 'delete' | 'hide' }>;
        hypercites: Array<SyncRecordData & { _action?: 'delete' | 'hide' }>;
        footnotes: Array<SyncRecordData & { _action?: 'delete' | 'hide' }>;
        bibliography: Array<SyncRecordData & { _action?: 'delete' | 'hide' }>;
      };
    } = {
      book: bookId,
      base_timestamp: baseTimestamp,
      updates: { nodes: [], hypercites: [], hyperlights: [], footnotes: [], bibliography: [], library: null },
      deletions: { nodes: [], hyperlights: [], hypercites: [], footnotes: [], bibliography: [] },
    };
    for (const item of bookItems.values()) {
      if (item.type === "update" && item.data) {
        switch (item.store) {
          case "nodes": syncPayload.updates.nodes.push(item.data); break;
          case "hypercites": syncPayload.updates.hypercites.push(item.data); break;
          case "hyperlights": syncPayload.updates.hyperlights.push(item.data); break;
          case "footnotes": syncPayload.updates.footnotes.push(item.data); break;
          case "bibliography": syncPayload.updates.bibliography.push(item.data); break;
          case "library": syncPayload.updates.library = item.data; break;
        }
      } else if (item.type === "delete" && item.data) {
        switch (item.store) {
          case "nodes": syncPayload.deletions.nodes.push({ ...item.data, _action: "delete" }); break;
          case "hyperlights": syncPayload.deletions.hyperlights.push({ ...item.data, _action: "delete" }); break;
          case "hypercites": syncPayload.deletions.hypercites.push({ ...item.data, _action: "delete" }); break;
          case "footnotes": syncPayload.deletions.footnotes.push({ ...item.data, _action: "delete" }); break;
          case "bibliography": syncPayload.deletions.bibliography.push({ ...item.data, _action: "delete" }); break;
        }
      } else if (item.type === "hide" && item.data) {
        // Add hide operations to deletions but with hide action
        if (item.store === "hyperlights") {
          syncPayload.deletions.hyperlights.push({ ...item.data, _action: "hide" });
        }
      }
    }

    // --- Re-read library record from IndexedDB to ensure fresh data ---
    // Mirrors the node re-read pattern: prevents stale queued data
    // (e.g. visibility changes from privacy toggle) from overwriting
    // the correct state on the backend.
    if (syncPayload.updates.library) {
      try {
        const db = await openDatabase();
        const tx = db.transaction("library", "readonly");
        const store = tx.objectStore("library");
        const freshLibrary = await new Promise<LibraryRecord | undefined>((resolve, reject) => {
          const req = store.get(bookId);
          req.onsuccess = () => resolve(req.result);
          req.onerror = () => reject(req.error);
        });
        if (freshLibrary) {
          syncPayload.updates.library = freshLibrary;
        }
      } catch (libError) {
        log.error('Failed to re-read library from IndexedDB, using queued data', '/indexedDB/syncQueue/master.ts', libError);
      }
    }

    // --- Re-read ALL nodes from IndexedDB to ensure fresh data ---
    // This prevents stale data issues where queue references become outdated
    let failedBatches: HistoryLogEntry[] = [];
    try {
      failedBatches = await getFailedBatchesForBook(bookId);

      // Collect ALL node_ids that need to be synced (from current sync AND failed batches)
      const allNodeIdsToSync = new Set<string>();
      const deletionNodeIds = new Set<string>();
      const deletionsToRecover: Array<SyncRecordData & { node_id?: string | null }> = [];

      // Add node_ids from current sync
      for (const node of syncPayload.updates.nodes) {
        if (node.node_id) allNodeIdsToSync.add(node.node_id);
      }
      for (const node of syncPayload.deletions.nodes as Array<{ node_id?: string | null }>) {
        if (node.node_id) deletionNodeIds.add(node.node_id);
      }

      // Add node_ids from failed batches
      if (failedBatches.length > 0) {
        for (const batch of failedBatches) {
          const payload = batch.payload;
          if (!payload) continue;

          // Add all updated node_ids from failed batches
          for (const node of (payload.updates?.nodes || [])) {
            if (node.node_id) allNodeIdsToSync.add(node.node_id);
          }

          // Collect true deletions (in deletions but NOT in updates for this batch)
          const batchUpdatedIds = new Set(
            (payload.updates?.nodes || []).map(n => n.node_id).filter(Boolean)
          );
          for (const node of (payload.deletions?.nodes || [])) {
            if (node.node_id && !batchUpdatedIds.has(node.node_id) && !deletionNodeIds.has(node.node_id)) {
              deletionsToRecover.push(node);
              deletionNodeIds.add(node.node_id);
            }
          }
        }
      }

      // Re-read ALL nodes fresh from IndexedDB (prevents stale queue references)
      if (allNodeIdsToSync.size > 0) {
        const { getNodesByDataNodeIDs } = await import('../hydration/rebuild');
        const freshNodes = await getNodesByDataNodeIDs([...allNodeIdsToSync]);

        // Only substitute fresh data when it belongs to the correct book.
        // getNodesByDataNodeIDs may return a different book's record (alphabetically first)
        // when the same node_id exists across books (sub-book nodes share a node_id
        // prefix with the parent book because setElementIds uses the global `book`).
        syncPayload.updates.nodes = filterFreshNodesForBook(
          freshNodes,
          syncPayload.updates.nodes,
          bookId,
        );
      }

      // Add deletions (verify node still doesn't exist in IndexedDB)
      if (deletionsToRecover.length > 0) {
        const { getNodesByDataNodeIDs } = await import('../hydration/rebuild');
        const existCheck = await getNodesByDataNodeIDs(deletionsToRecover.map(n => n.node_id!));
        // Filter to correct book — getNodesByDataNodeIDs may return a parent book's
        // node when the same node_id exists in both parent and sub-book.
        const stillExistIds = new Set(existCheck.filter(n => n.book === bookId).map(n => n.node_id));
        for (const node of deletionsToRecover) {
          if (!stillExistIds.has(node.node_id!)) {
            syncPayload.deletions.nodes.push({ ...node, _action: "delete" });
          }
        }
      }
    } catch (mergeError) {
      log.error('Failed to merge/refresh nodes for sync (proceeding with current sync)', '/indexedDB/syncQueue/master.ts', mergeError);
      failedBatches = []; // Reset so we don't incorrectly mark them synced
    }

    const syncResult = await executeSyncPayload(syncPayload);
    _serverErrorStreak.delete(bookId); // success → reset the 5xx streak for this book

    // The server had to create this book's library row from our payload — its create
    // handshake (library/bulk-create) never landed and this sync is where it settled.
    // Retire the pending-new-book marker exactly as a successful handshake would, or the
    // book keeps skipping the stale check for the rest of the tab's life.
    if ((syncResult as { library_created?: unknown })?.library_created === true) {
      clearPendingNewBook(bookId);
    }

    // Advance the optimistic-concurrency base to the server's authoritative post-write
    // version, so the NEXT edit compares against the new baseline (and consecutive edits
    // from THIS client never self-conflict). Prefer the server's returned timestamp; fall
    // back to the library timestamp we just sent (covers an older server that doesn't
    // return one yet — the server adopted our value on success).
    const newBase =
      (typeof (syncResult as { server_timestamp?: unknown })?.server_timestamp === 'number'
        ? (syncResult as { server_timestamp: number }).server_timestamp
        : undefined)
      ?? syncPayload.updates.library?.timestamp
      ?? baseTimestamp;
    // MONOTONIC advance via the shared helper: it only ever RAISES base_timestamp, so a stale
    // or echoed newBase can never drag the base backwards and re-introduce a false conflict
    // (the previous inline `= newBase` write was non-monotonic). Best-effort — only warns.
    await advanceBaseTimestamp(bookId, newBase);

    // Also restore the local content `timestamp` to the value this sync SENT (the server
    // adopted it). The local record can be deleted + re-pulled STALE while this sync was
    // in flight — a sub-book's library row goes down with its container on cross-book nav
    // and the re-pull lands before this push — leaving local forever behind the server
    // (the "server is newer but local has unsynced content" spam on every sub-book open).
    // Client-sent value only, monotonic — see raiseLocalLibraryTimestamp.
    await raiseLocalLibraryTimestamp(bookId, syncPayload.updates.library?.timestamp);

    if (logEntry) {
      logEntry.status = "synced";
      await updateHistoryLog(logEntry);
    }

    // Mark merged failed batches as synced
    for (const failedBatch of failedBatches) {
      try {
        failedBatch.status = "synced";
        await updateHistoryLog(failedBatch);
      } catch (markError) {
        log.error(`Failed to mark batch ${failedBatch.id} as synced`, '/indexedDB/syncQueue/master.ts', markError);
      }
    }

    // Layer-3 end-state check: a 200 is the client's ONLY proof the server took the
    // write, and a 200 that silently dropped rows is invisible (prod 2026-11-01).
    // Node-bearing responses carry the book's post-write count — hand it to the
    // reconciler, which compares against local IDB once the pipeline is quiet.
    const serverNodeCount = (syncResult as { server_node_count?: unknown }).server_node_count;
    if (typeof serverNodeCount === 'number') {
      import('../serverSync/countReconcile')
        .then(({ scheduleServerCountReconcile }) => scheduleServerCountReconcile(bookId, serverNodeCount))
        .catch(() => { /* watchdog unavailable — the sync itself succeeded */ });
    }

    if (glowCloudGreen) glowCloudGreen(); // Glow cloud green on successful server sync
  } catch (error) {
    // 409 STALE_DATA is terminal, NOT a retryable failure: the server is newer, so
    // re-POSTing this batch will 409 forever. Mark it 'stale' so retryFailedBatches
    // skips it on the next boot (instead of 'failed', which it would replay).
    const isStale = (error as { code?: string }).code === 'STALE_DATA';
    // 403 is terminal too: this browser may not write this book, so a replay can only
    // 403 again (and a 'failed' row would head-of-line-block retryFailedBatches).
    const isForbidden = (error as { status?: number }).status === 403;
    if (logEntry) {
      logEntry.status = isStale ? "stale" : isForbidden ? "forbidden" : "failed";
      await updateHistoryLog(logEntry);
      log.error(`Sync ${isStale ? 'rejected as stale' : isForbidden ? 'refused (403)' : 'failed'} for batch ${logEntry.id}`, '/indexedDB/syncQueue/master.ts', (error as Error).message);
    } else {
      log.error(`Non-node sync ${isStale ? 'rejected as stale' : 'failed'}`, '/indexedDB/syncQueue/master.ts', (error as Error).message);
    }
    // Tiered server-error handling. A 5xx means the SERVER failed (our fault), but the edit
    // is saved locally and will retry:
    //   - first 5xx        → transient toast naming the code (usually recovers on retry)
    //   - persistent 5xx   → the serious blackBox/report modal (backend genuinely down)
    // Non-5xx errors reset the streak and fall through to the normal classified toast.
    const status = (error as { status?: number }).status;
    const is5xx = typeof status === 'number' && status >= 500;

    if (is5xx) {
      const streak = (_serverErrorStreak.get(bookId) || 0) + 1;
      _serverErrorStreak.set(bookId, streak);

      if (streak >= SERVER_ERROR_MODAL_THRESHOLD) {
        _serverErrorStreak.delete(bookId); // reset so it takes another run to re-fire
        if (glowCloudRed) glowCloudRed();   // glow only — the modal carries the message
        import('../../integrity/reporter')
          .then(({ reportServerError }) => reportServerError({ bookId, status, error: error as Error }))
          .catch(() => { /* reporter unavailable — glow still conveys the error */ });
        return;
      }
      // First failure of the run → transient toast naming the code.
      if (glowCloudRed) glowCloudRed({ error, status, savedLocally: !!logEntry });
      return;
    }

    // Non-5xx: reset any prior 5xx run, then glow + explain via the classifier.
    _serverErrorStreak.delete(bookId);
    if (glowCloudRed) {
      glowCloudRed({ error, status, code: (error as { code?: string }).code, savedLocally: !!logEntry });
    }
  }
}

/** Longest a drain will wait on the new-book handshake before pushing anyway. */
const INITIAL_SYNC_WAIT_MS = 10000;

/**
 * Wait for a freshly-created book's bulk-create handshake before pushing nodes,
 * so the library row exists server-side (otherwise the node upsert 404s).
 *
 * The wait goes through `utilities/newBookEstablished`, whose whole contract is
 * that it always settles and never rejects — because as a bare stored promise
 * this gate (sitting BEFORE `pendingSyncs.clear()`) meant one failed create
 * wedged the queue for the tab's whole life: nothing was ever POSTed again, for
 * any book, silently. Proceeding on `failed`/`timeout` is the safe branch: a
 * push at a not-yet-created book parks in historyLog and retryFailedBatches
 * replays it.
 */
async function awaitInitialBookSync(): Promise<void> {
  const result = await whenNewBookEstablished(INITIAL_SYNC_WAIT_MS);
  if (result.reason === 'failed' || result.reason === 'timeout') {
    log.error(
      `New-book handshake ${result.reason} for ${result.bookId} — syncing anyway ` +
      `(a failed handshake must not wedge the queue)`,
      '/indexedDB/syncQueue/master.ts',
      result.error,
    );
  }
}

/**
 * One drain of the queue: cut a batch, group it by book, push each book.
 * Split out of the debounced wrapper so the RUNNING drain is awaitable — see
 * `getMasterSyncInFlight`.
 */
async function drainPendingSyncs(): Promise<void> {
  if (pendingSyncs.size === 0) {
    return;
  }

  // Filter out server-generated synthetic feed books (homepage feeds, shelf
  // renders, sorted variants) — they're rebuilt wholesale server-side and
  // must never be pushed back. The user's OWN home/account books are NOT
  // excluded: those are legitimately edited and synced.
  for (const [key, item] of pendingSyncs) {
    const bookId = item?.data?.book;
    if (isSyntheticFeedBook(bookId as string) || bookId?.endsWith('/timemachine')) {
      pendingSyncs.delete(key);
    }
  }

  if (pendingSyncs.size === 0) {
    return;
  }

  await awaitInitialBookSync();

  const itemsToSync = new Map(pendingSyncs);
  pendingSyncs.clear();

  // Group items by book so each sub-book syncs independently
  const itemsByBook = new Map<BookId, Map<string, SyncQueueItem>>();
  const mainContent = document.querySelector('.main-content');
  const fallbackBookId = asBookId(mainContent?.id || book || "latest");

  for (const [key, item] of itemsToSync) {
    const itemBook = item.data?.book || fallbackBookId;
    if (!itemsByBook.has(itemBook)) {
      itemsByBook.set(itemBook, new Map());
    }
    itemsByBook.get(itemBook)!.set(key, item);
  }

  // Sync each book's items separately. Serialize per book so two overlapping drains can't race
  // on base_timestamp (see _bookSyncChain). Different books still run in parallel.
  for (const [bookId, bookItems] of itemsByBook) {
    await runSerializedPerKey(_bookSyncChain, bookId, () => syncItemsForBook(bookId, bookItems));
  }
}

// The drain that is RUNNING RIGHT NOW, or null. `debounce().flush()` only runs
// (and returns) the pending TIMER — once the timer has fired there is nothing
// left to flush, so a "flush before you destroy local data" caller would sail
// past a batch that is queued-but-not-yet-acked. That is data loss on logout
// (clearDatabase() takes historyLog with it, so the retry path dies too), and
// it is what silently ate the e2ee lifecycle test's edit. Publishing the
// in-flight promise lets serverSync/flush wait for the round trip.
let _masterSyncInFlight: Promise<void> | null = null;

/** The drain currently pushing to the server, or null when idle. */
export function getMasterSyncInFlight(): Promise<void> | null {
  return _masterSyncInFlight;
}

/**
 * Main debounced sync function
 * Processes all pending syncs and sends them to PostgreSQL
 * Waits 3 seconds after last change before syncing
 */
export const debouncedMasterSync = debounce(() => {
  const run = drainPendingSyncs();
  _masterSyncInFlight = run;
  const settle = () => { if (_masterSyncInFlight === run) _masterSyncInFlight = null; };
  run.then(settle, settle); // never swallow the rejection — the caller still sees it
  return run;
}, 3000);

/**
 * Sync all IndexedDB data to PostgreSQL for a specific book (BLOCKING)
 *
 * ⚠️ WARNING: This is a BLOCKING sync implementation created during refactor.
 * It reimplements sync logic instead of using the proven indexedDB/serverSync functions.
 *
 * WHEN TO USE:
 * - ✅ Critical operations requiring immediate sync confirmation
 * - ✅ Full book exports or snapshots
 *
 * WHEN NOT TO USE:
 * - ❌ Background/automatic syncing (use indexedDB/serverSync:syncIndexedDBtoPostgreSQL() instead)
 * - ❌ Edit operations (already handled by debouncedMasterSync)
 * - ❌ Import operations (use non-blocking sync)
 *
 * DIFFERENCE FROM indexedDB/serverSync:syncIndexedDBtoPostgreSQL():
 * - This version: Waits for sync to complete, uses unified endpoint
 * - Original version: Returns immediately, uses individual endpoints (proven stable)
 *
 * @param {string} bookId - Book identifier
 * @returns {Promise<Object>} Sync result
 */
export async function syncIndexedDBtoPostgreSQLBlocking(bookId: BookId): Promise<Record<string, unknown>> {
  try {
    const db = await openDatabase();

    // Get all data from IndexedDB
    const nodesTx = db.transaction("nodes", "readonly");
    const nodesStore = nodesTx.objectStore("nodes");
    const nodesIndex = nodesStore.index("book");
    const nodesRequest = nodesIndex.getAll(bookId);

    const nodes = await new Promise<NodeRecord[]>((resolve, reject) => {
      nodesRequest.onsuccess = () => resolve(nodesRequest.result || []);
      nodesRequest.onerror = () => reject(nodesRequest.error);
    });

    // Prepare payload
    const payload = {
      book: bookId,
      updates: {
        nodes: nodes.map(toPublicNode).filter((c): c is PublicNode => Boolean(c)),
        hypercites: [],
        hyperlights: [],
        library: null
      },
      deletions: {
        nodes: [],
        hyperlights: [],
        hypercites: []
      }
    };

    // Execute sync
    const result = await executeSyncPayload(payload);
    return result;

  } catch (error) {
    log.error('Full sync failed', '/indexedDB/syncQueue/master.ts', error);
    throw error;
  }
}
