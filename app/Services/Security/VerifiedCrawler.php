<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;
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
 * Meta (facebookexternalhit / meta-externalagent — link previews when a Hyperlit URL is
 * shared on FB/Instagram/WhatsApp) publishes no crawler PTR names; its own documented check
 * is "the IP is in AS32934". So Meta is matched by its owned address blocks instead
 * (first seen 2026-12-26: one cookie across 2a03:2880:f812:24/39/2e/3a::). The client IP
 * is CF-Connecting-IP behind a Cloudflare-locked origin, so it cannot be forged in a header.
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

    /** Networks that are ONLY their operator's infrastructure, label => CIDRs (Meta = AS32934). */
    public const NETWORKS = [
        'meta' => [
            '2a03:2880::/32',
            '31.13.24.0/21',
            '31.13.64.0/18',
            '66.220.144.0/20',
            '69.63.176.0/20',
            '69.171.224.0/19',
            '157.240.0.0/16',
            '173.252.64.0/18',
        ],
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
        return self::identify($ip) !== null;
    }

    /**
     * Which crawler this IP verifiably belongs to — the matched PTR suffix ("googlebot.com",
     * "search.msn.com") or network label ("meta") — or null when it cannot be verified.
     */
    public static function identify(?string $ip): ?string
    {
        if (! $ip || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        foreach (self::NETWORKS as $label => $cidrs) {
            if (IpUtils::checkIp($ip, $cidrs)) {
                return $label;
            }
        }

        try {
            $label = Cache::remember('verified_crawler:v2:' . $ip, self::CACHE_SECONDS, fn () => self::check($ip) ?? '');
        } catch (Throwable) {
            return null;
        }

        return $label === '' ? null : $label;
    }

    private static function check(string $ip): ?string
    {
        $host = self::$reverseUsing ? (self::$reverseUsing)($ip) : @gethostbyaddr($ip);
        if (! is_string($host) || $host === '' || $host === $ip) {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));

        $matched = null;
        foreach (self::DOMAINS as $suffix) {
            if (str_ends_with($host, $suffix)) {
                $matched = ltrim($suffix, '.');
                break;
            }
        }
        if ($matched === null) {
            return null;
        }

        // Forward-confirm: the name must resolve back to the SAME address, or anyone who
        // controls their own PTR record could name themselves crawl-1.googlebot.com.
        return in_array($ip, self::forward($host), true) ? $matched : null;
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
