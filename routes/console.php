<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Update homepage rankings every 15 minutes
Schedule::job(\App\Jobs\UpdateHomepageJob::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Certifying a journal/archive lists its texts (CertifiedListing); this picks up
// texts that joined a certified collection since (a marxists:import batch, a
// newly harvested article). Idempotent and set-based.
Schedule::command('collections:sync-certified-listing')
    ->dailyAt('04:50')
    ->withoutOverlapping()
    ->onOneServer();

// Cleanup anonymous sessions daily
Schedule::command('cleanup:anonymous-sessions')
    ->daily();

// Delete expired personal access tokens (MCP / external AI clients) a day
// after expiry — Sanctum refuses them at auth time regardless; this is row
// hygiene so the settings list doesn't accrete dead tokens.
Schedule::command('sanctum:prune-expired --hours=24')
    ->daily();

// Sweep dead OAuth refresh tokens (expired / rotated / revoked, 7-day
// tombstone window — see OauthRefreshToken::prunable). The matching access
// tokens are PATs and ride sanctum:prune-expired above.
Schedule::command('model:prune', ['--model' => [\App\Models\OauthRefreshToken::class]])
    ->daily();

// De-identify old reading telemetry: fold identity-bearing book_reads /
// page_views rows older than telemetry.raw_retention_days into the anonymous
// daily rollup tables and delete them. This is the mechanism behind the
// privacy page's retention promise — turning it off silently breaks a
// published commitment, not just a cron.
Schedule::command('telemetry:rollup --force')
    ->dailyAt('03:50')
    ->withoutOverlapping()
    ->onOneServer();

// Sweep stale import-failure upload backups daily. (Rescued from the deleted
// dead app/Console/Kernel.php — nothing ever bound that class in this Laravel
// 11 skeleton, so this sweep silently never ran.)
Schedule::command('uploads:clean-import-failures')
    ->daily();

// Give back credit holds whose job was killed without releasing them (a
// reservation increments users.debits for real, so a leaked hold is money).
Schedule::command('billing:reap-reservations')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Credit any paid-but-uncredited Stripe top-ups the webhook missed, and alert on
// stuck ones — so a paying user is never left waiting on Stripe's ~72h retry.
Schedule::command('billing:reconcile-stripe')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Cleanup old anonymous private books daily
Schedule::job(\App\Jobs\DatabaseCleanupJob::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

// Generate daily statistics at 08:00 UTC
Schedule::job(\App\Jobs\DailyStatsJob::class)
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->onOneServer();

// Generated-book history sweep. The fixed ranking books AND generated library
// cards (node_id ending `_card` — user home/sorted/shelf feeds) are excluded at
// the versioning trigger, so the bulk churn never lands. This weekly sweep mops
// up what the trigger can't catch by column alone: account-ledger entry nodes,
// About-book nodes, and any legacy rows from before the trigger exclusions
// (identified by library.raw_json type — see PurgeSystemNodeHistory).
Schedule::command('nodes:purge-system-history --force')
    ->weekly()
    ->sundays()
    ->at('04:00')
    ->withoutOverlapping()
    ->onOneServer();

// Storage snapshot for /maintainer/storage. Runs inline (~2s over ~70k files,
// I/O bound) rather than on a queue, so it never sits behind a 15-min import.
// Snapshots accumulate: quota policy needs measured growth, not one number.
Schedule::command('storage:scan')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();

// Language detection stale sweep: re-detect books whose content changed since
// the last attempt (and first-attempt any book the import hooks missed). The
// detected value feeds <html lang> only — bibliographic metadata stays
// declared-only. Weekly is plenty: a book changing language is rare, and a
// fresh import detects via DetectBookLanguageJob at conversion time.
Schedule::command('library:detect-language --stale --apply --no-interaction')
    ->weeklyOn(0, '05:00')
    ->withoutOverlapping()
    ->onOneServer();

// plainText self-heal: fill NULL/'' plainText from strip_tags(content) for
// non-encrypted nodes. Runs BEFORE 04:30 embeddings:reconcile so freshly
// healed nodes become visible to its eligibility predicate the same night
// (the command dispatches QueueBookEmbeddings itself for affected books).
// Cost: one filtered scan over nodes — same class as reconcile's own scans.
// --no-interaction makes the confirm() deterministic under the scheduler.
Schedule::command('nodes:backfill-plaintext --no-interaction')
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->onOneServer();

// Embedding reconciliation: converge to the EmbeddingEligibility definition —
// queue books with missing embeddings (write paths that forgot to dispatch,
// 3-strikes API failures, content edits that nulled a stale vector) and scrub
// strays on ineligible books. The dispatch side lands on the low-priority
// 'embeddings' queue, so even a huge post-import backlog never blocks imports.
Schedule::command('embeddings:reconcile')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->onOneServer();

// Licence discovery: look up the real licence of third-party works stored as Unknown /
// open-unspecified / version-less / status-inferred (Crossref, DataCite, OpenAlex, Europe PMC,
// Semantic Scholar, arXiv, Internet Archive). Daily and bounded so newly minted rows get
// looked at; rows are re-asked at most monthly. Rides citation-pipeline, never `default`.
Schedule::job(new \App\Jobs\DiscoverLicensesJob(limit: 1500))
    ->dailyAt('05:10')
    ->withoutOverlapping()
    ->onOneServer();

// After discovery: shelve each user's PUBLISHED uploads (verified as someone else's work) whose
// licence is all-rights-reserved / unknown, and notify once per flagged set. Never hides
// anything — the owner decides (LicenceReviewShelf).
Schedule::command('library:licence-review')
    ->dailyAt('05:40')
    ->withoutOverlapping()
    ->onOneServer();

// Author pages (/a/{slug}) hold each author's PUBLIC books. AuthorShelf is synced on every link
// and on the owner's visibility change; this is the backstop for the visibility writers that
// don't call it (MCP, hosting policy, deletes). See docs/authors.md.
Schedule::command('authors:reconcile')
    ->dailyAt('05:50')
    ->withoutOverlapping()
    ->onOneServer();

// Shelves that include other shelves (docs/shelf-sources.md): the shelf_items trigger follows
// every add and remove; this catches books whose VISIBILITY changed since. After the author
// pages are reconciled, since those are the shelves most often included.
Schedule::command('shelves:sync-sources')
    ->dailyAt('06:05')
    ->withoutOverlapping()
    ->onOneServer();

// Commoner score ("hectares tilled"): writes every user's snapshot — total,
// per-source counts, computed_at — which is exactly what the Stats overlay's
// Tillage reads. Daily stats by design: the live count costs two corpus-wide
// citation-edge scans, so nothing recounts on an open.
Schedule::command('commoner:recompute')
    ->dailyAt('05:55')
    ->withoutOverlapping()
    ->onOneServer();

// App-level security event log (deploy/security/README.md §8). Retention first, then
// the daily digest; a quiet day still mails (the mail is the scheduler's liveness
// signal) and the digest pings SECURITY_HEARTBEAT_URL, an outside dead-man's switch.
Schedule::command('security:prune-events')
    ->dailyAt('03:40')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('security:events --digest')
    ->dailyAt('06:10')
    ->withoutOverlapping()
    ->onOneServer();
