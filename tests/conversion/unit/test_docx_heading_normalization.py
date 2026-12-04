"""Unit tests for ingestion/word/normalize_docx_headings.py.

THE BUG (nicholls-nieo-docx, phase2-pathways, 2026-09-18): pandoc reads a DOCX paragraph's
heading level off the style NAME only — `heading 1`..`heading 9` — while OOXML actually defines
the level with `<w:outlineLvl>`. A journal template whose own style is called "Heading" and
carries `<w:outlineLvl w:val="0"/>` therefore converted with ZERO <h1>-<h6>, which took the
bibliography's heading-anchored extraction, footnote-strategy section detection and the book's
title/chapters down with it.

These pin the PLANNER (which styles get renamed, and — just as important — which do not), since
that is where every judgement call lives; the rewrite itself is a substitution.
"""

import zipfile

from ingestion.word.normalize_docx_headings import (
    normalize_headings, plan_heading_renames, rewrite_styles_xml,
)


def _styles(*blocks):
    return ('<?xml version="1.0" encoding="UTF-8"?><w:styles '
            'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            + ''.join(blocks) + '</w:styles>')


def _style(style_id, name=None, outline=None, based_on=None, stype='paragraph'):
    body = ''
    if name is not None:
        body += f'<w:name w:val="{name}"/>'
    if based_on is not None:
        body += f'<w:basedOn w:val="{based_on}"/>'
    if outline is not None:
        body += f'<w:pPr><w:outlineLvl w:val="{outline}"/></w:pPr>'
    return f'<w:style w:type="{stype}" w:styleId="{style_id}">{body}</w:style>'


def test_outline_level_zero_style_is_renamed_to_heading_1():
    xml = _styles(
        _style('Normal', name='Normal'),
        _style('Heading', name='Heading', outline=0),
    )
    assert plan_heading_renames(xml) == [('Heading', 'Heading', 'heading 1')]


def test_body_text_outline_level_nine_is_left_alone():
    # 9 is Word's "body text" sentinel — the value every non-heading style in the nicholls
    # template carried. Treating it as a level would turn the abstract into a heading.
    xml = _styles(
        _style('Abstract', name='Abstract', outline=9),
        _style('Paragraph', name='Paragraph', outline=9),
        _style('Articletitle', name='Article title', outline=9),
    )
    assert plan_heading_renames(xml) == []


def test_style_without_an_outline_level_is_left_alone():
    xml = _styles(_style('Quote', name='Displayed quotation'))
    assert plan_heading_renames(xml) == []


def test_builtin_heading_style_is_not_renamed():
    # An ordinary Word document already speaks pandoc's language — touching it would be churn.
    xml = _styles(_style('Heading1', name='heading 1', outline=0),
                  _style('Heading2', name='Heading 2', outline=1))
    assert plan_heading_renames(xml) == []


def test_a_level_already_claimed_is_skipped_rather_than_duplicated():
    # Two styles answering to "heading 1" is an ambiguity pandoc cannot resolve and neither can
    # we — leaving the custom one as a <p> is the honest outcome.
    xml = _styles(_style('Heading1', name='heading 1', outline=0),
                  _style('MyHeading', name='Section Head', outline=0))
    assert plan_heading_renames(xml) == []


def test_outline_level_is_inherited_through_based_on():
    # A style that declares no level of its own still IS a heading when the style it is based
    # on declares one — Word resolves pPr through the basedOn chain, so we must too.
    xml = _styles(_style('Chapter', name='Chapter Title', based_on='BigHead'),
                  _style('BigHead', name='Big Head', outline=1))
    assert plan_heading_renames(xml) == [('Chapter', 'Chapter Title', 'heading 2')]


def test_only_the_first_style_at_a_level_is_renamed():
    # KNOWN LIMIT, pinned deliberately: two custom styles at the SAME outline level cannot both
    # take the one builtin name, so the second stays a <p>. First-in-document wins; the
    # alternative (duplicate style names in the file we write back) is worse.
    xml = _styles(_style('HeadA', name='Head A', outline=0),
                  _style('HeadB', name='Head B', outline=0))
    assert plan_heading_renames(xml) == [('HeadA', 'Head A', 'heading 1')]


def test_circular_based_on_chain_does_not_hang():
    xml = _styles(_style('A', name='A', based_on='B'), _style('B', name='B', based_on='A'))
    assert plan_heading_renames(xml) == []


def test_character_styles_are_ignored():
    xml = _styles(_style('CharHead', name='Char Head', outline=0, stype='character'))
    assert plan_heading_renames(xml) == []


def test_rewrite_changes_the_name_but_never_the_style_id():
    # Every <w:pStyle w:val="Heading"/> in document.xml points at the styleId — renaming it
    # would orphan every heading paragraph in the document.
    xml = _styles(_style('Heading', name='Heading', outline=0))
    out = rewrite_styles_xml(xml, plan_heading_renames(xml))
    assert '<w:name w:val="heading 1"/>' in out
    assert 'w:styleId="Heading"' in out
    assert '<w:name w:val="Heading"/>' not in out


def test_normalize_is_a_noop_on_a_docx_with_no_styles_part(tmp_path):
    path = tmp_path / 'bare.docx'
    with zipfile.ZipFile(path, 'w') as z:
        z.writestr('word/document.xml', '<w:document/>')
    assert normalize_headings(str(path)) == []
    with zipfile.ZipFile(path) as z:
        assert z.namelist() == ['word/document.xml']


def test_normalize_rewrites_in_place_and_keeps_every_other_part(tmp_path):
    path = tmp_path / 'doc.docx'
    styles = _styles(_style('Heading', name='Heading', outline=0))
    with zipfile.ZipFile(path, 'w') as z:
        z.writestr('[Content_Types].xml', '<Types/>')
        z.writestr('word/document.xml', '<w:document><w:pStyle w:val="Heading"/></w:document>')
        z.writestr('word/styles.xml', styles)

    assert normalize_headings(str(path)) == [('Heading', 'Heading', 'heading 1')]

    with zipfile.ZipFile(path) as z:
        assert set(z.namelist()) == {'[Content_Types].xml', 'word/document.xml', 'word/styles.xml'}
        assert '<w:name w:val="heading 1"/>' in z.read('word/styles.xml').decode()
        # the document's reference to the style is untouched
        assert 'w:pStyle w:val="Heading"' in z.read('word/document.xml').decode()


def _doc_using(*style_ids):
    return '<w:document><w:body>' + ''.join(
        f'<w:p><w:pPr><w:pStyle w:val="{s}"/></w:pPr></w:p>' for s in style_ids) + '</w:body></w:document>'


def test_a_style_that_names_its_level_outranks_an_inherited_outline_level():
    # Sentencing for Child Sexual Abuse in Institutional Contexts: "CSA heading 2" and "CSA heading 3"
    # are both basedOn Word's Heading 1 (borrowed formatting), so by inheritance every chapter and
    # section was level 1 — 127 headings, one flat list. The template ALSO declares Heading 1-5,
    # unused, which used to claim every level and block the custom styles entirely.
    xml = _styles(_style('Heading1', name='heading 1', outline=0),
                  _style('Heading2', name='heading 2', outline=1),
                  _style('Heading3', name='heading 3', outline=2),
                  _style('CSAheading2', name='CSA heading 2', based_on='Heading1'),
                  _style('CSAheading3', name='CSA heading 3', based_on='Heading1'),
                  _style('CSAheadline4', name='CSA headline 4'))
    doc = _doc_using('CSAheading2', 'CSAheading3', 'CSAheadline4')
    assert plan_heading_renames(xml, doc) == [('CSAheading2', 'CSA heading 2', 'heading 2'),
                                              ('CSAheading3', 'CSA heading 3', 'heading 3'),
                                              ('CSAheadline4', 'CSA headline 4', 'heading 4')]


def test_a_builtin_heading_the_document_uses_still_claims_its_level():
    xml = _styles(_style('Heading2', name='heading 2', outline=1),
                  _style('CSAheading2', name='CSA heading 2'))
    assert plan_heading_renames(xml, _doc_using('Heading2', 'CSAheading2')) == []


def test_a_style_s_own_outline_level_outranks_its_name():
    xml = _styles(_style('Odd', name='House heading 3', outline=0))
    assert plan_heading_renames(xml, _doc_using('Odd')) == [('Odd', 'House heading 3', 'heading 1')]


def test_an_unused_style_cannot_take_a_level_from_a_used_one():
    xml = _styles(_style('Unused', name='Old heading 2'),
                  _style('Used', name='New heading 2'))
    assert plan_heading_renames(xml, _doc_using('Used')) == [('Used', 'New heading 2', 'heading 2')]


def test_an_unnumbered_custom_heading_name_is_not_given_a_level():
    # "FDL abc Heading", "Chapter Heading": their rank would be a guess.
    xml = _styles(_style('Abc', name='FDL abc Heading'), _style('Ch', name='Chapter Heading'))
    assert plan_heading_renames(xml, _doc_using('Abc', 'Ch')) == []


# --- a document's own custom hierarchy, read from font size (Federal Discrimination Law) -------

def _sized(style_id, name, size, based_on=None):
    b = f'<w:basedOn w:val="{based_on}"/>' if based_on else ''
    return (f'<w:style w:type="paragraph" w:styleId="{style_id}"><w:name w:val="{name}"/>{b}'
            f'<w:rPr><w:sz w:val="{size}"/></w:rPr></w:style>')


def _doc_paras(*pairs):
    return '<w:document><w:body>' + ''.join(
        f'<w:p><w:pPr><w:pStyle w:val="{s}"/></w:pPr><w:r><w:t>{t}</w:t></w:r></w:p>' for s, t in pairs) + '</w:body></w:document>'


FDL_STYLES = _styles(_sized('Ch', 'Chapter Heading', 48), _sized('S1', 'FDL Section Heading 1', 32),
                     _sized('S2', 'FDL Section Heading 2', 28),
                     _sized('Abc', 'FDL abc Heading', 24, based_on='S2'),
                     _sized('Rom', 'FDL Roman Heading', 24, based_on='S2'))
FDL_DOC = _doc_paras(('Ch', '3 The Racial Discrimination Act'), ('S1', '3.1 Introduction'),
                     ('S2', '3.1.1 Scope'), ('Abc', '(a) Section 9'), ('Rom', '(i) Elements'),
                     ('Rom', '(ii) Causation'), ('Abc', '(b) Section 10'), ('S2', '3.1.2 Other acts'),
                     ('Abc', '(a) Impact'), ('S1', '3.2 Race defined'))


def test_custom_heading_styles_are_ranked_by_font_size_when_the_numbering_agrees():
    from ingestion.word.normalize_docx_headings import plan_size_ranked_renames
    got = dict((sid, lvl) for sid, _n, lvl in plan_size_ranked_renames(FDL_STYLES, FDL_DOC))
    # chapter > section > subsection > (a) > (i): the same-size "(i)" style never follows anything
    # larger than an "(a)", so it sits beneath it.
    assert got == {'Ch': 'heading 1', 'S1': 'heading 2', 'S2': 'heading 3',
                   'Abc': 'heading 4', 'Rom': 'heading 5'}


def test_size_ranking_steps_aside_when_numbering_contradicts_it():
    from ingestion.word.normalize_docx_headings import plan_size_ranked_renames
    doc = _doc_paras(('Ch', '3.1.1 Deep text in the big style'), ('S1', '3 Shallow'), ('S2', '3.1 Mid'))
    assert plan_size_ranked_renames(FDL_STYLES, doc) == []


def test_same_size_styles_are_split_by_order_when_the_order_settles_it():
    # H2 only ever follows H1, never anything larger: the order puts it beneath H1, as its name says.
    from ingestion.word.normalize_docx_headings import plan_size_ranked_renames
    xml = _styles(_sized('H1', 'CSA heading 1', 32), _sized('H2', 'CSA heading 2', 32),
                  _sized('H3', 'CSA heading 3', 26))
    doc = _doc_paras(('H1', 'Chapter 1'), ('H2', 'Introduction'), ('H3', 'Scope'))
    assert [lvl for _s, _n, lvl in plan_size_ranked_renames(xml, doc)] == ['heading 1', 'heading 2', 'heading 3']


def test_size_ranking_steps_aside_when_same_size_styles_name_different_levels():
    # Sentencing for Child Sexual Abuse: "CSA heading 1" (chapters) and "CSA heading 2" (sections)
    # share a size, and the order can't separate them; the names decide, via the name rule.
    from ingestion.word.normalize_docx_headings import plan_size_ranked_renames
    xml = _styles(_sized('H1', 'CSA heading 1', 32), _sized('H2', 'CSA heading 2', 32),
                  _sized('H3', 'CSA heading 3', 26))
    doc = _doc_paras(('H2', 'Preface'), ('H1', 'Chapter 1'), ('H2', 'Introduction'), ('H3', 'Scope'))
    assert plan_size_ranked_renames(xml, doc) == []
    assert sorted(lvl for _s, _n, lvl in plan_heading_renames(xml, doc)) == ['heading 1', 'heading 2', 'heading 3']


def test_size_ranking_ignores_table_heading_styles_and_needs_two_tiers():
    from ingestion.word.normalize_docx_headings import plan_size_ranked_renames
    xml = _styles(_sized('T', 'CSA table headings', 40), _sized('H', 'Body Heading', 28))
    assert plan_size_ranked_renames(xml, _doc_paras(('T', 'Table 1'), ('H', 'Intro'))) == []


# --- Word's Title style: pandoc moves it to metadata, so it vanished from the body -------------

def test_the_document_title_stays_in_the_body_as_the_top_heading():
    # A user's own article (2026-12-05): Title paragraph, then Heading 1 sections, then a second
    # paragraph in the Title style, "References". Pandoc dropped the title from the text.
    from ingestion.word.normalize_docx_headings import plan_title_renames, retarget_later_titles
    xml = _styles(_style('Title', name='Title'), _style('Heading', name='heading 1', outline=0))
    doc = _doc_paras(('Title', 'A Non-Aligned Common Front'), ('Heading', 'Abstract:'),
                     ('Heading', 'Conclusion'), ('Title', 'References'))
    renames, retarget = plan_title_renames(xml, doc, plan_heading_renames(xml, doc))
    assert sorted(renames) == [('Heading', 'heading 1', 'heading 2'), ('Title', 'Title', 'heading 1')]
    assert retarget == ('Title', 'Heading')
    fixed = retarget_later_titles(doc, *retarget)
    assert fixed.count('w:val="Title"') == 1                   # only the real title keeps the style
    assert '<w:pStyle w:val="Heading"/></w:pPr><w:r><w:t>References' in fixed


def test_a_title_deep_in_the_document_is_kept_as_text_not_dropped():
    from ingestion.word.normalize_docx_headings import plan_title_renames
    xml = _styles(_style('Title', name='Title'), _style('Body', name='Body'))
    doc = _doc_paras(*([('Body', f'para {i}') for i in range(10)] + [('Title', 'Late title')]))
    renames, retarget = plan_title_renames(xml, doc, [])
    assert renames == [('Title', 'Title', 'Title Text')] and retarget is None


def test_a_subtitle_is_kept_as_text():
    from ingestion.word.normalize_docx_headings import plan_title_renames
    xml = _styles(_style('Title', name='Title'), _style('Sub', name='Subtitle'))
    doc = _doc_paras(('Title', 'Big title'), ('Sub', 'A subtitle'))
    renames, _ = plan_title_renames(xml, doc, [])
    assert ('Sub', 'Subtitle', 'Subtitle Text') in renames
    assert ('Title', 'Title', 'heading 1') in renames
