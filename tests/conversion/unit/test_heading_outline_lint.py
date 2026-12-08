"""The heading-outline lint judges a converted book's ToC, which nothing else in the suite does.

Built 2026-12-04 after the-wealth-of-networks shipped a completely flat outline (every Part,
Chapter, section and subsection at ##) that passed every regression check and was captured as
its golden. Each check here has a positive case (the defect is reported) and a negative one
(the legitimate shape that looks similar is NOT), because the comparator ratchets these counts
per fixture and a noisy check would make the ratchet meaningless.
"""

import ingestion.heading_outline_lint as L
import ingestion.pdf.assembly as A


def _pages_with_contents(entries, body_pages=40):
    toc = '# Contents\n\n' + '\n'.join(entries)
    return [{'markdown': 'Title page'}, {'markdown': toc}] + [{'markdown': 'prose'}] * body_pages


CONTENTS = ['1. First Chapter 1', '2. Second Chapter 10', '3. Third Chapter 20', '4. Fourth Chapter 30',
            '5. Fifth Chapter 40']


def test_flat_outline_is_reported():
    md = '\n\n'.join(['# Book', '# Contents'] + sum(
        [[f'## {c.rsplit(" ", 1)[0]}', '## A Section', '## Another Section', '## Third Section', 'prose']
         for c in CONTENTS], []))
    f = L.lint_outline(md, _pages_with_contents(CONTENTS))
    assert f.get('flat_outline')


def test_a_proper_outline_is_clean():
    md = '\n\n'.join(['# Book', '# Contents'] + sum(
        [[f'# {c.rsplit(" ", 1)[0]}', '## A Section', '### A Subsection', 'prose']
         for c in CONTENTS], []))
    assert L.lint_outline(md, _pages_with_contents(CONTENTS)) == {}


def test_missing_and_misplaced_chapters():
    md = '\n\n'.join(['# 1. First Chapter', '## x', '## 2. Second Chapter', '## y',
                      '# 4. Fourth Chapter', '## z', '# 5. Fifth Chapter', 'prose'])
    f = L.lint_outline(md, _pages_with_contents(CONTENTS))
    assert any('Third Chapter' in x for x in f['contents_missing'])
    assert any('Second Chapter' in x for x in f['contents_level'])


def test_contents_line_as_heading():
    md = '# Contents\n\n# 1. First Chapter 1\n\n# 1. First Chapter\n\nprose'
    f = L.lint_outline(md, _pages_with_contents(CONTENTS))
    assert f.get('contents_entry_heading') == ['1. First Chapter 1']


def test_level_skip_and_its_absence():
    assert L.structure_findings('# A\n\n### B\n\ntext')['level_skip']
    assert not L.structure_findings('# A\n\n## B\n\n### C\n\n# D\n\n## E')['level_skip']


def test_running_heads_are_folio_varying_repeats_only():
    md = '\n\n'.join(['# 56 The Networked Information Economy', 'p',
                      '# 58 The Networked Information Economy', 'p',
                      '# 60 The Networked Information Economy', 'p'])
    assert len(L.structure_findings(md)['running_head_repeat']) == 2
    # a journal issue's per-article sections repeat IDENTICALLY — legitimate
    md2 = '\n\n'.join(['## About the Authors', 'p'] * 4)
    assert not L.structure_findings(md2)['running_head_repeat']
    # labels whose number is their identity
    md3 = '\n\n'.join(['## Chapter 1', '## Chapter 2', '## Chapter 3'])
    assert not L.structure_findings(md3)['running_head_repeat']


def test_number_headings_page_numbers_not_section_numerals():
    f = L.structure_findings('## 319\n\n## II\n\n## 2.\n\n## 1974')
    assert f['number_heading'] == ['319']


def test_numeral_siblings_at_different_levels():
    md = '## I\n\np\n\n## II\n\np\n\n### III\n\np\n\n#### IV\n\np'
    f = L.structure_findings(md)
    assert len(f['numeral_sibling_levels']) == 2
    out, n = A._level_untitled_numeral_runs(md)
    assert n == 2 and '## III' in out and '## IV' in out


def test_chrome_heading():
    f = L.structure_findings('# Name /yal05/27282_u01 01/27/06 10:26AM Plate # 0-Composite\n\n'
                             '## The Digital Millennium Copyright Act of 1998')
    assert len(f['chrome_heading']) == 1 and 'Plate #' in f['chrome_heading'][0]


def test_back_matter_is_excluded():
    # notes legitimately reuse chapter titles and skip levels; the body ends at the last
    # top-level back-matter divider
    md = '\n\n'.join(['# A', '## a1', '# B', '## b1', '# C', '## c1', '# Notes', '#### CHAPTER 1.', '# Index'])
    assert not L.structure_findings(md)['level_skip']


# --- the converter's gap closing -------------------------------------------------------------

def test_gap_closing_keeps_the_tree():
    out, n = A._close_heading_level_gaps('# T\n\n### a\n\n#### a1\n\n### b\n\n# U\n\n#### c')
    assert out.split('\n\n') == ['# T', '## a', '### a1', '## b', '# U', '## c']
    assert n == 4


def test_gap_closing_leaves_dotted_section_numbers_alone():
    # '2.1.4' was levelled from its number; its parent '2.1' was dropped by the OCR
    src = '# 2 The journal\n\n### 2.1.4 The scientific journal\n\ntext'
    assert A._close_heading_level_gaps(src) == (src, 0)


# --- EPUB / docx / html outlines (2026-12-04) -------------------------------------------------
# The lint used to read only main-text.md, which the epub / docx / html lanes never write, so
# those fixtures were never judged. These pin the nodes.jsonl outline, the EPUB-nav checks and
# the converter repairs that came with them.

import json

from bs4 import BeautifulSoup

import digestion.load.heading_outline as HO
from ingestion.epub.headingMatching import NavDepthHeadingLeveler, DivToSemanticConverter, NavLabelHeadingMerger
from ingestion.epub.styleProfiler import TocIndex


def _soup(html):
    return BeautifulSoup(f'<html><body>{html}</body></html>', 'html.parser')


def test_outline_from_nodes_keeps_empty_headings_visible(tmp_path):
    p = tmp_path / 'nodes.jsonl'
    p.write_text('\n'.join(json.dumps({'content': c}) for c in
                           ['<h1 id="1">Book</h1>', '<p id="2">x</p>', '<h2 id="3"><a id="q"></a></h2>']))
    md = L.outline_from_nodes(str(p))
    assert md.split('\n') == ['# Book', 'p', '##']
    assert L.lint_outline(md)['empty_heading'] == ['line 3: empty h2']


def test_footnote_marker_only_heading_counts_as_empty():
    assert L.lint_outline('# A\n\n## [^244]\n\ntext').get('empty_heading')


NAV = [(1, 'Front Matter', 'a.xhtml'), (2, 'Cover', 'a.xhtml'), (1, 'Genesis', 'b.xhtml#g'),
       (2, 'Name', 'b.xhtml#n'), (2, 'Authorship', 'b.xhtml#a'), (1, 'Exodus', 'c.xhtml#e'),
       (2, 'Name', 'c.xhtml#n2')]


def test_nav_checks_clean_when_the_outline_nests_like_the_nav():
    md = '# Genesis\n\n## Name\n\n## Authorship\n\n# Exodus\n\n## Name'
    assert L.nav_findings(md, NAV) == {'nav_missing': [], 'nav_level': [], 'nav_order': []}


def test_nav_checks_report_a_flat_outline_and_a_missing_division():
    md = '# Genesis\n\n# Name\n\n# Authorship\n\n# Name'
    f = L.nav_findings(md, NAV)
    assert f['nav_missing'] == ['Exodus']            # 'Front Matter' is a grouping node — exempt
    assert len(f['nav_level']) == 2                  # Name / Authorship not below Genesis


def test_a_nav_label_every_page_shares_is_not_a_section():
    # Lenin's What Is To Be Done?, as stitched: the contents labels each page by its first heading,
    # and every page opens with the author's name — "Vladimir Ilyich Lenin" ten times. Once that
    # running head is dropped from the book, none of them may read as a missing division.
    nav = [(1, 'What Is To Be Done?', 'p000.xhtml')] + [(1, 'Vladimir Ilyich Lenin', f'p00{i}.xhtml') for i in range(1, 6)]
    nav += [(1, 'Afterword', 'p006.xhtml'), (1, 'Conclusion', 'p007.xhtml')]
    md = '# What Is To Be Done?\n\n## Preface\n\n## I\n\np\n\n# Afterword\n\np\n\n# Conclusion'
    assert L.nav_findings(md, nav)['nav_missing'] == []
    assert L.nav_findings('# What Is To Be Done?\n\n# Afterword', nav)['nav_missing'] == ['Conclusion']


def test_running_head_ignores_verse_ranges_and_chapter_labels():
    md = '\n\n'.join(['## 1.1–2: Salutation.', 'p', '## 1–2: Salutation.', 'p', '## 1.1–2: Salutation.'])
    assert not L.structure_findings(md)['running_head_repeat']
    md2 = '\n\n'.join(f'# Gui Luan – Chapter {n}' for n in range(1, 6))
    assert not L.structure_findings(md2)['running_head_repeat']


# --- shared digestion pass: digestion/load/heading_outline.py ---------------------------------

def test_empty_heading_dropped_and_its_ids_survive_on_the_next_block():
    s = _soup('<h1 id="h"><a id="x"></a></h1><p id="p">Text</p>')
    assert HO.remove_empty_headings(s) == 1
    assert not s.find('h1')
    assert [a['id'] for a in s.find('p').find_all('a')] == ['h', 'x']


def test_image_only_heading_becomes_a_paragraph_keeping_the_image():
    s = _soup('<h2><img src="logo.svg" alt="Nature Careers"/></h2>')
    HO.remove_empty_headings(s)
    assert s.find('p').find('img') and not s.find('h2')


def test_paragraph_split_out_of_a_bold_led_heading():
    body = 'This Priestly account of creation presents a God who orders the world. ' * 3
    s = _soup(f'<h1><a id="k"></a><b>1.1–2.3: Creation culminating in sabbath.</b> {body}</h1>')
    assert HO.split_paragraph_headings(s) == 1
    assert s.find('h1').get_text(strip=True) == '1.1–2.3: Creation culminating in sabbath.'
    assert s.find('h1').find('a', id='k') is not None
    assert s.find('p').get_text().startswith('This Priestly')
    # a long heading with no bold lead is left alone
    s2 = _soup(f'<h1>{body}</h1>')
    assert HO.split_paragraph_headings(s2) == 0


def _peer_review(fourth='<p>4 Forecasting Scenarios</p>'):
    return _soup('<h1>Peer Review</h1><h2>1 Introduction</h2><p>x</p><h2>2 Goals</h2><p>x</p>'
                 '<h2>3 The Status Quo</h2><h3>3.1 Scholars</h3><p>x</p>' + fourth +
                 '<h3>4.1 Let it Rip</h3><p>x</p><h2>5 Adapting</h2>')


def test_missed_numbered_heading_promoted_from_its_numbering():
    s = _peer_review()
    assert HO.promote_missed_numbered_headings(s) == 1
    assert s.find('h2', string='4 Forecasting Scenarios') is not None


def test_numbered_promotion_refuses_sentences_and_ambiguity():
    assert HO.promote_missed_numbered_headings(_peer_review('<p>4 scenarios follow below.</p>')) == 0
    assert HO.promote_missed_numbered_headings(
        _peer_review('<p>4 Forecasting Scenarios</p><p>4 Another</p>')) == 0


def test_html_gap_closing_keeps_the_tree_and_dotted_numbers():
    s = _soup('<h1>T</h1><h6>Abstract</h6><h2>1 Intro</h2><h4>2.1.4 Deep</h4>')
    assert HO.close_heading_level_gaps(s) == 1
    assert [h.name for h in s.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])] == ['h1', 'h2', 'h2', 'h4']


# --- EPUB: the nav nesting wins when the markup contradicts it --------------------------------

NCX = '''<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap>
<navPoint><navLabel><text>Genesis</text></navLabel><content src="b.xhtml#g"/>
  <navPoint><navLabel><text>Gen 5</text></navLabel><content src="b.xhtml#t5"/></navPoint>
</navPoint>
<navPoint><navLabel><text>Exodus</text></navLabel><content src="c.xhtml#e"/>
  <navPoint><navLabel><text>Exod 3</text></navLabel><content src="c.xhtml#t3"/></navPoint>
</navPoint>
<navPoint><navLabel><text>Leviticus</text></navLabel><content src="d.xhtml#l"/></navPoint>
</navMap></ncx>'''


def _run_leveler(html):
    s = _soup(html)
    t = NavDepthHeadingLeveler()
    t.set_style_context(None, TocIndex.from_ncx(NCX))
    if t.detect(s):
        t.transform(s, lambda *_: None)
    return s


def test_nav_depth_relevels_a_flat_publisher_outline():
    s = _run_leveler('<div id="b_g"><h1>Genesis</h1><h1>Name</h1><p>x</p><h1>Authorship</h1></div>'
                     '<h1>5</h1><p id="b_t5">Text</p>'
                     '<div id="c_e"><h1>Exodus</h1><h1>Name</h1></div><h1>3</h1><p id="c_t3">Text</p>'
                     '<div id="d_l"><h1>Leviticus</h1></div>')
    got = [(h.name, h.get_text(strip=True)) for h in s.find_all(['h1', 'h2', 'h3'])]
    assert got == [('h1', 'Genesis'), ('h2', 'Name'), ('h2', 'Authorship'), ('h2', 'Gen 5'),
                   ('h1', 'Exodus'), ('h2', 'Name'), ('h2', 'Exod 3'), ('h1', 'Leviticus')]


def test_nav_depth_is_inert_when_the_markup_already_agrees():
    html = ('<div id="b_g"><h1>Genesis</h1><h2>Name</h2></div><div id="c_e"><h1>Exodus</h1></div>'
            '<div id="d_l"><h1>Leviticus</h1></div>')
    s = _run_leveler(html)
    assert [h.name for h in s.find_all(['h1', 'h2'])] == ['h1', 'h2', 'h1', 'h1']


def test_chapter_container_div_is_not_turned_into_a_heading():
    s = _soup('<div class="chapter" id="c"><h1>Genesis</h1><p>a</p><p>b</p></div>'
              '<div class="chaptertitle">Exodus</div>')
    DivToSemanticConverter().transform(s, lambda *_: None)
    assert s.find(id='c').name == 'div'              # the container stays a container
    assert s.find(['h1', 'h2'], string='Exodus') is not None


# --- PDF lane: bare markers and marker-only headings ------------------------------------------

def test_pdf_bare_heading_markers_dropped_and_marker_headings_reattached():
    src = 'Para one ends\n\n##\n\n## [^244]\n\nNext para\n\n# #\n\n```\n##\n```'
    out, n = A._drop_empty_heading_markers(src)
    assert n == 3
    assert out == 'Para one ends[^244]\n\nNext para\n\n```\n##\n```'


# --- one chapter title split over several headings ---------------------------------------------

SPLIT_NCX = '''<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap>
<navPoint><navLabel><text>2. Blackstone’s “Last Tear”: Productive Melancholia</text></navLabel>
  <content src="t.xhtml#ch02"/></navPoint>
<navPoint><navLabel><text>4. Terror and the Law</text></navLabel><content src="t.xhtml#ch04"/></navPoint>
</navMap></ncx>'''


def _run_merger(html):
    s = _soup(html)
    t = NavLabelHeadingMerger()
    t.set_style_context(None, TocIndex.from_ncx(SPLIT_NCX))
    if t.detect(s):
        t.transform(s, lambda *_: None)
    return s


def test_split_chapter_title_is_rejoined_when_the_nav_label_is_the_join():
    # Loving Justice: number / title / subtitle as three <h1>s (classes cn, ct, cs).
    s = _run_merger('<section id="t_ch02"><h1 class="cn"><a id="p27"></a>2</h1>'
                    '<h1 class="ct">Blackstone’s “Last Tear”</h1><h1 class="cs">Productive Melancholia</h1>'
                    '<p>Body.</p></section>')
    hs = s.find_all('h1')
    assert [h.get_text(strip=True) for h in hs] == ['2. Blackstone’s “Last Tear”: Productive Melancholia']
    assert s.find(id='p27') is not None                      # page anchor survives


def test_split_title_merge_refuses_when_the_join_is_not_the_label():
    s = _run_merger('<section id="t_ch02"><h1>2</h1><h1>Something Else Entirely</h1><p>x</p></section>')
    assert len(s.find_all('h1')) == 2


def test_split_title_merge_leaves_a_heading_that_already_is_the_label():
    s = _run_merger('<section id="t_ch04"><h1>4. Terror and the Law</h1><h1>Next Part</h1></section>')
    assert len(s.find_all('h1')) == 2


def test_bare_chapter_number_merges_into_its_title_heading():
    s = _soup('<h1>1</h1><h1>THE MOTIVATIONS</h1><p>x</p><h1>Part I:</h1><h1>Divergent Strategies</h1><p>y</p>')
    assert HO.merge_number_headings(s) == 2
    assert [h.get_text() for h in s.find_all('h1')] == ['1 THE MOTIVATIONS', 'Part I: Divergent Strategies']


def test_bare_number_merge_refuses_a_label_or_content_in_between():
    s = _soup('<h1>Part 1</h1><h1>Chapter 1</h1><p>x</p><h1>2</h1><p>text</p><h1>Title</h1><h2>3</h2><h1>T</h1>')
    assert HO.merge_number_headings(s) == 0


def test_a_chapter_title_repeated_after_its_mini_contents_is_dropped():
    # Federal Discrimination Law: "2 The Age Discrimination Act", the chapter's contents list, then
    # "The Age Discrimination Act" again where the text starts.
    s = _soup('<h1 id="a">2 The Age Discrimination Act</h1><p>Contents</p>'
              '<p><a href="#x">2.1 Introduction to the ADA 29</a></p>'
              '<h1 id="b">The Age Discrimination Act</h1><h2 id="x">2.1 Introduction to the ADA</h2>')
    assert HO.drop_repeated_title_headings(s) == 1
    assert [h.get_text() for h in s.find_all('h1')] == ['2 The Age Discrimination Act']
    assert s.find(id='b') is not None                       # the repeat's link target survives


def test_repeated_title_drop_refuses_prose_in_between_or_a_different_title():
    s = _soup('<h1>2 The Act</h1><p>Real text here.</p><h1>The Act</h1>'
              '<h1>3 Costs</h1><h1>Costs Awards</h1>')
    assert HO.drop_repeated_title_headings(s) == 0


# --- EPUB: a nav made of WHOLE-FILE targets (Grundrisse, Penguin) ---------------------------------

WHOLE_NCX = '''<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap>
<navPoint><navLabel><text>Introduction</text></navLabel><content src="intro.html"/></navPoint>
<navPoint><navLabel><text>Grundrisse</text></navLabel><content src="ch1.html"/>
  <navPoint><navLabel><text>NOTEBOOK I: October 1857</text></navLabel><content src="ch1.html"/></navPoint>
  <navPoint><navLabel><text>NOTEBOOK II: c. November 1857</text></navLabel><content src="ch2.html"/></navPoint>
</navPoint>
<navPoint><navLabel><text>Index</text></navLabel><content src="index.html"/></navPoint>
</navMap></ncx>'''

WHOLE_BOOK = ('<h1 id="intro_a">Introduction</h1><h1 id="intro_b">1. Production</h1><p id="intro_c">x</p>'
              '<p id="ch1_a">NOTEBOOK I</p><p id="ch1_b">October 1857</p>'
              '<h1 id="ch1_c">The Chapter on Money</h1><h3 id="ch1_d">(a) Gold and silver</h3><p id="ch1_e">y</p>'
              '<p id="ch2_a">NOTEBOOK II</p><p id="ch2_b"><em>c</em>. November 1857</p>'
              '<h1 id="ch2_c">The Chapter on Capital</h1><p id="ch2_d">z</p>'
              '<h1 id="index_a">Index</h1>')


def _run_nav(html, *transforms):
    from ingestion.epub.headingMatching import NavWholeFileTitlePromoter
    from ingestion.epub.finalNormalisation import HeadingNormalizer
    s = _soup(html)
    toc = TocIndex.from_ncx(WHOLE_NCX)
    for t in (NavWholeFileTitlePromoter(), NavDepthHeadingLeveler(), HeadingNormalizer()):
        if hasattr(t, 'set_style_context'):
            t.set_style_context(None, toc)
        if t.detect(s):
            t.transform(s, lambda *_: None)
    return [(h.name, h.get_text(' ', strip=True)) for h in s.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])]


def test_whole_file_nav_titles_printed_as_paragraphs_become_the_outline():
    # Notebook titles were plain <p>s under fragment-less nav entries, and the leveler returned early
    # because a whole-file-only nav has no fragment targets — all seven notebooks vanished from the
    # ToC and the chapters sat flat beside the front matter. The unprinted 'Grundrisse' nav parent
    # (same file as NOTEBOOK I, no part-title page) is emitted so the notebooks don't nest under
    # the Introduction.
    assert _run_nav(WHOLE_BOOK) == [
        ('h1', 'Introduction'), ('h2', '1. Production'),
        ('h1', 'Grundrisse'),
        ('h2', 'NOTEBOOK I: October 1857'), ('h3', 'The Chapter on Money'), ('h4', '(a) Gold and silver'),
        ('h2', 'NOTEBOOK II: c. November 1857'), ('h3', 'The Chapter on Capital'),
        ('h1', 'Index')]


def test_whole_file_promoter_needs_the_label_exactly():
    # opening paragraphs that only START like the label are body text, not its title
    html = WHOLE_BOOK.replace('<p id="ch1_b">October 1857</p>', '<p id="ch1_b">October 1857 was cold.</p>')
    got = _run_nav(html)
    assert ('h2', 'NOTEBOOK I: October 1857') not in got and not any('cold' in t for _l, t in got)


def test_heading_normalizer_keeps_siblings_on_one_level():
    # the running-counter version lowered only the FIRST of a run: h1, h3, h3 → h1, h2, h3
    from ingestion.epub.finalNormalisation import HeadingNormalizer
    s = _soup('<h1>Foreword</h1><h3>I</h3><p>a</p><h3>II</h3><h3>III</h3><h1>Next</h1><h4>x</h4><h6>y</h6>')
    HeadingNormalizer().transform(s, lambda *_: None)
    assert [h.name for h in s.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])] == \
        ['h1', 'h2', 'h2', 'h2', 'h1', 'h2', 'h3']
