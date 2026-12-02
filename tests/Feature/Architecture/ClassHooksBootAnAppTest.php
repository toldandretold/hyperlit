<?php

/**
 * Pest's afterAll()/beforeAll() run as tearDownAfterClass/setUpBeforeClass — outside any
 * test's Laravel application. A facade call there throws "Target class [config] does not
 * exist", PHPUnit files it as an error attached to NO test case, and the run exits 2 with
 * every test printed green (and the JUnit log clean). The hook's cleanup never happens.
 *
 * Every class-level hook must therefore run its body through withBootedApp() (tests/Pest.php).
 */

use Symfony\Component\Finder\Finder;

it('every afterAll/beforeAll hook boots its own app via withBootedApp()', function () {
    $offenders = [];

    $files = Finder::create()->files()->in(base_path('tests'))->name('*.php')
        ->notPath('vendor')->notName('ClassHooksBootAnAppTest.php');

    foreach ($files as $file) {
        $src = $file->getContents();
        if (! preg_match_all('/^\s*(afterAll|beforeAll)\s*\((.*)$/m', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($m as $match) {
            if (! str_contains($match[2][0], 'withBootedApp(')) {
                $line = substr_count(substr($src, 0, $match[0][1]), "\n") + 1;
                $offenders[] = $file->getRelativePathname() . ':' . $line;
            }
        }
    }

    expect($offenders)->toBe([], "These class-level hooks run with no Laravel app — a facade inside them errors "
        . "outside any test and the suite exits 2 while printing all green. Wrap the body: "
        . "afterAll(fn () => withBootedApp(fn () => cleanup()));\n  " . implode("\n  ", $offenders));
});
