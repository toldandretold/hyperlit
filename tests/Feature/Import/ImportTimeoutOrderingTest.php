<?php

/**
 * A hung converter must fail INSIDE the job, not be killed by the worker.
 *
 * wealth-of-networks (prod 2026-12-03): the assembly step spun for 15 minutes. Every
 * conversion subprocess had setTimeout(900) and the job had $timeout = 900, so the
 * worker's alarm always fired first — it SIGKILLed itself, orphaned the Python child,
 * and (because the job's $tries = 3 outranks the worker's --tries=1) did NOT fail the
 * attempt: the row sat reserved for retry_after (7500s) while the user's import read
 * "processing", then re-ran and hung again. The fix is an ordering invariant: every
 * subprocess on the import path times out strictly before the job does, and a job
 * that still hits the alarm fails rather than parking.
 */

use App\Jobs\ProcessDocumentImportJob;
use Illuminate\Support\Facades\File;

test('subprocesses time out strictly before the import job does', function () {
    expect(ProcessDocumentImportJob::SUBPROCESS_TIMEOUT)
        ->toBeLessThan(ProcessDocumentImportJob::TIMEOUT);

    $job = (new ReflectionClass(ProcessDocumentImportJob::class))->newInstanceWithoutConstructor();
    expect($job->timeout)->toBe(ProcessDocumentImportJob::TIMEOUT);
});

test('a timed-out import fails instead of being parked for retry_after', function () {
    $job = (new ReflectionClass(ProcessDocumentImportJob::class))->newInstanceWithoutConstructor();
    expect($job->failOnTimeout)->toBeTrue();
});

test('no import processor hard-codes a subprocess timeout at or above the job timeout', function () {
    $offenders = [];
    foreach (File::files(app_path('Services/DocumentImport/Processors')) as $file) {
        $src = File::get($file->getPathname());
        preg_match_all('/->setTimeout\(\s*(\d+)\s*\)/', $src, $m);
        foreach ($m[1] as $seconds) {
            if ((int) $seconds >= ProcessDocumentImportJob::TIMEOUT) {
                $offenders[] = $file->getFilename()." setTimeout({$seconds})";
            }
        }
    }
    expect($offenders)->toBe([], 'Use ProcessDocumentImportJob::SUBPROCESS_TIMEOUT — a subprocess '
        .'that outlives the job is killed by the worker alarm instead of failing cleanly.');
});

test('the OCR API key is passed through the environment, never argv', function () {
    $src = File::get(app_path('Services/DocumentImport/Processors/PdfProcessor.php'));
    expect($src)->not->toContain("'--api-key'");
});
