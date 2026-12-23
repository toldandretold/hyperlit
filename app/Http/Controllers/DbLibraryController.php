<?php

/*

when you call:

bulkCreate() or upsert() → automatically triggers stats update → automatically triggers homepage update
updateBookStats($book) → automatically triggers homepage update after book stats
updateAllLibraryStats() → manually triggers the full chain

*/

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Models\AnonymousSession;
use App\Models\PgHyperlight;
use App\Models\PgLibrary;
use App\Services\BookDeletionService;
use App\Services\Connections\ConnectionCountQuery;
use App\Services\Security\NodeHtmlSanitizer;
use App\Services\ShelfCacheInvalidator;
use App\Services\Licensing\LicenseDiscovery;
use App\Support\Licenses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class DbLibraryController extends Controller
{
    public function test(Request $request)
    {
        $creatorInfo = $this->getCreatorInfo($request);

        return response()->json([
            'success' => true,
            'message' => 'DbLibraryController is working!',
            'timestamp' => now(),
            'auth_info' => [
                'authenticated_user' => Auth::user() ? Auth::user()->name : null,
                'creator_info' => $creatorInfo,
                'cookies' => $request->cookies->all(),
                'headers' => [
                    'origin' => $request->header('Origin'),
                    'user_agent' => $request->header('User-Agent'),
                ],
            ],
        ]);
    }

    /**
     * Delete a book and all associated records. Only the owner (creator) may delete.
     * Uses BookDeletionService for proper cleanup including:
     * - De-linking hypercites in other books
     * - Preserving other users' highlights (orphaned)
     * - Soft-deleting library record if orphaned highlights exist
     */
    public function destroy(Request $request, string $book)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $record = DB::table('library')->where('book', $book)->first();
        if (! $record) {
            return response()->json(['success' => false, 'message' => 'Book not found'], 404);
        }

        if ($record->creator !== $user->name) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        try {
            // Remove from all shelves and invalidate their caches
            $invalidator = new ShelfCacheInvalidator;
            $invalidator->removeBookFromAllShelves($book);
            $invalidator->flushUserHomeShelves($record->creator);

            $service = (new BookDeletionService)->useConnection(DB::connection('pgsql_admin'));
            $stats = $service->deleteBook($book);

            return response()->json([
                'success' => true,
                'stats' => $stats,
            ]);
        } catch (\Exception $e) {
            Log::error('Delete book failed', ['book' => $book, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Delete failed'], 500);
        }
    }

    private function isValidAnonymousToken($token)
    {
        if (! $token) {
            Log::info('No token provided for validation');

            return false;
        }

        // Anonymous sessions valid for 90 days (reduced from 365 for security)
        $session = AnonymousSession::where('token', $token)
            ->where('created_at', '>', now()->subDays(90))
            ->first();

        $isValid = $session !== null;

        Log::info('Token validation result', [
            'token_length' => strlen($token),
            'session_found' => $isValid,
            'session_created_at' => $session ? $session->created_at : null,
        ]);

        return $isValid;
    }

    /**
     * Get creator info based on auth state
     */
    public function getCreatorInfo(Request $request)
    {
        $user = Auth::user();

        if ($user) {
            // Authenticated user - creator_token is null (RLS uses JOIN to users table)
            // This prevents user_token from being stored in content tables where it could be exposed
            Log::info('Using authenticated user', ['user' => $user->name]);

            return [
                'creator' => $user->name,
                'creator_token' => null,
                'valid' => true,
            ];
        } else {
            // Anonymous user - validate server token
            $anonToken = $request->cookie('anon_token');

            Log::info('Checking anonymous session', [
                'cookie_present' => $anonToken ? 'yes' : 'no',
                'cookie_length' => $anonToken ? strlen($anonToken) : 0,
                'all_cookies' => array_keys($request->cookies->all()),
            ]);

            if (! $anonToken || ! $this->isValidAnonymousToken($anonToken)) {
                Log::warning('Anonymous session validation failed', [
                    'token_present' => $anonToken ? 'yes' : 'no',
                    'validation_passed' => $anonToken ? $this->isValidAnonymousToken($anonToken) : false,
                ]);

                return [
                    'creator' => null,
                    'creator_token' => null,
                    'valid' => false,
                ];
            }

            // Update last used time for the anonymous session
            AnonymousSession::where('token', $anonToken)
                ->update(['last_used_at' => now()]);

            Log::info('Anonymous session validated successfully');

            return [
                'creator' => null,
                'creator_token' => $anonToken,
                'valid' => true,
            ];
        }
    }

    /**
     * May the current actor make a book PUBLIC (visibility=public / listed=true)?
     *
     * The rule (config/publishing.php):
     *   - Anonymous (no logged-in user) → never. If a logged-in user must verify
     *     an email to publish, a visitor with no identity at all cannot.
     *   - Logged in, account created BEFORE the cutoff → allowed (grandfathered:
     *     verification was never enforced historically, so pre-cutoff users are
     *     not stranded mid-session).
     *   - Logged in, created AT/AFTER the cutoff → allowed only with a verified
     *     email.
     *
     * Returns ['allowed' => bool, 'reason' => 'anonymous'|'unverified_email'|null].
     * The reason is surfaced to the client so the publish control can route to
     * the right prompt; it is NOT an error — see the CLAMP note at the call site.
     *
     * @param  array{creator:?string, creator_token:?string, valid:bool}  $creatorInfo
     * @return array{allowed:bool, reason:?string}
     */
    private function publishPermission(array $creatorInfo): array
    {
        // The rule lives in PublishGate so TranslateBookJob (a queue worker
        // with no Auth context) applies the SAME gate when minting a public
        // translation copy. Anonymous: creator is null (an anon write carries
        // a creator_token, not a name) — Auth::user() is null, gate refuses.
        return \App\Services\Publishing\PublishGate::check(Auth::user());
    }

    // In app/Http/Controllers/DbLibraryController.php

    /**
     * SAVE path for the `library` store — owner edits to an existing book's metadata.
     *
     * The client sends `data` as a TS `LibraryRecord` (resources/js/indexedDB/types.ts). The owner-only
     * `$updateData` written below is the accepted write shape:
     *   array{ title:?string, author:?string, type:?string, timestamp:?int, bibtex:?string, url:?string,
     *     year:?string, journal:?string, pages:?string, publisher:?string, school:?string, note:?string,
     *     volume:?string, issue:?string, booktitle:?string, chapter:?string, editor:?string, license:?string,
     *     custom_license_text:?string, visibility:string, listed:bool, annotations_updated_at:int,
     *     gate_defaults:?array, raw_json:string }
     *
     * `creator`/`creator_token` are set once on create (bulkCreate), never here. Non-owners may only bump
     * `annotations_updated_at`. (getLibrary returns the same bibliographic columns this accepts — the
     * load/write round-trip is symmetric.)
     */
    public function upsert(Request $request)
    {
        // F5/F6/F7: validate inline (NOT a Form Request — also called by
        // UnifiedSyncController with a plain Request). A missing data.book now returns
        // the standard 422 envelope instead of a bare 400. The other returns below
        // already follow the {success, message, library} standard.
        $validator = Validator::make($request->all(), ['data.book' => 'required']);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors());
        }

        // The transaction is still a great idea to ensure the update is atomic.
        return DB::transaction(function () use ($request) {
            try {
                $data = $this->sanitizeMetadata((array) $request->input('data'));
                $bookId = $data['book']; // validated as required above

                // E2EE backstop (docs/e2ee.md): encrypted books only ever store
                // ciphertext metadata (the PgLibrary saving hook separately pins
                // visibility/listed/slug while encrypted).
                \App\Services\E2ee\EncryptedBookGuard::rejectPlaintextWrites(
                    $bookId,
                    $data,
                    ['title', 'author', 'note', 'abstract', 'bibtex'],
                );

                $libraryRecord = PgLibrary::where('book', $bookId)->firstOrFail();

                $currentUserInfo = $this->getCreatorInfo($request);
                if (! $currentUserInfo['valid']) {
                    return response()->json(['success' => false, 'message' => 'Invalid session'], 401);
                }

                $isOwner = ($libraryRecord->creator && $libraryRecord->creator === $currentUserInfo['creator']) ||
                           ($libraryRecord->creator_token && $libraryRecord->creator_token === $currentUserInfo['creator_token']);

                // Set by the publish gate below when a transition-to-public is
                // clamped; echoed in the success response so the client can prompt.
                $publishDeniedReason = null;

                // This logic remains exactly the same.
                if ($isOwner) {
                    // Truncate title to approximately 15 words
                    $title = $data['title'] ?? $libraryRecord->title;
                    $words = explode(' ', $title);
                    if (count($words) > 15) {
                        $title = implode(' ', array_slice($words, 0, 15)).'...';
                    }

                    // Preserve newer timestamps - never downgrade
                    $newTimestamp = $data['timestamp'] ?? $libraryRecord->timestamp;
                    $visibility = $data['visibility'] ?? $libraryRecord->visibility;
                    // A write whose timestamp is OLDER than the stored one is stale — a
                    // later sync racing a fresher edit (e.g. the client's queued
                    // library sync landing after a source-panel title change). It must
                    // be a no-op on ALL bibliographic metadata, not just the title:
                    // preserving `title` while letting a stale `bibtex`/`author`/… clobber
                    // desyncs the card, which renders bibtex in preference to the columns
                    // (the "renamed book still shows the old title" bug). $isStale drives
                    // the whole-record preservation below.
                    $isStale = $libraryRecord->timestamp && $newTimestamp && $libraryRecord->timestamp > $newTimestamp;
                    if ($isStale) {
                        $newTimestamp = $libraryRecord->timestamp;
                        $title = $libraryRecord->title;
                        $visibility = $libraryRecord->visibility;
                        Log::info('Preserving existing newer timestamp in upsert', [
                            'book' => $bookId,
                            'existing_timestamp' => $libraryRecord->timestamp,
                            'client_timestamp' => $data['timestamp'],
                        ]);

                    }

                    $updateData = [
                        'title' => $title,
                        'author' => $data['author'] ?? $libraryRecord->author,
                        'type' => $data['type'] ?? $libraryRecord->type,
                        'timestamp' => $newTimestamp,
                        'bibtex' => $data['bibtex'] ?? $libraryRecord->bibtex,
                        'url' => $data['url'] ?? $libraryRecord->url,
                        'year' => $data['year'] ?? $libraryRecord->year,
                        'journal' => $data['journal'] ?? $libraryRecord->journal,
                        'pages' => $data['pages'] ?? $libraryRecord->pages,
                        'publisher' => $data['publisher'] ?? $libraryRecord->publisher,
                        'school' => $data['school'] ?? $libraryRecord->school,
                        'note' => $data['note'] ?? $libraryRecord->note,
                        'volume' => $data['volume'] ?? $libraryRecord->volume,
                        'issue' => $data['issue'] ?? $libraryRecord->issue,
                        'booktitle' => $data['booktitle'] ?? $libraryRecord->booktitle,
                        'chapter' => $data['chapter'] ?? $libraryRecord->chapter,
                        'editor' => $data['editor'] ?? $libraryRecord->editor,
                        ...$this->resolveLicenseUpdate($data, $libraryRecord, $currentUserInfo),
                        'visibility' => $visibility,
                        'listed' => $data['listed'] ?? $libraryRecord->listed,
                        'annotations_updated_at' => max($data['annotations_updated_at'] ?? 0, $libraryRecord->annotations_updated_at ?? 0),
                        'gate_defaults' => array_key_exists('gate_defaults', $data)
                            ? $data['gate_defaults']
                            : $libraryRecord->gate_defaults,
                        // MERGED over what is stored, like every column above
                        // (`$data['x'] ?? stored`): a PARTIAL payload — a
                        // visibility-only flip from the shelf bulk publish, a
                        // card menu or MCP — used to REPLACE raw_json with the
                        // three keys it sent, wiping `type`, `translation_model`
                        // and everything else read back out of it.
                        'raw_json' => json_encode(array_merge(
                            is_array($libraryRecord->raw_json) ? $libraryRecord->raw_json : [],
                            $this->cleanItemForStorage($data),
                        )),
                    ];

                    if ($isStale) {
                        // Stale write: preserve EVERY bibliographic field from the stored
                        // record so a late sync can't partially clobber citation metadata
                        // (the card reads bibtex, so a stale bibtex silently reverts a
                        // fresher title/author edit). annotations_updated_at still advances
                        // via max() below — a stale write may legitimately carry a newer
                        // annotation clock even when its citation metadata is behind.
                        foreach ([
                            'title', 'author', 'type', 'bibtex', 'url', 'year', 'journal',
                            'pages', 'publisher', 'school', 'note', 'volume', 'issue',
                            'booktitle', 'chapter', 'editor', 'license', 'custom_license_text',
                            'license_url', 'license_book', 'license_book_at', 'license_source',
                            'visibility', 'listed', 'gate_defaults',
                        ] as $f) {
                            $updateData[$f] = $libraryRecord->$f;
                        }
                    } elseif (! isset($data['bibtex']) && ! empty($libraryRecord->bibtex)) {
                        // Cards render the BIBTEX in preference to these columns, so a
                        // partial upsert that changes citation fields without sending a
                        // bibtex must write the same values into the stored entry —
                        // otherwise the card shows the pre-edit title/author forever.
                        $bibtexPatch = array_filter([
                            'title' => isset($data['title']) ? $title : null,
                            'author' => $data['author'] ?? null,
                            'year' => $data['year'] ?? null,
                            'journal' => $data['journal'] ?? null,
                            'publisher' => $data['publisher'] ?? null,
                            'pages' => $data['pages'] ?? null,
                            'volume' => $data['volume'] ?? null,
                            'number' => $data['issue'] ?? null,
                            'editor' => $data['editor'] ?? null,
                            'booktitle' => $data['booktitle'] ?? null,
                            'school' => $data['school'] ?? null,
                        ], fn ($v) => $v !== null);
                        if ($bibtexPatch !== []) {
                            $updateData['bibtex'] = app(\App\Services\LibraryCardGenerator::class)
                                ->patchBibtexFields($libraryRecord->bibtex, $bibtexPatch);
                        }
                    }

                    // PUBLISH GATE (config/publishing.php). Making a book public —
                    // visibility→public OR listed→true — requires a verified email
                    // for post-cutoff accounts, and is never allowed for anon.
                    //
                    // CLAMP, do not 422. This endpoint carries a bulk library sync
                    // (UnifiedSyncController), and hard-failing the whole payload over
                    // one disallowed field is the save-queue-wedge failure class
                    // (CLAUDE.md: "Flushing before a wipe reports, it doesn't assume").
                    // We force the two fields back to their stored values and tell the
                    // client why; every other field in the sync still lands.
                    //
                    // Only a TRANSITION is gated: a routine re-sync of an
                    // already-public book (grandfathered or otherwise) sends
                    // visibility=public again and must pass untouched.
                    $transitionToPublic =
                        ($updateData['visibility'] === 'public' && $libraryRecord->visibility !== 'public')
                        || (! empty($updateData['listed']) && ! $libraryRecord->listed);

                    if ($transitionToPublic) {
                        $perm = $this->publishPermission($currentUserInfo);
                        if (! $perm['allowed']) {
                            $updateData['visibility'] = $libraryRecord->visibility;
                            $updateData['listed'] = $libraryRecord->listed;
                            $publishDeniedReason = $perm['reason'];
                            Log::warning('Publish denied — clamped to stored visibility/listed', [
                                'book' => $bookId,
                                'reason' => $perm['reason'],
                                'creator' => $currentUserInfo['creator'] ?? 'anon',
                            ]);
                            \App\Services\Security\SecurityEvent::record(
                                \App\Services\Security\SecurityEvent::PUBLISH_CLAMPED,
                                ['reason' => $perm['reason'], 'at' => 'update'],
                                (string) $bookId,
                            );
                        }
                    }
                } else {
                    // Non-owners can only update annotations_updated_at (for their highlights/hypercites)
                    // Must use SECURITY DEFINER function to bypass RLS policy
                    if (isset($data['annotations_updated_at'])) {
                        $newAnnotationsTs = max($data['annotations_updated_at'] ?? 0, $libraryRecord->annotations_updated_at ?? 0);

                        // Use the SECURITY DEFINER function which bypasses RLS for public books
                        $result = DB::selectOne('SELECT update_annotations_timestamp(?, ?) as success', [$bookId, $newAnnotationsTs]);

                        Log::info('Non-owner updated annotations_updated_at via SECURITY DEFINER', [
                            'book' => $bookId,
                            'new_timestamp' => $newAnnotationsTs,
                            'function_result' => $result->success ?? false,
                            'by' => $currentUserInfo['creator'] ?? $currentUserInfo['creator_token'] ?? 'unknown',
                        ]);

                        return response()->json([
                            'success' => true,
                            'message' => 'Annotations timestamp updated',
                            'library' => $libraryRecord->refresh(),
                        ]);
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'No changes applied - only book owners can update library metadata',
                        'library' => $libraryRecord,
                    ]);
                }

                // Capture old visibility before applying update
                $oldVisibility = $libraryRecord->visibility;

                // Apply the update (this is fast)
                $libraryRecord->update($updateData);

                if ($isOwner && $libraryRecord->creator) {
                    $newVisibility = $libraryRecord->visibility;
                    // Home-book card + shelf-cache updates write `library`/`nodes`
                    // for the OWNER's home books and the `shelf_*` renders via
                    // pgsql_admin. Those are a SEPARATE connection from this open
                    // DEFAULT transaction (and, via UnifiedSyncController::sync, an
                    // even-outer one) — running them inline is the cross-connection
                    // deadlock pattern that took the site down (see
                    // ConnectionRefresher / updateBookStats). They are fire-and-forget
                    // (no return value is used here), so defer to afterCommit: it
                    // runs once the OUTERMOST transaction has committed and released
                    // its locks, and immediately when there is no open transaction.
                    $creator = $libraryRecord->creator;
                    $bookForShelf = $libraryRecord->book;
                    $visChanged = $oldVisibility !== $newVisibility;
                    DB::afterCommit(function () use ($creator, $libraryRecord, $oldVisibility, $newVisibility, $visChanged, $bookForShelf) {
                        if ($visChanged) {
                            // Visibility changed — move the card between home books in
                            // place (O(1) instead of regenerating both home books).
                            app(UserHomeServerController::class)
                                ->moveBookBetweenHomeBooks($creator, $libraryRecord, $oldVisibility, $newVisibility);
                        } else {
                            app(UserHomeServerController::class)->updateBookOnUserPage($creator, $libraryRecord);
                        }
                        // Shelves cache rendered cards from `library`, so a metadata
                        // edit (title/author/visibility) would otherwise show stale
                        // data on any shelf containing this book. Flush those shelves
                        // so they rebuild with fresh data on next view.
                        (new ShelfCacheInvalidator)->flushShelvesContaining($bookForShelf);

                        // Hypercite pairing notifications are CITING-book-visibility
                        // aware: a cite pasted from a private book is suppressed (its
                        // ref would leak the private book). On the private↔public
                        // transition of a MAIN book, fan out over every hypercite
                        // citing INTO this book — publish notifies the cited owners,
                        // hide retracts. Gated to the real transition on a main book
                        // so a title edit never triggers the scan. NotificationWriter
                        // defers again internally (harmless — afterCommit runs inline
                        // once the outer tx has committed).
                        if ($visChanged && ! str_contains($bookForShelf, '/')) {
                            // $visChanged ⇒ old != new, so these arms are exclusive.
                            if ($newVisibility === 'public') {
                                // became visible (from private OR encrypted)
                                \App\Services\Notifications\NotificationWriter::citingBookPublished($bookForShelf, $creator);
                            } elseif ($oldVisibility === 'public') {
                                // was visible, now hidden (private OR encrypted)
                                \App\Services\Notifications\NotificationWriter::citingBookHidden($bookForShelf);
                            }
                        }

                        // The owner's "might not be OK to publish" shelf follows their books: made
                        // private or relicensed → off the shelf now, not at the next daily sweep.
                        // Only when they have one (cheap probe), and never fatal to the save.
                        if (! str_contains($bookForShelf, '/') && \App\Services\Shelves\LicenceReviewShelf::shelfFor($creator)) {
                            try {
                                \App\Services\Shelves\LicenceReviewShelf::reconcile($creator);
                            } catch (\Throwable $e) {
                                Log::warning('licence review shelf reconcile failed', ['book' => $bookForShelf, 'err' => $e->getMessage()]);
                            }
                        }

                        // An author's /a/ page holds their PUBLIC books: published → on it now,
                        // made private → off it now (AuthorShelf is the shelf's only writer).
                        if ($visChanged && ! str_contains($bookForShelf, '/') && \App\Services\Shelves\AuthorShelf::concerns($bookForShelf)) {
                            try {
                                \App\Services\Shelves\AuthorShelf::syncBook($bookForShelf);
                            } catch (\Throwable $e) {
                                Log::warning('author shelf sync failed', ['book' => $bookForShelf, 'err' => $e->getMessage()]);
                            }
                        }
                    });
                }

                Log::info('Library record updated successfully', [
                    'book' => $bookId,
                    'is_owner' => $isOwner,
                    'creator_info' => $currentUserInfo,
                    'raw_request_data' => $data,
                    'auth_user' => Auth::user() ? ['id' => Auth::user()->id, 'name' => Auth::user()->name] : null,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Library record updated successfully.',
                    'library' => $libraryRecord->refresh(),
                    // Non-null when a publish was clamped: 'anonymous' | 'unverified_email'.
                    // The write still succeeded for every other field.
                    'publish_denied' => $publishDeniedReason,
                ]);

            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                return response()->json(['success' => false, 'message' => 'Book not found'], 404);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                throw $e; // E2EE guard 422 — render via the framework handler
            } catch (\Exception $e) {
                Log::error('Upsert failed: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

                return response()->json(['success' => false, 'message' => 'Failed to sync data', 'error' => $e->getMessage()], 500);
            }
        });
    }

    // In app/Http/Controllers/DbLibraryController.php
    /**
     * CREATE path for the `library` store — first insert of a book's metadata.
     *
     * The client sends `data` as a TS `LibraryRecord`. The inserted `$record` shape:
     *   array{ book:?string, title:?string, author:?string, creator:?string, creator_token:?string,
     *     type:?string, timestamp:?int, bibtex:?string, year:?string, publisher:?string, journal:?string,
     *     pages:?string, url:?string, note:?string, school:?string, volume:?string, issue:?string,
     *     booktitle:?string, chapter:?string, editor:?string, fileName:?string, fileType:?string,
     *     visibility:string, license:string, custom_license_text:?string, annotations_updated_at:int,
     *     gate_defaults:?array, recent:?int, total_highlights:int,
     *     raw_json:string, created_at:mixed, updated_at:mixed }
     *
     * NOTE: `creator`/`creator_token` are server-determined here (getCreatorInfo), not taken from the
     * client. license/custom_license_text/gate_defaults/annotations_updated_at are written symmetrically
     * with upsert — honoured if the client sends them, else DB defaults.
     */
    public function bulkCreate(Request $request)
    {
        // Use database transaction to ensure atomicity
        return DB::transaction(function () use ($request) {
            try {
                $data = $request->all();

                // Get creator info based on auth state
                $creatorInfo = $this->getCreatorInfo($request);
                if (! $creatorInfo['valid']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid session',
                    ], 401);
                }

                if (isset($data['data']) && (is_object($data['data']) || is_array($data['data']))) {

                    $item = $this->sanitizeMetadata((array) $data['data']);

                    // Reserved book id backstop. The create form catches this live
                    // via /api/validate-book-id, but a direct POST bypasses it — a
                    // book id'd `admin` would own the /admin page. Refuse it; a book
                    // that was never allowed to exist has nothing to keep syncing,
                    // so a hard 422 here is safe (no save-queue-wedge risk).
                    if ($this->isReservedIdentifier($item['book'] ?? null)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'This book id is reserved and cannot be used',
                        ], 422);
                    }

                    // Truncate title to approximately 15 words
                    $title = $item['title'] ?? null;
                    if ($title) {
                        $words = explode(' ', $title);
                        if (count($words) > 15) {
                            $title = implode(' ', array_slice($words, 0, 15)).'...';
                        }

                    }

                    $record = [
                        'book' => $item['book'] ?? null,
                        'title' => $title,
                        'author' => $item['author'] ?? null,
                        'creator' => $creatorInfo['creator'], // Use server-determined creator
                        'creator_token' => $creatorInfo['creator_token'], // Use server-determined token
                        'type' => $item['type'] ?? null,
                        'timestamp' => $item['timestamp'] ?? null,
                        'bibtex' => $item['bibtex'] ?? null,
                        'year' => $item['year'] ?? null,
                        'publisher' => $item['publisher'] ?? null,
                        'journal' => $item['journal'] ?? null,
                        'pages' => $item['pages'] ?? null,
                        'url' => $item['url'] ?? null,
                        'note' => $item['note'] ?? null,
                        'school' => $item['school'] ?? null,
                        'volume' => $item['volume'] ?? null,
                        'issue' => $item['issue'] ?? null,
                        'booktitle' => $item['booktitle'] ?? null,
                        'chapter' => $item['chapter'] ?? null,
                        'editor' => $item['editor'] ?? null,
                        'fileName' => $item['fileName'] ?? null,
                        'fileType' => $item['fileType'] ?? null,
                        'visibility' => $item['visibility'] ?? 'private', // Default to private
                        // Symmetric with upsert: honour these if the client sends them at create time
                        // (e.g. an import with a known license / gate defaults), else fall back to DB defaults.
                        ...$this->licenseForCreate($item),
                        'annotations_updated_at' => $item['annotations_updated_at'] ?? 0,
                        'gate_defaults' => array_key_exists('gate_defaults', $item) ? $item['gate_defaults'] : null,
                        'recent' => $item['recent'] ?? null,
                        'total_highlights' => $item['total_highlights'] ?? 0,
                        // No client-supplied view count: total_views is derived
                        // server-side by ReadStatsCounter from book_reads (one row
                        // per reader per day). Accepting it from the payload let a
                        // client seed its own count — and because this is an
                        // updateOrCreate, writing ANY value here (even 0) would
                        // clobber the recomputed count on every library sync, so
                        // the key is omitted entirely (NULL = never computed).
                        // No client-supplied connection count: hypercite_connections /
                        // reference_connections are derived server-side by
                        // ConnectionCountQuery. Accepting them from the payload would
                        // let a client seed its own ranking.
                        // E2EE (docs/e2ee.md): a book can be born encrypted — the client
                        // sends the flag + its vault-wrapped DEK; the PgLibrary saving
                        // hook then pins private/unlisted/slug-less.
                        'encrypted' => (bool) ($item['encrypted'] ?? false),
                        'wrapped_dek' => $item['wrapped_dek'] ?? null,
                        'raw_json' => json_encode($this->cleanItemForStorage($item)),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    // PUBLISH GATE (config/publishing.php): a book cannot be BORN
                    // public unless its creator may publish. Anon and post-cutoff
                    // unverified accounts are clamped to private — same clamp-don't-
                    // reject rationale as the upsert path. (listed is not set at
                    // create, so visibility is the only publish vector here.)
                    if (($record['visibility'] ?? 'private') === 'public') {
                        $perm = $this->publishPermission($creatorInfo);
                        if (! $perm['allowed']) {
                            $record['visibility'] = 'private';
                            Log::warning('Publish-at-create denied — clamped to private', [
                                'book' => $record['book'],
                                'reason' => $perm['reason'],
                                'creator' => $creatorInfo['creator'] ?? 'anon',
                            ]);
                            \App\Services\Security\SecurityEvent::record(
                                \App\Services\Security\SecurityEvent::PUBLISH_CLAMPED,
                                ['reason' => $perm['reason'], 'at' => 'create'],
                                (string) $record['book'],
                            );
                        }
                    }

                    // E2EE backstop: a born-encrypted book's metadata must be ciphertext
                    // (the flag comes from the request — no library row to look up yet).
                    if ($record['encrypted']) {
                        \App\Services\E2ee\EncryptedBookGuard::assertCiphertextFields(
                            [array_intersect_key($item, array_flip(['title', 'author', 'note', 'abstract', 'bibtex']))],
                            ['title', 'author', 'note', 'abstract', 'bibtex'],
                            (string) $record['book'],
                        );
                    }

                    Log::info('Creating library record with auth info', [
                        'book' => $record['book'],
                        'creator' => $record['creator'],
                        'creator_type' => gettype($record['creator']),
                        'creator_token' => $record['creator_token'] ? 'present' : 'null',
                        'raw_frontend_data' => $item,
                        'auth_user' => Auth::user() ? ['id' => Auth::user()->id, 'name' => Auth::user()->name] : null,
                    ]);

                    // Check if server already has a newer record — if so, skip the write entirely
                    $existingRecord = PgLibrary::where('book', $record['book'])->first();

                    if ($existingRecord && $existingRecord->timestamp && $record['timestamp']
                        && $existingRecord->timestamp > $record['timestamp']) {
                        Log::info('Existing record is newer, skipping bulkCreate update', [
                            'book' => $record['book'],
                            'existing_timestamp' => $existingRecord->timestamp,
                            'client_timestamp' => $record['timestamp'],
                            'preserved_visibility' => $existingRecord->visibility,
                        ]);

                        return response()->json([
                            'success' => true,
                            'message' => 'Library record preserved (existing data is newer).',
                            'library' => $existingRecord,
                        ]);
                    }

                    // E2EE invariant: the encrypted flag + wrapped_dek can only be
                    // set via the proper transition endpoint (POST /db/library/{book}/encryption),
                    // which cascades to sub-books and scrubs plaintext. bulkCreate on an
                    // EXISTING plaintext book must NOT flip the flag — that would bypass
                    // the scrub/cascade. Born-encrypted (no existing record) is allowed.
                    if ($existingRecord && ! $existingRecord->encrypted && $record['encrypted']) {
                        Log::warning('bulkCreate: stripped encrypted flag on existing plaintext book', [
                            'book' => $record['book'],
                        ]);
                        $record['encrypted'] = false;
                        $record['wrapped_dek'] = null;
                    }

                    $createdRecord = PgLibrary::updateOrCreate(
                        ['book' => $record['book']], // The unique key to find the record
                        $record                     // The data to insert or update with
                    );

                    if ($createdRecord->wasRecentlyCreated && $creatorInfo['creator']) {
                        // Adds the card to the owner's home book via pgsql_admin —
                        // a separate connection from this open DEFAULT transaction.
                        // Defer past commit so it can't block cross-connection (the
                        // deadlock pattern); fire-and-forget, runs immediately when
                        // no transaction is open.
                        $creator = $creatorInfo['creator'];
                        DB::afterCommit(function () use ($creator, $createdRecord) {
                            app(UserHomeServerController::class)->addBookToUserPage($creator, $createdRecord);
                        });
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Library record created successfully.',
                        'library' => $createdRecord,
                    ]);
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid data format',
                ], 400);

            } catch (\Illuminate\Database\QueryException $qe) {
                // Malformed input tripping a DB constraint/data rule (SQLSTATE class 23/22) is a CLIENT error → 422.
                $sqlState = (string) $qe->getCode();
                if (str_starts_with($sqlState, '23') || str_starts_with($sqlState, '22')) {
                    return response()->json(['success' => false, 'message' => 'Invalid library data'], 422);
                }
                Log::error('BulkCreate QueryException: '.$qe->getMessage());

                return response()->json(['success' => false, 'message' => 'Failed to sync data'], 500);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                // A deliberate refusal (the E2EE guard's 422) is the answer, not a server fault:
                // the catch-all below used to turn it into a 500 "Failed to sync data".
                throw $e;
            } catch (\Exception $e) {
                Log::error('BulkCreate failed: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

                return response()->json([
                    'success' => false,
                    'message' => 'Failed to sync data',
                    'error' => $e->getMessage(),
                ], 500);
            }
        });
    }

    /**
     * Execute the chained operations with proper error handling and sequencing
     */
    private function executeChainedOperations()
    {
        $results = [
            'stats_updated' => false,
            'homepage_updated' => false,
            'errors' => [],
        ];

        try {
            // Step 2a: Update stats (each method returns success/failure)
            Log::info('Starting stats update chain...');

            $recentResult = $this->updateRecentColumnInternal();
            if (! $recentResult['success']) {
                throw new \Exception('Failed to update recent column: '.$recentResult['message']);
            }

            $citesResult = $this->updateTotalCitesColumnInternal();
            if (! $citesResult['success']) {
                throw new \Exception('Failed to update cites column: '.$citesResult['message']);
            }

            $highlightsResult = $this->updateTotalHighlightsColumnInternal();
            if (! $highlightsResult['success']) {
                throw new \Exception('Failed to update highlights column: '.$highlightsResult['message']);
            }

            $results['stats_updated'] = true;
            Log::info('Stats update completed successfully');

            // Step 2b: Update homepage ONLY after stats are confirmed updated
            Log::info('Starting homepage update...');

            $homePageController = new \App\Http\Controllers\HomePageServerController;
            $homepageResponse = $homePageController->updateHomePageBooks(new Request);

            // Check if homepage update was successful
            $homepageData = $homepageResponse->getData(true);
            if (! isset($homepageData['success']) || ! $homepageData['success']) {
                throw new \Exception('Homepage update failed: '.($homepageData['message'] ?? 'Unknown error'));
            }

            $results['homepage_updated'] = true;
            Log::info('Homepage update completed successfully');

        } catch (\Exception $e) {
            $error = 'Chain operation failed: '.$e->getMessage();
            Log::error($error);
            $results['errors'][] = $error;
        }

        return $results;
    }

    // ... rest of your internal methods stay the same ...
    private function updateRecentColumnInternal()
    {
        try {
            $libraryRecords = PgLibrary::orderBy('updated_at', 'desc')->get();

            foreach ($libraryRecords as $index => $record) {
                $record->update(['recent' => $index + 1]);
            }

            return [
                'success' => true,
                'message' => 'Recent column updated successfully',
                'updated_count' => $libraryRecords->count(),
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Error updating recent column: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Both of these used to be per-book loops with their own inlined definition
     * of "how connected" / "how lit". They now delegate to the one owner,
     * ConnectionCountQuery, which is set-based and counts BOTH directions —
     * having two definitions is how the old citation column drifted into meaning
     * "inbound hypercites, for listed books only".
     */
    private function updateTotalCitesColumnInternal()
    {
        try {
            $changed = (new ConnectionCountQuery())->recompute();

            return [
                'success' => true,
                'message' => 'Connection counts updated successfully',
                'updated_books' => $changed,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Error updating connection counts: '.$e->getMessage(),
            ];
        }
    }

    private function updateTotalHighlightsColumnInternal()
    {
        try {
            // Only the hyperlight half — the chain calls this right after the
            // connection recompute, which already covered the rest.
            $changed = (new ConnectionCountQuery())->recomputeHighlights();

            return [
                'success' => true,
                'message' => 'Total highlights column updated successfully',
                'updated_books' => $changed,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Error updating total highlights column: '.$e->getMessage(),
            ];
        }
    }

    // Keep your existing public methods for direct API access
    public function updateRecentColumn()
    {
        $result = $this->updateRecentColumnInternal();

        return response()->json($result, $result['success'] ? 200 : 500);
    }

    public function updateTotalCitesColumn()
    {
        $result = $this->updateTotalCitesColumnInternal();

        return response()->json($result, $result['success'] ? 200 : 500);
    }

    public function updateTotalHighlightsColumn()
    {
        $result = $this->updateTotalHighlightsColumnInternal();

        return response()->json($result, $result['success'] ? 200 : 500);
    }

    public function updateAllLibraryStats()
    {
        try {
            $chainResult = $this->executeChainedOperations();

            return response()->json([
                'success' => $chainResult['stats_updated'] && $chainResult['homepage_updated'],
                'message' => 'Library statistics and homepage update completed',
                'details' => $chainResult,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating library statistics: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * NOTE on the transaction boundary: it wraps ONLY the `recent` renumber.
     * That renumber touches every library row on the DEFAULT (RLS) connection,
     * so anything running inside it that writes `library` via `pgsql_admin`
     * would be a second connection contending for rows the open transaction
     * holds — it blocks until lock timeout rather than failing fast. Both the
     * connection recompute and the homepage rebuild write library through
     * pgsql_admin, so they run AFTER the commit.
     */
    public function updateBookStats($book)
    {
        try {
            if (! PgLibrary::where('book', $book)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => "Book '{$book}' not found in library",
                ], 404);
            }

            DB::transaction(function () {
                $recentResult = $this->updateRecentColumnInternal();
                if (! $recentResult['success']) {
                    throw new \Exception('Failed to update recent column');
                }
            });

            // Connection counts + highlights for this book, via the single owner
            // of that definition. Scoped to the book's root: a sub-book's edges
            // credit its parent, which is where the score lives.
            $root = ConnectionCountQuery::rootBook($book);
            (new ConnectionCountQuery())->recompute([$root]);

            $stats = PgLibrary::where('book', $root)
                ->first(['hypercite_connections', 'reference_connections', 'total_highlights']);

            // Chain: update the homepage only once the book's stats are in.
            $homepageResponse = (new \App\Http\Controllers\HomePageServerController)
                ->updateHomePageBooks(new Request);

            $homepageData = $homepageResponse->getData(true);
            if (! isset($homepageData['success']) || ! $homepageData['success']) {
                throw new \Exception('Homepage update failed');
            }

            return response()->json([
                'success' => true,
                'message' => "Stats updated for book: {$book} and homepage updated",
                'book' => $book,
                'hypercite_connections' => (int) ($stats->hypercite_connections ?? 0),
                'reference_connections' => (int) ($stats->reference_connections ?? 0),
                'total_highlights' => (int) ($stats->total_highlights ?? 0),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating book stats: '.$e->getMessage(),
            ], 500);
        }
    }

    public function updateTotalViewsColumn()
    {
        try {
            return response()->json([
                'success' => true,
                'message' => 'Total views column update is not implemented yet',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating total views column: '.$e->getMessage(),
            ], 500);
        }
    }

    // isSelfCitation() lived here. It only ever caught a book citing ITSELF, so
    // a user ring-citing their own OTHER books scored in full. The replacement
    // rule (self-loop AND same-real-owner, applied after sub-book rollup) lives
    // in ConnectionCountQuery — do not reinstate a local copy.

    /**
     * Is this book id an impersonation risk? A book is reachable at /{book} via
     * the catch-all (routes/web.php), so a book id'd `admin` owns the /admin
     * page — the same risk we block for usernames and vanity slugs. Book ids are
     * user-chosen plain words (the cite-form mints e.g. `nkrumah1965`), so this
     * checks the FIRST path segment of the id (before any `/`) against the two
     * reserved lists, case-insensitively.
     *
     * First-segment logic: blocks `admin` and `admin/Fn1` (a sub-book claiming a
     * reserved parent) while leaving every legitimate id alone — `nkrumah1965`,
     * `book_<ts>`, and sub-books `book_<parent>/Fn<id>` never match a bare
     * reserved word. Do NOT apply a slug format regex here; the `_`/`/` shapes
     * are legitimate and format is already enforced client-side.
     */
    private function isReservedIdentifier(?string $bookId): bool
    {
        if ($bookId === null || $bookId === '') {
            return false;
        }
        $firstSegment = strtolower(explode('/', $bookId)[0]);
        $reserved = array_merge(
            (array) config('reserved-routes'),
            (array) config('reserved-usernames'),
        );

        return in_array($firstSegment, $reserved, true);
    }

    /**
     * Check if a book ID already exists in the database
     * The 'book' column is the primary key
     */
    public function validateBookId(Request $request)
    {
        try {
            $bookId = $request->input('book');

            if (! $bookId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Book ID is required',
                ], 400);
            }

            // Existence must be checked PAST RLS: `library.book` is a GLOBAL
            // primary key, but an RLS-scoped query can't see other users'
            // private rows — so a taken id looked "available", the form
            // submitted, and the insert 500'd on library_pkey (found via an
            // import colliding with another account's private book). The
            // SECURITY DEFINER probe exists for exactly this.
            $probe = DB::selectOne('SELECT * FROM check_book_visibility(?)', [$bookId]);

            if ($probe && $probe->book_exists) {
                // Only reveal WHOSE book it is when the caller can see it
                // anyway (own/public) — never leak a stranger's private metadata.
                $visibleRecord = PgLibrary::where('book', $bookId)->first();

                return response()->json([
                    'success' => true,
                    'exists' => true,
                    'reserved' => $this->isReservedIdentifier($bookId),
                    'message' => 'Book ID is already taken',
                    'book_url' => $visibleRecord ? url('/').'/'.$bookId : null,
                    'book_title' => $visibleRecord?->title,
                    'book_author' => $visibleRecord?->author,
                ]);
            }

            // A free-but-reserved id (e.g. `admin`) must still be refused — it is
            // not "taken", but it would own the /admin page. The client treats
            // `reserved` like `exists`: valid:false, "pick another".
            return response()->json([
                'success' => true,
                'exists' => false,
                'reserved' => $this->isReservedIdentifier($bookId),
                'message' => 'Book ID is available',
            ]);

        } catch (\Exception $e) {
            Log::error('Book ID validation failed: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Validation check failed',
            ], 500);
        }
    }

    /**
     * Licence columns for an owner's upsert. The rules exist because the old
     * `$data['license'] ?? $stored` stored whatever arrived — and the source-container form
     * sends `license: ''` whenever the stored code is not one of its options (every harvested
     * CC BY-NC-ND / Publisher-Open work), so editing a TITLE replaced a work's real licence
     * with '' and readers saw the site default.
     *
     *  - license: a vocabulary code (any casing) is taken; blank is IGNORED (keep stored); any
     *    other non-blank string becomes `custom` carrying that string as its text.
     *  - license_book (custom licence = a book): must be the SAME owner's, public and not
     *    encrypted — readers have to be able to open it. Invalid → keep stored.
     *  - license_book_at is SERVER-owned: stamped when the licence book changes or the owner
     *    asks to re-apply (`license_book_reapply`), never taken from the client. It pins the
     *    terms this work was published under (see TextController / the time machine).
     *  - Leaving `custom` clears the custom-only columns.
     *
     * @return array{license: string, custom_license_text: ?string, license_url: ?string, license_book: ?string, license_book_at: ?int}
     */
    private function resolveLicenseUpdate(array $data, PgLibrary $stored, array $creatorInfo): array
    {
        $license = $stored->license;
        $customText = array_key_exists('custom_license_text', $data) ? $data['custom_license_text'] : $stored->custom_license_text;

        $raw = isset($data['license']) ? trim((string) $data['license']) : '';
        if ($raw !== '') {
            $canon = Licenses::canonicalCode($raw);
            if ($canon !== null) {
                $license = $canon;
            } else {
                $license = Licenses::CUSTOM;
                $customText = $customText ?: mb_substr($raw, 0, 500);
            }
        }

        if ($license !== Licenses::CUSTOM) {
            return self::stampLicenseSource($stored, [
                'license' => $license,
                'custom_license_text' => null,
                'license_url' => $license === $stored->license ? $stored->license_url : null,
                'license_book' => null,
                'license_book_at' => null,
            ]);
        }

        $licenseUrl = $stored->license_url;
        if (array_key_exists('license_url', $data)) {
            $u = trim((string) $data['license_url']);
            $licenseUrl = ($u === '') ? null : (preg_match('#^https?://\S+$#i', $u) ? mb_substr($u, 0, 1000) : $stored->license_url);
        }

        $licenseBook = $stored->license_book;
        $licenseBookAt = $stored->license_book_at;
        if (array_key_exists('license_book', $data)) {
            $requested = trim((string) $data['license_book']);
            if ($requested === '') {
                $licenseBook = null;
                $licenseBookAt = null;
            } elseif ($requested !== $stored->license_book) {
                if ($this->isUsableLicenseBook($requested, $creatorInfo)) {
                    $licenseBook = $requested;
                    $licenseBookAt = (int) round(microtime(true) * 1000);
                } else {
                    Log::warning('Refused license_book: not the owner\'s public, unencrypted book', [
                        'book' => $stored->book,
                        'license_book' => $requested,
                    ]);
                }
            }
        }
        if ($licenseBook && ! empty($data['license_book_reapply'])) {
            $licenseBookAt = (int) round(microtime(true) * 1000);
        }

        return self::stampLicenseSource($stored, [
            'license' => Licenses::CUSTOM,
            'custom_license_text' => $customText,
            'license_url' => $licenseUrl,
            'license_book' => $licenseBook,
            'license_book_at' => $licenseBookAt,
        ]);
    }

    /**
     * A licence a PERSON changed is theirs: `license_source = 'user'`, which licence discovery
     * (library:discover-licenses) never overwrites. An upsert that leaves the licence as it
     * was keeps whatever provenance the row already had.
     */
    private static function stampLicenseSource(PgLibrary $stored, array $cols): array
    {
        $changed = $cols['license'] !== $stored->license
            || ($cols['custom_license_text'] ?? null) !== ($stored->custom_license_text ?? null)
            || ($cols['license_url'] ?? null) !== ($stored->license_url ?? null)
            || ($cols['license_book'] ?? null) !== ($stored->license_book ?? null);

        return $cols + ['license_source' => $changed ? LicenseDiscovery::SOURCE_USER : $stored->license_source];
    }

    /** A licence book must be the same owner's, public, and plaintext. */
    private function isUsableLicenseBook(string $bookId, array $creatorInfo): bool
    {
        $row = DB::connection('pgsql_admin')->table('library')
            ->where('book', $bookId)
            ->first(['creator', 'creator_token', 'visibility', 'encrypted']);
        if (! $row || $row->visibility !== 'public' || $row->encrypted) {
            return false;
        }

        return ($row->creator && $row->creator === ($creatorInfo['creator'] ?? null))
            || ($row->creator_token && (string) $row->creator_token === (string) ($creatorInfo['creator_token'] ?? ''));
    }

    /**
     * Licence columns at create time: a vocabulary code, or an unknown non-blank string kept
     * honestly as `custom` text (never silently relabelled), else the user-work default.
     *
     * @return array{license: string, custom_license_text: ?string}
     */
    private function licenseForCreate(array $item): array
    {
        $raw = isset($item['license']) ? trim((string) $item['license']) : '';
        $text = $item['custom_license_text'] ?? null;
        if ($raw === '') {
            return ['license' => Licenses::DEFAULT_USER, 'custom_license_text' => $text];
        }
        $canon = Licenses::canonicalCode($raw);
        if ($canon !== null) {
            return ['license' => $canon, 'custom_license_text' => $canon === Licenses::CUSTOM ? $text : null];
        }

        return ['license' => Licenses::CUSTOM, 'custom_license_text' => $text ?: mb_substr($raw, 0, 500)];
    }

    /**
     * 🔒 Sanitise the free-text metadata fields the frontend renders as HTML.
     * `library.title` is interpolated straight into innerHTML (e.g.
     * hyperlitContainer/contentBuilders/displayCitations.js) and `bibtex` feeds
     * bibtexProcessor.js, so a title/bibtex carrying `<img onerror>` is a stored
     * XSS. The gated sanitiser instantly returns any value without a `<`, so plain
     * metadata (titles, author names, years, urls) is never altered — only an
     * injected vector is stripped. Run this BEFORE building columns + raw_json so
     * both are covered.
     */
    private function sanitizeMetadata(array $data): array
    {
        foreach (['title', 'author', 'note', 'bibtex', 'publisher', 'journal', 'booktitle', 'editor', 'school', 'chapter', 'pages', 'volume', 'issue', 'year', 'type', 'custom_license_text'] as $f) {
            if (isset($data[$f]) && is_string($data[$f])) {
                $data[$f] = NodeHtmlSanitizer::clean($data[$f]);
            }
        }
        // `url` needs a SCHEME check, not HTML sanitising: NodeHtmlSanitizer passes a
        // schemeless `javascript:alert(1)` straight through (no `<`), and it ends up in
        // an href. Allow http/https/mailto/relative; blank dangerous schemes. Strip
        // whitespace/control chars first so `java\tscript:` can't hide the scheme.
        if (isset($data['url']) && is_string($data['url'])) {
            $url = trim($data['url']);
            $probe = preg_replace('/[\s\x00-\x1F]+/', '', $url);
            $data['url'] = preg_match('/^(?:javascript|vbscript|data)\s*:/i', $probe) ? null : $url;
        }

        return $data;
    }

    /**
     * Clean item data before storing in raw_json to prevent recursive nesting
     */
    private function cleanItemForStorage($item)
    {
        $cleanItem = is_array($item) ? $item : (array) $item;

        // Remove raw_json to prevent recursive nesting
        unset($cleanItem['raw_json']);

        // Remove any other problematic nested fields
        unset($cleanItem['full_library_array']);
        // Server-derived, per-viewer read fields the client echoes back with the record —
        // never stored (a viewer's edition count baked into raw_json would go stale and
        // describe the wrong viewer).
        unset($cleanItem['version_hint']);

        return $cleanItem;
    }

    /**
     * Update only the timestamp for a library record
     * This allows any authenticated user to update the last activity timestamp
     */
    public function updateTimestamp(Request $request)
    {
        try {
            $data = $request->all();

            // Get creator info based on auth state
            $creatorInfo = $this->getCreatorInfo($request);
            if (! $creatorInfo['valid']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid session',
                ], 401);
            }

            $bookId = $data['book'] ?? null;
            $timestamp = $data['timestamp'] ?? null;

            if (! $bookId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Book ID is required',
                ], 400);
            }

            if (! $timestamp) {
                return response()->json([
                    'success' => false,
                    'message' => 'Timestamp is required',
                ], 400);
            }

            // Find the library record by book ID
            $libraryRecord = PgLibrary::where('book', $bookId)->first();

            if (! $libraryRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'Library record not found',
                ], 404);
            }

            // Update only the timestamp - any valid user can do this
            $libraryRecord->update([
                'timestamp' => $timestamp,
                'updated_at' => now(),
            ]);

            Log::info('Library timestamp updated', [
                'book' => $bookId,
                'timestamp' => $timestamp,
                'updated_by' => $creatorInfo['creator'] ?? 'anonymous',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Library timestamp updated successfully',
                'book' => $bookId,
                'timestamp' => $timestamp,
            ]);

        } catch (\Exception $e) {
            Log::error('Update timestamp failed: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to update timestamp',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Set or update the slug for a book.
     * Creator-only. Validates slug format and checks for collisions.
     */
    /**
     * E2EE transition endpoint (docs/e2ee.md): POST /api/db/library/{book}/encryption
     *
     * encrypt ({encrypted:true, wrapped_dek}): flag the book tree encrypted,
     * force private/unlisted/slug-less, scrub server-derived plaintext
     * (plainText + embeddings). The client then full-pushes ciphertext.
     *
     * publish ({encrypted:false}): clear the flags + wrapped DEK on the tree.
     * The client then full-pushes plaintext (until it does, content stays
     * ciphertext in a private book — nothing public ever shows ciphertext).
     */
    public function setEncryption(Request $request, string $book)
    {
        $validator = Validator::make($request->all(), [
            'encrypted' => 'required|boolean',
            // wrapped_dek is required only on a FRESH encrypt (checked below);
            // a RESUME of a partially-encrypted book re-locks WITHOUT a new DEK.
            'wrapped_dek' => 'nullable|string|max:4096',
        ]);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors());
        }

        $user = Auth::user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Authentication required'], 401);
        }

        // Transitions apply to the whole tree — address the ROOT book only.
        if (str_contains($book, '/')) {
            return response()->json(['success' => false, 'message' => 'Encryption is set on the top-level book'], 422);
        }

        $library = PgLibrary::where('book', $book)->first();
        if (! $library) {
            return response()->json(['success' => false, 'message' => 'Book not found'], 404);
        }
        if ($library->creator !== $user->name) {
            return response()->json(['success' => false, 'message' => 'Only the book creator can change encryption'], 403);
        }

        $encrypting = (bool) $request->boolean('encrypted');

        // A FRESH encrypt needs a wrapped DEK; a RESUME (a stored DEK already
        // exists — partial lock OR unfinished publish) reuses it and sends none.
        if ($encrypting && empty($library->wrapped_dek) && empty($request->input('wrapped_dek'))) {
            return response()->json(['success' => false, 'message' => 'wrapped_dek is required to encrypt a book'], 422);
        }
        $oldVisibility = $library->visibility;

        // E2EE (docs/e2ee.md): pull any legacy (un-migrated) images into the
        // private store BEFORE the transaction's scrub deletes the legacy dirs —
        // otherwise encrypting an old book would destroy its only image copies.
        // Idempotent + a no-op for already-migrated books. The client's
        // encryptBookImages pass then encrypts the now-in-store rows.
        if ($encrypting) {
            try {
                app(\App\Services\LegacyImageMigrator::class)->migrateBook($book);
            } catch (\Throwable $e) {
                Log::warning('Encryption: legacy image migration failed', ['book' => $book, 'error' => $e->getMessage()]);
            }
            // TTS audio (docs/audio.md §E2EE) is NOT purged here: the client's
            // lock pass encrypts the MP3s in place (encryptBookAudio, the
            // book_images pattern), so an encrypted book keeps its audiobook.
        }

        try {
            DB::transaction(function () use ($library, $book, $encrypting, $request) {
                if ($encrypting) {
                    $library->encrypted = true;
                    // Set the DEK ONLY when none is stored. NEVER overwrite an
                    // existing wrapped_dek: ciphertext bound to it may still
                    // exist (image blobs after an unfinished publish), and
                    // rotating the key would make that ciphertext PERMANENTLY
                    // undecryptable. Only `finalize` (below) may clear it.
                    if (empty($library->wrapped_dek) && ! empty($request->input('wrapped_dek'))) {
                        $library->wrapped_dek = $request->input('wrapped_dek');
                    }
                    $library->save(); // saving hook forces private/unlisted/null-slug

                    // Cascade to sub-books (footnote/annotation sub-books share the root DEK)
                    PgLibrary::where('book', 'like', $book.'/%')->update([
                        'encrypted' => true,
                        'visibility' => 'private',
                        'listed' => false,
                        'slug' => null,
                    ]);

                    // Scrub server-derived plaintext for the whole tree. This
                    // UPDATE fires the versioning trigger, which mirrors the OLD
                    // (still-plaintext) row versions into nodes_history — that
                    // residue is scrubbed AFTER this transaction commits (see the
                    // nodes_history delete below the transaction block).
                    DB::update(
                        'UPDATE nodes SET "plainText" = NULL, embedding = NULL WHERE book = ? OR book LIKE ?',
                        [$book, $book.'/%'],
                    );

                    // 2. Conversion artifacts on disk (uploaded source, markdown,
                    //    assessment traces) under resources/markdown/{book}. media/
                    //    is empty post-ingest (images now live in the private store,
                    //    encrypted in place by the Phase II lock pass), so deleting
                    //    this no longer breaks images.
                    $artifactDir = resource_path("markdown/{$book}");
                    if (is_dir($artifactDir)) {
                        \Illuminate\Support\Facades\File::deleteDirectory($artifactDir);
                    }

                    // 3. Defensive: any legacy EPUB public-storage images (pre
                    //    unified-store migration) — plaintext + unauthenticated.
                    $legacyPublic = storage_path("app/public/books/{$book}");
                    if (is_dir($legacyPublic)) {
                        \Illuminate\Support\Facades\File::deleteDirectory($legacyPublic);
                    }
                } else {
                    // Publish (decrypt). Flip the flag off, but KEEP wrapped_dek
                    // until the client confirms every ciphertext (content AND
                    // image bytes) is gone — clearing the only copy of the DEK
                    // first would make a failed decrypt PERMANENT data loss. The
                    // client re-POSTs with finalize=true once fully plaintext.
                    $finalize = $request->boolean('finalize');
                    $library->encrypted = false;
                    if ($finalize) {
                        $library->wrapped_dek = null;
                    }
                    $library->save();

                    PgLibrary::where('book', 'like', $book.'/%')->update(array_merge(
                        ['encrypted' => false],
                        $finalize ? ['wrapped_dek' => null] : [],
                    ));
                }
            });
        } catch (\Exception $e) {
            Log::error('Encryption transition failed', ['book' => $book, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Encryption transition failed'], 500);
        }

        // Plaintext RESIDUE scrub — AFTER the transaction commits, for two
        // reasons: (a) the scrub `UPDATE nodes` inside the transaction fired the
        // versioning trigger, which INSERTED the old plaintext row versions into
        // nodes_history on the DEFAULT connection; only once committed are those
        // rows visible to the pgsql_admin DELETE — running it inside the
        // transaction left pre-encryption plaintext in the mirror forever.
        // (b) A pgsql_admin write inside the open DEFAULT transaction is the
        // cross-connection deadlock pattern; here the locks are already released.
        // (Reached only on a successful encrypt — the catch above returns early.)
        if ($encrypting) {
            DB::connection('pgsql_admin')
                ->table('nodes_history')
                ->where(function ($q) use ($book) {
                    $q->where('book', $book)->orWhere('book', 'like', $book.'/%');
                })
                ->delete();
        }

        // Publish FINALIZE: the one point where the tree's content is guaranteed
        // plaintext (the client decrypted, re-uploaded everything, and is now
        // confirming), so heal the plainText the encrypt branch nulled. Earlier
        // (at the flag-flip) content is STILL ciphertext — deriving there would
        // mint plainText = strip_tags(ciphertext). Row guards keep any straggler
        // envelope rows out; PHP strip_tags (not a SQL regexp) because stored
        // annotation charStart/charEnd coordinates live in strip_tags space.
        // Post-commit + pgsql_admin, same as the scrub above (deadlock pattern).
        if (! $encrypting && $request->boolean('finalize')) {
            $admin = DB::connection('pgsql_admin');
            $healed = 0;
            $admin->table('nodes')
                ->where(function ($q) use ($book) {
                    $q->where('book', $book)->orWhere('book', 'like', $book.'/%');
                })
                ->where(function ($q) {
                    $q->whereNull('plainText')->orWhere('plainText', '');
                })
                ->whereNotNull('content')->where('content', '!=', '')
                ->where('content', 'NOT LIKE', \App\Services\E2ee\EncryptedBookGuard::ENVELOPE_PREFIX.'%')
                ->chunkById(500, function ($rows) use ($admin, &$healed) {
                    foreach ($rows as $row) {
                        $admin->table('nodes')->where('id', $row->id)
                            ->update(['plainText' => strip_tags($row->content)]);
                        $healed++;
                    }
                });
            if ($healed > 0) {
                \App\Jobs\QueueBookEmbeddings::dispatch($book);
                Log::info('Publish finalize: plainText healed', ['book' => $book, 'nodes' => $healed]);
            }
        }

        \App\Services\E2ee\EncryptedBookGuard::forget($book);
        $library->refresh();

        // The full tree (root first) — the client must pull + re-push EVERY one
        // of these so no sub-book's content is left behind in the old form.
        $tree = PgLibrary::where('book', $book)
            ->orWhere('book', 'like', $book.'/%')
            ->orderByRaw('book = ? DESC', [$book])
            ->pluck('book');

        // Keep home cards + shelves in sync with the (possibly) changed visibility.
        if ($library->creator) {
            if ($oldVisibility !== $library->visibility) {
                app(UserHomeServerController::class)
                    ->moveBookBetweenHomeBooks($library->creator, $library, $oldVisibility, $library->visibility);
            } else {
                app(UserHomeServerController::class)->updateBookOnUserPage($library->creator, $library);
            }
            (new ShelfCacheInvalidator)->flushShelvesContaining($book);
        }

        return response()->json([
            'success' => true,
            'book' => $book,
            'encrypted' => $library->encrypted,
            'visibility' => $library->visibility,
            'tree' => $tree,
        ]);
    }

    public function setSlug(Request $request)
    {
        try {
            $user = Auth::user();
            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required',
                ], 401);
            }

            $bookId = $request->input('book');
            $slug = $request->input('slug');

            if (! $bookId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Book ID is required',
                ], 400);
            }

            $library = PgLibrary::where('book', $bookId)->first();
            if (! $library) {
                return response()->json([
                    'success' => false,
                    'message' => 'Book not found',
                ], 404);
            }

            // Creator-only
            if ($library->creator !== $user->name) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the book creator can set a slug',
                ], 403);
            }

            // E2EE (docs/e2ee.md): encrypted books have no public URL — no slug
            // until the book is published (which decrypts it).
            if ($library->encrypted) {
                return response()->json([
                    'success' => false,
                    'message' => 'Encrypted books cannot have a slug — publish the book first',
                ], 422);
            }

            // Set-once: a slug is a PERMANENT public address. Changing it
            // kills every external link to /{slug} (there is no slug history
            // and no redirect — the freed slug is even claimable by another
            // book), so once set it can be neither replaced nor cleared via
            // the API. The operator escape hatch is library:backfill-slugs
            // --undo, which writes the column directly.
            if ($library->slug !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'This book already has a permanent URL and it cannot be changed',
                ], 422);
            }

            // Allow clearing the slug
            if ($slug === null || $slug === '') {
                $library->update(['slug' => null]);

                return response()->json([
                    'success' => true,
                    'message' => 'Slug removed',
                    'book' => $bookId,
                    'slug' => null,
                ]);
            }

            // ONE definition of a valid slug — App\Support\SlugRules. This
            // gauntlet (format, reserved routes, reserved usernames, the
            // username impersonation guard, book-id and slug collisions) used
            // to be inlined here; library:backfill-slugs now mints slugs in
            // bulk and must apply the IDENTICAL rules, and two copies of an
            // impersonation check is how one quietly stops matching the other.
            if ($reason = \App\Support\SlugRules::rejectionReason($slug, $bookId)) {
                return response()->json([
                    'success' => false,
                    'message' => $reason,
                ], 422);
            }

            $library->update(['slug' => $slug]);

            Log::info('Book slug set', [
                'book' => $bookId,
                'slug' => $slug,
                'user' => $user->name,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Slug set successfully',
                'book' => $bookId,
                'slug' => $slug,
            ]);

        } catch (\Illuminate\Database\QueryException $e) {
            // The DB backstop (partial unique index idx_library_slug, SQLSTATE
            // 23505 + trigger trg_check_slug_book_collision, P0001) catching a
            // race the SlugRules probe missed. Answer exactly as the validator
            // would have — NOT a 500, and never the raw PG error, whose
            // "Key (slug)=(…) already exists" detail is an existence oracle.
            if (in_array($e->getCode(), ['23505', 'P0001'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This slug is already in use by another book',
                ], 422);
            }

            Log::error('Set slug failed: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to set slug',
            ], 500);
        } catch (\Exception $e) {
            // Log the detail, never return it — raw exception text in a
            // response body is internals disclosure (ErrorDisclosure suite).
            Log::error('Set slug failed: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to set slug',
            ], 500);
        }
    }

    /**
     * Creator-only read for the Book URL section of Creator Tools: the book's
     * current slug (null = it lives at /{bookId}), whether a slug can still be
     * claimed (set-once — see setSlug), and a ready collision-free suggestion
     * minted by the same generator the backfill command uses.
     *
     * Deliberately a dedicated read rather than a field on the library payload:
     * LibraryRecord round-trips through IndexedDB and back up via upsert, and a
     * slug riding in that record could stale-clobber past SlugRules.
     */
    public function getSlugInfo(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication required',
            ], 401);
        }

        $bookId = $request->input('book');
        if (! $bookId) {
            return response()->json([
                'success' => false,
                'message' => 'Book ID is required',
            ], 400);
        }

        $library = PgLibrary::where('book', $bookId)->first();
        if (! $library) {
            return response()->json([
                'success' => false,
                'message' => 'Book not found',
            ], 404);
        }

        if ($library->creator !== $user->name) {
            return response()->json([
                'success' => false,
                'message' => 'Only the book creator can view slug info',
            ], 403);
        }

        $canSet = $library->slug === null && ! $library->encrypted;

        $suggestion = null;
        if ($canSet) {
            // library.year is a loose column (and holds ciphertext for
            // encrypted books, excluded above) — only trust a numeric value.
            $year = is_numeric($library->year) ? (int) $library->year : null;
            $candidate = \App\Support\SlugRules::candidateFrom(
                (string) ($library->title ?? ''),
                $library->author,
                $year
            );
            if ($candidate !== null) {
                $suggestion = \App\Support\SlugRules::uniqueFrom($candidate, $bookId);
            }
        }

        return response()->json([
            'success' => true,
            'book' => $bookId,
            'slug' => $library->slug,
            'encrypted' => (bool) $library->encrypted,
            'canSet' => $canSet,
            'suggestion' => $suggestion,
        ]);
    }

    /**
     * Live availability probe for the Book URL input (the slug counterpart of
     * validateBookId). Runs the REAL SlugRules gauntlet so the inline message
     * is always the exact verdict setSlug would return — a second, looser
     * check here is how a "live" indicator drifts into lying.
     */
    public function checkSlug(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication required',
            ], 401);
        }

        $slug = $request->input('slug');
        if (! is_string($slug) || $slug === '') {
            return response()->json([
                'success' => false,
                'message' => 'Slug is required',
            ], 400);
        }

        $forBook = $request->input('book');
        $reason = \App\Support\SlugRules::rejectionReason($slug, is_string($forBook) ? $forBook : null);

        return response()->json([
            'success' => true,
            'slug' => $slug,
            'available' => $reason === null,
            'message' => $reason,
        ]);
    }
}
