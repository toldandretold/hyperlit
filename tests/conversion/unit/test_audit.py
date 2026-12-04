"""Unit tests for conversion/audit.py — gap / duplicate / unmatched detection."""

from digestion.finalAudit.audit import compute_footnote_audit


def _ref(n, fid):
    return f'<sup class="footnote-ref" fn-count-id="{n}" id="{fid}">{n}</sup>'


def _defs(*fids):
    return [{'footnoteId': f, 'content': f'note {f}'} for f in fids]


def test_clean_all_linked(soup):
    body = f'<p>a{_ref(1, "Fn1")} b{_ref(2, "Fn2")}</p>'
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn2'))
    assert audit['total_refs'] == 2
    assert audit['total_defs'] == 2
    assert audit['gaps'] == []
    assert audit['unmatched_refs'] == []
    assert audit['unmatched_defs'] == []


def test_numbering_gap(soup):
    body = f'<p>a{_ref(1, "Fn1")} c{_ref(3, "Fn3")}</p>'
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn3'))
    assert any(g['missing'] == 2 for g in audit['gaps'])


def test_unmatched_ref(soup):
    # in-text marker points at Fn9 which has no definition
    body = f'<p>a{_ref(1, "Fn9")}</p>'
    audit = compute_footnote_audit(soup(body), _defs('Fn1'))
    assert any(u['ref_id'] == 'Fn9' for u in audit['unmatched_refs'])


def test_unmatched_def(soup):
    # Fn2 is defined but never referenced in-text
    body = f'<p>a{_ref(1, "Fn1")}</p>'
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn2'))
    assert any(u['footnote_id'] == 'Fn2' for u in audit['unmatched_defs'])


def test_gap_not_reported_when_number_referenced_elsewhere(soup):
    # Author-affiliation reuse (2c0544c4): refs run 1,2,1,3 — each descent restarts a
    # sequence, and the pair (1,3) would report "missing 2" although 2 was referenced
    # moments earlier. A number referenced ANYWHERE in the document is not a lost marker.
    body = (f'<p>a{_ref(1, "Fn1")} b{_ref(2, "Fn2")} '
            f'c{_ref(1, "Fn1b")} d{_ref(3, "Fn3")}</p>')
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn2', 'Fn1b', 'Fn3'))
    assert audit['gaps'] == []


def test_genuine_gap_still_reported_across_restarts(soup):
    # 4 is referenced nowhere — still a real gap even with a repeated-ref restart around it.
    body = (f'<p>a{_ref(1, "Fn1")} b{_ref(1, "Fn1b")} c{_ref(3, "Fn3")} '
            f'd{_ref(5, "Fn5")}</p>')
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn1b', 'Fn3', 'Fn5'))
    missing = {g['missing'] for g in audit['gaps']}
    assert 4 in missing
    assert 2 in missing  # 2 referenced nowhere either


def test_repeated_number_is_treated_as_section_restart(soup):
    # A footnote number going back down (1 ... 1) is read as a NEW section, not a
    # duplicate — the audit splits refs into ascending sequences at each restart.
    # (Consequence: within a sequence numbers are strictly increasing, so the
    # duplicate-detection branch is effectively never reached — a latent dead path
    # worth revisiting, but faithfully preserved here from the original.)
    body = f'<p>a{_ref(1, "Fn1")} b{_ref(1, "Fn1b")}</p>'
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn1b'))
    assert audit['total_refs'] == 2
    assert audit['duplicates'] == []


def test_gap_context_names_the_preceding_heading_in_one_pass(soup):
    # The heading for a gap's context is found in ONE document walk (it was a find_previous per gap:
    # quadratic, and a 300s timeout on a heading-less 3,381-note Word book).
    body = (f'<h2>Chapter Two</h2><p>a{_ref(1, "Fn1")}</p><p>z{_ref(3, "Fn3")}</p>')
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn3'))
    gap = next(g for g in audit['gaps'] if g['missing'] == 2)
    assert gap['after_ref_heading'] == 'Chapter Two'
    assert gap['before_ref_heading'] == 'Chapter Two'


def test_gap_context_without_any_heading_is_empty(soup):
    body = f'<p>a{_ref(1, "Fn1")}</p><p>z{_ref(3, "Fn3")}</p>'
    audit = compute_footnote_audit(soup(body), _defs('Fn1', 'Fn3'))
    assert all(g['after_ref_heading'] == '' for g in audit['gaps'])
