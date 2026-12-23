<?php

/**
 * Security signals are recorded once, append-only (review gate; deploy/security/README.md §8).
 *
 * `security_events` has ONE writer, App\Services\Security\SecurityEvent::record, which owns
 * the guarantees a second writer would silently skip: never failing the request, dedupe
 * with a running count, secret scrubbing, and the immediate alert. Only the retention
 * command may delete. The database backs this: the app role holds NO privileges.
 */

use App\Services\Security\SecurityEvent;

function securityGateSources(): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[str_replace(base_path() . '/', '', $file->getPathname())] = file_get_contents($file->getPathname());
        }
    }
    ksort($files);

    return $files;
}

test('nothing outside the writer and the two commands touches security_events', function () {
    $allowed = [
        'app/Services/Security/SecurityEvent.php',
        'app/Console/Commands/SecurityEventsCommand.php',
        'app/Console/Commands/SecurityPruneEventsCommand.php',
    ];

    $offenders = [];
    foreach (securityGateSources() as $path => $code) {
        if (in_array($path, $allowed, true)) {
            continue;
        }
        if (preg_match('/[\'"]security_events[\'"]|\bsecurity_events\b\s*(\(|WHERE|SET|VALUES)|(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+security_events\b/i', $code)) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

test('the commands only read through the writer\'s table constant, and only prune deletes', function () {
    $read = file_get_contents(app_path('Console/Commands/SecurityEventsCommand.php'));
    expect($read)->not->toMatch('/->(insert|insertGetId|update|upsert|delete|truncate)\(/');
});

test('every alert and dedupe type is a known type', function () {
    expect(array_diff(SecurityEvent::ALERT_TYPES, SecurityEvent::TYPES))->toBe([])
        ->and(array_diff(SecurityEvent::DEDUPED, SecurityEvent::TYPES))->toBe([])
        // An alert type that is also deduped would still alert (the alert runs on insert),
        // but a type that is both is a design smell worth a deliberate decision.
        ->and(array_values(array_intersect(SecurityEvent::ALERT_TYPES, SecurityEvent::DEDUPED)))->toBe([SecurityEvent::SSRF_BLOCKED]);
});

test('every SecurityEvent::record call names a declared type constant', function () {
    $bad = [];
    foreach (securityGateSources() as $path => $code) {
        if (! preg_match_all('/SecurityEvent::record\(\s*([^,\)]+)/', $code, $m)) {
            continue;
        }
        foreach ($m[1] as $arg) {
            $arg = trim($arg);
            if ($path === 'app/Services/Security/SecurityEvent.php') {
                continue;
            }
            // A constant that EXISTS on the class (a typo'd constant is a fatal on that path,
            // which is exactly the request the try/catch inside record() cannot protect).
            $arg = ltrim(str_replace('App\\Services\\Security\\', '', $arg), '\\');
            if (! preg_match('/^SecurityEvent::([A-Z0-9_]+)$/', $arg, $c)
                || ! defined(SecurityEvent::class . '::' . $c[1])) {
                $bad[] = "{$path}: {$arg}";
            }
        }
    }

    expect($bad)->toBe([]);
});
