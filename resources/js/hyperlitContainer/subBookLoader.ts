/**
 * Sub-Book Loader
 * Handles loading and rendering of sub-books (hyperlight annotations / footnotes)
 * within the hyperlit container's scroller div.
 */

import { createLazyLoader, loadNextChunkFixed, loadPreviousChunkFixed, createChunkElement } from '../lazyLoader/index';
// NOTE: hyperlights/index.js and hypercites/index.js are imported DYNAMICALLY
// (inside async functions) to break a circular dependency chain:
//   subBookLoader → hyperlights/index → hyperlitContainer/index → (dynamic) subBookLoader
// Static imports here would leave subBookLoaders in the TDZ during module evaluation.
import { getNodesFromIndexedDB, writeNodes } from '../indexedDB/index';
import { lazyLoaders } from '../pageLoad/index';
import { generateDataNodeId } from '../utilities/IDfunctions';
import { asChunkId } from '../utilities/idHelpers';
import { setChunkLoadingInProgress, clearChunkLoadingInProgress } from '../lazyLoader/utilities/chunkLoadingState';
import { log } from '../utilities/logger';
import { trackSubBookRefresh } from '../utilities/subBookRefresh';

import { subBookLoaders, enrichedSubBooks } from './subBookState.js';
import { registerSubBookActions } from './subBookActions';
export { subBookLoaders };

/**
 * Strip duplicate `id="Fn..."` attributes from `<a fn-count-id>` anchors
 * inside a sub-book container.
 *
 * The footnote's content includes an `<a fn-count-id="N" id="Fn..."></a>`
 * marker (the anchor destination for in-document scroll). The parent book's
 * `<sup fn-count-id="N" id="Fn..." class="footnote-ref">` also carries that
 * same id (it's the click target). When the sub-book is rendered as a
 * popup, both exist simultaneously → duplicate id, breaking any code that
 * looks up the element by id. Strip the id from the in-popup anchor; the
 * `fn-count-id` attribute is still there for any code that needs the pair.
 */
function stripDuplicateFnIdsInSubBook(rootEl: any) {
  if (!rootEl) return;
  rootEl.querySelectorAll('a[fn-count-id][id^="Fn"]').forEach((a: any) => a.removeAttribute('id'));
}

/**
 * Insert bottom sentinel to activate lazy loading for remaining chunks.
 * Called when user clicks "[read more]" button.
 */
function insertBottomSentinel(loader: any) {
  const container = loader.container;
  const uniqueId = container.getAttribute('data-book-id') || Math.random().toString(36).substr(2, 5);
  
  // Create bottom sentinel
  const bottomSentinel = document.createElement("div");
  bottomSentinel.id = `${uniqueId}-bottom-sentinel`;
  bottomSentinel.classList.add("sentinel");
  bottomSentinel.contentEditable = "false";
  bottomSentinel.style.userSelect = "none";
  
  // Append to container
  container.appendChild(bottomSentinel);
  
  // Observe the new sentinel
  if (loader.observer) {
    loader.observer.observe(bottomSentinel);
  } else {
    log.error('No observer found for loader, sentinel may not trigger lazy loading', '/hyperlitContainer/subBookLoader.ts');
  }
  
  // Store reference on loader instance
  loader.bottomSentinel = bottomSentinel;
}

/**
 * Add "[read more]" button after content if there are more nodes beyond the preview.
 * Button click will create lazy loader and activate full lazy loading.
 * 
 * @param {string} subBookId - The sub-book ID
 * @param {HTMLElement} container - The container div
 * @param {Array} previewNodeIds - Array of preview node IDs
 * @param {HTMLElement} scrollerDiv - The scroller element
 * @param {number} totalNodes - Total number of nodes available
 */
function addReadMoreButton(subBookId: any, container: any, previewNodeIds: any, scrollerDiv: any, totalNodes: any) {
  
  // Check if button already exists
  if (container.querySelector('.expand-sub-book')) {
    return;
  }
  
  // Find the last chunk element
  const chunks = container.querySelectorAll('[data-chunk-id]');
  if (chunks.length === 0) {
    return;
  }
  
  const lastChunk = chunks[chunks.length - 1];
  
  // Create the read more button
  const readMoreButton = document.createElement('a');
  readMoreButton.className = 'expand-sub-book';
  readMoreButton.textContent = '[read more]';
  readMoreButton.href = '#';
  readMoreButton.style.cursor = 'pointer';
  readMoreButton.style.display = 'inline-block';
  readMoreButton.style.marginTop = '0.5em';
  readMoreButton.style.marginBottom = '0.5em';
  
  // Add click handler
  readMoreButton.addEventListener('click', async (e: any) => {
    e.preventDefault();
    e.stopPropagation();
    
    
    // Remove the button immediately for visual feedback
    readMoreButton.remove();
    
    // Get the current state
    const subBookState = subBookLoaders.get(subBookId);
    if (!subBookState || !subBookState.loader) {
      log.error(`Sub-book loader not found for "${subBookId}"`, '/hyperlitContainer/subBookLoader.ts');
      return;
    }
    
    const loader = subBookState.loader;
    
    // Get fresh full nodes from IndexedDB
    const freshNodes: any = await getNodesFromIndexedDB(subBookId);
    if (!freshNodes?.length) {
      return;
    }
    
    
    // Update loader with full nodes
    loader.nodes = freshNodes;
    loader.previewNodeIds = null; // Clear preview restriction
    
    // Clear currently loaded chunks to start fresh
    loader.currentlyLoadedChunks.clear();
    
    // Clear preview content
    container.innerHTML = '';
    
    // Insert bottom sentinel to activate lazy loading
    insertBottomSentinel(loader);
    
    // Start loading from chunk 0
    const firstChunkId = freshNodes[0]?.chunk_id ?? 0;
    await loader.loadChunk(firstChunkId, 'down');
  });
  
  // Insert button after the last chunk
  lastChunk.insertAdjacentElement('afterend', readMoreButton);
}

/**
 * Hydrate preview nodes with fresh hyperlights/hypercites data.
 * Re-renders chunk content with updated preview nodes (with hyperlights).
 * 
 * @param {Object} subBookState - The sub-book state object
 * @param {Array} previewNodeIds - Array of preview node IDs to hydrate
 * @param {Array} freshNodes - Fresh node data from IndexedDB (includes hyperlights/hypercites)
 */
async function hydratePreviewNodes(subBookState: any, previewNodeIds: any, freshNodes: any) {
  const { attachMarkListeners }: any = await import('../hyperlights/index');
  const { attachUnderlineClickListeners }: any = await import('../hypercites/index');
  const container = subBookState.containerDiv;

  if (previewNodeIds.length === 0) {
    return;
  }

  // Get fresh data for ONLY the preview nodes
  const previewNodes = freshNodes.filter((n: any) => previewNodeIds.includes(n.node_id));

  // Rebuild node arrays from normalized tables — IDB nodes may have stale/empty
  // hyperlights arrays (e.g. when getNodesByDataNodeIDs returned the parent's node
  // at highlight-creation time, leaving the sub-book's node un-updated).
  if (previewNodes.length > 0) {
    const { rebuildNodeArrays }: any = await import('../indexedDB/hydration/rebuild');
    await rebuildNodeArrays(previewNodes);
  }
  
  if (previewNodes.length === 0) {
    return;
  }
  
  // Group by chunk ID
  const nodesByChunk: Record<string, any> = {};
  previewNodes.forEach((node: any) => {
    if (!nodesByChunk[node.chunk_id]) {
      nodesByChunk[node.chunk_id] = [];
    }
    nodesByChunk[node.chunk_id].push(node);
  });
  
  // Re-render each chunk with fresh hyperlights/hypercites
  for (const [chunkId, chunkNodes] of Object.entries(nodesByChunk)) {
    const chunkEl: any = container.querySelector(`[data-chunk-id="${chunkId}"]`);
    if (!chunkEl) {
      continue;
    }
    
    // Create new chunk element with fresh data
    const newChunkEl = createChunkElement(chunkNodes, { bookId: subBookState.bookId });

    if (newChunkEl) {
      // Never clobber a sub-book the user is EDITING: this hydration arrives
      // late (enrichSubBookFromDB awaits a server timestamp fetch first), so
      // the innerHTML swap below can land after the container pencil enabled
      // contenteditable and the user seated a caret — the swap destroys that
      // element, focus falls to <body>, the first keystrokes silently drop,
      // and any typed-but-unsaved text is wiped. The editor owns this DOM
      // now; fresh annotation data simply waits for the next open.
      const editableHost = chunkEl.closest('.sub-book-content');
      if (editableHost?.getAttribute('contenteditable') === 'true') {
        continue;
      }

      // Identical re-render → skip: the common never-annotated case hydrates
      // to byte-identical markup, and swapping anyway churns listeners and
      // kills any caret for zero visual change.
      if (chunkEl.innerHTML === newChunkEl.innerHTML) {
        continue;
      }

      // Preserve height to prevent layout shift during re-render
      const originalHeight = chunkEl.offsetHeight;
      chunkEl.style.height = originalHeight + 'px';
      chunkEl.style.minHeight = originalHeight + 'px';

      // Suppress MutationObserver processing during innerHTML swap
      setChunkLoadingInProgress(chunkId);

      // Replace content in-place (preserving the chunk wrapper)
      chunkEl.innerHTML = newChunkEl.innerHTML;
      stripDuplicateFnIdsInSubBook(chunkEl);

      // Re-attach listeners to the updated content
      attachMarkListeners(chunkEl);
      attachUnderlineClickListeners(chunkEl);

      // Release height constraints after DOM settles
      requestAnimationFrame(() => {
        chunkEl.style.height = '';
        chunkEl.style.minHeight = '';
      });

      // Clear after mutation processing (same 100ms pattern as lazyLoaderFactory)
      setTimeout(() => clearChunkLoadingInProgress(chunkId), 100);
    }
  }
  
  // Update stored nodes
  subBookState.nodes = freshNodes;
}

async function enrichSubBookFromDB(subBookId: any, subBookState: any) {
  if (enrichedSubBooks.has(subBookId)) return;

  try {
    // ── Timestamp guard (same pattern as checkAndUpdateIfNeeded in initializePage.js) ──
    const { fetchLibraryRecordWithStatus, getLibraryObjectFromIndexedDB }: any = await import('../indexedDB/core/library');

    const [serverResult, localRecord]: any = await Promise.all([
      fetchLibraryRecordWithStatus(subBookId),
      getLibraryObjectFromIndexedDB(subBookId),
    ]);

    const serverRecord = serverResult.record;
    const serverReached = serverResult.serverReached;

    const serverTimestamp = serverRecord?.timestamp || 0;
    const localTimestamp  = localRecord?.timestamp  || 0;

    const localNodes: any = await getNodesFromIndexedDB(subBookId);
    const previewNodeIds = subBookState.previewNodeIds || [];

    // Skip destructive sync whenever local is up-to-date.
    // Server sync only needed when server actually has newer data.
    if (!serverRecord || (localRecord && serverTimestamp <= localTimestamp)) {
      // Even without sync, check if local nodes support a [read more] button
      // (handles reopens where IndexedDB has full data but initial load used preview_nodes)
      if (localNodes?.length && subBookLoaders.has(subBookId)) {
        if (localNodes.length > previewNodeIds.length && !subBookState.hasMoreContent) {
          subBookState.hasMoreContent = true;
          addReadMoreButton(subBookId, subBookState.containerDiv, previewNodeIds, subBookState.scrollerDiv, localNodes.length);
        }
      }

      // Self-healing: server CONFIRMED no record (not a network failure),
      // AND we have no local nodes, BUT we do have preview content to work with.
      if (!serverRecord && serverReached && !localNodes?.length && subBookState.nodes?.length) {
        await writeNodes(subBookState.nodes);
        const firstNode = subBookState.nodes[0];
        createSubBookOnBackend(
          subBookId, subBookState.parentBook, subBookState.itemId, subBookState.type,
          firstNode?.content || '', firstNode?.node_id
        );
        // Don't add to enrichedSubBooks — next open will re-enrich after backend has the record
        return;
      }

      // ── Annotations-only check (highlights/hypercites changed, nodes didn't) ──
      const serverAnnotationsTs = serverRecord?.annotations_updated_at || 0;
      const localAnnotationsTs  = localRecord?.annotations_updated_at  || 0;

      if (serverAnnotationsTs > localAnnotationsTs) {
        const { syncAnnotationsOnly }: any = await import('../indexedDB/serverSync/index');
        const { updateLocalAnnotationsTimestamp }: any = await import('../indexedDB/core/library');

        await syncAnnotationsOnly(subBookId);
        await updateLocalAnnotationsTimestamp(subBookId, serverAnnotationsTs);

        // Re-hydrate preview nodes with fresh annotation data
        if (subBookLoaders.has(subBookId)) {
          const freshNodes: any = await getNodesFromIndexedDB(subBookId);
          if (freshNodes?.length > 0 && previewNodeIds.length > 0) {
            await hydratePreviewNodes(subBookState, previewNodeIds, freshNodes);
          }
        }
      }

      enrichedSubBooks.add(subBookId);
      return;
    }

    // Server is newer → proceed with sync, but guard against wiping local content.
    // AIreview sub-books are server-managed — server is always the source of truth.
    const isAIReview = subBookState.creator?.startsWith('AIreview:');

    if (!isAIReview && localNodes?.length > 0) {
      const localHasContent = localNodes.some((n: any) => {
        const text = n.content?.replace(/<[^>]+>/g, '').trim();
        return text && text.length > 0;
      });
      if (localHasContent) {
        log.error(`Sub-book "${subBookId}": server is newer but local has unsynced content — skipping destructive sync (server=${serverTimestamp}, local=${localTimestamp}, localRecord=${localRecord ? 'present' : 'MISSING'})`, '/hyperlitContainer/subBookLoader.ts');
        enrichedSubBooks.add(subBookId);
        return;
      }
    }

    const { syncBookDataFromDatabase }: any = await import('../indexedDB/serverSync/index');
    const result: any = await syncBookDataFromDatabase(subBookId);

    // Only process if the sub-book is still mounted (user hasn't closed the container)
    if (result.success && subBookLoaders.has(subBookId)) {
      // Get fresh data from IndexedDB (includes hyperlights/hypercites)
      const freshNodes: any = await getNodesFromIndexedDB(subBookId);

      // Hydrate preview nodes with fresh hyperlights/hypercites data
      await hydratePreviewNodes(subBookState, previewNodeIds, freshNodes);

      // If the container was empty/synthesized (no real text), re-render with fresh nodes
      if (freshNodes.length > 0 && subBookLoaders.has(subBookId)) {
        const entry = subBookLoaders.get(subBookId);
        const container = entry.containerDiv;
        const currentText = container?.textContent?.trim();
        if (container && (!currentText || currentText.length === 0)) {
          const { attachMarkListeners }: any = await import('../hyperlights/index');
          const { attachUnderlineClickListeners }: any = await import('../hypercites/index');
          const previewSlice = freshNodes.slice(0, 5);
          const nodesByChunk: Record<string, any> = {};
          previewSlice.forEach((node: any) => {
            if (!nodesByChunk[node.chunk_id]) nodesByChunk[node.chunk_id] = [];
            nodesByChunk[node.chunk_id].push(node);
          });
          container.innerHTML = '';
          for (const [chunkId, chunkNodes] of Object.entries(nodesByChunk)) {
            const chunkEl: any = createChunkElement(chunkNodes, { bookId: subBookId });
            if (chunkEl) {
              container.appendChild(chunkEl);
              attachMarkListeners(chunkEl);
              attachUnderlineClickListeners(chunkEl);
            }
          }
          // Update preview node IDs on state
          subBookState.previewNodeIds = previewSlice.map((n: any) => n.node_id);
        }
      }

      // Update state with fresh data
      subBookState.nodes = freshNodes;

      // Check if there's more content than we previewed
      if (freshNodes.length > previewNodeIds.length && !subBookState.hasMoreContent) {
        subBookState.hasMoreContent = true;

        // Add [read more] button if not already present
        addReadMoreButton(subBookId, subBookState.containerDiv, previewNodeIds, subBookState.scrollerDiv, freshNodes.length);
      }
    }

    enrichedSubBooks.add(subBookId);
  } catch (err) {
    log.error(`Async enrichment failed for "${subBookId}"`, '/hyperlitContainer/subBookLoader.ts', err);
    // Don't add to enrichedSubBooks — allow retry on next open
  }
}

/**
 * Fire-and-forget backend create/upsert call — does not block rendering.
 * Pass nodeId so the backend uses the same UUID we already wrote to IndexedDB.
 */
async function createSubBookOnBackend(subBookId: any, parentBook: any, itemId: any, type: any, annotationHtml: any, nodeId: any = null) {
  try {
    // E2EE seam (docs/e2ee.md): previewContent is annotation HTML — encrypt it
    // when the parent book is encrypted (the sub-book inherits the parent DEK).
    let wirePreviewContent = annotationHtml;
    const { isBookEncrypted, rootBookId } = await import('../e2ee/registry');
    if (annotationHtml && isBookEncrypted(String(parentBook))) {
      const { encryptString } = await import('../e2ee/crypto');
      const { getDekForBook } = await import('../e2ee/keys');
      const dek = await getDekForBook(String(parentBook));
      wirePreviewContent = await encryptString(String(annotationHtml), dek, rootBookId(String(parentBook)));
    }

    const xsrfToken = decodeURIComponent(
      document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || ''
    );
    const res: any = await fetch('/api/db/sub-books/create', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': xsrfToken,
      },
      credentials: 'include',
      body: JSON.stringify({ type, parentBook, itemId, previewContent: wirePreviewContent, nodeId }),
    });
    const data: any = await res.json();
    return data.nodeId || null;
  } catch (err) {
    log.error('Failed to create/upsert sub-book on backend', '/hyperlitContainer/subBookLoader.ts', err);
    return null;
  }
}

/**
 * Render a sub-book (hyperlight annotation / footnote) into scrollerDiv via the lazy loader.
 * Safe to call repeatedly — destroys any prior instance for the same subBookId first.
 *
 * Node priority: IndexedDB → previewNodes param → synthesize from annotationHtml
 *
 * @param {string} subBookId        - Full sub-book ID e.g. "TheBible/HL_12345"
 * @param {string} parentBook       - Parent book ID e.g. "TheBible"
 * @param {string} itemId           - The hyperlight or footnote ID e.g. "HL_12345"
 * @param {string} type             - "hyperlight" or "footnote"
 * @param {HTMLElement} scrollerDiv - The .scroller element inside #hyperlit-container
 * @param {Object} [options]
 * @param {string} [options.annotationHtml='']   - Raw HTML fallback if no nodes exist yet
 * @param {Array|null} [options.previewNodes=null] - Preview nodes from IndexedDB record
 * @param {string} [options.mode='read']         - 'read' (preview mode) | 'create' | 'edit' (full lazy loader)
 * @returns {Promise<object|null>}  - The lazy loader instance, or null on failure
 */
export async function loadSubBook(
  subBookId: any, parentBook: any, itemId: any, type: any, scrollerDiv: any,
  { annotationHtml = '', previewNodes = null, targetElement = null, mode = 'read', creator = null }: any = {}
) {
  // Dynamic imports to break circular dependency (see comment at top of file)
  const { attachMarkListeners }: any = await import('../hyperlights/index');
  const { attachUnderlineClickListeners }: any = await import('../hypercites/index');

  // Clean up any prior instance
  try {
    destroySubBook(subBookId);
  } catch {
    // non-fatal — prior instance may not exist
  }

  // 1. Fetch nodes: previewNodes → IndexedDB → create locally and write to IndexedDB
  // NOTE: We always use previewNodes for initial load to ensure lazy loading works correctly.
  // The full nodes from IndexedDB will be available after async enrichment.
  let nodes: any = null;
  let isNewSubBook = false;

  // Single IDB fetch — reused for both branch and [read more] check below.
  const existingNodesFromIDB: any = await getNodesFromIndexedDB(subBookId);

  if (previewNodes?.length) {
    nodes = previewNodes;
    if (typeof nodes === 'string') {
      try { nodes = JSON.parse(nodes); } catch { nodes = null; }
    }
  } else {
    if (existingNodesFromIDB?.length) {
      // We have full nodes, but still need preview nodes for lazy loading
      // Extract first 5 nodes as preview
      nodes = existingNodesFromIDB.slice(0, 5);
    } else {
      // Nothing exists anywhere — synthesise a local node and register on backend
      isNewSubBook = true;
      const localNodeId = generateDataNodeId(subBookId);
      const strippedText = annotationHtml.replace(/<[^>]+>/g, '');
      const initialHtml = `<p data-node-id="${localNodeId}" style="min-height:1.5em;">${strippedText}</p>`;
      const synthesizedNode = {
        book: subBookId, startLine: 1, chunk_id: asChunkId(0), node_id: localNodeId,
        content: initialHtml, hyperlights: [], hypercites: [], footnotes: [],
      };
      await writeNodes([synthesizedNode]);
      nodes = [synthesizedNode];
    }
  }

  // 2. Fire backend create ONLY for brand-new sub-books (fire-and-forget — don't block rendering)
  if (isNewSubBook) {
    const firstLocalNodeId = nodes[0]?.node_id ?? null;
    createSubBookOnBackend(subBookId, parentBook, itemId, type, annotationHtml, firstLocalNodeId);
  }

  // 3. Create the container div (no id — avoids "/" in HTML id attributes)
  const containerDiv = document.createElement('div');
  containerDiv.className = 'sub-book-content';
  containerDiv.setAttribute('data-book-id', subBookId);
  if (targetElement) {
    const hr = targetElement.querySelector('hr');
    hr ? targetElement.insertBefore(containerDiv, hr) : targetElement.appendChild(containerDiv);
  } else {
    scrollerDiv.appendChild(containerDiv);
  }

  if (!nodes?.length) {
    containerDiv.innerHTML = '<p style="min-height:1.5em;"></p>';
    subBookLoaders.set(subBookId, { loader: null, containerDiv });
    return null;
  }

  // BRANCH: Create or Edit mode = full lazy loader (for paste, editing, etc.)
  if (mode === 'create' || mode === 'edit') {
    // Create lazy loader with full data for editing
    const loader: any = createLazyLoader({
      nodes,
      loadNextChunk: loadNextChunkFixed,
      loadPreviousChunk: loadPreviousChunkFixed,
      attachMarkListeners,
      attachUnderlineClickListeners,
      bookId: subBookId,
      containerElement: containerDiv,
      scrollableParent: scrollerDiv,
    });

    if (!loader) {
      log.error(`createLazyLoader returned null for "${subBookId}"`, '/hyperlitContainer/subBookLoader.ts');
      containerDiv.innerHTML = '<p style="opacity:0.5;font-style:italic;">Failed to load content.</p>';
      subBookLoaders.set(subBookId, { loader: null, containerDiv });
      return null;
    }

    // Load all chunks (not just preview)
    const uniqueChunkIds = [...new Set(nodes.map((n: any) => n.chunk_id))].sort((a: any, b: any) => a - b);
    for (const chunkId of uniqueChunkIds) {
      await loader.loadChunk(chunkId, 'down');
    }
    stripDuplicateFnIdsInSubBook(containerDiv);

    // Register for cleanup
    subBookLoaders.set(subBookId, { loader, containerDiv });
    (lazyLoaders as any)[subBookId] = loader;

    // Async enrichment — fetch fresh data from backend
    if (mode === 'edit') {
      // Tracked: a write into this sub-book waits for the refresh (utilities/subBookRefresh.ts).
      trackSubBookRefresh(subBookId, enrichSubBookFromDB(subBookId, { loader, containerDiv, previewNodeIds: [], scrollerDiv, hasMoreContent: true, nodes, bookId: subBookId, parentBook, itemId, type, creator }));
    }

    return loader;
  }

  // BRANCH: Read mode = preview mode WITH lazy loader (for highlighting, but 5 nodes only)
  // Get preview nodes (first 5)
  const firstFiveNodes = nodes.slice(0, 5);
  const previewNodeIds = firstFiveNodes.map((n: any) => n.node_id);

  // Hydrate preview nodes with highlight marks from the normalized hyperlights store.
  // Preview nodes come from highlight.preview_nodes with empty hyperlights arrays —
  // rebuildNodeArrays queries the hyperlights store by node_id and populates them.
  const { rebuildNodeArrays }: any = await import('../indexedDB/hydration/rebuild');
  await rebuildNodeArrays(firstFiveNodes, { skipWrite: true });

  // Create lazy loader with preview nodes only (not all nodes)
  // This enables highlighting while keeping load minimal
  const loader: any = createLazyLoader({
    nodes: firstFiveNodes,
    loadNextChunk: loadNextChunkFixed,
    loadPreviousChunk: loadPreviousChunkFixed,
    attachMarkListeners,
    attachUnderlineClickListeners,
    bookId: subBookId,
    containerElement: containerDiv,
    scrollableParent: scrollerDiv,
  });

  if (!loader) {
    log.error(`createLazyLoader returned null for "${subBookId}"`, '/hyperlitContainer/subBookLoader.ts');
    containerDiv.innerHTML = '<p style="opacity:0.5;font-style:italic;">Failed to load content.</p>';
    subBookLoaders.set(subBookId, { loader: null, containerDiv });
    return null;
  }

  // Load only the chunk containing preview nodes
  const uniqueChunkIds = [...new Set(firstFiveNodes.map((n: any) => n.chunk_id))].sort((a: any, b: any) => a - b);
  for (const chunkId of uniqueChunkIds) {
    await loader.loadChunk(chunkId, 'down');
    
    // Re-render with ONLY preview nodes (not all nodes in the chunk)
    const chunkEl: any = containerDiv.querySelector(`[data-chunk-id="${chunkId}"]`);
    if (chunkEl) {
      const previewNodesInChunk = firstFiveNodes.filter((n: any) => n.chunk_id === chunkId);
      if (previewNodesInChunk.length > 0) {
        const newChunkEl = createChunkElement(previewNodesInChunk, loader);
        if (newChunkEl) {
          // Preserve height to prevent layout shift
          const originalHeight = chunkEl.offsetHeight;
          chunkEl.style.height = originalHeight + 'px';
          chunkEl.style.minHeight = originalHeight + 'px';

          // Suppress MutationObserver processing during innerHTML swap
          setChunkLoadingInProgress(chunkId);

          chunkEl.innerHTML = newChunkEl.innerHTML;
          stripDuplicateFnIdsInSubBook(chunkEl);
          attachMarkListeners(chunkEl);
          attachUnderlineClickListeners(chunkEl);

          // Release height constraints
          requestAnimationFrame(() => {
            chunkEl.style.height = '';
            chunkEl.style.minHeight = '';
          });

          // Clear after mutation processing (same 100ms pattern as lazyLoaderFactory)
          setTimeout(() => clearChunkLoadingInProgress(chunkId), 100);
        }
      }
    }
  }

  stripDuplicateFnIdsInSubBook(containerDiv);

  // Store preview node IDs on loader
  loader.previewNodeIds = previewNodeIds;

  // Remove bottom sentinel - we'll add it back when user clicks "[read more]"
  if (loader.bottomSentinel) {
    loader.observer?.unobserve(loader.bottomSentinel);
    loader.bottomSentinel.remove();
    loader.bottomSentinel = null;
  }

  // Register for cleanup
  subBookLoaders.set(subBookId, { loader, containerDiv });
  (lazyLoaders as any)[subBookId] = loader;

  // Check if full nodes exist and add [read more] button (reuses hoisted IDB fetch)
  const totalAvailableNodes = existingNodesFromIDB?.length || nodes.length;
  const hasMoreContent = totalAvailableNodes > firstFiveNodes.length;
  
  if (hasMoreContent) {
    addReadMoreButton(subBookId, containerDiv, previewNodeIds, scrollerDiv, totalAvailableNodes);
  }

  // If full nodes exist, hydrate with hyperlights immediately (fire-and-forget)
  if (existingNodesFromIDB?.length > 0) {
    loader.nodes = existingNodesFromIDB;
    hydratePreviewNodes({ loader, containerDiv, bookId: subBookId }, previewNodeIds, existingNodesFromIDB)
      .catch(() => { /* non-fatal */ });
  }

  // Async enrichment — fetch fresh data from backend (always run, even for new sub-books,
  // so that if initial data was empty the enrichment can self-heal from server)
  // Tracked: a write into this sub-book waits for the refresh (utilities/subBookRefresh.ts).
  trackSubBookRefresh(subBookId, enrichSubBookFromDB(subBookId, { loader, containerDiv, previewNodeIds, scrollerDiv, hasMoreContent, nodes: existingNodesFromIDB || nodes, bookId: subBookId, parentBook, itemId, type, creator }));

  return loader;
}

// ============================================================================
// STATE SAVE / RESTORE (for stack support)
// ============================================================================

/**
 * Snapshot the current subBookLoaders map so it can be restored later.
 */
export function saveSubBookState() {
  return new Map(subBookLoaders);
}

/**
 * Restore subBookLoaders from a snapshot.
 */
export function restoreSubBookState(saved: any) {
  if (!saved) return;
  subBookLoaders.clear();
  for (const [k, v] of saved) {
    subBookLoaders.set(k, v);
    if (v.loader) (lazyLoaders as any)[k] = v.loader;
  }
}

/**
 * Clear subBookLoaders and lazyLoaders entries without removing DOM elements.
 * Used when pushing a stacked layer — Level 1's DOM stays intact while
 * the module-level maps are reset for the fresh Level 2 layer.
 */
export function resetSubBookState() {
  for (const [id, entry] of subBookLoaders) {
    entry.loader?.disconnect();
    delete (lazyLoaders as any)[id];
  }
  subBookLoaders.clear();
}

/**
 * Disconnect the lazy loader and remove the DOM element for a specific sub-book.
 * @param {string} subBookId
 */
export function destroySubBook(subBookId: any) {
  const entry = subBookLoaders.get(subBookId);
  if (!entry) return;

  entry.loader?.disconnect();
  entry.containerDiv?.remove();
  subBookLoaders.delete(subBookId);
  delete (lazyLoaders as any)[subBookId];
}

/**
 * Destroy ALL currently-active sub-book loaders.
 * Called when the hyperlit container closes.
 */
export function destroyAllSubBooks() {
  for (const id of [...subBookLoaders.keys()]) {
    destroySubBook(id);
  }
  // Allow enrichment to re-run on next open
  enrichedSubBooks.clear();
}

// Register state fns into the zero-import leaf so the container can call them without importing this module.
registerSubBookActions({ saveSubBookState, restoreSubBookState, resetSubBookState, destroySubBook, destroyAllSubBooks });
