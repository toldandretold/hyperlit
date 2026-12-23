<?php

namespace App\Http\Controllers;

use App\Helpers\SubBookIdHelper;
use App\Http\Controllers\Concerns\SubBookPreviewTrait;
use App\Http\Responses\ApiResponse;
use App\Models\PgHyperlight;
use App\Models\PgLibrary;
use App\Models\PgNode;
use App\Services\Annotations\CharDataRecalculator;
use App\Services\E2ee\EncryptedBookGuard;
use App\Services\Security\NodeHtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\Security\SecurityEvent;
use Illuminate\Support\Facades\Log;

class DbNodeController extends Controller
{
    use SubBookPreviewTrait;

    /**
     * Permission check for sub-book (slash-ID) node updates.
     *
     * All nodes — regular books, footnotes, and hyperlight annotations — are stored
     * in the same nodes table. Footnotes and hyperlights are treated as "sub-books"
     * whose book ID is a slash-delimited string identifying the parent and the item,
     * e.g. "booka/HL_abc123" or "booka/Fn_abc123".
     *
     * Ownership rules differ by type:
     *   - Hyperlight annotations: owned by whoever created the highlight (may not be
     *     the book owner — any user can annotate a public book).
     *   - Footnotes: owned by whoever owns the parent book.
     */
    private function checkSubBookPermission(Request $request, string $bookId): bool
    {
        $user = Auth::user();
        $anonymousToken = $request->cookie('anon_token');

        // Try hyperlight first — sub_book_id matches nodes.book directly
        $hyperlight = PgHyperlight::where('sub_book_id', $bookId)->first();

        if ($hyperlight) {
            if ($user && $hyperlight->creator) {
                return $hyperlight->creator === $user->name;
            }
            if (! $user && $hyperlight->creator_token && $anonymousToken) {
                return $hyperlight->creator_token === $anonymousToken;
            }

            return false;
        }

        // Fall back to parent book ownership (footnote path)
        $parsed = SubBookIdHelper::parse($bookId);
        $parentBook = $parsed['foundation'];

        $library = PgLibrary::where('book', $parentBook)->first();
        if (! $library) {
            Log::warning('Sub-book permission denied: parent book not found', [
                'bookId' => $bookId, 'parentBook' => $parentBook,
            ]);

            return false;
        }

        if ($user && $library->creator) {
            return $library->creator === $user->name;
        }
        if (! $user && $library->creator_token && $anonymousToken) {
            return $library->creator_token === $anonymousToken;
        }

        return false;
    }

    /**
     * This function uploads all nodes to nodes table. This includes nodes for regular
     * books, footnotes and hyperlight annotations. These are all stored as "books",
     * but in strings that indicate their parent. For example a highlight in booka
     * is itself booka/highlight_id.
     * (Authorization only - Authentication is handled by middleware)
     */
    private function checkBookPermission(Request $request, $bookId)
    {
        // Sub-book IDs (e.g. "book_xxx/Fn_xxx") use item-specific ownership rules
        if (str_contains($bookId, '/')) {
            return $this->checkSubBookPermission($request, $bookId);
        }

        $user = Auth::user();

        if ($user) {
            // Logged in user - check they own the book
            $book = PgLibrary::where('book', $bookId)
                ->where('creator', $user->name)
                ->first();

            if (! $book) {
                Log::warning('Book access denied for logged-in user', [
                    'book' => $bookId,
                    'user' => $user->name,
                    'reason' => 'book_not_owned',
                    'ip' => $request->ip(),
                ]);
                SecurityEvent::record(SecurityEvent::ACCESS_BOOK_DENIED, ['op' => 'write', 'reason' => 'book_not_owned'], (string) $bookId);

                return false;
            }

            Log::debug('Book access granted for logged-in user', [
                'book' => $bookId,
                'user' => $user->name,
            ]);

            return true;

        } else {
            // Anonymous user - middleware already validated the token
            // Just check if book belongs to this anonymous token
            $anonymousToken = $request->cookie('anon_token');

            // Token existence already validated by middleware, so we can trust it
            $book = PgLibrary::where('book', $bookId)
                ->where('creator_token', $anonymousToken)
                ->whereNull('creator') // Make sure it's not owned by a logged-in user
                ->first();

            if (! $book) {
                Log::warning('Book access denied for anonymous user', [
                    'book' => $bookId,
                    'reason' => 'book_not_owned_by_token',
                    'ip' => $request->ip(),
                    'token_prefix' => $anonymousToken ? substr($anonymousToken, 0, 8).'...' : null,
                ]);
                SecurityEvent::record(SecurityEvent::ACCESS_BOOK_DENIED, ['op' => 'write', 'reason' => 'book_not_owned_by_token'], (string) $bookId);

                return false;
            }

            Log::debug('Book access granted for anonymous user', [
                'book' => $bookId,
            ]);

            return true;
        }
    }

    /**
     * Check if the update is only for public fields (hyperlights/hypercites)
     */
    private function isPublicFieldsOnlyUpdate($item)
    {
        $publicFields = ['hyperlights', 'hypercites', 'book', 'startLine'];
        $itemKeys = array_keys($item);

        // Remove special action fields
        $itemKeys = array_filter($itemKeys, function ($key) {
            return ! str_starts_with($key, '_');
        });

        $nonPublicFieldsWithValues = [];

        // Check if all fields are either public fields or null/empty
        foreach ($itemKeys as $key) {
            if (! in_array($key, $publicFields) && ! empty($item[$key])) {
                $nonPublicFieldsWithValues[$key] = $item[$key];
            }
        }

        $isPublicOnly = empty($nonPublicFieldsWithValues);

        Log::debug('Public fields check', [
            'is_public_only' => $isPublicOnly,
            'non_public_fields' => array_keys($nonPublicFieldsWithValues),
        ]);

        return $isPublicOnly;
    }

    /**
     * Idempotent multi-row insert of node records (already sanitized by the caller).
     * Mirrors upsert()'s parameterized ON CONFLICT statement so a duplicate (book, node_id) —
     * which a paste under load can produce via two overlapping sync paths — becomes a no-op UPDATE
     * instead of a SQLSTATE 23505. Fully parameterized: no record data is interpolated into the SQL.
     *
     * @param array<int,array<string,mixed>> $records
     */
    private function bulkUpsertNodes(array $records): void
    {
        if (empty($records)) {
            return;
        }

        $values = [];
        $bindings = [];
        foreach ($records as $r) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $bindings[] = $r['book'] ?? null;
            $bindings[] = $r['node_id'] ?? null;
            $bindings[] = $r['startLine'] ?? null;
            $bindings[] = $r['chunk_id'] ?? 0;
            $bindings[] = $r['content'] ?? null;
            $bindings[] = $r['footnotes'] ?? json_encode([]);
            $bindings[] = $r['plainText'] ?? null;
            $bindings[] = $r['type'] ?? null;
            $bindings[] = $r['created_at'] ?? now();
            $bindings[] = $r['updated_at'] ?? now();
        }

        $sql = '
            INSERT INTO nodes (book, node_id, "startLine", chunk_id, content, footnotes, "plainText", type, created_at, updated_at)
            VALUES '.implode(', ', $values).'
            ON CONFLICT (book, node_id) WHERE node_id IS NOT NULL
            DO UPDATE SET
                "startLine" = EXCLUDED."startLine",
                chunk_id = EXCLUDED.chunk_id,
                content = EXCLUDED.content,
                footnotes = EXCLUDED.footnotes,
                "plainText" = EXCLUDED."plainText",
                type = EXCLUDED.type,
                updated_at = EXCLUDED.updated_at,
                -- content changed => the existing vector describes the OLD text.
                -- NULL it so the QueueBookEmbeddings dispatch on this request
                -- re-embeds (it only fills NULLs — without this, edited nodes
                -- kept their pre-edit vectors forever).
                embedding = CASE WHEN nodes.content IS DISTINCT FROM EXCLUDED.content
                                 THEN NULL ELSE nodes.embedding END
        ';
        \DB::statement($sql, $bindings);
    }

    public function bulkCreate(Request $request)
    {
        try {
            $data = $request->all();

            Log::info('Bulk create started', [
                'data_count' => isset($data['data']) ? count($data['data']) : 0,
                'request_size' => strlen(json_encode($data)),
            ]);

            $bookId = $data['book'] ?? null;
            if (! $bookId) {
                return ApiResponse::error('Book ID is required', 422); // F5/F6 (was 400)
            }

            // Check book ownership permissions
            if (! $this->checkBookPermission($request, $bookId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied',
                ], 403);
            }

            if (isset($data['data']) && is_array($data['data'])) {
                // E2EE backstop (docs/e2ee.md): an encrypted book only ever stores ciphertext.
                EncryptedBookGuard::rejectPlaintextWrites($bookId, $data['data'], ['content']);

                $records = [];

                foreach ($data['data'] as $item) {
                    $content = NodeHtmlSanitizer::clean($item['content'] ?? null); // 🔒 strip stored XSS on write
                    $records[] = [
                        'book' => $item['book'] ?? null,
                        'chunk_id' => $item['chunk_id'] ?? 0,
                        'startLine' => $item['startLine'] ?? null,
                        'node_id' => $item['node_id'] ?? null,
                        'content' => $content,
                        'footnotes' => json_encode($item['footnotes'] ?? []),
                        // 🔄 NEW SYSTEM: Don't touch hypercites/hyperlights columns - leave existing data intact
                        // 'hypercites' and 'hyperlights' columns intentionally omitted
                        'plainText' => EncryptedBookGuard::plainTextFor($bookId, $content, $item['plainText'] ?? null),
                        'type' => $item['type'] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                // Idempotent insert: under load a paste fires two overlapping server-sync paths for
                // the same nodes (full-book create + the post-paste flush), so the same node_id can
                // arrive twice. A raw INSERT then 23505s on the (book, node_id) unique index; ON
                // CONFLICT turns the duplicate into a harmless UPDATE. Content is already sanitized
                // above; the statement is fully parameterized (mirrors upsert()).
                $this->bulkUpsertNodes($records);

                Log::info('Bulk create completed', [
                    'book' => $bookId,
                    'records_inserted' => count($records),
                ]);

                // Queue embedding generation for new nodes
                \App\Jobs\QueueBookEmbeddings::dispatch($bookId);

                // Update preview_nodes for sub-books (best-effort, don't fail the request)
                if (str_contains($bookId, '/')) {
                    try {
                        $this->updateSubBookPreviewNodes($bookId);
                    } catch (\Exception $e) {
                        Log::warning('preview_nodes update failed (non-fatal)', [
                            'book' => $bookId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return response()->json(['success' => true]);
            }

            return ApiResponse::error('Invalid data format', 422); // F5/F6 (was 400)

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e; // E2EE guard 422 — render via the framework handler
            } catch (\Exception $e) {
            Log::error('Bulk create failed', [
                'error' => $e->getMessage(),
                'book' => $data['book'] ?? 'unknown',
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync data',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function upsert(Request $request)
    {
        try {
            $data = $request->all();

            Log::info('Upsert started', [
                'book' => $data['book'] ?? 'not_specified',
                'data_count' => isset($data['data']) ? count($data['data']) : 0,
                'request_size' => strlen(json_encode($data)),
            ]);

            $book = $data['book'] ?? null;
            if (! $book) {
                return ApiResponse::error('Book name is required', 422); // F5/F6 (was 400)
            }

            // Check book ownership permissions
            if (! $this->checkBookPermission($request, $book)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied',
                ], 403);
            }

            // A tab open on a book the user just deleted will keep syncing.
            // Deletion clears the nodes that exist at that moment, so a late
            // sync silently repopulates a deleted book (the in-flight-write
            // race). 409 rather than 500: the client's write is stale, not broken.
            if (\App\Services\Books\DeletedBookGuard::isDeleted($book)) {
                Log::warning('Rejected sync into a deleted book', ['book' => $book]);

                return response()->json([
                    'success' => false,
                    'message' => 'This book has been deleted — its content is no longer accepted.',
                ], 409);
            }

            if (isset($data['data']) && is_array($data['data'])) {
                // SYNC AUDIT: This is the NUCLEAR upsert - deletes ALL nodes then re-inserts
                $deletedCount = PgNode::where('book', $book)->count();
                Log::channel('sync_audit')->warning('NUCLEAR_UPSERT', [
                    'book' => $book,
                    'existing_nodes_being_deleted' => $deletedCount,
                    'incoming_nodes' => count($data['data']),
                    'caller' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3),
                ]);

                $now = now()->format('Y-m-d H:i:s');

                // E2EE backstop (docs/e2ee.md): an encrypted book only ever stores ciphertext.
                EncryptedBookGuard::rejectPlaintextWrites($book, $data['data'], ['content']);

                $records = [];
                foreach ($data['data'] as $item) {
                    $content = NodeHtmlSanitizer::clean($item['content'] ?? null); // 🔒 strip stored XSS on write
                    $records[] = [
                        'book' => $item['book'] ?? $book,
                        'chunk_id' => $item['chunk_id'] ?? 0,
                        'startLine' => $item['startLine'] ?? null,
                        'node_id' => $item['node_id'] ?? null,
                        'content' => $content,
                        'footnotes' => json_encode($item['footnotes'] ?? []),
                        'plainText' => EncryptedBookGuard::plainTextFor($book, $content, $item['plainText'] ?? null),
                        'type' => $item['type'] ?? null,
                    ];
                }

                \DB::transaction(function () use ($book, $records, $now) {
                    PgNode::where('book', $book)->delete();

                    foreach (array_chunk($records, 500) as $chunk) {
                        $values = [];
                        $bindings = [];
                        foreach ($chunk as $record) {
                            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                            $bindings[] = $record['book'];
                            $bindings[] = $record['node_id'];
                            $bindings[] = $record['startLine'];
                            $bindings[] = $record['chunk_id'];
                            $bindings[] = $record['content'];
                            $bindings[] = $record['footnotes'];
                            $bindings[] = $record['plainText'];
                            $bindings[] = $record['type'];
                            $bindings[] = $now;
                            $bindings[] = $now;
                        }

                        $sql = '
                            INSERT INTO nodes (book, node_id, "startLine", chunk_id, content, footnotes, "plainText", type, created_at, updated_at)
                            VALUES '.implode(', ', $values).'
                            ON CONFLICT (book, node_id) WHERE node_id IS NOT NULL
                            DO UPDATE SET
                                "startLine" = EXCLUDED."startLine",
                                chunk_id = EXCLUDED.chunk_id,
                                content = EXCLUDED.content,
                                footnotes = EXCLUDED.footnotes,
                                "plainText" = EXCLUDED."plainText",
                                type = EXCLUDED.type,
                                updated_at = EXCLUDED.updated_at
                        ';
                        \DB::statement($sql, $bindings);
                    }
                });

                Log::info('Upsert completed', [
                    'book' => $book,
                    'records_upserted' => count($records),
                    'records_deleted' => $deletedCount,
                ]);

                // Queue embedding generation for upserted nodes
                \App\Jobs\QueueBookEmbeddings::dispatch($book);

                // Update preview_nodes for sub-books (best-effort, don't fail the request)
                if (str_contains($book, '/')) {
                    try {
                        $this->updateSubBookPreviewNodes($book);
                    } catch (\Exception $e) {
                        Log::warning('preview_nodes update failed (non-fatal)', [
                            'book' => $book,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                // Post-write count for the client's layer-3 watchdog (countReconcile.ts) —
                // same contract as unified-sync's envelope. This nuclear path bypasses
                // unified-sync, so without it the watchdog compared the pasted IDB against
                // the PRE-paste count and cried divergence (prod 2026-11-07, /privacy).
                return response()->json([
                    'success' => true,
                    'message' => "Node chunks synced successfully for book: {$book}",
                    'server_node_count' => \App\Models\PgNode::where('book', $book)->count(),
                ]);
            }

            return ApiResponse::error('Invalid data format', 422); // F5/F6 (was 400)

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e; // E2EE guard 422 — render via the framework handler
            } catch (\Exception $e) {
            Log::error('Upsert failed', [
                'error' => $e->getMessage(),
                'book' => $data['book'] ?? 'unknown',
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync data',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // In app/Http/Controllers/DbNodeController.php

    // In app/Http/Controllers/DbNodeController.php

    // In app/Http/Controllers/DbNodeController.php

    // In app/Http/Controllers/DbNodeController.php

    public function targetedUpsert(Request $request)
    {
        try {
            $data = $request->all();

            if (! isset($data['data']) || ! is_array($data['data']) || empty($data['data'])) {
                return ApiResponse::error('Invalid data format', 422); // F5/F6 (was 400)
            }

            // Group items by book to handle multi-book updates (e.g., hypercite delinks)
            $itemsByBook = [];
            foreach ($data['data'] as $item) {
                $book = $item['book'] ?? null;
                if (! $book) {
                    Log::warning('Skipping item without book ID', ['item' => $item]);

                    continue;
                }

                if (! isset($itemsByBook[$book])) {
                    $itemsByBook[$book] = [];
                }
                $itemsByBook[$book][] = $item;
            }

            Log::info('Targeted upsert processing', [
                'books' => array_keys($itemsByBook),
                'total_items' => count($data['data']),
            ]);

            // Pre-edit content per node, per book — captured before each save so the
            // annotation recalculation can extract fragments from the OLD text.
            $oldContentsByBook = [];

            // Process each book's items
            foreach ($itemsByBook as $bookId => $items) {
                // E2EE backstop (docs/e2ee.md): an encrypted book only ever stores ciphertext.
                EncryptedBookGuard::rejectPlaintextWrites($bookId, $items, ['content']);

                $hasPermission = $this->checkBookPermission($request, $bookId);

                Log::info('Targeted upsert permissions check', [
                    'book' => $bookId,
                    'user_has_ownership_permission' => $hasPermission,
                    'items_count' => count($items),
                ]);

                foreach ($items as $item) {

                    if (isset($item['_action']) && $item['_action'] === 'delete') {
                        if ($hasPermission) {
                            // Capture the victim first — re-anchoring needs its node_id + position.
                            $victim = PgNode::where('book', $item['book'])
                                ->where('startLine', $item['startLine'])
                                ->first(['node_id', 'startLine']);
                            PgNode::where('book', $item['book'])->where('startLine', $item['startLine'])->delete();
                            if ($victim?->node_id) {
                                try {
                                    CharDataRecalculator::reanchorForDeletedNodes(
                                        $bookId,
                                        [$victim->node_id => $victim->startLine]
                                    );
                                } catch (\Throwable $e) {
                                    Log::warning('Ghost re-anchor failed (non-fatal)', [
                                        'book' => $bookId, 'error' => $e->getMessage(),
                                    ]);
                                }
                            }
                        }

                        continue;
                    }

                    // Try to find by node_id first (for renumbering support)
                    // If node_id exists, it's the authoritative identifier
                    $existingChunk = null;
                    if (! empty($item['node_id'])) {
                        $existingChunk = PgNode::where('book', $item['book'])
                            ->where('node_id', $item['node_id'])
                            ->first();
                    }

                    // Fall back to startLine lookup (for backwards compatibility)
                    if (! $existingChunk) {
                        $existingChunk = PgNode::where('book', $item['book'])
                            ->where('startLine', $item['startLine'])
                            ->first();
                    }

                    Log::debug('Existing chunk loaded', [
                        'book' => $item['book'],
                        'startLine' => $item['startLine'],
                        'exists' => $existingChunk !== null,
                        'hypercites_raw' => $existingChunk ? $existingChunk->getAttributes()['hypercites'] ?? 'NULL_ATTR' : 'NO_CHUNK',
                        'hypercites_cast' => $existingChunk ? $existingChunk->hypercites : 'NO_CHUNK',
                    ]);

                    // Snapshot the pre-edit content for the annotation recalculation below.
                    if (! empty($item['node_id'])) {
                        $oldContentsByBook[$bookId][$item['node_id']] = $existingChunk?->content;
                    }

                    // --- REVISED LOGIC ---

                    $updateData = [];
                    // For owners, prepare all possible updatable fields.
                    if ($hasPermission) {
                        $updatedContent = NodeHtmlSanitizer::clean($item['content'] ?? null) ?? ($existingChunk ? $existingChunk->content : null);
                        $updateData = [
                            'chunk_id' => $item['chunk_id'] ?? ($existingChunk ? $existingChunk->chunk_id : 0),
                            'node_id' => $item['node_id'] ?? ($existingChunk ? $existingChunk->node_id : null),
                            'content' => $updatedContent,
                            'footnotes' => $item['footnotes'] ?? ($existingChunk ? $existingChunk->footnotes : []),
                            // plainTextFor semantics: non-empty client value → derive from
                            // content → fall back to the existing row's value. A client ''
                            // must not be preserved (it's a hole, not a value). Encrypted
                            // books short-circuit to null BEFORE the existing-row fallback —
                            // resurrecting a stale plaintext on an encrypted book would leak.
                            'plainText' => EncryptedBookGuard::isEncrypted($bookId)
                                ? null
                                : (EncryptedBookGuard::plainTextFor($bookId, $updatedContent, $item['plainText'] ?? null)
                                    ?? ($existingChunk ? $existingChunk->plainText : null)),
                            'type' => $item['type'] ?? ($existingChunk ? $existingChunk->type : null),
                        ];
                    }

                    // 🔄 OLD SYSTEM: Safely merge hyperlights (for ALL users to prevent data loss).
                    // COMMENTED OUT - NEW SYSTEM uses normalized hyperlights table
                    /*
                    $dbHighlights = $existingChunk->hyperlights ?? []; // Eloquent casts this to a PHP array
                    $clientHighlights = $item['hyperlights'] ?? [];

                    // Use highlightID as a key for merging to prevent duplicates and handle updates.
                    $mergedHighlightsMap = array_reduce($dbHighlights, function ($carry, $highlight) {
                        if (!empty($highlight['highlightID'])) {
                            $carry[$highlight['highlightID']] = $highlight;
                        }
                        return $carry;
                    }, []);

                    foreach ($clientHighlights as $clientHighlight) {
                        unset($clientHighlight['is_user_highlight']);
                        if (empty($clientHighlight['highlightID'])) continue;

                        if (isset($clientHighlight['_deleted']) && $clientHighlight['_deleted'] === true) {
                            unset($mergedHighlightsMap[$clientHighlight['highlightID']]);
                        } else {
                            $mergedHighlightsMap[$clientHighlight['highlightID']] = $clientHighlight;
                        }
                    }

                    // The final PHP array of highlights.
                    $finalMergedHighlights = array_values($mergedHighlightsMap);

                    // Assign the PHP arrays directly to the update payload. Eloquent will handle encoding.
                    $updateData['hyperlights'] = $finalMergedHighlights;
                    */

                    // 🔄 NEW SYSTEM: Don't touch hyperlights column - leave existing data intact
                    // 'hyperlights' intentionally not added to $updateData

                    // 🔄 OLD SYSTEM: DEBUG logs and assignment for hypercites
                    // COMMENTED OUT - NEW SYSTEM uses normalized hypercites table
                    /*
                    // DEBUG: Log hypercites update
                    Log::debug('Hypercites update debug', [
                        'startLine' => $item['startLine'],
                        'incoming_hypercites' => $item['hypercites'] ?? 'NOT_SET',
                        'existing_hypercites' => $existingChunk->hypercites ?? 'NOT_SET',
                        'incoming_is_set' => isset($item['hypercites']),
                        'incoming_is_array' => isset($item['hypercites']) ? is_array($item['hypercites']) : false,
                        'incoming_count' => isset($item['hypercites']) && is_array($item['hypercites']) ? count($item['hypercites']) : 'N/A'
                    ]);

                    $updateData['hypercites'] = $item['hypercites'] ?? ($existingChunk->hypercites ?? []);

                    Log::debug('Hypercites final value', [
                        'startLine' => $item['startLine'],
                        'final_hypercites' => $updateData['hypercites'],
                        'final_count' => is_array($updateData['hypercites']) ? count($updateData['hypercites']) : 'NOT_ARRAY'
                    ]);
                    */

                    // 🔄 NEW SYSTEM: Don't touch hypercites column - leave existing data intact
                    // 'hypercites' intentionally not added to $updateData

                    // --- END REVISED LOGIC ---

                    $updateData['updated_at'] = now();

                    Log::debug('About to save/update', [
                        'book' => $item['book'],
                        'startLine' => $item['startLine'],
                        'node_id' => $item['node_id'] ?? 'none',
                        'existing_found_by' => $existingChunk ? 'node_id or startLine' : 'none',
                        'updateData_keys' => array_keys($updateData),
                        // 🔄 NEW SYSTEM: hypercites/hyperlights no longer in $updateData
                        // 'updateData_hypercites' => $updateData['hypercites']
                    ]);

                    // If we found existing chunk (by node_id or startLine), update it
                    // This handles renumbering: node_id stays same, startLine changes
                    if ($existingChunk) {
                        // Update all fields including startLine
                        $existingChunk->fill($updateData);
                        $existingChunk->startLine = $item['startLine']; // Explicitly update startLine
                        $existingChunk->save();
                        $result = $existingChunk;
                    } else {
                        // Create new record - always include required NOT NULL fields
                        try {
                            $result = PgNode::create(array_merge(
                                [
                                    'book' => $item['book'],
                                    'startLine' => $item['startLine'],
                                    'chunk_id' => $item['chunk_id'] ?? 0,  // Required NOT NULL field
                                    'content' => NodeHtmlSanitizer::clean($item['content'] ?? '') ?? '',    // Required NOT NULL field
                                    'node_id' => $item['node_id'] ?? null,
                                ],
                                $updateData
                            ));
                        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                            // Concurrency: a paste fires two overlapping node-sync paths (full-book
                            // upsert + the post-paste flush). Both can reach this create branch for the
                            // same node_id — the SELECT above ran before the other request committed —
                            // and node_chunks_node_id_unique is NOT deferrable, so the second create()
                            // 23505s. The row now exists (same node, same paste); reconcile by updating
                            // it by its stable (book, node_id) identity. Keeps the genuine-update path
                            // above untouched.
                            $result = ! empty($item['node_id'])
                                ? PgNode::where('book', $item['book'])->where('node_id', $item['node_id'])->first()
                                : null;
                            if ($result) {
                                $result->fill($updateData);
                                $result->startLine = $item['startLine'];
                                $result->save();
                            }
                        }
                    }

                    Log::debug('After updateOrCreate', [
                        'book' => $item['book'],
                        'startLine' => $item['startLine'],
                        'saved_hypercites' => $result?->hypercites,
                        'saved_hypercites_count' => is_array($result?->hypercites) ? count($result->hypercites) : 'NOT_ARRAY',
                    ]);
                }

                // Save-time annotation recalculation (mirrors bulkTargetedUpsert
                // Phase 2b): relocate every hyperlight/hypercite range on the saved
                // nodes against the new content; tombstone (-1/-1) deleted text.
                if ($hasPermission) {
                    $savedNodeIds = [];
                    foreach ($items as $item) {
                        if (empty($item['_action']) && ! empty($item['node_id'])) {
                            $savedNodeIds[] = $item['node_id'];
                        }
                    }
                    $this->recalcAnnotationsForNodes($bookId, $savedNodeIds, $oldContentsByBook[$bookId] ?? []);
                }
            }

            // Update preview_nodes for any sub-books that were modified
            foreach (array_keys($itemsByBook) as $processedBookId) {
                if (str_contains($processedBookId, '/')) {
                    try {
                        $this->updateSubBookPreviewNodes($processedBookId);
                    } catch (\Exception $e) {
                        Log::warning('preview_nodes update failed (non-fatal)', [
                            'book' => $processedBookId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            Log::info('Targeted upsert completed successfully');

            return response()->json(['success' => true, 'message' => 'Node chunks updated successfully (targeted)']);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e; // E2EE guard 422 — render via the framework handler
            } catch (\Exception $e) {
            Log::error('Targeted upsert failed', [
                'error' => $e->getMessage(),
                'book' => $data['data'][0]['book'] ?? 'unknown',
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['success' => false, 'message' => 'Failed to sync data (targeted)', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Get highlights that should be hidden from the current user but preserved in the node
     */
    private function getHiddenHighlightsForNode($bookId, $existingHighlights, Request $request)
    {
        if (empty($existingHighlights)) {
            return [];
        }

        $user = Auth::user();
        $anonymousToken = $request->cookie('anon_token');

        $hiddenHighlights = [];

        foreach ($existingHighlights as $highlight) {
            $highlightId = $highlight['highlightID'] ?? null;
            if (! $highlightId) {
                continue;
            }

            // Check if this highlight should be hidden from current user
            $hyperlightRecord = PgHyperlight::where('book', $bookId)
                ->where('hyperlight_id', $highlightId)
                ->first();

            if (! $hyperlightRecord) {
                continue;
            }

            $shouldHide = false;

            // If highlight is marked as hidden
            if ($hyperlightRecord->hidden) {
                // Only show to the creator of the highlight
                if ($user) {
                    $shouldHide = ($hyperlightRecord->creator !== $user->name);
                } else {
                    $shouldHide = ($hyperlightRecord->creator_token !== $anonymousToken);
                }
            }

            if ($shouldHide) {
                $hiddenHighlights[] = $highlight;
            }
        }

        return $hiddenHighlights;
    }

    /**
     * Optimized bulk targeted upsert - replaces per-item loop with batch operations
     * Reduces 300+ queries to 3-5 queries for 150+ nodes
     */
    public function bulkTargetedUpsert(Request $request)
    {
        try {
            $data = $request->all();

            if (! isset($data['data']) || ! is_array($data['data']) || empty($data['data'])) {
                return ApiResponse::error('Invalid data format', 422); // F5/F6 (was 400)
            }

            // Group items by book
            $itemsByBook = [];
            foreach ($data['data'] as $item) {
                $book = $item['book'] ?? null;
                if (! $book) {
                    Log::warning('Skipping item without book ID', ['item' => $item]);

                    continue;
                }
                if (! isset($itemsByBook[$book])) {
                    $itemsByBook[$book] = [];
                }
                $itemsByBook[$book][] = $item;
            }

            Log::info('Bulk targeted upsert processing', [
                'books' => array_keys($itemsByBook),
                'total_items' => count($data['data']),
            ]);

            $totalDeleted = 0;
            $totalUpserted = 0;
            // Books whose writes were refused (caller doesn't own them). Reported so the
            // caller can tell "wrote it" from "skipped it" — the envelope is still
            // success:true (a read-mode heal by a non-owner is not an error worth a retry),
            // but nothing downstream may treat this request as a write to those books.
            $deniedBooks = [];

            foreach ($itemsByBook as $bookId => $items) {
                // E2EE backstop (docs/e2ee.md): an encrypted book only ever stores ciphertext.
                EncryptedBookGuard::rejectPlaintextWrites($bookId, $items, ['content']);

                $hasPermission = $this->checkBookPermission($request, $bookId);

                if (! $hasPermission) {
                    Log::warning("Permission denied for book {$bookId}");
                    $deniedBooks[] = $bookId;

                    continue;
                }

                // Separate deletes from upserts
                $toDelete = [];
                $toUpsert = [];

                foreach ($items as $item) {
                    if (isset($item['_action']) && $item['_action'] === 'delete') {
                        $toDelete[] = $item;
                    } else {
                        $toUpsert[] = $item;
                    }
                }

                // SYNC AUDIT: Snapshot before mutations
                $beforeCount = PgNode::where('book', $bookId)->count();
                Log::channel('sync_audit')->info('SYNC_START', [
                    'book' => $bookId,
                    'existing_nodes' => $beforeCount,
                    'incoming_deletes' => count($toDelete),
                    'incoming_upserts' => count($toUpsert),
                    'delete_startLines' => array_column($toDelete, 'startLine'),
                    'upsert_startLines' => array_column($toUpsert, 'startLine'),
                ]);

                // Phase 1: Batch delete (single query)
                if (! empty($toDelete)) {
                    $deleted = $this->batchDelete($bookId, $toDelete);
                    $totalDeleted += $deleted;
                }

                // Phase 2: Batch upsert
                if (! empty($toUpsert)) {
                    // Capture PRE-EDIT content first — the recalculator extracts each
                    // annotation's text fragment from the OLD text at its recorded range.
                    $upsertNodeIds = array_values(array_filter(array_column($toUpsert, 'node_id')));
                    $oldContents = $this->fetchNodeContents($bookId, $upsertNodeIds);

                    $upserted = $this->batchUpsert($bookId, $toUpsert);
                    $totalUpserted += $upserted;

                    // Phase 2b: Save-time annotation recalculation. The client only
                    // re-measures marks RENDERED in its DOM — every annotation that
                    // isn't rendered (other users', gated, hidden, unloaded chunks)
                    // goes stale on every edit. The server has old + new content, so
                    // it relocates each hyperlight/hypercite range deterministically
                    // (or tombstones it at -1/-1 when the text was deleted).
                    // Best-effort — never fails the sync.
                    $this->recalcAnnotationsForNodes($bookId, $upsertNodeIds, $oldContents);
                }

                // SYNC AUDIT: Snapshot after mutations
                $afterCount = PgNode::where('book', $bookId)->count();
                $delta = $afterCount - $beforeCount;
                Log::channel('sync_audit')->info('SYNC_DONE', [
                    'book' => $bookId,
                    'before' => $beforeCount,
                    'after' => $afterCount,
                    'delta' => $delta,
                    'deleted' => $totalDeleted,
                    'upserted' => $totalUpserted,
                ]);

                if ($delta < -1) {
                    Log::channel('sync_audit')->warning('SYNC_SUSPICIOUS: Net node loss > 1', [
                        'book' => $bookId,
                        'before' => $beforeCount,
                        'after' => $afterCount,
                        'delta' => $delta,
                    ]);
                    // Nothing used to read this tripwire; now it lands in the digest.
                    SecurityEvent::record(SecurityEvent::SYNC_SUSPICIOUS, [
                        'before' => $beforeCount,
                        'after' => $afterCount,
                        'delta' => $delta,
                        'deleted' => $totalDeleted,
                    ], (string) $bookId);
                }

                // Update preview_nodes for sub-books (best-effort, don't fail the request)
                if (str_contains($bookId, '/')) {
                    try {
                        $this->updateSubBookPreviewNodes($bookId);
                    } catch (\Exception $e) {
                        Log::warning('preview_nodes update failed (non-fatal)', [
                            'book' => $bookId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            Log::info('Bulk targeted upsert completed', [
                'deleted' => $totalDeleted,
                'upserted' => $totalUpserted,
            ]);

            // Queue embedding generation for all affected books
            foreach (array_keys($itemsByBook) as $affectedBookId) {
                \App\Jobs\QueueBookEmbeddings::dispatch($affectedBookId);
            }

            return response()->json([
                'success' => true,
                'message' => 'Node chunks updated successfully (bulk)',
                'deleted' => $totalDeleted,
                'upserted' => $totalUpserted,
                'denied_books' => $deniedBooks,
            ]);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e; // E2EE guard 422 — render via the framework handler
            } catch (\Exception $e) {
            Log::error('Bulk targeted upsert failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync data (bulk)',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Current stored content + startLine per data-node-id for a book (default
     * connection — runs inside the caller's transaction, so it sees this
     * request's writes).
     *
     * @param  string[]  $nodeIds
     * @return array<string,array{content:?string,startLine:mixed}>
     */
    private function fetchNodeContents(string $bookId, array $nodeIds): array
    {
        if (empty($nodeIds)) {
            return [];
        }

        $rows = \DB::table('nodes')
            ->where('book', $bookId)
            ->whereIn('node_id', $nodeIds)
            ->get(['node_id', 'content', 'startLine']);

        $out = [];
        foreach ($rows as $row) {
            $out[$row->node_id] = ['content' => $row->content, 'startLine' => $row->startLine];
        }

        return $out;
    }

    /**
     * Post-save annotation recalculation: pair each saved node's pre-edit
     * content with its just-written content (+ current startLine, for the
     * stored-column refresh) and hand the map to CharDataRecalculator.
     * Best-effort — never fails the sync.
     *
     * @param  string[]  $nodeIds
     * @param  array<string,array{content:?string,startLine:mixed}|string|null>  $oldContents
     */
    private function recalcAnnotationsForNodes(string $bookId, array $nodeIds, array $oldContents): void
    {
        if (empty($nodeIds)) {
            return;
        }
        try {
            $newContents = $this->fetchNodeContents($bookId, $nodeIds);
            $contentsByNodeId = [];
            foreach ($nodeIds as $nodeId) {
                if (! array_key_exists($nodeId, $newContents)) {
                    continue; // not actually written (skipped/deleted) — nothing to judge
                }
                $old = $oldContents[$nodeId] ?? null;
                $contentsByNodeId[$nodeId] = [
                    'old' => is_array($old) ? ($old['content'] ?? null) : $old,
                    'new' => $newContents[$nodeId]['content'],
                    'startLine' => $newContents[$nodeId]['startLine'],
                ];
            }
            CharDataRecalculator::recalcForNodes($bookId, $contentsByNodeId);
        } catch (\Throwable $e) {
            Log::warning('Annotation charData recalculation failed (non-fatal)', [
                'book' => $bookId, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Batch delete nodes — by IDENTITY (node_id), not by address (startLine).
     *
     * A startLine is a positional slot that a LATER write can legitimately re-occupy:
     * the paste path's nuclear upsert replaces a whole book, minting new node_ids at
     * the same startLines the old nodes held. A trailing editor sync batch still
     * carrying deletions of the OLD nodes (select-all-delete before the paste) then
     * arrives referencing those startLines — and a positional delete kills the fresh
     * nodes that now live there (prod 2026-11-01: /terms lost 23 of 29 just-pasted
     * nodes, /privacy 18 of 36, while every client batch reported `synced`).
     *
     * So: when a delete item carries node_id, the row at that startLine is deleted
     * only if it IS that node (or the stored node_id is NULL — pre-node_id legacy
     * rows). A stale positional delete thus no-ops instead of deleting whoever lives
     * at that address now; the skip is logged as DELETE_SKIPPED_IDENTITY_MISMATCH.
     * Items without node_id keep the pure-startLine behaviour (old clients).
     */
    private function batchDelete(string $bookId, array $items): int
    {
        if (empty($items)) {
            return 0;
        }

        $withId = [];
        $lineOnly = [];
        foreach ($items as $item) {
            if (! empty($item['node_id'])) {
                $withId[] = $item;
            } else {
                $lineOnly[] = $item;
            }
        }

        $predicate = function ($q) use ($withId, $lineOnly) {
            foreach ($withId as $it) {
                $q->orWhere(function ($qq) use ($it) {
                    $qq->where('startLine', $it['startLine'])
                        ->where(function ($id) use ($it) {
                            $id->where('node_id', $it['node_id'])->orWhereNull('node_id');
                        });
                });
            }
            if (! empty($lineOnly)) {
                $q->orWhereIn('startLine', array_column($lineOnly, 'startLine'));
            }
        };

        // SYNC AUDIT: Log what we're about to delete BEFORE deleting
        $victims = \DB::table('nodes')
            ->where('book', $bookId)
            ->where($predicate)
            ->select('startLine', 'node_id', \DB::raw('LEFT(content, 80) as content_preview'))
            ->get();

        // Rows at a requested startLine that SURVIVE because they are a different
        // node — each one is a stale positional delete this guard just defused.
        $requestedStartLines = array_column($items, 'startLine');
        $deletedKeys = $victims->map(fn ($v) => $v->startLine.'|'.$v->node_id)->flip();
        $skipped = \DB::table('nodes')
            ->where('book', $bookId)
            ->whereIn('startLine', $requestedStartLines)
            ->select('startLine', 'node_id')
            ->get()
            ->filter(fn ($r) => ! isset($deletedKeys[$r->startLine.'|'.$r->node_id]))
            ->values();

        Log::channel('sync_audit')->info('DELETE_NODES', [
            'book' => $bookId,
            'requested_startLines' => $requestedStartLines,
            'found_count' => $victims->count(),
            'victims' => $victims->toArray(),
        ]);
        if ($skipped->isNotEmpty()) {
            SecurityEvent::record(SecurityEvent::SYNC_DELETE_IDENTITY_MISMATCH, [
                'skipped' => $skipped->count(),
                'requested' => count($items),
            ], (string) $bookId);
            Log::channel('sync_audit')->warning('DELETE_SKIPPED_IDENTITY_MISMATCH', [
                'book' => $bookId,
                'skipped' => $skipped->toArray(),
                'requested' => array_map(fn ($it) => [
                    'startLine' => $it['startLine'] ?? null,
                    'node_id' => $it['node_id'] ?? null,
                ], $items),
            ]);
        }

        $deleted = \DB::table('nodes')
            ->where('book', $bookId)
            ->where($predicate)
            ->delete();

        // Re-anchor ghosts whose ghost_anchor_node was among the deleted nodes
        // (walk each to the deleted anchor's surviving predecessor). Best-effort.
        try {
            $deletedNodes = [];
            foreach ($victims as $v) {
                if ($v->node_id) {
                    $deletedNodes[$v->node_id] = $v->startLine;
                }
            }
            CharDataRecalculator::reanchorForDeletedNodes($bookId, $deletedNodes);
        } catch (\Throwable $e) {
            Log::warning('Ghost re-anchor failed (non-fatal)', [
                'book' => $bookId, 'error' => $e->getMessage(),
            ]);
        }

        return $deleted;
    }

    /**
     * Batch upsert nodes - handles dual-lookup (node_id first, then startLine fallback)
     */
    private function batchUpsert(string $bookId, array $items): int
    {
        if (empty($items)) {
            return 0;
        }

        // Separate items with node_id from those without
        $withNodeId = array_values(array_filter($items, fn ($item) => ! empty($item['node_id'])));
        $withoutNodeId = array_values(array_filter($items, fn ($item) => empty($item['node_id'])));

        $count = 0;

        // Phase 1: Upsert records WITH node_id (conflict on book + node_id)
        if (! empty($withNodeId)) {
            $count += $this->batchUpsertByNodeId($bookId, $withNodeId);
        }

        // Phase 2: Upsert records WITHOUT node_id (conflict on book + startLine)
        if (! empty($withoutNodeId)) {
            $count += $this->batchUpsertByStartLine($bookId, $withoutNodeId);
        }

        return $count;
    }

    /**
     * Upsert records using node_id as the conflict target
     * Uses raw SQL for true PostgreSQL UPSERT
     */
    private function batchUpsertByNodeId(string $bookId, array $items): int
    {
        if (empty($items)) {
            return 0;
        }

        // Deduplicate by node_id — keep last occurrence so latest client state wins.
        // Duplicate node_ids in a single INSERT cause "ON CONFLICT DO UPDATE cannot affect row a second time".
        $deduped = [];
        foreach ($items as $item) {
            if (isset($item['node_id']) && $item['node_id'] !== null) {
                $deduped[$item['node_id']] = $item;
            } else {
                $deduped[] = $item;
            }
        }
        $items = array_values($deduped);

        // Pre-clear conflicting startLines (different node_ids claiming same startLine)
        // This handles undo scenarios where restored nodes need their original startLines back
        $startLines = [];
        $nodeIds = [];
        foreach ($items as $item) {
            if (isset($item['startLine']) && $item['startLine'] !== null) {
                $startLines[] = $item['startLine'];
            }
            if (isset($item['node_id']) && $item['node_id'] !== null) {
                $nodeIds[] = $item['node_id'];
            }
        }

        // Pre-clear orphaned rows (different node_ids claiming same startLine)
        // This handles edge cases like undo scenarios where restored nodes need their original startLines
        // Note: The (book, startLine) unique constraint is DEFERRABLE INITIALLY DEFERRED,
        // so bulk updates can temporarily have duplicates - uniqueness is checked at commit.
        if (! empty($startLines) && ! empty($nodeIds)) {
            // SYNC AUDIT: Query what will be pre-cleared BEFORE deleting
            $preClearVictims = \DB::table('nodes')
                ->where('book', $bookId)
                ->whereIn('startLine', $startLines)
                ->where(function ($q) use ($nodeIds) {
                    $q->whereNull('node_id')
                        ->orWhereNotIn('node_id', $nodeIds);
                })
                ->select('startLine', 'node_id', \DB::raw('LEFT(content, 80) as content_preview'))
                ->get();

            if ($preClearVictims->isNotEmpty()) {
                Log::channel('sync_audit')->warning('PRE_CLEAR_DELETE', [
                    'book' => $bookId,
                    'reason' => 'Conflicting startLines owned by different node_ids',
                    'victims' => $preClearVictims->toArray(),
                    'incoming_node_ids' => $nodeIds,
                ]);
            }

            $startLinePlaceholders = implode(',', array_fill(0, count($startLines), '?'));
            $nodeIdPlaceholders = implode(',', array_fill(0, count($nodeIds), '?'));

            $deleteSql = "
                DELETE FROM nodes
                WHERE book = ?
                AND \"startLine\" IN ($startLinePlaceholders)
                AND (node_id IS NULL OR node_id NOT IN ($nodeIdPlaceholders))
            ";

            $deleteBindings = array_merge([$bookId], $startLines, $nodeIds);
            $deleted = \DB::delete($deleteSql, $deleteBindings);

            if ($deleted > 0) {
                Log::channel('sync_audit')->info('PRE_CLEAR_RESULT', [
                    'book' => $bookId,
                    'deleted_count' => $deleted,
                ]);
            }
        }

        $now = now()->format('Y-m-d H:i:s');
        $values = [];
        $bindings = [];

        foreach ($items as $item) {
            $content = NodeHtmlSanitizer::clean($item['content'] ?? null);
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $bindings[] = $bookId;
            $bindings[] = $item['node_id'];
            $bindings[] = $item['startLine'] ?? null;
            $bindings[] = $item['chunk_id'] ?? 0;
            $bindings[] = $content;
            $bindings[] = json_encode($item['footnotes'] ?? []);
            // Client never sends plainText — derive it from content (mirrors upsert()),
            // else re-syncs through this path would null it and starve embeddings.
            // (E2EE: NULL for encrypted books — see EncryptedBookGuard.)
            $bindings[] = EncryptedBookGuard::plainTextFor($bookId, $content, $item['plainText'] ?? null);
            $bindings[] = $item['type'] ?? null;
            $bindings[] = $now;
            $bindings[] = $now;
        }

        $sql = '
            INSERT INTO nodes (book, node_id, "startLine", chunk_id, content, footnotes, "plainText", type, created_at, updated_at)
            VALUES '.implode(', ', $values).'
            ON CONFLICT (book, node_id) WHERE node_id IS NOT NULL
            DO UPDATE SET
                "startLine" = EXCLUDED."startLine",
                chunk_id = EXCLUDED.chunk_id,
                content = EXCLUDED.content,
                footnotes = EXCLUDED.footnotes,
                "plainText" = EXCLUDED."plainText",
                type = EXCLUDED.type,
                updated_at = EXCLUDED.updated_at,
                -- content changed => the existing vector describes the OLD text.
                -- NULL it so the QueueBookEmbeddings dispatch on this request
                -- re-embeds (it only fills NULLs — without this, edited nodes
                -- kept their pre-edit vectors forever).
                embedding = CASE WHEN nodes.content IS DISTINCT FROM EXCLUDED.content
                                 THEN NULL ELSE nodes.embedding END
        ';

        \DB::statement($sql, $bindings);

        Log::debug('Batch upserted '.count($items).' nodes by node_id', ['book' => $bookId]);

        return count($items);
    }

    /**
     * Upsert records WITHOUT node_id, keyed by startLine — a LEGACY-ONLY fallback.
     *
     * Nothing modern sends an id-less node (every editor/paste node mints a
     * data-node-id); this path serves re-syncs of pre-node_id rows (~69 old books,
     * ~5.4k rows as of 2026-11). It cannot use `ON CONFLICT (book, "startLine")`:
     * that unique constraint is DEFERRABLE (bulk reorders need commit-time checking),
     * and Postgres refuses deferrable constraints as ON CONFLICT arbiters — the old
     * single-statement version threw SQLSTATE 55000 and 500'd the WHOLE sync batch
     * whenever an id-less item appeared. Plain update-then-insert instead; traffic is
     * near-zero (one prod hit in 7 months), so per-row statements are fine.
     */
    private function batchUpsertByStartLine(string $bookId, array $items): int
    {
        if (empty($items)) {
            return 0;
        }

        $now = now()->format('Y-m-d H:i:s');
        $count = 0;

        foreach ($items as $item) {
            $startLine = $item['startLine'] ?? null;
            if ($startLine === null) {
                continue; // no identity AND no address — nothing to key on
            }

            $content = NodeHtmlSanitizer::clean($item['content'] ?? null);
            $footnotes = json_encode($item['footnotes'] ?? []);
            // Client never sends plainText — derive it from content (mirrors upsert()),
            // else re-syncs through this path would null it and starve embeddings.
            // (E2EE: NULL for encrypted books — see EncryptedBookGuard.)
            $plainText = EncryptedBookGuard::plainTextFor($bookId, $content, $item['plainText'] ?? null);
            $type = $item['type'] ?? null;

            // All SET expressions see the OLD row, so the embedding CASE compares
            // against pre-update content: content changed => the existing vector
            // describes the OLD text — NULL it so QueueBookEmbeddings re-embeds.
            $updated = \DB::update('
                UPDATE nodes SET
                    chunk_id = ?,
                    content = ?,
                    footnotes = ?,
                    "plainText" = ?,
                    type = ?,
                    updated_at = ?,
                    embedding = CASE WHEN content IS DISTINCT FROM ? THEN NULL ELSE embedding END
                WHERE book = ? AND "startLine" = ?
            ', [
                $item['chunk_id'] ?? 0, $content, $footnotes, $plainText, $type, $now,
                $content, $bookId, $startLine,
            ]);

            if ($updated === 0) {
                \DB::insert('
                    INSERT INTO nodes (book, node_id, "startLine", chunk_id, content, footnotes, "plainText", type, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ', [
                    $bookId, null, $startLine, $item['chunk_id'] ?? 0,
                    $content, $footnotes, $plainText, $type, $now, $now,
                ]);
            }

            $count++;
        }

        Log::debug('Batch upserted '.$count.' nodes by startLine (legacy id-less path)', ['book' => $bookId]);

        return $count;
    }
}
