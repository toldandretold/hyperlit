<?php

namespace App\Http\Controllers\Maintainer\Concerns;

use App\Jobs\BuildLintCasesJob;
use App\Models\ConversionFlag;
use App\Services\Conversion\ConversionLint;
use App\Services\Conversion\ConversionLintReport;
use App\Services\Conversion\LintCasesArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The conversion-lint endpoints of an import console — "search this journal / shelf for problems"
 * and the before/after around a reconvert — written against an ImportConsoleScope so both
 * consoles serve them from one implementation.
 *
 * Used alongside BuildsImportLanes, which supplies `consoleScope()` and `scopeNotFound()`. The
 * first route parameter is the scope key (a journal slug or a shelf uuid).
 */
trait ServesConversionLint
{
    /** The reason on a flag opened by confirming a lint finding (and nothing else). */
    private const LINT_FLAG_REASON = 'Confirmed conversion-lint finding';

    /**
     * GET …/{key}/lint — "search this scope for problems".
     *
     * Every lane with content, ranked by the structural defects its stored nodes show
     * (ConversionLint), plus the before/after against the scope's snapshot when one was taken.
     * Separate from /articles on purpose: that payload is what the page needs to draw at all,
     * and this one can be slow the first time (a cold corpus is computed across several
     * requests — `pending` says how many lanes are still to do, and the page asks again).
     */
    public function lint(Request $request, string $key, ConversionLintReport $report)
    {
        $scope = $this->consoleScope($key);
        if (! $scope) {
            return $this->scopeNotFound();
        }

        $books = $scope->lintableBooks();
        $result = $report->forBooks($books);
        $compare = $result['pending'] === 0
            ? $report->compareWithSnapshot($scope->id, $books, $result)
            : null;

        $payload = [];
        foreach ($result['books'] as $book => $b) {
            $newKeys = array_flip($compare['new'][$book] ?? []);
            $findings = array_map(
                fn ($f) => $f + ['is_new' => isset($newKeys[$f['key']])],
                $b['findings'],
            );
            // New findings first: with the list capped, the ones a reconvert INTRODUCED are the
            // ones that must never be cut off.
            usort($findings, fn ($x, $y) => $y['is_new'] <=> $x['is_new']);
            $payload[$book] = [
                'score'          => $b['score'],
                'counts'         => $b['counts'],
                'findings'       => array_slice($findings, 0, ConversionLintReport::FINDINGS_CAP),
                'findings_total' => count($findings),
                'new'            => count($newKeys),
                'confirmed'      => count(array_filter($findings, fn ($f) => $f['confirmed'])),
                // Judged false alarms: out of every count above, kept so the verdict can be undone.
                'dismissed'      => array_slice($b['dismissed'], 0, ConversionLintReport::FINDINGS_CAP),
            ];
        }

        if ($compare) {
            // Per-book keys were only needed to mark the findings above.
            $compare['new_books'] = count($compare['new']);
            unset($compare['new']);
        }

        return response()->json([
            'pending' => $result['pending'],
            'total'   => count($books),
            'books'   => (object) $payload,
            'compare' => $compare,
            // Any verdict at all makes the cases download worth offering.
            'reviewed' => count($report->reviewRows(array_keys($books))),
        ]);
    }

    /**
     * POST …/{key}/lint/review — a human's verdict on one finding.
     *
     * `source` says the SOURCE is wrong here: the finding stays listed, marked as the source's,
     * and stops counting towards the lane's score.
     * `false_alarm` takes it out of the lane's count for good (keyed by detector + excerpt, so it
     * stays dismissed across reconverts). `real` confirms it AND writes it into the lane's
     * maintainer note — the note already opens a case and already rides the case bundle, so a
     * confirmed finding reaches whoever fixes the converter by the road that exists. A null
     * verdict withdraws either.
     */
    public function lintReview(Request $request, string $key, ConversionLintReport $report)
    {
        $scope = $this->consoleScope($key);
        if (! $scope) {
            return $this->scopeNotFound();
        }
        $data = $request->validate([
            'book'      => 'required|string|max:255',
            'detector'  => 'required|string|max:40|regex:/^[a-z_]+$/',
            'excerpt'   => 'required|string|max:400',
            'startLine' => 'nullable|string|max:40',
            'verdict'   => 'present|nullable|in:' . implode(',', ConversionLintReport::VERDICTS),
        ]);
        if (! array_key_exists($data['book'], $scope->lintableBooks())) {
            return response()->json(['message' => "That book is not a lane of this {$scope->noun()}."], 404);
        }

        $finding = ['detector' => $data['detector'], 'excerpt' => $data['excerpt'],
                    'startLine' => (string) ($data['startLine'] ?? '')];
        $report->review($data['book'], $finding, $data['verdict'], $request->user()?->name);
        $this->syncConfirmedFindingNote(
            $data['book'], $finding, $data['verdict'] === ConversionLintReport::VERDICT_REAL, $request->user()?->name);

        return response()->json(['ok' => true, 'key' => ConversionLint::key($finding)]);
    }

    /**
     * GET …/{key}/lint/cases — the cases worth taking to a dev machine (see LintCasesArchive for
     * which lanes, and why the archive is built in a queued job rather than here).
     *
     * One URL, polled: the first call starts the build and answers 202 with its progress, later
     * calls report on it, and the call after it finishes gets the file. A second press while a
     * build runs JOINS it rather than starting another. With the sync queue driver (tests) the
     * first call builds and answers with the file directly.
     *
     * `?sample=1` lets the lint pick the lanes; `&kinds=a,b&per=N` narrows a sample.
     */
    public function lintCases(Request $request, string $key, LintCasesArchive $archive)
    {
        $scope = $this->consoleScope($key);
        if (! $scope) {
            return $this->scopeNotFound();
        }

        $options = [
            'sample' => $request->boolean('sample'),
            'kinds'  => array_values(array_filter(array_map('trim', explode(',', (string) $request->query('kinds', ''))))),
            'per'    => $request->has('per') ? (int) $request->query('per') : null,
        ];
        $buildKey = $archive->key($scope, $options);
        if ($request->boolean('release')) {
            $archive->release($buildKey);   // the page saved it

            return response()->noContent();
        }

        $state = $archive->status($buildKey);
        if ($state['state'] === LintCasesArchive::NONE) {
            if ($refusal = $archive->refusal($scope, $options['sample'])) {
                return response()->json(['message' => $refusal[1]], $refusal[0]);
            }
            $archive->markBuilding($buildKey);
            BuildLintCasesJob::dispatch($scope, $options, $buildKey);
            $state = $archive->status($buildKey);   // the sync driver has already run it
        }

        if ($state['state'] === LintCasesArchive::READY) {
            // Kept until the page releases it or LintCasesArchive::KEEP_SECONDS pass: a transfer that
            // dies on the way is fetched again by the next press, not rebuilt.
            return response()->download($state['path'], $state['filename']);
        }
        if ($state['state'] === LintCasesArchive::FAILED) {
            $archive->forget($buildKey);   // the next press starts afresh

            return response()->json(['message' => $state['error'] ?? 'The build failed — see logs.'], 500);
        }

        return response()->json($state, 202);
    }

    /**
     * POST …/{key}/lint/snapshot — freeze "before".
     *
     * Refused while the scope is not in a state worth freezing: lanes still to lint (the
     * snapshot would be partial), or conversions still queued (a reconvert_all clears each book at
     * enqueue, so a mid-drain snapshot records gutted books as clean and every later comparison
     * reads as a regression).
     */
    public function lintSnapshot(Request $request, string $key, ConversionLintReport $report)
    {
        $scope = $this->consoleScope($key);
        if (! $scope) {
            return $this->scopeNotFound();
        }

        if (($queued = $scope->pendingConversionJobs()) > 0) {
            return response()->json([
                'message' => "{$queued} conversion(s) are still queued for this {$scope->noun()} — snapshot once they have run.",
            ], 409);
        }

        $books = $scope->lintableBooks();
        $result = $report->forBooks($books);
        if ($result['pending'] > 0) {
            return response()->json([
                'message' => "{$result['pending']} lane(s) are still being checked — try again in a moment.",
                'pending' => $result['pending'],
            ], 409);
        }

        return response()->json([
            'snapshot' => $report->saveSnapshot($scope->id, $books, $result, $request->user()?->name),
        ]);
    }

    /** DELETE …/{key}/lint/snapshot — stop comparing. */
    public function lintSnapshotDelete(Request $request, string $key, ConversionLintReport $report)
    {
        $scope = $this->consoleScope($key);
        if (! $scope) {
            return $this->scopeNotFound();
        }
        $report->deleteSnapshot($scope->id);

        return response()->json(['ok' => true]);
    }

    /**
     * Keep the lane's maintainer note in step with its confirmed findings: one line per finding,
     * tagged with the finding's key so the same line can be found and removed again. Opens a
     * `manual` flag when the lane has none (as MaintainerController::note does — a confirmed
     * problem with no case is a problem nobody will pick up), and closes that flag again if
     * un-confirming leaves it with nothing to say.
     */
    private function syncConfirmedFindingNote(string $book, array $finding, bool $confirmed, ?string $by): void
    {
        $key = ConversionLint::key($finding);
        $flags = ConversionFlag::where('book', $book)->where('status', 'open')->get();
        if ($flags->isEmpty()) {
            if (! $confirmed) {
                return;
            }
            $flags = collect([ConversionFlag::create([
                'book'    => $book,
                'source'  => ConversionFlag::SOURCE_MANUAL,
                'reason'  => self::LINT_FLAG_REASON,
                'status'  => 'open',
                'details' => [],
            ])]);
        }

        $where = $finding['startLine'] !== '' ? " (node {$finding['startLine']})" : '';
        $line = "✓ [{$key}]{$where} " . Str::limit(preg_replace('/\s+/u', ' ', $finding['excerpt']), 170);

        foreach ($flags as $flag) {
            $details = $flag->details ?? [];
            $lines = array_values(array_filter(
                preg_split('/\R/u', (string) ($details['maintainer_note'] ?? '')),
                fn ($l) => ! str_contains($l, "[{$key}]"),
            ));
            if ($confirmed) {
                $lines[] = $line;
            }
            $note = trim(implode("\n", $lines));

            if ($note === '') {
                if ($flag->reason === self::LINT_FLAG_REASON && $flag->source === ConversionFlag::SOURCE_MANUAL) {
                    $flag->delete();     // we opened it for this, and nothing is left of it
                    continue;
                }
                unset($details['maintainer_note'], $details['noted_by'], $details['noted_at']);
            } else {
                $details['maintainer_note'] = Str::limit($note, 3990, '');
                $details['noted_by'] = $by;
                $details['noted_at'] = now()->toIso8601String();
            }
            $flag->details = $details;
            $flag->save();
        }
    }
}
