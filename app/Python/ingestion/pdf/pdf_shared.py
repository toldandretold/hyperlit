"""Zero-import leaf — shared PDF substrate: superscript map, the OCR/text-normalisation helpers, and the PdfClassifier / FootnoteAssembler base classes (+ AssemblyContext). Lives apart so the runpy-as-__main__ backend path cannot deadlock and every phase module can import the bases + helpers without a cycle."""
import sys
import os
import json
import re
import math
import time
import argparse
import base64
import threading
from collections import Counter
from contextlib import contextmanager
from pathlib import Path
from statistics import median
from mistralai.client import Mistral
from pypdf import PdfReader, PdfWriter


SUPERSCRIPT_MAP = str.maketrans("\u2070\u00b9\u00b2\u00b3\u2074\u2075\u2076\u2077\u2078\u2079", "0123456789")


def emit_progress(percent, stage, detail):
    """Emit a progress event consumed by StreamsProgress (PHP side) and written to progress.json."""
    print("PROGRESS:" + json.dumps({"percent": percent, "stage": stage, "detail": detail}), flush=True)


@contextmanager
def progress_heartbeat(start_pct, cap_pct, stage, detail, expected_seconds, interval=5.0):
    """Keep PROGRESS lines flowing while a long opaque call (the Mistral OCR request)
    blocks. The percent creeps asymptotically from start_pct toward cap_pct on the
    expected-duration curve \u2014 the bar keeps moving without ever overtaking the next
    real stage. The steady writes also keep progress.json's updated_at fresh: the
    frontend poller declares the import stalled after 5 silent minutes, so a long
    book's OCR with no heartbeat flashes a false failure while the job is fine."""
    stop = threading.Event()
    t0 = time.monotonic()

    def _beat():
        while not stop.wait(interval):
            elapsed = time.monotonic() - t0
            frac = 1.0 - math.exp(-elapsed / max(float(expected_seconds), 1.0))
            pct = int(round(start_pct + (cap_pct - start_pct) * frac))
            mins, secs = divmod(int(elapsed), 60)
            emit_progress(pct, stage, f"{detail} ({mins}m {secs:02d}s elapsed)")

    thread = threading.Thread(target=_beat, daemon=True)
    thread.start()
    try:
        yield
    finally:
        stop.set()
        thread.join(timeout=interval + 1)


# A UNIT token directly before a superscript 2/3 marks an EXPONENT, not a footnote marker \u2014
# "2 million km\u00b2" / "km^{2}" / "m\u00b3 of water" (80bb62b6: km\u00b2 linked to endnote 2). The unit must
# be its own token (preceded by space/digit/start), so "them\u00b2" or "Vietnam\u00b2" never match.
_UNIT_BEFORE_EXPONENT_RE = re.compile(r'(?:^|[\s\d(/\[])(?:km|cm|mm|nm|\u00b5m|\u03bcm|um|dm|hm|m|ha|s)$')


def is_unit_exponent(text, pos, digits):
    """True when the digits at `pos` are a unit exponent (\u00b2, \u00b3 after km/m/cm/\u2026) — or
    a chemical formula's subscript the OCR set as a superscript (CO\u00b2)."""
    if _CHEM_BEFORE_DIGIT_RE.search(text[max(0, pos - 4):pos]) and digits in ('2', '3', '4'):
        return True
    return digits in ('2', '3') and bool(_UNIT_BEFORE_EXPONENT_RE.search(text[max(0, pos - 8):pos]))


# A molecule whose subscript the OCR printed as a SUPERSCRIPT — "cut down CO\u00b2 emissions"
# (21f5216a p12) became a footnote marker, renumbered into the note sequence and reported as
# marker 12 after marker 13. Only formulas the corpus actually prints; a bare "H\u00b2" or
# "N\u00b2" stays ambiguous and is left to the marker logic.
_CHEM_BEFORE_DIGIT_RE = re.compile(r'(?<![A-Za-z])(?:CO|NO|SO|CH)$')
_CHEM_SUP_RE = re.compile(
    r'(?<![A-Za-z])(CO|NO|SO|CH)([\u00b2\u00b3\u2074])(?![\u2070\u00b9\u00b2\u00b3\u2074-\u2079\w])'
    r'|(?<![A-Za-z])(H|N)(\u00b2)(O)\b')
_SUB_DIGIT = {'\u00b2': '\u2082', '\u00b3': '\u2083', '\u2074': '\u2084'}


def subscript_chemical_formulas(text):
    """CO\u00b2 / H\u00b2O / CH\u2074 → CO\u2082 / H\u2082O / CH\u2084: what the document prints."""
    return _CHEM_SUP_RE.sub(
        lambda m: (m.group(1) + _SUB_DIGIT[m.group(2)]) if m.group(1)
        else (m.group(3) + _SUB_DIGIT[m.group(4)] + m.group(5)), text)


# An ORDINAL set in superscript glyphs: "21\u02e2\u1d57", and the edition a bibliography prints as "3\u1d48
# Edition" (the OCR's rendering of "3rd"). Read as a footnote marker, "Category Theory for
# Computing Science \u00b3\u1d48 Edition" opened note 3 from the reference list (2da2e8fc). The bare
# "\u1d48" counts only before the word it belongs to \u2014 a lone superscript letter is otherwise how
# the OCR renders a marker it could not read.
_SUP_ORDINAL_RE = re.compile(
    r'([\u2070\u00b9\u00b2\u00b3\u2074-\u2079]+)'
    r'(?:(\u02e2\u1d57|\u207f\u1d48|\u02b3\u1d48|\u1d57\u02b0)|(\u1d48)(?=\s+(?:[Ee]d(?:ition|n\b|\.)|[Cc]entury)))')
_SUP_ORDINAL_SUFFIX = {'\u02e2\u1d57': 'st', '\u207f\u1d48': 'nd', '\u02b3\u1d48': 'rd', '\u1d57\u02b0': 'th',
                       '\u1d48': 'd'}


def convert_footnotes(text):
    """Convert Unicode superscript numbers to [^N] markdown footnotes."""
    text = subscript_chemical_formulas(text)
    text = _SUP_ORDINAL_RE.sub(
        lambda m: m.group(1).translate(SUPERSCRIPT_MAP)
        + _SUP_ORDINAL_SUFFIX[m.group(2) or m.group(3)], text)

    def replace_fn(m):
        num = m.group(0).translate(SUPERSCRIPT_MAP)
        if is_unit_exponent(text, m.start(), num):
            return m.group(0)            # km\u00b2 \u2014 keep the literal superscript glyph
        return f"[^{num}]"
    return re.sub(r'[\u2070\u00b9\u00b2\u00b3\u2074-\u2079]+', replace_fn, text)


# A superscript CITATION run \u2014 one or more superscript numbers, optionally comma-separated
# ("piracy\u2077", "Elbakyan in 2011.\u00b9\u00b9,\u00b9\u00b2", "nations,\u00b9\u2074,\u00b9\u2075,\u00b9\u2076"). Only meaningful on the wackSTEM
# path, where the numbers point at a numbered bibliography, not footnote definitions.
_SUP_CITE_RUN_RE = re.compile(
    r'[\u2070\u00b9\u00b2\u00b3\u2074-\u2079]{1,3}'
    r'(?:\s*,\s*[\u2070\u00b9\u00b2\u00b3\u2074-\u2079]{1,3})*'
)


def convert_superscript_citations_to_brackets(text):
    """wackSTEM path ONLY: superscript citation markers \u2192 bracket citations ("piracy\u2077" \u2192 "piracy[7]",
    "2011.\u00b9\u00b9,\u00b9\u00b2" \u2192 "2011.[11,12]") so wrap_stem_citations links them exactly like the [N] forms a
    mixed-style paper also carries (42be715c cited BOTH ways; only the brackets linked). Math inside
    $\u2026$ is masked first so genuine exponents survive untouched."""
    spans = []

    def _mask(m):
        spans.append(m.group(0))
        return f'\x00SUPCITE{len(spans) - 1}\x00'

    masked = _MATH_SPAN_RE.sub(_mask, text)

    def repl(m):
        nums = [p.strip().translate(SUPERSCRIPT_MAP)
                for p in m.group(0).split(',')]
        return '[' + ','.join(nums) + ']'

    masked = _SUP_CITE_RUN_RE.sub(repl, masked)
    for i, s in enumerate(spans):
        masked = masked.replace(f'\x00SUPCITE{i}\x00', s)
    return masked


# A LaTeX superscript group of footnote numbers \u2014 the OCR's rendering of a superscript marker.
# Handles a COMMA-SEPARATED list ($^{1,2}$, common on author-affiliation markers like "Wan Wang^{1,2}")
# as well as the single-number case ($^{5}$ / $^5$). A single-number regex left $^{1,2}$ untouched, so
# the marker rendered as literal "1,2" and never linked to its [^1]:/[^2]: definitions.
_LATEX_SUP_RE = re.compile(r'\$\^\{?(\d+(?:\s*,\s*\d+)*)\}?\$')
# ORCID-glyph junk INSIDE a latex superscript \u2014 Mistral renders the ORCID logo after an author's
# affiliation number as \text{\u2030} (2c0544c4: "Frank Biermann $^{1\text{\u2030}}$"), which defeats
# _LATEX_SUP_RE and leaves the marker as literal math junk. Strip any digit-free \text{\u2026} payload
# from inside a numeric superscript group before conversion.
_LATEX_SUP_TEXT_JUNK_RE = re.compile(r'(\$\^\{\d+(?:\s*,\s*\d+)*)\s*\\text\{[^{}\d]*\}(\}\$)')
# Nature-style prose citation prefix: "\u2026criticized earlier on, for example, refs. $^{5,6}$" cites
# the numbered BIBLIOGRAPHY, never a footnote \u2014 expanding it to [^5][^6] wrong-links it to
# same-numbered author-affiliation defs when both number spaces coexist (2c0544c4).
_NATURE_REFS_PREFIX_RE = re.compile(r'(?i)\brefs?\.?\s*$')
# ROMAN-numeral superscript footnote marker \u2014 some journals number footnotes i, ii, \u2026 viii and
# Mistral renders the markers as $^{vii}$ while the DEF list arrives as arabic superscripts
# (3fbb92da: refs $^{iii}$/$^{iv}$/$^{vii}$ against defs \u00b9\u2026\u2077). Lowercase roman only, def-gated.
_LATEX_ROMAN_SUP_RE = re.compile(r'\$\^\{([ivxl]{1,7})\}\$')
_ROMAN_VALUES = {'i': 1, 'v': 5, 'x': 10, 'l': 50}


def _roman_to_int(s):
    total, prev = 0, 0
    for ch in reversed(s):
        v = _ROMAN_VALUES.get(ch, 0)
        if not v:
            return None
        total = total - v if v < prev else total + v
        prev = max(prev, v)
    return total if 0 < total <= 30 else None


def expand_latex_superscripts(text):
    """$^{5}$ -> [^5] (always). $^{1,2}$ -> [^1][^2] ONLY when the text carries a footnote DEFINITION
    for one of those numbers.

    A single superscript was already converted historically. A COMMA group is ambiguous: on an
    author line it's an affiliation-footnote marker ("Wan Wang$^{1,2}$" with "$^{1}$ School of…"
    defs → expand + link, book d4c0b31e), but in a science paper it's a Vancouver citation
    ("built environments$^{1,2,4}$" with NO footnote defs) that must stay a rendered math
    superscript, not become literal "[^1][^2][^4]" text. So we only split a comma group when a
    matching definition is present in the same text."""
    text = _LATEX_SUP_TEXT_JUNK_RE.sub(r'\1\2', text)
    text = _YEAR_SUP_MATH_RE.sub(r'\1[^\2]', text)

    # Definition forms: an already-[^N]: def, or a line-start single superscript "$^{1}$ School…".
    def_nums = set(re.findall(r'(?m)^\s*\[\^(\d+)\]:', text))
    def_nums |= set(re.findall(r'(?m)^\s*\$\^\{?(\d+)\}?\$\s', text))

    def repl(m):
        nums = re.findall(r'\d+', m.group(1))
        # "refs. $^{5,6}$" is a Nature-style bibliography citation, not a footnote marker —
        # demote to plain citation text ("refs. 5,6") instead of wrong-linking to
        # same-numbered affiliation defs.
        if _NATURE_REFS_PREFIX_RE.search(text[max(0, m.start() - 8):m.start()]):
            return ','.join(nums)
        if len(nums) == 1 and is_unit_exponent(text, m.start(), nums[0]):
            return {'2': '²', '3': '³'}[nums[0]]              # km$^{2}$ — a unit exponent
        if len(nums) == 1:
            return f'[^{nums[0]}]'
        if any(n in def_nums for n in nums):
            return ''.join(f'[^{n}]' for n in nums)
        return m.group(0)   # comma group with no matching def → leave as a math superscript

    def roman_repl(m):
        n = _roman_to_int(m.group(1))
        if n is not None and str(n) in def_nums:
            return f'[^{n}]'
        return m.group(0)   # not a plausible roman marker / no matching def → leave as math
    text = _LATEX_ROMAN_SUP_RE.sub(roman_repl, text)
    return _LATEX_SUP_RE.sub(repl, text)


# A bare-caret footnote marker/def — Mistral sometimes OCRs a superscript as a literal "^24" instead
# of ²⁴ / $^{24}$ (Barro 1974 fn 23/24: "proceeds^24—", "^23 This analysis…"). It is AMBIGUOUS with a
# math exponent ("(1-r)^2", "A^o"), so we convert ONLY when the digits are followed by a NON-alphanumeric
# boundary (space / dash / punctuation / EOL) — an exponent is followed by a letter/variable or the
# expression continues — and the caret is preceded by a word char or sentence punctuation (not "{"/"_",
# which sit inside maths). Math inside $…$ / $$…$$ is masked out first so exponents there are untouched.
# Inline maths hugs its delimiters ("$(0.05\%)$") and stays on one line. Without that, a lone
# currency sign pairs with the next real "$" and the PROSE between two formulas is masked as
# maths instead of them: three "US$" on d6c052da's page hid "… ^{15}. Facebook paid …" so marker
# 15 never converted and "$2011^{16}$" was read inside-out.
_MATH_SPAN_RE = re.compile(r'\$\$.+?\$\$|\$(?!\$)(?=\S)[^$\n]+?(?<=\S)(?<!\$)\$', re.DOTALL)
# A YEAR carrying a superscript inside one maths span is a sentence-final date with a footnote
# marker on it, not an exponent: "in $2011^{16}$ ." (d6c052da).
_YEAR_SUP_MATH_RE = re.compile(r'\$((?:1[5-9]|20)\d{2})\^\{?(\d{1,3})\}?\$')
_BARE_CARET_FN_RE = re.compile(r'(?<=[A-Za-z0-9.,;:!?)\'"’”])\^(\d{1,3})(?![A-Za-z0-9])')
# Module-level so the substitution below doesn't need a backslash INSIDE an f-string
# expression — legal from Python 3.12 (PEP 701), a SyntaxError on 3.11 (prod's python3).
_WS_RUN_RE = re.compile(r'\s+')

# An ORDINAL suffix Mistral rendered as a LaTeX superscript OUTSIDE math mode: "In the early
# 21^{st} century", "the 20^{th} and the 21^{st} Centuries" (4d0b6f35 ×18, 3f202e8f ×14). Nothing
# downstream touches it — the footnote caret rules require digits inside the braces and the math
# passes require $-delimiters — so it reached the reader as literal "21^{st}" in body text AND in
# heading titles. The $-wrapped form ("$75^{\text{th}}$") is genuine math mode and is left to the
# latex path; this is only the naked one.
_ORDINAL_SUP_RE = re.compile(r'(?<=\d)\^\{(st|nd|rd|th)\}')


def normalise_ordinal_superscripts(text):
    """"21^{st}" → "21<sup>st</sup>", outside maths only.

    Math spans are masked first: "The $20^{th}$ century structure of the scientific article"
    (3f202e8f) is a LaTeX expression the reader renders through the latex path, and rewriting its
    innards leaves broken markup ("$20<sup>th</sup>$")."""
    spans = []

    def _mask(m):
        spans.append(m.group(0))
        return f'\x00ORDMATH{len(spans) - 1}\x00'

    masked = _MATH_SPAN_RE.sub(_mask, text or '')
    masked = _ORDINAL_SUP_RE.sub(r'<sup>\1</sup>', masked)
    for i, s in enumerate(spans):
        masked = masked.replace(f'\x00ORDMATH{i}\x00', s)
    return masked


def convert_bare_caret_footnotes(text):
    """"word^24" / line-start "^24 Text" → "[^24]" — outside maths only."""
    spans = []

    def _mask(m):
        spans.append(m.group(0))
        return f'\x00CARETMATH{len(spans) - 1}\x00'

    masked = _MATH_SPAN_RE.sub(_mask, text)
    # caret-PREFIXED bracket superscript — two more Mistral superscript renderings (3f202e8f):
    # wrapped "^[64]^" (refs "Kircz^[64]^", defs "^[60]^ Electronic Privacy…", pp≈170-180) and
    # open "^[87]" with no closing caret (defs "^[87] Sullivan 2000.", p130). Without this the
    # inner [N] still converts+renumbers but the caret survives, leaving literal "^[^295]^"
    # text: the def line starts with '^' so it is never collected as a definition, and the ref
    # never links. Unwrap to [N] and let the bracket rules downstream decide inline-ref vs
    # line-start definition. Digits-only inside the brackets — pandoc's textual "^[a note]"
    # inline-footnote form can never match. The \[\^? also unwraps a half-converted "^[^64]^".
    masked = re.sub(r'\^(\[\^?\d{1,3}\])\^?', r'\1', masked)
    # Nature-style prose citation: "refs.^{19--21}" / "refs.^{5,6}" cites the numbered
    # BIBLIOGRAPHY, not footnotes (2c0544c4) — demote to plain citation text ("refs. 19–21")
    # BEFORE the footnote conversions below can wrong-link the numbers to same-numbered
    # affiliation defs. Handles double-hyphen/en-dash/minus ranges and comma groups.
    masked = re.sub(
        r'(?i)\b(refs?\.?)\s*\^\{(\d{1,3})\s*(?:--|-|–|−)\s*(\d{1,3})\s*\}',
        r'\1 \2–\3', masked)
    masked = re.sub(
        r'(?i)\b(refs?\.?)\s*\^\{(\d{1,3}(?:\s*,\s*\d{1,3})*)\s*,?\}',
        lambda m: f"{m.group(1)} {_WS_RUN_RE.sub('', m.group(2))}", masked)
    # brace form "^{2}" without $-delimiters (79c3d8e4: "en masse^{2}.") — a naked LaTeX-style
    # superscript Mistral emits outside math mode. Genuine exponents live inside $…$ and are
    # masked above, so a surviving ^{N} is a footnote marker. Comma GROUPS expand to one marker
    # per number ("^{6,7,8,9,10}" — 0fb751c1 stacks five citations on one superscript).
    def _brace_sup(m):
        if is_unit_exponent(masked, m.start(), m.group(1).strip()):
            return {'2': '²', '3': '³'}[m.group(1).strip()]   # km^{2} — a unit exponent
        return ''.join(f'[^{n}]' for n in re.findall(r'\d{1,3}', m.group(1)))
    masked = re.sub(r'\^\{(\d{1,3}(?:\s*,\s*\d{1,3})*)\s*,?\}', _brace_sup, masked)
    # inline markers (preceded by a word/punct)
    masked = _BARE_CARET_FN_RE.sub(
        lambda m: ({'2': '²', '3': '³'}[m.group(1)]
                   if is_unit_exponent(masked, m.start(), m.group(1))
                   else f'[^{m.group(1)}]'),
        masked)
    # line-start definition form "^24 Text"
    masked = re.sub(r'(?m)^(\s*)\^(\d{1,3})(?=\s)', r'\1[^\2]', masked)
    for i, s in enumerate(spans):
        masked = masked.replace(f'\x00CARETMATH{i}\x00', s)
    return masked


# A TOC entry masquerading as a bare-number footnote def: "01 Executive Summary 05" /
# "06 Background & Methodology 44 Analysis 50" — leading number, no terminal punctuation,
# ENDING in a standalone 1-3-digit page number (deloitte2025independent's dotless Contents
# page became defs 1-13, priming a false anthology reset AND poisoning classification).
# Real "N Text" endnotes end in punctuation or a 4-digit year, so they never match.
_TOC_ENTRY_TAIL_RE = re.compile(r'\s\d{1,3}$')
# A standalone date line ("4 July 2025" on a report cover) — leading day-number read as def 4.
_DATE_LINE_RE = re.compile(
    r'^\d{1,2}\s+(?:January|February|March|April|May|June|July|August|September|October|'
    r'November|December)\s+\d{4}$', re.IGNORECASE)


# A footnote DEFINITION's text, after its number, normally opens with a capital or a quote — that
# is what separates "2 The company does not…" from a numbered list item or a page number. A URL is
# the other unambiguous opener, and it is COMMON: journal notes are routinely nothing but a link
# ("2 http://wokinfo.com/essays/journal-selection-process/, accessed on July 26, 2013" — ffbb3ac7,
# whose notes are almost all bare URLs). Lowercase "http" failed the capital test at every def
# scan — the OCR-side signal collection, the page-bottom collector, AND the pypdf text-layer
# rescue — so a note the PDF's own text layer carried plainly was invisible to the whole pipeline.
# A URL printed in angle brackets ("5 <https://…/87.pdf>.") opens with "<", and the OCR returns
# that as a mangled tag ("<https: 87.pdf="" …>") until fix_mangled_urls repairs it after the
# pages are combined — both are the same opener. Missing them left a URL-only note in the body
# flow, where the '## Footnotes' heading (inserted before the FIRST def) then split the article
# in two (9d0400c9 note 5).
DEF_URL_OPENER = r'<?https?://|<https?: |www\.'


# CURLY-BRACE numbered notes — a typewriter-era convention (Brooks, "No Silver Bullet", UNC
# TR86-020, 1986): the body cites "…incremental development {12}." and a trailing REFERENCES list
# prints "{12} Mills, H.D., …". No marker scan recognises a brace, so the whole apparatus read as
# plain prose and the book was classified `none` — thirteen markers, thirteen entries, no links.
# A brace is also LaTeX's grouping character ("x^{2}", "\frac{1}{2}", "a_{12}"), so the inline
# form only counts when it stands as a WORD: after whitespace / "(" / line start, never after
# "^", "_", "}", "\" or a letter, and never inside a $…$ span.
_BRACE_DEF_LINE_RE = re.compile(r'(?m)^([ \t]*)\{\s*(\d{1,3})\s*\}[ \t]+(?=[A-Z‘“"\'*_])')
_BRACE_INLINE_RE = re.compile(r'(?:(?<=[\s(])|^)\{\s*(\d{1,3})\s*\}(?![\w{])', re.MULTILINE)


def normalise_brace_note_markers(response_dict):
    """Rewrite the curly-brace note convention into the bracket shape every downstream scan
    already reads: line-start "{N} Text" → "N. Text" (a numbered list entry — the same shape as
    42be715c's trailing reference list) and inline "{N}" → "[N]". Mutates the in-memory pages
    only (ocr_response.json is never written back). Returns the number of rewrites.

    Gated on the WHOLE DOCUMENT carrying both halves — at least two line-start "{N} Capital…"
    entries AND at least two inline "{N}" whose numbers are among those entries — so a stray
    "{3}" in prose, a set literal, or a page of maths with no brace-numbered list is never
    touched. Whether the result is footnotes or a numbered bibliography is then the classifier's
    call, from the same signals it reads for any "[N]" paper (in-order once-each → endnotes)."""
    pages = response_dict.get('pages') or []

    def _masked(md):
        spans = []

        def _mask(m):
            spans.append(m.group(0))
            return f'\x00BRACEMATH{len(spans) - 1}\x00'
        return _MATH_SPAN_RE.sub(_mask, md or ''), spans

    def_nums, inline_nums = set(), []
    for p in pages:
        md, _ = _masked(p.get('markdown'))
        def_nums |= {int(m.group(2)) for m in _BRACE_DEF_LINE_RE.finditer(md)}
        no_defs = _BRACE_DEF_LINE_RE.sub('', md)
        inline_nums += [int(m.group(1)) for m in _BRACE_INLINE_RE.finditer(no_defs)]
    if len(def_nums) < 2 or sum(1 for n in inline_nums if n in def_nums) < 2:
        return 0

    rewrites = 0
    for p in pages:
        md, spans = _masked(p.get('markdown'))
        md, n_defs = _BRACE_DEF_LINE_RE.subn(lambda m: f'{m.group(1)}{m.group(2)}. ', md)
        md, n_inline = _BRACE_INLINE_RE.subn(lambda m: f'[{m.group(1)}]', md)
        if not (n_defs or n_inline):
            continue
        for i, s in enumerate(spans):
            md = md.replace(f'\x00BRACEMATH{i}\x00', s)
        p['markdown'] = md
        rewrites += n_defs + n_inline
    return rewrites


def collect_page_refs_and_defs(md_raw):
    """The ONE per-page footnote ref/def detector — shared by classify_footnotes (signal
    collection) and renumber_chunk_footnotes (anthology-reset detection). These two carried
    drifting copies of this scan; a doc that fooled one fooled the other differently, which is
    exactly how deloitte2025independent got a false +13 renumber AND an unknown classification.

    Returns (refs, defs) as sets of ints, computed on the SAME normalization conversion applies
    (unicode superscripts + Mistral's caret renderings), with the junk guards: legal pinpoints
    are not refs; TOC entries, date lines and caret-stripped evidence are handled for defs.
    """
    md = convert_footnotes(md_raw)
    # Unwrap Mistral's caret-BRACKET superscript rendering ("^[48]^" refs → "[48]", line-start
    # "^[48]" defs → "[48]") — without this, every def line "^[48] Text" is invisible to the
    # def scan while its inner [48] counts as an inline REF, so a page-bottom doc in this
    # rendering reads as refs-without-defs and falls through to unknown. Deliberately NOT the
    # full convert_bare_caret_footnotes: its naked-brace rule ("^{33}" → [^33]) would count a
    # STEM paper's citation superscripts as footnote refs and flip its classification (fixture
    # 37344d6e: a no-footnotes doc whose "described previously^{34}" cites reference 34).
    md = re.sub(r'\^(\[\^?\d{1,3}\])\^?', r'\1', md)

    # Inline refs: [^N] or [N] NOT at start of a line; numbers > 500 are years/junk.
    refs = set()
    for m in re.finditer(r'\[\^?(\d+)\]', md):
        num = int(m.group(1))
        if num > 500:
            continue
        pos = m.start()
        if pos == 0 or md[pos - 1] == '\n':
            continue                # line start — a definition, not an inline ref
        if is_pinpoint_bracket(md, pos):
            continue                # "626 [25]" / "at [25]-[26]" judgment pinpoints
        refs.add(num)

    # Definitions: [^N] at line start, numbered "N. Text", or bare "N Text" (document endnotes).
    defs = set(int(n) for n in re.findall(r'^\[\^(\d+)\]', md, re.MULTILINE))
    defs |= set(int(n) for n in re.findall(r'^(\d{1,3})\. \S', md, re.MULTILINE))
    for line in md.split('\n'):
        m = re.match(r'^(\d{1,3}) (?:[A-Z‘“„«»\'"]|' + DEF_URL_OPENER + r')', line)
        if not m:
            continue
        stripped = line.rstrip()
        if _TOC_ENTRY_TAIL_RE.search(stripped) or _DATE_LINE_RE.match(stripped):
            continue                # TOC entry / cover date, not a footnote definition
        defs.add(int(m.group(1)))
    # Caret-prefixed line-start def ("^[48] Lisa…" / "^[48]^ …") — the caret is Mistral's
    # superscript rendering, so unlike a plain "[N] Text" line (just as often a bibliography
    # entry) this form is unambiguously a definition. Scan the RAW text: the normalization
    # above strips the caret evidence.
    defs |= set(int(n) for n in re.findall(r'^\^\[\^?(\d{1,3})\]\^?[.:]?\s', md_raw, re.MULTILINE))
    return refs, defs


def is_pinpoint_bracket(text, pos):
    """Is the "[N]" starting at `pos` a legal-citation PARAGRAPH PINPOINT, not a footnote marker?

    Law-report pinpoints cite judgment paragraphs in brackets, SPACE-separated from what precedes:
    "626 [25] (Gummow ACJ…)", "[2021] FCA 1019, [47] – [50]", "stated at [25]-[26]:" (deloitte2025).
    A real footnote marker is a rendered superscript, so OCR glues it to the preceding word or
    punctuation — but STEM prose legitimately cites space-separated too ("field, [1], in analogy",
    a "- [1] Author…" bulleted reference list), so each preceding-token rule is kept narrow:
    a digit ("626 [25]"), a digit-then-comma ("1019, [47]" — but NOT "field, [1]"), a closing
    bracket, a dash that itself follows "]" ("[47] – [50]" / "[25]-[26]" ranges — but NOT a
    line-start "- [1]" bullet), or the word "at". Linking a pinpoint to footnote N is the
    wrong-link failure class, so both the classifier's ref scan and the marker converters skip it.
    """
    j = pos - 1
    while j >= 0 and text[j] in ' \t':
        j -= 1
    if j == pos - 1 or j < 0:
        return False                    # glued (or line start) — not space-separated
    ch = text[j]
    if ch.isdigit() or ch == ']':
        return True
    if ch == ',':
        return j >= 1 and text[j - 1].isdigit()
    if ch in '–—-':
        k = j - 1
        while k >= 0 and text[k] in ' \t':
            k -= 1
        return k >= 0 and text[k] == ']'
    if ch in 'tT' and j >= 1 and text[j - 1] in 'aA' \
            and (j < 2 or not text[j - 2].isalnum()):
        return True                     # "… at [25]"
    return False


def convert_inline_footnote_markers(md, strip_italic_brackets=False):
    """The PER-PAGE inline footnote-MARKER converter, shared by the page_bottom / chapter_endnotes /
    document_endnotes assemblers (it was copy-pasted verbatim in all three). Turns OCR's varied marker
    renderings into [^N]: Unicode superscripts, LaTeX $^5$, inline [N] (skipping line-start definitions
    and markdown links/images), and bare numbers after sentence-ending punctuation when followed by a
    space + capital / opening quote. The (?<!\\d\\.) and (?<![A-Z]\\.) guards stop "4.0" / "V.2" being
    read as markers.

    This runs PER PAGE, so it cannot see the whole document's ref sequence \u2014 hence the "capital after"
    heuristic. The WHOLE-DOCUMENT path (DefaultAssembler) instead uses normalize_all_footnote_refs,
    which sequence-validates each candidate against every known [^N]. `strip_italic_brackets` unwraps
    *[2]* \u2192 [2] first (the document_endnotes variant)."""
    md = convert_footnotes(md)
    md = expand_latex_superscripts(md)
    md = convert_bare_caret_footnotes(md)
    if strip_italic_brackets:
        md = re.sub(r'\*\[(\d{1,3})\]\*', r'[\1]', md)

    def _convert_bracket(m, _md=md):
        num = int(m.group(1))
        if num > 500 or num < 1:
            return m.group(0)
        pos = m.start()
        if pos == 0 or _md[pos - 1] == '\n':
            return m.group(0)            # line-start = definition, not a ref
        if pos > 0 and _md[pos - 1] in (']', '!'):
            return m.group(0)            # part of a markdown link / image
        if m.end() < len(_md) and _md[m.end()] == '(':
            return m.group(0)
        if is_pinpoint_bracket(_md, pos):
            return m.group(0)            # judgment-paragraph pinpoint "at [25]" — not a marker
        return f'[^{m.group(1)}]'
    md = re.sub(r'\[(\d+)\]', _convert_bracket, md)

    # (?<!\.\.) / (?<!\u2026): a digit riding a dotted leader ("Introduction and Scope...3" /
    # "Chapter One\u202612") is a TOC PAGE NUMBER, not a footnote marker \u2014 per-page we can't
    # sequence-validate, and wrapping these poisoned the global renumber (whole TOCs became [^1..N]).
    # "#" in the follow class: a marker ending the last sentence BEFORE a heading ('\u2026occupation."75
    # \n\n## B. Survey Methods') is still a marker \u2014 the next block starting with # must not veto it.
    # A straight quote is the SAME glyph open or closed, so it counts as a closer ONLY in a
    # closing context: the char before it must be a letter or sentence punctuation. A space /
    # paren / digit before it marks an OPENING quote \u2014 'Peer. "10 Things for Curating\u2026' is a
    # TITLE number, not a marker (da18ab4f grew a footnote out of it). \u201c (an unambiguous
    # OPENING curly quote) is out of the closer class entirely for the same reason.
    # ',' and the single quotes join the closer class (85542c5e: "preferable,30" and "it.'29"
    # stayed literal text) \u2014 with guards: a digit before the comma is a thousands separator
    # ("3,141"); a straight quote needs the closing context above; and after a mid-sentence
    # comma the continuation is naturally LOWERCASE ("preferable,30 but"), so the comma closer
    # accepts a lowercase follow where the sentence-ending closers still demand a capital.
    def _bare_after_punct(m, _md=md):
        pos = m.start(1)
        closer = _md[pos - 1]
        before = _md[pos - 2] if pos >= 2 else ''
        if closer in ('"', "'"):
            if not (before.isalpha() or before in '.,;:!?'):
                return m.group(0)
        elif closer == ',' and before.isdigit():
            return m.group(0)
        fm = re.match(r'\s+(\S)', _md[m.end(1):])
        if not fm:
            return m.group(0)
        follow = fm.group(1)
        if closer == ',':
            ok = follow.isalpha() or follow in '\u201c\u201d"\u2018\'(#'
        else:
            ok = follow.isupper() or follow in '\u201c\u201d"\u2018\'(#'
        return f'[^{m.group(1)}]' if ok else m.group(0)
    md = re.sub(
        r"(?<!\d\.)(?<![A-Z]\.)(?<!\.\.)(?<!\u2026)(?<=[.,!?\"'\u201d\u2019)])(\d{1,3})(?=\s+\S)",
        _bare_after_punct,
        md,
        flags=re.DOTALL,
    )
    return demote_affiliation_markers(md)


_AFFILIATION_LINE_RE = re.compile(r'^\[\^(\d{1,2})\](?!:)[ \t]*(?=\S)')


def demote_affiliation_markers(md):
    """Author-line numbers that key an AFFILIATION block are not footnote markers.

    "Rodrigo Ferrada Stoehrel¹, Simon Lindgren²" over "¹Department of Culture…" / "²Department
    of Sociology…" is its own little number space, and the article's footnotes start again at 1
    — so each author's number opened a footnote of the article (024de307: the first author
    opened the note on governmentality). Recognised by shape, near the top of a page only: a
    line carrying markers, with a line OPENING on each of those same numbers within the few
    lines after it. Both ends become plain superscripts."""
    lines = md.split('\n')
    for i, line in enumerate(lines[:25]):
        nums = re.findall(r'\[\^(\d{1,2})\](?!:)', line)
        if not nums or _AFFILIATION_LINE_RE.match(line) or len(line) > 300:
            continue
        bare = re.sub(r'\[\^\d+\]', '', line).strip()
        if re.search(r'[.!?]\s*$', bare):
            continue                                   # a sentence: body prose, not a byline
        # A byline: its numbers start at 1 and its words are names. A body line whose note
        # happens to open the next line ("…the root orbho,²⁰" over "²⁰Podkorny's entry…",
        # 99a9fa50) is neither, and demoting it took a real note's marker away.
        words = re.findall(r"[^\W\d_]{2,}", bare)
        if min(int(n) for n in nums) != 1 or len(bare) > 200 or not words or (
                sum(w[0].isupper() for w in words) < 0.6 * len(words)):
            continue
        block = {}
        for j in range(i + 1, min(i + 1 + 3 * len(set(nums)) + 2, len(lines))):
            m = _AFFILIATION_LINE_RE.match(lines[j])
            if m:
                block.setdefault(m.group(1), j)
            elif lines[j].strip() and not block:
                break                                  # prose straight after the byline
        if set(nums) != set(block):
            continue
        lines[i] = re.sub(r'\[\^(\d{1,2})\](?!:)', r'<sup>\1</sup>', line)
        for num, j in block.items():
            lines[j] = _AFFILIATION_LINE_RE.sub(f'<sup>{num}</sup> ', lines[j], count=1)
        break
    return '\n'.join(lines)


def normalize_all_footnote_refs(text):
    """Convert [N], bare numbers after punctuation, and LaTeX superscripts to [^N].

    Uses sequential validation: candidates are only converted if their number
    fits within the sequence of already-known [^N] refs. This prevents false
    positives like [2015] or table numbers from being converted.
    """
    # Step 1: Convert Unicode superscripts (already reliable)
    text = convert_footnotes(text)

    # Step 2: Convert LaTeX superscripts: $^{5}$ or $^5$ → [^5]; $^{1,2}$ → [^1][^2]
    text = expand_latex_superscripts(text)

    # Step 2b: bare-caret superscripts Mistral left as "^24" (footnote refs/defs, not math exponents)
    text = convert_bare_caret_footnotes(text)

    # Step 3: Collect known [^N] positions — IN-TEXT REFS ONLY for the positional sequence.
    # A line-start [^N] is a DEFINITION line; definitions now live in one trailing block (the
    # assemblers defer them to the document end), so letting them anchor position-validation makes
    # every late-body candidate see next_known = 1 (the def block's first line) and get rejected —
    # Barro's final "…capital formation.29" stayed literal text. Defs still count toward max_known
    # (the plausible-number ceiling).
    all_marks = [(m.start(), int(m.group(1))) for m in re.finditer(r'\[\^(\d+)\]', text)]
    if not all_marks:
        return text
    known = [(pos, num) for pos, num in all_marks
             if not (pos == 0 or text[pos - 1] == '\n')]

    max_known = max(n for _, n in all_marks)

    # Step 4: Collect candidates

    # [N] not at line start, not inside links/images (][, ](, ![)
    bracket_candidates = []
    for m in re.finditer(r'\[(\d+)\]', text):
        num = int(m.group(1))
        if num > 500 or num < 1:
            continue
        pos = m.start()
        # Skip line-start occurrences (definitions, not refs)
        if pos == 0 or text[pos - 1] == '\n':
            continue
        # Skip if part of markdown link/image syntax
        if pos > 0 and text[pos - 1] in (']', '!'):
            continue
        if m.end() < len(text) and text[m.end()] == '(':
            continue
        if is_pinpoint_bracket(text, pos):
            continue
        bracket_candidates.append((pos, num, m.start(), m.end(), 'bracket'))

    # Bare numbers after punctuation: .46 , ,47 — punctuation/closing-quote followed by number+space, so
    # a marker right after a quotation/parenthetical is resurrected too (...the quote.”46 Next / (aside)46).
    # Curly closers (” ’) are directional → always OK. Straight quotes (" ') are the SAME glyph open or
    # closed, so they're accepted ONLY as a CLOSING quote: the char before the quote must be a letter or
    # sentence punctuation (a closing context) — never a space/paren/digit, which mark an OPENING quote
    # ("5 Questions with...) or an inch-mark (6"4). Sequential validation below still gates every hit.
    _closers = ".,;:!?”’)" + '"' + "'"
    bare_candidates = []
    # (?<!\.\.) / (?<!…): dotted-leader TOC page numbers ("Scope...3") are never markers.
    for m in re.finditer("(?<!\\.\\.)(?<!…)(?<=[" + re.escape(_closers) + "])(\\d{1,3})\\s", text):
        num = int(m.group(1))
        if num > 500 or num < 1:
            continue
        pos = m.start()
        # Skip if at line start
        if pos == 0 or text[pos - 1] == '\n':
            continue
        # Straight quote → require a closing context (letter / sentence punct before it).
        if text[pos - 1] in ('"', "'"):
            before = text[pos - 2] if pos >= 2 else ' '
            if not (before.isalpha() or before in '.!?,;:'):
                continue
        if text[pos - 1] == '.' and pos >= 2:
            prev = text[pos - 2]
            # "V.2" — digit after an initial is version/section punctuation, not a marker.
            if prev.isalpha() and prev.isupper():
                continue
            # Digits before the dot: "8.7" in a table cell is a DECIMAL (1–3 digit integer part),
            # but "…status quo in 2007.26" is a marker after a YEAR — a 4+ digit run stays eligible.
            if prev.isdigit():
                j = pos - 2
                while j >= 0 and text[j].isdigit():
                    j -= 1
                if pos - 2 - j <= 3:
                    continue
        # A digit before the COMMA makes it a separator inside one number, not a sentence comma
        # with a marker after it: "3,141" (thousands) and — in European typography — "451,8"
        # (decimal). The per-page converter has always had this guard; without it here, a
        # German-decimal TABLE COLUMN became seven phantom footnote markers (7fa30289's
        # "Market Capitalisation … 451,8" → "451,[^8]"). "preferable,30 but" keeps its marker:
        # the char before the comma is a letter.
        if text[pos - 1] == ',' and pos >= 2 and text[pos - 2].isdigit():
            continue
        # …and a digit before a COLON makes it a clock time or a ratio: "running time: 03:18
        # (mm:ss)" grew a marker 18 (320fda56).
        if text[pos - 1] == ':' and pos >= 2 and text[pos - 2].isdigit():
            continue
        bare_candidates.append((pos, num, m.start(), m.start() + len(m.group(1)), 'bare'))

    all_candidates = bracket_candidates + bare_candidates
    if not all_candidates:
        return text

    # Step 5: Merge known + candidates, sort by position
    all_entries = [(pos, num, 'known') for pos, num in known]
    all_entries += [(pos, num, kind) for pos, num, _s, _e, kind in all_candidates]
    all_entries.sort(key=lambda x: x[0])

    # Build lookup for candidate replacement spans
    candidate_spans = {}
    for pos, num, start, end, kind in (bracket_candidates + bare_candidates):
        candidate_spans[pos] = (start, end, kind, num)

    # Step 6: Validate candidates against the known sequence
    validated = []
    for i, (pos, num, entry_kind) in enumerate(all_entries):
        if entry_kind == 'known':
            continue

        # Find nearest known refs before and after this position
        prev_known = None
        next_known = None
        for j in range(i - 1, -1, -1):
            if all_entries[j][2] == 'known':
                prev_known = all_entries[j][1]
                break
        for j in range(i + 1, len(all_entries)):
            if all_entries[j][2] == 'known':
                next_known = all_entries[j][1]
                break

        # Validate: number must fit between surrounding knowns
        valid = True
        if prev_known is not None and num <= prev_known:
            valid = False
        if next_known is not None and num >= next_known:
            valid = False
        # Must not exceed reasonable range
        if num > max_known + 20:
            valid = False
        # If no surrounding knowns at all, require number to be in range
        if prev_known is None and next_known is None:
            valid = False

        if valid:
            validated.append(pos)

    # Step 7: Replace validated candidates (work backwards to preserve positions)
    validated_set = set(validated)
    replacements = []
    for pos, num, start, end, kind in (bracket_candidates + bare_candidates):
        if pos in validated_set:
            replacements.append((start, end, f'[^{num}]'))

    # Sort by start position descending so replacements don't shift later positions
    replacements.sort(key=lambda x: x[0], reverse=True)
    for start, end, replacement in replacements:
        text = text[:start] + replacement + text[end:]

    return text


def normalize_footnote_defs(text):
    """Convert [N] at line start to [^N] definitions using the same sequential logic.

    Line-start [N] followed by text are likely footnote definitions if the number
    fits the document's footnote sequence.
    """
    # Collect known [^N] definition numbers
    known_def_nums = set(int(n) for n in re.findall(r'^\[\^(\d+)\]', text, re.MULTILINE))
    if not known_def_nums:
        return text

    max_known = max(known_def_nums)

    # Find line-start [N] that look like definitions
    def replace_def(m):
        num = int(m.group(1))
        if num in known_def_nums:
            return m.group(0)  # Already a known def — shouldn't happen, but safe
        if num > max_known + 20 or num < 1:
            return m.group(0)
        return f'[^{num}]{m.group(2)}'

    text = re.sub(r'^\[(\d+)\]( .)', replace_def, text, flags=re.MULTILINE)
    return text


# Below this character-level agreement, two definition bodies are DIFFERENT notes and
# reading one's number off the other would weld a citation to the wrong text. Same bar
# as recovery's _REPAIR_MIN_SIMILARITY — both answer "is this the same note?".
_DEF_MATCH_MIN_SIMILARITY = 0.85
# ...and the winner must beat the runner-up by this much. A page whose notes include two
# short back-references ("Pasco, 'Literature as Historical Archive', p. 388." is notes 11
# AND 12 of the Anand article, byte-identical) offers no way to tell them apart, and the
# house rule is no link over a wrong one.
_DEF_MATCH_MIN_MARGIN = 0.05
# Compare OPENINGS, not whole bodies: the text layer caps a def at 700 chars and glues the
# running header onto a page's last note ("…pp. 178e179. A. Sreekumar Journal of Historical
# Geography…"), so tails disagree routinely even when it is plainly the same note.
_DEF_MATCH_PREFIX_CHARS = 80


def _def_whole_fingerprint(text):
    """`_def_fingerprint` over the WHOLE definition rather than its opening.

    The 80-char opening is the right thing to ALIGN on — it is stable against the tails the
    two witnesses disagree about — but it cannot tell two works by the same author apart:
    deloitte note 19 came back carrying note 18's text, and both open "Department of
    Employment and Workplace Relations" (0.662 on the opening, 0.318 on the whole note).
    So identity is decided on the whole thing, once alignment has already paired them.
    """
    import unicodedata
    folded = unicodedata.normalize('NFKD', text).encode('ascii', 'ignore').decode('ascii').lower()
    return re.sub(r'[^a-z0-9]+', '', folded)


def _def_fingerprint(text):
    """Fold a definition body to what a SUBSTANTIVE difference would show up in.

    The two witnesses disagree constantly on things that are not the note's identity:
    directional quotes, the hyphen a justified line-wrap left mid-word ("Self-Determi-
    nation"), ligature spacing ("identi ﬁes"), accent composition. Drop all of it and
    compare the opening letters and digits only.
    """
    import unicodedata
    folded = unicodedata.normalize('NFKD', text).encode('ascii', 'ignore').decode('ascii').lower()
    return re.sub(r'[^a-z0-9]+', '', folded)[:_DEF_MATCH_PREFIX_CHARS]


def repair_page_def_numbers(block, pypdf_defs, page_label=''):
    """Re-derive a page's footnote definition numbers from the PDF's own text layer.

    A footnote block printed in TWO COLUMNS can come back from OCR both scrambled and
    mis-numbered: the Anand article's page 2 note column holds 3,4,5,6 | 7,8,9, and Mistral
    read it as 5,6 (LABELLED "3","4"), then 7,8,9, then the real 3,4 — so the page offered
    the number 3 twice with two different texts and 4 twice with two more. Everything
    downstream trusts that numbering: `renumber_page_footnotes` maps local→global, the two
    collided pairs got ONE global number each, and the reader ended up with the Desai note
    sitting under the marker for Raza. No hole is left behind, so no later pass can see it.

    The text layer has no reading-order problem here — it carries each number beside its own
    body — so when the OCR block CONTRADICTS ITSELF (a repeated or descending number, which a
    real footnote block never does), match each OCR body against the page's pypdf definitions
    and take the number off whichever one it actually is.

    Deliberately all-or-nothing: unless EVERY definition on the page finds one confident,
    unshared owner, the block is returned untouched. A partial repair would leave a page
    mixing repaired and unrepaired numbers, which is a fresh way to collide.

    Args:
        block: [(line_index, number, number_str, body), …] in page order — the trailing
            definition run `renumber_page_footnotes` collected.
        pypdf_defs: [(number, text), …] for THIS page from extract_pypdf_footnote_defs().
            May contain junk (a body line that looks like a def) and may repeat a number;
            matching is by BODY, so a candidate nothing resembles simply never wins.
        page_label: for the log line.

    Returns:
        (block, repaired): the block re-numbered AND re-ordered so that page order is
        numeric order (the line slots are reused in place), or the original block with
        repaired=False.
    """
    import difflib

    nums = [b[1] for b in block]
    if len(nums) < 2 or not pypdf_defs:
        return block, False
    # A well-formed page-bottom block ascends with no repeats. Anything else is the OCR
    # contradicting itself — the only trigger, so a clean page is never touched.
    if all(nums[k] < nums[k + 1] for k in range(len(nums) - 1)):
        return block, False

    candidates = [(n, _def_fingerprint(t)) for n, t in pypdf_defs]
    candidates = [(n, fp) for n, fp in candidates if len(fp) >= 12]
    if not candidates:
        return block, False

    assigned = []
    claimed = {}
    for _idx, _n, _s, body in block:
        probe = _def_fingerprint(body)
        if len(probe) < 12:
            return block, False
        scored = sorted(
            ((difflib.SequenceMatcher(None, probe, fp, autojunk=False).ratio(), n)
             for n, fp in candidates),
            reverse=True,
        )
        best_score, best_num = scored[0]
        runner_up = scored[1][0] if len(scored) > 1 else 0.0
        if best_score < _DEF_MATCH_MIN_SIMILARITY or best_score - runner_up < _DEF_MATCH_MIN_MARGIN:
            return block, False
        if best_num in claimed:
            return block, False            # two bodies claiming one number — refuse the page
        claimed[best_num] = True
        assigned.append((best_num, body))

    if [n for n, _b in assigned] == nums:
        return block, False                # the text layer agrees with the OCR; nothing to do

    # Page order becomes numeric order: the definitions are written back into the same line
    # slots, lowest number first. Leaving them scrambled would keep a descending step in the
    # markdown, which simple_md_to_html reads as the start of a new footnote SECTION.
    slots = [b[0] for b in block]
    assigned.sort(key=lambda e: e[0])
    repaired = [(slot, n, str(n), body) for slot, (n, body) in zip(slots, assigned)]
    before = ','.join(str(n) for n in nums)
    after = ','.join(str(n) for n, _s, _b in ((e[1], e[2], e[3]) for e in repaired))
    print(f"  footnote def numbering repaired from the PDF text layer{page_label}: {before} → {after}")
    return repaired, True


# A page whose note block the OCR could not read at all is reconciled against the text layer
# WHOLESALE rather than note by note. This many of the page's definitions must find a
# confident, unique owner in the text layer before the rest is decided by elimination — below
# it we are not reading the same block and the page is left alone.
_RECONCILE_MIN_ANCHORED = 0.6

# Below this, an OCR definition and the note printed in its slot have nothing in common and
# the OCR's body is not a note the document carries at all — the hallucinated "EIER (2019)
# How to Make a World" against the printed "Ibid." scores 0.102. Above it the note is merely
# garbled, and the per-def text repair (now correctly paired) is the gentler instrument.
_RECONCILE_FOREIGN_MAX = 0.45

# An unanchored run longer than this is guesswork: positional pairing is only as good as the
# anchors bracketing it, and a long unanchored stretch means there are barely any.
_RECONCILE_MAX_GAP = 3

# A text-layer block longer than this is not a page's note block — it is a bibliography page
# or a table the extractor read as definitions, and it is in no position to arbitrate.
_RECONCILE_MAX_LAYER_DEFS = 12


# A whitespace-separated piece of pure letters is PROSE. Every other piece of a URL that
# pypdf split keeps its punctuation ("-services/management/risk", "mpliance-framework/anno"),
# so this is what says where a wrapped URL stops and the sentence after it starts.
_LAYER_PROSE_PIECE_RE = re.compile(r'^[A-Za-z]{2,}$')
_LAYER_PUNCT_PIECE_RE = re.compile(r'^[^\w]+$')
# A lone run of URL punctuation ("risk - management-to olkit" for "risk-management-toolkit")
# stays part of the URL, but only when something URL-shaped follows it. A lone ";" before
# "In stitute o f In ternal Au ditors" ends it.
_LAYER_URL_PUNCT_RE = re.compile(r'^[-/._~]+$')
# A bare short number after a URL is the NEXT note's printed number, glued on by the
# extractor — not a path segment ("…/wiki/…mainland_China 2 Data source: WHO, …").
_LAYER_BARE_NUMBER_RE = re.compile(r'^\d{1,3}$')


def _join_wrapped_url(pieces, start):
    """Consume the wrapped URL beginning at `pieces[start]`. -> (next_index, url)."""
    url = [pieces[start]]
    idx = start + 1
    while idx < len(pieces):
        prev = url[-1]
        # A URL does not carry on past these: pypdf splits INSIDE a token, so the piece it
        # broke off never follows a closing comma, semicolon or bracket.
        if prev and prev[-1] in ',;)]}>"':
            break
        nxt = pieces[idx]
        if not nxt or nxt[0] in '([{"\'“‘«':
            break                       # "(accessed on September 8, 2013)" is not path
        if _LAYER_BARE_NUMBER_RE.match(nxt):
            break                       # the next footnote's NUMBER, glued on by the extractor
        if _LAYER_PROSE_PIECE_RE.match(nxt):
            break
        if _LAYER_PUNCT_PIECE_RE.match(nxt):
            following = pieces[idx + 1] if idx + 1 < len(pieces) else None
            if not (_LAYER_URL_PUNCT_RE.match(nxt) and following
                    and not _LAYER_PROSE_PIECE_RE.match(following)
                    and not _LAYER_PUNCT_PIECE_RE.match(following)):
                break
        url.append(nxt)
        idx += 1
    joined = ''.join(url)
    trailing = ''
    while joined and joined[-1] in '.,;:':
        trailing = joined[-1] + trailing
        joined = joined[:-1]
    return idx, joined + trailing


def sanitize_layer_def_text(text):
    """Text-layer definition text fit to be EMITTED as a definition.

    Emitting the layer's own text is the one place its artifacts cannot be mapped away —
    there is no OCR token stream to substitute into, so pypdf's glyph-by-glyph spacing
    ships as-is ("Workplace R elations ( Cth)"). A human and an LLM both read through that.
    A URL does not: "https://www .dewr.gov.au/assuring-integrity-targeted-co mpliance-…" is
    a dead link, and the printed URL is the strongest signal citation resolution has. A URL
    cannot contain a space, so rejoining one is not a guess — the only question is where it
    ENDS, and that is decided conservatively: the moment the text stops looking like path,
    the URL stops. Under-joining leaves the link as broken as it already was; over-joining
    invents a different address, so every ambiguous case stops.

    Only URL spans are touched. Everything else, including whitespace, is returned verbatim.
    """
    if 'http' not in text:
        return text
    parts = re.split(r'(\s+)', text)
    words = [(slot, part) for slot, part in enumerate(parts) if part and not part.isspace()]
    word_texts = [part for _slot, part in words]
    out = list(parts)
    dropped = set()
    index = 0
    while index < len(word_texts):
        if not word_texts[index].startswith(('http://', 'https://')):
            index += 1
            continue
        end, url = _join_wrapped_url(word_texts, index)
        out[words[index][0]] = url
        for absorbed in range(index + 1, end):
            dropped.add(words[absorbed][0])
            dropped.add(words[absorbed][0] - 1)      # the whitespace that split the token
        index = end
    return ''.join(part for slot, part in enumerate(out) if slot not in dropped)


def reconcile_page_defs_with_pypdf(block, lines, pypdf_defs, ref_nums, page_label='',
                                   confirmed_out=None, stray_defs=None):
    """Reconcile a page's whole OCR definition BLOCK against the PDF's own text layer.

    `repair_page_def_numbers` above fires only when the OCR contradicts ITSELF (a repeated or
    descending number). That misses the failure this exists for, where the OCR is internally
    consistent and simply wrong: deloitte prints its page-bottom notes in ~5pt part-italic
    type, and page 6's four notes came back as note 1 truncated ("Failing Thaw", its URL line
    gone), then a FABRICATED full citation ("EIER (2019) How to Make a World: A Guide to the
    TCF") standing where the printed note reads "Ibid.", then the real notes 3 and 4 labelled
    4 and 5. Every number ascends, so nothing looked wrong; the claim at marker 2 was held
    against an invented work and the reviewer returned "source not found" — a verdict about
    our conversion wearing the clothes of a verdict about the citation.

    Per-definition repair cannot reach that. `repair_def_text_from_pypdf` pairs by NUMBER, so
    once the numbering is wrong every comparison is against the wrong note and refuses at the
    similarity floor (measured: zero repairs on that page). And no per-def pass can express
    "the OCR invented this note" or "the OCR lost that one" — only a whole-block view can.

    So: align the two ordered blocks and decide four ways.
      • matched            → take the text layer's NUMBER (fixes the 4→3 / 5→4 mislabel);
                             the text itself is left to repair_def_text_from_pypdf later.
      • matched, but the two cannot be the same note → the OCR invented it and the document
                             does print a note there → take the layer's TEXT as well.
      • an OCR def with no counterpart → spurious; drop it, or it consumes a global number.
      • a layer def with no counterpart → the OCR lost the note; insert it.

    Short definitions fall out of this for free, which is why alignment beats the per-def
    best-match `repair_page_def_numbers` uses. On the real page 6 the confident scores are
    0.963 / 1.000 / 1.000 against layer notes 1, 3 and 4 (runner-up 0.250), leaving the
    hallucination and the printed "Ibid." as the only unclaimed pair — so "Ibid." is assigned
    by ELIMINATION and never has to win a fingerprint contest, which its 4-character
    fingerprint could not do against the 12-character floor the older pass imposes.

    Deliberately all-or-nothing, like its sibling: unless the whole page resolves, nothing on
    it is touched. A partial reconciliation would mix repaired and unrepaired numbering, which
    is a fresh way to collide.

    Args:
        block: [(line_index, number, number_str, body), …] in page order.
        lines: the page's lines; definitions are inserted and dropped here.
        pypdf_defs: [(number, text), …] for THIS page from extract_pypdf_footnote_defs().
        page_label: for the log line.

        stray_defs: [(number, body), …] — definition-shaped lines on this page that are NOT
            in `block` (the block is only the TRAILING run; body text can interrupt a page's
            notes). See the refusal below.

    Returns:
        (block, lines, changed).
    """
    import difflib

    if not block or not pypdf_defs:
        return block, lines, False

    # `block` must be the page's WHOLE note apparatus for elimination to mean anything. When
    # the OCR reads body text between two notes, the trailing run is only the LAST of them:
    # tripleC e403008c page 5 carries ¹⁰ and ¹¹, a paragraph, then ¹². The block was [12], the
    # layer said 10, 11, 12, and "the OCR lost notes 10 and 11" inserted layer copies of two
    # definitions standing a few lines up — every such page then shipped two [^10]s, the
    # sequential linker lost its place, and 15 of 37 definitions ended up with no marker.
    # A stray definition the layer recognises as one of ITS notes proves the block is partial.
    for stray_num, stray_body in (stray_defs or ()):
        stray_print = _def_fingerprint(stray_body)
        if not stray_print:
            continue
        for layer_num, layer_text in pypdf_defs:
            if layer_num == stray_num and difflib.SequenceMatcher(
                    None, stray_print, _def_fingerprint(layer_text) or '',
                    autojunk=False).ratio() >= _DEF_MATCH_MIN_SIMILARITY:
                return block, lines, False

    # The text layer's own block must be a clean ascending run before it can arbitrate
    # anything — a repeated or descending number there means the EXTRACTOR is confused
    # (a table row, a TOC tail) and it is in no position to correct the OCR.
    layer = []
    for num, text in pypdf_defs:
        fingerprint = _def_fingerprint(text)
        if not fingerprint:
            return block, lines, False
        layer.append((num, text, fingerprint))
    layer_nums = [n for n, _t, _f in layer]
    if not 2 <= len(layer) <= _RECONCILE_MAX_LAYER_DEFS:
        return block, lines, False
    # CONTIGUOUS, not merely ascending. A gap means the extractor missed a note on this page,
    # and then "the layer has no counterpart for this def" stops meaning "the OCR invented it".
    # It is also what keeps a Contents page out: deloitte's reads as defs 6,7,9,10,11,12.
    if layer_nums != list(range(layer_nums[0], layer_nums[0] + len(layer_nums))):
        return block, lines, False

    probes = [_def_fingerprint(body) for _i, _n, _s, body in block]
    scores = [[difflib.SequenceMatcher(None, probe, fingerprint, autojunk=False).ratio()
               for _n, _t, fingerprint in layer] for probe in probes]

    # Confident, unique owners first. A def only anchors the alignment if one layer note
    # beats every other by a clear margin AND no other def claims it more strongly.
    best_for = {}
    for i, row in enumerate(scores):
        ranked = sorted(range(len(layer)), key=lambda j: row[j], reverse=True)
        top = ranked[0]
        runner_up = row[ranked[1]] if len(ranked) > 1 else 0.0
        if row[top] >= _DEF_MATCH_MIN_SIMILARITY and row[top] - runner_up >= _DEF_MATCH_MIN_MARGIN:
            best_for[i] = top
    # Two definitions claiming one layer note with the SAME score anchor nothing — picking
    # either by document order is a coin toss, and the loser then has no counterpart and
    # would be deleted as spurious. Page 13 of deloitte is exactly this: note 19 came back
    # carrying note 18's text, so both score 1.000 against layer note 18. Left unanchored,
    # the pair falls through to the positional gap-fill below, which gets both right.
    contested = set()
    anchors = {}
    for i, j in best_for.items():
        held = anchors.get(j)
        if held is None:
            anchors[j] = i
        elif abs(scores[i][j] - scores[held][j]) < _DEF_MATCH_MIN_MARGIN:
            contested.add(j)
        elif scores[i][j] > scores[held][j]:
            anchors[j] = i
    for j in contested:
        anchors.pop(j, None)
    anchored = sorted((i, j) for j, i in anchors.items())

    if len(anchored) < max(1, int(round(_RECONCILE_MIN_ANCHORED * len(block)))):
        return block, lines, False
    # Page order IS print order on both sides; an inversion means we are not reading the
    # same block and no amount of gap-filling can rescue it.
    if any(anchored[k][1] >= anchored[k + 1][1] for k in range(len(anchored) - 1)):
        return block, lines, False


    # Fill the gaps between anchors by elimination.
    plan = []          # ('keep', i, num, body) | ('replace', i, num, text) | ('drop', i) | ('insert', num, text)
    prev_i, prev_j = -1, -1
    for i, j in anchored + [(len(block), len(layer))]:
        gap_defs = list(range(prev_i + 1, i))
        gap_layer = list(range(prev_j + 1, j))
        if gap_defs and gap_layer:
            # An unanchored run is paired POSITIONALLY — page order is print order on both
            # sides — and only for a short run, because positional pairing is worth no more
            # than the anchors bracketing it.
            if len(gap_defs) > _RECONCILE_MAX_GAP or len(gap_layer) > _RECONCILE_MAX_GAP:
                return block, lines, False

            def _identity(def_index, layer_index):
                return difflib.SequenceMatcher(
                    None, _def_whole_fingerprint(block[def_index][3]),
                    _def_whole_fingerprint(layer[layer_index][1]), autojunk=False).ratio()

            if len(gap_defs) != len(gap_layer):
                # Unequal sides can only be read one way: everything the OCR produced here is
                # foreign to everything the page prints here, so the count difference is junk
                # it invented or notes it lost. If ANY of them is recognisably one of these
                # notes, the pairing is ambiguous and the page is refused. deloitte page 6 is
                # the first case — two fabrications ("EIER (2019) How to Make a World", "StoE")
                # standing where the page prints one note, "Ibid.".
                if any(_identity(gi, gj) >= _RECONCILE_FOREIGN_MAX
                       for gi in gap_defs for gj in gap_layer):
                    return block, lines, False
                for gi, gj in zip(gap_defs, gap_layer):
                    plan.append(('replace', gi, layer[gj][0],
                                 sanitize_layer_def_text(layer[gj][1])))
                plan.extend(('drop', gi) for gi in gap_defs[len(gap_layer):])
                plan.extend(('insert', layer[gj][0], sanitize_layer_def_text(layer[gj][1]))
                            for gj in gap_layer[len(gap_defs):])
            else:
                for gi, gj in zip(gap_defs, gap_layer):
                    if _identity(gi, gj) >= _RECONCILE_FOREIGN_MAX:
                        # Garbled, possibly badly, but recognisably the note printed there.
                        # Take the layer's NUMBER only — the pairing is now right, so the
                        # per-def text repair can finish the job without importing pypdf's
                        # spacing wholesale.
                        plan.append(('keep', gi, layer[gj][0], block[gi][3]))
                    else:
                        # Nothing in common with the note printed there: what the OCR produced
                        # is not a note this document carries. The layer's text is.
                        plan.append(('replace', gi, layer[gj][0],
                                     sanitize_layer_def_text(layer[gj][1])))
        elif gap_defs:
            # Definitions past the END (or before the START) of the layer's block, with nothing
            # in the layer to stand against: "spurious" is only one reading — the other is that
            # the extractor stopped early, and the contiguity test above cannot see a block
            # truncated at its edge. tripleC 00120a28 page 9 prints notes 18–21; the layer gave
            # 18, 19; notes 20 and 21 were dropped as inventions while their markers stood in
            # the body of the same page. A marker on this page calling the note is the page
            # itself vouching for it, so the page is refused. (An INTERIOR surplus — deloitte's
            # "StoE" between two anchored notes — is still dropped: there the layer has notes on
            # both sides and no room for one more.)
            at_edge = prev_i == -1 or i == len(block)
            if at_edge and any(block[gi][1] in ref_nums for gi in gap_defs):
                return block, lines, False
            plan.extend(('drop', gi) for gi in gap_defs)
        elif gap_layer:
            plan.extend(('insert', layer[gj][0], sanitize_layer_def_text(layer[gj][1]))
                        for gj in gap_layer)
        if i < len(block):
            plan.append(('keep', i, layer[j][0], block[i][3]))
        prev_i, prev_j = i, j

    # A surviving pair settles IDENTITY: this definition and that printed note are the same
    # note, on the evidence of the whole block's alignment rather than of their own
    # similarity. Published only from a page that RESOLVED — a refused page proves nothing —
    # and published even when the page needs no other change, because the value is downstream:
    # the text repair can then correct a note too garbled to recognise on its own ("Michael
    # Avasarheya and Miklos A. Alas, 'The Naw Economy'" for "Michael A Vasarhelyi and Miklos A
    # Alles, 'The "Now" Economy'", which its own similarity floor refuses at 0.42).
    def _publish_confirmed():
        if confirmed_out is not None:
            confirmed_out.update(entry[2] for entry in plan if entry[0] == 'keep')

    renumbered = any(entry[0] == 'keep' and entry[2] != block[entry[1]][1] for entry in plan)
    restructured = any(entry[0] != 'keep' for entry in plan)
    if not renumbered and not restructured:
        _publish_confirmed()
        return block, lines, False           # the text layer agrees with the OCR; nothing to do

    # The proposal has to survive the licensing test further down, or the definitions this
    # pass just rewrote never become [^N]: lines at all and an INSERTED note would be a
    # numbered prose line stranded in the body. Refuse rather than half-apply.
    final_nums = [entry[1] if entry[0] == 'insert' else entry[2]
                  for entry in plan if entry[0] != 'drop']
    if len(final_nums) < 2 \
            or any(final_nums[k] >= final_nums[k + 1] for k in range(len(final_nums) - 1)) \
            or not (set(final_nums) & ref_nums):
        return block, lines, False

    _publish_confirmed()
    return _apply_reconciled_plan(block, lines, plan, page_label)


def _apply_reconciled_plan(block, lines, plan, page_label):
    """Rewrite `lines` for a reconciled page and rebuild the block with valid line indices."""
    dropped = {block[entry[1]][0] for entry in plan if entry[0] == 'drop'}
    slot_for = {}
    for position, entry in enumerate(plan):
        if entry[0] in ('keep', 'replace'):
            slot_for[block[entry[1]][0]] = position

    def _rendered(num, body):
        return '{0} {1}'.format(num, re.sub(r'\s+', ' ', body).strip())

    new_lines = []
    new_block = []
    position = 0

    def _flush_inserts(until):
        nonlocal position
        while position < until:
            entry = plan[position]
            if entry[0] == 'insert':
                new_block.append((len(new_lines), entry[1], str(entry[1]), entry[2]))
                new_lines.append(_rendered(entry[1], entry[2]))
            position += 1

    for idx, line in enumerate(lines):
        if idx in dropped:
            continue
        if idx in slot_for:
            _flush_inserts(slot_for[idx])
            entry = plan[position]
            body = entry[3]
            leading = ' ' * (len(line) - len(line.lstrip()))
            new_block.append((len(new_lines), entry[2], str(entry[2]), body))
            new_lines.append(leading + _rendered(entry[2], body))
            position += 1
            continue
        new_lines.append(line)
    _flush_inserts(len(plan))

    before = ','.join(str(b[1]) for b in block)
    after = ','.join(str(b[1]) for b in new_block)
    actions = ','.join(sorted({e[0] for e in plan if e[0] != 'keep'})) or 'renumber'
    print("  footnote def block reconciled with the PDF text layer{0}: {1} → {2} ({3})".format(
        page_label, before, after, actions))
    return new_block, new_lines, True


def find_midpage_def_block(lines, candidate_fn, pypdf_defs):
    """A note block the OCR emitted in the MIDDLE of a page, with body text after it.

    The bottom-up block scan assumes the notes are the last thing on the page, which is true
    of a single-column page and false of a journal article's first page: there the note column
    sits beside the body, so the OCR's reading order yields "…affiliation / 1 Note / 2 Note /
    body continues…". Those lines then stay in the body forever — rendered as bare numbered
    prose, their markers pointing at whatever the renumbering happened to leave in that slot.

    Finding it needs OUTSIDE evidence, because "a couple of lines that open with a number" is
    also every numbered list in the corpus. The gate is the PDF's own text layer: a run only
    qualifies when it ascends, has at least two entries, and EVERY entry's body is recognisably
    the text the layer carries for that exact number. A numbered list matches nothing.

    Returns the run's [(line_index, number, number_str, body), …], or [].
    """
    import difflib

    if not pypdf_defs:
        return []
    by_num = {}
    for n, t in pypdf_defs:
        fp = _def_fingerprint(t)
        if len(fp) >= 12:
            by_num.setdefault(n, []).append(fp)
    if not by_num:
        return []

    runs, cur = [], []
    for idx, raw in enumerate(lines):
        stripped = raw.strip()
        if not stripped:
            continue                                  # a blank line does not end a run
        cand = candidate_fn(stripped)
        if cand is None:
            if cur:
                runs.append(cur)                      # ended by real content = mid-page
                cur = []
            continue
        cur.append((idx, *cand))
    # `cur` is deliberately NOT flushed here: a run still open at end-of-page is the ordinary
    # trailing block, which the caller's own bottom-up scan owns.

    for run in sorted(runs, key=len, reverse=True):
        nums = [n for _i, n, _s, _r in run]
        if len(run) < 2 or any(nums[k] >= nums[k + 1] for k in range(len(nums) - 1)):
            continue
        if all(
            any(difflib.SequenceMatcher(None, _def_fingerprint(body), fp, autojunk=False).ratio()
                >= _DEF_MATCH_MIN_SIMILARITY for fp in by_num.get(n, ()))
            for _i, n, _s, body in run
        ):
            return run
    return []


_ANGLE_URL_RE = re.compile(r'<[ \t]*(https?://[^>\s]+)[ \t]*>')


def autolink_angle_urls(text):
    """<https://…> autolinks → <a> tags (HTML parsers strip the bare angle form)."""
    return _ANGLE_URL_RE.sub(r'<a href="\1" target="_blank">\1</a>', text)


_BLANK_RUN_RE = re.compile(r'\n{3,}')
_HEADING_LINE_RE = re.compile(r'^(#{1,6})\s+(.+?)\s*$')
_SECTION_NUMBER_HEAD_RE = re.compile(r'^(?:\d{1,2}(?:\.\d{1,2})*\.?|[IVXLC]+\.|[A-Z]\.)\s')
_LAYER_FOLD_TABLE = str.maketrans({
    '\u2010': '-', '\u2011': '-', '\u2012': '-', '\u2013': '-', '\u2014': '-',
    '\u2018': "'", '\u2019': "'", '\u201c': '"', '\u201d': '"', '\u00a0': ' ',
})


def _fold_for_layer_match(text):
    return _WS_RUN_RE.sub(' ', text.translate(_LAYER_FOLD_TABLE)).strip()


def restore_heading_evidence_from_layer(page_md, layer_text):
    """Two things OCR does to a heading that the PDF's own text layer can undo.

    (1) It drops the printed SECTION NUMBER: "1.1. Defining Cultural Labour" arrives as
    "### Defining Cultural Labour" (tripleC c0813ca6 — every heading in the article), which
    also costs the heading its level. The number is put back when the layer prints it directly
    before that exact heading text, once on the page.

    (2) It promotes a BULLET's bold lead-in to a heading: the page prints "• False coronavirus
    news: The collective shock…" and the OCR returns "### False coronavirus news:" over a
    paragraph (5fc4aad4) — a heading that does not exist in the document. When the layer shows
    a bullet glyph directly before the heading text, the line goes back to being a list item
    and takes the paragraph under it with it.

    Both need the heading text found verbatim (dash/quote/space-folded) in the layer; anything
    less is left exactly as the OCR gave it.
    """
    if not layer_text or '#' not in page_md:
        return page_md
    layer = _fold_for_layer_match(layer_text)
    lines = page_md.split('\n')
    changed = False
    for i, line in enumerate(lines):
        m = _HEADING_LINE_RE.match(line)
        if not m:
            continue
        text = _EMPHASIS_CHARS_RE.sub('', m.group(2)).strip()
        folded = _fold_for_layer_match(text)
        if len(folded) < 6:
            continue
        if folded.endswith(':'):
            if re.search(r'[\u2022\u25cf\u25aa\u2023]\s*' + re.escape(folded), layer):
                j = i + 1
                while j < len(lines) and not lines[j].strip():
                    j += 1
                if j < len(lines) and not re.match(r'^(?:#|[-*+]\s|\d{1,3}[.)]\s|>|\||!\[|\[\^)', lines[j]):
                    lines[i] = '- ' + text + ' ' + lines[j].strip()
                    for k in range(i + 1, j + 1):
                        lines[k] = ''
                else:
                    lines[i] = '- ' + text
                changed = True
            continue
        if _SECTION_NUMBER_HEAD_RE.match(folded):
            continue
        hits = list(re.finditer(
            # Whitespace before the number, nothing else: "…/20414005.5.1.60. How to cite" is
            # the tail of a DOI, not section 5.1.60.
            r'(?:^|(?<=\s))(\d{1,2}(?:\.\d{1,2}){0,3}\.?)\s+' + re.escape(folded) + r'(?!\w)',
            layer))
        if len(hits) != 1:
            continue
        number = hits[0].group(1)
        if '.' not in number:
            continue        # a bare "3 Results" is as likely a page number or a note number
        lines[i] = m.group(1) + ' ' + number + ' ' + m.group(2)
        changed = True
    if not changed:
        return page_md
    return _BLANK_RUN_RE.sub('\n\n', '\n'.join(lines))


_LIST_NUMBERED_LINE_RE = re.compile(r'^(\d{1,2})\.\s+(.+)$')
_SUPERSCRIPT_DIGITS = str.maketrans("0123456789", "\u2070\u00b9\u00b2\u00b3\u2074\u2075\u2076\u2077\u2078\u2079")
_EMPHASIS_CHARS_RE = re.compile(r'[*_]')


def promote_list_numbered_note(page_md, layer_text):
    """A page-foot note the print itself carries inside a numbered LIST item.

    tripleC 27e44104 prints note 20 as "1. 20 BBC Online, Iain Duncan Smith criticised…" (a
    stray list number from the author's word processor). OCR reads the list number and drops
    the note number — "1. *BBC Online*, …" — so the note stayed in the body as a one-item list
    and marker 20 linked to nothing. Rewritten to the page's own note shape only when the text
    layer shows that list number, then a note number, then the same opening words, AND that
    note number is a marker on this page with no definition line of its own. Returns the page
    markdown, changed or not.
    """
    if not layer_text:
        return page_md
    lines = page_md.rstrip('\n').split('\n')
    idx = len(lines) - 1
    while idx >= 0 and not lines[idx].strip():
        idx -= 1
    if idx < 1 or lines[idx - 1].strip():
        return page_md
    m = _LIST_NUMBERED_LINE_RE.match(lines[idx])
    if not m:
        return page_md
    body = m.group(2)
    words = _EMPHASIS_CHARS_RE.sub('', body).split()[:3]
    if len(words) < 2:
        return page_md
    seam = re.search(r'(?<!\d)' + m.group(1) + r'\.\s+(\d{1,3})\s+'
                     + r'\s+'.join(re.escape(w) for w in words), layer_text)
    if not seam:
        return page_md
    num = seam.group(1)
    sup = num.translate(_SUPERSCRIPT_DIGITS)
    above = '\n'.join(lines[:idx])
    if re.search(r'(?m)^(?:\[\^' + num + r'\]:|' + sup + r'\s)', above):
        return page_md
    if re.search(r'\[\^' + num + r'\](?!:)', above):
        lines[idx] = '[^' + num + ']: ' + body
    elif re.search(r'(?<![\u2070\u00b9\u00b2\u00b3\u2074-\u2079])' + sup + r'(?![\u2070\u00b9\u00b2\u00b3\u2074-\u2079])', above):
        lines[idx] = sup + ' ' + body
    else:
        return page_md
    return '\n'.join(lines) + '\n'


_PAGE_MARKER_RE = re.compile(r'\[\^(\d{1,3})\](?!:)')


def _follow_def_renumber_in_markers(before, block, lines, ref_nums, page_label=''):
    """When the text layer renumbers a page's definitions, the page's MARKERS may carry the
    same misreading and must follow, or every one of them opens the wrong note.

    ad226741 prints notes 3-8 on its second page; the OCR read both the markers and the
    definitions as 1-6. The reconciliation correctly renumbered the definitions to 3-8 and
    left the markers at 1-6, so the page then held eight "local" numbers: markers 1-6 became
    global 3-8, definitions 3-8 became global 5-10, and four markers opened a note two places
    away from their own while two had none. The same on 1f74c7ff, one marker.

    `before` maps a definition's body to the number the OCR gave it; `block` is the reconciled
    block. A marker moves with its definition only when the move is unambiguous: no two
    markers may end on one number, and strictly MORE markers must find a definition on the
    page afterwards than before. That refuses the case the reconciliation was written for —
    deloitte's markers 1-4 are right and only the definitions were mislabelled 4, 5: moving
    marker 4 to 3 would collide with the marker 3 already there. Mutates `ref_nums`."""
    moves = {before[body]: num for _i, num, _s, body in block
             if body in before and before[body] != num}
    if not moves:
        return lines
    def_lines = {entry[0] for entry in block}
    now = {entry[1] for entry in block}
    # The page's markers, read from the BODY lines: `ref_nums` also counts a definition line's
    # own leading number, which would read as a marker already standing on the target.
    marks = {int(m.group(1)) for k, line in enumerate(lines) if k not in def_lines
             for m in _PAGE_MARKER_RE.finditer(line)}
    if not any(n in marks for n in moves):
        return lines
    moved = [moves.get(n, n) for n in sorted(marks)]
    if len(set(moved)) != len(moved):
        return lines
    if sum(1 for n in moved if n in now) <= sum(1 for n in marks if n in now):
        return lines
    out = []
    for k, line in enumerate(lines):
        if k not in def_lines:
            line = _PAGE_MARKER_RE.sub(
                lambda m: '[^{0}]'.format(moves.get(int(m.group(1)), int(m.group(1)))), line)
        out.append(line)
    print("  markers followed their renumbered definitions{0}: {1}".format(
        page_label, ', '.join('{0}→{1}'.format(a, b) for a, b in sorted(moves.items())
                              if a in marks)))
    ref_nums.difference_update(marks)
    ref_nums.update(moved)
    ref_nums.update(now)
    return out


# The most consecutive lost markers a kept numbering gap may span.
_MAX_KEPT_NUMBER_GAP = 15


def renumber_page_footnotes(page_md, global_counter, mapping_out=None, pypdf_licensed=None,
                            pypdf_defs=None, page_label='', confirmed_out=None,
                            layer_gap_nums=None, layer_gap_offset=0):
    """Renumber footnotes on a single page from local numbering to global sequential.

    `layer_gap_nums` (optional set of ints): note numbers the PDF's text layer prints as
    definitions on this page or the ones just before it, passed ONLY while the document's
    numbering has so far come through unchanged (one continuous sequence, not a per-page
    restart). A page whose lowest number then jumps past the counter has not restarted — the
    OCR lost the markers in between — and counting on from the counter would hand this page's
    markers the numbers of the notes that were lost (08a2e7a9: markers 8 and 9 dropped on one
    page, so the next page's 10-13 became 8-11 and marker "10" opened note 8). When every
    skipped number is a note the layer prints, the gap is kept.
    `layer_gap_offset`: global = printed + offset for the stretch this page continues. Zero while
    the print and the global numbering agree; a second article in one PDF, whose notes follow the
    first article's, keeps a constant offset, and a note lost there needs its slot just the same
    (7260de2a: the interview's note 3 had no slot once the first article's notes 1-5 came back).

    For "page_bottom" documents where each page restarts at [^1].
    Converts superscripts first, then maps local numbers to global ones.

    `mapping_out` (optional dict): filled with {local_number: global_number} for this page —
    the ONLY record of the print→assembled numbering, which the pypdf missing-def recovery
    needs to pair a pypdf-extracted def (print-local number) with its renumbered marker.

    `pypdf_licensed` (optional set of ints): def numbers the PDF's own text layer carries on
    THIS page (pypdf extraction). They license line-end bare-marker conversion exactly like the
    OCR def block does — for the page whose defs Mistral dropped or mis-numbered but whose
    marker survived as a bare digit ("…three lines of defence. 10", deloitte p9: footer def
    misread 9→10 and "10 Ibid." dropped, so the OCR side had nothing to license the marker;
    once converted, the marker enters the page map and pypdf recovery injects the RIGHT text).

    `pypdf_defs` (optional [(num, text), …]): the same page's definitions WITH their bodies,
    used by repair_page_def_numbers to re-derive the numbering when the OCR block contradicts
    itself (a two-column note block read out of order and mis-labelled).

    Returns (processed_md, new_global_counter).
    """
    # Convert OCR's varied footnote-marker renderings to [^N] — shared per-page converter
    page_md = convert_inline_footnote_markers(page_md)

    # Convert "N. text" / "N Text" definitions at the page bottom into "[^N]: text".
    ref_nums = set(int(m.group(1)) for m in re.finditer(r'\[\^(\d+)\]', page_md))
    lines = page_md.split('\n')

    def _def_candidate(stripped):
        """(int_num, num_str, rest) if the line opens a footnote definition, else None."""
        # Converted-superscript def: Mistral rendered the page-bottom note NUMBER as a superscript
        # ("¹². For a more…"), which convert_inline_footnote_markers above already turned into a
        # leading "[^12]." / "[^12] ". Recognise that so those defs aren't stranded in the body as
        # inline-ref-looking text (ad752a46: notes 10-13 on the superscript-numbered pages).
        m = re.match(r'^\[\^(\d{1,3})\]\.?\s+(\S.+)', stripped)
        if m:
            return int(m.group(1)), m.group(1), m.group(2)
        # GLUED converted-superscript def: "¹Senate Education…" (no space after the superscript)
        # converts to "[^1]Senate…" — without this the def fails every candidate shape, strands
        # in the BODY as a paragraph whose leading [^1] renders as an in-text ref, and the pypdf
        # recovery then appends a colon-form DUPLICATE at the doc end (deloitte p5, defs 1-4).
        # Line-start [^N] glued to text is def-shaped everywhere in this pipeline (an inline ref
        # glues to the PRECEDING word); the ascending-run + ref-overlap licensing still gates it.
        m = re.match(r'^\[\^(\d{1,3})\]([A-Za-z\d"\'(*“‘„«»].+)', stripped)
        if m:
            return int(m.group(1)), m.group(1), m.group(2)
        # Bracket-form def: "[17] Mackenzie Owen 2002." — Mistral renders some page-bottom notes
        # with the number in square brackets. convert_inline_footnote_markers converts the INLINE
        # [17] refs but leaves line-start brackets, so without this the body refs get renumbered
        # while their defs stay literal "[17] …" paragraphs stranded in the body (3f202e8f p20:
        # the [^N] markers linked to nothing and the defs rendered as in-text <p> nodes). The
        # ascending-run + ref-overlap gate below still protects a numbered [N] bibliography list.
        m = re.match(r'^\[(\d{1,3})\]\.?\s+(\S.+)', stripped)
        if m:
            return int(m.group(1)), m.group(1), m.group(2)
        m = re.match(r'^(\d{1,3})\.?\s+(\S.+)', stripped)
        if not m:
            return None
        num, rest = m.group(1), m.group(2)
        has_period = stripped[len(num)] == '.'
        if has_period or re.match(r'(?:[A-Z‘“„«»\'"]|' + DEF_URL_OPENER + r')', rest):
            return int(num), num, rest
        return None

    # A journal article's FIRST page prints its notes in the left column BESIDE the body, not
    # under it, so the OCR's linear reading order drops the note block into the MIDDLE of the
    # page — where the bottom-up scan below can never see it. On the Anand article that lost
    # note 1 outright (it stayed in the body as the prose line "1 Shahul Hameed Mattumannil,
    # 'The Left Approach…'") and, because the whole apparatus is then renumbered around the
    # hole, shifted EVERY later note one place against the printed article. Lift the block to
    # the foot of the page and let the normal path have it. Gated on the text layer agreeing
    # note-for-note, and only for a page with no bottom block at all.
    # TWO notes on ONE line: the OCR ran the next definition onto the end of this one
    # ("…(ACOSS Paper No 180, …, August 2011). [^106]Australian Council of Social Service…").
    # It costs the swallowed note its definition outright, and it also makes the surviving one
    # unrepairable — the extra text drags its similarity against the text layer below the floor,
    # which is how "Is Job Service Australia" kept the printed "Job Services Australia" out.
    # Split only on the NEXT consecutive number followed by a definition-shaped opener: a note
    # that merely mentions another ("see n 106") carries no converted marker, and a genuine run
    # is consecutive by construction.
    _split_lines = []
    for _line in lines:
        _cand = _def_candidate(_line.strip())
        _did = False
        if _cand:
            _own = _cand[0]
            # Skip the line's OWN leading marker — the glued one is always further in.
            _at = next((m for m in re.finditer(
                r'\[\^(\d{1,3})\]\s*(?=["\'‘“(]?[A-Z]|' + DEF_URL_OPENER + r')', _line)
                if m.start() > 0 and int(m.group(1)) == _own + 1), None)
            if _at:
                _head = _line[:_at.start()].rstrip()
                _tail = _line[_at.start():].strip()
                if _def_candidate(_tail):
                    _split_lines.extend([_head, _tail])
                    _did = True
                    print("  glued footnote definitions split{0}: [^{1}] had [^{2}] run onto "
                          "the end of it".format(page_label, _own, _at.group(1)))
        if not _did:
            _split_lines.append(_line)
    lines = _split_lines

    _last = next((l.strip() for l in reversed(lines) if l.strip()), '')
    if pypdf_defs and (not _last or _def_candidate(_last) is None):
        midpage = find_midpage_def_block(lines, _def_candidate, pypdf_defs)
        if midpage:
            moved = {idx for idx, _n, _s, _r in midpage}
            kept = [l for k, l in enumerate(lines) if k not in moved]
            tail = []
            for idx, _n, _s, _r in midpage:
                tail.extend(['', lines[idx]])
            lines = kept + tail
            print(f"  note block found mid-page and moved to the page foot{page_label}: "
                  f"{','.join(str(n) for _i, n, _s, _r in midpage)}")

    # Collect the trailing contiguous block of definition candidates (skip blank lines /
    # page-number anchors), bottom-up, then flip to page order.
    block = []
    i = len(lines) - 1
    while i >= 0:
        stripped = lines[i].strip()
        if not stripped or re.match(r'^<a class="pageNumber"', stripped):
            i -= 1
            continue
        cand = _def_candidate(stripped)
        if cand is None:
            break
        block.append((i, *cand))
        i -= 1
    block.reverse()
    # A numbered BODY paragraph standing right above the note block reads as a definition too
    # ("2. The need to account for…", "3. The attempt by the government…" — a9170df8 p5, an
    # enumerated argument) and joined the block, so both paragraphs left the body as notes 2
    # and 3 and were dropped against the real ones. What gives them away is that they carry
    # the markers OF the notes below them: a note does not cite the notes printed after it on
    # its own page. Such an entry, and anything above it, is body.
    _block_nums = [entry[1] for entry in block]
    _cut = 0
    for k, entry in enumerate(block):
        _later = set(_block_nums[k + 1:])
        _cites = {int(n) for n in re.findall(r'\[\^(\d{1,3})\]', entry[3])}
        if _cites & _later:
            _cut = k + 1
    # Its siblings follow it: the next numbered paragraph ("3.") carries no marker, but its
    # number neither continues into the notes (3, then 9) nor is cited anywhere on the page.
    if _cut:
        _cited_here = {int(n) for n in re.findall(r'\[\^(\d{1,3})\](?!:)', '\n'.join(
            l for k, l in enumerate(lines) if k not in {entry[0] for entry in block}))}
        while (_cut < len(block) - 1 and block[_cut + 1][1] - block[_cut][1] > 1
               and block[_cut][1] not in _cited_here):
            _cut += 1
    if _cut:
        print("  numbered body paragraph(s) kept out of the note block{0}: {1}".format(
            page_label, ','.join(str(entry[1]) for entry in block[:_cut])))
        block = block[_cut:]
    # A numbered LIST ending the page body sits directly on the note block: "1. Formulas …
    # 15. Customer Business Information" then "¹⁸ Robert Prey and I…" (4a3c5998 p9). The whole
    # stack ascends, the 18 overlaps the page's marker, and every list item left the body as a
    # note nobody points to. A note block's numbers run on — a dropped note leaves a gap of two,
    # not three — so a jump wider than that ends the block, and what stands above the jump is
    # body unless the body cites one of its numbers.
    _bnums = [entry[1] for entry in block]
    if len(_bnums) >= 2 and all(_bnums[k] < _bnums[k + 1] for k in range(len(_bnums) - 1)):
        _breaks = [k + 1 for k in range(len(_bnums) - 1) if _bnums[k + 1] - _bnums[k] > 2]
        if _breaks:
            _block_lines = {entry[0] for entry in block}
            _cited_here = {int(n) for n in re.findall(r'\[\^(\d{1,3})\](?!:)', '\n'.join(
                l for k, l in enumerate(lines) if k not in _block_lines))}
            _start = 0
            for b in _breaks:
                if not any(n in _cited_here for n in _bnums[_start:b]):
                    _start = b
                else:
                    break
            if _start:
                print("  numbered list kept out of the note block{0}: {1}..{2}".format(
                    page_label, _bnums[0], _bnums[_start - 1]))
                block = block[_start:]

    # Before anything trusts these numbers: a block that repeats or descends is the OCR
    # contradicting itself, and the PDF's own text layer can say which body is which note.
    _repaired = False
    if block:
        block, _repaired = repair_page_def_numbers(block, pypdf_defs, page_label)

    # ...and a block that is internally consistent can still be wrong, note for note, when
    # the OCR could not read the print at all. That needs the whole block compared with the
    # text layer's, not each definition with the number its own (mis)numbering points at.
    # Never stacked on top of a repair: two rewrites of one block, on two different models of
    # what the layer's own order means, is a fresh way to collide.
    confirmed_local = set()
    if block and not _repaired:
        _in_block = {entry[0] for entry in block}
        _stray = [(c[0], c[2]) for c in (
            _def_candidate(l.strip()) for k, l in enumerate(lines) if k not in _in_block) if c]
        _before = {entry[3]: entry[1] for entry in block}
        block, lines, _reconciled = reconcile_page_defs_with_pypdf(
            block, lines, pypdf_defs, ref_nums, page_label, confirmed_out=confirmed_local,
            stray_defs=_stray)
        if _reconciled:
            lines = _follow_def_renumber_in_markers(_before, block, lines, ref_nums, page_label)

    # A trailing run of STRICTLY ASCENDING numbers that overlaps this page's in-text refs is
    # unambiguously a page-bottom footnote block -- convert the WHOLE run, even numbers whose own
    # ref sits on the previous/next page (the OCR routinely splits a ref from its def across the
    # page turn; the old "stop at the first number not referenced on THIS page" rule dropped every
    # def above that break -- a 78-87 block where only 79/81/83/84/86 were referenced here leaked
    # all ten as body paragraphs). The ascending run + a ref overlap keeps a stray numbered list
    # (no matching footnote refs) from being mistaken for definitions.
    nums = [b[1] for b in block]
    ascending = len(nums) >= 2 and all(nums[k] < nums[k + 1] for k in range(len(nums) - 1))

    # BARE-marker recovery: on a messy page the OCR drops the superscript STYLE entirely and the
    # marker survives as a plain trailing number — "…seventeenth century'. 11" (3f202e8f p17,
    # where the page had defs 9/10/11 but ZERO detectable refs, so the block failed the licensing
    # test below and every def rendered as an in-text paragraph). A bare number at a LINE END,
    # directly after sentence-closing punctuation, that equals one of the trailing block's numbers
    # is that note's marker: convert it to [^N]. Gated hard — the number must be in the ascending
    # def block AND not already a converted ref, so years/counts in running prose never convert.
    licensed_bare = set(nums) if ascending else set()
    licensed_bare |= set(pypdf_licensed or ())
    if licensed_bare:
        bound = block[0][0] if (block and ascending) else len(lines)
        # Markers the BODY already carries — not ref_nums, which also counts the note lines'
        # own leading [^N]: a note the page repair put back in superscript form ("⁶¹ Translation
        # from German…", 820fe235) made its number look already marked, so its bare marker
        # ('race'" 61) was never converted.
        body_refs = {int(n) for li in range(bound) if not lines[li].lstrip().startswith('[^')
                     for n in re.findall(r'\[\^(\d+)\]', lines[li])}
        for li in range(bound):
            if lines[li].lstrip().startswith('[^'):
                continue                            # a def line itself, not body carrying a marker
            m = re.search(r"[.!?]['’”\"]?\s+(\d{1,3})\s*$", lines[li])
            if m and int(m.group(1)) in licensed_bare and int(m.group(1)) not in body_refs:
                lines[li] = lines[li][:m.start(1)] + f'[^{m.group(1)}]'
                ref_nums.add(int(m.group(1)))
                body_refs.add(int(m.group(1)))
        # …and a licensed number standing on a CLOSING QUOTE, wherever in the line: the marker of
        # a quoted translation, printed before the page reference that follows it — 'the human
        # being disappears"50.', "'master race'\"52 (Anders 2001, 277)", 'Da-sein" 64 (61-62)'
        # (820fe235, four notes unlinked on two pages). The general converter wants a capital
        # after the number and no space before it. Here the page's own note block vouches for
        # the number, and it must stand in exactly ONE such place on the page.
        for n in sorted(licensed_bare - body_refs):
            quoted = re.compile(r'''(?<=[A-Za-z.,;:!?'’])["”’] ?(''' + str(n)
                                + r''')(?=[\s.,;:)]|$)''')
            sites = [(li, m) for li in range(bound)
                     if not lines[li].lstrip().startswith('[^')
                     for m in quoted.finditer(lines[li])]
            if len(sites) != 1:
                continue
            li, m = sites[0]
            lines[li] = lines[li][:m.start(1)].rstrip(' ') + f'[^{n}]' + lines[li][m.end(1):]
            ref_nums.add(n)

    # CONSTANT-OFFSET rekey: the fetch-time chunk renumberer (renumber_chunk_footnotes) shifts
    # [^N] forms and LINE-START [N] defs by the segment offset but NOT inline [N] refs — so a
    # cached response can carry defs "[241] Thompson…/[242] Shapin…" whose in-text markers still
    # read [65]/[66] (3f202e8f p176; p92 and p246 same, offsets 176/309). The block then shares
    # no numbers with the page's refs and every def strands in the body. When the ascending
    # block aligns with the page's HIGHEST refs at one constant offset (>=10 — small diffs are
    # OCR misreads, not segment offsets), rekey the defs back to the ref numbers.
    if ascending and not any(n in ref_nums for n in nums) and len(ref_nums) >= len(nums):
        tail = sorted(ref_nums)[-len(nums):]
        diffs = {n - r for n, r in zip(nums, tail)}
        if len(diffs) == 1 and next(iter(diffs)) >= 10:
            block = [(idx, r, str(r), rest) for (idx, _n, _s, rest), r in zip(block, tail)]
            nums = tail

    convert_all = ascending and any(n in ref_nums for n in nums)

    if convert_all:
        for idx, _n, num_str, rest in block:
            leading = len(lines[idx]) - len(lines[idx].lstrip())
            lines[idx] = ' ' * leading + f'[^{num_str}]: {rest}'
    elif ref_nums:
        # Conservative fallback (original behaviour): bottom-up, convert only numbers referenced
        # on this page, stopping at the first that isn't.
        for idx, n, num_str, rest in reversed(block):
            if n not in ref_nums:
                break
            leading = len(lines[idx]) - len(lines[idx].lstrip())
            lines[idx] = ' ' * leading + f'[^{num_str}]: {rest}'
    page_md = '\n'.join(lines)

    # Collect this page's unique local footnote numbers, LOWEST FIRST. The print numbering IS
    # the reading order; first-appearance order is not. A note whose marker sits on the previous
    # page contributes only its DEFINITION here, and that definition comes after every body
    # marker on the page — so note 3, defined at the foot of a page whose body carries markers
    # 4-9, was assigned a global number above all of them and the definition list came out
    # interleaved. This was never anand-specific: switching to numeric order took six other
    # page_bottom fixtures from 1-7 out-of-order definitions each to zero (3f202e8f 7, ca74000e
    # and 1abb31d5 4, 21696c70 and 1ee13ed9 2, bedjaoui 1), and changed nothing else about them.
    local_numbers = sorted({m.group(1) for m in re.finditer(r'\[\^(\d+)\]', page_md)}, key=int)

    if not local_numbers:
        return page_md, global_counter

    # Build mapping: local number → global sequential number
    local_to_global = {}
    for local_num in local_numbers:
        _n = int(local_num) + layer_gap_offset
        if (layer_gap_nums and global_counter < _n <= global_counter + _MAX_KEPT_NUMBER_GAP
                and all(k - layer_gap_offset in layer_gap_nums for k in range(global_counter, _n))):
            print(f"  Footnote numbering{page_label}: kept the gap "
                  f"{global_counter}..{_n - 1} — the PDF prints those notes, the OCR lost "
                  f"their markers")
            global_counter = _n
        local_to_global[local_num] = str(global_counter)
        # The offset this page actually runs at from here: once a number was closed up, the
        # numbers after it on the page must not read that close-up as a gap of their own.
        layer_gap_offset = global_counter - int(local_num)
        global_counter += 1
    if mapping_out is not None:
        mapping_out.update({int(k): int(v) for k, v in local_to_global.items()})
    if confirmed_out is not None and confirmed_local:
        confirmed_out.update(int(local_to_global[str(n)]) for n in confirmed_local
                             if str(n) in local_to_global)

    # Single-pass replacement using a callback
    def replace_local(m):
        local_num = m.group(1)
        return f'[^{local_to_global[local_num]}]'

    page_md = re.sub(r'\[\^(\d+)\]', replace_local, page_md)

    return page_md, global_counter


_NOT_INSIDE_NOTES_RE = re.compile(
    r'(?m)^(?:#{1,6}[ \t]+\S|(?:\*\*)?(?:Abstract|Keywords?|Zusammenfassung|R[ée]sum[ée]|Resumen)\b)')


def split_body_and_footnotes(md):
    """Split a page's markdown into body text and footnote definitions.

    Footnote definitions start with [^N] at the beginning of a line.
    Returns (body, footnotes) where footnotes may be empty string.
    """
    # "<" too: a note that is only an angle-bracketed URL ("[^5]: <https://…/87.pdf>.") opens
    # with it. Left out, that note stayed in the BODY while the rest of its page's notes were
    # collected, and the Footnotes heading landed mid-article in front of it (9d0400c9).
    # …and the German / French opening quotes: a page whose first notes are quotations in the
    # original ("20 „Wo Abhörapparate…") kept those four in the body, and the Footnotes heading
    # cut section 3.2 in half in front of them (820fe235).
    # A page's notes are its LAST thing. A numbered line with a heading, or the abstract, still
    # to come after it is not the start of them: it is the affiliation block under the author
    # line ("¹Department of Culture and Media Studies…"), and cutting there carried the
    # abstract, the keywords and the whole first page of the introduction off to the end of
    # the article with the notes (024de307).
    floor = 0
    for barrier in _NOT_INSIDE_NOTES_RE.finditer(md):
        floor = barrier.start()
    match = re.compile(r'^\[\^\d+\]\s*:?\s*[A-Za-z\d"\'(*<\u201c\u2018\u201e\u00ab\u00bb]',
                       re.MULTILINE).search(md, floor)
    if not match:
        return md, ""

    body = md[:match.start()].rstrip()
    footnotes = md[match.start():]

    # Move any <a class="pageNumber"> anchor from footnotes back to body
    page_anchor = re.search(r'\s*<a class="pageNumber"[^>]*></a>', footnotes)
    if page_anchor:
        body = body + page_anchor.group(0)
        footnotes = footnotes[:page_anchor.start()] + footnotes[page_anchor.end():]

    return body, footnotes


def is_page_number_header(header_text):
    """Check if a header line is just a page number."""
    if not header_text:
        return False
    return bool(re.match(r'^\d+$', header_text.strip()))


# Masthead / publication chrome in a page header: a journal citation locator ("1(1): 1-52"),
# an ISSN / ISBN / DOI, a URL, or the "Short title | Authors" running-head form (the same ' | '
# signal the pypdf def scan already treats as page chrome). None is ever a section divider.
_HEADER_CHROME_RE = re.compile(
    r'\b\d{1,4}\s*\(\s*\d{1,4}\s*\)\s*:'            # vol(issue): pages
    r'|\b(?:ISSN|ISBN|DOI)\b'
    r'|https?://|www\.'
    r'| \| '
    # The typesetter's production SLUG, printed outside the trim on proofs and archive scans:
    # "Name /yal05/27282_u01 01/27/06 10:26AM Plate # 0-Composite". Its file part changes per
    # chapter file (u00, u01 …), so each variant sits under the running-header repeat bar and
    # was injected as a heading at every chapter (the-wealth-of-networks). The date+time stamp
    # is the generic tell — no section title carries one.
    r'|\b\d{1,2}/\d{1,2}/\d{2,4}\s+\d{1,2}:\d{2}\s*[AP]M\b'
    # …and its companion sequence line "pg 10 # 10" (printer's page / signature counter).
    r'|^pg\s+\d+\s*#'
    # The endnotes' recto running head "Notes to Pages 364–381": its page range changes on every
    # page, so it never repeats and was injected as a heading inside the notes.
    r'|^notes\s+to\s+pages?\s+\d',
    re.IGNORECASE)


# A page-opening line carrying a page number at either end: "56 The Networked Information
# Economy" (verso: folio + part title) or "A Moment of Opportunity and Challenge 9" (recto), in
# either plain or '#' form. The OCR sometimes reads the folio "108" as "10.8".
FOLIO_LEAD_RE = re.compile(r'^(?:#{1,6}[ \t]+)?(\d{1,4}(?:\.\d)?)[ \t]+(\S[^\n]{1,90})$')
FOLIO_TRAIL_RE = re.compile(r'^(?:#{1,6}[ \t]+)?(\S[^\n]{1,90}?)[ \t]+(\d{1,4})$')


def page_opening_folio(md):
    """(folio, title_text) when the page's first non-empty line is a number + short title, else
    None. Title text ending like a sentence or a list item (".", ",", ";", ":") is never a
    running head — that is prose or an index entry ("blood donation, 93")."""
    for line in (md or '').split('\n'):
        line = line.strip()
        if not line:
            continue
        m = FOLIO_LEAD_RE.match(line)
        if m:
            folio, text = int(m.group(1).replace('.', '')), m.group(2)
        else:
            m = FOLIO_TRAIL_RE.match(line)
            if not m:
                return None
            folio, text = int(m.group(2)), m.group(1)
        if text.rstrip().endswith(('.', ',', ';', ':', '?', '!')):
            return None
        return folio, text
    return None


def running_head_folio_offset(pages):
    """The document's folio offset (printed page number − page index) as witnessed by page-OPENING
    lines that carry a number, or None when no single offset dominates.

    Books that print the folio IN the running head (verso "56 The Networked Information
    Economy", recto "Some Basic Economics… 49") defeat every text-based running-header check:
    the number makes each occurrence unique, so neither the header repeat threshold nor the
    seen-heading dedupe fires, and when the OCR set the line as '## 56 The Networked…' it became
    a heading on every other page (the-wealth-of-networks: 40 of them). The number itself is the
    evidence — a line whose number IS this page's folio is the running head. Requiring one
    offset to dominate is what keeps a chapter opening "# 1 Introduction" (whose 1 is a chapter
    number, at an unrelated offset) and numbered prose out of it.
    """
    offsets = {}
    total = 0
    for i, page in enumerate(pages):
        hit = page_opening_folio(page.get('markdown', ''))
        if hit:
            total += 1
            off = hit[0] - i
            offsets[off] = offsets.get(off, 0) + 1
    if not offsets:
        return None
    off, n = max(offsets.items(), key=lambda kv: kv[1])
    if n >= 5 and n >= 0.6 * total:
        return off
    return None


def _running_head_key(text):
    return re.sub(r'\s+', ' ', re.sub(r'^#{1,6}[ \t]+', '', text or '')).strip().lower()


def running_head_texts(pages, folio_offset):
    """{running-head text (lower-cased) → set of folio parities} for every text witnessed at
    least twice as a page-opening line carrying that page's own folio ("6 Introduction" on
    verso pages → {'introduction': {0}}). The vocabulary for spotting the same head on a page
    where the OCR DROPPED the folio — see strip_folioless_running_head."""
    if folio_offset is None:
        return {}
    seen = {}
    for i, page in enumerate(pages):
        hit = page_opening_folio(page.get('markdown', ''))
        if hit and hit[0] == i + folio_offset:
            seen.setdefault(_running_head_key(hit[1]), []).append((i + folio_offset) % 2)
    return {k: set(v) for k, v in seen.items() if len(v) >= 2}


def strip_folioless_running_head(md, page_idx, folio_offset, head_texts, already_heading):
    """Remove a page-opening line that is a known running head whose folio the OCR dropped.

    the-wealth-of-networks p.13 opens "## Introduction" and p.321 "# The Political Economy of
    Property and Commons" — verso heads printed elsewhere as "6 Introduction", "132 The Political
    Economy…", here with the number lost, so neither the folio rule nor the exact seen-heading
    dedupe ("Part Two The Political Economy…" is what the body actually printed) catches them.
    Stripped only when the text is a witnessed head ON THIS PAGE'S SIDE (folio parity) AND
    `already_heading(text)` says the body has already carried it as (part of) a heading — so a
    book whose chapter 1 is titled "Introduction", with the same running head, keeps the real
    chapter opening: at that point nothing earlier contains it.
    """
    if not head_texts or folio_offset is None:
        return md, False
    first = (md or '').lstrip().split('\n', 1)[0].strip()
    if not first or len(first) > 100:
        return md, False
    key = _running_head_key(first)
    parities = head_texts.get(key)
    if not parities or (page_idx + folio_offset) % 2 not in parities:
        return md, False
    if not already_heading(re.sub(r'^#{1,6}[ \t]+', '', first).strip()):
        return md, False
    return re.sub(r'^\s*[^\n]*\n?', '', md, count=1), True


def strip_running_head_folio_line(md, page_idx, folio_offset):
    """Remove the page's opening line when its number is exactly this page's folio — a running
    head with its folio, or the folio standing alone ('## 319', when the OCR dropped the head's
    text but kept its number as a heading)."""
    if folio_offset is None:
        return md, False
    expected = page_idx + folio_offset
    hit = page_opening_folio(md)
    if hit and hit[0] == expected:
        return re.sub(r'^\s*[^\n]*\n?', '', md, count=1), True
    first = (md or '').lstrip().split('\n', 1)[0].strip()
    m = re.fullmatch(r'(?:#{1,6}[ \t]+)?(\d{1,4})', first)
    if m and int(m.group(1)) == expected:
        return re.sub(r'^\s*[^\n]*\n?', '', md, count=1), True
    return md, False


# A lower-case roman numeral standing alone: a front-matter folio. Lower case only — an upper-case
# "II" / "IV" can be a real part or chapter divider.
_ROMAN_FOLIO_RE = re.compile(r'^(?=[ivxlcdm])m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})$')


def extract_section_name(header_text):
    """Extract a clean section name from a header, stripping page numbers."""
    if not header_text:
        return None
    stripped = header_text.strip()
    # Pure page number — not a section. Front matter is foliated in lower-case roman numerals,
    # and a verso header "xxxiv / The Black Panthers Speak" otherwise yields "xxxiv" as a section
    # name that no other page repeats, injected as a heading in the middle of the Introduction.
    if re.match(r'^\d+$', stripped) or _ROMAN_FOLIO_RE.match(stripped):
        return None
    # Journal CHROME is never a section name: the masthead citation line
    # ("tripleC 1(1): 1-52, 2003"), an ISSN/ISBN/DOI line, or a bare URL. This is not just
    # cosmetic — a chrome line that slips the running-header repeat threshold gets INJECTED
    # into the body as an h1 (7fa30289's masthead appeared on 15 of 39 header-bearing pages,
    # a hair under the 40% bar, and landed mid-paragraph as "# tripleC 1(1): 1-52,").
    if _HEADER_CHROME_RE.search(stripped):
        return None
    # Strip trailing page number (e.g. "Introduction 35")
    cleaned = re.sub(r'\s+\d+$', '', stripped)
    # Strip leading page number (e.g. "42 Some Title")
    cleaned = re.sub(r'^\d+\s+', '', cleaned)
    # A name left dangling on a comma/semicolon is the truncated remains of such a line, not a
    # heading — real section titles do not end mid-list.
    if cleaned.endswith((',', ';')):
        return None
    if cleaned:
        return cleaned
    return None


# A line that OPENS a footnote definition — never the continuation of the paragraph above it, so
# the page-break rejoiner must not swallow it. The superscript-LETTER form is Mistral's rendering
# of a superscript digit it could not resolve; it counts as lowercase, so without this guard a
# stranded def got glued onto the tail of the previous definition (7fa30289 fn 9 onto fn 3).
_DEF_OPENER_LINE_RE = re.compile(
    r'^\s*(?:\[\^\d+\][:.]?\s|[¹²³⁰-⁹]\s|\^\d{1,3}\s'
    r'|[ᵃᵇᶜᵈᵉᶠᵍʰⁱʲᵏˡᵐⁿᵒᵖʳˢᵗᵘᵛʷˣʸᶻ]\s)')


# --------------------------------------------------------------------------------------------
# "Is this line HALF of a sentence?" — one vocabulary, two consumers (the page-break rejoiner
# below and assembly's sentence-interrupting-box relocator).
# --------------------------------------------------------------------------------------------

# Words a sentence CANNOT end on. A paragraph ending on one of these — or on a comma/dash, a
# possessive, or a hyphenated compound — is VISIBLY unfinished, which is the only real evidence
# that what follows it is a continuation. A paragraph ending on a CONTENT word is a complete line
# that merely lacks a full stop, and journal front matter is full of them: "Keywords: …, digital
# socialism", a byline ("Doctoral researcher Birkbeck, University of London"), a table caption
# ("Table 2.4: Discourse elements of the scientific article"), an epigraph attribution ("—JOHN
# DEWEY, The Public and Its Problems"). Without this test the box relocator fired on 19 such lines
# across the fixture corpus, and every firing was a double corruption: the front-matter line was
# glued to a page-break continuation belonging to a paragraph three slots down (tripleC's keyword
# list swallowed the whole opening of the next page), and the real body section in between was
# moved out of document order.
_OPEN_TAIL_WORDS = frozenset("""
a an the this that these those each every either neither both all some any no such another other
its their his her our your my whose who whom which what
of to in on at by for with from into onto upon over under between among amongst through during
before after above below across behind beyond within without against about around toward towards
per via than as like
and or but nor yet so because although though while whereas whether if unless until since when
where how why
is are was were be been being am has have had having do does did will would shall should can
could may might must
one two three several few many most more less fewer much first second third
not also very only just even still thus hence
""".split())

# Front matter / captions / locators that end on a content word by DESIGN — never half a sentence.
_LABEL_PARA_RE = re.compile(
    r'(?i)^(?:abstract|key\s*words?|received|accepted|revised|published|date of publication'
    r'|available online|corresponding author|correspondence|e-?mail|doi|issn|isbn'
    r'|(?:table|figure|fig\.|box|chart|scheme|plate)\s+[\dIVXivx]|https?://|www\.)')

# Page chrome: a bare/dashed page number, a "Page 7" line, a document-control code
# ("NAC/CONF.5/S2."), or the page-number anchor.
_CHROME_LINE_RE = re.compile(
    r'^(?:[-–—\s]*\d{1,4}[-–—\s]*|[Pp]age\s+\d{1,4}\.?'
    r'|[A-Z][A-Z0-9]*(?:[/.][A-Z0-9]+)+\.?'
    r'|<a class="pageNumber"[^>]*></a>)$')

_TAIL_WORD_RE = re.compile(r"([A-Za-z][A-Za-z'’\-]*)[)\"'”’\]]*$")

# The tail's terminal quote/bracket is only sentence-FINAL when real punctuation precedes it:
# 'concepts such as "gold open access"' continues on the next page, '…is nonsense."' does not.
_QUOTED_SENTENCE_END_RE = re.compile(r'[.!?][)"\'”’\]]+$')


def is_page_chrome(text):
    """Is every line of `text` page chrome (a page number / locator), i.e. nothing a sentence
    could be part of?"""
    lines = [l.strip() for l in (text or '').strip().split('\n') if l.strip()]
    return bool(lines) and all(_CHROME_LINE_RE.match(l) for l in lines)


def tail_is_mid_sentence(prev):
    """Is `prev` the FIRST HALF of a sentence the print layout cut in two?"""
    t = re.sub(r'<[^>]+>', '', prev or '').rstrip()
    if t.endswith((',', '–', '—', '-')):
        return True
    m = _TAIL_WORD_RE.search(t)
    if not m:
        return False
    w = m.group(1).lower()
    if w in _OPEN_TAIL_WORDS or w.endswith(("'s", "’s")):
        return True
    return '-' in w.strip('-')                  # a hyphenated compound ("Many long-distance")


def is_label_line(text):
    """A front-matter label / caption / locator paragraph ("Keywords: …", "Table 3: …",
    "Corresponding author:") — it ends on a content word by design, so it is never half a
    sentence however long it runs."""
    return bool(_LABEL_PARA_RE.match((text or '').strip()))


def is_join_barrier(line):
    """A SHORT line that physically sits between two halves of a sentence while belonging to
    neither: the page's own chrome or a front-matter label. The page-1 footer tripleC prints
    ("Date of Publication: 29 May 2017") lands between a paragraph and its continuation on the
    next page — as a join TARGET it ends in a digit, so the rejoiner happily glued the next
    page's opening onto the footer."""
    s = (line or '').strip()
    return bool(s) and len(s) <= 120 and (is_page_chrome(s) or is_label_line(s))


_WORD_TOKEN_RE = re.compile(r"[A-Za-z][A-Za-z'’]*")


def _glues_into_one_word(frag, cont, vocabulary):
    """Was a WORD split across the page break with its hyphen lost in OCR ("…through 2) cul" +
    "tural imperialism…")? Evidence, not a guess: the document itself is the dictionary — the
    glued form has to occur elsewhere in it as a word, and the dangling fragment must occur
    nowhere else on its own (its ONE occurrence being the dangling half itself). Without both,
    joining with a space is the safe answer — a space wrongly inserted is a typo, two real words
    wrongly fused ("the data" + "collected") is a corrupted sentence."""
    fm = re.search(r"([A-Za-z]{1,4})$", frag)
    if not fm or not frag.endswith(fm.group(1)) or not fm.group(1).islower():
        return False
    piece = fm.group(1)
    cm = _WORD_TOKEN_RE.match(cont)
    if not cm:
        return False
    joined = (piece + cm.group(0)).lower()
    return vocabulary.get(joined, 0) >= 1 and vocabulary.get(piece.lower(), 0) <= 1


def continues_across_break(prev, nxt):
    """Is `nxt` the second half of the sentence `prev` leaves open? `prev` stops without
    sentence punctuation (a trailing [^N] marker is not a closing ']') and `nxt` opens
    lower-case. This is the ONE definition: rejoin_page_breaks glues on it, and the geometry
    blockquote pass (which runs BEFORE the rejoin) refuses to wrap such a fragment, because a
    hanging-indent list item carried over a page break is an indented run too, and once wrapped
    as '> …' the rejoin can no longer see it (7fa30289: "…The assignment of" / "domain names
    (such as microsoft.com) has been commodified…")."""
    prev = (prev or '').rstrip()
    nxt = (nxt or '').strip()
    if not nxt or len(prev) <= 20:
        return False
    tail = re.sub(r'\[\^\d+\]\s*$', '', prev).rstrip()
    quote_final = (tail.endswith(('"', "'", '”', '’'))
                   and _QUOTED_SENTENCE_END_RE.search(tail))
    return bool(not tail.endswith(('.', '!', '?', ':', ';', ')', ']', '---'))
                and (not tail.endswith(('"', "'", '”', '’')) or not quote_final)
                and nxt[0].islower()
                and not nxt.startswith('#')
                and not _DEF_OPENER_LINE_RE.match(nxt))


_DEF_LINE_START_RE = re.compile(r'^\[\^\d+\]:')


def _lift_defs_out_of_split_sentences(lines):
    """A definition standing between the two halves of a sentence that runs over a page break
    leaves the flow for the end of the text, so the halves can be joined. A note added at the
    foot of a page (a band re-read, a layer recovery) sits after the page's last paragraph — and
    when that paragraph stops mid-sentence ("…physiology, psychology,") the join glued the next
    page's half ("psychoanalysis, anthropology, …") onto the NOTE, and the '## Footnotes' heading,
    inserted before the first definition, split the article there (a88ce579, 2026-11-30). Moves
    only that exact shape: unfinished body line, a run of definitions, then a line that
    continues the body line (the one continues_across_break definition)."""
    moved = []
    i = 0
    while i < len(lines):
        body = lines[i].rstrip()
        if not body or _DEF_LINE_START_RE.match(body) or body.startswith(('#', '|', '!')):
            i += 1
            continue
        j, run = i + 1, []
        while j < len(lines) and (not lines[j].strip() or _DEF_LINE_START_RE.match(lines[j])):
            if lines[j].strip():
                run.append(j)
            j += 1
        # Refused when the line above is not running prose, when the run is a whole note block
        # rather than a page's few notes, or when the LAST note is itself unfinished — then the
        # lower-case line is that note's own continuation over the page turn (pua-encoded-digits:
        # a Keywords line, notes 1-30, then the rest of note 30). A note ending in a bare URL is
        # not unfinished prose (a88ce579 note 1 ends ".../synonymes/travail").
        last_note = re.sub(r'^\[\^\d+\]:\s*', '', lines[run[-1]]) if run else ''
        note_open = (continues_across_break(last_note, lines[j]) if j < len(lines) else False) \
            and not re.search(r'(?:https?://|www\.)\S+$', last_note.rstrip())
        prose = len(body) >= 120 or '. ' in body        # a sentence, not a label line
        if (run and len(run) <= 3 and prose and j < len(lines)
                and continues_across_break(body, lines[j]) and not note_open):
            moved.extend(lines[k] for k in run)
            lines[i + 1:j] = ['']
            print(f"  page-break sentence: lifted {len(run)} note definition(s) out from inside it")
            continue
        i += 1
    return lines, moved


def rejoin_page_breaks(text, join_onto_defs=True):
    """Rejoin paragraphs that were split across page boundaries.

    join_onto_defs=False never appends a following paragraph onto a footnote definition line —
    for a pass that runs after the note blocks have been laid out, where a lower-case paragraph
    after a note is as likely to be body text the OCR interleaved with it as the note's own tail.
    """
    lines, lifted_defs = _lift_defs_out_of_split_sentences(text.split('\n'))
    # The document's own word list (with counts — the dangling fragment is itself one
    # occurrence), for the lost-hyphen test in Case 1b.
    vocabulary = Counter(w.lower() for w in _WORD_TOKEN_RE.findall(text))
    result = []
    carried = {}        # line index -> stepped-over furniture to re-emit after that line
    i = 0

    while i < len(lines):
        line = lines[i]
        stripped = line.rstrip()

        # Skip empty lines, headings, HRs — and TABLE lines: a table row ends with '|' (no
        # sentence punctuation), so the continuation rule glued the table's LAST row onto a
        # lowercase-starting next paragraph, breaking the row out of the table entirely
        # (1313c1a2 Table 2: '| Sentiment | 64.4 … |' + 'taken from Christopher Potts…').
        # A page-chrome / front-matter label line is skipped for the same reason: it is not the
        # first half of anything, so nothing may be appended to it.
        if (not stripped or stripped.startswith('#') or stripped == '---'
                or stripped.lstrip().startswith('|') or is_join_barrier(stripped)
                or (not join_onto_defs and _DEF_LINE_START_RE.match(stripped))):
            result.append(line)
            i += 1
            continue

        # Find the next non-empty line, STEPPING OVER page chrome / front-matter labels: the
        # thing between the two halves of the sentence is page furniture, and the halves still
        # belong together (the skipped lines are re-emitted after the rejoined paragraph).
        #
        # Stepping over furniture is a bigger claim than joining two adjacent lines, so it is
        # allowed only when THIS line is running prose — several sentences or a long paragraph.
        # A short data line ("Current Events (68K): #RailBudget2015, #Beefban, …" sitting above a
        # table caption, 1313c1a2) is not half of anything; leaving the continuation unjoined is
        # the honest outcome there.
        prose = len(stripped) >= 200 or '. ' in stripped
        next_nonempty = ''
        next_idx = None
        barriers = []
        # Blank lines are free up to a point: page-bottom notes lifted out of the page leave a run
        # of them behind, and counting those against the window stranded the sentence's second
        # half (5fc4aad4: five notes removed between "…and fascist potentials" / "that divide…").
        j, limit, blank_cap = i + 1, i + 4, i + 16
        while j < min(limit, blank_cap, len(lines)):
            if not lines[j].strip():
                j += 1
                limit += 1
                continue
            if prose and is_join_barrier(lines[j]) and len(barriers) < 2:
                barriers.append(lines[j].rstrip())   # stepped over; re-emitted after the join
                limit += 2                           # its own blank line + the next candidate
                j += 1
                continue
            next_nonempty = lines[j].strip()
            next_idx = j
            break

        if next_nonempty and next_idx and next_idx > i + 1:
            # There's a blank gap between this line and the next content

            # Case 1: Hyphenated word break — "accumu-" + "lation"
            if stripped.endswith('-') and not stripped.endswith('---') and next_nonempty[0].islower():
                # The joined line takes the second half's place and is looked at AGAIN: a
                # paragraph can run over two page turns, and moving past it left its own tail
                # unjoined (e403008c: "…i.e., a" + "technical … quelque chose à" + "quelqu'un…").
                lines[next_idx] = stripped[:-1] + next_nonempty
                carried[next_idx] = carried.pop(i, []) + barriers
                i = next_idx
                continue

            # Case 2: Paragraph continues — line doesn't end with sentence punct,
            # next starts lowercase
            if continues_across_break(stripped, next_nonempty):
                # Case 1b: the hyphen itself was lost in OCR — glue the halves of the word.
                sep = '' if _glues_into_one_word(stripped, next_nonempty, vocabulary) else ' '
                lines[next_idx] = stripped + sep + next_nonempty
                carried[next_idx] = carried.pop(i, []) + barriers
                i = next_idx
                continue

        result.append(line)
        for b in carried.pop(i, []):
            result.extend(('', b))
        i += 1

    if lifted_defs:
        # Into the trailing definition block, in number order (93d34a74: notes 28-29 would
        # otherwise follow note 37).
        k = len(result)
        while k > 0 and (not result[k - 1].strip() or _DEF_LINE_START_RE.match(result[k - 1])):
            k -= 1
        tail = [x for x in result[k:] if x.strip()] + list(lifted_defs)
        tail.sort(key=lambda d: int(re.match(r'^\[\^(\d+)\]', d).group(1)))
        result = result[:k] + [x for d in tail for x in ('', d)]
    return '\n'.join(result)


def compute_printable_ratio(text):
    """Ratio of characters in `text` that are 'good' printable / common chars.

    Used to detect OCR mojibake from PDFs whose fonts lack a ToUnicode CMap.
    Returns 1.0 for empty strings (no signal).
    """
    if not text:
        return 1.0
    good = 0
    total = 0
    for ch in text:
        total += 1
        cp = ord(ch)
        # ASCII printable + tab/newline
        if 0x20 <= cp <= 0x7E or cp in (0x09, 0x0A, 0x0D):
            good += 1
            continue
        # Latin-1 supplement, Latin Extended A/B, IPA, common diacritics, Greek, Cyrillic
        if 0x00A0 <= cp <= 0x052F:
            good += 1
            continue
        # General punctuation (curly quotes, en/em dash, ellipsis, etc.)
        if 0x2000 <= cp <= 0x206F:
            good += 1
            continue
        # Currency, super/subscript digits, letterlike symbols, number forms
        if 0x2070 <= cp <= 0x218F:
            good += 1
            continue
        # Math operators (sometimes legitimately in academic text)
        if 0x2200 <= cp <= 0x22FF:
            good += 1
            continue
        # CJK (legitimate when present)
        if 0x3000 <= cp <= 0x9FFF:
            good += 1
            continue
    return good / total if total else 1.0


def wrap_stem_citations(text):
    """Wrap inline [N] citations with <a class="wackSTEMcite"> tags.

    Handles single citations like [36], comma-separated multi-cites like [36, 72],
    and range citations like [6-8] (meaning refs 6, 7, 8) — with either an ASCII
    hyphen or the typographic en-dash ([1–3]), which is what real typesetting
    (and Mistral OCR faithfully reading it) produces.
    Only matches mid-line occurrences (not at start of line) with N <= 500.
    """
    def replace_range_cite(m):
        start, end = int(m.group(1)), int(m.group(3))
        if start >= end or end > 500:
            return m.group(0)
        refs = ','.join(f'stemref_{i}' for i in range(start, end + 1))
        # Keep the document's own dash character in the visible text.
        return f'<a class="wackSTEMcite" data-refs="{refs}">[{start}{m.group(2)}{end}]</a>'

    def replace_cite(m):
        inner = m.group(1)
        # Check if ALL numbers are <= 500
        nums = re.findall(r'\d+', inner)
        if not nums or any(int(n) > 500 for n in nums):
            return m.group(0)
        # Multi-cite: [36, 72] → separate tags joined by ", "
        if ',' in inner:
            parts = []
            for n in nums:
                parts.append(f'<a class="wackSTEMcite">[{n}]</a>')
            return ', '.join(parts)
        # Single cite
        return f'<a class="wackSTEMcite">[{inner.strip()}]</a>'

    def replace_mixed_cite(m):
        # A comma group with a range INSIDE it — "[9,40–42]" (jenny2012social). Neither pattern
        # below matches it, so it shipped as plain text and refs 9 and 40–42 lost their link. Each
        # member becomes its own anchor, a range member carrying data-refs like a bare range.
        parts = re.split(r'(\s*,\s*)', m.group(1))
        out = []
        for part in parts:
            if re.fullmatch(r'\s*,\s*', part):
                out.append(part)
                continue
            rng = re.fullmatch(r'(\d{1,3})(--|[-–])(\d{1,3})', part)
            if rng:
                a, b = int(rng.group(1)), int(rng.group(3))
                if a >= b or b > 500:
                    return m.group(0)
                refs = ','.join(f'stemref_{i}' for i in range(a, b + 1))
                out.append(f'<a class="wackSTEMcite" data-refs="{refs}">[{a}{rng.group(2)}{b}]</a>')
            elif part.isdigit() and int(part) <= 500:
                out.append(f'<a class="wackSTEMcite">[{part}]</a>')
            else:
                return m.group(0)
        return ''.join(out)

    # Mixed groups first — a group holding at least one comma AND at least one range.
    text = re.sub(r'(?<!^)(?<=.)\[((?=[^\]]*,)(?=[^\]]*\d(?:--|[-–])\d)\d{1,3}(?:(?:--|[-–])\d{1,3})?(?:\s*,\s*\d{1,3}(?:(?:--|[-–])\d{1,3})?)+)\]',
                  replace_mixed_cite, text, flags=re.MULTILINE)
    # Range citations [N-M] / [N–M] first (before single/comma pattern consumes them). "--" too:
    # OCR renders a typeset en-dash as a double hyphen ("[43--45]", 6c4e7d58), which used to ship
    # as plain text.
    # (?<!…">) skips a bracket the mixed pass already wrapped (its anchor's opening tag ends in
    # `wackSTEMcite">` or, for a range member, `stemref_N">`).
    text = re.sub(r'(?<!^)(?<=.)(?<!wackSTEMcite">)(?<!\d">)\[(\d{1,3})(--|[-–])(\d{1,3})\]', replace_range_cite, text, flags=re.MULTILINE)
    # Match [N] or [N, N, ...] NOT at start of line
    text = re.sub(r'(?<!^)(?<=.)(?<!wackSTEMcite">)(?<!\d">)\[(\d{1,3}(?:\s*,\s*\d{1,3})*)\]', replace_cite, text, flags=re.MULTILINE)
    return text


def stem_notes_block_lines(lines):
    """Line indexes of a NOTES block masquerading inside the numbered-entry stream: a SHORT
    (<= 3 entries) ascending run of line-start "N." / "[N]" entries immediately followed by a
    LONGER run that restarts at a lower number. MDPI papers put real footnotes under a "Notes"
    heading right before "References" and Mistral drops BOTH headings (79c3d8e4: "1. unsub.org /
    2. i.e.…" directly above refs "1. Eglen…34."), so without this the notes wrap as
    stemref_1/stemref_2 and steal the [1]/[2] citations from the bibliography's real entries."""
    entries = []                          # (line_idx, num)
    for i, ln in enumerate(lines):
        m = re.match(r'^(\d{1,3})\. .', ln) or re.match(r'^\[(\d{1,3})\] .', ln)
        if m and int(m.group(1)) <= 500:
            entries.append((i, int(m.group(1))))
    runs, cur = [], []
    for e in entries:
        if cur and e[1] <= cur[-1][1]:
            runs.append(cur)
            cur = []
        cur.append(e)
    if cur:
        runs.append(cur)
    skip = set()
    for k, run in enumerate(runs[:-1]):
        if len(run) <= 3 and len(runs[k + 1]) > len(run):
            skip.update(i for i, _n in run)
    return skip


def wrap_stem_definitions(text):
    """Wrap bibliography definitions at start of line with <a class="wackSTEMdef"> tags.

    Handles both formats:
      N. Author text...   → <a class="wackSTEMdef" id="stemref_N">N. Author text...</a>
      [N] Author text...  → <a class="wackSTEMdef" id="stemref_N">[N] Author text...</a>

    A short notes block hiding in the entry stream (see stem_notes_block_lines) is left
    unwrapped — wrapping it would mint duplicate stemref ids that steal the citations.

    Plus, WITHIN the references section only: heading-shaped entries. Mistral
    sometimes reads a reference's bold title line as a heading and emits
    `# 79. The Rise of Pirate Libraries` — the entry is captured perfectly,
    just marked up as a heading (Sci-Hub paper, refs 79–87). Those are
    converted to plain wrapped defs (heading marker dropped, so they render
    like their sibling entries and stop polluting the book's heading
    structure). Scoped to after the References/Bibliography heading so a
    genuinely numbered SECTION heading (`# 3. Methods`) is never touched.
    """
    lines = text.split('\n')
    notes_lines = stem_notes_block_lines(lines)
    for i, ln in enumerate(lines):
        if i in notes_lines:
            continue
        m = re.match(r'^(\d{1,3})\. (.+)', ln) or re.match(r'^\[(\d{1,3})\] (.+)', ln)
        if m and int(m.group(1)) <= 500:
            lines[i] = f'<a class="wackSTEMdef" id="stemref_{m.group(1)}">{ln}</a>'
    text = '\n'.join(lines)

    # Format 3: heading-shaped defs, references section only.
    refs_heading = None
    for m in re.finditer(r'^#{1,6}\s*(References|Bibliography|Works Cited|Literature Cited)\s*$',
                         text, flags=re.MULTILINE | re.IGNORECASE):
        refs_heading = m  # last occurrence wins (an earlier body mention can't scope the tail)
    if refs_heading is not None:
        def replace_heading_def(m):
            num = m.group(1)
            if int(num) > 500:
                return m.group(0)
            return f'<a class="wackSTEMdef" id="stemref_{num}">{num}. {m.group(2)}</a>'

        tail_start = refs_heading.end()
        tail = re.sub(r'^#{1,6}\s+(\d{1,3})\. (.+)', replace_heading_def,
                      text[tail_start:], flags=re.MULTILINE)
        text = text[:tail_start] + tail

    return text


class PdfClassifier:
    """One PDF footnote-layout class: its gate + confidence + fork-story. Mirrors the LinkRule /
    DocPass registry pattern. Subclasses set `name` + `would_need` and override the hooks."""

    name = ''
    would_need = ''

    def matches(self, sig):
        return False

    def confidence(self, sig):
        return 0.0

    def rejected_because(self, sig):
        return ''

    def margin(self, sig):
        return ''


class FootnoteAssembler:
    """Per-classification markdown assembly — the per-page footnote handling + post-combine fixup for
    ONE PDF class. Registered in PDF_ASSEMBLERS by classification. The base is the generic path: keep
    each page body as-is (per_page); subclasses override the hooks they need."""

    def setup(self, ctx):
        """One-time precompute before the page loop (e.g. chapter-offset tables). Default: nothing."""
        pass

    def per_page(self, ctx, i, page, md, md_stripped):
        """Handle one page's footnotes + append to ctx.md_parts. Default: keep the body as-is."""
        if md_stripped:
            ctx.md_parts.append(md)

    def post_combine(self, ctx, combined):
        """Fix up the combined markdown for this class. Default: unchanged."""
        return combined


class AssemblyContext:
    """Shared state threaded through the markdown-assembly passes — the locals the monolith carried.
    Defaulted so a non-chapter assembler never touches chapter-only state."""

    def __init__(self, response_dict, classification, footnote_meta):
        self.response_dict = response_dict
        self.pages = response_dict["pages"]
        self.classification = classification
        self.footnote_meta = footnote_meta
        self.page_number_offset = None
        self.md_parts = []
        self.seen_sections = set()
        self.recent_opening_headings = []   # last 2 content pages' opening headings (leak dedupe)
        self.promoted_toc_titles = set()    # TOC-guided heading promotions already made
        self.toc_chapters_used = set()      # numbered TOC chapters already normalised in the body
        self.toc_structural_seen = {}       # structural TOC headings: casefold key -> first exact text
        self.global_fn_counter = 1          # for page_bottom renumbering
        self.fn_defs_parts = []             # collected footnote definitions for page_bottom
        self.deferred_defs_parts = []       # defs deferred to doc end: inline splits + footer recoveries (Default path)
        self.open_def_continuation = False  # a deferred def was cut mid-sentence at the page turn (Default path)
        self.footer_bare_candidates = {}     # {num: text} bare-number footer defs, injected only if [^N] is orphaned
        self.def_heavy_pages = set()
        self.page_local_to_global = {}       # page_idx → {local fn num: global fn num} (page_bottom renumber)
        # Global def numbers the text layer's own block CONFIRMED as this note (see
        # reconcile_page_defs_with_pypdf). Identity is settled for these, so the text repair
        # no longer has to infer it from similarity and can fix a heavily garbled note.
        self.text_layer_confirmed = set()
        self.pypdf_page_defs = None          # page_idx → [(num, text)] from the PDF text layer (page_bottom + real PDF)
        self.pypdf_page_texts = None         # page_idx → raw pypdf page text (marker resurrection)
        self.chapter_fn_offsets = None
        self.notes_transition_pages = {}    # page_idx → (threshold, old_offset, new_offset)
        self.in_notes_section = False
        self.last_ref_page_idx = 0


convert_inline_footnote_markers.plain = (
    'RECOVERY ① marker resurrection: OCR often renders a footnote marker as a superscript, a LaTeX '
    '$^5$, a bare [5], or a stray ".46" after punctuation — this restores them to [^N], gated by '
    'sequential validation so years / table numbers are never mis-converted. Needs no PDF, so it '
    'always runs (even in the cached-replay harness).')
