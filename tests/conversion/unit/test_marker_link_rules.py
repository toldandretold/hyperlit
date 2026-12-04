"""Unit tests for the in-text MARKER linking rules (conversion/footnote_link_rules.py — Decomposition
B, was conversion/footnotes.py:link_footnotes). Each rule wires one marker shape (<a href="#fnN">,
bare <sup>N</sup>, [^id] text nodes) to its definition, strategy-aware. Isolated here so a broken
shape pinpoints to one class.
"""

from digestion.footnoteLinking.footnote_link_rules import (
    MarkerLinkContext, AnchorLinkConverter, SupTagLinkConverter, BracketTextNodeLinker,
    link_marker_footnotes, MARKER_LINK_RULES,
)


def _whole_doc_ctx(soup, html, fmap):
    """A whole_document-strategy context (the simplest find mode — a flat id→data map)."""
    s = soup(html)
    all_elements = s.find_all(True)
    ctx = MarkerLinkContext(s, all_elements, 'whole_document', fmap, {}, {}, [])
    return s, ctx


# ---------------------------------------------------------------------------
# AnchorLinkConverter — <a href="#fnN">N</a> → <sup class="footnote-ref">
# ---------------------------------------------------------------------------
def test_anchor_link_converter(soup):
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>Claim<a href="#fn1">1</a>.</p></body>',
                            {'1': {'unique_fn_id': 'FnAAA', 'fn_count': 1}})
    AnchorLinkConverter().apply(ctx)
    sup = s.find('sup', class_='footnote-ref')
    assert sup is not None
    assert sup['id'] == 'FnAAA'
    assert sup['fn-count-id'] == '1'
    assert s.find('a', href='#fn1') is None


def test_anchor_link_converter_skips_when_text_mismatch(soup):
    # The converter only fires when the anchor text equals the identifier (a true marker).
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>see<a href="#fn1">here</a></p></body>',
                            {'1': {'unique_fn_id': 'FnAAA'}})
    AnchorLinkConverter().apply(ctx)
    assert s.find('sup', class_='footnote-ref') is None
    assert s.find('a', href='#fn1') is not None


# ---------------------------------------------------------------------------
# SupTagLinkConverter — bare <sup>N</sup> wired in place
# ---------------------------------------------------------------------------
def test_sup_tag_link_converter(soup):
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>Claim<sup>2</sup>.</p></body>',
                            {'2': {'unique_fn_id': 'FnBBB'}})
    SupTagLinkConverter().apply(ctx)
    sup = s.find('sup')
    assert 'footnote-ref' in sup.get('class', [])
    assert sup['id'] == 'FnBBB'
    assert sup['fn-count-id'] == '2'


def test_sup_tag_link_converter_skips_already_linked(soup):
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p><sup class="footnote-ref" id="x">2</sup></p></body>',
                            {'2': {'unique_fn_id': 'FnSHOULD_NOT'}})
    SupTagLinkConverter().apply(ctx)
    assert s.find('sup')['id'] == 'x'   # untouched


# ---------------------------------------------------------------------------
# BracketTextNodeLinker — [^id] in text → <sup>, definitions ([^id]:) skipped
# ---------------------------------------------------------------------------
def test_bracket_text_node_linker(soup):
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>Claim [^3] continues.</p></body>',
                            {'3': {'unique_fn_id': 'FnCCC'}})
    BracketTextNodeLinker().apply(ctx)
    sup = s.find('sup', class_='footnote-ref')
    assert sup is not None and sup['id'] == 'FnCCC'
    assert '[^3]' not in s.get_text()


def test_bracket_text_node_linker_skips_definition_pattern(soup):
    # "[^3]:" that OPENS the line is a definition, not an in-text marker — must NOT be linked.
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>[^3]: the definition body</p></body>',
                            {'3': {'unique_fn_id': 'FnCCC'}})
    BracketTextNodeLinker().apply(ctx)
    assert s.find('sup', class_='footnote-ref') is None


def test_bracket_text_node_linker_links_inline_marker_before_sentence_colon(soup):
    # An in-text marker landing right before a sentence colon ("…case study[^3]: over a century…")
    # is a REFERENCE, not a definition — the colon belongs to the prose. It must still link (the
    # def-skip only applies when the marker OPENS the text node). Regression: ad752a46 note 10.
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>a critical case study[^3]: over a century of work.</p></body>',
                            {'3': {'unique_fn_id': 'FnCCC'}})
    BracketTextNodeLinker().apply(ctx)
    sup = s.find('sup', class_='footnote-ref')
    assert sup is not None and sup['id'] == 'FnCCC'
    assert '[^3]' not in s.get_text()
    assert 'case study' in s.get_text() and ': over a century' in s.get_text()


def test_bracket_text_node_linker_gate_noop_without_pattern(soup):
    s, ctx = _whole_doc_ctx(soup,
                            '<body><p>plain prose, no markers</p></body>',
                            {'3': {'unique_fn_id': 'FnCCC'}})
    BracketTextNodeLinker().apply(ctx)
    assert s.find('sup') is None


# ---------------------------------------------------------------------------
# link_marker_footnotes — end-to-end through MARKER_LINK_RULES
# ---------------------------------------------------------------------------
def test_link_marker_footnotes_end_to_end(soup):
    s = soup('<body><p>A<a href="#fn1">1</a> and B<sup>2</sup>.</p></body>')
    all_elements = s.find_all(True)
    fmap = {'1': {'unique_fn_id': 'Fn1'}, '2': {'unique_fn_id': 'Fn2'}}
    link_marker_footnotes(s, all_elements, 'whole_document', fmap, {}, {}, [])
    sups = s.find_all('sup', class_='footnote-ref')
    assert {sup['id'] for sup in sups} == {'Fn1', 'Fn2'}


def test_link_marker_footnotes_noop_with_empty_map(soup):
    # The pre_processed path: empty maps → nothing links (preserved no-op).
    s = soup('<body><p>Claim<sup>1</sup>.</p></body>')
    link_marker_footnotes(s, s.find_all(True), 'whole_document', {}, {}, {}, [])
    assert s.find('sup', class_='footnote-ref') is None


def test_marker_registry_order():
    assert [r.name for r in MARKER_LINK_RULES] == ['anchor_link', 'sup_link', 'bracket_link']


# ---------------------------------------------------------------------------
# Explicit markers present → bracketed / superscript numbers in the prose are NOT markers
# (Federal Discrimination Law: law-report citations "[1979] 2 NZLR" and stale table superscripts
# were wired to the notes of those numbers — 8,711 markers for 3,381 notes)
# ---------------------------------------------------------------------------
def test_bracketed_year_is_not_a_marker_once_explicit_markers_exist(soup):
    fmap = {'1': {'unique_fn_id': 'FnONE'}, '1979': {'unique_fn_id': 'FnYEAR'}}
    s, ctx = _whole_doc_ctx(soup, '<body><p>Claim<a href="#fn1">1</a>. King-Ansell v Police [1979] 2 NZLR 531.</p></body>', fmap)
    for rule in MARKER_LINK_RULES:
        rule.apply(ctx)
    assert [x['id'] for x in s.find_all('sup', class_='footnote-ref')] == ['FnONE']
    assert '[1979]' in s.get_text()


def test_caret_bracket_marker_still_links_beside_explicit_markers(soup):
    fmap = {'1': {'unique_fn_id': 'FnONE'}, '2': {'unique_fn_id': 'FnTWO'}}
    s, ctx = _whole_doc_ctx(soup, '<body><p>A<a href="#fn1">1</a>. B[^2].</p></body>', fmap)
    for rule in MARKER_LINK_RULES:
        rule.apply(ctx)
    assert [x['id'] for x in s.find_all('sup', class_='footnote-ref')] == ['FnONE', 'FnTWO']


def test_bare_bracket_still_links_when_it_is_the_only_marker_form(soup):
    # Pasted text: "[1]" is the marker — nothing explicit exists to say otherwise.
    s, ctx = _whole_doc_ctx(soup, '<body><p>Claim [1].</p></body>', {'1': {'unique_fn_id': 'FnONE'}})
    for rule in MARKER_LINK_RULES:
        rule.apply(ctx)
    assert s.find('sup', class_='footnote-ref')['id'] == 'FnONE'


def test_bare_sup_duplicating_an_explicitly_cited_note_is_left_alone(soup):
    fmap = {'229': {'unique_fn_id': 'FnREAL'}}
    s, ctx = _whole_doc_ctx(soup, '<body><p>Claim<a href="#fn229">229</a>.</p>'
                                  '<table><tr><td>No damages awarded<sup>229</sup></td></tr></table></body>', fmap)
    for rule in MARKER_LINK_RULES:
        rule.apply(ctx)
    refs = s.find_all('sup', class_='footnote-ref')
    assert [x['id'] for x in refs] == ['FnREAL']
