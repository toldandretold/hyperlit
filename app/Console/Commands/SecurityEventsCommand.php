<?php

namespace App\Console\Commands;

use App\Mail\SecurityDigestMail;
use App\Services\Security\SecurityEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Triage the app-level security event log (deploy/security/README.md §8).
 *
 *   php artisan security:events                       # last 24h: counts, top IPs, notable events
 *   php artisan security:events --since=7d --ip=1.2.3.4
 *   php artisan security:events --user=alice --since=30d
 *   php artisan security:events --type=maintainer.action --list
 *   php artisan security:events --digest              # mail the 24h digest (+ heartbeat ping)
 *
 * Reads on pgsql_admin: the app role has no privileges on the table.
 */
class SecurityEventsCommand extends Command
{
    protected $signature = 'security:events
        {--since=24h : Window: 30m / 24h / 7d, or any date Carbon parses}
        {--type= : Only this event type}
        {--ip= : Only this IP}
        {--book= : Only this book}
        {--user= : Only this user name}
        {--list : Print every matching event, newest first, instead of the summary}
        {--limit=50 : Max rows for --list and the notable section}
        {--digest : Mail the summary to the operator and ping the heartbeat URL}';

    protected $description = 'Summarise / list app-level security events; --digest mails the daily digest';

    /** Types shown individually in the summary's notable section (rare = worth reading). */
    private const NOTABLE = [
        SecurityEvent::ANON_TOKEN_THEFT,
        SecurityEvent::OAUTH_REFRESH_REUSE,
        SecurityEvent::E2EE_PLAINTEXT_REJECTED,
        SecurityEvent::ACCESS_ADMIN_DENIED,
        SecurityEvent::SSRF_BLOCKED,
        SecurityEvent::SYNC_SUSPICIOUS,
        SecurityEvent::SYNC_DELETE_IDENTITY_MISMATCH,
        SecurityEvent::TOKEN_MINTED,
        SecurityEvent::TOKEN_REVOKED,
        SecurityEvent::AUTH_LOCKOUT,
        SecurityEvent::AUTH_PASSWORD_RESET_REQUESTED,
        SecurityEvent::AUTH_EMAIL_CHANGE,
        SecurityEvent::IMPORT_BLOCKED,
        SecurityEvent::PUBLISH_CLAMPED,
    ];

    public function handle(): int
    {
        try {
            $since = $this->parseSince((string) $this->option('since'));
        } catch (Throwable) {
            $this->error('Could not parse --since. Use e.g. 30m, 24h, 7d or a date.');

            return self::INVALID;
        }

        if ($this->option('list')) {
            return $this->listEvents($since);
        }

        $report = $this->buildReport($since);

        if ($this->option('digest')) {
            return $this->sendDigest($report);
        }

        $this->printReport($report);

        return self::SUCCESS;
    }

    private function parseSince(string $raw): CarbonImmutable
    {
        if (preg_match('/^(\d+)\s*([mhd])$/i', trim($raw), $m)) {
            $n = (int) $m[1];

            return match (strtolower($m[2])) {
                'm' => CarbonImmutable::now()->subMinutes($n),
                'h' => CarbonImmutable::now()->subHours($n),
                'd' => CarbonImmutable::now()->subDays($n),
            };
        }

        return CarbonImmutable::parse($raw);
    }

    private function query(CarbonImmutable $since): Builder
    {
        $q = DB::connection('pgsql_admin')->table(SecurityEvent::TABLE)
            ->where('last_seen_at', '>=', $since);

        if ($type = $this->option('type')) {
            $q->where('type', $type);
        }
        if ($ip = $this->option('ip')) {
            $q->whereRaw('ip_address = ?::inet', [$ip]);
        }
        if ($book = $this->option('book')) {
            $q->where('book', $book);
        }
        if ($user = $this->option('user')) {
            $q->where('user_name', $user);
        }

        return $q;
    }

    public function buildReport(CarbonImmutable $since): array
    {
        $limit = max(1, (int) $this->option('limit'));

        $byType = $this->query($since)
            ->selectRaw('type, COUNT(*) AS rows, SUM(count) AS events')
            ->groupBy('type')->orderByDesc('events')->get()
            ->map(fn ($r) => ['type' => $r->type, 'rows' => (int) $r->rows, 'events' => (int) $r->events])
            ->all();

        $topIps = $this->query($since)
            ->whereNotNull('ip_address')
            ->selectRaw("host(ip_address) AS ip, SUM(count) AS events, string_agg(DISTINCT type, ', ') AS types")
            ->groupBy('ip_address')->orderByDesc('events')->limit(10)->get()
            ->map(fn ($r) => ['ip' => $r->ip, 'events' => (int) $r->events, 'types' => $r->types])
            ->all();

        $notable = $this->query($since)
            ->whereIn('type', self::NOTABLE)
            ->orderByDesc('created_at')->limit($limit)->get()
            ->map(fn ($r) => $this->rowArray($r))
            ->all();

        return [
            'since' => $since->toDateTimeString(),
            'until' => CarbonImmutable::now()->toDateTimeString(),
            'total' => array_sum(array_column($byType, 'events')),
            'byType' => $byType,
            'topIps' => $topIps,
            'notable' => $notable,
            'alertTypes' => SecurityEvent::ALERT_TYPES,
        ];
    }

    private function rowArray(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'type' => $r->type,
            'created_at' => (string) $r->created_at,
            'ip_address' => $r->ip_address,
            'user_name' => $r->user_name,
            'book' => $r->book,
            'count' => (int) $r->count,
            'context' => $r->context,
        ];
    }

    private function printReport(array $report): void
    {
        $this->line("Security events {$report['since']} → {$report['until']}");

        if ($report['total'] === 0) {
            $this->info('Quiet: no events.');

            return;
        }

        $this->newLine();
        $this->line("<comment>By type ({$report['total']} events)</comment>");
        foreach ($report['byType'] as $row) {
            $flag = in_array($row['type'], SecurityEvent::ALERT_TYPES, true) ? '  ⚠' : '';
            $this->line(sprintf('%7d  %s%s', $row['events'], $row['type'], $flag));
        }

        if ($report['topIps']) {
            $this->newLine();
            $this->line('<comment>Top IPs</comment>');
            foreach ($report['topIps'] as $row) {
                $this->line(sprintf('%7d  %-40s %s', $row['events'], $row['ip'], $row['types']));
            }
        }

        if ($report['notable']) {
            $this->newLine();
            $this->line('<comment>Notable events</comment>');
            foreach ($report['notable'] as $e) {
                $this->printEvent($e);
            }
        }
    }

    private function printEvent(array $e): void
    {
        $this->line(sprintf(
            '#%d %s  %s  ip %s  user %s%s%s',
            $e['id'],
            $e['created_at'],
            $e['type'],
            $e['ip_address'] ?? '—',
            $e['user_name'] ?? 'anon',
            $e['book'] ? "  book {$e['book']}" : '',
            $e['count'] > 1 ? "  ×{$e['count']}" : '',
        ));
        if ($e['context']) {
            $this->line('    ' . $e['context']);
        }
    }

    private function listEvents(CarbonImmutable $since): int
    {
        $rows = $this->query($since)->orderByDesc('created_at')
            ->limit(max(1, (int) $this->option('limit')))->get();

        if ($rows->isEmpty()) {
            $this->info('No matching events.');

            return self::SUCCESS;
        }
        foreach ($rows as $r) {
            $this->printEvent($this->rowArray($r));
        }

        return self::SUCCESS;
    }

    private function sendDigest(array $report): int
    {
        try {
            Mail::sendNow(new SecurityDigestMail($report));
        } catch (Throwable $e) {
            // No heartbeat ping: a broken mailer must trip the outside dead-man's switch.
            $this->error('Digest mail failed: ' . $e->getMessage());

            return self::FAILURE;
        }
        $this->info("Digest sent ({$report['total']} events).");

        $url = config('services.security.heartbeat_url');
        if ($url) {
            try {
                Http::timeout(10)->get($url)->throw();
                $this->line('Heartbeat pinged.');
            } catch (Throwable $e) {
                $this->warn('Heartbeat ping failed: ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
