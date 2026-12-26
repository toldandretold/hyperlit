import { log, verbose } from '../utilities/logger';

import {
  openDatabase,
  updateHistoryLog,
  executeSyncPayload,
} from "../indexedDB/index.js";

let isRetrying = false; // Prevents multiple retries at once

async function retryFailedBatches() {
  if (isRetrying || !navigator.onLine) {
    return;
  }
  isRetrying = true;

  try {
    const db = await openDatabase();
    const tx = db.transaction("historyLog", "readonly");
    const store = tx.objectStore("historyLog");
    const index = store.index("status");

    // Get both "failed" and "pending" batches (pending = saved while offline)
    const [failedLogs, pendingLogs] = await Promise.all([
      new Promise<any[]>((resolve, reject) => {
        const request = index.getAll("failed");
        request.onsuccess = () => resolve(request.result || []);
        request.onerror = () => reject(request.error);
      }),
      new Promise<any[]>((resolve, reject) => {
        const request = index.getAll("pending");
        request.onsuccess = () => resolve(request.result || []);
        request.onerror = () => reject(request.error);
      })
    ]);

    const logsToRetry = [...failedLogs, ...pendingLogs];

    if (logsToRetry.length === 0) {
      isRetrying = false;
      return;
    }

    verbose.content(`Retrying ${logsToRetry.length} pending sync batches (${failedLogs.length} failed, ${pendingLogs.length} pending)`, 'initializePage.js');

    const CHUNK_SIZE = 500; // Max nodes per request to stay under server timeout

    let successCount = 0;
    for (const log of logsToRetry) {
      try {
        // --- START: Build a clean payload for syncing ---
        const historyPayload = log.payload;
        const allNodes = historyPayload.updates.nodes || [];
        const baseDeletions = {
          nodes: (historyPayload.deletions.nodes || []).filter(
            (d: any) => !(historyPayload.updates.nodes || []).some((u: any) => u.startLine === d.startLine)
          ),
          hypercites: (historyPayload.deletions.hypercites || []).filter(
            (d: any) => !(historyPayload.updates.hypercites || []).some((u: any) => u.hyperciteId === d.hyperciteId)
          ),
          hyperlights: (historyPayload.deletions.hyperlights || []).filter(
            (d: any) => !(historyPayload.updates.hyperlights || []).some((u: any) => u.hyperlight_id === d.hyperlight_id)
          ),
        };
        // --- END: Build a clean payload for syncing ---

        if (allNodes.length <= CHUNK_SIZE) {
          // Small batch — send in one go (normal edits)
          const syncPayload = {
            book: historyPayload.book,
            // Carry the optimistic-concurrency base this batch had when it was QUEUED, so a
            // replay 409s if the server has moved on since (the whole point of parking stale).
            base_timestamp: historyPayload.base_timestamp,
            updates: {
              nodes: allNodes,
              hypercites: historyPayload.updates.hypercites || [],
              hyperlights: historyPayload.updates.hyperlights || [],
              footnotes: historyPayload.updates.footnotes || [],
              library: historyPayload.updates.library || null,
            },
            deletions: baseDeletions,
          };
          await executeSyncPayload(syncPayload);
        } else {
          // Large batch (e.g. renumbering) — chunk to avoid server timeout
          console.log(`📦 Chunking large batch ${log.id}: ${allNodes.length} nodes in chunks of ${CHUNK_SIZE}`);
          for (let i = 0; i < allNodes.length; i += CHUNK_SIZE) {
            const nodeBatch = allNodes.slice(i, i + CHUNK_SIZE);
            const isFirstChunk = i === 0;
            const syncPayload = {
              book: historyPayload.book,
              base_timestamp: historyPayload.base_timestamp,
              updates: {
                nodes: nodeBatch,
                // Only include non-node data in the first chunk to avoid duplicates
                hypercites: isFirstChunk ? (historyPayload.updates.hypercites || []) : [],
                hyperlights: isFirstChunk ? (historyPayload.updates.hyperlights || []) : [],
                footnotes: isFirstChunk ? (historyPayload.updates.footnotes || []) : [],
                library: isFirstChunk ? (historyPayload.updates.library || null) : null,
              },
              deletions: isFirstChunk ? baseDeletions : { nodes: [], hypercites: [], hyperlights: [] },
            };
            console.log(`  📤 Chunk ${Math.floor(i / CHUNK_SIZE) + 1}/${Math.ceil(allNodes.length / CHUNK_SIZE)}: ${nodeBatch.length} nodes`);
            await executeSyncPayload(syncPayload);
          }
          console.log(`✅ All chunks synced for batch ${log.id}`);
        }

        log.status = "synced";
        await updateHistoryLog(log);
        successCount++;
      } catch (error: any) {
        // 409 STALE_DATA: the server has a newer version, so this batch can NEVER
        // sync — it was edited against an out-of-date copy. Park it as 'stale'
        // (terminal) so it stops re-POSTing on every page load, and keep going so
        // an unrelated stale batch doesn't block the rest of the run. The user's
        // recovery (purge + fresh pull, with a chance to download the lost edit)
        // is driven by the 409 overlay shown from executeSyncPayload.
        if (error?.code === 'STALE_DATA') {
          log.status = "stale";
          await updateHistoryLog(log);
          console.warn(`📵 Batch ${log.id} is stale (server newer) — parked, will not retry.`);
          continue;
        }
        // 403: this browser may not write this book, so the batch can never sync. Park
        // it as 'forbidden' and KEEP GOING — before this, a refused read-mode footnote
        // renumber sat here as 'failed' and the `break` below stopped every later batch
        // (an owner's real offline edits included) from ever replaying.
        if (error?.status === 403) {
          log.status = "forbidden";
          await updateHistoryLog(log);
          verbose.content(`Batch ${log.id} refused (403) — parked, will not retry`, 'pageLoad/onlineRetry.ts');
          continue;
        }
        verbose.content(`Retry for batch ${log.id} failed`, 'initializePage.js', error);
        break;
      }
    }

    // 📡 Show green glow if we successfully synced any batches
    if (successCount > 0) {
      console.log(`✅ Successfully synced ${successCount} pending batches after coming online`);
      try {
        const { glowCloudSyncSuccess } = await import('../components/cloudRef/editIndicator');
        glowCloudSyncSuccess();
      } catch (e) {
        // Edit indicator might not be loaded if user hasn't edited
      }
    }
  } catch (error: any) {
    log.error('Critical error during retry process', 'initializePage.js', error);
  } finally {
    isRetrying = false;
  }
}

// Track if online listener is attached
let onlineListenerAttached = false;

// ✅ STEP 3: A setup function to attach the event listeners
export function setupOnlineSyncListener() {
  // Immediately check for failed batches when the app loads
  retryFailedBatches();

  // Only add listener if not already attached
  if (!onlineListenerAttached) {
    window.addEventListener("online", retryFailedBatches);
    onlineListenerAttached = true;
  }
}

// Cleanup function to remove online listener
export function cleanupOnlineSyncListener() {
  if (onlineListenerAttached) {
    window.removeEventListener("online", retryFailedBatches);
    onlineListenerAttached = false;
  }
}

export { retryFailedBatches };
