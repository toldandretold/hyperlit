"""Unit tests for the orchestration DocPass units (process_document.py — the orchestrator
decomposition). main() was a single ~618-line function; each phase is now a small, guarded,
independently-testable DocPass threading a shared DocContext. These isolate the pure-soup passes so a
broken phase pinpoints to one class (the end-to-end byte-identity is guarded by the regression suite).
"""

import json
import os

from bs4 import BeautifulSoup

import process_document as P


def _ctx(tmp_path, html=None, book_id='book1'):
    ctx = P.DocContext('input.html', str(tmp_path), book_id)
    if html is not None:
        ctx.soup = BeautifulSoup(html, 'html.parser')
    return ctx


# ---------------------------------------------------------------------------
# SafariRtlFix — strip <span dir="rtl"> smart-quote spans
# ---------------------------------------------------------------------------
def test_safari_rtl_fix_strips_rtl_spans(tmp_path):
    ctx = _ctx(tmp_path, '<body><p>It<span dir="rtl">’</span>s here</p></body>')
    P.SafariRtlFix().apply(ctx)
    assert ctx.soup.find('span', attrs={'dir': 'rtl'}) is None
    # the quote character survives as text
    assert '’' in ctx.soup.get_text()


def test_safari_rtl_fix_noop_without_rtl(tmp_path):
    ctx = _ctx(tmp_path, '<body><p>plain</p></body>')
    P.SafariRtlFix().apply(ctx)
    assert ctx.soup.get_text() == 'plain'


# ---------------------------------------------------------------------------
# SplitBibliographyParagraphs — split a newline-crammed multi-entry <p>
# ---------------------------------------------------------------------------
def test_split_multi_entry_bibliography_paragraph(tmp_path):
    html = ('<body><p>Marcuse, H. 1964. One-Dimensional Man.\n'
            'Amin, S. 1974. Accumulation on a World Scale.</p></body>')
    ctx = _ctx(tmp_path, html)
    P.SplitBibliographyParagraphs().apply(ctx)
    ps = ctx.soup.find_all('p')
    assert len(ps) == 2
    assert 'Marcuse' in ps[0].get_text()
    assert 'Amin' in ps[1].get_text()


def test_split_leaves_single_line_paragraph_untouched(tmp_path):
    ctx = _ctx(tmp_path, '<body><p>A single ordinary paragraph, 2020, with a year.</p></body>')
    P.SplitBibliographyParagraphs().apply(ctx)
    assert len(ctx.soup.find_all('p')) == 1


def test_split_leaves_a_hard_wrapped_entry_whole(tmp_path):
    """THE DOCX BUG (phase2-pathways, 2026-09-18). Pandoc hard-wrapped its HTML at ~72 columns,
    so ONE reference entry arrived as a <p> carrying newlines. The old gate counted any line
    that began with a capital and held four digits ANYWHERE — and the digits inside the entry's
    own DOI supplied the second "reference line" — so the entry was shredded into 3 paragraphs,
    each of which then failed is_likely_reference. Result: the whole reference list vanished
    and every docx import reported refs=0 / citation_style=none."""
    html = ('<body><p>Amin, Samir. 1982. "After the New International Economic Order: The\n'
            'Future of International Economic Relations," <em>Journal of Contemporary\n'
            'Asia</em> 12 (4). https://doi.org/10.1080/00472338285390361.</p></body>')
    ctx = _ctx(tmp_path, html)
    P.SplitBibliographyParagraphs().apply(ctx)
    ps = ctx.soup.find_all('p')
    assert len(ps) == 1
    # and the entry is still intact end to end
    text = ps[0].get_text(' ', strip=True)
    assert text.startswith('Amin, Samir. 1982.') and text.endswith('00472338285390361.')


def test_split_ignores_an_institution_shaped_continuation_line(tmp_path):
    """A wrapped entry's SECOND line routinely reads like an institutional author with a year
    ("Progressive International. May 5, 2024.") — which is why the opener test is structural
    only. Accepting that shape put the split back."""
    html = ('<body><p>Galant, Michael. 2024. "Southern Unity for a new NIEO."\n'
            'Progressive International. May 5, 2024.\n'
            'https://progressive.international/blueprint/03f89d15</p></body>')
    ctx = _ctx(tmp_path, html)
    P.SplitBibliographyParagraphs().apply(ctx)
    assert len(ctx.soup.find_all('p')) == 1


def test_split_leaves_a_hard_wrapped_body_paragraph_whole(tmp_path):
    """Kautsky, The Lessons of the October (marxists.org): a body paragraph hard-wrapped right after
    an initial — "…published by E." / "Laub, Berlin)." — has the entry-boundary shape, and the
    paragraph was cut in two with its note marker on a stub of its own. A crammed bibliography
    opens with an entry; this paragraph does not."""
    html = ('<body><p>At one point he even talks in all seriousness about compiling a\n'
            '"manual of civil war" (p.68 of the German edition, published by E.\n'
            'Laub, Berlin).<sup>[2]</sup></p></body>')
    ctx = _ctx(tmp_path, html)
    P.SplitBibliographyParagraphs().apply(ctx)
    ps = ctx.soup.find_all('p')
    assert len(ps) == 1 and 'Laub, Berlin' in ps[0].get_text()


def test_split_keeps_each_entry_whole_when_the_crammed_entries_also_wrap(tmp_path):
    """A genuinely crammed block is split at the ENTRY BOUNDARIES, not at every newline — so a
    crammed block whose own entries are wrapped yields whole entries, not line fragments."""
    html = ('<body><p>Marcuse, H. 1964. One-Dimensional Man: Studies in the Ideology\n'
            'of Advanced Industrial Society. Beacon Press.\n'
            'Amin, S. 1974. Accumulation on a World Scale: A Critique of the\n'
            'Theory of Underdevelopment. Monthly Review Press.</p></body>')
    ctx = _ctx(tmp_path, html)
    P.SplitBibliographyParagraphs().apply(ctx)
    ps = ctx.soup.find_all('p')
    assert len(ps) == 2
    assert 'Beacon Press.' in ps[0].get_text(' ', strip=True)
    assert ps[1].get_text(' ', strip=True).startswith('Amin, S. 1974.')


# ---------------------------------------------------------------------------
# StemBibliography — guarded; converts wackSTEM markers + writes audit/stats
# ---------------------------------------------------------------------------
def test_stem_bibliography_converts_and_writes(tmp_path):
    html = ('<body><p>Claim<a class="wackSTEMcite">1</a>.</p>'
            '<a class="wackSTEMdef" id="stemref_1">Marcuse 1964</a></body>')
    ctx = _ctx(tmp_path, html)
    ctx.is_stem = True
    P.StemBibliography().apply(ctx)
    # wackSTEMdef → bib-entry collected as a reference
    assert ctx.references_data == [{'referenceId': 'stemref_1', 'content': 'Marcuse 1964'}]
    # wackSTEMcite → in-text-citation with href to the ref
    cite = ctx.soup.find('a', class_='in-text-citation')
    assert cite is not None and cite['href'] == '#stemref_1'
    # audit.json + conversion_stats.json written with stem_mode
    audit = json.load(open(os.path.join(str(tmp_path), 'audit.json')))
    assert audit['stem_mode'] is True
    stats = json.load(open(os.path.join(str(tmp_path), 'conversion_stats.json')))
    assert stats['footnote_strategy'] == 'stem_bibliography'


def test_stem_citation_without_a_reference_entry_stays_plain_text(tmp_path):
    """A numbered [N] marker is linked from its own visible text, so nothing tied it to reality:
    when the OCR loses reference entries the tail of the citations used to be linked to anchors
    that were never emitted. stem_bibliography_example cited [1]..[137] against 81 surviving
    entries — 56 dead links, reported as 156/156 linked because citations_linked was ASSIGNED the
    total. Unresolvable markers now stay plain text and the counts say so."""
    html = ('<body><p>A<a class="wackSTEMcite">1</a> and B<a class="wackSTEMcite">2</a>.</p>'
            '<a class="wackSTEMdef" id="stemref_1">Marcuse 1964</a></body>')
    ctx = _ctx(tmp_path, html)
    ctx.is_stem = True
    P.StemBibliography().apply(ctx)

    cites = ctx.soup.find_all('a', class_='in-text-citation')
    assert [c['href'] for c in cites] == ['#stemref_1']      # [2] has no entry — not linked
    assert 'and B2.' in ctx.soup.get_text()                  # its text survives, unlinked
    stats = json.load(open(os.path.join(str(tmp_path), 'conversion_stats.json')))
    assert (stats['citations_total'], stats['citations_linked']) == (2, 1)
    audit = json.load(open(os.path.join(str(tmp_path), 'audit.json')))
    assert [u['citation'] for u in audit['unmatched_refs']] == ['2']


def test_stem_range_citation_drops_only_the_unresolvable_members(tmp_path):
    """A range marker carries data-refs; an entry that does not exist must not stay in it, or the
    popup offers a dead target."""
    html = ('<body><p>A<a class="wackSTEMcite" data-refs="stemref_1,stemref_2,stemref_3">1-3</a>.</p>'
            '<a class="wackSTEMdef" id="stemref_1">One</a>'
            '<a class="wackSTEMdef" id="stemref_3">Three</a></body>')
    ctx = _ctx(tmp_path, html)
    ctx.is_stem = True
    P.StemBibliography().apply(ctx)

    cite = ctx.soup.find('a', class_='in-text-citation')
    assert cite['href'] == '#stemref_1'
    assert cite['data-refs'] == 'stemref_1,stemref_3'        # stemref_2 removed


def test_stem_bibliography_guard_noop_when_not_stem(tmp_path):
    ctx = _ctx(tmp_path, '<body><a class="wackSTEMdef" id="x">y</a></body>')
    ctx.is_stem = False
    P.StemBibliography().apply(ctx)
    assert ctx.references_data == []
    assert not os.path.exists(os.path.join(str(tmp_path), 'audit.json'))


def test_extract_bibliography_guard_noop_when_stem(tmp_path):
    ctx = _ctx(tmp_path, '<body><p>x</p></body>')
    ctx.is_stem = True
    P.ExtractBibliography().apply(ctx)
    assert ctx.bibliography_map == {}        # untouched — the STEM branch owns this case


# ---------------------------------------------------------------------------
# GenerateNodeChunks — node objects with numeric ids + extracted refs/footnotes
# ---------------------------------------------------------------------------
def test_generate_node_chunks_extracts_refs_and_footnotes(tmp_path):
    html = ('<body>'
            '<p>Prose with a <a class="in-text-citation" href="#bib1">cite</a>.</p>'
            '<p>And a marker<sup class="footnote-ref" id="Fn99" fn-count-id="3">3</sup>.</p>'
            '</body>')
    ctx = _ctx(tmp_path, html, book_id='bk')
    P.GenerateNodeChunks().apply(ctx)
    nodes = ctx.node_chunks_data
    assert len(nodes) == 2
    # node keys + numeric ids
    assert nodes[0]['id'] == 'bk_1' and nodes[1]['id'] == 'bk_2'
    # citation href extracted
    assert nodes[0]['references'] == ['bib1']
    # footnote id + marker extracted. The marker keeps the PRINTED number; the displayed
    # sup is stored in reference order (the book's only footnote reads 1), because that is
    # what the reader's browser computes — see digestion/finalize/footnote_display_numbers.py.
    assert nodes[1]['footnotes'] == [{'id': 'Fn99', 'marker': '3'}]
    assert 'fn-count-id="1"' in nodes[1]['content']
    # styling classes stripped, functional class kept
    assert 'in-text-citation' in nodes[0]['content']


def test_generate_node_chunks_strips_phantom_descendant_ids(tmp_path):
    # A figure-wrapped image (substack shape) where nested <p>/<button> wrongly
    # carry their own numeric id / data-node-id from an upstream pass. Only the
    # top-level <figure> may own an id — descendants must be stripped, else the
    # editor spawns a ghost node and deleting the broken image targets it while
    # the real figure node is never updated (image returns on refresh).
    html = ('<body>'
            '<figure id="9" data-node-id="ghost_fig">'
            '<a href="http://x/y.jpg">'
            '<p id="1" data-node-id="ghost_p">'
            '<button id="201" data-node-id="ghost_btn"></button>'
            '<img src="http://x/y.jpg">'
            '</p></a></figure>'
            '</body>')
    ctx = _ctx(tmp_path, html, book_id='bk')
    P.GenerateNodeChunks().apply(ctx)
    nodes = ctx.node_chunks_data
    assert len(nodes) == 1                       # the figure is ONE node, not split
    node = ctx.soup.find('figure')
    assert node['id'] == 1                        # top-level node owns the numeric id
    # No descendant keeps a numeric id or any data-node-id
    for desc in node.find_all(True):
        did = desc.get('id')
        assert not (did and str(did).isdigit()), f'{desc.name} kept numeric id {did}'
        assert not desc.has_attr('data-node-id'), f'{desc.name} kept data-node-id'


# ---------------------------------------------------------------------------
# DOC_PASSES registry order invariants
# ---------------------------------------------------------------------------
# ---------------------------------------------------------------------------
# StructuralCoverageAssessment — flag "reference-shaped paragraphs present but not extracted"
# (the christian2014digital case: a styled-<p> 'BIBLIOGRAPHY' header hid 573 references)
# ---------------------------------------------------------------------------
_AUTHORS = ['Adorno, Theodor W.', 'Althusser, Louis', 'Marx, Karl', 'Engels, Friedrich',
            'Williams, Raymond', 'Hall, Stuart', 'Harvey, David', 'Fuchs, Christian']


def _refs_html(n):
    ps = [f'<p>{_AUTHORS[i % len(_AUTHORS)]}. {1960 + i}. A work titled number {i}. London: Verso.</p>'
          for i in range(n)]
    return '<body>' + ''.join(ps) + '</body>'


def _coverage_records():
    return [r for r in P.ASSESSMENT.records if r.get('module') == 'structural_coverage']


def test_structural_coverage_flags_unextracted_references(tmp_path):
    ctx = _ctx(tmp_path, _refs_html(20))
    ctx.references_data = []                  # the bug: the reference list was never located
    P.ASSESSMENT.reset()
    P.StructuralCoverageAssessment().apply(ctx)
    recs = _coverage_records()
    assert len(recs) == 1
    assert recs[0]['decision'] == 'faulty'
    assert 'bibliography.py' in recs[0]['code_ref']           # routes to the scan (+ heading sibling via vibe loop)
    assert 'heading' in recs[0]['rationale'].lower()          # names the real cause: a styled-<p> header, not an <h*>
    assert recs[0]['evidence']['reference_shaped_paragraphs'] >= 20


def test_structural_coverage_silent_when_references_extracted(tmp_path):
    ctx = _ctx(tmp_path, _refs_html(20))
    ctx.references_data = [{'referenceId': f'k{i}'} for i in range(18)]   # extracted fine
    P.ASSESSMENT.reset()
    P.StructuralCoverageAssessment().apply(ctx)
    assert _coverage_records() == []


def test_structural_coverage_silent_on_small_doc(tmp_path):
    ctx = _ctx(tmp_path, _refs_html(4))       # below MIN_REF_SHAPED — too few to be sure
    ctx.references_data = []
    P.ASSESSMENT.reset()
    P.StructuralCoverageAssessment().apply(ctx)
    assert _coverage_records() == []


def test_structural_coverage_guard_noop_when_stem(tmp_path):
    ctx = _ctx(tmp_path, _refs_html(20))
    ctx.references_data = []
    ctx.is_stem = True                        # STEM numeric-ref path is counted differently
    P.ASSESSMENT.reset()
    P.StructuralCoverageAssessment().apply(ctx)
    assert _coverage_records() == []


def _coverage_fn_records():
    return [r for r in _coverage_records() if 'list items' in r.get('rationale', '')]


def test_structural_coverage_flags_footnotes_in_list_items(tmp_path):
    # a page-list-style <ol> of numbers matched as footnotes → flag, routed to footnote DETECTION
    lis = ''.join(f'<li><sup class="footnote-ref" fn-count-id="{i}">{400 + i}</sup></li>' for i in range(15))
    ctx = _ctx(tmp_path, f'<body><ol>{lis}</ol><p>ordinary body text here</p></body>')
    ctx.references_data = [{'referenceId': 'x'}]        # keep the reference contradiction quiet
    P.ASSESSMENT.reset()
    P.StructuralCoverageAssessment().apply(ctx)
    recs = _coverage_fn_records()
    assert len(recs) == 1
    assert recs[0]['decision'] == 'faulty'
    assert 'footnoteMatching' in recs[0]['code_ref']
    assert recs[0]['evidence']['footnote_refs_in_list_items'] == 15


def test_structural_coverage_silent_on_few_list_footnotes(tmp_path):
    # a handful of genuine footnotes that happen to sit in list items must NOT trip it
    lis = ''.join(f'<li><sup class="footnote-ref">{i}</sup></li>' for i in range(3))
    ctx = _ctx(tmp_path, f'<body><ol>{lis}</ol></body>')
    ctx.references_data = [{'referenceId': 'x'}]
    P.ASSESSMENT.reset()
    P.StructuralCoverageAssessment().apply(ctx)
    assert _coverage_fn_records() == []


# ---------------------------------------------------------------------------
# StripStylingSpans — FINAL universal span removal (node + footnote + reference content)
# ---------------------------------------------------------------------------
def test_strip_styling_spans_clears_all_spans_keeping_anchor(tmp_path):
    # the rudolph case: a heading whose text is inside <span>s (broke the TOC) → ALL spans gone, text kept;
    # an id-bearing span (anchor target) survives as an empty <a> jump-target, NOT a span.
    ctx = _ctx(tmp_path, '<body>'
               '<h2><a href="#x"><span>III</span> <span>Other works mentioned</span></a></h2>'
               '<p><span id="page_5">5</span> body text</p></body>')
    out = P.StripStylingSpans().apply(ctx)
    assert out['spans_stripped'] == 3
    assert ctx.soup.find_all('span') == []                                           # NO spans survive
    # text preserved (normalise whitespace — the space between the two unwrapped spans survives in the DOM)
    assert ' '.join(ctx.soup.find('h2').get_text().split()) == 'III Other works mentioned'
    assert ctx.soup.find('a', id='page_5') is not None                               # anchor kept as <a>
    assert '5 body text' in ctx.soup.get_text()                                      # content preserved


def test_strip_styling_spans_promotes_italic_bold_not_underline(tmp_path):
    # italic/bold (class OR inline style) keep their meaning as <i>/<b>; underline does NOT become <u>
    # (<u> is reserved for the hypercite system) — it flattens to plain text.
    ctx = _ctx(tmp_path, '<body><p>'
               '<span class="italic">Title</span> '
               '<span class="bold">key</span> '
               '<span style="font-style: italic">also</span> '
               '<span style="text-decoration: underline">under</span> '
               '<span class="calibre3">plain</span>'
               '</p></body>')
    out = P.StripStylingSpans().apply(ctx)
    assert ctx.soup.find_all('span') == []                       # no spans survive
    assert ctx.soup.find_all('u') == []                          # NO <u> — reserved for hypercites
    assert out['spans_promoted'] == 3                            # 2 italic + 1 bold (underline NOT promoted)
    assert [i.get_text() for i in ctx.soup.find_all('i')] == ['Title', 'also']
    assert ctx.soup.find('b').get_text() == 'key'
    assert 'under' in ctx.soup.get_text() and 'plain' in ctx.soup.get_text()  # both flattened to text


def test_strip_styling_spans_cleans_footnote_and_reference_content(tmp_path):
    ctx = _ctx(tmp_path, '<body><p>x</p></body>')
    ctx.footnotes_data = [{'footnoteId': 'F1', 'content': '<p>a note with <span>styled</span> words</p>'}]
    ctx.references_data = [{'referenceId': 'r1', 'content': '<p>Author. 1981. <span>Title</span>.</p>'}]
    P.StripStylingSpans().apply(ctx)
    assert '<span' not in ctx.footnotes_data[0]['content'] and 'styled' in ctx.footnotes_data[0]['content']
    assert '<span' not in ctx.references_data[0]['content'] and 'Title' in ctx.references_data[0]['content']


def test_doc_passes_order_invariants():
    names = [p.name for p in P.DOC_PASSES]
    # extract precedes link precedes audit
    assert names.index('extract_bibliography') < names.index('link_citations')
    assert names.index('link_citations') < names.index('audit')
    assert names.index('select_footnote_strategy') < names.index('link_footnotes')
    # structural coverage reads the extracted counts → must run after audit, before node-gen
    assert names.index('audit') < names.index('structural_coverage') < names.index('generate_node_chunks')
    # span strip runs AFTER all detection/linking but BEFORE node-gen (so node content is span-free)
    assert names.index('audit') < names.index('strip_styling_spans') < names.index('generate_node_chunks')
    # node-gen + sanitize are the last passes that SHAPE the book (they run for both STEM and standard);
    # after them only read-only checks over the files they wrote — the source-fidelity comparison reads
    # nodes.jsonl back against the source pages and must never change content
    READ_ONLY_AFTER_WRITE = ['source_fidelity']
    # dead-link unlinking needs EVERY id the finished book carries, so it runs on the built nodes, just
    # before they are written
    SHAPE = ['generate_node_chunks', 'unlink_dead_internal_links', 'sanitize_and_write']
    assert names[-(len(SHAPE) + len(READ_ONLY_AFTER_WRITE)):] == SHAPE + READ_ONLY_AFTER_WRITE
    # load is first
    assert names[0] == 'load_document'


def test_every_doc_pass_is_a_docpass():
    from shared.pipeline_base import DocPass
    assert all(isinstance(p, DocPass) for p in P.DOC_PASSES)
    # unique, non-empty names
    names = [p.name for p in P.DOC_PASSES]
    assert len(names) == len(set(names)) and all(names)


def _unlink(tmp_path, nodes, footnotes=(), references=()):
    import json, os
    ctx = _ctx(tmp_path, '<body></body>', book_id='bk')
    ctx.node_chunks_data = [{'startLine': i + 1, 'content': c, 'footnotes': f} for i, (c, f) in enumerate(nodes)]
    ctx.footnotes_data = list(footnotes)
    ctx.references_data = list(references)
    P.UnlinkDeadInternalLinks().apply(ctx)
    with open(os.path.join(ctx.output_dir, 'dead_links.json'), encoding='utf-8') as fh:
        return ctx, json.load(fh)


def test_a_link_to_nowhere_keeps_its_words_and_loses_the_link(tmp_path):
    # A Contribution to the Critique (1859): a note's back-link names a marker anchor that became a footnote
    # and took its id with it — "[1.]" was a link that did nothing. A docx contents line to a dropped
    # bookmark is the same thing.
    ctx, dead = _unlink(tmp_path, [
        ('<p><a href="#p005-1a" id="p005-1">[1.]</a> Not only are precious metals tokens of things.</p>', []),
        ('<p><a href="#_Toc527">Figure 8: Market research 82</a></p>', []),
    ])
    assert ctx.node_chunks_data[0]['content'] == '<p><a id="p005-1"></a>[1.] Not only are precious metals tokens of things.</p>'
    assert ctx.node_chunks_data[1]['content'] == '<p>Figure 8: Market research 82</p>'
    assert [(d['target'], d['label'], d['startLine']) for d in dead] == [
        ('p005-1a', '[1.]', 1), ('_Toc527', 'Figure 8: Market research 82', 2)]


def test_links_that_land_are_left_alone(tmp_path):
    nodes = [
        ('<h2><a id="ch1"></a>Chapter 1</h2>', []),
        ('<p>See <a href="#ch1">Chapter 1</a> and <a href="#note%201">note</a>.</p>', []),
        ('<p><a id="note 1"></a>A note kept in the body.</p>', []),
        # a citation's own checks own its target; a footnote / hypercite id opens a popup, not an id in the book
        ('<p><a class="in-text-citation" href="#smith2001">2001</a> <a href="#Fn123">1</a> '
         '<a href="#hypercite_x">a</a> <a href="#refA">ref</a> <a href="#inNote">n</a></p>', []),
    ]
    before = [c for c, _ in nodes]
    ctx, dead = _unlink(tmp_path, nodes, footnotes=[{'footnoteId': 'Fn9', 'content': '<p><a id="inNote"></a>x</p>'}],
                        references=[{'referenceId': 'refA', 'content': 'Smith'}])
    assert [n['content'] for n in ctx.node_chunks_data] == before
    assert dead == []


def test_a_dead_link_inside_a_note_is_unlinked_and_located_at_its_marker(tmp_path):
    ctx, dead = _unlink(tmp_path,
        [('<p>Body.</p>', []), ('<p>Marked<sup class="footnote-ref" id="Fn1">1</sup>.</p>', [{'id': 'Fn1', 'marker': '1'}])],
        footnotes=[{'footnoteId': 'Fn1', 'content': '<p><a href="#p005-16a" id="p005-16">[16.]</a> In times of agitation.</p>'}])
    assert ctx.footnotes_data[0]['content'] == '<p><a id="p005-16"></a>[16.] In times of agitation.</p>'
    assert [(d['in'], d['footnoteId'], d['startLine'], d['label']) for d in dead] == [('footnote', 'Fn1', 2, '[16.]')]
