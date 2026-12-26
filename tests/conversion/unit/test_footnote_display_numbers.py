"""PARITY (Python side): the finalize pass's footnote display-number rule against the
shared fixture the browser (tests/javascript/footnotes/displayNumbersParity.test.js) and
PHP (tests/Unit/Footnotes/FootnoteDisplayNumbersParityTest.php) are held to. A drift means
imports store numbers every reader's browser then renumbers on load."""
import json
import os

import pytest

from digestion.finalize import footnote_display_numbers as F

_FIXTURE = os.path.join(os.path.dirname(__file__), '..', '..', 'fixtures', 'footnotes', 'display-numbers-parity.json')
_CASES = json.load(open(_FIXTURE, encoding='utf-8'))['cases']


@pytest.mark.parametrize('case', _CASES, ids=[c['name'] for c in _CASES])
def test_parity_with_the_browser_rule(case):
    mapping = F.build_map(case['nodes'])
    assert mapping == case['expectedMap']
    for node, expected in zip(case['nodes'], case['expectedContents']):
        assert (F.apply_to_content(node['content'], mapping) or node['content']) == expected


def test_align_nodes_rewrites_the_displayed_sup_and_plaintext_but_keeps_the_printed_marker():
    nodes = [
        {'startLine': 1, 'footnotes': [{'id': 'FnA', 'marker': '1'}],
         'content': '<p>a<sup class="footnote-ref" fn-count-id="1" id="FnA">1</sup></p>', 'plainText': 'a1'},
        {'startLine': 2, 'footnotes': [{'id': 'FnX', 'marker': '146'}],
         'content': '<p>b<sup class="footnote-ref" fn-count-id="146" id="FnX">146</sup></p>', 'plainText': 'b146'},
    ]
    changed = F.align_nodes(nodes, plain_text_of=lambda html: __import__('re').sub(r'<[^>]+>', '', html))

    assert changed == 1
    # The printed number survives in the data; only what the reader sees changes.
    assert nodes[1]['footnotes'] == [{'id': 'FnX', 'marker': '146'}]
    assert 'fn-count-id="2"' in nodes[1]['content'] and '>2</sup>' in nodes[1]['content']
    assert nodes[1]['plainText'] == 'b2'
    assert nodes[0]['plainText'] == 'a1'  # untouched node keeps what the lane built


def test_only_marker_digits_change():
    html = '<p>A &amp; B<sup class="footnote-ref" fn-count-id="146" id="FnX">146</sup> — C<br/></p>'
    assert F.apply_to_content(html, {'FnX': 5}) == html.replace('146', '5')
