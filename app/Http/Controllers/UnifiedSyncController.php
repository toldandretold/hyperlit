<?php

namespace App\Http\Controllers;

use App\Models\PgLibrary;
use App\Services\SubBookRegistrar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UnifiedSyncController extends Controller
{
    /**
     * Unified sync endpoint - handles all data types in a single atomic transaction
     *
     * Expected payload:
     * {
     *   "book": "book_123",
     *   "nodes": [...],
     *   "hypercites": [...],
     *   "hyperlights": [...],
     *   "hyperlightDeletions": [...],
     *   "library": {...}
     * }
     */
    public function sync(Request $request)
    {
        try {
            $data = $request->all();
            $bookId = $data['book'] ?? null;

            if (! $bookId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Book ID is required',
                ], 400);
            }

            // Client-generated write id for lost-ACK self-conflict detection: stored on
            // the library row when this sync advances its timestamp, and echoed back in
            // a STALE_DATA 409 (server_sync_token) so the client can recognize that the
            // "conflicting" server version is its OWN write whose response was lost.
            $syncToken = isset($data['sync_token']) && is_string($data['sync_token'])
                ? substr($data['sync_token'], 0, 64)
                : null;

            Log::info('Unified sync started', [
                'book' => $bookId,
                'nodes_count' => isset($data['nodes']) ? count($data['nodes']) : 0,
                'hypercites_count' => isset($data['hypercites']) ? count($data['hypercites']) : 0,
                'hyperlights_count' => isset($data['hyperlights']) ? count($data['hyperlights']) : 0,
                'hyperlightDeletions_count' => isset($data['hyperlightDeletions']) ? count($data['hyperlightDeletions']) : 0,
                'footnotes_count' => isset($data['footnotes']) ? count($data['footnotes']) : 0,
                'footnoteDeletions_count' => isset($data['footnoteDeletions']) ? count($data['footnoteDeletions']) : 0,
                'bibliography_count' => isset($data['bibliography']) ? count($data['bibliography']) : 0,
                'bibliographyDeletions_count' => isset($data['bibliographyDeletions']) ? count($data['bibliographyDeletions']) : 0,
                'has_library' => isset($data['library']),
            ]);

            // SYNC AUDIT: Log incoming payload details for forensics
            $nodeDeleteActions = [];
            $nodeUpsertActions = [];
            if (! empty($data['nodes'])) {
                foreach ($data['nodes'] as $node) {
                    $action = $node['_action'] ?? 'upsert';
                    if ($action === 'delete') {
                        $nodeDeleteActions[] = [
                            'startLine' => $node['startLine'] ?? null,
                            'node_id' => $node['node_id'] ?? null,
                        ];
                    } else {
                        $nodeUpsertActions[] = $node['startLine'] ?? null;
                    }
                }
            }
            Log::channel('sync_audit')->info('INCOMING_PAYLOAD', [
                'book' => $bookId,
                'node_upserts' => count($nodeUpsertActions),
                'node_upsert_startLines' => $nodeUpsertActions,
                'node_deletes' => count($nodeDeleteActions),
                'node_delete_details' => $nodeDeleteActions,
                'hypercites' => isset($data['hypercites']) ? count($data['hypercites']) : 0,
                'library_timestamp' => $data['library']['timestamp'] ?? null,
                'user_agent' => $request->header('User-Agent'),
            ]);

            // Check for stale data ONLY when syncing nodes (not highlights/hypercites)
            // This prevents a stale device from overwriting newer data
            // NOTE: Uses nodes' actual book fields, not top-level request book (for cross-book hypercite support)
            if (! empty($data['nodes'])) {
                // Get unique books from node items (the books that will actually be modified)
                $nodeBooks = array_values(array_unique(array_filter(array_column($data['nodes'], 'book'))));

                foreach ($nodeBooks as $nodeBook) {
                    // Only check stale if library timestamp is for this book
                    $libraryBook = $data['library']['book'] ?? $bookId;
                    if ($libraryBook !== $nodeBook) {
                        Log::channel('sync_audit')->info('STALE_CHECK_SKIPPED', [
                            'book' => $nodeBook,
                            'reason' => 'library timestamp is for different book',
                            'library_book' => $libraryBook,
                        ]);

                        continue;
                    }

                    // Optimistic-concurrency check against the BASE version the client last
                    // knew (set on pull + after each successful sync), NOT the library
                    // `timestamp` — which the client bumps to now() on every local edit, so it
                    // could never be < the server's and the stale check never fired. Fall back
                    // to library.timestamp so older clients (no base_timestamp) keep working.
                    $base = $data['base_timestamp'] ?? ($data['library']['timestamp'] ?? null);
                    $currentLibrary = PgLibrary::where('book', $nodeBook)->first();

                    if ($currentLibrary && $base && $currentLibrary->timestamp > $base) {
                        Log::channel('sync_audit')->warning('STALE_DATA_REJECTED', [
                            'book' => $nodeBook,
                            'base_timestamp' => $base,
                            'server_timestamp' => $currentLibrary->timestamp,
                        ]);

                        return response()->json([
                            'success' => false,
                            'error' => 'STALE_DATA',
                            'message' => 'Your book is out of date. Please refresh to get the latest version.',
                            'server_timestamp' => $currentLibrary->timestamp,
                            // Which write produced the server's current timestamp — lets the
                            // client prove a self-conflict (its own lost-response write).
                            'server_sync_token' => $currentLibrary->last_sync_token,
                        ], 409);
                    }
                }
            }

            // Wrap everything in a transaction for atomicity
            $libraryCreated = false;
            $result = DB::transaction(function () use ($request, $data, $bookId, $syncToken, &$libraryCreated) {
                $results = [
                    'nodes' => null,
                    'hypercites' => null,
                    'hyperlights' => null,
                    'hyperlightDeletions' => null,
                    'footnotes' => null,
                    'footnoteDeletions' => null,
                    'bibliography' => null,
                    'bibliographyDeletions' => null,
                    'library' => null,
                ];

                // 0. Self-heal a TOP-LEVEL book whose create handshake never landed.
                // A new book is created optimistically client-side and announced by ONE
                // POST to /db/library/bulk-create; when that fails (a 429, a dropped
                // connection) the client re-queues the library row + nodes through this
                // endpoint (createNewBook.queueNewBookForRetry). But nothing here could
                // CREATE the row: ensureLibraryRecords below only registers sub-books, and
                // the library arm is an upsert that firstOrFail()s — so every later save
                // 500'd "Book not found" forever and the editor raised the server-trouble
                // modal (nested-authoring-stress e2e, 2026-11-09).
                $libraryCreated = $this->ensureTopLevelLibraryRow($request, $bookId, $data['library'] ?? null);

                // 1. Sync node chunks (if present)
                if (! empty($data['nodes'])) {
                    // Self-heal: the nodes RLS insert policy requires an owned library
                    // row for nodes.book, but sub-book content seeded client-side
                    // (paste import) may never have been registered on the backend —
                    // without this, every sync for that sub-book 500s unrecoverably.
                    $subBookIds = array_merge([$bookId], array_column($data['nodes'], 'book'));
                    $user = $request->user();
                    SubBookRegistrar::ensureLibraryRecords(
                        $subBookIds,
                        $user?->name,
                        $user ? null : $request->cookie('anon_token')
                    );

                    $nodeController = new DbNodeController;
                    $nodeRequest = new Request(['book' => $bookId, 'data' => $data['nodes']]);
                    $nodeRequest->setUserResolver(function () use ($request) {
                        return $request->user();
                    });
                    // Copy cookies
                    foreach ($request->cookies as $key => $value) {
                        $nodeRequest->cookies->set($key, $value);
                    }

                    $response = $nodeController->bulkTargetedUpsert($nodeRequest);
                    $results['nodes'] = json_decode($response->getContent(), true);

                    if (! ($results['nodes']['success'] ?? false)) {
                        throw new \Exception('Node chunks sync failed: '.($results['nodes']['message'] ?? 'Unknown error'));
                    }
                }

                // 2. Sync hypercites (if present)
                if (! empty($data['hypercites'])) {
                    Log::debug('Hypercites data received in unified sync', [
                        'book' => $bookId,
                        'hypercites' => $data['hypercites'],
                    ]);

                    $hyperciteController = new DbHyperciteController;
                    $hyperciteRequest = new Request(['book' => $bookId, 'data' => $data['hypercites']]);
                    $hyperciteRequest->setUserResolver(function () use ($request) {
                        return $request->user();
                    });
                    foreach ($request->cookies as $key => $value) {
                        $hyperciteRequest->cookies->set($key, $value);
                    }

                    $response = $hyperciteController->upsert($hyperciteRequest);
                    $results['hypercites'] = json_decode($response->getContent(), true);

                    if (! ($results['hypercites']['success'] ?? false)) {
                        throw new \Exception('Hypercites sync failed: '.($results['hypercites']['message'] ?? 'Unknown error'));
                    }
                }

                // 3. Sync hyperlights (if present)
                if (! empty($data['hyperlights'])) {
                    $hyperlightController = new DbHyperlightController;
                    $hyperlightRequest = new Request(['book' => $bookId, 'data' => $data['hyperlights']]);
                    $hyperlightRequest->setUserResolver(function () use ($request) {
                        return $request->user();
                    });
                    foreach ($request->cookies as $key => $value) {
                        $hyperlightRequest->cookies->set($key, $value);
                    }

                    $response = $hyperlightController->upsert($hyperlightRequest);
                    $results['hyperlights'] = json_decode($response->getContent(), true);

                    if (! ($results['hyperlights']['success'] ?? false)) {
                        throw new \Exception('Hyperlights sync failed: '.($results['hyperlights']['message'] ?? 'Unknown error'));
                    }
                }

                // 4. Hyperlight deletions: applied AFTER this transaction commits (F8).
                //    delete() does pgsql_admin cleanup (sub-book content / hypercite
                //    delinking) on a SEPARATE connection that can't be rolled back, so
                //    it must only run once the upserts here have durably committed.
                //    See applyHyperlightDeletions().

                // 5. Sync footnotes (if present)
                // Group by each footnote's own book field to support cross-book citations
                if (! empty($data['footnotes'])) {
                    $footnotesByBook = [];
                    foreach ($data['footnotes'] as $footnote) {
                        $fnBook = $footnote['book'] ?? $bookId;
                        $footnotesByBook[$fnBook][] = $footnote;
                    }

                    foreach ($footnotesByBook as $fnBookId => $fnGroup) {
                        $footnoteController = new DbFootnoteController;
                        $footnoteRequest = new Request(['book' => $fnBookId, 'data' => $fnGroup]);
                        $footnoteRequest->setUserResolver(function () use ($request) {
                            return $request->user();
                        });
                        foreach ($request->cookies as $key => $value) {
                            $footnoteRequest->cookies->set($key, $value);
                        }

                        $response = $footnoteController->upsert($footnoteRequest);
                        $fnResult = json_decode($response->getContent(), true);

                        if (! ($fnResult['success'] ?? false)) {
                            throw new \Exception('Footnotes sync failed: '.($fnResult['message'] ?? 'Unknown error'));
                        }
                    }

                    $results['footnotes'] = ['success' => true, 'message' => 'Footnotes synced successfully'];
                }

                // 5.1. Footnote deletions (delink): applied AFTER this transaction
                //      commits (F8) — delink() also cleans up via pgsql_admin. See
                //      applyFootnoteDeletions().

                // 5.5. Sync bibliography/references (if present)
                // Group by each reference's own book field to support cross-book citations
                if (! empty($data['bibliography'])) {
                    $refsByBook = [];
                    foreach ($data['bibliography'] as $ref) {
                        $refBook = $ref['book'] ?? $bookId;
                        $refsByBook[$refBook][] = $ref;
                    }

                    foreach ($refsByBook as $refBookId => $refGroup) {
                        $referencesController = new DbReferencesController;
                        $referencesRequest = new Request(['book' => $refBookId, 'data' => $refGroup]);
                        $referencesRequest->setUserResolver(function () use ($request) {
                            return $request->user();
                        });
                        foreach ($request->cookies as $key => $value) {
                            $referencesRequest->cookies->set($key, $value);
                        }

                        $response = $referencesController->upsertReferences($referencesRequest);
                        $refResult = json_decode($response->getContent(), true);

                        if (! ($refResult['success'] ?? false)) {
                            throw new \Exception('Bibliography sync failed: '.($refResult['message'] ?? 'Unknown error'));
                        }
                    }

                    $results['bibliography'] = ['success' => true, 'message' => 'Bibliography synced successfully'];
                }

                // 5.6. Handle bibliography deletions (if present)
                if (! empty($data['bibliographyDeletions'])) {
                    foreach ($data['bibliographyDeletions'] as $deletion) {
                        $refBook = $deletion['book'] ?? $bookId;
                        $referenceId = $deletion['referenceId'] ?? null;

                        if ($referenceId) {
                            \DB::table('bibliography')
                                ->where('book', $refBook)
                                ->where('referenceId', $referenceId)
                                ->delete();

                            Log::info("Deleted bibliography entry: {$referenceId} from book: {$refBook}");
                        }
                    }

                    $results['bibliographyDeletions'] = ['success' => true, 'message' => 'Bibliography deletions processed'];
                }

                // 6. Sync library record (if present)
                if (! empty($data['library'])) {
                    $libraryController = new DbLibraryController;
                    $libraryRequest = new Request(['data' => $data['library']]);
                    $libraryRequest->setUserResolver(function () use ($request) {
                        return $request->user();
                    });
                    foreach ($request->cookies as $key => $value) {
                        $libraryRequest->cookies->set($key, $value);
                    }

                    $response = $libraryController->upsert($libraryRequest);
                    $results['library'] = json_decode($response->getContent(), true);

                    if (! ($results['library']['success'] ?? false)) {
                        throw new \Exception('Library sync failed: '.($results['library']['message'] ?? 'Unknown error'));
                    }

                    // Stamp the write id on the row whose timestamp this sync just set —
                    // the stale check reads it back as server_sync_token on a future 409.
                    // Guarded by timestamp equality: the upsert never downgrades a newer
                    // existing timestamp (and non-owners can't set one at all), and the
                    // token must only ever label a timestamp THIS write produced —
                    // otherwise a later 409 against someone else's newer version would
                    // wrongly self-recover and clobber it.
                    $sentLibraryTs = $data['library']['timestamp'] ?? null;
                    if ($syncToken && $sentLibraryTs !== null) {
                        DB::table('library')
                            ->where('book', $data['library']['book'] ?? $bookId)
                            ->where('timestamp', $sentLibraryTs)
                            ->update(['last_sync_token' => $syncToken]);
                    }
                }

                return $results;
            });

            // F8: deletions whose cleanup runs on the pgsql_admin connection happen
            // HERE, after the upsert transaction has durably committed — so a sync
            // that rolls back can never orphan sub-book content / delinked hypercites.
            // (A failure here still 500s; the client retries the whole sync, whose
            // upserts are idempotent.)
            $result['hyperlightDeletions'] = $this->applyHyperlightDeletions($request, $data);
            $result['footnoteDeletions'] = $this->applyFootnoteDeletions($request, $data);

            // NOTE: preview_nodes updates are now handled by DbNodeController
            // which is called above for all node operations (bulkTargetedUpsert, etc.)

            Log::info('Unified sync completed successfully', [
                'book' => $bookId,
                'results' => array_map(function ($r) {
                    return $r['success'] ?? false;
                }, $result),
            ]);

            // Return the authoritative post-write library timestamp so the client can advance
            // its optimistic-concurrency base (base_timestamp) to match — otherwise its next
            // edit would compare against a now-outdated base and spuriously 409.
            $serverTimestamp = PgLibrary::where('book', $bookId)->value('timestamp');

            // End-state reconciliation seam (layer 3): the client's only proof the server
            // holds what it holds is this envelope — a 200 that silently dropped rows is
            // invisible (prod 2026-11-01: positional deletes ate 41 just-pasted nodes
            // behind `success: true`). Echo the post-write node count for the book so the
            // client can compare it against its local IDB count once its queue drains.
            // Only when this sync touched nodes — library-only/annotation syncs say
            // nothing about node state, and the count query isn't free.
            //
            // Two cases where the count would be a number about SOMEONE ELSE's state and
            // must be withheld (prod 2026-12-04: an admin reading a book they don't own
            // reconverted it; the open tab's read-mode footnote heal pushed nodes, the
            // server refused them as book_not_owned yet echoed the count — 0, because the
            // reconvert had just cleared the book — and the client reported "local 584,
            // server 0" as the server losing its writes):
            //   - the node write was REFUSED for this book (non-owner): nothing this
            //     request did is reflected in the count;
            //   - a (re)conversion is in flight: the book is mid-rebuild and its count
            //     is a progress figure, not an end state.
            $serverNodeCount = null;
            $nodesDenied = in_array($bookId, $result['nodes']['denied_books'] ?? [], true);
            if (! empty($data['nodes']) && ! $nodesDenied
                && ! \App\Services\Conversion\BookReconverter::isInFlight($bookId)) {
                $serverNodeCount = \App\Models\PgNode::where('book', $bookId)->count();
            }

            return response()->json([
                'success' => true,
                'message' => 'All data synced successfully',
                'results' => $result,
                'server_timestamp' => $serverTimestamp !== null ? (int) $serverTimestamp : null,
                'server_node_count' => $serverNodeCount,
                // True when step 0 had to create the book's library row — the client's
                // create handshake never landed, and this is the moment it settled.
                'library_created' => $libraryCreated,
            ]);

        } catch (\Exception $e) {
            Log::error('Unified sync failed', [
                'book' => $bookId ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Sync failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Apply hyperlight deletions/hides. Runs OUTSIDE the sync transaction (F8)
     * because delete() cleans up sub-book content + delinks hypercites on the
     * pgsql_admin connection, which can't participate in (or be rolled back by) the
     * upsert transaction. Throws on failure so the caller's catch returns 500.
     */
    private function applyHyperlightDeletions(Request $request, array $data): ?array
    {
        if (empty($data['hyperlightDeletions'])) {
            return null;
        }

        $hyperlightController = new DbHyperlightController;

        foreach ($data['hyperlightDeletions'] as $item) {
            $action = $item['_action'] ?? 'delete';
            $req = new Request(['book' => $item['book'], 'data' => [$item]]);
            $req->setUserResolver(fn () => $request->user());
            foreach ($request->cookies as $key => $value) {
                $req->cookies->set($key, $value);
            }

            $verb = $action === 'hide' ? 'hide' : 'delete';
            $res = json_decode($hyperlightController->{$verb}($req)->getContent(), true);
            if (! ($res['success'] ?? false)) {
                throw new \Exception("Hyperlight {$verb} failed: ".($res['message'] ?? 'Unknown error'));
            }
        }

        return ['success' => true];
    }

    /**
     * Delink hypercites for deleted footnotes. Runs OUTSIDE the sync transaction
     * (F8) — delink() cleans up via pgsql_admin. The footnote record + sub-book
     * content are preserved (for cut+paste); only orphaned hypercites are delinked.
     */
    private function applyFootnoteDeletions(Request $request, array $data): ?array
    {
        if (empty($data['footnoteDeletions'])) {
            return null;
        }

        $footnoteController = new DbFootnoteController;

        foreach ($data['footnoteDeletions'] as $item) {
            $req = new Request(['data' => [$item]]);
            $req->setUserResolver(fn () => $request->user());
            foreach ($request->cookies as $key => $value) {
                $req->cookies->set($key, $value);
            }

            $res = json_decode($footnoteController->delink($req)->getContent(), true);
            if (! ($res['success'] ?? false)) {
                throw new \Exception('Footnote delink failed: '.($res['message'] ?? 'Unknown error'));
            }
        }

        return ['success' => true];
    }

    /**
     * Create the library row for a top-level book that the server has never heard of,
     * from the library record riding this sync. Returns true when a row was created.
     *
     * Only fires when the row is TRULY absent — probed on pgsql_admin, because under RLS
     * someone else's private book is invisible and would read as "missing". A deleted
     * book keeps its row (visibility marks the deletion), so this can never resurrect
     * one. Creation goes through DbLibraryController::bulkCreate — the same path the
     * handshake would have taken — so the creator is server-determined and the
     * reserved-id, publish-gate and E2EE checks all still apply.
     */
    private function ensureTopLevelLibraryRow(Request $request, string $bookId, ?array $library): bool
    {
        if (empty($library) || str_contains($bookId, '/')) {
            return false;
        }
        if (($library['book'] ?? $bookId) !== $bookId) {
            return false;
        }
        // Own/visible rows on the request's connection first (also sees a row written
        // earlier in this same transaction), then the RLS-blind probe for rows we can't see.
        if (PgLibrary::where('book', $bookId)->exists()
            || DB::connection('pgsql_admin')->table('library')->where('book', $bookId)->exists()) {
            return false;
        }

        // A pending new book's sync strips `timestamp` (master.ts skips the stale check
        // for it); stamp now so the row is born with a real content clock.
        $library['book'] = $bookId;
        $library['timestamp'] = $library['timestamp'] ?? (int) round(microtime(true) * 1000);

        $createRequest = new Request(['book' => $bookId, 'data' => $library]);
        $createRequest->setUserResolver(fn () => $request->user());
        foreach ($request->cookies as $key => $value) {
            $createRequest->cookies->set($key, $value);
        }

        $response = (new DbLibraryController)->bulkCreate($createRequest);
        $body = json_decode($response->getContent(), true);
        if (! ($body['success'] ?? false)) {
            throw new \Exception('Library create failed: '.($body['message'] ?? 'Unknown error'));
        }

        Log::warning('UNIFIED_SYNC_CREATED_LIBRARY_ROW', [
            'book' => $bookId,
            'reason' => 'create handshake never landed; created from the sync payload',
        ]);

        return true;
    }
}
