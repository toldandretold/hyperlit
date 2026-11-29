"""Read-only audit: which converted PDF books are missing text their PDF prints, and why.

    python3 -m ingestion.pdf.audit_lost_text <book_dir> [<book_dir> …]     (cwd: app/Python)

One JSON line per book directory (resources/markdown/<book>/). Nothing is written and no API is
called: it needs only what every PDF conversion already keeps — original.pdf, the raw
ocr_response.json, and the converted main-text.md.

Each run of the text layer's prose that is nowhere in the book is put down to one of two causes:

  ocr_skipped     the raw OCR response does not hold it either — the OCR never read it (the
                  page-foot note block under the rule, mostly). page_repair re-reads these.
  converter_lost  the OCR read it and the converter dropped it — our bug, to be fixed in the
                  converter.

A book with no usable text layer (a scan) cannot be checked and says so.
"""

import html
import json
import os
import sys

from .link_checks import _lost_runs, _fold_letters, _MD_NOISE_RE
from .page_repair import CACHE_FILE, find_short_pages
from .recovery import extract_pypdf_page_texts

_CHUNK = 16
# A lost run counts as present in the raw OCR when this share of its chunks is there.
_IN_OCR_SHARE = 0.3


def _raw_ocr_text(pages):
    raw = '\n'.join('\n'.join(filter(None, [p.get('header'), p.get('markdown'), p.get('footer')]))
                    for p in pages)
    return _fold_letters(html.unescape(_MD_NOISE_RE.sub(' ', raw)))


def audit_book(book_dir):
    book = os.path.basename(os.path.normpath(book_dir))
    row = {'book': book, 'status': 'ok', 'ocr_skipped_chars': 0, 'converter_lost_chars': 0,
           'ocr_skipped_runs': 0, 'converter_lost_runs': 0, 'coverage': None,
           'short_pages': 0, 'repaired_before': os.path.exists(os.path.join(book_dir, CACHE_FILE)),
           'examples': []}
    pdf = os.path.join(book_dir, 'original.pdf')
    ocr = os.path.join(book_dir, 'ocr_response.json')
    md = os.path.join(book_dir, 'main-text.md')
    if not (os.path.exists(pdf) and os.path.exists(ocr) and os.path.exists(md)):
        row['status'] = 'not_a_pdf_conversion'
        return row
    try:
        page_texts = extract_pypdf_page_texts(pdf)
    except Exception as exc:
        row['status'] = 'unreadable_pdf'
        row['error'] = str(exc)[:160]
        return row
    if not page_texts:
        row['status'] = 'no_text_layer'
        return row
    try:
        with open(ocr, encoding='utf-8') as fh:
            pages = json.load(fh).get('pages') or []
        with open(md, encoding='utf-8') as fh:
            markdown = fh.read()
    except (OSError, ValueError) as exc:
        row['status'] = 'unreadable_artifacts'
        row['error'] = str(exc)[:160]
        return row

    runs, row['coverage'] = _lost_runs(markdown, page_texts)
    raw = _raw_ocr_text(pages)
    for run in runs:
        folded = _fold_letters(run['excerpt'])
        chunks = [folded[i:i + _CHUNK] for i in range(0, max(1, len(folded) - _CHUNK), _CHUNK)]
        in_ocr = sum(1 for c in chunks if c in raw) / max(1, len(chunks))
        cause = 'converter_lost' if in_ocr >= _IN_OCR_SHARE else 'ocr_skipped'
        row[cause + '_chars'] += run['chars']
        row[cause + '_runs'] += 1
        if len(row['examples']) < 3:
            row['examples'].append({'page': run['page'] + 1, 'cause': cause, 'chars': run['chars'],
                                    'excerpt': run['excerpt'][:160]})
    row['short_pages'] = len(find_short_pages(pages, page_texts))
    return row


def main(argv):
    for book_dir in argv:
        try:
            row = audit_book(book_dir)
        except Exception as exc:  # one bad book must not stop the sweep
            row = {'book': os.path.basename(os.path.normpath(book_dir)), 'status': 'error',
                   'error': str(exc)[:160]}
        print(json.dumps(row), flush=True)


if __name__ == '__main__':
    import logging
    logging.disable(logging.CRITICAL)
    main(sys.argv[1:])
