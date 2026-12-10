<?php

/**
 * A download button may never build its archive inside the HTTP request.
 *
 * Building a case bundle (`book:export`) or packing a tarball takes seconds per book, so any
 * request that does it for more than one book outlasts Cloudflare's 100-second origin limit. The
 * browser then saves Cloudflare's error page as `cases.html`, while the server keeps building —
 * once per press. This shipped twice: the per-book "⤓ glitch" button (2026-11-26, fixed with
 * BookExportBuild) and then both lint-cases buttons (2026-12-09, three builds at once, fixed with
 * LintCasesArchive). The cure is always the same: a queued job on `archive-export`, and a request
 * that only starts it, reports progress, or hands over a file that already exists.
 *
 * So: nothing under app/Http may call `book:export` or run `tar`. Do that work in a job.
 */
test('no controller builds an export or a tarball inside the request', function () {
    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http')));
    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $src = file_get_contents($file->getPathname());
        if (preg_match("/Artisan::call\(\s*['\"]book:export['\"]/", $src)
            || preg_match("/\[\s*['\"]tar['\"]\s*,/", $src)) {
            $offenders[] = str_replace(base_path() . '/', '', $file->getPathname());
        }
    }

    expect($offenders)->toBe([],
        "These build an export/tarball inside the request, which Cloudflare cuts at 100s (the browser saves "
        . "the error page as cases.html while the server keeps building). Move the work into a queued job on "
        . "`archive-export` — see BookExportBuild / LintCasesArchive:\n  " . implode("\n  ", $offenders));
});
