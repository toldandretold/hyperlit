<?php

/**
 * The app-level security event log (deploy/security/README.md §8): every security signal
 * the app emits lands as a row in `security_events`, written by SecurityEvent::record on
 * pgsql_admin, and the app DB role can neither read nor write the trail.
 *
 * Each case drives the REAL entry point (route / middleware / guard) and asserts the row,
 * because the failure this exists to prevent is a signal that silently records nothing —
 * which is exactly what the plan's first draft would have shipped for the SPA login.
 */

use App\Mail\SecurityAlertMail;
use App\Services\E2ee\EncryptedBookGuard;
use App\Services\Security\SecurityEvent;
use App\Services\Security\UrlGuard;
use App\Services\Security\VerifiedCrawler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function securityRows(?string $type = null): \Illuminate\Support\Collection
{
    $q = DB::connection('pgsql_admin')->table('security_events')->orderBy('id');
    if ($type) {
        $q->where('type', $type);
    }

    return $q->get();
}

beforeEach(function () {
    Mail::fake();
    EncryptedBookGuard::forget();
});

afterEach(function () {
    UrlGuard::resolveHostUsing(null);
    VerifiedCrawler::resolveUsing(null, null);
});

function seedHoppingAnonSession(): string
{
    $token = Str::uuid()->toString();
    DB::table('anonymous_sessions')->insert([
        'token' => $token,
        'created_at' => now(),
        'last_used_at' => now(),
        'ip_address' => '207.46.13.63',
        'ip_change_count' => 5,
        'last_ip_change_at' => now(),
    ]);

    return $token;
}

test('the app database role has no privileges on the trail at all', function () {
    $appUser = config('database.connections.pgsql.username');

    foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $priv) {
        $has = DB::connection('pgsql_admin')
            ->selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$appUser, 'security_events', $priv])->ok;
        expect($has)->toBeFalse("{$appUser} must not hold {$priv} on security_events");
    }
});

test('a failed SPA login (/api/login) is recorded with ip and email, never the password', function () {
    $user = $this->seedUser();

    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong-password-xyz'])
        ->assertStatus(422);

    $row = securityRows(SecurityEvent::AUTH_LOGIN_FAILED)->sole();
    $context = json_decode($row->context, true);
    expect($row->ip_address)->toBe('127.0.0.1')
        ->and($context['attempted_email'])->toBe($user->email)
        ->and($context['path'])->toBe('api')
        ->and($row->context)->not->toContain('wrong-password-xyz');
});

test('repeated failed logins fold into one row whose count is the attempt count', function () {
    $user = $this->seedUser();

    foreach (range(1, 4) as $_) {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'nope'])->assertStatus(422);
    }

    $rows = securityRows(SecurityEvent::AUTH_LOGIN_FAILED);
    expect($rows)->toHaveCount(1)
        ->and((int) $rows->first()->count)->toBe(4);
});

test('a 429 on the login route is recorded as a lockout; on another route as ratelimit.hit', function () {
    $user = $this->seedUser();

    $status = null;
    foreach (range(1, 25) as $_) {
        $status = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'nope'])->status();
        if ($status === 429) {
            break;
        }
    }
    expect($status)->toBe(429);
    expect(securityRows(SecurityEvent::AUTH_LOCKOUT))->toHaveCount(1);

    foreach (range(1, 8) as $_) {
        $status = $this->postJson('/api/password/forgot', ['email' => 'nobody@example.test'])->status();
        if ($status === 429) {
            break;
        }
    }
    expect($status)->toBe(429);
    $hit = securityRows(SecurityEvent::RATELIMIT_HIT)->sole();
    expect(json_decode($hit->context, true)['uri'])->toBe('api/password/forgot');
});

test('a password reset request is recorded whether or not the account exists', function () {
    $this->postJson('/api/password/forgot', ['email' => 'ghost-' . Str::random(6) . '@example.test']);

    $row = securityRows(SecurityEvent::AUTH_PASSWORD_RESET_REQUESTED)->sole();
    expect(json_decode($row->context, true)['account_exists'])->toBeFalse();
});

test('a non-admin is recorded at the API gate (403) and the page gate (404), and alerted once', function () {
    $user = $this->seedUser();

    $this->actingAs($user)->getJson('/api/maintainer/citations/ambiguous')->assertStatus(403);
    $this->actingAs($user)->get('/maintainer/jobs')->assertNotFound();

    $rows = securityRows(SecurityEvent::ACCESS_ADMIN_DENIED);
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('user_name')->unique()->all())->toBe([$user->name])
        ->and(collect($rows)->map(fn ($r) => json_decode($r->context, true)['surface'])->all())->toBe(['api', 'page']);

    // Two denials inside the alert window → ONE mail.
    Mail::assertSent(SecurityAlertMail::class, 1);
});

test('an admin call through the API gate is recorded as maintainer.action, with no payload', function () {
    $user = $this->seedUser();
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['is_admin' => true]);

    $this->actingAs($user)->getJson('/api/maintainer/citations/ambiguous?secret=abc');

    $row = securityRows(SecurityEvent::MAINTAINER_ACTION)->sole();
    $context = json_decode($row->context, true);
    expect($context['method'])->toBe('GET')
        ->and($context['uri'])->toBe('api/maintainer/citations/ambiguous')
        ->and($context)->toHaveKey('status')
        ->and($row->context)->not->toContain('secret=abc');
    expect(securityRows(SecurityEvent::ACCESS_ADMIN_DENIED))->toHaveCount(0);
});

test('a shelf-workbench call on a shelf you do not own is recorded', function () {
    $user = $this->seedUser();

    // The route only matches a uuid-shaped shelf, so the gate itself must be reached.
    $this->actingAs($user)->getJson('/api/shelf-workbench/' . Str::uuid() . '/hypercites/candidates')->assertNotFound();

    expect(securityRows(SecurityEvent::ACCESS_SHELF_OWNER_DENIED))->toHaveCount(1);
});

test('reading a private book you do not own is recorded against that book', function () {
    $owner = $this->seedUser();
    $stranger = $this->seedUser();
    $book = 'secev-private-' . Str::lower(Str::random(6));
    $this->seedLibrary(['book' => $book, 'title' => 'Secret', 'creator' => $owner->name, 'visibility' => 'private', 'listed' => false]);
    $this->seedNode(['book' => $book, 'node_id' => $book . '_n1', 'startLine' => 100, 'content' => '<p>s</p>', 'plainText' => 's']);

    $this->actingAs($stranger)->getJson("/api/database-to-indexeddb/books/{$book}/data")->assertStatus(403);

    $row = securityRows(SecurityEvent::ACCESS_BOOK_DENIED)->sole();
    expect($row->book)->toBe($book)
        ->and($row->user_name)->toBe($stranger->name)
        ->and(json_decode($row->context, true)['op'])->toBe('read');

    DB::connection('pgsql_admin')->table('nodes')->where('book', $book)->delete();
    DB::connection('pgsql_admin')->table('library')->where('book', $book)->delete();
});

test('plaintext pushed at a born-encrypted book is recorded and alerted before the 422', function () {
    $user = $this->seedUser();
    $book = 'secev-e2ee-' . Str::lower(Str::random(6));

    $response = $this->actingAs($user)->postJson('/api/db/library/bulk-create', [
        // `data` is ONE record (sanitizeMetadata((array) $data['data'])), not a list.
        'data' => [
            'book' => $book,
            'title' => 'A perfectly readable plaintext title',
            'encrypted' => true,
            'wrapped_dek' => 'hlenc.v1.DEKIV.DEKCT',
            'visibility' => 'private',
        ],
    ]);
    expect($response->status())->toBe(422);

    $row = securityRows(SecurityEvent::E2EE_PLAINTEXT_REJECTED)->sole();
    expect($row->book)->toBe($book)
        ->and(json_decode($row->context, true)['field'])->toBe('title');
    Mail::assertSent(SecurityAlertMail::class, fn ($m) => $m->data['type'] === SecurityEvent::E2EE_PLAINTEXT_REJECTED);

    DB::connection('pgsql_admin')->table('library')->where('book', $book)->delete();
});

test('an anonymous token hopping IPs past the limit is recorded as theft and alerted', function () {
    $token = Str::uuid()->toString();
    DB::table('anonymous_sessions')->insert([
        'token' => $token,
        'created_at' => now(),
        'last_used_at' => now(),
        'ip_address' => '10.20.30.40',
        'ip_change_count' => 5,
        'last_ip_change_at' => now(),
    ]);

    // getJson drops cookies unless withCredentials().
    $this->withCredentials()->withUnencryptedCookie('anon_token', $token)->getJson('/api/my-imports')->assertStatus(401);

    $row = securityRows(SecurityEvent::ANON_TOKEN_THEFT)->sole();
    $context = json_decode($row->context, true);
    expect($context['previous_ip'])->toBe('10.20.30.40')
        ->and($context['token_prefix'])->toBe(substr($token, 0, 8) . '...')
        ->and($row->context)->not->toContain($token);
    Mail::assertSent(SecurityAlertMail::class, 1);
});

test('an anonymous token we never issued is recorded as token_invalid', function () {
    $this->withCredentials()->withUnencryptedCookie('anon_token', Str::uuid()->toString())->getJson('/api/my-imports')->assertStatus(401);

    expect(securityRows(SecurityEvent::ANON_TOKEN_INVALID))->toHaveCount(1);
});

test('a refused bearer token on /mcp is recorded; a logged-out SPA call is not', function () {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => 'Bearer 999|definitely-not-a-token',
        'Accept' => 'application/json, text/event-stream',
    ])->assertStatus(401);

    $this->getJson('/api/user/api-tokens')->assertStatus(401);

    $row = securityRows(SecurityEvent::TOKEN_INVALID_BEARER)->sole();
    expect($row->context)->not->toContain('definitely-not-a-token');
});

test('minting and revoking an API token are both recorded', function () {
    $user = $this->seedUser();

    $minted = $this->actingAs($user)->postJson('/api/user/api-tokens', [
        'name' => 'secev client',
        'abilities' => ['read'],
    ])->assertStatus(201);
    $id = $minted->json('token_record.id');
    $this->actingAs($user)->deleteJson("/api/user/api-tokens/{$id}")->assertOk();

    $mint = securityRows(SecurityEvent::TOKEN_MINTED)->sole();
    expect(json_decode($mint->context, true)['name'])->toBe('secev client')
        ->and($mint->context)->not->toContain($minted->json('token'));
    expect(json_decode(securityRows(SecurityEvent::TOKEN_REVOKED)->sole()->context, true)['pat_id'])->toBe($id);
});

test('ssrf.blocked records a URL that resolves inside, never a DNS failure or a mailto', function () {
    UrlGuard::resolveHostUsing(fn (string $host) => $host === 'metadata.evil.test' ? '169.254.169.254' : $host);

    expect(UrlGuard::isSafeFetchUrl('http://metadata.evil.test/latest/meta-data'))->toBeFalse();
    expect(UrlGuard::isSafeFetchUrl('http://does-not-resolve.example.test/'))->toBeFalse();
    expect(UrlGuard::isSafeFetchUrl('mailto:someone@example.org'))->toBeFalse();

    $row = securityRows(SecurityEvent::SSRF_BLOCKED)->sole();
    expect(json_decode($row->context, true)['resolved_ip'])->toBe('169.254.169.254');
});

test('a write the trail cannot take never fails the caller', function () {
    DB::connection('pgsql_admin')->statement('ALTER TABLE security_events RENAME TO security_events_away');
    try {
        SecurityEvent::record(SecurityEvent::AUTH_LOGIN_FAILED, ['attempted_email' => 'x@example.test']);
        expect(true)->toBeTrue();
    } finally {
        DB::connection('pgsql_admin')->statement('ALTER TABLE security_events_away RENAME TO security_events');
    }
});

test('secrets in context are scrubbed and long strings capped', function () {
    SecurityEvent::record(SecurityEvent::IMPORT_BLOCKED, [
        'password' => 'hunter2',
        'api_token' => 'abc',
        'token_prefix' => 'abcd1234...',
        'reason' => str_repeat('x', 2000),
    ]);

    $context = json_decode(securityRows(SecurityEvent::IMPORT_BLOCKED)->sole()->context, true);
    expect($context)->not->toHaveKey('password')
        ->and($context)->not->toHaveKey('api_token')
        ->and($context['token_prefix'])->toBe('abcd1234...')
        ->and(mb_strlen($context['reason']))->toBe(500);
});

test('a noisy type never mails', function () {
    $user = $this->seedUser();
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'nope']);

    Mail::assertNothingSent();
});

test('a verified crawler tripping the IP-hop rule is recorded but NOT mailed (Bingbot, 2026-12-23)', function () {
    // The test client's IP is 127.0.0.1; pretend its PTR is a Bing crawler that resolves back.
    VerifiedCrawler::resolveUsing(
        fn (string $ip) => $ip === '127.0.0.1' ? 'msnbot-127-0-0-1.search.msn.com' : false,
        fn (string $host) => $host === 'msnbot-127-0-0-1.search.msn.com' ? ['127.0.0.1'] : [],
    );

    $this->withCredentials()->withUnencryptedCookie('anon_token', seedHoppingAnonSession())
        ->getJson('/api/my-imports')->assertStatus(401);

    $row = securityRows(SecurityEvent::ANON_TOKEN_THEFT)->sole();
    $context = json_decode($row->context, true);
    expect($context['verified_crawler'])->toBeTrue()
        ->and($context['crawler'])->toBe('search.msn.com')
        ->and($context['uri'])->toBe('api/my-imports')
        ->and($context['method'])->toBe('GET');
    Mail::assertNothingSent();
});

test("Meta's crawler is verified by its own network (AS32934), not PTR, and not mailed (2026-12-26)", function () {
    // No DNS involved: a PTR lookup here would be a bug (Meta publishes no crawler PTR names).
    VerifiedCrawler::resolveUsing(fn () => throw new RuntimeException('no DNS for a network match'), fn () => []);

    $this->withCredentials()->withUnencryptedCookie('anon_token', seedHoppingAnonSession())
        ->withServerVariables(['REMOTE_ADDR' => '2a03:2880:f812:3a::'])
        ->withHeader('User-Agent', 'meta-externalagent/1.1')
        ->getJson('/api/my-imports')->assertStatus(401);

    $context = json_decode(securityRows(SecurityEvent::ANON_TOKEN_THEFT)->sole()->context, true);
    expect($context['crawler'])->toBe('meta')
        ->and($context['user_agent'])->toBe('meta-externalagent/1.1');
    Mail::assertNothingSent();

    VerifiedCrawler::resolveUsing(fn () => false, fn () => []);
    expect(VerifiedCrawler::identify('2a03:2881::1'))->toBeNull()
        ->and(VerifiedCrawler::identify('157.240.1.1'))->toBe('meta');
});

test('a tripped token is recorded once, not once per further hop', function () {
    $token = seedHoppingAnonSession();
    foreach (['198.51.100.7', '198.51.100.8', '198.51.100.9'] as $ip) {
        $this->withCredentials()->withUnencryptedCookie('anon_token', $token)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/my-imports')->assertStatus(401);
    }

    expect(securityRows(SecurityEvent::ANON_TOKEN_THEFT))->toHaveCount(1);
});

test('security mails come from their own sender and carry a plain-text part', function () {
    $alert = new SecurityAlertMail([
        'type' => SecurityEvent::ANON_TOKEN_THEFT, 'ip' => '198.51.100.1', 'userName' => null, 'userId' => null,
        'book' => null, 'context' => ['uri' => 'api/x'], 'eventId' => 1, 'at' => now()->toIso8601String(), 'windowMinutes' => 10,
    ]);
    $alert->assertFrom(SecurityEvent::ALERT_SENDER);
    $alert->assertSeeInText('Security alert: anon.token_theft');
    $alert->assertSeeInText('api/x');

    $digest = new \App\Mail\SecurityDigestMail([
        'since' => 'a', 'until' => 'b', 'total' => 1, 'alertTypes' => SecurityEvent::ALERT_TYPES,
        'byType' => [['type' => SecurityEvent::ANON_TOKEN_THEFT, 'events' => 1, 'rows' => 1]],
        'topIps' => [['ip' => '198.51.100.1', 'events' => 1, 'types' => 'anon.token_theft']],
        'notable' => [['type' => SecurityEvent::ANON_TOKEN_THEFT, 'created_at' => 'now', 'ip_address' => '198.51.100.1',
            'user_name' => null, 'book' => null, 'count' => 1, 'context' => '{"crawler":"meta"}']],
    ]);
    $digest->assertFrom(SecurityEvent::ALERT_SENDER);
    $digest->assertSeeInText('[alert type]');
    $digest->assertSeeInText('{"crawler":"meta"}');
});

test('a PTR claiming a crawler domain that does not resolve back still alerts', function () {
    // Anyone can set their own PTR to crawl.googlebot.com; only Google controls the forward record.
    VerifiedCrawler::resolveUsing(
        fn (string $ip) => 'crawl-66-249-66-1.googlebot.com',
        fn (string $host) => ['66.249.66.1'],
    );

    $this->withCredentials()->withUnencryptedCookie('anon_token', seedHoppingAnonSession())
        ->getJson('/api/my-imports')->assertStatus(401);

    expect(json_decode(securityRows(SecurityEvent::ANON_TOKEN_THEFT)->sole()->context, true)['verified_crawler'])->toBeFalse();
    Mail::assertSent(SecurityAlertMail::class, 1);
});

test('crawler domains are matched as suffixes with a dot, not as substrings', function () {
    VerifiedCrawler::resolveUsing(fn () => 'evilgooglebot.com', fn () => ['198.51.100.1']);
    expect(VerifiedCrawler::is('198.51.100.1'))->toBeFalse();

    VerifiedCrawler::resolveUsing(fn () => 'googlebot.com.attacker.test', fn () => ['198.51.100.2']);
    expect(VerifiedCrawler::is('198.51.100.2'))->toBeFalse();

    VerifiedCrawler::resolveUsing(fn () => 'crawl-66-249-66-1.googlebot.com.', fn () => ['66.249.66.1']);
    expect(VerifiedCrawler::is('66.249.66.1'))->toBeTrue();

    expect(VerifiedCrawler::is('not-an-ip'))->toBeFalse();
});
