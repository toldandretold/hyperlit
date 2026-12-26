/**
 * Node Batch Operations Module
 * Handles bulk updates and deletes of nodes with highlights and hypercites
 */

import { openDatabase } from '../core/connection';
import { parseNodeId } from '../core/utilities';
import { log, verbose } from '../../utilities/logger';
import { syncFirstNodeToTitle, updateBookTimestamp } from '../core/library';
// debounce comes from the zero-import leaf, NOT divEditor/saveQueue.js —
// importing it via saveQueue welded this module into the editor import cycle
// (the circular-import TDZ landmine).
import { debounce } from '../../utilities/debounce';
import { withPending } from '../../utilities/operationState';
import { queueForSync } from '../syncQueue/queue';
import { mayPushHeal } from '../syncQueue/healSyncGate';
import { reportIntegrityFailure } from '../../integrity/reporter';
import { INLINE_SKIP_TAGS, isImageNodeElement } from '../../utilities/blockElements';
// Pure helper extracted so the DOM-walk + fallback chain can be unit-tested
// in isolation. Tests: tests/javascript/indexedDB/batch.test.js
import { resolveBookIdForBatch } from './bookIdResolver';
// Direct leaf imports (not the indexedDB/index barrel) — read/rebuild don't import batch, so these
// are one-way and need no dynamic-import cycle-breaker.
import { getNodesFromIndexedDB } from './read';
import { rebuildNodeArrays, getNodesByDataNodeIDs } from '../hydration/rebuild';
import { processNodeContentHighlightsAndCites, determineChunkIdFromDOM } from './contentProcessor';
import { updateHyperlightRecords, updateHyperciteRecords } from './annotationUpserts';
import { collectAbsenceCandidates, scheduleAbsenceReconciliation, type AbsenceCandidate } from './absenceReconciler';
import { asBookId, LATEST, type BookId, type ChunkId, type HyperciteRecord, type HyperlightRecord, type NodeRecord } from '../types';
import { asLineId, type LineId } from '../../utilities/idHelpers';
// Both are zero-import leaves, so neither can re-enter this module's cycle.
// `domMatchesStored` is the SAME canonicalisation the integrity verifier uses.
import { domMatchesStored } from '../../integrity/canonicalText';
import { isExternallyTranslated, externalTranslationEvidence } from '../../utilities/externalTranslation';

export { resolveBookIdForBatch };

/**
 * Warm the FootnoteNumberingService chunk through THIS module's own dynamic
 * import expression (the renumber trigger below). Called when the edit toolbar
 * comes up: offline editing must be able to renumber, and the chunk can only
 * be fetched while still online. Same expression → same resolved URL → the
 * offline import hits the module cache (a warm-up via a different specifier
 * can miss when Vite's ?t HMR bust diverges between importers).
 */
export function preloadFootnoteRenumberChunk(): void {
  import('../../footnotes/FootnoteNumberingService').catch(() => { /* offline already — renumber will surface it */ });
}

/** A record handed to the batch writer: a positional node id, optionally with html/chunk overrides. */
export interface BatchRecord {
  id: LineId;
  html?: string;
  chunk_id?: ChunkId;
}

export interface BatchUpdateOptions {
  /** Skip auto-renumbering (caller handles it) */
  skipFootnoteRenumber?: boolean;
  /** Skip clearing redo history (for automatic operations like undo/redo) */
  skipRedoClear?: boolean;
  /** Skip timestamp + sync queueing (internal ops, e.g. marker restoration) */
  skipHistory?: boolean;
  /** Explicit book override (sub-book support) */
  bookId?: BookId;
  /**
   * WHO is asking for this node's content to be taken from the live DOM?
   *
   * - `'edit'` — an authorized edit session (divEditor save queue, paste,
   *   highlight creation). The DOM is the user's intent, so it wins.
   * - `'heal'` — a read-mode self-heal (footnote renumber, transient-class
   *   strip). These run for ANY reader with no auth gate, so the DOM is only
   *   trustworthy while it still says what is stored.
   *
   * Defaults to `'heal'` deliberately: a caller that forgets to declare itself
   * gets the SAFE behaviour, not the privileged one. See `assertDomIsFaithful`.
   */
  source?: 'edit' | 'heal';
}

// A valid node id is purely numeric (optionally one decimal, e.g. "100" or "100.5").
// Validate with this BEFORE parseNodeId — parseNodeId maps garbage to 0 (never NaN),
// so an isNaN check on its result can never fire.
const NUMERIC_NODE_ID = /^\d+(\.\d+)?$/;

/**
 * THE GATE: may this node's content be derived from the live DOM?
 *
 * Content-bearing writes here are reachable in plain READ mode with no auth
 * gate — `lazyLoader/footnoteSelfHeal.ts`'s render heal calls this on every
 * chunk render — and they flow straight on to IndexedDB and `queueForSync`.
 * So a browser translator (or any extension that rewrites prose) could have its
 * output saved as the book's real content. `contentProcessor` then unwraps the
 * `<font>` wrappers that were the only evidence, leaving a clean, laundered
 * forgery the integrity verifier reports as healthy.
 *
 * Two independent reasons to refuse, in order:
 *
 *  1. A translator was positively detected. Refuse whatever the source — an
 *     authorized edit session on a translated DOM is WORSE, not better, because
 *     it would save every untouched paragraph in the chunk in the target
 *     language. That is logged loudly: Stage 1d blocks edit-mode entry, so
 *     reaching here with `source: 'edit'` means a gate upstream has a hole.
 *  2. The DOM no longer says what is stored. This is the broad backstop that
 *     catches translators leaving no marker at all (Safari) and rewriting
 *     extensions generally. It only applies to a heal, because for an edit the
 *     whole point is that the DOM has legitimately changed.
 *
 * A `false` is NOT a diagnosis — see `integrity/canonicalText.ts`. Several
 * render passes legitimately rewrite text (a chart node's `<table>` becomes an
 * `<svg>`), so refusing a heal is routine and cheap; the only cost is that the
 * node's stored copy keeps whatever it already had.
 */
function domIsTrustworthyForContent(
  node: HTMLElement,
  existing: NodeRecord | undefined,
  source: 'edit' | 'heal',
  idForLog: string,
): boolean {
  if (isExternallyTranslated()) {
    if (source === 'edit') {
      log.error(
        `Refusing to save node ${idForLog} from a DOM rewritten by a browser translator (${externalTranslationEvidence()}) — an edit session should never have started`,
        '/indexedDB/nodes/batch.ts',
      );
    } else {
      verbose.content(
        `Skipping read-mode heal of node ${idForLog}: page is externally translated (${externalTranslationEvidence()})`,
        '/indexedDB/nodes/batch.ts',
      );
    }
    return false;
  }
  if (source === 'edit') return true;
  if (!existing) return false;
  if (domMatchesStored(node, existing.content)) return true;
  verbose.content(
    `Skipping read-mode heal of node ${idForLog}: live DOM text no longer matches stored content`,
    '/indexedDB/nodes/batch.ts',
  );
  return false;
}

// Dependencies that change per-book
let book: BookId | null | undefined;

// Initialization function to inject dependencies
export function initNodeBatchDependencies(deps: { book: BookId | null | undefined }): void {
  book = deps.book;
}

// Debounced title sync — runs 500ms after the user stops typing.
//
// Keyed BY BOOK: a single module-level debouncer meant an edit to node 100 of
// book B within the window cancelled book A's pending sync outright, so A's
// title was silently never derived. Stacked/sub-book editors make that routine.
const titleSyncByBook = new Map<string, (bookId: BookId, nodeContent: string) => void>();

function debouncedTitleSync(bookId: BookId, nodeContent: string): void {
  const key = String(bookId);
  let fn = titleSyncByBook.get(key);
  if (!fn) {
    fn = debounce((id: BookId, content: string) => {
      syncFirstNodeToTitle(id, content).catch(error => {
        log.error('Error in debounced title sync', '/indexedDB/nodes/batch.ts', error);
      });
    }, 500);
    titleSyncByBook.set(key, fn);
  }
  fn(bookId, nodeContent);
}

/**
 * Update a single IndexedDB record from DOM changes.
 * Wrapper around batchUpdateIndexedDBRecords for single-record convenience.
 *
 * @param {Object} record - Record object with id and html
 * @returns {Promise<void>}
 */
export function updateSingleIndexedDBRecord(record: BatchRecord, options: BatchUpdateOptions = {}): Promise<void> {
  return batchUpdateIndexedDBRecords([record], options);
}

/**
 * Batch update multiple IndexedDB records.
 * Core implementation used by updateSingleIndexedDBRecord wrapper.
 *
 * @param {Array} recordsToProcess - Array of record objects
 * @param {Object} options - Optional settings
 * @param {boolean} options.skipFootnoteRenumber - Skip auto-renumbering (caller handles it)
 * @param {boolean} options.skipRedoClear - Skip clearing redo history (for automatic operations like undo/redo)
 * @returns {Promise<void>}
 */
export async function batchUpdateIndexedDBRecords(recordsToProcess: BatchRecord[], options: BatchUpdateOptions = {}): Promise<void> {
  // ✅ FIX: When skipHistory is true (internal housekeeping writes),
  // don't use withPending which triggers the orange indicator, since no server sync will happen
  const wrapper: <T>(fn: () => Promise<T>) => Promise<T> = options.skipHistory ? (fn) => fn() : withPending;

  return wrapper(async () => {
    // ✅ FIX: Get book ID from DOM instead of stale global variable
    // During new book creation, global variable may not be updated yet
    const mainContent = document.querySelector('.main-content');
    const firstRecordEl = document.getElementById(String(recordsToProcess[0]?.id));
    const bookId = resolveBookIdForBatch({
      optionsBookId: options?.bookId,
      firstRecordEl,
      mainContent,
      globalBook: book,
    });

    const db = await openDatabase();
    const tx = db.transaction(
      ["nodes", "hyperlights", "hypercites", "bibliography"],
      "readwrite",
    );
    const chunksStore = tx.objectStore("nodes");
    const lightsStore = tx.objectStore("hyperlights");
    const citesStore = tx.objectStore("hypercites");

    const allSavedNodes: NodeRecord[] = [];
    const allSavedHyperlights: HyperlightRecord[] = [];
    const allSavedHypercites: HyperciteRecord[] = [];
    const originalNodeStates = new Map<number, NodeRecord>();
    const absenceCandidates: AbsenceCandidate[] = [];

    // This is a critical step: Read all original states BEFORE any writes.
    const readPromises = recordsToProcess.map((record) => {
      return new Promise<void>((resolve) => {
        // ✅ FIX 1: Add a check for a valid record and ID before proceeding.
        if (!record || typeof record.id === "undefined" || record.id === null) {
          verbose.content('Skipping invalid record in batch update (record or id is null/undefined)', '/indexedDB/nodes/batch.ts', record);
          return resolve(); // Resolve the promise to not block the batch.
        }

        // ✅ FIX 2: The most important check. Ensure the id is a valid numeric node id.
        if (!NUMERIC_NODE_ID.test(String(record.id))) {
          verbose.content(`Skipping batch update for invalid node ID: '${record.id}'`, '/indexedDB/nodes/batch.ts');
          reportIntegrityFailure({
            bookId,
            mismatches: [],
            missingFromIDB: [String(record.id)],
            trigger: 'batch-invalid-id',
          });
          return resolve(); // Resolve and skip this invalid record.
        }
        const numericNodeId = parseNodeId(record.id);

        const getReq = chunksStore.get([bookId, numericNodeId]);
        getReq.onsuccess = () => {
          if (getReq.result) {
            originalNodeStates.set(numericNodeId, { ...getReq.result });
          }
          resolve();
        };
        getReq.onerror = (err) => {
          log.error(`Error getting record for batch update: ID=${record.id}`, '/indexedDB/nodes/batch.ts', err);
          resolve(); // Resolve even on error to not block the whole batch.
        };
      });
    });
    await Promise.all(readPromises);

    // Now, perform the updates
    const processPromises = recordsToProcess.map(async (record) => {
      // ✅ FIX 3: Repeat the same validation here to avoid processing bad data.
      if (!record || typeof record.id === "undefined" || record.id === null) {
        return;
      }
      if (!NUMERIC_NODE_ID.test(String(record.id))) {
        return;
      }
      const numericNodeId = parseNodeId(record.id);

      let IDnumerical = String(record.id);
      let node: HTMLElement | null = null;

      // Use node_id (data-node-id) for DOM lookup — unique across all books
      const existingForLookup = originalNodeStates.get(numericNodeId);
      if (existingForLookup?.node_id) {
        node = document.querySelector(`[data-node-id="${existingForLookup.node_id}"]`) as HTMLElement | null;
      }

      // Fallback for new nodes (no existing record): scope to book container
      if (!node && bookId) {
        const bookContainer = document.querySelector(`[data-book-id="${bookId}"]`)
          || document.getElementById(bookId);
        if (bookContainer) {
          node = bookContainer.querySelector(`[id="${IDnumerical}"]`) as HTMLElement | null;
        }
      }

      // Final fallback: global lookup — but VERIFY book attribution before
      // trusting it. Stacked sub-book editors all seed their first node as
      // id="1", so a bare getElementById can grab a DIFFERENT book's node and
      // serialize its node_id/content into THIS book's record — a cross-book
      // node_id collision that 500s forever on the server's global unique
      // index (the 2026-08-27 blackBox "Server trouble" loop in the nested
      // e2e). Accept the element only if it actually belongs to this batch's
      // book; otherwise treat as not-found (skip + warn is safe — the
      // integrity self-heal covers a genuinely missed save).
      if (!node) {
        const candidate = document.getElementById(IDnumerical);
        if (candidate) {
          const ownerBookId =
            (candidate.closest('[data-book-id]') as HTMLElement | null)?.dataset?.bookId
            || (candidate.closest('.main-content') as HTMLElement | null)?.id
            || null;
          if (ownerBookId === String(bookId)) {
            node = candidate;
          } else {
            verbose.content(`Global fallback for id=${IDnumerical} found a node owned by "${ownerBookId}" but batch book is "${bookId}" — skipping (cross-book id collision guard)`, '/indexedDB/nodes/batch.ts');
          }
        }
      }

      // Skip inline formatting artifacts (e.g. <font id="1"> from copy-paste)
      // — but NOT a top-level image node (the img IS the node for editor
      // image inserts; see isImageNodeElement).
      if (node && INLINE_SKIP_TAGS.has(node.tagName) && !isImageNodeElement(node)) {
        return;
      }

      while (node && !NUMERIC_NODE_ID.test(IDnumerical)) {
        node = node.parentElement;
        if (node?.id) IDnumerical = node.id;
      }

      if (!NUMERIC_NODE_ID.test(IDnumerical)) {
        return;
      }

      const finalNumericNodeId = parseNodeId(IDnumerical); // Use the final valid ID
      const existing = originalNodeStates.get(finalNumericNodeId);
      const existingHypercites = existing?.hypercites || [];
      // THE GATE (see domIsTrustworthyForContent): decided BEFORE the content is
      // extracted, so a refused node never even builds a payload from the DOM.
      const domTrusted = node
        ? domIsTrustworthyForContent(node, existing, options.source ?? 'heal', IDnumerical)
        : false;
      const processedData = node && domTrusted
        ? processNodeContentHighlightsAndCites(node, existingHypercites)
        : null;

      // A rendered node we refused to read, whose caller supplied no explicit
      // HTML, has nothing left to write — so skip it rather than re-put it.
      // Two reasons, both load-bearing:
      //   - with NO stored record, the new-record branch below would store
      //     `content: ""`, replacing a node we merely declined to look at with
      //     an empty one.
      //   - with one, re-putting unchanged content still runs
      //     `updateBookTimestamp`, which bumps `library.timestamp` and thereby
      //     makes the book's file cache STALE — and a stale cache means
      //     `TextController::buildFirstChunkPrerender` serves an empty `<main>`.
      //     A refused read-mode heal must not cost the book its prerender.
      // Scoped to `node && record.html === undefined` on purpose: when the node
      // isn't in the DOM, or the caller passed HTML of its own, the content does
      // not come from the live DOM and this gate is not about it.
      if (node && !domTrusted && record.html === undefined) {
        return;
      }

      // ✅ EXTRACT node_id from data-node-id attribute
      const nodeIdFromDOM = node ? node.getAttribute('data-node-id') : null;

      // Hypercite absence reconciliation: diff the PREVIOUS content against the
      // live element — a <u>/<a> gone from a node saved from live DOM (and from
      // the whole document) means a deletion whose mutation batch may have been
      // dropped. Reconciled after tx.oncomplete (see absenceReconciler.ts).
      if (existing && node && processedData) {
        const candidate = collectAbsenceCandidates(existing.content, node, bookId, asLineId(IDnumerical));
        if (candidate) absenceCandidates.push(candidate);
      }

      // 🔍 DEBUG: Log node_id extraction
      verbose.content(`node_id extraction: record.id=${record.id}, finalNodeId=${IDnumerical}, node=${node?.tagName}, nodeIdFromDOM=${nodeIdFromDOM}`, 'indexedDB/nodes/batch');
      if (node && !nodeIdFromDOM) {
        verbose.content('Node found but no data-node-id attribute', '/indexedDB/nodes/batch.ts', node.outerHTML.substring(0, 200));
      }

      let toSave: NodeRecord;
      if (existing) {
        toSave = { ...existing };
        if (processedData) {
          toSave.content = processedData.content;
          // ✅ Update footnotes from extracted data (important for renumbering on delete)
          toSave.footnotes = processedData.footnotes || [];
          // ✅ Update citations from extracted data.
          // DELIBERATE: citations removed from the text are NOT cleaned out of the
          // bibliography store/table — keeping the reference record means undo or
          // re-pasting the citation works cleanly without a server round-trip.
          toSave.citations = processedData.citations || [];
          // ✅ NEW SYSTEM: Don't set arrays here - they'll be rebuilt from normalized tables
          // Keep existing arrays or initialize empty if missing
          if (!toSave.hyperlights) toSave.hyperlights = [];
          if (!toSave.hypercites) toSave.hypercites = [];
        } else {
          toSave.content = record.html || existing.content;
        }
        // ✅ FIX: Determine chunk_id from DOM if not provided
        if (record.chunk_id !== undefined) {
          toSave.chunk_id = record.chunk_id;
        } else {
          toSave.chunk_id = determineChunkIdFromDOM(IDnumerical);
        }
        // ✅ UPDATE node_id from DOM if available
        if (nodeIdFromDOM) {
          toSave.node_id = nodeIdFromDOM;
        }
      } else {
        toSave = {
          book: bookId,
          startLine: finalNumericNodeId,
          chunk_id: record.chunk_id !== undefined ? record.chunk_id : determineChunkIdFromDOM(IDnumerical),
          node_id: nodeIdFromDOM || null,
          content: processedData ? processedData.content : record.html || "",
          footnotes: processedData ? processedData.footnotes : [],
          citations: processedData ? processedData.citations : [],
          hyperlights: processedData ? processedData.hyperlights : [],
          hypercites: processedData ? processedData.hypercites : [],
        };
      }

      // 🔍 DEBUG: Log what's being saved
      verbose.content(`Saving to IndexedDB: startLine=${toSave.startLine}, node_id=${toSave.node_id}, hasContent=${!!toSave.content}`, 'indexedDB/nodes/batch');
      chunksStore.put(toSave);
      allSavedNodes.push(toSave);

      if (processedData) {
        updateHyperlightRecords(
          processedData.hyperlights,
          lightsStore,
          bookId,
          finalNumericNodeId,
          allSavedHyperlights,
          node!,
        );
        updateHyperciteRecords(
          processedData.hypercites,
          citesStore,
          bookId,
          allSavedHypercites,
          node!,
        );
      }
    });
    await Promise.all(processPromises);

    return new Promise<void>((resolve, reject) => {
      tx.oncomplete = async () => {
        // Skip both timestamp update and queueForSync if skipHistory is true
        // (for automatic operations like marker restoration during page load)
        // This prevents spurious syncs that could trigger 409 stale data errors
        // A read-mode heal (the default source) is pushed only for a book this browser
        // may edit. For anyone else it stays local: no timestamp bump, no queued sync —
        // the server would 403 it, and the failed batch would block the retry queue.
        const pushToServer = (options.source ?? 'heal') === 'edit' || await mayPushHeal(bookId);
        if (!options.skipHistory && pushToServer) {
          await updateBookTimestamp(bookId);
          allSavedNodes.forEach((chunk) => {
            const originalChunk = originalNodeStates.get(chunk.startLine);
            queueForSync(
              "nodes",
              chunk.startLine,
              "update",
              chunk,
              originalChunk,
              options.skipRedoClear || false,
            );
          });
          allSavedHyperlights.forEach((hl) => {
            queueForSync("hyperlights", hl.hyperlight_id, "update", hl, null, options.skipRedoClear || false);
          });
          allSavedHypercites.forEach((hc) => {
            queueForSync("hypercites", hc.hyperciteId, "update", hc, null, options.skipRedoClear || false);
          });
        }

        // Auto-sync first node to library title (only if node 100 was updated)
        const firstNode = allSavedNodes.find(chunk => chunk.startLine === 100);
        if (firstNode) {
          debouncedTitleSync(bookId, firstNode.content);
        }

        // ✅ NEW SYSTEM: Rebuild node arrays from normalized tables for all affected nodes
        const affectedDataNodeIDs = allSavedNodes
          .map(chunk => chunk.node_id)
          .filter((id): id is string => Boolean(id));

        if (affectedDataNodeIDs.length > 0) {
          try {
            const { rebuildNodeArrays, getNodesByDataNodeIDs } = await import('../hydration/rebuild');
            const allNodes = await getNodesByDataNodeIDs(affectedDataNodeIDs);
            // Filter to correct book — getNodesByDataNodeIDs may return a parent book's
            // node when the same node_id exists in both parent and sub-book.
            const nodes = allNodes.filter(n => n.book === bookId);
            if (nodes.length > 0) {
              await rebuildNodeArrays(nodes);
            }
          } catch (error) {
            log.error('Error rebuilding arrays after batch update', '/indexedDB/nodes/batch.ts', error);
            // Don't fail the whole operation if rebuild fails
          }
        }

        // Reconcile hypercites whose DOM elements vanished from the saved
        // nodes. skipHistory writes are internal housekeeping (marker
        // restoration, hydration) — never reconcile those.
        if (!options.skipHistory && absenceCandidates.length > 0) {
          scheduleAbsenceReconciliation(absenceCandidates);
        }

        // 📝 Trigger footnote renumbering after batch update if footnotes were affected
        // Skip if caller handles renumbering (e.g., footnoteInserter.js)
        if (!options.skipFootnoteRenumber) {
          // Compare before/after to detect both additions AND deletions
          const normalizeFootnoteIds = (arr?: NodeRecord['footnotes']) =>
            (arr || []).map(f => typeof f === 'string' ? f : f?.id).filter(Boolean).sort();
          const nodesWithFootnoteChanges = allSavedNodes.filter(node => {
            const originalNode = originalNodeStates.get(node.startLine);
            const oldIds = normalizeFootnoteIds(originalNode?.footnotes);
            const newIds = normalizeFootnoteIds(node.footnotes);
            // Trigger if footnote count changed (added or deleted) — ID-only comparison ignores format differences
            const changed = oldIds.length !== newIds.length ||
                   JSON.stringify(oldIds) !== JSON.stringify(newIds);
            return changed;
          });

          if (nodesWithFootnoteChanges.length > 0) {
            try {
              const { rebuildAndRenumber } = await import('../../footnotes/FootnoteNumberingService');
              const allNodes = await getNodesFromIndexedDB(bookId);
              if (allNodes && allNodes.length > 0) {
                await rebuildAndRenumber(bookId, allNodes);
              }
            } catch (error) {
              log.error('Error triggering footnote renumbering', '/indexedDB/nodes/batch.ts', error);
              // Don't fail the whole operation if renumbering fails
            }
          }
        }

        resolve();
      };
      tx.onerror = () => reject(tx.error);
      tx.onabort = () => reject(new Error("Batch transaction aborted"));
    });
  });
}

/**
 * Batch delete multiple IndexedDB records
 *
 * @param {Array} IDnumericals - Array of node IDs to delete
 * @param {Map} deletionMap - Map of IDnumerical -> data-node-id for deleted nodes
 * @param {string} bookId - Book ID to delete from (required for sub-book support)
 * @returns {Promise<void>}
 */
export async function batchDeleteIndexedDBRecords(
  IDnumericals: string[],
  deletionMap: Map<string, string | null | undefined> = new Map(),
  bookIdParam: BookId | null = null,
): Promise<void> {
  return withPending(async () => {
    // ✅ FIX: Accept bookId as parameter for sub-book support
    // Fallback to DOM lookup only if not provided (backwards compatibility)
    const bookId: BookId = asBookId(bookIdParam || document.querySelector(".main-content")?.id || book || LATEST);

    // ✅ OPTIMIZATION: Remove duplicates using Set
    const uniqueIDnumericals = [...new Set(IDnumericals)];

    try {
      const db = await openDatabase();

      // Ghost-anchor pre-pass (BEFORE the readwrite tx, so the nodes are still
      // present): for each deleted numeric id, find the nearest PRECEDING
      // SURVIVING node's data-node-id. Tombstoned highlights store it as
      // _ghost_anchor_node — node_ids never change under renumbering, so the
      // ghost stays pinned to its neighborhood forever, unlike the frozen
      // startLine number (which drifts as the book is renumbered around it).
      const deletingNums = new Set(
        uniqueIDnumericals.filter(id => NUMERIC_NODE_ID.test(String(id))).map(id => parseNodeId(id)),
      );
      const ghostAnchorByDeletedId = new Map<number, string>();
      // deleted data-node-id → its numeric id, for re-anchoring ghosts whose
      // EXISTING anchor is among the nodes deleted in this batch.
      const numByDeletedNodeId = new Map<string, number>();
      for (const [idNumerical, dataNodeId] of deletionMap) {
        if (dataNodeId && NUMERIC_NODE_ID.test(String(idNumerical))) {
          numByDeletedNodeId.set(dataNodeId, parseNodeId(idNumerical));
        }
      }
      try {
        const preTx = db.transaction('nodes', 'readonly');
        const bookIdx = preTx.objectStore('nodes').index('book');
        const bookNodes = await new Promise<NodeRecord[]>((resolve) => {
          const req = bookIdx.getAll(IDBKeyRange.only(bookId));
          req.onsuccess = () => resolve((req.result as NodeRecord[]) || []);
          req.onerror = () => resolve([]);
        });
        const survivors = bookNodes
          .filter(n => n.node_id && Number.isFinite(Number(n.startLine)) && !deletingNums.has(Number(n.startLine)))
          .sort((a, b) => Number(a.startLine) - Number(b.startLine));
        for (const deletedNum of deletingNums) {
          let anchor: NodeRecord | null = null;
          for (const n of survivors) {
            if (Number(n.startLine) < deletedNum) anchor = n;
            else break;
          }
          if (anchor?.node_id) ghostAnchorByDeletedId.set(deletedNum, anchor.node_id);
        }
      } catch { /* anchor is best-effort — tombstoning proceeds without it */ }

      const tx = db.transaction(
        ["nodes", "hyperlights", "hypercites"],
        "readwrite"
      );

      const chunksStore = tx.objectStore("nodes");
      const lightsStore = tx.objectStore("hyperlights");
      const citesStore = tx.objectStore("hypercites");

      // This object will collect the full data of everything we delete.
      const deletedData: {
        nodes: NodeRecord[];
        hyperlights: HyperlightRecord[];
        hypercites: HyperciteRecord[];
      } = {
        nodes: [],
        hyperlights: [],
        hypercites: []
      };

      // Single-node highlights/hypercites whose only node is being deleted are NOT
      // deleted — they are TOMBSTONED (charData -1/-1, the deterministic deleted-text
      // marker shared with the server-side CharDataRecalculator; hypercites also flip
      // to relationshipStatus 'ghost') so the ghost systems keep them navigable and
      // citedIN links never dangle. Collected here, synced as UPDATEs post-commit.
      const tombstonedHyperlights: Array<{ tomb: HyperlightRecord; original: HyperlightRecord }> = [];
      const tombstonedHypercites: Array<{ tomb: HyperciteRecord; original: HyperciteRecord }> = [];

      let processedCount = 0;
      let errorCount = 0;

      // ✅ OPTIMIZATION: Build lookup sets ONCE for O(1) checks in cursor scans
      const deletedIDnumericals = new Set(
        uniqueIDnumericals.filter(id => NUMERIC_NODE_ID.test(String(id))).map(id => parseNodeId(id)),
      );
      const deletedDataNodeIDs = new Set(Array.from(deletionMap.values()).filter((v): v is string => Boolean(v)));

      verbose.content(`OPTIMIZATION: Will scan highlights/hypercites once for ${deletedIDnumericals.size} deleted nodes (${deletedDataNodeIDs.size} data-node-ids)`, 'indexedDB/nodes/batch');

      // Track which highlights/hypercites we've already processed (avoid N cursor scans)
      let highlightsProcessed = 0;
      let hypercitesProcessed = 0;

      // Process each node ID for deletion
      const deletePromises = uniqueIDnumericals.map(async (IDnumerical, index) => {
        if (!NUMERIC_NODE_ID.test(IDnumerical)) {
          verbose.content(`Skipping deletion – invalid node ID: ${IDnumerical}`, '/indexedDB/nodes/batch.ts');
          errorCount++;
          return;
        }

        const numericNodeId = parseNodeId(IDnumerical);
        const compositeKey = [bookId, numericNodeId];

        return new Promise<void>((resolve, reject) => {
          const getReq = chunksStore.get(compositeKey);

          getReq.onsuccess = () => {
            const existing = getReq.result as NodeRecord | undefined;

            if (existing) {
              // ✅ CHANGE 1: Store the original record for the history log.
              // We no longer need the `_deleted: true` flag.
              deletedData.nodes.push(existing); // This is the record to ADD BACK on UNDO

              const deleteReq = chunksStore.delete(compositeKey);
              deleteReq.onsuccess = () => {
                processedCount++;
                resolve();
              };
              deleteReq.onerror = () => {
                errorCount++;
                log.error(`Failed to delete ${IDnumerical}`, '/indexedDB/nodes/batch.ts', deleteReq.error);
                reject(deleteReq.error);
              };

              // ✅ OPTIMIZATION: Only scan highlights/hypercites ONCE for the first node
              // All subsequent nodes will be handled in the same scan via Set lookups
              if (index === 0) {
                try {
                  // ✅ OPTIMIZED: Single cursor scan for ALL hyperlights
                  const bookIndex = lightsStore.index("book");
                  const bookRange = IDBKeyRange.only(bookId);
                  const lightReq = bookIndex.openCursor(bookRange);

                  lightReq.onsuccess = () => {
                    const cursor = lightReq.result;
                    if (cursor) {
                      const highlight = cursor.value as HyperlightRecord;

                      // ✅ OPTIMIZATION: O(1) Set lookup instead of iterating through each deleted node.
                      // startLine is a mixed-type legacy field (number on create, varchar string on
                      // server-load) — coerce to a number for this OLD-schema Set<number> check.
                      const startLineNum = highlight.startLine != null ? Number(highlight.startLine) : NaN;
                      const affectsDeletedNode =
                        deletedIDnumericals.has(startLineNum) || // OLD schema check
                        (highlight.node_id && Array.isArray(highlight.node_id) &&
                         highlight.node_id.some(dataNodeID => deletedDataNodeIDs.has(dataNodeID))); // NEW schema check

                      // Re-anchor an existing GHOST whose anchor node is being deleted:
                      // walk it up to the deleted anchor's own surviving predecessor
                      // (already computed in the pre-pass), so the renumber-proof anchor
                      // chain never dangles. No survivor → drop the anchor and let the
                      // stored-startLine fallback take over.
                      if (!affectsDeletedNode
                          && highlight._ghost_anchor_node
                          && deletedDataNodeIDs.has(highlight._ghost_anchor_node)) {
                        const deletedAnchorNum = numByDeletedNodeId.get(highlight._ghost_anchor_node);
                        const replacement = deletedAnchorNum !== undefined
                          ? ghostAnchorByDeletedId.get(deletedAnchorNum)
                          : undefined;
                        if (replacement) {
                          highlight._ghost_anchor_node = replacement;
                        } else {
                          delete highlight._ghost_anchor_node;
                        }
                        cursor.update(highlight);
                      }

                      if (affectsDeletedNode) {
                        highlightsProcessed++;

                        // Find which deleted data-node-id this affects (for tracking)
                        const affectedDataNodeID = highlight.node_id?.find(dataNodeID => deletedDataNodeIDs.has(dataNodeID));

                        // Check if multi-node highlight
                        if (highlight.node_id && highlight.node_id.length > 1) {
                          // Multi-node highlight - mark node for deletion cleanup
                          if (!highlight._deleted_nodes) {
                            highlight._deleted_nodes = [];
                          }
                          if (affectedDataNodeID && !highlight._deleted_nodes.includes(affectedDataNodeID)) {
                            highlight._deleted_nodes.push(affectedDataNodeID);
                          }

                          // Save updated highlight (don't delete it!)
                          cursor.update(highlight);
                        } else {
                          // Single-node highlight — its only node is being deleted.
                          // NEVER destroy the record (this used to cursor.delete() +
                          // queue a server delete, annihilating the highlight AND its
                          // annotation sub-book — invisible to the ghost system).
                          // Instead: TOMBSTONE every charData range at -1/-1 (the
                          // deterministic deleted-text marker, same contract as the
                          // server-side CharDataRecalculator), keep orphan bookkeeping,
                          // and sync as an UPDATE so the server keeps the record too.
                          // Ghost surfaces (arrows / ledger / 👻 bubble) read charStart<0.
                          const original: HyperlightRecord = { ...highlight, charData: { ...(highlight.charData || {}) } };
                          highlight._orphaned_at = Date.now();
                          highlight._orphaned_from_node = affectedDataNodeID || String(highlight.startLine ?? '');
                          // Renumber-proof position anchor: the nearest surviving
                          // preceding node's data-node-id (see the pre-pass above).
                          const ghostAnchor = ghostAnchorByDeletedId.get(startLineNum);
                          if (ghostAnchor) highlight._ghost_anchor_node = ghostAnchor;
                          if (!highlight._deleted_nodes) {
                            highlight._deleted_nodes = [];
                          }
                          if (affectedDataNodeID && !highlight._deleted_nodes.includes(affectedDataNodeID)) {
                            highlight._deleted_nodes.push(affectedDataNodeID);
                          }
                          highlight.charData = highlight.charData || {};
                          for (const nid of Object.keys(highlight.charData)) {
                            highlight.charData[nid] = { charStart: -1, charEnd: -1 };
                          }
                          cursor.update(highlight);
                          tombstonedHyperlights.push({ tomb: highlight, original });
                        }
                      }

                      cursor.continue();
                    } else {
                      // Cursor complete - log optimization results (verbose)
                      if (highlightsProcessed > 0) {
                        verbose.content(`OPTIMIZATION: Processed ${highlightsProcessed} highlights in single cursor scan`, 'indexedDB/nodes/batch');
                      }
                    }
                  };
                } catch (lightError) {
                  log.error('Error updating hyperlights', '/indexedDB/nodes/batch.ts', lightError);
                }

                try {
                  // ✅ OPTIMIZED: Single cursor scan for ALL hypercites
                  const citeIndex = citesStore.index("book");
                  const citeRange = IDBKeyRange.only(bookId);
                  const citeReq = citeIndex.openCursor(citeRange);

                  citeReq.onsuccess = () => {
                    const cursor = citeReq.result;
                    if (cursor) {
                      const hypercite = cursor.value as HyperciteRecord & { startLine?: number };

                      // ✅ OPTIMIZATION: O(1) Set lookup
                      const affectsDeletedNode =
                        deletedIDnumericals.has(hypercite.startLine!) || // OLD schema check
                        (hypercite.node_id && Array.isArray(hypercite.node_id) &&
                         hypercite.node_id.some(dataNodeID => deletedDataNodeIDs.has(dataNodeID))); // NEW schema check

                      if (affectsDeletedNode) {
                        hypercitesProcessed++;

                        // Find which deleted data-node-id this affects
                        const affectedDataNodeID = hypercite.node_id?.find(dataNodeID => deletedDataNodeIDs.has(dataNodeID));

                        // Check if multi-node hypercite
                        if (hypercite.node_id && hypercite.node_id.length > 1) {
                          // Multi-node hypercite - mark node for deletion cleanup
                          if (!hypercite._deleted_nodes) {
                            hypercite._deleted_nodes = [];
                          }
                          if (affectedDataNodeID && !hypercite._deleted_nodes.includes(affectedDataNodeID)) {
                            hypercite._deleted_nodes.push(affectedDataNodeID);
                          }

                          // Save updated hypercite (don't delete it!)
                          cursor.update(hypercite);
                        } else {
                          // Single-node hypercite — its only node is being deleted.
                          // NEVER destroy the record (this used to cursor.delete() +
                          // queue a server delete, annihilating another user's cite
                          // and dangling every citedIN link pointing at it). Mirror
                          // the highlight treatment: tombstone charData at -1/-1,
                          // flip relationshipStatus to 'ghost' (the existing ghost
                          // tombstone/nav machinery takes over), capture the
                          // renumber-proof neighbor anchor, sync as an UPDATE.
                          const originalCite: HyperciteRecord = { ...hypercite, charData: { ...(hypercite.charData || {}) } };
                          hypercite._orphaned_at = Date.now();
                          hypercite._orphaned_from_node = affectedDataNodeID || String(hypercite.startLine ?? '');
                          if (!hypercite._deleted_nodes) {
                            hypercite._deleted_nodes = [];
                          }
                          if (affectedDataNodeID && !hypercite._deleted_nodes.includes(affectedDataNodeID)) {
                            hypercite._deleted_nodes.push(affectedDataNodeID);
                          }
                          hypercite.charData = hypercite.charData || {};
                          for (const nid of Object.keys(hypercite.charData)) {
                            hypercite.charData[nid] = { charStart: -1, charEnd: -1 };
                          }
                          hypercite.relationshipStatus = 'ghost';
                          const citeAnchor = ghostAnchorByDeletedId.get(Number(hypercite.startLine));
                          if (citeAnchor) hypercite._ghost_anchor_node = citeAnchor;
                          cursor.update(hypercite);
                          tombstonedHypercites.push({ tomb: hypercite, original: originalCite });
                        }
                      }

                      // Re-anchor a ghost cite whose anchor node is being deleted
                      // (mirror of the highlight re-anchor pass above).
                      if (!affectsDeletedNode
                          && hypercite._ghost_anchor_node
                          && deletedDataNodeIDs.has(hypercite._ghost_anchor_node)) {
                        const deletedAnchorNum = numByDeletedNodeId.get(hypercite._ghost_anchor_node);
                        const replacement = deletedAnchorNum !== undefined
                          ? ghostAnchorByDeletedId.get(deletedAnchorNum)
                          : undefined;
                        if (replacement) {
                          hypercite._ghost_anchor_node = replacement;
                        } else {
                          delete hypercite._ghost_anchor_node;
                        }
                        cursor.update(hypercite);
                      }

                      cursor.continue();
                    } else {
                      // Cursor complete - log optimization results (verbose)
                      if (hypercitesProcessed > 0) {
                        verbose.content(`OPTIMIZATION: Processed ${hypercitesProcessed} hypercites in single cursor scan`, 'indexedDB/nodes/batch');
                      }
                    }
                  };
                } catch (citeError) {
                  log.error('Error updating hypercites', '/indexedDB/nodes/batch.ts', citeError);
                }
              }
            } else {
              // Silently skip - node already deleted or never existed
              resolve();
            }
          };

          getReq.onerror = () => reject(getReq.error);
        });
      });

      await Promise.all(deletePromises);

      return new Promise<void>((resolve, reject) => {
        tx.oncomplete = async () => {
          await updateBookTimestamp(bookId);

          // Queue deleted records for PostgreSQL sync
          // ⚠️ DIAGNOSTIC: Log when many nodes are being queued for deletion
          if (deletedData.nodes.length > 10) {
            verbose.content(`MASS DELETION QUEUED: ${deletedData.nodes.length} nodes`, '/indexedDB/nodes/batch.ts', {
              stack: new Error().stack,
              nodeIds: deletedData.nodes.slice(0, 5).map(n => n.startLine),
              timestamp: Date.now()
            });
          }
          deletedData.nodes.forEach((record) => {
            queueForSync("nodes", record.startLine, "delete", record);
          });
          deletedData.hyperlights.forEach((record) => {
            queueForSync("hyperlights", record.hyperlight_id, "delete", record);
          });
          // Tombstoned (not deleted) annotations: UPDATE sync keeps the server record —
          // they become ghosts, never deletions. originalData preserves undo.
          tombstonedHyperlights.forEach(({ tomb, original }) => {
            queueForSync("hyperlights", tomb.hyperlight_id, "update", tomb, original);
          });
          tombstonedHypercites.forEach(({ tomb, original }) => {
            queueForSync("hypercites", tomb.hyperciteId, "update", tomb, original);
          });
          deletedData.hypercites.forEach((record) => {
            queueForSync("hypercites", record.hyperciteId, "delete", record);
          });

          // ✅ NEW SYSTEM: Rebuild arrays for remaining nodes affected by multi-node highlights/hypercites
          try {
            // Collect all remaining data-node-ids from deletionMap that weren't deleted
            const deletedDataNodeIDs = Array.from(deletionMap.values()).filter((v): v is string => Boolean(v));

            if (deletedDataNodeIDs.length > 0) {
              const db = await openDatabase();

              // Find nodes that might have been affected by the deleted nodes
              // (nodes that share highlights/hypercites with deleted nodes)
              const affectedDataNodeIDs = new Set<string>();

              // Query hyperlights to find which nodes are affected
              const lightTx = db.transaction('hyperlights', 'readonly');
              const lightStore = lightTx.objectStore('hyperlights');
              const allLights = await new Promise<HyperlightRecord[]>((resolve, reject) => {
                const req = lightStore.getAll();
                req.onsuccess = () => resolve(req.result || []);
                req.onerror = () => reject(req.error);
              });

              allLights.forEach(light => {
                if (light._deleted_nodes && light._deleted_nodes.some(dataNodeID => deletedDataNodeIDs.includes(dataNodeID))) {
                  // This highlight was affected - rebuild its remaining nodes
                  light.node_id.forEach(dataNodeID => {
                    if (!deletedDataNodeIDs.includes(dataNodeID)) {
                      affectedDataNodeIDs.add(dataNodeID);
                    }
                  });
                }
              });

              // Query hypercites similarly
              const citeTx = db.transaction('hypercites', 'readonly');
              const citeStore = citeTx.objectStore('hypercites');
              const allCites = await new Promise<HyperciteRecord[]>((resolve, reject) => {
                const req = citeStore.getAll();
                req.onsuccess = () => resolve(req.result || []);
                req.onerror = () => reject(req.error);
              });

              allCites.forEach(cite => {
                if (cite._deleted_nodes && cite._deleted_nodes.some(dataNodeID => deletedDataNodeIDs.includes(dataNodeID))) {
                  // This hypercite was affected - rebuild its remaining nodes
                  cite.node_id.forEach(dataNodeID => {
                    if (!deletedDataNodeIDs.includes(dataNodeID)) {
                      affectedDataNodeIDs.add(dataNodeID);
                    }
                  });
                }
              });

              if (affectedDataNodeIDs.size > 0) {
                const affectedNodes = await getNodesByDataNodeIDs([...affectedDataNodeIDs]);
                await rebuildNodeArrays(affectedNodes);
              }
            }
          } catch (hydrationError) {
            log.error('Error rebuilding arrays after deletion', '/indexedDB/nodes/batch.ts', hydrationError);
            // Don't fail the whole operation if hydration fails
          }

          resolve();
        };
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(new Error("Batch deletion transaction aborted"));
      });
    } catch (error) {
      log.error('Error in batchDeleteIndexedDBRecords', '/indexedDB/nodes/batch.ts', error);
      throw error;
    }
  });
}

// Note: batchUpdateMigratedNodes was removed - footnote migration is now handled
// server-side in DatabaseToIndexedDBController.php
