<?php

namespace App\Jobs;

use App\Exceptions\PermanentImportException;
use App\Helpers\SubBookIdHelper;
use App\Jobs\DetectBookLanguageJob;
use App\Mail\ImportCompleteMail;
use App\Mail\ImportFailedMail;
use App\Models\PgLibrary;
use App\Models\User;
use App\Services\BillingService;
use App\Services\DocumentImport\FileHelpers;
use App\Services\DocumentImport\MetadataExtractor;
use App\Services\DocumentImport\Processors\DocxProcessor;
use App\Services\DocumentImport\Processors\EpubProcessor;
use App\Services\DocumentImport\Processors\HtmlProcessor;
use App\Services\DocumentImport\Processors\MarkdownProcessor;
use App\Services\DocumentImport\Processors\PdfProcessor;
use App\Services\DocumentImport\Processors\ZipProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ProcessDocumentImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The interactive lane. A user-initiated import (UI file upload, URL import,
     * an operator's single-book reconvert) dispatches here; mass backend fan-outs
     * (a journal console reconvert-all, ar5iv version minting) stay on `default`.
     * The import worker listens `--queue=imports,default`, so a job on `imports`
     * is always picked before anything on `default` — one reconvert-all press
     * queues ~900 jobs, and without this lane a user's single upload sat behind
     * all of them ("Waiting in queue — 902 ahead").
     */
    public const QUEUE_INTERACTIVE = 'imports';

    /**
     * The job's hard ceiling (Laravel prefers this over the worker's --timeout).
     *
     * Every conversion SUBPROCESS gets SUBPROCESS_TIMEOUT — strictly less — so a hung
     * converter dies inside handle() as a ProcessTimedOutException and takes the normal
     * catch → failed-progress → failed() path. With the two equal (they used to be 900/900)
     * the worker's alarm always won: it SIGKILLed itself, the Python child was orphaned and
     * ran on, and — because $tries = 3 outranks the worker's --tries=1 — the timed-out
     * attempt was NOT failed, just left reserved for retry_after (7500s), so the user's
     * import read "processing" for two hours and then hung again (wealth-of-networks,
     * prod 2026-12-03).
     */
    public const TIMEOUT = 900;

    public const SUBPROCESS_TIMEOUT = self::TIMEOUT - 60;

    public $timeout = self::TIMEOUT;

    // If the alarm still fires (a PHP-side stage hung, not a subprocess), fail NOW so the
    // user gets the failure email — never park a timed-out import for retry_after.
    public $failOnTimeout = true;

    // Retry transient failures (the big one: a Mistral OCR eventual-consistency 404
    // that self-heals on a fresh attempt) before ever surfacing failure to the user.
    // The import is idempotent — every DB save DELETEs-by-book then inserts — so a
    // re-run with the same bookId cleanly overwrites. Billing is guarded separately
    // (ocr_charged.json marker in billOcrImport) so retries never double-charge.
    public $tries = 3;

    // Backoff (seconds) between attempts: 20s then 60s. Gives a flaky upstream time
    // to recover without hammering it.
    public $backoff = [20, 60];

    public function __construct(
        private string $bookId,
        private string $extension,
        private ?int $userId,
        private array $formData,
        private array $creatorInfo,
    ) {}

    public function handle(
        EpubProcessor $epubProcessor,
        MarkdownProcessor $markdownProcessor,
        HtmlProcessor $htmlProcessor,
        PdfProcessor $pdfProcessor,
        DocxProcessor $docxProcessor,
        ZipProcessor $zipProcessor,
        FileHelpers $helpers,
        BillingService $billing,
        MetadataExtractor $metadataExtractor,
    ): void {
        $path = resource_path("markdown/{$this->bookId}");
        $inputPath = "{$path}/original.{$this->extension}";

        // Folder uploads create main-text.md directly (no original.md)
        if (! File::exists($inputPath) && $this->extension === 'md' && File::exists("{$path}/main-text.md")) {
            $inputPath = "{$path}/main-text.md";
        }

        Log::info('ProcessDocumentImportJob started', [
            'book' => $this->bookId,
            'extension' => $this->extension,
        ]);

        // Register shutdown handler to catch fatal errors (OOM, segfault, etc.)
        // that kill the process before catch/failed() can run.
        $bookId = $this->bookId;
        $userId = $this->userId;
        $formData = $this->formData;
        register_shutdown_function(function () use ($path, $bookId, $userId, $formData) {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR])) {
                $progressFile = "{$path}/progress.json";
                $current = file_exists($progressFile) ? json_decode(file_get_contents($progressFile), true) : [];
                // Only write if not already marked complete/failed
                if (($current['status'] ?? '') === 'processing') {
                    $msg = $error['message'] ?? 'Process crashed unexpectedly';
                    // Truncate long OOM messages
                    if (str_contains($msg, 'memory size')) {
                        $msg = 'Out of memory — document too large. Please try again or contact support.';
                    }
                    file_put_contents($progressFile, json_encode([
                        'status' => 'failed',
                        'percent' => 0,
                        'stage' => 'error',
                        'detail' => $msg,
                        'updated_at' => gmdate('c'),
                    ], JSON_PRETTY_PRINT));
                    Log::error('ProcessDocumentImportJob fatal crash', [
                        'book' => $bookId,
                        'error' => $error['message'],
                    ]);

                    // Best-effort email if user requested it. Admin read — the
                    // worker has no RLS session vars, a default-connection find
                    // returns null (see billOcrAsWorker).
                    if ($userId && file_exists("{$path}/notify_email.json")) {
                        try {
                            $user = \App\Models\User::on('pgsql_admin')->find($userId);
                            if ($user?->email) {
                                \Illuminate\Support\Facades\Mail::send(new \App\Mail\ImportFailedMail(
                                    $user->email,
                                    $formData['title'] ?? $bookId,
                                    $bookId,
                                    $msg,
                                ));
                            }
                        } catch (\Throwable $e) {
                            error_log("Import crash email failed for {$bookId}: {$e->getMessage()}");
                        }
                    }
                }
            }
        });

        $progressCallback = function (int $pct, string $stage, string $detail = '') use ($path) {
            $this->writeProgress($path, 'processing', $pct, $stage, $detail);
        };

        try {
            // Set progress callbacks on processors that support them
            $epubProcessor->setProgressCallback($progressCallback);
            $markdownProcessor->setProgressCallback($progressCallback);
            $htmlProcessor->setProgressCallback($progressCallback);
            $pdfProcessor->setProgressCallback($progressCallback);

            // Run the appropriate processor
            $this->writeProgress($path, 'processing', 2, 'starting', 'Starting document processing');

            // Test-only artificial processing window (same env-gated pattern as
            // the X-Test-Fixture OCR side-load in ImportController): e2e specs
            // that exercise "drop another file while one is processing" need a
            // RELIABLE window — real conversions of small fixtures finish in
            // seconds. store() writes the marker only in local/testing.
            $slowMarker = "{$path}/test_slow.json";
            if (app()->environment(['local', 'testing']) && File::exists($slowMarker)) {
                $seconds = min((int) (json_decode(File::get($slowMarker), true)['seconds'] ?? 0), 120);
                File::delete($slowMarker);
                if ($seconds > 0) {
                    Log::info('Test slow-import marker: sleeping', ['book' => $this->bookId, 'seconds' => $seconds]);
                    sleep($seconds);
                }
            }

            // For docx (and .doc/.odt/.rtf, which PandocConversionJob first normalizes
            // to .docx via LibreOffice), run PandocConversionJob synchronously to avoid
            // queue deadlock (dispatching a child job from a running job blocks if
            // there's one worker)
            if (in_array($this->extension, ['doc', 'docx', 'odt', 'rtf'])) {
                $this->writeProgress($path, 'processing', 10, 'docx_converting', 'Converting document with Pandoc...');
                PandocConversionJob::dispatchSync($this->bookId, $inputPath);
            } else {
                $processor = match ($this->extension) {
                    'epub' => $epubProcessor,
                    'md' => $markdownProcessor,
                    'html', 'htm' => $htmlProcessor,
                    'pdf' => $pdfProcessor,
                    'zip' => $zipProcessor,
                    default => throw new \RuntimeException("Unsupported extension: {$this->extension}"),
                };

                if ($this->extension === 'md') {
                    // A reconvert can arrive here as `md` for a book whose only surviving source is
                    // the main-text.md the OCR lane wrote. That Markdown was generated from a
                    // printed page, not authored — its notes block stays in the body.
                    $markdownProcessor->process(
                        $inputPath, $path, $this->bookId,
                        authoredMarkdown: ! File::exists("{$path}/ocr_response.json"),
                    );
                } else {
                    $processor->process($inputPath, $path, $this->bookId);
                }
            }

            // Wait for nodes.jsonl if not yet present
            $nodesPath = "{$path}/nodes.jsonl";
            $attempts = 0;
            while (! File::exists($nodesPath) && $attempts < 15) {
                sleep(2);
                $attempts++;
            }

            if (! File::exists($nodesPath)) {
                throw new \RuntimeException('nodes.jsonl was not created after processing');
            }

            // Save to database
            $this->writeProgress($path, 'processing', 88, 'db_write', 'Saving nodes to database');
            $this->saveNodesToDatabase($path, $this->bookId, $helpers);

            $this->writeProgress($path, 'processing', 92, 'db_footnotes', 'Saving footnotes to database');
            $this->saveFootnotesToDatabase($path, $this->bookId);

            $this->writeProgress($path, 'processing', 95, 'db_references', 'Saving references to database');
            $this->saveReferencesToDatabase($path, $this->bookId);

            // Reconvert path: carry the citation resolution the clear deleted back onto the rows
            // just inserted above (ResolutionSnapshotService — fresh imports have no snapshot, so
            // this no-ops). MUST run after both saveFootnotes and saveReferences: it updates those
            // rows, and running it earlier would write onto rows about to be deleted and re-made.
            // Best-effort — a failure costs an LLM rescan on the next detect, never the import.
            try {
                $carried = app(\App\Services\Citations\ResolutionSnapshotService::class)
                    ->restore($this->bookId);
                if (! isset($carried['skipped'])) {
                    Log::info('Reconvert citation resolution carried', ['book' => $this->bookId] + $carried);
                }
            } catch (\Throwable $e) {
                Log::warning('Citation resolution restore failed (import continues)', [
                    'book' => $this->bookId, 'error' => $e->getMessage(),
                ]);
            }

            // "My own version" of a book Hyperlit already holds (a vault note dropped back in):
            // the copy's references are that book's references, so it inherits what was matched
            // and verified there. `inherit_citations_from` is set by ImportController only for an
            // original the uploader could read. Best-effort, like the restore above.
            $inheritFrom = (string) ($this->formData['inherit_citations_from'] ?? '');
            if ($inheritFrom !== '' && $inheritFrom !== $this->bookId) {
                try {
                    $inherited = app(\App\Services\Citations\ResolutionSnapshotService::class)
                        ->inheritFrom($inheritFrom, $this->bookId);
                    Log::info('Citation resolution inherited from the original', [
                        'book' => $this->bookId, 'from' => $inheritFrom,
                    ] + $inherited);
                } catch (\Throwable $e) {
                    Log::warning('Citation resolution inherit failed (import continues)', [
                        'book' => $this->bookId, 'from' => $inheritFrom, 'error' => $e->getMessage(),
                    ]);
                }
            }

            // AMBIGUOUS citation resolutions: re-apply the answers maintainers already gave
            // (they live in citation_resolutions, outside the node HTML, precisely so this
            // rewrite can't destroy them) and register the still-open questions for
            // /maintainer/citations. Runs right after the nodes land and before the timestamp
            // bump, so clients invalidating on the timestamp pull the re-applied links.
            // Best-effort — a failure costs pending rows going stale, never the import.
            try {
                $ambig = app(\App\Services\Citations\AmbiguousCitationRegistry::class)
                    ->sync($this->bookId);
                if (($ambig['ambiguous'] ?? 0) > 0 || ($ambig['stale_dropped'] ?? 0) > 0) {
                    Log::info('Ambiguous citation sync', ['book' => $this->bookId] + $ambig);
                }
            } catch (\Throwable $e) {
                Log::warning('Ambiguous citation sync failed (import continues)', [
                    'book' => $this->bookId, 'error' => $e->getMessage(),
                ]);
            }

            // Reconvert path: re-anchor hyperlights/hypercites onto the NEW
            // nodes from the pre-clear snapshot (AnnotationSnapshotService —
            // fresh imports have no snapshot, so this no-ops). Runs BEFORE the
            // library timestamp bump below, so clients that invalidate on the
            // timestamp pull already-reattached anchors. Best-effort: a
            // reattachment failure must never fail the import (rows stay
            // orphan-stamped and recoverable).
            try {
                $report = app(\App\Services\Annotations\AnnotationReattachmentService::class)
                    ->reattach($this->bookId);
                if (! isset($report['skipped'])) {
                    Log::info('Reconvert annotation reattachment', ['book' => $this->bookId] + array_diff_key($report, ['per_id' => 0]));
                }
            } catch (\Throwable $e) {
                Log::warning('Annotation reattachment failed (import continues)', [
                    'book' => $this->bookId, 'error' => $e->getMessage(),
                ]);
            }

            // Ingest extracted images into the unified private store (docs/e2ee.md).
            // ALL conversion paths (epub/docx/pdf/zip) drop images in {path}/media/;
            // prune:true makes the store mirror THIS conversion, closing the
            // reconvert-accumulation gap. Best-effort — a book still renders text
            // if image ingest hiccups.
            try {
                app(\App\Services\BookImageStore::class)->ingestFromDirectory(
                    $this->bookId, "{$path}/media", prune: true
                );
            } catch (\Throwable $e) {
                Log::warning('Book image ingest failed', ['book' => $this->bookId, 'error' => $e->getMessage()]);
            }

            // Bump the CONTENT timestamp now that nodes/footnotes/references have landed,
            // so the book-cache (and open clients) invalidate against a value that is
            // strictly newer than this (re)conversion's writes. Harmless on a brand-new
            // import (no cache can exist yet); essential when this job rewrites an
            // existing book (reconvert path). Also flag has_nodes — the book now has
            // content, and the canonical auto-version resolver gates on has_nodes=true
            // (a system row stuck at false can never become auto_version_book).
            //
            // Via pgsql_admin (BYPASSRLS): this runs in a queue worker with no HTTP
            // session, so the RLS UPDATE policy (keyed on app.current_token) matches
            // ZERO rows on the default connection — the update would silently no-op.
            // The content writes above already use pgsql_admin for the same reason.
            DB::connection('pgsql_admin')->table('library')
                ->where('book', $this->bookId)
                ->update([
                    'timestamp' => round(microtime(true) * 1000),
                    'has_nodes' => true,
                ]);

            // A system-owned version (journal HTML lane, ar5iv) now has content: give it a
            // readable URL instead of its raw UUID. No-op for user books.
            \App\Services\CanonicalVersions\SystemVersionSlug::ensure($this->bookId);

            // Extract metadata and update library record for empty fields
            $this->writeProgress($path, 'processing', 96, 'metadata', 'Checking metadata');
            $this->updateLibraryMetadata($path, $metadataExtractor);

            // If this book is a version of a canonical work, let every version
            // authority re-evaluate its pointer now that content exists. This
            // wires auto_version_book for SYSTEM rows (e.g. the ar5iv auto-version)
            // and re-affirms it after a reconvert. Harmless for ordinary user
            // imports: their conversion_method isn't a SYSTEM_CONVERSION_METHOD,
            // so the resolver can't pick them. Best-effort — never fail the import.
            app(\App\Services\CanonicalVersions\CanonicalVersionSync::class)
                ->syncForBook($this->bookId);

            // An author's /a/ page lists public books WITH content — a public system
            // version (or a reconverted public book) joins it now that it has some.
            // Cheap probe first; best-effort like the hook above.
            try {
                if (\App\Services\Shelves\AuthorShelf::concerns($this->bookId)) {
                    \App\Services\Shelves\AuthorShelf::syncBook($this->bookId);
                }
            } catch (\Throwable $authorErr) {
                Log::warning('Author shelf sync failed after import', [
                    'book' => $this->bookId, 'error' => $authorErr->getMessage(),
                ]);
            }

            // Detect the book's language from its fresh content (feeds <html lang>
            // only — never the bibliographic metadata). Best-effort queued job.
            DetectBookLanguageJob::dispatch($this->bookId);

            // Bill OCR cost for PDF imports
            $this->billOcrAsWorker($path, $billing);

            // Build the result data
            // Stream-read audit.json to extract summary counts without loading the
            // entire file (can be 900MB+ when gap detection produces millions of entries).
            $auditPath = "{$path}/audit.json";
            $auditSummary = null;
            $hasIssues = false;
            if (File::exists($auditPath)) {
                $auditSize = filesize($auditPath);
                if ($auditSize < 10 * 1024 * 1024) {
                    // Small enough to load directly
                    $auditData = json_decode(File::get($auditPath), true);
                    $hasIssues = $auditData && (
                        count($auditData['gaps'] ?? []) > 0 ||
                        count($auditData['unmatched_refs'] ?? []) > 0 ||
                        count($auditData['unmatched_defs'] ?? []) > 0 ||
                        count($auditData['duplicates'] ?? []) > 0
                    );
                    $auditSummary = $auditData;
                } else {
                    // Too large — extract counts via streaming regex
                    $handle = fopen($auditPath, 'r');
                    $header = fread($handle, 4096);
                    fclose($handle);
                    $auditSummary = [
                        'total_refs' => 0,
                        'total_defs' => 0,
                        'gaps_count' => 0,
                        'duplicates_count' => 0,
                        'unmatched_refs_count' => 0,
                        'unmatched_defs_count' => 0,
                        '_truncated' => true,
                    ];
                    if (preg_match('/"total_refs":\s*(\d+)/', $header, $m)) {
                        $auditSummary['total_refs'] = (int) $m[1];
                    }
                    if (preg_match('/"total_defs":\s*(\d+)/', $header, $m)) {
                        $auditSummary['total_defs'] = (int) $m[1];
                    }
                    // Check if arrays are non-empty by looking for first element
                    foreach (['gaps', 'duplicates', 'unmatched_refs', 'unmatched_defs'] as $key) {
                        // Match "key": [ followed by non-] (i.e. array has at least one element)
                        if (preg_match('/"'.$key.'":\s*\[\s*\{/', file_get_contents($auditPath, false, null, 0, 64 * 1024), $m)) {
                            $auditSummary["{$key}_count"] = -1; // unknown but non-zero
                            $hasIssues = true;
                        }
                    }
                }
            }

            $statsPath = "{$path}/conversion_stats.json";
            $conversionStats = File::exists($statsPath) ? json_decode(File::get($statsPath), true) : null;

            $updatedLibrary = PgLibrary::on('pgsql_admin')->where('book', $this->bookId)->first();

            $result = [
                'success' => true,
                'bookId' => $this->bookId,
                'footnoteAudit' => $auditSummary,
                'hasFootnoteIssues' => $hasIssues,
                'conversionStats' => $conversionStats,
                'updatedLibrary' => $updatedLibrary,
            ];

            // Write complete status
            $this->writeProgress($path, 'complete', 100, 'complete', 'Import complete', [
                'bookId' => $this->bookId,
                'result' => $result,
            ]);

            // Batch bookkeeping (import-queue widget, auto-shelf, batch email).
            // Best-effort: a batch failure must never fail the import itself.
            try {
                app(\App\Services\DocumentImport\ImportBatches::class)
                    ->onJobTerminal($this->bookId, true, null);
            } catch (\Throwable $batchErr) {
                Log::warning('Import batch terminal hook failed', [
                    'book' => $this->bookId, 'error' => $batchErr->getMessage(),
                ]);
            }

            // Send success email (only if user opted in)
            if ($this->shouldSendEmail($path) && $this->userId) {
                $user = User::find($this->userId);
                if ($user?->email) {
                    try {
                        Mail::send(new ImportCompleteMail(
                            $user->email,
                            $this->formData['title'] ?? $this->bookId,
                            $this->bookId,
                            $conversionStats,
                        ));
                        Log::info('Import success email sent', ['book' => $this->bookId, 'to' => $user->email]);
                    } catch (\Throwable $mailErr) {
                        Log::warning('Failed to send import success email', [
                            'book' => $this->bookId, 'error' => $mailErr->getMessage(),
                        ]);
                    }
                }
            }

            Log::info('ProcessDocumentImportJob completed', ['book' => $this->bookId]);

        } catch (\Throwable $e) {
            // $tries > 1, so this catch runs on EVERY failed attempt, not just the
            // last. Only the final attempt is terminal — earlier ones will retry.
            // A PermanentImportException is terminal on attempt 1: it cannot succeed on a
            // retry, and retrying it costs the user another two uploads and ~a minute of
            // "retrying automatically..." before landing on the same failure.
            $isPermanent = $e instanceof PermanentImportException;
            $isFinalAttempt = $isPermanent || $this->attempts() >= $this->tries;

            Log::error('ProcessDocumentImportJob failed', [
                'book' => $this->bookId,
                'attempt' => $this->attempts(),
                'tries' => $this->tries,
                'final' => $isFinalAttempt,
                'error' => $e->getMessage(),
            ]);

            if ($isFinalAttempt) {
                // Terminal: let failed() own the single ImportFailedMail (below). We
                // do NOT email here — that would double up with failed() and, worse,
                // fire on every intermediate retry. Writing 'failed' now just makes
                // the terminal state visible to the poller immediately.
                $this->writeProgress($path, 'failed', 0, 'error', $e->getMessage());
            } else {
                // Retry pending — keep the frontend polling instead of flashing
                // failure. The fresh updated_at dodges the poller's 5-min staleness
                // timeout while the backoff delay elapses before the next attempt.
                $this->writeProgress($path, 'processing', 0, 'retrying', 'Import hit a snag — retrying automatically...');
            }

            if ($isPermanent) {
                // fail() marks the job failed now — it runs failed() (which owns the single
                // ImportFailedMail) and drops the job from the queue. Re-throwing instead
                // would just hand it back to the worker, which would release it for attempt
                // 2 of 3: exactly the retry we determined is pointless.
                $this->fail($e);

                return;
            }

            throw $e;
        }
    }

    /**
     * Called by Laravel when the job fails (including timeout via SIGALRM).
     * Ensures progress.json reflects the failure even when handle()'s catch block doesn't execute.
     */
    public function failed(\Throwable $exception): void
    {
        $path = resource_path("markdown/{$this->bookId}");
        $this->writeProgress($path, 'failed', 0, 'error', $exception->getMessage());

        // Batch bookkeeping (import-queue widget, batch email). Best-effort.
        try {
            app(\App\Services\DocumentImport\ImportBatches::class)
                ->onJobTerminal($this->bookId, false, $exception->getMessage());
        } catch (\Throwable $batchErr) {
            Log::warning('Import batch terminal hook failed (failed handler)', [
                'book' => $this->bookId, 'error' => $batchErr->getMessage(),
            ]);
        }

        // Default OFF: a failed import costs the user nothing (hyperlit eats the
        // Mistral cost). Flip BILLING_CHARGE_OCR_ON_FAILED_IMPORT to bill the OCR
        // that DID run before the crash — billOcrForBook no-ops when OCR never
        // happened (no ocr_response.json) and is marker-idempotent, so it can
        // never charge for work that wasn't done. The failure email tells the
        // user which way it went.
        $ocrCharge = 0.0;
        if (config('services.billing.charge_ocr_on_failed_import', false)) {
            try {
                $ocrCharge = $this->billOcrAsWorker($path, app(BillingService::class));
            } catch (\Throwable $billErr) {
                Log::error('Failed-import OCR billing failed', [
                    'book' => $this->bookId, 'error' => $billErr->getMessage(),
                ]);
            }
        }

        if ($this->shouldSendEmail($path) && $this->userId) {
            $user = User::on('pgsql_admin')->find($this->userId);
            if ($user?->email) {
                try {
                    Mail::send(new ImportFailedMail(
                        $user->email,
                        $this->formData['title'] ?? $this->bookId,
                        $this->bookId,
                        $exception->getMessage(),
                        $ocrCharge,
                    ));
                    Log::info('Import failure email sent (failed handler)', ['book' => $this->bookId, 'to' => $user->email]);
                } catch (\Throwable $mailErr) {
                    Log::warning('Failed to send import failure email (failed handler)', [
                        'book' => $this->bookId, 'error' => $mailErr->getMessage(),
                    ]);
                }
            }
        }
    }

    private function shouldSendEmail(string $path): bool
    {
        return File::exists("{$path}/notify_email.json");
    }

    private function writeProgress(string $path, string $status, int $percent, string $stage, string $detail, array $extra = []): void
    {
        $data = array_merge([
            'status' => $status,
            'percent' => $percent,
            'stage' => $stage,
            'detail' => $detail,
            'updated_at' => now()->toIso8601String(),
        ], $extra);

        File::put("{$path}/progress.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * All save methods use pgsql_admin to bypass RLS.
     * Queue workers don't run HTTP middleware so RLS session vars are unset.
     */
    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_admin');
    }

    /**
     * Bulk-insert rows using PostgreSQL COPY protocol.
     * 10-50x faster than parameterized INSERT for large datasets.
     */
    private function bulkCopy(string $table, array $columns, array $rows): void
    {
        if (empty($rows)) {
            return;
        }

        $pdo = $this->db()->getPdo();
        $fields = implode(', ', array_map(fn ($c) => '"'.$c.'"', $columns));

        // Process in batches of 10000 to limit memory for the formatted lines array
        foreach (array_chunk($rows, 10000) as $batch) {
            $lines = [];
            foreach ($batch as $row) {
                $values = [];
                foreach ($columns as $col) {
                    $val = $row[$col] ?? null;
                    if ($val === null) {
                        $values[] = '\\N';
                    } elseif (is_bool($val)) {
                        $values[] = $val ? 't' : 'f';
                    } else {
                        $val = (string) $val;
                        // Strip null bytes/sequences before COPY escaping
                        $val = str_replace("\x00", '', $val);
                        $val = str_replace('\\u0000', '', $val);
                        // COPY text format escaping
                        $val = str_replace('\\', '\\\\', $val);
                        $val = str_replace("\t", '\\t', $val);
                        $val = str_replace("\n", '\\n', $val);
                        $val = str_replace("\r", '\\r', $val);
                        $values[] = $val;
                    }
                }
                $lines[] = implode("\t", $values);
            }
            $pdo->pgsqlCopyFromArray($table, $lines, "\t", '\\N', $fields);
        }
    }

    private function saveNodesToDatabase(string $path, string $bookId, FileHelpers $helpers): void
    {
        $nodesPath = "{$path}/nodes.jsonl";

        if (! File::exists($nodesPath)) {
            Log::warning('nodes.jsonl not found for database save', ['book' => $bookId]);

            return;
        }

        // Count lines for progress reporting without loading file into memory
        $totalNodes = 0;
        $countHandle = fopen($nodesPath, 'r');
        while (fgets($countHandle) !== false) {
            $totalNodes++;
        }
        fclose($countHandle);

        // The book may have been deleted while the conversion ran (conversion
        // takes minutes; deleting takes a second). Deletion removes the nodes
        // that exist at that instant, so writing now would strand this content
        // in a book that no longer logically exists — exactly how 15,391 nodes
        // ended up invisible in production. Counting first means the failure
        // can say how much content was about to be written.
        \App\Services\Books\DeletedBookGuard::assertWritable($bookId, $this->db(), [
            'nodes_pending' => $totalNodes,
            'source_path' => $nodesPath,
        ]);

        // Disable versioning trigger during bulk import — this is fresh data, no history needed
        $this->db()->statement('ALTER TABLE nodes DISABLE TRIGGER USER');

        // Prepare renumbered nodes.json output (streamed)
        $jsonOutPath = "{$path}/nodes.json";
        $jsonOut = fopen($jsonOutPath, 'w');
        fwrite($jsonOut, '[');
        $firstJsonNode = true;

        try {
            // Only delete if this book already has nodes (re-import). Skip for fresh imports.
            if ($this->db()->table('nodes')->where('book', $bookId)->exists()) {
                $this->writeProgress(resource_path("markdown/{$bookId}"), 'processing', 88, 'db_write', 'Deleting old nodes');
                $this->db()->table('nodes')->where('book', $bookId)->delete();
                $this->db()->table('nodes')->where('book', 'LIKE', "{$bookId}/%")->delete();
            }

            $this->writeProgress(resource_path("markdown/{$bookId}"), 'processing', 89, 'db_write', "Inserting {$totalNodes} nodes");

            $columns = ['book', 'startLine', 'chunk_id', 'node_id', 'content', 'footnotes', 'plainText', 'type', 'created_at', 'updated_at'];
            $now = (string) now();
            $nodesPerChunk = 100;
            $batch = [];
            $index = 0;

            // Stream-read JSONL: one JSON object per line, constant memory
            $handle = fopen($nodesPath, 'r');
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                $chunk = json_decode($line, true);
                if ($chunk === null) {
                    continue;
                }

                $newStartLine = ($index + 1) * 100;
                $chunkIndex = floor($index / $nodesPerChunk);
                $newChunkId = $chunkIndex * 100;
                $nodeId = $helpers->generateNodeId($bookId);
                $content = $helpers->ensureNodeIdInContent($chunk['content'], $newStartLine, $nodeId);

                $chunk['startLine'] = $newStartLine;
                $chunk['chunk_id'] = $newChunkId;
                $chunk['node_id'] = $nodeId;
                $chunk['content'] = $content;

                $batch[] = [
                    'book' => $bookId,
                    'startLine' => $newStartLine,
                    'chunk_id' => $newChunkId,
                    'node_id' => $nodeId,
                    'content' => $content,
                    'footnotes' => json_encode($chunk['footnotes'] ?? []),
                    // Derive when the converter omits/empties the key — '' here used to
                    // ship permanently-unsearchable nodes (FTS/embeddings read plainText
                    // only, and the nightly backfill's predecessor skipped '' rows).
                    'plainText' => \App\Services\E2ee\EncryptedBookGuard::plainTextFor($bookId, $content, $chunk['plainText'] ?? null),
                    'type' => $chunk['type'] ?? 'p',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                // Stream renumbered node to nodes.json
                if (! $firstJsonNode) {
                    fwrite($jsonOut, ',');
                }
                fwrite($jsonOut, json_encode($chunk, JSON_UNESCAPED_SLASHES));
                $firstJsonNode = false;

                // Flush batch every 5000 rows to limit memory
                if (count($batch) >= 5000) {
                    $this->bulkCopy('nodes', $columns, $batch);
                    $this->writeProgress(resource_path("markdown/{$bookId}"), 'processing', 89, 'db_write', 'Inserted '.($index + 1)." / {$totalNodes} nodes");
                    $batch = [];
                }

                $index++;
            }
            fclose($handle);

            // Flush remaining
            if (! empty($batch)) {
                $this->bulkCopy('nodes', $columns, $batch);
            }
            unset($batch);

            fwrite($jsonOut, ']');
            fclose($jsonOut);
            $jsonOut = null;
        } finally {
            if (isset($jsonOut) && $jsonOut) {
                fclose($jsonOut);
            }
            $this->db()->statement('ALTER TABLE nodes ENABLE TRIGGER USER');
        }

        \App\Jobs\QueueBookEmbeddings::dispatch($bookId);
    }

    private function saveFootnotesToDatabase(string $path, string $bookId): void
    {
        $footnotesJsonlPath = "{$path}/footnotes.jsonl";
        if (! File::exists($footnotesJsonlPath)) {
            return;
        }

        // Count lines for progress without loading entire file
        $totalFootnotes = 0;
        $countHandle = fopen($footnotesJsonlPath, 'r');
        while (fgets($countHandle) !== false) {
            $totalFootnotes++;
        }
        fclose($countHandle);

        if ($totalFootnotes === 0) {
            return;
        }

        $library = $this->db()->table('library')->where('book', $bookId)->first();
        if (! $library) {
            Log::warning('Cannot save footnotes: parent library not found', ['book' => $bookId]);

            return;
        }

        $now = now();
        $this->writeProgress($path, 'processing', 91, 'db_footnotes', "Preparing {$totalFootnotes} footnotes");

        // Stream enriched footnotes.json output
        $enrichedJsonPath = "{$path}/footnotes.json";
        $enrichedFile = fopen($enrichedJsonPath, 'w');
        fwrite($enrichedFile, '[');
        $firstEnriched = true;

        $this->db()->statement('ALTER TABLE nodes DISABLE TRIGGER USER');
        try {
            // Always clear the prior footnote set before inserting: a retry after a
            // partial failure (or a re-import) would otherwise collide on library_pkey.
            // The pattern must be the broad "{$bookId}/%" — footnote sub-book ids look
            // like "seq1_Fn…", so the old "{$bookId}/Fn%" matched nothing and a retry
            // died on duplicate key. Sub-books named by hyperlights.sub_book_id are
            // user annotation documents — they survive (same keep-list as
            // BookContentClearer / ContentFetchService).
            $keepSubBooks = $this->db()->table('hyperlights')
                ->whereNotNull('sub_book_id')
                ->where('sub_book_id', 'LIKE', "{$bookId}/%")
                ->distinct()
                ->pluck('sub_book_id')
                ->all();
            $this->writeProgress($path, 'processing', 92, 'db_footnotes', 'Clearing old footnotes');
            $this->db()->table('footnotes')->where('book', $bookId)->delete();
            $this->db()->table('library')->where('book', 'LIKE', "{$bookId}/%")->where('type', 'sub_book')
                ->whereNotIn('book', $keepSubBooks)->delete();
            $this->db()->table('nodes')->where('book', 'LIKE', "{$bookId}/%")
                ->whereNotIn('book', $keepSubBooks)->delete();

            $this->writeProgress($path, 'processing', 93, 'db_footnotes', "Inserting {$totalFootnotes} footnotes");

            $chunkSize = 500;
            $footnoteInserts = [];
            $libraryInserts = [];
            $nodeInserts = [];
            $processed = 0;

            // Stream-read JSONL: one JSON object per line, constant memory
            $handle = fopen($footnotesJsonlPath, 'r');
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                $footnote = json_decode($line, true);
                if ($footnote === null) {
                    continue;
                }

                $footnoteId = $footnote['footnoteId'] ?? null;
                $content = $footnote['content'] ?? '';
                if (! $footnoteId) {
                    continue;
                }

                $subBookId = SubBookIdHelper::build($bookId, $footnoteId);
                // One node per block of the footnote — a paragraph, a quotation, a list — the
                // shape a footnote written in the editor has (FootnoteBlocks).
                $blockNodes = \App\Services\DocumentImport\FootnoteBlocks::nodes($content);
                $previewNodes = \App\Services\DocumentImport\FootnoteBlocks::previewNodes($subBookId, $blockNodes);

                $footnoteInserts[] = [
                    'book' => $bookId,
                    'footnoteId' => $footnoteId,
                    'content' => $content,
                    'sub_book_id' => $subBookId,
                    'preview_nodes' => json_encode($previewNodes),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $libraryInserts[] = [
                    'book' => $subBookId,
                    'creator' => $library->creator,
                    'creator_token' => $library->creator_token,
                    'visibility' => $library->visibility,
                    'listed' => false,
                    'title' => "Annotation: {$footnoteId}",
                    'type' => 'sub_book',
                    'has_nodes' => true,
                    'raw_json' => json_encode([]),
                    'timestamp' => round(microtime(true) * 1000),
                    'updated_at' => $now,
                    'created_at' => $now,
                ];

                foreach ($blockNodes as $blockNode) {
                    $nodeInserts[] = [
                        'book' => $subBookId,
                        'node_id' => $blockNode['node_id'],
                        'chunk_id' => 0,
                        'startLine' => $blockNode['startLine'],
                        'content' => $blockNode['content'],
                        'plainText' => $blockNode['plainText'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                // Stream enriched entry to footnotes.json
                $enrichedEntry = json_encode([
                    'footnoteId' => $footnoteId,
                    'content' => $content,
                    'preview_nodes' => $previewNodes,
                ], JSON_UNESCAPED_SLASHES);
                if (! $firstEnriched) {
                    fwrite($enrichedFile, ',');
                }
                fwrite($enrichedFile, $enrichedEntry);
                $firstEnriched = false;

                $processed++;

                // Flush batch every $chunkSize rows
                if (count($footnoteInserts) >= $chunkSize) {
                    $this->db()->table('footnotes')->insert($footnoteInserts);
                    $this->db()->table('library')->insert($libraryInserts);
                    $this->db()->table('nodes')->insert($nodeInserts);
                    $footnoteInserts = [];
                    $libraryInserts = [];
                    $nodeInserts = [];
                    $this->writeProgress($path, 'processing', 93, 'db_footnotes', "Inserted {$processed} / {$totalFootnotes} footnotes");
                }
            }
            fclose($handle);

            // Flush remaining
            if (! empty($footnoteInserts)) {
                $this->db()->table('footnotes')->insert($footnoteInserts);
                $this->db()->table('library')->insert($libraryInserts);
                $this->db()->table('nodes')->insert($nodeInserts);
            }

            fwrite($enrichedFile, ']');
            fclose($enrichedFile);
            $enrichedFile = null;
        } finally {
            if (isset($enrichedFile) && $enrichedFile) {
                fclose($enrichedFile);
            }
            $this->db()->statement('ALTER TABLE nodes ENABLE TRIGGER USER');
        }

        $this->writeProgress($path, 'processing', 94, 'db_footnotes', "Saved {$totalFootnotes} footnotes");
    }

    private function saveReferencesToDatabase(string $path, string $bookId): void
    {
        $referencesPath = "{$path}/references.json";
        if (! File::exists($referencesPath)) {
            return;
        }

        $referencesData = json_decode(File::get($referencesPath), true);
        if (empty($referencesData)) {
            return;
        }

        $this->db()->table('bibliography')->where('book', $bookId)->delete();

        $now = now();
        $insertData = [];
        foreach ($referencesData as $ref) {
            $referenceId = $ref['referenceId'] ?? null;
            if (! $referenceId) {
                continue;
            }

            $insertData[] = [
                'book' => $bookId,
                'referenceId' => $referenceId,
                'source_id' => $ref['source_id'] ?? null,
                'content' => $ref['content'] ?? '',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $deduped = [];
        foreach ($insertData as $row) {
            $deduped[$row['referenceId']] = $row;
        }
        $insertData = array_values($deduped);

        foreach (array_chunk($insertData, 500) as $batch) {
            $this->db()->table('bibliography')->insert($batch);
        }
    }

    /**
     * Bill the PDF's OCR from QUEUE-WORKER context. Returns dollars charged.
     *
     * The user MUST be read on pgsql_admin and BOTH RLS session vars set before
     * charging: this job runs in a worker with no HTTP session, so a default-
     * connection User::find matches ZERO rows under users_select_policy (it
     * requires app.current_user AND app.current_token) — billing then silently
     * never happens. That was live until 2026-07: every async PDF import went
     * unbilled. Same pattern as GenerateBookAudioJob::chargeFor and
     * HarvestRunner::chargeWorkOcr.
     *
     * BillingService::billOcrForBook owns the idempotency marker
     * (ocr_charged.json), the client-side/native free-path skip, and the
     * per-served-model pricing — a job retry or reconvert-from-cache never
     * double-charges. ImportController::reconvert() clears the marker only when
     * a NEW source file will be OCR'd fresh (fair to re-bill).
     */
    private function billOcrAsWorker(string $path, BillingService $billing): float
    {
        if ($this->extension !== 'pdf' || ! $this->userId) {
            return 0.0;
        }

        $user = User::on('pgsql_admin')->find($this->userId);
        if (! $user) {
            return 0.0;
        }

        // RESTORE (not clear) the previous vars afterwards: unlike the audio/
        // harvest jobs this one also runs SYNCHRONOUSLY inside an HTTP request
        // (QUEUE_CONNECTION=sync, tests) — blanking the vars there would strip
        // the request's own RLS context for everything after the billing step.
        $prev = DB::selectOne(
            "SELECT current_setting('app.current_user', true) AS u, current_setting('app.current_token', true) AS t"
        );
        DB::statement("SELECT set_config('app.current_user', ?, false)", [$user->name]);
        DB::statement("SELECT set_config('app.current_token', ?, false)", [(string) $user->user_token]);
        try {
            return $billing->billOcrForBook($user, $this->bookId, $path);
        } finally {
            DB::statement("SELECT set_config('app.current_user', ?, false)", [$prev->u ?? '']);
            DB::statement("SELECT set_config('app.current_token', ?, false)", [$prev->t ?? '']);
        }
    }

    private function updateLibraryMetadata(string $path, MetadataExtractor $extractor): void
    {
        // pgsql_admin throughout: a queue worker carries no RLS session vars,
        // and library_select_policy hides a PRIVATE row from a var-less
        // default connection — every import is born private, so this method
        // returned at the null check below and never filled a single field
        // (a re-imported vault note kept its filename as the title).
        $library = PgLibrary::on('pgsql_admin')->where('book', $this->bookId)->first();
        if (! $library) {
            return;
        }

        $isEmpty = fn ($val) => ! $val || $val === 'Untitled' || trim($val) === '';

        // If all fields already populated, skip
        if (! $isEmpty($library->title) && ! $isEmpty($library->author) && ! $isEmpty($library->year)) {
            return;
        }

        $inputPath = "{$path}/original.{$this->extension}";
        if (! File::exists($inputPath) && $this->extension === 'md' && File::exists("{$path}/main-text.md")) {
            $inputPath = "{$path}/main-text.md";
        }

        $meta = $extractor->extract($inputPath, $this->extension);

        // Fallback: first heading from nodes.jsonl as title
        if ($isEmpty($meta['title'])) {
            $meta['title'] = $extractor->extractFirstHeading($path) ?? '';
        }

        $updates = [];
        if ($isEmpty($library->title) && $meta['title']) {
            $updates['title'] = $meta['title'];
        }
        if ($isEmpty($library->author) && $meta['author']) {
            $updates['author'] = $meta['author'];
        }
        if ($isEmpty($library->year) && $meta['year']) {
            $updates['year'] = $meta['year'];
        }
        if (empty($library->publisher) && ! empty($meta['publisher'])) {
            $updates['publisher'] = $meta['publisher'];
        }

        if (! empty($updates)) {
            PgLibrary::on('pgsql_admin')->where('book', $this->bookId)->update($updates);
            Log::info('Library metadata updated from file extraction', [
                'book' => $this->bookId,
                'fields' => array_keys($updates),
            ]);

            // The extracted title/author are card-relevant: refresh (or mint —
            // updateBookOnUserPage upserts) the user-page card so the feed
            // doesn't show "Untitled" until the next freshness-guard regen.
            // Queue-worker context: syncHomepage's updateBookOnUserPage writes
            // via pgsql_admin, so RLS is not in play here.
            $refreshed = PgLibrary::on('pgsql_admin')->where('book', $this->bookId)->first();
            if ($refreshed && $refreshed->creator) {
                app(\App\Services\LibraryService::class)->syncHomepage($refreshed->creator, $refreshed);
            }
        }
    }
}
