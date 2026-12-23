<?php

/**
 * security:events (triage + daily digest) and security:prune-events (retention).
 * The digest is the operator's daily read AND the scheduler's liveness signal: a quiet
 * day still mails, and the outside heartbeat is pinged only once the mail went out.
 */

use App\Mail\SecurityDigestMail;
use App\Services\Security\SecurityEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

function seedSecurityEvent(string $type, array $attrs = []): int
{
    return DB::connection('pgsql_admin')->table('security_events')->insertGetId(array_merge([
        'type' => $type,
        'ip_address' => '203.0.113.7',
        'count' => 1,
        'created_at' => now(),
        'last_seen_at' => now(),
    ], $attrs));
}

beforeEach(function () {
    Mail::fake();
    Http::fake();
});

test('the summary counts events (not rows), ranks IPs and lists notable types', function () {
    seedSecurityEvent(SecurityEvent::AUTH_LOGIN_FAILED, ['count' => 40]);
    seedSecurityEvent(SecurityEvent::AUTH_LOGIN_FAILED, ['count' => 2, 'ip_address' => '198.51.100.4']);
    seedSecurityEvent(SecurityEvent::ANON_TOKEN_THEFT, ['context' => json_encode(['previous_ip' => '10.0.0.1'])]);

    $this->artisan('security:events')
        ->expectsOutputToContain('43 events')
        ->expectsOutputToContain('203.0.113.7')
        ->expectsOutputToContain('anon.token_theft')
        ->assertSuccessful();
});

test('filters narrow the window, type, ip and book', function () {
    seedSecurityEvent(SecurityEvent::ACCESS_BOOK_DENIED, ['book' => 'book_a']);
    seedSecurityEvent(SecurityEvent::ACCESS_BOOK_DENIED, ['book' => 'book_b', 'ip_address' => '198.51.100.9']);
    seedSecurityEvent(SecurityEvent::ACCESS_BOOK_DENIED, [
        'book' => 'book_old', 'created_at' => now()->subDays(10), 'last_seen_at' => now()->subDays(10),
    ]);

    $this->artisan('security:events --list --book=book_a')
        ->expectsOutputToContain('book_a')
        ->doesntExpectOutputToContain('book_b')
        ->assertSuccessful();

    $this->artisan('security:events --list --ip=198.51.100.9')
        ->expectsOutputToContain('book_b')
        ->doesntExpectOutputToContain('book_a')
        ->assertSuccessful();

    $this->artisan('security:events --list --since=7d')
        ->doesntExpectOutputToContain('book_old')
        ->assertSuccessful();

    $this->artisan('security:events --list --since=30d --type=access.book_denied')
        ->expectsOutputToContain('book_old')
        ->assertSuccessful();
});

test('a bad --since is refused rather than silently meaning "everything"', function () {
    $this->artisan('security:events --since=yesterdayish-nonsense')->assertExitCode(2);
});

test('--digest mails the summary and then pings the heartbeat', function () {
    config(['services.security.heartbeat_url' => 'https://hc.example.test/ping/abc']);
    seedSecurityEvent(SecurityEvent::OAUTH_REFRESH_REUSE);

    $this->artisan('security:events --digest')->assertSuccessful();

    Mail::assertSent(SecurityDigestMail::class, function (SecurityDigestMail $m) {
        return $m->report['total'] === 1
            && $m->report['notable'][0]['type'] === SecurityEvent::OAUTH_REFRESH_REUSE;
    });
    Http::assertSent(fn ($r) => $r->url() === 'https://hc.example.test/ping/abc');
});

test('a quiet day still sends the digest (the heartbeat line)', function () {
    $this->artisan('security:events --digest')->assertSuccessful();

    Mail::assertSent(SecurityDigestMail::class, fn (SecurityDigestMail $m) => $m->report['total'] === 0);
    $html = (new SecurityDigestMail([
        'since' => 'a', 'until' => 'b', 'total' => 0, 'byType' => [], 'topIps' => [], 'notable' => [], 'alertTypes' => [],
    ]))->render();
    expect($html)->toContain('Quiet');
});

test('no heartbeat URL configured means no ping', function () {
    config(['services.security.heartbeat_url' => null]);

    $this->artisan('security:events --digest')->assertSuccessful();

    Http::assertNothingSent();
});

test('a digest that fails to send does NOT ping the heartbeat', function () {
    config(['services.security.heartbeat_url' => 'https://hc.example.test/ping/abc']);
    Mail::shouldReceive('sendNow')->andThrow(new RuntimeException('smtp down'));

    $this->artisan('security:events --digest')->assertFailed();

    Http::assertNothingSent();
});

test('the digest renders counts, IPs and notable rows', function () {
    seedSecurityEvent(SecurityEvent::AUTH_LOGIN_FAILED, ['count' => 12]);
    seedSecurityEvent(SecurityEvent::SSRF_BLOCKED, ['context' => json_encode(['resolved_ip' => '169.254.169.254'])]);

    $this->artisan('security:events --digest')->assertSuccessful();

    Mail::assertSent(SecurityDigestMail::class, function (SecurityDigestMail $m) {
        $html = $m->render();

        return str_contains($html, 'auth.login_failed')
            && str_contains($html, '203.0.113.7')
            && str_contains($html, '169.254.169.254');
    });
});

test('prune deletes only events last seen past the retention window', function () {
    $old = seedSecurityEvent(SecurityEvent::AUTH_LOGIN_FAILED, [
        'created_at' => now()->subDays(200), 'last_seen_at' => now()->subDays(200),
    ]);
    // Opened long ago but still being bumped: kept.
    $live = seedSecurityEvent(SecurityEvent::AUTH_LOGIN_FAILED, [
        'created_at' => now()->subDays(200), 'last_seen_at' => now()->subDays(1),
    ]);
    $recent = seedSecurityEvent(SecurityEvent::TOKEN_MINTED);

    $this->artisan('security:prune-events')->assertSuccessful();

    $ids = DB::connection('pgsql_admin')->table('security_events')->pluck('id')->all();
    expect($ids)->not->toContain($old)
        ->and($ids)->toContain($live)
        ->and($ids)->toContain($recent);
});

test('both jobs are on the schedule', function () {
    $commands = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->map(fn ($e) => $e->command ?? '')->implode("\n");

    expect($commands)->toContain('security:prune-events')
        ->and($commands)->toContain('security:events --digest');
});
