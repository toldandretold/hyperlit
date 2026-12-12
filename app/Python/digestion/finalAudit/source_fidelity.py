"""Is the converted book what its SOURCE says? For a born-digital source we hold page by page (the
marxists.org lane: the stitched EPUB's pages), every count the pipeline keeps can be clean while the
book is wrong — 141 of Marx's Mathematical Manuscripts' 168 notes were missing, a glossary's names were
deleted with their links ("(See )"), and the lint, reading only the output, saw shapes rather than
losses. This compares the finished book against the source, the way `footnote_meta.json` `integrity`
does for a PDF.

Two halves, because they run in two processes:

  build_witness(pages)   in the EPUB normaliser, which has the pages: each source block's words, each
                         source note marker (the words before it + its note's text), the image count.
                         -> source_witness.json
  assess(output_dir)     at the end of process_document, once nodes.jsonl / footnotes.jsonl exist.
                         -> source_fidelity.json, read by the conversion lint (App\\Services\\Conversion
                         \\ConversionLint::evidenceFor) as wrong_note_link / marker_lost / lost_text /
                         lost_page / lost_image findings.

What it refuses to call a loss, because each was a false alarm on the eleven books it was built on:
note markers (they are renumbered by design, and "[aj]" is two letters of a marker, not a word), a
drop capital ("T he" is one word), single letters, digits, and punctuation. A finding is a place to
look; the excerpt carries the source's own words.
"""
import html as _html
import json
import os
import re

from bs4 import BeautifulSoup, NavigableString, Tag

from shared.site_furniture import is_nav_block, unlinked_contents_run

WITNESS_FILE = 'source_witness.json'
FIDELITY_FILE = 'source_fidelity.json'
VERSION = 1

_BLOCKS = ('p', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'td', 'th', 'dd', 'dt', 'blockquote', 'pre',
           'caption', 'figcaption', 'div')
_CONTAINERS = ('p', 'li', 'table', 'blockquote', 'div', 'ul', 'ol', 'dl', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6')
# A note marker as printed: a number, one or two letters, a roman numeral, a star/dagger run, a starred
# or lettered number — bare, bracketed or with its full stop.
_MARKER_RE = re.compile(r'^[\[(]?\s*(?:note|\d{1,4}[a-z*†‡]{0,3}|[a-z]{1,2}|[ivxlc]{1,6}|[*†‡§¶#+]{1,6}\d{0,3})\s*[\])]?\.?$', re.I)
_BRACKET_MARKER_RE = re.compile(r'[\[(]\s*(?:note|\d{1,4}[a-z*†‡]{0,3}|[a-z]{1,2}|[ivxlc]{1,6}|[*†‡§¶#+]{1,6}\d{0,3})\s*[\])]', re.I)
_WORD_RE = re.compile(r'[^\W\d_]{2,}')
WINDOW = 6          # words per comparison window
STRIDE = 3
MAX_FINDINGS = 60   # per kind, per book — enough to see the pattern, small enough to store


_BARE_ENTITY_RE = re.compile(r'&([a-zA-Z]{2,8})(?![;a-zA-Z])')


def _unescape(text):
    """A literal entity in the source ("pp. 141&ndash,142", Draper — no semicolon) is printed decoded."""
    return _html.unescape(_BARE_ENTITY_RE.sub(r'&\1;', text or ''))


def words(text):
    text = _BRACKET_MARKER_RE.sub(' ', _unescape(text))
    return _WORD_RE.findall(text.lower())


def _variants(text):
    """A block's word list, and — when it opens with a lone capital — the same with that capital joined
    to the next word. A drop capital is set apart ("T he voice" is "The voice") but so is a one-letter
    word ("A conference", "I greet"), and only the book can say which it was."""
    out = [words(text)]
    if re.match(r'^\W*[A-Z]\s+\w', text or ''):
        out.append(words(re.sub(r'^(\W*[A-Z])\s+', r'\1', text)))
    return out


def fold(text):
    """Letters only, lower-case — the key two renderings of one passage share."""
    return re.sub(r'[\W\d_]+', '', _BRACKET_MARKER_RE.sub(' ', _unescape(text)).lower())


# MIA's inline note: the note's text set INSIDE the paragraph, in a span right after its marker, the
# paragraph carrying on after it (One Step Forward, Two Steps Back). It is a note, not paragraph text.
_SIDEBAR = 'footnote-as-sidebar'
# The transcriber's line standing where such a note was. Furniture: the book rightly drops it.
_MOVED_NOTE_RE = re.compile(r'^\W*note:\s*this footnote has been moved into the body of the document\W*$', re.I)


def _is_sidebar(el):
    return isinstance(el, Tag) and _SIDEBAR in (el.get('class') or [])


def _printed(node):
    """A text node a reader sees. Doctype, comment, CDATA and declaration nodes are NavigableString
    subclasses too, and a `<!DOCTYPE HTML PUBLIC …>` stranded mid-sentence (The Case of Leon Trotsky)
    read as words the book had lost."""
    return type(node) is NavigableString


# A note citing another note: "Peretz (<a href="#n1">n1</a>)" (Draper). The book makes it a marker
# that opens note 1, so on both sides it is a marker, not two letters of text.
# Numbered only: a word-only one ("see <a>fn.</a> on p. 90") keeps its word in the book.
_CROSS_REF_RE = re.compile(r'^(?:ref\.?\s*)?(?:n|fn|note)\.?\s*\d{1,4}[a-z]?$', re.I)


# A note's way back printed as a word ("[RETURN]", Lafargue): the converter drops it, as it does a
# numbered backlink.
_BACKLINK_WORD_RE = re.compile(r'^(?:return|back|top|back to text|return to text|↩|↑|\^)$', re.I)


def _is_marker_el(el):
    if not isinstance(el, Tag) or el.name not in ('sup', 'a'):
        return False
    text = el.get_text(strip=True) or ''
    in_page = el.name == 'a' and (el.get('href') or '').count('#') == 1
    # "see <a>fn.</a> on p. 90" (Draper): an unbracketed "fn." or "note" link is the WORD, which the
    # book keeps beside the marker it becomes — not two letters of a marker.
    if el.name == 'a' and re.match(r'^(?:fn|note)\.?$', text, re.I):
        return False
    return bool(_MARKER_RE.match(text)) or (
        in_page and (bool(_CROSS_REF_RE.match(text)) or bool(_BACKLINK_WORD_RE.match(text))))


# The word a cross-reference keeps in the book — CrossReferenceLinker's own rule
# (footnote_link_rules.py): a link reading "note 13" / "Footnote 4" / "fn. 3" becomes "note" + marker.
_CROSS_REF_WORD_RE = re.compile(r'^\s*(footnote|note|fn\.)\s*\d', re.I)


def _cross_ref_word(el):
    if el.name != 'a' or (el.get('href') or '').count('#') != 1:
        return None
    m = _CROSS_REF_WORD_RE.match(el.get_text() or '')
    return m.group(1) if m else None


def _block_text(block):
    """A block's printed words with note markers removed, and a drop capital joined to its word
    (`<span class="cap">T</span>he` / `T<span>HE</span>` — one word, not "T he")."""
    parts = []
    worded = set()
    for node in block.descendants:
        if _printed(node):
            hidden = [p for p in node.parents if p is not block and isinstance(p, Tag) and (_is_marker_el(p) or _is_sidebar(p))]
            if hidden:
                # "See <a href="#n13">note 13</a>": the converter keeps the WORD beside the marker it
                # makes ("See note¹³"), so the source keeps it too — dropped whole, the book read as
                # carrying a word the source lacks: lost text and a wrong note on every such line.
                word = _cross_ref_word(hidden[-1])
                if word and id(hidden[-1]) not in worded:
                    worded.add(id(hidden[-1]))
                    parts.append(f' {word} ')
                continue
            parts.append(str(node))
    text = ''.join(parts)
    return re.sub(r'\s+', ' ', text).strip()


def _leaf_blocks(body):
    for el in body.find_all(_BLOCKS):
        if el.find(_CONTAINERS):
            continue
        yield el


# ------------------------------------------------------------------ the witness (normaliser side)

def build_witness(pages):
    """pages: [(page file name, xhtml string)] in reading order -> the witness dict."""
    witness = {'version': VERSION, 'pages': [], 'notes': [], 'images': 0}
    seen = set()
    for name, html in pages:
        if name in seen:
            continue                        # a spine entry repeated: one page (the normaliser skips it too)
        seen.add(name)
        soup = BeautifulSoup(html, 'html.parser')
        body = soup.body or soup
        witness['images'] += len(body.find_all('img'))
        blocks = []
        # An unlinked contents list the normaliser removes (its entries, never the ones it keeps).
        dropped = set()
        for h in body.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']):
            found = unlinked_contents_run(h)
            if found:
                run, kept = found
                dropped.update(id(x) for x in [h] + run if not any(x is k for k in kept))
        for el in _leaf_blocks(body):
            if id(el) in dropped:
                continue
            if 'updat' in (el.get('class') or []):
                continue                    # the page footer the normaliser removes ("Last updated on…")
            if is_nav_block(el):
                continue                    # "Next chapter | Contents" — removed by the normaliser too
            text = _block_text(el)
            if _MOVED_NOTE_RE.match(text):
                continue
            # A note's printed label, "Note." / "Note:" — the converter takes it off the note it
            # labels (the Civil War in France's "Note. Throughout this document…").
            text = re.sub(r'^\s*note\s*[.:]\s*', '', text, flags=re.I)
            if len(words(text)) >= 4:
                # Cut long blocks at a word boundary: a cut word ("humil") is a word the book cannot have.
                blocks.append(text if len(text) <= 4000 else text[:4000].rsplit(' ', 1)[0])
        witness['pages'].append({'file': name, 'blocks': blocks})
        witness['notes'].extend(_source_notes(body, name))
    return witness


def _source_notes(body, page):
    """Each in-page note reference the source makes, with the words standing before it and the text of
    the note it opens. A reference is a marker-shaped link pointing FORWARD at a block that either links
    back to it (the reciprocal pair nearly every marxists.org page uses) or opens with the same marker."""
    by_id = {}
    for el in body.find_all(True):
        if el.get('id'):
            by_id.setdefault(el['id'], el)
    order = {id(el): i for i, el in enumerate(body.find_all(True))}
    targets = {a['href'].split('#', 1)[1] for a in body.find_all('a', href=True)
               if '#' in a['href'] and _MARKER_RE.match(a.get_text(strip=True) or '')}
    back_to = {}
    for x in body.find_all('a', href=True, id=True):
        if '#' in x['href']:
            back_to.setdefault(x['href'].split('#', 1)[1], []).append(x)
    out = []
    for a in body.find_all('a', href=True):
        label = a.get_text(strip=True)
        if not _MARKER_RE.match(label or '') or '#' not in a['href']:
            continue
        target = by_id.get(a['href'].split('#', 1)[1])
        target = _mistyped_href_target(a, label, target, back_to) or target
        if target is None or order.get(id(target), -1) <= order.get(id(a), 0):
            continue                                            # a backlink points backward
        block = (target if _is_sidebar(target) else target.find_parent(_is_sidebar)) \
            or (target if target.name in _BLOCKS else target.find_parent(_BLOCKS))
        if block is None or a in block.descendants:
            continue
        back = a.get('id') and block.find('a', href=re.compile('#' + re.escape(a['id']) + '$'))
        opening = fold(block.get_text(' ', strip=True))[:8]
        # The label's own letters: fold() strips a bracketed marker as noise, so fold("[a]") is ''
        # and no note marked [a] (Engels' Debates on the Law on Thefts of Wood) was ever checked.
        # Digits too: a note that opens "1. Cf. …" with no backlink to the marker (James's State
        # Capitalism and World Revolution) is matched by its number.
        bare = re.sub(r'[\W_]+', '', label.lower())
        raw_opening = re.sub(r'[\W_]+', '', block.get_text(' ', strip=True).lower())[:8]
        if not back and not (opening.startswith(bare or '\0') or raw_opening.startswith(bare or '\0')):
            continue
        host = a.find_parent(_BLOCKS)
        if host is None:
            continue
        before = _text_before(host, a)
        note = _note_text(block, target, targets)
        if len(fold(before)) < 12 or len(fold(note)) < 3:
            continue
        out.append({'page': page, 'marker': label, 'before': before[-120:], 'note': note[:400]})
    return out


_LABEL_NUMBER_RE = re.compile(r'^[\[(]?(\d{1,3})[\])]?\.?$')


def _mistyped_href_target(a, label, target, back_to):
    """The note a marker really opens when its href was mistyped. James's World Revolution, p001:
    `<a href="#p001-n31" id="p001-a3">[3]</a>` while note "3." links back to `#p001-a3` and note
    "31." to `#p001-a31`. All three of the page's signals must agree, the same rule the converter
    applies (`_retarget_mistyped_marker_links`): the marker's number, the number of the one note that
    links back to it, and a different number on the note the href names (or no note at all: a marker
    linked to itself, Luxemburg's Martinique). Otherwise None."""
    want = _LABEL_NUMBER_RE.match(label or '')
    if not want or not a.get('id') or target is None:
        return None
    backs = [b for b in back_to.get(a['id'], []) if b is not a]
    if len(backs) != 1 or backs[0] is target:
        return None
    back = _LABEL_NUMBER_RE.match(backs[0].get_text(strip=True))
    if not back or back.group(1) != want.group(1):
        return None
    if target is a:                         # linked to itself (Luxemburg, Martinique): opens nothing
        return backs[0]
    got = _LABEL_NUMBER_RE.match(target.get_text(strip=True))
    if not got or got.group(1) == want.group(1):
        return None
    return backs[0]


def _note_text(block, target, targets):
    """The note `target` opens: from it to the next note's anchor or line break inside the same block.
    One block can hold a whole run of notes (Marx's Mathematical Manuscripts: a page's notes in one
    `<p>` split by `<br/>`), and the block's whole text is then every note at once."""
    started, parts, worded = False, [], set()
    for node in block.descendants:
        if not started:
            started = node is target
            continue
        if isinstance(node, Tag):
            if node.name == 'br':
                if ''.join(parts).strip():
                    break
                continue
            if node.get('id') in targets and node is not target:
                break
            continue
        if not _printed(node):
            continue
        hidden = [p for p in node.parents if p is not block and isinstance(p, Tag) and _is_marker_el(p)]
        if hidden:
            # "See <a href="#b9">note 9</a>" inside a note: the book keeps the WORD beside the marker
            # it makes, as _block_text does for a whole block. Dropped whole here, Trotsky's note 14
            # ("4th August 1914: See note 9.") read "See ." against the book's "See note." and its
            # correct link was listed as opening the wrong note.
            word = _cross_ref_word(hidden[-1])
            if word and id(hidden[-1]) not in worded:
                worded.add(id(hidden[-1]))
                parts.append(f' {word} ')
            continue
        parts.append(str(node))
    text = re.sub(r'\s+', ' ', ''.join(parts)).strip()
    # Short notes are real notes ("See p.76", "Ibid."): fall back to the block only when nothing follows.
    return text if fold(text) else _block_text(block)


def _text_before(block, target):
    parts = []
    for node in block.descendants:
        if node is target:
            break
        if _printed(node):
            if any(_is_marker_el(p) for p in node.parents if p is not block and isinstance(p, Tag)):
                continue
            parts.append(str(node))
    return re.sub(r'\s+', ' ', ''.join(parts)).strip()


def write_witness(output_dir, pages):
    witness = build_witness(pages)
    with open(os.path.join(output_dir, WITNESS_FILE), 'w', encoding='utf-8') as fh:
        json.dump(witness, fh, ensure_ascii=False)
    return witness


# ------------------------------------------------------------------ the comparison (after the book is written)

def _load_jsonl(path):
    rows = []
    if os.path.isfile(path):
        with open(path, encoding='utf-8') as fh:
            for line in fh:
                line = line.strip()
                if line:
                    try:
                        rows.append(json.loads(line))
                    except ValueError:
                        pass
    return rows


def _book_texts(nodes, footnotes):
    """(texts of every node and note with markers removed, [(words before a marker, its note's text)])."""
    note_text = {}
    for f in footnotes:
        fid = f.get('footnoteId') or f.get('footnote_id')
        if fid:
            note_text[fid] = _block_text(BeautifulSoup(f.get('content') or '', 'html.parser'))
    texts, markers = [], []

    def scan(html):
        soup = BeautifulSoup(html or '', 'html.parser')
        for sup in soup.find_all('sup', class_='footnote-ref'):
            host = sup.find_parent(_BLOCKS) or soup
            markers.append((_text_before(host, sup), note_text.get(sup.get('id'), '')))
        for sup in soup.find_all('sup', class_='footnote-ref'):
            sup.decompose()
        # Block by block, as the source side reads it: a table's cells are separate blocks, and one
        # text for the whole node glued "…considers right" to the next cell's "Right is…".
        leaves = list(_leaf_blocks(soup))
        texts.extend(_block_text(b) for b in leaves) if leaves else texts.append(_block_text(soup))

    for n in nodes:
        scan(n.get('content'))
    for f in footnotes:
        scan(f.get('content'))
    return texts, markers


def assess(output_dir):
    """Compare the book in `output_dir` with its source witness; write and return the verdict (None when
    there is no witness — any book that is not a born-digital source we hold page by page)."""
    wpath = os.path.join(output_dir, WITNESS_FILE)
    if not os.path.isfile(wpath):
        return None
    with open(wpath, encoding='utf-8') as fh:
        witness = json.load(fh)
    nodes = _load_jsonl(os.path.join(output_dir, 'nodes.jsonl'))
    footnotes = _load_jsonl(os.path.join(output_dir, 'footnotes.jsonl'))
    texts, markers = _book_texts(nodes, footnotes)

    blob = ' ' + ' '.join(' '.join(words(t)) for t in texts) + ' '
    result = {'version': VERSION, 'lost_text': [], 'lost_page': [], 'wrong_note': [], 'marker_lost': [],
              'lost_image': None, 'checked': {'blocks': 0, 'notes': 0}}

    # Text: every source block's words, in order, somewhere in the book (body or notes).
    previous = ''
    for page in witness.get('pages', []):
        lost_here = 0
        for text in page.get('blocks', []):
            result['checked']['blocks'] += 1
            missing, wins = None, []
            for w in _variants(text):
                cand = [' ' + ' '.join(w[i:i + WINDOW]) + ' ' for i in range(0, max(1, len(w) - WINDOW + 1), STRIDE)]
                miss = [x.strip() for x in cand if x not in blob]
                if missing is None or len(miss) < len(missing):
                    missing, wins = miss, cand
            if missing:
                lost_here += 1 if len(missing) * 2 >= len(wins) else 0
                if len(result['lost_text']) < MAX_FINDINGS:
                    result['lost_text'].append({
                        'page': page.get('file'), 'before': previous[-120:],
                        'excerpt': text[:200], 'missing': missing[0],
                        'share': round(len(missing) / max(1, len(wins)), 2)})
            previous = text
        n = len(page.get('blocks', []))
        if n >= 3 and lost_here * 5 >= n * 4:
            result['lost_page'].append({'page': page.get('file'), 'blocks': n, 'lost': lost_here,
                                        'excerpt': (page.get('blocks') or [''])[0][:160]})

    # Notes: the marker that stands after the same words opens the same note.
    index = {}
    for before, note in markers:
        key = fold(before)[-24:]
        if len(key) >= 12:
            index.setdefault(key, []).append(note)
    folded_blob = fold(' '.join(texts))
    for src in witness.get('notes', []):
        key = fold(src['before'])[-24:]
        if len(key) < 12:
            continue
        result['checked']['notes'] += 1
        want = fold(src['note'])
        candidates = index.get(key)
        if not candidates and len(key) < 24:
            # The witness keeps only the last stretch of text before a marker, and where that is
            # mostly figures ("… = 2,640 Total: 8,690", Luxemburg) it folds to fewer than 24
            # letters while the book's key is a full 24. Same words, so match on the shorter end.
            candidates = [n for k, notes in index.items() if k.endswith(key) for n in notes] or None
        if not candidates:
            if key in folded_blob and len(result['marker_lost']) < MAX_FINDINGS:
                result['marker_lost'].append({'page': src['page'], 'marker': src['marker'],
                                              'context': src['before'][-90:], 'note': src['note'][:160]})
            continue
        if not any(_same_note(want, fold(c)) for c in candidates) and len(result['wrong_note']) < MAX_FINDINGS:
            result['wrong_note'].append({'page': src['page'], 'marker': src['marker'],
                                         'context': src['before'][-90:], 'note': src['note'][:160],
                                         'opens': (candidates[0] or '(an empty note)')[:160]})

    out_images = sum(len(re.findall(r'<img\b', n.get('content') or '')) for n in nodes)
    if out_images < witness.get('images', 0):
        result['lost_image'] = {'source': witness.get('images', 0), 'book': out_images}

    with open(os.path.join(output_dir, FIDELITY_FILE), 'w', encoding='utf-8') as fh:
        json.dump(result, fh, ensure_ascii=False, indent=1)
    return result


def _same_note(want, got):
    if not want or not got:
        return False
    head = min(30, len(want), len(got))
    return want[:head] in got or got[:head] in want
