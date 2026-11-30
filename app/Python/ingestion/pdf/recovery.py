"""Phase ③ — footnote RECOVERY + fidelity: resurrect mangled/missed notes from the PDF bytes via pypdf (mojibake re-OCR, missing-def fill), fix mangled URLs, and assess_harvest_fidelity (whose bug is a missing/duplicated footnote — ours vs an upstream OCR ceiling)."""
import sys
import os
import json
import re
import argparse
import difflib
import html
import base64
from pathlib import Path
from collections import Counter
from statistics import median
from mistralai.client import Mistral
from pypdf import PdfReader, PdfWriter

from ingestion.pdf.pdf_shared import *  # noqa: F401,F403
from ingestion.pdf.pdf_shared import _TOC_ENTRY_TAIL_RE, _DATE_LINE_RE  # underscored — not in import *

_BRACKETED_URL_RE = re.compile(r'<(https?://[^<>]{4,300})>')
_WS_RE = re.compile(r'\s+')



# ONE extraction per page per PDF per run. Several passes read the whole text layer — mangled-URL
# repair, the footnote-def recovery, the page texts for marker resurrection, the PUA digit scan —
# and each used to re-extract every page: a ~1,000-page book ran pypdf's extract_text 7,406 times
# (845 of 1,027 profiled seconds, cb7aef7e), past the regression harness's timeout and a long
# stall in prod's serial import worker. pypdf's plain extraction is deterministic, so the cached
# string is exactly what a fresh call returns. Keyed by path + size + mtime so a replaced file is
# never served stale.
_LAYER_TEXT_CACHE = {}


def layer_page_texts(pdf_path, reader=None):
    """Plain extract_text() of every page of `pdf_path`, as a list (None where pypdf raised)."""
    import os as _os
    try:
        st = _os.stat(pdf_path)
        key = (_os.path.realpath(pdf_path), st.st_size, st.st_mtime_ns)
    except (OSError, TypeError):
        key = None
    if key is not None and key in _LAYER_TEXT_CACHE:
        return _LAYER_TEXT_CACHE[key]
    reader = reader or PdfReader(pdf_path)
    texts = []
    for page in reader.pages:
        try:
            texts.append(page.extract_text())
        except Exception:
            texts.append(None)
    if key is not None:
        _LAYER_TEXT_CACHE.clear()          # one book per process; never hold two
        _LAYER_TEXT_CACHE[key] = texts
    return texts

def _url_segments(url):
    """The path segments of a URL as the bag an HTML parser leaves of them: lower-cased, unique."""
    rest = re.sub(r'^https?://[^/]+', '', url)
    return frozenset(seg.lower() for seg in rest.split('/') if seg)


def fix_mangled_urls(text, pdf_path):
    """Fix URLs mangled by Mistral OCR into HTML-attribute format.

    OCR produces: <https: about-matrade="" en="" www.example.com="">
    Real URL is:  <https://www.example.com/en/about-matrade/>

    Uses pypdf to extract real URLs and matches by domain.
    """
    # Find all mangled URLs
    mangled_pattern = re.compile(r'<https?:\s[^>]*?=""[^>]*>')
    mangled_urls = mangled_pattern.findall(text)
    if not mangled_urls:
        return text

    # Extract real URLs from pypdf (all pages)
    real_urls = []
    for page_text in layer_page_texts(pdf_path):
        page_text = page_text or ''
        # pypdf URLs may span lines; capture generously
        for m in re.finditer(r'https?://[^\s>)\]]+', page_text):
            real_urls.append(m.group().rstrip('.,;:'))
        # A URL printed in angle brackets — the very shape OCR mangles — often wraps across a
        # line, and the scan above then stops at the line end. Inside the brackets the extent
        # is unambiguous, so the line break is simply removed.
        for m in _BRACKETED_URL_RE.finditer(page_text):
            real_urls.append(_WS_RE.sub('', m.group(1)).rstrip('.,;:'))

    # Build domain → [url, url, ...] map (preserving order)
    from collections import defaultdict
    domain_map = defaultdict(list)
    for url in real_urls:
        m = re.match(r'https?://([^/]+)', url)
        if m:
            domain_map[m.group(1).lower()].append(url)

    # Track which real URLs have been used per domain
    domain_used = defaultdict(int)

    def replace_mangled(m):
        mangled = m.group(0)
        # Extract attributes (the ="" parts)
        attrs = re.findall(r'([\w./?&=%~+:@!-]+)=""', mangled)
        if not attrs:
            return mangled

        # Identify domain: attribute with dots that looks like a hostname
        domain = None
        for attr in attrs:
            if re.match(r'^[\w-]+\.[\w.-]+\.\w{2,}$', attr):
                domain = attr.lower()
                break
        # Fallback: any attr with a dot
        if not domain:
            for attr in attrs:
                if '.' in attr and not attr.endswith('.pdf') and not attr.endswith('.html'):
                    domain = attr.lower()
                    break

        # IDENTITY first: the mangling keeps every path segment (lower-cased, de-duplicated,
        # sorted), so the real URL on this domain with the SAME bag of segments is this one.
        # Position alone is not identity — the nth mangled tag is the nth layer URL only while
        # the two lists stay in step, and one URL the OCR did not mangle (or one the layer wraps)
        # shifts every later note onto its neighbour's address (9d0400c9: note 5 printed
        # …/ArchivePDFs/87.pdf shipped as the site root, note 1 as …/69.pdf).
        if domain and domain in domain_map:
            want = frozenset(a.lower() for a in attrs if a.lower() != domain)
            same = []
            for u in domain_map[domain]:
                if _url_segments(u) == want and u not in same:
                    same.append(u)
            if same:
                # More than one only when two URLs share their segments in a different order
                # or casing; nothing here can tell those apart, and the first is no worse a
                # guess than position was.
                return f'<{same[0]}>'
            # The OCR can also DROP a segment ("…/raya/ArchivePDFs/5824.pdf" arrived without
            # "raya"). What survived still names the URL when exactly one on this domain
            # carries all of it — never for an empty bag, which every URL contains.
            if want:
                holds = []
                for u in domain_map[domain]:
                    if want <= _url_segments(u) and u not in holds:
                        holds.append(u)
                if len(holds) == 1:
                    return f'<{holds[0]}>'

        if domain and domain in domain_map:
            idx = domain_used[domain]
            urls = domain_map[domain]
            if idx < len(urls):
                domain_used[domain] += 1
                return f'<{urls[idx]}>'
            # More mangled than real — reconstruct
        # No pypdf match — reconstruct from parts
        if domain:
            path_parts = [a for a in attrs if a.lower() != domain]
            return f'<https://{domain}/{"/".join(path_parts)}>'
        return mangled

    text = mangled_pattern.sub(replace_mangled, text)
    # Remove closing tags: </https:>
    text = re.sub(r'</https?:[^>]*>', '', text)
    return text


# A note that opens LOWERCASE because it opens with scholarly apparatus rather than a sentence:
# "6  cf. Fuchs/Hofkirchner/Klauninger (2001)". The def scan otherwise demands an uppercase /
# quote / paren opener (a plain lowercase line after a number is far more often a numbered list
# item or a wrapped table row), so a whole note went missing (7fa30289 fn 6). The vocabulary is
# closed on purpose — these words open a REFERENCE, never a list item.
_APPARATUS_DEF_RE = re.compile(
    r'^(\d{1,3})\s{1,3}((?:cf|ibid|id|e\.g|i\.e|viz|vgl|cp|op\.\s*cit|loc\.\s*cit|siehe|see|'
    r'quoted|cited|translated|trans)\b[.,]?\s.{2,})', re.IGNORECASE)


# A page-bottom note the text layer glued to the end of ANOTHER line: a 3-plus-space run (the
# footnote rule), the note number, then the note. Captured to the end of the line or the next big
# gap. The text must open like a definition (capital / quote / paren / URL — the same vocabulary the
# line-anchored scan uses) and run at least MIN_GAP_DEF_CHARS, because a stray "…   12 Value" in a
# table row is the shape to avoid; recovery only ever injects for an ORPHANED marker anyway.
MIN_GAP_DEF_CHARS = 25
_GAP_DEF_RE = re.compile(
    r'(?:^|\s{3,})(\d{1,3})[ \t]((?:[A-Z"\'(“‘„«»]|' + DEF_URL_OPENER + r')[^\n]*?)(?=\s{3,}|$)',
    re.MULTILINE)


# A page of prose is ~14-17% spaces (measured across the corpus books whose text
# layer works). Some PDFs encode no space glyphs at all, so pypdf returns one
# run-together word per line — soviet_marxism measures 0.000, and its "defs" are
# junk like "PoliticalTenetsworldcouldbestabilizedandhierarcbically". Such a page
# cannot witness anything: not which notes exist, not what they say.
_MIN_SPACE_RATIO = 0.04


def pypdf_text_is_usable(text):
    """False when a pypdf page text has no word separation to offer.

    Guards every consumer of the text layer: def extraction (which otherwise
    pattern-matches run-together prose as a definition), marker resurrection,
    and the definition-text repair — a witness with no spaces would be aligned
    against good OCR and "repaired" into nonsense.

    Judged at EVERY length, deliberately. An earlier version exempted pages
    under 200 characters as "too short to judge", which let soviet_marxism's
    front matter through as defs 1, 7, 23 and 201
    ("SovietMarxismACRITICALANALYSISByHerbertMarcuse", "PARTl:POLITICALTENETS").
    A page holding only run-together text has nothing to witness whatever its
    length, and refusing a short page costs nothing — there are no definitions
    on it to recover. (Consequence to know: a page whose text is one long URL,
    or a script that does not separate words, is refused on the same rule.)
    """
    if not text:
        return False
    return (text.count(' ') / len(text)) >= _MIN_SPACE_RATIO


_LONE_DIGIT_LINE_RE = re.compile(r'^\s*(\d{1,3})\s*$')
_LONE_NOTE_OPENER_RE = re.compile(
    r"""["'(\u201c\u2018\u201e\u00ab\u00bb]?\s?[A-Z\u00c0-\u00de]|https?://|www\.|\d+\s[A-Za-z]""")
LONE_NOTE_MAX_CHARS = 700
# How many body markers the layer must set on their own line before that layout is trusted to
# correct the OCR's marker numbers.
MIN_LONE_LINE_SEAMS = 4
LONE_SEAM_TAIL = 16


def _lone_line_note_run(lines):
    """A page-bottom note block whose NUMBERS each sit on a line of their own.

    Some producers emit every superscript as its own text run, so the layer reads
    "…or 'rationality'⏎1⏎." in the body and "⏎1⏎ Kurzweil (1990)." at the foot (03e9f2f7 — the
    line-anchored rules found none of its 31 notes and took the numbered section headings for
    notes instead). The block is the page's LAST run of such lines: numbers climbing by one, each
    followed by a line that opens like a note, the first one standing under a blank line (the
    footnote rule). A body marker fails the opener test or breaks the count, which ends the run.

    Returns [(line_index, number)]."""
    lone = [(i, int(m.group(1))) for i, line in enumerate(lines)
            for m in [_LONE_DIGIT_LINE_RE.match(line)] if m]

    def opens_a_note(i):
        for line in lines[i + 1:i + 3]:
            if line.strip():
                return bool(_LONE_NOTE_OPENER_RE.match(line.strip()))
        return False

    run = []
    for i, n in reversed(lone):
        if not opens_a_note(i) or (run and n != run[0][1] - 1):
            break
        run.insert(0, (i, n))
    if not run or run[0][0] == 0 or lines[run[0][0] - 1].strip():
        return []
    # The note block is the LAST thing on the page. Ordinary "N Text" notes numbered at or below
    # the run's own numbers standing UNDER it mean the run is in the body: a superscript marker
    # the layer split onto its own line ("…theoretical framework.⏎⏎2⏎In the early 1960s…" over
    # "1 See …⏎2 A quite simple…", 70a83df1). Taken as the block, it handed note 2 the body
    # paragraph below the marker and dropped the real note — a marker opening the wrong note.
    top = run[-1][1]
    for line in lines[run[-1][0] + 1:]:
        m = re.match(r'^\s*(\d{1,3})\s{1,3}["\'(“‘]?[A-Z][a-z]', line)
        if m and int(m.group(1)) <= top:
            return []
    return run


def _lone_line_note_defs(lines):
    run = _lone_line_note_run(lines)
    defs = []
    for k, (i, n) in enumerate(run):
        end = run[k + 1][0] if k + 1 < len(run) else len(lines)
        parts = []
        for line in lines[i + 1:end]:
            if not line.strip():
                if parts:
                    break
                continue
            if sum(len(x) for x in parts) + len(line.strip()) > LONE_NOTE_MAX_CHARS:
                break
            parts.append(line.strip())
        text = ' '.join(parts)
        if len(text) >= 3:
            defs.append((n, text))
    return defs


def extract_lone_line_marker_seams(page_texts):
    """Body markers the layer sets on a line of their own → [(page, number, tail)].

    `tail` is the folded end of the line the marker hangs on. A lone number only counts when
    text stands on both sides of it (a folio has the page edge on one), above the note block."""
    seams = []
    for page_idx in sorted(page_texts or {}):
        lines = (page_texts[page_idx] or '').split('\n')
        run = _lone_line_note_run(lines)
        body_end = run[0][0] if run else len(lines)
        for i in range(1, body_end - 1):
            m = _LONE_DIGIT_LINE_RE.match(lines[i])
            if not m or not lines[i - 1].strip() or not lines[i + 1].strip():
                continue
            tail = re.sub(r'[^a-z0-9]+', '', lines[i - 1].lower())[-LONE_SEAM_TAIL:]
            if len(tail) >= 10:
                seams.append((page_idx, int(m.group(1)), tail))
    return seams


def reconcile_markers_with_lone_line_seams(markdown, page_texts):
    """Hold the OCR's marker NUMBERS to the layer, where the layer sets each marker on its own line.

    The OCR reads a superscript by eye and gets some wrong: 03e9f2f7 prints "ad machinam
    fallacy⁵" and "Big Science¹⁶" and shipped them as 6 and 18 — each opening another note's
    text — plus a marker 5 on "XVII" where the page has an ordinal. In this layout the layer
    states every marker's number and the words it hangs on, so each is checked in place:

      * a marker standing on a witnessed seam under the wrong number takes the layer's number;
      * a marker that then shares its number with a witnessed one, and has no seam of its own,
        is not a marker and goes back to plain text.

      * a seam with no marker on it gets one, when its note exists unlinked and the words it
        hangs on occur exactly once in the body.

    Returns (markdown, corrected, removed, planted)."""
    seams = extract_lone_line_marker_seams(page_texts)
    if len(seams) < MIN_LONE_LINE_SEAMS:
        return markdown, [], [], []
    def_nums = {int(n) for n in re.findall(r'(?m)^\[\^(\d+)\]:', markdown)}
    markers = []
    for m in re.finditer(r'\[\^(\d+)\](?!:)', markdown):
        if m.start() == 0 or markdown[m.start() - 1] == '\n':
            continue
        before = re.sub(r'\[\^\d+\]', '', markdown[max(0, m.start() - 120):m.start()])
        tail = re.sub(r'[^a-z0-9]+', '', before.lower())[-LONE_SEAM_TAIL:]
        markers.append([m.start(), m.end(), int(m.group(1)), tail])
    # The words a seam hangs on must name ONE place in the document: "…the United States⏎19⏎"
    # on page 74 has a tail ("unitedstates") the layer repeats on dozens of pages, and matched
    # against the markdown it found the only MARKER ending that way — page 130's "(IPO) in the
    # United States.[^119]" — and renumbered it 19, opening another chapter's note
    # (unctad2019digital, three such). A tail the layer prints over and over witnesses nothing.
    # Twice is allowed: a note often repeats the phrase its marker hangs on ("ad machinam
    # fallacy⁵" and the note on it — bcdbde15, whose correction this must keep).
    layer_folded = re.sub(r'[^a-z0-9]+', '', ' '.join(t or '' for t in page_texts.values()).lower())
    seams = [sm for sm in seams if layer_folded.count(sm[2]) <= 2]
    witnessed, retarget = set(), {}
    for _page, num, tail in seams:
        hits = [k for k, mk in enumerate(markers) if mk[3] and mk[3].endswith(tail[-min(len(tail), len(mk[3])):])
                and len(mk[3]) >= 10]
        if len(hits) != 1:
            continue
        k = hits[0]
        witnessed.add(k)
        if markers[k][2] != num and num in def_nums:
            retarget[k] = num
    final = {k: retarget.get(k, mk[2]) for k, mk in enumerate(markers)}
    witnessed_nums = {final[k] for k in witnessed}
    remove = {k for k in final if k not in witnessed and final[k] in witnessed_nums}
    edits = []                                   # (start, end, replacement)
    corrected, removed, planted = [], [], []
    for k in sorted(set(retarget) | remove):
        start, end, old, _tail = markers[k]
        if k in remove:
            edits.append((start, end, ''))
            removed.append(old)
        else:
            edits.append((start, end, '[^{}]'.format(retarget[k])))
            corrected.append((old, retarget[k]))

    # A seam with NO marker on it: the OCR dropped the superscript. Planted only where the note
    # exists, nothing else carries its number, and the words it hangs on occur once in the body.
    live = {final[k] for k in final if k not in remove}
    first_def = re.search(r'(?m)^\[\^\d+\]:', markdown)
    body_end = first_def.start() if first_def else len(markdown)
    folded, origin = [], []
    for pos, ch in enumerate(markdown[:body_end]):
        low = ch.lower()
        if low.isascii() and low.isalnum():
            folded.append(low)
            origin.append(pos)
    folded = ''.join(folded)
    taken = [(st, en) for st, en, _r in edits]
    for _page, num, tail in seams:
        if num in live or num not in def_nums or len(tail) < LONE_SEAM_TAIL:
            continue
        at = folded.find(tail)
        if at < 0 or folded.find(tail, at + 1) >= 0:
            continue
        pos = origin[at + len(tail) - 1] + 1
        # The OCR may have kept the superscript as inline maths: "Commandos $3^{25}$)".
        maths = re.match(r'\^\{?%d\}?\$' % num, markdown[pos:])
        opened = markdown.rfind('$', max(0, pos - 12), pos)
        if maths and opened >= 0:
            if any(st <= pos <= en for st, en in taken):
                continue
            edits.append((opened, pos + maths.end(),
                          markdown[opened + 1:pos] + '[^{}]'.format(num)))
            live.add(num)
            planted.append(num)
            continue
        while pos < body_end and markdown[pos] in '\'"\u2019\u201d*_)]':
            pos += 1
        # "[^7]:" is how a DEFINITION opens — a marker printed before a colon goes after it.
        if markdown[pos:pos + 1] == ':':
            pos += 1
        if markdown[pos:pos + 1] in ('[', '^', '$', '{') or any(st <= pos <= en for st, en in taken):
            continue
        # Never inside a number: a table figure the layer breaks across lines ("11,823,45⏎3")
        # is a digit alone on its line too, and the marker went into the figure (43872b54).
        if markdown[pos - 1:pos].isdigit() and markdown[pos:pos + 1].isdigit():
            continue
        edits.append((pos, pos, '[^{}]'.format(num)))
        live.add(num)
        planted.append(num)

    if not edits:
        return markdown, [], [], []
    for start, end, replacement in sorted(edits, reverse=True):
        markdown = markdown[:start] + replacement + markdown[end:]
    return markdown, corrected, removed, planted


def extract_pypdf_footnote_defs(pdf_path, running_headers=None):
    """Extract per-page footnote definitions from PDF using pypdf.

    Returns dict: {page_index: [(fn_number, definition_text), ...]}
    """
    reader = PdfReader(pdf_path)
    running_headers = running_headers or set()
    # Build lowercase set for matching
    running_lower = {h.lower().strip() for h in running_headers}

    # Copyright boilerplate pattern to strip from each page
    boilerplate_re = re.compile(
        r'East Asian Policy \d{4}\.\d+:\d+-\d+\. Downloaded from.*$',
        re.DOTALL
    )

    result = {}
    lone_by_page = {}
    _texts = layer_page_texts(pdf_path, reader)
    for page_idx in range(len(reader.pages)):
        text = _texts[page_idx]
        if not text:
            continue
        if not pypdf_text_is_usable(text):
            continue

        # Strip copyright boilerplate
        text = boilerplate_re.sub('', text).rstrip()

        # Split into lines
        lines = text.split('\n')

        # Find footnote definitions: bare number at line start, 1-3 spaces, then text
        defs = []
        current_num = None
        current_text = None

        for line in lines:
            # A note block's first line can come INDENTED: the layer stands the big whitespace run
            # that replaces the footnote rule in front of it ("…could be ⏎␣␣␣…␣1 In this
            # categorization, …"). Matched as written, the line missed every rule below, the
            # note came only through the one-line gap scan further down, and every continuation
            # line was dropped — 5195dc2b's notes ended mid-sentence ("…(CLASSE) was the").
            # Prose openers only: an indented run of LINK notes ("␣␣␣4 http://… 5 For an updated
            # list…") keeps the one-line reading, or the lettered link lines after it ("a. https://…")
            # were swept into it and resurfaced mid-sentence in the body (161d0385).
            if re.match(r'^\s{3,}\d{1,3}\s+["\'(“‘]?[A-Z][a-z]', line):
                line = line.lstrip()
            # Match: number (1-3 digits), 1-3 spaces, then text starting with uppercase, quote, or open paren.
            # GLUED fallback: pypdf renders some superscript def numbers with NO space at all
            # ("1Senate Education and Employment\u2026", deloitte fn 1) \u2014 accept zero-space only when
            # followed by Uppercase-then-lowercase, so "42AM" (a legal section id) never splits.
            m = re.match(r'^(\d{1,3})\s{1,3}((?:[A-Z"\'(\u201c\u2018\u201e\u00ab\u00bb]|' + DEF_URL_OPENER + r').{2,})', line) \
                or re.match(r'^(\d{1,3})([A-Z][a-z].{2,})', line) \
                or _APPARATUS_DEF_RE.match(line)
            if m:
                num = int(m.group(1))
                def_text = m.group(2).strip()

                # Filter out page number lines like "116  east asian policy"
                # Check if the text (lowercased) starts with a running header
                is_page_num = False
                text_lower = def_text.lower().strip()
                for rh in running_lower:
                    if text_lower.startswith(rh):
                        is_page_num = True
                        break

                if is_page_num:
                    continue

                # TOC entry ("01 Executive Summary 05") / cover date ("4 July 2025") \u2014 the same
                # junk shapes the OCR-side def scan guards against (pdf_shared): a def never
                # ends in a bare 1-3-digit page number, and a day-number is not a footnote.
                stripped_line = line.rstrip()
                if _TOC_ENTRY_TAIL_RE.search(stripped_line) or _DATE_LINE_RE.match(stripped_line.strip()):
                    continue

                # Save previous definition if any
                if current_num is not None:
                    defs.append((current_num, current_text))

                current_num = num
                current_text = def_text
            elif current_num is not None:
                # Continuation line: non-empty, starts with lowercase, space, or quote.
                # CAPPED: pypdf's content-stream order can put the page BODY right after the
                # footnote region, and unbounded gluing swallowed it whole (deloitte: a def
                # carrying "1.3.4 Compliance Model Design\u2026" \u2014 an entire page in one footnote).
                # A real citation def (title + report id + wrapped URL) fits well inside the
                # cap; when a continuation would blow past it, close the def instead.
                stripped = line.strip()
                # Page chrome ends the def: a running-header line, a "A | B" header, or a
                # numbered HEADING ("1. Executive Summary") \u2014 pypdf's content stream puts these
                # right after the note area, and gluing them gave "Ibid. 1. Executive Summary
                # Independent Review of \u2026" (deloitte p9 fn 10).
                low = stripped.lower()
                is_chrome = (' | ' in stripped
                             or re.match(r'^\d{1,3}\.\s+\S', stripped)
                             or any(low.startswith(rh) for rh in running_lower if rh))
                if stripped and not is_chrome \
                        and not re.match(r'^\d{1,3}\s{1,3}(?:[A-Z"\'(\u201c\u2018\u201e\u00ab\u00bb]|' + DEF_URL_OPENER + r')', line) \
                        and not re.match(r'^\d{1,3}[A-Z][a-z]', line) \
                        and not _APPARATUS_DEF_RE.match(line) \
                        and len(current_text) + len(stripped) <= 700:
                    current_text += ' ' + stripped
                else:
                    # Non-continuation (or cap reached): save current and reset
                    defs.append((current_num, current_text))
                    current_num = None
                    current_text = None

        # Save final definition
        if current_num is not None:
            defs.append((current_num, current_text))

        # A LINK-ONLY note the text layer never put on its own line. pypdf's content-stream order
        # routinely glues the page-bottom note onto the tail of a body/table line, separated only
        # by the big whitespace run that stands in for the footnote rule ("…a genuine open access
        # ␣␣␣␣2 http://wokinfo.com/…, accessed on July 26, 2013."). Every line-anchored rule above
        # misses it, so ffbb3ac7's notes — almost all bare URLs — were unrecoverable even though
        # the text layer carried each one. A number + URL after a 3-space run is not something else:
        # prose does not indent like that, and recovery only injects for an ORPHANED marker anyway.
        found = {n for n, _t in defs}
        for m in _GAP_DEF_RE.finditer(text):
            num = int(m.group(1))
            body = re.sub(r'\s+', ' ', m.group(2)).strip()
            if num in found or num > 500 or len(body) < MIN_GAP_DEF_CHARS:
                continue
            found.add(num)
            defs.append((num, body))

        # Notes whose number sits on a line of its own outrank a same-numbered line-anchored
        # match on the page: in that layout the latter is a numbered section heading.
        lone_defs = _lone_line_note_defs(lines)
        if lone_defs:
            lone_nums = {n for n, _t in lone_defs}
            defs = [d for d in defs if d[0] not in lone_nums] + lone_defs
            lone_by_page[page_idx] = lone_nums

        if defs:
            result[page_idx] = defs

    # Once that layout is established for the document, a line-anchored match elsewhere under a
    # number one of those notes holds is the same mistake on a page without a note block.
    lone_all = set().union(*lone_by_page.values()) if lone_by_page else set()
    if len(lone_all) >= MIN_LONE_LINE_SEAMS:
        for page_idx in list(result):
            own = lone_by_page.get(page_idx, set())
            kept = [d for d in result[page_idx] if d[0] in own or d[0] not in lone_all]
            if kept:
                result[page_idx] = kept
            else:
                del result[page_idx]

    _unglue_page_numbers(result)
    # Notes the layer ran together on one line are split HERE, once, so every consumer sees the
    # same block. It used to happen only inside the two document-level recovery passes, and the
    # page-level reconciler — which runs first — inserted the unsplit text: "22 http://forbes…
    # 23 http://4-traders…" shipped as one note and marker 23 stayed unlinked (27e44104).
    for page_idx, page_defs in result.items():
        # A number that merely opens a LINE of the note before it: "…gathered 100 million
        # viewers in only⏎6 days, and thus it broke all previous records" read as note 5 and a
        # note 6 beginning "days, and thus" (f8e87370 — a definition nobody points at, and the
        # real note 5 cut mid-sentence). A note does not open lower-case straight after a note
        # that never finished its sentence.
        joined = []
        for n, t in page_defs:
            if (joined and _LOWER_OPENER_RE.match(t)
                    and not _TERMINAL_CLOSE_RE.search(joined[-1][1])):
                joined[-1] = (joined[-1][0], '{} {} {}'.format(joined[-1][1].rstrip(), n, t))
                continue
            joined.append((n, t))
        taken = {n for n, _t in joined}
        split_defs = []
        for n, t in joined:
            split_defs.extend(split_run_on_numbered_def(n, t, taken=taken))
        result[page_idx] = split_defs
    return result


_LOWER_OPENER_RE = re.compile(r'[a-z]{2,}[ ,;]')
_TERMINAL_CLOSE_RE = re.compile(r'[.!?:;)\]"\'\u201d\u2019/]\s*$')


def _unglue_page_numbers(defs_by_page):
    """The printed PAGE NUMBER glued onto the first note's number, in place.

    pypdf's content stream usually puts the printed page number on its own line before
    anything else ("6\\n1Senate Education…"), but not always — deloitte page 7 arrives as
    "75 Department of Employment and Workplace Relations (Cth), Secret ary's…", which is
    the page number 7 and note number 5 with no separator. Read literally that is note 75,
    which belongs to no page map, so the note gets NO WITNESS: its definition shipped with
    a wholly hallucinated URL (dewi.gov.au/insuringintegrity-…) that the text layer could
    have corrected outright.

    Only the FIRST definition on a page can be affected (the page number is drawn before
    the note block), and the evidence has to be positive on three counts before a number is
    rewritten: the digits really do open with this page's own number, the remainder
    continues the document's note run or repairs a DESCENT within the page (a real block
    never descends), and the glued reading is implausibly far above the run. Anything less
    and a genuine note 75 on page 7 would be silently renumbered to 5 — which is the same
    class of damage this whole module exists to undo.
    """
    prev_max = None
    for page_idx in sorted(defs_by_page.keys()):
        page_defs = defs_by_page[page_idx]
        num, text = page_defs[0]
        digits = str(num)
        prefix = str(page_idx + 1)
        page_max = max(n for n, _t in page_defs)

        if digits.startswith(prefix) and len(digits) > len(prefix):
            remainder = digits[len(prefix):]
            rem = int(remainder)
            later = [n for n, _t in page_defs[1:]]
            continues_run = prev_max is not None and rem == prev_max + 1
            repairs_descent = any(rem < n <= num for n in later)
            # The glued reading has to be an outlier, not merely larger.
            implausible = (num > prev_max + 20) if prev_max is not None else (num >= rem * 10)
            if rem >= 1 and not remainder.startswith('0') \
                    and (continues_run or repairs_descent) and implausible:
                page_defs[0] = (rem, text)
                page_max = max(n for n, _t in page_defs)

        prev_max = page_max


def extract_pypdf_page_texts(pdf_path):
    """Raw per-page text from the PDF's own text layer: {page_index: text}. Companion to
    extract_pypdf_footnote_defs for consumers that need the BODY text (marker resurrection)."""
    out = {}
    for i, text in enumerate(layer_page_texts(pdf_path)):
        if text and pypdf_text_is_usable(text):
            out[i] = text
    return out


# A superscript marker as the PDF's text layer renders it: an anchor WORD, the punctuation
# closing its sentence/clause, the digit, then the next word. The layer spaces the digit three
# different ways depending on where the superscript fell in the printed line, so the shapes are
# classified after matching rather than by three near-identical patterns.
_PYPDF_MARKER_SEAM_RE = re.compile(
    r"([A-Za-z]{2,})"                                 # anchor word
    # TRIED AND REVERTED: widening this to a RUN of closing punctuation, optionally preceded
    # by a space, so it could cross deloitte's "…(negative compliance ).17". It does reach
    # that marker — and on the anand fixture it plants a SPURIOUS one, which consumes a global
    # number and shifts everything after it: markers 72/80 became 73/81 and marker 104 fell
    # off the end, costing a real definition. Measured both ways; the seams it newly finds are
    # mostly genuine, so the fault is not the shape alone and a wider seam cannot be made safe
    # by tightening the punctuation class (a leading-space rule separates neither case). A
    # marker in the wrong place is the exact damage this module exists to undo, so deloitte's
    # note 17 stays unlinked until there is evidence that distinguishes the two.
    r"([.,;:!?)]?[ \t]*['\"‘’“”]?)"   # punctuation closing it ("world.", "completely. ’")
    r"([ \t]*\n?[ \t]*)"                              # gap before the digit
    r"(\d{1,3})"
    r"([ \t]*\n?[ \t]*)"                              # gap after it
    r"([A-Za-z]{2,})")                                # the following word

# TRIED AND REJECTED: a fourth shape for a marker that ends its text block with no word after
# it, only a table number — "…prioritise systemic risk.120 ⏎ 5 Human-Centred…" (deloitte notes
# 120/130/133). Anchored on the preceding word alone it recovered one of the three orphans and
# cost more than it bought: a definition LOST and two NEW gaps (134, 136), because a marker
# planted in the wrong place shifts that page's local→global map and everything after it. One
# word is not enough evidence, and the exactly-one-match rule does not make it enough. These
# three notes render unlinked, which is the better debt.
_SENTENCE_END = re.compile(r"[.!?]")

# "(Report, 17 April 2025)" has the exact shape of a glued marker seam — word, punctuation,
# number, capitalised word — and it is a DATE. The number is a day, and planting [^17] there
# would put a marker inside another note's definition. Nothing else about the seam can tell
# the two apart, so the follower is checked by name.
_MONTH_FOLLOWER_RE = re.compile(
    r'^(January|February|March|April|May|June|July|August|September|October|November|December'
    r'|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)$', re.IGNORECASE)


def _marker_seams(pypdf_text):
    """Yield (anchor_word, number, index_after_number, following_word) for every superscript-
    shaped marker in a page's text layer.

    THREE accepted shapes, and the reason there are three is that the layer's spacing records
    where the superscript sat in the printed line, not what it means:
      - GLUED, the original rule — "…mitigate risk.9 This" (deloitte p9).
      - LINE-BROKEN — "…he adopts. 63\\nThis", "…literature.\\n66 As", "…itself.\\n68\\nIn". The
        newline IS the signature: running prose does not break a line to isolate a number.
      - SENTENCE-BOUNDARY — "…the Soviet Union. 88 While dialectical". Spaced on both sides, so
        it needs the strictest test: the punctuation must END A SENTENCE and the next word must
        be Capitalised. That is what separates it from the shape the original rule deliberately
        excluded — a digit merely spaced inside a clause ("rose by 9 percent"), where nothing
        ends and the follower is lowercase.

    The anchor word is yielded rather than the literal seam because the OCR and the text layer
    disagree constantly on the punctuation between them (quote glyph, spacing); the caller
    rebuilds a tolerant pattern from word + follower.
    """
    for m in _PYPDF_MARKER_SEAM_RE.finditer(pypdf_text):
        word, punct, before, num, after, follow = m.groups()
        if not punct.strip():
            continue                     # no clause/sentence close at all — this is just prose
        glued = before == ''
        broken = '\n' in (before + after)
        sentence = bool(_SENTENCE_END.search(punct)) and re.match(r'[A-Z][a-z]', follow)
        if not (glued or broken or sentence):
            continue
        if _MONTH_FOLLOWER_RE.match(follow):
            continue                     # a day of the month, not a superscript
        yield word, int(num), m.end(4), follow


def resurrect_dropped_markers_from_pypdf(ocr_md, pypdf_text, def_nums, page_label='',
                                         def_texts=None):
    """Re-inject in-text markers Mistral dropped ENTIRELY, using the PDF text layer as witness.

    deloitte p9: printed "…mitigate risk.9 This ensures…" OCR'd as "…mitigate risk. This
    ensures…" — no digit at all, so no licensing rule can ever resurrect it from the OCR side.
    But pypdf keeps the superscript. For each def number the page's own note area carries with
    NO marker in the OCR text: find pypdf's word-punct+N+word seam, then find that exact seam
    (digit-less) in the OCR markdown — insert [^N] there. Gated hard: the number must carry the
    superscript signature in pypdf, must be one of THIS page's def numbers, must not already
    appear as a marker, and the seam must match EXACTLY ONCE in the OCR page — a wrong link is
    worse than a missing one, so any ambiguity skips.

    TWO seam shapes, because a page can lose its whole apparatus. On the Anand article the OCR
    emitted pages 7 and 9 of the PDF with no markers AND no note block at all, and the only
    ones the glued shape could reclaim were the two where the layer happened not to break the
    line — which matters far more than 2 markers, because a page_bottom page's definitions are
    recovered through the local→global map built from its markers (assembly.py), so a page with
    no markers cannot receive its definitions either. Accepting the line-broken shape took those
    two pages from 5 markers to 19 and let 19 definitions follow.

    `def_texts` (optional {num: [text, …]}): the page's definition BODIES. Used to reject a
    candidate whose digit is the note's own printed number at the head of its definition —
    "…of Kerala.\n63 P Kesavadev, Odayil Ninnu" is the note block, not a marker in the body.
    Without it the line-broken shape can plant a marker inside the note area.

    Returns (updated_md, resurrected_count).
    """
    existing = set(int(n) for n in re.findall(r'\[\^?(\d{1,3})\]', ocr_md))
    # ...in EVERY shape the OCR writes a marker, because this runs before they are normalised.
    # Knowing only the bracket form, a page that carried "$^{26}$" read as having lost marker
    # 26, and a second one was planted on a look-alike seam two sentences earlier — "French
    # Sign Language, [^26]" for the layer's "British Sign Language,26" (99a9fa50): a marker in
    # the wrong sentence opening another sentence's note.
    existing |= set(int(n) for n in re.findall(r'\^\{?(\d{1,3})\}?', ocr_md))
    existing |= set(int(n) for n in re.findall(r'<sup>\s*(\d{1,3})\s*</sup>', ocr_md))
    existing |= set(int(run.translate(SUPERSCRIPT_MAP))
                    for run in re.findall(r'[\u2070\u00b9\u00b2\u00b3\u2074-\u2079]{1,3}', ocr_md))
    def_texts = def_texts or {}
    count = 0

    def _is_definition_head(num, at):
        """True when the text right after the digit IS that note's definition."""
        after = _comparable(pypdf_text[at:at + 40])
        for t in def_texts.get(num, ()):
            head = _comparable(t)[:30]
            if head and after.startswith(head):
                return True
        return False

    for word, num, after_num, follow in _marker_seams(pypdf_text):
        if num not in def_nums or num in existing:
            continue
        if _is_definition_head(num, after_num):
            continue
        # Anchor on the two WORDS and tolerate whatever punctuation sits between them: the OCR
        # and the text layer routinely render the same closing quote differently ("world.’70"
        # vs "world.'"), and an exact-seam match would simply never fire on those.
        # ...including the markdown EMPHASIS the OCR adds and the text layer cannot have:
        # "(*negative compliance*).\n\nHowever" against the layer's "(negative compliance ).17
        # However". Without the asterisks in the run the seam is found in the layer and then
        # never located in the OCR, which is silently indistinguishable from "the OCR reworded
        # it". Digits stay OUT of the class on purpose — see the month guard above.
        pattern = re.escape(word) + r"[.,;:!?)*_\s'\"‘’“”]{1,8}" + re.escape(follow)
        hits = list(re.finditer(pattern, ocr_md))
        if len(hits) != 1:
            continue                     # absent (OCR reworded) or ambiguous — skip, never guess
        # The marker belongs at the END of the punctuation run, not before it: "world.'[^70] Thus".
        at = hits[0].end() - len(follow)
        while at > hits[0].start() and ocr_md[at - 1].isspace():
            at -= 1
        ocr_md = ocr_md[:at] + f'[^{num}]' + ocr_md[at:]
        existing.add(num)
        count += 1
    if count:
        print(f"  pypdf marker resurrection: re-injected {count} dropped in-text marker(s){page_label}")
    return ocr_md, count


# A PDF whose DIGITS are mapped into the Unicode Private Use Area. Subset fonts from some
# typesetters (Advanced Typesetting's "AdvOT*", used across Cambridge journals) ship no usable
# ToUnicode CMap: the glyph shapes are digits but the file declares them as U+F6xx, and the
# /Differences array names them "/uniF646" — restating the PUA codepoint rather than the digit.
# Nothing in the PDF says these are numbers.
#
# Consequence, measured on cambridge-voluntariness (2026-09-19): Mistral OCR emitted only 8 of the
# article's 34 footnote markers, so 26 citations were never linked and the citation review produced
# 7 claims where the paste twin produced 29. The superscripts are plainly visible on the page.
_PUA_RANGE = (0xE000, 0xF8FF)


def derive_pua_digit_map(pdf_path):
    """{codepoint: digit} for a PDF whose digits live in the Private Use Area, else None.

    Derived, never hardcoded: collect every PUA codepoint the document uses and accept the mapping
    ONLY when there are exactly ten forming a consecutive run — which is what a ten-glyph digit
    subset looks like, and what almost nothing else does. Ascending codepoint order is ascending
    digit order (verified against this file's own DOI, which renders as U+F644 U+F643 '.' … for
    "10.1017/…", giving U+F643='0').

    Returning None on anything ambiguous is the point: a wrong digit map would invent footnote
    numbers, and a wrong marker is worse than a missing one.
    """
    try:
        reader = PdfReader(pdf_path)
    except Exception:
        return None

    seen = set()
    for text in layer_page_texts(pdf_path, reader):
        if text is None:
            continue
        text = text or ''
        for ch in text:
            if _PUA_RANGE[0] <= ord(ch) <= _PUA_RANGE[1]:
                seen.add(ord(ch))
                if len(seen) > 10:
                    return None          # more than a digit set — not ours to interpret
    if len(seen) != 10:
        return None

    codes = sorted(seen)
    if codes != list(range(codes[0], codes[0] + 10)):
        return None                       # not one contiguous subset — refuse to guess

    return {code: str(i) for i, code in enumerate(codes)}


def _pua_only(fragment, digit_map):
    """The digits of a fragment made up ENTIRELY of PUA digits (and space), else None.

    A marker arrives as its own text-show operation because it is set in a different font, so the
    pypdf visitor hands it over isolated — "topic," then " \uf646" then " we identified". That
    isolation IS the superscript signal; a PUA digit embedded in a longer fragment is ordinary
    body text (a year, a page number) and is left alone.
    """
    stripped = fragment.strip()
    if not stripped or len(stripped) > 3:
        return None
    digits = ''
    for ch in stripped:
        d = digit_map.get(ord(ch))
        if d is None:
            return None
        digits += d
    return digits or None


def extract_pua_marker_seams(pdf_path, digit_map, context_chars=60):
    """Per page, the footnote markers the PDF draws as PUA superscripts: {page: [(num, seam)]}.

    `seam` is the body text immediately BEFORE the marker, which is what locates it in the OCR
    markdown — the marker itself is exactly what the OCR lost, so it cannot be searched for.
    """
    try:
        reader = PdfReader(pdf_path)
    except Exception:
        return {}

    out = {}
    for i, page in enumerate(reader.pages):
        frags = []
        page.extract_text(visitor_text=lambda t, cm, tm, fd, fs: frags.append(t))

        buf = ''
        found = []
        for frag in frags:
            num = _pua_only(frag, digit_map)
            if num is not None and buf.strip():
                found.append((num, buf[-context_chars:]))
                continue
            buf += frag
        if found:
            out[i] = found
    return out


def filter_ascending_marker_chain(seams, max_number):
    """Keep only the PUA candidates that behave like a document's footnote markers.

    Raw extraction is deliberately permissive and therefore noisy: on cambridge-voluntariness it
    offered 200 candidates, because the endnote pages set their page numbers and years in the SAME
    PUA font, isolated in their own fragments ("406", "426", "783"). Two constraints, both facts
    about what a marker IS rather than guesses about what these glyphs mean:

      - it is numbered within the document's definition range (1..max_number); and
      - markers are CONTIGUOUS through the document — 1, 2, 3, … — which is what
        `footnote_strategy: sequential` means, and the same invariant
        _repair_sequential_ref_misreads relies on.

    Contiguity rather than mere ascent, because ascent alone is too weak to survive the noise: the
    title page offers "4" and "10" (volume and issue numbers in the same font) which an ascending
    filter accepts, and those then lock out the genuine 3..9 that follow on page 3. Requiring
    last+1 rejects both, and the real chain resumes intact.

    The cost is deliberate: a marker genuinely absent from the text layer stalls the chain and
    everything after it is skipped. That is the safe direction — under-recovering leaves citations
    unlinked and visible in the audit, while a mis-numbered marker silently attributes a claim to
    the wrong work.

    On the measured file this reduces 200 candidates to the true chain 1..34 and drops every
    endnote-page page number, because those come after marker 34 and cannot extend the chain.

    @param seams {page_index: [(number_str, seam_text)]}
    @return the same shape, filtered
    """
    out = {}
    last = 0
    for page in sorted(seams):
        kept = []
        for num, seam in seams[page]:
            try:
                value = int(num)
            except ValueError:
                continue
            if value != last + 1 or value > max_number:
                continue
            kept.append((num, seam))
            last = value
        if kept:
            out[page] = kept
    return out


def resurrect_pua_markers(ocr_md, seams, page_label=''):
    """Re-inject markers the OCR dropped because the PDF encodes its digits in the PUA.

    Same contract as resurrect_glued_markers_from_pypdf, and the same refusal to guess: the number
    must not already be present, and the seam must locate EXACTLY ONE place in the page's markdown.
    Anything absent (OCR reworded the sentence) or ambiguous is skipped.

    Matching is done on a folded copy — ligatures, case, whitespace and punctuation removed, since
    pypdf and Mistral disagree about all four ("identi" + "\ufb01" + "ed" vs "identified") — and the
    insertion point is mapped back through _char_index_map, so the markdown itself is untouched
    apart from the inserted marker.

    Returns (updated_md, count).
    """
    if not seams:
        return ocr_md, 0

    existing = set(re.findall(r'\[\^(\d{1,3})\]', ocr_md))
    count = 0

    for num, seam in seams:
        if num in existing:
            continue

        folded_seam = _comparable(seam)
        if len(folded_seam) < 12:
            continue                      # too little context to place safely

        folded_md = _comparable(ocr_md)
        hits = [m.start() for m in re.finditer(re.escape(folded_seam), folded_md)]
        if len(hits) != 1:
            continue                      # absent or ambiguous — never guess

        index_map = _char_index_map(folded_md, ocr_md)
        insert_at = index_map.get(hits[0] + len(folded_seam))
        if insert_at is None:
            continue

        # Attach the marker TIGHT to the text it belongs to. The fold drops whitespace, so mapping
        # back can land just past a space ("needs, [^4]where"), which reads as though the note
        # belongs to the following word. A superscript sits against the word before it.
        while insert_at > 0 and ocr_md[insert_at - 1].isspace():
            insert_at -= 1

        ocr_md = ocr_md[:insert_at] + f'[^{num}]' + ocr_md[insert_at:]
        existing.add(num)
        count += 1

    if count:
        print(f"  PUA marker resurrection: re-injected {count} dropped in-text marker(s){page_label}")
    return ocr_md, count


_URL_OPENER_RE = re.compile(r'https?://|www\.')


class SplitBornNote(str):
    """A note the boundary rule below cut out of the note before it. Still a plain string to
    every consumer; the type only lets one that CANNOT place the note (no marker for its number
    on the page) put the text back where the layer had it rather than drop it — 00120a28's
    printed note 9 exists nowhere in the OCR, and survived only as the tail of note 8."""
    __slots__ = ()


# "<token> N <note opening>": the token that closes one note, the next number, and the word (or
# opening quote — German „ and French « open a note with no capital after them) that opens the
# next. Group 1 is the closing token, group 2 the opening word when there is one.
# The follower may also be a short-form note, which opens lower-case: "…/business-20288077  14
# ibid.  15 Amazon: £7bn sales…" (d6c052da — the split stopped at "ibid." and notes 14-18
# shipped inside note 13).
_NOTE_BOUNDARY_TEMPLATE = (r'(\S+)\s{0}\s+(?=[\u201e\u00ab\u00bb]|["\'\u201c\u2018(]?([A-Z][A-Za-z]+)'
                           r'|https?://|www\.|ibid\b|op\.? ?cit)')
# …or the close of a parenthetical reference — "(ThIS, p.31) 6 “This chapter…", "Gane (2005) 3 In:"
# — which is how a note that is only a citation ends (0eb69a75 note 6).
_SENTENCE_CLOSE_TOKEN_RE = re.compile(r'[.!?]["\'\u201c\u201d\u2019)]?$|\d\)$')


def split_run_on_numbered_def(num, text, taken=None):
    """A pypdf 'def' that is really a RUN-ON of consecutively numbered items on one text
    block — the affiliation-footer shape (a280cf5b: "1 School of International Development…,
    UK 2 Programme Strategy…, 3 African Climate…, 4 Institute for…, 5 Watershed…"): only item
    1 starts a line, so extraction returns ONE def whose text swallows items 2..5. Split on
    the ascending ' N ' boundaries. Gated: at least TWO boundaries must chain consecutively
    (a def that merely mentions one number never splits) and every inner segment must be
    substantial. Trailing 'Correspondence:' contact chrome is trimmed from the last item.
    Returns [(num, text)] unchanged when the shape does not hold."""
    flat = re.sub(r'\s+', ' ', text).strip()

    # URL-ONLY notes run together: "http://…/mswv5_65.htm 2 http://…/mswv8_09.htm" is note 1
    # AND note 2 (tripleC 25cfb2ff — a page of bare-link footnotes extracts as one block, and
    # the def shipped as a single note whose text was two addresses with a "2" between them).
    # ONE boundary is enough here, unlike the prose run-on below: a note that IS a URL does
    # not mention a number, and the next consecutive number followed by another URL is the
    # same reading sanitize_layer_def_text already makes when it stops a URL at a bare number.
    if _URL_OPENER_RE.match(flat):
        url_segs = []
        cur, rest = num, flat
        while True:
            m = re.search(r'\s{0}\s+(?=https?://|www\.)'.format(cur + 1), rest)
            if not m:
                break
            url_segs.append((cur, rest[:m.start()].strip()))
            rest = rest[m.end():]
            cur += 1
        if url_segs:
            url_segs.append((cur, rest.strip()))
            return [(n, t) for n, t in url_segs if t]

    # A note that ENDS in a URL, then the next consecutive number, then a new note's opening
    # word: "See http://de.wikipedia.org/wiki/Werkunterricht 18 Translation from German. …"
    # is notes 17 AND 18 (tripleC 27e44104 — the layer prints the page's note block on one
    # line, and note 18 shipped inside note 17 while its marker stood unlinked). One boundary
    # is enough for the same reason as above: a URL is not followed by a bare number in
    # running prose. The one thing with this exact shape is a DATE ("…/page.html 18 March
    # 2013" in note 17), so a month name never opens the new note.
    url_tail_segs = []
    cur, rest = num, flat
    while True:
        m = re.search(r'(\S+)\s{0}\s+(?=(?:["\'\u201c\u2018(]?([A-Z][A-Za-z]+)|https?://|www\.|ibid\b|op\.? ?cit))'.format(cur + 1), rest)
        if not m or not _URL_OPENER_RE.match(m.group(1)) \
                or (m.group(2) and _MONTH_FOLLOWER_RE.match(m.group(2))):
            break
        url_tail_segs.append((cur, rest[:m.end(1)].strip()))
        rest = rest[m.end():]
        cur += 1
    if url_tail_segs:
        url_tail_segs.append((cur, rest.strip()))
        if all(len(t) >= 8 or _SHORT_FORM_DEF_RE.match(t) for _n, t in url_tail_segs):
            # The run may carry on past a note that does not end in a URL — hand what is left
            # to the weaker rules below, under the same conditions they always apply.
            if taken is not None:
                tail = split_run_on_numbered_def(cur, rest.strip(), taken=taken | {
                    n for n, _t in url_tail_segs})
                if len(tail) > 1:
                    return url_tail_segs[:-1] + tail
            return [(n, t) for n, t in url_tail_segs]

    # A note that ENDS ITS SENTENCE, then the next consecutive number, then a new note's
    # capitalised opening: "…the boy that he knew. 17 Gavin's image comes from http://…" is
    # notes 16 AND 17 (f8e87370 — note 17 shipped inside 16 and its marker stood raw in a
    # figure caption). Weaker evidence than a URL tail, so it is only read this way when the
    # caller says which numbers the page's block already holds and this one is MISSING from
    # it: a note that merely cites "…in 1848. 18 Brumaire" sits beside a real note 18.
    if taken is not None:
        sent_segs = []
        cur, rest = num, flat
        while cur + 1 not in taken:
            m = re.search(_NOTE_BOUNDARY_TEMPLATE.format(cur + 1), rest)
            if not m or (m.group(2) and _MONTH_FOLLOWER_RE.match(m.group(2))) \
                    or not (_SENTENCE_CLOSE_TOKEN_RE.search(m.group(1))
                            or _URL_OPENER_RE.match(m.group(1))):
                break
            sent_segs.append((cur, rest[:m.end(1)].strip()))
            rest = rest[m.end():]
            cur += 1
        if sent_segs:
            sent_segs.append((cur, rest.strip()))
            if all(len(t) >= 15 or _SHORT_FORM_DEF_RE.match(t) for _n, t in sent_segs):
                return [sent_segs[0]] + [(n, SplitBornNote(t)) for n, t in sent_segs[1:]]

    segs = []
    cur = num
    rest = flat
    while True:
        m = re.search(rf'\s{cur + 1}\s', rest)
        if not m:
            break
        segs.append((cur, rest[:m.start()].strip().rstrip(',;')))
        rest = rest[m.end():]
        cur += 1
    segs.append((cur, rest.strip()))
    if len(segs) < 3 or any(len(t) < 15 for _n, t in segs[:-1]):
        return [(num, text)]
    last_n, last_t = segs[-1]
    # The colon is what makes it contact chrome. Without it this cut a real note at the WORD
    # ("See Marcuse-Dunayevskaya Correspondence see RDC, Volume 12…" shipped as three words
    # once the reconciler began reading split notes — 9d0400c9).
    last_t = re.split(r'\bCorrespondence\s*:', last_t)[0].strip().rstrip(',;')
    segs[-1] = (last_n, last_t)
    return [(n, t) for n, t in segs if t]


# A short-form back-reference is SUPPOSED to repeat — that is what it is for. The chrome rule
# below rejects any text appearing under two or more numbers, which is right for a running
# footer ("2 PALGRAVE COMMUNICATIONS | 3:17092 | DOI…" on page 2 and "4 PALGRAVE…" on page 4)
# and catastrophic for "Ibid.": deloitte prints it 20-odd times, so EVERY ibid was silently
# dropped and its marker left with no definition at all. Kept short on purpose — a repeated
# paragraph is furniture whatever it opens with.
_SHORT_FORM_DEF_RE = re.compile(
    r'^(?:(ibid|id|idem|op\.?\s*cit|loc\.?\s*cit|ebd|a\.?\s*a\.?\s*o)\b[.,]?\s*\S{0,40}'
    # The other note an author repeats word for word: whose translation, whose emphasis.
    r'|(?:translated by the author|(?:my|our|own|author.s) translation|translation mine'
    r'|emphasis (?:added|mine|in (?:the )?original)|(?:my|our) emphasis)\.?)$',
    re.IGNORECASE)


_REALIGN_MAX_SHIFT = 3
_REALIGN_MIN_CHARS = 15
_REALIGN_SIMILARITY = 0.85
_MD_DEF_LINE_RE = re.compile(r'^\[\^(\d+)\]:[ \t]*(.*)$', re.MULTILINE)


def _same_note_text(a, b):
    """Do two renderings open as the same note? Compared on the folded opening only — tails
    differ legitimately (the layer glues the next page on, the OCR drops a continuation)."""
    fa = re.sub(r'[^a-z0-9]+', '', html.unescape(a or '').lower())[:120]
    fb = re.sub(r'[^a-z0-9]+', '', html.unescape(b or '').lower())[:120]
    n = min(len(fa), len(fb))
    if n < _REALIGN_MIN_CHARS:
        return False
    if fa[:min(n, 40)] == fb[:min(n, 40)]:
        return True
    return difflib.SequenceMatcher(None, fa[:n], fb[:n]).ratio() >= _REALIGN_SIMILARITY


def realign_def_numbers_to_layer(markdown, layer_defs_by_page):
    """Give a definition back the number the PDF prints it under.

    The body's markers are the printed superscripts and are right; the OCR numbers the note block
    by counting, and an UNNUMBERED note in the block (a starred table note) pushes every later
    number up by one. 0c64b464: the page prints "*See italicized…" then "6 The following
    interpretation…"; the OCR emitted them as 6 and 7, so marker 6 opened the table note, the
    real note 6 had no marker, and printed note 7 was never recovered because its number looked
    taken. Counts saw nothing wrong.

    Only for documents whose printed numbers ARE the markdown numbers (the caller excludes
    renumbered page-bottom layouts). A definition moves only when the layer prints its text under
    exactly one nearby number and not under its own; the note it displaces — which by
    construction the layer prints under no number at all — takes a fresh number past the end
    rather than keep one the print never gave it. Any ambiguity leaves the document untouched.

    Returns (markdown, [(old, new)]).
    """
    layer = {}
    for _page, page_defs in sorted((layer_defs_by_page or {}).items()):
        for n, t in page_defs:
            if n in layer and not _same_note_text(layer[n], t):
                return markdown, []              # numbering restarts — two number spaces
            layer.setdefault(n, t)
    md_defs = [(int(m.group(1)), m.group(2)) for m in _MD_DEF_LINE_RE.finditer(markdown or '')]
    if not layer or not md_defs:
        return markdown, []

    # Decided per definition LINE, not per number: the drift this repairs is exactly what puts
    # two definitions under one number ("[^18]: Galison…" beside the real "[^18]: Latour…").
    targets = {}                                 # occurrence index -> layer number
    for k, (num, text) in enumerate(md_defs):
        if num in layer and _same_note_text(text, layer[num]):
            targets[k] = num
            continue
        near = [j for j in layer
                if j != num and abs(j - num) <= _REALIGN_MAX_SHIFT and _same_note_text(text, layer[j])]
        if len(near) > 1:
            return markdown, []
        if near:
            targets[k] = near[0]
    moves = {k: j for k, j in targets.items() if md_defs[k][0] != j}
    if not moves or len(set(targets.values())) != len(targets):
        return markdown, []
    every = [int(n) for n in re.findall(r'\[\^(\d+)\]', markdown)] + list(layer)
    fresh = max(every) + 1
    claimed = set(targets.values())
    for k, (num, _text) in enumerate(md_defs):
        if k not in targets and num in claimed:
            moves[k] = fresh
            fresh += 1

    counter = iter(range(len(md_defs)))

    def _renumber(m):
        k = next(counter)
        if k not in moves:
            return m.group(0)
        return '[^{}]: {}'.format(moves[k], m.group(2))
    out = _MD_DEF_LINE_RE.sub(_renumber, markdown)
    return out, sorted((md_defs[k][0], j) for k, j in moves.items())


_FOLIO_HEAD_CHARS = 20
_FOLIO_HEAD_MIN = 12
_FOLIO_MIN_PAGES = 3


def _folio_head(text):
    return re.sub(r'[^a-z0-9]+', '', (text or '').lower())[:_FOLIO_HEAD_CHARS]


def _folio_chrome_heads(pypdf_defs_by_page):
    """Openings that are a page FOLIO glued to the running head, not a note.

    The layer prints "2 Geoff M. Bocher & Emily McAvan" at the top of page 2 and "4 Geoff M. Bocher
    & Emily McAvan" on page 4; read as definitions they swallow the page that follows, so no two
    carry the same TEXT and the whole-text chrome test never fires (c45b67a0 shipped eleven pages
    of body text as footnotes 2-22). The signature is the number itself: it climbs in step with
    the page, on several pages, under one opening. Notes that merely open alike ("See also …",
    a shared URL stem) do not track the page number."""
    seen = {}                                   # head -> {page_idx: number}
    for page_idx, page_defs in pypdf_defs_by_page.items():
        for n, t in page_defs:
            head = _folio_head(t)
            if len(head) >= _FOLIO_HEAD_MIN:
                seen.setdefault(head, {}).setdefault(page_idx, n)
    heads = set()
    for head, by_page in seen.items():
        if len(by_page) < _FOLIO_MIN_PAGES:
            continue
        if len({n - page_idx for page_idx, n in by_page.items()}) == 1:
            heads.add(head)
    return heads


def recover_missing_defs(ocr_defs_set, pypdf_defs_by_page, max_ref_number,
                          page_offsets=None, targeted_pages=None,
                          allow_overwrite=False, only_numbers=None):
    """Return list of (number, text) for footnotes missing from OCR.

    Args:
        ocr_defs_set: set of footnote numbers already present as definitions
        pypdf_defs_by_page: output from extract_pypdf_footnote_defs()
        max_ref_number: highest footnote ref number in the document
        page_offsets: optional dict[page_idx, int] of offsets to add to each
            pypdf-extracted fn_num before matching. Used for multi-paper PDFs
            where the assembled doc has shifted IDs but pypdf returns originals.
        targeted_pages: optional set of page indices to restrict scanning to.
            When provided, only those pages are considered.
        allow_overwrite: when True, defs are emitted even if their number is
            already in ocr_defs_set (used for mojibake recovery where the
            existing OCR def is corrupt).
    """
    # Running-footer CHROME rejection: the SAME text pattern-matched under two or more
    # DIFFERENT numbers is a page-number + running-footer line ("2 PALGRAVE COMMUNICATIONS |
    # 3:17092 | DOI…" on page 2, "4 PALGRAVE…" on page 4 — a280cf5b linked two authors to
    # journal chrome). Genuine defs never share identical text.
    # Counted by PAGE: a running footer repeats across pages, while two consecutive notes on
    # ONE page citing the same address ("5 http://money.cnn.com/data/us_markets/ 6 http://
    # money.cnn.com/data/us_markets/", 25cfb2ff) are two notes, and reading them as chrome
    # deleted both.
    text_pages = {}
    for page_idx, page_defs in pypdf_defs_by_page.items():
        for _n, t in page_defs:
            key = re.sub(r'\s+', ' ', t).strip().lower()
            text_pages.setdefault(key, set()).add(page_idx)
    chrome = {k for k, pages in text_pages.items()
              if len(pages) >= 2 and not _SHORT_FORM_DEF_RE.match(k)}

    folio_heads = _folio_chrome_heads(pypdf_defs_by_page)

    recovered = []
    seen = set()
    page_offsets = page_offsets or {}
    for page_idx in sorted(pypdf_defs_by_page.keys()):
        if targeted_pages is not None and page_idx not in targeted_pages:
            continue
        offset = page_offsets.get(page_idx, 0)
        for fn_num, fn_text in pypdf_defs_by_page[page_idx]:
            if re.sub(r'\s+', ' ', fn_text).strip().lower() in chrome:
                continue
            if _folio_head(fn_text) in folio_heads:
                continue
            for split_num, split_text in split_run_on_numbered_def(fn_num, fn_text):
                shifted_num = split_num + offset
                if only_numbers is not None and shifted_num not in only_numbers:
                    continue
                # A definition opens with prose (letter or quote) — a candidate opening with
                # punctuation/digits is a BIBLIOGRAPHY fragment the extractor misread
                # (cece961b: "(4), 1 – 6 . Masalu, D.C., 2000…" became phantom "def 1").
                # Genuine orphan defs (no ref yet) stay recoverable as visible content.
                # …except a figure leading straight into a lower-case word, which is a note
                # about a quantity ("1 rand = 80 centimes d'euro.", 1f74c7ff note 31).
                if not re.match(r'''^(?:["'‘“„«»\[(]{0,2}\s?[A-Za-z\u00c0-\u00ff]|\d{1,3}\s[a-z]{3,})''',
                                split_text.strip()):
                    continue
                if shifted_num in ocr_defs_set and not allow_overwrite:
                    continue
                if shifted_num < 1 or shifted_num > max_ref_number:
                    continue
                if shifted_num in seen:
                    continue
                seen.add(shifted_num)
                # The text layer's glyph-by-glyph spacing ships as-is here — there is no OCR
                # token stream to map onto — and a reader works around "In stitute o f In
                # ternal Au ditors". A URL does not: "…/risk -services/management/risk -
                # management-to olkit/…" is a dead link, and a recovered note is usually a
                # note whose URL is the only thing citation resolution can act on.
                recovered.append((shifted_num, sanitize_layer_def_text(split_text)))
    return recovered


# Markdown emphasis the OCR adds around titles. The PDF text layer never
# contains it, so it is held aside while aligning and left in place afterwards.
# Asterisk ONLY. Underscore is NOT treated as emphasis here: held aside, it is
# stripped from the alignment stream and so deleted from any substituted token —
# which silently destroys URLs, the one place underscores carry meaning
# ("…/Parliamentary_Business/…/Education_and_Employment/…" came back as
# "…/ParliamentaryBusiness/…/EducationandEmployment/…", a dead link). The
# converter's own emphasis is asterisk-based, so nothing is lost by excluding it.
_MARKUP_CHARS = frozenset('*')

# Below this character-level agreement the pypdf def is a DIFFERENT note (or
# extractor noise), and substituting from it would corrupt a good definition.
_REPAIR_MIN_SIMILARITY = 0.85

# ...but when the page's whole definition BLOCK has been aligned against the text layer's own
# block, identity is already settled and the floor is only in the way. Still a floor, because
# the alignment can be wrong and nothing should rewrite a definition out of all recognition.
_REPAIR_CONFIRMED_MIN_SIMILARITY = 0.40

_DASHES = '-‐‑‒–—'

# Punctuation that is STRUCTURE, not typography. In a citation ';' separates WORKS and ','
# separates fields inside one work, so a flip between them changes HOW MANY THINGS are cited —
# and the text layer, whose glyphs are exact, is the better witness for which one is printed.
# deloitte note 4 is printed "Department of Employment and Workplace Relations (Cth), Statement
# of Work – …" and shipped with a semicolon: the extractor duly read two works, minting a
# title-less "work 1" that ran the whole ladder for something that does not exist and holding
# the real work's claim against half a citation. The two renderings agreed 0.9945 and the
# repair still declined, because the only token that differed did so in punctuation.
_STRUCTURAL_PUNCT = ',;'


def _strip_tokens(text):
    """Whitespace-free character stream plus a map back to the original tokens.

    Returns (chars, tokens) where each token is
    (orig_start, orig_end, strip_start, strip_end): a maximal run of non-space
    characters in `text`, and the span it occupies in `chars`. Markup characters
    are excluded from `chars` (the text layer has none) but stay inside the
    token's original span so emphasis survives untouched.
    """
    chars = []
    tokens = []
    orig_start = None
    strip_start = None
    for idx, ch in enumerate(text):
        if ch.isspace():
            if orig_start is not None:
                tokens.append((orig_start, idx, strip_start, len(chars)))
                orig_start = None
            continue
        if orig_start is None:
            orig_start = idx
            strip_start = len(chars)
        if ch not in _MARKUP_CHARS:
            chars.append(ch)
    if orig_start is not None:
        tokens.append((orig_start, len(text), strip_start, len(chars)))
    return ''.join(chars), tokens


def _comparable(s, keep=''):
    """Fold a token to what a SUBSTANTIVE difference would show up in.

    Drops case, whitespace and punctuation, so a repair is never triggered by
    the text layer's own artifacts:
      - quote glyph direction — pypdf reads German „…“ as „…”, and OCR is the
        better witness for directional quotes;
      - line-break hyphenation — justified PDF text carries the hyphen from the
        wrap ("anderer-seits", "Blu-men") which the OCR correctly joined up.
    A hyphen BETWEEN DIGITS is kept, because there it is meaningful: a pinpoint
    range ("7-9") that OCR flattened to "79" is a real error worth fixing.

    Accents are folded to ASCII rather than dropped, so that the SAME letter
    written two ways compares equal: pypdf and OCR disagree on Unicode
    composition ("Pedro-Carañana" precomposed U+00F1 vs decomposed n + U+0303),
    which is not a spelling difference. Dropping the accent glyph instead left
    "caranana" against "carana" and substituted one encoding for the other —
    invisible in the text, but it broke a citation anchor (fixture a7fc96d5,
    citations_linked 86 -> 85).

    `keep` exempts punctuation the caller holds to be STRUCTURAL rather than
    typographic (see _STRUCTURAL_PUNCT). Default empty: the seam and witness
    callers are asking "is this the same run of words?", where punctuation is
    noise; only the substitution decision cares which separator is printed.
    """
    import unicodedata
    # Dashes are folded to ASCII '-' FIRST: the ascii('ignore') step below drops
    # an en dash entirely, which would erase the very hyphen the digit rule then
    # looks for ("7–9" reduced to "79" and compared equal to the OCR's "79").
    folded = s
    for dash in _DASHES[1:]:
        folded = folded.replace(dash, '-')
    folded = unicodedata.normalize('NFKD', folded).encode('ascii', 'ignore').decode('ascii').lower()
    folded = re.sub(r'(?<![0-9])-|-(?![0-9])', '', folded)
    # '-' is escaped rather than trailing: appending `keep` after it would turn "9-," into a
    # reversed character RANGE and raise, rather than keeping a literal hyphen.
    return re.sub('[^a-z0-9\\-%s]+' % re.escape(keep), '', folded)


def _plausible_substitution(candidate, token_len):
    """A word-level OCR error is roughly length-preserving ("Gentelink" ->
    "Centrelink", "Gumknow" -> "Gummow", "TUV/W" -> "1UNSW").

    The check exists for the LAST token of a definition: the alignment pins the
    end of the OCR stream to the end of the pypdf stream, so any trailing text
    the extractor glued on gets absorbed into that final token —
    "2003a" became "2003a)(c)ViennaUniversityofTechnology2003." (fixture
    7fa30289). A candidate wildly longer than what it replaces is swallowing its
    neighbours, not correcting a word.

    The tolerance SCALES, and deliberately has a tight floor: a flat allowance of
    4 characters is nothing next to a long title but is most of a pinpoint, which
    let "510-13." become "510-13.7268" — digits from the page furniture appended
    to a citation, i.e. an invented page range. Short tokens get the least slack
    because that is where a few stray characters change the meaning.
    """
    return abs(len(candidate) - token_len) <= max(2, token_len // 3)


def _char_index_map(a, b):
    """Map every index of `a` (including len(a)) onto an index of `b`.

    Equal runs map one-to-one; inside a replaced run the position is scaled, so
    a token's span lands in the right neighbourhood even where the two streams
    disagree on length ("TUV/W" vs "1UNSW").
    """
    import difflib
    mapping = {}
    for tag, i1, i2, j1, j2 in difflib.SequenceMatcher(None, a, b, autojunk=False).get_opcodes():
        span_a = i2 - i1
        span_b = j2 - j1
        for k in range(span_a):
            if tag == 'equal':
                mapping[i1 + k] = j1 + k
            else:
                scaled = int(round(k * span_b / span_a)) if span_a else 0
                mapping[i1 + k] = j1 + min(span_b, scaled)
    mapping[len(a)] = len(b)
    return mapping


# Below this ratio of lengths the two renderings are the same extent and there is no
# dropped continuation line to look for.
_TAIL_SLACK = 1.15

# A continuation line the OCR dropped is only restored when it is a URL and NOTHING else.
# That is the narrowest carve-out available: a URL is ASCII, carries no directional quotes,
# has no line-break hyphenation to import and no Unicode composition to get wrong — the
# four artifact classes that killed the earlier "rebuild the whole def from pypdf" version.
_URL_TAIL_RE = re.compile(r'^[\s.,;:)\]]*(https?://\S.*)$', re.S)
# A bare alphabetic word in the tail means it is prose, not a wrapped URL: pypdf splits a
# URL into fragments that keep their punctuation ("g-integrity-targeted-co", "mpliance-",
# "framework/announcements/secretarys"), whereas glued page chrome reads as words
# ("Independent Review of Targeted Compliance Framework").
_WORDLIKE_RE = re.compile(r'^[A-Za-z]{2,}$')


def _url_only_tail(tail_text):
    """The URL a dropped continuation line carried, or None if the tail is anything else."""
    match = _URL_TAIL_RE.match(tail_text)
    if not match:
        return None
    body = match.group(1)
    if '|' in body:
        return None
    for piece in body.split():
        if _WORDLIKE_RE.match(piece.strip('.,;:()[]')):
            return None
    url = re.sub(r'\s+', '', body).rstrip('.,;:')
    if not 12 <= len(url) <= 300:
        return None
    return url


def _prefix_cut(ocr_chars, pdf_chars):
    """Where the OCR def's coverage of the pypdf stream ENDS, or None if it can't be placed.

    Refuses unless the OCR stream is matched right to its own end — otherwise the two
    renderings disagree somewhere other than a dropped tail, and truncating the pypdf side
    would be inventing agreement.
    """
    import difflib
    blocks = [b for b in difflib.SequenceMatcher(
        None, ocr_chars.lower(), pdf_chars.lower(), autojunk=False
    ).get_matching_blocks() if b.size]
    if not blocks:
        return None
    last = blocks[-1]
    if last.a + last.size < len(ocr_chars) - 2:
        return None
    return last.b + last.size


def _orig_index_for_strip(tokens, text_len, strip_idx):
    """Map an index in a _strip_tokens stream back to an index in the original text."""
    last_end = 0
    for orig_start, orig_end, span_start, span_end in tokens:
        if strip_idx < span_start:
            return last_end
        if strip_idx <= span_end:
            return orig_start + (strip_idx - span_start)
        last_end = orig_end
    return text_len


def _respace_from_pypdf(ocr_text, pdf_text, min_similarity=_REPAIR_MIN_SIMILARITY,
                        identity_confirmed=False):
    """Substitute the words the OCR got wrong, using the PDF's own text layer.

    The two witnesses fail in opposite directions, which is what makes this
    possible. The embedded text layer is not recognised, so its LETTERS are
    exact — but PDF text is positioned glyph by glyph, so its spacing is junk
    ("John Braithw aite", "Commo nwealth", "Algo rith mic"). OCR reads the page
    as an image, so it gets word boundaries right and invents letters
    ("Breithwaite", "Gentelink", "Rigorthmic", "Respondility").

    So the comparison runs on the whitespace-STRIPPED streams (pypdf's spacing
    never enters), and the output is built from the OCR's OWN tokens with only
    the ones that disagree substituted. Rebuilding the whole definition from the
    text layer instead — an earlier version of this — imported every pypdf
    artifact along with the fix: line-break hyphens inside words
    ("anderer-seits"), flipped quote glyphs, and trailing page chrome glued on
    by the extractor (")(c)ViennaUniversityofTechnology2003"). Iterating the
    OCR's tokens makes all three impossible: nothing outside a substituted token
    can change, and no token can be appended.

    Returns (repaired_text, ratio), or (None, ratio) when no repair applies.
    """
    import difflib
    ocr_chars, tokens = _strip_tokens(ocr_text)
    pdf_chars, pdf_tokens = _strip_tokens(pdf_text)
    if not ocr_chars or not pdf_chars:
        return None, 0.0

    # A definition whose continuation LINE the OCR dropped is shorter than the note it is,
    # and the whole-string ratio then reads as "different note" and refuses the repair.
    # Measured on deloitte note 1, whose second printed line is the aph.gov.au URL: against
    # the full text layer the ratio is 0.65 (refused, "Failing Thaw" ships); against the
    # layer truncated to the OCR's own extent it is 0.977 and "Those" is restored.
    # The truncation is allowed ONLY when what it cuts off is a URL, so the length gate
    # keeps working as the guard against a wrongly PAIRED note everywhere else.
    restored_url = None
    if len(pdf_chars) > len(ocr_chars) * _TAIL_SLACK:
        cut = _prefix_cut(ocr_chars, pdf_chars)
        if cut is not None and cut < len(pdf_chars):
            tail_at = _orig_index_for_strip(pdf_tokens, len(pdf_text), cut)
            candidate_url = _url_only_tail(pdf_text[tail_at:])
            if candidate_url and candidate_url not in re.sub(r'\s+', '', ocr_text):
                restored_url = candidate_url
                pdf_chars = pdf_chars[:cut]
            elif identity_confirmed:
                # Not a URL, so nothing is restored — but the tail still has to go before
                # the comparison. The extractor glues up to 700 characters of the FOLLOWING
                # PAGE onto a page's last note, and that surplus drags the ratio down and
                # skews the scaled index map: deloitte's note 6 is 229 characters against a
                # 678-character layer copy whose tail is "1.3 Analysis and Findings Over the
                # past two years…", scoring 0.52 and repairing nothing, while the note
                # itself matches almost exactly. Only for a CONFIRMED pair, because here the
                # length gate is no longer doing identity work — the alignment already did.
                pdf_chars = pdf_chars[:cut]

    if ocr_chars == pdf_chars and restored_url is None:
        return None, 1.0

    ratio = difflib.SequenceMatcher(
        None, ocr_chars.lower(), pdf_chars.lower(), autojunk=False
    ).ratio()
    if ratio < min_similarity:
        return None, ratio

    mapping = _char_index_map(ocr_chars, pdf_chars)

    out = []
    cursor = 0
    changed = False
    for orig_start, orig_end, strip_start, strip_end in tokens:
        token = ocr_text[orig_start:orig_end]
        j1 = mapping.get(strip_start)
        j2 = mapping.get(strip_end)
        if j1 is None or j2 is None or j2 < j1:
            continue
        candidate = pdf_chars[j1:j2]
        if not candidate or (_comparable(candidate, _STRUCTURAL_PUNCT)
                             == _comparable(token, _STRUCTURAL_PUNCT)):
            continue
        if not _plausible_substitution(candidate, strip_end - strip_start):
            continue

        # Keep the token's emphasis, replace only its body.
        prefix = token[:len(token) - len(token.lstrip(''.join(_MARKUP_CHARS)))]
        suffix = token[len(token.rstrip(''.join(_MARKUP_CHARS))):]
        # NFC so a repair never injects decomposed combining marks.
        import unicodedata
        out.append(ocr_text[cursor:orig_start])
        out.append(prefix + unicodedata.normalize('NFC', candidate) + suffix)
        cursor = orig_end
        changed = True

    if not changed and restored_url is None:
        return None, ratio
    out.append(ocr_text[cursor:])
    repaired = re.sub(r'[ \t]+', ' ', ''.join(out)).strip()
    if restored_url:
        repaired = (repaired + ' ' + restored_url).strip()
    return (repaired or None), ratio


def repair_def_text_from_pypdf(combined, pypdf_defs_by_page, page_offsets=None,
                               min_similarity=_REPAIR_MIN_SIMILARITY,
                               confirmed_numbers=None):
    """Repair footnote-definition TEXT that OCR garbled, against the PDF's own
    embedded text layer.

    The existing pypdf passes treat the text layer as a witness for which notes
    and MARKERS exist; this one uses it for what a note SAYS. A note whose text
    OCR mangled is otherwise kept verbatim and reads as the author's own words:
    deloitte2025independent shipped "Gentelink's Automated Debt Raising" for
    Centrelink's, "Minelle Hildebrandt"/"Rigorthmic Regulation" for Mireille
    Hildebrandt's 'Algorithmic Regulation', "No TUV/W Law Journal" for
    (2018) No 1 UNSW Law Journal — 55 of 136 notes damaged, every one of them
    clean in the PDF's own text layer, and citation resolution cannot match any
    of them.

    Only definitions whose two renderings clearly describe the SAME note are
    touched (see _respace_from_pypdf), and only the first line of a definition
    is considered.

    Returns (combined, repairs) where each repair records number/ratio/
    before/after for telemetry.
    """
    if not pypdf_defs_by_page:
        return combined, []

    page_offsets = page_offsets or {}
    by_num = {}
    for page_idx in sorted(pypdf_defs_by_page.keys()):
        offset = page_offsets.get(page_idx, 0)
        for fn_num, fn_text in pypdf_defs_by_page[page_idx]:
            for split_num, split_text in split_run_on_numbered_def(fn_num, fn_text):
                by_num.setdefault(split_num + offset, split_text)
    if not by_num:
        return combined, []

    repairs = []

    def _repair_line(match):
        num = int(match.group(1))
        ocr_text = match.group(2)
        pdf_text = by_num.get(num)
        if not pdf_text:
            return match.group(0)
        # The similarity floor is there to answer "is this the same note?" — which is exactly
        # what the block reconciliation has already settled for a CONFIRMED number, by aligning
        # the whole page against the text layer. Keeping the floor there would refuse the only
        # notes still worth repairing: a note garbled past recognition ("Michael Avasarheya and
        # Miklos A. Alas, 'The Naw Economy'") scores 0.42 against the note it plainly is.
        confirmed = bool(confirmed_numbers and num in confirmed_numbers)
        floor = _REPAIR_CONFIRMED_MIN_SIMILARITY if confirmed else min_similarity
        repaired, ratio = _respace_from_pypdf(ocr_text, pdf_text, floor,
                                              identity_confirmed=confirmed)
        if repaired is None or repaired == ocr_text.strip():
            return match.group(0)
        repairs.append({
            'number': num,
            'ratio': round(ratio, 3),
            'before': ocr_text.strip(),
            'after': repaired,
        })
        return '[^' + str(num) + ']: ' + repaired

    combined = re.sub(r'^\[\^(\d+)\]:[ \t]*(.+)$', _repair_line, combined,
                      flags=re.MULTILINE)
    return combined, repairs


def _norm_chunk(t):
    return re.sub(r'[^a-z0-9]+', ' ', (t or '').lower()).strip()


def scan_page_degeneration(response_dict, pdf_path=None):
    """Detect pages where the OCR model DEGENERATED — looped instead of transcribing.

    This is the most dangerous OCR failure mode we have, because it does not lose text visibly: it
    substitutes fluent, plausible FILLER. stem_bibliography_example's reference pages 35/36/38 came
    back at 727/1321/1176 chars against ~5.5 KB neighbours, carrying a repeated conference caption
    and the heading '# 4.2.2.2.2.2.2.2.2…'. References 62-103 and 124-155 were never transcribed,
    and nothing downstream could tell — the book simply read as though the author had written the
    filler. A dropped page is a visible hole; this is invented content sitting in a library.

    The measure is the DUPLICATION RATIO — what fraction of the page's prose sits in sentences that
    occur more than once — combined with the page COLLAPSING against its neighbours. Both are
    needed, and a repetition COUNT is not enough: a healthy page legitimately repeats a sentence
    three times (table captions, legal boilerplate, 'See Table 4.'), and counting occurrences
    flagged 47 pages of which 43 were fine. The ratio separates them cleanly — measured over this
    corpus, degenerate pages score 0.50-0.75 AND come in at a third of the median page, while the
    healthy repeaters score 0.05-0.42 at or ABOVE median length:

        stem_bibliography_example  p35  727 chars  ratio 0.50   <- degenerate
                                   p36 1321 chars  ratio 0.75   <- degenerate (+ runaway heading)
                                   p38 1176 chars  ratio 0.53   <- degenerate
                                   p34 5541 chars  ratio 0.20      healthy
        deloitte2025independent    p219 5496 chars ratio 0.42      healthy

    Repetition alone still cannot separate a degenerate page from a legitimately short, repetitive
    one — a figure page whose two captions share a boilerplate sentence is statistically identical
    (93d34a74 p359: 626 chars, ratio 0.50, and entirely genuine). The PDF's OWN TEXT LAYER settles
    it, and it is ground truth rather than a heuristic: on that page pypdf sees 588 chars against
    the OCR's 626 — the page really is that short — whereas a degenerate reference page hides
    thousands of characters pypdf can still read. So when the PDF is present, repetition is only
    believed if the text layer shows material MISSING text; that combination has zero false
    positives across every PDF-bearing book in this corpus.

    A runaway numeric heading ('# 4.2.2.2.2.2.2.2.2') triggers on its own — a pure decoder loop,
    never real structure, and cheap to recognise without the PDF.

    Without a PDF (the fixture replay) the verdict degrades to 'suspected' on repetition + collapse
    alone, and a caption-heavy figure page can land there. Production always has the PDF.

    Detection only — this neither repairs the page nor rejects the import. It exists so a
    degenerate run is VISIBLE instead of scoring clean.

    Returns a list of per-page dicts; [] when the response looks healthy.
    """
    pages = response_dict.get('pages') or []
    if not pages:
        return []
    non_empty = sorted(len(p.get('markdown') or '') for p in pages
                       if len(p.get('markdown') or '') > 200)
    if not non_empty:
        return []
    median = non_empty[len(non_empty) // 2]

    layer = {}
    if pdf_path:
        try:
            layer = extract_pypdf_page_texts(pdf_path)
        except Exception:
            layer = {}

    findings = []
    for page in pages:
        md = page.get('markdown') or ''
        if len(md) < 120:
            continue                       # a near-empty page is its own (visible) problem
        sents = [_norm_chunk(s) for s in re.split(r'(?<=[.!?])\s+', re.sub(r'\s+', ' ', md))]
        sents = [s for s in sents if len(s) > 40]
        counts = Counter(sents)
        total = sum(len(s) for s in sents)
        dup = sum(len(s) * n for s, n in counts.items() if n > 1)
        ratio = (dup / total) if total else 0.0
        collapsed = len(md) < median * 0.6
        # HEADING-scoped: a bare '.N.N.N…' run elsewhere on the page is ordinary content — a
        # mathematical integer partition ('5.4.1.3.2.3.1.1.2.2.1.2.1.1.1.1.1.1.1' in a power-law
        # paper) and a mangled-URL artifact both matched an unscoped pattern on prod.
        runaway = bool(re.search(r'(?m)^#{1,6}[^\n]*(?:\.\d){8,}', md))

        idx = page.get('index')
        layer_chars = len(layer.get(idx) or '') if layer else 0
        shortfall = bool(layer_chars) and layer_chars > len(md) * 1.5

        repeats = max(counts.values()) if counts else 0
        reasons = []
        verdict = None
        if runaway:
            verdict = 'confirmed'
            reasons.append('runaway numeric heading — a decoder loop, not real structure')
        # `repeats >= 3` is the decisive addition. Ratio + collapse alone still confused a figure
        # PLATE — two figures whose captions share a Source/Note boilerplate sentence — with a
        # loop: measured on prod, every true positive repeats one sentence 5x while every false
        # positive tops out at 2 (unctad2019digital p83, 93d34a74 p359, travis-ficarra-mfa p36/37).
        if ratio >= 0.45 and collapsed and repeats >= 3:
            detail = (f'{round(ratio * 100)}% of the page is repeated text, one sentence '
                      f'{repeats}x, at {len(md)} chars against a {median}-char median page')
            if shortfall:
                verdict = 'confirmed'
                reasons.append(detail + f" — and the PDF's own text layer holds {layer_chars} "
                                        f'chars here, so the text is missing, not absent')
            elif repeats >= 5:
                # 5 identical sentences is not a document. No corroboration needed.
                verdict = 'confirmed'
                reasons.append(detail)
            elif not layer_chars:
                verdict = verdict or 'suspected'
                reasons.append(detail + ' (no PDF text layer available to corroborate)')
            # layer present and NOT short ⇒ the page really is this short. Not degenerate.
        if not reasons:
            continue
        findings.append({
            'page': idx,
            'verdict': verdict,
            'ocr_chars': len(md),
            'duplication_ratio': round(ratio, 2),
            'max_sentence_repeats': repeats,
            'text_layer_chars': layer_chars or None,
            'median_page_chars': median,
            'reasons': reasons,
        })
    return findings


def scan_footnote_mojibake(response_dict, footnote_meta, pdf_path,
                            threshold=0.85):
    """Detect mojibake on footnote-definition pages and try pypdf fallback.

    Looks at every page in page_summary that has defs. Slices the def text
    region (from the first def marker to end of page or next non-def block)
    and computes printable_ratio. Below `threshold` → attempt pypdf for that
    page; accept its def text only if its printable_ratio also clears
    `threshold`. Recovered defs are appended to the page markdown as
    `[^N]: text` lines so the assembler picks them up.

    Returns a list of warning dicts.
    """
    warnings = []
    if not footnote_meta or not pdf_path:
        return warnings

    page_summary = footnote_meta.get("page_summary", [])
    pages = response_dict.get("pages", [])
    if not page_summary or not pages:
        return warnings

    pypdf_defs_cache = None  # Lazily computed only if a mojibake page is found

    for entry in page_summary:
        defs = entry.get("defs", [])
        if not defs:
            continue
        idx = entry["index"]
        if idx >= len(pages):
            continue
        md = pages[idx].get("markdown", "") or ""

        # Slice the def section: first def marker → end of page
        def_match = re.search(
            r'^(?:\[\^?\d{1,3}\][:\s]|\d{1,3}\.?\s+[A-Z‘“\'"])',
            md, re.MULTILINE
        )
        if not def_match:
            continue
        def_section = md[def_match.start():]
        ratio = compute_printable_ratio(def_section)
        if ratio >= threshold:
            continue

        # Try pypdf for this page (lazy init of full extraction)
        if pypdf_defs_cache is None:
            try:
                pypdf_defs_cache = extract_pypdf_footnote_defs(pdf_path)
            except Exception as e:
                pypdf_defs_cache = {}
                print(f"  pypdf fallback unavailable: {e}")

        page_defs = pypdf_defs_cache.get(idx, [])
        recovered_lines = []
        recovered_nums = []
        unrecovered_nums = []
        for fn_num, fn_text in page_defs:
            if fn_num not in defs:
                continue
            if compute_printable_ratio(fn_text) >= threshold:
                recovered_lines.append(f'[^{fn_num}]: {fn_text}')
                recovered_nums.append(fn_num)
            else:
                unrecovered_nums.append(fn_num)

        # Any defs we couldn't recover at all (no pypdf entry)
        for d in defs:
            if d not in recovered_nums and d not in unrecovered_nums:
                unrecovered_nums.append(d)

        if recovered_lines:
            # Strip the mojibake def section and replace with recovered defs.
            # The body (everything before the first def marker) is preserved.
            body = md[:def_match.start()].rstrip()
            pages[idx]["markdown"] = body + "\n\n" + "\n\n".join(recovered_lines) + "\n"

        warnings.append({
            "page": idx,
            "fn_numbers": sorted(defs),
            "printable_ratio": round(ratio, 3),
            "recovered": sorted(recovered_nums),
            "unrecovered": sorted(unrecovered_nums),
            # We saw unreadable glyphs in the def-section slice. Could be
            # broken font CMap, could be non-def content on this page entirely.
            "reason": "unreadable_glyphs_in_def_region" if ratio < threshold else "ok",
        })

    return warnings


# Layouts that legitimately emit NO numbered [^N] definitions — harvesting 0 is correct, not a fault
# (their "definitions" are a reference list the citation/STEM path handles, or there are no notes at
# all). 'unknown' is deliberately NOT in this set: it is the classifier FALL-THROUGH — "we could not
# tell the layout", NOT a determination that the document has no numbered notes. A large harvest
# shortfall under 'unknown' is precisely the silent-loss case (Cox: 30 def-lines in OCR, 2 emitted)
# that must still be audited and flagged, so 'unknown' falls through to the coverage checks below.
_NON_HARVESTING_CLASSES = {'none', 'wackSTEMbibliographyNotes'}


def assess_harvest_fidelity(footnote_meta, markdown, footnote_warnings=None):
    """Three-way discriminator that tells WHOSE bug a missing/duplicated footnote is, by comparing
    what the OCR captured (page_summary refs/defs) against what we actually emitted (the markdown).
    Same symptom — "notes don't line up" — has THREE root causes with opposite remedies:

      • harvest_gap        defs sit in the raw OCR but we didn't emit them → OUR bug (fix the
                           assembler's extraction). flagged (low confidence).
      • fidelity_loss      the OCR itself captured far fewer defs than the body references → the
                           markers OCR'd but the definitions degraded/dropped upstream. NOT our bug;
                           don't burn fixer cycles. not flagged.
      • assembly_collisions defs harvested fine but global numbers aren't unique → numbering/offset
                           bug (e.g. chapter-endnote offsets). flagged.
      • clean / no_footnotes → nothing to do.

    `footnote_warnings` (from scan_footnote_mojibake + the assemble pypdf fallback, present only when a
    real PDF was available) makes the fidelity_loss verdict HONEST about resurrection: `markdown` is
    already POST-recovery, so defs_harvested reflects what pypdf clawed back; the warnings then explain
    the RESIDUAL — `unrecovered` defs are the ones pypdf ALSO failed on (mojibake/unreadable in the
    source), i.e. the genuinely-upstream loss. When footnote_warnings is None, pypdf never ran (e.g. the
    cached-OCR replay harness with pdf_path=None) — so a fidelity_loss there is UNTESTED, not confirmed.

    Returns a fork-record (or None if there's nothing to assess). Confidence is set so the vibe loop's
    `confidence < 0.5` flag fires ONLY for the two buckets that are genuinely ours to fix — same
    principle as the citation plausibility guard (don't flag what isn't a fault)."""
    ps = footnote_meta.get('page_summary', []) or []
    cls = footnote_meta.get('classification', 'unknown')
    # pypdf resurrection outcome (None = recovery never attempted, i.e. no source PDF in this harness)
    recovery_attempted = footnote_warnings is not None
    pypdf_recovered = sum(len(w.get('recovered', []) or []) for w in (footnote_warnings or []))
    pypdf_unrecovered = sum(len(w.get('unrecovered', []) or []) for w in (footnote_warnings or []))
    defs_in_ocr = sum(len(e.get('defs', []) or []) for e in ps)   # def-shaped lines the OCR captured
    refs_in_ocr = sum(len(e.get('refs', []) or []) for e in ps)   # in-text markers the OCR captured
    harvested = [int(n) for n in re.findall(r'^\[\^(\d+)\]\s*:', markdown or '', re.MULTILINE)]
    defs_harvested = len(harvested)
    counts = {}
    for n in harvested:
        counts[n] = counts.get(n, 0) + 1
    collisions = sorted(n for n, c in counts.items() if c > 1)
    # "Demand" is the in-text MARKERS (refs), not the def-shaped lines: def-line counts are inflated
    # by numbered-list noise (e.g. a book with 0 real footnotes can still show 400 "N." lines), so
    # measuring against defs_in_ocr over-penalizes. Coverage vs refs answers "did we emit a definition
    # for each marker that exists?"; harvest vs ocr answers "did we keep what the OCR's def-lines held?"
    coverage_vs_refs = round(defs_harvested / refs_in_ocr, 3) if refs_in_ocr else None
    harvest_vs_ocr = round(defs_harvested / defs_in_ocr, 3) if defs_in_ocr else None

    if refs_in_ocr == 0:
        # No in-text markers → any def-shaped lines are numbered-list noise, not a footnote system.
        verdict, confidence, why = ('no_footnotes', 0.9,
            'No in-text footnote markers in the OCR — nothing to link (def-shaped lines, if any, '
            'are numbered-list noise, not footnotes).')
    elif cls in _NON_HARVESTING_CLASSES:
        # This layout (none / wackSTEM / bibliography) does not emit [^N] footnote definitions —
        # harvesting 0 is correct, not a fault. Don't flag (same principle as the citation
        # plausibility guard: never flag what isn't ours to harvest). NOTE: 'unknown' is NOT here —
        # it falls through so a genuine harvest gap under the classifier fall-through is caught.
        verdict, confidence, why = ('not_applicable', 0.9,
            f'Layout {cls!r} does not produce numbered footnote definitions — harvest fidelity N/A.')
    elif coverage_vs_refs is not None and coverage_vs_refs < 0.85 and \
            (defs_in_ocr >= refs_in_ocr * 0.85):
        # The OCR HAS roughly enough definition lines, but we emitted far fewer than the markers
        # demand → definitions are being lost in OUR assembly. Flagged.
        verdict, confidence, why = ('harvest_gap', 0.4,
            f'OCR captured ~{defs_in_ocr} definition lines and the body references {refs_in_ocr} '
            f'notes, but we emitted only {defs_harvested} ({int(coverage_vs_refs*100)}% of markers) '
            f'— definitions are being LOST in assembly (our bug to fix).')
    elif coverage_vs_refs is not None and coverage_vs_refs < 0.85:
        # We're short of the markers AND the OCR itself didn't capture enough def lines → the
        # definitions degraded UPSTREAM in OCR. NOT our bug; don't burn fixer cycles. Not flagged.
        # But say HOW HARD we already tried: pypdf re-extraction is exactly the tool for this bucket.
        if recovery_attempted and pypdf_unrecovered > 0:
            tail = (f' pypdf re-extraction was attempted and ALSO failed on {pypdf_unrecovered} '
                    f'(mojibake/unreadable in the source PDF) — confirmed upstream, our best tool lost it.')
        elif recovery_attempted:
            tail = (' pypdf re-extraction ran from the source PDF and recovered what it could; the '
                    'rest is not present even in the raw PDF text.')
        else:
            tail = (' pypdf re-extraction was NOT attempted here (no source PDF in this harness) — the '
                    'real import may still recover some via the pypdf fallback; this is untested, not confirmed.')
        verdict, confidence, why = ('fidelity_loss', 0.55,
            f'The body references {refs_in_ocr} notes but the OCR only captured ~{defs_in_ocr} '
            f'definition lines (we emitted {defs_harvested}) — the definitions degraded UPSTREAM in '
            f'OCR, not in our code.' + tail)
    elif collisions:
        verdict, confidence, why = ('assembly_collisions', 0.45,
            f'Harvested {defs_harvested} definitions for {refs_in_ocr} markers but {len(collisions)} '
            f'global number(s) collide — a numbering/offset bug (e.g. chapter-endnote offsets), '
            f'not OCR.')
    else:
        verdict, confidence, why = ('clean', 0.9,
            f'Harvested {defs_harvested} definitions for {refs_in_ocr} markers, all globally unique.')

    return {
        'seq': 1,
        'module': 'pdf_footnote_harvest_fidelity',
        'code_ref': 'recovery.py:assess_harvest_fidelity',
        'node_help': assess_harvest_fidelity.plain,
        'decision': f'harvest={verdict}',
        'question': ('Did we harvest every footnote the OCR captured AND number them uniquely? '
                     '(separates OCR fidelity loss from a harvest bug from a numbering/offset bug)'),
        'rationale': why,
        'evidence': {
            'classification': cls,
            'refs_in_ocr': refs_in_ocr,
            'defs_in_ocr': defs_in_ocr,
            'defs_harvested': defs_harvested,
            'coverage_vs_refs': coverage_vs_refs,
            'harvest_vs_ocr': harvest_vs_ocr,
            'collision_count': len(collisions),
            'collision_numbers': collisions[:20],
            'pypdf_recovery_attempted': recovery_attempted,
            'pypdf_recovered': pypdf_recovered,
            'pypdf_unrecovered': pypdf_unrecovered,
        },
        'considered': ['clean', 'harvest_gap', 'fidelity_loss', 'assembly_collisions',
                       'no_footnotes', 'not_applicable'],
        'confidence': confidence,
        'margin': None,
    }


# A definition the text layer corroborates at or above this agrees with the print. Same bar as
# the repair's — both answer "is this the note the document carries?".
_DEF_WITNESS_MIN_SIMILARITY = 0.85
# Below this share of definitions corroborated, the unreliable witness is the text LAYER, not
# the book, and a verdict about the book would be a verdict about our extraction.
_DEF_WITNESS_MIN_COVERAGE = 0.5
# A definition this short carries no discriminating content either way ("Ibid.", "See ED75.").
_DEF_WITNESS_MIN_CHARS = 12


def assess_unlinked_definitions(markdown, pdf_path):
    """Say, for every definition no marker points at, whether the PDF could ever link it.

    A definition with no marker is one finding in the lint and two very different problems.
    Either the document's own text layer prints the superscript in the body — the evidence is
    there and the converter failed to use it (worth a person's time) — or it does not: the
    marker is absent from the OCR AND from the layer, and nothing text-based can place it
    (27e44104's printed note 14). Counting both alike buries the first kind under the second.

    Returns [{number, head, verdict, page, printed}] — `head` is the definition's opening,
    folded, so a consumer holding only the stored note text can find its verdict:
      marker_in_layer     the layer shows this note's printed number glued to body text
      no_marker_in_layer  the layer carries the note and no superscript for it anywhere on
                          its page or the one before — unlinkable from text evidence
      def_not_in_layer    the note's text is not in the layer; nothing to judge by
      no_layer            the PDF has no usable text layer
    """
    defs = {}
    for m in re.finditer(r'^\[\^(\d+)\]:[ \t]*(.+)$', markdown or '', re.MULTILINE):
        defs.setdefault(int(m.group(1)), m.group(2).strip())
    body = re.sub(r'(?m)^\[\^\d+\]:.*$', '', markdown or '')
    linked = {int(n) for n in re.findall(r'\[\^(\d+)\]', body)}
    orphans = sorted(n for n in defs if n not in linked)
    if not orphans:
        return []

    def _head(text):
        return re.sub(r'[^a-z0-9]+', '', text.lower())[:40]

    try:
        page_texts = extract_pypdf_page_texts(pdf_path) if pdf_path else {}
        layer_defs = extract_pypdf_footnote_defs(pdf_path) if pdf_path else {}
    except Exception:
        page_texts, layer_defs = {}, {}
    printed_pages = {}
    for page_idx, page_defs in layer_defs.items():
        for printed, _t in page_defs:
            printed_pages.setdefault(printed, set()).add(page_idx)
    restarts = any(len(pages) > 1 for pages in printed_pages.values())
    out = []
    for number in orphans:
        head = _head(defs[number])
        record = {'number': number, 'head': head, 'verdict': 'no_layer',
                  'page': None, 'printed': None}
        out.append(record)
        if not page_texts:
            continue
        record['verdict'] = 'def_not_in_layer'
        probe = head[:24]
        if len(probe) < 10:
            continue
        # EVERY layer note that opens this way: a citation repeated under several numbers
        # (deloitte prints one Senate report a dozen times) cannot be told apart by its text,
        # so the note is unlinkable only when none of its look-alikes has a marker either.
        candidates = [(page_idx, printed, text)
                      for page_idx, page_defs in layer_defs.items()
                      for printed, text in page_defs if _head(text).startswith(probe)]
        if not candidates:
            continue
        record['page'], record['printed'] = candidates[0][0], candidates[0][1]
        record['verdict'] = 'no_marker_in_layer'
        for page_idx, printed, layer_text in candidates:
            # A superscript in the layer is the digit GLUED to what precedes it (a word,
            # closing punctuation, a quote) and not followed by more digits. Looked for on the
            # note's own page above its definition, and on the page before (a note can sit
            # under the page after its marker). Deliberately loose: a false "the marker is
            # there" costs a look, a false "it is not" hides a fixable note.
            # …or standing free between two sentences ("…supremacist. 1 But, as…", c45b67a0).
            glued = re.compile(r'(?:(?<=[A-Za-z.,;:!?)\]"\'\u201d\u2019])' + str(printed)
                               + r'(?!\d)(?=[\s.,;:!?)\]]|$)'
                               + r'|(?<=[a-z][.!?] )' + str(printed) + r'(?= [A-Z][a-z])'
                               + r'|(?<=[a-z]{4} )' + str(printed) + r'(?= [a-z]{2}))')
            def_opening = re.sub(r'\s+', ' ', layer_text)[:25]
            # Endnotes sit pages after their markers. Where the layer's numbers never restart
            # (one page per number), every earlier page is a legitimate place to look
            # (d943d806: notes on pages 19-25, "…among psychologists36." on page 5).
            search = [page_idx, page_idx - 1]
            if not restarts:
                search += [i for i in sorted(page_texts) if i < page_idx - 1]
            for idx in search:
                text = page_texts.get(idx)
                if not text:
                    continue
                flat = re.sub(r'\s+', ' ', text)
                if idx == page_idx:
                    cut = flat.find(def_opening)
                    if cut > 0:
                        flat = flat[:cut]
                if glued.search(flat):
                    record['verdict'] = 'marker_in_layer'
                    record['page'], record['printed'] = page_idx, printed
                    break
            if record['verdict'] == 'marker_in_layer':
                break
    return out


def assess_def_content_fidelity(markdown, pypdf_defs_by_page):
    """Per-definition: does the PDF's own text layer corroborate what we are about to ship?

    `assess_harvest_fidelity` counts — how many definitions for how many markers, are the
    numbers unique. Both questions were answered "clean" on a document that shipped a
    FABRICATED citation: deloitte's page-bottom notes are set in ~5pt part-italic type, the
    OCR could not read them, and what it produced instead ("EIER (2019) How to Make a World:
    A Guide to the TCF" where the page prints "Ibid.") is well-formed, plausible, and
    entirely invented. Counts cannot see that. Only reading the definitions can.

    So this is the CONTENT twin: every emitted definition is matched against the text layer's
    own definitions, document-wide and NUMBER-AGNOSTIC — the question is "does the PDF say
    this anywhere", so a numbering bug alone never produces an unwitnessed verdict. Only
    content the document does not carry falls out.

    Returns a fork-record, or None when there is nothing to witness with (the cached-OCR
    replay runs without a PDF, and a verdict there would be unsupported).
    """
    if not pypdf_defs_by_page:
        return None
    pool = []
    for page_defs in pypdf_defs_by_page.values():
        for _num, text in page_defs:
            folded = _comparable(text)
            if folded:
                pool.append(folded)
    if not pool:
        return None

    import difflib
    judged = 0
    witnessed = 0
    too_short = 0
    unwitnessed = []
    for match in re.finditer(r'^\[\^(\d+)\]:[ \t]*(.+)$', markdown or '', re.MULTILINE):
        number = int(match.group(1))
        body = match.group(2).strip()
        probe = _comparable(body)
        if len(probe) < _DEF_WITNESS_MIN_CHARS:
            too_short += 1
            continue
        judged += 1
        # Compare against the candidate's OPENING of comparable length, never its whole
        # text. The extractor glues up to 700 characters of following page onto a page's
        # last note, so the layer's copy of a 180-character note can be 700 characters long
        # and the symmetric ratio reads 0.44 for a definition that matches it word for word.
        # Capping the candidate is also what keeps this honest in the other direction: a
        # fabricated definition assembled out of a real note's URL PATH stays low, because
        # the fragments it was built from sit past the cap.
        window = int(len(probe) * 1.1) + 10
        # Every definition against every layer definition is O(defs x pool) over long strings —
        # 9.3s on this 234-page book, and it scales with the square of the apparatus. difflib's
        # own upper bounds (lengths, then the character multiset) are O(n) and let most
        # candidates be discarded without ever running the real comparison. The result is
        # EXACT: a candidate is only skipped when its ceiling is already at or below the best
        # score so far. The probe stays seq1 and the candidate is seq2, even though seq2 is the
        # cached side: SequenceMatcher.ratio() is NOT symmetric (find_longest_match breaks ties
        # by position in seq1), so swapping them to save the cache silently changes the number
        # — measured, it moved two of this book's 128 scores. Re-deriving seq2 per candidate is
        # cheap because the candidate is windowed; the ratio() calls are what cost.
        matcher = difflib.SequenceMatcher(None, autojunk=False)
        matcher.set_seq1(probe)
        best = 0.0
        for candidate in pool:
            matcher.set_seq2(candidate[:window])
            if matcher.real_quick_ratio() <= best or matcher.quick_ratio() <= best:
                continue
            best = max(best, matcher.ratio())
        if best >= _DEF_WITNESS_MIN_SIMILARITY:
            witnessed += 1
        else:
            unwitnessed.append({'number': number, 'ratio': round(best, 3), 'text': body[:120]})

    if not judged:
        return None
    fraction = round(witnessed / judged, 3)

    if fraction < _DEF_WITNESS_MIN_COVERAGE:
        # The layer corroborates almost nothing, which is a statement about the LAYER — a
        # scanned PDF, a subset font, an excerpt whose pages we never had. Saying the book's
        # citations are fabricated on this evidence would be the very error this exists to
        # prevent.
        verdict, confidence, why = ('not_witnessable', 0.9,
            f'Only {witnessed} of {judged} definitions ({int(fraction * 100)}%) have any '
            f'counterpart in the PDF text layer — the layer is not a usable witness for this '
            f'document, so no definition here is being called unwitnessed.')
    elif unwitnessed:
        verdict, confidence, why = ('content_unwitnessed', 0.4,
            f'{len(unwitnessed)} of {judged} definitions are NOT corroborated by the PDF\'s own '
            f'text layer (the other {witnessed} are): '
            + '; '.join('[^{0}] ({1}) {2}'.format(u['number'], u['ratio'], u['text'][:60])
                        for u in unwitnessed[:4])
            + '. Whatever the layer does not carry is our conversion\'s, not the author\'s. A '
              'low agreement means the words were invented where OCR could not read the print; '
              'one just under the bar means the note is recognisable but still says something '
              'the document does not.')
    else:
        verdict, confidence, why = ('content_witnessed', 0.9,
            f'All {judged} definitions are corroborated by the PDF\'s own text layer.')

    return {
        'seq': 1,
        'module': 'pdf_footnote_content_fidelity',
        'code_ref': 'recovery.py:assess_def_content_fidelity',
        'node_help': assess_def_content_fidelity.plain,
        'decision': 'def_content=' + verdict,
        'question': ('Does the PDF\'s own text layer corroborate the TEXT of each footnote '
                     'definition we are shipping? (counts cannot see a fabricated citation)'),
        'rationale': why,
        'evidence': {
            'defs_judged': judged,
            'witnessed': witnessed,
            'witnessed_fraction': fraction,
            'too_short_to_judge': too_short,
            'layer_defs_in_pool': len(pool),
            'unwitnessed_defs': unwitnessed[:20],
        },
        'considered': ['content_witnessed', 'content_unwitnessed', 'not_witnessable'],
        'confidence': confidence,
        'margin': None,
    }


assess_def_content_fidelity.plain = (
    'AFTER assembly, the CONTENT self-check: is each footnote definition we are shipping something the '
    'PDF actually says? Where OCR cannot read the print it does not leave a hole — it produces a '
    'plausible, well-formed citation that is not in the document, and every count-based check calls '
    'that clean. Each definition is matched against the PDF\'s own text layer, document-wide. A layer '
    'that corroborates almost nothing is reported as an unusable WITNESS, never as a damaged book.')


recover_missing_defs.plain = (
    'RECOVERY ③ missing-def fill: markers that have NO definition get their text pulled from the pypdf '
    'extraction (range-filtered, de-duped, multi-paper-offset-aware; mojibake candidates rejected). The '
    'matcher is pure logic; the extraction needs the PDF.')


scan_footnote_mojibake.plain = (
    'RECOVERY ② mojibake def re-OCR: a garbled (mojibake) definition page is re-extracted straight from '
    'the PDF bytes via pypdf and spliced back in. NEEDS the real PDF — so it runs in the live import but '
    'NOT in the cached-OCR replay; that gap is what test_pdf_recovery_real.py covers.')


assess_harvest_fidelity.plain = (
    'AFTER assembly, a self-check: if footnotes are missing or duplicated, WHOSE bug is it? It compares '
    'what the OCR captured (page_summary refs/defs) against what we emitted. harvest_gap (OCR had them, '
    'we dropped them) + assembly_collisions (numbers not unique) are OUR bugs → flagged for the fix '
    'loop; fidelity_loss is an UPSTREAM OCR ceiling, only CONFIRMED once pypdf recovery has also failed; '
    'not_applicable = a layout that does not produce numbered footnote definitions.')
