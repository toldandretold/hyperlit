<?php

use App\Services\Conversion\ConversionLint;

/**
 * conversion:lint detectors, each pinned with the real shape it was written for and a
 * near-miss it must NOT fire on (a triage ranking full of false positives is ignored).
 */

function lintNode(string $line, string $html): array
{
    return ['startLine' => $line, 'content' => $html];
}

function detectors(array $result): array
{
    return array_column($result['findings'], 'detector');
}

it('flags a page-break fragment wrapped as a blockquote (7fa30289)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<ul><li>Underrepresentation of alternative voices: Alternative voices are less heard or read on the Internet than Mainstream ones. The assignment of</li></ul>'),
        lintNode('200', '<blockquote><p>domain names (such as microsoft.com) has been commodified. Formerly the state-owned National Science Foundation was in control.</p></blockquote>'),
    ]);
    expect(detectors($r))->toBe(['fragment_blockquote']);
});

it('leaves a quotation introduced by a finished lead-in alone', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Daya Thussu notes a telling paradox in the interview, one worth quoting at length:</p>'),
        lintNode('200', '<blockquote><p>Indira Gandhi was the prime minister of India and she had imposed a state of emergency.</p></blockquote>'),
    ]);
    expect(detectors($r))->toBe([]);
});

it('does not read URL, e-mail or glossary lines as split sentences', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Department of Culture and Creative Industries, City University London marisol.sandoval@city.ac.uk</p>'),
        lintNode('200', '<p>http://www.city.ac.uk/arts-social-sciences/academic-staff-profiles/culture-and-creative-industries</p>'),
        lintNode('300', '<p>vk: value of resource number k within the network of all actors</p>'),
        lintNode('400', '<p>xki: interest of actor i in resource k within the network of all actors</p>'),
    ]);
    expect(detectors($r))->toBe([]);
});

it('flags a footnote whose OCR copy stayed in the body (7fa30289 note 7)', function () {
    $def = 'Marx formulated the general law of capitalistic accumulation in the following words';
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>an automatic tendency of absolute impoverishment<sup class="footnote-ref" fn-count-id="7" id="Fn7">7</sup> because</p>'),
        lintNode('200', "<p>7 {$def}: “The greater the social wealth…”</p>"),
    ], ['Fn7' => $def . ': “The greater the social wealth…”']);
    expect(detectors($r))->toBe(['body_footnote_twin']);
});

it('reports orphaned and missing definitions against the footnotes table', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Text with a marker<sup class="footnote-ref" fn-count-id="1" id="Fn1">1</sup> and one without a def<sup class="footnote-ref" fn-count-id="2" id="Fn2">2</sup>.</p>'),
    ], ['Fn1' => 'First note.', 'Fn5' => 'It is telling that according to the official website of UNESCO (2016)…']);
    expect(detectors($r))->toEqualCanonicalizing(['orphan_definition', 'missing_definition']);
});

it('skips the stored Footnotes section and bibliography entries', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<h2>References</h2>'),
        lintNode('200', '<p><a class="bib-entry" id="x"></a>Fuchs, Christian. 2014. Digital Labour and Karl Marx. New York and</p>'),
        lintNode('300', '<p><a class="bib-entry" id="y"></a>london: Routledge, which is a lower-case continuation that is not a bug here.</p>'),
        lintNode('400', '<h2><a id="footnotes"></a>Footnotes</h2>'),
        lintNode('500', '<p><a fn-count-id="3" id="Fn3"></a>[^3]: This model of social self-organization was first introduced in</p>'),
        lintNode('600', '<p>elaborated in a number of further works, the definition continues lower-case here.</p>'),
    ], []);
    expect(detectors($r))->toBe([]);
});

it('flags heading shapes: lost marker digit, list lead-in colon, paragraph promoted', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<h2>1. Introduction1</h2>'),
        lintNode('200', '<h2>1. Introduction<sup class="footnote-ref" fn-count-id="1" id="Fn1">1</sup></h2>'),
        lintNode('300', '<h2>Aspects of emergence are:</h2>'),
        lintNode('400', '<h2>References:</h2>'),
        lintNode('500', '<h2>' . str_repeat('A sentence that goes on ', 8) . '</h2>'),
        lintNode('600', '<h1>' . str_repeat('A long article title is fine ', 8) . '</h1>'),
    ], ['Fn1' => 'An earlier version.']);
    expect(detectors($r))->toBe(['glued_heading_digit', 'colon_heading', 'long_heading']);
});

it('finds page chrome repeated across a journal, never bibliography tails or headings', function () {
    $lint = new ConversionLint;
    $cands = [];
    foreach (['a', 'b', 'c'] as $book) {
        $front = array_map(fn ($i) => lintNode((string) $i, "<p>Front matter line {$i} of book {$book}, which is skipped.</p>"), range(1, 10));
        $res = $lint->lintBook([
            ...$front,
            lintNode('90', '<p>Christian Fuchs</p>'),
            lintNode('100', '<h2>Conclusion</h2>'),
            lintNode('200', '<p>Body text that ends a paragraph properly. © Vienna University of Technology 2003.</p>'),
            lintNode('300', '<h2>References</h2>'),
            lintNode('400', '<p><a class="bib-entry" id="z"></a>Harvey, David. 2005. A Brief History of Neoliberalism. London: Verso.</p>'),
        ], []);
        $cands[$book] = $res['chrome_candidates'];
    }
    $leaks = $lint->chromeLeaks($cands);
    expect(array_keys($leaks))->toBe(['a', 'b', 'c'])
        ->and($leaks['a'])->toBe(['© Vienna University of Technology ####.']);
});

it('keys findings by excerpt so a reconvert (new node ids) compares cleanly', function () {
    $f = ['detector' => 'split_sentence', 'startLine' => '100', 'excerpt' => 'Some  Text'];
    $g = ['detector' => 'split_sentence', 'startLine' => '9900', 'excerpt' => 'some text'];
    expect(ConversionLint::key($f))->toBe(ConversionLint::key($g));
});

it('does not read a lettered list as a sentence cut in two (27e44104)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>a) an abstraction from the physical properties of goods (their use-values),</p>'),
        lintNode('200', '<p>b) an abstraction from single labour activities so that social relations between commodities in exchange are established,</p>'),
        lintNode('300', '<p>(c) an abstraction from simple labour activities to more complex tasks, which is the third,</p>'),
        lintNode('400', '<p>iv. an abstraction from concrete labour altogether, and that is where the list ends.</p>'),
    ]);
    expect(detectors($r))->toBe([]);
});

it('locates an orphaned definition whose stored node has no anchor, by its text', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Body text with no markers at all, ending properly.</p>'),
        lintNode('400', '<h2><a id="footnotes"></a>Footnotes</h2>'),
        lintNode('500', '<p>[^1]: A note that somebody points to, in principle.</p>'),
        lintNode('600', '<p>[^2]: http://www.example.org/working-papers/2012/a-long-address</p>'),
    ], ['Fn2' => 'http://www.example.org/working-papers/2012/a-long-address']);
    expect($r['findings'][0]['detector'])->toBe('orphan_definition')
        ->and($r['findings'][0]['startLine'])->toBe('600');
});

it('lands an orphan kept only in the footnotes table beside its nearest linked neighbour', function () {
    // The HTML/EPUB lanes (marxists.org) store no definition node: nothing to land on but the
    // markers. Ids are minted in document order (Fn<ms>_<base36 counter>).
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>First<sup class="footnote-ref" fn-count-id="1" id="Fn1764000000000_0001">1</sup> point.</p>'),
        lintNode('200', '<p>Second point, whose marker was lost.</p>'),
        lintNode('300', '<p>Third<sup class="footnote-ref" fn-count-id="3" id="Fn1764000000000_0003">3</sup> point.</p>'),
    ], [
        'Fn1764000000000_0003' => 'Note three.',
        'Fn1764000000000_0002' => 'Marx and Engels, The Holy Family, Moscow, 1958, p. 110.',
        'Fn1764000000000_0001' => 'Note one.',
        'Fn1764000000000_0000' => 'An orphan before every linked note.',
    ]);
    $byExcerpt = array_column($r['findings'], null, 'excerpt');
    expect($byExcerpt['Marx and Engels, The Holy Family, Moscow, 1958, p. 110.'])
        ->toMatchArray(['detector' => 'orphan_definition', 'startLine' => '100', 'near' => true])
        // nothing linked before it: the nearest one after
        ->and($byExcerpt['An orphan before every linked note.']['startLine'])->toBe('100');
});

it('leaves an orphan unjumpable when its id says nothing about order', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Text<sup class="footnote-ref" fn-count-id="1" id="Fn1">1</sup>.</p>'),
    ], ['Fn1' => 'Linked.', 'Fn5' => 'Orphan with a hand-made id.']);
    expect($r['findings'][0]['startLine'])->toBe('')
        ->and($r['findings'][0])->not->toHaveKey('near');
});

it('ends the definitions section at the next heading (9d0400c9)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Early text.</p>'),
        lintNode('200', '<h2><a id="footnotes"></a>Footnotes</h2>'),
        lintNode('300', '<p><a fn-count-id="5" id="Fn5"></a>[^5]: A note stranded mid-article.</p>'),
        lintNode('400', '<h3>3.3. The next section</h3>'),
        lintNode('500', '<p>Body text that calls a note<sup class="footnote-ref" fn-count-id="6" id="Fn6">6</sup> after the stray heading.</p>'),
        lintNode('600', '<p><a fn-count-id="6" id="Fn6"></a>[^6]: The note it calls.</p>'),
    ], ['Fn6' => 'The note it calls.']);
    expect(detectors($r))->toBe([]);
});

it('ends a mid-article definitions block at the first body paragraph that calls a note (f04989d6)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Early text calling a note<sup class="footnote-ref" fn-count-id="4" id="Fn4">4</sup> properly.</p>'),
        lintNode('200', '<h2><a id="footnotes"></a>Footnotes</h2>'),
        lintNode('300', '<p><a fn-count-id="4" id="Fn4"></a>[^4]: The note of the first section.</p>'),
        lintNode('400', '<p>The article simply carries on, with no heading, and calls another<sup class="footnote-ref" fn-count-id="10" id="Fn10">10</sup> note.</p>'),
        lintNode('900', '<p><a fn-count-id="10" id="Fn10"></a>[^10]: The later note it calls.</p>'),
    ], ['Fn4' => 'The note of the first section.', 'Fn10' => 'The later note it calls.']);
    expect(detectors($r))->toBe([]);
});

it('files an orphan the PDF has no marker for under its own unscored detector', function () {
    $nodes = [
        lintNode('100', '<p>Body text with no markers at all, ending properly.</p>'),
        lintNode('400', '<h2><a id="footnotes"></a>Footnotes</h2>'),
        lintNode('500', '<p>[^1]: A note whose marker the print never carried.</p>'),
        lintNode('600', '<p>[^2]: A note whose marker is in the PDF text.</p>'),
    ];
    $notes = ['Fn1' => 'A note whose marker the print never carried.', 'Fn2' => 'A note whose marker is in the PDF text.'];
    $verdicts = [
        ConversionLint::verdictHead($notes['Fn1']) => 'no_marker_in_layer',
        ConversionLint::verdictHead($notes['Fn2']) => 'marker_in_layer',
    ];
    $r = (new ConversionLint)->lintBook($nodes, $notes, ['unlinked' => $verdicts]);
    expect(detectors($r))->toBe(['orphan_unrecoverable', 'orphan_definition'])
        ->and(ConversionLint::score(['orphan_unrecoverable' => 9]))->toBe(0);
    // with no verdict on file every orphan is worth a look
    expect(detectors((new ConversionLint)->lintBook($nodes, $notes)))->toBe(['orphan_definition', 'orphan_definition']);
});

it('does not read a letter-keyed table legend as split sentences (294c2019)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Table 2: Distribution of the use of Marx\'s name in the main text of the articles</p>'),
        lintNode('200', '<p>a Provides a discussion using Marx\'s ideas throughout the article</p>'),
        lintNode('300', '<p>b The whole article is dedicated to Marx, to Marxist views and analysis</p>'),
        lintNode('400', '<p>c Uses Marx to provide a Marxist analysis of class, exploitation and media</p>'),
    ]);
    expect(detectors($r))->toBe([]);
    // a lone "a" + capital is still a fragment
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>The whole article, the author says, is in the end an attempt to give</p>'),
        lintNode('200', '<p>a Marxist analysis of class, of exploitation and of the media in general.</p>'),
    ]);
    expect(detectors($r))->toBe(['split_sentence']);
});

it('does not call a numbered section title a paragraph promoted to a heading (27e44104)', function () {
    $long = 'Are People who Argue for an Alternative Concept of Work Stalinist Labour Fetishists? Why We Need to Repeat William Morris and Herbert Marcuse in the Digital Labour Debate, Again and Again.';
    $r = (new ConversionLint)->lintBook([lintNode('100', "<h2>4.3. {$long}</h2>"), lintNode('200', "<h2>{$long}</h2>")]);
    expect(array_column($r['findings'], 'startLine'))->toBe(['200']);
});

it('counts copies of one text once when deciding what is page chrome (8d829795 / 161d0385)', function () {
    $lint = new ConversionLint;
    $sentences = [];
    foreach (range(1, 6) as $n) {
        $sentences[] = "Academic labour is a specific historical form of academic work, sentence {$n}.";
    }
    $copy = array_fill_keys($sentences, 1);
    $leaks = $lint->chromeLeaksFromCounts([
        'lane_a' => $copy + ['tripleC 16(1): 1-20' => 1],
        'lane_b' => $copy + ['tripleC 16(1): 1-20' => 1],
        'lane_c' => $copy,
        'other_1' => ['tripleC 16(1): 1-20' => 1],
        'other_2' => ['tripleC 16(1): 1-20' => 1],
    ]);
    expect($leaks['lane_a'] ?? [])->toBe(['tripleC 16(1): 1-20'])
        ->and($leaks['lane_c'] ?? [])->toBe([]);
});

it('does not call a quotation that completes its lead-in sentence a fragment when the PDF indents it (bd7c450b)', function () {
    $nodes = [
        lintNode('100', '<p>This has also shaped the conception of society. Society, in this sense, is defined as a</p>'),
        lintNode('200', '<blockquote>specific, historically concrete system of societal relations that is shaped by principles and that humans enter.</blockquote>'),
    ];
    expect(detectors((new ConversionLint)->lintBook($nodes)))->toBe(['fragment_blockquote']);
    $evidence = ['quote_blocks' => ['specifichistoricallyconcretesystemofsocietalrelationsthatisshap']];
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $evidence)))->toBe([]);
});

it('does not flag a colon heading the PDF sets in a heading type style (db2d8fb7)', function () {
    $nodes = [
        lintNode('100', '<h2>Beauty as a principle of society:</h2>'),
        lintNode('200', '<p>What we can learn from Morris is the importance of beauty.</p>'),
        lintNode('300', '<h2>Available functions:</h2>'),
    ];
    $r = (new ConversionLint)->lintBook($nodes, null, ['heading_lines' => ['beautyasaprincipleofsociety']]);
    expect(array_column($r['findings'], 'startLine'))->toBe(['300']);
});

it('does not call a cited block quotation a fragment when no indentation record covers it (90556e72)', function () {
    $leadInNamesSource = [
        lintNode('100', '<p>Roger Griffin takes an approach on Trump that is comparable to the one by Paxton. Griffin (1993, 44) defines fascism as</p>'),
        lintNode('200', '<blockquote>a genus of political ideology whose mythic core in its various permutations is a palingenetic form of populist ultra-nationalism.</blockquote>'),
    ];
    $blockClosesOnSource = [
        lintNode('100', '<p>He ranks them among the inferior classes" (2000, 29-30). Furthermore, the word people signals</p>'),
        lintNode('200', '<blockquote>a dialectical oscillation between on the one hand, the People as a whole and as an integral body politic, and on the other the subset of the excluded (Agamben 2000, 31).</blockquote>'),
    ];
    $bareFragment = [
        lintNode('100', '<p>Alternative voices are less heard or read on the Internet than Mainstream ones. The assignment of</p>'),
        lintNode('200', '<blockquote>domain names (such as microsoft.com) has been commodified, which favours large corporate actors.</blockquote>'),
    ];

    expect(detectors((new ConversionLint)->lintBook($leadInNamesSource)))->toBe([]);
    expect(detectors((new ConversionLint)->lintBook($blockClosesOnSource)))->toBe([]);
    expect(detectors((new ConversionLint)->lintBook($bareFragment)))->toBe(['fragment_blockquote']);
});

it('does not flag a long heading that is one of a series (2b51bc20)', function () {
    $long = str_repeat('The circumstance that the award exists brings up the question of what critical studies are about. ', 2);
    $nodes = [lintNode('100', '<h1>Critical Media and Communication Studies Today</h1>')];
    foreach ([1, 2, 3, 4] as $n) {
        $nodes[] = lintNode((string) (100 + $n * 100), '<h2>Discussion Turn '.$n.' (Christian Fuchs): "'.($n === 2 ? $long : 'Short.').'"</h2>');
        $nodes[] = lintNode((string) (150 + $n * 100), '<p>Body text of the turn follows here in full sentences.</p>');
    }
    expect(detectors((new ConversionLint)->lintBook($nodes)))->toBe([]);

    $alone = [
        lintNode('100', '<h1>Title</h1>'),
        lintNode('200', '<h2>'.$long.'</h2>'),
        lintNode('300', '<p>Body text follows here in full sentences.</p>'),
    ];
    expect(detectors((new ConversionLint)->lintBook($alone)))->toBe(['long_heading']);
});

it('flags a note that still carries its own marker, in the text and in the popup (theories of surplus-value)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>his<sup class="footnote-ref" fn-count-id="****" id="Fn1">****</sup> product, and more<sup class="footnote-ref" fn-count-id="*" id="Fn2">*</sup>.</p>'),
        lintNode('200', '<p>[****] <a href="#r4" id="d4">****</a> In the manuscript: “the”.</p>'),
        lintNode('300', '<p>[**] <a href="#r5" id="d5">+*</a> Unproductive.</p>'),
        // Clean notes, and prose that merely begins with a bracketed number, are left alone.
        lintNode('400', '<p role="doc-footnote">[*] In the manuscript: “return”.</p>'),
        lintNode('500', '<p>[1] 1 January 1917 was the date of the letter in question here.</p>'),
    ], ['Fn1' => '<p>**** In the manuscript: “the”.</p>', 'Fn2' => '<p>In the manuscript: “return”.</p>']);

    expect(detectors($r))->toBe(['note_keeps_marker', 'note_keeps_marker', 'note_keeps_marker'])
        ->and(array_column($r['findings'], 'startLine'))->toBe(['200', '300', '100']);
});

it('reads what an unrecognised note marker is left as: a marker-shaped link, or a bare raised number', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Economists and socialists <a href="#p011-2" id="p011-2b">[*1]</a> are in agreement on one point.</p>'),
        lintNode('200', '<p>The apologetic accounts of profit.<sup>29</sup> This something given for the profit.</p>'),
        // Ordinary links, converted markers, fractions and indexed symbols are none of these.
        lintNode('300', '<p>See <a href="#chapter-2">the second chapter</a> and <a href="https://example.org/a">a</a>.</p>'),
        lintNode('400', '<p><a id="chapter-2"></a>A claim<sup class="footnote-ref" fn-count-id="1" id="Fn1">1</sup> that is linked properly here.</p>'),
        lintNode('500', '<p>About <sup>1</sup>/<sub>3</sub> of the spheres K<sup>1</sup>—K<sup>18</sup>, and 10<sup>2</sup> more.</p>'),
        lintNode('600', '<p>As <a class="in-text-citation" href="#bib1">12</a> has shown at some length already.</p>'),
        // A contents list in one paragraph: each line a numbered link, a full stop, a title.
        lintNode('700', '<p><a href="#s1">1</a>. Measures for the Working Class<br/> <a href="#s2">2</a>. Measures for the Middle Classes<br/> <a href="#s3">3</a>. General Measures</p>'),
    ], ['Fn1' => '<p>The note.</p>']);

    expect(detectors($r))->toBe(['unconverted_note_link', 'bare_superscript_number'])
        ->and(array_column($r['findings'], 'startLine'))->toBe(['100', '200']);
});

// --- 2026-11-26 batch ------------------------------------------------------------------------

it('knows a reference list under a German or French heading (3f41208b)', function () {
    $lint = new ConversionLint;
    $front = array_map(fn ($i) => lintNode((string) $i, "<p>Front matter line {$i}, which is skipped.</p>"), range(1, 10));
    foreach (['Literatur', 'Références', 'Bibliographie'] as $heading) {
        $res = $lint->lintBook([
            ...$front,
            lintNode('300', "<h1>{$heading}</h1>"),
            lintNode('400', '<p>Habermas, Jürgen. 1992. Faktizität und Geltung. Frankfurt am Main: Suhrkamp.</p>'),
            lintNode('500', '<p>Neumann, Franz L. 1978. Wirtschaft, Staat, Demokratie. Frankfurt am Main: Suhrkamp.</p>'),
        ], []);
        expect($res['chrome_candidates'])->toBe([]);
    }
});

it('does not call a sentence split when it runs through an uncaptioned display (df532d32)', function () {
    $through = [
        lintNode('100', '<p>A subobject classifier is essentially a generalized set of truth values such that the diagram of the form</p>'),
        lintNode('200', '<img id="200" src="/x/media/img-3.jpeg" alt="img-3.jpeg"/>'),
        lintNode('300', '<p>is a pullback. This time D is the denotator (name), A and C are two individual cases.</p>'),
    ];
    $floated = [
        lintNode('100', '<p>For example, when a character kills a monster this action must be communicated back by the server to all the other</p>'),
        lintNode('200', '<img id="200" src="/x/media/img-2.jpeg" alt="img-2.jpeg"/>'),
        lintNode('300', '<p>clients. In addition, because the server must validate all the requests, it can deny them.</p>'),
        lintNode('400', '<p>Figure 3: An example of a character killing monsters</p>'),
    ];

    expect(detectors((new ConversionLint)->lintBook($through)))->toBe([]);
    expect(detectors((new ConversionLint)->lintBook($floated)))->toBe(['split_sentence']);
});

it('flags an ordinary in-page link whose target is in no node, never one that lands', function () {
    // Grundrisse: the section anchor stood between two blocks and was dropped on the way in.
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p><a href="#p001-loc2">(2) General relation between production, distribution</a> and <a href="#p001-loc3">(3) The method</a></p>'),
        lintNode('200', '<h3><a id="p001-loc3"></a>(3) THE METHOD OF POLITICAL ECONOMY</h3>'),
        lintNode('300', '<p>As Smith argues (<a href="#smith1776" class="in-text-citation">1776</a>; <a href="#turney2017">2017</a>), wealth grows.</p>'),
    ]);
    expect(detectors($r))->toBe(['dead_internal_link']);
    expect($r['findings'][0]['excerpt'])->toContain('#p001-loc2');
});

// ── "The source prints it this way" ──
// A born-digital source has its own structure. Where it shows the same shape the lint is
// reading, the finding is the source's: listed with cause `source`, counted under its own key
// and never scored. With no source witness (a PDF) every finding stands, as before.

function witness(string $html): array
{
    $source = ['blocks' => [], 'headings' => [], 'bare_sups' => [], 'quotes' => []];
    \App\Services\Conversion\SourceWitness::read($html, $source);

    return ['source' => $source];
}

it('attributes a split sentence to the source when the source starts a block there (the civil war in france)', function () {
    $nodes = [
        lintNode('100', '<p id="100">Jules Favre had, by a most complicated concatenation of daring forgeries, contrived to grasp in the name of his</p>'),
        lintNode('200', '<p id="200">bastards, a large succession that made him a rich man and that the connivance only of the tribunals saved him.</p>'),
    ];
    $sourceSplit = witness('<p>…contrived to grasp in the name of his</p>' . "\n" . '<p>bastards, a large succession that made him a rich man and that the connivance only of the tribunals saved him.</p>');
    $sourceWhole = witness('<p>…contrived to grasp in the name of his bastards, a large succession that made him a rich man.</p>');

    $theirs = (new ConversionLint)->lintBook($nodes, null, $sourceSplit)['findings'];
    expect($theirs[0]['detector'])->toBe('split_sentence');
    expect($theirs[0]['cause'])->toBe('source');
    expect(ConversionLint::counts($theirs))->toBe(['split_sentence@source' => 1]);
    expect(ConversionLint::score(ConversionLint::counts($theirs)))->toBe(0);

    // The source holds it as ONE paragraph: the converter cut it, and that is ours.
    $ours = (new ConversionLint)->lintBook($nodes, null, $sourceWhole)['findings'];
    expect($ours[0])->not->toHaveKey('cause');
    expect(ConversionLint::score(ConversionLint::counts($ours)))->toBe(2);

    // No witness at all (a PDF): the finding stands.
    expect((new ConversionLint)->lintBook($nodes)['findings'][0])->not->toHaveKey('cause');
});

it('matches a source block through a note marker the book renumbered (capital, the piece-wage fraction)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p id="100">In piece-wages the quality of this labour was determined, not as with time-wages, by the fraction</p>'),
        lintNode('200', '<p id="200">but by the capacity for work of the producer.<sup class="footnote-ref" fn-count-id="402" id="Fn1_a">402</sup></p>'),
    ], null, witness('<p class="fst">but by the capacity for work of the producer. <sup class="enote"><a href="#n1">[1]</a></sup></p>'));
    expect($r['findings'][0]['cause'] ?? null)->toBe('source');
});

it('does not flag a long or colon heading the source itself marks as a heading (the grundrisse)', function () {
    $long = 'Capital and labour. Exchange value and use value for exchange value. – Money and its use value (labour) in this relation, capital. Self-multiplication of value is its only movement. – The phrase that no capitalist will employ his capital without drawing a gain from it.';
    $nodes = [
        lintNode('100', '<h2 id="100">Notebook II</h2>'),
        lintNode('200', "<h5 id=\"200\"><em>{$long}</em></h5>"),
        lintNode('300', '<h4 id="300">Resolved :</h4>'),
    ];
    expect(detectors((new ConversionLint)->lintBook($nodes)))->toBe(['long_heading', 'colon_heading']);
    expect(detectors((new ConversionLint)->lintBook($nodes, null, witness("<h5><em>{$long}</em></h5><h4>Resolved :</h4>"))))->toBe([]);
    // A paragraph the CONVERTER promoted is still caught: the source has it as a paragraph.
    expect(detectors((new ConversionLint)->lintBook($nodes, null, witness("<p>{$long}</p><p>Resolved :</p>"))))
        ->toBe(['long_heading', 'colon_heading']);
});

it('reads a raised number in a formula as an exponent, not a note marker (2026-12-13)', function () {
    $r = (new ConversionLint)->lintBook([
        // Marx's Mathematical Manuscripts and Dialectics of Nature: every one of these is maths.
        lintNode('100', '<p id="100">For example, if we have <i>(x + h)<sup>4</sup></i>, where the multiplier is <i>(Δx)<sup>0</sup> = 1</i>.</p>'),
        lintNode('200', '<p id="200">And since the latter neglects 3xdx<sup>2</sup>+dx<sup>3</sup>, it makes no difference.</p>'),
        // …while a raised number after a word's full stop, in the same paragraph as a formula, still is one.
        lintNode('300', '<p id="300">The term <i>(x + h)<sup>4</sup></i> returns in the chapter on profit.<sup>29</sup> This something given.</p>'),
    ], []);

    expect(detectors($r))->toBe(['bare_superscript_number'])
        ->and(array_column($r['findings'], 'startLine'))->toBe(['300']);
});

it('attributes a bare raised number to the source when the source never linked it (theories of surplus-value)', function () {
    $nodes = [lintNode('100', '<p id="100">We shall return to this in the chapter on the apologetic accounts of profit.<sup>29</sup> This something given for the profits.</p>')];
    $r = (new ConversionLint)->lintBook($nodes, null, witness('<p>…in the chapter on the apologetic' . "\n" . 'accounts of profit.<sup class="ratio">29</sup>  This something</p>'));
    expect($r['findings'][0]['detector'])->toBe('bare_superscript_number');
    expect($r['findings'][0]['cause'])->toBe('source');

    // The source LINKED it and the link was lost on the way in: ours.
    $r = (new ConversionLint)->lintBook($nodes, null, witness('<p>…accounts of profit.<sup><a href="#n29">29</a></sup> This</p>'));
    expect($r['findings'][0])->not->toHaveKey('cause');
});

it('reads a numbered link that lands on a heading as a contents entry, however it is punctuated (the civil war in france)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p id="100"><a href="#d2s3">3</a>) The Rural Assembly<br/>[There is no section 4.] <br/><a href="#d2s5">5</a> Opening of the Civil War<br/><a href="#d2s6">6</a> The Commune</p>'),
        lintNode('200', '<h3 id="200"><a id="d2s3"></a>3) The Rural Assembly</h3>'),
        lintNode('300', '<h3 id="300"><a id="d2s5"></a>5) Opening of the Civil War</h3>'),
        lintNode('400', '<h3 id="400"><a id="d2s6"></a>6) The Commune</h3>'),
        // …while the same shape pointing at a paragraph is still a marker nobody converted.
        lintNode('500', '<p id="500">A claim about the Commune <a href="#n7">7</a> and its measures.</p>'),
        lintNode('600', '<p id="600"><a id="n7"></a>Seventh note text.</p>'),
    ]);
    expect(array_column($r['findings'], 'startLine', 'detector'))->toBe(['unconverted_note_link' => '500']);
});

it('does not read letter salutations, provenance lines or editors\' notes as page chrome (letters of marx and engels)', function () {
    $letter = fn (int $n, string $to) => [
        lintNode("{$n}00", "<h3 id=\"{$n}00\">Marx to Engels, letter {$n}</h3>"),
        lintNode("{$n}01", "<p id=\"{$n}01\">Source: Marx Engels On Literature and Art, Progress Publishers, 1976; Transcribed: by Andy Blunden;</p>"),
        lintNode("{$n}02", "<p id=\"{$n}02\">First published: in Der Briefwechsel zwischen F. Engels und K. Marx, Stuttgart, 1913.</p>"),
        lintNode("{$n}03", "<p id=\"{$n}03\">{$to}</p>"),
        lintNode("{$n}04", "<p id=\"{$n}04\">" . str_repeat(chr(87 + $n), 6) . " is how this letter opens, with a body of its own that repeats nowhere else in the volume.</p>"),
        lintNode("{$n}05", '<p id="' . $n . '05">Yours fraternally,</p>'),
        lintNode("{$n}06", "<p id=\"{$n}06\">In the manuscript: “the”.—Ed.</p>"),
        lintNode("{$n}07", "<p id=\"{$n}07\">Scanned and prepared for the Marxist Internet Archive by Paul Flewers.</p>"),
        // A real running head keeps firing beside them.
        lintNode("{$n}08", "<p id=\"{$n}08\">© Vienna University of Technology 2003.</p>"),
    ];
    $lint = new ConversionLint;
    $nodes = array_merge([lintNode('1', '<h1 id="1">Letters</h1>')],
        ...array_map(fn ($n) => $letter($n, 'Dear Engels,'), range(10, 14)));
    $leaks = $lint->chromeLeaks(['letters' => $lint->lintBook($nodes)['chrome_candidates']]);
    expect(array_values(array_unique($leaks['letters'] ?? [])))->toBe(['© Vienna University of Technology ####.']);
});

it('does not read a transcript\'s speaker lines, a plain short sentence or a numbered Ibid as page chrome (marxists.org shelf)', function () {
    // The Case of Leon Trotsky (the Dewey Commission hearings): "TROTSKY: Yes.", "GOLDMAN: When?" repeat
    // down a transcript by nature; "That is all." is a sentence; "[12] Ibid., 34." is a citation behind
    // its note number. Together most of the shelf's "page header/footer" findings (2026-12-07).
    $session = fn (int $n) => [
        lintNode("{$n}01", "<p id=\"{$n}01\">TROTSKY: Yes.</p>"),
        lintNode("{$n}02", "<p id=\"{$n}02\">GOLDMAN: When was that?</p>"),
        lintNode("{$n}03", "<p id=\"{$n}03\">GOLDMAN (reading): The resolution of the Fifteenth Congress, session {$n}.</p>"),
        lintNode("{$n}04", "<p id=\"{$n}04\">That is all.</p>"),
        lintNode("{$n}05", "<p id=\"{$n}05\">[12] Ibid., 34.</p>"),
        lintNode("{$n}06", "<p id=\"{$n}06\">" . str_repeat(chr(87 + $n), 6) . " is a line of testimony of its own that repeats nowhere else in the hearings.</p>"),
        // A real running head keeps firing beside them.
        lintNode("{$n}08", "<p id=\"{$n}08\">© Vienna University of Technology 2003.</p>"),
    ];
    $lint = new ConversionLint;
    $nodes = array_merge([lintNode('1', '<h1 id="1">Hearings</h1>')], ...array_map($session, range(10, 14)));
    $leaks = $lint->chromeLeaks(['hearings' => $lint->lintBook($nodes)['chrome_candidates']]);
    expect(array_values(array_unique($leaks['hearings'] ?? [])))->toBe(['© Vienna University of Technology ####.']);
});

it('reports what the converter found against the PDF: a wrong note, a far note, lost text', function () {
    $nodes = [
        lintNode('100', '<p>An opening paragraph that ends as it should.</p>'),
        lintNode('200', '<p>The most populous minority in the country, contrary to smaller minorities, is absent.</p>'),
        lintNode('300', '<p>They act as visual props for practices of remembrance and celebration.</p>'),
    ];
    $integrity = [
        'wrong_note' => [['number' => 8, 'context' => 'the most populous minority in the country,',
            'marker_printed' => 10, 'note_printed' => 8, 'note' => 'http://www.flickr.com/photos/x']],
        'far_from_note' => [['number' => 8, 'context' => 'the most populous minority in the country,',
            'marker_page' => 4, 'note_page' => 2, 'note' => 'http://www.flickr.com/photos/x']],
        'out_of_order' => [['number' => 3, 'after' => 9, 'context' => 'words found in no paragraph of this book']],
        'lost_text' => [['page' => 6, 'chars' => 400, 'before' => 'practices of remembrance and celebration.',
            'excerpt' => 'A paragraph the page prints and the book does not hold.']],
    ];
    $r = (new ConversionLint)->lintBook($nodes, [], ['integrity' => $integrity]);
    expect(detectors($r))->toBe(['wrong_note_link', 'marker_far_from_note', 'marker_out_of_order', 'lost_text']);
    $at = array_column($r['findings'], 'startLine', 'detector');
    // each lands on the paragraph holding the words recorded beside it; unfindable words fall
    // back to the first paragraph rather than dropping the finding
    expect($at)->toBe(['wrong_note_link' => '200', 'marker_far_from_note' => '200',
        'marker_out_of_order' => '100', 'lost_text' => '300']);
    expect($r['findings'][0]['excerpt'])->toContain('the PDF prints 10 here')
        ->and($r['findings'][3]['excerpt'])->toContain('PDF page 7');
    // a wrong link outweighs every shape-based finding
    expect(ConversionLint::score(['wrong_note_link' => 1]))->toBeGreaterThan(ConversionLint::score(['body_footnote_twin' => 1]));
    // …and a book converted before the checks existed reports nothing new
    expect(detectors((new ConversionLint)->lintBook($nodes, [])))->toBe([]);
});

it('does not read an author byline\'s affiliation numbers as lost note markers', function () {
    $nodes = [
        lintNode('100', '<h1>Communicative Informatics</h1>'),
        lintNode('200', '<p>Linda M. Gallant<sup>1</sup> &amp; Gloria M. Boone<sup>2</sup></p>'),
        lintNode('300', '<p><sup>1</sup> Linda_Gallant@emerson.edu <sup>2</sup> gboone@suffolk.edu</p>'),
        lintNode('400', '<p>Abstract: Communicative informatics reflects the interactive complexity.</p>'),
    ];
    expect(detectors((new ConversionLint)->lintBook($nodes, [])))->toBe([]);
    // the same raised number in the body is still worth a look
    $body = array_merge($nodes, array_map(fn ($k) => lintNode((string) (500 + $k), '<p>Filler paragraph that ends properly.</p>'), range(1, 10)),
        [lintNode('900', '<p>An account of profit.<sup>29</sup> This goes on.</p>')]);
    expect(detectors((new ConversionLint)->lintBook($body, [])))->toBe(['bare_superscript_number']);
});

it('flags words deleted with their link, in the body and inside a note (marxists.org, 2026-12-06)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>The Stuttgart Conference took place in 1907<sup class="footnote-ref" fn-count-id="48" id="Fn48">48</sup>, and the Basle Conference in 1912.</p>'),
        lintNode('200', '<p><strong>, Helmuth von, General (The Younger) (1848–1916):</strong> Nephew of the Elder Moltke.</p>'),
        lintNode('300', '<p>The Greek word “marble” (see ) is a mistranslation based on the Hebrew.</p>'),
    ], ['Fn48' => '<p>The Stuttgart Conference took place in 1907, (See ): the Copenhagen Conference in 1910.</p>']);
    expect(array_count_values(detectors($r))['lost_link_text'] ?? 0)->toBe(3);
});

it('leaves a parenthesis that holds words, and a sentence that continues after a comma, alone', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>The Greek word “marble” (see textual note <i>a</i>) is a mistranslation, as Moltke said.</p>'),
        lintNode('200', '<p>He wrote f(x) and then g() in his notebook, which is how the draft reads.</p>'),
    ]);
    expect(detectors($r))->not->toContain('lost_link_text');
});

it('flags a word used as a note marker, in the body or as a printed note label', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>The breed of the Karageorgevitch<sup class="footnote-ref" fn-count-id="Karageorgevitch" id="FnK">[Karageorgevitch]</sup>es or the crimes of the Czar.</p>'),
        lintNode('200', '<p role="doc-footnote">[Karageorgevitch] Karageorgevitch: The ruling family of Serbia.</p>'),
        lintNode('300', '<p>[Marginal note by Marx:] With the philosophers pre-existence of the class.</p>'),
        lintNode('400', '<p>Prisoners only dangerless!<sup class="footnote-ref" fn-count-id="aj" id="FnAj">aj</sup> What Paris will no longer stand.</p>'),
    ], ['FnK' => 'The ruling family of Serbia.', 'FnAj' => 'dangerless: harmless.']);
    expect(array_count_values(detectors($r))['word_marker'] ?? 0)->toBe(2);
});

it('does not call a roman-numeral note or a page\'s single [note] a word marker (marxists.org, 2026-12-08)', function () {
    // Draper numbers his own notes I, II … XIV beside the editors' 1, 2 …; MIA marks a page's one note
    // "[note]" (Letters of Marx and Engels). The reader renumbers both by position.
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Engels explained to a feminist<sup class="footnote-ref" fn-count-id="[XIII]" id="FnX">[XIII]</sup>: equal wages.</p>'),
        lintNode('200', '<p>The second time as rotten farce<sup class="footnote-ref" fn-count-id="[note]" id="FnN">[note]</sup>, Caussidière for Danton.</p>'),
        lintNode('300', '<p role="doc-footnote">[XIV] Engels liked to quote Ernest Renan.</p>'),
        lintNode('400', '<p>The breed of the Karageorgevitch<sup class="footnote-ref" fn-count-id="Karageorgevitch" id="FnK">[Karageorgevitch]</sup>es.</p>'),
    ], ['FnX' => 'This was Gertrud Guillaume-Schack.', 'FnN' => 'Referring to Hegel.', 'FnK' => 'The ruling family of Serbia.']);
    expect(array_count_values(detectors($r))['word_marker'] ?? 0)->toBe(1);       // only the name
});

it('does not list a quotation blockquote the source sets as a blockquote (connolly, labour, nationality and religion)', function () {
    // Stored as `<blockquote><p>observe…`: keyed after the first tag alone, the opening was empty and
    // the source's own display quotation was charged to the converter. Then it was listed as the
    // source's layout; the maintainer checked it and it is a real quotation (2026-12-11).
    $nodes = [
        lintNode('100', '<p id="100">Bishop Troy, the Catholic Bishop of Ossory, ordered the Catholics of his diocese to</p>'),
        lintNode('200', '<blockquote id="200">' . "\n" . '<p>observe a day’s fast and to humble himself in prayer that they might avert the divine wrath.</p></blockquote>'),
    ];
    $source = witness('<p>…ordered the Catholics of his diocese to</p>' . "\n" . '<blockquote>' . "\n"
        . '<p class="fst">observe a day’s fast and to humble himself in prayer that they might avert the divine wrath.</p></blockquote>');
    $found = (new ConversionLint)->lintBook($nodes, null, $source)['findings'];
    expect(ConversionLint::counts($found))->toBe([]);
});

it('does not read a printed note\'s empty id anchor as its marker still being a link (the communist manifesto)', function () {
    // "[A] A reference to the movement…": the book's label for editors' note A, an empty anchor the
    // source left, then the English word "A". Only a real link (an href) repeating the label is the slip.
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p role="doc-footnote">[A] <a id="p004_p004-197"> </a>' . "\n" . 'A reference to the movement for a reform of the electoral law.</p>'),
        lintNode('200', '<p role="doc-footnote">[B] <a href="#p004_p004-eb2">B</a> In the manuscript: the word is struck out.</p>'),
    ]);
    expect(array_count_values(detectors($r))['note_keeps_marker'] ?? 0)->toBe(1);      // only the linked one
});

it('does not call a note opened only from inside another note an orphan (left-wing communism, note 19)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Such are Horner and Karl Erler,<sup class="footnote-ref" fn-count-id="[*2]" id="FnStar2">[*2]</sup> in Germany.</p>'),
    ], [
        'FnStar2' => '<a fn-count-id="[*2]" id="FnStar2"></a><p>Karl Erler, Kommunistische Arbeiterzeitung,<sup class="footnote-ref" fn-count-id="[19]" id="Fn19">[19]</sup> Hamburg.</p>',
        'Fn19' => '<a fn-count-id="[19]" id="Fn19"></a><p>Kommunistische Arbeiterzeitung—organ of the anarcho-syndicalists.</p>',
        'FnLost' => '<a fn-count-id="[20]" id="FnLost"></a><p>A note nothing opens at all.</p>',
    ]);
    $orphans = array_values(array_filter($r['findings'], fn ($f) => $f['detector'] === 'orphan_definition'));
    expect($orphans)->toHaveCount(1);
    expect($orphans[0]['excerpt'])->toContain('nothing opens');
});

it('names a source style it does not carry over when the source starts a block mid-sentence with it (p.quoteb, draper)', function () {
    // Before p.quoteb was mapped to a blockquote, Draper's quotation read as a sentence cut in two and
    // was filed under "as the source prints it" — unseen. An unmapped class must surface by NAME.
    $nodes = [
        lintNode('100', '<p id="100">In this book the chapter closes with the words of Morgan. Morgan concluded that the family</p>'),
        lintNode('200', '<p id="200">is the creature of the social system, and will reflect its culture and its requirements.</p>'),
    ];
    $styled = witness('<p>…Morgan concluded that the family</p>' . "\n" . '<p class="quotex">is the creature of the social system, and will reflect its culture and its requirements.</p>');
    $found = (new ConversionLint)->lintBook($nodes, null, $styled)['findings'];
    $style = array_values(array_filter($found, fn ($f) => $f['detector'] === 'unmapped_source_style'));
    expect($style)->toHaveCount(1);
    expect($style[0]['excerpt'])->toContain('p.quotex');

    // An ordinary paragraph class ("fst") and an unstyled block are plain layout: nothing to name.
    foreach (['<p class="fst">', '<p>'] as $open) {
        $plain = witness('<p>…Morgan concluded that the family</p>' . "\n" . $open . 'is the creature of the social system, and will reflect its culture and its requirements.</p>');
        $found = (new ConversionLint)->lintBook($nodes, null, $plain)['findings'];
        expect(array_column($found, 'detector'))->not->toContain('unmapped_source_style');
    }
});

it('flags one number opening two different notes, not one note cited twice', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>the commercial stereotype.<sup class="footnote-ref" fn-count-id="23" id="FnA">23</sup> Lessing had been dead for sixty-two years.</p>'),
        lintNode('200', '<p>a later passage<sup class="footnote-ref" fn-count-id="23" id="FnB">23</sup> about Goethe and the Jews.</p>'),
        lintNode('300', '<p>cited once<sup class="footnote-ref" fn-count-id="24" id="FnC">24</sup> and again<sup class="footnote-ref" fn-count-id="24" id="FnC">24</sup>.</p>'),
    ], ['FnA' => 'Waldman: Goethe.', 'FnB' => 'McLellan.', 'FnC' => 'Silberner.']);
    expect(array_count_values(detectors($r))['duplicate_note_number'] ?? 0)->toBe(1);
});

it('reads a note copied for each marker that cites it as ONE note (Trotsky\'s War and the International, 2026-12-09)', function () {
    // "Alsace-Lorraine: See note 9" — the converter gives that in-note marker its own footnote row
    // holding note 9's text. Number 9 then opens two ids, but one note.
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>Revolutions and wars<sup class="footnote-ref" fn-count-id="9" id="Fn9">9</sup> shaped the nation-state.</p>'),
        lintNode('200', '<p>Alsace-Lorraine<sup class="footnote-ref" fn-count-id="24" id="Fn24">24</sup> was annexed.</p>'),
    ], [
        'Fn9'   => '<p>Revolutions and wars: (a) 1789–1815: The French Revolutionary Wars.</p>',
        'Fn24'  => '<p>Alsace-Lorraine: See note<sup class="footnote-ref" fn-count-id="9" id="Fn9b">9</sup>.</p>',
        'Fn9b'  => '<p>Revolutions and wars: (a) 1789–1815: The French Revolutionary Wars.</p>',
    ]);
    expect(detectors($r))->not->toContain('duplicate_note_number')
        ->and(detectors($r))->not->toContain('lost_link_text');
});

it('does not read a note-to-note marker as a deleted word, but still finds a real hole beside one', function () {
    // Draper: "Peretz (<a href="#n1">n1</a>)" became "Peretz (ref.¹)". Stripped of its marker it
    // read "Peretz ()" — 127 false "words deleted with a link" on the reconvert.
    $nodes = [lintNode('100', '<p>The land was taken.<sup class="footnote-ref" fn-count-id="8" id="Fn8">8</sup></p>')];
    $ok = (new ConversionLint)->lintBook($nodes, ['Fn8' => '<p>Peretz (ref.<sup class="footnote-ref" fn-count-id="1" id="Fn1b">1</sup>), v. II, p. 229.</p>']);
    expect(detectors($ok))->not->toContain('lost_link_text');
    $hole = (new ConversionLint)->lintBook($nodes, ['Fn8' => '<p>Peretz (), v. II, p. 229.</p>']);
    expect(detectors($hole))->toContain('lost_link_text');
});

it('flags a typeset rule promoted to a heading, never a heading with words', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<h4>____________</h4>'),
        lintNode('200', '<h3>.	.	.	.	.	.	.</h3>'),
        lintNode('300', '<h2>III. Lagrange’s Theory of Functions</h2>'),
        lintNode('400', '<h2>1</h2>'),
    ]);
    expect(array_count_values(detectors($r))['rule_heading'] ?? 0)->toBe(2);
});

it('flags a printed note that keeps the source number as its backlink under our own number (the german ideology)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('305', "<p role=\"doc-footnote\">[18] <a id=\"p006_p006-p79\"></a>\n<a href=\"#p006_p006-3a\" id=\"p006_p006-3\">3.</a> N.B. — It must not be forgotten that the serf's very need of existing…</p>"),
        lintNode('306', '<p role="doc-footnote">[19] <a id="p006_p006-p80"></a> 1848 was the year of revolutions across Europe.</p>'),
    ]);
    expect(detectors($r))->toBe(['note_keeps_marker']);
});

it('turns the converter\'s source comparison into findings, naming the source page (marxists.org, 2026-12-07)', function () {
    $nodes = [
        lintNode('100', '<p>A claim about the Stuttgart Conference of the Second International.<sup class="footnote-ref" fn-count-id="1" id="F1">1</sup></p>'),
        lintNode('200', '<p>And a claim about the Copenhagen Conference held three years later.</p>'),
    ];
    $fidelity = [
        'lost_text' => [['page' => 'p003.xhtml', 'before' => 'held three years later.', 'excerpt' => 'The second paragraph the converter dropped.', 'missing' => 'the second paragraph the converter dropped', 'share' => 1.0]],
        'lost_page' => [['page' => 'p004.xhtml', 'blocks' => 12, 'lost' => 12, 'excerpt' => 'Chapter four opens here.']],
        'wrong_note' => [['page' => 'p003.xhtml', 'marker' => '[1]', 'context' => 'the Stuttgart Conference of the Second International.', 'note' => 'Stuttgart took place in 1907.', 'opens' => 'Copenhagen took place in 1910.']],
        'marker_lost' => [['page' => 'p003.xhtml', 'marker' => '[2]', 'context' => 'the Copenhagen Conference held three years later.', 'note' => 'Copenhagen took place in 1910.']],
        'lost_image' => ['source' => 3, 'book' => 1],
    ];
    $r = (new ConversionLint)->lintBook($nodes, ['F1' => 'Copenhagen took place in 1910.'], [
        'fidelity' => $fidelity,
        'source_pages' => ['p003.xhtml' => 'https://www.marxists.org/archive/x/ch03.htm'],
    ]);
    expect(detectors($r))->toEqualCanonicalizing(['wrong_note_link', 'marker_lost', 'lost_text', 'lost_page', 'lost_image']);
    $byDetector = array_column($r['findings'], null, 'detector');
    expect($byDetector['lost_text']['excerpt'])->toContain('https://www.marxists.org/archive/x/ch03.htm');
    expect($byDetector['marker_lost']['startLine'])->toBe('200');      // lands where the marker belongs
    expect($byDetector['wrong_note_link']['startLine'])->toBe('100');
});

it('flags mis-decoded characters, site furniture, an empty notes section and a page stitched twice', function () {
    $para = fn (string $s) => "<p>{$s} " . str_repeat('This sentence pads the paragraph to a realistic length. ', 3) . '</p>';
    $r = (new ConversionLint)->lintBook([
        lintNode('1', '<p>The mathematician E. Kolâ€™man wrote of the AnnÃ¤herungswert.</p>'),
        lintNode('2', '<p>Last updated on: 28.12.2006</p>'),
        lintNode('3', '<h3>Notes</h3>'),
        lintNode('4', '<h2>Chapter Two</h2>'),
        lintNode('10', $para('One.')), lintNode('11', $para('Two.')), lintNode('12', $para('Three.')), lintNode('13', $para('Four.')),
        lintNode('20', $para('One.')), lintNode('21', $para('Two.')), lintNode('22', $para('Three.')), lintNode('23', $para('Four.')),
    ]);
    expect(array_count_values(detectors($r)))->toMatchArray(['mojibake' => 1, 'site_furniture' => 1, 'empty_notes_section' => 1, 'repeated_passage' => 1]);
});

it('leaves real accents, prose about an archive, a notes section with notes, and one repeated paragraph alone', function () {
    $long = '<p>BEBEL, August (1840–1913): Marxist of worker origin, co-founder with Wilhelm Liebknecht of the German Social Democracy in 1869, and for decades its leading parliamentary voice in the Reichstag.</p>';
    $r = (new ConversionLint)->lintBook([
        lintNode('1', '<p>Álvaro Siza and the naïve café owner met in Zürich.</p>'),
        lintNode('2', '<p>The Marxists Internet Archive holds the text, which was last updated on the 3rd.</p>'),
        lintNode('3', '<h3>Notes</h3>'),
        lintNode('4', '<p role="doc-footnote">[1] The first note.</p>'),
        lintNode('5', $long),
        lintNode('6', '<p>Between the two glossaries the chapter runs on.</p>'),
        lintNode('7', $long),
    ]);
    expect(detectors($r))->toBe([]);
});

it('does not list a quotation the source marks as one, however it opens (2026-12-09)', function () {
    // marxists.org sets a displayed quotation as p.quoteb and the converter sets it as a blockquote.
    // One that completes its lead-in has the false-blockquote shape; the maintainer checked one and
    // it was real — all 63 on the reconvert were this. Same text both times: only the class differs.
    $lead = 'Underrepresentation of alternative voices: Alternative voices are less heard or read on the Internet than Mainstream ones. The assignment of';
    $quote = 'domain names (such as microsoft.com) has been commodified. Formerly the state-owned National Science Foundation was in control.';
    $nodes = [lintNode('100', "<p>{$lead}</p>"), lintNode('200', "<blockquote><p>{$quote}</p></blockquote>")];

    $quoted = witness("<p>{$lead}</p>\n<p class=\"quoteb\">{$quote}</p>");
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $quoted)))->not->toContain('fragment_blockquote');

    // …a blockquote the source did NOT mark as a quotation is still listed.
    $plain = witness("<p>{$lead}</p>\n<p>{$quote}</p>");
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $plain)))->toContain('fragment_blockquote');
});

it('does not list a p.indentb quotation the source splits mid-sentence (james 1947, marx 1844 — 2026-12-12)', function () {
    // The converter sets p.indentb as a blockquote since the tenth pass; the lint did not know the class,
    // so the source's own mid-sentence split of one quoted paragraph read as a false blockquote. The
    // maintainer flagged it twice as real ("…is a realistic proposition in ⏎ this country, and not merely…").
    $lead = 'In short, we have worked and struggled to build a party fit to lead a revolution. At the bottom of all our conceptions was the basic conception that the proletarian revolution is a realistic proposition in';
    $quote = 'this country, and not merely a far-off ultimate goal, to be referred to on ceremonial occasions.';
    $nodes = [lintNode('100', "<blockquote><p>{$lead}</p></blockquote>"), lintNode('200', "<blockquote><p>{$quote}</p></blockquote>")];

    $quoted = witness("<p class=\"indentb\">{$lead}</p>\n<p class=\"indentb\">{$quote}</p>");
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $quoted)))->not->toContain('fragment_blockquote');

    $plain = witness("<p>{$lead}</p>\n<p>{$quote}</p>");
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $plain)))->toContain('fragment_blockquote');
});

it('knows every class the converter sets as a blockquote (one fact, two languages)', function () {
    // indentb was taught to the converter and not to the lint, and two real quotations were listed as
    // false blockquotes on prod. The converter's list is the source of truth.
    $py = file_get_contents(dirname(__DIR__, 3) . '/app/Python/ingestion/epub/epub_normalizer.py');
    expect(preg_match('/^MARXISTS_QUOTE_CLASSES = \(([^)]*)\)/m', $py, $m))->toBe(1);
    preg_match_all("/'([a-z]+)'/", $m[1], $c);
    $converter = $c[1];
    $lint = ConversionLint::QUOTE_SOURCE_CLASSES;
    sort($converter);
    sort($lint);
    expect($lint)->toBe($converter);
});

it('does not list a quotation the source sets as a <blockquote> element (connolly, draper)', function () {
    // The witness keyed a source blockquote on nothing: its opening stopped at the <p> inside it, and
    // that <p class="fst"> overwrote the class. Both were listed as false blockquotes; the maintainer
    // checked each and it was real.
    $lead = 'yet during that War of Independence, Bishop Troy, the Catholic Bishop of Ossory, ordered the Catholics of his diocese to';
    $quote = 'observe a day’s fast and to humble himself in prayer that they might avert the divine wrath provoked by their American fellow-subjects.';
    $nodes = [lintNode('100', "<p>{$lead}</p>"), lintNode('200', "<blockquote><p>{$quote}</p></blockquote>")];

    $quoted = witness("<p class=\"fst\">{$lead}</p>\n<blockquote>\n<p class=\"fst\">{$quote}</p>\n</blockquote>");
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $quoted)))->not->toContain('fragment_blockquote');

    // …the same paragraph set as plain text in the source is still listed (as the source's layout).
    $plain = witness("<p class=\"fst\">{$lead}</p>\n<p class=\"fst\">{$quote}</p>");
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $plain)))->toContain('fragment_blockquote');
});

it('lists mis-decoded text the source page itself prints as the source\'s (lenin, cadets Â la struve)', function () {
    $nodes = [lintNode('100', '<p>and the liberals on the other (and not only Cadets Â la Struve, but all the Cadets in general), are working systematically.</p>')];

    $theirs = (new ConversionLint)->lintBook($nodes, null, witness('<p class="fst">and the liberals on the other (and not only Cadets Â la Struve, but all the Cadets in general), are working.</p>'))['findings'];
    expect(ConversionLint::counts($theirs))->toBe(['mojibake@source' => 1]);

    // The source prints "à la": the run is ours, and it stands.
    $ours = (new ConversionLint)->lintBook($nodes, null, witness('<p>and the liberals on the other (and not only Cadets à la Struve, but all the Cadets in general).</p>'))['findings'];
    expect(ConversionLint::counts($ours))->toBe(['mojibake' => 1]);
});

it('does not flag a long heading the source sets, when the source heading carries a note marker (walters, vol. 4)', function () {
    $head = 'Postal telegram to Comrade Polonsky<sup class="footnote-ref" fn-count-id="37" id="Fn1_a">37</sup>, copies to Comrade Sklyansky, to the Commander-in-Chief and to the Chief of Staff of the Workers’ and Peasants’ Red Army, March 16, 1922';
    $nodes = [lintNode('100', "<h4>{$head}</h4>"), lintNode('200', '<p>The telegram follows in full.</p>')];
    $source = witness('<h4>Postal telegram to Comrade Polonsky <sup class="enote"><a href="#fw01" id="bk01"><span class="note">[1]</span></a></sup>, copies to Comrade Sklyansky, to the Commander-in-Chief and to the Chief of Staff of the Workers’ and Peasants’ Red Army, March 16, 1922</h4>');
    expect(detectors((new ConversionLint)->lintBook($nodes, null, $source)))->not->toContain('long_heading');
    expect(detectors((new ConversionLint)->lintBook($nodes)))->toContain('long_heading');
});

it('lists a run of paragraphs the source pages print twice as the source\'s (engels, two 1892 prefaces)', function () {
    $paras = [
        '“But the manufacturing monopoly of England is the pivot of the present social system of England. Even while that monopoly lasted, the markets could not keep pace.',
        'The truth is this: during the period of England’s industrial monopoly the English working class have, to a certain extent, shared in the benefits of the monopoly.',
        'And that is the reason why, since the dying-out of Owenism, there has been no Socialism in England. With the breakdown of that monopoly, the class will lose it.',
        'Some of these words have since been fulfilled, and the rest is plainly on its way; the preface ends here with a sentence of its own words.',
    ];
    $nodes = [];
    $line = 100;
    foreach ([0, 1] as $copy) {
        $nodes[] = lintNode((string) $line, '<h1>Preface ' . ($copy + 1) . '</h1>');
        $line += 100;
        foreach ($paras as $p) {
            $nodes[] = lintNode((string) $line, "<p>{$p}</p>");
            $line += 100;
        }
    }
    $page = implode("\n", array_map(fn ($p) => "<p class=\"indentb\">{$p}</p>", $paras));

    $twice = (new ConversionLint)->lintBook($nodes, null, witness("<h1>Preface 1</h1>{$page}\n<h1>Preface 2</h1>{$page}"))['findings'];
    expect(ConversionLint::counts($twice))->toBe(['repeated_passage@source' => 1]);

    $once = (new ConversionLint)->lintBook($nodes, null, witness("<h1>Preface 1</h1>{$page}"))['findings'];
    expect(ConversionLint::counts($once))->toBe(['repeated_passage' => 1]);
});

it('does not offer a letter\'s date line as running-head chrome (trotsky, in defense of marxism)', function () {
    $nodes = [];
    for ($i = 0; $i < 12; $i++) {
        $nodes[] = lintNode((string) (100 * ($i + 1)), '<p>The paragraph number ' . $i . ' of the letter, long enough to be prose and to end on its own full stop.</p>');
    }
    $nodes[] = lintNode('1300', '<p>January 7, 1940</p>');
    $nodes[] = lintNode('1400', '<p>Coyoacan, April 2, 1940</p>');
    $nodes[] = lintNode('1500', '<p>Fourth International, May 1940, page 12</p>');
    $chrome = (new ConversionLint)->lintBook($nodes)['chrome_candidates'];
    expect($chrome)->not->toContain('January #, ####')->not->toContain('Coyoacan, April #, ####');
    expect($chrome)->toContain('Fourth International, May ####, page ##');   // a periodical's running foot still is
});

it('does not read a lettered link to a page of the work as a note marker (draper, appendixes A and B)', function () {
    $r = (new ConversionLint)->lintBook([
        lintNode('100', '<p>We will come back to its work in <em>Appendixes <a href="#p014_page-top">A</a> and <a href="#p015_page-top">B</a></em>.</p>'),
        lintNode('200', '<h4><a id="p014_page-top"></a>Appendix</h4>'),
        lintNode('300', '<p>Elsewhere the source printed a marker it never linked.<a href="#n9">9</a> And the text goes on.</p>'),
    ]);
    expect(array_count_values(detectors($r))['unconverted_note_link'] ?? 0)->toBe(1);
});

it('does not read the tail of a citation cut at "p." as page chrome (theories of surplus-value)', function () {
    // "…thing to the value of those riches” (loc. cit., p. 335 ⏎ [note])." — cut at "p.", the tail
    // "### [note])." repeats down the book because Marx cites his source's notes dozens of times.
    $cite = fn (int $n) => [
        lintNode("{$n}01", "<blockquote id=\"{$n}01\"><p>“They add to the riches of a country, but not to the value of those riches number {$n}” (loc. cit., p. 3{$n}\n[note]).</p></blockquote>"),
        lintNode("{$n}02", "<p id=\"{$n}02\">Like all economists worth naming, he returns to the question in passage {$n} with a fresh argument.</p>"),
        lintNode("{$n}03", "<p id=\"{$n}03\">© Vienna University of Technology 2003.</p>"),
    ];
    $lint = new ConversionLint;
    $nodes = array_merge([lintNode('1', '<h1 id="1">Theories</h1>')], ...array_map($cite, range(10, 19)));
    $leaks = $lint->chromeLeaks(['tsv' => $lint->lintBook($nodes)['chrome_candidates']]);
    $found = array_values(array_unique($leaks['tsv'] ?? []));
    expect($found)->not->toContain('### [note]).')
        ->and($found)->toContain('© Vienna University of Technology ####.');      // a real footer still fires
});

it('lists a link the converter unlinked because it landed nowhere, at its own node (2026-12-12)', function () {
    // The converter now prints a dead in-page link as plain text (UnlinkDeadInternalLinks), so the stored
    // node no longer shows it — dead_links.json does. An unlinked "[1.]" is usually an unmatched note.
    $nodes = [lintNode('100', '<h1>Title</h1>'), lintNode('200', '<p><a id="p005-1"></a>[1.] Not only are precious metals tokens.</p>')];
    $dead = [
        ['in' => 'node', 'startLine' => 2, 'target' => 'p005-1a', 'label' => '[1.]', 'context' => '[1.] Not only are precious metals tokens.'],
        ['in' => 'footnote', 'footnoteId' => 'Fn1', 'startLine' => 99, 'target' => 'gone', 'label' => 'see', 'context' => 'see above'],
    ];
    $found = array_values(array_filter((new ConversionLint)->lintBook($nodes, null, ['dead_links' => $dead])['findings'],
        fn ($f) => $f['detector'] === 'dead_internal_link'));

    expect(array_column($found, 'startLine'))->toBe(['200', '100'])   // an unknown line falls back to the first node
        ->and($found[0]['excerpt'])->toContain('“[1.]” → #p005-1a')
        ->and($found[1]['excerpt'])->toContain('footnote');
});
