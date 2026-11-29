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
