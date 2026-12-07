<?php

/**
 * The docuverse graph endpoint — /api/docuverse/data?layers=…. Locks: the
 * three edge layers (hypercite / citation_verified / citation_auto) and the
 * layer filter, the CONNECTED-ONLY node rule (an orphan work is not on the
 * map), sub-book folding, and visibility (RLS on the default connection: a
 * stranger/guest never sees edges into private books).
 */

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function dvDb()
{
    return DB::connection('pgsql_admin');
}

function dvSeedCanonical(array $opts = []): string
{
    $id = (string) Str::uuid();
    dvDb()->table('canonical_source')->insert(array_merge([
        'id' => $id,
        'title' => 'DvTest Canonical ' . Str::random(6),
        'author' => 'Dv Author',
        'year' => 1970,
        'openalex_id' => 'W_DVTEST_' . Str::random(8),
        'created_at' => now(),
        'updated_at' => now(),
    ], $opts));
    return $id;
}

function dvSeedBib(string $book, array $opts = []): void
{
    dvDb()->table('bibliography')->insert(array_merge([
        'book' => $book,
        'referenceId' => 'dv' . Str::random(8),
        'content' => 'DvTest reference',
        'created_at' => now(),
        'updated_at' => now(),
    ], $opts));
}

function dvSeedFootnote(string $book, array $opts = []): void
{
    dvDb()->table('footnotes')->insert(array_merge([
        'book' => $book,
        'footnoteId' => 'dvfn' . Str::random(8),
        'content' => 'DvTest footnote citation',
        'is_citation' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], $opts));
}

function dvSeedHypercite(string $book, array $citedIn): void
{
    $id = 'hypercite_dv' . Str::random(8);
    dvDb()->table('hypercites')->insert([
        'book' => $book,
        'hyperciteId' => $id,
        'citedIN' => json_encode($citedIn),
        'relationshipStatus' => 'couple',
        'raw_json' => json_encode(['hyperciteId' => $id, 'citedIN' => $citedIn]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

afterEach(function () {
    dvDb()->table('hypercites')->where('hyperciteId', 'like', 'hypercite\_dv%')->delete();
    dvDb()->table('bibliography')->where('referenceId', 'like', 'dv%')->delete();
    dvDb()->table('footnotes')->where('footnoteId', 'like', 'dvfn%')->delete();
    dvDb()->table('canonical_source')->where('openalex_id', 'like', 'W\_DVTEST\_%')->delete();
    $this->cleanupApiFixtures();
});

test('hypercite layer: book↔book edges, sub-books fold to root, connected-only', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Source A']);
    $b = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Target B']);
    $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Orphan']); // no edges → not on the map

    // citedIN via a SUB-BOOK path of B — must fold onto B.
    dvSeedHypercite($a, ["/{$b}/Fn1#hypercite_x"]);

    $resp = $this->getJson('/api/docuverse/data?layers=hypercite')->assertOk();
    $nodes = collect($resp->json('nodes'));
    $edges = collect($resp->json('edges'));

    expect($edges)->toHaveCount(1);
    expect($edges[0])->toMatchArray(['source' => $a, 'target' => $b, 'kind' => 'hypercite']);
    expect($nodes->pluck('id')->sort()->values()->all())->toBe(collect([$a, $b])->sort()->values()->all());
    expect($nodes->firstWhere('id', $a)['kind'])->toBe('book');
});

test('citation layers split on verification, and the layer param filters them', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $cAuto = dvSeedCanonical(['title' => 'Dv Auto Matched']);
    $cVerified = dvSeedCanonical(['title' => 'Dv Verified']);

    dvSeedBib($a, ['canonical_source_id' => $cAuto]);
    dvSeedBib($a, ['canonical_source_id' => $cVerified, 'reference_verified_at' => now(), 'reference_verified_by' => $owner->name]);

    // Verified layer only (the default posture): auto edge invisible.
    $resp = $this->getJson('/api/docuverse/data?layers=citation_verified')->assertOk();
    $edges = collect($resp->json('edges'));
    expect($edges)->toHaveCount(1);
    expect($edges[0])->toMatchArray(['source' => $a, 'target' => $cVerified, 'kind' => 'citation_verified']);
    expect(collect($resp->json('nodes'))->pluck('id'))->not->toContain($cAuto);
    // An unheld canonical is a violet "citation identity" node.
    expect(collect($resp->json('nodes'))->firstWhere('id', $cVerified)['kind'])->toBe('canonical');

    // Adding the auto layer surfaces the auto edge too.
    $resp = $this->getJson('/api/docuverse/data?layers=citation_verified,citation_auto')->assertOk();
    $kinds = collect($resp->json('edges'))->pluck('kind')->sort()->values()->all();
    expect($kinds)->toBe(['citation_auto', 'citation_verified']);
});

test('footnote-borne citations become auto edges (academic footnote-cited books)', function () {
    // A book whose references live in FOOTNOTES, not `bibliography` — the
    // footnote resolves to a canonical via its foundation_source stub. This is
    // the class that showed ZERO citations in the docuverse (only hypercites)
    // despite a full harvest, because the endpoint only read `bibliography`.
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Footnote Citer']);
    $stub = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Footnote Stub']);
    $c = dvSeedCanonical(['title' => 'Dv Footnote Cited Work']);
    dvDb()->table('library')->where('book', $stub)->update(['canonical_source_id' => $c]);
    dvSeedFootnote($a, ['foundation_source' => $stub]);

    // Auto layer surfaces the footnote citation as an edge a → canonical.
    $resp = $this->getJson('/api/docuverse/data?layers=citation_auto')->assertOk();
    $edges = collect($resp->json('edges'));
    expect($edges)->toHaveCount(1);
    expect($edges[0])->toMatchArray(['source' => $a, 'target' => $c, 'kind' => 'citation_auto']);

    // Footnotes carry no verified marker → invisible under verified-only.
    $verified = $this->getJson('/api/docuverse/data?layers=citation_verified')->assertOk();
    expect($verified->json('edges'))->toBe([]);
});

test('a footnote citation with is_citation false is not an edge', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $stub = $this->makeBook($owner, ['visibility' => 'public']);
    $c = dvSeedCanonical();
    dvDb()->table('library')->where('book', $stub)->update(['canonical_source_id' => $c]);
    dvSeedFootnote($a, ['foundation_source' => $stub, 'is_citation' => false]);

    $resp = $this->getJson('/api/docuverse/data?layers=citation_auto')->assertOk();
    expect($resp->json('edges'))->toBe([]);
});

test('default layers are ALL THREE — auto-matched citations render out of the box', function () {
    // Verification is a rare manual act, so near-every citation is
    // auto-matched. A default that excluded citation_auto meant the default
    // view showed NO citations at all, ever — the map looked broken.
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $c = dvSeedCanonical();
    dvSeedBib($a, ['canonical_source_id' => $c]); // auto-matched only

    $resp = $this->getJson('/api/docuverse/data')->assertOk();
    expect($resp->json('layers'))->toBe(['hypercite', 'citation_verified', 'citation_auto']);
    $edges = collect($resp->json('edges'));
    expect($edges)->toHaveCount(1);
    expect($edges[0])->toMatchArray(['source' => $a, 'target' => $c, 'kind' => 'citation_auto']);
});

test('a held canonical is ONE sphere carrying ALL its visible versions', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $v1 = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Held Version One']);
    $v2 = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Held Version Two']);
    $private = $this->makeBook($owner, ['title' => 'Dv Held Private']); // private version
    $c = dvSeedCanonical(['title' => 'Dv Held Canonical']);
    dvDb()->table('library')->whereIn('book', [$v1, $v2, $private])->update(['canonical_source_id' => $c]);
    dvSeedBib($a, ['canonical_source_id' => $c, 'reference_verified_at' => now()]);

    $resp = $this->getJson('/api/docuverse/data?layers=citation_verified')->assertOk();
    $nodes = collect($resp->json('nodes'));
    // ONE node for the canonical — versions never become their own spheres.
    expect($nodes->where('id', $c))->toHaveCount(1);
    $node = $nodes->firstWhere('id', $c);
    expect($node['kind'])->toBe('held');
    expect(collect($node['versions'])->pluck('book')->sort()->values()->all())
        ->toBe(collect([$v1, $v2, $private])->sort()->values()->all()); // owner sees all three
    expect($node['book'])->toBe($node['versions'][0]['book']);

    // A stranger's version list excludes the private copy (RLS).
    $this->loginUser();
    $resp = $this->getJson('/api/docuverse/data?layers=citation_verified')->assertOk();
    $node = collect($resp->json('nodes'))->firstWhere('id', $c);
    expect(collect($node['versions'])->pluck('book'))->not->toContain($private);
    expect(collect($node['versions']))->toHaveCount(2);
});

test('an ingest stub is a citation identity, never a readable version (empty-book bug)', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $c = dvSeedCanonical(['title' => 'Dv Stub Backed Work']);
    // The Open Library-style stub: metadata-only library row linked to the
    // canonical — has_nodes=false is the system-wide "no content" marker
    // every stub writer sets (content flows flip it true when nodes land).
    $stub = $this->makeBook(null, [
        'visibility' => 'public', 'title' => 'Dv OL Stub',
        'creator' => 'Openlibrary', 'canonical_source_id' => $c, 'has_nodes' => false,
    ]);
    dvSeedBib($a, ['canonical_source_id' => $c]);

    $resp = $this->getJson('/api/docuverse/data?layers=citation_auto')->assertOk();
    $node = collect($resp->json('nodes'))->firstWhere('id', $c);
    // The stub must not make the canonical "held": clicking through would
    // open an empty book. It stays an orange citation identity.
    expect($node['kind'])->toBe('canonical');
    expect($node['book'])->toBeNull();
    expect($node['versions'])->toBe([]);

    // A REAL version alongside the stub: held again, stub still not listed.
    $real = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Real Version']);
    dvDb()->table('library')->where('book', $real)->update(['canonical_source_id' => $c]);
    Cache::flush(); // the graph build is cached; this asserts the BUILD, not freshness
    $resp = $this->getJson('/api/docuverse/data?layers=citation_auto')->assertOk();
    $node = collect($resp->json('nodes'))->firstWhere('id', $c);
    expect($node['kind'])->toBe('held');
    expect($node['book'])->toBe($real);
    expect(collect($node['versions'])->pluck('book'))->not->toContain($stub);
});

test('a stub cited directly (no canonical) renders as a citation identity, not an openable book', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    // foundation_source stub with NO canonical link (the WebFetch `web_…`
    // shape): the stub book itself is the edge target.
    $stub = $this->makeBook(null, [
        'visibility' => 'public', 'title' => 'Dv Unlinked Stub',
        'creator' => 'WebFetch', 'has_nodes' => false,
    ]);
    dvSeedBib($a, ['foundation_source' => $stub]);

    $resp = $this->getJson('/api/docuverse/data?layers=citation_auto')->assertOk();
    $node = collect($resp->json('nodes'))->firstWhere('id', $stub);
    expect($node['kind'])->toBe('canonical');
    expect($node['book'])->toBeNull();
});

test('visibility: a stranger and a guest never see edges into a private book', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $private = $this->makeBook($owner); // private by default
    dvSeedHypercite($a, ["/{$private}#hypercite_x"]);

    // The owner sees the edge.
    $resp = $this->getJson('/api/docuverse/data?layers=hypercite')->assertOk();
    expect(collect($resp->json('edges')))->toHaveCount(1);

    // A stranger doesn't — RLS hides the private endpoint, the edge drops,
    // and the now-unconnected public book vanishes too (connected-only).
    $this->loginUser();
    $resp = $this->getJson('/api/docuverse/data?layers=hypercite')->assertOk();
    expect($resp->json('edges'))->toBe([]);
    expect(collect($resp->json('nodes'))->pluck('id'))->not->toContain($private);

    // Guest: same.
    auth()->guard('web')->logout();
    $this->flushSession();
    $resp = $this->getJson('/api/docuverse/data?layers=hypercite')->assertOk();
    expect($resp->json('edges'))->toBe([]);
});

test('the page route renders the standalone view', function () {
    $this->get('/3d/docuverse')->assertOk()->assertViewIs('docuverse')->assertSee('Connected by');
    // The 3d namespace keeps book ids collision-free: /docuverse falls through
    // to the /{identifier} catch-all (a user page / book named "docuverse").
});

test('focus keeps the book\'s own hypercite partners but hypercites never EXTEND the network', function () {
    $owner = $this->loginUser();
    // a → b → c hypercite chain: b is a's direct partner (kept); c is only
    // reachable BY WALKING a hypercite (dropped — hypercite edges point
    // cited→citing, so traversing them lets focus escape into the docuverse).
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $b = $this->makeBook($owner, ['visibility' => 'public']);
    $c = $this->makeBook($owner, ['visibility' => 'public']);
    dvSeedHypercite($a, ["/{$b}#hypercite_x"]);
    dvSeedHypercite($b, ["/{$c}#hypercite_y"]);
    // d → e, disjoint.
    $d = $this->makeBook($owner, ['visibility' => 'public']);
    $e = $this->makeBook($owner, ['visibility' => 'public']);
    dvSeedHypercite($d, ["/{$e}#hypercite_z"]);

    $resp = $this->getJson("/api/docuverse/data?layers=hypercite&focus={$a}")->assertOk();
    $ids = collect($resp->json('nodes'))->pluck('id');
    expect($ids->sort()->values()->all())->toBe(collect([$a, $b])->sort()->values()->all());
    expect($ids)->not->toContain($c);
    expect($ids)->not->toContain($d);
    expect($resp->json('focus'))->toBe($a); // independent record → its own node id
    expect(collect($resp->json('edges')))->toHaveCount(1);

    // Without focus, everything is on the map.
    $all = $this->getJson('/api/docuverse/data?layers=hypercite')->assertOk();
    expect(collect($all->json('nodes')))->toHaveCount(5);
});

test('focus membership is layer-independent: hypercites-only still shows the citation network\'s hypercites', function () {
    $owner = $this->loginUser();
    $root = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv LI Root']);
    // root cites C; V is a held version of C; V hypercites into W (a book the
    // root ALSO cites via canonical CW held by W... keep simple: V ↔ another
    // network member). Seed: root cites C (held by V) and C2 (held by V2);
    // V hypercites V2 — a hypercite BETWEEN network members.
    $c1 = dvSeedCanonical(['title' => 'Dv LI Work One']);
    $c2 = dvSeedCanonical(['title' => 'Dv LI Work Two']);
    $v1 = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv LI Held One']);
    $v2 = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv LI Held Two']);
    dvDb()->table('library')->where('book', $v1)->update(['canonical_source_id' => $c1]);
    dvDb()->table('library')->where('book', $v2)->update(['canonical_source_id' => $c2]);
    dvSeedBib($root, ['canonical_source_id' => $c1]);
    dvSeedBib($root, ['canonical_source_id' => $c2]);
    dvSeedHypercite($v1, ["/{$v2}#hypercite_li"]);
    // An unrelated hypercite pair — must NOT appear in focus even though the
    // hypercite layer is on (the old bug: focus showed the docuverse's
    // hypercites once any citation network was in view).
    $x = $this->makeBook($owner, ['visibility' => 'public']);
    $y = $this->makeBook($owner, ['visibility' => 'public']);
    dvSeedHypercite($x, ["/{$y}#hypercite_xy"]);

    // Hypercites-only: the citation edges aren't RETURNED, but membership is
    // still computed from them — the network's internal hypercite shows.
    $resp = $this->getJson("/api/docuverse/data?layers=hypercite&focus={$root}")->assertOk();
    $edges = collect($resp->json('edges'));
    expect($edges)->toHaveCount(1);
    expect($edges[0])->toMatchArray(['source' => $c1, 'target' => $c2, 'kind' => 'hypercite']);
    expect(collect($resp->json('nodes'))->pluck('id'))->not->toContain($x);

    // All layers: citations + the member hypercite, still no x→y.
    $resp = $this->getJson("/api/docuverse/data?layers=hypercite,citation_verified,citation_auto&focus={$root}")->assertOk();
    $kinds = collect($resp->json('edges'))->countBy('kind');
    expect($kinds['citation_auto'])->toBe(2);
    expect($kinds['hypercite'])->toBe(1);
    expect(collect($resp->json('nodes'))->pluck('id'))->not->toContain($x);
});

test('focus excludes a co-citing stranger book (no giant-component bleed) but keeps direct citers', function () {
    $owner = $this->loginUser();
    $root = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Focus Root']);
    $stranger = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Stranger']);
    $citer = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Direct Citer']);
    $shared = dvSeedCanonical(['title' => 'Dv Shared Work']);
    $strangersOwn = dvSeedCanonical(['title' => 'Dv Strangers Own Work']);

    // Both root and the stranger cite the SHARED work — under the old
    // component scoping that merged them into one blob ("focus shows the
    // whole docuverse"). The stranger's own citations must never appear.
    dvSeedBib($root, ['canonical_source_id' => $shared]);
    dvSeedBib($stranger, ['canonical_source_id' => $shared]);
    dvSeedBib($stranger, ['canonical_source_id' => $strangersOwn]);
    // A book that cites INTO the root (hypercite) — a direct citer, kept.
    dvSeedHypercite($citer, ["/{$root}#hypercite_q"]);

    $resp = $this->getJson("/api/docuverse/data?layers=hypercite,citation_auto&focus={$root}")->assertOk();
    $ids = collect($resp->json('nodes'))->pluck('id');
    expect($ids)->toContain($shared);        // what the root draws on
    expect($ids)->toContain($citer);         // who cites the root
    expect($ids)->not->toContain($stranger); // co-citing stranger stays out
    expect($ids)->not->toContain($strangersOwn);
});

test('focus on an unconnected book returns an empty graph, not a 404', function () {
    $owner = $this->loginUser();
    $lonely = $this->makeBook($owner, ['visibility' => 'public']);
    $resp = $this->getJson("/api/docuverse/data?layers=hypercite&focus={$lonely}")->assertOk();
    expect($resp->json('nodes'))->toBe([]);
    expect($resp->json('edges'))->toBe([]);
});

test('focus on an invisible or missing book is a 404 (existence must not leak)', function () {
    $owner = $this->loginUser();
    $private = $this->makeBook($owner); // private
    $this->loginUser(); // stranger
    $this->getJson("/api/docuverse/data?layers=hypercite&focus={$private}")->assertNotFound();
    $this->getJson('/api/docuverse/data?layers=hypercite&focus=apitest_nope_xyz')->assertNotFound();
    $this->get("/3d/{$private}")->assertNotFound();
});

test('the focused page route renders with the book title', function () {
    $owner = $this->loginUser();
    $book = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Focus Title']);
    dvSeedHypercite($book, ['/somewhere#hypercite_q']);
    $this->get("/3d/{$book}")->assertOk()->assertViewIs('docuverse')
        ->assertSee('Dv Focus Title')->assertSee('in the docuverse');
});

// ── Journal lit-up mode (/3d/j/{slug}, ?journal=) ────────────────────────────

function dvSeedJournal(): object
{
    $id = (string) Str::uuid();
    dvDb()->table('journal_sources')->insert([
        'id'                 => $id,
        'openalex_source_id' => 'S_DVTEST_' . Str::upper(Str::random(6)),
        'display_name'       => 'DvTest Journal',
        'issn_l'             => '7777-000' . random_int(0, 9),
        'slug'               => 'dvtest-' . Str::lower(Str::random(8)),
        'is_diamond'         => true,
        'created_at'         => now(),
        'updated_at'         => now(),
    ]);

    return (object) ['id' => $id, 'slug' => DB::connection('pgsql_admin')->table('journal_sources')->where('id', $id)->value('slug')];
}

test('?journal returns the lit-up set WITHOUT scoping the graph', function () {
    $owner = $this->loginUser();
    $journal = dvSeedJournal();
    try {
        // A journal article (canonical linked, held) hypercited by an outside book…
        $article = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Journal Article']);
        $canonical = dvSeedCanonical(['title' => 'Dv Journal Canonical', 'journal_source_id' => $journal->id, 'auto_version_book' => $article]);
        dvDb()->table('library')->where('book', $article)->update(['canonical_source_id' => $canonical]);
        $citer = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Journal Citer']);
        dvSeedHypercite($article, ["/{$citer}#hypercite_j1"]);

        // …and a completely unrelated pair elsewhere in the docuverse.
        $x = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Unrelated X']);
        $y = $this->makeBook($owner, ['visibility' => 'public', 'title' => 'Dv Unrelated Y']);
        dvSeedHypercite($x, ["/{$y}#hypercite_j2"]);

        $resp = $this->getJson("/api/docuverse/data?layers=hypercite&journal={$journal->slug}")->assertOk();

        // Lit set = the journal article's node id (its canonical) — nothing else.
        expect($resp->json('focusSet'))->toBe([$canonical]);
        // NOT scoped: the unrelated pair is still on the map.
        $nodeIds = collect($resp->json('nodes'))->pluck('id');
        expect($nodeIds)->toContain($x);
        expect($nodeIds)->toContain($y);
        expect(collect($resp->json('edges')))->toHaveCount(2);
        // Single-book focus stays null in journal mode.
        expect($resp->json('focus'))->toBeNull();
    } finally {
        dvDb()->table('journal_sources')->where('id', $journal->id)->delete();
    }
});

test('unknown journal slug is a 404 on both the data endpoint and the page', function () {
    $this->getJson('/api/docuverse/data?layers=hypercite&journal=no-such-journal-here')->assertNotFound();
    $this->get('/3d/j/no-such-journal-here')->assertNotFound();
});

test('the journal page route renders with the journal name and a way back', function () {
    $journal = dvSeedJournal();
    try {
        $this->get("/3d/j/{$journal->slug}")->assertOk()->assertViewIs('docuverse')
            ->assertSee('DvTest Journal')->assertSee('lit up in the docuverse')
            ->assertSee('/j/' . $journal->slug, false);
    } finally {
        dvDb()->table('journal_sources')->where('id', $journal->id)->delete();
    }
});

// ── Caching (the whole-graph build is ~19s on prod) ──

test('the graph build is cached: a second request reuses it until it expires', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $b = $this->makeBook($owner, ['visibility' => 'public']);
    $c = $this->makeBook($owner, ['visibility' => 'public']);
    dvSeedHypercite($a, ["/{$b}#hypercite_x"]);
    auth()->guard('web')->logout();
    $this->flushSession();

    expect($this->getJson('/api/docuverse/data?layers=hypercite')->assertOk()->json('edges'))->toHaveCount(1);
    expect(Cache::has('docuverse:graph:v1:public:hypercite'))->toBeTrue();

    dvSeedHypercite($a, ["/{$c}#hypercite_y"]);
    expect($this->getJson('/api/docuverse/data?layers=hypercite')->json('edges'))->toHaveCount(1);

    Cache::flush();
    expect($this->getJson('/api/docuverse/data?layers=hypercite')->json('edges'))->toHaveCount(2);
});

test('a viewer who owns nothing private shares the public entry', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $b = $this->makeBook($owner, ['visibility' => 'public']);
    dvSeedHypercite($a, ["/{$b}#hypercite_x"]);

    expect($this->getJson('/api/docuverse/data?layers=hypercite')->json('edges'))->toHaveCount(1);
    expect(Cache::has('docuverse:graph:v1:public:hypercite'))->toBeTrue();
});

test('an owner of a private book gets their own entry, and the shared one never carries it', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $private = $this->makeBook($owner); // private by default
    dvSeedHypercite($a, ["/{$private}#hypercite_x"]);

    // A stranger builds the shared entry first…
    $this->loginUser();
    expect($this->getJson('/api/docuverse/data?layers=hypercite')->json('edges'))->toBe([]);

    // …and the owner is NOT served it: their private link is still there.
    $this->actingAs($owner);
    expect($this->getJson('/api/docuverse/data?layers=hypercite')->json('edges'))->toHaveCount(1);

    // The owner's request built a viewer entry, and the shared one still
    // has no edge into the private book.
    auth()->guard('web')->logout();
    $this->flushSession();
    expect($this->getJson('/api/docuverse/data?layers=hypercite')->json('edges'))->toBe([]);
});

test('the shared entry is built as a guest even when an owner\'s request triggers it', function () {
    // Owner has a private book but only a PUBLIC-to-public link: drive the
    // shared builder directly under the owner's RLS context and confirm the
    // private book (visible to the owner) is absent from what it stores.
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $b = $this->makeBook($owner, ['visibility' => 'public']);
    $private = $this->makeBook($owner, ['title' => 'Dv Secret']);
    dvSeedHypercite($a, ["/{$b}#hypercite_x"]);
    dvSeedHypercite($a, ["/{$private}#hypercite_y"]);
    $this->getJson('/api/docuverse/data?layers=hypercite')->assertOk(); // sets the owner's RLS context

    $controller = app(\App\Http\Controllers\DocuverseController::class);
    $asGuest = (new ReflectionMethod($controller, 'asGuest'));
    $build = (new ReflectionMethod($controller, 'buildGraph'));
    $graph = $asGuest->invoke($controller, fn () => $build->invoke($controller, ['hypercite']));

    expect(array_keys($graph['nodes']))->not->toContain($private);
    expect($graph['edges'])->toHaveCount(1);
    // …and the caller's context is restored afterwards.
    expect(collect($build->invoke($controller, ['hypercite'])['edges']))->toHaveCount(2);
});

test('focus visibility is checked live, never answered from the cached graph', function () {
    $owner = $this->loginUser();
    $a = $this->makeBook($owner, ['visibility' => 'public']);
    $b = $this->makeBook($owner, ['visibility' => 'public']);
    dvSeedHypercite($a, ["/{$b}#hypercite_x"]);
    $this->getJson("/api/docuverse/data?focus={$a}")->assertOk();

    dvDb()->table('library')->where('book', $a)->update(['visibility' => 'private']);
    $this->loginUser();
    $this->getJson("/api/docuverse/data?focus={$a}")->assertNotFound();
});
