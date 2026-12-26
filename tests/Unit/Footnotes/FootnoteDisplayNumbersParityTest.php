<?php

/**
 * PARITY (PHP side): App\Services\Footnotes\FootnoteDisplayNumbers against the shared
 * fixture the browser's rule is tested on (tests/javascript/footnotes/
 * displayNumbersParity.test.js) and the Python finalize pass is too. A drift here
 * means the server stores numbers the reader's browser then "corrects" on every load.
 */

use App\Services\Footnotes\FootnoteDisplayNumbers;

$fixture = json_decode(file_get_contents(__DIR__.'/../../fixtures/footnotes/display-numbers-parity.json'), true);

foreach ($fixture['cases'] as $case) {
    test('parity: '.$case['name'], function () use ($case) {
        $map = FootnoteDisplayNumbers::mapFor($case['nodes']);
        expect($map)->toBe($case['expectedMap']);

        foreach ($case['nodes'] as $i => $node) {
            $new = FootnoteDisplayNumbers::applyToContent($node['content'], $map) ?? $node['content'];
            expect($new)->toBe($case['expectedContents'][$i]);
        }
    });
}

test('rewriting changes nothing but the marker digits (annotation offsets live in strip_tags space)', function () {
    $html = '<p id="1">A &amp; B<sup class="footnote-ref" fn-count-id="146" id="FnX">146</sup> — C<br/></p>';
    $new = FootnoteDisplayNumbers::applyToContent($html, ['FnX' => 5]);

    expect($new)->toBe('<p id="1">A &amp; B<sup class="footnote-ref" fn-count-id="5" id="FnX">5</sup> — C<br/></p>');
    expect(strip_tags($new))->toBe(str_replace('146', '5', strip_tags($html)));
});
