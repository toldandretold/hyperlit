<?php

namespace App\Services\Conversion;

use App\Console\Commands\BookExport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Builds an import console's "cases" archive — the lanes worth taking to a dev machine, one
 * `book:export` bundle each, plus `lint-review.json` — and keeps the state of that build.
 *
 * NOT every lane with a confirmed problem: a converter fix is per KIND of defect, and a bundle is
 * the whole source plus its conversion, so a corpus's worth would be hundreds of megabytes of the
 * same bug. One example lane per confirmed kind — the lane with the most confirmed findings of
 * that kind — plus `lint-review.json`, which lists EVERY verdict (the confirmed ones the fix
 * should clear, and the false alarms, which are evidence for tightening a detector). With
 * `sample`, the lint picks the lanes itself. One outer tar of ordinary book:export bundles;
 * `book:import-cases --downloads` unpacks it.
 *
 * The archive used to be built INSIDE the download request. One export per lane takes ~10–30s,
 * so a sample of a large shelf runs for minutes, Cloudflare cut the request at 100 seconds, and
 * the button showed nothing at all while the server kept building — every press started another
 * full build beside the first (prod 2026-12-09: three at once). Same cure as BookExportBuild: the
 * request starts a queued build, reports on it, or hands over a file that already exists, and a
 * press while a build runs JOINS it.
 */
class LintCasesArchive
{
    public const BUILDING = 'building';
    public const READY = 'ready';
    public const FAILED = 'failed';
    public const NONE = 'none';

    /** A build still "building" after this long is taken for dead and may be restarted. */
    private const STALE_AFTER_SECONDS = 3900;

    private const TTL_SECONDS = 86400;

    /**
     * A finished archive stays on disk this long, or until the page that fetched it says it saved
     * it (`release`). It used to be deleted the moment it was handed over, so a transfer that died
     * on the way left nothing to fetch and the next press rebuilt everything (prod 2026-12-10).
     */
    public const KEEP_SECONDS = 1800;

    public function __construct(private ConversionLintReport $report)
    {
    }

    /**
     * Why this archive cannot be built right now, as [HTTP status, message] — or null. Checked in
     * the request, before anything is queued, so the button can say so at once.
     *
     * @return array{0: int, 1: string}|null
     */
    public function refusal(ImportConsoleScope $scope, bool $sample): ?array
    {
        $books = $scope->lintableBooks();
        if (! $sample && $this->report->reviewRows(array_keys($books)) === []) {
            return [422, 'Nothing reviewed yet — confirm or dismiss a problem first.'];
        }
        if ($sample && $this->report->forBooks($books)['pending'] > 0) {
            return [409, "Still checking this {$scope->noun()} for problems — try again in a moment."];
        }

        return null;
    }

    /**
     * The build key: one scope and one choice of lanes (reviewed / sample / chosen kinds) is one
     * archive, so a second press with the same options joins the first build.
     *
     * @param array{sample: bool, kinds: list<string>, per: ?int} $options
     */
    public function key(ImportConsoleScope $scope, array $options): string
    {
        return 'lint-cases-build:' . $scope->id . ':' . sha1(json_encode([
            (bool) $options['sample'], array_values($options['kinds']), $options['per'],
        ]));
    }

    /** @return array{state: string, seconds?: int, done?: int, total?: int, error?: string, path?: string, filename?: string, bytes?: int} */
    public function status(string $key): array
    {
        $state = cache()->get($key);
        if (! is_array($state)) {
            return ['state' => self::NONE];
        }
        if ($state['state'] === self::BUILDING) {
            $age = time() - (int) ($state['started_at'] ?? 0);
            if ($age > self::STALE_AFTER_SECONDS) {
                return ['state' => self::FAILED, 'error' => 'The build never reported back — press the button again.'];
            }

            return ['state' => self::BUILDING, 'seconds' => $age,
                    'done' => (int) ($state['done'] ?? 0), 'total' => (int) ($state['total'] ?? 0)];
        }
        if ($state['state'] === self::READY) {
            if (! is_file((string) ($state['path'] ?? ''))) {
                return ['state' => self::NONE];
            }
            if (time() - (int) ($state['ready_at'] ?? 0) > self::KEEP_SECONDS) {
                $this->release($key);

                return ['state' => self::NONE];
            }
        }
        unset($state['started_at']);

        return $state;
    }

    /** The page saved the archive (or it has been kept long enough): delete it and start afresh next time. */
    public function release(string $key): void
    {
        $state = cache()->get($key);
        if (is_array($state) && ($state['state'] ?? null) === self::READY) {
            @unlink((string) ($state['path'] ?? ''));
        }
        cache()->forget($key);
    }

    public function markBuilding(string $key): void
    {
        // Archives no page ever released: anything past its keep, whatever its build key was.
        foreach (glob(storage_path('app/book-exports/lint-cases-*.tar')) ?: [] as $old) {
            if (time() - (int) @filemtime($old) > self::KEEP_SECONDS) {
                @unlink($old);
            }
        }
        $this->put($key, ['state' => self::BUILDING, 'started_at' => time(), 'done' => 0, 'total' => 0]);
    }

    public function forget(string $key): void
    {
        cache()->forget($key);
    }

    public function markFailed(string $key, string $error): void
    {
        $this->put($key, ['state' => self::FAILED, 'error' => mb_substr($error, 0, 300)]);
    }

    /**
     * Build the archive. Runs in BuildLintCasesJob; reports lane progress into the build state.
     *
     * @param array{sample: bool, kinds: list<string>, per: ?int} $options
     */
    public function build(ImportConsoleScope $scope, array $options, string $key): void
    {
        $started = time();
        $books = $scope->lintableBooks();
        $rows = $this->report->reviewRows(array_keys($books));
        $sample = (bool) $options['sample'];

        // detector => book => confirmed count; the busiest lane is that kind's example.
        $tally = [];
        foreach ($rows as $row) {
            if ($row['verdict'] === ConversionLintReport::VERDICT_REAL) {
                $tally[$row['detector']][$row['book']] = ($tally[$row['detector']][$row['book']] ?? 0) + 1;
            }
        }
        $examples = [];   // book => kinds it stands for
        foreach ($tally as $detector => $perBook) {
            arsort($perBook);
            // Prefer a lane already chosen for another kind when it ties for the lead — fewer bundles.
            $best = array_key_first($perBook);
            foreach ($perBook as $book => $n) {
                if ($n === $perBook[$best] && isset($examples[$book])) {
                    $best = $book;
                    break;
                }
            }
            $examples[$best][] = $detector;
        }

        // sample — nobody has reviewed anything (or not every kind): take examples straight
        // from the lint. One lane per kind, and for a kind the last reconvert made WORSE the two
        // lanes with the most NEW findings of it, because those are the regression to diagnose.
        $sampled = [];
        $sampledFindings = [];
        if ($sample) {
            $result = $this->report->forBooks($books, 120.0);
            $compare = $this->report->compareWithSnapshot($scope->id, $books, $result);
            $perKind = [];   // detector => book => [new, all]
            foreach ($result['books'] as $book => $b) {
                $newKeys = array_flip($compare['new'][$book] ?? []);
                foreach ($b['findings'] as $f) {
                    // As the source prints it (Lenin's own "Cadets Â la Struve"): nothing a
                    // converter fix can change, so never the reason a lane is bundled.
                    if (($f['cause'] ?? null) === ConversionLint::CAUSE_SOURCE) {
                        continue;
                    }
                    $perKind[$f['detector']][$book] ??= [0, 0];
                    $perKind[$f['detector']][$book][0] += isset($newKeys[$f['key']]) ? 1 : 0;
                    $perKind[$f['detector']][$book][1] += 1;
                }
            }
            // kinds=wrong_note_link,lost_text&per=8 — a sample of chosen kinds only, and up to
            // `per` lanes of each: for a kind where every finding is its own case (a marker
            // opening the wrong note) one example lane says nothing about the other seven.
            $onlyKinds = $options['kinds'];
            $perKindLanes = max(1, min(12, (int) ($options['per'] ?? 0)));
            foreach ($perKind as $detector => $perBook) {
                if ($onlyKinds !== [] && ! in_array($detector, $onlyKinds, true)) {
                    continue;
                }
                uasort($perBook, fn ($x, $y) => [$y[0], $y[1]] <=> [$x[0], $x[1]]);
                $top = array_key_first($perBook);
                if ($options['per'] !== null) {
                    $take = array_keys(array_slice($perBook, 0, $perKindLanes, true));
                } else {
                    $take = $perBook[$top][0] > 0
                        ? array_keys(array_filter(array_slice($perBook, 0, 2, true), fn ($n) => $n[0] > 0))
                        : [$top];
                }
                foreach ($take as $book) {
                    $sampled[$book][] = $detector;
                }
            }
            foreach ($sampled as $book => $kinds) {
                $newKeys = array_flip($compare['new'][$book] ?? []);
                foreach ($result['books'][$book]['findings'] as $f) {
                    if (in_array($f['detector'], $kinds, true) && ($f['cause'] ?? null) !== ConversionLint::CAUSE_SOURCE) {
                        $sampledFindings[] = ['book' => $book, 'detector' => $f['detector'],
                            'startLine' => $f['startLine'], 'excerpt' => $f['excerpt'],
                            'is_new' => isset($newKeys[$f['key']])];
                    }
                }
            }
        }

        $dir = storage_path('app/book-exports/lint-cases-' . Str::random(12));
        File::ensureDirectoryExists($dir);
        $members = ['lint-review.json'];
        $failed = [];
        $lanes = array_values(array_unique(array_merge(array_keys($examples), array_keys($sampled))));
        $this->put($key, ['state' => self::BUILDING, 'started_at' => $started, 'done' => 0, 'total' => count($lanes)]);
        foreach ($lanes as $i => $book) {
            $out = "{$dir}/{$book}.tar.gz";
            $exit = Artisan::call('book:export', [
                'book' => $book, '--out' => $out, '--origin' => $scope->origin(),
                // A lint finding is about what the CONVERTER did with a fetch that was fine.
                // Left to auto-detect, every harvested article exports as a `harvest`
                // (acquisition) case: import-cases then prints "the fetch was wrong", captures
                // no regression fixture, and reconvert-queue suggests retracting the book.
                '--kind' => BookExport::KIND_CONVERSION,
            ]);
            if ($exit === 0 && is_file($out)) {
                $members[] = "{$book}.tar.gz";
            } else {
                $failed[] = $book;
            }
            $this->put($key, ['state' => self::BUILDING, 'started_at' => $started, 'done' => $i + 1, 'total' => count($lanes)]);
        }

        $verdict = fn (string $v) => array_values(array_map(
            fn ($r) => ['book' => $r['book'], 'detector' => $r['detector'], 'startLine' => $r['start_line'], 'excerpt' => $r['excerpt']],
            array_filter($rows, fn ($r) => $r['verdict'] === $v)));
        file_put_contents("{$dir}/lint-review.json", json_encode([
            // `journal` is the key the file has always carried; for a shelf it holds the shelf's
            // name, and `scope` says which of the two it is.
            'journal'       => $scope->label,
            'slug'          => $scope->slug,
            'scope'         => $scope->kind,
            'exported_at'   => now()->toIso8601String(),
            'lint_version'  => ConversionLint::VERSION,
            'examples'      => $examples,
            // Unreviewed lanes picked by the lint itself (sample) and what it found in them.
            'sampled'          => $sampled,
            'sampled_findings' => $sampledFindings,
            'export_failed' => $failed,
            'confirmed'     => $verdict(ConversionLintReport::VERDICT_REAL),
            'false_alarms'  => $verdict(ConversionLintReport::VERDICT_FALSE_ALARM),
            // Real and visible, but the source's own error — nothing here for a converter fix.
            'source_faults' => $verdict(ConversionLintReport::VERDICT_SOURCE),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        $outer = "{$dir}.tar";
        $tar = new Process(array_merge(['tar', '-cf', $outer, '-C', $dir], $members));
        $tar->run();
        File::deleteDirectory($dir);
        if (! $tar->isSuccessful() || ! is_file($outer)) {
            $this->markFailed($key, 'Could not build the cases archive — see logs.');

            return;
        }

        $this->put($key, [
            'state'    => self::READY,
            'ready_at' => time(),
            'path'     => $outer,
            'filename' => "lint-cases-{$scope->slug}.tar",
            'bytes'    => (int) @filesize($outer),
            'lanes'    => count($lanes),
            'failed'   => count($failed),
        ]);
    }

    private function put(string $key, array $state): void
    {
        cache()->put($key, $state, self::TTL_SECONDS);
    }
}
