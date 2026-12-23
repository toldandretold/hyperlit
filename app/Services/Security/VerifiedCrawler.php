<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Is this IP really a search engine's crawler?" — by forward-confirmed reverse DNS, the
 * verification Google and Bing themselves document: the IP's PTR name must end in one of
 * their crawler domains AND that name must resolve back to the same IP. A user-agent can
 * claim anything; a PTR record under googlebot.com cannot be set by anyone but Google.
 *
 * Why it exists: Bingbot renders pages with JS, picks up an anonymous session cookie, and
 * replays it across its crawler fleet's IPs, so it trips RequireAuthor's IP-hop "token
 * theft" rule every day (first seen 2026-12-23: 207.46.13.63 → 40.77.167.40). A verified
 * crawler is still recorded, just not mailed.
 *
 * DNS is slow, so this must only run on a RARE path (today: the theft branch), and answers
 * are cached per IP for a day.
 */
final class VerifiedCrawler
{
    /** PTR suffixes, each with its leading dot so "evilgooglebot.com" cannot match. */
    public const DOMAINS = [
        '.googlebot.com',
        '.google.com',
        '.googleusercontent.com',
        '.search.msn.com',
        '.applebot.apple.com',
        '.crawl.yahoo.net',
        '.duckduckgo.com',
    ];

    private const CACHE_SECONDS = 86400;

    /** @var (callable(string): (string|false))|null test seam for the PTR lookup */
    private static $reverseUsing = null;

    /** @var (callable(string): array<int, string>)|null test seam for the forward lookup */
    private static $forwardUsing = null;

    public static function resolveUsing(?callable $reverse, ?callable $forward): void
    {
        self::$reverseUsing = $reverse;
        self::$forwardUsing = $forward;
    }

    public static function is(?string $ip): bool
    {
        if (! $ip || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        try {
            return (bool) Cache::remember('verified_crawler:' . $ip, self::CACHE_SECONDS, fn () => self::check($ip) ? 1 : 0);
        } catch (Throwable) {
            return false;
        }
    }

    private static function check(string $ip): bool
    {
        $host = self::$reverseUsing ? (self::$reverseUsing)($ip) : @gethostbyaddr($ip);
        if (! is_string($host) || $host === '' || $host === $ip) {
            return false;
        }
        $host = strtolower(rtrim($host, '.'));

        $known = false;
        foreach (self::DOMAINS as $suffix) {
            if (str_ends_with($host, $suffix)) {
                $known = true;
                break;
            }
        }
        if (! $known) {
            return false;
        }

        // Forward-confirm: the name must resolve back to the SAME address, or anyone who
        // controls their own PTR record could name themselves crawl-1.googlebot.com.
        return in_array($ip, self::forward($host), true);
    }

    /** @return array<int, string> */
    private static function forward(string $host): array
    {
        if (self::$forwardUsing) {
            return (self::$forwardUsing)($host);
        }

        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $rec) {
            if (isset($rec['ip'])) {
                $ips[] = $rec['ip'];
            }
            if (isset($rec['ipv6'])) {
                $ips[] = $rec['ipv6'];
            }
        }

        return $ips;
    }
}
