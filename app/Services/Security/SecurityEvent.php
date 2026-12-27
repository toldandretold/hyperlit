<?php

namespace App\Services\Security;

use App\Mail\SecurityAlertMail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The ONE writer of `security_events` (deploy/security/README.md §8).
 *
 * Every security signal the app emits is recorded here, BEFORE the abort/throw at the
 * call site, so "has there been an attack?" is a query over one table instead of a grep
 * over a rotated log file whose denial lines carry no IP.
 *
 * Contract:
 *  - Never fails the request: any error falls back to Log::warning and returns.
 *  - Writes on pgsql_admin; the app DB role holds NO privileges on the table.
 *  - NOISY types are folded per (type, ip, user|book) within DEDUPE_SECONDS — the open
 *    row's `count` is incremented rather than the event dropped, because "1 row, count
 *    4,000" is the indicator and "1 row" would hide it.
 *  - ALERT types also email the operator at once (sendNow — the default queue is the
 *    serial import worker), at most one mail per type per ALERT_WINDOW_SECONDS; the
 *    digest carries the roll-up.
 *  - Context never carries a secret: keys naming a password/token/secret are dropped,
 *    strings are capped.
 *
 * Pinned by tests/Feature/Architecture/SecurityEventSingleWriterTest.php.
 */
final class SecurityEvent
{
    public const TABLE = 'security_events';

    public const AUTH_LOGIN_FAILED = 'auth.login_failed';
    public const AUTH_LOCKOUT = 'auth.lockout';
    public const AUTH_PASSWORD_RESET_REQUESTED = 'auth.password_reset_requested';
    public const AUTH_EMAIL_CHANGE = 'auth.email_change';
    public const ACCESS_ADMIN_DENIED = 'access.admin_denied';
    public const ACCESS_SHELF_OWNER_DENIED = 'access.shelf_owner_denied';
    public const ACCESS_BOOK_DENIED = 'access.book_denied';
    public const ACCESS_ANNOTATION_DENIED = 'access.annotation_denied';
    public const E2EE_PLAINTEXT_REJECTED = 'e2ee.plaintext_rejected';
    public const ANON_TOKEN_THEFT = 'anon.token_theft';
    public const ANON_TOKEN_INVALID = 'anon.token_invalid';
    public const TOKEN_INVALID_BEARER = 'token.invalid_bearer';
    public const OAUTH_REFRESH_REUSE = 'oauth.refresh_reuse';
    public const TOKEN_MINTED = 'token.minted';
    public const TOKEN_REVOKED = 'token.revoked';
    public const PUBLISH_CLAMPED = 'publish.clamped';
    public const SYNC_SUSPICIOUS = 'sync.suspicious';
    public const SYNC_DELETE_IDENTITY_MISMATCH = 'sync.delete_identity_mismatch';
    public const MAINTAINER_ACTION = 'maintainer.action';
    public const INTEGRITY_REPORT = 'integrity.report';
    public const IMPORT_BLOCKED = 'import.blocked';
    public const RATELIMIT_HIT = 'ratelimit.hit';
    public const SSRF_BLOCKED = 'ssrf.blocked';

    /** Every type the log knows. A type outside this list is recorded as-is but flagged by tests. */
    public const TYPES = [
        self::AUTH_LOGIN_FAILED, self::AUTH_LOCKOUT, self::AUTH_PASSWORD_RESET_REQUESTED,
        self::AUTH_EMAIL_CHANGE, self::ACCESS_ADMIN_DENIED, self::ACCESS_SHELF_OWNER_DENIED,
        self::ACCESS_BOOK_DENIED, self::ACCESS_ANNOTATION_DENIED, self::E2EE_PLAINTEXT_REJECTED,
        self::ANON_TOKEN_THEFT, self::ANON_TOKEN_INVALID, self::TOKEN_INVALID_BEARER,
        self::OAUTH_REFRESH_REUSE, self::TOKEN_MINTED, self::TOKEN_REVOKED, self::PUBLISH_CLAMPED,
        self::SYNC_SUSPICIOUS, self::SYNC_DELETE_IDENTITY_MISMATCH, self::MAINTAINER_ACTION,
        self::INTEGRITY_REPORT, self::IMPORT_BLOCKED, self::RATELIMIT_HIT, self::SSRF_BLOCKED,
    ];

    /** Types a scanner can generate at volume: folded into one row per window. */
    public const DEDUPED = [
        self::AUTH_LOGIN_FAILED,
        self::AUTH_LOCKOUT,
        self::ACCESS_BOOK_DENIED,
        self::ACCESS_ANNOTATION_DENIED,
        self::ACCESS_SHELF_OWNER_DENIED,
        self::ANON_TOKEN_INVALID,
        self::TOKEN_INVALID_BEARER,
        self::RATELIMIT_HIT,
        self::SSRF_BLOCKED,
        self::INTEGRITY_REPORT,
        self::IMPORT_BLOCKED,
    ];

    /**
     * Types that email the operator immediately (throttled per type). NOT sync.suspicious:
     * it fires on any net loss of >1 node, i.e. every multi-paragraph delete — it belongs
     * in the digest, where a burst on one book stands out, not in an inbox.
     */
    public const ALERT_TYPES = [
        self::ANON_TOKEN_THEFT,
        self::OAUTH_REFRESH_REUSE,
        self::E2EE_PLAINTEXT_REJECTED,
        self::ACCESS_ADMIN_DENIED,
        self::SSRF_BLOCKED,
    ];

    public const DEDUPE_SECONDS = 60;
    public const ALERT_WINDOW_SECONDS = 600;
    public const ALERT_RECIPIENT = 'fml@hyperlit.io';

    /**
     * Its own sender, not the recipient: mail "from yourself" relayed by a third party
     * (Resend) is a classic junk signal, and a distinct address lets one Contacts entry /
     * mail rule whitelist exactly these. Same verified domain, so DKIM still aligns.
     */
    public const ALERT_SENDER = 'security@hyperlit.io';

    private const MAX_STRING = 500;
    private const SECRET_KEY = '/pass(word)?|secret|token(?!_prefix|_name)|authorization|cookie/i';

    /** Re-entrancy guard: a failure inside record() must never record again. */
    private static bool $recording = false;

    /**
     * @param  bool  $alert  false = record but never mail, for an ALERT type whose caller has
     *                       established this occurrence is benign (e.g. a verified crawler).
     */
    public static function record(string $type, array $context = [], ?string $book = null, bool $alert = true): void
    {
        if (self::$recording) {
            return;
        }
        self::$recording = true;

        try {
            [$ip, $userId, $userName] = self::actor($context);
            $context = self::scrub($context);
            $db = DB::connection('pgsql_admin');

            if (in_array($type, self::DEDUPED, true)) {
                $key = 'security_event:' . sha1($type . '|' . $ip . '|' . ($userId ?? '') . '|' . ($book ?? ''));
                $openId = Cache::get($key);
                if ($openId) {
                    $bumped = $db->table(self::TABLE)->where('id', $openId)
                        ->update(['count' => DB::raw('count + 1'), 'last_seen_at' => now()]);
                    if ($bumped) {
                        return;
                    }
                }
            }

            $id = $db->table(self::TABLE)->insertGetId([
                'type' => $type,
                'ip_address' => $ip,
                'user_id' => $userId,
                'user_name' => $userName,
                'book' => $book !== null ? mb_substr($book, 0, self::MAX_STRING) : null,
                'context' => $context ? json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            ]);

            if (isset($key)) {
                Cache::put($key, $id, self::DEDUPE_SECONDS);
            }

            if ($alert && in_array($type, self::ALERT_TYPES, true)
                && Cache::add('security_alert:' . $type, 1, self::ALERT_WINDOW_SECONDS)) {
                Mail::sendNow(new SecurityAlertMail([
                    'type' => $type,
                    'ip' => $ip,
                    'userName' => $userName,
                    'userId' => $userId,
                    'book' => $book,
                    'context' => $context,
                    'eventId' => $id,
                    'at' => now()->toIso8601String(),
                    'windowMinutes' => intdiv(self::ALERT_WINDOW_SECONDS, 60),
                ]));
            }
        } catch (Throwable $e) {
            Log::warning('SecurityEvent::record failed', [
                'type' => $type,
                'book' => $book,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        } finally {
            self::$recording = false;
        }
    }

    /** @return array{0: ?string, 1: ?int, 2: ?string} */
    private static function actor(array $context): array
    {
        $ip = null;
        $userId = null;
        $userName = null;

        try {
            if (app()->bound('request')) {
                $ip = request()->ip();
            }
        } catch (Throwable) {
        }
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = null;
        }

        try {
            $user = Auth::user();
            if ($user) {
                $userId = (int) $user->getAuthIdentifier();
                $userName = $user->name ?? null;
            }
        } catch (Throwable) {
        }

        return [$ip, $userId, $userName];
    }

    private static function scrub(array $context, int $depth = 0): array
    {
        $out = [];
        foreach ($context as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_KEY, $k)) {
                continue;
            }
            if (is_array($v)) {
                $out[$k] = $depth < 2 ? self::scrub($v, $depth + 1) : '[…]';
            } elseif (is_string($v)) {
                $out[$k] = mb_substr($v, 0, self::MAX_STRING);
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = $v;
            } else {
                $out[$k] = get_debug_type($v);
            }
        }

        return $out;
    }
}
