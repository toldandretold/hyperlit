"""Pages the OCR stopped short on (ingestion/pdf/page_repair.py): found against the PDF's text
layer, re-read band by band, and spliced back — only what the layer witnesses as missing. The
shapes are real: fc8938af's page-foot note under the rule, e3a4deaf's half-read paragraph,
74865fa6's garbled layer. The PDF readers and the OCR are stubbed."""

import json

import ingestion.pdf.page_repair as PR

BODY = ('Further, he continues to explain that the case for the state helping to organize is very '
        'strong in sickness or accident. This is to say that, while the market decides most things, '
        'there is a role for the state in the provision of security to all of its citizens.')
NOTE = ('A quote regularly used to complicate intentions and highlight contradictions in Chicago '
        'School thought, such public facing considerations are arguably rooted less in the '
        'compassion of the author for working class individuals and more in his emphasis on '
        'their capacity to work, and this quote is constrained to the theoretical reflections of '
        'the work rather than being incorporated into actual policy discussions, which is where '
        'the later sections of this article take up the question of the federal ban.')
LAYER = {0: BODY + '\n4 ' + NOTE}
# The rest of the article, which uses the same words (the garbled-layer guard compares a page's
# words with the document's) — reversed, so it never matches the missing text itself.
REST = {'markdown': ' '.join(reversed((BODY + ' ' + NOTE).split())) + '\n\n'}
OCR_PAGES = [{'markdown': BODY + '\n\n', 'header': None, 'footer': None}, REST]


def test_a_page_whose_note_block_the_ocr_skipped_is_found():
    short = PR.find_short_pages(OCR_PAGES, LAYER)
    assert [s['page'] for s in short] == [0]
    assert 'Chicago School' in short[0]['excerpt']


def test_a_complete_page_is_not_short():
    pages = [{'markdown': BODY + '\n\n⁴ ' + NOTE + '\n\n'}, REST]
    assert PR.find_short_pages(pages, LAYER) == []


def test_text_that_flowed_onto_the_next_page_is_not_missing():
    pages = [{'markdown': BODY + '\n\n'}, {'markdown': '⁴ ' + NOTE + '\n\n'}, REST]
    assert PR.find_short_pages(pages, LAYER) == []


def test_a_garbled_text_layer_is_not_evidence():
    """74865fa6: the layer spells "regimes to which they are opposed" as "rcgimcs to which thcy
    arc opposcd" — its words are not the document's words, so nothing it 'misses' is missing."""
    garbled = {0: BODY + '\n' + NOTE.replace('e', 'c').replace('a', 'n')}
    assert PR.find_short_pages(OCR_PAGES, garbled) == []


def test_a_table_read_cell_by_cell_is_not_prose():
    table = ' '.join(f'{n}K of {n + 3}K articles ({n}.{n % 10}%)' for n in range(10, 60, 3))
    assert PR.find_short_pages(OCR_PAGES, {0: BODY + '\n' + table}) == []


def test_the_band_note_is_spliced_at_the_page_foot_in_superscript_form():
    short = PR.find_short_pages(OCR_PAGES, LAYER)[0]
    band = 'This is to say that, while the market decides most things.\n\n4 ' + NOTE + '\n\nCC-BY-NC-ND: Creative Commons License, 2024.'
    new, added = PR.splice_band_text(OCR_PAGES[0]['markdown'], band, LAYER[0], short['runs'])
    assert len(added) == 1
    assert new.rstrip().endswith('⁴ ' + NOTE)
    assert new.count('This is to say that') == 1           # already on the page: not re-added
    assert 'Creative Commons' not in new                    # not in the missing run: not added


def test_only_the_skipped_half_of_a_paragraph_is_added():
    """e3a4deaf: the band hands back a whole paragraph whose second half the page already has."""
    first = ('Here also our aim is not to provide an analysis of the notion of trust at all. We merely '
             'use it to demonstrate our approach, and there are many different views of it, which '
             'we leave to the philosophers who have written at length about the notion of trust and '
             'about the obligations that follow from it in the relations between persons. What '
             'matters for us is only that an agent can be said to rely on another for an outcome.')
    second = ('Our presentation is not meant as a position in a debate on what trust is or involves, '
              'and it is informed by the encyclopedia entry on the subject that we cite.')
    page = {0: first + ' ' + second}
    ocr = [{'markdown': second + '\n\n'}, {'markdown': ' '.join(reversed((first + ' ' + second).split()))}]
    short = PR.find_short_pages(ocr, page)[0]
    new, added = PR.splice_band_text(ocr[0]['markdown'], first + ' ' + second, page[0], short['runs'])
    assert added and new.count('Our presentation is not meant') == 1
    assert 'Here also our aim' in new


def test_repair_reads_each_short_page_once_and_caches_it(monkeypatch, tmp_path):
    monkeypatch.setattr(PR, 'extract_pypdf_page_texts', lambda _p: LAYER)

    class _Reader:
        def __init__(self, _p):
            self.pages = [object(), object()]
    monkeypatch.setattr(PR, 'PdfReader', _Reader)
    monkeypatch.setattr(PR, 'locate_bands', lambda page, raw, runs: [(0.0, 200.0, 'located')])
    monkeypatch.setattr(PR, 'cropped_page_pdf', lambda pdf, idx, band: b'%PDF-band')
    calls, said = [], []

    def ocr(pdf_bytes):
        calls.append(pdf_bytes)
        return '4 ' + NOTE

    cache = tmp_path / PR.CACHE_FILE
    response = {'pages': json.loads(json.dumps(OCR_PAGES))}
    report = PR.repair_short_pages(response, tmp_path / 'x.pdf', ocr_fn=ocr, cache_path=cache,
                                   progress=said.append)
    assert len(calls) == 1 and said and 'page 1' in said[0]
    assert report['repaired'][0]['added_paragraphs'] == 1
    assert '⁴ A quote regularly used' in response['pages'][0]['markdown']
    assert cache.exists()

    # A reconvert (no API key) applies the cached re-read without calling anything.
    again = {'pages': json.loads(json.dumps(OCR_PAGES))}
    PR.repair_short_pages(again, tmp_path / 'x.pdf', ocr_fn=None, cache_path=cache)
    assert len(calls) == 1
    assert '⁴ A quote regularly used' in again['pages'][0]['markdown']


def test_no_api_and_no_cache_changes_nothing(monkeypatch, tmp_path):
    monkeypatch.setattr(PR, 'extract_pypdf_page_texts', lambda _p: LAYER)

    class _Reader:
        def __init__(self, _p):
            self.pages = [object(), object()]
    monkeypatch.setattr(PR, 'PdfReader', _Reader)
    response = {'pages': json.loads(json.dumps(OCR_PAGES))}
    report = PR.repair_short_pages(response, tmp_path / 'x.pdf', ocr_fn=None,
                                   cache_path=tmp_path / PR.CACHE_FILE)
    assert report['checked'] and report['short_pages'] and report['repaired'] == []
    assert response['pages'][0]['markdown'] == OCR_PAGES[0]['markdown']


def test_a_book_with_most_pages_short_is_left_alone(monkeypatch, tmp_path):
    """Half the book reading short means the layer is measuring something else — no re-reads."""
    layer = {i: LAYER[0] for i in range(0, 8, 2)}
    monkeypatch.setattr(PR, 'extract_pypdf_page_texts', lambda _p: layer)

    class _Reader:
        def __init__(self, _p):
            self.pages = [object()] * 8
    monkeypatch.setattr(PR, 'PdfReader', _Reader)
    response = {'pages': [dict(OCR_PAGES[0]) if i % 2 == 0 else dict(REST) for i in range(8)]}
    report = PR.repair_short_pages(response, tmp_path / 'x.pdf', ocr_fn=lambda b: 1 / 0)
    assert report['skipped'] == 'too_many_short_pages'


def test_a_cropped_band_is_a_one_page_pdf_of_just_that_strip(tmp_path):
    from pypdf import PdfReader, PdfWriter
    w = PdfWriter()
    w.add_blank_page(width=600, height=800)
    src = tmp_path / 'p.pdf'
    w.write(str(src))
    out = PdfReader(__import__('io').BytesIO(PR.cropped_page_pdf(src, 0, (100.0, 260.0))))
    box = [float(v) for v in out.pages[0].mediabox]
    assert len(out.pages) == 1 and box == [0.0, 100.0, 600.0, 260.0]


def test_a_note_numbered_with_a_period_is_a_note():
    """09f05292: the band read "6. It should be noted that…" — a note, not a body paragraph."""
    assert PR._as_note('6. It should be noted that Ellul did not think so.') == '⁶ It should be noted that Ellul did not think so.'
    assert PR._as_note('It should be noted that Ellul did not think so.') is None


def test_body_text_with_no_place_on_the_page_is_left_out():
    """09f05292: a paragraph appended after a page that ends mid-sentence split the sentence that
    carries on over the page break. With no anchor it is not added at all."""
    lost = ('Repetition and saturation would in the end condition all members of an audience by '
            'providing them with consistently false or incomplete information about the world, and '
            'for this reason no one could be free from the effects of propaganda in modern society, '
            'which was the point of the argument that the author made about the technological order.')
    page_md = 'Since propaganda must employ all available means, as well as\n\n'
    raw = 'The opening of the page says something else entirely here. ' * 2 + lost + ' as well as'
    runs = [(raw.find(lost), raw.find(lost) + len(lost))]
    new, added = PR.splice_band_text(page_md, lost, raw, runs)
    assert added == [] and new == page_md


def test_a_whole_issue_with_restarting_note_numbers_is_left_alone(monkeypatch, tmp_path):
    """5195dc2b: an issue converted as one book — its notes restart per article, and notes added
    into that numbering shifted a marker onto the wrong note. The repair stands down."""
    monkeypatch.setattr(PR, 'extract_pypdf_page_texts', lambda _p: LAYER)
    monkeypatch.setattr(PR, 'extract_pypdf_footnote_defs', lambda _p: {
        i: [(n, 'a note') for n in range(1, 8)] for i in range(6)})

    class _Reader:
        def __init__(self, _p):
            self.pages = [object(), object()]
    monkeypatch.setattr(PR, 'PdfReader', _Reader)
    response = {'pages': json.loads(json.dumps(OCR_PAGES))}
    report = PR.repair_short_pages(response, tmp_path / 'x.pdf', ocr_fn=lambda b: 1 / 0)
    assert report['skipped'] == 'numbering_restarts'
    assert response['pages'][0]['markdown'] == OCR_PAGES[0]['markdown']
    assert PR.numbering_restarts({0: [(1, ''), (2, ''), (3, '')], 1: [(4, ''), (5, '')]}) == 0


def test_a_note_whose_number_the_band_dropped_is_numbered_from_the_layer():
    """0cc7aa9a: the band read "By post-millennial youth spiritual crisis, we mean…" without
    the "2" the layer prints before it — a note, not a body paragraph with no place to go."""
    note = ('By post-millennial youth spiritual crisis, we mean profound existential challenges '
            'confronting individuals born after the turn of the century, who grew up in a world of '
            'platforms, precarity and constant comparison with the lives of others online.')
    page_md = 'The page body ends with a sentence about the community, the commodification and\n\n'
    raw = ('The page body ends with a sentence about the community, the commodification and \n \n'
           '1 https://example.org/a-first-note \n2 ' + note)
    runs = [(raw.find(note), raw.find(note) + len(note))]
    new, added = PR.splice_band_text(page_md, note, raw, runs)
    assert added == ['² ' + note]
    assert new.rstrip().endswith('² ' + note)
    # A number in mid-sentence is not a note number.
    assert PR._layer_note_number('in 2012 we had 20 ' + note, note) is None


GERMAN_NOTE = ('2 Translated from German: „Den digitalen Kapitalismus darf man nicht vom Problem der '
               'Knappheit her denken, sondern aus einer Logik der Unknappheit. Seine Leitunternehmen '
               'sind keine rationalen Produzentenmonopole, sondern proprietäre Märkte. Seine Dynamik '
               'speist sich weniger aus der Logik des unternehmerischen Handelns als vielmehr aus den '
               'Kalkülen von Rentiers. Ziel ist nicht die maximale Produktion, sondern die '
               'Kapitalisierung eigentlich unknapper Güter“.')


def test_a_skipped_note_in_another_language_is_found_although_its_words_are_not_the_documents():
    """6faf0677: the German original of a translated quotation, printed as a note, which the OCR
    skipped. Its words are not the English article's, so the garbled-layer guard turned the page
    away; the function-word profiles say it is German, which a garbled layer never is."""
    assert PR.passage_language(GERMAN_NOTE) == 'de'
    assert PR.passage_language(BODY + ' ' + NOTE) == 'en'
    layer = {0: BODY + '\n' + GERMAN_NOTE}
    short = PR.find_short_pages(OCR_PAGES, layer)
    assert [s['page'] for s in short] == [0]
    assert 'Unknappheit' in layer[0][short[0]['runs'][0][0]:short[0]['runs'][0][1]]


def test_a_band_note_opening_with_a_german_quotation_mark_is_a_note():
    assert PR._as_note('5 „Den digitalen Kapitalismus sollte man nicht denken.') == '⁵ „Den digitalen Kapitalismus sollte man nicht denken.'


def test_a_note_whose_number_several_articles_print_is_not_added():
    """7260de2a: a special section whose articles each number notes from 1. Page 10's note 4,
    added without its marker, was paired with page 39's marker 4 — the wrong note."""
    assert PR.ambiguous_note_numbers({9: [(4, 'a')], 38: [(4, 'b')], 40: [(5, 'c')]}) == {4}
    short = PR.find_short_pages(OCR_PAGES, LAYER)[0]
    new, added = PR.splice_band_text(OCR_PAGES[0]['markdown'], '4 ' + NOTE, LAYER[0], short['runs'],
                                     ambiguous_numbers=frozenset({4}))
    assert added == [] and new == OCR_PAGES[0]['markdown']


def test_a_note_the_crop_cut_short_is_finished_from_the_layer():
    """820fe235 note 61 / 2be8320c note 6: the band ended mid-sentence while the page prints the
    rest of the note — the rest comes from the layer, up to the next note."""
    cut = NOTE[:NOTE.find('and this quote')].rstrip(', ')
    raw = BODY + '\n4 ' + NOTE + '\n5 The next note is a different one entirely.'
    rest = PR._layer_rest_of_note('4 ' + cut, raw)
    assert rest.startswith(', and this quote') and rest.endswith('federal ban.')
    assert PR._layer_rest_of_note('4 ' + NOTE, raw) == ''
    # A note that stops where the page stops (it runs on to the next page) is not cut short.
    assert PR._layer_rest_of_note('4 ' + cut, BODY + '\n4 ' + cut) == ''


def test_a_notes_run_on_lines_filed_as_page_footer_go_back_on_the_note():
    """6faf0677 note 1: its last two lines sit at the foot of the NEXT page, and the OCR filed
    them in that page's footer next to the licence line — furniture, discarded."""
    licence = 'CC-BY-NC-ND: Creative Commons License, 2024.'
    response = {'pages': [
        {'markdown': BODY + '\n\n¹ Translated from German: „es einen sowohl idealistischen als auch Umgang von\n\n',
         'footer': licence},
        {'markdown': BODY + '\n\n',
         'footer': 'marginalisierten Identitäten als Antwort auf reale Unterdrückung präsentiert“.\n\n' + licence},
        {'markdown': BODY + '\n\n', 'footer': licence},
    ]}
    assert PR.restore_footer_note_continuations(response) == 1
    assert response['pages'][0]['markdown'].rstrip().endswith('Umgang von marginalisierten Identitäten als Antwort auf reale Unterdrückung präsentiert“.')
    assert response['pages'][1]['footer'] == licence


def test_a_footer_is_not_attached_to_a_finished_note_or_repeated_furniture():
    response = {'pages': [
        {'markdown': BODY + '\n\n¹ A finished note.\n\n', 'footer': None},
        {'markdown': BODY + '\n\n', 'footer': 'this line continues something but no note is open here'},
    ]}
    assert PR.restore_footer_note_continuations(response) == 0
    running = 'downloaded from the publisher site by an anonymous reader today'
    response = {'pages': [
        {'markdown': BODY + '\n\n¹ An unfinished note that runs on and', 'footer': running},
        {'markdown': BODY, 'footer': running},
    ]}
    assert PR.restore_footer_note_continuations(response) == 0
