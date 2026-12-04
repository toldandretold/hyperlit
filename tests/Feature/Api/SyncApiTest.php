<?php

/**
 * Unified + beacon sync endpoints (UnifiedSyncController, BeaconSyncController).
 *
 * unified-sync orchestrates writes across many child controllers inside a single
 * transaction, with each child opening its own — see findings F8 (nested
 * transactions). We pin auth + the input/stale guards here; the orchestration
 * itself is best exercised through the editor save flow.
 */

afterEach(fn () => $this->cleanupApiFixtures());

/* ─── unified-sync ────────────────────────────────────────────────── */

test('POST /api/db/unified-sync requires an author', function () {
    $this->assertApiError($this->postJson('/api/db/unified-sync', ['book' => 'x']), 401);
});

test('POST /api/db/unified-sync 400s without a book', function () {
    $this->loginUser();
    $this->assertApiError($this->postJson('/api/db/unified-sync', []), 400);
});

test('POST /api/db/unified-sync upserts a library record (happy path; exercises F8 refactor)', function () {
    // Library-only payload: no nodes (so the stale-check is skipped), no deletions
    // (so the post-commit deletion helpers no-op). Covers the transaction + a child
    // upsert + the results envelope after the F8 extract-and-reorder.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    $this->postJson('/api/db/unified-sync', [
        'book'    => $book,
        'library' => ['book' => $book, 'title' => 'Synced Title'],
    ])
        ->assertStatus(200)
        ->assertJson(['success' => true])
        ->assertJsonPath('results.library.success', true);
});

test('POST /api/db/unified-sync self-heals a missing sub-book library row (paste-seeded footnote)', function () {
    // Paste import seeds footnote sub-book nodes client-side without registering
    // the sub-book on the backend. The first edit sync then used to 500 forever:
    // the nodes RLS insert policy requires an owned library row for nodes.book,
    // and the missing row could never be created. SubBookRegistrar now creates it
    // inside the same sync.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app', 'visibility' => 'private']);
    $subBook = $book.'/Fn123_test';
    $nodeId = $subBook.'_111_aaaa';

    $this->postJson('/api/db/unified-sync', [
        'book'  => $subBook,
        'nodes' => [[
            'book'        => $subBook,
            'startLine'   => 1,
            'chunk_id'    => 0,
            'node_id'     => $nodeId,
            'content'     => '<p data-node-id="'.$nodeId.'">pasted footnote text</p>',
            'hyperlights' => [],
            'hypercites'  => [],
            'footnotes'   => [],
        ]],
    ])
        ->assertStatus(200)
        ->assertJson(['success' => true]);

    $lib = \Illuminate\Support\Facades\DB::table('library')->where('book', $subBook)->first();
    expect($lib)->not->toBeNull();
    expect($lib->type)->toBe('sub_book');
    expect($lib->creator)->toBe($user->name);
    expect($lib->visibility)->toBe('private'); // footnote sub-book inherits parent visibility

    expect(\Illuminate\Support\Facades\DB::table('nodes')->where('book', $subBook)->count())->toBe(1);
});

test('POST /api/db/unified-sync does not register a sub-book under a foreign book', function () {
    $owner = $this->apiUser();
    $book = $this->makeBook($owner); // admin-seeded, owned by someone else
    $this->loginUser();              // attacker: different authenticated user
    $subBook = $book.'/Fn999_evil';

    $this->postJson('/api/db/unified-sync', [
        'book'  => $subBook,
        'nodes' => [[
            'book'      => $subBook,
            'startLine' => 1,
            'chunk_id'  => 0,
            'node_id'   => $subBook.'_222_bbbb',
            'content'   => '<p>not yours</p>',
        ]],
    ]);

    $admin = \Illuminate\Support\Facades\DB::connection('pgsql_admin');
    expect($admin->table('library')->where('book', $subBook)->exists())->toBeFalse();
    expect($admin->table('nodes')->where('book', $subBook)->count())->toBe(0);
});

test('POST /api/db/unified-sync creates a TOP-LEVEL library row whose create handshake never landed', function () {
    // A new book is created optimistically client-side and announced by ONE
    // POST to /db/library/bulk-create. When that failed (a 429 from the shared
    // throttle bucket, nested-authoring-stress e2e 2026-11-09) the client
    // re-queued the row + nodes through unified-sync — which could not create a
    // top-level row (SubBookRegistrar only registers sub-books, the library arm
    // firstOrFail()s), so every later save 500'd "Book not found".
    $user = $this->loginUser();
    $book = 'apitest_'.\Illuminate\Support\Str::random(12);
    $nodeId = $book.'_111_aaaa';

    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            'book'      => $book,
            'startLine' => 100,
            'chunk_id'  => 0,
            'node_id'   => $nodeId,
            'content'   => '<h1 id="100" data-node-id="'.$nodeId.'">Untitled</h1>',
        ]],
        // A pending new book's sync carries the record WITHOUT a timestamp.
        'library' => ['book' => $book, 'title' => 'Untitled', 'visibility' => 'private'],
    ])
        ->assertStatus(200)
        ->assertJson(['success' => true, 'library_created' => true]);

    // Default connection: the request's writes sit inside RefreshDatabase's open
    // transaction, invisible to pgsql_admin until commit.
    $lib = \Illuminate\Support\Facades\DB::table('library')->where('book', $book)->first();
    expect($lib)->not->toBeNull();
    expect($lib->creator)->toBe($user->name);   // server-determined, not from the payload
    expect((int) $lib->timestamp)->toBeGreaterThan(0);
    expect(\Illuminate\Support\Facades\DB::table('nodes')->where('book', $book)->count())->toBe(1);

    // Once the row exists the self-heal is inert.
    $this->postJson('/api/db/unified-sync', [
        'book'    => $book,
        'library' => ['book' => $book, 'title' => 'Renamed'],
    ])
        ->assertStatus(200)
        ->assertJson(['success' => true, 'library_created' => false]);
});

test('POST /api/db/unified-sync never claims an EXISTING top-level book it cannot see', function () {
    // Someone else's private book is invisible under RLS — the existence probe
    // must not read that as "missing" and mint a row over it.
    $owner = $this->apiUser();
    $book = $this->makeBook($owner, ['visibility' => 'private']);
    $this->loginUser();

    $this->postJson('/api/db/unified-sync', [
        'book'    => $book,
        'library' => ['book' => $book, 'title' => 'mine now'],
    ])->assertJsonMissing(['library_created' => true]);

    $lib = \Illuminate\Support\Facades\DB::connection('pgsql_admin')->table('library')->where('book', $book)->first();
    expect($lib->creator)->toBe($owner->name);
    expect($lib->title)->not->toBe('mine now');
});

test('POST /api/db/unified-sync derives plainText from content on the bulk path (embedding source)', function () {
    // The client never sends plainText (not in the PublicNode wire shape). unified-sync
    // routes nodes through bulkTargetedUpsert, which must derive plainText = strip_tags(content)
    // like upsert() does — otherwise plainText lands NULL and QueueBookEmbeddings (which filters
    // `plainText IS NOT NULL AND length >= 20`) never embeds the node.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $nodeId = $book.'_100_aaaa';

    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            'book'        => $book,
            'startLine'   => 1,
            'chunk_id'    => 0,
            'node_id'     => $nodeId,
            'content'     => '<h1 data-node-id="'.$nodeId.'">The New International Economic Order</h1>',
            'hyperlights' => [],
            'hypercites'  => [],
            'footnotes'   => [],
            // NOTE: no plainText sent — mirrors the real client payload.
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    // Read on the default connection (inside the RefreshDatabase transaction) — the row
    // was written there; pgsql_admin is a separate connection and can't see it yet.
    $node = \Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('node_id', $nodeId)->first();

    expect($node)->not->toBeNull();
    expect($node->plainText)->toBe('The New International Economic Order');
});

test('POST /api/db/nodes/upsert treats a client plainText of \'\' as missing and derives', function () {
    // The paste lanes POST raw IDB rows to the nuclear upsert, and those rows can
    // carry plainText = '' (the import lanes minted '' as a default for months).
    // plainTextFor must treat '' as a HOLE, not a value — preserving it was how
    // holes survived the 2026-08 IS NULL-only backfill and stayed invisible to
    // FTS and embeddings forever.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $nodeId = $book.'_100_aaaa';

    $this->postJson('/api/db/nodes/upsert', [
        'book' => $book,
        'data' => [[
            'book'      => $book,
            'startLine' => 1,
            'chunk_id'  => 0,
            'node_id'   => $nodeId,
            'content'   => '<p data-node-id="'.$nodeId.'">Derived, not empty</p>',
            'plainText' => '', // the hole being echoed back
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    $node = \Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('node_id', $nodeId)->first();
    expect($node->plainText)->toBe('Derived, not empty');
});

test('POST /api/db/nodes/upsert preserves a NON-empty client plainText (crafted lanes)', function () {
    // Some plainText legitimately differs from strip_tags(content): home-book
    // library cards store the citation text while content is the full card HTML,
    // and citation-review nodes store crafted "Verdict:" summaries. Clients echo
    // those rows back through the paste lanes — this pins that a non-empty client
    // value survives, so nobody "upgrades" plainTextFor to always-derive.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $nodeId = $book.'_100_bbbb';

    $this->postJson('/api/db/nodes/upsert', [
        'book' => $book,
        'data' => [[
            'book'      => $book,
            'startLine' => 1,
            'chunk_id'  => 0,
            'node_id'   => $nodeId,
            'content'   => '<div class="library-card"><span>Card furniture</span></div>',
            'plainText' => 'Author, Title (2020) — the crafted citation text',
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    $node = \Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('node_id', $nodeId)->first();
    expect($node->plainText)->toBe('Author, Title (2020) — the crafted citation text');
});

/* ─── layer-3 reconciliation: post-write node count in the envelope ── */

test('unified-sync: a node-bearing sync returns server_node_count; a library-only sync returns null', function () {
    // The client's only proof the server took a write is this envelope — a 200 that
    // silently dropped rows is invisible (prod 2026-11-01). Node-bearing responses
    // carry the book's post-write count so serverSync/countReconcile can compare it
    // against local IDB once the queue drains.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    $mk = fn (int $line) => [
        'book' => $book, 'startLine' => $line, 'chunk_id' => 0, 'node_id' => $book.'_'.$line.'_n',
        'content' => '<p id="'.$line.'">n'.$line.'</p>',
        'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
    ];

    $this->postJson('/api/db/unified-sync', ['book' => $book, 'nodes' => [$mk(100), $mk(200)]])
        ->assertStatus(200)
        ->assertJsonPath('server_node_count', 2);

    // One more node → count advances with the write it describes.
    $this->postJson('/api/db/unified-sync', ['book' => $book, 'nodes' => [$mk(300)]])
        ->assertStatus(200)
        ->assertJsonPath('server_node_count', 3);

    // Library-only syncs say nothing about node state — null, not a count.
    $this->postJson('/api/db/unified-sync', [
        'book' => $book, 'library' => ['book' => $book, 'title' => 'T'],
    ])
        ->assertStatus(200)
        ->assertJsonPath('server_node_count', null);
});

test('nodes/upsert (the paste full-book replace) returns server_node_count', function () {
    // The nuclear path bypasses unified-sync, so it must carry the count itself —
    // without it the client watchdog compared the pasted IDB against the PRE-paste
    // count from the preceding select-all-delete sync and flared "local 36, server 1"
    // while Postgres held all 36 (prod 2026-11-07, /privacy).
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    $mk = fn (int $line) => [
        'book' => $book, 'startLine' => $line, 'chunk_id' => 0, 'node_id' => $book.'_'.$line.'_u',
        'content' => '<p id="'.$line.'">n'.$line.'</p>',
    ];

    $this->postJson('/api/db/nodes/upsert', ['book' => $book, 'data' => [$mk(100), $mk(200), $mk(300)]])
        ->assertStatus(200)
        ->assertJsonPath('server_node_count', 3);
});

test('unified-sync: a node write REFUSED for a non-owner returns no server_node_count', function () {
    // prod 2026-12-04: an admin had someone else's book open; the read-mode footnote
    // heal pushed nodes, bulkTargetedUpsert refused them (book_not_owned) and the
    // envelope still echoed the book's count — which a reconvert had just zeroed — so
    // the client reported "local 584, server 0" as the server losing its writes. A
    // count describing a write that never happened must not be sent.
    $owner = $this->apiUser();
    $book = $this->makeBook($owner, ['visibility' => 'public']);
    $this->loginUser();

    $res = $this->postJson('/api/db/unified-sync', ['book' => $book, 'nodes' => [[
        'book' => $book, 'startLine' => 100, 'chunk_id' => 0, 'node_id' => $book.'_100_n',
        'content' => '<p id="100">n</p>', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
    ]]]);

    $res->assertStatus(200)
        ->assertJsonPath('server_node_count', null)
        ->assertJsonPath('results.nodes.denied_books', [$book]);
    expect(\App\Models\PgNode::where('book', $book)->count())->toBe(0);
});

test('unified-sync: no server_node_count while a (re)conversion of the book is in flight', function () {
    // BookReconverter::queue clears the book's nodes at ENQUEUE; until the job writes
    // the new ones the row count is a progress figure, not an end state to reconcile.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $dir = resource_path("markdown/{$book}");
    \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
    \Illuminate\Support\Facades\File::put("{$dir}/progress.json", json_encode([
        'status' => 'processing', 'updated_at' => now()->toIso8601String(),
    ]));

    try {
        $this->postJson('/api/db/unified-sync', ['book' => $book, 'nodes' => [[
            'book' => $book, 'startLine' => 100, 'chunk_id' => 0, 'node_id' => $book.'_100_n',
            'content' => '<p id="100">n</p>', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]]])
            ->assertStatus(200)
            ->assertJsonPath('server_node_count', null);

        // Finished conversion → the count is an end state again.
        \Illuminate\Support\Facades\File::put("{$dir}/progress.json", json_encode([
            'status' => 'completed', 'updated_at' => now()->toIso8601String(),
        ]));
        $this->postJson('/api/db/unified-sync', ['book' => $book, 'nodes' => [[
            'book' => $book, 'startLine' => 200, 'chunk_id' => 0, 'node_id' => $book.'_200_n',
            'content' => '<p id="200">n</p>', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]]])
            ->assertStatus(200)
            ->assertJsonPath('server_node_count', 2);
    } finally {
        \Illuminate\Support\Facades\File::deleteDirectory($dir);
    }
});

/* ─── node deletes are by identity, not by address ────────────────── */
//
// A startLine is a positional slot a later write can re-occupy: the paste path's
// nuclear upsert replaces a whole book, minting NEW node_ids at the startLines the
// old nodes held, and a trailing editor sync batch still carrying deletions of the
// OLD nodes then arrives referencing those startLines. Deleting by startLine alone
// killed 23 of 29 just-pasted /terms nodes on prod (2026-11-01) while every client
// batch reported `synced`. batchDelete must honour the node_id each delete item
// carries: wrong identity → no-op (logged), matching or NULL-stored identity → delete.

test('unified-sync: a stale positional delete (old node_id) does NOT delete the new node at that startLine', function () {
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $newId = $book.'_200_new';

    // The nuclear paste left a NEW node at startLine 300.
    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            'book' => $book, 'startLine' => 300, 'chunk_id' => 0, 'node_id' => $newId,
            'content' => '<p data-node-id="'.$newId.'">freshly pasted paragraph</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    // The trailing editor batch deletes the OLD node that used to live at 300.
    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            '_action' => 'delete',
            'book' => $book, 'startLine' => 300, 'chunk_id' => 0,
            'node_id' => $book.'_100_old', // the node the client actually means — long gone
            'content' => '', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    expect(\Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('node_id', $newId)->exists())->toBeTrue();
});

test('unified-sync: a delete whose node_id matches the stored row deletes it', function () {
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $nodeId = $book.'_300_live';

    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            'book' => $book, 'startLine' => 300, 'chunk_id' => 0, 'node_id' => $nodeId,
            'content' => '<p data-node-id="'.$nodeId.'">to be deleted</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200);

    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            '_action' => 'delete',
            'book' => $book, 'startLine' => 300, 'chunk_id' => 0, 'node_id' => $nodeId,
            'content' => '', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    expect(\Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('startLine', 300)->exists())->toBeFalse();
});

test('unified-sync: a delete WITHOUT node_id falls back to startLine (legacy clients)', function () {
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);
    $nodeId = $book.'_400_x';

    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            'book' => $book, 'startLine' => 400, 'chunk_id' => 0, 'node_id' => $nodeId,
            'content' => '<p data-node-id="'.$nodeId.'">legacy-deletable</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200);

    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            '_action' => 'delete',
            'book' => $book, 'startLine' => 400, 'chunk_id' => 0,
            'content' => '', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    expect(\Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('startLine', 400)->exists())->toBeFalse();
});

test('unified-sync: a delete with node_id removes a pre-node_id row (stored node_id NULL)', function () {
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    // Seed a legacy row: no node_id in the payload → stored node_id is NULL.
    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            'book' => $book, 'startLine' => 500, 'chunk_id' => 0,
            'content' => '<p id="500">ancient row</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200);

    expect(\Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('startLine', 500)->whereNull('node_id')->exists())->toBeTrue();

    // A modern client deleting it sends ITS idea of the id; NULL-stored rows must
    // still match, or legacy books could never delete nodes again.
    $this->postJson('/api/db/unified-sync', [
        'book'  => $book,
        'nodes' => [[
            '_action' => 'delete',
            'book' => $book, 'startLine' => 500, 'chunk_id' => 0, 'node_id' => $book.'_500_zz',
            'content' => '', 'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])->assertStatus(200)->assertJson(['success' => true]);

    expect(\Illuminate\Support\Facades\DB::table('nodes')
        ->where('book', $book)->where('startLine', 500)->exists())->toBeFalse();
});

/* ─── optimistic-concurrency (base_timestamp) stale guard ─────────── */

test('POST /api/db/unified-sync 409s when base_timestamp is older than the server version', function () {
    // The client loaded the book at version 1000; another device has since advanced the
    // server to 2000. The client's local `timestamp` is bumped to now() on every edit, so
    // the check must key off base_timestamp (the version it loaded), NOT library.timestamp.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    // Establish the server version at 2000 via a library-only sync (no nodes → stale check skipped).
    $this->postJson('/api/db/unified-sync', [
        'book'    => $book,
        'library' => ['book' => $book, 'timestamp' => 2000],
    ])->assertStatus(200);

    $nodeId = $book.'_100_aaaa';
    $this->postJson('/api/db/unified-sync', [
        'book'           => $book,
        'base_timestamp' => 1000,                               // loaded at 1000 (stale)
        'library'        => ['book' => $book, 'timestamp' => 9999], // bumped local ts — must be IGNORED
        'nodes'          => [[
            'book' => $book, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $nodeId,
            'content' => '<p data-node-id="'.$nodeId.'">stale edit</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])
        ->assertStatus(409)
        ->assertJson(['error' => 'STALE_DATA']);
});

test('POST /api/db/unified-sync succeeds when base_timestamp matches the server version, and returns server_timestamp', function () {
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    // Establish the server version at 2000.
    $this->postJson('/api/db/unified-sync', [
        'book'    => $book,
        'library' => ['book' => $book, 'timestamp' => 2000],
    ])->assertStatus(200);

    $nodeId = $book.'_100_aaaa';
    $this->postJson('/api/db/unified-sync', [
        'book'           => $book,
        'base_timestamp' => 2000,                                  // up to date
        'library'        => ['book' => $book, 'timestamp' => 2500],
        'nodes'          => [[
            'book' => $book, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $nodeId,
            'content' => '<p data-node-id="'.$nodeId.'">fresh edit</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])
        ->assertStatus(200)
        ->assertJson(['success' => true])
        ->assertJsonPath('server_timestamp', 2500); // max(existing 2000, sent 2500), returned for the client to re-base
});

/* ─── lost-ACK self-conflict tokens (sync_token / server_sync_token) ── */

test('POST /api/db/unified-sync stores sync_token on the library write and echoes it in the stale 409', function () {
    // The client stamps every POST with a write id. When the sync sets the library
    // timestamp, the id is stored (library.last_sync_token); a later stale 409 echoes
    // it back so the client can prove the "conflicting" version is its OWN write whose
    // response was lost (the network-blip discard-overlay bug).
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    $this->postJson('/api/db/unified-sync', [
        'book'       => $book,
        'sync_token' => 'tok-lost-write',
        'library'    => ['book' => $book, 'timestamp' => 2000],
    ])->assertStatus(200);

    expect(\Illuminate\Support\Facades\DB::table('library')->where('book', $book)->value('last_sync_token'))
        ->toBe('tok-lost-write');

    $nodeId = $book.'_100_aaaa';
    $this->postJson('/api/db/unified-sync', [
        'book'           => $book,
        'sync_token'     => 'tok-retry',
        'base_timestamp' => 1000, // lagging base — the lost write's response never advanced it
        'library'        => ['book' => $book, 'timestamp' => 9999],
        'nodes'          => [[
            'book' => $book, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $nodeId,
            'content' => '<p data-node-id="'.$nodeId.'">edit after the lost write</p>',
            'hyperlights' => [], 'hypercites' => [], 'footnotes' => [],
        ]],
    ])
        ->assertStatus(409)
        ->assertJson(['error' => 'STALE_DATA'])
        ->assertJsonPath('server_sync_token', 'tok-lost-write');
});

test('POST /api/db/unified-sync does NOT re-stamp the token when the existing timestamp is newer', function () {
    // The library upsert never downgrades a newer existing timestamp. The token must
    // only ever label a timestamp the write actually produced — stamping it on someone
    // else's newer version would let a later 409 wrongly self-recover and clobber it.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    $this->postJson('/api/db/unified-sync', [
        'book'       => $book,
        'sync_token' => 'tok-current-version',
        'library'    => ['book' => $book, 'timestamp' => 2000],
    ])->assertStatus(200);

    // A lagging write (older timestamp) is preserved-over, so its token must not stick.
    $this->postJson('/api/db/unified-sync', [
        'book'       => $book,
        'sync_token' => 'tok-lagging-write',
        'library'    => ['book' => $book, 'timestamp' => 1000],
    ])->assertStatus(200);

    $row = \Illuminate\Support\Facades\DB::table('library')->where('book', $book)->first();
    expect($row->timestamp)->toBe(2000);
    expect($row->last_sync_token)->toBe('tok-current-version');
});

/* ─── footnote upsert ─────────────────────────────────────────────── */

test('POST /api/db/footnotes/upsert registers sub-book library rows (paste import path)', function () {
    // Paste import's initial upload syncs footnote records; the sub-book library
    // row must be created alongside (mirrors DbHyperlightController::upsert) so
    // later node syncs for the footnote's sub-book pass the nodes RLS policy.
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app', 'visibility' => 'private']);

    $this->postJson('/api/db/footnotes/upsert', [
        'book' => $book,
        'data' => [
            ['footnoteId' => 'Fn123_test', 'content' => '<p>first note</p>'],
            ['footnoteId' => 'Fn456_test', 'content' => '<p>second note</p>'],
        ],
    ])
        ->assertStatus(200)
        ->assertJson(['success' => true]);

    foreach (['Fn123_test', 'Fn456_test'] as $fnId) {
        $lib = \Illuminate\Support\Facades\DB::table('library')->where('book', $book.'/'.$fnId)->first();
        expect($lib)->not->toBeNull();
        expect($lib->type)->toBe('sub_book');
        expect($lib->creator)->toBe($user->name);
        expect($lib->visibility)->toBe('private');
    }
});

/* ─── beacon sync ─────────────────────────────────────────────────── */

test('POST /api/db/sync/beacon stamps sync_token only when its timestamp becomes the clock', function () {
    // The beacon never sees its response, so its library write MUST be token-labelled
    // for the next session's 409 to self-recover — but only when the beacon's timestamp
    // actually won (the preserved-newer branch must not steal the label).
    $user = $this->loginUser();
    $book = $this->makeBook($user, ['via' => 'app']);

    $beacon = fn (int $ts, string $token) => $this->postJson('/api/db/sync/beacon', [
        'book'       => $book,
        'sync_token' => $token,
        'updates'    => [
            'nodes' => [], 'hyperlights' => [], 'hypercites' => [],
            'library' => ['book' => $book, 'timestamp' => $ts],
        ],
        'deletions'  => ['nodes' => [], 'hyperlights' => []],
    ]);

    $beacon(2000, 'tok-beacon-write')->assertStatus(204); // beacon replies no-content
    expect(\Illuminate\Support\Facades\DB::table('library')->where('book', $book)->value('last_sync_token'))
        ->toBe('tok-beacon-write');

    // Older timestamp → preserved-over → the current version keeps its own label.
    $beacon(1000, 'tok-lagging-beacon')->assertStatus(204);
    $row = \Illuminate\Support\Facades\DB::table('library')->where('book', $book)->first();
    expect($row->timestamp)->toBe(2000);
    expect($row->last_sync_token)->toBe('tok-beacon-write');
});

test('POST /api/db/sync/beacon requires an author', function () {
    $this->assertApiError($this->postJson('/api/db/sync/beacon', ['book' => 'x']), 401);
});

test('POST /api/db/sync/beacon 422s on a malformed payload', function () {
    $this->loginUser();
    // book required + updates/deletions must be arrays — omit them.
    $this->assertApiError($this->postJson('/api/db/sync/beacon', []), 422);
});
