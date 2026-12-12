"""The footnote audit counts a note as linked when its marker stands inside ANOTHER note.

A note may cite another note by number — "See above, p. 411, and note 307" (the Grundrisse),
"Peretz (n1), v. II, p. 229" (Draper). The converter makes that a marker opening the cited note, so
its marker lives in the citing note's content, never in the body; the audit read body markers only
and called the cited note's second entry an orphan.
"""
import os
import sys

from bs4 import BeautifulSoup

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..', '..', '..', 'app', 'Python'))

from digestion.finalAudit.audit import compute_footnote_audit  # noqa: E402


def test_a_note_opened_from_inside_another_note_is_not_an_orphan():
    body = BeautifulSoup('<p>Land was seized.<sup class="footnote-ref" fn-count-id="1" id="F1">1</sup> '
                         'Much was confiscated.<sup class="footnote-ref" fn-count-id="2" id="F2">2</sup></p>',
                         'html.parser')
    defs = [
        {'footnoteId': 'F1', 'content': '<a fn-count-id="1" id="F1"></a><p>Don Peretz, Israel and the Palestine Arabs.</p>'},
        {'footnoteId': 'F2', 'content': '<a fn-count-id="2" id="F2"></a><p>Peretz (<sup class="footnote-ref" '
                                        'fn-count-id="1" id="F1b">1</sup>), v. II, p. 229.</p>'},
        {'footnoteId': 'F1b', 'content': '<a fn-count-id="1" id="F1b"></a><p>Don Peretz, Israel and the Palestine Arabs.</p>'},
    ]
    assert compute_footnote_audit(body, defs)['unmatched_defs'] == []


def test_a_note_nothing_opens_is_still_an_orphan():
    body = BeautifulSoup('<p>Land was seized.<sup class="footnote-ref" fn-count-id="1" id="F1">1</sup></p>', 'html.parser')
    defs = [
        {'footnoteId': 'F1', 'content': '<a fn-count-id="1" id="F1"></a><p>Don Peretz.</p>'},
        {'footnoteId': 'F9', 'content': '<a fn-count-id="9" id="F9"></a><p>Nobody cites this one.</p>'},
    ]
    assert [u['footnote_id'] for u in compute_footnote_audit(body, defs)['unmatched_defs']] == ['F9']


def _sups(nums):
    return ''.join(f'<p>Text.<sup class="footnote-ref" fn-count-id="{n}" id="F{n}_{i}">{n}</sup></p>'
                   for i, n in enumerate(nums))


def test_an_early_note_cited_again_late_is_not_a_long_gap():
    # The Civil War in France: the editors' note "al" cites endnote 122, which the body numbered 15, after
    # marker 78 — the sequence reads …78, 15, 79… and the long-jump branch reported "16-78 missing".
    body = BeautifulSoup(_sups(list(range(1, 79)) + [15] + list(range(79, 100))), 'html.parser')
    assert compute_footnote_audit(body, [])['gaps'] == []


def test_a_long_run_of_markers_nobody_cites_is_still_a_gap():
    body = BeautifulSoup(_sups(list(range(1, 10)) + list(range(80, 90))), 'html.parser')
    assert [g['missing'] for g in compute_footnote_audit(body, [])['gaps']] == ['10-79']
