<?php

namespace App\Console\Commands;

use App\Services\Security\SecurityEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for the security event log. 180 days by default: a breach is usually found
 * months after it starts, so this outlives the 90-day sync_audit window on purpose.
 */
class SecurityPruneEventsCommand extends Command
{
    protected $signature = 'security:prune-events {--days=180 : Delete events last seen more than this many days ago}';

    protected $description = 'Delete security events older than the retention window';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $deleted = DB::connection('pgsql_admin')->table(SecurityEvent::TABLE)
            ->where('last_seen_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Deleted {$deleted} security events older than {$days} days.");

        return self::SUCCESS;
    }
}
