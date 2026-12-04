"""Print-production furniture and short-chapter endnotes: the-wealth-of-networks case.

An Internet Archive scan of a Yale UP proof (Benkler, *The Wealth of Networks*, 2006). Every page
carries furniture the converter took for content:

  - the typesetter's SLUG in the OCR header field ("Name /yal05/27282_u01 01/27/06 10:26AM Plate #
    0-Composite") — one variant per chapter file, each under the running-header repeat bar, so a
    slug heading was injected at every chapter;
  - the printer's sequence line "pg 10 # 10", and the notes' recto head "Notes to Pages 364–381";
  - running heads that carry the FOLIO ("56 The Networked Information Economy"), which makes
    every occurrence unique and so defeats every text-based repeat check — 40 became headings,
    and the classifier read each verso one as an "N Text" note definition numbered with the page
    number, which wrecked the chapter_endnotes offsets (204 of 205 notes unlinked);
  - proof registration marks in the margin, OCR'd as "-1 / 0 / +1" at the foot of 99 pages;
  - ALL-CAPS section titles split one heading per printed line.

And the notes: chapter 1 has 5, Part One 1, so the per-page def SETS cannot see their restarts —
pinned below is the reading-order re-key that pairs body chapters with notes sections, and the
text-layer correction of a misread superscript ("society⁵" OCR'd as ³).
"""

import ingestion.pdf.assembly as A
import ingestion.pdf.pdf_shared as S


# --- header-field chrome ---------------------------------------------------------------------

def test_typesetter_slug_is_not_a_section_name():
    assert S.extract_section_name('Name /yal05/27282_u01 01/27/06 10:26AM Plate # 0-Composite') is None
    assert S.extract_section_name('pg 10 # 10') is None
    assert S.extract_section_name('pg 3  #') is None
    assert S.extract_section_name('Notes to Pages 364-381 487') is None


def test_real_section_names_survive_the_chrome_rule():
    assert S.extract_section_name('A Moment of Opportunity and Challenge 9') == 'A Moment of Opportunity and Challenge'
    assert S.extract_section_name('Notes') == 'Notes'
    assert S.extract_section_name('Political Freedom Part 2 213') == 'Political Freedom Part 2'


# --- folio-bearing running heads -------------------------------------------------------------

def _pages(first_lines, body='Body text continues here with an ordinary sentence.'):
    return [{'markdown': f'{fl}\n\n{body}' if fl else body} for fl in first_lines]


def _book(n=12, offset=-11, start=20):
    """Verso pages open '<folio> The Networked Information Economy', recto pages
    'Some Basic Economics <folio>' — the folio is page index + offset."""
    lines = []
    for i in range(n):
        folio = start + i + offset
        lines.append(f'{folio} The Networked Information Economy' if folio % 2 == 0
                     else f'Some Basic Economics {folio}')
    return [{'markdown': 'front'}] * start + _pages(lines)


def test_dominant_folio_offset_is_found():
    assert S.running_head_folio_offset(_book()) == -11


def test_no_offset_without_a_dominant_one():
    pages = _pages(['3 Apples', '17 Pears', '2 Plums', '40 Figs', '9 Kiwis', '23 Limes'])
    assert S.running_head_folio_offset(pages) is None


def test_line_carrying_this_pages_folio_is_stripped_in_any_heading_form():
    md, hit = S.strip_running_head_folio_line('## 56 The Networked Information Economy\n\nprose', 67, -11)
    assert hit and md.strip() == 'prose'
    md, hit = S.strip_running_head_folio_line('## 10.8 The Networked Information Economy\n\nprose', 119, -11)
    assert hit, 'the OCR reads folio 108 as "10.8"'
    md, hit = S.strip_running_head_folio_line('## 319\n\nprose', 330, -11)
    assert hit, 'a bare folio heading (the head text lost) is the same furniture'


def test_chapter_number_heading_is_not_a_folio():
    # "# 1 Introduction" on page 12 of a book whose folio offset is -11: its 1 IS this page's
    # folio only by coincidence of offset — here page 15, folio 4, so the 1 is a chapter number.
    md, hit = S.strip_running_head_folio_line('# 1 Introduction\n\nprose', 15, -11)
    assert not hit and md.startswith('# 1 Introduction')


def test_index_entries_and_prose_are_not_running_heads():
    assert S.page_opening_folio('blood donation, 93') is None
    assert S.page_opening_folio('12 percent of respondents said so.') is None


def test_folioless_running_head_needs_a_witness_and_a_seen_heading():
    pages = _book()
    heads = S.running_head_texts(pages, -11)
    assert 'the networked information economy' in heads
    seen = {'Part One The Networked Information Economy'}
    contained = lambda t: A._running_head_of_seen_heading(t, seen)
    # verso page (folio even) opening with the head, folio dropped → stripped
    md, hit = S.strip_folioless_running_head(
        '# The Networked Information Economy\n\nprose', 33, -11, heads, contained)
    assert hit and md.strip() == 'prose'
    # wrong side of the spread (recto) → kept
    md, hit = S.strip_folioless_running_head(
        '# The Networked Information Economy\n\nprose', 34, -11, heads, contained)
    assert not hit
    # nothing earlier carries it as a heading (a chapter really titled so) → kept
    md, hit = S.strip_folioless_running_head(
        '# The Networked Information Economy\n\nprose', 33, -11, heads, lambda t: False)
    assert not hit


def test_running_head_short_form_of_a_seen_heading():
    seen = {'Chapter 5 Individual Freedom: Autonomy, Information, and Law'}
    assert A._running_head_of_seen_heading('Individual Freedom', seen)
    assert not A._running_head_of_seen_heading('Freedom', seen), 'too short to be distinctive'
    assert not A._running_head_of_seen_heading('Individual Freedoms Lost', seen)


# --- registration marks, wrapped caps headings -----------------------------------------------

def test_margin_mark_triplet_is_removed_in_its_ocr_variants():
    for tail in ('-1\n0\n+1', '—1\n— 0\n— +1', '__i\n__o\n__+i', '— I\n— O\n— + I', '—\n—0\n—+1'):
        md, hit = A._strip_margin_mark_triplet(f'Last sentence of the page.\n\n{tail}\n')
        assert hit, tail
        assert md.strip() == 'Last sentence of the page.'


def test_a_lone_plus_one_is_not_a_margin_mark():
    md, hit = A._strip_margin_mark_triplet('The score moved by\n\n+1')
    assert not hit


def test_wrapped_caps_heading_is_rejoined_where_the_wrap_is_evident():
    md, n = A._join_wrapped_caps_headings(
        'prose\n\n## THE DIVERSITY OF STRATEGIES IN\n\n## OUR CURRENT INFORMATION\n\nNext.')
    assert n == 1
    assert '## THE DIVERSITY OF STRATEGIES IN OUR CURRENT INFORMATION' in md
    md, n = A._join_wrapped_caps_headings(
        '## PERMANENT MISSION OF THE ARAB REPUBLIC OF EGYPT\n\n## TO THE UNITED NATIONS\n\nText')
    assert n == 1 and '## PERMANENT MISSION OF THE ARAB REPUBLIC OF EGYPT TO THE UNITED NATIONS' in md


def test_a_run_of_complete_caps_titles_is_not_one_heading():
    # NAM conference records: agenda items printed back to back, each a whole title
    src = ('### GENERAL AND COMPLETE DISARMAMENT\n\n'
           '### IMPLEMENTATION OF THE DECLARATION ON THE STRENGTHENING OF INTERNATIONAL SECURITY\n\n'
           '### QUESTION OF KOREA\n\nText')
    assert A._join_wrapped_caps_headings(src) == (src, 0)


def test_caps_heading_over_a_mixed_case_subheading_is_left_alone():
    src = '## THE PHYSICAL LAYER\n\n## Transport: Wires and Wireless\n\nprose'
    md, n = A._join_wrapped_caps_headings(src)
    assert n == 0 and md == src


def test_caps_heading_over_a_numbered_subheading_is_left_alone():
    # 1ee13ed9: a lettered section heading directly over its first numbered subsection
    src = ('# **B. ANTICIPATED ACCENTUATION OF THE EXPANSIVE TENDENCY**\n\n'
           '# **1. OVERALL RESULTS**\n\nprose')
    assert A._join_wrapped_caps_headings(src) == (src, 0)


def test_caps_headings_with_prose_between_are_left_alone():
    src = '## MOTIVATION\n\nprose.\n\n## SOCIAL PRODUCTION\n\nmore'
    assert A._join_wrapped_caps_headings(src) == (src, 0)


# --- chapter_endnotes: reading-order pairing -------------------------------------------------

def _endnotes_doc(body_chapters, notes_sections):
    body = '\n\n'.join(' '.join(f'Claim {n}.[^{n}]' for n in ch) for ch in body_chapters)
    notes = '\n\n'.join('## CHAPTER\n\n' + '\n'.join(f'[^{n}]: Note {k}.{n}' for n in sec)
                        for k, sec in enumerate(notes_sections))
    return body + '\n\n# Notes\n\n' + notes


def test_short_chapters_pair_by_reading_order():
    # chapter 1: 5 notes, Part One: 1, chapter 2: 4 — the per-page sets cannot see these restarts
    doc = _endnotes_doc([[1, 2, 3, 4, 5], [1], [1, 2, 3, 4]],
                        [[1, 2, 3, 4, 5], [1], [1, 2, 3, 4]])
    out, b, n, applied = A.rekey_chapter_notes_by_sequence(doc)
    assert applied and b == [5, 1, 4] and n == [5, 1, 4]
    assert 'Claim 1.[^6]' in out          # Part One's note 1 → global 6
    assert '[^6]: Note 1.1' in out
    assert 'Claim 4.[^10]' in out and '[^10]: Note 2.4' in out


def test_unpaired_sequences_are_refused():
    doc = _endnotes_doc([[1, 2, 3], [1, 2]], [[1, 2, 3], [1, 2], [1]])
    out, _b, _n, applied = A.rekey_chapter_notes_by_sequence(doc)
    assert not applied and out == doc


def test_a_body_chapter_running_past_its_notes_is_refused():
    assert A._sequence_pairing_ok([5, 9, 4], [5, 2, 4]) is True   # one stray chapter is tolerated
    assert A._sequence_pairing_ok([9, 9, 4], [5, 2, 4]) is False  # two are not


def test_a_dropped_first_marker_still_opens_its_chapter():
    # chapter 2's marker 1 lost in OCR: the chapter opens on 2
    assert A._sequence_sections([1, 2, 3, 4, 5, 2, 3, 4]) == [5, 4]


# --- misread superscript, corrected from the text layer --------------------------------------

def test_misread_marker_is_renumbered_from_the_layer():
    combined = ('Wellman.[^1] Winner.[^2] Innis.[^3] Lessig.[^4] the networked society[^3] '
                'locates its centre.\n\nPrint.[^6]\n\n'
                + '\n'.join(f'[^{n}]: note {n}' for n in range(1, 7)))
    layer = {0: 'Castells’s magisterial treatment of the networked society\n5 locates its central'}
    out, n = A.correct_misread_chapter_markers(combined, layer, [0], [0, 5], [0])
    assert n == 1
    assert 'society[^5] locates' in out
    assert out.count('[^3]') == 2      # the genuine marker 3 + its definition


def test_no_correction_without_a_layer_witness():
    combined = ('A.[^1] B.[^2] C.[^3] D.[^4] the networked society[^3] locates.\n\nE.[^6]\n\n'
                + '\n'.join(f'[^{n}]: note {n}' for n in range(1, 7)))
    out, n = A.correct_misread_chapter_markers(combined, {0: 'nothing relevant here'}, [0], [0, 5], [0])
    assert n == 0 and out == combined


# --- the heading HIERARCHY (follow-up: the ToC was flat) -------------------------------------
#
# The OCR set Parts and Chapters at #, the capitals A-heads and mixed-case B-heads both at ##.
# The Contents normaliser then demoted every chapter (its "Chapter 2 …" matched no "2. …" entry)
# and the numbered-section nester demoted every Part, so the whole book came out at ##.

def test_contents_key_ignores_the_chapter_word_and_part_punctuation():
    assert A._toc_key('Chapter 2 Some Basic Economics') == A._toc_key('2. Some Basic Economics')
    assert A._toc_key('Part One The Networked Information Economy') == \
        A._toc_key('Part One. The Networked Information Economy')


_WORDS = ['ONE', 'TWO', 'THREE', 'FOUR']


def _book_outline(chapters=4):
    out = ['# Contents', '']
    for c in range(chapters):
        w = _WORDS[c]
        out += [f'# {c + 1}. Chapter Title {w.title()}', '', 'prose', '',
                f'## FIRST CAPITALS SECTION {w}', '', 'prose', '',
                f'## A Mixed Case Subsection {w.lower()}', '', 'prose', '',
                f'## Another Mixed Subsection {w.lower()}', '', 'prose', '',
                f'## SECOND CAPITALS SECTION {w}', '', 'prose', '']
    return '\n'.join(out)


def test_mixed_case_subheadings_go_under_their_capitals_section():
    out, n = A._tier_headings_by_case(_book_outline())
    assert n == 8
    assert '### A Mixed Case Subsection one' in out
    assert '## FIRST CAPITALS SECTION ONE' in out
    assert '# 1. Chapter Title One' in out


def test_numbered_sections_switch_case_tiering_off():
    md = _book_outline().replace('## A Mixed Case', '## 1.1 A Mixed Case')
    md = md.replace('## Another Mixed', '## 1.2 Another Mixed')
    out, n = A._tier_headings_by_case(md)
    assert n == 0 and out == md


def test_capitals_that_are_not_a_chapter_tier_change_nothing():
    # caps PART dividers + caps running heads over numbered chapters (fabrizio2023the shape)
    md = '\n\n'.join(['## PART I DISCIPLINES', '## 2. The historical transformations',
                      '## The OECD as Think Tank', '## The OECD as Platform',
                      '## PART II MECHANISMS', '## 3. Corporate consensus',
                      '## Peer reviews', '## Indicators', '## PART III ISSUES',
                      '## Public management', '## Benchmarking', '## Trade', '## PART IV MORE'])
    assert A._tier_headings_by_case(md) == (md, 0)


def test_contents_entry_promoted_to_a_heading_returns_to_text():
    titles = {'1. Introduction: A Moment of Opportunity and Challenge',
              'Introduction: A Moment of Opportunity and Challenge'}
    md = '# Contents\n\n# 1. Introduction: A Moment of Opportunity and Challenge 1\n\nprose'
    out, n = A._demote_toc_entry_headings(md, titles)
    assert n == 1 and '\n1. Introduction: A Moment of Opportunity and Challenge 1\n' in out


def test_a_bare_chapter_label_heading_is_not_a_contents_entry():
    md = '# Chapter 1\n\n## Classes, Nations, and the State\n\nprose'
    assert A._demote_toc_entry_headings(md, {'Chapter'}) == (md, 0)


def test_contents_guides_a_chapter_title_wrapped_over_two_headings():
    numbered = {A._toc_key('10. Social Ties: Networking Together'): ('10. Social Ties: Networking Together', 1)}
    out = A._rejoin_toc_wrapped_headings('# Chapter 10 Social Ties: Networking\n\n## Together\n\nprose', numbered)
    assert out.startswith('# Chapter 10 Social Ties: Networking Together\n')


def test_a_bare_label_over_its_title_is_not_rejoined():
    numbered = {A._toc_key('1 Introduction to data'): ('1 Introduction to data', 1)}
    src = '# Chapter 1\n\n## Introduction to data\n\n1.1 Case study'
    assert A._rejoin_toc_wrapped_headings(src, numbered) == src


def test_notes_section_chapter_subheadings_are_siblings():
    md = ('# Notes\n\n## CHAPTER 1. Intro\n\n[^1]: a\n\n## PART I. One\n\n[^2]: b\n\n'
          '# CHAPTER 10. Social Ties\n\n[^3]: c\n\n## CHAPTER 11. Battle\n\n[^4]: d\n\n# Index')
    out, n = A._level_notes_section_subheadings(md)
    assert n == 1 and '## CHAPTER 10. Social Ties' in out and out.endswith('# Index')


def test_a_tables_lettered_notes_are_not_a_section():
    out, n = A._demote_table_notes_headings('| a | b |\n\n# Notes\n\na. Large ambiguity results')
    assert n == 1 and '\nNotes\n\na. Large' in out


def test_part_divider_is_never_nested_under_numbered_chapters():
    import ingestion.pdf.heading_geometry as G
    assert G._DIVIDER_HEADING_RE.match('Part One The Networked Information Economy')
    assert G._DIVIDER_HEADING_RE.match('PART III')
    assert not G._DIVIDER_HEADING_RE.match('Participation and its limits')
