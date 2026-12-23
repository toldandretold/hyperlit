<?php

namespace App\Http\Controllers;

use App\Helpers\SubBookIdHelper;
use App\Http\Controllers\Concerns\SubBookPreviewTrait;
use App\Http\Responses\ApiResponse;
use App\Models\PgHyperlight;
use App\Models\PgLibrary;
use App\Models\AnonymousSession;
use App\Services\BookDeletionService;
use App\Services\Commoner\CommonerScoreService;
use App\Services\Notifications\NotificationWriter;
use App\Services\Security\NodeHtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\Security\SecurityEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class DbHyperlightController extends Controller
{
    use SubBookPreviewTrait;
    private function isValidAnonymousToken($token)
    {
        // Anonymous sessions valid for 90 days (reduced from 365 for security)
        return AnonymousSession::where('token', $token)
            ->where('created_at', '>', now()->subDays(90))
            ->exists();
    }

    /**
     * Check if user has permission to modify the hyperlight
     * SECURITY: Legacy hyperlights require book ownership check
     *
     * @param Request $request
     * @param string|null $creator - Hyperlight creator username
     * @param string|null $creatorToken - Hyperlight creator token
     * @param string|null $bookId - Book ID (required for legacy record check)
     */
    private function checkHyperlightPermission(Request $request, $creator = null, $creatorToken = null, $bookId = null)
    {
        $user = Auth::user();
        $anonymousToken = $request->cookie('anon_token');

        if ($user) {
            // Logged in user - check they are the creator
            if ($creator && $creator === $user->name) {
                Log::info('Logged-in user hyperlight access granted', [
                    'user' => $user->name,
                    'creator' => $creator
                ]);
                return true;
            }

            // SECURITY: For legacy records, check if user owns the book
            if (!$creator && !$creatorToken && $bookId) {
                $library = PgLibrary::where('book', $bookId)->first();
                if ($library && $library->creator === $user->name) {
                    Log::info('Logged-in user hyperlight access granted (book owner)', [
                        'user' => $user->name,
                        'book' => $bookId
                    ]);
                    return true;
                }
            }

            Log::warning('Logged-in user hyperlight access denied', [
                'user' => $user->name,
                'creator' => $creator,
                'reason' => 'not_creator',
                'ip' => $request->ip(),
            ]);
            SecurityEvent::record(SecurityEvent::ACCESS_ANNOTATION_DENIED, ['kind' => 'hyperlight', 'reason' => 'not_creator'], $bookId ? (string) $bookId : null);
            return false;

        } else {
            // Anonymous user - check server-managed token from cookie
            if (!$anonymousToken) {
                Log::warning('Anonymous user missing cookie token for hyperlight');
                return false;
            }

            // Validate the token exists in our database
            if (!$this->isValidAnonymousToken($anonymousToken)) {
                Log::warning('Anonymous user invalid token for hyperlight', [
                    'token_prefix' => substr($anonymousToken, 0, 8) . '...',
                    'reason' => 'token_not_in_database',
                    'ip' => $request->ip(),
                ]);
                SecurityEvent::record(SecurityEvent::ANON_TOKEN_INVALID, ['kind' => 'hyperlight', 'token_prefix' => substr($anonymousToken, 0, 8) . '...']);
                return false;
            }

            // 🔒 SECURITY FIX: Legacy records (no creator_token) are now READ-ONLY
            // Previously, book owners could modify other users' legacy highlights.
            // Now, legacy records cannot be modified by anyone - they are immutable.
            // This prevents book owners from deleting/modifying other users' old work.
            if ($creatorToken === null) {
                Log::warning('Legacy hyperlight modification denied - legacy records are read-only', [
                    'book' => $bookId,
                    'token_prefix' => substr($anonymousToken, 0, 8) . '...',
                    'ip' => $request->ip(),
                ]);
                return false;
            }

            if ($creatorToken && $creatorToken === $anonymousToken) {
                // Update last used time for the anonymous session
                AnonymousSession::where('token', $anonymousToken)
                    ->update(['last_used_at' => now()]);

                Log::info('Anonymous user hyperlight access granted', [
                    'token' => $anonymousToken,
                    'creator_token' => $creatorToken
                ]);
                return true;
            }

            Log::warning('Anonymous user hyperlight access denied', [
                'token_prefix' => substr($anonymousToken, 0, 8) . '...',
                'reason' => 'token_mismatch',
                'ip' => $request->ip(),
            ]);
            SecurityEvent::record(SecurityEvent::ACCESS_ANNOTATION_DENIED, ['kind' => 'hyperlight', 'reason' => 'token_mismatch'], $bookId ? (string) $bookId : null);
            return false;
        }
    }

    /**
     * SAVE path for the `hyperlights` store (create). The client sends a TS `HyperlightRecord` list;
     * `creator`/`creator_token` are backend-set from auth (never trusted from the client), and a
     * `sub_book_id` annotation sub-book is seeded via SubBookRegistrar when present. Per-row write shape:
     *   array{book: string, hyperlight_id: string, node_id: string[], charData: array<string, array{charStart:int,charEnd:int}>,
     *     annotation?: ?string, highlightedText?: ?string, highlightedHTML?: ?string, preview_nodes?: ?array,
     *     startLine?: ?string, time_since?: int, hidden?: bool}
     */
    public function bulkCreate(Request $request)
    {
        try {
            $data = $request->all();

            Log::info('DbHyperlightController::bulkCreate - Received data', [
                'data_count' => is_array($data['data'] ?? null) ? count($data['data']) : 0,
                'request_size' => strlen(json_encode($data))
            ]);
            
            if (isset($data['data']) && is_array($data['data'])) {
                $records = [];
                $notifyQueue = [];
                $user = Auth::user();
                $anonymousToken = $user ? null : $request->cookie('anon_token');
                
                foreach ($data['data'] as $index => $item) {
                    // Backend sets the creator fields based on auth state
                    // For logged-in users: creator_token = null (RLS uses JOIN to users table)
                    // For anonymous users: creator_token = anon token (RLS checks this)
                    $creator = $user ? $user->name : null;
                    $creator_token = $user ? null : $anonymousToken;
                    $bookId = $item['book'] ?? null;

                    // Check permission using backend-generated auth
                    if (!$this->checkHyperlightPermission(
                        $request,
                        $creator,
                        $creator_token,
                        $bookId
                    )) {
                        Log::warning("Permission denied for hyperlight at index {$index}", [
                            'creator' => $creator,
                            'creator_token' => $creator_token,
                            'book' => $bookId
                        ]);
                        continue; // Skip this item
                    }
                    
                    $record = [
                        'book' => $item['book'] ?? null,
                        'sub_book_id' => ($bookId && isset($item['hyperlight_id']))
                            ? SubBookIdHelper::build($bookId, $item['hyperlight_id'])
                            : null,
                        'hyperlight_id' => $item['hyperlight_id'] ?? null,
                        'node_id' => $item['node_id'] ?? null,
                        'charData' => $item['charData'] ?? null,
                        'highlightedText' => NodeHtmlSanitizer::clean($item['highlightedText'] ?? null),
                        'highlightedHTML' => NodeHtmlSanitizer::clean($item['highlightedHTML'] ?? null),
                        'annotation' => NodeHtmlSanitizer::clean($item['annotation'] ?? null),
                        'startLine' => $item['startLine'] ?? null,
                        'creator' => $creator,
                        'creator_token' => $creator_token,
                        'time_since' => $item['time_since'] ?? floor(time()),
                        'raw_json' => json_encode($this->cleanItemForStorage($item)),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    
                    $records[] = $record;
                    // Post-insert work, gathered here because $records skips
                    // denied items (index alignment with $data['data'] is lost)
                    // and $record must stay insert()-clean.
                    if (!empty($record['book']) && !empty($record['hyperlight_id'])) {
                        $notifyQueue[] = [
                            'creator' => $creator,
                            'creator_token' => $creator_token,
                            'book' => $record['book'],
                            'sub_book_id' => $record['sub_book_id'],
                            'hyperlight_id' => $record['hyperlight_id'],
                            'snippet' => $record['highlightedText'],
                            'visibility' => (($item['sub_book_visibility'] ?? null) === 'private') ? 'private' : 'public',
                        ];
                    }
                }

                if (empty($records)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No valid records to insert - access denied for all items'
                    ], 403);
                }

                PgHyperlight::insert($records);

                foreach ($notifyQueue as $n) {
                    // Seed the annotation sub-book library row, honouring the
                    // client's visibility — mirrors upsert()'s create branch.
                    // Without it a highlight born private through THIS path had
                    // no library row at all, and every privacy layer (RLS,
                    // getHyperlights, find, client gate) failed open on the
                    // missing linkage (the 2026-09-21 leak class).
                    if ($n['sub_book_id']) {
                        PgLibrary::firstOrCreate(
                            ['book' => $n['sub_book_id']],
                            [
                                'creator'       => $n['creator'],
                                'creator_token' => $n['creator_token'],
                                'visibility'    => $n['visibility'],
                                'listed'        => false,
                                'title'         => 'Annotation: ' . $n['hyperlight_id'],
                                'type'          => 'sub_book',
                                'has_nodes'     => true,
                                'raw_json'      => json_encode([]),
                                'timestamp'     => 0,
                            ]
                        );
                    }

                    // Tell each book's owner (deferred + dedup'd — every row
                    // here is a create by construction). Private highlights
                    // are silent.
                    NotificationWriter::hyperlightCreated(
                        $n['creator'],
                        $n['book'],
                        $n['hyperlight_id'],
                        $n['snippet'],
                        $n['visibility']
                    );
                }

                // Keep the deep-link index fresh for these new highlights (best-effort; no-op if cold).
                $indexUpdates = [];
                foreach ($records as $rec) {
                    $nids = is_array($rec['node_id'] ?? null) ? $rec['node_id'] : json_decode($rec['node_id'] ?? '[]', true);
                    if (!empty($rec['book']) && !empty($rec['hyperlight_id']) && !empty($nids)) {
                        $indexUpdates[$rec['book']][$rec['hyperlight_id']] = $nids[0];
                    }
                }
                $this->refreshAnnotationIndex($indexUpdates);

                // Bump annotations_updated_at server-side (see upsert note).
                $this->updateAnnotationsTimestamp(
                    array_values(array_unique(array_filter(array_column($records, 'book'))))
                );

                Log::info('DbHyperlightController::bulkCreate - Success', [
                    'records_inserted' => count($records)
                ]);

                return response()->json(['success' => true]);
            }
            
            // F5/F6: standard envelope + 422 (was a bare 400).
            return ApiResponse::error('Invalid data format', 422);
            
        } catch (\Illuminate\Database\QueryException $qe) {
            $sqlState = (string) $qe->getCode();
            if (str_starts_with($sqlState, '23') || str_starts_with($sqlState, '22')) {
                return response()->json(['success' => false, 'message' => 'Invalid highlight data'], 422);
            }
            Log::error('DbHyperlightController::bulkCreate - QueryException', ['error' => $qe->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Failed to sync data', 'error' => $qe->getMessage()], 500);
        } catch (\Exception $e) {
            Log::error('DbHyperlightController::bulkCreate - Exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync data',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * SAVE path for the `hyperlights` store (update-or-create on book+hyperlight_id). Same per-row write
     * shape as bulkCreate (a TS `HyperlightRecord`). On an existing row the ORIGINAL creator/creator_token
     * are preserved (no privilege escalation); a new row uses backend-generated auth. Also called by
     * UnifiedSyncController with a plain Request, so validation is inline (`data: present|array`).
     */
    public function upsert(Request $request)
    {
        // F5/F6/F7: validate inline (NOT a Form Request — also called by
        // UnifiedSyncController with a plain Request). `present|array` preserves prior
        // behaviour; missing/non-array `data` now returns the standard 422 envelope
        // instead of a bare 400.
        $validator = Validator::make($request->all(), ['data' => 'present|array']);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors());
        }

        try {
            $data = $request->all();

            Log::info('DbHyperlightController::upsert - Received data', [
                'data_count' => is_array($data['data'] ?? null) ? count($data['data']) : 0,
                'request_size' => strlen(json_encode($data))
            ]);
            
            if (isset($data['data']) && is_array($data['data'])) {
                // E2EE backstop (docs/e2ee.md): encrypted books only ever store ciphertext.
                foreach ($data['data'] as $guardItem) {
                    \App\Services\E2ee\EncryptedBookGuard::rejectPlaintextWrites(
                        $guardItem['book'] ?? '',
                        [$guardItem],
                        ['annotation', 'highlightedText', 'highlightedHTML', 'suggested_text'],
                    );
                }

                $processedCount = 0;
                $processedBookIds = [];
                $indexUpdates = [];   // book => [hyperlight_id => firstNodeId] for the cached deep-link index
                $user = Auth::user();
                $anonymousToken = $user ? null : $request->cookie('anon_token');

                foreach ($data['data'] as $index => $item) {
                    $bookId = $item['book'] ?? null;

                    // For upserts, we need to check if the record exists first
                    $existingRecord = PgHyperlight::where('book', $bookId)
                        ->where('hyperlight_id', $item['hyperlight_id'] ?? null)
                        ->first();

                    if ($existingRecord) {
                        // Check permission against existing record
                        if (!$this->checkHyperlightPermission(
                            $request,
                            $existingRecord->creator,
                            $existingRecord->creator_token,
                            $existingRecord->book
                        )) {
                            Log::warning("Permission denied for existing hyperlight update at index {$index}", [
                                'hyperlight_id' => $item['hyperlight_id'] ?? null,
                                'book' => $existingRecord->book,
                                'existing_creator' => $existingRecord->creator,
                                'existing_creator_token' => $existingRecord->creator_token
                            ]);
                            continue; // Skip this item
                        }

                        // For existing records, keep the original creator info
                        $creator = $existingRecord->creator;
                        $creator_token = $existingRecord->creator_token;
                    } else {
                        // New record - use backend-generated auth
                        // For logged-in users: creator_token = null (RLS uses JOIN to users table)
                        // For anonymous users: creator_token = anon token (RLS checks this)
                        $creator = $user ? $user->name : null;
                        $creator_token = $user ? null : $anonymousToken;

                        // Check permission for new record
                        if (!$this->checkHyperlightPermission(
                            $request,
                            $creator,
                            $creator_token,
                            $bookId
                        )) {
                            Log::warning("Permission denied for new hyperlight at index {$index}", [
                                'creator' => $creator,
                                'creator_token' => $creator_token,
                                'book' => $bookId
                            ]);
                            continue; // Skip this item
                        }
                    }

                    // Save-time reconciliation: strip charData entries that are provably
                    // impossible against the stored node content, so a stale client copy
                    // can't re-introduce server-pruned fossils on every sync.
                    if ($bookId) {
                        try {
                            $item = \App\Services\Annotations\StaleCharDataPruner::pruneIncomingItem($bookId, $item);
                        } catch (\Throwable $e) {
                            Log::warning('Incoming charData prune failed (non-fatal)', [
                                'book' => $bookId, 'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    Log::info("Processing hyperlight for upsert", [
                        'hyperlight_id' => $item['hyperlight_id'] ?? 'N/A',
                        'annotation_value' => $item['annotation'] ?? '---NULL OR NOT SET---'
                    ]);
                    
                    $values = [
                        'sub_book_id' => ($bookId && isset($item['hyperlight_id']))
                            ? SubBookIdHelper::build($bookId, $item['hyperlight_id'])
                            : null,
                        'node_id' => $item['node_id'] ?? null,
                        'charData' => $item['charData'] ?? [],
                        'highlightedText' => NodeHtmlSanitizer::clean($item['highlightedText'] ?? null),
                        'highlightedHTML' => NodeHtmlSanitizer::clean($item['highlightedHTML'] ?? null),
                        'annotation' => NodeHtmlSanitizer::clean($item['annotation'] ?? null),
                        'preview_nodes' => $item['preview_nodes']
                            ?? ($existingRecord ? $existingRecord->preview_nodes : null),
                        'startLine' => $item['startLine'] ?? null,
                        'creator' => $creator,
                        'creator_token' => $creator_token,
                        'time_since' => $item['time_since'] ?? floor(time()),
                        'raw_json' => json_encode($this->cleanItemForStorage($item)),
                        'updated_at' => now(),
                    ];
                    // Ghost anchor (whole-node-deletion tombstones): only written when
                    // the payload CARRIES the key — an older client's record without it
                    // must not wipe an existing anchor. The client field is the
                    // underscore-prefixed IDB convention; the column has no underscore.
                    if (array_key_exists('_ghost_anchor_node', $item) || array_key_exists('ghost_anchor_node', $item)) {
                        $values['ghost_anchor_node'] = $item['_ghost_anchor_node'] ?? $item['ghost_anchor_node'] ?? null;
                    }
                    // Suggested edits: only written when the payload CARRIES a key
                    // (an older client's record must not wipe a pending suggestion),
                    // and only through the guard — a resolved status is immutable
                    // from the sync path, and a client can never claim
                    // accepted/rejected/liked (resolveSuggestion is their sole writer).
                    if (array_key_exists('suggested_text', $item) || array_key_exists('suggestion_status', $item)) {
                        [$values['suggested_text'], $values['suggestion_status']] =
                            $this->guardedSuggestionValues($existingRecord, $item);

                        // Notify the book owner when a suggestion FIRST appears
                        // (empty → non-empty) on an existing highlight. Same
                        // privacy stance as hyperlightCreated: private highlight
                        // activity is the reader's alone.
                        if ($existingRecord
                            && empty($existingRecord->suggested_text)
                            && !empty($values['suggested_text'])
                            && $bookId && !empty($item['hyperlight_id'])) {
                            $subBookId = SubBookIdHelper::build($bookId, $item['hyperlight_id']);
                            $subVisibility = PgLibrary::where('book', $subBookId)->value('visibility') ?? 'public';
                            $suggestedMap = $values['suggested_text'];
                            $firstPair = isset($suggestedMap['__hlenc__']) ? null : (reset($suggestedMap) ?: null);
                            NotificationWriter::suggestedEdit(
                                $user?->name,
                                $bookId,
                                $item['hyperlight_id'],
                                is_array($firstPair) ? ($firstPair['after'] ?? null) : null,
                                $subVisibility === 'private' ? 'private' : 'public'
                            );
                        }
                    }

                    PgHyperlight::updateOrCreate(
                        [
                            'book' => $item['book'] ?? null,
                            'hyperlight_id' => $item['hyperlight_id'] ?? null,
                        ],
                        $values
                    );

                    // When creating a new hyperlight, also create the sub-book library record
                    // so the annotation sub-book infrastructure exists after first sync.
                    // `sub_book_visibility` is the client's sticky default (last visibility the
                    // user picked): honored ONLY at row creation — sync updates never touch
                    // visibility, so a stale client echo can't clobber a flip made elsewhere
                    // (SubBookController::setVisibility is the only post-create writer).
                    if (!$existingRecord) {
                        $subBookId = SubBookIdHelper::build($bookId, $item['hyperlight_id'] ?? '');
                        PgLibrary::firstOrCreate(
                            ['book' => $subBookId],
                            [
                                'creator'       => $creator,
                                'creator_token' => $creator_token,
                                'visibility'    => (($item['sub_book_visibility'] ?? null) === 'private')
                                    ? 'private'
                                    : 'public',
                                'listed'        => false,
                                'title'         => 'Annotation: ' . ($item['hyperlight_id'] ?? ''),
                                'type'          => 'sub_book',
                                'has_nodes'     => true,
                                'raw_json'      => json_encode([]),
                                'timestamp'     => 0,
                            ]
                        );

                        // If SubBookController::create already ran (race condition with debounced sync),
                        // the sub-book may have nodes but no preview_nodes on the hyperlight yet.
                        // Populate preview_nodes now so the sub-book renders immediately.
                        try {
                            $this->updateSubBookPreviewNodes($subBookId);
                        } catch (\Exception $e) {
                            Log::warning('preview_nodes update failed (non-fatal)', [
                                'sub_book_id' => $subBookId,
                                'error' => $e->getMessage(),
                            ]);
                        }

                        // Tell the book's owner (deferred + dedup'd; a replayed
                        // upsert of the same highlight is a no-op). A PRIVATE
                        // highlight is silent — same visibility expression as
                        // the sub-book row seeded above.
                        if ($bookId && !empty($item['hyperlight_id'])) {
                            NotificationWriter::hyperlightCreated(
                                $user?->name,
                                $bookId,
                                $item['hyperlight_id'],
                                $item['highlightedText'] ?? null,
                                (($item['sub_book_visibility'] ?? null) === 'private') ? 'private' : 'public'
                            );
                        }
                    }

                    $processedCount++;
                    if ($bookId) {
                        $processedBookIds[] = $bookId;
                        // Keep the deep-link index fresh (highlight created after the last warm).
                        $nids = is_array($item['node_id'] ?? null)
                            ? $item['node_id']
                            : json_decode($item['node_id'] ?? '[]', true);
                        if (!empty($nids) && !empty($item['hyperlight_id'])) {
                            $indexUpdates[$bookId][$item['hyperlight_id']] = $nids[0];
                        }
                    }
                }

                // Best-effort: append the new/updated highlights to each book's cached index.
                $this->refreshAnnotationIndex($indexUpdates);

                // Bump annotations_updated_at SERVER-SIDE (monotonic, server clock)
                // so every reader's freshness gate re-fetches. This used to be
                // driven ONLY by the client's Date.now() library sync, which made
                // the timestamp non-monotonic across clocks and let a reader's
                // cached value sit >= the server's forever — others' new highlights
                // never appeared until a full IndexedDB wipe (2026-09-21 report).
                $this->updateAnnotationsTimestamp($processedBookIds);

                Log::info('DbHyperlightController::upsert - Success', [
                    'records_processed' => $processedCount
                ]);

                return ApiResponse::ok([], 'Hyperlights synced successfully');
            }

            // Unreachable now that `data` is validated as present|array above; kept
            // as a defensive fallback, in the standard shape (422, not the old 400).
            return ApiResponse::error('Invalid data format', 422);

        } catch (\Illuminate\Database\QueryException $qe) {
            // Malformed input that trips a DB constraint/data rule (SQLSTATE class 23/22) is a
            // CLIENT error → 422, not a 500.
            $sqlState = (string) $qe->getCode();
            if (str_starts_with($sqlState, '23') || str_starts_with($sqlState, '22')) {
                return ApiResponse::error('Invalid highlight data', 422, ['error' => config('app.debug') ? $qe->getMessage() : null]);
            }
            Log::error('DbHyperlightController::upsert - QueryException', ['error' => $qe->getMessage()]);
            return ApiResponse::error('Failed to sync data', 500, ['error' => $qe->getMessage()]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e; // E2EE guard 422 — render via the framework handler
            } catch (\Exception $e) {
            Log::error('DbHyperlightController::upsert - Exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return ApiResponse::error('Failed to sync data', 500, ['error' => $e->getMessage()]);
        }
    }

    /**
     * Best-effort: append created/updated highlight id→chunk mappings to each book's cached deep-link
     * index, so a deep-link to a highlight made AFTER the last cache warm uses the fast index path. No-op
     * when the cache is cold; never affects the save (the live resolver fallback covers any gap).
     *
     * @param array<string, array<string, ?string>> $indexUpdates  book => [id => firstNodeId]
     */
    private function refreshAnnotationIndex(array $indexUpdates): void
    {
        if (empty($indexUpdates)) {
            return;
        }
        try {
            $cache = app(\App\Services\BookCache::class);
            foreach ($indexUpdates as $book => $idToNode) {
                $cache->addToIndex($book, $cache->chunkIdsForNodes($book, $idToNode));
            }
        } catch (\Throwable $e) {
            Log::warning('Annotation index refresh failed (live fallback covers it)', ['error' => $e->getMessage()]);
        }
    }

    /**
     * DELETE path for the `hyperlights` store. Per-row key shape array{book: string, hyperlight_id: string};
     * each row's creator/creator_token is checked against the caller (only the highlight's owner may
     * delete it). Returns the affected book/sub-book ids so the caller can refresh embedded views.
     */
    public function delete(Request $request)
    {
        try {
            $data = $request->all();

            Log::info('DbHyperlightController::delete - Received data', [
                'data_count' => is_array($data['data'] ?? null) ? count($data['data']) : 0
            ]);
            
            if (isset($data['data']) && is_array($data['data'])) {
                $deletedCount = 0;
                $deletedBookIds = [];
                $deletedSubBookIds = [];
                $scoredSuggesters = []; // suggesters whose accepted/liked row is being deleted

                foreach ($data['data'] as $index => $item) {
                    // Find the existing record to check permissions
                    $existingRecord = PgHyperlight::where('book', $item['book'] ?? null)
                        ->where('hyperlight_id', $item['hyperlight_id'] ?? null)
                        ->first();

                    if (!$existingRecord) {
                        Log::warning("Hyperlight not found for deletion at index {$index}", [
                            'book' => $item['book'] ?? null,
                            'hyperlight_id' => $item['hyperlight_id'] ?? null
                        ]);
                        continue;
                    }

                    // Check permission using existing record's creator info
                    if (!$this->checkHyperlightPermission(
                        $request,
                        $existingRecord->creator,
                        $existingRecord->creator_token,
                        $existingRecord->book
                    )) {
                        Log::warning("Permission denied for hyperlight deletion at index {$index}", [
                            'hyperlight_id' => $item['hyperlight_id'] ?? null,
                            'book' => $existingRecord->book,
                            'creator' => $existingRecord->creator,
                            'creator_token' => $existingRecord->creator_token
                        ]);
                        continue; // Skip this item
                    }

                    // Capture sub_book_id before deleting
                    $subBookId = $existingRecord->sub_book_id;
                    $bookId = $existingRecord->book;
                    // Deleting an accepted/liked suggestion removes the hectares
                    // it earned its (named) suggester — recompute them below.
                    if ($existingRecord->creator !== null
                        && in_array($existingRecord->suggestion_status, ['accepted', 'liked'], true)) {
                        $scoredSuggesters[$existingRecord->creator] = true;
                    }
                    $existingRecord->delete();
                    $deletedCount++;
                    if ($bookId) {
                        $deletedBookIds[] = $bookId;
                    }
                    if ($subBookId) {
                        $deletedSubBookIds[] = $subBookId;
                    }
                }

                // Clean up sub-book content and delink orphaned hypercites
                if (!empty($deletedSubBookIds)) {
                    $deletionService = (new BookDeletionService())->useConnection(DB::connection('pgsql_admin'));
                    foreach ($deletedSubBookIds as $subBookId) {
                        try {
                            $stats = $deletionService->deleteSubBookContent($subBookId);
                            $deletionService->delinkOrphanedHypercites($subBookId);

                            // Bump annotations for books citing now-dead hypercites
                            if (!empty($stats['dead_citing_books'])) {
                                $now = round(microtime(true) * 1000);
                                foreach ($stats['dead_citing_books'] as $bId) {
                                    DB::select('SELECT update_annotations_timestamp(?, ?)', [$bId, $now]);
                                }
                            }
                        } catch (\Exception $e) {
                            Log::warning('Sub-book cleanup failed (non-fatal)', [
                                'sub_book_id' => $subBookId,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }

                // Bump annotations_updated_at server-side so readers drop the
                // deleted highlight on next open (see upsert note).
                $this->updateAnnotationsTimestamp($deletedBookIds);

                // Un-credit suggesters whose accepted/liked suggestion just
                // vanished (afterCommit — deadlock guard, pgsql_admin write).
                if (!empty($scoredSuggesters)) {
                    $suggesters = array_keys($scoredSuggesters);
                    DB::afterCommit(static fn () => app()->terminating(static fn () => app(CommonerScoreService::class)->recompute($suggesters)));
                }

                Log::info('DbHyperlightController::delete - Success', [
                    'records_deleted' => $deletedCount,
                    'sub_books_cleaned' => count($deletedSubBookIds),
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Hyperlights deleted successfully'
                ]);
            }
            
            // F5/F6: standard envelope + 422 (was a bare 400).
            return ApiResponse::error('Invalid data format', 422);
            
        } catch (\Exception $e) {
            Log::error('DbHyperlightController::delete - Exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete data',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Finds a single hyperlight — the deep-link fetch-on-demand resolution endpoint
     * (frontend caller: resources/js/indexedDB/highlights/helpers.ts fetchHyperlightRecord).
     * Mirror of DbHyperciteController::find()'s ?scope=record variant: a followed #HL_ link
     * whose record was gate-filtered out of the bulk sync pulls just that record so the
     * marker can render. Wire shape matches DatabaseToIndexedDBController::getHyperlights()
     * — `creator_token` is never sent (top-level nor inside raw_json); only the computed
     * `is_user_highlight` boolean is exposed (co-author access_granted grant included).
     * SECURITY: enforces book visibility/ownership, and the same private-sub-book pass as
     * the bulk fetch (a highlight whose annotation sub-book is private stays invisible to
     * everyone but its creator — a deep link must not become a privacy bypass).
     */
    public function find(Request $request, $bookId, $hyperlightId)
    {
        $user = Auth::user();
        $anonToken = $request->cookie('anon_token');

        // SECURITY: book visibility check (public → anyone, private → owner only)
        $library = PgLibrary::where('book', $bookId)->first();
        if ($library && $library->visibility !== 'public') {
            $isOwner = ($user && $library->creator === $user->name) ||
                       ($anonToken && $library->creator_token === $anonToken);
            if (!$isOwner) {
                return response()->json(['error' => 'Access denied.'], 403);
            }
        }

        $hyperlight = PgHyperlight::where('book', $bookId)
            ->where('hyperlight_id', $hyperlightId)
            ->first();

        if (!$hyperlight) {
            return response()->json(['error' => 'Hyperlight not found.'], 404);
        }

        // Ownership (same prioritised creator > token logic as getHyperlights())
        $isUserHighlight = false;
        if ($hyperlight->creator) {
            $isUserHighlight = $user && $hyperlight->creator === $user->name;
        } elseif ($hyperlight->creator_token) {
            $isUserHighlight = $anonToken && $hyperlight->creator_token === $anonToken;
        }

        // Private-sub-book pass (mirror of the bulk getHyperlights filter): the highlight's
        // annotation sub-book being private hides the whole highlight from non-creators.
        // The lookup always runs so the wire row can report sub_book_visibility to the
        // creator's own client. ⚠️ FAIL-CLOSED on missing linkage: a NULL sub_book_id
        // column is checked against the DERIVED id ({book}/{hyperlight_id}) — the old
        // `if ($hyperlight->sub_book_id)` skip is how an unlinked private highlight
        // leaked through this deep-link pull (2026-09-21).
        $subBookVisibility = 'public';
        $subBookId = $hyperlight->sub_book_id
            ?: SubBookIdHelper::build($hyperlight->book, $hyperlight->hyperlight_id);
        $subBook = DB::connection('pgsql_admin')->table('library')
            ->where('book', $subBookId)
            ->where('visibility', 'private')
            ->first(['creator', 'creator_token']);
        if ($subBook) {
            $subBookVisibility = 'private';
            if (!$isUserHighlight) {
                $isSubBookOwner = ($user && $subBook->creator === $user->name) ||
                                  ($anonToken && $subBook->creator_token && $subBook->creator_token === $anonToken);
                if (!$isSubBookOwner) {
                    return response()->json(['error' => 'Hyperlight not found.'], 404);
                }
            }
        }

        // Explicit wire shape — matches getHyperlights() row (raw_json accessor already
        // strips creator_token).
        return response()->json(['hyperlight' => [
            'book' => $hyperlight->book,
            'hyperlight_id' => $hyperlight->hyperlight_id,
            'node_id' => $hyperlight->node_id ?? [],
            'charData' => $hyperlight->charData ?? (object) [],
            'annotation' => $hyperlight->annotation,
            'preview_nodes' => $hyperlight->preview_nodes,
            'highlightedHTML' => $hyperlight->highlightedHTML,
            'highlightedText' => $hyperlight->highlightedText,
            'startLine' => $hyperlight->startLine,
            '_ghost_anchor_node' => $hyperlight->ghost_anchor_node ?? null,
            'raw_json' => $hyperlight->raw_json ?? [],
            'time_since' => $hyperlight->time_since,
            'hidden' => (bool) ($hyperlight->hidden ?? false),
            'is_user_highlight' => $isUserHighlight,
            'creator' => $hyperlight->creator,
            'sub_book_visibility' => $subBookVisibility,
            'suggested_text' => $hyperlight->suggested_text,
            'suggestion_status' => $hyperlight->suggestion_status,
        ]]);
    }

    /**
     * HIDE path for the `hyperlights` store — sets `hidden = true` so the highlight stops being served by
     * getHyperlights(). Per-row key shape array{book: string, hyperlight_id: string}. SECURITY: book-owner
     * only (NOT the highlight's creator) — the book owner moderates annotations on their book.
     */
    public function hide(Request $request)
    {
        try {
            $data = $request->all();

            Log::info('DbHyperlightController::hide - Received data', [
                'data_count' => is_array($data['data'] ?? null) ? count($data['data']) : 0
            ]);
            
            if (isset($data['data']) && is_array($data['data'])) {
                $hiddenCount = 0;
                $hiddenBookIds = [];

                foreach ($data['data'] as $index => $item) {
                    // Find the existing record
                    $existingRecord = PgHyperlight::where('book', $item['book'] ?? null)
                        ->where('hyperlight_id', $item['hyperlight_id'] ?? null)
                        ->first();

                    if (!$existingRecord) {
                        Log::warning("Hyperlight not found for hiding at index {$index}", [
                            'book' => $item['book'] ?? null,
                            'hyperlight_id' => $item['hyperlight_id'] ?? null
                        ]);
                        continue;
                    }

                    // SECURITY: Only book owner can hide highlights in their book
                    $user = Auth::user();
                    $anonymousToken = $user ? null : $request->cookie('anon_token');

                    // Check if current user owns the book
                    $bookId = $item['book'] ?? null;
                    $library = PgLibrary::where('book', $bookId)->first();

                    $isBookOwner = $library && (
                        ($user && $library->creator === $user->name) ||
                        (!$user && $anonymousToken && $library->creator_token === $anonymousToken)
                    );

                    if (!$isBookOwner) {
                        Log::warning("Hide permission denied - user doesn't own book", [
                            'book' => $bookId,
                            'hyperlight_id' => $item['hyperlight_id'] ?? null,
                            'user' => $user?->name,
                            'has_anon_token' => !empty($anonymousToken)
                        ]);
                        continue;
                    }

                    // Set hidden flag to true. The book-owner is NOT the highlight's creator, and the
                    // hyperlights UPDATE RLS policy is creator-only — so $existingRecord->save() on the
                    // default connection would be SILENTLY blocked (0 rows), and the moderation hide
                    // would never persist. Book-ownership is already verified above ($isBookOwner), so
                    // persist this one moderation update via the admin (BYPASSRLS) connection.
                    DB::connection('pgsql_admin')->table('hyperlights')
                        ->where('book', $bookId)
                        ->where('hyperlight_id', $item['hyperlight_id'] ?? null)
                        ->update(['hidden' => true, 'updated_at' => now()]);

                    $hiddenCount++;
                    if ($bookId) {
                        $hiddenBookIds[] = $bookId;
                    }

                    Log::info("Hidden highlight {$item['hyperlight_id']} in book {$item['book']}");
                }

                // Bump annotations_updated_at server-side so readers drop the
                // hidden highlight on next open (see upsert note).
                $this->updateAnnotationsTimestamp($hiddenBookIds);

                Log::info('DbHyperlightController::hide - Success', [
                    'records_hidden' => $hiddenCount
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Hyperlights hidden successfully'
                ]);
            }
            
            // F5/F6: standard envelope + 422 (was a bare 400).
            return ApiResponse::error('Invalid data format', 422);
            
        } catch (\Exception $e) {
            Log::error('DbHyperlightController::hide - Exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to hide highlights',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Guarded (suggested_text, suggestion_status) for upsert — the SYNC path's
     * only legal transitions are creator-side: propose (→ pending) and withdraw
     * (→ null/null). Resolution states are written exclusively by
     * resolveSuggestion(), and once resolved the pair is immutable from sync
     * (the accept flow's own re-measure echo must not clobber it).
     *
     * @return array{0: ?array, 1: ?string}
     */
    private function guardedSuggestionValues(?PgHyperlight $existingRecord, array $item): array
    {
        $existingText = $existingRecord?->suggested_text;
        $existingStatus = $existingRecord?->suggestion_status;

        if (in_array($existingStatus, ['accepted', 'rejected', 'liked'], true)) {
            return [$existingText, $existingStatus];
        }

        // A suggestion only makes sense on an existing highlight; on the
        // creator's OWN book an edit is just an edit.
        if (!$existingRecord) {
            return [null, null];
        }

        $incoming = $item['suggested_text'] ?? null;
        if (!is_array($incoming) || $incoming === []) {
            return [null, null]; // withdrawal (or junk shape)
        }

        // E2EE books send the whole map as one {__hlenc__} envelope — pass
        // through untouched (EncryptedBookGuard has already verified it).
        if (isset($incoming['__hlenc__'])) {
            return [$incoming, 'pending'];
        }

        $clean = [];
        foreach ($incoming as $nodeId => $pair) {
            if (!is_string($nodeId) || $nodeId === '' || !is_array($pair)) {
                continue;
            }
            $before = $pair['before'] ?? null;
            $after = $pair['after'] ?? null;
            if (!is_string($before) || !is_string($after)) {
                continue;
            }
            $clean[$nodeId] = [
                'before' => mb_substr((string) NodeHtmlSanitizer::clean($before), 0, 20000),
                'after' => mb_substr((string) NodeHtmlSanitizer::clean($after), 0, 20000),
            ];
        }

        return $clean === [] ? [null, null] : [$clean, 'pending'];
    }

    /**
     * Resolve a pending suggested edit — accept / reject / like. SECURITY:
     * book-owner only (NOT the suggestion's creator), same gate as hide().
     * The actual node splice happens client-side on the owner's machine via
     * the normal edit path BEFORE this is called; this endpoint records the
     * verdict. suggested_text is retained (the before/after stays renderable).
     *
     * Like hide(), the owner is not the hyperlight row's creator and the
     * hyperlights UPDATE RLS policy is creator-only, so the write goes through
     * the admin connection after the ownership check.
     */
    public function resolveSuggestion(Request $request)
    {
        // 'pending' as a TARGET is the REVERT transition: an accepted edit is
        // spliced back out client-side and the suggestion returns to pending
        // (the owner gets the full decision space back).
        $validator = Validator::make($request->all(), [
            'book' => 'required|string',
            'hyperlight_id' => ['required', 'string', 'regex:/^HL_[A-Za-z0-9]+$/'],
            'resolution' => 'required|in:accepted,rejected,liked,pending',
        ]);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors());
        }

        try {
            $bookId = $request->input('book');
            $hyperlightId = $request->input('hyperlight_id');
            $resolution = $request->input('resolution');

            $user = Auth::user();
            $anonymousToken = $user ? null : $request->cookie('anon_token');

            $library = PgLibrary::where('book', $bookId)->first();
            $isBookOwner = $library && (
                ($user && $library->creator === $user->name) ||
                (!$user && $anonymousToken && $library->creator_token === $anonymousToken)
            );
            if (!$isBookOwner) {
                return response()->json(['error' => 'Access denied.'], 403);
            }

            // Admin read: the pending row may be creator-private under the
            // SELECT policy, but the owner was already verified above and a
            // private suggestion never notifies, so this is moderation of
            // their own book's public surface.
            $row = DB::connection('pgsql_admin')->table('hyperlights')
                ->where('book', $bookId)
                ->where('hyperlight_id', $hyperlightId)
                ->first(['suggestion_status', 'creator', 'suggested_text']);

            if (!$row) {
                return response()->json(['error' => 'Hyperlight not found.'], 404);
            }
            // Legal transitions:
            //   pending  → accepted/rejected/liked   (resolve)
            //   accepted → pending                    (revert: body spliced back client-side)
            //   rejected → pending / liked → pending  (reconsider: body never changed, status flip)
            // A resolved→pending move is the client's REOPEN; only accepted
            // requires a client splice, which the client owns. Anything else is
            // an explicit 422 so a double-resolve or stale client can't silently
            // flip a verdict.
            $legal = $resolution === 'pending'
                ? in_array($row->suggestion_status, ['accepted', 'rejected', 'liked'], true)
                : $row->suggestion_status === 'pending';
            if (!$legal) {
                return ApiResponse::error(
                    $resolution === 'pending'
                        ? 'Only a resolved suggestion can be reopened'
                        : 'Suggestion is not pending',
                    422
                );
            }

            DB::connection('pgsql_admin')->table('hyperlights')
                ->where('book', $bookId)
                ->where('hyperlight_id', $hyperlightId)
                ->update(['suggestion_status' => $resolution, 'updated_at' => now()]);

            // Readers re-pull annotations on next open.
            $this->updateAnnotationsTimestamp([$bookId]);

            // Reward the SUGGESTER (named users only — an anon suggester has no
            // account to credit). Every transition changes accepted/liked
            // membership, so recompute their commoner score unconditionally
            // (recompute-from-state: revert/reopen un-credit automatically);
            // the notification fires on accept/like only (positive-sum).
            $suggester = $row->creator;
            if ($suggester !== null) {
                $decoded = is_string($row->suggested_text)
                    ? json_decode($row->suggested_text, true)
                    : $row->suggested_text;
                $snippet = null;
                if (is_array($decoded) && !isset($decoded['__hlenc__'])) {
                    $firstPair = reset($decoded) ?: null;
                    $snippet = is_array($firstPair) ? ($firstPair['after'] ?? null) : null;
                }
                NotificationWriter::suggestionResolved(
                    $suggester,
                    $user?->name,
                    $bookId,
                    $hyperlightId,
                    $resolution,
                    $snippet,
                );
                // afterCommit (deadlock guard): the recompute writes on
                // pgsql_admin; runs immediately here as no transaction is open.
                DB::afterCommit(static fn () => app()->terminating(static fn () => app(CommonerScoreService::class)->recompute([$suggester])));
            }
            // The resolving OWNER earns stewardship for accepting someone
            // else's edit (anon suggesters included), so recompute them too.
            // All commoner recomputes here run AFTER the response: each costs
            // two corpus-wide citation-edge scans, and a daily stat must not
            // sit in front of the owner's click. `terminating`, not a dispatched
            // closure: dispatch serializes the closure, which would drag the
            // whole controller along (static fns capture no $this).
            DB::afterCommit(static fn () => app()->terminating(static fn () => app(CommonerScoreService::class)->recompute(array_filter([$user?->name]))));

            Log::info('Suggested edit resolved', [
                'book' => $bookId,
                'hyperlight_id' => $hyperlightId,
                'resolution' => $resolution,
            ]);

            return ApiResponse::ok(['resolution' => $resolution], 'Suggestion resolved');
        } catch (\Exception $e) {
            Log::error('DbHyperlightController::resolveSuggestion - Exception', [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to resolve suggestion', 500);
        }
    }

    private function cleanItemForStorage($item)
    {
        // Create a copy to avoid modifying the original
        $cleanItem = $item;

        // Remove the raw_json field to prevent recursive nesting
        unset($cleanItem['raw_json']);

        // Also remove any other potentially problematic nested fields
        if (isset($cleanItem['full_library_array'])) {
            unset($cleanItem['full_library_array']);
        }

        // 🔒 raw_json is returned by the read API, so sanitise its HTML fields too.
        foreach (['highlightedHTML', 'annotation'] as $f) {
            if (isset($cleanItem[$f])) {
                $cleanItem[$f] = NodeHtmlSanitizer::clean($cleanItem[$f]);
            }
        }

        return $cleanItem;
    }

    /**
     * Bump annotations_updated_at (the reader-freshness signal) for the given
     * books. Wired into upsert/bulkCreate/delete/hide (2026-09-21) so the SERVER
     * owns this timestamp on every hyperlight write — it used to be driven only
     * by the client's Date.now() library sync, which made it non-monotonic
     * across clocks and masked others' new highlights until an IndexedDB wipe.
     *
     * DELIBERATELY LEAN: just the SECURITY DEFINER bump (which is now monotonic,
     * GREATEST(existing+1, ts)). It does NOT recompute total_highlights — that
     * was never done on a highlight save before (this helper was unwired), the
     * "Most Lit" score is refreshed periodically by library:recompute-connections
     * / ConnectionRefresher, and a per-save pgsql_admin recompute here would both
     * add hot-path load and self-deadlock against the caller's open DEFAULT
     * transaction (the 2026-08-30 cross-connection pattern). Inline is safe: the
     * DEFINER call runs on the DEFAULT connection, in the caller's own tx.
     *
     * @param array $bookIds - Book IDs that had highlights modified
     */
    private function updateAnnotationsTimestamp(array $bookIds)
    {
        if (empty($bookIds)) {
            return;
        }

        $now = round(microtime(true) * 1000);
        foreach (array_unique($bookIds) as $bookId) {
            DB::select('SELECT update_annotations_timestamp(?, ?)', [$bookId, $now]);
        }
    }
}