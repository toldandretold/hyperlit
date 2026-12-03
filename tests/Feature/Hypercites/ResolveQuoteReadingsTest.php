<?php

/**
 * CandidateDetector::resolveQuote — EVERY quoted reading of a citation is
 * located and offered in the occurrence picker, each location tagged with the
 * reading it matched. Before this, a sentence with two quotations ("as X put
 * it, 'A' … 'B'") searched only the first reading that matched strictly, so
 * the reviewer could never reach the other quotation — only reject.
 */

use App\Services\Hypercites\CandidateDetector;
use App\Services\Hypercites\MatchLocations;

function rqNode(string $id, string $text, string $type = 'p'): object
{
    return (object) ['node_id' => $id, 'plainText' => $text, 'content' => "<{$type}>{$text}</{$type}>", 'type' => $type];
}

test('two quotations in one sentence both reach the picker, each tagged with its reading', function () {
    $nodes = [
        rqNode('n1', 'Democracy is the state form in which the bourgeoisie rules most completely over the working class.'),
        rqNode('n2', 'It is precisely in this last form of state of bourgeois society that the class struggle has to be fought out.'),
    ];
    $quote = [
        'kind'       => 'inline',
        'text'       => 'the bourgeoisie rules most completely over the working class',
        'candidates' => ['the bourgeoisie rules most completely over the working class', 'the last form of state of bourgeois society'],
    ];

    $r = app(CandidateDetector::class)->resolveQuote($quote, $nodes, null, $trace);

    expect(array_column($r['locations'], 'quote'))->toBe([
        'the bourgeoisie rules most completely over the working class', // strict, longest: the default
        'the last form of state of bourgeois society',                  // fuzzy ("the" vs "this"), still offered
    ])
        ->and($r['locations'][0]['node_ids'])->toBe(['n1'])
        ->and($r['locations'][1]['node_ids'])->toBe(['n2'])
        ->and($r['matched_text'])->toBe('the bourgeoisie rules most completely over the working class')
        ->and($trace['via'])->toBe('several_readings')
        ->and($trace['tries'])->toHaveCount(2);
});

test('each reading\'s best location comes before any reading\'s second-best', function () {
    $nodes = [
        rqNode('n1', 'A shared achievement of governance, they said.'),
        rqNode('n2', 'Again: a shared achievement of governance.'),
        rqNode('n3', 'The commons is a field of struggle over social reproduction.'),
    ];
    $quote = [
        'kind'       => 'inline',
        'text'       => 'a shared achievement of governance',
        'candidates' => ['a field of struggle over social reproduction', 'a shared achievement of governance'],
    ];

    $r = app(CandidateDetector::class)->resolveQuote($quote, $nodes, null);

    expect(array_column($r['locations'], 'quote'))->toBe([
        'a field of struggle over social reproduction',
        'a shared achievement of governance',
        'a shared achievement of governance',
    ]);
});

test('competing closers landing on the same words count as one place, not two', function () {
    // A single-quoted span with a possessive plural inside offers two readings;
    // the shorter is a prefix of the longer and lands on the same characters.
    $nodes = [rqNode('n1', "We centre the learners' own accounts of schooling in rural districts.")];
    $quote = [
        'kind'       => 'inline',
        'text'       => 'the learners',
        'candidates' => ["the learners' own accounts of schooling", 'the learners'],
    ];

    $r = app(CandidateDetector::class)->resolveQuote($quote, $nodes, null);

    expect($r['locations'])->toHaveCount(1)
        ->and($r['locations'][0]['quote'])->toBe("the learners' own accounts of schooling");
});

test('choosing a location also chooses its quotation; legacy locations leave the quote alone', function () {
    $locations = [
        ['node_ids' => ['n1'], 'char_data' => ['n1' => ['charStart' => 0, 'charEnd' => 5]], 'method' => 'exact', 'score' => 1.0, 'quote' => 'quote A'],
        ['node_ids' => ['n2'], 'char_data' => ['n2' => ['charStart' => 3, 'charEnd' => 9]], 'method' => 'fts_fuzzy', 'score' => 0.9, 'quote' => 'quote B'],
    ];

    expect(MatchLocations::mirror($locations, 1)['quote_text'])->toBe('quote B')
        ->and(MatchLocations::mirror($locations, 0)['quote_text'])->toBe('quote A');

    unset($locations[0]['quote']);
    expect(MatchLocations::mirror($locations, 0))->not->toHaveKey('quote_text');
});
