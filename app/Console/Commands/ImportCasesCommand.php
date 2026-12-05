<?php

namespace App\Console\Commands;

use App\Services\Conversion\FixtureLicenseGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Ingest every case bundle sitting in the drop-folder
 * (tests/conversion/cases/) — the zero-thought half of the maintainer loop.
 * For each *.tar.gz: verify it's a book:export bundle (manifest.json inside),
 * `book:import --force` it, capture a conversion-regression fixture via
 * tests/conversion/add_fixture.py, then park the tarball in cases/ingested/.
 *
 * --downloads additionally sweeps ~/Downloads for valid bundles (the
 * /maintainer/conversion "⤓ conversion glitch" button saves there — browsers can't choose the
 * save path) and pulls them into the drop-folder first.
 *
 * See tests/conversion/cases/README.md — the contract this command serves.
 */
class ImportCasesCommand extends Command
{
    protected $signature = 'book:import-cases
        {--downloads : Also sweep ~/Downloads for valid case bundles first}
        {--from= : Sweep an additional directory for bundles}
        {--no-fixture : Import only; skip regression-fixture capture}
        {--owner= : Local username to claim imported PRIVATE case books (default: most recently active admin)}
        {--shelf= : Name the review shelf (default: a timestamped "Case import: …" shelf per run)}
        {--no-open : Do not open the review shelf in the browser}';

    protected $description = 'Ingest all case bundles from tests/conversion/cases/ (import + fixture capture)';

    public function handle(): int
    {
        $casesDir = base_path('tests/conversion/cases');
        File::ensureDirectoryExists($casesDir);
        File::ensureDirectoryExists("{$casesDir}/ingested");

        // Optional sweeps: move valid bundles INTO the drop-folder first.
        foreach (array_filter([
            $this->option('downloads') ? ($_SERVER['HOME'] ?? '') . '/Downloads' : null,
            $this->option('from') ?: null,
        ]) as $sweepDir) {
            foreach (File::glob(rtrim($sweepDir, '/') . '/*.{tar.gz,tgz,tar}', GLOB_BRACE) as $candidate) {
                if ($this->unpackLintCases($candidate, $casesDir)) {
                    continue;
                }
                if ($this->bundleBook($candidate) !== null) {
                    $dest = "{$casesDir}/" . basename($candidate);
                    File::move($candidate, $dest);
                    $this->line('Swept in: ' . basename($candidate));
                }
            }
        }

        // A lint-cases archive dragged straight into the drop-folder, rather than swept from Downloads.
        foreach (File::glob("{$casesDir}/*.{tar.gz,tgz,tar}", GLOB_BRACE) as $candidate) {
            $this->unpackLintCases($candidate, $casesDir);
        }

        $bundles = File::glob("{$casesDir}/*.{tar.gz,tgz,tar}", GLOB_BRACE);
        if ($bundles === []) {
            $this->info('No case bundles in tests/conversion/cases/ — drop *.tar.gz files there (or use --downloads).');
            return self::SUCCESS;
        }

        $ok = 0;
        $failed = 0;
        $harvestCases = 0;
        $importedBooks = [];
        $lossBooks = [];
        $linkBooks = [];
        foreach ($bundles as $tarball) {
            $manifest = $this->bundleManifest($tarball);
            $book = !empty($manifest['book']) ? (string) $manifest['book'] : null;
            if ($book === null) {
                $this->warn(basename($tarball) . ': not a book:export bundle (no manifest) — skipped.');
                $failed++;
                continue;
            }

            // Bundles exported before schema_version 2 carry no case_kind; they
            // are all conversion cases by construction (the harvest kind is what
            // introduced the field).
            $kind = (string) ($manifest['case_kind'] ?? BookExport::KIND_CONVERSION);

            $this->line("── {$book} [{$kind}] (" . basename($tarball) . ')');

            if (Artisan::call('book:import', ['archive' => $tarball, '--force' => true]) !== 0) {
                $this->error('  import FAILED — bundle left in place; see logs.');
                $failed++;
                continue;
            }
            $this->info('  imported → open locally at /' . $book);
            $this->claimPrivateBook($book);
            $this->printReportsFor($book);

            if ($kind === BookExport::KIND_HARVEST) {
                $harvestCases++;
                $this->reportHarvestCase($book);
            }
            if ($this->isPasteLaneBook($book)) {
                // A scrape-acquired book's "conversion" is the PASTE ENGINE, not
                // app/Python — run_regression.py has nothing to replay and the
                // python fixture loop does not apply.
                $this->reportPasteCase($book);
            } elseif (!$this->option('no-fixture')
                && ($kind !== BookExport::KIND_HARVEST || $this->isPdfConversion($book))) {
                // A harvested PDF was still CONVERTED by app/Python: "harvest" names how the book
                // arrived, not where a conversion fault lives, and skipping its fixture left the
                // 2026-11-30 archive cases (48 PDFs, most harvested) with nothing to test against.
                if ($this->captureFixture($book)) {
                    [$code, $headline] = $this->checkProdLoss($book, $tarball);
                    if ($code === 1) {
                        $lossBooks[$book] = $headline;
                    } elseif ($code === 3) {
                        $linkBooks[$book] = $headline;
                    }
                }
            }

            File::move($tarball, "{$casesDir}/ingested/" . basename($tarball));
            $ok++;
            $importedBooks[] = $book;
        }

        $this->newLine();
        $this->info("{$ok} bundle(s) ingested" . ($failed ? ", {$failed} skipped/failed" : '') . '.');
        if ($lossBooks !== []) {
            // The fixture just captured froze the CURRENT converter's output as correct — for
            // these books that output is missing something prod's own copy had. Fix that before
            // trusting the fixture, or the loss is certified (7260de2a, 2026-11-30).
            $this->newLine();
            $this->error(count($lossBooks) . ' book(s) where the current converter LOSES something prod had:');
            foreach ($lossBooks as $lossBook => $summary) {
                $this->line("  {$lossBook}: {$summary}");
            }
        }
        if ($linkBooks !== []) {
            // Links that open a different note than prod's: either side can be the wrong one
            // (on the 2026-11-30 batch it was prod every time), so a person reads a couple.
            $this->newLine();
            $this->warn(count($linkBooks) . " book(s) whose links disagree with prod's (nothing lost — check which side is right):");
            foreach ($linkBooks as $linkBook => $summary) {
                $this->line("  {$linkBook}: {$summary}");
            }
        }
        if ($lossBooks !== [] || $linkBooks !== []) {
            $this->line('  detail: python3 tests/conversion/prod_loss_check.py --bundle tests/conversion/cases/ingested/<bundle> --fixture <book>');
        }
        if ($ok > $harvestCases) {
            $this->line('Conversion cases → python3 tests/conversion/run_regression.py --fixture <book>   (expect RED, then fix + --update-golden)');
        }
        if ($harvestCases > 0) {
            $this->line("Harvest cases ({$harvestCases}) → fix the acquisition ladder, then re-check every already-imported source:");
            $this->line('  php artisan harvest:audit-imports');
        }
        if ($ok > 0) {
            $this->line('Or just point Claude at tests/conversion/cases/README.md.');
        }

        $this->collectOntoReviewShelf($importedBooks);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Claim an imported PRIVATE case book for a local maintainer account.
     *
     * A private bundle keeps its production creator — a username that does not exist in the
     * local dev DB, so nobody here can pass the reader's owner check and the maintainer pane
     * renders "Access Denied" over the very conversion being triaged. Re-own the imported copy
     * (and its footnote sub-books) to a LOCAL admin: --owner=<name>, defaulting to the most
     * recently active admin (that's who is sitting at /maintainer/conversion). Public books
     * (commons harvests, "Added automatically from …" provenance) are left untouched, and this
     * never runs in production — there the book belongs to a real user.
     */
    private function claimPrivateBook(string $book): void
    {
        if (app()->environment('production')) {
            return;
        }

        $db = DB::connection('pgsql_admin');
        $row = $db->table('library')->where('book', $book)->first(['creator', 'visibility']);
        if (!$row || $row->visibility !== 'private') {
            return;
        }

        $owner = $this->resolveLocalOwner();
        if (!$owner) {
            $this->warn("  private book keeps creator \"{$row->creator}\" — no local owner to claim it (pass --owner=)");
            return;
        }
        if ($owner === $row->creator) {
            return;
        }

        $db->table('library')
            ->where(fn ($q) => $q->where('book', $book)->orWhere('book', 'like', $book . '/%'))
            ->update(['creator' => $owner, 'creator_token' => null]);
        $this->line("  private book claimed for local triage: creator \"{$row->creator}\" → \"{$owner}\" (view it logged in as {$owner})");

        // The owner was INFERRED from session activity, and more than one admin
        // is signed in somewhere — the freshest session is not necessarily the
        // browser the human is sitting in, and the loser only finds out via a
        // full-screen "Access Denied" over the book being triaged. Name the
        // rivals and the one-command recovery (the bundle is in ingested/ by
        // the end of this run, so re-importing is not it).
        if ($this->ownerRivals !== []) {
            $this->warn('  guessed from session activity; other signed-in admin(s): ' . implode(', ', $this->ownerRivals));
            $this->line("  wrong account? php artisan book:claim {$book} --owner=<you>");
        }
    }

    /** Memoized result of resolveLocalOwner() — one lookup (and one warning) per run. */
    private bool $ownerResolved = false;

    private ?string $localOwner = null;

    /**
     * Other signed-in admins the session guess passed over — empty when --owner=
     * was given (no guess) or when only one admin has a session (no rival).
     *
     * @var list<string>
     */
    private array $ownerRivals = [];

    /**
     * The local account that owns this run's claims and review shelf:
     * --owner=<name> when valid (an invalid name warns and resolves to null —
     * no fallback guessing), else the most recently active local admin.
     */
    private function resolveLocalOwner(): ?string
    {
        if ($this->ownerResolved) {
            return $this->localOwner;
        }
        $this->ownerResolved = true;

        $db = DB::connection('pgsql_admin');
        $owner = $this->option('owner');
        if ($owner) {
            if (!$db->table('users')->where('name', $owner)->exists()) {
                $this->warn("  --owner={$owner} is not a local user");

                return $this->localOwner = null;
            }

            return $this->localOwner = $owner;
        }

        $admins = $db->table('users')
            ->leftJoin('sessions', 'sessions.user_id', '=', 'users.id')
            ->where('users.is_admin', true)
            ->groupBy('users.id', 'users.name')
            ->orderByRaw('max(sessions.last_activity) DESC NULLS LAST')
            ->pluck('users.name')
            ->all();

        $this->localOwner = $admins[0] ?? null;
        // Only admins with a SESSION are rivals — an admin who has never signed
        // in here can't be the browser showing Access Denied.
        $this->ownerRivals = array_values(array_filter(
            array_slice($admins, 1),
            fn ($name) => $db->table('sessions')
                ->join('users', 'users.id', '=', 'sessions.user_id')
                ->where('users.name', $name)
                ->exists()
        ));

        return $this->localOwner;
    }

    /**
     * Gather this run's imports onto a review "vacuum shelf" and open the
     * shelf-import console on it, so the batch is triaged on its own instead
     * of amid the whole local DB. Local-dev only, and strictly best-effort:
     * shelf bookkeeping must never fail an already-successful import run.
     */
    private function collectOntoReviewShelf(array $books): void
    {
        if ($books === [] || app()->environment('production')) {
            return;
        }

        try {
            $creator = $this->resolveLocalOwner();
            if (!$creator) {
                $this->warn('review shelf skipped — no local owner for it (pass --owner=)');

                return;
            }

            $shelves = app(\App\Services\SourceHarvest\HarvestShelf::class);
            $shelf = $shelves->ensureCaseShelfFor($creator, $this->option('shelf') ?: now()->format('Y-m-d H:i'));
            $shelves->addBooks($shelf->id, $books);

            // The console's show route resolves shelf UUIDs (slugs there are
            // journal aliases), so link by id.
            $url = rtrim((string) config('app.url'), '/') . "/maintainer/shelf-import/{$shelf->id}";
            $this->newLine();
            $this->info('Review this batch: ' . $url);

            if (!$this->option('no-open') && !app()->environment('testing') && PHP_OS_FAMILY === 'Darwin') {
                // Best-effort — a failure only means no browser tab.
                (new Process(['open', $url]))->run();
            }
        } catch (\Throwable $e) {
            $this->warn('review shelf failed (imports are fine): ' . $e->getMessage());
        }
    }

    /**
     * The journal console's "⤓ confirmed cases" download: ONE outer tar holding an ordinary
     * book:export bundle per kind of confirmed problem, plus `lint-review.json` — every verdict
     * the maintainer gave (confirmed findings the fix should clear; false alarms, which are
     * evidence for tightening a ConversionLint detector). Unpack the bundles into the drop-folder
     * so the normal loop ingests them, keep the review beside them, and say what it holds.
     *
     * @return bool true when $tarball was such an archive (and has been dealt with)
     */
    private function unpackLintCases(string $tarball, string $casesDir): bool
    {
        $probe = new Process(['tar', '-xOf', $tarball, 'lint-review.json']);
        $probe->run();
        $review = $probe->isSuccessful() ? json_decode($probe->getOutput(), true) : null;
        if (! is_array($review) || ! isset($review['confirmed'], $review['false_alarms'])) {
            return false;
        }

        $extract = new Process(['tar', '-xf', $tarball, '-C', $casesDir]);
        $extract->run();
        if (! $extract->isSuccessful()) {
            $this->warn(basename($tarball) . ': lint-cases archive would not unpack — ' . trim($extract->getErrorOutput()));

            return true;
        }
        $slug = preg_replace('/[^a-z0-9-]+/', '', (string) ($review['slug'] ?? 'journal')) ?: 'journal';
        $kept = "{$casesDir}/lint-review-{$slug}.json";
        File::move("{$casesDir}/lint-review.json", $kept);
        File::move($tarball, "{$casesDir}/ingested/" . basename($tarball));

        $byKind = fn (array $rows) => collect($rows)->countBy('detector')
            ->map(fn ($n, $d) => "{$d} ×{$n}")->implode(', ') ?: 'none';
        $this->info('Lint cases from ' . ($review['journal'] ?? $slug) . ' → ' . basename($kept));
        $this->line('  confirmed real:  ' . $byKind($review['confirmed']));
        $this->line('  false alarms:    ' . $byKind($review['false_alarms'])
            . ($review['false_alarms'] ? '   ← tighten these detectors in ConversionLint (bump VERSION)' : ''));
        foreach ($review['examples'] ?? [] as $book => $kinds) {
            $this->line("  example bundle:  {$book}  (" . implode(', ', (array) $kinds) . ')');
        }
        foreach ($review['sampled'] ?? [] as $book => $kinds) {
            $this->line("  sampled (unreviewed): {$book} — " . implode(', ', (array) $kinds));
        }
        foreach ($review['export_failed'] ?? [] as $book) {
            $this->warn("  no bundle for {$book} — its export failed on the server");
        }

        return true;
    }

    /** The bundle's book id, or null if it isn't a book:export bundle. */
    private function bundleBook(string $tarball): ?string
    {
        $manifest = $this->bundleManifest($tarball);

        return is_array($manifest) && !empty($manifest['book']) ? (string) $manifest['book'] : null;
    }

    /** The bundle's manifest.json, or null if it isn't a book:export bundle. */
    private function bundleManifest(string $tarball): ?array
    {
        // -xOf (no z): tar auto-detects gzip, so a Safari-gunzipped .tar probes fine too.
        $probe = new Process(['tar', '-xOf', $tarball, './manifest.json']);
        $probe->run();
        if (!$probe->isSuccessful()) {
            return null;
        }
        $manifest = json_decode($probe->getOutput(), true);

        return is_array($manifest) ? $manifest : null;
    }

    /**
     * The case's human context, straight from the imported conversion_flags:
     * the USER's complaint (reason + issueTypes) and — when the triager wrote
     * one — the MAINTAINER's own diagnosis. Print both up front: they are the
     * problem statement the rest of the loop is trying to satisfy.
     */
    private function printReportsFor(string $book): void
    {
        $flags = \App\Models\ConversionFlag::where('book', $book)->orderBy('created_at')->get();
        foreach ($flags as $flag) {
            $issueTypes = (array) ($flag->details['issueTypes'] ?? []);
            $line = "  [{$flag->source}] " . ($flag->reason ?: '—');
            if ($issueTypes !== []) {
                $line .= ' (' . implode(', ', $issueTypes) . ')';
            }
            $this->line($line);
            if (!empty($flag->details['maintainer_note'])) {
                $this->info('  [maintainer] ' . $flag->details['maintainer_note']);
            }
        }
    }

    /**
     * A harvest case is an ACQUISITION failure — what we fetched was already
     * wrong (paywalled landing page, captcha interstitial, wrong edition). The
     * converter faithfully converted junk, so a conversion-regression fixture
     * would only lock in "this captcha page converts to this captcha book".
     * Print the acquisition evidence instead and point at the real fix site.
     */
    private function reportHarvestCase(string $book): void
    {
        $this->line('  ACQUISITION case — the fetch was wrong, not the converter.');

        $tracePath = resource_path("markdown/{$book}/fetch_trace.json");
        $trace = is_file($tracePath) ? json_decode((string) File::get($tracePath), true) : null;
        if (is_array($trace)) {
            $this->line(sprintf(
                '    fetch: %d OA candidate(s), won=%s (%s), body=%s',
                $trace['candidates'] ?? 0,
                $trace['won_host'] ?? '—',
                $trace['won_source'] ?? '—',
                $trace['body_verdict'] ?? '—',
            ));
            if (!empty($trace['body_reason'])) {
                $this->line('    reason: ' . $trace['body_reason']);
            }
        } else {
            $this->line('    no fetch_trace.json — bundle predates trace capture, or the fetch never ran.');
        }

        $canonical = DB::connection('pgsql_admin')->table('library')
            ->join('canonical_source', 'canonical_source.id', '=', 'library.canonical_source_id')
            ->where('library.book', $book)
            ->first(['canonical_source.is_oa', 'canonical_source.oa_status', 'canonical_source.pdf_url', 'canonical_source.oa_url', 'canonical_source.openalex_id']);
        if ($canonical) {
            $this->line(sprintf(
                '    OpenAlex claimed: is_oa=%s oa_status=%s (%s)',
                $canonical->is_oa ? 'true' : 'false',
                $canonical->oa_status ?: '—',
                $canonical->openalex_id ?: 'no openalex id',
            ));
            $this->line('    pdf_url: ' . ($canonical->pdf_url ?: '—'));
            $this->line('    oa_url:  ' . ($canonical->oa_url ?: '—'));
        } else {
            $this->line('    no canonical_source row — re-export with a current book:export to capture it.');
        }

        $this->line('    Fix site: app/Services/ContentFetchService.php + its gates');
        $this->line('              (SourceImport/Content/{AccessWallDetector,BodyPresenceAssessor}.php)');
        $this->line('    Tests:    php artisan test tests/Canonical/AcquisitionGateTest.php');

        if (is_file(resource_path("markdown/{$book}/fetched_page.html"))) {
            $this->line('    fetched_page.html is in the bundle — if that page IS the right article');
            $this->line('    but the conversion mangled it, this is a PASTE-ENGINE case, not acquisition:');
            $this->pasteLoopHint($book);
        }
    }

    /**
     * A scrape-acquired book whose conversion is suspect: the "converter" was
     * the shared paste engine (scripts/paste-convert.mjs + resources/js/paste),
     * NOT app/Python — so run_regression.py has nothing to replay. The loop is
     * the paste harness: the bundled fetched_page.html becomes a clipboard
     * fixture, the smoke test baselines it, the fix is a processor rule.
     */
    private function reportPasteCase(string $book): void
    {
        $this->line('  PASTE-ENGINE case — this book was scrape-acquired and converted by the paste engine.');
        $this->line('    The python conversion loop (run_regression.py / add_fixture.py) does NOT apply.');
        $this->pasteLoopHint($book);
    }

    private function pasteLoopHint(string $book): void
    {
        // fetched_page.html = scrape-lane ground truth; pasted_page.html = a
        // user's paste-glitch report (the clipboard payload they pasted).
        $page = null;
        foreach (['fetched_page.html', 'pasted_page.html'] as $name) {
            if (is_file(resource_path("markdown/{$book}/{$name}"))) {
                $page = resource_path("markdown/{$book}/{$name}");
                break;
            }
        }
        if ($page !== null) {
            $this->line("    1. cp {$page} tests/paste/fixtures/clipboard/<publisher>-<slug>.html");
            $this->line('       (naming convention: tests/paste/fixtures/clipboard/README.md)');
        } else {
            $this->line('    (no fetched_page.html / pasted_page.html — bundle predates ground-truth capture;');
            $this->line('     scraped books: retract + re-harvest through the current ladder for a replayable copy)');
        }
        $this->line('    2. baseline it: tests/paste/handlers/fixtures-smoke.test.js (runs in npm run test:run)');
        $this->line('    3. fix resources/js/paste/format-processors/ — ADD a rule, never edit a scan;');
        $this->line('       backend parity is guaranteed by tests/paste/handlers/backend-entry.test.js');
        $this->line('    4. verify: replay the page through scripts/paste-convert.mjs (stdin {"html": …})');
    }

    /**
     * Was this book converted by the paste engine, not app/Python? True for the
     * scrape lanes (conversion_method) and for user-pasted books whose glitch
     * report left the clipboard payload on disk (pasted_page.html — front-end
     * pasted books carry no conversion_method at all).
     */
    private function isPasteLaneBook(string $book): bool
    {
        $method = (string) DB::connection('pgsql_admin')->table('library')
            ->where('book', $book)->value('conversion_method');

        return in_array($method, [
            'paste_engine_html', 'html_scrape_unverified',
            'web_article_verified', 'web_article_unverified',
        ], true)
            || is_file(resource_path("markdown/{$book}/pasted_page.html"));
    }

    /** Best-effort fixture capture — a capture failure never blocks the import. */
    /** A book app/Python converted from a PDF (its OCR cache is what a fixture replays). */
    private function isPdfConversion(string $book): bool
    {
        return File::exists(resource_path("markdown/{$book}/ocr_response.json"));
    }

    /**
     * Compare a fresh local conversion with the copy prod served (the bundle's own
     * main-text.md). Prints the report; returns [exit code, headline] — 1 = notes/text prod had
     * are gone, 3 = only links disagree, 0/2 = clean / could not check.
     *
     * @return array{0:int,1:string}
     */
    private function checkProdLoss(string $book, string $tarball): array
    {
        $proc = new Process([
            'python3', base_path('tests/conversion/prod_loss_check.py'),
            '--bundle', $tarball, '--fixture', $book,
        ], base_path());
        $proc->setTimeout(600);
        $proc->run();
        $out = trim($proc->getOutput());
        foreach (explode("\n", $out) as $line) {
            $proc->getExitCode() === 1 ? $this->warn('  ' . $line) : $this->line('  ' . $line);
        }

        return [(int) $proc->getExitCode(), (string) strtok($out, "\n")];
    }

    private function captureFixture(string $book): bool
    {
        $source = resource_path("markdown/{$book}");
        // Replayable inputs, as add_fixture.py picks them: the PDF lane's OCR cache, a converted
        // HTML intermediate, or the uploaded ORIGINAL for the epub/docx/md lanes (every bundle
        // carries it — BookExport copies the whole artifact dir).
        $replayable = ['ocr_response.json', 'debug_converted.html', 'original.md', 'original.docx', 'original.epub'];
        if (!collect($replayable)->contains(fn ($f) => File::exists("{$source}/{$f}"))) {
            $other = collect(['original.doc', 'original.odt', 'original.rtf'])->first(fn ($f) => File::exists("{$source}/{$f}"));
            $this->warn($other
                ? "  {$other} has no regression lane (prod pandoc-converts it first) — fixture capture skipped."
                : '  no replayable input (ocr_response.json / debug_converted.html / original.{md,docx,epub}) — fixture capture skipped.');
            return false;
        }

        // The fixture's ocr_response.json is the FULL TEXT of the work — committing it to the
        // public repo is redistribution. Route by license: provably-permissive works go to the
        // committable fixtures/ tree, everything else to the git-ignored fixtures-local/ twin
        // (run_regression.py discovers both, so it is still a full regression test).
        [$committable, $licenseNote] = $this->licenseDecision($book);
        $this->line('  license: ' . $licenseNote);

        $cmd = [
            'python3', base_path('tests/conversion/add_fixture.py'),
            '--name', $book,
            '--source', $source,
            '--description', "pulled prod case: {$book}",
            '--book-id', $book,
            '--license-note', $licenseNote,
        ];
        if (!$committable) {
            $cmd[] = '--local';
        }
        $proc = new Process($cmd, base_path());
        $proc->setTimeout(300);
        $proc->run();

        if ($proc->isSuccessful()) {
            $this->info('  fixture captured: ' . $book
                . ($committable ? ' → fixtures/ (committable)' : ' → fixtures-local/ (git-ignored)'));

            return true;
        }
        $this->warn('  fixture capture failed (import is fine): ' . trim($proc->getErrorOutput() ?: $proc->getOutput()));

        return false;
    }

    /** @return array{0: bool, 1: string} [committable, human-readable note for manifest + console] */
    private function licenseDecision(string $book): array
    {
        $row = null;
        try {
            $row = DB::connection('pgsql_admin')->table('library')
                ->leftJoin('canonical_source', 'canonical_source.id', '=', 'library.canonical_source_id')
                ->where('library.book', $book)
                ->first(['canonical_source.is_oa', 'canonical_source.oa_status', 'canonical_source.work_license']);
        } catch (\Throwable $e) {
            // fall through — no signal reads as not-committable
        }

        $decision = FixtureLicenseGate::decide(
            $row?->is_oa === null ? null : (bool) $row->is_oa,
            $row?->work_license,
        );
        $note = sprintf(
            'is_oa=%s oa_status=%s work_license=%s — %s',
            $row?->is_oa === null ? 'unknown' : ($row->is_oa ? 'true' : 'false'),
            $row?->oa_status ?: '—',
            $row?->work_license ?: '—',
            $decision['reason'],
        );

        return [$decision['committable'], $note];
    }
}
