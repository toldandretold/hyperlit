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
