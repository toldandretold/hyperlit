"""The read-only lost-text audit (ingestion/pdf/audit_lost_text.py, behind
`php artisan conversion:audit-lost-text`): missing text is put down to the OCR when the raw
response never held it, and to the converter when it did. The PDF reader is stubbed."""

import json

import ingestion.pdf.audit_lost_text as A

BODY = ('The opening paragraph of the page is here and it reads as ordinary prose about the strike, '
        'which went on for months and drew in students from every faculty of the university.')
LOST = ('A paragraph the page prints that the book does not hold: it is about the live stream teams '
        'and the way in which they marched alongside the demonstrators, filming the demonstrations '
        'and streaming them to computers across the province, the country and the wider world. '
        'Their footage was watched by thousands of people who could not be there themselves, and it '
        'gave them an account of the strike that the mainstream media did not give them at all.')


def _book(tmp_path, ocr_text, book_text):
    d = tmp_path / 'book'
    d.mkdir()
    (d / 'original.pdf').write_bytes(b'%PDF-stub')
    (d / 'ocr_response.json').write_text(json.dumps({'pages': [{'markdown': ocr_text}]}))
    (d / 'main-text.md').write_text(book_text)
    return str(d)


def test_text_the_ocr_never_read_is_the_ocrs(tmp_path, monkeypatch):
    monkeypatch.setattr(A, 'extract_pypdf_page_texts', lambda _p: {0: BODY + '\n' + LOST})
    row = A.audit_book(_book(tmp_path, BODY, BODY))
    assert row['status'] == 'ok' and row['ocr_skipped_runs'] == 1 and row['converter_lost_runs'] == 0
    assert row['examples'][0]['cause'] == 'ocr_skipped' and row['examples'][0]['page'] == 1


def test_text_the_ocr_read_and_the_book_lacks_is_the_converters(tmp_path, monkeypatch):
    monkeypatch.setattr(A, 'extract_pypdf_page_texts', lambda _p: {0: BODY + '\n' + LOST})
    row = A.audit_book(_book(tmp_path, BODY + '\n\n' + LOST, BODY))
    assert row['converter_lost_runs'] == 1 and row['ocr_skipped_runs'] == 0


def test_a_scan_cannot_be_checked(tmp_path, monkeypatch):
    monkeypatch.setattr(A, 'extract_pypdf_page_texts', lambda _p: {})
    assert A.audit_book(_book(tmp_path, BODY, BODY))['status'] == 'no_text_layer'


def test_a_book_that_is_not_a_pdf_conversion_is_skipped(tmp_path):
    d = tmp_path / 'epub'
    d.mkdir()
    (d / 'main-text.md').write_text(BODY)
    assert A.audit_book(str(d))['status'] == 'not_a_pdf_conversion'
