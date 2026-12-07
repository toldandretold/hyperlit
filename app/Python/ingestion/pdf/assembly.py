"""Phase ② — assemble the markdown per layout. The PDF_ASSEMBLERS registry (one FootnoteAssembler per classification) + assemble_markdown, which runs the chosen assembler then the recovery passes and writes main-text.md. Imports the recovery helpers it needs."""
import sys
import os
import json
import bisect
import difflib
import html as _html
import re
import argparse
import base64
from pathlib import Path
from statistics import median
from mistralai.client import Mistral
from pypdf import PdfReader, PdfWriter

from ingestion.pdf.pdf_shared import *  # noqa: F401,F403
# `import *` skips _private names — the sentence-half vocabulary is shared with the page-break
# rejoiner in pdf_shared, so import the public helpers explicitly.
from ingestion.pdf.pdf_shared import (  # noqa: F401
    is_label_line, is_page_chrome, tail_is_mid_sentence,
)
from ingestion.pdf.recovery import (  # noqa: F401
    _marker_seams,
    fix_mangled_urls, extract_pypdf_footnote_defs, recover_missing_defs,
    SplitBornNote,
    extract_pypdf_page_texts, resurrect_dropped_markers_from_pypdf,
    realign_def_numbers_to_layer, reconcile_markers_with_lone_line_seams,
    derive_pua_digit_map, extract_pua_marker_seams, filter_ascending_marker_chain,
    resurrect_pua_markers,
    repair_def_text_from_pypdf, assess_def_content_fidelity,
)

# A footer line that opens a footnote DEFINITION, restricted to the marker shapes the shared
# normaliser (normalize_all_footnote_refs → the `^[^N] text` → `[^N]:` rule) reliably turns into a
# definition: unicode superscript (⁹), LaTeX ($^{25}$), or bracket ([^9] / [9]). A PLAIN leading
# number ("6 Engels…") is deliberately EXCLUDED — it is ambiguous with list items / page numbers and
# the normaliser leaves it as prose, so pulling it in would only inject an unlinked paragraph
# (page-bottom-plain-number defs stay the province of the notes-page conversion + pypdf recovery).
_FOOTER_FN_DEF_SIGNAL = re.compile(
    r'(?m)^\s*(?:'
    r'[¹²³⁰-⁹]'            # unicode superscript digit
    r'|\$\^\{?\d+\}?\$'                             # $^{N}$
    r'|\[\^?\d+\]'                                  # [^N] or [N]
    r')'
)

# The number-period-sentence footer form ("1. Abdellatif Ghissassi…") — how Mistral OCR 4 (and the
# OCR-4 aliases 2503/2505/-latest) emits page-bottom footnote defs into extract_footer's `footer`
# field. Deliberately KEPT SEPARATE from _FOOTER_FN_DEF_SIGNAL so it feeds ONLY the early fold
# (fold_footer_defs_into_markdown), never the legacy assemble-time append — that append runs AFTER
# renumber, where a page-local "1." no longer matches its already-globalised ref, so recognising `N.`
# there would inject unlinked prose (and drift the assembly snapshot). The fold runs BEFORE renumber,
# so the def travels the exact OCR-3 inline path and links. The `.` + sentence-case, inside the
# footer note-area, disambiguates from a bare "6 Engels…" list item; a stray numbered LIST folded in
# stays harmlessly unlinked (its 1,2,3 won't match the page's globalised ref numbers).
_FOOTER_NUMDOT_DEF_SIGNAL = re.compile(r'(?m)^\s*\d{1,3}\.[ \t]+(?=[A-Z‘“"\'])')

# A page-bottom footnote def Mistral emitted as a BARE number: "27 I am ignoring here…" (Barro
# fn 27/28). Only in a FOOTER is a line-start "N Sentence" unambiguously a footnote (the footer IS
# the page-bottom note area — not body, where a bare number is a list/citation). Require sentence
# case after the number ("27 There…", "27 I am…") so an ALL-CAPS running header ("27 THE JOURNAL
# OF…") or a lone page number is left alone.
_FOOTER_BARE_NUM_DEF = re.compile(r'(?m)^([ \t]*)(\d{1,3})[ \t]+(?=[A-Z][a-z]|[A-Z][ \t]+[a-z])')


def _footer_footnote_defs(footer):
    """Return the footer's text when it carries page-bottom footnote DEFINITIONS, else ''.

    Mistral OCR is called with extract_footer=True, so it splits page-bottom footnotes into
    each page's `footer` field. assemble_markdown historically read only `markdown`, silently
    dropping every footnote whose definition landed in the footer — the Calvo-Clause bug
    (58 defs collapsed to the 5 that happened to land inline, so every in-text marker rendered
    unmatched). We pull the footer back into the page body IN PAGE ORDER, so the definitions
    ascend into a single section that the sequential linker can match. Gated on a real def
    signal so pure page-chrome footers (page numbers, running journal lines) are left alone."""
    if not footer or not footer.strip():
        return ''
    return footer.strip() if _FOOTER_FN_DEF_SIGNAL.search(footer) else ''


def fold_footer_defs_into_markdown(response_dict):
    """Normalise an OCR-4-style response to the OCR-3 shape: fold each page's `footer` field
    (when it carries page-bottom footnote DEFINITIONS) onto the END of that page's `markdown`.

    Why early, not at assemble time: OCR 4 (extract_footer=True) lifts each definition OUT of the
    markdown into the `footer` field, still page-locally numbered ("1. Abdellatif …"). But for
    page_bottom books `renumber_chunk_footnotes` rewrites the IN-TEXT ref to a GLOBAL number
    ([^132]) before assembly — so a footer def appended later (still "1.") no longer matches its
    ref and the linker drops it (OCR 4 fell to ~22% def coverage vs OCR 3's ~92%). Folding the
    footer INTO the markdown before any renumbering means the def travels through the exact same
    passes as an OCR-3 inline def, so the whole downstream pipeline stays model-agnostic and OCR 4
    recovers to ~89%.

    Graceful + non-blocking: a no-op when `footer` is empty (OCR 3 leaves defs inline) or carries
    no def signal (pure page chrome). Clears the folded footer so the assemble-time footer append
    can't double it. Idempotent via `_footer_folded`. Returns the number of pages folded.

    Caller MUST gate to classification == 'page_bottom' — the ONLY layout where extract_footer yields
    page-bottom DEFINITIONS. For other layouts (none / author-year-bracket / endnotes) a populated
    `footer` is references / numbered lists / chrome, and folding it corrupts them (measured
    regressions when ungated: author-year-bracket references 16→3, a 'none' book footnotes 86→138).
    Re-classify on the richer markdown after folding."""
    if response_dict.get("_footer_folded"):
        return 0
    folded = 0
    for page in response_dict.get("pages", []):
        footer = page.get("footer") or ""
        if not footer.strip():
            continue
        # Fold when the footer opens a def in ANY recognised shape — the legacy signals
        # (superscript / LaTeX / [^N]) OR OCR 4's number-period form ("1. Abdellatif …").
        if not (_FOOTER_FN_DEF_SIGNAL.search(footer) or _FOOTER_NUMDOT_DEF_SIGNAL.search(footer)):
            continue
        md = page.get("markdown", "") or ""
        defs = footer.strip()
        page["markdown"] = f"{md}\n\n{defs}" if md.strip() else defs
        page["footer"] = ""  # folded — prevent the assemble-time append from re-adding it
        folded += 1
    response_dict["_footer_folded"] = 1
    return folded


_FOOTER_NOTE_NUM_RE = re.compile(r'(?m)^[ \t]*(\d{1,3})(?:\.[ \t]+|[ \t]+)(?=[A-Z‘“"\'*(])')
_SUPERSCRIPT_DIGITS = str.maketrans('⁰¹²³⁴⁵⁶⁷⁸⁹', '0123456789')


def _page_marker_witnesses(md, num):
    """Does page markdown carry note number `num` as a MARKER — [^N], $^{N}$, a superscript run,
    or the bare digits the OCR glues onto the word or punctuation before them ("domain.112 Then")?"""
    n = str(num)
    if re.search(r'\[\^' + n + r'\](?!:)', md) or re.search(r'\$\^\{?' + n + r'\}?\$', md):
        return True
    if any(run.translate(_SUPERSCRIPT_DIGITS) == n for run in re.findall(r'[⁰¹²³⁴⁵⁶⁷⁸⁹]+', md)):
        return True
    return re.search(r'(?<=[A-Za-z.,;:)”’"\'])\s?' + n + r'(?![\d.,]\d)(?=[\s,.;:)]|$)', md) is not None


def fold_witnessed_footer_defs(response_dict):
    """Fold page `footer` notes into the page when that page's OWN text carries their markers —
    for books the classifier did not call page_bottom. Returns the number of pages folded.

    fold_footer_defs_into_markdown is gated to page_bottom because, in other layouts, a populated
    footer is a reference list or a numbered list, and folding those corrupted them. But a book
    whose notes ALL sit in the footer cannot classify as page_bottom: the classifier sees markers
    and no definitions. world2000world (an anthology, notes printed per page) lost 260 of 342
    notes that way, and a law review lost 47 of 58. The per-page witness separates the two: a
    page's footer notes 112–115 under body text that prints 112, 113, 114 and 115 as markers are
    that page's footnotes; a reference list is not numbered by the page's markers. A page folds
    when at least 80% of its footer note numbers are witnessed on it, and only in a book where
    that holds on at least three pages and on at least half of its footer-note pages — on the
    2026-11-30 fixture corpus that is these two books and nothing else."""
    if response_dict.get("_footer_folded") or response_dict.get("_footer_witness_folded"):
        return 0
    pages = response_dict.get("pages", [])
    witnessed, candidates = [], 0
    for i, page in enumerate(pages):
        footer = page.get("footer") or ""
        nums = [int(x) for x in _FOOTER_NOTE_NUM_RE.findall(footer)]
        if not nums:
            continue
        candidates += 1
        md = page.get("markdown", "") or ""
        hits = sum(1 for n in nums if _page_marker_witnesses(md, n))
        if hits >= 0.8 * len(nums):
            witnessed.append(i)
    response_dict["_footer_witness_folded"] = 1
    if len(witnessed) < 3 or len(witnessed) < 0.5 * candidates:
        return 0
    for i in witnessed:
        page = pages[i]
        md = page.get("markdown", "") or ""
        page["markdown"] = f"{md}\n\n{page['footer'].strip()}" if md.strip() else page["footer"].strip()
        page["footer"] = ""
    return len(witnessed)


def _footer_bare_num_defs(footer):
    """Extract page-bottom footnote defs Mistral emitted as a BARE number ("27 I am ignoring…")
    as {num: text}. A bare number is ambiguous (list item / page number / citation), so — unlike
    the [^N]/superscript defs above — these are only CANDIDATES: the caller injects one solely when
    an in-text marker [^N] is orphaned for that number (Barro fn 27/28 have markers; soviet_marxism's
    "6 Engels, Letter to Franz Mehring…" has none, so it must stay out — it can't be linked)."""
    out = {}
    if not footer or not footer.strip():
        return out
    for m in _FOOTER_BARE_NUM_DEF.finditer(footer):
        start = m.start()
        nl = footer.find('\n', m.end())
        line = footer[start:(nl if nl != -1 else len(footer))]
        num = m.group(2)
        out[num] = re.sub(r'^[ \t]*' + num + r'[ \t]+', '', line).strip()
    return out


# A superscript LETTER modifier where a superscript DIGIT belongs — Mistral's rendering when it
# can't resolve the glyph (7fa30289: footnote 9 came back as "Oberquelle 1991ᵃ)" in the body and
# 'ᵃ "Unter kooperativer Arbeit…"' for the definition, which then sat unrecognised MID-SENTENCE in
# the body flow). As rendered it is unlinkable junk either way; treated as a marker it is at least
# recoverable, because the PDF's own text layer still carries the digit.
_SUP_LETTER = '[ᵃᵇᶜᵈᵉᶠᵍʰⁱʲᵏˡᵐⁿᵒᵖʳˢᵗᵘᵛʷˣʸᶻ]'


# A paragraph that unambiguously OPENS a footnote definition, judged by its first line:
# caret-bracket ([^N]: / [^N] text), a line-start unicode superscript (¹ text), a line-start LaTeX
# superscript ($^{1}$ text), or a line-start bare caret (^23 text). Deliberately NOT the plain
# bracket form "[N] text" — at line start that is just as often a bibliography entry, and moving
# those away from their References heading would break the extraction stage's bibliography exclusion.
_DEF_PARAGRAPH_OPENER_RE = re.compile(
    r'^\s*(?:'
    r'\[\^\d+\][:.]?(?:\s|$)'          # [^N]: text / [^N] text
    r'|[¹²³⁰-⁹]+\s'         # ¹ text
    r'|\$\^\{?\d+(?:\s*,\s*\d+)*\}?\$\s'                # $^{1}$ text / $^{1,2}$ text
    r'|\^\d{1,3}\s'                                     # ^23 text
    r'|' + _SUP_LETTER + r'\s'                          # ᵃ text — see _SUP_LETTER
    r')'
)


_DEF_TRAILING_REF_RE = re.compile(r'(?:\s*\[\^\d+\])+\s*$')
_DEF_TERMINAL_PUNCT = ('.', '!', '?', ':', ';', '"', "'", '”', '’', ')', ']')


def _ends_mid_sentence(paragraph):
    """Does this (def) paragraph end mid-sentence — i.e. its note continues on the next page?

    True only when it ends in a LOWERCASE WORD with no terminal punctuation (Cox fn 12: "…of some
    major"). A trailing digit is NOT mid-sentence — citations routinely end in bare page/year
    numbers ("H. W. Briggs, Op.Cit. pp. 505-507"), and reading those as open made the gate absorb
    the next page's lowercase BODY continuation into the footnote (Calvo Clause)."""
    t = _DEF_TRAILING_REF_RE.sub('', (paragraph or '').strip()).rstrip()
    t = re.sub(r'<[^>]+>', '', t).rstrip()
    if not t or t.endswith(_DEF_TERMINAL_PUNCT):
        return False
    return bool(re.search(r'[a-z]{2,}$', t))


def _split_out_definition_paragraphs(md, open_tail=False):
    """Partition a page's markdown into (body, defs, still_open) at PARAGRAPH granularity.

    Any blank-line-separated paragraph whose first line is an unambiguous footnote-definition
    opener goes to `defs`; everything else stays in `body`, order preserved. Unlike
    split_body_and_footnotes (page_bottom's trailing-block split at the FIRST def line), this
    tolerates defs scattered mid-page and body text resuming after them — the 'unknown' layout
    makes no bottom-of-page promise.

    A page-spanning footnote (cut mid-sentence at the page turn, continuation opening the next
    page in lowercase — Cox 'Real Socialism' fn 12: "…of some major" / "capitalist countries…")
    must keep its continuation: while the def stream's tail ends MID-SENTENCE, a following
    lowercase-initial paragraph is routed to defs too. `open_tail` carries that state in from
    the previous page; `still_open` carries it out. A def that ends with terminal punctuation
    followed by lowercase body (Barro fn 1: "…tax liability.'" / "the relevant horizon…") is
    NOT continued — the completeness gate is what separates the two shapes."""
    body_parts, def_parts = [], []
    tail_open = open_tail       # the last def routed to `defs` ends mid-sentence
    after_def = open_tail       # the previous paragraph was routed to `defs`
    for para in re.split(r'\n\s*\n', md):
        p = para.strip()
        if not p:
            continue
        if _DEF_PARAGRAPH_OPENER_RE.match(p):
            def_parts.append(para.strip('\n'))
            after_def, tail_open = True, _ends_mid_sentence(p)
        elif after_def and tail_open and p[:1].islower():
            def_parts.append(para.strip('\n'))          # page/paragraph-spanning continuation
            tail_open = _ends_mid_sentence(p)
        else:
            body_parts.append(para.strip('\n'))
            after_def = tail_open = False
    return '\n\n'.join(body_parts), '\n\n'.join(def_parts), (after_def and tail_open)


# A GLUED line-start def: "[^1]Associate Professor…" — Mistral renders affiliation-block
# superscripts with no space, so the generic "[^N] text" → "[^N]: text" colon fix never sees them.
_GLUED_AFFIL_DEF_RE = re.compile(r'^\[\^(\d{1,2})\]([A-Za-z(“"\'].*)$')


def _resolve_affiliation_block(combined):
    """An author line ("Name[^1], Name[^2], … Name[^9]") followed by a run of GLUED line-start
    defs ("[^1]Associate Professor…") is an AFFILIATION block — a numbering universe of its own.
    Unglue the defs into [^N]: form so author→affiliation links work (book 2e9728f6 wants this) —
    UNLESS any of the block's numbers is ALSO defined elsewhere in the document (824c39fd: real
    footnotes ¹/² restart the same numbers for JIF notes): then author-marker→def-number is
    ambiguous, so DEMOTE the whole universe — strip the author-line markers, plain-text the def
    lines. A wrong link is worse than a missing one."""
    lines = combined.split('\n')
    author_idx, author_refs = None, []
    for i, line in enumerate(lines[:50]):
        if line.startswith('[^'):
            continue
        refs = re.findall(r'\[\^(\d{1,2})\]', line)
        if len(refs) >= 3:
            author_idx, author_refs = i, refs
            break
    if author_idx is None:
        return combined
    glued = []                                  # (line_idx, num_str, rest)
    for i in range(author_idx + 1, min(author_idx + 45, len(lines))):
        s = lines[i]
        if not s.strip():
            continue
        m = _GLUED_AFFIL_DEF_RE.match(s)
        if m:
            glued.append((i, m.group(1), m.group(2)))
        elif glued:
            break
        elif i > author_idx + 3:
            break                               # block must start right under the author line
    glued_nums = {n for _i, n, _r in glued}
    if len(glued) < 3 or len(set(author_refs) & glued_nums) < 3:
        return combined
    glued_line_idxs = {i for i, _n, _r in glued}
    other_defs = set()
    for i, line in enumerate(lines):
        if i in glued_line_idxs:
            continue
        m = re.match(r'^\[\^(\d+)\]', line)
        if m:
            other_defs.add(m.group(1))
    collides = bool(glued_nums & other_defs)
    seen = set()
    for i, n, rest in glued:
        if collides:
            lines[i] = f'{n}. {rest}'
        elif n in seen:
            lines[i] = rest                     # duplicate number inside the block (OCR misread) —
        else:                                   # a second [^N]: def would steal the link
            lines[i] = f'[^{n}]: {rest}'
            seen.add(n)
    if collides:
        lines[author_idx] = re.sub(r'\[\^\d{1,2}\]', '', lines[author_idx])
    return '\n'.join(lines)


# A paragraph that opens like a BIBLIOGRAPHY entry, not a footnote — author-first ("Pimm SL,
# Russell GJ", "Bailey, M. J.") or carrying an "(1995)" author-year cite near the front. Such a
# paragraph must never be pulled out as a "recovered" footnote def.
_BIB_OPENER_RE = re.compile(
    r"^[A-Z][A-Za-z'’-]+,\s+[A-Z]\.?"          # Bailey, M. J.
    r"|^[A-Z][a-z]+\s+[A-Z]{1,3},"             # Pimm SL,   Russell GJ,
)


def _looks_like_bibliography_entry(text):
    head = text[:90]
    return bool(_BIB_OPENER_RE.match(text) or re.search(r'\(\d{4}[a-z]?\)', head))


# A contents-page line's tail: dot leaders (". . ." / "...") or a tab, then the page number.
_TOC_ENTRY_TAIL_RE = re.compile(r'(?:\s?\.){3,}\s*\d{1,4}\s*$|\t\s*\d{1,4}\s*$')


def _recover_orphan_plain_defs(combined, footer_candidates=None):
    """Recover footnote defs for ORPHANED in-text markers [^N] (a ref with no [^N]: definition).

    Two sources, both keyed on the orphan set so an unlinkable def is never injected:
      1. A bare-number FOOTER def candidate {N: text} the caller collected — a page-bottom note
         Mistral emitted as "27 I am ignoring…" (Barro fn 27/28). Injected only when [^N] is
         orphaned, so soviet_marxism's markerless "6 Engels, Letter…" stays out.
      2. A plain "N Text…" PARAGRAPH stranded in the body (Barro's "29 The usual fiscal analysis…"
         OCR'd into the References). A plain leading number is otherwise too ambiguous (numbered
         lists / Vancouver bibliographies), so this is gated hard: leading-number paragraphs must
         be RARE (a numbered biblio has many), the paragraph long PROSE, not author/'(year)'-shaped.
    """
    refs, defs = set(), set()
    for m in re.finditer(r'\[\^(\d+)\]', combined):
        (defs if (m.start() == 0 or combined[m.start() - 1] == '\n') else refs).add(m.group(1))
    orphans = refs - defs
    if not orphans:
        return combined
    recovered = []
    # Source 1: bare-number footer candidates for orphaned markers.
    for n in sorted(orphans, key=int):
        txt = (footer_candidates or {}).get(n)
        if txt:
            recovered.append(f'[^{n}]: ' + txt)
    still_orphan = orphans - {n for n in orphans if (footer_candidates or {}).get(n)}
    # Source 1.5: a RUN of consecutive plain "N Text" LINES continuing an already-converted def
    # sequence — Mistral drops the superscript style when a def block spans a page break ("⁶ Cagliari…"
    # on one page, plain "7 Goldsmiths…" on the next; book 2e9728f6's author affiliations 7–12).
    # Keyed hard so numbered LISTS never convert: numbers must ascend by exactly 1, EVERY number must
    # be an orphaned ref, and the run must either continue a converted def ([^first-1]: exists) or be
    # THREE-plus long — a real list restarts at 1 and its numbers aren't orphans. Runs BEFORE Source
    # 2, which would otherwise swallow the whole run as one long def-7 paragraph.
    #
    # The 3-long arm exists because the def-anchor is often absent: 5fc4aad4's notes start at 4 (1-3
    # never made it out of OCR), so "4 Translation from German: …" through "8 …" — five sibling
    # lines at a page bottom, every number an orphaned marker — had no [^3]: to continue from. Two of
    # the five were long enough for Source 2's prose-length gate and the other three were dropped on
    # the floor, which is how a book ends up with footnote definitions sitting in the body as
    # paragraphs (the maintainer's report) while `assess_harvest_fidelity` correctly calls it a
    # harvest_gap. A run's numbers are consecutive orphaned MARKERS; that is the evidence, not length.
    if still_orphan:
        lines = combined.split('\n')
        run = []                                    # (line_idx, num, rest_of_line)

        def _flush_run(r):
            if (len(r) >= 2 and (str(r[0][1] - 1) in defs or len(r) >= 3)
                    and all(str(n) in still_orphan for _i, n, _t in r)):
                # MOVE the run to the recovered block at the document end, with the other defs —
                # rewriting in place left "[^7]: Goldsmiths…" paragraphs scattered mid-body
                # wherever the print page happened to put them (2e9728f6: affiliations 7-12 at
                # the top of page 2 while 1-6 sat in the end block, visibly out of order).
                for idx, n, rest in r:
                    lines[idx] = None
                    recovered.append(f'[^{n}]: {rest}')
                return {str(n) for _i, n, _t in r}
            return set()

        run_recovered = set()
        for i, ln in enumerate(lines):
            if not ln.strip():
                continue                            # blank lines neither extend nor break a run
            m = re.match(r'^(\d{1,3})[.)]?\s+(\S.*)', ln)
            if m and _TOC_ENTRY_TAIL_RE.search(ln):
                # A contents entry ("1. Open Science and the pandemic ... 2") is never a note: a
                # contents page is the FIRST consecutive numbered run in the book, so it claimed
                # notes 1–5 and the real notes ("1. Little Bear, L. (2000)…") found their numbers
                # taken (e09ba210).
                m = None
            if m and (not run or int(m.group(1)) == run[-1][1] + 1):
                run.append((i, int(m.group(1)), m.group(2)))
            else:
                run_recovered |= _flush_run(run)
                run = [(i, int(m.group(1)), m.group(2))] if m else []
        run_recovered |= _flush_run(run)
        if run_recovered:
            combined = '\n'.join(l for l in lines if l is not None)
            still_orphan = still_orphan - run_recovered
    # Source 2: a plain "N Text…" body paragraph — only when numbers aren't a structural device
    # here (Barro's References are author-first → leading-number paragraphs stay ~1).
    leading_num_paras = len(re.findall(r'(?m)^\d{1,3}\.?\s+[A-Z‘“"\'(]', combined))
    if still_orphan and leading_num_paras <= max(len(defs), 3):
        for n in sorted(still_orphan, key=int):
            m = re.search(r'(?m)^' + n + r'\.?\s+[A-Z‘“"\'(].*(?:\n(?![ \t]*\n).*)*', combined)
            if not m:
                continue
            body = re.sub(r'^' + n + r'\.?\s+', '', m.group(0).strip())
            if len(body) < 150 or _looks_like_bibliography_entry(body):
                continue                                # short list item / address / biblio entry
            combined = combined[:m.start()] + combined[m.end():]
            recovered.append(f'[^{n}]: ' + body)
    if recovered:
        # Numeric order — the recovered defs join the deferred block at the doc end, and the
        # Footnotes section should read 1..N regardless of which source rescued each def.
        recovered.sort(key=lambda s: int(re.match(r'\[\^(\d+)\]', s).group(1)))
        combined = combined.rstrip() + '\n\n' + '\n\n'.join(recovered)
    return combined


# Two reference entries the OCR glued together with no separator: a sentence-ending period (or a
# closing paren) followed IMMEDIATELY by "Surname, I." — the canonical author-first bibliography
# opener ("…1063-93.Blinder, A. S., and Solow…"). Only applied inside the References section.
_GLUED_REF_SEAM_RE = re.compile(r"(?<=[.)])(?=[A-Z][A-Za-z'’-]+, [A-Z]\.)")


def _unglue_reference_entries(combined):
    """Split OCR-glued bibliography entries inside the References/Bibliography section so each
    entry is its own paragraph (the reader renders them separately, and bibliography extraction
    can key each entry instead of swallowing a glued block as one)."""
    m = re.search(r'(?m)^#{1,6}\s*(References|Bibliography|Works Cited)\s*$', combined, re.IGNORECASE)
    if not m:
        return combined
    head, tail = combined[:m.end()], combined[m.end():]
    nxt = re.search(r'(?m)^#{1,6}\s', tail)
    section, rest = (tail[:nxt.start()], tail[nxt.start():]) if nxt else (tail, '')
    section = _GLUED_REF_SEAM_RE.sub('\n', section)
    return head + section + rest


# An embedded "  [^N] Text" segment INSIDE a def paragraph — the OCR glued a whole
# affiliation/def list into ONE line ("[^1]: Copernicus…  [^2] Department…  [^3] German…",
# 2c0544c4). The two-plus-space separator + no colon distinguishes an embedded def opener
# from an inline ref glued to a word.
_EMBEDDED_GLUED_DEF_RE = re.compile(r'\s{2,}\[\^(\d{1,3})\](?!:)[ \t]+(?=\S)')


# A parenthesized footnote ref GLUED to the preceding word or punctuation — "…the Bangalore
# Outcome Document.(5)", "the existing literature(1)", "involvement,(28)" (9bb2f3aa: IIED/E&U
# journal style, notes printed in a side column). A spaced "equation (5)" never matches: the
# paren must ride the preceding character. Mistral also renders some of these superscripted as
# "^(14)^" / "^{(33)}" — normalised to plain "(N)" before the scan.
_PAREN_FN_REF_RE = re.compile(r"(?<=[\w.!?,'\"”’])\((\d{1,2})\)")
_PAREN_SUP_WRAP_RE = re.compile(r'\^\{?\((\d{1,2})\)\}?\^?')
_NUMDOT_DEF_LINE_RE = re.compile(r'(?m)^(\d{1,2})\.\s+(\S.*)$')
# A numbered line that reads like a citation NOTE (year / URL / cross-reference apparatus) —
# the document's OTHER numbered lists (9bb2f3aa carries the 17 SDG goals as "1. End poverty…")
# share the "N. Text" shape but never this content.
_NOTE_SHAPE_RE = re.compile(
    r'(?:19|20)\d\d|https?://|www\.|\bSee reference\b|\baccessed\b|\bIbid\b|\bop\.\s*cit|\bpage \d')


def _convert_sidecolumn_paren_footnotes(combined):
    """Side-column-notes layout: body refs are "(N)" parenthesized numbers glued to the
    preceding word/punctuation; the notes arrive interleaved as line-start "N. Text" entries
    (Mistral flattens the side column into the page flow). Convert refs to [^N] and their defs
    to [^N]: — gated HARD on the document-level shape so ordinary numbered lists, equation
    references and bibliographies never convert: >= 5 glued paren refs, the ref sequence
    ascending in document order (at most one descent), defs ascending, and >= 80% of the refs
    must have a matching def entry."""
    norm = _PAREN_SUP_WRAP_RE.sub(r'(\1)', combined)
    refs = [(m.start(), int(m.group(1))) for m in _PAREN_FN_REF_RE.finditer(norm)]
    if len(refs) < 5:
        return combined
    ref_nums = [n for _pos, n in refs]
    if sum(1 for a, b in zip(ref_nums, ref_nums[1:]) if b <= a) > 1:
        return combined                    # not an ascending footnote sequence
    # One candidate LINE per number, not number-blind conversion: prefer the note-shaped line
    # (year/URL/cross-ref apparatus); a plain line qualifies only when its number is unique in
    # the document — this keeps the SDG-goals list ("5. Achieve gender equality…") from being
    # converted over the real note 5, while still admitting a rare apparatus-free note.
    cands = {}
    for m in _NUMDOT_DEF_LINE_RE.finditer(norm):
        n = int(m.group(1))
        cands.setdefault(n, []).append((m.start(), m.end(), m.group(2),
                                        bool(_NOTE_SHAPE_RE.search(m.group(2)))))
    chosen = {}
    for n, lst in cands.items():
        shaped = [c for c in lst if c[3]]
        if shaped:
            chosen[n] = shaped[0]
        elif len(lst) == 1:
            chosen[n] = lst[0]
    if sum(1 for n in ref_nums if n in chosen) < len(ref_nums) * 0.8:
        return combined                    # the numbered lines are not these refs' notes
    linked = {n for n in ref_nums if n in chosen}
    # DEFER the defs to one contiguous block at the document END — the pipeline's standard
    # contract (the '## Footnotes' heading is inserted before the FIRST def, so defs left
    # interleaved where the side column was flattened would split the body with a
    # mid-document Footnotes section AND render 30+ note paragraphs inside the text flow).
    # Splice each chosen note line OUT of the flow (descending offsets)…
    deferred = []
    for n in sorted(linked, key=lambda n: chosen[n][0], reverse=True):
        start, end, text, _shaped = chosen[n]
        deferred.append((n, text))
        norm = norm[:start] + norm[end:]
    norm = re.sub(r'\n{3,}', '\n\n', norm)
    # …convert the refs regex-wise (position-independent)…
    norm = _PAREN_FN_REF_RE.sub(
        lambda m: f'[^{m.group(1)}]' if int(m.group(1)) in linked else m.group(0), norm)
    # …and append the defs ascending at the end.
    defs_block = '\n\n'.join(f'[^{n}]: {text}'
                             for n, text in sorted(deferred, key=lambda d: d[0]))
    return norm.rstrip() + '\n\n' + defs_block


_BIB_SECTION_HEADING_RE = re.compile(
    r'^#{1,4}\s*(?:\d+\.?\s*)?(?:references|bibliography|works cited|literature|sources)\s*$',
    re.IGNORECASE)
# "Comscore. 2012. The Power of…" / "Fuchs, Christian. 2014a. Digital…" / "Harvey, D. (2005)."
_AUTHOR_YEAR_ENTRY_RE = re.compile(r"^[A-ZÀ-ÖØ-Þ][^\n]{1,120}?[.,]\s+\(?(?:1[5-9]|20)\d\d[a-z]?\)?[.,:]")


def _demote_markers_in_bibliography_entries(combined):
    """A superscript INSIDE an author-year reference entry is part of the TITLE, not a note.

    tripleC 25cfb2ff: the reference list carries "Comscore. 2012. The Power of Like². How
    Social Marketing Works." — the white paper is "The Power of Like 2" — and the OCR's
    superscript became [^2]. While note 2's definition was missing that was merely a raw
    marker in the references; once the definition is recovered it LINKS, and a marketing
    white paper's title opens a footnote about Mao. A reference entry does not call
    footnotes; the digit goes back to being a digit.

    Only inside a headed reference section, only on a line shaped like an author-year entry,
    and never a definition line."""
    lines = combined.split('\n')
    in_bib = False
    changed = 0
    for i, line in enumerate(lines):
        stripped = line.strip()
        if stripped.startswith('#'):
            in_bib = bool(_BIB_SECTION_HEADING_RE.match(stripped))
            continue
        if not in_bib or '[^' not in stripped or stripped.startswith('[^'):
            continue
        if not _AUTHOR_YEAR_ENTRY_RE.match(stripped):
            continue
        new = re.sub(r'(?<=[A-Za-z])\[\^(\d{1,2})\](?!:)', r' \1', line)
        if new != line:
            lines[i] = new
            changed += 1
    if changed:
        print(f"  {changed} reference entr{'y' if changed == 1 else 'ies'} had a title superscript "
              f"read as a footnote marker — restored to a plain digit")
    return '\n'.join(lines)


def _demote_defless_citation_refs(combined):
    """2c0544c4: a doc whose ONLY footnote defs are a small author-affiliation universe
    (defs 1..N, N small) but whose body carries superscript VANCOUVER citations that the
    caret converters turned into footnote refs. Two demotion classes, both to BRACKET
    citations ("[13]") that the digestion-side NumberedBracketCitationLinker links to the
    ordinal bibliography (verified: a bracket single citation-links correctly even when a
    same-number affiliation def exists — 6c4e7d58's [4]):
    - numbers BEYOND the def universe matching a '^N. ' bibliography line ([^27]/[^74]);
    - numbers INSIDE the def universe but sitting OUTSIDE the author block — in this doc
      shape an affiliation marker only ever attaches to an author NAME in the front matter;
      a body superscript 13 cites bibliography entry 13, never the Potsdam Institute
      (the body-[^13]→affiliation link was the wrong-link failure the maintainer caught).
      Because the SAME numbers serve BOTH regimes (continuous ascending citations vs
      repeating affiliations), in-universe demotion additionally requires EVIDENCE that
      the body's superscripts are the citation regime: at least two beyond-universe
      bib-covered refs must exist. No evidence → in-universe body refs keep their markers.
    Unprefixed latex superscript RANGES ($^{2-4}$) under the same gates become [2-4] range
    citations, and adjacent demoted singles merge ([30][31] → [30,31]).
    Guards keep real footnote docs untouched: needs a contiguous-from-1, small (<=30) def
    universe AND a numbered bibliography covering the demoted number; def LINES are never
    touched; author-block occurrences keep their markers so affiliations stay linked."""
    defs = sorted({int(n) for n in re.findall(r'(?m)^\s*\[\^(\d+)\]\s*:', combined)})
    # NEAR-contiguous small universe: pypdf recovery can add genuine discursive footnotes
    # with a gap (6c4e7d58: affiliations 1-5 + recovered notes 7,8 — def 6's text was never
    # found), so strict contiguity would turn the whole pass off exactly when the number
    # spaces collide hardest. Coverage >= 70% of 1..max keeps random def sets excluded.
    if (len(defs) < 3 or defs[0] != 1 or defs[-1] > 30
            or len(defs) < defs[-1] * 0.7):
        return combined
    max_def = defs[-1]
    bib_nums = {int(n) for n in re.findall(r'(?m)^(\d{1,3})\.\s+\S', combined)}
    if not bib_nums:
        return combined

    # The author ZONE ends with the last actual author line: >= 2 markers, name-list shaped
    # (no sentence-terminal punctuation — body prose paragraphs are single md lines ending
    # '.', so they never qualify). Window is generous (60 lines) because repository cover
    # sheets push the real author line deep (2e9728f6: line 29); the SHAPE check is what
    # keeps abstract/body citations unshielded, not the window.
    zone_end = 0
    offset = 0
    for line in combined.split('\n')[:60]:
        line_end = offset + len(line) + 1
        stripped = line.strip()
        if (len(re.findall(r'\[\^\d{1,2}\]', stripped)) >= 2
                and not re.search(r'[.!?]\s*$', stripped)):
            zone_end = line_end
        offset = line_end

    def eligible(m, n):
        if n not in bib_nums:
            return False
        # def lines stay defs; author-block refs stay affiliation markers
        if m.start() == 0 or combined[m.start() - 1] == '\n':
            return False
        if combined[m.end():m.end() + 1] == ':':
            return False
        if n <= max_def and m.start() < zone_end:
            return False
        return True

    # EVIDENCE gate for the in-universe class: the regimes share numbers, so demoting an
    # in-universe body ref is only safe when the doc demonstrably cites by number — either
    # beyond-universe bib-covered [^N] refs exist, OR the body carries a real population of
    # LITERAL bracket citations ([4], [8*], [10,11] — 6c4e7d58's citation regime survives as
    # brackets wherever the sequence validator declined to promote them).
    beyond = sum(1 for m in re.finditer(r'\[\^(\d+)\]', combined)
                 if int(m.group(1)) > max_def and eligible(m, int(m.group(1))))
    literal_brackets = sum(
        1 for m in re.finditer(r'(?<!\^)\[(\d{1,3})\*{0,2}(?:\s*,\s*\d{1,3}\*{0,2})*\]',
                               combined)
        if m.start() > 0 and combined[m.start() - 1] != '\n'
        and int(m.group(1)) in bib_nums)
    demote_in_universe = beyond >= 2 or literal_brackets >= 5

    def repl(m):
        n = int(m.group(1))
        if not eligible(m, n):
            return m.group(0)
        if n <= max_def and not demote_in_universe:
            return m.group(0)
        return f'[{n}]'
    out = re.sub(r'\[\^(\d+)\]', repl, combined)

    if out != combined:
        # unprefixed latex superscript ranges ("$^{2-4}$") are the same citation regime
        def range_repl(m):
            a, b = int(m.group(1)), int(m.group(2))
            if a < b and a in bib_nums and b in bib_nums and b - a <= 10:
                return f'[{a}-{b}]'
            return m.group(0)
        out = re.sub(r'\$\^\{(\d{1,3})\s*[-–−]+\s*(\d{1,3})\}\$', range_repl, out)
        # merge adjacent demoted singles into one citation group
        prev = None
        while prev != out:
            prev = out
            out = re.sub(r'\[(\d{1,3}(?:,\d{1,3})*)\]\[(\d{1,3})\]', r'[\1,\2]', out)
    return out


# A heading numbered in a NON-Arabic regime: Roman ('IV. RESULTS') or lettered ('A. DATASET').
# Their presence means the Arabic numbers are not the document's only tier, so the Arabic-only
# levelling below has to stand down. Uppercase-only, and the number must be followed by real
# title text, so a sentence opening "I." or a bare initial cannot qualify.
_OTHER_REGIME_HEADING_RE = re.compile(
    r'(?m)^#{1,6}[ \t]+[*_`]*(?:[IVXLC]{1,6}|[A-H])[.)][ \t]+\S')


def _numbered_heading_depth(text, bare_tops=False):
    """Outline depth a heading's own section number declares: '3.' → 1, '8.1' → 2, '4.1.1' → 3.

    None when the leading token is not a section number. A MULTI-part number needs no separator
    ('8.1 Towards…'), a single-part one must carry a '.' or ')' — otherwise '1984 and the
    Surveillance State' would read as section 1984. Components are capped at two digits for the
    same reason.

    Leading markdown EMPHASIS is stripped first: Mistral wraps a heading it read as bold/italic
    type ('## **4. Analysis of the Impacts**', '## *4.1 Domestic Influences*'), and those markers
    hid the number from this parser — d4c0b31e's whole section 4 stayed scattered across h3/h4/h5
    while sections 1-3 sat at h2.
    """
    text = text.lstrip('*_`').lstrip()
    m = re.match(r'^(\d{1,2}(?:\.\d{1,2})+)[.)]?\s', text)
    if m:
        return m.group(1).count('.') + 1
    if re.match(r'^\d{1,2}[.)]\s', text):
        return 1
    # `bare_tops` = this document demonstrably numbers its top-level sections with no separator
    # at all ('2 Background and Related Work'). Only the caller can know that, and only from
    # CORROBORATION — see _bare_number_tops.
    if bare_tops and re.match(r'^\d{1,2}\s+\S', text):
        return 1
    return None


def _bare_number_tops(headings):
    """Does this document number its top-level sections with NO separator ('2 Background')?

    Unknowable from one heading — '5 Reasons to Switch' is a title. It becomes knowable from the
    document: if a bare-number heading's number also opens a DOTTED heading ('2.1 CS Functions'),
    that bare heading is the dotted one's parent, and two such corroborations settle it for the
    whole document. Without this the parent tier is invisible and its own subsections get pinned
    at the same level as it (1313c1a2: '2 Background' and '2.1 CS Functions' both h2).
    """
    dotted_firsts, bare = set(), []
    for text in headings:
        t = text.lstrip('*_`').lstrip()
        m = re.match(r'^(\d{1,2})\.\d{1,2}', t)
        if m:
            dotted_firsts.add(m.group(1))
            continue
        m = re.match(r'^(\d{1,2})\s+\S', t)
        if m:
            bare.append(m.group(1))
    return sum(1 for n in bare if n in dotted_firsts) >= 2


def _level_numbered_headings(combined):
    """Make heading LEVELS agree with the section numbers the headings carry.

    Mistral assigns a level from how big the type looked on that page, so sibling sections drift
    apart: 7fa30289's ten top-level sections alternated h1/h2 at random ('5. Co-action' ended up
    ABOVE '6. Self-organization'), and 8.1-8.4 sat at the SAME level as their own parent section
    8 while 8.5 became h3. The number is unambiguous structure — 8.1 is a child of 8 by
    definition — so it decides, and the TOC inherits a real hierarchy.

    Minimal churn on purpose: the SHALLOWEST depth the body actually carries keeps whatever level
    the document already uses MOST for it (ties resolve DEEPER, so sections nest under an
    unnumbered title h1 rather than being promoted to sit beside it), and the other depths are
    derived from it. Unnumbered headings — the title, 'Abstract', 'Footnotes' — are never touched.
    Needs >= 3 numbered headings, so a document with one stray 'Introduction 1.' is left alone.

    The anchor is the shallowest depth PRESENT, not depth 1, because OCR sometimes drops the
    top-level headings outright and leaves only subsections (1313c1a2: thirteen '2.1'/'3.2'-style
    headings spread across h1/h2/h3 with no numbered parent anywhere). Its level is then clamped
    to at least its own depth — a depth-2 heading is never an h1 — so a document missing its
    parent tier still gets room for one.

    Bails entirely on a MULTI-REGIME outline (Roman chapters over lettered sections over Arabic
    subsections — 1ee13ed9: 'IV. RESULTS' > 'A. ANTICIPATED TENDENCY' > '1. OVERALL RESULTS').
    There the Arabic tier is the DEEPEST one, so levelling it at its own majority would hoist
    real subsections up beside the chapters. Only the other regimes carry the evidence that would
    place it, and this pass cannot read them — so it declines rather than guesses.
    """
    if len(_OTHER_REGIME_HEADING_RE.findall(combined)) >= 2:
        return combined, []

    lines = combined.split('\n')
    heads = [(i, m.group(1), m.group(2))
             for i, m in ((i, re.match(r'^(#{1,6})[ \t]+(\S.*)$', l)) for i, l in enumerate(lines))
             if m]
    bare_tops = _bare_number_tops([t for _i, _h, t in heads])
    hits = []
    for i, hashes, text in heads:
        depth = _numbered_heading_depth(text, bare_tops)
        if depth is not None:
            hits.append((i, len(hashes), depth))

    if len(hits) < 3:
        return combined, []

    anchor_depth = min(depth for _i, _lvl, depth in hits)
    freq = {}
    for _i, lvl, depth in hits:
        if depth == anchor_depth:
            freq[lvl] = freq.get(lvl, 0) + 1
    base = max(lvl for lvl, n in freq.items() if n == max(freq.values()))
    base = max(base, anchor_depth)

    relevelled = []
    for i, lvl, depth in hits:
        want = min(6, base + depth - anchor_depth)
        if want == lvl:
            continue
        relevelled.append((re.sub(r'^#+[ \t]+', '', lines[i])[:48], lvl, want))
        lines[i] = '#' * want + lines[i][lvl:]
    return '\n'.join(lines), relevelled


def _demote_list_leadin_headings(combined):
    """A colon-terminated SENTENCE that introduces the list under it is a lead-in, not a heading.

    Mistral promotes it whenever the print sets it in bold ('## Aspects of emergence are:' —
    7fa30289, flagged by the maintainer), which puts a fragment in the table of contents and
    breaks the sentence off from the list that completes it. The same document proves the intent:
    its parallel construction two paragraphs down, 'Aspects of self-organisation are:', was left
    as prose because the print did not bold it.

    Gated to leave real headings alone: must end in ':', must be followed immediately by a list,
    and must read as a SENTENCE — >= 3 words in sentence case. A title-case heading over a list
    ('## Key Findings:') keeps its level, and so does any numbered section heading.
    """
    lines = combined.split('\n')
    demoted = []
    for i, line in enumerate(lines):
        m = re.match(r'^(#{1,6})\s+(.+?):\s*$', line)
        if not m:
            continue
        text = m.group(2).strip()
        words = text.split()
        if len(words) < 3 or len(text) > 90:
            continue
        if re.match(r'^(?:\d+(?:\.\d+)*|[IVXLC]+|[A-Z])[.)]\s', text):
            continue                                   # '3.1 Methods:' is a real heading
        # Sentence case: at most one capitalised word after the first (a proper noun).
        if sum(1 for w in words[1:] if w[:1].isupper()) > 1 or text.isupper():
            continue
        nxt = next((l.strip() for l in lines[i + 1:i + 3] if l.strip()), '')
        if not re.match(r'^(?:[-*+]\s|\d{1,3}[.)]\s)', nxt):
            continue                                   # only a LIST completes a lead-in
        lines[i] = text + ':'
        demoted.append(text)
    if demoted:
        print(f"  Demoted {len(demoted)} list lead-in(s) from heading to prose: "
              + ', '.join(f'"{d}"' for d in demoted[:4])
              + (' …' if len(demoted) > 4 else ''))
    return '\n'.join(lines)


def _drop_substituted_marker_duplicates(combined, recovered):
    """Remove def paragraphs opening with a SUBSTITUTED superscript-letter marker whose text pypdf
    has just recovered under its real number — otherwise the note renders twice, once unlinkable."""
    heads = {re.sub(r'[^a-z0-9]+', ' ', (t or '').lower()).strip()[:40] for _n, t in recovered}
    heads.discard('')
    if not heads:
        return combined
    opener = re.compile(r'^\s*' + _SUP_LETTER + r'\s')
    paras = re.split(r'\n\s*\n', combined)
    kept = []
    for para in paras:
        head = re.sub(r'[^a-z0-9]+', ' ',
                      opener.sub('', para.strip()).lower()).strip()[:40]
        if opener.match(para.strip()) and head in heads:
            continue
        kept.append(para)
    if len(kept) == len(paras):
        return combined              # nothing to drop — leave the text byte-identical
    return '\n\n'.join(kept)


def _norm_note_text(text):
    return re.sub(r'[^a-z0-9]+', ' ', (text or '').lower()).strip()


def _strip_declared_page_chrome(recovered, response_dict):
    """Drop a trailing page header/footer from text-layer-recovered defs. pypdf reads the page
    foot straight through, so the last note on a page arrives with the running footer glued on
    ("…cf. Fuchs/Hofkirchner/Klauninger (2001) © Vienna University of Technology 2003.",
    7fa30289 — on every one of its nine notes). Only strings the OCR itself DECLARED as that
    document's header/footer are removed, and only at the very end of a def."""
    chrome = set()
    for page in (response_dict or {}).get('pages') or []:
        for key in ('footer', 'header'):
            for line in str(page.get(key) or '').split('\n'):
                line = line.strip()
                if len(line) >= 10 and not line.isdigit():
                    chrome.add(line)
    if not chrome:
        return recovered
    out = []
    for num, text in recovered:
        t = (text or '').rstrip()
        changed = True
        while changed:
            changed = False
            for c in chrome:
                if t.endswith(c) and len(t) > len(c) + 20:
                    t = t[:-len(c)].rstrip()
                    changed = True
        out.append((num, t))
    return out


_SECTION_HEADING_LINE_RE = re.compile(r'(?m)^#{1,6}[ \t]+(?:(\d{1,2})(?:\.\d{1,2})*\.?[ \t]+)?(\S.*)$')
_NON_ALNUM_RE = re.compile(r'[^a-z0-9]+')


def _drop_section_heading_defs(recovered, combined):
    """Refuse a text-layer "definition" that is a numbered SECTION of the article.

    The layer extractor reads "N Capitalised text" as a note, and a numbered section heading
    has that shape exactly: "2 The Limits of Laplace´s Demon" + its first paragraph shipped as
    footnote 2 (8c40a2a0 — five sections became five notes nobody points to, each a second copy
    of body text). The OCR is the witness: it printed the same words as a HEADING carrying the
    same number (or none), so the layer line is that heading and not a note.
    """
    headings = []
    for m in _SECTION_HEADING_LINE_RE.finditer(combined):
        folded = _NON_ALNUM_RE.sub('', m.group(2).lower())
        if len(folded) >= 8:
            headings.append((m.group(1), folded))
    if not headings:
        return recovered
    kept = []
    for num, text in recovered:
        folded = _NON_ALNUM_RE.sub('', text.lower())
        if any(folded.startswith(h) and (hn is None or int(hn) == num) for hn, h in headings):
            continue
        kept.append((num, text))
    return kept


_NOTE_BLOCK_LINE_RE = re.compile(r'^\s*(\d{1,3})\s+\S')


_PAGE_ANCHOR_IN_PARA_RE = re.compile(r'<a class="pageNumber"[^>]*></a>')


def _absorb_numbered_body_twins(combined, recovered):
    """A recovered note whose OCR copy was left in the BODY as a plain paragraph
    ("7 Marx formulated the general law…") — the layout classifier said `unknown`, so the OCR's
    own page-foot note was never harvested, and the text-layer recovery then minted the same
    note again under [^7]. The reader got it twice: once linked, once as stray body prose.

    Evidence for "same note": the paragraph opens with the note's NUMBER followed by the same
    40 normalised characters, and exactly one body paragraph does. The twin leaves the body; if
    the recovered text is a truncated PREFIX of the OCR copy (pypdf stopped at the page end —
    "…a consolidated surplus-"), the complete OCR copy becomes the definition. The body sentence
    the note interrupted is re-glued when the two halves read as one sentence."""
    from ingestion.pdf.pdf_shared import continues_across_break
    paras = []
    for para in re.split(r'\n\s*\n', combined):
        # A page-foot note BLOCK the OCR left as one paragraph, a note per line ("6 https://
        # engelliweb.com/⏎7 Last accessed on…", 749b9c6b): each line is its own candidate twin.
        lines = para.strip().split('\n')
        nums = [_NOTE_BLOCK_LINE_RE.match(ln) for ln in lines]
        if (len(lines) > 1 and all(nums)
                and [int(m.group(1)) for m in nums]
                == list(range(int(nums[0].group(1)), int(nums[0].group(1)) + len(lines)))):
            paras.extend(lines)
        else:
            paras.append(para)
    replacements = {}
    drop = set()
    body_tails = {}     # twin index -> the body text glued onto it across a page break
    for num, text in recovered:
        # The layer gives "&" where the OCR's markdown has "&amp;", and a note the layer cut
        # short of forty characters is compared over the length it has (df532d32 note 13).
        head = _norm_note_text(_html.unescape(text or ''))[:40]
        if len(head) < 25:
            # A short note (a bare URL) has too little text for an opening to prove anything —
            # it is the same note only when the WHOLE of it agrees.
            if len(head) < 10:
                continue
            whole = re.compile(r'^\s*' + str(num) + r'\s+(?=\S)')
            exact = [i for i, p in enumerate(paras)
                     if whole.match(p) and _norm_note_text(whole.sub('', p, count=1)) == head]
            if len(exact) == 1:
                drop.add(exact[0])
            continue
        # ANY leading number: in a renumbered document the body copy still carries the PRINTED
        # number ("15 Podkorny's entry…") while the recovered note is [^14] (99a9fa50). Forty
        # matching characters are the identity; the number is only the shape of a note line.
        opener = re.compile(r'^\s*\d{1,3}\s+(?=\S)')
        hits = [i for i, p in enumerate(paras)
                if not p.lstrip().startswith(('[^', '#', '>', '|'))
                and opener.match(p)
                and _norm_note_text(_html.unescape(opener.sub('', p, count=1)))[:len(head)]
                == head]
        if len(hits) != 1:
            continue
        i = hits[0]
        body = opener.sub('', paras[i].strip(), count=1).strip()
        # The page joiner glues the next page's first line onto a page's LAST paragraph — here a
        # page-foot note the OCR left as plain prose — so the twin can end in body text the note
        # never had: "…devalued through their exclusion'. <a pageNumber 16> open access is now
        # established enough…" (6fea839e). The layer's copy says where the note stops; what
        # follows the page anchor and is not in it is the body sentence the page break split,
        # and dropping the twin dropped it with the note.
        anchor = list(_PAGE_ANCHOR_IN_PARA_RE.finditer(body))
        if anchor:
            tail = body[anchor[-1].start():].strip()
            tail_text = _norm_note_text(_PAGE_ANCHOR_IN_PARA_RE.sub(' ', tail))
            if len(tail_text) >= 20 and tail_text[:40] not in _norm_note_text(text or ''):
                body_tails[i] = tail
                body = body[:anchor[-1].start()].strip()
        rec = _norm_note_text(re.sub(r'[-‐‑]\s*$', '', text or ''))
        if len(_norm_note_text(body)) > len(rec) and _norm_note_text(body).startswith(rec):
            replacements[num] = body
        elif len(_norm_note_text(body)) > len(rec) * 1.3:
            # Far longer than what the layer gave (its extraction stops at a cap): a long note —
            # a dictionary entry running half a page — would lose everything past the cap if
            # the body copy were simply dropped. The OCR's copy is the complete one.
            replacements[num] = re.sub(r'\s*\n\s*', ' ', body)
        drop.add(i)
    if not drop:
        return combined
    kept = []
    for i, p in enumerate(paras):
        if i in drop:
            tail = body_tails.get(i)
            if tail:
                # Back onto the unfinished sentence above the page-foot notes ("If so," + "open
                # access is now…"); with no such sentence it stays where it was, as its own
                # paragraph — never dropped.
                j = len(kept) - 1
                while j >= 0 and (kept[j].lstrip().startswith('[^')
                                  or re.match(r'\s*\d{1,3}\s+\S', kept[j])):
                    j -= 1
                words = _PAGE_ANCHOR_IN_PARA_RE.sub(' ', tail).strip()
                if (j >= 0 and kept[j].strip()
                        and not kept[j].lstrip().startswith(('#', '>', '|'))
                        and continues_across_break(kept[j].split('\n')[-1], words)):
                    kept[j] = kept[j].rstrip() + ' ' + tail
                else:
                    kept.append(tail)
            continue
        if (i - 1 in drop and kept and kept[-1].strip()
                and not kept[-1].lstrip().startswith(('[^', '#', '>', '|'))
                and continues_across_break(kept[-1].split('\n')[-1], p)):
            kept[-1] = kept[-1].rstrip() + ' ' + p.lstrip()
            continue
        kept.append(p)
    out = '\n\n'.join(kept)
    for num, body in replacements.items():
        out = re.sub(r'(?m)^\[\^' + str(num) + r'\]:[^\n]*',
                     lambda _m, n=num, b=body: f'[^{n}]: {b}', out, count=1)
    return out


def _pypdf_footnote_run(pypdf_defs_by_page, page_offsets=None):
    """Top number of a continuous PAGE-BOTTOM footnote run in the PDF's own text layer, else 0.

    Independent evidence of the document's footnote universe for the case where the OCR dropped
    the superscript MARKERS wholesale: the surviving-ref ceiling is then 0-2 and everything above
    it gets binned, even though pypdf can see every note sitting at the bottom of its page.

    "A run" is deliberately narrow, because the same "N + text at line start" shape is also how a
    numbered BIBLIOGRAPHY reads: it must start at 1, cover >= 70% of 1..top (one un-extracted def
    is tolerated — a lowercase opener like "6  cf. …"), span >= 3 pages, and ascend WITH the
    pages — and no page may carry more than 4 of them, which is what separates two notes at a
    page foot from twenty stacked reference entries.
    """
    page_offsets = page_offsets or {}
    first_page = {}
    per_page = {}
    for page_idx in sorted(pypdf_defs_by_page):
        off = page_offsets.get(page_idx, 0)
        for n, _text in pypdf_defs_by_page[page_idx]:
            n += off
            if 1 <= n <= 300:
                per_page[page_idx] = per_page.get(page_idx, 0) + 1
                first_page.setdefault(n, page_idx)
    if len(first_page) < 3 or 1 not in first_page:
        return 0
    if max(per_page.values()) > 4 or len(per_page) < 3:
        return 0
    nums = sorted(first_page)
    pages = [first_page[n] for n in nums]
    if any(b < a for a, b in zip(pages, pages[1:])):
        return 0                       # note N+1 printed before note N — not a run
    top = nums[-1]
    if len(nums) < top * 0.7:
        return 0                       # too holey to be a continuous printed sequence
    return top


def _drop_defs_repeating_another_number(combined):
    """Two definitions under ONE number, where one of them is word for word the note the
    document also holds under ANOTHER number.

    The OCR read note 8's printed number as 9, so the page offered two notes numbered 9; the
    layer recovery then brought the real note 8 back under its own number. The mislabelled
    copy is the same text a second time, and standing first under 9 it is what marker 9
    opened — note 8 (9c7e6724). It goes; the note keeps its place under its real number.
    Only on that exact shape: a shared number, and a twin elsewhere. Returns
    (combined, [(shared number, the number the note really has)])."""
    lines = combined.split('\n')
    by_num = {}
    for i, line in enumerate(lines):
        m = re.match(r'^\[\^(\d+)\]:[ \t]*(.+)$', line)
        if m:
            by_num.setdefault(int(m.group(1)), []).append(
                (i, _norm_note_text(_html.unescape(m.group(2)))))
    drop, out = set(), []
    # A book whose notes restart every chapter shares MOST of its numbers, and repeats its
    # short citations under many of them ("Raymond, The Cathedral and the Bazaar." — f07b7fff,
    # where reading that as a mislabelled copy re-pointed four markers). This is for the one
    # slip in an otherwise singly-numbered document, and a misread number lands next door.
    if sum(len(group) > 1 for group in by_num.values()) > 2:
        return combined, []
    for number, group in by_num.items():
        if len(group) != 2:
            continue
        for i, text in group:
            if len(text) < 30:
                continue
            twin = next((other for other, others in by_num.items()
                         if abs(other - number) == 1 and len(others) == 1
                         and len(others[0][1]) >= 30
                         and difflib.SequenceMatcher(
                             None, text[:80], others[0][1][:80], autojunk=False).ratio() >= 0.9),
                        None)
            if twin is not None:
                drop.add(i)
                out.append((number, twin))
                break
    if not drop:
        return combined, []
    return '\n'.join(line for i, line in enumerate(lines) if i not in drop), out


_GAP_NOTE_LINE_RE = re.compile(r'^(\d{1,3}) (["\'\u201c\u2018(]?[A-Z].{15,})$')


def _adopt_gap_filling_note_lines(combined):
    """Numbered lines stranded in the body that are exactly the notes the document is missing.

    320fda56 has definitions 5 and 8; between two body paragraphs sit the lines "6 Taken from
    http://v.youku.com/…" and "7 Taken from http://v.youku.com/…". The OCR dropped both
    superscripts in the text, so nothing licensed the lines as notes and they shipped as prose.
    The licence here is the GAP: a run of consecutive numbered lines whose numbers no definition
    holds, standing between two numbers that definitions do hold, filling the hole completely.
    A numbered list in the prose does not land in a hole in the note sequence and close it.

    Returns (combined, adopted_numbers)."""
    def_nums = {int(n) for n in re.findall(r'(?m)^\[\^(\d+)\]:', combined)}
    if len(def_nums) < 2:
        return combined, []
    lines = combined.split('\n')
    adopted, drop = [], set()
    i = 0
    while i < len(lines):
        m = _GAP_NOTE_LINE_RE.match(lines[i])
        if not m:
            i += 1
            continue
        run, j, expect = [], i, int(m.group(1))
        while j < len(lines):
            if not lines[j].strip():
                j += 1
                continue
            mm = _GAP_NOTE_LINE_RE.match(lines[j])
            if not mm or int(mm.group(1)) != expect:
                break
            run.append((j, expect, mm.group(2)))
            expect += 1
            j += 1
        first, last = run[0][1], run[-1][1]
        if (first - 1 in def_nums and last + 1 in def_nums
                and not any(n in def_nums for _l, n, _t in run)):
            for line_idx, n, text in run:
                drop.add(line_idx)
                adopted.append((n, text.strip()))
            i = run[-1][0] + 1
        else:
            i += 1
    if not adopted:
        return combined, []
    body = '\n'.join(line for k, line in enumerate(lines) if k not in drop)
    body = re.sub(r'\n{3,}', '\n\n', body).rstrip()
    body += '\n\n' + '\n\n'.join(f'[^{n}]: {t}' for n, t in adopted)
    return _order_trailing_def_block(body), [n for n, _t in adopted]


_LAYER_DEFS_CACHE = {}


def _layer_printed_number(def_text, page_idx, pdf_path):
    """The number the PDF prints in front of this note on page `page_idx`, read from the text
    layer's own note block by the note's words — one clear match, else None."""
    if not def_text or pdf_path is None:
        return None
    try:
        if _LAYER_DEFS_CACHE.get('path') != pdf_path:
            _LAYER_DEFS_CACHE.clear()
            _LAYER_DEFS_CACHE.update(path=pdf_path, defs=extract_pypdf_footnote_defs(pdf_path))
        page_defs = _LAYER_DEFS_CACHE['defs'].get(page_idx) or []
    except Exception:
        return None
    mine = re.sub(r'[^a-z0-9]+', '', def_text.lower())[:40]
    if len(mine) < 15:
        return None
    hits = {n for n, t in page_defs
            if re.sub(r'[^a-z0-9]+', '', (t or '').lower()).startswith(mine[:25])}
    return next(iter(hits)) if len(hits) == 1 else None


_NUMBER_TAIL_SITE_RE = re.compile(r'\d:$|[A-Za-z/]\(\d{1,4}\)$')


def _marker_seam_witnesses(ptext, num):
    """Every way footnote marker `num` can render in a pypdf text layer, tightest shape first.

    Yields (match, (word, punct, follow)) — the seam MINUS the digit. The caller rebuilds the
    digitless pattern from it and only inserts where that pattern is absent from the text layer
    and unique in the markdown, so a loose shape here costs a failed candidate, not a wrong link.
    """
    shapes = (
        # glued digit-first, marker inside the punctuation:  "reviewed1. The" / "systems5: the"
        (rf'([A-Za-z]{{3,}})\s?{num}([.,;:!?])\s+([A-Za-z]{{2,}})', 3),
        # …the same leading into a quotation: 'In 1958, he said2: “The Tatsepao, or…' (25cfb2ff).
        (rf'([A-Za-z]{{3,}}){num}([,;:])\s+["\'“‘]([A-Za-z]{{2,}})', 3),
        # glued punct-first, also after digits/parens:       "…Aniekwe et al. (2012).2 The"
        (rf'([A-Za-z0-9)\]]{{2,}}[.,;:!?]){num}\s+([A-Za-z]{{2,}})', 2),
        # …and the sentence after it opening on a one-letter word: "CC BY-NC-SA 2.0).8 A few
        # months before" (08a2e7a9).
        (rf'([A-Za-z0-9)\]]{{2,}}[.!?]){num}\s+([AI])(?= [a-z])', 2),
        # line-start marker (the superscript opened a text run):   "ESD.\n1 For"
        (rf'([A-Za-z]{{2,}}[.!?)])\n{num} ([A-Za-z]{{2,}})', 2),
        # line-end marker (the superscript closed one):            "2010). 2\nThis"
        (rf'([A-Za-z0-9)\]]{{2,}}[.!?]) {num}\n([A-Za-z]{{2,}})', 2),
        # digit ALONE on its own line between the punct line and the continuation —
        # cece961b: "…(Chouhan et al., 2017).⏎4⏎The regulation states…"
        (rf'([A-Za-z0-9)\]]{{2,}}[.,;!?])\s*\n{num} ?\n\s*([A-Za-z]{{2,}})', 2),
        # NO punctuation anywhere near the marker — the marker is glued straight onto a word and
        # the sentence simply carries on ("…the duality of structure4 because the structural…",
        # "…in capitalism7 because…", and a heading's own note: "1. Introduction1⏎In recent…").
        # Nothing but gluedness distinguishes this from a number in the prose, which is why the
        # word must be a real word (4+ letters) and the whole-document uniqueness check does the
        # actual deciding. 7fa30289 loses 3 of its 9 notes without this shape.
        # Any LETTER, not just ASCII: "AzTVdən Seçmələr2 are" (749b9c6b) lost its marker because
        # the word's last ASCII run is one character long.
        (rf'([^\W\d_]{{4,}}){num}\s+([A-Za-z]{{2,}})', 2),
        # …where the layer letter-spaces the word after it: "the data structure7 o f  a  MMORPG’s
        # character" (c7c6db2b). The caller reads the space inside the follow word as optional.
        (rf'([^\W\d_]{{4,}}){num}\s+([a-z] [a-z])(?= )', 2),
        # glued onto a closing paren or a citation YEAR, punctuation AFTER the marker:
        # "(see figure 4)6: dispositions…", "(see also Oberquelle 19919). This…" — up to two
        # punctuation marks, because a marker inside a parenthetical closes both at once (").").
        # A digit-ended word must be a whole four-digit YEAR: "January 6, 1941, President" is
        # otherwise a witness for marker 41 on the word "19", and being the first page to
        # witness anything it took the rescue away from the real site (d943d806 "Sighele41,").
        (rf'((?:[A-Za-z0-9)\]]+[A-Za-z)\]]|(?<!\d)\d{{4}})){num}([.,;:!?)\]]{{1,2}})\s+([A-Za-z]{{2,}})', 3),
        # marker between a closing quote and the sentence period: "…these miseries”67. The rule"
        (rf'([A-Za-z]{{3,}}["\'’”]){num}([.,;:!?])\s+([A-Za-z]+)', 3),
        # …the same with the marker set off by a space, after a closing quote or the closing
        # parenthesis of a reference: "…individual journals” 1. Data for", "…publish ”5. Most",
        # "(NUJ 2012, 2) 6. The NUJ shares" (95d37f35, four of its notes unlinked). Only before
        # sentence punctuation and a capital, so "items 5 and 6. The" is not this shape.
        (rf'([A-Za-z]{{3,}} ?["\'’”]) {num}([.,;:!?])\s+([A-Z][a-z]+)', 3),
        (rf'([A-Za-z]{{3,}} ?["\'’”]){num}([.,;:!?])\s+([A-Z][a-z]+)', 3),
        (rf'([A-Za-z0-9]{{1,}}[)\]]) {num}([.,;:!?])\s+([A-Z][a-z]+)', 3),
        # the marker standing free MID-sentence: "…incentives for webmasters 7 to operate…",
        # "…spelt out by Google 8 as: …" (a60f6c3c). A number that belongs to the prose is still
        # in the OCR text and so can never match the digitless seam the caller searches for.
        (rf'([A-Za-z]{{4,}}) {num} ([a-z]{{2,}})', 2),
        # a closing QUOTE then the sentence period, marker after both (the American
        # quote-then-period order): "…interpreting it adequately”.1 Presumably" (d7322ddc). The
        # OCR renders the quote glyph its own way, so the caller matches quotes as a class.
        # The quote+period ride in the WORD group so the marker is inserted after them, where the
        # print has it.
        (rf'([A-Za-z]{{3,}}["\'’”][.,;:!?]){num}\s+([A-Z][a-z]+)', 2),
        # the marker standing FREE between two sentences — a layer that sets the superscript as
        # its own word: "…or implicitly supremacist. 1 But, as Yarden Katz…" (c45b67a0, all four
        # of its markers). Sentence end before, capitalised opener after, on one line.
        (rf'([A-Za-z]{{4,}}[.!?]) {num} ([A-Z][a-z]+)', 2),
    )
    for pattern, groups in shapes:
        # A bracketed LABEL is not a word carrying a superscript: "…around the world” [IT12]. The"
        # cites interview IT12, and the bracket-closing shape read it as "IT" + marker 12 + "].",
        # planting a marker that opened the issue's note 12 (5195dc2b, an issue whose interview
        # codes run [IT05]…[GR21]). A word opened by "[" and closed by "]" is skipped, and the
        # next match of the same shape gets its turn.
        # Nor is the tail of a clock time ("Date: Wed, 23 Jul 2008 22:01:44 GMT" read as "01:" +
        # marker 44 — architecture-ofcomputer-hardware) or of a document code with a bracketed
        # number fused to it ("working paper OCDE/GD(92)58, Paris" read as "(92)" + marker 58 —
        # fabrizio2023the). Both planted a marker that opened an unrelated note.
        m = next((mm for mm in re.finditer(pattern, ptext)
                  if not (ptext[mm.start() - 1:mm.start()] == '['
                          and ']' in ptext[mm.end(1):mm.end(1) + len(str(num)) + 2])
                  and not _NUMBER_TAIL_SITE_RE.search(ptext[max(0, mm.end(1) - 12):mm.end(1)])),
                 None)
        if not m:
            continue
        if groups == 3:
            yield m, (m.group(1), m.group(2), m.group(3))
        else:
            yield m, (m.group(1), '', m.group(2))


def _plain_digit_marker_site(body, num, home_text):
    """The marker of an unlinked note, still standing in the body as a plain digit glued to the
    end of a sentence: "…identity in social web platforms.1 It thus rests on…" (c8c7c8b6).

    The seam hunt reads what FOLLOWS the marker from the text layer, and a layer that sets the
    superscript at the end of its line continues with some other line entirely ("platforms. 1⏎
    The definition of…"), so its seam never matches the markdown. Here the markdown's own digit
    is the evidence instead: it must be the only such site in the body, and the page the note
    is printed on must carry the same words with the same number straight after them. Returns
    (match, prefix length) in the rescue's own shape, or None."""
    sites = list(re.finditer(
        rf'[A-Za-z]{{4,}}[.!?]["\'’”)]?({num})(?=\s+["\'“‘(]?[A-Z])', body))
    if len(sites) != 1:
        return None
    m = sites[0]
    before = re.sub(r'[^a-z0-9]+', '', body[max(0, m.start() - 60):m.start(1)].lower())[-24:]
    layer = re.sub(r'[^a-z0-9]+', '', (home_text or '').lower())
    if len(before) < 12 or layer.count(before + str(num)) != 1:
        return None
    return m, m.start(1) - m.start()


# A def-shaped entry opening a page FOOTER: "1 As examined in section 2: …" / "1. Text…".
_FOOTER_RESCUE_DEF_RE = re.compile(r'(?m)^\s*(\d{1,2})[.)]?[ \t]+(?=[A-Z(‘“"\'])')


def _rescue_refless_footer_footnotes(combined, response_dict, pdf_path,
                                     page_local_to_global=None):
    """A footnote whose in-text marker Mistral dropped ENTIRELY and whose definition landed in
    the page FOOTER (5c548774: printed "…interventions were reviewed¹." OCR'd with no marker at
    all — zero refs, so classification fell to 'none' and no recovery path ever ran, while the
    def sat in the footer field). For each footer def-shaped entry whose number has no in-text
    ref: use the PDF TEXT LAYER as the marker witness — the print seam survives there in one of
    two conventions, "reviewed1. The" (marker before the sentence period) or "risk.9 This"
    (after it) — insert the marker at the seam (which must match EXACTLY ONCE in the whole
    document; ambiguity skips) and fold the def in. The marker gets a FRESH number when the
    printed one is already taken (this doc's author affiliations occupy [^1..14] — reusing the
    printed 1 would wrong-link to an affiliation). Returns (combined, rescued_count).

    TWO NUMBER SPACES, and conflating them is the trap (deloitte c132): a footer/text-layer
    candidate carries the PRINTED number, but a renumbered doc's markdown markers live in the
    GLOBAL space, and the two drift apart at every lost marker (deloitte lost printed 29, so
    markdown [^30] sits where print has 31). The "ref exists but no def — this candidate IS the
    missing definition" branch then attached printed note 30 (Wilcock) to markdown [^30]
    (printed 31, Carney) — a confidently wrong definition, invisible to every count. When
    `page_local_to_global` (the renumbering's own per-page printed→global maps) is provided and
    non-empty, a printed-space candidate is TRANSLATED through its page's map before any
    markdown-side decision; an untranslatable candidate may still be rescued by seam insertion
    under a FRESH number (positionally witnessed), but never attached to a same-numbered ref."""
    # Candidate set 1 — FOOTER defs (def stranded in the footer field, no def in combined).
    # Candidates are (page_idx, num, def_text, printed_space): sets 1 and 3 carry the PRINTED
    # number (footer text / text layer), set 2's numbers are already markdown-space.
    candidates = []
    for page in response_dict.get('pages', []):
        footer = (page.get('footer') or '').strip()
        if not footer:
            continue
        starts = list(_FOOTER_RESCUE_DEF_RE.finditer(footer))
        for k, m in enumerate(starts):
            end = starts[k + 1].start() if k + 1 < len(starts) else len(footer)
            text = re.sub(r'\s+', ' ', footer[m.end():end]).strip()
            if len(text) >= 20:
                candidates.append((page.get('index'), int(m.group(1)), text, True))
    # Candidate set 2 — ORPHANED defs already IN combined (c2d6bdb1: the Notes-section defs
    # converted fine, only the in-text superscripts were dropped). def_text None = marker-only
    # rescue, and the marker MUST keep the def's own number to link to it.
    orphan_defs = [(int(m.group(1)), m.group(2))
                   for m in re.finditer(r'(?m)^\[\^(\d{1,3})\]:[ \t]*(.*)$', combined)]

    if not pdf_path:
        return combined, 0
    try:
        page_texts = extract_pypdf_page_texts(pdf_path)
    except Exception:
        return combined, 0

    def _norm_head(t):
        # A link's first thirty characters are its host and path stem, shared by every other
        # note citing the same site — "https www youtube com watch v " names no page.
        width = 70 if re.match(r'\s*(?:https?://|www\.)', t or '') else 30
        return re.sub(r'[^a-z0-9]+', ' ', (t or '').lower()).strip()[:width]

    # PAGE-ANCHOR each orphan def by finding the page whose text layer carries its opening words.
    # A page-bottom note and the marker that calls it are printed on the SAME page, so this turns
    # a whole-document seam hunt (first regex hit anywhere wins — and for a one-digit number the
    # first hit is very often the wrong page) into a single-page one.
    page_norm = {idx: re.sub(r'[^a-z0-9]+', ' ', (t or '').lower())
                 for idx, t in page_texts.items()}
    orphan_text = {}
    for num, def_text in orphan_defs:
        orphan_text.setdefault(num, def_text)
        head = _norm_head(def_text)
        home = None
        if head:
            homes = [idx for idx, nt in page_norm.items() if head in nt]
            if not homes:
                # The layer breaks a URL where the line wraps ("…/watch?v=2X Rc389…"), so a note
                # that is only a link finds no page by its words. Compare with the spaces out.
                tight = head.replace(' ', '')
                if len(tight) >= 20:
                    homes = [idx for idx, nt in page_norm.items()
                             if tight in nt.replace(' ', '')]
            if len(homes) == 1:
                home = homes[0]
        candidates.append((home, num, None, False))   # def parsed FROM combined: markdown space

    # Candidate set 3 — DOUBLE LOSS (cece961b): Mistral dropped the markers AND the page-bottom
    # defs wholesale, but the TEXT LAYER holds both. Defs render as a digit ALONE on its line
    # followed by the note text ("4⏎Including a distinction between CRZ1a and b…"). The body
    # MARKER renders identically ("2017).⏎4⏎The regulation states…"), so the decisive gate is
    # that a candidate's text must be ABSENT from the OCR body — a body continuation exists in
    # the markdown; a wholesale-dropped def does not.
    # A lone number on its own line on MANY pages is page furniture, not a note: a crop-mark
    # artifact ("/H11002 1 ⏎0⏎ /H11001 1", wealth-of-networks — on 523 of 527 pages) or a
    # running folio. Each such line used to become a candidate that then scanned every page of
    # the layer for a marker that cannot exist: 523 candidates × 527 pages × 14 seam shapes held
    # the serial import worker in "Assembling document…" past the job timeout (prod 2026-12-03).
    # A real page-bottom note number repeats on a handful of pages at most (numbering restarts
    # per chapter); a FURNITURE number is on a large share of them.
    _lone_pages = {}
    for page_idx, ptext in page_texts.items():
        for n in {int(x) for x in re.findall(r'(?m)^\s*(\d{1,2})\s*$', ptext or '')}:
            _lone_pages.setdefault(n, set()).add(page_idx)
    _furniture_floor = max(8, len(page_texts) // 5)
    _furniture_nums = {n for n, pp in _lone_pages.items() if len(pp) >= _furniture_floor}
    for page_idx, ptext in page_texts.items():
        lines = ptext.split('\n')
        for k, line in enumerate(lines):
            lm = re.match(r'^\s*(\d{1,2})\s*$', line)
            # There is no note 0, and a furniture number is nobody's note.
            if not lm or not 1 <= int(lm.group(1)) <= 30 or int(lm.group(1)) in _furniture_nums:
                continue
            body_lines = []
            for nxt in lines[k + 1:]:
                if re.match(r'^\s*\d{1,2}\s*$', nxt):
                    break
                if re.match(r'^[A-Z]\.\s*[A-Z][a-zA-Z\-]+ et al\.\s*$', nxt.strip()):
                    break                      # running author footer
                body_lines.append(nxt.strip())
                if sum(len(b) for b in body_lines) > 600:
                    break
            text = re.sub(r'\s+', ' ', ' '.join(body_lines)).strip()
            if len(text) < 20:
                continue
            if _norm_head(text) and _norm_head(text) in re.sub(r'[^a-z0-9]+', ' ',
                                                               combined.lower()):
                continue                       # body continuation, not a lost def
            candidates.append((page_idx, int(lm.group(1)), text, True))

    if not candidates:
        return combined, 0
    used = {int(n) for n in re.findall(r'\[\^(\d{1,3})\]', combined)}

    # Insertions must land in the BODY: a seam matching inside the References/Bibliography
    # region would decorate a bibliography entry with a phantom marker.
    refs_m = None
    for m in re.finditer(r'(?mi)^#{1,6}\s*(?:references|bibliography|works cited|notes)\b.*$',
                         combined):
        refs_m = m
    body_end = refs_m.start() if refs_m else len(combined)

    next_free = max(used, default=0) + 1
    # A doc that was RENUMBERED (page_bottom: printed local numbers → global sequential) has
    # two live number spaces; printed-space candidates must be translated through their page's
    # own map before any markdown-side decision. A doc with no maps never renumbered, so the
    # printed number IS the markdown number (the 5c548774 class) and behaviour is unchanged.
    renumbered = any((page_local_to_global or {}).values())
    rescued_defs = []
    rescued = 0
    _witness_cache = {}
    for page_idx, num, def_text, printed_space in candidates:
        if printed_space and renumbered:
            # None = this page built no map, or the printed number's marker was lost on it —
            # the candidate cannot name a markdown number, so it may never attach to one.
            md_num = ((page_local_to_global or {}).get(page_idx) or {}).get(num)
        else:
            md_num = num
        # The number to look for IN THE PDF. A definition parsed from the document carries its
        # markdown number, and in a renumbered document that is not what the page prints:
        # hunting the layer for it finds some OTHER note's marker (27e44104: note "10" is
        # printed 14, and the layer's "…UK operations10" is the BBC note's marker — which was
        # duly planted, opening the wrong note). Read the printed number back out of the page
        # maps; a number in no map was never renumbered and is its own printed number.
        seam_num = num
        if not printed_space and renumbered:
            _maps = page_local_to_global or {}
            _printed = {p for p, g in (_maps.get(page_idx) or {}).items() if g == num}
            if not _printed:
                _printed = {p for m in _maps.values() for p, g in m.items() if g == num}
            if not _printed and page_idx is not None:
                # Its marker was lost, so it never entered any page map — but the note itself is
                # printed on its home page, under the number the marker carries. Read it there
                # by the note's own words (fa22c593 note 33 is printed 6: hunted as "33", the
                # layer offered "4817. Scholz" and the real "111).6 Editorial" was never tried).
                _home_printed = _layer_printed_number(
                    orphan_text.get(num), page_idx, pdf_path)
                if _home_printed is not None:
                    _printed = {_home_printed}
            if len(_printed) > 1:
                continue                # printed under several numbers: no single seam to hunt
            if _printed:
                seam_num = next(iter(_printed))
            elif any(num in m for m in _maps.values()):
                continue                # its own number is some OTHER note's printed number
        # A number that already has an IN-TEXT ref is linked material — EXCEPT a FOOTER def
        # under a page-LOCAL number that collides with a DIFFERENT globally-linked note
        # (699314f1: footer "2 Briefing note documents…" vs the linked [^2] "What
        # administration constituted…"). A distinct-text footer def proceeds and takes a
        # fresh number; everything else with a live ref is skipped.
        if md_num is not None and any(
                mm.start() > 0 and combined[mm.start() - 1] != '\n'
                for mm in re.finditer(rf'\[\^{md_num}\](?!:)', combined)):
            if def_text is None:
                continue                # orphan-def marker hunt: this number is linked
            existing = re.search(rf'(?m)^\[\^{md_num}\]:\s*(.+)$', combined)
            def _head(t):
                return re.sub(r'[^a-z0-9]+', ' ', (t or '').lower()).strip()[:30]
            if not existing:
                # ref exists but NO def anywhere — this candidate IS the missing definition
                # (the classic pypdf missing-def recovery, via the split-line shape): attach
                # it under the ref's own number, no marker insertion needed.
                if md_num not in {int(n) for r in rescued_defs
                                  for n in re.findall(r'\[\^(\d+)\]', r)}:
                    rescued_defs.append(f'[^{md_num}]: {def_text}')
                    used.add(md_num)
                    rescued += 1
                continue
            if _head(existing.group(1)) == _head(def_text):
                continue                # same note already linked — nothing to rescue
        # Search the note's OWN page first (a page-bottom note and its marker are printed
        # together), then the rest in page order. The first page that witnesses the marker at
        # all owns the rescue — a witness from an unrelated page is how a phantom marker gets
        # planted (ad752a46).
        ordered = []
        if page_idx is not None and page_texts.get(page_idx):
            ordered.append((page_idx, page_texts[page_idx]))
        ordered += [(i, pt) for i, pt in sorted(page_texts.items())
                    if pt and i != page_idx]
        seams = []
        for p_i, ptext in ordered:
            # Memoized: the witnesses depend only on (page, number), and many candidates share
            # a number — without this every one of them re-scans the whole layer.
            key = (p_i, seam_num)
            if key not in _witness_cache:
                _witness_cache[key] = [
                    (sh, re.sub(r'\s+', ' ', ptext[mm.end():mm.end() + 60]).strip())
                    for mm, sh in _marker_seam_witnesses(ptext, seam_num)]
            seams = _witness_cache[key]
            if seams:
                break
        if not seams and not (def_text is None and page_idx is not None):
            continue                    # no witness in the PDF text layer — never guess
        # Every witness this page offers gets a turn at the validation below: the looser shapes
        # exist to catch markers with no punctuation around them at all ("…duality of
        # structure4 because"), and a loose shape that picked the wrong site simply fails to
        # validate and hands over to the next candidate rather than planting a marker.
        placed = None
        for seam, follow_tail in seams:
            # Quote glyphs disagree between OCR and text layer ('adequately".' vs 'adequately”.'),
            # so a closing quote in the seam matches as a class.
            word, punct = (''.join('["\'’”“]' if c in '"\'’”' else
                                   (r'\s?' if c == ' ' else re.escape(c)) for c in part)
                           for part in seam[:2])
            follow = re.escape(seam[2]).replace(r'\ ', r'\s?')
            # `(…)?` = the marker's own corpse: where the text layer has the digit, the markdown
            # may carry a superscript LETTER Mistral substituted for it. Matching it optionally
            # lets the seam line up, and the insertion REPLACES it rather than leaving junk
            # beside the new marker.
            pattern = rf'{word}({_SUP_LETTER}?){punct}\s+["\'“‘]?{follow}'
            # …or the DIGIT itself, left as plain text: a journal that prints the marker before
            # the sentence period ("…no doubt among psychologists36. From…") gets no help from
            # the per-page converter, which only reads a number standing AFTER punctuation.
            # d943d806 shipped 19 of its endnotes unlinked with every one of those digits sitting
            # in the body. Markdown side only — the layer check below must stay digitless.
            # The digit must stand on a LETTER (or a closing bracket/quote): standing on another
            # digit it is the tail of a number, and "January 6, 1941, President" would read as
            # "19" + marker 41.
            # …or a marker under the WRONG number, when that number also has a marker
            # elsewhere (so no note is left stranded by taking this one): the OCR read "Big
            # Science¹⁶" as 18 while the real marker 18 stood two lines on (03e9f2f7).
            # Both only when hunting the marker of a definition the document already HOLDS. A
            # candidate lifted from a footer or the layer has no such anchor, and its "number"
            # may be a folio: deloitte's page 21 turned "MR21, confirmed" into a marker.
            _corpse = (rf'{_SUP_LETTER}|(?<![\d.,]){seam_num}|\[\^\d+\]' if def_text is None
                       else _SUP_LETTER)
            md_pattern = (rf'{word}((?:{_corpse})?){punct}'
                          rf'\s+(?:#{{1,6}}[ \t]+)?["\'“‘]?{follow}')
            # The DIGITLESS seam must not exist anywhere in the text layer itself: if the PDF
            # carries both "study10 :" (the marker site) and "case study: over" (plain prose,
            # possibly pages away), the markdown's unique match can be the WRONG site — the
            # witness and the insertion would be different locations (ad752a46: a law-review
            # abstract got a phantom [^10] from a seam witnessed 40 pages later).
            if any(re.search(pattern, pt) for pt in page_texts.values() if pt):
                # The same words close another sentence elsewhere ("(NUJ 2012, 2). The …" three
                # times, the marker on one of them — 95d37f35). Lengthen the witness with the
                # words that follow the marker until the layer no longer has it digitless; the
                # markdown must then match that longer seam.
                _more = ''
                for w in (follow_tail or '').split()[:4]:
                    if not re.match(r'^[A-Za-z]{2,}[.,;:]?$', w):
                        break
                    _more += r'\s+' + re.escape(w.rstrip('.,;:'))
                    if not any(re.search(pattern + _more, pt)
                               for pt in page_texts.values() if pt):
                        break
                else:
                    _more = ''
                if not _more or any(re.search(pattern + _more, pt)
                                    for pt in page_texts.values() if pt):
                    continue
                md_pattern += _more
                follow_tail = ''
            hits = list(re.finditer(md_pattern, combined))
            if len(hits) > 1 and follow_tail:
                # ambiguous with one follow word — extend the witness word by word until unique
                extra_words = follow_tail.split()
                for w in extra_words[:3]:
                    if not re.match(r'^[A-Za-z]{2,}[.,;:]?$', w):
                        break
                    md_pattern += rf'\s+{re.escape(w.rstrip(".,;:"))}'
                    hits = list(re.finditer(md_pattern, combined))
                    if len(hits) <= 1:
                        break
            if len(hits) != 1 or hits[0].start() >= body_end:
                continue                # reworded, ambiguous, or in the back matter — skip
            _wrong = re.fullmatch(r'\[\^(\d+)\]', hits[0].group(1) or '')
            if _wrong and (int(_wrong.group(1)) == num or len(re.findall(
                    rf'\[\^{_wrong.group(1)}\](?!:)', combined)) < 2):
                continue
            placed = (hits[0], len(seam[0]))
            break
        if placed is None and def_text is None and page_idx is not None:
            placed = _plain_digit_marker_site(combined[:body_end], seam_num,
                                              page_texts.get(page_idx) or '')
        if placed is None:
            continue
        if def_text is None:
            target = md_num             # marker-only: must link to the EXISTING def
        else:
            # An untranslatable printed number in a renumbered doc never reuses its digit —
            # the markdown number it collides with belongs to a DIFFERENT printed note.
            # The document may already hold this very note, unlinked (the layer recovery put
            # it there under its printed number): the marker goes to THAT definition. Folding
            # the footer's copy in under a fresh number left the note printed twice, one copy
            # linked and one flagged as a note nobody points to (4ab0609a note 4).
            _twin = next((n for n, t in orphan_defs
                          if _norm_head(t) and _norm_head(t) == _norm_head(def_text)
                          and not re.search(rf'\[\^{n}\](?!:)', combined)), None)
            if _twin is not None:
                if _twin != (md_num if md_num is not None else num):
                    # The same note, lifted from a footer under ANOTHER number (a folio or a
                    # misread): its seam was hunted under that number, so wherever it matched
                    # is some other note's place (c7c6db2b: the OECD note, held as 5, came off
                    # a footer as "3", and marker 5 was planted where the page prints 3).
                    continue
                def_text = None
                target = _twin
            else:
                target = md_num if (md_num is not None and md_num not in used) else next_free
                if target == next_free:
                    next_free += 1
        h, word_len = placed
        insert_at = h.start() + word_len
        # Never inside a number. A layer that breaks a table cell across lines ("11,823,45⏎3")
        # shows a digit standing alone exactly as a superscript does, and the marker went into
        # the figure itself: "11,823,45[^3]3" (43872b54).
        if combined[insert_at - 1:insert_at].isdigit() and (
                combined[h.end(1):h.end(1) + 1].isdigit()
                or re.search(r'\d[.,]\d+$', combined[max(0, insert_at - 14):insert_at])):
            continue
        used.add(target)
        # group 1 is the substituted superscript letter (empty when the OCR dropped the marker
        # outright) — the marker takes its place instead of standing beside it.
        combined = combined[:insert_at] + f'[^{target}]' + combined[h.end(1):]
        if def_text is not None:
            rescued_defs.append(f'[^{target}]: {def_text}')
        rescued += 1
    if rescued_defs:
        combined = combined.rstrip() + '\n\n' + '\n\n'.join(rescued_defs)
    if rescued:
        print(f"  Footnote-marker rescue: re-injected {rescued} dropped marker(s) via the PDF "
              f"text layer ({len(rescued_defs)} def(s) folded from page footers)")
    return combined, rescued


_AUTHOR_LINE_MARKER_RE = re.compile(r'\[\^(\d{1,2})\]')


def _demote_defless_author_markers(combined):
    """Strip [^N] markers from an author name-list line when NO marker on the line has a
    definition anywhere in the document (a280cf5b: Mistral never captured the affiliation
    block, so the markers are permanently unlinkable literal junk). Shape guards: first 50
    lines, >= 2 markers, uppercase opener, list punctuation (comma / 'and'), and not a
    sentence-shaped line — a body paragraph with genuinely missing footnotes keeps its
    markers (that loss must stay visible in the audit)."""
    def_nums = set(re.findall(r'(?m)^\s*\[\^(\d+)\]\s*:', combined))
    lines = combined.split('\n')
    changed = False
    for i, line in enumerate(lines[:50]):
        refs = _AUTHOR_LINE_MARKER_RE.findall(line)
        if len(refs) < 2 or any(n in def_nums for n in refs):
            continue
        stripped = _AUTHOR_LINE_MARKER_RE.sub('', line).strip()
        if not stripped or not stripped[0].isupper():
            continue
        if ',' not in stripped and ' and ' not in stripped:
            continue                     # not a name list
        if re.search(r'[.!?]\s*$', stripped):
            continue                     # sentence-shaped — body prose, keep the markers
        lines[i] = _AUTHOR_LINE_MARKER_RE.sub('', line)
        changed = True
    return '\n'.join(lines) if changed else combined


def _split_glued_inline_defs(combined):
    """Split a single def LINE carrying multiple glued '[^N] Text' segments into one definition
    per line. Applies only to a line that already IS a definition ('[^1]: …') whose embedded
    [^N] markers continue the leader's number in a strictly ascending run — a body paragraph's
    inline refs never look like that."""
    lines = combined.split('\n')
    changed = False
    for i, line in enumerate(lines):
        lead = re.match(r'^\[\^(\d{1,3})\]\s*:', line)
        if not lead:
            continue
        embedded = _EMBEDDED_GLUED_DEF_RE.findall(line)
        if len(embedded) < 2:
            continue
        nums = [int(lead.group(1))] + [int(n) for n in embedded]
        if any(b <= a for a, b in zip(nums, nums[1:])):
            continue                     # not an ascending def run — leave untouched
        parts = _EMBEDDED_GLUED_DEF_RE.split(line)
        # parts = [lead-def, num, text, num, text, …]
        rebuilt = [parts[0].rstrip()]
        for n, text in zip(parts[1::2], parts[2::2]):
            rebuilt.append(f'[^{n}]: {text.rstrip()}')
        lines[i] = '\n\n'.join(rebuilt)
        changed = True
    return '\n'.join(lines) if changed else combined


class DefaultAssembler(FootnoteAssembler):
    """Generic / unknown path: per-page SPLITS definition paragraphs out of the body (deferred to a
    contiguous block at the document end, page order), post-combine normalizes refs + defs."""
    plain = ('No special layout — generic cleanup. Pulls unambiguous footnote-definition paragraphs '
             'out of each page into one block at the end (so body text never sits BETWEEN two '
             'definitions and page-spanning sentences rejoin cleanly), normalises whatever footnote '
             'refs/defs it finds, and stitches page-break splits. Used for "none" (no footnotes) and '
             '"unknown" (nothing matched).')

    def per_page(self, ctx, i, page, md, md_stripped):
        if not md_stripped:
            return
        body, defs, still_open = _split_out_definition_paragraphs(
            md, getattr(ctx, 'open_def_continuation', False))
        if body.strip():
            ctx.md_parts.append(body)
        if defs.strip():
            ctx.deferred_defs_parts.append(defs)
        ctx.open_def_continuation = still_open

    def post_combine(self, ctx, combined):
        # Side-column-notes shape (".(5)" refs + interleaved "N. Text" notes) — must convert
        # BEFORE the generic normalisers, which cannot see either form.
        combined = _convert_sidecolumn_paren_footnotes(combined)
        combined = normalize_all_footnote_refs(combined)
        combined = normalize_footnote_defs(combined)
        # Fix footnote definitions: OCR produces [^N] Text but markdown expects [^N]: Text
        # Only at start of line (definitions), not inline references
        combined = re.sub(r'^(\[\^\d+\])\s+(?=[A-Za-z\d"\'(*“‘„«»])', r'\1: ', combined, flags=re.MULTILINE)
        # A whole affiliation list OCR-glued into ONE def line → one definition per line.
        combined = _split_glued_inline_defs(combined)
        # Re-run the def-gated latex expansion: comma groups ($^{7,8}$ author-affiliation
        # markers) that failed the gate while defs 2..N were still glued mid-line now see
        # every def at line start (2c0544c4). Idempotent on already-converted text.
        combined = expand_latex_superscripts(combined)
        # Author-affiliation block: unglue "[^1]Associate Professor…" defs (link when unambiguous,
        # demote the whole universe when its numbers collide with real footnote defs).
        combined = _resolve_affiliation_block(combined)
        # An orphaned in-text ref whose def the OCR left as a plain "N Text…" paragraph (often
        # stranded mid-References) or dropped into a bare-number page footer → recover the def.
        combined = _recover_orphan_plain_defs(combined, ctx.footer_bare_candidates)
        # Reference entries the OCR glued together → one paragraph per entry.
        combined = _unglue_reference_entries(combined)
        combined = rejoin_page_breaks(combined)
        return combined


class WackStemAssembler(FootnoteAssembler):
    """wackSTEMbibliographyNotes: per-page keeps the body (base; the numbered-notes→def conversion is
    skipped for this class in the conductor), post-combine wraps the numbered citations + definitions."""
    plain = ('Wraps the numbered [1] citations and the reference-list entries in markup that the '
             'backend STEM pass then converts into links.')

    def post_combine(self, ctx, combined):
        # Author-affiliation markers in LaTeX form ("Shilpi Srivastava $^{1}$" over an Addresses
        # block of "$^{1}$ The Institute of…" lines — 6c4e7d58) are FOOTNOTES in a bracket-citation
        # paper too. The default assembler expands them; this one never did, so the brace rewrite
        # below turned each into "$[^1]$", the surviving "$…$" pairs then rendered as LaTeX that
        # swallowed the author names between them, and every address but the first vanished. Run
        # the same def-gated expansion first (a comma group with no matching def — a Vancouver
        # "$^{1,2,4}$" citation — is left alone, exactly as on the default path), then the
        # "[^N] Text" → "[^N]: Text" def fix and the affiliation-block resolver it relies on.
        combined = expand_latex_superscripts(combined)
        combined = re.sub(r'^(\[\^\d+\])\s+(?=[A-Za-z\d"\'(*“‘„«»])', r'\1: ', combined, flags=re.MULTILINE)
        combined = _resolve_affiliation_block(combined)
        # A mixed-style paper cites BOTH ways — brackets ("[18,19]") and superscripts
        # ("piracy⁷", "2011.¹¹,¹²"). Normalise the superscript runs to bracket form first,
        # or only the bracket half links (42be715c: 12 of 26 markers linked).
        combined = convert_superscript_citations_to_brackets(combined)
        # A naked-brace superscript ("en masse^{2}." — 79c3d8e4) is a real FOOTNOTE marker, not
        # a citation: MDPI papers carry BOTH universes (superscript notes + bracket citations).
        # Convert to [^N] so the footnote system owns it — wrap_stem_citations targets [N], so
        # the caret form can never be mistaken for a citation. Never inside "$^{…}$" math: that
        # leaves a "$[^N]$" whose dollars pair up across the line as LaTeX.
        combined = re.sub(r'(?<!\$)\^\{(\d{1,3})\}', r'[^\1]', combined)
        # Its definition lives in the NOTES block hiding in the numbered-entry stream (the
        # "Notes" heading is dropped by OCR). A numbered line whose number matches an in-text
        # [^N] marker becomes that footnote's definition when it sits in a detected notes run
        # (stem_notes_block_lines) OR its content is not author-shaped — "2. i.e. if enough
        # papers…" opens lowercase, which a bibliography entry never does. The run detection
        # alone is not enough here: OCR ALSO dropped refs 1-4, so notes (1,2) + refs (5..34)
        # read as one ascending run with no restart. fn_refs only ever contains brace-derived
        # markers (citations are [N] bracket form), so bibliography numbers stay untouched.
        # A marker whose [^N]: definition already exists (an affiliation def expanded above) is
        # settled — never go hunting for it among the numbered BIBLIOGRAPHY lines.
        has_def = set(re.findall(r'(?m)^\[\^(\d+)\]:', combined))
        fn_refs = {m.group(1) for m in re.finditer(r'(?<!\n)\[\^(\d+)\]', combined)} - has_def
        if fn_refs:
            lines = combined.split('\n')
            notes_lines = stem_notes_block_lines(lines)
            for i, ln in enumerate(lines):
                m = re.match(r'^(\d{1,3})[.)]\s+(.+)$', ln)
                if not m or m.group(1) not in fn_refs:
                    continue
                body = m.group(2)
                authorish = re.match(r'^[A-ZÀ-ÖØ-Þ]', body) and not body.lower().startswith('http')
                if i in notes_lines or not authorish:
                    lines[i] = f'[^{m.group(1)}]: {body}'
            combined = '\n'.join(lines)
        # A reference list Mistral emitted as DASH BULLETS ("- [4] K. Kiefer, …" — 128ad69a)
        # or glued into one blob with " - [N] " seams: either way the brackets are NOT at line
        # start, so wrap_stem_citations eats the bibliography as citations and
        # wrap_stem_definitions finds nothing — every citation dangles. Normalise both to
        # line-start entries; >=3 occurrences = a real list, a lone prose dash never qualifies.
        if len(re.findall(r'(?m)^-\s+\[\d{1,3}\] ', combined)) >= 3:
            combined = re.sub(r'(?m)^-\s+(\[\d{1,3}\] )', r'\1', combined)
        if len(re.findall(r' - \[\d{1,3}\] ', combined)) >= 3:
            combined = re.sub(r' - (\[\d{1,3}\] )', r'\n\1', combined)
        combined = wrap_stem_citations(combined)
        combined = wrap_stem_definitions(combined)
        return combined


class PageBottomAssembler(FootnoteAssembler):
    """page_bottom: footnotes sit at each page's bottom — renumber per page, split body from defs;
    post-combine rejoins the body and appends the collected, reformatted definitions."""
    plain = ('Footnotes live at the bottom of each page: pull them off the body, renumber across pages '
             'so they stay globally unique, then re-attach them as a definition list at the end.')

    def per_page(self, ctx, i, page, md, md_stripped):
        page_map = {}
        pypdf_defs = (getattr(ctx, 'pypdf_page_defs', None) or {}).get(i, [])
        pypdf_nums = {n for n, _t in pypdf_defs}
        # Markers Mistral dropped ENTIRELY (no digit left to license) — resurrect from the PDF
        # text layer's glued-superscript seams before renumbering, so they enter the page map
        # and the missing-def recovery can pair them.
        ptext = (getattr(ctx, 'pypdf_page_texts', None) or {}).get(i)
        md = promote_list_numbered_note(md, ptext)
        if pypdf_nums and ptext:
            def_texts = {}
            for _n, _t in pypdf_defs:
                def_texts.setdefault(_n, []).append(_t)
            md, _n = resurrect_dropped_markers_from_pypdf(
                md, ptext, pypdf_nums, f' (page {i})', def_texts=def_texts)
        # While every page so far kept its printed numbers, the print is ONE continuous
        # sequence — so a jump past the counter is lost markers, not a restart.
        gap_nums = None
        gap_offset = 0
        _all_defs = getattr(ctx, 'pypdf_page_defs', None) or {}
        # Every page since the last one that kept a marker: the OCR can drop the notes of
        # several pages running, and the numbers the next surviving page jumps over are
        # printed on THOSE pages (9de8fc16: notes 4-8 on pages 9-13, the next marker on 15).
        _since = max(ctx.page_local_to_global, default=i - 2)
        _window = range(min(_since, i - 2), i + 1)
        # The last page that kept markers may disagree with the print only because the OCR
        # MISREAD its note numbers: 388b893f p3 prints notes 3 and 4, the OCR read ¹ and ², and
        # the sequential renumber correctly made them 3 and 4. That page's mapping reads as a
        # constant offset of 2, but the layer prints the GLOBAL numbers there — the print is one
        # continuous sequence and there is no offset. Taken as an offset, page 8's printed ⁵
        # became 7, layer notes 3 and 4 were "kept" as a lost gap, and the layer recovery added
        # them a second time as two duplicate notes that nothing points to.
        _since_globals = set(ctx.page_local_to_global.get(_since, {}).values())
        _since_layer = {n for n, _t in _all_defs.get(_since, [])}
        _print_is_global = bool(_since_globals) and _since_globals <= _since_layer
        if _print_is_global or all(
                k == v for m in ctx.page_local_to_global.values() for k, v in m.items()):
            gap_nums = {n for j in _window for n, _t in _all_defs.get(j, [])}
        elif ctx.page_local_to_global:
            # …and the same holds for a stretch running at ONE constant offset from the print: a
            # second article in the PDF, numbered on after the first (7260de2a). Read only from
            # the last page that kept markers, and only when that page agrees on one offset.
            _offsets = {v - k for k, v in ctx.page_local_to_global[_since].items()}
            if len(_offsets) == 1:
                gap_offset = _offsets.pop()
                # A skipped number whose note THIS page prints again is not a lost note but a
                # second printing (deloitte-phase2-full p92/p93 print the same four notes as
                # 134-137 and 138-141): keeping its slot duplicated one note and left two markers
                # opening nothing.
                _here = {re.sub(r'\W', '', t.lower())[:40] for _n, t in _all_defs.get(i, [])}
                gap_nums = {n for j in _window for n, t in _all_defs.get(j, [])
                            if j == i or re.sub(r'\W', '', t.lower())[:40] not in _here}
        _counter_before = ctx.global_fn_counter
        md, ctx.global_fn_counter = renumber_page_footnotes(
            md, ctx.global_fn_counter, page_map, pypdf_licensed=pypdf_nums,
            pypdf_defs=pypdf_defs, page_label=f' (page {i})',
            confirmed_out=ctx.text_layer_confirmed, layer_gap_nums=gap_nums,
            layer_gap_offset=gap_offset)
        if gap_nums:
            # The numbers a kept gap stepped over: notes the layer prints and the OCR lost. The
            # layer recovery may bring their definitions back under these numbers.
            _kept = getattr(ctx, 'kept_gap_numbers', None)
            if _kept is None:
                _kept = ctx.kept_gap_numbers = set()
            _stepped = (set(range(_counter_before, ctx.global_fn_counter))
                        - set(page_map.values()))
            _kept.update(_stepped)
            if gap_offset:
                # Under an offset the layer's printed number is not the slot's number, so the
                # recovery is told which PAGE prints which slot's note.
                _by_page = getattr(ctx, 'kept_gap_by_page', None)
                if _by_page is None:
                    _by_page = ctx.kept_gap_by_page = {}
                for g in _stepped:
                    for j in _window:
                        if any(n == g - gap_offset for n, _t in _all_defs.get(j, [])):
                            _by_page[(j, g - gap_offset)] = g
                            break
        if page_map:
            ctx.page_local_to_global[i] = page_map
        body, fn_text = split_body_and_footnotes(md)
        if fn_text.strip():
            # The footnote RULE, which the OCR renders as a horizontal rule above the notes: with
            # the notes lifted out it is a stray "---" ending the page, and a sentence running on
            # to the next page stops dead at it (820fe235: "…a matter of non-control," / "---").
            body = re.sub(r'\n\s*(?:---+|\*\*\*+|___+)\s*$', '', body.rstrip())
        if body.strip():
            ctx.md_parts.append(body)
        if fn_text.strip():
            ctx.fn_defs_parts.append(fn_text)

    def post_combine(self, ctx, combined):
        # Rejoin body text only (footnotes were separated per-page)
        combined = rejoin_page_breaks(combined)
        # Format and append collected footnote definitions
        fn_defs = "\n\n".join(ctx.fn_defs_parts)
        fn_defs = re.sub(r'^(\[\^\d+\])\s+(?=[A-Za-z\d"\'(*“‘„«»])', r'\1: ', fn_defs, flags=re.MULTILINE)
        if fn_defs.strip():
            combined = combined + "\n\n" + fn_defs
        # A page whose note block the OCR printed as plain numbers ("7 Übersetzung aus dem
        # Englischen." under markers 7, 8, 9 — 62170f83 pp. 9 and 24) leaves those notes in the
        # body and their markers dangling. The other assemblers already recover such runs; this
        # one never asked. Keyed on orphaned markers, so a numbered list stays a list.
        recovered = _recover_orphan_plain_defs(combined, getattr(ctx, 'footer_bare_candidates', None))
        # The recovery lifts those notes out of the BODY — and a page's note block sits right where
        # a sentence runs over the page turn ("…between cognition and" / "26 Cf. …" / "communication
        # on the one hand", df532d32). The join above ran while the notes still stood between the
        # halves, so it could not see them; join again now they are gone (only when the recovery
        # moved something, so every other page_bottom document is untouched). Never onto a
        # NOTE: the note block can hold body text the OCR interleaved with a note that runs over
        # the page (e403008c p. 8: note 15 ends "…that leave the", then the body's "see how this
        # debate … questioning dialectical materialism.¹⁶"), and joining there buries a body
        # paragraph, marker and all, inside the note. (Notes stand all through the body of a
        # whole-issue book, 6bae8fb1, so "only before the first note" is not the same rule.)
        if recovered != combined:
            recovered = rejoin_page_breaks(recovered, join_onto_defs=False)
        return recovered


# The heading that opens a trailing endnotes/references list. Case-insensitive, optional '#'s
# (Mistral renders it either as a heading or a bare line).
_ENDNOTE_LIST_HEADING_RE = re.compile(
    r'(?mi)^#{0,6}\s*(references|notes|endnotes|bibliography|works cited)\s*$')


def _convert_numbered_endnote_defs(combined):
    """document_endnotes: when the body cites [^N] and the ONLY definition material is a numbered
    'N. Text' list under a trailing References/Notes heading, that list IS the endnote-definition
    list (journal styles like UKSG Insights: superscript markers strictly in order → a numbered
    'References' section). Convert the ascending-from-1 run to '[^N]: Text' so the markers link as
    FOOTNOTES. Gated hard: no existing [^N]: defs anywhere (else this would create a colliding
    second universe), entries must ascend exactly from 1, and the run must cover at least half the
    in-text ref numbers — a bibliography that ISN'T cited by number fails the overlap test."""
    refs = {int(m.group(1)) for m in re.finditer(r'(?<!\n)\[\^(\d+)\]', combined)}
    if not refs or re.search(r'(?m)^\[\^\d+\]:', combined):
        return combined
    # Prefer the LAST heading actually FOLLOWED by a numbered "1. " run — a doc can carry both
    # "## Notes" (the numbered endnote list) and a later "## References" (author-year
    # bibliography, 80bb62b6); blindly taking the last heading anchors on the bibliography and
    # the endnote list never converts. Falling back to the last match keeps the original
    # behaviour for front-matter TOC repeats.
    candidates = list(_ENDNOTE_LIST_HEADING_RE.finditer(combined))
    heading = None
    for m in reversed(candidates):
        if re.search(r'(?m)^1\. \S', combined[m.end():m.end() + 400]):
            heading = m
            break
    if heading is None and candidates:
        heading = candidates[-1]
    if heading:
        head, tail = combined[:heading.end()], combined[heading.end():]
    else:
        # OCR routinely DROPS the Notes/References heading (f1aafdde: author bios flow straight
        # into "1. Aileen Fyfe, …"). The document-endnotes class itself promises a trailing def
        # list, so anchor on the LAST line-start "1." entry instead — the cited-by-half gate
        # below still decides whether the run really is the def list, so a stray body list
        # whose numbers the text never cites stays untouched.
        anchor = None
        for m in re.finditer(r'(?m)^1\. \S', combined):
            anchor = m
        if anchor is None:
            return combined
        head, tail = combined[:anchor.start()], combined[anchor.start():]
    lines = tail.split('\n')
    expected, converted_nums = 1, set()
    for i, ln in enumerate(lines):
        m = re.match(r'^(\d{1,3})\.\s+(\S.*)', ln)
        if not m:
            continue                                  # page footers etc. interleave — skip, don't abort
        n = int(m.group(1))
        if n != expected:
            # SMALL-GAP resync: an OCR-dropped entry must not strand the rest of the list —
            # f1aafdde lost a handful of numbers mid-list and the strict counter left ~20 defs
            # unconverted. A jump of <= 3 keeps the ascent; anything larger is a stray number.
            if not (expected < n <= expected + 3):
                continue
            expected = n
        # The per-page pass may have turned a number INSIDE the entry (a DOI tail
        # "etnografica.840", a year, a page range) into a bogus [^M] marker. Reference-entry text is
        # a DEFINITION, never a marker site — unwrap any such markers back to plain digits.
        body = re.sub(r'\[\^(\d+)\]', r'\1', m.group(2))
        lines[i] = f'[^{expected}]: {body}'
        converted_nums.add(expected)
        expected += 1
    # Convert only when at least HALF the numbered entries are actually cited by a body marker —
    # a bibliography that ISN'T cited by number (an author-year paper whose refs happen to be
    # numbered) leaves most entries un-referenced and must stay a plain list, not phantom footnotes.
    # (Keyed on len(converted_nums), NOT len(refs): a single stray [^1] must not justify converting
    # a 4-entry list.) The real books clear it comfortably even with OCR-dropped markers
    # (42be715c 23/29, 0fb751c1 24/39, 95a61ad0 25/29); the uncited case sits at 1/4.
    if len(converted_nums) < 2 or len(refs & converted_nums) * 2 < len(converted_nums):
        return combined                               # unconvincing — leave the list untouched
    combined = head + '\n'.join(lines)
    # A body footnote MARKER can never exceed the number of definitions — anything higher is a
    # stray from a body year/figure the per-page pass misfired on (e.g. "etnografica.840"). Unwrap
    # body [^M] where M is above the def ceiling (small margin for an OCR-dropped final def).
    ceiling = max(converted_nums)
    combined = re.sub(
        r'(?<!\n)\[\^(\d+)\]',
        lambda m: m.group(0) if int(m.group(1)) <= ceiling + 2 else m.group(1),
        combined,
    )
    return combined


_INLINE_REF_RE = re.compile(r'\[\^(\d+)\]')


def _repair_sequential_ref_misreads(combined):
    """document_endnotes ONLY: in-text markers run STRICTLY 1..N, once each — that is the class
    signature (a doc whose numbers recur across pages classifies wackSTEM instead). An OCR digit
    misread turns a marker into a DUPLICATE of a different number ("requirements,20" and
    "content.25" both read as 28 in 95a61ad0), and the linker then binds the misread marker to
    the WRONG definition — a confidently wrong link, plus the real def strands unmatched. Walk
    the in-text refs in document order with an expected counter; a ref that breaks the chain is
    rewritten to the expected value ONLY when all three hold:
      (a) its number is AHEAD of the chain (a later-list number appearing early),
      (b) a definition for the expected number exists (the repair has a real target),
      (c) the NEXT in-text ref confirms the chain (== expected+1) — a genuinely absent number
          fails this and the chain just resynchronises without rewriting anything."""
    defs = {int(n) for n in re.findall(r'(?m)^\[\^(\d+)\]:', combined)}
    refs = [(m.start(1), m.end(1), int(m.group(1)))
            for m in _INLINE_REF_RE.finditer(combined)
            if m.start() > 0 and combined[m.start() - 1] != '\n']
    if len(refs) < 3:
        return combined
    rewrites = []                       # (start, end, new_num)
    seen = {refs[0][2]}
    expected = refs[0][2] + 1
    for k in range(1, len(refs)):
        s, e, r = refs[k]
        if r == expected:
            seen.add(r)
            expected += 1
        elif (r > expected and expected in defs
                and k + 1 < len(refs) and refs[k + 1][2] == expected + 1):
            rewrites.append((s, e, expected))
            seen.add(expected)
            expected += 1
        elif (r < expected and r in seen and expected in defs
                and k + 1 < len(refs) and refs[k + 1][2] == expected + 1):
            # BEHIND-the-chain duplicate: the misread lowered a digit ("stalemate',27" read as
            # ²³ — 85542c5e p1), so the number re-appears where its true place is already taken.
            # Same triple gate as the ahead case; a strictly-once endnote chain never legally
            # repeats a number.
            rewrites.append((s, e, expected))
            seen.add(expected)
            expected += 1
        else:
            seen.add(r)
            expected = r + 1
    for s, e, n in reversed(rewrites):
        combined = combined[:s] + str(n) + combined[e:]
    if rewrites:
        print(f"  Repaired {len(rewrites)} sequence-breaking marker misread(s) "
              f"({', '.join(str(n) for _s, _e, n in rewrites)}) — strict-order endnote chain")
    return combined


class DocumentEndnotesAssembler(FootnoteAssembler):
    """document_endnotes: definitions clustered on trailing pages — convert refs to [^N] per page;
    post-combine fixes def formatting + rejoins."""
    plain = ('Definitions sit at the very end of the document: convert the scattered in-body markers '
             '(brackets / superscripts) to [^N], format the end definitions as [^N]:, and rejoin '
             'page breaks.')

    def per_page(self, ctx, i, page, md, md_stripped):
        # Convert all footnote ref formats to [^N] — shared per-page converter (document_endnotes also
        # unwraps *[2]* → [2] first).
        md = convert_inline_footnote_markers(md, strip_italic_brackets=True)
        if md_stripped:
            ctx.md_parts.append(md)

    def post_combine(self, ctx, combined):
        combined = re.sub(r'^(\[\^\d+\])\s+(?=[A-Za-z\d"\'(*“‘„«»])', r'\1: ', combined, flags=re.MULTILINE)
        # A trailing numbered References/Notes list cited by in-order markers is the def list.
        combined = _convert_numbered_endnote_defs(combined)
        # A $-form comma-group superscript ("$^{13,16}$" — 0fb751c1) survives the per-page
        # expansion because that gate needs SAME-PAGE defs, which a document-endnotes book can
        # never satisfy. Post-combine the def list exists, so expand any group whose numbers
        # ALL have definitions; anything else really is math and stays.
        _defs_now = {m.group(1) for m in re.finditer(r'(?m)^\[\^(\d+)\]:', combined)}
        def _expand_group(m):
            nums = re.findall(r'\d{1,3}', m.group(1))
            if nums and all(n in _defs_now for n in nums):
                return ''.join(f'[^{n}]' for n in nums)
            return m.group(0)
        combined = re.sub(r'\$\^\{(\d{1,3}(?:\s*,\s*\d{1,3})+)\s*,?\}\$', _expand_group, combined)
        # A misread digit that duplicates a later marker breaks the strict 1..N chain AND
        # binds to the wrong definition — restore the expected value (95a61ad0: 20 and 25
        # both OCR'd as 28, so three markers merged onto the transparency-report note).
        combined = _repair_sequential_ref_misreads(combined)
        combined = rejoin_page_breaks(combined)
        return combined


def _refs_restart_low(refs, run_max):
    """True when a ref page RESTARTS the numbering low (a new chapter's notes begin) rather than
    continuing the run that reached `run_max`."""
    low = min(refs)
    return low == 1 or low * 2 <= run_max


def qualify_def_heavy_pages(page_summary):
    """Which pages are NOTES pages — i.e. whose numbered lines are footnote DEFINITIONS.

    The per-page def count cannot tell a note from any other numbered line: `collect_page_refs_and_defs`
    counts "1. We want freedom." exactly like "1. Curtis J. Austin, Up Against the Wall". A run of
    def-heavy, ref-free pages is therefore only a CANDIDATE. book_1794776136517 (The Black Panthers
    Speak) prints the Ten-Point Program, the 26 Rules, a 13-point Pocket Lawyer and the Young Lords'
    13-Point Program mid-book; all four became footnote definitions, and markers elsewhere in the
    book were then wired to them ("…women's liberation groups.⁶" opened a list item).

    A candidate run AFTER the last marker in the book is a back-of-book notes section and qualifies
    as before. A run BEFORE it sits between marked passages, so it must earn its place twice over:

      • it is CLAIMED — the run of markers leading up to it is not resolved at page-bottom (most of
        its markers have no same-number definition on their own page), those markers are numbers
        the block actually holds, and none of them runs past the block's last number;
      • it CLOSES that run — the next marker after the block restarts low (a new chapter's
        numbering), instead of carrying straight on as it does across a list inside a chapter.

    Either test alone is passable by coincidence; a list failing both is the common case. A block
    may also carry over onto one following page that holds fewer than three notes, provided its
    numbers continue the block exactly (the Foreword's notes 1–5 on one page, 6 on the next) —
    that page alone was never def-heavy, which left the Foreword's own notes unharvested and its
    markers free to bind elsewhere. Anything undecidable stays plain text: an unlinked marker is
    recoverable, a wrong link is not.
    """
    entries = sorted(page_summary or [], key=lambda e: e['index'])
    by_index = {e['index']: e for e in entries}
    candidates = {e['index'] for e in entries
                  if len(e.get('defs', [])) >= 3 and not e.get('refs')}
    ref_pages = [e for e in entries if e.get('refs')]
    last_ref_page = ref_pages[-1]['index'] if ref_pages else -1

    qualified = set()

    # Back-of-book: unchanged — a def-heavy page with a def-heavy neighbour.
    for p in candidates:
        if p > last_ref_page and ((p - 1) in candidates or (p + 1) in candidates):
            qualified.add(p)

    # Mid-book: consecutive candidate pages (+ an exact numeric carry-over page) form a block.
    seen = set()
    run_floor = -1      # markers at or before this page belong to an already-settled notes block
    for p in sorted(c for c in candidates if c <= last_ref_page):
        if p in seen:
            continue
        block = [p]
        while (block[-1] + 1) in candidates and (block[-1] + 1) <= last_ref_page:
            block.append(block[-1] + 1)
        seen.update(block)
        tail = by_index.get(block[-1] + 1)
        if tail and not tail.get('refs') and tail.get('defs'):
            prev_max = max(by_index[block[-1]]['defs'])
            if min(tail['defs']) == prev_max + 1 and tail['defs'] == sorted(set(tail['defs'])):
                block.append(tail['index'])
        if len(block) < 2:
            continue

        block_defs = set()
        for b in block:
            block_defs.update(by_index[b]['defs'])

        # The run of markers this block would answer: back to the last low restart, or to the
        # previous settled block, whichever is nearer.
        unresolved, resolved, run_max = [], 0, 0
        for e in ref_pages:
            if e['index'] <= run_floor:
                continue
            if e['index'] >= block[0]:
                break
            refs = e['refs']
            if run_max and _refs_restart_low(refs, run_max):
                unresolved, resolved, run_max = [], 0, 0
            own_defs = set(e.get('defs', []))
            for n in refs:
                if n in own_defs:
                    resolved += 1
                else:
                    unresolved.append(n)
            run_max = max(run_max, max(refs))

        claimed = (len(unresolved) >= 2
                   and len(unresolved) > resolved
                   and max(unresolved) <= max(block_defs)
                   and sum(1 for n in unresolved if n in block_defs) >= 0.8 * len(unresolved))
        if not claimed:
            continue

        later = [e for e in ref_pages if e['index'] > block[-1]]
        if later and not _refs_restart_low(later[0]['refs'], run_max):
            continue

        qualified.update(block)
        run_floor = block[-1]

    return qualified


_PAGE_NOTE_SET_RE = re.compile(r'^\[\^(\d{1,3})\]: ')
_PAGE_NOTE_LED_RE = re.compile(r'^\[\^(\d{1,3})\]\s+(?=[A-Za-z\d"\'(*\u201c\u2018\u201e\u00ab\u00bb])')
_PAGE_NOTE_GLUED_RE = re.compile(r'^\[\^(\d{1,3})\](?=[A-Z"\'\u201c\u2018\u201e\u00ab\u00bb])')
_PAGE_NOTE_BARE_RE = re.compile(r'^(\d{1,3}) (?=[A-Z"\'\u201c\u2018\u201e\u00ab\u00bb])')
_PAGE_NOTE_MAX_PAGE_GAP = 10
_PAGE_NOTE_MIN_LEN = 40


def harvest_page_bottom_notes(md, page_idx, run):
    """Definitions of PAGE-BOTTOM notes inside a book whose notes are otherwise endnotes.

    A front-matter essay can carry its own page-bottom notes in a book that sends everything else
    to the back (book_1794776136517: the Introduction's notes 1–7). The superscript-led ones
    ("¹ In addition…") already become definitions in post_combine; two printed shapes did not, and
    each left a marker with no note of its own for the linker to bind somewhere else:

      • "⁶See Eldridge Cleaver's letter…" — the number glued to the first word;
      • "7 The entire issue of The Black Panther…" — a plain digit, no period.

    Neither shape is evidence on its own (a numbered point, a heading "7 The Road Ahead"), so both
    are taken only as the NEXT note of a run of page-bottom notes already established nearby:
    the glued form within two numbers of the last note, the bare form exactly one on, both within
    a few pages of it, the bare form long enough to be a sentence, and never when the page shows
    the list shape (the preceding number also standing bare at a line start, unclaimed).

    `run` is the mutable [last_number, last_page_idx] carried across pages. A page of notes proper
    ("[^N]: " already set by the notes-page rewrite) ends the run.
    """
    lines = md.split('\n')
    unclaimed_bare = set()
    for li, line in enumerate(lines):
        if _PAGE_NOTE_SET_RE.match(line):
            run[0], run[1] = 0, -1
            continue
        m = _PAGE_NOTE_LED_RE.match(line)
        if m:
            run[0], run[1] = int(m.group(1)), page_idx
            continue
        near = run[0] >= 1 and 0 <= page_idx - run[1] <= _PAGE_NOTE_MAX_PAGE_GAP
        m = _PAGE_NOTE_GLUED_RE.match(line)
        if m:
            n = int(m.group(1))
            if near and 1 <= n - run[0] <= 2:
                lines[li] = '[^' + str(n) + ']: ' + line[m.end():]
                run[0], run[1] = n, page_idx
            continue
        m = _PAGE_NOTE_BARE_RE.match(line)
        if m:
            n = int(m.group(1))
            if (near and n == run[0] + 1 and len(line) >= _PAGE_NOTE_MIN_LEN
                    and (n - 1) not in unclaimed_bare):
                lines[li] = '[^' + str(n) + ']: ' + line[m.end():]
                run[0], run[1] = n, page_idx
            else:
                unclaimed_bare.add(n)
    return '\n'.join(lines)


_PAGE_NOTE_DEF_LINE_RE = re.compile(r'^\[\^(\d{1,3})\](?:: |\s+(?=[A-Za-z\d"\'(*\u201c\u2018\u201e\u00ab\u00bb]))')
_MD_HEADING_LINE_RE = re.compile(r'^#{1,6}\s')
_PAGE_ANCHOR_RE = re.compile(r'\s*<a class="pageNumber"[^>]*></a>')


def split_off_page_bottom_notes(md):
    """(body, notes) for a BODY page that prints its notes at the foot.

    Left inline, a page-bottom definition sits between the two halves of whatever sentence the
    page turn cut, and footnote extraction reads a definition's content up to the NEXT definition
    — so the note swallowed the body that followed it (the last note of the Black Panthers Speak
    Introduction took the remaining eight pages of the essay) and the cut paragraph never rejoined.

    The split is the print layout's own: everything from the first definition line to the foot of
    the page is note material (a note may run to several paragraphs, or carry a figure). Refused —
    returning (md, '') — unless the shape is unmistakable: the definition FOLLOWS body prose (a
    definition under a heading is a notes section, not a page foot), no heading comes after it, and
    the definitions on the page ascend. The page-number anchor stays with the body.
    """
    lines = md.split('\n')
    first = None
    for li, line in enumerate(lines):
        if _PAGE_NOTE_DEF_LINE_RE.match(line):
            first = li
            break
    if first is None:
        return md, ''
    above = [l for l in lines[:first] if l.strip()]
    if not above or _MD_HEADING_LINE_RE.match(above[-1]):
        return md, ''
    last_n = 0
    for line in lines[first:]:
        if _MD_HEADING_LINE_RE.match(line):
            return md, ''
        m = _PAGE_NOTE_DEF_LINE_RE.match(line)
        if m:
            n = int(m.group(1))
            if n <= last_n:
                return md, ''
            last_n = n
    body = '\n'.join(lines[:first]).rstrip()
    notes = '\n'.join(lines[first:]).strip()
    anchor = _PAGE_ANCHOR_RE.search(notes)
    if anchor:
        body += anchor.group(0)
        notes = (notes[:anchor.start()] + notes[anchor.end():]).strip()
    return body, _fold_note_continuations(notes)


# A continuation paragraph that is a block of its own (quotation, list, table, display math, code)
# cannot ride inside the definition's line.
_NOTE_BLOCK_PARA_RE = re.compile(r'^(?:>|\||#|[-*+] |\d+[.)] |\$\$|```)')


def _fold_note_continuations(notes):
    """Fold each later paragraph of a page-bottom note into its definition line, '<br><br>'-joined
    (the separator footnote extraction itself uses between a note's paragraphs).

    On a page foot the layout has already said these paragraphs are the note's. Left as separate
    paragraphs they meet extraction's interleaved-body test — a long, capital-initial paragraph
    after a complete-reading definition, with a later definition to follow — and are put back in
    the body as if they were prose stranded between two notes. A figure folds in too; a block-level
    continuation stays a paragraph and ends the folding for that note.
    """
    out = []
    foldable = False
    for para in re.split(r'\n\s*\n', notes):
        para = para.strip()
        if not para:
            continue
        if _PAGE_NOTE_DEF_LINE_RE.match(para.split('\n')[-1]) or _PAGE_NOTE_DEF_LINE_RE.match(para):
            out.append(para)
            foldable = True
        elif foldable and not _NOTE_BLOCK_PARA_RE.match(para):
            out[-1] += '<br><br>' + ' '.join(l.strip() for l in para.split('\n'))
        else:
            out.append(para)
            foldable = False
    return '\n\n'.join(out)


def insert_before_first_heading(md, block):
    """`md` with `block` set as its own paragraph(s) immediately above the first heading line, or
    None when the page has no heading."""
    lines = md.split('\n')
    for li, line in enumerate(lines):
        if _MD_HEADING_LINE_RE.match(line):
            head = '\n'.join(lines[:li]).rstrip()
            tail = '\n'.join(lines[li:])
            return (head + '\n\n' if head else '') + block + '\n\n' + tail
    return None


# Two def pages further apart than this are not one notes run: notes pages are printed back to back,
# and a page whose defs the OCR missed (one long note) opens a gap of one or two, not five.
_NOTES_RUN_MAX_GAP = 4
# A run this small beside the main notes run is a stray "def" outside the notes, not a notes section.
_STRAY_RUN_MAX_SHARE = 0.1


def _notes_run_entries(page_summary, last_ref_page):
    """The page_summary entries the chapter_endnotes NOTES walk may read: def-bearing pages after the
    last body ref, minus any small run of them standing apart from the notes proper.

    The walk counts notes sections by def-number resets, and PAIRED mode (one offset per body
    chapter, shared by its refs and its defs) needs that count to equal the body's chapter count.
    A single numbered line anywhere after the body reads as a def page — book_1795960789201's
    Acknowledgments print "4 April 2005" 66 pages after its notes end — and as a reset (4 < 109×0.3)
    it made 13 sections for 12 chapters. Pairing then failed and the running_max fallback sized the
    def side from the notes while the refs kept the body's offsets, so the two drifted apart chapter by
    chapter (2, then 6, … 12 notes) and every marker after chapter 1 opened another note.

    Runs are split where consecutive def pages lie more than _NOTES_RUN_MAX_GAP apart; a run is dropped
    only when it holds under _STRAY_RUN_MAX_SHARE of the largest run's defs, so a notes section that
    really is interrupted (a plate section between chapters' notes) keeps both halves."""
    entries = [e for e in page_summary if e['index'] > last_ref_page and e.get('defs')]
    runs = []
    for e in entries:
        if runs and e['index'] - runs[-1][-1]['index'] <= _NOTES_RUN_MAX_GAP:
            runs[-1].append(e)
        else:
            runs.append([e])
    if len(runs) <= 1:
        return entries
    size = [sum(len(e['defs']) for e in r) for r in runs]
    biggest = max(size)
    kept, dropped = [], []
    for r, n in zip(runs, size):
        (dropped if n < biggest * _STRAY_RUN_MAX_SHARE else kept).append(r)
    if dropped:
        print("  notes walk ignores stray def page(s) outside the notes run: "
              + ", ".join(str(e['index']) for r in dropped for e in r))
    return [e for r in kept for e in r]


def _notes_transition_cut(sd, prev_max):
    """(is this reset page a TRUE two-chapter transition?, the first old-chapter number) for a page's
    sorted distinct def numbers `sd`, given the highest number the current notes chapter has printed.

    A transition page holds the new chapter's opening notes (low) AND the previous chapter's closing
    notes (high), split at the page's widest internal gap. The gap test (≥30% of the old maximum) is
    right for a long tail; but a SHORT chapter's tail is unmistakable another way — it carries straight
    on from where the previous page stopped. book_1795960789201 p.554 prints chapter 10's notes 28–31
    above "CHAPTER ELEVEN" 1–21: a gap of 7 against 27×0.3 = 8.1, so it was read as a pure restart and
    notes 28–31 took chapter 11's offset — four notes the body could never reach, colliding with
    chapter 11's own 28–31."""
    gap, cut = 0, None
    for k in range(len(sd) - 1):
        if sd[k + 1] - sd[k] > gap:
            gap, cut = sd[k + 1] - sd[k], sd[k + 1]
    if cut is None:
        return False, None
    if gap >= prev_max * 0.3 and sd[-1] >= prev_max * 0.7:
        return True, cut
    continues_prev = abs(cut - (prev_max + 1)) <= 1
    return (gap >= 3 and continues_prev), cut


# A gap wider than this between two surviving markers is not a run of dropped markers but a
# misordered or misread one; nothing is planted across it.
_GAP_FILL_MAX_SPAN = 12
_BODY_MARKER_RE = re.compile(r'\[\^(\d+)\](?!:)')
_DEF_LINE_RE = re.compile(r'^\[\^(\d+)\]:', re.MULTILINE)


def fill_chapter_marker_gaps_from_layer(combined, page_texts, page_offsets, chapter_offsets,
                                        body_pages):
    """Re-plant chapter_endnotes markers the OCR dropped, using the PDF text layer as witness.

    The page_bottom resurrection (`resurrect_dropped_markers_from_pypdf`) is licensed by the PAGE:
    it plants N only where the page's own note block prints note N. A chapter_endnotes body page
    carries no notes, so that licence does not exist here — and widening the seam shape without one
    was tried twice and reverted, because each extra marker consumed a number and shifted every
    later link. This pass is licensed by the SEQUENCE instead: N is planted only

      - strictly between two surviving markers a < N < b of the SAME chapter, adjacent in reading
        order, and searched for only in the text between them (so a planted marker cannot move any
        other's number — the gap it fills is already there);
      - when the notes hold [^N] and nothing links to it yet;
      - when the text layer of one of that chapter's body pages shows chapter-local N in a
        superscript seam (`_marker_seams`), and that seam's words occur EXACTLY ONCE in the window.

    Several numbers missing from one gap go in ascending order, each searched for after the last one
    planted. Measured on book_1795960789201 (Clark, Academic Charisma), whose OCR dropped ~100 of
    845 markers while the layer kept them ("…the lecture catalogue.6" between surviving ⁵ and ⁹).

    `page_offsets[i]` is page i's chapter offset; `chapter_offsets` the ascending offset each body
    chapter received (global N belongs to chapter k when offsets[k] < N <= offsets[k+1]);
    `body_pages` the page indices that are body (not notes) pages. Returns (combined, planted)."""
    if not page_texts or not chapter_offsets:
        return combined, 0
    bounds = sorted(set(chapter_offsets))

    def chapter_of(n):
        k = bisect.bisect_left(bounds, n) - 1
        return max(k, 0)

    # seams per chapter: {(chapter, local n): [(word, follow), …]}
    seams = {}
    for i in body_pages:
        text = page_texts.get(i)
        if not text or i >= len(page_offsets):
            continue
        k = bounds.index(page_offsets[i]) if page_offsets[i] in bounds else None
        if k is None:
            continue
        for word, num, _at, follow in _marker_seams(text):
            seams.setdefault((k, num), []).append((word, follow))

    def_nums = {int(n) for n in _DEF_LINE_RE.findall(combined)}
    def_line_spans = [(m.start(), combined.find('\n', m.start())) for m in _DEF_LINE_RE.finditer(combined)]
    first_def = def_line_spans[0][0] if def_line_spans else len(combined)
    markers = [(m.start(), m.end(), int(m.group(1))) for m in _BODY_MARKER_RE.finditer(combined, 0, first_def)]
    linked = {n for _s, _e, n in markers}
    edits = []
    for (_s1, a_end, a), (b_start, _e2, b) in zip(markers, markers[1:]):
        if not (a < b <= a + _GAP_FILL_MAX_SPAN) or b - a < 2:
            continue
        k = chapter_of(a)
        if chapter_of(b) != k:
            continue
        lo = a_end
        for n in range(a + 1, b):
            if n not in def_nums or n in linked:
                continue
            cands = seams.get((k, n - bounds[k]), [])
            hits = set()
            for word, follow in cands:
                pattern = re.escape(word) + r"[.,;:!?)*_\s'\"‘’“”]{1,8}" + re.escape(follow)
                for h in re.finditer(pattern, combined[lo:b_start]):
                    at = lo + h.end() - len(follow)
                    while at > lo + h.start() and combined[at - 1].isspace():
                        at -= 1
                    line_start = combined.rfind('\n', 0, at) + 1
                    if combined[line_start:line_start + 1] == '#':
                        continue
                    hits.add(at)
            if len(hits) != 1:
                continue                 # unseen, reworded or ambiguous — never guess
            at = hits.pop()
            edits.append((at, n))
            linked.add(n)
            lo = at
    for at, n in sorted(edits, reverse=True):
        combined = combined[:at] + f'[^{n}]' + combined[at:]
    if edits:
        print(f"  chapter marker gap-fill: re-planted {len(edits)} dropped marker(s) from the text layer")
    return combined, len(edits)


_SEQ_DEF_LINE_RE = re.compile(r'^[ \t]*(?:\[\^(\d+)\]:?|(\d{1,3})\.)[ \t]+\S', re.MULTILINE)


def _sequence_restart(n, prev):
    """A footnote number that opens a NEW chapter's numbering when read in order: a 1 after
    anything, or a 2 well below the previous number (the chapter's marker 1 lost in OCR)."""
    if prev is None:
        return False
    return n == 1 or (n == 2 and prev >= 4)


def _sequence_sections(numbers):
    """Split an in-order list of footnote numbers at restarts → list of per-section maxima."""
    maxima, prev = [], None
    for n in numbers:
        if not maxima or _sequence_restart(n, prev):
            maxima.append(n)
        else:
            maxima[-1] = max(maxima[-1], n)
        prev = n
    return maxima


def _sequence_pairing_ok(body_max, notes_max):
    """Body chapter k and notes section k describe the same chapter: equal counts, and no body
    marker (beyond one stray per book) numbered above every note its section prints."""
    if len(body_max) < 2 or len(body_max) != len(notes_max):
        return False
    over = sum(1 for b, n in zip(body_max, notes_max) if b > n + 1)
    return over <= 1


def _sequence_offsets(body_max, notes_max):
    offsets, run = [], 0
    for b, n in zip(body_max, notes_max):
        offsets.append(run)
        run += max(b, n)
    return offsets


def rekey_chapter_notes_by_sequence(combined):
    """Give every chapter_endnotes marker and definition its global number by READING ORDER.

    The page-level offsets read each page's refs/defs as a SET. A notes page carrying a short
    chapter's notes 1–5, a part's single note 1 and the next chapter's 1–4 is just {1..5} there,
    and a body chapter under ten markers never registers a reset at all — so short chapters
    merged and every later link opened its neighbour's note (the-wealth-of-networks: chapter 1
    has 5 notes, Part One 1). Walking the markers in body order and the definitions in notes
    order, a restart at 1 opens a section on each side; the k-th body chapter then pairs with the
    k-th notes section. Callers only use the result when _sequence_pairing_ok agrees.

    Returns (combined, body_maxima, notes_maxima, applied).
    """
    defs = [(m.start(), int(m.group(1))) for m in _DEF_LINE_RE.finditer(combined)]
    markers = [(m.start(), m.end(), int(m.group(1))) for m in _BODY_MARKER_RE.finditer(combined)]
    if not defs or not markers:
        return combined, [], [], False
    # The notes region opens at the first definition after which (almost) no body marker
    # follows — page-bottom notes of a front-matter essay sit earlier and stay with the body.
    total = len(markers)
    notes_start = None
    for pos, _n in defs:
        after = sum(1 for s, _e, _n2 in markers if s > pos)
        if after <= max(2, total * 0.05):
            notes_start = pos
            break
    if notes_start is None:
        return combined, [], [], False
    body = [(s, e, n) for s, e, n in markers if s < notes_start]
    notes = [(s, n) for s, n in defs if s >= notes_start]
    body_max = _sequence_sections([n for _s, _e, n in body])
    notes_max = _sequence_sections([n for _s, n in notes])
    if not _sequence_pairing_ok(body_max, notes_max):
        return combined, body_max, notes_max, False
    offsets = _sequence_offsets(body_max, notes_max)

    edits = []   # (start, end, replacement)
    k, prev = -1, None
    for s, e, n in body:
        if k < 0 or _sequence_restart(n, prev):
            k += 1
        prev = n
        edits.append((s, e, f'[^{n + offsets[k]}]'))
    # Definitions — and any marker standing inside the notes region (a note citing a sibling
    # note) — take the offset of the notes section they sit in.
    notes_tokens = sorted(
        [(s, combined.index(']', s) + 1, n, True) for s, n in notes]
        + [(s, e, n, False) for s, e, n in markers if s >= notes_start])
    k, prev = -1, None
    for s, e, n, is_def in notes_tokens:
        if is_def:
            if k < 0 or _sequence_restart(n, prev):
                k += 1
            prev = n
        edits.append((s, e, f'[^{n + offsets[max(k, 0)]}]'))
    for s, e, rep in sorted(edits, reverse=True):
        combined = combined[:s] + rep + combined[e:]
    return combined, body_max, notes_max, True


def _raw_sequence_numbers(pages, notes_start_idx):
    """The dry run of rekey_chapter_notes_by_sequence over the RAW OCR pages, for setup to decide
    before per_page applies (or skips) page-level offsets: body markers in order, notes-page
    definition numbers in order, and each body page's chapter index (the chapter its LAST marker
    belongs to, carried forward over marker-less pages) for the layer gap-fill."""
    folio_offset = running_head_folio_offset(pages)
    body, notes = [], []
    page_chapter = []
    k, prev = -1, None
    for i, page in enumerate(pages):
        md, _ = strip_running_head_folio_line(page.get('markdown', '') or '', i, folio_offset)
        md = convert_inline_footnote_markers(md)
        if i < notes_start_idx:
            first_k = None
            for m in _BODY_MARKER_RE.finditer(md):
                n = int(m.group(1))
                if k < 0 or _sequence_restart(n, prev):
                    k += 1
                prev = n
                if first_k is None:
                    first_k = k
                body.append(n)
            # A page whose markers span a restart belongs to neither chapter alone; -1 keeps
            # the gap-fill from reading its seams under the wrong chapter.
            page_chapter.append(-1 if (first_k is not None and first_k != k) else max(k, 0))
        else:
            for m in _SEQ_DEF_LINE_RE.finditer(md):
                notes.append(int(m.group(1) or m.group(2)))
    return body, notes, page_chapter


_WORD_BEFORE_RE = re.compile(r"([A-Za-z][A-Za-z'’\-]{2,})[\"'”’.,;:!?)*_\s]{0,6}$")
_WORD_AFTER_RE = re.compile(r"^[\"'”’.,;:!?)*_\s]{0,6}([A-Za-z][A-Za-z'’\-]{1,})")


def correct_misread_chapter_markers(combined, page_texts, page_offsets, chapter_offsets,
                                    body_pages):
    """Renumber a chapter_endnotes marker the OCR MISREAD, using the PDF text layer as witness.

    the-wealth-of-networks p.29 prints "networked society⁵ locates"; the OCR read the superscript
    as ³, so chapter 1's body ran 1 2 3 4 3 — note 5 orphaned and a second marker opening note 3.
    The gap-fill cannot help: nothing is MISSING between 4 and 6, the 5 is there under the wrong
    number. And the layer's seam scanner deliberately skips "society5 locates" (no punctuation
    before a glued digit is too ambiguous to PLANT a marker from). A correction needs much less:
    the OCR has already put a marker at this exact spot, only its number is in doubt.

    A marker x between neighbours a and b of its chapter is corrected to N only when
      - x does not fit (x is not strictly between a and b, or another marker already carries it);
      - N is strictly between a and b, has a definition, and nothing links to it yet;
      - the text layer of that chapter's body pages prints "<word before>N<word after>" — the
        OCR's own neighbouring words around a number — exactly once, and that number is N.
    Anything else is left alone. Returns (combined, corrected)."""
    if not page_texts or not chapter_offsets:
        return combined, 0
    bounds = sorted(set(chapter_offsets))

    def chapter_of(n):
        return max(bisect.bisect_left(bounds, n) - 1, 0)

    chapter_pages = {}
    for i in body_pages:
        if i < len(page_offsets) and page_offsets[i] in bounds and page_texts.get(i):
            chapter_pages.setdefault(bounds.index(page_offsets[i]), []).append(page_texts[i])

    def_nums = {int(n) for n in _DEF_LINE_RE.findall(combined)}
    first_def = next((m.start() for m in _DEF_LINE_RE.finditer(combined)), len(combined))
    markers = [(m.start(), m.end(), int(m.group(1)))
               for m in _BODY_MARKER_RE.finditer(combined, 0, first_def)]
    counts = {}
    for _s, _e, n in markers:
        counts[n] = counts.get(n, 0) + 1
    linked = set(counts)
    edits = []
    for j in range(1, len(markers) - 1):
        s, e, x = markers[j]
        a, b = markers[j - 1][2], markers[j + 1][2]
        k = chapter_of(a)
        # The chapter's LAST marker has its right neighbour in the next chapter: its ceiling is
        # then the chapter's own last note, not that neighbour.
        hi = b if chapter_of(b) == k else (bounds[k + 1] + 1 if k + 1 < len(bounds) else b)
        if hi - a < 2 or hi - a > _GAP_FILL_MAX_SPAN:
            continue
        if a < x < hi and counts.get(x, 0) == 1:
            continue                                     # x fits — not a misread
        open_nums = [n for n in range(a + 1, hi) if n in def_nums and n not in linked]
        if not open_nums:
            continue
        wb = _WORD_BEFORE_RE.search(_BODY_MARKER_RE.sub('', combined[max(0, s - 80):s]))
        wa = _WORD_AFTER_RE.search(_BODY_MARKER_RE.sub('', combined[e:e + 80]))
        if not wb or not wa:
            continue
        pat = re.compile(re.escape(wb.group(1)) + r"[\"'”’.,;:!?)*_]{0,4}\s?(\d{1,3})[\"'”’.,;:!?)*_]{0,4}\s*"
                         + re.escape(wa.group(1)) + r'\b')
        found = [int(h.group(1)) for t in chapter_pages.get(k, []) for h in pat.finditer(t)]
        if len(found) != 1:
            continue                                     # unseen or ambiguous — never guess
        # The layer prints the chapter-LOCAL number; its global form is local + offset.
        n = found[0] + bounds[k]
        if n not in open_nums:
            continue
        edits.append((s, e, n))
        linked.add(n)
        counts[x] -= 1
    for s, e, n in sorted(edits, reverse=True):
        combined = combined[:s] + f'[^{n}]' + combined[e:]
    if edits:
        print(f"  chapter marker misread-fix: renumbered {len(edits)} OCR-misread marker(s) from the text layer")
    return combined, len(edits)


class ChapterEndnotesAssembler(FootnoteAssembler):
    """chapter_endnotes: per-chapter footnote numbering restarts → setup precomputes per-page chapter
    offsets (incl. notes-section transition pages) for global uniqueness; per-page converts refs and
    applies the offset; post-combine fixes def formatting + rejoins."""
    plain = ('Numbering restarts per chapter, so it computes a per-chapter OFFSET to make every number '
             'globally unique, applies it, then fixes def formatting + rejoins. Each new notes-chapter '
             'is anchored above all numbers emitted so far, so collisions are provably impossible on '
             'clean restarts (test_pdf_fusion.py); residual collisions mean noisy per-page def detection.')

    def setup(self, ctx):
        footnote_meta = ctx.footnote_meta
        pages = ctx.pages
        self._page_note_run = [0, -1]       # [last page-bottom note number, its page idx]
        self._pending_page_notes = []       # page-bottom notes lifted out of the body, awaiting a heading
        self._gap_fill = None               # (body chapter offsets, body page range) for post_combine
        self._sequence_mode = False         # re-key by reading order in post_combine (see setup)
        # Notes pages, from footnote_meta: def-heavy, ref-free pages that cluster — and, when the
        # cluster sits mid-book, that the surrounding markers actually claim (a numbered LIST is
        # def-heavy too). See qualify_def_heavy_pages.
        if footnote_meta:
            ctx.def_heavy_pages.update(qualify_def_heavy_pages(footnote_meta.get('page_summary', [])))

        # Pre-compute chapter offsets for chapter_endnotes renumbering.
        # Each chapter restarts footnote numbering at 1; we offset them to be globally unique.
        if footnote_meta:
            chapter_fn_offsets = [0] * len(pages)
            cumulative = 0
            ch_max = 0          # max footnote number in current chapter (refs + defs)
            ref_ch_max = 0      # max ref number in current chapter (for detecting resets)
            body_chapter_offsets = [0]   # the offset each BODY chapter received, in order
            body_chapter_starts = [0]    # page index where each body chapter begins
            body_chapter_max = []        # each body chapter's highest number (refs + defs)

            for entry in footnote_meta.get('page_summary', []):
                refs = entry.get('refs', [])
                defs = entry.get('defs', [])

                if defs:
                    ch_max = max(ch_max, max(defs))

                if refs:
                    ref_max = max(refs)
                    if ref_ch_max > 10 and ref_max < ref_ch_max * 0.5:
                        # Number reset — new chapter
                        body_chapter_max.append(ch_max)
                        body_chapter_starts.append(entry['index'])
                        cumulative += ch_max
                        ch_max = ref_max
                        ref_ch_max = ref_max
                        body_chapter_offsets.append(cumulative)
                        for j in range(entry['index'], len(pages)):
                            chapter_fn_offsets[j] = cumulative
                    else:
                        ch_max = max(ch_max, ref_max)
                        ref_ch_max = max(ref_ch_max, ref_max)
            body_chapter_max.append(ch_max)

            # --- Extend offsets into the notes section ---
            # Find last page with refs (notes section starts after this)
            last_ref_page = 0
            for entry in footnote_meta.get('page_summary', []):
                if entry.get('refs'):
                    last_ref_page = max(last_ref_page, entry['index'])
            notes_entries = _notes_run_entries(footnote_meta.get('page_summary', []), last_ref_page)

            # PAIRED MODE: when the notes walk detects the SAME number of sections as the body
            # detected chapters, section k simply takes body chapter k's offset — refs and defs
            # of a chapter then share one offset BY CONSTRUCTION and every marker binds its own
            # chapter's note. The previous running_max anchoring computed the two sides
            # INDEPENDENTLY, so any chapter holding more defs than its highest surviving ref
            # drifted the def side upward — compounding: f07b7fff's chapters 4-11 sat 1/2/6/9
            # above their bodies, so EVERY ref bound the wrong note ("Conceiving Open Systems"
            # note 1 opened the previous chapter's note 42). FALLBACK: when the section counts
            # DISAGREE (ref-reset detection under-counts on OCR noise — the Cox fusion case),
            # keep running_max anchoring: numbering gaps, but no within-notes collisions.
            # Dry-run the reset/transition decisions first to learn the section count (branch
            # choices depend only on the raw def numbers, never on the offsets).
            _sections = 0
            _ndm = 0
            _section_max = []   # highest RAW def number printed in each notes section
            for entry in notes_entries:
                defs = entry['defs']
                if _sections == 0:
                    _sections = 1
                    _section_max.append(0)
                def_max, def_min = max(defs), min(defs)
                if _ndm > 5 and def_min < _ndm * 0.3:
                    _sections += 1
                    sd = sorted(set(defs))
                    transition, cut = _notes_transition_cut(sd, _ndm)
                    if transition:
                        _section_max[-1] = max(_section_max[-1], max(d for d in defs if d >= cut))
                        new_ch_defs = [d for d in defs if d < cut]
                        _ndm = max(new_ch_defs) if new_ch_defs else def_min
                    else:
                        _ndm = def_max
                    _section_max.append(_ndm)
                else:
                    _ndm = max(_ndm, def_max)
                    _section_max[-1] = max(_section_max[-1], def_max)
            paired = _sections == len(body_chapter_offsets)
            if paired and len(body_chapter_max) == len(_section_max):
                # A chapter is as long as the HIGHER of what its body markers and its notes print.
                # Sized from the body alone, a chapter whose last marker the OCR dropped is one
                # short, and the next chapter's note 1 lands on this chapter's last note — every
                # link after it then opens its neighbour's note (f07b7fff: chapter 2's marker 32
                # missing, note 32 printed, chapter 3 note 1 → global 87, Hayek's number).
                # Both sides take the widened offsets, so refs and defs still agree.
                widened, run = [], 0
                for b_max, n_max in zip(body_chapter_max, _section_max):
                    widened.append(run)
                    run += max(b_max, n_max)
                if widened != body_chapter_offsets:
                    print("  chapter offsets widened to the notes' own numbering: "
                          + ", ".join(str(o) for o in widened))
                    body_chapter_offsets = widened
                    for k, start in enumerate(body_chapter_starts):
                        end = body_chapter_starts[k + 1] if k + 1 < len(body_chapter_starts) else len(pages)
                        for j in range(start, end):
                            chapter_fn_offsets[j] = widened[k]
            self._gap_fill = (list(body_chapter_offsets),
                              range(0, notes_entries[0]['index'] if notes_entries else len(pages)))
            notes_ch_idx = 0

            notes_offset = 0    # offset applied to the CURRENT notes chapter
            running_max = 0     # highest GLOBAL footnote number emitted in the notes so far
            notes_def_max = 0   # max RAW def number seen so far in the current chapter
            for entry in notes_entries:
                defs = entry['defs']
                def_max = max(defs)
                def_min = min(defs)
                if notes_def_max > 5 and def_min < notes_def_max * 0.3:
                    # A new chapter's notes have started (numbering reset). DISTINGUISH two cases:
                    #  • TRUE transition page — it holds the END of the previous chapter (a high
                    #    cluster near the old running max) AND the START of the new one (a low
                    #    cluster), separated by a real gap → split per-def at that gap.
                    #  • PURE new-chapter page — a clean ascending restart (one contiguous run, no
                    #    high old-chapter tail) → apply ONE offset to the whole page.
                    sd = sorted(set(defs))
                    is_true_transition, cut = _notes_transition_cut(sd, notes_def_max)
                    notes_ch_idx += 1
                    if is_true_transition:
                        # old-chapter tail (>= cut) keeps the old offset; bank it into running_max
                        # first so the new chapter starts above it. New start (< cut) gets new offset.
                        old_tail = [d for d in defs if d >= cut]
                        if old_tail:
                            running_max = max(running_max, notes_offset + max(old_tail))
                        old_offset = notes_offset
                        new_offset = body_chapter_offsets[notes_ch_idx] if paired else running_max
                        notes_offset = new_offset
                        new_ch_defs = [d for d in defs if d < cut]
                        notes_def_max = max(new_ch_defs) if new_ch_defs else def_min
                        if new_ch_defs:
                            running_max = max(running_max, new_offset + max(new_ch_defs))
                        ctx.notes_transition_pages[entry['index']] = (cut, old_offset, new_offset)
                        for j in range(entry['index'] + 1, len(pages)):
                            chapter_fn_offsets[j] = new_offset
                    else:
                        # pure new chapter — ONE offset for the whole page (the paired body
                        # chapter's, else above everything emitted so far)
                        notes_offset = body_chapter_offsets[notes_ch_idx] if paired else running_max
                        notes_def_max = def_max
                        running_max = max(running_max, notes_offset + def_max)
                        for j in range(entry['index'], len(pages)):
                            chapter_fn_offsets[j] = notes_offset
                else:
                    notes_def_max = max(notes_def_max, def_max)
                    running_max = max(running_max, notes_offset + def_max)
                    for j in range(entry['index'], len(pages)):
                        chapter_fn_offsets[j] = notes_offset

            ctx.chapter_fn_offsets = chapter_fn_offsets

            # SEQUENCE MODE: the page-level walk could not pair body chapters with notes sections,
            # but reading the numbers in order can (short chapters whose restarts the per-page SETS
            # hide — see rekey_chapter_notes_by_sequence). Then per_page applies NO offset and
            # post_combine re-keys every number from reading order. Only when the dry run pairs:
            # an unpaired sequence would trade one misalignment for another.
            if not paired and notes_entries:
                raw_body, raw_notes, page_chapter = _raw_sequence_numbers(pages, notes_entries[0]['index'])
                b_max, n_max = _sequence_sections(raw_body), _sequence_sections(raw_notes)
                if _sequence_pairing_ok(b_max, n_max):
                    print(f"  chapter_endnotes: page-level walk did not pair ({_sections} notes "
                          f"section(s) vs {len(body_chapter_offsets)} body chapter(s)); reading "
                          f"order pairs {len(b_max)} — re-keying by sequence")
                    self._sequence_mode = True
                    self._gap_fill = None
                    self._sequence_page_chapter = page_chapter
                    ctx.chapter_fn_offsets = None
                    ctx.notes_transition_pages = {}

    def per_page(self, ctx, i, page, md, md_stripped):
        # Convert all footnote ref formats to [^N] (before offset) — shared per-page converter
        md = convert_inline_footnote_markers(md)

        # Page-bottom notes of a front-matter essay, in the two shapes post_combine cannot see.
        md = harvest_page_bottom_notes(md, i, self._page_note_run)

        # Apply chapter offset for global uniqueness
        if ctx.chapter_fn_offsets:
            if i in ctx.notes_transition_pages:
                # Transition page: old chapter tail + new chapter start need different offsets
                threshold, old_off, new_off = ctx.notes_transition_pages[i]
                def _apply_transition(m, _thr=threshold, _old=old_off, _new=new_off):
                    num = int(m.group(1))
                    off = _old if num >= _thr else _new
                    return f'[^{num + off}]' if off > 0 else m.group(0)
                md = re.sub(r'\[\^(\d+)\]', _apply_transition, md)
            else:
                offset = ctx.chapter_fn_offsets[i]
                if offset > 0:
                    md = re.sub(
                        r'\[\^(\d+)\]',
                        lambda m: f'[^{int(m.group(1)) + offset}]',
                        md
                    )

        # A body page's own page-bottom notes leave the flow here and come back as one block at the
        # end of the section they annotate (above the next heading, or above the notes proper) — a
        # heading is the one boundary footnote extraction never reads a definition across.
        header = page.get("header") or ""
        is_notes_page = ("Notes" in header or "NOTES" in header
                         or i in ctx.def_heavy_pages or ctx.in_notes_section)
        page_notes = ''
        if not is_notes_page:
            md, page_notes = split_off_page_bottom_notes(md)
        if self._pending_page_notes:
            block = "\n\n".join(self._pending_page_notes)
            placed = (block + "\n\n" + md) if is_notes_page else insert_before_first_heading(md, block)
            if placed is not None:
                md = placed
                self._pending_page_notes = []
        if page_notes:
            self._pending_page_notes.append(page_notes)

        if md.strip():
            ctx.md_parts.append(md)

    def post_combine(self, ctx, combined):
        if self._pending_page_notes:
            combined = combined + "\n\n" + "\n\n".join(self._pending_page_notes)
            self._pending_page_notes = []
        # Superscripts already converted per-page with chapter offsets applied.
        # Fix def formatting and rejoin page breaks.
        combined = re.sub(r'^(\[\^\d+\])\s+(?=[A-Za-z\d"\'(*“‘„«»])', r'\1: ', combined, flags=re.MULTILINE)
        combined = rejoin_page_breaks(combined)
        if self._sequence_mode:
            combined, b_max, n_max, applied = rekey_chapter_notes_by_sequence(combined)
            if applied:
                offsets = _sequence_offsets(b_max, n_max)
                print(f"  chapter_endnotes sequence re-key: {len(b_max)} chapter(s) paired, "
                      f"offsets {', '.join(str(o) for o in offsets)}")
                # The layer gap-fill, fed the sequence walk's chapters instead of the page-level
                # offsets (a page spanning a restart gets -1 and is never read as a witness).
                page_chapter = getattr(self, '_sequence_page_chapter', None) or []
                if page_chapter:
                    page_offsets = [offsets[k] if 0 <= k < len(offsets) else -1 for k in page_chapter]
                    combined, _n = correct_misread_chapter_markers(
                        combined, getattr(ctx, 'layer_page_texts', None) or {}, page_offsets,
                        offsets, range(0, len(page_chapter)))
                    combined, _n = fill_chapter_marker_gaps_from_layer(
                        combined, getattr(ctx, 'layer_page_texts', None) or {}, page_offsets,
                        offsets, range(0, len(page_chapter)))
            else:
                # The dry run paired but the assembled text does not: leave the raw numbers (a
                # missing link) rather than force a pairing that may bind the wrong note.
                print(f"  WARNING chapter_endnotes sequence re-key REFUSED on the assembled text "
                      f"({len(b_max)} body chapter(s) vs {len(n_max)} notes section(s))")
        if self._gap_fill and ctx.chapter_fn_offsets:
            offsets, body_pages = self._gap_fill
            combined, _n = correct_misread_chapter_markers(
                combined, getattr(ctx, 'layer_page_texts', None) or {}, ctx.chapter_fn_offsets,
                offsets, body_pages)
            combined, _n = fill_chapter_marker_gaps_from_layer(
                combined, getattr(ctx, 'layer_page_texts', None) or {}, ctx.chapter_fn_offsets,
                offsets, body_pages)
        return combined


PDF_ASSEMBLERS = {
    'page_bottom': PageBottomAssembler(),
    'chapter_endnotes': ChapterEndnotesAssembler(),
    'document_endnotes': DocumentEndnotesAssembler(),
    'wackSTEMbibliographyNotes': WackStemAssembler(),
}


_DEFAULT_ASSEMBLER = DefaultAssembler()


_CODE_FENCE_LINE_RE = re.compile(r'(?m)^[ \t]*```[^\n]*$')


def _strip_stray_code_fences(md):
    """Strip OCR-hallucinated ``` fences from a page whose fence count is ODD.

    A lone unpaired fence is catastrophic downstream: simple_md_to_html opens a <pre><code>
    at that point and never closes it, so the REST OF THE BOOK renders as one literal code
    block — footnote defs, blockquotes and headings all become inert text (3f202e8f: a single
    stray fence Mistral emitted at the page-29 break swallowed 92% of the document; 212
    footnote defs -> 3). A page with an odd fence count cannot contain a balanced code block,
    so its fences are OCR noise — drop them all. Worst case a REAL code block spanning the
    page turn is unwrapped to plain text, which is strictly cheaper than swallowing everything
    after it. Balanced pages (even count, incl. zero) are untouched.

    Returns (md, n_stripped)."""
    fences = _CODE_FENCE_LINE_RE.findall(md)
    if len(fences) % 2 == 0:
        return md, 0
    return _CODE_FENCE_LINE_RE.sub('', md), len(fences)


# Line-start LaTeX glyphs Mistral uses for a book's decorative list bullets.
_LATEX_BULLET_RE = re.compile(
    r'(?m)^\$\\(?:triangleright|blacktriangleright|rightarrow|bullet|square|diamond|ast)\$\s*')

_QUOTE_OPEN_CHARS = "'‘“\""
# A paragraph END that closes a quotation: closing quote, optional period, optional footnote
# marker ([^N] or a bare OCR'd number), optional page-number anchor, nothing else.
_QUOTE_PARA_END_RE = re.compile(
    r"['’”\"]\s*\.?\s*(?:\[\^\d+\]|\d{1,3})?\s*(?:<a class=\"pageNumber\"[^>]*></a>)?\s*$")
# An intro paragraph that ANNOUNCES a quotation: ends with a colon (optional footnote marker).
_QUOTE_INTRO_END_RE = re.compile(r':\s*(?:\[\^\d+\]|\d{1,3})?\s*$')
# A colon intro that ATTRIBUTES the quote — a reporting verb right before the colon
# ("As Neocleous (2013: np) argues:"). Gates the quote-dense heuristic below.
_QUOTE_INTRO_REPORTING_RE = re.compile(
    r"(?i)\b(?:argue[sd]?|writes?|wrote|note[sd]?|state[sd]?|observe[sd]?|explain(?:s|ed)?|"
    r"puts?\s+it|remark(?:s|ed)?|assert(?:s|ed)?|claim(?:s|ed)?|suggest(?:s|ed)?|"
    r"describe[sd]?|says?|said|conclude[sd]?|recall(?:s|ed)?|discuss(?:es|ed)?)\s*(?:that)?\s*:\s*$")
# An intro that ANNOUNCES a passage: "…in the following account from *Custer Died for Your
# Sins*:" — the "following"/"follows" vocabulary, anywhere before the colon.
_QUOTE_INTRO_FOLLOWING_RE = re.compile(r"(?i)\bfollow(?:ing|s)\b[^:]*:\s*$")
# An author-first bibliography entry opener ("Rabinow, Paul. Anthropos Today…") — a paragraph
# shaped like this is a REFERENCE, never a quotation (guards the epigraph heuristic against
# em-dash repeat-author entry pairs in a bibliography, f07b7fff).
_BIB_AUTHOR_FIRST_RE = re.compile(r"^[A-ZÀ-Þ][a-zA-Z'’-]+,\s+[A-Z]")
# A paragraph END of the form "…sentence terminal, then a parenthetical citation": the
# block-quote attribution convention ("…inhabitants. (Deloria, 1998, p.5)" — some typesetters
# add a period AFTER the paren too: "…landscape. (Lawrence, as quoted in Deloria, 1998, p. 4).").
# The load-bearing discriminator is the sentence punctuation BEFORE the paren — an inline
# citation sits INSIDE its sentence, so a word precedes the paren ("…remaining Indians
# (as quoted in Hastings, 2007)."). The terminal must be REAL sentence punctuation (optionally
# inside a closing quote) — a bare closing quote before the paren is a mid-sentence quoted term
# ("…'feeling rules' (Hochschild, 1983)"), not a sentence end.
_QUOTE_CITE_TERMINAL_RE = re.compile(
    r"[.?!…][\"'’”]?\s*\(([^()]*(?:\([^()]*\)[^()]*)*)\)\s*\.?\s*(?:\[\^\d+\])?\s*"
    r"(?:<a class=\"pageNumber\"[^>]*></a>)?\s*$")
_QUOTE_CITE_YEARISH_RE = re.compile(r"\b(?:1[5-9]\d\d|20\d\d)[a-z]?\b|\bp{1,2}\.\s*\d")
# An EPIGRAPH attribution line — a standalone dash-led paragraph naming the source
# ("-Franz Fanon, The Wretched of the Earth, 1963, p. 36", 244ae673). The dash + a comma-
# separated citation carrying a year/page is the print convention; a markdown BULLET is a
# LIST (consecutive dash lines), which the caller checks before wrapping.
_QUOTE_DASH_ATTRIBUTION_RE = re.compile(r"^[-–—]\s?[A-ZÀ-Þ][^\n]{5,120}$")
_QUOTE_CITE_ASIDE_RE = re.compile(
    r"(?i)^\s*(?:see|cf|e\.g|i\.e|for (?:example|a review)|compare|but see|as noted|also)\b")
_QUOTE_DQUOTE_SPAN_RE = re.compile(r'[“"][^”"]{2,}?[”"]')


# The period before the citation must END A SENTENCE, not close an ABBREVIATION. "…promoted in the
# Marx-inspired work of Radovan Richta et al. (1969)." is an ordinary body sentence whose inline
# citation happens to follow "et al." — read as a block-quote attribution, it wrapped a 1122-char
# body paragraph as a quotation (cc796552, the maintainer's "FALSE blockquote"). Initials count too
# ("…as J. R. R. (1954) wrote").
_ABBREV_BEFORE_CITE_RE = re.compile(
    r"(?i)(?:\b(?:al|ibid|id|ed|eds|esp|cf|etc|vol|vols|no|nos|pp|p|ff|trans|repr|orig|op|loc|"
    r"jr|sr|st|inc|ltd|co|corp|univ|ch|chap|fig|figs|tab|sec|art|para|n|e\.g|i\.e|viz)\.|"
    r"(?<![A-Za-z])[A-Z]\.)[\"'’”]?\s*$")


def _quote_cite_terminal(s):
    """The paragraph ends in a standalone parenthetical citation (year or page ref inside,
    not a '(see also …)' aside, not a full parenthesized sentence ending in its own period),
    and the sentence punctuation in front of it is a real sentence end."""
    m = _QUOTE_CITE_TERMINAL_RE.search(s)
    if not m:
        return False
    if _ABBREV_BEFORE_CITE_RE.search(s[:m.start() + 1]):
        return False                       # an abbreviation dot, not a sentence end
    cite = m.group(1).strip()
    return (len(cite) <= 120
            and _QUOTE_CITE_YEARISH_RE.search(cite) is not None
            and not _QUOTE_CITE_ASIDE_RE.match(cite)
            and not re.search(r'[.!?]$', cite))


def _plain_prose_para(s):
    """A single-paragraph candidate for quote wrapping: not a heading/list/table/def/native
    blockquote, one line of prose."""
    return bool(s) and '\n' not in s and not s.startswith(('>', '#', '-', '*', '|', '[', '!', '<')) \
        and not re.match(r'^\d+[.)]\s', s)


def _wrap_quote_blockquotes(md):
    """Mark block quotations Mistral emitted as PLAIN paragraphs (it gives no structural signal —
    no '>' and no indent) as markdown '>' blockquotes. Conservative shape: the previous paragraph
    ends with a COLON (an explicit quote introduction — "…as follows:") and this paragraph is
    fully wrapped in quote marks (opening quote first char, closing quote at the end, allowing a
    trailing period / footnote marker) and long enough to be a passage, not a quoted term.
    Runs on the JOINED document, not per page — a quotation routinely opens a fresh page while
    its "…conclude that:" intro sits at the bottom of the previous one."""
    paras = re.split(r'\n\s*\n', md)
    prev_stripped = ''
    for k, para in enumerate(paras):
        s = para.strip()
        if (s and s[0] in _QUOTE_OPEN_CHARS
                and not s.startswith('> ')
                and len(s) >= 80
                and '\n' not in s
                and _QUOTE_PARA_END_RE.search(s)
                and _QUOTE_INTRO_END_RE.search(prev_stripped)):
            paras[k] = '> ' + s
        # Citation-terminated quote (244ae673 / 68252cc2): a substantial plain paragraph whose
        # final characters are ". (Author, 1998, p.5)" — terminal punctuation BEFORE the paren
        # and no period after it. That ordering only occurs when the paren is a block-quote
        # attribution; an inline citation keeps its period after the paren. Needs no intro.
        # Must open uppercase/quote — a lowercase opener is a page-break continuation of a
        # body paragraph, not a quotation.
        elif (_plain_prose_para(s) and len(s) >= 150
                and (s[0].isupper() or s[0] in _QUOTE_OPEN_CHARS)
                and _quote_cite_terminal(s)):
            paras[k] = '> ' + s
        # Attributed-colon quote (3fbb92da): the intro ends in a reporting verb + colon
        # ("As Neocleous (2013: np) argues:") and the paragraph itself is quote-DENSE (>= 2
        # internal double-quoted spans) — a quotation typeset without wrapping quote marks.
        # A quoteless paragraph after a plain colon intro stays a paragraph (pinned negative).
        elif (_plain_prose_para(s) and len(s) >= 80
                and _QUOTE_INTRO_END_RE.search(prev_stripped)
                and (_QUOTE_INTRO_REPORTING_RE.search(prev_stripped)
                     or _QUOTE_CITE_YEARISH_RE.search(prev_stripped))
                and len(_QUOTE_DQUOTE_SPAN_RE.findall(s)) >= 2
                and re.search(r"[.?!…\"'’”]\s*(?:\[\^\d+\])?\s*$", s)):
            paras[k] = '> ' + s
        prev_stripped = s
    # EPIGRAPH shape (244ae673's Fanon quotes): a plain quote paragraph followed by a standalone
    # dash-led attribution line ("-Franz Fanon, The Wretched of the Earth, 1963, p. 36"). The
    # attribution must carry a comma-separated citation with a year/page, and must not be a
    # markdown BULLET (a list is consecutive dash lines — neighbours are checked). Quote and
    # attribution wrap as ONE blockquote via the '>' connector line.
    for k, para in enumerate(paras):
        if para is None or k == 0 or paras[k - 1] is None:
            continue
        s = para.strip()
        if (not _QUOTE_DASH_ATTRIBUTION_RE.match(s)
                or ',' not in s
                or ':' in s
                or not _QUOTE_CITE_YEARISH_RE.search(s)):
            continue                              # ':' = publisher colon — a repeat-author
                                                  # bibliography entry, not an attribution
        nxt = next((paras[j].strip() for j in range(k + 1, len(paras))
                    if paras[j] is not None and paras[j].strip()), '')
        if nxt and nxt[0] in '-–—' and not _QUOTE_CITE_YEARISH_RE.search(nxt):
            continue                              # consecutive dash lines — a bullet list
        quote = paras[k - 1].strip()
        if (_plain_prose_para(quote) and len(quote) >= 60
                and quote[:1] not in '-–—'
                and not _BIB_AUTHOR_FIRST_RE.match(quote)
                and (quote[0].isupper() or quote[0] in _QUOTE_OPEN_CHARS)):
            paras[k - 1] = '> ' + quote + '\n>\n> ' + s
            paras[k] = None
    # A PAGE-SPANNING quotation Mistral wrapped only half of: the continuation page arrives as a
    # native '> ' paragraph opening in lowercase, while the quote's first half (previous page)
    # sits unwrapped — it opens with a quote char but never closes (cut at the page turn). Pull
    # the first half into the same blockquote, with a '>' separator line so the converter renders
    # ONE <blockquote> ('‘Yet, while all of these changes…' / '> are omitted when…').
    for k, para in enumerate(paras):
        if para is None:
            continue
        s = para.strip()
        if not s.startswith('> '):
            continue
        first_content = s[2:].lstrip()
        if not first_content[:1].islower():
            continue
        j = k - 1
        while j >= 0 and (paras[j] is None or not paras[j].strip()):
            j -= 1
        if j < 0 or paras[j] is None:
            continue
        prev = paras[j].strip()
        if (prev and prev[0] in _QUOTE_OPEN_CHARS
                and not prev.startswith('> ')
                and '\n' not in prev
                and not _QUOTE_PARA_END_RE.search(prev)):
            paras[j] = '> ' + prev + '\n>\n' + s
            paras[k] = None
    return '\n\n'.join(p for p in paras if p is not None)

_BOX_HEADING_PARA_RE = re.compile(r'^#{1,6}[ \t]+\S')

# A BREAKOUT-BOX title — the BMJ-family vocabulary for boxed summaries. Only sections with
# these titles get the box RENDERING below; a genuine body section that merely got relocated
# keeps its ordinary paragraphs.
_BOX_TITLE_RE = re.compile(
    r'(?i)^#{1,6}[ \t]+(?:summary points?|key (?:points?|messages?|findings?)|'
    r'learning points?|practice points?|what this (?:study|paper) adds|'
    r'policy implications?|box \d+[.:]?)\b')


_DEF_OPEN_PARA_RE = re.compile(r'^\[\^(\d+)\]:')


def _order_trailing_def_block(combined):
    """Put the document-end footnote block back in numeric order.

    The pypdf rescue APPENDS whatever the text layer gave it after the defs the OCR already
    produced, so a book whose notes were half-lost renders its Footnotes section as
    4,7,8,9,10,11,1,2,3,5 (ffbb3ac7, where 8 of 11 notes are pypdf rescues). Only the maximal
    TRAILING run of single-paragraph def openers is sorted — the moment a non-def paragraph
    appears (a def's page-spanning continuation, which belongs to the def above it) the run stops,
    so a continuation can never be detached from its definition."""
    paras = re.split(r'\n\s*\n', combined)
    start = len(paras)
    for i in range(len(paras) - 1, -1, -1):
        if _DEF_OPEN_PARA_RE.match(paras[i].strip()):
            start = i
        elif paras[i].strip():
            break
    block = paras[start:]
    if len(block) < 2:
        return combined
    nums = [int(_DEF_OPEN_PARA_RE.match(p.strip()).group(1)) for p in block]
    if nums == sorted(nums):
        return combined
    paras[start:] = [p for _n, p in sorted(zip(nums, block), key=lambda t: t[0])]
    return '\n\n'.join(paras)


_IMAGE_LINE_RE = re.compile(r'^!\[[^\]]*\]\([^)]*\)\s*$')
_FIGURE_CAPTION_LINE_RE = re.compile(
    r'^(?:\*\*|\*)?(?:Figure|Fig\.|Table|Abbildung|Abb\.|Tabelle|Graph|Chart)\s*\d+\s*[:.]')


def _rejoin_figure_interrupted_sentences(md):
    """A captioned figure the page layout floats into the MIDDLE of a sentence.

    d3b5d31f: '…must be communicated back by the server to all the other' → the image →
    'clients. In addition, …' → 'Figure 3: An example of…'. The sentence is rejoined and the
    figure, with its caption, placed after the paragraph it interrupted.

    The CAPTION is what makes it a float. A display the sentence itself runs through — 'such
    that the diagram of the form' → image → 'is a pullback.' (df532d32) — carries none, and
    moving it would take the diagram out of the sentence that points at it. So: the paragraph
    above must end visibly mid-sentence, the block must hold nothing but image lines, caption
    lines and ONE lower-case continuation, and at least one caption. Returns (md, moved)."""
    paras = re.split(r'\n\s*\n', md)
    moved = 0
    for i in range(1, len(paras)):
        lines = [l for l in paras[i].split('\n') if l.strip()]
        if len(lines) < 3 or not _IMAGE_LINE_RE.match(lines[0].strip()):
            continue
        cont = [k for k, l in enumerate(lines)
                if not _IMAGE_LINE_RE.match(l.strip())
                and not _FIGURE_CAPTION_LINE_RE.match(l.strip())]
        if len(cont) != 1 or not lines[cont[0]].strip()[0].islower():
            continue
        if not any(_FIGURE_CAPTION_LINE_RE.match(l.strip()) for l in lines):
            continue
        prev = paras[i - 1].strip()
        if (len(prev) < 40 or '\n' in prev or prev.startswith(('>', '|', '!', '[', '#'))
                or not re.search(r'[a-z,]$', prev) or not tail_is_mid_sentence(prev)):
            continue
        paras[i - 1] = prev + ' ' + lines[cont[0]].strip()
        paras[i] = '\n'.join(l for k, l in enumerate(lines) if k != cont[0])
        moved += 1
    return ('\n\n'.join(paras), moved) if moved else (md, 0)


_SERIES_ITEM_RE = re.compile(r'^(#{1,6}[ \t]+)?([A-Z]{1,2})\d{1,2}(?:\.\d{1,2})*\.[ \t]+\S')


def _demote_minority_series_headings(md):
    """Members of a labelled series the OCR made headings while leaving the rest as prose.

    0eb69a75 states nine theses "T1. … T9." with sub-theses "T4.1 …", each a full sentence set
    as an ordinary paragraph. The OCR marked four of the twenty-odd as headings ("## T5. More
    information does not result a radically new society, despite of the assumptions of
    'enthusiasts.' …"). Where one label letter runs through the document and most of its
    members are paragraphs, the few headings among them are the same thing and go back to
    prose. Returns (md, demoted)."""
    paras = re.split(r'\n\s*\n', md)
    series = {}
    for i, p in enumerate(paras):
        t = p.strip()
        m = _SERIES_ITEM_RE.match(t) if '\n' not in t else None
        if m:
            series.setdefault(m.group(2), []).append((i, bool(m.group(1))))
    demoted = 0
    for _label, members in series.items():
        heads = [i for i, is_head in members if is_head]
        plain = len(members) - len(heads)
        if not heads or plain < 3 or len(heads) >= plain:
            continue
        for i in heads:
            paras[i] = re.sub(r'^#{1,6}[ \t]+', '', paras[i].strip())
            demoted += 1
    return ('\n\n'.join(paras), demoted) if demoted else (md, 0)


def _relocate_sentence_interrupting_boxes(md):
    """A boxed side-section (BMJ 'Summary points', 63817b36) that print layout drops into the
    MIDDLE of a body sentence: Mistral emits '…they seek and' → '## Summary points' → the box
    paragraphs → 'compete for the best…'. Detect the interruption (paragraph before a heading
    ends mid-sentence; a LOWERCASE-opening paragraph within the next few resumes it), rejoin
    the split sentence, and move the box after it. Bounded to 8 paragraphs and aborted at the
    next heading, so a genuine long section is never dragged around.

    The interruption must be PROVEN, not merely shaped: the paragraph above the heading has to
    end visibly mid-sentence (`_tail_is_mid_sentence`) or the only thing between the two halves
    is page chrome. Relocation moves whole sections around and glues two paragraphs together, so
    a guess here costs more than doing nothing — see _OPEN_TAIL_WORDS."""
    paras = re.split(r'\n\s*\n', md)
    moved = 0
    i = 0
    while i < len(paras):
        p = paras[i].strip()
        if i > 0 and _BOX_HEADING_PARA_RE.match(p):
            prev = paras[i - 1].strip()
            if (prev and len(prev) >= 40                  # a short label ("Review") is page
                    and not _BOX_HEADING_PARA_RE.match(prev)   # chrome, not a split sentence
                    and not prev.startswith(('>', '|', '!', '['))
                    and not is_label_line(prev)           # front matter / caption / locator
                    and re.search(r'[a-z,–—-]$', prev)):  # ';' ends a list item, not a sentence
                for j in range(i + 1, min(i + 9, len(paras))):
                    q = paras[j].strip()
                    if not q:
                        continue
                    if _BOX_HEADING_PARA_RE.match(q):
                        break                     # another heading — not a bounded box
                    if q[0].islower():
                        box = paras[i:j]
                        # The interruption must be PROVEN: either the tail is visibly unfinished,
                        # or everything between the two halves is page chrome. A complete-looking
                        # line + an unrelated lowercase paragraph a few slots down is the shape of
                        # ordinary front matter followed by a page-break continuation that belongs
                        # to the paragraph right above it — relocating there shreds the document.
                        if not (tail_is_mid_sentence(prev)
                                or all(is_page_chrome(re.sub(r'^#{1,6}[ \t]+', '', b.strip()))
                                       for b in box)):
                            break
                        paras[i - 1] = prev + ' ' + q
                        del paras[i:j + 1]
                        paras[i:i] = box
                        # BREAKOUT-BOX rendering: when the relocated section carries a
                        # box-vocabulary title ("Summary points", "Key messages", …), its
                        # statements render as ONE inset blockquote under the heading — the
                        # closest reader primitive to the bordered box in print. A relocated
                        # section with an ordinary title keeps ordinary paragraphs.
                        body = [b.strip() for b in box[1:]]
                        if (_BOX_TITLE_RE.match(box[0].strip())
                                and 2 <= len(body) <= 8
                                and all(0 < len(b) < 500
                                        and not b.startswith(('>', '#', '|', '!', '['))
                                        for b in body)):
                            # the box TITLE goes INSIDE the inset as bold text — exactly how
                            # print renders it (bold label inside the bordered box), so the
                            # whole unit reads as one secondary block; and it never touches
                            # the heading machinery (TOC, chapter structure, m4b chapters)
                            title = re.sub(r'^#{1,6}[ \t]+', '', box[0].strip())
                            members = [f'**{title}**'] + body
                            joined = '\n>\n'.join(
                                '> ' + b.replace('\n', '\n> ') for b in members)
                            paras[i:i + len(box)] = [joined]
                            moved += 1
                            i += 1
                            break
                        moved += 1
                        i += len(box)
                        break
        i += 1
    if moved:
        print(f"  Relocated {moved} sentence-interrupting boxed section(s) after the sentence "
              f"they split (side-box flattened into the body mid-sentence)")
    return '\n\n'.join(paras)


_HEADING_LINE_RE = re.compile(r'(?m)^#{1,6}[ \t]+(.+?)\s*$')
_LEADING_HEADING_RE = re.compile(r'^#{1,6}[ \t]+([^\n]+)')
# STRUCTURAL headings legitimately open a fresh page long after the same text appeared earlier
# (93d34a74: a mid-book '# References' section heading, then the real back-of-book bibliography
# opening its own page with '# References' — stripping that as a "leak" re-anchored bibliography
# extraction on the early heading and collapsed 590 entries to 54). For these, only the
# CONSECUTIVE-page repeat (the multi-page-section leak: '# Bibliography' opening 14 pages in a
# row) is stripped; the seen-anywhere rule applies to chapter/section titles only.
_STRUCTURAL_HEADING_RE = re.compile(
    r'(?i)^((foot|end)?notes|references|bibliography|works cited|index|appendix.*|acknowledg.*)$')


def _norm_heading(text):
    return re.sub(r'\s+', ' ', (text or '')).strip()


_TOC_ENTRY_RE = re.compile(r'^(.{2,130}?)(?:\s*\.{2,}\s*|\s+)(?:\d{1,4}|[ivxlc]{1,7})$')


def _norm_title(t):
    t = t.replace('“', '"').replace('”', '"').replace('’', "'").replace('‘', "'")
    t = t.replace('&amp;', '&')
    t = re.sub(r'[‒–—―]', '-', t)
    return re.sub(r'\s+', ' ', t).strip()


def _toc_key(t):
    """Matching key for a heading against the printed Contents: quote/whitespace-normalised,
    casefolded, leading chapter number stripped ('6. Writing…' and 'WRITING…' both key
    'writing copyright licenses')."""
    t = _norm_title(t)
    # "Chapter 2 Some Basic Economics…" is the Contents' "2. Some Basic Economics…" with the
    # word spelled out; without this every chapter opening of the-wealth-of-networks matched no
    # entry and was DEMOTED to h2 alongside its own subsections, flattening the whole ToC.
    t = re.sub(r'(?i)^chapter\s+(?:\d+|[ivxlc]+|[a-z]+)\s*[.:]?\s+', '', t)
    t = re.sub(r'^\d+[.)]?\s+', '', t)
    # "Part One. The Networked…" (Contents) vs "Part One The Networked…" (body divider).
    t = re.sub(r'(?i)^(part\s+\S+?)[.:]\s+', r'\1 ', t)
    return t.casefold()


def _rejoin_toc_wrapped_headings(md, toc_numbered):
    """'# Chapter 10 Social Ties: Networking' + '## Together' is ONE chapter title wrapped over
    two lines (the Contents prints '10. Social Ties: Networking Together'). Merge two stacked
    headings only when the first matches no Contents entry and the pair together does."""
    lines = md.split('\n')
    for a in range(len(lines)):
        ha = re.match(r'^(#{1,6})\s+(.+?)\s*$', lines[a] or '')
        if not ha or _toc_key(ha.group(2)) in toc_numbered:
            continue
        # A bare label over its title ('# Chapter 1' / '## Introduction to data') is two headings
        # by design; merging it pulled open-intro-statistics' chapter mini-contents into a note.
        if re.fullmatch(r'(?i)[*_\s]*(?:chapter|part|book|section|volume)\s+\S+[*_\s]*', ha.group(2)):
            continue
        b = a + 1
        while b < len(lines) and not (lines[b] or '').strip():
            b += 1
        if b >= len(lines):
            continue
        hb = re.match(r'^#{1,6}\s+(.+?)\s*$', lines[b] or '')
        if hb and _toc_key(ha.group(2) + ' ' + hb.group(1)) in toc_numbered:
            lines[a] = f'{ha.group(1)} {ha.group(2)} {hb.group(1)}'
            for k in range(a + 1, b + 1):
                lines[k] = None
    return '\n'.join(l for l in lines if l is not None)


def _demote_toc_entry_headings(combined, toc_titles):
    """A Contents ENTRY never becomes a heading: '# 1. Introduction: A Moment of Opportunity
    and Challenge 1' (the-wealth-of-networks, promoted by the geometry pass because the Contents
    page is set in the heading face). The trailing page number is the tell — a body heading
    does not print its own folio — and the title must be a Contents title."""
    if not toc_titles:
        return combined, 0
    n = 0

    def _fix(m):
        nonlocal n
        text = m.group(2)
        e = _TOC_ENTRY_RE.match(text)
        # A bare LABEL ("Chapter 1", "Part 2") has the entry shape too, but it is the body's
        # own chapter label (class_and_nation: '# Chapter 1' over its title).
        if e and re.fullmatch(r'(?i)\W*(?:chapter|part|book|section|volume|appendix)\W*', e.group(1)):
            return m.group(0)
        if e and re.search(r'\d\s*$', text):
            t = _norm_title(e.group(1))
            if t in toc_titles or re.sub(r'^\d+[.)]\s*', '', t) in toc_titles:
                n += 1
                return text
        return m.group(0)
    combined = re.sub(r'(?m)^(#{1,6})[ \t]+(.+?)[ \t]*$', _fix, combined)
    # …and a heading inside the Contents block that is followed straight by a Contents entry is
    # a Contents line itself ('## Part One. The Networked Information Economy' over
    # '2. Some Basic Economics… 35'). A real section heading is followed by prose.
    lines = combined.split('\n')
    start = next((k for k, l in enumerate(lines) if re.match(r'(?i)^#{1,6}\s+(table of )?contents\s*$', l)), None)
    if start is not None:
        for k in range(start + 1, min(start + 150, len(lines))):
            m = re.match(r'^#{1,6}[ \t]+(.+?)[ \t]*$', lines[k])
            if not m:
                continue
            t = _norm_title(m.group(1))
            if t not in toc_titles:
                continue
            nxt = next((l.strip() for l in lines[k + 1:] if l.strip()), '')
            if _TOC_ENTRY_RE.match(re.sub(r'^#{1,6}\s+', '', nxt)) and not nxt.startswith('#'):
                lines[k] = m.group(1)
                n += 1
        combined = '\n'.join(lines)
    return combined, n


def _level_untitled_numeral_runs(combined):
    """Untitled numbered sections are SIBLINGS: Bedjaoui prints sections 'I', 'II', 'III' …
    with no titles, and the OCR sized them '## I', '## II', '### III', '#### IV' — so IV read as
    a sub-sub-section of III. A run counting 1, 2, 3 … (or I, II, III …) takes its FIRST
    member's level. Returns (combined, changed)."""
    from ingestion.heading_outline_lint import numeral_runs
    lines = combined.split('\n')
    heads = []
    for k, line in enumerate(lines):
        m = re.match(r'^(#{1,6})[ \t]+(.+?)[ \t]*$', line)
        if m:
            heads.append((k, len(m.group(1)), m.group(2)))
    changed = 0
    for run in numeral_runs(heads):
        want = run[0][1]
        for idx, lvl, t in run[1:]:
            if lvl != want:
                k = heads[idx][0]
                lines[k] = '#' * want + ' ' + t
                changed += 1
    return '\n'.join(lines), changed


def _drop_empty_heading_markers(combined):
    """A bare '##' line (the OCR's heading marker with no title text) is a blank ToC entry —
    35 of them in one article. Removed outside fenced code. A heading holding only footnote
    markers ('## [^244]', 22 in world2000world) is re-attached to the paragraph above it, where
    the marker was printed. Returns (combined, n)."""
    lines, out, fenced, n, skip_blank = combined.split('\n'), [], False, 0, False
    for line in lines:
        if line.lstrip().startswith('```'):
            fenced = not fenced
        if not fenced and re.match(r'^#{1,6}[ \t]*[#*_ \t]*$', line):
            n += 1
            skip_blank = not out or not out[-1].strip()   # don't leave a double blank behind
            continue
        # a heading holding ONLY footnote markers ('## [^244]') is the end of the paragraph
        # before it, cut off by the page break: the markers go back onto that paragraph
        fm = None if fenced else re.match(r'^#{1,6}[ \t]*((?:\[\^\d+\][ \t]*)+)$', line)
        if fm:
            k = len(out) - 1
            while k >= 0 and not out[k].strip():
                k -= 1
            if k >= 0 and not re.match(r'^(?:#{1,6}\s|```|\[\^\d+\]:)', out[k]):
                out[k] = out[k].rstrip() + re.sub(r'\s+', '', fm.group(1))
                n += 1
                skip_blank = not out[-1].strip()
                continue
        if skip_blank and not line.strip():
            skip_blank = False
            continue
        skip_blank = False
        out.append(line)
    return ('\n'.join(out), n) if n else (combined, 0)


def _close_heading_level_gaps(combined):
    """Make every heading exactly one level below its parent, keeping the tree.

    The OCR picks heading sizes from the page, not from the outline, so it routinely jumps
    levels: a book title at h1 over sections at h3, an article's 'Abstract' at h6, '2.1.4' at h4
    under '2.1' at h2. The reader's ToC then indents a child two steps under its parent, or
    shows a level with no entries. Each heading is re-levelled to its nearest real ancestor's
    level + 1 (a stack of original levels), so h1, h3, h4, h3 becomes h1, h2, h3, h2: parent/
    child relationships are unchanged — only the gaps close. Returns (combined, changed)."""
    lines = combined.split('\n')
    stack = []          # [(original_level, new_level)]
    changed = 0
    fenced = False
    for k, line in enumerate(lines):
        if line.lstrip().startswith('```'):
            fenced = not fenced
            continue
        if fenced:
            continue
        m = re.match(r'^(#{1,6})([ \t]+.*)$', line)
        if not m:
            continue
        lvl = len(m.group(1))
        while stack and stack[-1][0] >= lvl:
            stack.pop()
        new = stack[-1][1] + 1 if stack else lvl
        new = min(new, lvl)            # never deepen a heading, only close gaps above it
        # A dotted section number ('5.3.14 …') already fixed this level (_level_numbered_headings):
        # the gap above it is a parent the OCR DROPPED ('5.3'), and pulling it up would put it
        # out of line with its numbered siblings.
        if re.match(r'^[ \t]*[*_]*\d+(?:\.\d+)+', m.group(2)):
            new = lvl
        stack.append((lvl, new))
        if new != lvl:
            lines[k] = '#' * new + m.group(2)
            changed += 1
    return '\n'.join(lines), changed


def _demote_table_notes_headings(combined):
    """A table's source notes ('Notes' over 'a. Large ambiguity results…') are not a section:
    as '# Notes' they opened a top-level division in the middle of chapter 9. A Notes heading
    whose first line is a LETTERED note stays as a plain label."""
    n = 0

    def _fix(m):
        nonlocal n
        n += 1
        return m.group(2) + m.group(3)
    combined = re.sub(r'(?m)^(#{1,6})[ \t]+((?:Table )?Notes?)[ \t]*$(\n\s*\n[a-z]\.\s)', _fix, combined)
    return combined, n


def _level_notes_section_subheadings(combined):
    """Inside the back-of-book notes, the per-chapter / per-part subheadings are siblings:
    the OCR set 'CHAPTER 10.' at # among a run of ## ('## CHAPTER 1.', '## PART I.' …), which
    made one chapter's notes a top-level division of its own."""
    lines = combined.split('\n')
    start = None
    for k in range(len(lines) - 1, -1, -1):
        if re.match(r'(?i)^#\s+(?:end)?notes\s*$', lines[k]):
            start = k
            break
    if start is None:
        return combined, 0
    levels = {}
    for k in range(start + 1, len(lines)):
        m = re.match(r'^(#{1,6})\s+((?:CHAPTER|PART)\b.*)$', lines[k], re.I)
        if m:
            levels.setdefault(len(m.group(1)), []).append(k)
        elif re.match(r'^#\s', lines[k]):
            break                                    # the next top-level division (Index)
    if len(levels) < 2:
        return combined, 0
    common = max(levels, key=lambda l: len(levels[l]))
    n = 0
    for lvl, ks in levels.items():
        if lvl == common:
            continue
        for k in ks:
            lines[k] = re.sub(r'^#{1,6}', '#' * common, lines[k])
            n += 1
    return '\n'.join(lines), n


_STRUCTURAL_TIER_EXEMPT_RE = re.compile(
    r'(?i)^(?:(?:foot|end)?notes|references|bibliography|works cited|index|contents|'
    r'acknowledg\w*|appendix\b.*|preface|foreword|introduction|conclusions?)\b')


def _tier_headings_by_case(combined, min_each=5, max_orphan_share=0.2):
    """Restore the A-head / B-head split the OCR flattened, from letter CASE.

    Books that set A-heads in capitals and B-heads in upper-and-lower case come back from the OCR
    with both at one level (the-wealth-of-networks: 51 'THE EMERGENCE OF…' and 67 'Enhanced
    Autonomy' all at ##, so the ToC was one undifferentiated list per chapter). The PDF's type
    styles cannot tell them apart there (both StoneSans semibold), but the case can — IF the
    document really uses it as a tier: both kinds are common at the same level, and the mixed-
    case ones sit UNDER a capitals one within their chapter (at most a fifth occur before the
    chapter's first capitals heading). Then mixed-case headings at that level go one deeper.
    Front/back matter names (Notes, Index, Acknowledgments, Introduction …) never move, and
    nothing happens past the back-of-book notes. Returns (combined, demoted)."""
    lines = combined.split('\n')
    heads = []      # (line idx, level, text)
    for idx, line in enumerate(lines):
        m = re.match(r'^(#{1,6})[ \t]+(.+?)[ \t]*$', line)
        if m:
            heads.append((idx, len(m.group(1)), m.group(2)))
    # stop at the back-of-book notes / bibliography / index
    # The back matter starts at the LAST back-of-book divider run: a table's own "Notes" heading
    # mid-chapter (the-wealth-of-networks ch. 9) is not where the body ends.
    cut = len(heads)
    for k in range(len(heads) - 1, -1, -1):
        _i, lvl, t = heads[k]
        if lvl == 1 and re.match(r'(?i)^(?:(?:foot|end)?notes|bibliography|references|index)\b', t):
            cut = k
        elif lvl == 1 and k < cut:
            break
    body = heads[:cut]

    # A NUMBERED or LABELLED heading carries its own level ('2. The historical…', '1.1 …',
    # 'Example 1.14.', 'CHAPTER 1. INTRODUCTION…', 'PART I') — it never moves and never counts
    # as the capitals tier. Without this, a caps PART divider (fabrizio2023the) and caps running
    # heads (open-intro-statistics) passed for A-heads and dragged numbered chapters under them.
    def labelled(t):
        # 'GUIDED PRACTICE 1.2', 'EXAMPLE 1.5' — a short label number; a four-digit YEAR ends
        # real titles ('Executive Board Discussions in November–December 1974', IMF history)
        if re.search(r'(?<![\d–-])\d{1,3}(?:\.\d+)*\.?\s*$', t):
            return True
        return bool(re.match(r'(?i)^[*_\s]*(?:\(?\d+(?:\.\d+)*[.):]?\s|[ivxlc]+\.\s|'
                             r'(?:chapter|part|book|section|volume|appendix|example|exercise|'
                             r'figure|table|box|case)\b)', t))

    def caps(t):
        letters = [c for c in re.sub(r'\[\^\d+\]', '', t) if c.isalpha()]
        return len(letters) >= 4 and all(c.isupper() for c in letters) and not labelled(t)

    # A book that NUMBERS its sections ('1.2 Data basics', '2.1.5 …') has its hierarchy in the
    # numbers; its capitals headings are boxed definitions or callouts (open-intro-statistics:
    # 'ADDITION RULE OF DISJOINT OUTCOMES'), not a tier.
    if sum(1 for _i, _l, t in body if re.match(r'^[*_\s]*\d+\.\d+', t)) >= 5:
        return combined, 0

    demoted_total = 0
    for level in (2, 3):
        caps_n = sum(1 for _i, l, t in body if l == level and caps(t))
        mixed = [(i, t) for i, l, t in body
                 if l == level and not caps(t) and not labelled(t)
                 and not _STRUCTURAL_TIER_EXEMPT_RE.match(t)]
        if caps_n < min_each or len(mixed) < min_each:
            continue
        # The capitals must be a tier OF the chapters: at least three chapters above this level,
        # and capitals sections in most of them.
        segs, cur = [], None
        for _i, l, t in body:
            if l < level:
                cur = [False]
                segs.append(cur)
            elif cur is not None and l == level and caps(t):
                cur[0] = True
        if len(segs) < 3 or sum(1 for s_ in segs if s_[0]) < 0.6 * len(segs):
            continue
        # chapters = segments between headings ABOVE this level
        orphans = 0
        seen_caps = False
        mixed_set = {i for i, _t in mixed}
        for i, l, t in body:
            if l < level:
                seen_caps = False
            elif l == level and caps(t):
                seen_caps = True
            elif i in mixed_set and not seen_caps:
                orphans += 1
        if orphans > max_orphan_share * len(mixed):
            continue
        # Only from the document's first capitals heading on: front matter before it (a
        # cataloguing-data heading, an epigraph title) belongs to no section.
        first_caps = next(i for i, l, t in body if l == level and caps(t))
        moved = [(i, t) for i, t in mixed if i > first_caps]
        for i, t in moved:
            lines[i] = '#' * (level + 1) + ' ' + t
        demoted_total += len(moved)
        break
    return '\n'.join(lines), demoted_total


def _collect_toc_titles(pages):
    """The book's own printed CONTENTS page — the first front-matter page carrying >= 5
    'Title … N' lines — parsed into the authoritative structure. OCR routinely drops the big
    styled chapter-opening headings entirely (f07b7fff chapters 7-9 opened as PLAIN text with
    no heading anywhere in the body), and the print TOC is the one place the full structure
    reliably survives.

    Returns (titles, page_idx, numbered, all_keys, part_before):
      titles      — promotion set: every entry normalised + leading-number-stripped variant
      numbered    — {toc_key: full printed title} for NUMBERED chapter entries, so a body
                    heading that lost its number ('Geeks and Recursive Publics') can be
                    rewritten to the printed form ('1. Geeks and Recursive Publics')
      all_keys    — toc_key of every entry (level normalisation: an h1 matching none demotes)
      part_before — {successor toc_key: PART title} for 'PART …' divider entries, so a part
                    heading OCR dropped can be re-injected above its first chapter"""
    def _page_lines(page):
        md = page.get('markdown', '') or ''
        return [re.sub(r'^#{1,6}\s+', '', l.strip()) for l in md.split('\n') if l.strip()]

    for idx, page in enumerate(pages[:15]):
        lines = _page_lines(page)
        # A List of Tables/Figures page has the same 'Caption … N' shape but supplies CAPTIONS,
        # not section titles — never let it win the first-match over the real Contents.
        if lines and re.match(r'(?i)^list of (tables|figures|illustrations|maps)', lines[0]):
            continue
        entries = [l for l in lines if _TOC_ENTRY_RE.match(l)]
        if len(entries) >= 5:
            # A long Contents CONTINUES onto following pages (ad752a46's III/IV/CONCLUSION sat
            # on page 2 and were never harvested) — keep consuming while a page still carries
            # >= 2 entry-shaped lines.
            toc_pages = [idx]
            for nxt in range(idx + 1, min(idx + 4, len(pages))):
                nlines = _page_lines(pages[nxt])
                if sum(1 for l in nlines if _TOC_ENTRY_RE.match(l)) >= 2:
                    toc_pages.append(nxt)
                    lines = lines + nlines
                else:
                    break
            titles = set()
            ordered = []
            for l in lines:
                m = _TOC_ENTRY_RE.match(l)
                if m:
                    t = _norm_title(m.group(1))
                else:
                    # Non-entry lines on the Contents page are titles only in DIVIDER shape
                    # (short + 'PART …' or ALL CAPS) — a Contents block embedded mid-page
                    # (law-review abstracts) must not leak its prose paragraphs into the
                    # title set (ad752a46 promoted an abstract paragraph to h1).
                    t = _norm_title(l)
                    # A PART line is allowed a full title's length: "Part Three. Policies of
                    # Freedom at a Moment of Transformation" is 61 characters, and at the old
                    # 60 cap it dropped out of the Contents and its body divider was demoted.
                    if re.search(r'(?i)\((?:continued|cont\.?)\)\s*$', t):
                        continue        # a Contents page repeating its part header, not a title
                    if not ((len(t) <= 120 and re.match(r'(?i)^part\s+\S+', t))
                            or (len(t) <= 60 and t.isupper())):
                        continue
                if t:
                    ordered.append(t)
                    titles.add(t)
                    titles.add(re.sub(r'^\d+[.)]\s+', '', t))
            numbered = {}
            all_keys = set()
            part_before = {}
            pending_part = None
            for t in ordered:
                all_keys.add(_toc_key(t))
                if re.match(r'(?i)^part\b', t):
                    pending_part = t
                    continue
                # Sectioning grammars, each with its target LEVEL: arabic chapters ('1. Title')
                # and roman sections ('IV. FROM TAXI WORK…' — law-review style) are top-level;
                # DOTTED-DECIMAL entries nest by depth ('1.1 …' → h2, '2.1.5 …' → h3);
                # single-LETTER entries ('A. The Chauffeurs' Union…') are subsections at h2;
                # an ALL-CAPS unnumbered entry (INTRODUCTION, CONCLUSION) is a top-level
                # division. 'I.' is roman, not the letter I; other single letters (incl.
                # V/X/C) read as letters — a lone 'C.' section is a subsection in every book.
                _dotted = re.match(r'^\d+(\.\d+)+\s+\S', t)
                if _dotted:
                    level = min(1 + t.split(' ')[0].count('.'), 4)
                elif re.match(r'^\d+[.)]?\s+\S', t) or re.match(r'^(?:I|[IVX]{2,})[.)]\s+\S', t):
                    level = 1
                elif re.match(r'^[A-Z][.)]\s+\S', t):
                    level = 2
                elif t.isupper() and len(t) >= 6 and not _STRUCTURAL_HEADING_RE.match(_toc_key(t)):
                    level = 1
                else:
                    continue
                numbered.setdefault(_toc_key(t), (t, level))
                if pending_part and level == 1:
                    part_before.setdefault(_toc_key(t), pending_part)
                    pending_part = None
            return titles, set(toc_pages), numbered, all_keys, part_before
    return set(), set(), {}, set(), {}


def _collect_body_heading_texts(pages):
    """Every heading TEXT Mistral emitted anywhere in a page body, normalised — plus its
    leading-number-stripped form ('2 The development…' also as 'The development…') so it can be
    compared against extract_section_name output, which strips leading numbers. The trailing
    page number of a TOC-line heading ('4 The digitization… 129') is deliberately KEPT, so a
    TOC entry never masquerades as the real chapter heading and suppresses its injection."""
    texts = set()
    for page in pages:
        for h in _HEADING_LINE_RE.findall(page.get("markdown", "") or ""):
            t = _norm_heading(h)
            if t:
                texts.add(t)
                texts.add(re.sub(r'^\d+\s+', '', t))
    return texts


# Scholarly section dividers OCR routinely emits as PLAIN text (they are set in bold rather than
# a larger face, so Mistral sees no heading). Exact, whole-line matches only — these are titles,
# never sentence openings. Kept deliberately tight: a name here promotes a bare line to a heading,
# so anything that could legitimately open a paragraph ('Background', 'Summary') stays out.
_PLAIN_SECTION_NAMES = frozenset({
    'introduction', 'conclusion', 'conclusions', 'discussion', 'results', 'methods',
    'methodology', 'materials and methods', 'references', 'bibliography', 'works cited',
    'notes', 'endnotes', 'footnotes', 'acknowledgement', 'acknowledgements',
    'acknowledgment', 'acknowledgments', 'conflict of interest', 'conflicts of interest',
    'competing interests', 'declaration of competing interest', 'funding',
    'data availability', 'data availability statement', 'author contributions',
    'ethics statement', 'abstract', 'key messages', 'limitations',
})


def _promote_plain_sections(md, level, seen_norm):
    """Promote standalone scholarly section names OCR left as plain text into headings.

    Mistral loses these constantly: they are bold-but-not-bigger in most journal layouts, so the
    heading never reaches the markdown (e938f76f lost 'Introduction' this way — it survived as a
    bare line, while 'Conflict of interest' and 'References' were dropped from the OCR text
    outright and are beyond recovery here).

    A line qualifies only when it IS the whole block: exact match against the curated name set,
    no trailing prose, and blank-line separated. Returns (md, [promoted names]).
    """
    if not md or '\n' not in md and not md.strip():
        return md, []

    lines = md.split('\n')
    out, promoted = [], []
    for idx, line in enumerate(lines):
        bare = line.strip().rstrip(':').strip()
        key = re.sub(r'\s+', ' ', bare).lower()
        prev_blank = idx == 0 or not lines[idx - 1].strip()
        next_blank = idx + 1 >= len(lines) or not lines[idx + 1].strip()
        if (key in _PLAIN_SECTION_NAMES
                and not line.strip().startswith('#')
                and prev_blank and next_blank
                and _norm_heading(bare) not in seen_norm):
            seen_norm.add(_norm_heading(bare))
            promoted.append(bare)
            out.append(f"{'#' * level} {bare}")
        else:
            out.append(line)
    return '\n'.join(out), promoted


def _body_section_level(pages):
    """The heading level this document uses for TOP-LEVEL sections, so promoted dividers
    ('References', 'Funding') sit as siblings of the sections they divide.

    The SHALLOWEST tier that occurs more than once — not the most common one. Documents with a
    numbered hierarchy ('3. Sanctions' h3 → '4.1.1 …' h5) have their deepest tier as the most
    common, and a divider promoted there would be buried under the subsections it should follow.
    Requiring 2+ occurrences ignores a lone h1 that is really the article title. Clamped to h3:
    a structural divider is never a sub-subsection.
    """
    counts = {}
    for page in pages[1:]:
        for m in re.finditer(r'^(#{1,6})\s+\S', page.get('markdown', '') or '', re.M):
            lvl = len(m.group(1))
            counts[lvl] = counts.get(lvl, 0) + 1
    tiers = [lvl for lvl, n in counts.items() if n >= 2] or list(counts)
    return min(min(tiers), 3) if tiers else 2


# An institutional-repository COVER SHEET prepended to the real article (Leiden, LSE Research
# Online, White Rose, DASH…): boilerplate about where the file came from and how to cite it.
_COVER_SHEET_RE = re.compile(
    r'(?i)(?:downloaded from|hdl\.handle\.net|handle/\d|permanent (?:link|url)|'
    r"version:\s*(?:publisher|author|accepted|submitted)|please (?:cite|use) the (?:final|published)|"
    r'this is (?:an?|the) (?:accepted|published|author)\b.{0,40}\bversion)')


def _front_matter_chrome(pages, header_names):
    """Header-field names that merely restate the document's OWN title or byline — page chrome
    at any repeat count, never a section divider.

    A journal article's running heads alternate verso=authors / recto=short-title. With patchy
    extract_header those can each surface on a single page, sliding under the repeat threshold
    and getting injected as headings (e938f76f: '# More than a metaphor' + '# Gurminder K.
    Bhambra and Peter Newell' landed inside the reference list). Both are recoverable from the
    first page alone: the short-title is a prefix of the title heading, and every author named
    in a verso head appears in the byline.

    Returns the subset of header_names to treat as running headers.
    """
    if not pages:
        return set()

    first_md = pages[0].get('markdown', '') or ''
    # A REPOSITORY COVER SHEET pushes the real front matter off page 0 — Leiden/LSE/White Rose and
    # friends prepend "Downloaded from: https://hdl.handle.net/…  Version: Publisher's Version…",
    # so the title + byline live on page 1 (24d86fb9). Comparing against the cover alone found
    # neither, and the verso running head "Sai Englert, Jamie Woodcock and Callum Cant" was
    # injected as an h1 in the middle of the article. Only then is the NEXT page read as front
    # matter as well: widening the window unconditionally pulls body prose into this comparison,
    # and a title that happens to be mentioned in the text gets branded chrome and suppressed
    # (ca74000e's Foreword names "The Metric Tide", costing the book its own h1).
    if _COVER_SHEET_RE.search(first_md):
        first_md += '\n\n' + (pages[1].get('markdown', '') or '' if len(pages) > 1 else '')
    if not first_md.strip():
        return set()

    # A Contents page lists every chapter verbatim; this rule would then suppress the very
    # chapter-name injections books depend on. Leave those documents alone. (toc_pages is a
    # SET of page indices — comparing it to 0 silently disabled this guard.)
    _, toc_pages, _, _, _ = _collect_toc_titles(pages)
    if 0 in toc_pages:
        return set()

    def _norm(t):
        t = _norm_title(t) if '_norm_title' in globals() else _norm_heading(t)
        return re.sub(r'[^a-z0-9 ]+', '', (t or '').lower()).strip()

    first_norm = _norm(re.sub(r'^#{1,6}\s+', '', first_md, flags=re.M))
    if not first_norm:
        return set()

    chrome = set()
    for name in header_names:
        key = _norm(name)
        # Too short to be distinctive ('II', 'Notes') — the repeat threshold governs those.
        if len(key) < 8:
            continue
        # Title / short-title: the header text appears verbatim in the front matter.
        if key in first_norm:
            chrome.add(name)
            continue
        # Byline: every person named in the header appears on the first page.
        parts = [p for p in re.split(r'\s+and\s+|\s*&\s*|\s*,\s*', name) if p.strip()]
        if len(parts) >= 2 and all(len(_norm(p)) >= 6 and _norm(p) in first_norm for p in parts):
            chrome.add(name)

    return chrome


_CAPS_HEADING_LINE_RE = re.compile(r'^(#{1,6})[ \t]+([^\n]*[A-Z][^\n]*)$')


_RECENT_HEADINGS_WINDOW = 12


# A heading that opens with its own enumerator ("1. OVERALL RESULTS", "B. ANTICIPATED…",
# "IV. …", "(a) …") starts a NEW heading — 1ee13ed9 prints "# **B. …**" directly over its first
# subsection "# **1. OVERALL RESULTS**", which a bare caps rule glued into one.
_HEADING_ENUMERATOR_RE = re.compile(
    r'^[*_\s]*(?:\(?(?:\d+(?:\.\d+)*|[A-Z]|[IVXLC]+|[a-z])[.)]|PART\b|CHAPTER\b|SECTION\b)', re.IGNORECASE)


# Positive evidence that two stacked caps headings are ONE title wrapped: the first line stops on
# a word no title ends with ("…STRATEGIES IN"), or the second opens on a word no title starts
# with ("TO THE UNITED NATIONS"). Without it they are separate titles — NAM conference records
# print whole runs of complete agenda items back to back ("GENERAL AND COMPLETE DISARMAMENT" /
# "IMPLEMENTATION OF THE DECLARATION…"), and a bare caps rule glued them into one.
_WRAP_TAIL_WORDS = frozenset(
    'OF IN AND THE TO FOR ON WITH A AN BY FROM AT AS OR NOR BUT INTO ITS THEIR OUR AMONG BETWEEN '
    'VERSUS VS UPON WITHIN THROUGH OVER UNDER AGAINST TOWARD TOWARDS'.split())
_WRAP_HEAD_WORDS = frozenset(
    'OF AND TO FOR ON WITH BY FROM AT OR NOR BUT INTO AMONG BETWEEN VERSUS VS UPON WITHIN '
    'THROUGH AGAINST'.split())


def _caps_wrap_evidence(first, second):
    a = re.sub(r'[*_]+', ' ', first).split()
    b = re.sub(r'[*_]+', ' ', second).split()
    if not a or not b:
        return False
    tail, head = a[-1].strip(',:;—–-').upper(), b[0].strip(',:;—–-').upper()
    return (tail in _WRAP_TAIL_WORDS or first.rstrip().endswith((',', ':', '—', '–', '-', '&'))
            or head in _WRAP_HEAD_WORDS)


def _is_caps_heading_text(text):
    letters = [c for c in text if c.isalpha()]
    return len(letters) >= 2 and all(c.isupper() for c in letters)


def _join_wrapped_caps_headings(md):
    """Rejoin an ALL-CAPS heading the OCR split into one heading per printed line.

    "## THE DIVERSITY OF STRATEGIES IN / ## OUR CURRENT INFORMATION / ## PRODUCTION SYSTEM" is
    one centred small-caps section title wrapped over three lines (the-wealth-of-networks).
    Two same-level ALL-CAPS headings with nothing but blank lines between them on one page
    are one heading: a section never opens with zero content before its sibling, and the caps
    requirement keeps a heading followed by a real (mixed-case) subheading apart.
    """
    lines = (md or '').split('\n')
    out = []
    joined = 0
    last_heading_idx = None  # index in `out` of a caps heading still open for continuation
    for line in lines:
        m = _CAPS_HEADING_LINE_RE.match(line.rstrip())
        if m and _is_caps_heading_text(m.group(2)):
            if last_heading_idx is not None:
                pm = _CAPS_HEADING_LINE_RE.match(out[last_heading_idx])
                if (pm and pm.group(1) == m.group(1)
                        and not pm.group(2).rstrip().endswith(('.', '?', '!'))
                        and not _HEADING_ENUMERATOR_RE.match(m.group(2))
                        and _caps_wrap_evidence(pm.group(2), m.group(2))):
                    # drop the blank lines between, extend the previous heading
                    del out[last_heading_idx + 1:]
                    out[last_heading_idx] = f'{pm.group(1)} {pm.group(2).rstrip()} {m.group(2).strip()}'
                    joined += 1
                    continue
            out.append(line.rstrip())
            last_heading_idx = len(out) - 1
            continue
        if line.strip() == '' and last_heading_idx is not None:
            out.append(line)
            continue
        last_heading_idx = None
        out.append(line)
    if not joined:
        return md, 0
    return '\n'.join(out), joined


def _running_head_of_seen_heading(section_name, seen_sections):
    """True when a header-field section name is the SHORT FORM of a heading already in the body.

    Running heads abbreviate: the recto head of "Chapter 5 Individual Freedom: Autonomy,
    Information, and Law" reads "Individual Freedom". The exact-match seen check misses that, so
    a book whose heads sit under the repeat bar (one per chapter, each on ~20 of 500 pages) got
    every chapter's short title injected a second time a few pages into the chapter
    (the-wealth-of-networks: '## Individual Freedom', '## Political Freedom Part 1', …). Whole-
    word containment only, and only for names long enough to be distinctive.
    """
    key = re.sub(r'\s+', ' ', (section_name or '').lower()).strip()
    if len(key) < 8:
        return False
    pat = re.compile(r'(?<![a-z0-9])' + re.escape(key) + r'(?![a-z0-9])')
    return any(pat.search(s.lower()) for s in seen_sections if s and s.lower() != key)



# Proof-sheet registration marks in the outer margin, OCR'd as the page's last three lines:
# "-1 / 0 / +1" (also "—1 / — 0 / — +1", "__i / __o / __+i", "— I / — O / — + I"). The '+1'
# line anchors it: only the full ordered triplet at the very end of a page is removed.
_MARGIN_MARK_FILL = r'[ \t—–\-_]*'
_MARGIN_MARK_TRIPLET_RE = re.compile(
    r'(?:\n|^)' + _MARGIN_MARK_FILL + r'(?:-?[ \t]*[1Iil])?[ \t]*\n+'
    + _MARGIN_MARK_FILL + r'[0OoО○][ \t]*\n+'
    + _MARGIN_MARK_FILL + r'\+[ \t]*[1Iil][ \t_]*\s*$')


def _strip_margin_mark_triplet(md):
    new = _MARGIN_MARK_TRIPLET_RE.sub('', md or '')
    return new, new != (md or '')


_CLOSING_TAG_RE = re.compile(r'</([A-Za-z][\w-]*)\s*>')


# Elements a page's OCR text can really carry. Document-level tags (html, head, body, title) are not
# among them: a page is never a document.
_PAGE_MARKUP_TAGS = frozenset((
    'a', 'abbr', 'b', 'blockquote', 'br', 'caption', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'div',
    'dl', 'dt', 'em', 'figcaption', 'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins',
    'kbd', 'li', 'mark', 'ol', 'p', 'pre', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup',
    'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul', 'var',
))


def strip_orphan_closing_tags(md):
    """Remove closing tags the OCR invented. SICP prints its syntax in angle brackets —
    `(if <predicate> <consequent> <alternative>)` — and Mistral, reading those as elements, ends the
    passage with `</alternative></consequent></predicate></predicate>` (harold2016structure, 53 notes).
    A closer is kept only for an element a page can really contain, and only after its own opener;
    anything else (`</alternative>`, `</reg1>`, `</body>`) is noise. The `<predicate>` openers are text
    and are left alone."""
    if not md or '</' not in md:
        return md
    out, last = [], 0
    for m in _CLOSING_TAG_RE.finditer(md):
        name = m.group(1).lower()
        if name in _PAGE_MARKUP_TAGS and re.search(r'<' + re.escape(name) + r'(?:[\s>/])', md[:m.start()], re.I):
            continue
        out.append(md[last:m.start()])
        last = m.end()
    if not out:
        return md
    out.append(md[last:])
    return ''.join(out)


def assemble_markdown(response_dict, classification="unknown", footnote_meta=None, pdf_path=None,
                       segment_boundaries=None, footnote_warnings=None, geometry_blocks=None,
                       heading_lines=None):
    """Assemble pages into markdown, injecting section headings from headers. Thin conductor over the
    PDF_ASSEMBLERS registry: it runs the SHARED spine (running-header detection, sticky-notes
    tracking, page-number anchors, heading injection, numbered-notes→defs) and the SHARED tail
    (URL fixes, pypdf def-recovery, image reordering, the Footnotes heading); the per-classification
    assembler owns setup + per_page + post_combine.

    segment_boundaries (optional list[int]): page indices where a new paper
        begins in a multi-paper PDF. Each segment after the first gets a
        footnote-number offset so IDs stay globally unique.
    footnote_warnings (optional list[dict]): mojibake warnings from
        scan_footnote_mojibake. When non-empty, the pypdf def-recovery pass
        runs regardless of classification.
    geometry_blocks / heading_lines (optional): the two PDF-layout side channels
        (indentation → blockquotes, type style → headings), replayed from their
        caches when the PDF itself is absent. See quote_geometry / heading_geometry.
    """
    ctx = AssemblyContext(response_dict, classification, footnote_meta)
    pages = ctx.pages
    for page in pages:
        if page.get('markdown'):
            page['markdown'] = strip_orphan_closing_tags(page['markdown'])

    # Extract page number offset for stripping trailing page numbers
    if footnote_meta and footnote_meta.get('signals', {}).get('trailing_page_number_consistency', 0) > 0.5:
        ctx.page_number_offset = footnote_meta['signals'].get('trailing_page_number_offset')

    # Track repeated headers to identify running headers (book title etc.)
    header_counts = {}
    pages_with_header = 0
    for page in pages:
        header = page.get("header") or ""
        if header.strip():
            pages_with_header += 1
        for line in header.split('\n'):
            name = extract_section_name(line)
            if name:
                header_counts[name] = header_counts.get(name, 0) + 1
    # Headers appearing on >40% of the pages that HAVE a header are likely running headers
    # (book title / article short-title). The denominator is deliberately the header-bearing
    # population, not len(pages): Mistral's extract_header is patchy — on e938f76f it populated
    # `header` on 4 of 9 pages — and against the full page count an every-header-page running
    # head (2 of those 4) fell under the bar, got treated as a fresh section name, and was
    # INJECTED as a heading into the middle of the reference list.
    header_population = pages_with_header or len(pages)
    threshold = max(2, header_population * 0.4)
    running_headers = {name for name, count in header_counts.items() if count >= threshold}

    # Front-matter chrome: a header naming the article's own title or authors is a running head
    # at ANY count. Journal articles alternate verso=authors / recto=short-title, so with patchy
    # extraction each side can legitimately appear once — below any sane repeat threshold — yet
    # neither is ever a section divider. Both are recoverable from page 1 without any metadata:
    # the title heading contains the short-title as a prefix, and the byline lists each author.
    # Skipped when page 1 is a table of contents, where every chapter name appears verbatim and
    # this rule would suppress the legitimate chapter-name injections books rely on.
    running_headers |= _front_matter_chrome(pages, header_counts.keys())

    # Headings Mistral emitted in page BODIES, document-wide. Injection consults this: when the
    # header-field section name already exists as a body heading somewhere, injecting a copy just
    # plants a duplicate at a PAGE top (usually mid-paragraph), so the body's own heading wins.
    body_heading_texts = _collect_body_heading_texts(pages)
    toc_titles, toc_pages, toc_numbered, toc_all_keys, toc_part_before = _collect_toc_titles(pages)
    _section_level = _body_section_level(pages)
    promoted_plain_sections = []
    fence_lines_stripped = fence_pages = 0
    folio_offset = running_head_folio_offset(pages)
    folio_head_texts = running_head_texts(pages, folio_offset)
    # Headings printed on the Contents page(s). A Contents page OCR'd as headings lists every
    # chapter and part title, so it is never evidence that the BODY already carries a heading:
    # the two "short form of a seen heading" rules below ignore it (Cox, Production, Power and
    # World Order: its TOC '## Part 2: States, World Orders…' would otherwise have suppressed
    # the only body marker of Part 2).
    _toc_heading_keys = {_norm_heading(h).lower()
                         for _ti in toc_pages if _ti < len(pages)
                         for h in _HEADING_LINE_RE.findall(pages[_ti].get('markdown', '') or '')}

    # The last few body headings: a running head names the CURRENT chapter, so the header-field
    # injection's short-form check reads only these. Against every heading ever seen it suppressed
    # Two Bits' real '# CONCLUSION' chapter because a section 'Conclusion: Recursive Public' had
    # appeared hundreds of pages earlier (f07b7fff).
    _recent_headings = []

    def _blocked_running_head(name):
        # A header-field name recognised ONCE as the short form of a recent heading is that
        # chapter's running head for good: remember it, or it is injected a few pages later
        # once the full heading has scrolled out of the window (Cox: '## SOCIAL RELATIONS OF
        # PRODUCTION' surfaced mid-chapter 3).
        if name in _blocked_heads:
            return True
        if _running_head_of_seen_heading(
                name, {h for h in _recent_headings if h.lower() not in _toc_heading_keys}):
            _blocked_heads.add(name)
            return True
        return False

    _blocked_heads = set()

    def _body_seen():
        return {x for x in ctx.seen_sections if x.lower() not in _toc_heading_keys}
    margin_mark_pages = folio_head_pages = caps_headings_joined = 0

    # The per-classification assembler owns setup (e.g. the chapter-offset precompute) + per_page +
    # post_combine; the default handles the generic/unknown path.
    assembler = PDF_ASSEMBLERS.get(classification, _DEFAULT_ASSEMBLER)
    assembler.setup(ctx)

    # page_bottom + real PDF: extract the PDF text layer's per-page defs ONCE, up front. Two
    # consumers: per_page marker licensing (a line-end bare digit whose number the PDF's own
    # note area carries IS a marker, even when Mistral dropped/mis-numbered the def — deloitte
    # p9) and the missing-def recovery tail below (which otherwise re-extracts).
    ctx.pypdf_page_defs = None
    ctx.pypdf_page_texts = None
    if pdf_path and classification == 'page_bottom':
        try:
            ctx.pypdf_page_defs = extract_pypdf_footnote_defs(pdf_path, running_headers)
            ctx.pypdf_page_texts = extract_pypdf_page_texts(pdf_path)
        except Exception as e:
            print(f"  pypdf pre-extraction skipped (cannot read PDF: {e.__class__.__name__})")

    # The text layer as a witness for HEADINGS, whatever the footnote layout: the section numbers
    # the OCR drops and the bullets it promotes to headings (restore_heading_evidence_from_layer).
    ctx.layer_page_texts = ctx.pypdf_page_texts
    if pdf_path and ctx.layer_page_texts is None:
        try:
            ctx.layer_page_texts = extract_pypdf_page_texts(pdf_path)
        except Exception as e:
            print(f"  text-layer heading witness skipped (cannot read PDF: {e.__class__.__name__})")

    # Markers the OCR could not see AT ALL because the PDF encodes its digits in the Unicode
    # Private Use Area (see derive_pua_digit_map). Not gated on classification: the file that
    # exposed this is an ENDNOTES article, and the page_bottom-only gate above is exactly why its
    # 26 lost markers were never even looked for. Costs one pypdf pass and returns nothing unless
    # the document really does carry a ten-glyph PUA digit subset.
    ctx.pua_marker_seams = None
    if pdf_path:
        try:
            digit_map = derive_pua_digit_map(pdf_path)
            if digit_map:
                seams = extract_pua_marker_seams(pdf_path, digit_map)
                # Generous cap: contiguity is the real filter, and the definition count is not
                # known this early (defs are parsed per page / post-combine).
                ctx.pua_marker_seams = filter_ascending_marker_chain(seams, 999)
                found = sum(len(v) for v in (ctx.pua_marker_seams or {}).values())
                print(f"  PDF encodes digits in the Private Use Area — recovered {found} footnote marker(s) from the text layer")
        except Exception as e:
            print(f"  PUA marker pre-extraction skipped ({e.__class__.__name__})")

    # Sticky notes section tracking: once we enter "Notes" at the end of the
    # book, stay in notes mode until we hit Acknowledgements/Bibliography/etc.
    if footnote_meta:
        for entry in footnote_meta.get('page_summary', []):
            if entry.get('refs'):
                ctx.last_ref_page_idx = max(ctx.last_ref_page_idx, entry['index'])

    for i, page in enumerate(pages):
        md = page.get("markdown", "")
        header = page.get("header") or ""
        md, _n_fences = _strip_stray_code_fences(md)
        if _n_fences:
            fence_lines_stripped += _n_fences
            fence_pages += 1
        # A book's triangle/arrow bullets OCR as LaTeX glyph commands at line start
        # ("$\triangleright$ increased user involvement…") — downstream that renders as a <latex>
        # element in a <p>, not a list item. Normalise to a markdown bullet so the list survives.
        md = _LATEX_BULLET_RE.sub('- ', md)
        # "In the early 21^{st} century" — a naked LaTeX ordinal superscript nothing else claims.
        md = normalise_ordinal_superscripts(md)
        md, _n_marks = _strip_margin_mark_triplet(md)
        if _n_marks:
            margin_mark_pages += 1
        md, _n_folio = strip_running_head_folio_line(md, i, folio_offset)
        if _n_folio:
            folio_head_pages += 1
        else:
            md, _n_folio = strip_folioless_running_head(
                md, i, folio_offset, folio_head_texts,
                lambda t: (t.lower() in {x.lower() for x in _body_seen()}
                           or _running_head_of_seen_heading(t, _body_seen())))
            if _n_folio:
                folio_head_pages += 1
        md, _n_caps = _join_wrapped_caps_headings(md)
        caps_headings_joined += _n_caps
        md_stripped = md.strip()

        # A blank page OCR'd as bare punctuation (3f202e8f p276: an empty verso rendered as
        # '.') would otherwise become a lone '.' paragraph node in the reader — skip it.
        if md_stripped and re.fullmatch(r'[.,;:·•*\-–—]{1,3}', md_stripped):
            continue

        # Sticky notes section — only triggers once all body refs are done; mid-book "Notes" headings
        # (chapter-endnote books like Road from Mont Pelerin) sit BEFORE last_ref_page_idx, so they
        # stay excluded. For the classifier FALL-THROUGH ('unknown') the generic path is the ONLY
        # chance to find the notes section (there is no layout-specific assembler to harvest them), so
        # we detect its heading PERMISSIVELY: case-insensitively (an all-caps "# NOTES"), anywhere on
        # the page (MULTILINE — the heading routinely trails body prose on the transition page), and
        # INCLUDING the last-ref page (>=, because in a document-endnotes book the final in-text marker
        # and the "# NOTES" heading that opens the end-notes share one page — Cox 'Real Socialism':
        # ref 39 and "# NOTES" both on page 21, so a strict > skipped it and every numbered definition
        # stayed a dropped list item). Classified layouts keep the STRICT original detection so their
        # established output (goldens) is unperturbed — their own assembler owns definition harvesting.
        _permissive_notes = (classification == 'unknown')
        _notes_gate = (i >= ctx.last_ref_page_idx) if _permissive_notes else (i > ctx.last_ref_page_idx)
        _notes_re = r'^#+ *(Foot)?notes\b' if _permissive_notes else r'^#+ *(Foot)?[Nn]otes\b'
        _notes_flags = (re.IGNORECASE | re.MULTILINE) if _permissive_notes else 0
        if not ctx.in_notes_section and _notes_gate:
            if "Notes" in header or "NOTES" in header or "Footnotes" in header:
                ctx.in_notes_section = True
            elif re.search(_notes_re, md_stripped, _notes_flags):
                ctx.in_notes_section = True

        # Detect leaving notes section (Acknowledgements, Bibliography, Index, etc.)
        if ctx.in_notes_section:
            if re.search(r'^#+ *(Acknowledg|Bibliograph|Index|Appendi|General Bibliography)', md_stripped):
                ctx.in_notes_section = False

        is_notes_page = ("Notes" in header or "NOTES" in header
                          or i in ctx.def_heavy_pages
                          or ctx.in_notes_section)

        # Replace trailing page number with inline anchor tag
        if ctx.page_number_offset is not None:
            expected = i + ctx.page_number_offset
            last_line = md_stripped.rsplit('\n', 1)[-1].strip() if md_stripped else ''
            if re.match(r'^\d{1,4}$', last_line) and int(last_line) == expected:
                md = md.rstrip()
                md = md[:md.rfind('\n')].rstrip() if '\n' in md else ''
                md += f' <a class="pageNumber" data-page="{int(expected)}"></a>'
                md_stripped = md.strip()

        # A page whose body OPENS with a heading text we have already seen is the print running
        # header leaking into content: extract_header failed on this page (its `header` field got
        # only the page number) and Mistral emitted the chapter/section title as a fresh '# '
        # heading instead ('# 1 Introduction' opened 8 pages of 3f202e8f, '# Bibliography' 14).
        # Keep the first occurrence — the real chapter/section opening — and strip the repeats.
        # Structural headings only dedupe against the LAST 2 content pages' opening headings
        # (see _STRUCTURAL_HEADING_RE) — a window of 2 because running headers leak on RECTO
        # pages only in many books ('# Bibliography' opened pages 275/277/278/280/… of
        # 3f202e8f; a strictly-previous-page rule caught 1 of the 14). A genuine second
        # References section hundreds of pages later (93d34a74) is far outside the window.
        # Chapter/section titles dedupe against everything seen.
        _lead = _LEADING_HEADING_RE.match(md_stripped)
        _lead_text = _norm_heading(_lead.group(1)) if _lead else None
        if _lead_text and not ctx.in_notes_section:
            # in_notes_section exempt: a back-of-book Notes section legitimately REUSES the
            # chapter titles as its per-chapter subheadings (f07b7fff: notes p326 opens
            # '# Introduction' — the dedupe ate it and the TOC lost the section).
            if _STRUCTURAL_HEADING_RE.match(_lead_text):
                _is_leak = _lead_text in ctx.recent_opening_headings
            else:
                _is_leak = _lead_text in ctx.seen_sections
            if _is_leak:
                md = re.sub(r'^\s*#{1,6}[ \t]+[^\n]*\n?', '', md, count=1)
                md_stripped = md.strip()
        elif md_stripped:
            # The same leak in PLAIN-text form: Mistral sometimes emits the running header as a
            # bare page-opening LINE, not a '#' heading ("2 The development of scientific
            # communication" landing mid-quote on 3f202e8f p27). A first line that verbatim
            # equals an already-seen heading (or a header-field section name) is page chrome.
            _plain = _norm_heading(md_stripped.split('\n', 1)[0])
            if (_plain and not _STRUCTURAL_HEADING_RE.match(_plain)
                    and (_plain in ctx.seen_sections
                         or _plain in header_counts
                         or re.sub(r'^\d+\s+', '', _plain) in header_counts)):
                md = re.sub(r'^\s*[^\n]*\n?', '', md, count=1)
                md_stripped = md.strip()
        if md_stripped:
            ctx.recent_opening_headings = (ctx.recent_opening_headings + [_lead_text])[-2:]

        # TOC-guided heading PROMOTION: a chapter whose big styled opening OCR'd as plain text
        # (f07b7fff chapters 7-9 — no heading anywhere in the body) gets it back when the line
        # opening this page matches a printed-Contents title. Once per title, page-opening only,
        # and never for a line whose heading form was already seen — a plain running-header
        # LEAK matching a TOC title has its real heading in seen_sections (and was stripped
        # above), so it can never be promoted into a duplicate.
        if toc_titles and i not in toc_pages and md_stripped and not md_stripped.startswith('#'):
            _first_line = md_stripped.split('\n', 1)[0].strip()
            if (len(_first_line) <= 80
                    and _norm_title(_first_line) in toc_titles
                    and _norm_heading(_first_line) not in ctx.seen_sections
                    and _norm_title(_first_line) not in ctx.promoted_toc_titles):
                ctx.promoted_toc_titles.add(_norm_title(_first_line))
                md = re.sub(r'^\s*' + re.escape(_first_line), f'# {_first_line}', md, count=1)
                md_stripped = md.strip()

        # Structural-divider PROMOTION: 'Introduction' / 'References' / 'Conflict of interest'
        # and friends that OCR left as bare lines (bold-not-bigger in most journal layouts).
        # Skipped on the Contents page, where these names are TOC entries, not dividers.
        if i not in toc_pages:
            md, _promoted_plain = _promote_plain_sections(md, _section_level, ctx.seen_sections)
            if _promoted_plain:
                promoted_plain_sections.extend(_promoted_plain)
                md_stripped = md.strip()

        # Extract section name from header
        section_name = None
        for line in header.split('\n'):
            name = extract_section_name(line)
            if name and name not in running_headers:
                section_name = name
                break

        # Only inject a heading from the header when ALL of:
        # 1. We got a real section name (not a running header / page number)
        # 2. This section hasn't been seen before
        # 3. The markdown body doesn't already start with a # heading — EXCEPT when the section
        #    name is STRUCTURAL (Notes/Bibliography/…) and differs from that opening heading:
        #    OCR loses those divider headings constantly, and the body heading is the section's
        #    first SUBSECTION, which the divider belongs above (f07b7fff: notes open directly
        #    with '# Introduction'; without this the book has no Notes heading at all).
        # 4. The body starts with uppercase (new section, not a paragraph continuation)
        # 5. Mistral didn't emit the same heading in ANY page body (else the body's own copy at
        #    the real section start wins, and the injected one would sit at a page top duplicating
        #    it — 3f202e8f grew both '# The development of scientific communication' (injected)
        #    and Mistral's '# 2 The development of scientific communication').
        _sec_norm = _norm_heading(section_name) if section_name else None
        _body_opens_heading = md_stripped.startswith('#')
        _structural_over_subsection = (_sec_norm and _body_opens_heading
                                       and _STRUCTURAL_HEADING_RE.match(_sec_norm)
                                       and _lead_text != _sec_norm)
        if (section_name
                and _sec_norm not in ctx.seen_sections
                and not _blocked_running_head(_sec_norm)
                and (not _body_opens_heading or _structural_over_subsection)
                and md_stripped
                and (md_stripped[0].isupper() or _structural_over_subsection)
                and _sec_norm not in body_heading_texts):
            ctx.seen_sections.add(_sec_norm)
            md = f"# {section_name}\n\n{md}"

        # TOC-guided structure NORMALISATION (printed-Contents books only, outside the notes
        # section, never on the Contents page or the front matter before it). Runs AFTER the
        # header-field injection so injected headings are normalised too (this book's
        # '# The Movement' / '# WRITING COPYRIGHT LICENSES' h1s exist ONLY via injection):
        #  • the FIRST body heading matching a NUMBERED chapter entry is rewritten to the full
        #    printed form at h1 ('Geeks and Recursive Publics' → '# 1. Geeks and Recursive
        #    Publics'); number-stripped matching is H1-ONLY, so a genuine SUBSECTION reusing a
        #    chapter's words ('## Coordinating Collaborations' inside chapter 3) never steals
        #    chapter 7's slot — an h2 matches only when it carries the number itself;
        #  • LATER matches of an already-used chapter are running-header leaks the exact-match
        #    dedupe missed (case variants: 'WRITING COPYRIGHT LICENSES') — stripped;
        #  • a PART divider the OCR dropped is re-injected above its first chapter;
        #  • an h1 matching NO Contents entry (ad captions, pull quotes read as headings)
        #    demotes to h2 — prefix-matching keeps 'CONCLUSION' under the printed
        #    'Conclusion: The Cultural Consequences…' at h1.
        if toc_numbered and not ctx.in_notes_section and toc_pages and i > max(toc_pages):
            md = _rejoin_toc_wrapped_headings(md, toc_numbered)
            _lines = md.split('\n')
            _changed = False
            for _li, _line in enumerate(_lines):
                _hm = re.match(r'^(#{1,6})\s+(.+?)\s*$', _line)
                if not _hm:
                    continue
                _text = _hm.group(2)
                _key = _toc_key(_text)
                _numbered_self = bool(re.match(r'^(?:\d+(?:\.\d+)*|[IVXLC]+|[A-Z])[.)]?\s+\S', _norm_title(_text)))
                _entry = toc_numbered.get(_key) if (_hm.group(1) == '#' or _numbered_self) else None
                if _entry:
                    _full, _level = _entry
                    _hashes = '#' * _level
                    if _key not in ctx.toc_chapters_used:
                        ctx.toc_chapters_used.add(_key)
                        _part = toc_part_before.get(_key)
                        if (_part and _norm_heading(_part) not in ctx.seen_sections
                                and _toc_key(_part) not in {_toc_key(x) for x in ctx.seen_sections}
                                and _norm_title(_part) not in ctx.promoted_toc_titles):
                            _lines[_li] = f'# {_part}\n\n{_hashes} {_full}'
                        else:
                            _lines[_li] = f'{_hashes} {_full}'
                    else:
                        _lines[_li] = None
                    _changed = True
                elif (_hm.group(1) == '#' and _key in toc_all_keys
                        and _STRUCTURAL_HEADING_RE.match(_key)):
                    # CASE-VARIANT structural duplicate: '# BIBLIOGRAPHY' right after
                    # '# Bibliography' is the divider page re-stating the injected heading in
                    # caps — a repeat the case-sensitive dedupe can't see. ONLY a case variant
                    # strips; an IDENTICAL-text repeat is genuine structure (93d34a74 has seven
                    # legitimate per-chapter '# References' sections) and stays.
                    _first = ctx.toc_structural_seen.get(_key)
                    if _first is None:
                        ctx.toc_structural_seen[_key] = _text
                    elif _first != _text:
                        _lines[_li] = None
                        _changed = True
                elif _hm.group(1) == '#':
                    _matches_toc = (_key in toc_all_keys
                                    or (len(_key) >= 8 and any(k.startswith(_key) for k in toc_all_keys)))
                    if not _matches_toc:
                        _lines[_li] = '## ' + _text
                        _changed = True
            if _changed:
                md = '\n'.join(l for l in _lines if l is not None)
                md_stripped = md.strip()

        # Track sections from EVERY heading in this page's body (page-opening AND mid-page —
        # a mid-page section heading must also arm the running-header dedupe above)
        for _h in _HEADING_LINE_RE.findall(md):
            ctx.seen_sections.add(_norm_heading(_h))
            _recent_headings.append(_norm_heading(_h))
        del _recent_headings[:-_RECENT_HEADINGS_WINDOW]

        # Convert numbered notes to footnote definitions on Notes pages
        if is_notes_page and classification != "wackSTEMbibliographyNotes":
            # OCR sometimes prepends a spurious ordered-list counter to an endnote's real printed
            # number ("40. 13. The concept…" — 40 is Mistral's running list index, 13 is the actual
            # note number). A footnote definition never legitimately opens with two "N. " markers, so
            # drop the leading counter and key the def on the real (second) number. Without this the
            # note is harvested but mis-keyed and can never link to its in-text marker (Cox notes
            # 13–22 landed at [^40]–[^49]). Runs before the single-number rule so it wins the line.
            md = re.sub(r'^\d{1,3}\. (\d{1,3})\. (.+)', r'[^\1]: \2', md, flags=re.MULTILINE)
            md = re.sub(r'^(\d{1,3})\. (.+)', r'[^\1]: \2', md, flags=re.MULTILINE)
            # Also handle N text format (no period) — common in document endnotes
            md = re.sub(r'^(\d{1,3}) ([A-Z\u2018\u201c\u201e\u00ab\u00bb\'"])', r'[^\1]: \2', md, flags=re.MULTILINE)
            # Also handle [N] text format — bracket-wrapped definitions
            md = re.sub(r'^\[(\d{1,3})\] (.+)', r'[^\1]: \2', md, flags=re.MULTILINE)

        # Page-bottom footnote DEFINITIONS the OCR split into `footer` (extract_footer=True).
        # Without this they are dropped entirely (assembly reads only `markdown`); append them to
        # the page body so per_page + post_combine normalise them like inline footnotes. Page order
        # keeps the [^N] ascending → one def section that matches the single ref section, instead of
        # relying on the pypdf fallback (which needs the original PDF and so never runs on replay).
        # Skipped for chapter_endnotes / wackSTEM: those apply a per-chapter/per-section number
        # OFFSET, so a stray page-bottom def would be re-keyed to the wrong note (a confident wrong
        # link). Their own assemblers + the pypdf pass own definition recovery.
        footer_defs = ''
        if classification not in ("chapter_endnotes", "wackSTEMbibliographyNotes"):
            footer_defs = _footer_footnote_defs(page.get("footer") or "")
            if footer_defs and assembler is not _DEFAULT_ASSEMBLER:
                md = f"{md}\n\n{footer_defs}" if md_stripped else footer_defs
                md_stripped = md.strip()

        # Markers the OCR never saw, because the PDF encodes its digits in the Private Use Area
        # (see derive_pua_digit_map). Runs in the SHARED SPINE, before the layout assembler, for
        # two reasons: the encoding is a property of the FILE and has nothing to do with where its
        # notes sit, and the document that exposed this classifies as 'unknown' — so a hook on any
        # one assembler would have missed it. Restoring the markers here means every downstream
        # stage (conversion to [^N], renumbering, linking, the audit) sees an ordinary document.
        pua_seams = (getattr(ctx, 'pua_marker_seams', None) or {}).get(i)
        if pua_seams:
            md, _n_pua = resurrect_pua_markers(md, pua_seams, f' (page {i})')
            if _n_pua:
                md_stripped = md.strip()

        _layer_text = (getattr(ctx, 'layer_page_texts', None) or {}).get(i)
        if _layer_text:
            _md_headed = restore_heading_evidence_from_layer(md, _layer_text)
            if _md_headed != md:
                md = _md_headed
                md_stripped = md.strip()

        # Per-classification per-page footnote handling (renumber / convert / offset + append).
        assembler.per_page(ctx, i, page, md, md_stripped)

        # Default path: footnote defs never sit inline in the body. per_page has already split this
        # page's inline definition paragraphs into ctx.deferred_defs_parts; the footer-recovered defs
        # (physically the very bottom of the page) follow them, so [^N] numbering stays ascending and
        # a page-spanning body sentence is never wedged apart by a definition (Barro 1974 fn 1 —
        # rejoin_page_breaks used to glue the next page's body onto the def, rendering it inside the
        # footnote popup).
        if footer_defs and assembler is _DEFAULT_ASSEMBLER:
            ctx.deferred_defs_parts.append(footer_defs)
            # A page-bottom note cut at the page turn continues at the TOP of the next page's
            # markdown — hand the open-tail state to the next page's split so the lowercase
            # continuation follows its def into the deferred block instead of stranding in body.
            last_para = re.split(r'\n\s*\n', footer_defs.strip())[-1]
            ctx.open_def_continuation = _ends_mid_sentence(last_para)

        # Collect BARE-number footer defs ("27 I am ignoring…") as candidates — injected in
        # post_combine only where an in-text marker [^N] is orphaned (Default path only).
        if assembler is _DEFAULT_ASSEMBLER and classification not in ("chapter_endnotes", "wackSTEMbibliographyNotes"):
            for num, txt in _footer_bare_num_defs(page.get("footer") or "").items():
                ctx.footer_bare_candidates.setdefault(num, txt)

    if fence_lines_stripped:
        print(f"  Stripped {fence_lines_stripped} stray code-fence line(s) on {fence_pages} page(s) "
              f"(odd fence count = OCR noise; an unpaired fence swallows the rest of the document)")
    if folio_head_pages:
        print(f"  Stripped the folio-bearing running head opening {folio_head_pages} page(s) "
              f"(folio offset {folio_offset:+d})")
    if margin_mark_pages:
        print(f"  Stripped proof registration marks (-1/0/+1) from {margin_mark_pages} page(s)")
    if caps_headings_joined:
        print(f"  Rejoined {caps_headings_joined} wrapped ALL-CAPS heading line(s)")
    if promoted_plain_sections:
        print(f"  Promoted {len(promoted_plain_sections)} plain-text section divider(s) to h{_section_level}: "
              + ', '.join(promoted_plain_sections[:6])
              + (' …' if len(promoted_plain_sections) > 6 else ''))
    if ctx.promoted_toc_titles:
        print(f"  TOC-promoted {len(ctx.promoted_toc_titles)} heading(s) from the printed Contents "
              f"(page {min(toc_pages)}): {', '.join(sorted(ctx.promoted_toc_titles)[:6])}"
              + (' …' if len(ctx.promoted_toc_titles) > 6 else ''))

    combined = "\n\n".join(ctx.md_parts)
    # Block quotations arrive as plain paragraphs (Mistral gives no structural signal) — mark the
    # colon-introduced, fully quote-wrapped ones as '>' blockquotes so they render as
    # <blockquote>, not <p>. On the joined body, before the deferred defs are appended.
    combined = _wrap_quote_blockquotes(combined)
    # GEOMETRIC blockquotes — the universal detector: per-line indentation read from the source
    # PDF (or replayed from the quote_geometry.json cache when the PDF is absent — the fixture
    # suite) and matched back to markdown paragraphs. Catches indentation-only quotes the
    # typographic heuristics can never see; absorbs typographically-wrapped members into one
    # blockquote.
    try:
        from ingestion.pdf.quote_geometry import (
            detect_indented_quote_blocks, wrap_geometry_blockquotes, _norm as _quote_norm)
        geo_blocks = geometry_blocks
        if geo_blocks is None and pdf_path:
            geo_blocks = detect_indented_quote_blocks(pdf_path)
        if geo_blocks:
            page_openers = set()
            for part in ctx.md_parts:
                first = next((x for x in re.split(r'\n\s*\n', part) if x.strip()), '')
                page_openers.add(_quote_norm(re.sub(r'(?m)^>\s?', '', first.strip()))[:40])
            combined, geo_wrapped = wrap_geometry_blockquotes(
                combined, geo_blocks, page_openers=page_openers)
            if geo_wrapped:
                print(f"  Geometry blockquotes: wrapped {geo_wrapped} paragraph(s) from "
                      f"{len(geo_blocks)} indented block(s) in the source PDF")
    except Exception as e:
        print(f"  Geometry blockquote pass skipped ({e.__class__.__name__})")
    # GEOMETRIC headings — the same universal-key idea applied to section structure: the PDF's own
    # type styles say which plain paragraphs are headings Mistral failed to mark, and carry the
    # printed section NUMBERS it dropped. Runs BEFORE _level_numbered_headings so a restored number
    # drives its heading's level.
    head_info = None
    try:
        from ingestion.pdf.heading_geometry import (
            detect_heading_lines, recover_geometric_headings,
            demote_unwitnessed_colon_headings)
        head_info = heading_lines
        if head_info is None and pdf_path:
            head_info = detect_heading_lines(str(pdf_path))
        if head_info:
            combined, _renum, _promoted, _relevel = recover_geometric_headings(combined, head_info)
            if _renum:
                print(f"  Geometry headings: restored {len(_renum)} printed section number(s) the "
                      f"OCR dropped: " + ', '.join(f'"{t}"' for t in _renum[:5])
                      + (' …' if len(_renum) > 5 else ''))
            if _promoted:
                print(f"  Geometry headings: promoted {len(_promoted)} paragraph(s) the PDF sets in "
                      f"a heading style: " + ', '.join(f'"{t[:60]}"' for t in _promoted[:5])
                      + (' …' if len(_promoted) > 5 else ''))
            if _relevel:
                print(f"  Geometry headings: re-levelled {len(_relevel)} heading(s) to match the level "
                      f"their type style carries elsewhere: "
                      + ', '.join(f'"{t[:44]}" h{was}→h{now}' for t, was, now in _relevel[:5])
                      + (' …' if len(_relevel) > 5 else ''))
            combined, _demoted = demote_unwitnessed_colon_headings(combined, head_info)
            if _demoted:
                print(f"  Geometry headings: {len(_demoted)} colon-ended heading(s) the PDF sets in "
                      f"body type returned to prose: "
                      + ', '.join(f'"{t[:50]}"' for t in _demoted[:5])
                      + (' …' if len(_demoted) > 5 else ''))
    except Exception as e:
        print(f"  Geometry heading pass skipped ({e.__class__.__name__})")
    combined, _n_toc_dem = _demote_toc_entry_headings(combined, toc_titles)
    if _n_toc_dem:
        print(f"  Returned {_n_toc_dem} Contents entr(y/ies) promoted to a heading back to text")
    combined, _n_tablenotes = _demote_table_notes_headings(combined)
    combined, _n_notes_lvl = _level_notes_section_subheadings(combined)
    combined, _n_tier = _tier_headings_by_case(combined)
    if _n_tier:
        print(f"  Case tiers: {_n_tier} mixed-case heading(s) moved one level under their "
              f"ALL-CAPS section heading (the OCR had flattened the two tiers)")
    # A boxed side-section dropped mid-sentence by the print layout → rejoin the sentence and
    # move the box after it.
    combined = _relocate_sentence_interrupting_boxes(combined)
    combined, _fig_moved = _rejoin_figure_interrupted_sentences(combined)
    if _fig_moved:
        print(f"  Rejoined {_fig_moved} sentence(s) a captioned figure had been floated into")
    # Append every deferred def (inline splits + footer recoveries, page order) as ONE contiguous
    # block at the end, BEFORE post_combine so its ref/def normalisation still runs over them.
    if ctx.deferred_defs_parts:
        combined = combined + "\n\n" + "\n\n".join(ctx.deferred_defs_parts)
    combined = assembler.post_combine(ctx, combined)

    # A bolded sentence that introduces the list beneath it is a lead-in, not a section.
    combined = _demote_list_leadin_headings(combined)
    combined, _series_demoted = _demote_minority_series_headings(combined)
    if _series_demoted:
        print(f"  {_series_demoted} heading(s) returned to prose: members of a labelled series "
              f"the document sets as paragraphs")

    # Heading LEVELS follow the section NUMBERS. Runs even when a printed Contents drove levels
    # per page above: the TOC pass derives its level from the number too (`1 + count('.')`), so
    # the two agree on the RULE and never fight — but it can only reach headings the Contents
    # actually lists, and a printed Contents normally stops at two levels. That left every
    # deeper heading at whatever Mistral guessed (ca74000e: forty '2.5.1'-style headings sharing
    # h2 with their own '2.5' parents).
    combined, _relevelled = _level_numbered_headings(combined)
    if _relevelled:
        print(f"  Re-levelled {len(_relevelled)} numbered heading(s) to match their section "
              f"numbers: " + ', '.join(f'"{t}" h{was}→h{now}' for t, was, now in _relevelled[:5])
              + (' …' if len(_relevelled) > 5 else ''))
    # …and the unnumbered sub-headings a different type style marks out go one level below them.
    if head_info:
        try:
            from ingestion.pdf.heading_geometry import nest_unnumbered_style_under_numbered
            combined, _nested = nest_unnumbered_style_under_numbered(combined, head_info)
            if _nested:
                print(f"  Geometry headings: nested {len(_nested)} unnumbered sub-heading(s) under "
                      f"the numbered sections: "
                      + ', '.join(f'"{t[:44]}" h{was}→h{now}' for t, was, now in _nested[:5])
                      + (' …' if len(_nested) > 5 else ''))
        except Exception as e:
            print(f"  Geometry heading nesting skipped ({e.__class__.__name__})")

    # --- Fix mangled URLs from OCR ---
    if pdf_path:
        combined = fix_mangled_urls(combined, pdf_path)

    # --- pypdf fallback: recover missing footnote definitions ---
    # Skip for chapter_endnotes — renumbered offsets don't match pypdf's original numbers,
    # UNLESS we have explicit mojibake warnings (in which case we target only the affected pages).
    has_warnings = bool(footnote_warnings)
    skip_recovery = classification in ("wackSTEMbibliographyNotes", "chapter_endnotes") and not has_warnings
    pypdf_rejected_mojibake = []  # list of {page, fn_num, ratio}
    if pdf_path and not skip_recovery:
        # Collect definition numbers already in the assembled text
        ocr_def_nums = set(int(n) for n in re.findall(r'^\[\^(\d+)\]\s*:', combined, re.MULTILINE))
        # Collect all inline ref numbers
        ref_nums = set(int(n) for n in re.findall(r'\[\^(\d+)\]', combined))
        # Find refs that have no definition
        missing = ref_nums - ocr_def_nums
        # A SURVIVING ref is what normally licenses recovery. When the OCR dropped the whole
        # superscript layer, there are no refs to license anything — the notes are invisible in
        # the markdown yet fully present in the PDF's own text layer, and the only evidence left
        # is the page-bottom def RUN itself (7fa30289: 9 notes, 1 surviving marker, so `missing`
        # was empty and every note was silently dropped). Look for the run whenever the assembled
        # doc is footnote-poor; _pypdf_footnote_run below decides whether what pypdf found is a
        # real continuous run or noise, and the marker rescue then hunts each note's seam.
        # Preparation below (mojibake filter + page_bottom number translation)
        # feeds TWO passes: recovering defs the OCR lost, and repairing the text
        # of defs it kept but garbled. The repair applies to a document with
        # nothing missing at all, so the preparation cannot sit behind the
        # missing-def gate — only the recovery itself does.
        # …or the layer's own page-foot run holds notes this document does not (see
        # `_run_missing` below): with every surviving marker defined and three notes kept,
        # nothing else would ever look.
        _layer_has_more = False
        if not (missing or len(ocr_def_nums) < 3 or ctx.pypdf_page_defs) \
                and classification != 'page_bottom' \
                and not any(response_dict.get("_footnote_renumber_page_offsets") or []):
            try:
                _probe = extract_pypdf_footnote_defs(pdf_path, running_headers)
                _top = _pypdf_footnote_run(_probe)
                _layer_has_more = bool({n for page_defs in _probe.values()
                                        for n, _t in page_defs if 1 <= n <= _top} - ocr_def_nums)
            except Exception:
                _layer_has_more = False
        if missing or len(ocr_def_nums) < 3 or ctx.pypdf_page_defs or _layer_has_more:
            max_ref = max(ref_nums) if ref_nums else 0
            if ctx.pypdf_page_defs is not None:
                pypdf_defs = ctx.pypdf_page_defs     # extracted once before the page loop
            else:
                try:
                    pypdf_defs = extract_pypdf_footnote_defs(pdf_path, running_headers)
                except Exception as e:
                    print(f"  pypdf fallback skipped (cannot read PDF: {e.__class__.__name__})")
                    pypdf_defs = {}
            # Build per-page offsets map so pypdf-extracted numbers (always
            # originals) line up with the shifted IDs we wrote into `combined`.
            renumber_offsets = response_dict.get("_footnote_renumber_page_offsets") or []
            page_offsets_map = {i: off for i, off in enumerate(renumber_offsets) if off}

            # Reject pypdf defs whose text is mojibake (broken font CMap) —
            # injecting them just spreads garbage. Record them as warnings so
            # the user knows the source PDF needs a different OCR pass.
            MOJIBAKE_THRESHOLD = 0.85
            clean_pypdf_defs = {}
            for page_idx, page_defs in pypdf_defs.items():
                clean = []
                for fn_num, fn_text in page_defs:
                    ratio = compute_printable_ratio(fn_text)
                    if ratio < MOJIBAKE_THRESHOLD:
                        pypdf_rejected_mojibake.append({
                            "page": page_idx,
                            "fn_num": fn_num + page_offsets_map.get(page_idx, 0),
                            "printable_ratio": round(ratio, 3),
                        })
                    else:
                        clean.append((fn_num, fn_text))
                if clean:
                    clean_pypdf_defs[page_idx] = clean

            # page_bottom docs are renumbered PER PAGE (local print numbers → global sequential),
            # so pypdf's print-space numbers mean nothing globally — matching them raw is how a
            # TOC line ("01 Executive Summary 05", pypdf page 3) became the definition of marker
            # [^1] (deloitte2025independent). Translate each pypdf def through that page's
            # recorded local→global map instead: page-anchored, so only a def sitting on a page
            # that actually carries the marker's number can pair with it; pages with no markers
            # (covers, TOCs) have no map and can never contribute.
            if classification == 'page_bottom':
                translated = {}
                _gap_notes = getattr(ctx, 'kept_gap_numbers', None) or set()
                _gap_by_page = getattr(ctx, 'kept_gap_by_page', None) or {}
                for page_idx, page_defs in clean_pypdf_defs.items():
                    page_map = ctx.page_local_to_global.get(page_idx) or {}
                    kept = []
                    for n, t in page_defs:
                        if n in page_map:
                            kept.append((page_map[n], t))
                        elif (page_idx, n) in _gap_by_page:
                            # A slot kept under an offset (a later article): this page prints it.
                            kept.append((_gap_by_page[(page_idx, n)], t))
                        elif n in _gap_notes:
                            # A note the numbering kept a place for: its marker was lost, but
                            # the note is the document's and comes back under its own number.
                            kept.append((n, t))
                        elif kept and isinstance(t, SplitBornNote):
                            # Cut out of the note before it and unplaceable here: back it goes,
                            # number and all, exactly as the layer printed the line.
                            kept[-1] = (kept[-1][0], '{} {} {}'.format(kept[-1][1], n, t))
                    if kept:
                        translated[page_idx] = kept
                clean_pypdf_defs = translated
                page_offsets_map = {}

            # A note block the OCR numbered by COUNTING drifts from the print at the first
            # unnumbered note in it. Settled before anything pairs by number: the text repair
            # below and the missing-def recovery would both be comparing the wrong notes.
            if classification != 'page_bottom' and not page_offsets_map:
                combined, _realigned = realign_def_numbers_to_layer(combined, clean_pypdf_defs)
                if _realigned:
                    print(f"  pypdf fallback: {len(_realigned)} definition(s) given back the number "
                          f"the PDF prints them under: "
                          + ', '.join(f'[^{a}]→[^{b}]' for a, b in _realigned[:8]))
                    ocr_def_nums = set(int(n) for n in re.findall(
                        r'^\[\^(\d+)\]\s*:', combined, re.MULTILINE))
                    missing = ref_nums - ocr_def_nums

            # Repair the text of defs the OCR DID produce but garbled. Runs
            # before recovery so that recovery's ocr_def_nums bookkeeping is
            # untouched: this pass rewrites definition text in place and never
            # adds or removes a definition.
            combined, text_repairs = repair_def_text_from_pypdf(
                combined, clean_pypdf_defs, page_offsets=page_offsets_map,
                confirmed_numbers=ctx.text_layer_confirmed,
            )
            if text_repairs:
                print(f"  pypdf fallback: repaired OCR-garbled text in {len(text_repairs)} "
                      f"footnote definition(s) from the PDF's own text layer")
                for repair in text_repairs[:5]:
                    print(f"    [^{repair['number']}] {repair['before'][:70]}")
                    print(f"      -> {repair['after'][:70]}")

            # A note the numbering kept a place for has no marker to call it "missing", and
            # is missing all the same (aeb7e69e note 4, a4dd5e34 note 1: gap kept, note never
            # brought back, because every surviving marker already had its definition).
            _gap_missing = (getattr(ctx, 'kept_gap_numbers', None) or set()) - ocr_def_nums
            # …and where nothing was renumbered, a note of the layer's own page-foot run that
            # the document simply does not hold: the OCR dropped it, marker and all, and with
            # every surviving marker defined nothing asked for it (a4dd5e34 notes 1 and 8,
            # 75a0911f, fc8938af — paragraphs of the article gone without a trace).
            _run_missing = set()
            if classification != 'page_bottom' and not page_offsets_map:
                _run_top = _pypdf_footnote_run(clean_pypdf_defs)
                _run_missing = {n for page_defs in clean_pypdf_defs.values()
                                for n, _t in page_defs if 1 <= n <= _run_top} - ocr_def_nums
            if not (missing or _gap_missing or _run_missing or len(ocr_def_nums) < 3):
                # Nothing lost — the repair above was the only work to do here.
                clean_pypdf_defs = {}

            # The recovery ceiling is normally the highest SURVIVING ref — but that ceiling is
            # exactly what a dropped superscript layer destroys, and a too-low ceiling silently
            # discards the notes past it (7fa30289: ceiling 3, notes 4-9 binned). A page-bottom
            # def RUN that pypdf found in the PDF's own text layer is independent evidence of
            # the document's footnote universe, so it raises the ceiling to its own top.
            run_top = _pypdf_footnote_run(clean_pypdf_defs, page_offsets_map)
            if run_top > max_ref:
                print(f"  pypdf fallback: page-bottom note run 1..{run_top} found in the PDF text "
                      f"layer — raising the recovery ceiling from {max_ref} (the OCR kept "
                      f"{len(ref_nums)} of the markers)")
                max_ref = run_top

            recovered = recover_missing_defs(
                ocr_def_nums, clean_pypdf_defs, max_ref,
                page_offsets=page_offsets_map,
            )
            if recovered:
                recovered = _drop_section_heading_defs(recovered, combined)
            if recovered:
                recovered = _strip_declared_page_chrome(recovered, response_dict)
                recovered_lines = [f'[^{num}]: {text}' for num, text in recovered]
                combined = combined.rstrip() + "\n\n" + "\n\n".join(recovered_lines)
                print(f"  pypdf fallback: recovered {len(recovered)} missing footnote definitions")
                combined = _order_trailing_def_block(combined)
                # The same note may also be sitting there under its SUBSTITUTED marker ('ᵃ "Unter
                # kooperativer…"'), split out of the body as an unnumbered def paragraph. pypdf's
                # copy carries the real number, so it wins and the unnumbered twin goes.
                combined = _drop_substituted_marker_duplicates(combined, recovered)
                combined = _absorb_numbered_body_twins(combined, recovered)
            # page_bottom included when its renumbering changed nothing: a journal that numbers
            # its notes straight through keeps every printed number, so the layer's numbers
            # still mean what the document's do (bcdbde15 — the same article as 03e9f2f7,
            # classified differently and so never corrected).
            # Not a perfect identity: a page whose marker the OCR misread maps that misreading
            # (1506c514: printed 7 read as 1, so the page maps 1→7) — correcting it is this
            # pass's job. What it needs is that the PRINT never restarts (each printed number on
            # one page of the layer) and that nearly every page kept its printed numbers.
            _entries = [(k, v) for m in ctx.page_local_to_global.values() for k, v in m.items()]
            _printed_pages = {}
            for _pg, _defs in (getattr(ctx, 'pypdf_page_defs', None) or {}).items():
                for _n, _t in _defs:
                    _printed_pages.setdefault(_n, set()).add(_pg)
            _identity = bool(_entries) and (
                sum(k == v for k, v in _entries) >= 0.8 * len(_entries)
                and not any(len(pgs) > 1 for pgs in _printed_pages.values()))
            if (classification != 'page_bottom' or _identity) and not page_offsets_map:
                combined, _mk_fixed, _mk_removed, _mk_planted = \
                    reconcile_markers_with_lone_line_seams(
                        combined, getattr(ctx, 'layer_page_texts', None) or {})
                if _mk_fixed or _mk_removed or _mk_planted:
                    print(f"  pypdf fallback: marker numbers checked against the PDF's own "
                          f"superscripts — {len(_mk_fixed)} corrected ("
                          + ', '.join(f'[^{a}]→[^{b}]' for a, b in _mk_fixed[:8])
                          + f"), {len(_mk_removed)} phantom marker(s) removed, "
                          f"{len(_mk_planted)} dropped marker(s) restored")
            if pypdf_rejected_mojibake:
                # These are "candidate" defs pypdf pattern-matched (^N + Uppercase)
                # on the source PDF — but the text payload was unreadable glyphs.
                # On excerpt/selection PDFs this is usually a false match on
                # non-def content (cover art, decoration, page metadata), not
                # actual broken footnote defs. So report it conservatively.
                print(f"  pypdf fallback: skipped {len(pypdf_rejected_mojibake)} unreadable candidate def(s) "
                      f"— either source omits def pages, or those pages use non-Unicode font encodings.")
                if footnote_warnings is None:
                    footnote_warnings = []
                for entry in pypdf_rejected_mojibake:
                    footnote_warnings.append({
                        "page": entry["page"],
                        "fn_numbers": [entry["fn_num"]],
                        "printable_ratio": entry["printable_ratio"],
                        "recovered": [],
                        "unrecovered": [entry["fn_num"]],
                        "reason": "unreadable_pypdf_candidate",
                    })

    combined, _relabelled = _drop_defs_repeating_another_number(combined)
    if _relabelled:
        print(f"  {len(_relabelled)} definition(s) dropped as a mislabelled copy of another "
              f"note: " + ', '.join(f'[^{a}] is [^{b}]' for a, b in _relabelled[:8]))

    # After the layer has filled in what it can, so the gap is judged against the fullest
    # sequence available.
    if classification != 'page_bottom':
        combined, _adopted = _adopt_gap_filling_note_lines(combined)
        if _adopted:
            print(f"  {len(_adopted)} numbered body line(s) adopted as the notes missing from the "
                  f"sequence: " + ', '.join(f'[^{n}]' for n in _adopted[:8]))

    # --- Demote Vancouver-citation refs (bracket citations mis-promoted to footnote markers)
    # BEFORE the marker rescue: demotion returns bracket-regime tokens to citations, and the
    # rescue then re-injects genuine footnote markers at their text-layer-witnessed seams —
    # run the other way round, demotion would eat the rescue's freshly inserted markers
    # (6c4e7d58's TRIPLE number space: affiliations 1-5, discursive footnotes 6-8, bracket
    # citations 1-53). ---
    combined = _demote_markers_in_bibliography_entries(combined)
    combined = _demote_defless_citation_refs(combined)

    # --- Rescue refless footer footnotes (marker dropped by OCR, def stranded in the footer,
    # marker witnessed in the PDF text layer) ---
    if pdf_path:
        combined, _n_footer_rescued = _rescue_refless_footer_footnotes(
            combined, response_dict, pdf_path,
            page_local_to_global=ctx.page_local_to_global)

    # --- Markers whose digit the OCR misread, where the PDF's own text names the note meant ---
    # Only onto a note no marker points to (link_checks.misread_marker_corrections); the
    # glued-superscript twin of reconcile_markers_with_lone_line_seams above.
    if pdf_path:
        try:
            from ingestion.pdf.link_checks import misread_marker_corrections
            _pages = getattr(ctx, 'layer_page_texts', None) or extract_pypdf_page_texts(pdf_path)
            _ldefs = getattr(ctx, 'pypdf_page_defs', None)
            if _ldefs is None:
                _ldefs = extract_pypdf_footnote_defs(pdf_path)
            _fixes = misread_marker_corrections(combined, _pages, _ldefs)
            for _st, _en, _was, _now in sorted(_fixes, reverse=True):
                combined = combined[:_st] + f'[^{_now}]' + combined[_en:]
            if _fixes:
                print(f"  {len(_fixes)} misread marker(s) given the number the PDF prints: "
                      + ', '.join(f'[^{w}]→[^{n}]' for _s, _e, w, n in _fixes[:8]))
        except Exception as exc:
            print(f"  misread-marker correction skipped: {exc}")

    # --- Demote author-line markers whose defs the OCR never captured ---
    # a280cf5b: "Roger Few[^1], Daniel Morchain[^2], … and Ramkumar Bendapudi[^5]" with the
    # affiliation block absent from the ENTIRE OCR response — nothing to link, and the literal
    # [^N] junk survives into the reader. Runs AFTER pypdf recovery so recovered defs keep
    # their markers. Narrow shape: a name-list line near the top, every marker defless.
    # …and the author-line numbers that key an affiliation block, on every layout (the
    # page-by-page converters already do this; the whole-document one never saw it —
    # c7dd55a0: "Gallant¹ & Boone²" over two e-mail lines, each opening a footnote).
    combined = demote_affiliation_markers(combined)
    combined = _demote_defless_author_markers(combined)

    # --- Convert <url> autolinks to clickable links ---
    # Angle-bracket URLs like <https://example.com> get stripped by HTML parsers.
    # Use <a> tags directly since footnote content is stored as HTML.
    # A URL holds no whitespace. With "[^>]+" an autolink the OCR left UNCLOSED ("<http://www.
    # isj.org.uk/…issue=114." at the end of one note) ran on to the next ">" in the document, so
    # the two notes after it were swallowed into its href and printed twice (eb250225).
    combined = autolink_angle_urls(combined)

    # --- Reorder image-before-caption → caption-before-image ---
    # OCR places images before their figure/table captions.  Swap so the
    # caption (e.g. "FIGURE 4 …") sits above its image for readability.
    combined = re.sub(
        r'^(!\[[^\]]*\]\([^)]+\))\n+((?:FIGURE|TABLE|CHART|GRAPH)\s.+)',
        r'\2\n\1',
        combined,
        flags=re.MULTILINE | re.IGNORECASE,
    )

    # --- Add ## Footnotes heading before definitions ---
    # Find the first footnote definition and insert heading before it
    fn_heading_match = re.search(r'^(\[\^\d+\]\s*:)', combined, re.MULTILINE)
    # …unless the definitions already open under the book's own Notes heading, with nothing but
    # headings between: "# Notes / ## CHAPTER 1. Introduction / [^1]: …" grew a "## Footnotes"
    # wedged between the chapter subheading and its notes (the-wealth-of-networks).
    if fn_heading_match:
        _before = combined[:fn_heading_match.start()]
        _notes_h = None
        for _m in re.finditer(r'(?im)^#{1,6}[ \t]+(?:foot|end)?notes[ \t]*$', _before):
            _notes_h = _m
        if _notes_h is not None:
            _between = _before[_notes_h.end():]
            if all(not l.strip() or l.lstrip().startswith('#') for l in _between.split('\n')):
                fn_heading_match = None
    if fn_heading_match:
        pos = fn_heading_match.start()
        combined = combined[:pos].rstrip() + "\n\n## Footnotes\n\n" + combined[pos:]

    combined, _n_num = _level_untitled_numeral_runs(combined)
    if _n_num:
        print(f"  Levelled {_n_num} untitled section numeral(s) (I, II, III …) to their siblings' level")

    # LAST heading pass: every heading-level decision above is final, so close the gaps they
    # left (the numbered-section leveller and the geometry passes can each open one).
    combined, _n_empty = _drop_empty_heading_markers(combined)
    if _n_empty:
        print(f"  Dropped {_n_empty} empty heading marker(s) (a bare '##' the OCR emitted with no title)")
    combined, _n_gap = _close_heading_level_gaps(combined)
    if _n_gap:
        print(f"  Closed {_n_gap} skipped heading level(s) (h1→h3 and the like) — same tree, no gaps")

    # Whose words are these? Asked of the FINAL definitions, against the PDF's untranslated
    # text layer — after every repair and recovery above, so what it reports is the residual.
    # Stashed on footnote_meta the way ocr_degeneration is; write_classification_assessment
    # turns it into a trace record.
    if footnote_meta is not None and ctx.pypdf_page_defs:
        content_fidelity = assess_def_content_fidelity(combined, ctx.pypdf_page_defs)
        if content_fidelity:
            footnote_meta['def_content_fidelity'] = content_fidelity

    return combined


def save_images(response_dict, media_dir):
    """Extract and save base64-encoded images from the OCR response."""
    media_dir.mkdir(parents=True, exist_ok=True)
    count = 0
    for page in response_dict["pages"]:
        for img in page.get("images", []):
            img_id = img.get("id", "")
            img_b64 = img.get("image_base64", "")
            if not img_b64 or not img_id:
                continue
            # Strip data URI prefix if present
            if img_b64.startswith("data:"):
                img_b64 = img_b64.split(",", 1)[1]
            img_path = media_dir / img_id
            img_path.write_bytes(base64.b64decode(img_b64))
            count += 1
    return count
