"""Pages the OCR stopped short on — found against the PDF's own text layer, and re-read.

Mistral OCR 3 reads some pages only part of the way. The commonest case is the block of notes
under the footnote rule, set in small type: the page comes back with every body line and none of
the notes (fc8938af p8, 5e371c4d p14, edc0e25b p7). Sometimes a body paragraph goes too. Nothing
downstream can tell: the OCR's markdown is all the converter ever sees, so a note that was never
read is simply absent, its marker opens nothing (or the later notes slide down a number), and no
count notices. Measured over 254 local PDF books: 38 lost text this way, about one book in seven,
journal or not.

It is not noise. Sending the same page again returns the same page — re-reading it whole
recovered 1 of 10, as a PDF or as a rendered image, with or without header/footer extraction.
What does work is showing the model ONLY the part it skipped: a page cropped to that band is
read in full, superscripts included. So:

  1. find_short_pages   compare each OCR page (and its neighbours) with the same page of the text
                        layer; a run of the layer's prose with no match is text the OCR skipped
  2. locate_bands       find where on the page that run is printed (the layer's own glyph
                        positions), as a vertical band in PDF units
  3. reread_band        crop the PDF page to the band — the page itself, no rendering, so nothing
                        is needed beyond pypdf — and OCR just that
  4. splice_band_text   keep only the paragraphs the layer says were missing, put notes at the
                        foot of the page and body text after the paragraph that precedes it

Only text the layer witnesses as missing is ever added, so a band that reads differently, or
reads text the page already has, changes nothing. The re-reads are cached in ocr_repairs.json
beside ocr_response.json (which stays the pristine response): a reconvert reuses them without
another API call, and a run with no API key (the regression harness) uses the cache or skips.

A PDF with no usable text layer (a scan) cannot be checked this way; it is reported as such.
"""

import base64
import html
import io
import json
import re
import unicodedata

from pypdf import PdfReader, PdfWriter
from pypdf.generic import RectangleObject

from .recovery import extract_pypdf_footnote_defs, extract_pypdf_page_texts

CACHE_FILE = 'ocr_repairs.json'
CACHE_VERSION = 1

# Same measure as link_checks' lost-text check: windows of three 16-letter chunks, present when
# ANY chunk is found (a layer that drops ligatures breaks long exact matches every line), and a
# run of six missing windows — about sixty words — is text, not a caption or running header.
_CHUNK = 16
_WINDOW = 3 * _CHUNK
_RUN_WINDOWS = 6
# A document where this many pages read short is not a document the OCR skimmed — its layer is
# measuring something else (a different edition, hidden text, columns read across). Report it
# and leave it alone rather than pay to re-read half a book.
MAX_REPAIR_PAGES = 30
MAX_SHORT_PAGE_SHARE = 0.5
# The band is the run's printed extent plus this margin (PDF units, ~1.5 lines of body type) so
# the first and last lines are whole — and a note's number, printed left of its first word, is in.
_BAND_MARGIN = 16
# When the layer gives no usable positions, the place OCR most often skips: the foot of the page.
_FALLBACK_FOOT_SHARE = 0.35
# A band sentence is kept when this share of its chunks lies in the missing run.
_KEEP_SHARE = 0.5
# A page whose layer words are mostly NOT words the OCR uses anywhere in the document has a
# garbled layer ("rcgimcs to which thcy arc opposcd", 74865fa6; "in%ensifica%ion", nam1976):
# its "missing" text is the layer's misspelling of text the OCR read fine. Measured: real pages
# 0.84-0.96, garbled ones 0.40-0.59.
_MIN_LAYER_VOCAB_SHARE = 0.75
# A run this full of digits is a table the layer reads cell by cell, not prose that was skipped.
_MAX_RUN_DIGIT_SHARE = 0.15
# Runs whose bands come within this distance (PDF units) are read as one band.
_BAND_JOIN = 40
# Printed note numbers that fall back to 1-2 after reaching 5+ this many times: a whole journal
# ISSUE (or a book restarting per chapter) converted as one document. Its per-article numbering
# already collides, and notes added into it shift the collision — 5195dc2b gained a marker
# opening the wrong note and lost five notes. The cost of standing down is text left missing,
# which the lint still reports; the cost of not standing down is a wrong link. (One or two
# restarts are common in ordinary articles: a folio misread as a note.)
MAX_NUMBERING_RESTARTS = 4


def numbering_restarts(layer_defs):
    seq = [n for page in sorted(layer_defs) for n, _t in layer_defs[page]]
    return sum(1 for a, b in zip(seq, seq[1:]) if a >= 5 and b <= 2)

_MD_NOISE_RE = re.compile(r'!\[[^\]]*\]\([^)\n]*\)|</?[a-zA-Z][^<>\n]{0,200}>')
_FUNCTION_WORDS = frozenset(
    'the of and to in a is that for it as was with be by on not this are or from at which but '
    'have an they their its has had were been one all can more also than would there these '
    'into such other between our only who what when how le la les de des et un une der die und '
    'das el los las del que en'.split())
_SUPERSCRIPT_DIGITS = str.maketrans('0123456789', '⁰¹²³⁴⁵⁶⁷⁸⁹')
# A note as a band reads it: "4 A quote…", "6. It should be noted…", "$^{26}$ [Comment…",
# "²⁶ [Comment…".
_NOTE_OPEN_RE = re.compile(
    r'^(?:\$\^\{?(\d{1,3})\}?\$|([⁰¹²³⁴⁵⁶⁷⁸⁹]{1,3})|(\d{1,3})\.?)\s*'
    r'(?=[A-Z\[("\'“‘«]|https?://|www\.)')


def _fold(text):
    out = []
    for ch in text or '':
        for c in unicodedata.normalize('NFKD', ch).lower():
            if 'a' <= c <= 'z':
                out.append(c)
    return ''.join(out)


def _fold_with_offsets(text):
    chars, where = [], []
    for i, ch in enumerate(text or ''):
        for c in unicodedata.normalize('NFKD', ch).lower():
            if 'a' <= c <= 'z':
                chars.append(c)
                where.append(i)
    return ''.join(chars), where


def _page_ocr_text(page):
    raw = '\n'.join(filter(None, [page.get('header'), page.get('markdown'), page.get('footer')]))
    return _fold(html.unescape(_MD_NOISE_RE.sub(' ', raw)))


def _reads_as_prose(text):
    if sum(c.isdigit() for c in text or '') > _MAX_RUN_DIGIT_SHARE * max(1, len(text or '')):
        return False
    words = re.findall(r'[a-zà-ÿ]+', (text or '').lower())
    if len(words) < 12:
        return False
    return sum(1 for w in words if w in _FUNCTION_WORDS) / len(words) >= 0.2


def find_short_pages(ocr_pages, page_texts):
    """[{page, lost, runs: [(start, end) in the layer text], excerpt}] — pages whose layer holds a
    run of prose the OCR of that page and its neighbours does not (a paragraph that flowed over a
    page break is found on the next page, so it is not missing)."""
    folded = [_page_ocr_text(p) for p in ocr_pages]
    vocab = set(re.findall(r'[a-z]{4,}', ' '.join(
        (p.get('markdown') or '') for p in ocr_pages).lower()))
    out = []
    for idx in sorted(page_texts):
        if idx >= len(ocr_pages):
            continue
        raw = page_texts[idx] or ''
        words = re.findall(r'[a-z]{4,}', raw.lower())
        if words and sum(1 for w in words if w in vocab) < _MIN_LAYER_VOCAB_SHARE * len(words):
            continue
        near = ''.join(folded[max(0, idx - 1):idx + 2])
        letters, where = _fold_with_offsets(raw)
        missing = [s for s in range(0, len(letters) - _WINDOW + 1, _WINDOW)
                   if not any(letters[c:c + _CHUNK] in near for c in range(s, s + _WINDOW, _CHUNK))]
        runs, lost, run = [], 0, []
        for s in missing + [None]:
            if run and (s is None or s != run[-1] + _WINDOW):
                if len(run) >= _RUN_WINDOWS:
                    a, b = where[run[0]], where[min(run[-1] + _WINDOW, len(where)) - 1] + 1
                    if _reads_as_prose(raw[a:b]):
                        runs.append((a, b))
                        lost += b - a
                run = []
            if s is not None:
                run.append(s)
        if runs:
            a, b = runs[0]
            out.append({'page': idx, 'lost': lost, 'runs': runs,
                        'excerpt': re.sub(r'\s+', ' ', raw[a:b]).strip()[:160]})
    return out


def _letter_heights(page):
    """The page's letters as the layer draws them, each with the height (PDF user space) it is
    printed at. Heights come from the text matrix times the CTM, as pypdf reports them."""
    letters, ys = [], []

    def visit(text, cm, tm, _font, _size):
        if not text:
            return
        try:
            y = tm[4] * cm[1] + tm[5] * cm[3] + cm[5]
        except (TypeError, IndexError):
            return
        for ch in text:
            for c in unicodedata.normalize('NFKD', ch).lower():
                if 'a' <= c <= 'z':
                    letters.append(c)
                    ys.append(y)

    page.extract_text(visitor_text=visit)
    return ''.join(letters), ys


def locate_bands(page, raw_text, runs):
    """[(y_low, y_high, how)] on `page`: one band per run, from where the layer prints its first
    and last words (bands that nearly touch are merged) — or the foot of the page when the
    layer's positions cannot be matched. Each run gets its own crop because a crop as large as
    the page is the page, and the model skips the same part again (df532d32 p6)."""
    x0, y0, x1, y1 = [float(v) for v in page.mediabox]
    letters, ys = _letter_heights(page)
    found = []
    for a, b in runs:
        run = _fold(raw_text[a:b])
        if len(run) < 2 * _CHUNK:
            continue
        head, tail = run[:24], run[-24:]
        h = letters.find(head)
        t = letters.find(tail, h if h >= 0 else 0)
        if h < 0 or t < 0 or letters.find(head, h + 1) >= 0:
            continue
        span = ys[h:t + len(tail)]
        if not span:
            continue
        low, high = max(y0, min(span) - _BAND_MARGIN), min(y1, max(span) + _BAND_MARGIN)
        # A band the CTM put off the page, or inverted, is no band.
        if high - low >= 2 * _BAND_MARGIN:
            found.append([low, high])
    if not found:
        return [(y0, y0 + (y1 - y0) * _FALLBACK_FOOT_SHARE, 'page_foot')]
    found.sort()
    merged = [found[0]]
    for low, high in found[1:]:
        if low <= merged[-1][1] + _BAND_JOIN:
            merged[-1][1] = max(merged[-1][1], high)
        else:
            merged.append([low, high])
    return [(low, high, 'located') for low, high in merged]


def cropped_page_pdf(pdf_path, page_idx, band):
    """One-page PDF of `page_idx` cropped to the vertical band — bytes, nothing rendered."""
    page = PdfReader(str(pdf_path)).pages[page_idx]
    x0, _y0, x1, _y1 = [float(v) for v in page.mediabox]
    low, high = band
    box = RectangleObject([x0, low, x1, high])
    page.mediabox = box
    page.cropbox = box
    writer = PdfWriter()
    writer.add_page(page)
    buf = io.BytesIO()
    writer.write(buf)
    return buf.getvalue()


def mistral_band_reader(api_key, model):
    """An `ocr_fn(pdf_bytes) -> markdown` that reads a cropped band with Mistral. Plain read (no
    header/footer split): a band is a strip of the page, and what the model would call its
    'footer' is exactly the note block it is being shown in order to read."""
    from mistralai.client import Mistral
    client = Mistral(api_key=api_key)

    def read(pdf_bytes):
        b64 = base64.b64encode(pdf_bytes).decode()
        resp = client.ocr.process(
            document={'type': 'document_url', 'document_url': 'data:application/pdf;base64,' + b64},
            model=model)
        pages = json.loads(resp.model_dump_json()).get('pages') or []
        return '\n\n'.join((p.get('markdown') or '') for p in pages)
    return read


def _as_note(paragraph):
    """A band paragraph shaped like a note, rewritten to the superscript form the OCR uses for
    page-foot notes everywhere else ("⁴ A quote…"); None when it is not note-shaped."""
    m = _NOTE_OPEN_RE.match(paragraph)
    if not m:
        return None
    number = m.group(1) or m.group(3)
    if number is None:
        return paragraph
    return number.translate(_SUPERSCRIPT_DIGITS) + ' ' + paragraph[m.end():]


def splice_band_text(page_markdown, band_markdown, raw_text, runs):
    """(new page markdown, added paragraphs). Keeps only band paragraphs that are mostly the
    missing runs' text; notes go to the foot of the page, body text after the page paragraph the
    layer prints just before it."""
    missing = ''.join(_fold(raw_text[a:b]) for a, b in runs)
    have = _fold(html.unescape(_MD_NOISE_RE.sub(' ', page_markdown)))
    paragraphs = [p.strip() for p in re.split(r'\n\s*\n', band_markdown or '') if p.strip()]
    notes, body = [], []

    def shares(text):
        folded = _fold(html.unescape(_MD_NOISE_RE.sub(' ', text)))
        chunks = [folded[i:i + _CHUNK] for i in range(0, len(folded) - _CHUNK + 1, _CHUNK)]
        if not chunks:
            return 0.0, 1.0, 0
        return (sum(1 for c in chunks if c in missing) / len(chunks),
                sum(1 for c in chunks if c in have) / len(chunks), len(chunks))

    for para in paragraphs:
        # Sentence by sentence: a band can hand back a paragraph the page already holds half of
        # (the OCR read its end and skipped its start, e3a4deaf p2) — only the half that was
        # skipped is added, never a second copy of the rest.
        kept = [s for s in re.split(r'(?<=[.!?"”’)])\s+(?=\S)', para)
                if shares(s)[1] < _KEEP_SHARE]
        if not kept:
            continue
        para = ' '.join(kept)
        in_missing, already, n = shares(para)
        if n < 2 or in_missing < _KEEP_SHARE or already >= _KEEP_SHARE:
            continue
        note = _as_note(para)
        if note is not None:
            notes.append(note)
        else:
            body.append(para)
    if not notes and not body:
        return page_markdown, []

    out = page_markdown.rstrip('\n')
    placed_body = []
    for para in body:
        # After the page paragraph holding the layer's words just before this one — and only
        # there. A body paragraph with no anchor is left out rather than put at the end: the page
        # usually ends mid-sentence, the sentence carries on over the page break, and a
        # paragraph dropped in between splits it ("…as well as ⏎⏎ It should be noted… ⏎⏎
        # implemented", 09f05292). The same goes for an anchor that IS that unfinished last
        # paragraph.
        anchor = None
        letters = _fold(para)[:24]
        pos = _fold(raw_text).find(letters) if letters else -1
        if 0 <= pos <= 40:
            # The page's own opening lines (e3a4deaf p2: the OCR began mid-paragraph): they go
            # first, which is also where the page break joins them to the page before.
            out = para + '\n\n' + out.lstrip('\n')
            placed_body.append(para)
            continue
        if pos > 40:
            before = _fold(raw_text)[max(0, pos - 40):pos]
            page_paras = re.split(r'(\n\s*\n)', out)
            for k in range(0, len(page_paras), 2):
                if before[-24:] and before[-24:] in _fold(page_paras[k]):
                    anchor = k
            last = anchor is not None and anchor >= len(page_paras) - 1
            if anchor is not None and not (last and not re.search(r'[.!?:"”’)\]]\s*$',
                                                                  page_paras[anchor])):
                page_paras.insert(anchor + 1, '\n\n' + para)
                out = ''.join(page_paras)
                placed_body.append(para)
    for note in notes:
        out += '\n\n' + note
    if not placed_body and not notes:
        return page_markdown, []
    return out + '\n\n', placed_body + notes


def load_cache(cache_path):
    try:
        data = json.loads(cache_path.read_text(encoding='utf-8'))
    except (OSError, ValueError, AttributeError):
        return {}
    if not isinstance(data, dict) or data.get('version') != CACHE_VERSION:
        return {}
    return data.get('pages') or {}


def repair_short_pages(response_dict, pdf_path, ocr_fn=None, cache_path=None, progress=None):
    """Re-read the parts of pages the OCR skipped and splice them into `response_dict` in place.

    `ocr_fn(pdf_bytes) -> markdown` reads a cropped band; None means no OCR is available (no API
    key, a native engine), so only cached re-reads are applied. `progress(detail)` is told what is
    happening — this can add a minute to a long book, and the user should see why.

    Returns the report for footnote_meta.json `page_repair`."""
    report = {'checked': False, 'short_pages': [], 'repaired': [], 'skipped': None}
    pages = response_dict.get('pages') or []
    try:
        page_texts = extract_pypdf_page_texts(str(pdf_path)) if pdf_path else {}
        reader = PdfReader(str(pdf_path)) if pdf_path else None
    except Exception:
        report['skipped'] = 'no_text_layer'
        return report
    if not page_texts or reader is None:
        report['skipped'] = 'no_text_layer'
        return report
    if len(reader.pages) != len(pages):
        report['skipped'] = 'page_count_mismatch'
        return report
    report['checked'] = True
    short = find_short_pages(pages, page_texts)
    report['short_pages'] = [{'page': s['page'], 'lost': s['lost'], 'excerpt': s['excerpt']}
                             for s in short]
    if not short:
        return report
    # (The share is only meaningful once there are pages to compare: a two-page document with one
    # short page is one short page.)
    if len(short) > MAX_REPAIR_PAGES or (
            len(page_texts) >= 4 and len(short) > MAX_SHORT_PAGE_SHARE * len(page_texts)):
        report['skipped'] = 'too_many_short_pages'
        return report
    try:
        restarts = numbering_restarts(extract_pypdf_footnote_defs(str(pdf_path)))
    except Exception:
        restarts = 0
    if restarts > MAX_NUMBERING_RESTARTS:
        report['skipped'] = 'numbering_restarts'
        return report

    cache = load_cache(cache_path) if cache_path else {}
    fresh = {}
    total = len(short)
    for n, s in enumerate(short, 1):
        idx = s['page']
        raw = page_texts[idx]
        key = str(idx)
        entry = cache.get(key)
        if entry is None:
            if ocr_fn is None:
                continue
            if progress:
                progress(f"Re-reading page {idx + 1} ({n} of {total}) — the OCR skipped part of it")
            bands = locate_bands(reader.pages[idx], raw, s['runs'])
            reads = []
            try:
                for low, high, _how in bands:
                    reads.append(ocr_fn(cropped_page_pdf(pdf_path, idx, (low, high))))
            except Exception as exc:  # one failed re-read must not fail the conversion
                print(f"  ⚠️ page {idx + 1}: re-read failed ({str(exc)[:120]})")
                continue
            entry = {'bands': [[round(lo, 1), round(hi, 1)] for lo, hi, _h in bands],
                     'how': bands[0][2], 'markdown': '\n\n'.join(reads)}
            fresh[key] = entry
        new_md, added = splice_band_text(pages[idx].get('markdown') or '', entry.get('markdown') or '',
                                         raw, s['runs'])
        if added:
            pages[idx]['markdown'] = new_md
        report['repaired'].append({'page': idx, 'lost': s['lost'], 'how': entry.get('how'),
                                   'added_paragraphs': len(added),
                                   'added_chars': sum(len(p) for p in added)})
    if fresh and cache_path:
        merged = dict(cache)
        merged.update(fresh)
        try:
            cache_path.write_text(json.dumps({'version': CACHE_VERSION, 'pages': merged}),
                                  encoding='utf-8')
        except OSError:
            pass
    return report
