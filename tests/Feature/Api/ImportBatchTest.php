<?php

/**
 * Import batches: the API + service behind the import-queue widget.
 *
 * Invariants pinned here:
 *  - POST /api/import-batches creates the batch + items (pending_upload) and,
 *    with auto_shelf, the shelf — all RLS-owned by the caller.
 *  - GET /api/my-imports is RLS-scoped (a stranger sees nothing of yours) and
 *    overlays each queued/processing item with its live progress.json state,
 *    lazily persisting terminal statuses observed in the file (belt-and-braces
 *    for a missed worker hook).
 *  - notify/dismiss/updateItem on someone else's batch → 404 (RLS matches 0 rows).
 *  - updateItem only allows pending_upload → upload_failed.
 *  - POST /import-file with import_batch_id flips the matching item to queued;
 *    a forged batch id is ignored (import proceeds standalone).
 *  - ImportBatches::onJobTerminal (worker context, pgsql_admin): flips the item,
 *    adds completed books to the batch shelf, and sends ONE batch email when the
 *    last item lands (completed_notified_at idempotency).
 *
 * Seeding recipe follows SubBookVisibilityApiTest: admin-connection fixtures are
 * committed outside the test transaction, so cleanup happens in beforeEach (an
 * afterEach admin delete can deadlock against the open RefreshDatabase
 * transaction); default-connection writes are asserted via the default connection.
 */

use App\Models\ImportBatch;
use App\Models\ImportItem;
use App\Services\DocumentImport\ImportBatches;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\SeedsRlsFixtures;

uses(SeedsRlsFixtures::class);

function importBatchCleanup(): void
{
    $admin = DB::connection('pgsql_admin');
    $batchIds = $admin->table('import_batches')->where('label', 'like', 'batchtest%')->pluck('id');
    if ($batchIds->isNotEmpty()) {
        $admin->table('import_items')->whereIn('batch_id', $batchIds)->delete();
        $admin->table('import_batches')->whereIn('id', $batchIds)->delete();
    }
    $shelfIds = $admin->table('shelves')->where('name', 'like', 'batchtest%')->pluck('id');
    if ($shelfIds->isNotEmpty()) {
        $admin->table('shelf_items')->whereIn('shelf_id', $shelfIds)->delete();
        $admin->table('shelves')->whereIn('id', $shelfIds)->delete();
    }
    $admin->table('library')->where('book', 'like', 'batchtest\_%')->delete();
    $admin->table('users')->where('email', 'like', 'batch\_%@test.local')->delete();

    foreach (glob(resource_path('markdown/batchtest_*')) ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
}

beforeEach(fn () => importBatchCleanup());

afterEach(function () {
    DB::statement("SELECT set_config('app.current_user', '', false)");
    DB::statement("SELECT set_config('app.current_token', '', false)");
    foreach (glob(resource_path('markdown/batchtest_*')) ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
});

function batchPayload(int $n = 2, array $overrides = []): array
{
    $items = [];
    for ($i = 0; $i < $n; $i++) {
        $items[] = ['book' => 'batchtest_' . Str::random(10), 'title' => "Doc {$i}", 'filename' => "doc{$i}.pdf"];
    }

    return array_merge([
        'label' => 'batchtest ' . Str::random(6),
        'source' => 'files',
        'auto_shelf' => false,
        'items' => $items,
    ], $overrides);
}

/* ----------------  create  ---------------- */

test('creating a batch with auto_shelf creates batch, items and shelf', function () {
    $user = $this->seedUser(['email' => 'batch_owner@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(3, ['auto_shelf' => true, 'source' => 'folder']);
    $resp = $this->postJson('/api/import-batches', $payload);

    $resp->assertStatus(201)->assertJsonStructure(['id', 'shelf' => ['id', 'name', 'slug']]);

    $batch = ImportBatch::find($resp->json('id'));
    expect($batch)->not->toBeNull()
        ->and($batch->creator)->toBe($user->name)
        ->and($batch->shelf_id)->toBe($resp->json('shelf.id'))
        ->and($batch->items)->toHaveCount(3);
    expect($batch->items->pluck('status')->unique()->all())->toBe(['pending_upload']);

    $shelf = DB::table('shelves')->where('id', $batch->shelf_id)->first();
    expect($shelf->creator)->toBe($user->name)
        ->and($shelf->visibility)->toBe('private');
});

test('creating a batch without auto_shelf creates no shelf', function () {
    $user = $this->seedUser(['email' => 'batch_noshelf@test.local']);
    $this->actingAs($user);

    $resp = $this->postJson('/api/import-batches', batchPayload(2));

    $resp->assertStatus(201);
    expect($resp->json('shelf'))->toBeNull()
        ->and(ImportBatch::find($resp->json('id'))->shelf_id)->toBeNull();
});

test('batch create validates item book ids and caps size', function () {
    $user = $this->seedUser(['email' => 'batch_valid@test.local']);
    $this->actingAs($user);

    $bad = batchPayload(1);
    $bad['items'][0]['book'] = '../evil';
    $this->postJson('/api/import-batches', $bad)->assertStatus(422);

    $this->postJson('/api/import-batches', batchPayload(0))->assertStatus(422);
});

/* ----------------  explicit shelf_id (maintainer shelf-import drop)  ---------------- */

/** Seed a committed shelf on pgsql_admin (visible to the controller's admin-connection lookup). */
function seedAdminShelf(string $creator, string $visibility = 'public'): string
{
    $shelfId = (string) Str::uuid();
    DB::connection('pgsql_admin')->table('shelves')->insert([
        'id' => $shelfId, 'creator' => $creator, 'name' => 'batchtest target ' . Str::random(4),
        'slug' => 'batchtest-target-' . Str::random(4), 'visibility' => $visibility,
        'default_sort' => 'recent', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $shelfId;
}

test('admin can target any existing shelf via shelf_id and no new shelf is created', function () {
    $systemUser = $this->seedUser(['email' => 'batch_sysowner@test.local']);
    $shelfId = seedAdminShelf($systemUser->name);

    $admin = $this->seedUser(['email' => 'batch_admin@test.local', 'is_admin' => true]);
    $this->actingAs($admin);

    $before = DB::connection('pgsql_admin')->table('shelves')->count();
    $resp = $this->postJson('/api/import-batches', batchPayload(2, ['shelf_id' => $shelfId]));

    $resp->assertStatus(201);
    expect($resp->json('shelf.id'))->toBe($shelfId)
        ->and(ImportBatch::find($resp->json('id'))->shelf_id)->toBe($shelfId)
        ->and(DB::connection('pgsql_admin')->table('shelves')->count())->toBe($before);
});

test('a shelf owner can target their own shelf via shelf_id', function () {
    $owner = $this->seedUser(['email' => 'batch_shelfown@test.local']);
    $shelfId = seedAdminShelf($owner->name, 'private');
    $this->actingAs($owner);

    $resp = $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => $shelfId]));
    $resp->assertStatus(201);
    expect(ImportBatch::find($resp->json('id'))->shelf_id)->toBe($shelfId);
});

test('a stranger targeting someone else\'s shelf_id gets 404 and no batch is created', function () {
    $victim = $this->seedUser(['email' => 'batch_victim@test.local']);
    $shelfId = seedAdminShelf($victim->name);

    $attacker = $this->seedUser(['email' => 'batch_shelfatk@test.local']);
    $this->actingAs($attacker);

    $payload = batchPayload(1, ['shelf_id' => $shelfId]);
    $this->postJson('/api/import-batches', $payload)->assertStatus(404);
    expect(ImportBatch::where('label', $payload['label'])->exists())->toBeFalse();
});

test('unknown, malformed, or auto_shelf-combined shelf_id is refused', function () {
    $admin = $this->seedUser(['email' => 'batch_admin2@test.local', 'is_admin' => true]);
    $this->actingAs($admin);

    $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => (string) Str::uuid()]))
        ->assertStatus(404);
    $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => 'not-a-uuid']))
        ->assertStatus(422);

    $shelfId = seedAdminShelf($admin->name);
    $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => $shelfId, 'auto_shelf' => true]))
        ->assertStatus(422);
});

/* ----------------  my-imports  ---------------- */

test('my-imports is RLS-scoped to the caller', function () {
    $owner = $this->seedUser(['email' => 'batch_a@test.local']);
    $this->actingAs($owner);
    $created = $this->postJson('/api/import-batches', batchPayload(2))->assertStatus(201);

    $mine = $this->getJson('/api/my-imports');
    $mine->assertStatus(200);
    expect(collect($mine->json('batches'))->pluck('id'))->toContain($created->json('id'));

    $stranger = $this->seedUser(['email' => 'batch_b@test.local']);
    $this->actingAs($stranger);
    $theirs = $this->getJson('/api/my-imports');
    $theirs->assertStatus(200);
    expect(collect($theirs->json('batches'))->pluck('id'))->not->toContain($created->json('id'));
});

test('my-imports overlays live progress.json onto queued items and lazily persists terminal states', function () {
    $user = $this->seedUser(['email' => 'batch_overlay@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(2);
    $bookA = $payload['items'][0]['book'];
    $bookB = $payload['items'][1]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    // Simulate both uploads dispatched (the /import-file linking step).
    ImportItem::where('batch_id', $batchId)->update(['status' => 'queued']);

    // Book A is mid-OCR; book B's job finished but the worker hook was missed.
    File::ensureDirectoryExists(resource_path("markdown/{$bookA}"));
    File::put(resource_path("markdown/{$bookA}/progress.json"), json_encode([
        'status' => 'processing', 'percent' => 42, 'stage' => 'ocr',
        'detail' => 'Reading pages with OCR...', 'updated_at' => now()->toIso8601String(),
    ]));
    File::ensureDirectoryExists(resource_path("markdown/{$bookB}"));
    File::put(resource_path("markdown/{$bookB}/progress.json"), json_encode([
        'status' => 'complete', 'percent' => 100, 'stage' => 'complete',
        'detail' => 'Import complete', 'updated_at' => now()->toIso8601String(),
    ]));

    $resp = $this->getJson('/api/my-imports')->assertStatus(200);
    $batch = collect($resp->json('batches'))->firstWhere('id', $batchId);
    $items = collect($batch['items']);

    $rowA = $items->firstWhere('book', $bookA);
    expect($rowA['status'])->toBe('processing')
        ->and($rowA['percent'])->toBe(42)
        ->and($rowA['stage'])->toBe('ocr');

    $rowB = $items->firstWhere('book', $bookB);
    expect($rowB['status'])->toBe('complete');
    // Lazy persistence: the DB row was flipped, not just the response.
    expect(ImportItem::where('batch_id', $batchId)->where('book', $bookB)->value('status'))->toBe('complete');

    expect($batch['counts']['processing'])->toBe(1)
        ->and($batch['counts']['complete'])->toBe(1);
});

test('my-imports reports queue position when nothing of yours is processing', function () {
    $user = $this->seedUser(['email' => 'batch_queuepos@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(1);
    $book = $payload['items'][0]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');
    ImportItem::where('batch_id', $batchId)->update(['status' => 'queued']);

    File::ensureDirectoryExists(resource_path("markdown/{$book}"));
    File::put(resource_path("markdown/{$book}/progress.json"), json_encode([
        'status' => 'queued', 'percent' => 0, 'stage' => 'queued',
        'detail' => 'Waiting to start...', 'updated_at' => now()->toIso8601String(),
    ]));

    // Two strangers' jobs sit ahead of ours on the default queue, ours last.
    // (Clear residue first — committed job rows from earlier runs would inflate the count.)
    DB::table('jobs')->where('queue', 'default')->delete();
    DB::table('jobs')->insert([
        ['queue' => 'default', 'payload' => json_encode(['displayName' => 'X', 'data' => 'other_book_one']), 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()],
        ['queue' => 'default', 'payload' => json_encode(['displayName' => 'X', 'data' => 'other_book_two']), 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()],
        ['queue' => 'default', 'payload' => json_encode(['displayName' => 'X', 'data' => $book]), 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()],
    ]);

    $resp = $this->getJson('/api/my-imports')->assertStatus(200);
    expect($resp->json('queue.jobs_ahead'))->toBe(2)
        ->and($resp->json('queue.waiting_for_turn'))->toBeTrue();
});

/* ----------------  notify / dismiss / updateItem  ---------------- */

test('notify and dismiss are owner-only (404 for strangers) and dismiss hides the batch', function () {
    $owner = $this->seedUser(['email' => 'batch_own2@test.local']);
    $this->actingAs($owner);
    $batchId = $this->postJson('/api/import-batches', batchPayload(1))->assertStatus(201)->json('id');

    $stranger = $this->seedUser(['email' => 'batch_str2@test.local']);
    $this->actingAs($stranger);
    $this->postJson("/api/import-batches/{$batchId}/notify")->assertStatus(404);
    $this->postJson("/api/import-batches/{$batchId}/dismiss")->assertStatus(404);

    $this->actingAs($owner);
    $this->postJson("/api/import-batches/{$batchId}/notify")->assertStatus(200);
    expect(ImportBatch::find($batchId)->notify_email)->toBeTrue();

    $this->postJson("/api/import-batches/{$batchId}/dismiss")->assertStatus(200);
    $resp = $this->getJson('/api/my-imports')->assertStatus(200);
    expect(collect($resp->json('batches'))->pluck('id'))->not->toContain($batchId);
});

test('updateItem only allows pending_upload to upload_failed', function () {
    $user = $this->seedUser(['email' => 'batch_item@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(1);
    $book = $payload['items'][0]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    $this->patchJson("/api/import-batches/{$batchId}/items/{$book}", [
        'status' => 'upload_failed', 'error' => 'network died',
    ])->assertStatus(200);
    expect(ImportItem::where('batch_id', $batchId)->where('book', $book)->value('status'))->toBe('upload_failed');

    // No longer pending → repeat is a 404; and only upload_failed is accepted.
    $this->patchJson("/api/import-batches/{$batchId}/items/{$book}", [
        'status' => 'upload_failed',
    ])->assertStatus(404);
    $this->patchJson("/api/import-batches/{$batchId}/items/{$book}", [
        'status' => 'complete',
    ])->assertStatus(422);
});

/* ----------------  /import-file linking  ---------------- */

test('import-file with import_batch_id flips the matching item to queued', function () {
    Queue::fake();
    $user = $this->seedUser(['email' => 'batch_link@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(1);
    $book = $payload['items'][0]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    $this->post('/import-file', [
        'book' => $book,
        'title' => 'Linked Doc',
        'import_batch_id' => $batchId,
        'markdown_file' => [UploadedFile::fake()->createWithContent('doc.md', "# Hello\n\nBody.")],
    ], ['Accept' => 'application/json'])->assertStatus(200);

    expect(ImportItem::where('batch_id', $batchId)->where('book', $book)->value('status'))->toBe('queued');
});

test('an upload that lands after the client gave up on it still links — the server having it wins', function () {
    // e2e 2026-11-29: the uploader's fetch rejected ("Failed to fetch") while
    // /import-file was still running; its upload_failed PATCH landed first, the
    // link matched no pending row, and a dispatched-and-completed import read
    // "Failed to fetch" in the widget forever (and never reached the shelf).
    Queue::fake();
    $user = $this->seedUser(['email' => 'batch_late_link@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(1);
    $book = $payload['items'][0]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    $this->patchJson("/api/import-batches/{$batchId}/items/{$book}", [
        'status' => 'upload_failed', 'error' => 'Failed to fetch',
    ])->assertStatus(200);

    $this->post('/import-file', [
        'book' => $book,
        'title' => 'Late Doc',
        'import_batch_id' => $batchId,
        'markdown_file' => [UploadedFile::fake()->createWithContent('doc.md', "# Hello\n\nBody.")],
    ], ['Accept' => 'application/json'])->assertStatus(200);

    $item = ImportItem::where('batch_id', $batchId)->where('book', $book)->first();
    expect($item->status)->toBe('queued')
        ->and($item->error)->toBeNull();
});

test('a forged import_batch_id is ignored and the import still succeeds', function () {
    Queue::fake();
    $owner = $this->seedUser(['email' => 'batch_forge_own@test.local']);
    $this->actingAs($owner);
    $payload = batchPayload(1);
    $foreignBook = $payload['items'][0]['book'];
    $foreignBatch = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    $attacker = $this->seedUser(['email' => 'batch_forge_atk@test.local']);
    $this->actingAs($attacker);
    $this->post('/import-file', [
        'book' => $foreignBook,
        'title' => 'Hijack attempt',
        'import_batch_id' => $foreignBatch,
        'markdown_file' => [UploadedFile::fake()->createWithContent('doc.md', "# Hi\n\nBody.")],
    ], ['Accept' => 'application/json'])->assertStatus(200);

    // RLS: the attacker's request cannot see/update the owner's item. The rows
    // live in the (uncommitted) test transaction, so read them back through the
    // DEFAULT connection under the OWNER's RLS context — pgsql_admin can't see them.
    DB::statement("SELECT set_config('app.current_user', ?, false)", [$owner->name]);
    expect(
        DB::table('import_items')
            ->where('batch_id', $foreignBatch)->where('book', $foreignBook)->value('status')
    )->toBe('pending_upload');
});

/* ----------------  no item is left on "Uploading…" forever  ---------------- */

test('a refused upload marks its batch item upload_failed with the reason', function () {
    // Prod 2026-11-13: a saved web page (1511321.html) tripped the HTML <script>
    // gate, /import-file 422'd, and the single-form card never reports failures
    // — the widget sat on "Uploading…" for days.
    Queue::fake();
    $user = $this->seedUser(['email' => 'batch_refused@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(1);
    $book = $payload['items'][0]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    $this->post('/import-file', [
        'book' => $book,
        'title' => 'Saved page',
        'import_batch_id' => $batchId,
        'markdown_file' => [UploadedFile::fake()->createWithContent('page.html', '<html><body><script>x()</script><p>Hi</p></body></html>')],
    ], ['Accept' => 'application/json'])->assertStatus(422);

    $item = ImportItem::where('batch_id', $batchId)->where('book', $book)->first();
    expect($item->status)->toBe('upload_failed')
        ->and($item->error)->toContain('File validation failed');
    Queue::assertNothingPushed();
});

test('a request-validation failure marks the batch item upload_failed', function () {
    $user = $this->seedUser(['email' => 'batch_badreq@test.local']);
    $this->actingAs($user);

    $payload = batchPayload(1);
    $book = $payload['items'][0]['book'];
    $batchId = $this->postJson('/api/import-batches', $payload)->assertStatus(201)->json('id');

    // No title → Laravel validation 422 before any import work.
    $this->post('/import-file', [
        'book' => $book,
        'import_batch_id' => $batchId,
        'markdown_file' => [UploadedFile::fake()->createWithContent('doc.md', "# Hi\n\nBody.")],
    ], ['Accept' => 'application/json'])->assertStatus(422);

    expect(ImportItem::where('batch_id', $batchId)->where('book', $book)->value('status'))->toBe('upload_failed');
});

test('my-imports expires a pending_upload whose upload never arrived, but not a batch still uploading', function () {
    $user = $this->seedUser(['email' => 'batch_abandon@test.local']);
    $this->actingAs($user);

    $abandoned = batchPayload(1);
    $abandonedId = $this->postJson('/api/import-batches', $abandoned)->assertStatus(201)->json('id');
    $fresh = batchPayload(1);
    $freshId = $this->postJson('/api/import-batches', $fresh)->assertStatus(201)->json('id');
    $busy = batchPayload(2);
    $busyId = $this->postJson('/api/import-batches', $busy)->assertStatus(201)->json('id');

    // Rows live in the test transaction on the default connection → backdate
    // them there under the owner's RLS context.
    DB::statement("SELECT set_config('app.current_user', ?, false)", [$user->name]);
    $old = now()->subMinutes(ImportBatches::PENDING_UPLOAD_TIMEOUT_MINUTES + 30);
    DB::table('import_items')->whereIn('batch_id', [$abandonedId, $busyId])
        ->update(['created_at' => $old, 'updated_at' => $old]);
    // The busy batch's FIRST item just uploaded — its tail is legitimately waiting.
    DB::table('import_items')->where('batch_id', $busyId)->where('book', $busy['items'][0]['book'])
        ->update(['status' => 'queued', 'updated_at' => now()]);

    $batches = collect($this->getJson('/api/my-imports')->assertStatus(200)->json('batches'))->keyBy('id');

    expect($batches[$abandonedId]['items'][0]['status'])->toBe('upload_failed')
        ->and($batches[$abandonedId]['items'][0]['error'])->toContain('never reached the server')
        ->and($batches[$freshId]['items'][0]['status'])->toBe('pending_upload');
    $busyStatuses = collect($batches[$busyId]['items'])->pluck('status', 'book');
    expect($busyStatuses[$busy['items'][1]['book']])->toBe('pending_upload');
});

/* ----------------  worker terminal hook  ---------------- */

/** Seed a committed (admin-connection) batch so the worker-context service can see it. */
function seedAdminBatch($user, int $items = 2, ?string $shelfId = null, bool $notify = false): array
{
    $admin = DB::connection('pgsql_admin');
    $batchId = (string) Str::uuid();
    $admin->table('import_batches')->insert([
        'id' => $batchId,
        'user_id' => $user->id,
        'creator' => $user->name,
        'label' => 'batchtest worker ' . Str::random(4),
        'source' => 'folder',
        'shelf_id' => $shelfId,
        'notify_email' => $notify,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $books = [];
    for ($i = 0; $i < $items; $i++) {
        $book = 'batchtest_' . Str::random(10);
        $books[] = $book;
        $admin->table('import_items')->insert([
            'id' => (string) Str::uuid(),
            'batch_id' => $batchId,
            'book' => $book,
            'position' => $i,
            'status' => 'processing',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return [$batchId, $books];
}

test('onJobTerminal flips the item, shelves completed books, and emails once when the batch finishes', function () {
    Mail::fake();
    $admin = DB::connection('pgsql_admin');
    $user = $this->seedUser(['email' => 'batch_worker@test.local']);

    $shelfId = (string) Str::uuid();
    $admin->table('shelves')->insert([
        'id' => $shelfId, 'creator' => $user->name, 'name' => 'batchtest shelf ' . Str::random(4),
        'slug' => 'batchtest-shelf-' . Str::random(4), 'visibility' => 'private',
        'default_sort' => 'recent', 'created_at' => now(), 'updated_at' => now(),
    ]);

    [$batchId, $books] = seedAdminBatch($user, 2, $shelfId, notify: true);
    $svc = app(ImportBatches::class);

    $svc->onJobTerminal($books[0], true, null);
    expect($admin->table('import_items')->where('batch_id', $batchId)->where('book', $books[0])->value('status'))->toBe('complete')
        ->and($admin->table('shelf_items')->where('shelf_id', $shelfId)->where('book', $books[0])->exists())->toBeTrue();
    Mail::assertNothingSent(); // one item still live

    $svc->onJobTerminal($books[1], false, 'conversion exploded');
    expect($admin->table('import_items')->where('batch_id', $batchId)->where('book', $books[1])->value('status'))->toBe('failed')
        ->and($admin->table('shelf_items')->where('shelf_id', $shelfId)->where('book', $books[1])->exists())->toBeFalse();
    Mail::assertSent(\App\Mail\ImportBatchCompleteMail::class, 1);

    // Idempotency: a replayed terminal hook can't email twice (item already
    // terminal → early return; completed_notified_at claim guards the rest).
    $svc->onJobTerminal($books[1], false, 'replay');
    Mail::assertSent(\App\Mail\ImportBatchCompleteMail::class, 1);
    expect($admin->table('import_batches')->where('id', $batchId)->value('completed_notified_at'))->not->toBeNull();
});

test('onJobTerminal ignores books that belong to no batch', function () {
    app(ImportBatches::class)->onJobTerminal('batchtest_' . Str::random(10), true, null);
    expect(true)->toBeTrue(); // no exception is the assertion
});

test('derived shelves (Likes, licence-review) refuse an import target, even for their owner', function () {
    $user = $this->loginUser();
    $admin = DB::connection('pgsql_admin');
    foreach ([\App\Services\Shelves\LikesShelf::KIND, \App\Services\Shelves\LicenceReviewShelf::KIND] as $kind) {
        $shelfId = (string) \Illuminate\Support\Str::uuid();
        $admin->table('shelves')->insert([
            'id' => $shelfId, 'creator' => $user->name, 'name' => 'ImportBatch derived ' . $kind,
            'slug' => 'importbatch-derived-' . $kind . '-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(5)),
            'visibility' => 'private', 'default_sort' => 'recent', 'kind' => $kind,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => $shelfId]))->assertStatus(422);

        $admin->table('shelves')->where('id', $shelfId)->delete();
    }
});

test('my-imports links a batch\'s shelf to its archive page when it has one, else the user-page shelf', function () {
    $owner = $this->seedUser(['email' => 'batch_home@test.local']);
    $withArchive = seedAdminShelf($owner->name);
    $plain = seedAdminShelf($owner->name);
    $slug = 'batchtest-archive-' . strtolower(Str::random(6));
    DB::connection('pgsql_admin')->table('archive_sources')->insert([
        'slug' => $slug, 'shelf_id' => $withArchive, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->actingAs($owner);

    try {
        $a = $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => $withArchive]))->assertStatus(201)->json('id');
        $b = $this->postJson('/api/import-batches', batchPayload(1, ['shelf_id' => $plain]))->assertStatus(201)->json('id');

        $batches = collect($this->getJson('/api/my-imports')->assertStatus(200)->json('batches'))->keyBy('id');
        expect($batches[$a]['shelf']['url'])->toBe(url('/a/' . $slug))
            ->and($batches[$b]['shelf']['url'])->toContain('/u/')
            ->and($batches[$b]['shelf']['url'])->toContain('/shelf/');
    } finally {
        DB::connection('pgsql_admin')->table('archive_sources')->where('slug', $slug)->delete();
    }
});

test('a second drop with the same label gets its own shelf, not the first one', function () {
    $user = $this->seedUser(['email' => 'batch_twice@test.local']);
    $this->actingAs($user);

    $payload = fn () => batchPayload(1, ['auto_shelf' => true, 'source' => 'folder', 'label' => 'batchtest same folder']);
    $first = $this->postJson('/api/import-batches', $payload())->assertStatus(201);
    $second = $this->postJson('/api/import-batches', $payload())->assertStatus(201);

    expect($second->json('shelf.id'))->not->toBe($first->json('shelf.id'))
        ->and($first->json('shelf.name'))->toBe('batchtest same folder')
        ->and($second->json('shelf.name'))->toBe('batchtest same folder (2)')
        ->and($second->json('shelf.slug'))->not->toBe($first->json('shelf.slug'));
});
