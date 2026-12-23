<?php

namespace App\Http\Controllers;

use App\Mail\ConversionFeedbackMail;
use App\Mail\ImportFailureReportMail;
use App\Mail\IntegrityReportMail;
use App\Mail\PasteGlitchReportMail;
use App\Models\PgNode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class IntegrityReportController extends Controller
{
    public function report(Request $request)
    {
        $data = $request->validate([
            'bookId' => 'required|string|max:500|regex:/^[A-Za-z0-9_\/-]+$/',
            'mismatches' => 'nullable|array|max:50',
            'mismatches.*.nodeId' => 'nullable|string|max:500',
            'mismatches.*.startLine' => 'nullable|string|max:50',
            'mismatches.*.domText' => 'nullable|string|max:20000',
            'mismatches.*.idbText' => 'nullable|string|max:20000',
            'mismatches.*.diff' => 'nullable|array',
            'mismatches.*.diff.diffIndex' => 'nullable|integer',
            'mismatches.*.diff.snippetA' => 'nullable|string|max:2000',
            'mismatches.*.diff.snippetB' => 'nullable|string|max:2000',
            'mismatches.*.diff.aLen' => 'nullable|integer',
            'mismatches.*.diff.bLen' => 'nullable|integer',
            'missingFromIDB' => 'nullable|array|max:50',
            'missingFromIDB.*.nodeId' => 'nullable|string|max:500',
            'missingFromIDB.*.startLine' => 'nullable|string|max:50',
            'missingFromIDB.*.tag' => 'nullable|string|max:20',
            'missingFromIDB.*.domText' => 'nullable|string|max:20000',
            'duplicateIds' => 'nullable|array|max:50',
            'duplicateIds.*.id' => 'nullable|string|max:50',
            'duplicateIds.*.count' => 'nullable|integer|min:2',
            'duplicateIds.*.elements' => 'nullable|array|max:20',
            'duplicateIds.*.elements.*.tag' => 'nullable|string|max:20',
            'duplicateIds.*.elements.*.dataNodeId' => 'nullable|string|max:500',
            'duplicateIds.*.elements.*.outerHTML' => 'nullable|string|max:2000',
            'suspiciousWipe' => 'nullable|boolean',
            'orphanedNodes' => 'nullable|array|max:50',
            'orphanedNodes.*.tag' => 'nullable|string|max:20',
            'orphanedNodes.*.textSnippet' => 'nullable|string|max:500',
            'orphanedNodes.*.assignedId' => 'nullable|string|max:50',
            'orphanedNodes.*.healFailed' => 'nullable|boolean',
            'orphanedNodes.*.error' => 'nullable|string|max:500',
            // Node ORDER, not node content: ids that no longer sort the way the DOM
            // reads. validate() drops unlisted keys, so without these rules the
            // category would be silently stripped out of the report email.
            'outOfOrderNodes' => 'nullable|array|max:50',
            'outOfOrderNodes.*.id' => 'nullable|string|max:50',
            'outOfOrderNodes.*.previousId' => 'nullable|string|max:50',
            'outOfOrderNodes.*.tag' => 'nullable|string|max:20',
            'outOfOrderNodes.*.nodeId' => 'nullable|string|max:500',
            'outOfOrderNodes.*.textSnippet' => 'nullable|string|max:500',
            'recentLogs' => 'nullable|array|max:50',
            'recentLogs.*.level' => 'nullable|string|max:10',
            'recentLogs.*.ts' => 'nullable|numeric',
            'recentLogs.*.msg' => 'nullable|string|max:2000',
            'trigger' => 'nullable|string|max:50',
            'url' => 'nullable|string|max:2000',
            'userAgent' => 'nullable|string|max:1000',
            'timestamp' => 'nullable|string|max:100',
            'context' => 'nullable|array',
            'context.totalDomNodes' => 'nullable|integer',
            'context.totalIdbNodes' => 'nullable|integer',
            'context.sessionAgeSec' => 'nullable|integer',
            'context.idbBroken' => 'nullable|boolean',
            'selfHealed' => 'nullable|boolean',
            'selfHealedNodeIds' => 'nullable|array|max:100',
            'selfHealedNodeIds.*' => 'string|max:50',
            'comment' => 'nullable|string|max:2000',
            // Persistent server-error reports (trigger = 'sync-server-error') carry the
            // failing HTTP status + message instead of DOM/IDB mismatch data.
            'serverError' => 'nullable|array',
            'serverError.status' => 'nullable|integer',
            'serverError.message' => 'nullable|string|max:2000',
        ]);

        \App\Services\Security\SecurityEvent::record(\App\Services\Security\SecurityEvent::INTEGRITY_REPORT, [
            'trigger' => $data['trigger'] ?? null,
            'mismatches' => count($data['mismatches'] ?? []),
        ], $data['bookId']);

        $user = Auth::user();
        $data['userId'] = $user?->id;
        $data['userName'] = $user?->name ?? 'anonymous';

        // Server-side context
        $data['pgNodeCount'] = PgNode::where('book', $data['bookId'])->count();
        $data['laravelLogs'] = $this->grepLaravelLog($data['bookId'], 20);

        Log::warning('Integrity mismatch report', $data);

        try {
            Mail::send(new IntegrityReportMail($data));
        } catch (\Exception $e) {
            Log::error('Failed to send integrity report email', [
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'status' => 'received',
        ]);
    }

    public function pasteGlitchReport(Request $request)
    {
        $data = $request->validate([
            'bookId' => 'required|string|max:500|regex:/^[A-Za-z0-9_\/-]+$/',
            'conversionSummary' => 'nullable|array',
            'comment' => 'nullable|string|max:2000',
            'recentLogs' => 'nullable|array|max:50',
            'recentLogs.*.level' => 'nullable|string|max:10',
            'recentLogs.*.ts' => 'nullable|numeric',
            'recentLogs.*.msg' => 'nullable|string|max:2000',
            'pasteLogs' => 'nullable|array|max:2000',
            'pasteLogs.*.level' => 'nullable|string|max:10',
            'pasteLogs.*.ts' => 'nullable|numeric',
            'pasteLogs.*.msg' => 'nullable|string|max:2000',
            'pastedContent' => 'nullable|string|max:2000000',
            'url' => 'nullable|string|max:2000',
            'userAgent' => 'nullable|string|max:1000',
            'timestamp' => 'nullable|string|max:100',
        ]);

        $user = Auth::user();
        $data['userId'] = $user?->id;
        $data['userName'] = $user?->name ?? 'anonymous';

        Log::warning('Paste conversion glitch report', array_diff_key($data, ['pastedContent' => 1]));

        // Land the report on /maintainer/conversion, not just in an inbox:
        // raise a flag, and persist the PASTED HTML as the case's ground truth
        // (the paste lane's fetched_page.html equivalent — it becomes a
        // tests/paste/fixtures/clipboard/ fixture in the dev loop). The file
        // write is OWNER-ONLY: the reporter must be the book's creator, so a
        // third party can never plant content in someone else's artifact dir.
        // Best-effort like everything else here — a report must never 500.
        try {
            \App\Models\ConversionFlag::raise(
                $data['bookId'],
                \App\Models\ConversionFlag::SOURCE_USER_REPORT,
                ($data['comment'] ?? null) ?: 'paste conversion glitch',
                [
                    'lane' => 'paste',
                    'issueTypes' => [],
                    'userName' => $data['userName'],
                    'summary' => $data['conversionSummary'] ?? null,
                ],
            );

            if (! empty($data['pastedContent'])) {
                $row = \Illuminate\Support\Facades\DB::connection('pgsql_admin')
                    ->table('library')->where('book', $data['bookId'])->first(['creator', 'creator_token']);
                $creatorInfo = app(DbLibraryController::class)->getCreatorInfo($request);
                $isOwner = $row && (
                    ($creatorInfo['creator'] && $row->creator === $creatorInfo['creator'])
                    || ($creatorInfo['creator_token'] && $row->creator_token === $creatorInfo['creator_token'])
                );
                if ($isOwner) {
                    $dir = resource_path("markdown/{$data['bookId']}");
                    \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
                    \Illuminate\Support\Facades\File::put("{$dir}/pasted_page.html", $data['pastedContent']);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Paste glitch flag/artifact failed (continuing)', [
                'bookId' => $data['bookId'],
                'error' => $e->getMessage(),
            ]);
        }

        try {
            Mail::send(new PasteGlitchReportMail($data));
        } catch (\Exception $e) {
            Log::error('Failed to send paste glitch report email', [
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(['status' => 'received']);
    }

    public function claimPremium(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'Not authenticated'], 401);
        }

        $user->status = 'premium';
        $user->save();
        Log::info('Premium claimed via integrity report', ['userId' => $user->id]);

        return response()->json([
            'status' => 'granted',
            'premium_granted' => true,
        ]);
    }

    public function conversionFeedback(Request $request)
    {
        $data = $request->validate([
            'bookId' => 'required|string|max:500|regex:/^[A-Za-z0-9_\/-]+$/',
            'rating' => 'required|string|in:good,bad',
            'conversionStats' => 'nullable|array',
            'footnoteAudit' => 'nullable|array',
            'comment' => 'nullable|string|max:2000',
            'issueTypes' => 'nullable|array|max:8',
            'issueTypes.*' => 'string|in:citations_not_matched,citations_wrongly_matched,footnotes_not_matched,footnotes_wrongly_matched,headings_wrong',
            'recentLogs' => 'nullable|array|max:50',
            'recentLogs.*.level' => 'nullable|string|max:10',
            'recentLogs.*.ts' => 'nullable|numeric',
            'recentLogs.*.msg' => 'nullable|string|max:2000',
            'userAgent' => 'nullable|string|max:1000',
            'timestamp' => 'nullable|string|max:100',
        ]);

        $user = Auth::user();
        $data['userId'] = $user?->id;
        $data['userName'] = $user?->name ?? 'anonymous';
        $data['artifactPath'] = resource_path("markdown/{$data['bookId']}");
        $data['laravelLogs'] = null;
        $data['assessment'] = null;

        // Best-effort enrichment + regression-consent write. NONE of this may fail
        // the request: a user's bug report must never itself 500 (a missing log
        // file, an unreadable assessment.json, or an unwritable markdown dir on
        // prod would otherwise throw). Log and continue — the email still goes out.
        try {
            $data['laravelLogs'] = $this->grepLaravelLog($data['bookId'], 20);

            // Surface the pipeline's decision-trace (assessment.json) inline in the email so
            // the reviewer (and, later, the LLM triage) can see WHAT was decided, in which
            // MODULE, and why — without opening the attachment.
            $assessmentPath = "{$data['artifactPath']}/assessment.json";
            if (file_exists($assessmentPath)) {
                $data['assessment'] = json_decode(file_get_contents($assessmentPath), true)['records'] ?? null;
            }

            // Mark this book as user-consented for regression test usage (dev only —
            // the markdown/ corpus dir doesn't exist on prod, so this is skipped there).
            $bookDir = $data['artifactPath'];
            if (is_dir($bookDir)) {
                $consent = [
                    'rating' => $data['rating'],
                    'issueTypes' => $data['issueTypes'] ?? [],
                    'comment' => $data['comment'] ?? null,
                    'userId' => $data['userId'],
                    'userName' => $data['userName'],
                    'timestamp' => $data['timestamp'] ?? now()->toISOString(),
                ];
                file_put_contents("{$bookDir}/feedback_consented.json", json_encode($consent, JSON_PRETTY_PRINT));
            }
        } catch (\Throwable $e) {
            Log::warning('Conversion feedback enrichment failed (continuing)', [
                'bookId' => $data['bookId'],
                'error' => $e->getMessage(),
            ]);
        }

        // A BAD rating lands on the reconvert queue (conversion_flags →
        // `library:reconvert-queue`), not just in an email. Best-effort like
        // the enrichment above: a report must never 500.
        if ($data['rating'] === 'bad') {
            try {
                \App\Models\ConversionFlag::raise(
                    $data['bookId'],
                    \App\Models\ConversionFlag::SOURCE_USER_REPORT,
                    $data['comment'] ?? null,
                    [
                        'issueTypes' => $data['issueTypes'] ?? [],
                        'userName' => $data['userName'],
                    ],
                );
            } catch (\Throwable $e) {
                Log::warning('Conversion flag upsert failed (continuing)', [
                    'bookId' => $data['bookId'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Conversion feedback received', [
            'bookId' => $data['bookId'],
            'rating' => $data['rating'],
        ]);

        try {
            Mail::send(new ConversionFeedbackMail($data));
        } catch (\Exception $e) {
            Log::error('Failed to send conversion feedback email', [
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(['status' => 'received']);
    }

    public function importFailureReport(Request $request)
    {
        $data = $request->validate([
            'bookId' => 'nullable|string|max:500|regex:/^[A-Za-z0-9_\/-]+$/',
            'errorMessage' => 'nullable|string|max:5000',
            'status' => 'nullable|string|max:50',
            'source' => 'nullable|string|in:pre_conversion,poll_failure',
            'comment' => 'nullable|string|max:2000',
            'recentLogs' => 'nullable|array|max:50',
            'recentLogs.*.level' => 'nullable|string|max:10',
            'recentLogs.*.ts' => 'nullable|numeric',
            'recentLogs.*.msg' => 'nullable|string|max:2000',
            'userAgent' => 'nullable|string|max:1000',
            'timestamp' => 'nullable|string|max:100',
            'original' => 'nullable|file|max:25600',
        ]);

        $user = Auth::user();
        $data['userId'] = $user?->id;
        $data['userName'] = $user?->name ?? 'anonymous';

        $data['serverOriginalPath'] = null;
        if (! empty($data['bookId'])) {
            $data['laravelLogs'] = $this->grepLaravelLog($data['bookId'], 30);
            $bookDir = resource_path("markdown/{$data['bookId']}");
            if (is_dir($bookDir)) {
                foreach (glob("{$bookDir}/original.*") ?: [] as $candidate) {
                    $data['serverOriginalPath'] = $candidate;
                    break;
                }
            }
        }

        if ($request->hasFile('original')) {
            // A failed store must not 500 the report — the error details are the value,
            // the file is a bonus. Send the report without the attachment instead.
            try {
                $f = $request->file('original');
                $uploadDir = storage_path('app/import-failure-uploads');
                if (! is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0750, true);
                }
                $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $f->getClientOriginalName() ?: 'upload');
                $storedName = Str::uuid().'-'.$safeName;
                $f->move($uploadDir, $storedName);
                $data['storedUploadPath'] = "{$uploadDir}/{$storedName}";
                $data['uploadedFilename'] = $f->getClientOriginalName() ?: $storedName;
                $data['uploadedSize'] = filesize($data['storedUploadPath']) ?: null;
            } catch (\Throwable $e) {
                Log::error('Import failure report: could not store uploaded file', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::warning('Import failure report', array_diff_key($data, ['storedUploadPath' => 1]));

        // Send NOW, not via the queue. The mailable is ShouldQueue, so Mail::send() parks it
        // on `default` — whose only consumer is the serial IMPORT worker, i.e. usually the very
        // job this report is about. A stalled import therefore held its own bug report until
        // the worker's timeout killed it (9 minutes for wealth-of-networks, prod 2026-12-03).
        // The queue stays as the fallback: a transient mail-provider blip is still retried.
        try {
            Mail::sendNow(new ImportFailureReportMail($data));
        } catch (\Throwable $e) {
            Log::warning('Import-failure report email: immediate send failed, queueing a retry', [
                'error' => $e->getMessage(),
            ]);
            try {
                Mail::queue(new ImportFailureReportMail($data));
            } catch (\Throwable $e2) {
                Log::error('Failed to send import-failure report email', [
                    'error' => $e2->getMessage(),
                ]);
            }
        }

        return response()->json(['status' => 'received']);
    }

    private function grepLaravelLog(string $bookId, int $limit): array
    {
        try {
            // Daily rotation writes laravel-YYYY-MM-DD.log; the single channel writes laravel.log.
            $dated = glob(storage_path('logs/laravel-*.log')) ?: [];
            rsort($dated);
            $path = $dated[0] ?? storage_path('logs/laravel.log');

            if (! is_file($path) || ! is_readable($path)) {
                return [];
            }

            $escaped = escapeshellarg($bookId);
            $limit = max(1, (int) $limit);
            $lines = [];
            exec('grep ' . $escaped . ' ' . escapeshellarg($path) . " | tail -n {$limit}", $lines);

            return array_map(fn ($line) => mb_substr($line, 0, 500), $lines);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
