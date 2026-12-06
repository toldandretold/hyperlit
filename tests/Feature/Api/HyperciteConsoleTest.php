<?php

/**
 * /maintainer/hypercites — the citation-graph review console. Admin-only everywhere
 * (pages 404 for non-admins, like their siblings), detection is queued with a collision
 * guard + stale-run watchdog, and APPROVE is the load-bearing part: it must mint the
 * hypercites row on the CITED book, splice exactly one ↗ anchor after the citation
 * marker in the CITING node, refuse with 409 when either side's content drifted since
 * detection, and be idempotent on a double-press.
 *
 * Seeds via pgsql_admin, beforeEach-only cleanup (an afterEach admin delete deadlocks
 * against the still-open RefreshDatabase transaction — docs/journal-harvest.md).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function hxDb()
{
    return DB::connection('pgsql_admin');
}

function hxCleanup(): void
{
    hxDb()->table('hypercite_candidates')->where('citing_book', 'LIKE', 'book_hx%')->delete();
    hxDb()->table('hypercite_runs')->whereIn(
        'journal_source_id',
        hxDb()->table('journal_sources')->where('display_name', 'LIKE', 'HX %')->pluck('id')
    )->delete();
    hxDb()->table('hypercite_runs')->whereIn(
        'shelf_id',
        hxDb()->table('shelves')->where('name', 'LIKE', 'HX %')->pluck('id')
    )->delete();
    hxDb()->table('hypercites')->where('book', 'LIKE', 'book_hx%')->delete();
    hxDb()->table('nodes')->where('book', 'LIKE', 'book_hx%')->delete();
    hxDb()->table('bibliography')->where('book', 'LIKE', 'book_hx%')->delete();
    hxDb()->table('footnotes')->where('book', 'LIKE', 'book_hx%')->delete();
    hxDb()->table('canonical_source')->where('title', 'LIKE', 'HX %')->delete();
    hxDb()->table('library')->where('book', 'LIKE', 'book_hx%')->delete();
    hxDb()->table('archive_sources')->where('display_name', 'LIKE', 'HX %')->delete();
    hxDb()->table('shelf_items')->whereIn(
        'shelf_id',
        hxDb()->table('shelves')
            ->where(fn ($q) => $q->where('name', 'LIKE', 'HX %')->orWhere('name', 'LIKE', 'Cited by: HX %'))
            ->pluck('id')
    )->delete();
    hxDb()->table('shelves')
        ->where(fn ($q) => $q->where('name', 'LIKE', 'HX %')->orWhere('name', 'LIKE', 'Cited by: HX %'))
        ->delete();
    hxDb()->table('journal_sources')->where('display_name', 'LIKE', 'HX %')->delete();
}

beforeEach(function () {
    hxCleanup();

    // ...and again on the way OUT, or this file's `pgsql_admin` rows outlive the run and pollute
    // every later suite that queries globally. They did: DocuverseEndpointTest asserts edge counts
    // against the whole graph, and leftover `HX %` canonicals showed up as two phantom
    // `citation_auto` edges, so four of its tests failed standalone and PASSED when this file ran
    // first (its beforeEach was scrubbing the previous session's garbage).
    //
    // An admin DELETE straight from afterEach deadlocks against the still-open RefreshDatabase
    // transaction, which is why this was beforeEach-only. Registering the same cleanup as a
    // beforeApplicationDestroyed callback sidesteps that entirely: the callbacks run FIFO and
    // RefreshDatabase registers its rollback during setUp, so by the time this one fires the
    // transaction is already closed and there is nothing left to block on.
    $this->beforeApplicationDestroyed(fn () => hxCleanup());
});

function hxSeedJournal(array $opts = []): object
{
    $row = array_merge([
        'id'                 => (string) Str::uuid(),
        'openalex_source_id' => 'SHX' . Str::upper(Str::random(6)),
        'display_name'       => 'HX Journal',
        'publisher'          => 'HX Press',
        'slug'               => 'hx-' . Str::lower(Str::random(8)),
        'is_diamond'         => true,
        'cited_by_count'     => 500,
        'created_at'         => now(),
        'updated_at'         => now(),
    ], $opts);
    hxDb()->table('journal_sources')->insert($row);

    return (object) $row;
}

/** A held work: canonical (optionally journal-stamped) + a public content-bearing version book. */
function hxSeedHeldWork(?string $journalId, string $title, array $canonicalOpts = []): array
{
    $canonicalId = (string) Str::uuid();
    $book = 'book_hx_' . Str::lower(Str::random(8));

    hxDb()->table('library')->insert([
        'book'                => $book,
        'title'               => $title,
        'visibility'          => 'public',
        'listed'              => false,
        'has_nodes'           => true,
        'type'                => 'book',
        'raw_json'            => '[]',
        'timestamp'           => 0,
        'canonical_source_id' => $canonicalId,
        'created_at'          => now(),
    ]);

    hxDb()->table('canonical_source')->insert(array_merge([
        'id'                => $canonicalId,
        'title'             => $title,
        'journal_source_id' => $journalId,
        'is_oa'             => true,
        'auto_version_book' => $book,
        'cited_by_count'    => 10,
        'created_at'        => now(),
        'updated_at'        => now(),
    ], $canonicalOpts));

    return ['canonical_id' => $canonicalId, 'book' => $book];
}

function hxSeedNode(string $book, string $nodeId, int $line, string $html, string $type = 'p'): void
{
    hxDb()->table('nodes')->insert([
        'book'       => $book,
        'node_id'    => $nodeId,
        'chunk_id'   => 1,
        'startLine'  => $line,
        'content'    => $html,
        'plainText'  => strip_tags($html),
        'type'       => $type,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * The full approve fixture: citing article whose node quotes the cited one, the
 * bibliography edge, and a `matched` candidate row shaped exactly as CandidateDetector
 * writes it. Returns everything a test needs to assert against.
 */
function hxSeedMatchedCandidate(object $journal, array $candidateOpts = [], ?string $citingHtmlOverride = null): array
{
    $citing = hxSeedHeldWork($journal->id, 'HX Citing Article');
    $cited = hxSeedHeldWork($journal->id, 'HX Cited Article');

    $quote = 'the commons is not a tragedy but a shared achievement of governance';
    $citingHtml = $citingHtmlOverride !== null
        ? str_replace('{node}', $citing['book'] . '_n1', $citingHtmlOverride)
        : '<p id="10" data-node-id="' . $citing['book'] . '_n1">As argued, "' . $quote
            . '" <a href="#ostrom1990" class="in-text-citation">(Ostrom 1990)</a>.</p>';
    hxSeedNode($citing['book'], $citing['book'] . '_n1', 1, $citingHtml);

    $citedHtml = '<p id="20" data-node-id="' . $cited['book'] . '_n5">In sum, ' . $quote . ' for those who build it.</p>';
    hxSeedNode($cited['book'], $cited['book'] . '_n5', 5, $citedHtml);

    hxDb()->table('bibliography')->insert([
        'book'                => $citing['book'],
        'referenceId'         => 'ostrom1990',
        'content'             => 'Ostrom, E. (1990) Governing the Commons.',
        'canonical_source_id' => $cited['canonical_id'],
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);

    $charStart = mb_strpos(strip_tags($citedHtml), $quote);
    $candidateId = (string) Str::uuid();
    hxDb()->table('hypercite_candidates')->insert(array_merge([
        'id'                         => $candidateId,
        'journal_source_id'          => $journal->id,
        'citing_canonical_source_id' => $citing['canonical_id'],
        'cited_canonical_source_id'  => $cited['canonical_id'],
        'citing_book'                => $citing['book'],
        'cited_book'                 => $cited['book'],
        'is_internal'                => true,
        'reference_id'               => 'ostrom1990',
        'occurrence_index'           => 0,
        'citing_node_id'             => $citing['book'] . '_n1',
        'marker_offset'              => 12,
        'has_quote'                  => true,
        'quote_kind'                 => 'inline',
        'quote_text'                 => $quote,
        'quote_node_id'              => $citing['book'] . '_n1',
        'citing_content_hash'        => sha1($citingHtml),
        'match_node_ids'             => json_encode([$cited['book'] . '_n5']),
        'match_char_data'            => json_encode([
            $cited['book'] . '_n5' => ['charStart' => $charStart, 'charEnd' => $charStart + mb_strlen($quote)],
        ]),
        'match_method'               => 'exact',
        'match_score'                => 1.0,
        'match_occurrences'          => 1,
        'cited_content_hash'         => sha1($citedHtml),
        'status'                     => 'matched',
        'created_at'                 => now(),
        'updated_at'                 => now(),
    ], $candidateOpts));

    return [
        'candidate_id' => $candidateId,
        'citing'       => $citing,
        'cited'        => $cited,
        'quote'        => $quote,
        'citing_html'  => $citingHtml,
    ];
}

/**
 * A SECOND candidate on the SAME citing node, citing a different work — the
 * paragraph-cites-two-works shape, which is the ordinary case and the one that
 * made minting either of them look like drift to the other. Pair it with a
 * citing-HTML override carrying both markers.
 */
function hxSeedSiblingCandidate(object $journal, array $fx, string $refId, string $quote): array
{
    $cited = hxSeedHeldWork($journal->id, 'HX Second Cited Article');

    $citedHtml = '<p id="30" data-node-id="' . $cited['book'] . '_n7">Historically, ' . $quote . ' in practice.</p>';
    hxSeedNode($cited['book'], $cited['book'] . '_n7', 7, $citedHtml);

    hxDb()->table('bibliography')->insert([
        'book'                => $fx['citing']['book'],
        'referenceId'         => $refId,
        'content'             => 'Hardin, G. (1968) The Tragedy of the Commons.',
        'canonical_source_id' => $cited['canonical_id'],
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);

    $charStart = mb_strpos(strip_tags($citedHtml), $quote);
    $candidateId = (string) Str::uuid();
    hxDb()->table('hypercite_candidates')->insert([
        'id'                         => $candidateId,
        'journal_source_id'          => $journal->id,
        'citing_canonical_source_id' => $fx['citing']['canonical_id'],
        'cited_canonical_source_id'  => $cited['canonical_id'],
        'citing_book'                => $fx['citing']['book'],
        'cited_book'                 => $cited['book'],
        'is_internal'                => true,
        'reference_id'               => $refId,
        'occurrence_index'           => 0,
        'citing_node_id'             => $fx['citing']['book'] . '_n1',
        'marker_offset'              => 120,
        'has_quote'                  => true,
        'quote_kind'                 => 'inline',
        'quote_text'                 => $quote,
        'quote_node_id'              => $fx['citing']['book'] . '_n1',
        // Measured against the SAME pre-splice content as its sibling — which
        // is exactly why minting one used to strand the other.
        'citing_content_hash'        => sha1($fx['citing_html']),
        'match_node_ids'             => json_encode([$cited['book'] . '_n7']),
        'match_char_data'            => json_encode([
            $cited['book'] . '_n7' => ['charStart' => $charStart, 'charEnd' => $charStart + mb_strlen($quote)],
        ]),
        'match_method'               => 'exact',
        'match_score'                => 1.0,
        'match_occurrences'          => 1,
        'cited_content_hash'         => sha1($citedHtml),
        'status'                     => 'matched',
        'created_at'                 => now(),
        'updated_at'                 => now(),
    ]);

    return ['candidate_id' => $candidateId, 'cited' => $cited, 'quote' => $quote];
}

// ── Gating ──

test('both pages 404 for guests and non-admins, render for admins', function () {
    $journal = hxSeedJournal();

    $this->get('/maintainer/hypercites')->assertNotFound();
    $this->get('/maintainer/hypercites/' . $journal->slug)->assertNotFound();

    $this->loginUser();
    $this->get('/maintainer/hypercites')->assertNotFound();

    $this->loginUser(['is_admin' => true]);
    $this->get('/maintainer/hypercites')->assertOk()->assertViewIs('maintainer-hypercites');
    $this->get('/maintainer/hypercites/' . $journal->slug)->assertOk()->assertViewIs('maintainer-hypercites');
});

test('an unknown journal slug 404s even for an admin', function () {
    $this->loginUser(['is_admin' => true]);
    $this->get('/maintainer/hypercites/no-such-journal')->assertNotFound();
    $this->getJson('/api/maintainer/hypercites/no-such-journal/candidates')->assertStatus(404);
});

test('the API endpoints are admin-gated', function () {
    $this->loginUser(); // authenticated, not admin
    $this->getJson('/api/maintainer/hypercites/journals')->assertStatus(403);
    $this->getJson('/api/maintainer/hypercites/anything/candidates')->assertStatus(403);
    $this->postJson('/api/maintainer/hypercites/anything/detect')->assertStatus(403);
    $this->postJson('/api/maintainer/hypercites/candidates/' . Str::uuid() . '/approve')->assertStatus(403);
    $this->getJson('/api/maintainer/hypercites/anything/most-cited')->assertStatus(403);
});

// ── Detect runs ──

test('detect queues a run and a second press joins the in-flight one', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $first = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/detect")
        ->assertOk()->json();
    expect($first['already_running'])->toBeFalse();
    Queue::assertPushed(\App\Jobs\DetectHyperciteCandidatesJob::class, 1);

    $run = hxDb()->table('hypercite_runs')->where('id', $first['run_id'])->first();
    expect($run->action)->toBe('detect');
    expect($run->journal_source_id)->toBe($journal->id);

    $second = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/detect")
        ->assertOk()->json();
    expect($second['already_running'])->toBeTrue();
    expect($second['run_id'])->toBe($first['run_id']);
    Queue::assertPushed(\App\Jobs\DetectHyperciteCandidatesJob::class, 1); // still one
});

test('the run poll fails a stalled run via the 30-minute watchdog', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'counts'            => '{}',
        'created_at'        => now()->subHour(),
        'updated_at'        => now()->subHour(),
    ]);

    $body = $this->getJson("/api/maintainer/hypercites/runs/{$runId}")->assertOk()->json();
    expect($body['status'])->toBe('failed');
    expect($body['error'])->toContain('30 minutes');
});

// ── Candidates payload ──

test('candidates come back with both sides resolved and filters apply', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $body = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates")->assertOk()->json();
    expect($body['candidates'])->toHaveCount(1);
    $c = $body['candidates'][0];
    expect($c['citing_title'])->toBe('HX Citing Article');
    expect($c['cited_title'])->toBe('HX Cited Article');
    expect($c['match_method'])->toBe('exact');
    expect($c['match_node_ids'])->toBe([$fx['cited']['book'] . '_n5']);
    // startLines ride along so the panes can deep-link — the reader's hash
    // resolver understands NUMERIC startLine targets, not data-node-ids.
    expect((int) $c['citing_start_line'])->toBe(1);
    expect((int) $c['cited_start_line'])->toBe(5);
    expect($body['status_counts']['matched'])->toBe(1);

    // The occurrence picker's contract. A row seeded before locations existed
    // carries none, and must still resolve its one start line from the mirror —
    // otherwise every pre-existing candidate loses its cited-pane deep link.
    expect($c)->toHaveKeys(['match_locations', 'match_location_index', 'location_start_lines']);
    expect($c['match_locations'])->toBe([]);
    expect($c['match_location_index'])->toBe(0);
    expect(array_map('intval', $c['location_start_lines']))->toBe([5]);

    // A filter that excludes it.
    $filtered = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates?status=applied")
        ->assertOk()->json();
    expect($filtered['candidates'])->toHaveCount(0);

    // No run in flight → active_run is null; with one running, it rides along
    // so a refreshed page can re-attach its poll.
    expect($body['active_run'])->toBeNull();
    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'step_detail'       => 'scanning something',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);
    $withRun = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates")->assertOk()->json();
    expect($withRun['active_run']['id'])->toBe($runId);
    expect($withRun['active_run']['step_detail'])->toBe('scanning something');
});

// ── Approve: the load-bearing path ──

test('a deleted copy\'s candidates are hidden (unless they own a hypercite) and a vanished citing node is flagged stale', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $live = hxSeedMatchedCandidate($journal);
    // A duplicate lane, retracted: same work, library row marked deleted.
    $ghost = hxSeedMatchedCandidate($journal);
    hxDb()->table('library')->where('book', $ghost['citing']['book'])->update(['visibility' => 'deleted']);
    // A deleted copy whose row still OWNS a ↗ stays listed — it needs reverting.
    $mintedGhost = hxSeedMatchedCandidate($journal, ['status' => 'applied', 'hypercite_id' => 'hypercite_hxghost']);
    hxDb()->table('library')->where('book', $mintedGhost['citing']['book'])->update(['visibility' => 'deleted']);
    // Reconverted since detection: the citing node id no longer exists.
    $stale = hxSeedMatchedCandidate($journal, ['citing_node_id' => 'gone_node']);

    $body = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates")->assertOk()->json();
    $ids = array_column($body['candidates'], 'id');
    expect($ids)->toContain($live['candidate_id'], $mintedGhost['candidate_id'], $stale['candidate_id'])
        ->not->toContain($ghost['candidate_id']);
    expect($body['status_counts']['matched'])->toBe(2);

    $byId = array_column($body['candidates'], null, 'id');
    expect($byId[$stale['candidate_id']]['citing_missing'])->toBeTrue();
    expect($byId[$live['candidate_id']]['citing_missing'])->toBeFalse();
});

test('approve mints the hypercite, splices one anchor after the marker, and bumps both clocks', function () {
    $admin = $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $body = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertOk()->json();
    expect($body['applied'])->toBeTrue();
    expect($body['citedBook'])->toBe($fx['cited']['book']);
    expect($body['citedNodeId'])->toBe($fx['cited']['book'] . '_n5');

    // Cited-side row: right book, right span, creator = the pressing admin.
    $hc = hxDb()->table('hypercites')
        ->where('book', $fx['cited']['book'])
        ->where('hyperciteId', $body['hyperciteId'])
        ->first();
    expect($hc)->not->toBeNull();
    expect(json_decode($hc->node_id, true))->toBe([$fx['cited']['book'] . '_n5']);
    expect($hc->hypercitedText)->toContain('shared achievement');
    expect($hc->relationshipStatus)->toBe('couple');
    expect($hc->creator)->toBe($admin->name);
    $citedIn = json_decode($hc->citedIN, true);
    expect($citedIn)->toHaveCount(1);
    expect($citedIn[0])->toStartWith('/' . $fx['citing']['book'] . '#');

    // Citing-side splice: exactly one ↗ anchor, after the marker AND its
    // trailing full stop (the ↗ belongs to the sentence, not inside the
    // citation's punctuation).
    $content = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    expect(substr_count($content, 'class="open-icon"'))->toBe(1);
    expect($content)->toContain('(Ostrom 1990)</a>.' . "\u{2060}" . '<a href="/' . $fx['cited']['book'] . '#' . $body['hyperciteId'] . '"');

    // The applied row surfaces its citing-side anchor id so the console can
    // deep-link the citing pane to the ↗ itself.
    $applied = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates?status=applied")
        ->assertOk()->json();
    expect($applied['candidates'][0]['anchor_id'])->toStartWith('hypercite_');
    expect($applied['candidates'][0]['anchor_id'])->not->toBe($body['hyperciteId']);

    // Candidate bookkeeping + content clock: the citing book's timestamp moved so
    // clients refetch the spliced node, and the stored hash matches the NEW content.
    $candidate = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->first();
    expect($candidate->status)->toBe('applied');
    expect($candidate->hypercite_id)->toBe($body['hyperciteId']);
    expect($candidate->citing_content_hash)->toBe(sha1($content));
    expect((int) hxDb()->table('library')->where('book', $fx['citing']['book'])->value('timestamp'))
        ->toBeGreaterThan(0);
});

test('the ↗ steps over a closing bracket, but not a space or a following tag', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $quote = 'the commons is not a tragedy but a shared achievement of governance';

    // Marker inside parens, paren + comma after it → anchor lands after `),`.
    $fx = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">He asked "'
        . $quote . '" (<a href="#ostrom1990" class="in-text-citation">Boss et al, 2023</a>), which stands.</p>');
    $body = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk()->json();
    $content = hxDb()->table('nodes')->where('book', $fx['citing']['book'])->value('content');
    expect($content)->toContain('Boss et al, 2023</a>),' . "\u{2060}" . '<a href="/' . $fx['cited']['book'] . '#' . $body['hyperciteId'] . '"');

    // Marker followed by a space → anchor immediately after the marker.
    $fx2 = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">"'
        . $quote . '" <a href="#ostrom1990" class="in-text-citation">Masaka (2019)</a> writing about curricula.</p>');
    $body2 = $this->postJson("/api/maintainer/hypercites/candidates/{$fx2['candidate_id']}/approve")->assertOk()->json();
    $content2 = hxDb()->table('nodes')->where('book', $fx2['citing']['book'])->value('content');
    expect($content2)->toContain('Masaka (2019)</a>' . "\u{2060}" . '<a href="/' . $fx2['cited']['book'] . '#' . $body2['hyperciteId'] . '"');
    expect($content2)->toContain('</a> writing about');

    // Page number after the marker INSIDE the brackets → the ↗ rides past the
    // whole group AND the sentence's full stop. The naive skip-one-punctuation
    // rule landed it mid-citation on prod: `(Flint et al, 2022:↗ 81)`.
    $fx3 = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">He said "'
        . $quote . '" (<a href="#ostrom1990" class="in-text-citation">Flint et al, 2022</a>: 81). During one FGD.</p>');
    $body3 = $this->postJson("/api/maintainer/hypercites/candidates/{$fx3['candidate_id']}/approve")->assertOk()->json();
    $content3 = hxDb()->table('nodes')->where('book', $fx3['citing']['book'])->value('content');
    expect($content3)->toContain('Flint et al, 2022</a>: 81).' . "\u{2060}" . '<a href="/' . $fx3['cited']['book'] . '#' . $body3['hyperciteId'] . '"');

    // NARRATIVE citation — marker BEFORE the quote. The ↗ belongs after the
    // quote's clause (closing mark + `(IMT)` + full stop), not beside the
    // author's name at the head of the sentence.
    $imtQuote = 'Inclusive Masculinity Theory and its liberal Western discourse';
    $fx5 = hxSeedMatchedCandidate(
        $journal,
        ['quote_text' => $imtQuote],
        '<p id="10" data-node-id="{node}"><a href="#ostrom1990" class="in-text-citation">Lawton-Westerland\'s (2026)</a>'
            . ' article sets out a debate based on a critique of \'' . $imtQuote . '\' (IMT). He argues further.</p>'
    );
    $body5 = $this->postJson("/api/maintainer/hypercites/candidates/{$fx5['candidate_id']}/approve")->assertOk()->json();
    $content5 = hxDb()->table('nodes')->where('book', $fx5['citing']['book'])->value('content');
    expect($content5)->toContain('(IMT).' . "\u{2060}" . '<a href="/' . $fx5['cited']['book'] . '#' . $body5['hyperciteId'] . '"');
    expect($content5)->toContain('(2026)</a> article sets out'); // marker left untouched

    // Semicolon co-citation with a second anchor in the same brackets → the
    // forward scan crosses the sibling tag and lands after the close.
    $fx4 = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">She wrote "'
        . $quote . '" (<a href="#ostrom1990" class="in-text-citation">Bhambra, 2022</a>: 8; see also <a href="#benson2021" class="in-text-citation">Benson (2021)</a>) and more.</p>');
    $body4 = $this->postJson("/api/maintainer/hypercites/candidates/{$fx4['candidate_id']}/approve")->assertOk()->json();
    $content4 = hxDb()->table('nodes')->where('book', $fx4['citing']['book'])->value('content');
    expect($content4)->toContain('Benson (2021)</a>)' . "\u{2060}" . '<a href="/' . $fx4['cited']['book'] . '#' . $body4['hyperciteId'] . '"');
});

test('a footnote-cited candidate mints, with the ↗ after the footnote marker', function () {
    // tripleC "Communicative Socialism/Digital Socialism": the paragraph reads
    // `a "communism of capital".²` and it is footnote 2 that cites Bauwens 2014.
    // CitationParser maps the <sup> to the bibliography refId, so the candidate
    // carries `bauwens2014` — and approve searched only for <a href="#bauwens2014">,
    // which is not in the paragraph: every such row refused marker_not_found while
    // both panes showed the match (2026-12-04).
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $quote = 'the commons is not a tragedy but a shared achievement of governance';
    $fx = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">As argued, a "' . $quote
        . '".<sup fn-count-id="2" id="Fn_hx_2"><a class="footnote-ref" href="#Fn_hx_2_def">2</a></sup> This follows.</p>');
    hxDb()->table('footnotes')->insert([
        'book'       => $fx['citing']['book'],
        'footnoteId' => 'Fn_hx_2',
        'content'    => '<p>See <a class="in-text-citation" href="#ostrom1990">Ostrom 1990</a>, 12.</p>',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $body = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertOk()->json();
    expect($body['applied'])->toBeTrue();

    $content = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    expect(substr_count($content, 'class="open-icon"'))->toBe(1);
    expect($content)->toContain('2</a></sup>' . "\u{2060}" . '<a href="/' . $fx['cited']['book'] . '#' . $body['hyperciteId'] . '"');
});

test('a footnote that cites some OTHER work is not taken for the marker', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $quote = 'the commons is not a tragedy but a shared achievement of governance';
    $fx = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">As argued, a "' . $quote
        . '".<sup fn-count-id="2" id="Fn_hx_2">2</sup></p>');
    hxDb()->table('bibliography')->insert([
        'book' => $fx['citing']['book'], 'referenceId' => 'hardin1968', 'content' => 'Hardin (1968).',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    hxDb()->table('footnotes')->insert([
        'book' => $fx['citing']['book'], 'footnoteId' => 'Fn_hx_2',
        'content' => '<p>Compare <a href="#hardin1968">Hardin 1968</a>.</p>',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertStatus(422)->assertJson(['refusal' => 'marker_not_found']);
});

test('a re-detect deletes rows it no longer derives, so nothing it could refresh is left stale', function () {
    // Re-running detect on tripleC (2026-12-04) left every `stale` row standing:
    // rows are keyed (citing_book, ref, occurrence) and only ever updated, so a
    // row the fresh run did not produce again — an occurrence a reconvert dropped,
    // a copy that is no longer the work's best version — kept its dead node id.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $citing = hxSeedHeldWork($journal->id, 'HX Prune Citing');
    $cited = hxSeedHeldWork($journal->id, 'HX Prune Cited');
    $quote = 'a genuinely distinctive passage about planetary social policy that is long enough';
    $citingHtml = '<p id="10" data-node-id="' . $citing['book'] . '_n1">They argue that "' . $quote
        . '" <a href="#smith2024" class="in-text-citation">(Smith 2024)</a>.</p>';
    hxSeedNode($citing['book'], $citing['book'] . '_n1', 1, $citingHtml);
    hxSeedNode($cited['book'], $cited['book'] . '_n3', 3,
        '<p id="30" data-node-id="' . $cited['book'] . '_n3">We contend that ' . $quote . ', now and here.</p>');
    foreach ([[$citing['book'], 'smith2024', $cited['canonical_id'], 'doi'], [$cited['book'], 'placeholder', null, 'no_match']] as [$b, $ref, $canon, $method]) {
        hxDb()->table('bibliography')->insert([
            'book' => $b, 'referenceId' => $ref, 'content' => $ref, 'canonical_source_id' => $canon,
            'match_method' => $method, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $detect = function () use ($journal) {
        $runId = (string) Str::uuid();
        hxDb()->table('hypercite_runs')->insert([
            'id' => $runId, 'journal_source_id' => $journal->id, 'action' => 'detect',
            'status' => 'running', 'counts' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return app(\App\Services\Hypercites\CandidateDetector::class)->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );
    };

    $detect();
    $live = hxDb()->table('hypercite_candidates')->where('citing_book', $citing['book'])->first();
    expect($live->status)->toBe('matched');

    $orphan = fn (array $o) => hxDb()->table('hypercite_candidates')->insert(array_merge((array) $live, [
        'id' => (string) Str::uuid(), 'detection_run_id' => (string) Str::uuid(),
    ], $o));
    // (1) an occurrence the citing book no longer has, (2) a copy the scope no longer
    // walks, (3) a dead row that still owns a minted ↗ — that one must survive.
    $orphan(['occurrence_index' => 4, 'citing_node_id' => $citing['book'] . '_gone']);
    $orphan(['citing_book' => 'book_hx_oldcopy', 'citing_node_id' => 'book_hx_oldcopy_n1']);
    $orphan(['occurrence_index' => 5, 'citing_node_id' => $citing['book'] . '_gone2', 'hypercite_id' => 'hypercite_keepme', 'status' => 'pending']);

    // A reconvert reproduces the paragraph byte for byte under a new node id, and the
    // reviewer had rejected that row: the verdict stands, the row follows the paragraph.
    hxDb()->table('hypercite_candidates')->where('id', $live->id)->update(['status' => 'rejected']);
    hxDb()->table('nodes')->where('book', $citing['book'])->delete();
    hxSeedNode($citing['book'], $citing['book'] . '_n9', 1, $citingHtml);

    $counts = $detect();

    expect($counts['pruned'])->toBe(2);
    $rows = hxDb()->table('hypercite_candidates')
        ->whereIn('citing_book', [$citing['book'], 'book_hx_oldcopy'])->get()->keyBy('id');
    expect($rows)->toHaveCount(2);
    expect($rows[$live->id]->status)->toBe('rejected');
    expect($rows[$live->id]->citing_node_id)->toBe($citing['book'] . '_n9');
    expect($rows->firstWhere('hypercite_id', 'hypercite_keepme'))->not->toBeNull();
});

test('a web page held for a BOOK is never a quote target, but a web page held for an article is', function () {
    // tripleC 2026-12-04: Vedral's Decoding Reality was held only as its Wikipedia
    // article, Webster & Robins' Times of the Technoculture only as Routledge's shop
    // page — and the quoted phrase matched a chapter title in each one's contents list.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $citing = hxSeedHeldWork($journal->id, 'HX Web Citing');
    $bookQuote = 'the cybernetic imagination of capitalism as a whole';
    $newsQuote = 'platform workers walked out across three continents at once';
    hxSeedNode($citing['book'], $citing['book'] . '_n1', 1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">Media grew within "' . $bookQuote
        . '" <a href="#webster1999" class="in-text-citation">(Webster 1999)</a>.</p>');
    hxSeedNode($citing['book'], $citing['book'] . '_n2', 2,
        '<p id="20" data-node-id="' . $citing['book'] . '_n2">It was reported that "' . $newsQuote
        . '" <a href="#news2020" class="in-text-citation">(News 2020)</a>.</p>');

    // A held web copy's canonical is the URL-keyed WEB one (linkWebSourceToCanonical);
    // the book's is whatever the scan made it — and BestVersionService refuses a
    // web page as a book's version, so the book case is closed twice over.
    $webCopy = function (string $title, string $ref, string $bibType, string $quote, ?string $canonicalType) use ($citing) {
        $w = hxSeedHeldWork(null, $title, ['type' => $canonicalType]);
        hxDb()->table('library')->where('book', $w['book'])->update(['type' => 'web_source']);
        hxSeedNode($w['book'], $w['book'] . '_n1', 1,
            '<p id="1" data-node-id="' . $w['book'] . '_n1">Contents: 4 ' . $quote . ' 5 Engaging with Luddism</p>');
        foreach ([[$citing['book'], $ref, $w['canonical_id'], json_encode(['type' => $bibType])], [$w['book'], 'placeholder', null, null]] as [$b, $r, $c, $m]) {
            hxDb()->table('bibliography')->insert([
                'book' => $b, 'referenceId' => $r, 'content' => $r, 'canonical_source_id' => $c,
                'llm_metadata' => $m, 'match_method' => $c ? 'doi' : 'no_match',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $w;
    };
    $webCopy('HX Times of the Technoculture', 'webster1999', 'book', $bookQuote, null);
    $news = $webCopy('HX A News Report', 'news2020', 'news-article', $newsQuote, 'web');

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id' => $runId, 'journal_source_id' => $journal->id, 'action' => 'detect',
        'status' => 'running', 'counts' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(\App\Services\Hypercites\CandidateDetector::class)->detect(
        \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
        $runId,
    );

    $byRef = hxDb()->table('hypercite_candidates')->where('citing_book', $citing['book'])->get()->keyBy('reference_id');
    expect($byRef->has('webster1999'))->toBeFalse();
    expect($byRef['news2020']->cited_book)->toBe($news['book']);
    expect($byRef['news2020']->status)->toBe('matched');
});

test('revert removes the anchor, deletes the hypercite, and re-arms the candidate', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    // Not applied yet → 422.
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/revert")->assertStatus(422);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/revert")
        ->assertOk()->assertJson(['reverted' => true]);

    // Content restored byte-for-byte, row gone, candidate back to matched.
    $content = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    expect($content)->toBe($fx['citing_html']);
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(0);
    $candidate = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->first();
    expect($candidate->status)->toBe('matched');
    expect($candidate->hypercite_id)->toBeNull();
    expect($candidate->citing_content_hash)->toBe(sha1($fx['citing_html']));

    // And the loop closes: it can be approved again.
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(1);
});

test('revert refuses 409 when the citing node drifted with the anchor still in it', function () {
    // Staleness alone is not the refusal — cutting the ↗ out of text we no
    // longer recognise is. So the guard fires while the anchor is STILL there.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();

    $spliced = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    // Drift the node around the anchor, keeping the splice intact.
    hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->update(['content' => $spliced . '<p>a paragraph added since the apply</p>']);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/revert")
        ->assertStatus(409)->assertJson(['refusal' => 'stale_citing']);
});

test('revert of a drifted node whose anchor is already gone is pure bookkeeping', function () {
    // The reconvert that drifted the node took the ↗ with it. There is nothing
    // left to cut, so refusing would strand the row forever: unrevertable here,
    // and unapprovable in mint() because it still owns a live hypercite.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->update(['content' => '<p data-node-id="x">rewritten by a reconvert, anchor and all</p>']);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/revert")
        ->assertOk()->assertJson(['reverted' => true]);

    // The hypercite is gone and the candidate owns nothing — so it is workable
    // again rather than stuck between the two guards.
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(0);
    $candidate = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->first();
    expect($candidate->hypercite_id)->toBeNull();

    // The node itself is left exactly as the reconvert wrote it — no surgery.
    expect(hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content'))->toBe('<p data-node-id="x">rewritten by a reconvert, anchor and all</p>');
});

test('approve is idempotent — a double press returns the same hypercite and splices nothing new', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $first = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertOk()->json();
    $second = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertOk()->json();

    expect($second['hyperciteId'])->toBe($first['hyperciteId']);
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(1);

    $content = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    expect(substr_count($content, 'class="open-icon"'))->toBe(1);
});

test('approving one citation in a paragraph leaves its sibling appliable', function () {
    // The trigger for the prod ↗↗ (Balarin/Rodríguez, GSCJ). Minting rewrites
    // the node, so every OTHER candidate measured against the pre-splice
    // content looked drifted: the sibling refused 409 stale_citing, the
    // operator re-detected to clear it, and that re-detect demoted the
    // already-applied row — step one of the cascade that minted a second ↗.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $quoteA = 'the commons is not a tragedy but a shared achievement of governance';
    $quoteB = 'enclosure was never the only path out of overuse';
    $fx = hxSeedMatchedCandidate($journal, [], '<p id="10" data-node-id="{node}">As argued, "' . $quoteA
        . '" <a href="#ostrom1990" class="in-text-citation">(Ostrom 1990)</a>. Historically, ' . $quoteB
        . ' <a href="#hardin1968" class="in-text-citation">(Hardin 1968)</a>.</p>');
    $sibling = hxSeedSiblingCandidate($journal, $fx, 'hardin1968', $quoteB);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    // Used to be 409 stale_citing — the first mint's own edit staled this row.
    $this->postJson("/api/maintainer/hypercites/candidates/{$sibling['candidate_id']}/approve")->assertOk();

    $content = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    expect(substr_count($content, 'class="open-icon"'))->toBe(2);

    // Both rows applied AND current against the live content, so a re-detect
    // has nothing to demote and the cascade never starts.
    foreach ([$fx['candidate_id'], $sibling['candidate_id']] as $id) {
        $row = hxDb()->table('hypercite_candidates')->where('id', $id)->first();
        expect($row->status)->toBe('applied');
        expect($row->citing_content_hash)->toBe(sha1($content));
    }
});

test('a candidate that still owns a hypercite refuses to mint a second one', function () {
    // The backstop. Whatever churns the status — this simulates the re-detect
    // that used to park the row at `pending` and then promote it back to
    // `matched` — the live hypercites row is the authority, not the status.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $first = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertOk()->json();

    hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])
        ->update(['status' => 'matched']);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertStatus(409)->assertJson(['refusal' => 'already_minted']);

    $content = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    expect(substr_count($content, 'class="open-icon"'))->toBe(1);
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(1);
    // The refusal leaves the row alone rather than flipping it to `failed` —
    // it is still applied, still owning $first, still revertable.
    expect(hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('hypercite_id'))
        ->toBe($first['hyperciteId']);

    // …and revert is the way out, from the churned status too.
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/revert")
        ->assertOk()->assertJson(['reverted' => true]);
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(0);
});

test('a dangling hypercite_id does not block a re-mint', function () {
    // The mirror case: the hypercite was deleted through the reader, so the
    // pointer owns nothing. Refusing here would strand the candidate.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->delete();
    hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])
        ->update(['status' => 'matched']);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(1);
});

test('reject refuses a candidate that still owns a hypercite', function () {
    // A rejected row is skipped by every later re-detect, so rejecting one
    // that owns a live hypercite would strand the hypercite and its ↗ with
    // nothing tracking them. Revert first.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/reject")
        ->assertStatus(422);

    expect(hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('status'))
        ->toBe('applied');
});

test('approve refuses 409 stale_citing when the citing node changed since detection', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->update(['content' => '<p data-node-id="x">reconverted content</p>']);

    $body = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertStatus(409)->json();
    expect($body['refusal'])->toBe('stale_citing');
    expect(hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('status'))
        ->toBe('failed');
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(0);
});

test('approve refuses 409 stale_cited when the matched cited node changed since detection', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    hxDb()->table('nodes')
        ->where('book', $fx['cited']['book'])
        ->where('node_id', $fx['cited']['book'] . '_n5')
        ->update(['content' => '<p data-node-id="y">the passage moved</p>']);

    $body = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertStatus(409)->json();
    expect($body['refusal'])->toBe('stale_cited');
});

test('a no-quote pending candidate cannot be approved', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal, [
        'status'          => 'pending',
        'has_quote'       => false,
        'quote_text'      => null,
        'match_node_ids'  => null,
        'match_char_data' => null,
        'match_method'    => null,
    ]);

    $body = $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertStatus(422)->json();
    expect($body['refusal'])->toBe('not_appliable_from_pending');
});

// ── Reject ──

test('reject records the verdict and is final for re-approval', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/reject")
        ->assertOk()->assertJson(['rejected' => true]);
    expect(hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('status'))
        ->toBe('rejected');

    // Not appliable any more, and a second reject is a 422 (already rejected).
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertStatus(422);
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/reject")->assertStatus(422);
});

test('reject stores the reviewer\'s note and expected quote as labelled data', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/reject", [
        'expected_quote' => '  the right words  ',
        'note'           => 'matched the title',
    ])->assertOk()->assertJson(['rejected' => true]);

    $stored = json_decode((string) hxDb()->table('hypercite_candidates')
        ->where('id', $fx['candidate_id'])->value('review_note'), true);
    expect($stored)->toBe(['note' => 'matched the title', 'expected_quote' => 'the right words']);
});

test('stepping onto the other quotation of a sentence switches the candidate\'s quote', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);
    $node = $fx['cited']['book'] . '_n5';
    hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->update([
        'match_locations' => json_encode([
            ['node_ids' => [$node], 'char_data' => [$node => ['charStart' => 8, 'charEnd' => 20]], 'method' => 'exact', 'score' => 1.0, 'quote' => $fx['quote']],
            ['node_ids' => [$node], 'char_data' => [$node => ['charStart' => 30, 'charEnd' => 50]], 'method' => 'fts_fuzzy', 'score' => 0.9, 'quote' => 'the other quotation'],
        ]),
        'match_occurrences' => 2,
    ]);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/occurrence", ['index' => 1])
        ->assertOk()->assertJson(['chosen' => 1, 'quote_text' => 'the other quotation']);
    expect(hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('quote_text'))
        ->toBe('the other quotation');

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/occurrence", ['index' => 0])
        ->assertOk()->assertJson(['quote_text' => $fx['quote']]);
});

// ── Re-detect one candidate ──

test('re-detect re-derives ONE candidate with today\'s matcher, even a rejected one', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal, [
        // What an older matcher left behind: the wrong words, rejected by a reviewer.
        'status'      => 'rejected',
        'quote_text'  => 'some other words entirely',
        'review_note' => json_encode(['expected_quote' => 'x']),
    ]);
    $other = hxSeedMatchedCandidate($journal, ['quote_text' => 'untouched']);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/redetect")
        ->assertOk()->assertJson(['ok' => true, 'status' => 'matched', 'quote_text' => $fx['quote'], 'occurrences' => 1]);

    $row = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->first();
    $locations = json_decode($row->match_locations, true);
    expect($row->status)->toBe('matched')
        ->and($row->quote_text)->toBe($fx['quote'])
        ->and($locations[0]['quote'])->toBe($fx['quote'])
        ->and($row->match_method)->toBe('exact')
        ->and($row->cited_content_hash)->not->toBeNull()
        // The reviewer's note survives as labelled data.
        ->and(json_decode($row->review_note, true))->toBe(['expected_quote' => 'x']);

    // Nothing else in the collection was touched.
    expect(hxDb()->table('hypercite_candidates')->where('id', $other['candidate_id'])->value('quote_text'))->toBe('untouched');
});

test('re-detect refuses a candidate that owns a minted hypercite, and is operator-only', function () {
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal, ['hypercite_id' => 'hypercite_xyz', 'status' => 'applied']);

    $this->loginUser(['is_admin' => false]);
    expect($this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/redetect")->status())->toBeIn([403, 404]);

    $this->loginUser(['is_admin' => true]);
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/redetect")
        ->assertStatus(409)->assertJson(['refusal' => 'owns_hypercite']);
    expect(hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('status'))->toBe('applied');
});

// ── Case download ──

test('the case download is a self-contained replayable case carrying the reviewer\'s answer', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/reject", [
        'expected_quote' => $fx['quote'],
    ])->assertOk();

    $response = $this->get("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/case")->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('hypercite-case-');
    $case = json_decode($response->streamedContent(), true);

    expect($case['case_kind'])->toBe('hypercite')
        ->and($case['schema_version'])->toBe(\App\Services\Hypercites\HyperciteCaseBuilder::SCHEMA_VERSION)
        ->and($case['scope']['journal_slug'])->toBe($journal->slug)
        ->and($case['review']['expected_quote'])->toBe($fx['quote'])
        ->and($case['citing']['reference']['referenceId'])->toBe('ostrom1990')
        ->and($case['detector_input']['plainText'])->toContain($fx['quote'])
        ->and($case['detector_input']['cited_title'])->toBe('HX Cited Article')
        ->and($case['cited']['nodes'])->toHaveCount(1)
        // The export's own replay of today's code, against the captured inputs.
        ->and($case['trace']['status'])->toBe('matched')
        ->and($case['trace']['verdict'])->toBe('pass');

    // And it replays offline to the same answer, with no database involved.
    $again = app(\App\Services\Hypercites\HyperciteCaseReplayer::class)->replay($case);
    expect($again['verdict'])->toBe('pass')->and($again['matched_text'])->toBe($fx['quote']);
});

test('the case download is operator-only and has no shelf-owner route', function () {
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->loginUser(['is_admin' => false]);
    expect($this->get("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/case")->status())->toBeIn([403, 404]);

    $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
    expect($routes->filter(fn ($u) => str_starts_with($u, 'api/shelf-workbench/') && str_ends_with($u, '/case')))->toBeEmpty();
});

test('the case download 404s for an unknown candidate', function () {
    $this->loginUser(['is_admin' => true]);
    $this->get('/api/maintainer/hypercites/candidates/' . Str::uuid() . '/case')->assertNotFound();
});

// ── Batch approve ──

test('batch-approve re-checks the policy per row and refuses oversized batches', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $exact = hxSeedMatchedCandidate($journal);
    $fuzzy = hxSeedMatchedCandidate($journal, ['match_method' => 'fts_fuzzy', 'match_score' => 0.9]);

    $body = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/batch-approve", [
        'ids' => [$exact['candidate_id'], $fuzzy['candidate_id']],
    ])->assertOk()->json();
    expect($body['applied'])->toBe(1);
    expect($body['skipped_policy'])->toBe(1); // fuzzy never auto-applies

    $tooMany = array_map(fn () => (string) Str::uuid(), range(1, 26));
    $this->postJson("/api/maintainer/hypercites/{$journal->slug}/batch-approve", ['ids' => $tooMany])
        ->assertStatus(422)->assertJson(['refusal' => 'too_many']);

    $this->postJson("/api/maintainer/hypercites/{$journal->slug}/batch-approve", ['ids' => []])
        ->assertStatus(422);
});

// ── Most cited + import ──

test('most-cited splits internal vs external and flags what is importable', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    // One held article of the journal, citing three works: an internal sibling,
    // a held external, and an unheld-but-importable external.
    $article = hxSeedHeldWork($journal->id, 'HX Root Article');
    $internal = hxSeedHeldWork($journal->id, 'HX Internal Sibling');
    $heldExternal = hxSeedHeldWork(null, 'HX Held External');

    $unheldId = (string) Str::uuid();
    hxDb()->table('canonical_source')->insert([
        'id'             => $unheldId,
        'title'          => 'HX Unheld OA External',
        'is_oa'          => true,
        'pdf_url'        => 'https://example.org/unheld.pdf',
        'cited_by_count' => 999,
        'created_at'     => now(),
        'updated_at'     => now(),
    ]);
    // Its open claim has been confirmed; an index's word alone is not enough (see below).
    \Illuminate\Support\Facades\Cache::put(\App\Services\Licensing\OpenAccessVerifier::cacheKey($unheldId), ['state' => \App\Services\Licensing\OpenAccessVerifier::CONFIRMED, 'basis' => 'test'], 600);

    foreach ([
        ['ref1', $internal['canonical_id']],
        ['ref2', $heldExternal['canonical_id']],
        ['ref3', $unheldId],
    ] as [$refId, $canonicalId]) {
        hxDb()->table('bibliography')->insert([
            'book'                => $article['book'],
            'referenceId'         => $refId,
            'content'             => 'HX ref',
            'canonical_source_id' => $canonicalId,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }

    $body = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/most-cited")->assertOk()->json();

    $internalRows = collect($body['internal']);
    $externalRows = collect($body['external']);

    expect($internalRows->pluck('canonical_id'))->toContain($internal['canonical_id']);

    $held = $externalRows->firstWhere('canonical_id', $heldExternal['canonical_id']);
    expect($held['held'])->toBeTrue();
    expect($held['importable'])->toBeFalse();
    // Each row says where its title links: the held copy, else the work's own page.
    expect($held['held_url'])->toBe(url('/' . $heldExternal['book']));

    $unheld = $externalRows->firstWhere('canonical_id', $unheldId);
    expect($unheld['held'])->toBeFalse();
    expect($unheld['held_url'])->toBeNull();
    expect($unheld['source_url'])->toBe('https://example.org/unheld.pdf');
    // The open copy OpenAlex lists is named, so "OA" can be checked from the row.
    expect($unheld['oa_copy_url'])->toBe('https://example.org/unheld.pdf');
    expect($unheld['importable'])->toBeTrue();
    expect($unheld['citing_count'])->toBe(1);
});

test('most-cited decides importability by LICENCE, and counts a DOI-matched or own copy as held', function () {
    $owner = $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $article = hxSeedHeldWork($journal->id, 'HX Licence Root');

    $mk = function (array $attrs) {
        $id = (string) Str::uuid();
        hxDb()->table('canonical_source')->insert($attrs + [
            'id' => $id, 'is_oa' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    // Free to read with no licence (bronze) resolves to all rights reserved: not importable.
    $bronze = $mk(['title' => 'HX Bronze', 'oa_status' => 'bronze', 'pdf_url' => 'https://example.org/b.pdf']);
    $ccby = $mk(['title' => 'HX CC BY', 'oa_status' => 'hybrid', 'work_license' => 'cc-by', 'oa_url' => 'https://example.org/c']);
    // Same claim, nobody has checked it: an index says open, so it is CLAIMED open, not importable.
    $claimed = $mk(['title' => 'HX Claimed Only', 'oa_status' => 'green', 'work_license' => 'cc-by-nc-sa', 'pdf_url' => 'https://hal.science/x/document']);
    \Illuminate\Support\Facades\Cache::put(\App\Services\Licensing\OpenAccessVerifier::cacheKey($ccby), ['state' => \App\Services\Licensing\OpenAccessVerifier::CONFIRMED, 'basis' => 'test'], 600);
    // Already in the library under the same DOI, but never linked to this citation identity.
    $doi = '10.5555/hx.' . strtolower(Str::random(8));
    $byDoi = $mk(['title' => 'HX Held By DOI', 'oa_status' => 'gold', 'doi' => $doi]);
    $copy = 'hxdoicopy_' . strtolower(Str::random(8));
    hxDb()->table('library')->insert([
        'book' => $copy, 'title' => 'HX Held By DOI', 'creator' => $owner->name, 'visibility' => 'public',
        'has_nodes' => true, 'doi' => strtoupper($doi), 'timestamp' => 1, 'raw_json' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ([['l1', $bronze], ['l2', $ccby], ['l3', $byDoi], ['l5', $claimed]] as [$ref, $cid]) {
        hxDb()->table('bibliography')->insert([
            'book' => $article['book'], 'referenceId' => $ref, 'content' => 'HX ref',
            'canonical_source_id' => $cid, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // The CC BY work's listed copy turned out not to fetch: the row carries the reason.
    $wi = 'hxwi_' . strtolower(Str::random(8));
    hxDb()->table('work_imports')->insert([
        'id' => $wi, 'canonical_source_id' => $ccby, 'identifier' => 'doi:x', 'surface' => 'web',
        'status' => 'failed', 'reason' => 'restricted access', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // The fetch ladder's own cache of copies (every index asked) and its failure memory.
    hxDb()->table('canonical_source')->where('id', $ccby)->update(['oa_locations' => json_encode(['v' => 2, 'locations' => [
        ['pdf_url' => 'https://zenodo.org/record/1/files/a.pdf', 'landing_page_url' => null, 'host_type' => 'repository', 'source' => 'unpaywall'],
    ]])]);
    $gold = $mk(['title' => 'HX Gold Walled', 'oa_status' => 'gold', 'pdf_url' => 'https://example.org/g.pdf']);
    \Illuminate\Support\Facades\Cache::put(\App\Services\Licensing\OpenAccessVerifier::cacheKey($gold), ['state' => \App\Services\Licensing\OpenAccessVerifier::CONFIRMED, 'basis' => 'test'], 600);
    hxDb()->table('bibliography')->insert([
        'book' => $article['book'], 'referenceId' => 'l4', 'content' => 'HX ref',
        'canonical_source_id' => $gold, 'created_at' => now(), 'updated_at' => now(),
    ]);
    App\Jobs\ImportWorkJob::rememberAttempt($gold, 'failed', 'cloudflare_block');

    try {
        $rows = collect($this->getJson("/api/maintainer/hypercites/{$journal->slug}/most-cited")->assertOk()->json('external'))
            ->keyBy('canonical_id');
        expect($rows[$ccby]['import_failed'])->toBe('restricted access')
            ->and($rows[$bronze]['import_failed'])->toBeNull();
        // Repository copy ranks ahead of the publisher landing page, and the row says the indexes were asked.
        expect($rows[$ccby]['copies_checked'])->toBeTrue()
            ->and($rows[$ccby]['oa_copy_url'])->toBe('https://zenodo.org/record/1/files/a.pdf')
            ->and(count($rows[$ccby]['copies']))->toBe(2);
        expect($rows[$bronze]['copies_checked'])->toBeFalse();
        // A fetch that failed through ANY import path is remembered, shown, and skipped by the bulk run.
        expect($rows[$gold]['import_failed'])->toBe('cloudflare_block')
            ->and($rows[$gold]['cooling_off'])->toBeTrue()
            ->and($rows[$gold]['importable'])->toBeTrue();
        $bulk = app(App\Services\Hypercites\CitedWorksQuery::class)
            ->importableExternal(['type' => 'journal', 'column' => 'journal_source_id', 'id' => $journal->id])
            ->pluck('canonical_id');
        expect($bulk)->not->toContain($gold);
        // …and a later success clears it.
        App\Jobs\ImportWorkJob::rememberAttempt($gold, 'assigned', null);
        expect(hxDb()->table('harvest_attempts')->where('canonical_source_id', $gold)->exists())->toBeFalse();

        expect($rows[$bronze]['license'])->toBe('All-Rights-Reserved')
            ->and($rows[$bronze]['hostable'])->toBeFalse()
            ->and($rows[$bronze]['importable'])->toBeFalse();
        expect($rows[$ccby]['license'])->toBe('CC-BY')
            ->and($rows[$ccby]['importable'])->toBeTrue();
        expect($rows[$claimed]['importable'])->toBeFalse()
            ->and($rows[$claimed]['claimed_open'])->toBeTrue()
            ->and($rows[$claimed]['open_state'])->toBe('unchecked');
        expect($rows[$byDoi]['held'])->toBeTrue()
            ->and($rows[$byDoi]['importable'])->toBeFalse()
            ->and($rows[$byDoi]['held_url'])->toBe(url('/' . $copy));
    } finally {
        hxDb()->table('library')->where('book', $copy)->delete();
        hxDb()->table('work_imports')->where('id', $wi)->delete();
    }
});

test('verify-source confirms an open claim only from a non-aggregator, never from a file that merely downloads', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $article = hxSeedHeldWork($journal->id, 'HX Verify Root');
    \App\Services\Licensing\Sources\PoliteHttp::$intervalScale = 0;

    $mk = function (string $title, array $attrs) use ($article) {
        $id = (string) Str::uuid();
        hxDb()->table('canonical_source')->insert($attrs + [
            'id' => $id, 'title' => $title, 'is_oa' => true, 'doi' => '10.5555/hxv.' . strtolower(Str::random(8)),
            // The copy cache is already filled, so the check never has to gather from the indexes.
            'oa_locations' => json_encode(['v' => 2, 'locations' => []]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        hxDb()->table('bibliography')->insert([
            'book' => $article['book'], 'referenceId' => 'v' . Str::random(5), 'content' => 'HX ref',
            'canonical_source_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    // The HAL shape: an index lists a licensed repository copy, but the file is restricted.
    $restricted = $mk('HX Restricted Repo', ['oa_status' => 'green', 'work_license' => 'cc-by-nc-sa', 'pdf_url' => 'https://hal.science/hal-1/document']);
    // The JSTOR shape: a publisher PDF that is only the title page. Never probed, never confirmed.
    $titlePage = $mk('HX Title Page', ['oa_status' => 'hybrid', 'work_license' => 'cc-by', 'pdf_url' => 'https://www.jstor.org/stable/pdf/x.1.pdf']);
    $deposited = $mk('HX Publisher Deposit', ['oa_status' => 'gold', 'pdf_url' => 'https://www.tandfonline.com/doi/pdf/x']);
    $answers = $mk('HX Repo Answers', ['oa_status' => 'green', 'pdf_url' => 'https://zenodo.org/record/9/files/a.pdf']);
    // A repository copy that DOES download but is filed as a "submitted version" (the real HAL
    // case was a French translation): a different text, so it confirms nothing.
    $preprint = $mk('HX Submitted Version', ['oa_status' => 'green', 'pdf_url' => 'https://zenodo.org/record/7/files/fr.pdf',
        'oa_locations' => json_encode(['v' => 2, 'locations' => [
            ['pdf_url' => 'https://zenodo.org/record/7/files/fr.pdf', 'landing_page_url' => null, 'host_type' => 'repository', 'source' => 'openalex', 'version' => 'submittedVersion'],
        ]])]);
    $depositedDoi = hxDb()->table('canonical_source')->where('id', $deposited)->value('doi');

    Http::fake([
        'api.crossref.org/works/' . rawurlencode($depositedDoi) . '*' => Http::response(['message' => ['license' => [
            ['URL' => 'https://creativecommons.org/licenses/by/4.0/', 'content-version' => 'vor'],
        ]]]),
        'api.crossref.org/*'   => Http::response(['message' => ['license' => [
            ['URL' => 'https://www.springer.com/tdm', 'content-version' => 'tdm'],
        ]]]),
        'api.datacite.org/*'   => Http::response([], 404),
        'hal.science/*'        => Http::response('<html><body>Restricted access</body></html>'),
        'zenodo.org/*'         => Http::response("%PDF-1.7\n…"),
        '*'                    => Http::response('', 404),
    ]);

    $verify = fn (string $id) => $this->postJson("/api/maintainer/hypercites/{$journal->slug}/verify-source", ['canonical_source_id' => $id])
        ->assertOk()->json('row');

    $r = $verify($restricted);
    expect($r['open_state'])->toBe('unconfirmed')->and($r['importable'])->toBeFalse()->and($r['claimed_open'])->toBeTrue();
    $r = $verify($titlePage);
    expect($r['open_state'])->toBe('unconfirmed')->and($r['importable'])->toBeFalse();
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'jstor.org'));
    $r = $verify($deposited);
    expect($r['open_state'])->toBe('confirmed')->and($r['importable'])->toBeTrue()
        ->and($r['open_basis'])->toContain('Crossref');
    expect($verify($preprint)['open_state'])->toBe('unconfirmed');
    $r = $verify($answers);
    // A repository file that downloads is NOT confirmation — a probe cannot see whether it is
    // this work (the indexes attached an unrelated French text to a real article's DOI).
    expect($r['open_state'])->toBe('unconfirmed')->and($r['open_basis'])->toContain('zenodo.org')
        ->and($r['importable'])->toBeFalse();

    // The verdict is remembered: the plain list now reports it without asking again.
    $rows = collect($this->getJson("/api/maintainer/hypercites/{$journal->slug}/most-cited")->assertOk()->json('external'))->keyBy('canonical_id');
    expect($rows[$deposited]['importable'])->toBeTrue()->and($rows[$restricted]['open_state'])->toBe('unconfirmed');

    // A work the collection does not cite cannot be checked through it.
    $this->postJson("/api/maintainer/hypercites/{$journal->slug}/verify-source", ['canonical_source_id' => (string) Str::uuid()])
        ->assertStatus(422);
});

test('import-source queues a run for an importable work and refuses a non-OA one', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $oaId = (string) Str::uuid();
    hxDb()->table('canonical_source')->insert([
        'id'         => $oaId,
        'title'      => 'HX Importable',
        'is_oa'      => true,
        'pdf_url'    => 'https://example.org/x.pdf',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $closedId = (string) Str::uuid();
    hxDb()->table('canonical_source')->insert([
        'id'         => $closedId,
        'title'      => 'HX Paywalled',
        'is_oa'      => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $ok = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-source", [
        'canonical_source_id' => $oaId,
    ])->assertOk()->json();
    expect($ok['already_running'])->toBeFalse();
    Queue::assertPushed(\App\Jobs\ImportCitedSourceJob::class, 1);

    $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-source", [
        'canonical_source_id' => $closedId,
    ])->assertStatus(422)->assertJson(['refusal' => 'not_importable']);

    $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-source", [
        'canonical_source_id' => 'nonsense',
    ])->assertStatus(422);
});

// ── Detection end-to-end (inline, no queue) ──

test('the detector builds a matched, quote-bearing candidate from seeded articles', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $citing = hxSeedHeldWork($journal->id, 'HX Detect Citing');
    $cited = hxSeedHeldWork($journal->id, 'HX Detect Cited');

    $quote = 'a genuinely distinctive passage about planetary social policy that is long enough';
    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_n1',
        1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">They argue that "' . $quote
            . '" <a href="#smith2024" class="in-text-citation">(Smith 2024)</a>.</p>'
    );
    hxSeedNode(
        $cited['book'],
        $cited['book'] . '_n3',
        3,
        '<p id="30" data-node-id="' . $cited['book'] . '_n3">We contend that ' . $quote . ', now and here.</p>'
    );

    hxDb()->table('bibliography')->insert([
        'book'                => $citing['book'],
        'referenceId'         => 'smith2024',
        'content'             => 'Smith (2024) HX Detect Cited.',
        'canonical_source_id' => $cited['canonical_id'],
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);
    // The cited article carries a bibliography row too, so the detector doesn't
    // try to citation:scan it (which would hit external APIs in a test).
    hxDb()->table('bibliography')->insert([
        'book'        => $cited['book'],
        'referenceId' => 'placeholder',
        'content'     => 'placeholder',
        'match_method' => 'no_match', // reads as ATTEMPTED — else the detector fires a real scan (LLM) in tests
        'created_at'  => now(),
        'updated_at'  => now(),
    ]);

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);

    $counts = app(\App\Services\Hypercites\CandidateDetector::class)
        ->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );

    expect($counts['candidates'])->toBe(1);
    expect($counts['matched'])->toBe(1);

    $candidate = hxDb()->table('hypercite_candidates')
        ->where('citing_book', $citing['book'])
        ->where('reference_id', 'smith2024')
        ->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->status)->toBe('matched');
    expect((bool) $candidate->has_quote)->toBeTrue();
    expect($candidate->quote_kind)->toBe('inline');
    expect($candidate->match_method)->toBe('exact');
    expect(json_decode($candidate->match_node_ids, true))->toBe([$cited['book'] . '_n3']);
    expect((bool) $candidate->is_internal)->toBeTrue();

    $span = json_decode($candidate->match_char_data, true)[$cited['book'] . '_n3'];
    $citedPlain = hxDb()->table('nodes')->where('book', $cited['book'])->value('plainText');
    expect(mb_substr($citedPlain, $span['charStart'], $span['charEnd'] - $span['charStart']))->toBe($quote);

    // Re-running upserts rather than duplicating, and a rejection survives it.
    hxDb()->table('hypercite_candidates')->where('id', $candidate->id)->update(['status' => 'rejected']);
    app(\App\Services\Hypercites\CandidateDetector::class)
        ->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );
    expect(hxDb()->table('hypercite_candidates')->where('citing_book', $citing['book'])->count())->toBe(1);
    expect(hxDb()->table('hypercite_candidates')->where('id', $candidate->id)->value('status'))->toBe('rejected');
});

test('a re-detect parks an applied candidate whose node moved, and never re-promotes it', function () {
    // The second half of the prod ↗↗ cascade. The old code demoted an applied
    // row to `pending` ONCE; the next detect matched neither special case, fell
    // through to the generic update, and wrote `matched` — a row with a live
    // hypercite became approvable again, and one click minted a second ↗.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $fx = hxSeedMatchedCandidate($journal);

    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")->assertOk();
    $mintedId = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->value('hypercite_id');

    // Both books have been ATTEMPTED, so detect skips the bibliography scan.
    hxDb()->table('bibliography')->where('book', $fx['citing']['book'])->update(['match_method' => 'doi']);
    hxDb()->table('bibliography')->insert([
        'book'         => $fx['cited']['book'],
        'referenceId'  => 'placeholder',
        'content'      => 'placeholder',
        'match_method' => 'no_match',
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    // A reconvert rewrites the citing node under the live hypercite. Marker and
    // quote survive, so detection still derives the same candidate — it is the
    // HASH that moved.
    $spliced = hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content');
    $drifted = str_replace('</p>', ' A sentence added by the reconvert.</p>', $spliced);
    hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->update(['content' => $drifted, 'plainText' => strip_tags($drifted)]);

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);
    $detect = function () use ($journal, $runId) {
        app(\App\Services\Hypercites\CandidateDetector::class)->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );
    };

    $detect();
    $row = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->first();
    expect($row->status)->toBe('pending');
    expect($row->error)->toBe('content_changed_since_apply');
    expect($row->hypercite_id)->toBe($mintedId);

    // THIS is the pass that used to hand it back as `matched`.
    $detect();
    $row = hxDb()->table('hypercite_candidates')->where('id', $fx['candidate_id'])->first();
    expect($row->status)->toBe('pending');
    expect($row->hypercite_id)->toBe($mintedId);

    // So the console cannot mint over the live one, and nothing was duplicated.
    $this->postJson("/api/maintainer/hypercites/candidates/{$fx['candidate_id']}/approve")
        ->assertStatus(409)->assertJson(['refusal' => 'already_minted']);
    expect(hxDb()->table('hypercites')->where('book', $fx['cited']['book'])->count())->toBe(1);
    expect(substr_count((string) hxDb()->table('nodes')
        ->where('book', $fx['citing']['book'])
        ->where('node_id', $fx['citing']['book'] . '_n1')
        ->value('content'), 'class="open-icon"'))->toBe(1);
});

test('a multi-paragraph blockquote with a trailing attribution still matches the cited text', function () {
    // The production failure this covers, end to end. A blockquote is a quote
    // with no marks saying where it stops, so it reaches the locator carrying
    // (a) its own trailing citation and (b) paragraph-join glue — `plainText`
    // is strip_tags of the HTML, which joins `</p><p>` with NOTHING, so the
    // block reads "…document content.The same passage…". Neither the exact nor
    // the straddle stage can match through that, and the fuzzy fallback slides
    // its fixed-length window off the true span, minting a wrong cited-side
    // range. Cleaned, this matches verbatim.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $citing = hxSeedHeldWork($journal->id, 'HX Block Citing');
    $cited = hxSeedHeldWork($journal->id, 'HX Block Cited');

    $para1 = 'Indexing is a process in which terms are assigned by human indexers '
        . 'according to their perception and understanding of the document content.';
    $para2 = 'The assignment is subsequently filed alphabetically or in some other sequence.';

    // Intro sentence ending in a colon, carrying the only citation marker.
    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_n1',
        1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">As it has been put '
            . '(<a href="#qin2000" class="in-text-citation">Qin, 2000</a>):</p>'
    );
    // …and the block it introduces: two paragraphs, plus the citing author's
    // own attribution, which appears nowhere in the source.
    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_bq',
        2,
        '<blockquote id="20" data-node-id="' . $citing['book'] . '_bq">'
            . '<p>' . $para1 . '</p><p>' . $para2 . '(Qin,2000, p. 166)</p></blockquote>',
        'blockquote'
    );
    // The cited work carries the passage as ordinary prose, properly spaced.
    hxSeedNode(
        $cited['book'],
        $cited['book'] . '_n3',
        3,
        '<p id="30" data-node-id="' . $cited['book'] . '_n3">' . $para1 . ' ' . $para2 . '</p>'
    );

    hxDb()->table('bibliography')->insert([
        'book'                => $citing['book'],
        'referenceId'         => 'qin2000',
        'content'             => 'Qin (2000) HX Block Cited.',
        'canonical_source_id' => $cited['canonical_id'],
        'match_method'        => 'doi',
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);
    hxDb()->table('bibliography')->insert([
        'book'         => $cited['book'],
        'referenceId'  => 'placeholder',
        'content'      => 'placeholder',
        'match_method' => 'no_match',
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);

    app(\App\Services\Hypercites\CandidateDetector::class)
        ->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );

    $candidate = hxDb()->table('hypercite_candidates')
        ->where('citing_book', $citing['book'])
        ->where('reference_id', 'qin2000')
        ->first();

    expect($candidate)->not->toBeNull();
    expect($candidate->quote_kind)->toBe('blockquote');
    // The quote lives in the BLOCK, not in the node carrying the marker.
    expect($candidate->quote_node_id)->toBe($citing['book'] . '_bq');
    expect($candidate->citing_node_id)->toBe($citing['book'] . '_n1');

    // The stored text is the borrowed words only — attribution gone, the
    // paragraph join repaired.
    expect($candidate->quote_text)->toBe($para1 . ' ' . $para2);
    expect($candidate->quote_text)->not->toContain('p. 166');
    expect($candidate->quote_text)->not->toContain('content.The');

    // …and it lands on hard evidence, not the fuzzy fallback.
    expect($candidate->status)->toBe('matched');
    expect($candidate->match_method)->toBe('exact');
    $span = json_decode($candidate->match_char_data, true)[$cited['book'] . '_n3'];
    $citedPlain = hxDb()->table('nodes')->where('book', $cited['book'])
        ->where('node_id', $cited['book'] . '_n3')->value('plainText');
    expect(mb_substr($citedPlain, $span['charStart'], $span['charEnd'] - $span['charStart']))
        ->toBe($para1 . ' ' . $para2);

    // Strong as that match is, a blockquote is never minted unattended: its
    // attribution is inferred from position, not written by the author.
    expect(\App\Services\Hypercites\AutoApprovePolicy::qualifies($candidate))->toBeFalse();
});

test('every occurrence is stored, the body one ranks first, and the reviewer can move the target', function () {
    // The live UX failure: a quote matching 9 places showed "9 occurrences —
    // check it's the right one" while displaying the only location kept, which
    // in an OA article is the title block. Here the SAME phrase appears in the
    // cited work's title node and in its body.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $title = 'Promoting meaningful and equitable relationships? Exploring the '
        . 'Global Challenges Research Fund funding criteria';
    $citing = hxSeedHeldWork($journal->id, 'HX Occurrence Citing');
    $cited = hxSeedHeldWork($journal->id, 'HX Occurrence Cited', ['title' => $title]);

    $quote = 'meaningful and equitable research partnerships across the whole programme';

    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_n1',
        1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">GCRF explicitly called for "' . $quote
            . '" (<a href="#grieve2020" class="in-text-citation">Grieve and Mitchell, 2020</a>: 514).</p>'
    );
    // Front matter FIRST in document order — the trap.
    hxSeedNode($cited['book'], $cited['book'] . '_front', 1,
        '<p id="1" data-node-id="' . $cited['book'] . '_front">' . $title
            . '. This paper asks for ' . $quote . ' and reports on them.</p>');
    hxSeedNode($cited['book'], $cited['book'] . '_body', 5,
        '<p id="5" data-node-id="' . $cited['book'] . '_body">We argue throughout for '
            . $quote . ', which the criteria did not deliver.</p>');

    hxDb()->table('bibliography')->insert([
        'book'                => $citing['book'],
        'referenceId'         => 'grieve2020',
        'content'             => 'Grieve and Mitchell (2020).',
        'canonical_source_id' => $cited['canonical_id'],
        'match_method'        => 'doi',
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);
    hxDb()->table('bibliography')->insert([
        'book' => $cited['book'], 'referenceId' => 'placeholder', 'content' => 'placeholder',
        'match_method' => 'no_match', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $detect = function () use ($journal) {
        $runId = (string) Str::uuid();
        hxDb()->table('hypercite_runs')->insert([
            'id' => $runId, 'journal_source_id' => $journal->id, 'action' => 'detect',
            'status' => 'running', 'counts' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\App\Services\Hypercites\CandidateDetector::class)->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );
    };
    $detect();

    $candidate = hxDb()->table('hypercite_candidates')
        ->where('citing_book', $citing['book'])->where('reference_id', 'grieve2020')->first();

    // Both places kept — that list is what the picker steps through.
    $locations = json_decode((string) $candidate->match_locations, true);
    expect($locations)->toHaveCount(2);
    expect($candidate->match_occurrences)->toBe(2);

    // …and the BODY one is the default, though it comes second in the document.
    expect($locations[0]['node_ids'])->toBe([$cited['book'] . '_body']);
    expect($locations[1]['node_ids'])->toBe([$cited['book'] . '_front']);
    expect((int) $candidate->match_location_index)->toBe(0);
    expect(json_decode((string) $candidate->match_node_ids, true))->toBe([$cited['book'] . '_body']);

    // Each location carries its own stale guard, or mint would refuse.
    foreach ($locations as $location) {
        expect($location['cited_content_hash'])->toBeString();
    }

    // ── Move the target to the front-matter occurrence ──
    $this->postJson("/api/maintainer/hypercites/candidates/{$candidate->id}/occurrence", ['index' => 1])
        ->assertOk()->assertJson(['chosen' => 1]);

    $moved = hxDb()->table('hypercite_candidates')->where('id', $candidate->id)->first();
    expect((int) $moved->match_location_index)->toBe(1);
    expect(json_decode((string) $moved->match_node_ids, true))->toBe([$cited['book'] . '_front']);
    expect($moved->cited_content_hash)->toBe($locations[1]['cited_content_hash']);

    // An out-of-range index is refused rather than silently clamped.
    $this->postJson("/api/maintainer/hypercites/candidates/{$candidate->id}/occurrence", ['index' => 7])
        ->assertStatus(422)->assertJson(['refusal' => 'no_such_occurrence']);

    // ── A re-detect must not undo the reviewer's choice ──
    $detect();
    $afterRedetect = hxDb()->table('hypercite_candidates')->where('id', $candidate->id)->first();
    expect((int) $afterRedetect->match_location_index)->toBe(1);
    expect(json_decode((string) $afterRedetect->match_node_ids, true))->toBe([$cited['book'] . '_front']);

    // ── Approve mints against the CHOSEN occurrence, not the ranked default ──
    $this->postJson("/api/maintainer/hypercites/candidates/{$candidate->id}/approve")->assertOk();
    $hypercite = hxDb()->table('hypercites')->where('book', $cited['book'])->first();
    expect(json_decode((string) $hypercite->node_id, true))->toBe([$cited['book'] . '_front']);
    expect(array_keys(json_decode((string) $hypercite->charData, true)))->toBe([$cited['book'] . '_front']);

    // …and the target is frozen once minted: revert first.
    $this->postJson("/api/maintainer/hypercites/candidates/{$candidate->id}/occurrence", ['index' => 0])
        ->assertStatus(409)->assertJson(['refusal' => 'already_minted']);
});

test('a re-detect resets the pick when the chosen occurrence is gone from the cited text', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $citing = hxSeedHeldWork($journal->id, 'HX Vanish Citing');
    $cited = hxSeedHeldWork($journal->id, 'HX Vanish Cited');
    $quote = 'a passage repeated in two separate places of the cited work entirely';

    hxSeedNode($citing['book'], $citing['book'] . '_n1', 1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">They write "' . $quote
            . '" (<a href="#w2020" class="in-text-citation">W 2020</a>).</p>');
    hxSeedNode($cited['book'], $cited['book'] . '_a', 1,
        '<p id="1" data-node-id="' . $cited['book'] . '_a">First: ' . $quote . '.</p>');
    hxSeedNode($cited['book'], $cited['book'] . '_b', 5,
        '<p id="5" data-node-id="' . $cited['book'] . '_b">Second: ' . $quote . '.</p>');

    hxDb()->table('bibliography')->insert([
        'book' => $citing['book'], 'referenceId' => 'w2020', 'content' => 'W (2020).',
        'canonical_source_id' => $cited['canonical_id'], 'match_method' => 'doi',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    hxDb()->table('bibliography')->insert([
        'book' => $cited['book'], 'referenceId' => 'placeholder', 'content' => 'placeholder',
        'match_method' => 'no_match', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $detect = function () use ($journal) {
        $runId = (string) Str::uuid();
        hxDb()->table('hypercite_runs')->insert([
            'id' => $runId, 'journal_source_id' => $journal->id, 'action' => 'detect',
            'status' => 'running', 'counts' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\App\Services\Hypercites\CandidateDetector::class)->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );
    };
    $detect();

    $candidate = hxDb()->table('hypercite_candidates')->where('citing_book', $citing['book'])->first();
    $this->postJson("/api/maintainer/hypercites/candidates/{$candidate->id}/occurrence", ['index' => 1])
        ->assertOk();

    // The chosen passage is edited out of the cited work.
    hxDb()->table('nodes')->where('book', $cited['book'])->where('node_id', $cited['book'] . '_b')
        ->update(['content' => '<p id="5" data-node-id="' . $cited['book'] . '_b">Second: something else now.</p>',
            'plainText' => 'Second: something else now.']);

    $detect();

    // The pick cannot be honoured, so the fresh top-ranked location stands —
    // and the row is workable rather than pointing at text that is gone.
    $after = hxDb()->table('hypercite_candidates')->where('id', $candidate->id)->first();
    expect((int) $after->match_location_index)->toBe(0);
    expect(json_decode((string) $after->match_node_ids, true))->toBe([$cited['book'] . '_a']);
    expect($after->match_occurrences)->toBe(1);
});

test('a quoted title containing a possessive plural is resolved against the cited text', function () {
    // The GSCJ failure: single-quote house style makes `learners'` identical
    // to a closing mark, so the quote was truncated mid-title. The cited
    // article's own h1 is the disambiguator — detection must store the FULL
    // title and locate it, not the truncated prefix.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $citing = hxSeedHeldWork($journal->id, 'HX Reform Article');
    $cited = hxSeedHeldWork($journal->id, 'HX Nepal Article');

    $title = "(Dis)connection between curriculum, pedagogy and learners' lived experience "
        . "in Nepal's secondary schools: an environmental (in)justice perspective";
    $truncated = '(Dis)connection between curriculum, pedagogy and learners';

    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_n1',
        1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">In \'' . $title
            . '\', for example, the authors (<a href="#paudel2024" class="in-text-citation">Paudel et al, 2024</a>) show the gap.</p>'
    );
    // The cited article carries the title as its h1 — exactly the shape the
    // live corpus had.
    hxSeedNode($cited['book'], $cited['book'] . '_h1', 1,
        '<h1 id="1" data-node-id="' . $cited['book'] . '_h1">' . $title . '</h1>', 'h1');
    hxSeedNode($cited['book'], $cited['book'] . '_n2', 2,
        '<p id="2" data-node-id="' . $cited['book'] . '_n2">This paper offers a novel analysis of Nepal\'s provision.</p>');

    hxDb()->table('bibliography')->insert([
        'book'                => $citing['book'],
        'referenceId'         => 'paudel2024',
        'content'             => 'Paudel et al (2024) HX Nepal Article.',
        'canonical_source_id' => $cited['canonical_id'],
        'match_method'        => 'doi',
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);
    hxDb()->table('bibliography')->insert([
        'book'         => $cited['book'],
        'referenceId'  => 'placeholder',
        'content'      => 'placeholder',
        'match_method' => 'no_match',
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);

    app(\App\Services\Hypercites\CandidateDetector::class)
        ->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );

    $candidate = hxDb()->table('hypercite_candidates')
        ->where('citing_book', $citing['book'])
        ->where('reference_id', 'paudel2024')
        ->first();

    expect($candidate)->not->toBeNull();
    expect($candidate->status)->toBe('matched');
    expect($candidate->quote_text)->toBe($title);          // NOT the truncated prefix
    expect($candidate->quote_text)->not->toBe($truncated);
    expect($candidate->match_method)->toBe('exact');
    expect(json_decode($candidate->match_node_ids, true))->toBe([$cited['book'] . '_h1']);

    // The stored span covers the whole title in the cited h1.
    $span = json_decode($candidate->match_char_data, true)[$cited['book'] . '_h1'];
    $citedPlain = hxDb()->table('nodes')->where('book', $cited['book'])
        ->where('node_id', $cited['book'] . '_h1')->value('plainText');
    expect(mb_substr($citedPlain, $span['charStart'], $span['charEnd'] - $span['charStart']))->toBe($title);
});

test('a quote is not attributed to a later citation whose own text repeats it', function () {
    // The GSCJ mis-pairing: the citing paragraph quotes Mehta and cites
    // Srivastava later in the same sentence. Srivastava's article ALSO quotes
    // Mehta, so the text matched there — producing a hypercite claiming the
    // words came from Srivastava. Both cited works are held here, so the only
    // thing that can separate them is WHICH marker attributes the quote.
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $citing = hxSeedHeldWork($journal->id, 'HX Transformative Environments');
    $mehta = hxSeedHeldWork($journal->id, 'HX Transformation as Praxis');       // the true source
    $srivastava = hxSeedHeldWork($journal->id, 'HX Praxis of Transformation');  // quotes Mehta too

    $quote = 'reflexive process involving both a critique of the existing social '
        . 'arrangements/status quo and the search for alternatives';

    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_n1',
        1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">In TAPESTRY, praxis is understood as a \''
            . $quote . '\' (<a href="#mehta2021" class="in-text-citation">Mehta et al, 2021a</a>: 112). '
            . 'The articles in this collection (especially <a href="#srivastava2026" class="in-text-citation">Srivastava et al, 2026</a>) unpack the dynamics.</p>'
    );

    // Both cited books contain the quote — Mehta as its author, Srivastava as
    // a quoter of Mehta.
    hxSeedNode($mehta['book'], $mehta['book'] . '_n1', 1,
        '<p id="1" data-node-id="' . $mehta['book'] . '_n1">We define praxis as a ' . $quote . ' in this project.</p>');
    hxSeedNode($srivastava['book'], $srivastava['book'] . '_n1', 1,
        '<p id="1" data-node-id="' . $srivastava['book'] . '_n1">Mehta et al describe praxis as \'a ' . $quote . '\' (2021a).</p>');

    foreach ([['mehta2021', $mehta], ['srivastava2026', $srivastava]] as [$refId, $work]) {
        hxDb()->table('bibliography')->insert([
            'book'                => $citing['book'],
            'referenceId'         => $refId,
            'content'             => 'HX ref ' . $refId,
            'canonical_source_id' => $work['canonical_id'],
            'match_method'        => 'doi',
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }
    foreach ([$mehta['book'], $srivastava['book']] as $book) {
        hxDb()->table('bibliography')->insert([
            'book' => $book, 'referenceId' => 'placeholder', 'content' => 'placeholder',
            'match_method' => 'no_match', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id' => $runId, 'journal_source_id' => $journal->id, 'action' => 'detect',
        'status' => 'running', 'counts' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(\App\Services\Hypercites\CandidateDetector::class)
        ->detect(
            \App\Services\Hypercites\DetectionScope::forJournal(\App\Models\JournalSource::find($journal->id)),
            $runId,
        );

    // Mehta — the attributing citation — owns the quote and matches.
    $mehtaCandidate = hxDb()->table('hypercite_candidates')
        ->where('citing_book', $citing['book'])->where('reference_id', 'mehta2021')->first();
    expect($mehtaCandidate)->not->toBeNull();
    expect((bool) $mehtaCandidate->has_quote)->toBeTrue();
    expect($mehtaCandidate->status)->toBe('matched');
    expect($mehtaCandidate->cited_book)->toBe($mehta['book']);

    // Srivastava — cited later, and their article repeats the same words —
    // gets NO quote, so it can never be minted as a quote hypercite.
    $srivastavaCandidate = hxDb()->table('hypercite_candidates')
        ->where('citing_book', $citing['book'])->where('reference_id', 'srivastava2026')->first();
    expect($srivastavaCandidate)->not->toBeNull();
    expect((bool) $srivastavaCandidate->has_quote)->toBeFalse();
    expect($srivastavaCandidate->status)->toBe('pending');
    expect($srivastavaCandidate->quote_text)->toBeNull();
});

// ── Shelf scopes: a public shelf reuses the whole pipeline ──

function hxSeedShelf(string $visibility = 'public'): object
{
    $row = [
        'id'         => (string) Str::uuid(),
        'creator'    => 'hx_shelf_owner',
        'name'       => 'HX Shelf ' . Str::random(6),
        'slug'       => 'hx-shelf-' . Str::lower(Str::random(8)),
        'visibility' => $visibility,
        'created_at' => now(),
        'updated_at' => now(),
    ];
    hxDb()->table('shelves')->insert($row);

    return (object) $row;
}

function hxShelveBook(string $shelfId, string $book): void
{
    hxDb()->table('shelf_items')->insert([
        'shelf_id' => $shelfId,
        'book'     => $book,
        'added_at' => now(),
    ]);
}

test('the shelf detail page renders for a public shelf and 404s for a private one', function () {
    $public = hxSeedShelf('public');
    $private = hxSeedShelf('private');

    $this->get('/maintainer/hypercites/shelf/' . $public->id)->assertNotFound(); // guest

    $this->loginUser(['is_admin' => true]);
    $this->get('/maintainer/hypercites/shelf/' . $public->id)->assertOk()->assertViewIs('maintainer-hypercites');
    $this->get('/maintainer/hypercites/shelf/' . $private->id)->assertNotFound();
    $this->getJson('/api/maintainer/hypercites/shelf/' . $private->id . '/candidates')->assertStatus(404);
});

test('the picker lists public shelves (journal shelves excluded) with item counts', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $shelf = hxSeedShelf('public');
    hxSeedShelf('private'); // never listed

    $work = hxSeedHeldWork(null, 'HX Shelved Book');
    hxShelveBook($shelf->id, $work['book']);

    // A journal's own shelf must not appear twice — it's already the journal row.
    $journalShelf = hxSeedShelf('public');
    hxDb()->table('journal_sources')->where('id', $journal->id)->update(['shelf_id' => $journalShelf->id]);

    $body = $this->getJson('/api/maintainer/hypercites/journals')->assertOk()->json();
    $shelves = collect($body['shelves']);

    $row = $shelves->firstWhere('shelf_id', $shelf->id);
    expect($row)->not->toBeNull();
    expect($row['item_count'])->toBe(1);
    expect($shelves->pluck('shelf_id'))->not->toContain($journalShelf->id);
    expect($shelves->filter(fn ($s) => str_starts_with((string) $s['name'], 'HX '))->pluck('shelf_id'))
        ->not->toContain(hxDb()->table('shelves')->where('visibility', 'private')->where('name', 'LIKE', 'HX %')->value('id'));
});

test('the detector runs over a public shelf and shelf candidates stay scoped to it', function () {
    $this->loginUser(['is_admin' => true]);
    $shelf = hxSeedShelf('public');

    $citing = hxSeedHeldWork(null, 'HX Shelf Citing');
    $cited = hxSeedHeldWork(null, 'HX Shelf Cited');
    hxShelveBook($shelf->id, $citing['book']);
    hxShelveBook($shelf->id, $cited['book']);

    $quote = 'shelves are just collections of citing books and deserve the same machinery';
    hxSeedNode(
        $citing['book'],
        $citing['book'] . '_n1',
        1,
        '<p id="10" data-node-id="' . $citing['book'] . '_n1">Indeed, "' . $quote
            . '" <a href="#doe2025" class="in-text-citation">(Doe 2025)</a>.</p>'
    );
    hxSeedNode(
        $cited['book'],
        $cited['book'] . '_n2',
        2,
        '<p id="20" data-node-id="' . $cited['book'] . '_n2">We hold that ' . $quote . ' in the end.</p>'
    );
    hxDb()->table('bibliography')->insert([
        'book'                => $citing['book'],
        'referenceId'         => 'doe2025',
        'content'             => 'Doe (2025) HX Shelf Cited.',
        'canonical_source_id' => $cited['canonical_id'],
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);
    hxDb()->table('bibliography')->insert([
        'book'        => $cited['book'],
        'referenceId' => 'placeholder',
        'content'     => 'placeholder',
        'match_method' => 'no_match', // reads as ATTEMPTED — else the detector fires a real scan (LLM) in tests
        'created_at'  => now(),
        'updated_at'  => now(),
    ]);

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'         => $runId,
        'shelf_id'   => $shelf->id,
        'action'     => 'detect',
        'status'     => 'running',
        'counts'     => '{}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $shelfRow = hxDb()->table('shelves')->where('id', $shelf->id)->first();
    $counts = app(\App\Services\Hypercites\CandidateDetector::class)
        ->detect(\App\Services\Hypercites\DetectionScope::forShelf($shelfRow), $runId);

    expect($counts['matched'])->toBe(1);

    $candidate = hxDb()->table('hypercite_candidates')->where('citing_book', $citing['book'])->first();
    expect($candidate->shelf_id)->toBe($shelf->id);
    expect($candidate->journal_source_id)->toBeNull();
    expect((bool) $candidate->is_internal)->toBeTrue(); // cited book is on the same shelf

    // The shelf candidates endpoint returns it; an unrelated journal's doesn't.
    $body = $this->getJson('/api/maintainer/hypercites/shelf/' . $shelf->id . '/candidates')->assertOk()->json();
    expect($body['scope']['scope_type'])->toBe('shelf');
    expect(collect($body['candidates'])->pluck('id'))->toContain($candidate->id);

    $journal = hxSeedJournal();
    $other = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates")->assertOk()->json();
    expect(collect($other['candidates'])->pluck('id'))->not->toContain($candidate->id);

    // And approve works identically from a shelf-scoped candidate.
    $approve = $this->postJson("/api/maintainer/hypercites/candidates/{$candidate->id}/approve")
        ->assertOk()->json();
    expect($approve['applied'])->toBeTrue();
    expect(hxDb()->table('hypercites')->where('book', $cited['book'])->count())->toBe(1);
});

test('an out-of-budget detect slice dispatches its own continuation on the same run', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    // Two articles, both with attempted bibliographies (no scans in tests).
    foreach ([1, 2] as $n) {
        $work = hxSeedHeldWork($journal->id, "HX Slice Article {$n}");
        hxSeedNode($work['book'], $work['book'] . '_n1', 1, '<p data-node-id="' . $work['book'] . '_n1">Plain text, no citations.</p>');
        hxDb()->table('bibliography')->insert([
            'book' => $work['book'], 'referenceId' => 'r1', 'content' => 'x',
            'match_method' => 'no_match', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'pending',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);

    // Budget 0 → the deadline is already past after the first book: the slice
    // must walk exactly one, stay 'running', and queue a continuation.
    (new \App\Jobs\DetectHyperciteCandidatesJob($runId, false, 0))
        ->handle(app(\App\Services\Hypercites\CandidateDetector::class), app(\App\Services\Hypercites\HyperciteMinter::class));

    $run = hxDb()->table('hypercite_runs')->where('id', $runId)->first();
    expect($run->status)->toBe('running');
    expect($run->step_detail)->toContain('continuing in a fresh job');
    $counts = json_decode((string) $run->counts, true);
    expect($counts['articles'])->toBe(1);
    expect($counts['stopped_early'])->toBe(1);
    Queue::assertPushed(\App\Jobs\DetectHyperciteCandidatesJob::class, 1);

    // No budget (the --sync path) → runs to completion, no continuation queued.
    (new \App\Jobs\DetectHyperciteCandidatesJob($runId, false, null))
        ->handle(app(\App\Services\Hypercites\CandidateDetector::class), app(\App\Services\Hypercites\HyperciteMinter::class));
    $run = hxDb()->table('hypercite_runs')->where('id', $runId)->first();
    expect($run->status)->toBe('completed');
    Queue::assertPushed(\App\Jobs\DetectHyperciteCandidatesJob::class, 1); // still just the one
});

/**
 * The run panel's data contract. A detect over a journal is measured in HOURS — a first pass
 * resolves every book's bibliography against an LLM — and the console reported it as one prose
 * sentence with no denominator, which is indistinguishable from a dead queue worker.
 *
 * `progress` is the live beat and `counts` is the verdict: two columns because the job overwrites
 * `counts` wholesale when it finishes, so a mid-run beat parked there both gets clobbered and
 * reads as a final result in the meantime.
 */
test('a detect writes a structured progress beat per book, numbers its slices, and clears it when terminal', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    foreach ([1, 2] as $n) {
        $work = hxSeedHeldWork($journal->id, "HX Progress Article {$n}");
        hxSeedNode($work['book'], $work['book'] . '_n1', 1, '<p data-node-id="' . $work['book'] . '_n1">Plain text, no citations.</p>');
        hxDb()->table('bibliography')->insert([
            'book' => $work['book'], 'referenceId' => 'r1', 'content' => 'x',
            'match_method' => 'no_match', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $runId = (string) Str::uuid();
    hxDb()->table('hypercite_runs')->insert([
        'id'                => $runId,
        'journal_source_id' => $journal->id,
        'action'            => 'detect',
        'status'            => 'running',
        'counts'            => '{}',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);

    $slice = fn (?int $budget) => (new \App\Jobs\DetectHyperciteCandidatesJob($runId, false, $budget))
        ->handle(app(\App\Services\Hypercites\CandidateDetector::class), app(\App\Services\Hypercites\HyperciteMinter::class));
    $progress = fn () => json_decode(
        (string) hxDb()->table('hypercite_runs')->where('id', $runId)->value('progress'),
        true
    );

    // First slice: one book walked, then out of budget. The beat names the phase, the position in
    // the scope list, and the book in hand — everything the bar and its line are drawn from.
    $slice(0);
    $beat = $progress();
    expect($beat['phase'])->toBe('scanning');
    expect($beat['n'])->toBe(1);
    expect($beat['total'])->toBe(2);
    expect($beat['title'])->toBe('HX Progress Article 1');
    expect($beat)->toHaveKeys(['candidates', 'matched', 'scanned']);
    // Pass 1 is implicit in the UI (no "pass N" suffix) but must be recorded, or the next slice
    // has nothing to increment from.
    expect($beat['pass'])->toBe(1);

    // A sliced run walks the scope list FROM THE TOP again, so n/total restarts. The pass number
    // is the only thing that stops that reading as the bar going backwards.
    $slice(0);
    $beat = $progress();
    expect($beat['n'])->toBe(1);
    expect($beat['pass'])->toBe(2);

    // While it is running the API hands the beat back DECODED — a raw jsonb pass-through would
    // reach the console as JSON inside JSON and render as nothing.
    $body = $this->getJson("/api/maintainer/hypercites/runs/{$runId}")->assertOk()->json();
    expect($body['progress'])->toBeArray();
    expect($body['progress']['pass'])->toBe(2);
    expect($body['progress']['total'])->toBe(2);

    // …and so does the candidates payload's active_run, so a REFRESHED page paints the panel from
    // the fetch it already makes rather than waiting on the first poll.
    $payload = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/candidates")->assertOk()->json();
    expect($payload['active_run']['id'])->toBe($runId);
    expect($payload['active_run']['progress']['pass'])->toBe(2);

    // Terminal: the beat is cleared. A finished run carrying the last book it touched would have
    // the console draw a half-full bar over a completed job.
    $slice(null);
    expect(hxDb()->table('hypercite_runs')->where('id', $runId)->value('status'))->toBe('completed');
    expect($progress())->toBeNull();
    expect($this->getJson("/api/maintainer/hypercites/runs/{$runId}")->assertOk()->json()['progress'])->toBeNull();
});

test('shelf detect queues a run keyed to the shelf', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $shelf = hxSeedShelf('public');

    $body = $this->postJson('/api/maintainer/hypercites/shelf/' . $shelf->id . '/detect')
        ->assertOk()->json();
    expect($body['already_running'])->toBeFalse();
    Queue::assertPushed(\App\Jobs\DetectHyperciteCandidatesJob::class, 1);

    $run = hxDb()->table('hypercite_runs')->where('id', $body['run_id'])->first();
    expect($run->shelf_id)->toBe($shelf->id);
    expect($run->journal_source_id)->toBeNull();
});

// ── Bulk import ──

test('import-cited-bulk queues a run with the scope column and work_limit, for both scopes', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $shelf = hxSeedShelf('public');

    $j = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-cited-bulk", ['limit' => 25])
        ->assertOk()->json();
    expect($j['already_running'])->toBeFalse();
    $run = hxDb()->table('hypercite_runs')->where('id', $j['run_id'])->first();
    expect($run->action)->toBe('import_cited_bulk');
    expect($run->journal_source_id)->toBe($journal->id);
    expect($run->shelf_id)->toBeNull();
    expect((int) $run->work_limit)->toBe(25);

    $s = $this->postJson('/api/maintainer/hypercites/shelf/' . $shelf->id . '/import-cited-bulk', ['limit' => 0])
        ->assertOk()->json();
    $shelfRun = hxDb()->table('hypercite_runs')->where('id', $s['run_id'])->first();
    expect($shelfRun->shelf_id)->toBe($shelf->id);
    expect($shelfRun->journal_source_id)->toBeNull();
    expect((int) $shelfRun->work_limit)->toBe(0);

    Queue::assertPushed(\App\Jobs\ImportCitedBulkJob::class, 2);

    // Not one of the offered caps → 422, nothing queued.
    $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-cited-bulk", ['limit' => 7])
        ->assertStatus(422);
    Queue::assertPushed(\App\Jobs\ImportCitedBulkJob::class, 2);
});

test('bulk and single imports on one scope guard each other, and bulk joins bulk', function () {
    Queue::fake();
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $oaId = (string) Str::uuid();
    hxDb()->table('canonical_source')->insert([
        'id'         => $oaId,
        'title'      => 'HX Guarded Importable',
        'is_oa'      => true,
        'pdf_url'    => 'https://example.org/g.pdf',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // A running bulk on the scope: a second bulk joins it, and a single import joins it too
    // (the bulk may be about to attempt that very canonical).
    $first = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-cited-bulk", ['limit' => 5])
        ->assertOk()->json();

    $secondBulk = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-cited-bulk", ['limit' => 5])
        ->assertOk()->json();
    expect($secondBulk['already_running'])->toBeTrue();
    expect($secondBulk['run_id'])->toBe($first['run_id']);

    $single = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-source", [
        'canonical_source_id' => $oaId,
    ])->assertOk()->json();
    expect($single['already_running'])->toBeTrue();
    expect($single['run_id'])->toBe($first['run_id']);
    expect($single['action'])->toBe('import_cited_bulk');
    Queue::assertPushed(\App\Jobs\ImportCitedBulkJob::class, 1);
    Queue::assertPushed(\App\Jobs\ImportCitedSourceJob::class, 0);

    // The other direction: a running single import blocks a fresh bulk on its scope.
    hxDb()->table('hypercite_runs')->where('id', $first['run_id'])->update(['status' => 'completed']);
    $singleRun = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-source", [
        'canonical_source_id' => $oaId,
    ])->assertOk()->json();
    expect($singleRun['already_running'])->toBeFalse();

    $blockedBulk = $this->postJson("/api/maintainer/hypercites/{$journal->slug}/import-cited-bulk", ['limit' => 5])
        ->assertOk()->json();
    expect($blockedBulk['already_running'])->toBeTrue();
    expect($blockedBulk['run_id'])->toBe($singleRun['run_id']);
    expect($blockedBulk['action'])->toBe('import_source');
});

test('most-cited carries the scope cited shelf once it exists', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();

    $before = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/most-cited")->assertOk()->json();
    expect($before['cited_shelf'])->toBeNull();

    $shelf = app(\App\Services\SourceHarvest\HarvestShelf::class)
        ->ensureCitedShelfFor($journal->display_name);
    expect($shelf->name)->toBe('Cited by: HX Journal');
    expect($shelf->creator)->toBe(\App\Services\CanonicalVersions\AutoVersionResolver::CREATOR);
    expect(hxDb()->table('shelves')->where('id', $shelf->id)->value('visibility'))->toBe('public');

    $after = $this->getJson("/api/maintainer/hypercites/{$journal->slug}/most-cited")->assertOk()->json();
    expect($after['cited_shelf']['id'])->toBe($shelf->id);
    expect($after['cited_shelf']['name'])->toBe($shelf->name);
});

// ── Readable slugs: any archive / shelf slug reaches its shelf scope ──

test('a non-journal slug redirects to its shelf scope: archive slug, unique shelf slug, uuid', function () {
    $this->loginUser(['is_admin' => true]);

    $shelf = hxSeedShelf();
    $archiveSlug = 'hx-archive-' . Str::lower(Str::random(8));
    hxDb()->table('archive_sources')->insert([
        'id'           => (string) Str::uuid(),
        'shelf_id'     => $shelf->id,
        'slug'         => $archiveSlug,
        'display_name' => 'HX Archive',
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    $this->get('/maintainer/hypercites/' . $archiveSlug)
        ->assertRedirect('/maintainer/hypercites/shelf/' . $shelf->id);
    $this->get('/maintainer/hypercites/' . $shelf->slug)
        ->assertRedirect('/maintainer/hypercites/shelf/' . $shelf->id);

    // Shelf-import accepts the very same names (one resolver).
    $this->get('/maintainer/shelf-import/' . $archiveSlug)
        ->assertRedirect('/maintainer/shelf-import/' . $shelf->id);

    // A private shelf is never a console scope, whatever it is called.
    $private = hxSeedShelf('private');
    $this->get('/maintainer/hypercites/' . $private->slug)->assertNotFound();
});

test('a journal slug still opens the journal itself, never a shelf', function () {
    $this->loginUser(['is_admin' => true]);
    $journal = hxSeedJournal();
    $this->get('/maintainer/hypercites/' . $journal->slug)->assertOk()->assertViewIs('maintainer-hypercites');
});

