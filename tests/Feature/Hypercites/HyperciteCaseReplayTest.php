<?php

/**
 * Every promoted hypercite case replays to its reviewer's answer.
 *
 * A case is a candidate the workbench got wrong, downloaded on ✕ reject (or
 * ⤓ case) and promoted with `php artisan hypercite:import-cases --fixture`:
 * the detector's exact inputs plus the cited book, and the reviewer's
 * `expected_quote` (must settle on that quotation) or `expected_status`
 * (`no_match` / `no_quote` — must link NOTHING rather than something wrong).
 * Offline: no database. See tests/hypercites/cases/README.md.
 */

use App\Services\Hypercites\HyperciteCaseReplayer;

// Committed fixtures (open licences), plus the git-ignored ones promoted from
// works whose licence forbids redistribution — those run on a machine that has
// them and are simply absent in CI, like tests/conversion/fixtures-local.
$fixtures = array_merge(
    glob(__DIR__ . '/fixtures/cases/*.json') ?: [],
    glob(dirname(__DIR__, 2) . '/hypercites/cases-local/*.json') ?: [],
);

test('a promoted case replays to the reviewer\'s answer', function (string $file) {
    $case = json_decode((string) file_get_contents($file), true);
    expect($case['case_kind'] ?? null)->toBe('hypercite');

    $review = $case['review'] ?? [];
    expect(($review['expected_quote'] ?? null) ?: ($review['expected_status'] ?? null))
        ->not->toBeNull('a fixture with no expected_quote / expected_status asserts nothing');

    $result = app(HyperciteCaseReplayer::class)->replay($case);

    expect($result['verdict'])->toBe('pass', basename($file) . ': ' . $result['verdict_reason']);
})->with(array_combine(array_map('basename', $fixtures), array_map(fn ($f) => [$f], $fixtures)));

test('the replayer compares a hand-typed expected quote loosely, but not too loosely', function () {
    expect(HyperciteCaseReplayer::sameQuote('the last form of state of bourgeois society', 'The last form of state of bourgeois society.'))->toBeTrue()
        ->and(HyperciteCaseReplayer::sameQuote('the last form of state of bourgeois society', 'last form of state of bourgeois society'))->toBeTrue()
        ->and(HyperciteCaseReplayer::sameQuote('Critique of the Gotha Program', 'the last form of state of bourgeois society'))->toBeFalse()
        ->and(HyperciteCaseReplayer::sameQuote('state', 'the last form of state of bourgeois society'))->toBeFalse();
});
