"""Phase ① — decide the PDF footnote LAYOUT. The first-match PDF_CLASSIFIERS cascade (none → wackSTEM → page_bottom → chapter_endnotes → document_endnotes → unknown) + classify_footnotes, which reads the per-page signals (co-location, reset-frequency, def-clustering, ref-spread) and picks a layout."""
import sys
import os
import json
import re
import argparse
import base64
from pathlib import Path
from statistics import median
from mistralai.client import Mistral
from pypdf import PdfReader, PdfWriter

from ingestion.pdf.pdf_shared import *  # noqa: F401,F403

_PDF_CLASSES = ('none', 'page_bottom', 'chapter_endnotes',
                'document_endnotes', 'wackSTEMbibliographyNotes', 'unknown')


_PDF_RATIONALE = {
    'none': 'no in-text footnote references found on any page',
    'page_bottom': 'refs and their definitions co-locate on the same pages (footnotes at page bottom)',
    'chapter_endnotes': 'definitions gathered in per-chapter Notes sections, separate from their refs',
    'document_endnotes': 'definitions clustered on a few trailing pages, refs scattered through the body',
    'wackSTEMbibliographyNotes': 'low ref-numbers recur across many pages (numbered bibliography-style citations)',
    'unknown': 'signals matched no specific classifier — fell through to unknown',
}


class NoneClassifier(PdfClassifier):
    name = 'none'
    plain = ('No in-text footnote/citation markers at all — nothing to link. If the book DID have '
             'footnotes, suspect they were lost in OCR (markers never survived) rather than here.')
    would_need = 'zero pages with in-text footnote references'

    def matches(self, sig):
        return sig['pages_with_refs'] == 0

    def confidence(self, sig):
        return 1.0

    def rejected_because(self, sig):
        refs = sig['pages_with_refs']
        return f'{refs} page(s) carry in-text references' if refs else 'no in-text references'

    def margin(self, sig):
        return f"{sig['pages_with_refs']} pages with refs — unambiguous"


class WackStemClassifier(PdfClassifier):
    name = 'wackSTEMbibliographyNotes'
    plain = ('STEM-style numbered citations: inline [1], [2] pointing to a reference list at the back. '
             'The same low numbers recur across many pages and their definitions live far away, never '
             'on the same page. Classic failure: mistaken for page-bottom footnotes when co-location is '
             'borderline.')
    would_need = 'the same low ref-numbers reappearing across many pages (bibliography citations)'

    def matches(self, sig):
        # Resets are page-to-page ref-number DESCENTS. For bibliography citations they are not a
        # counter-signal — re-citing [1] late in the paper IS the signature ("the same low numbers
        # recur"), and every re-citation of a low number reads as a reset. What separates that from
        # chapter-endnote restarts is max_ref_number: restarting numbering never climbs high (a
        # chapter with >50 notes is the rare exception), global bibliography numbering does. The
        # Sci-Hub coverage paper (129 refs, 9 "resets" from re-citation) was misclassified
        # chapter_endnotes by an unconditional reset_count<=3 here.
        # A high citation_group_ratio (dense "[1,2,3]" Vancouver multi-cites) is a second way to
        # excuse the reset guard: chapter-endnote restarts don't cite in bracket GROUPS, so it flips
        # a genuinely-wackSTEM short paper (709c9348: ratio 0.33, reset 6, max-ref only 33) that the
        # max-ref>50 escape alone would miss, without touching a footnoted book with a stray group
        # (433d423b: ratio 0.03 stays chapter_endnotes). The spread gate stays HARD: recurrence
        # (the same numbers re-cited across pages) IS the wackSTEM signature — a paper whose
        # numbers run strictly in order once each (42be715c) is sequential ENDNOTES, not a
        # citation bibliography, however dense its bracket groups look.
        dense = sig['max_ref_number'] > 50 or sig.get('citation_group_ratio', 0.0) >= 0.15
        # reset_frequency is resets / pages-with-refs — on a SHORT paper the denominator makes
        # it noisy (79c3d8e4: 2 resets over 7 ref-pages = 0.29, over the gate, though 2 descents
        # is just a re-citation pair). A small ABSOLUTE reset count excuses the ratio the same
        # way density does; chapter-restart books reset once per chapter and clear 2 quickly.
        # Recurrence comes in two shapes: one number on 3+ pages (a long paper), or a scattered
        # minority of numbers re-cited after the sequence moved on (a short one — see
        # back_citation_count in classify_footnotes). Either is a citation re-used, which a
        # footnote never is.
        recurs = (sig['ref_number_max_page_spread'] >= 3
                  or (sig.get('back_citation_count', 0) >= 3
                      and sig.get('back_citation_ratio', 1.0) <= 0.3))
        return (recurs
                and sig['co_location_ratio'] < 0.2
                and sig['notes_page_count'] == 0
                and (sig['reset_count'] <= 3 or dense)
                and (sig['reset_frequency'] < 0.2 or dense or sig['reset_count'] <= 2))

    def confidence(self, sig):
        c = 0.0
        if sig['ref_number_max_page_spread'] >= 5:
            c += 0.3
        if sig['numbers_on_multiple_pages'] > 10:
            c += 0.3
        if sig['co_location_ratio'] < 0.1:
            c += 0.2
        if sig['notes_page_count'] == 0:
            c += 0.2
        return c

    def rejected_because(self, sig):
        # Name the guard(s) that ACTUALLY failed — the old message always recited spread +
        # co-location, so a reset-guard rejection read as self-contradictory in assessment.json.
        fails = []
        if sig['ref_number_max_page_spread'] < 3 and not (
                sig.get('back_citation_count', 0) >= 3 and sig.get('back_citation_ratio', 1.0) <= 0.3):
            fails.append(f"ref page-spread {sig['ref_number_max_page_spread']} (need >=3) and "
                         f"{sig.get('back_citation_count', 0)} back-citation(s) "
                         f"(need >=3 at ratio <=0.3)")
        if sig['co_location_ratio'] >= 0.2:
            fails.append(f"co-location {sig['co_location_ratio']:.2f} (need <0.2)")
        if sig['notes_page_count'] > 0:
            fails.append(f"{sig['notes_page_count']} Notes-header page(s) (need 0)")
        resets = sig.get('reset_count', 0)
        rf = sig.get('reset_frequency', 0.0)
        if sig['max_ref_number'] <= 50 and (resets > 3 or rf >= 0.2):
            fails.append(f"resets {resets} / freq {rf:.2f} with "
                         f"max-ref only {sig['max_ref_number']} (chapter-restart shape, not re-citation)")
        return ' and '.join(fails) if fails else 'gate passed'

    def margin(self, sig):
        return (f"ref-spread {sig['ref_number_max_page_spread']} (>=3 gate), "
                f"co-location {sig['co_location_ratio']:.2f} (<0.2 gate), "
                f"resets {sig['reset_count']} vs max-ref {sig['max_ref_number']} (>50 excuses resets)")


class PageBottomClassifier(PdfClassifier):
    # Two gates (continuous + restart) — contiguous in the old tree, so OR-folding is identical.
    name = 'page_bottom'
    plain = ('Classic footnotes at the bottom of each page — the marker and its note sit on the SAME '
             'page (high co-location). Classic failure: numbering that restarts each page must be '
             'renumbered globally or definitions collide.')
    would_need = 'refs and their definitions sharing the same pages (high co-location)'

    def matches(self, sig):
        co = sig['co_location_ratio']; rf = sig['reset_frequency']
        pd = sig['pages_with_defs']
        # both/defs: of the pages that HAVE a definition, how many also carry a ref. High → the
        # surviving defs sit WITH their markers (page-bottom), even if overall co-location looks low.
        def_coloc = (sig['pages_with_both'] / pd) if pd else 0.0
        return ((co > 0.4 and sig['pages_with_both'] >= 3 and rf < 0.1 and sig['max_ref_number'] > 10)
                or (co > 0.5 and rf > 0.4)
                # Page-bottom whose OVERALL co-location is dragged down by messy OCR dropping defs on
                # many ref pages: the defs that survived are co-located (def_coloc high), numbering
                # restarts, and there is NO clustered notes section (else it'd be chapter/doc endnotes).
                # Bedjaoui "Towards a NIEO": co 0.29 but 31/33 def-pages carry refs, rf 0.98, notes 0.
                or (pd >= 5 and def_coloc > 0.7 and rf > 0.4 and sig['notes_page_count'] == 0)
                # The MID-reset dead zone: mostly-continuous numbering whose occasional per-chapter
                # restarts put rf between the continuous gate (<0.1) and the restart gates (>0.4).
                # High co-location + high def-co-location + no Notes section is still unambiguously
                # page-bottom (3f202e8f: co 0.47, def_coloc 0.71, rf 0.20 fell through to unknown).
                # Cannot steal from chapter/document endnotes — both need co < 0.3.
                or (co > 0.4 and sig['pages_with_both'] >= 3 and def_coloc > 0.7
                    and sig['notes_page_count'] == 0))

    def confidence(self, sig):
        co = sig['co_location_ratio']; rf = sig['reset_frequency']
        c = 0.0
        if co > 0.8:
            c += 0.3
        elif co > 0.4:
            c += 0.15
        if rf > 0.7:
            c += 0.3
        elif rf < 0.1 and sig['max_ref_number'] > 10:
            c += 0.25
        if sig['notes_page_count'] == 0:
            c += 0.2
        if sig['trailing_page_number_consistency'] > 0.5:
            c += 0.2
        return c

    def rejected_because(self, sig):
        pd = sig.get('pages_with_defs', 0)
        def_coloc = (sig.get('pages_with_both', 0) / pd) if pd else 0.0
        return (f"co-location {sig['co_location_ratio']:.2f} / def-co-location {def_coloc:.2f} / "
                f"reset-freq {sig['reset_frequency']:.2f} fit no page_bottom rule "
                f"(continuous: co>0.4 & resets<0.1 & maxref>10; restart: co>0.5 & resets>0.4; "
                f"messy-OCR: def-coloc>0.7 & resets>0.4 & notes 0; "
                f"mid-reset: co>0.4 & def-coloc>0.7 & notes 0)")

    def margin(self, sig):
        return (f"co-location {sig['co_location_ratio']:.2f} (gate 0.4/0.5), "
                f"reset-freq {sig['reset_frequency']:.2f}, max-ref {sig['max_ref_number']}")


class ChapterEndnotesClassifier(PdfClassifier):
    # Three gates (notes-header / resets / well-separated) — contiguous in the old tree.
    name = 'chapter_endnotes'
    plain = ('Notes collected at the end of each CHAPTER (often under a "Notes" heading); the numbering '
             'restarts every chapter, so a per-chapter offset is applied for global uniqueness. Classic '
             'failure: a back-of-book Notes section split by chapter can still collide numbers across '
             'chapters if the offset is mis-applied (the fusion case — see test_pdf_fusion.py).')
    would_need = 'a "Notes" page header, OR per-chapter resets with separated definition pages (co-location < 0.3)'

    def matches(self, sig):
        co = sig['co_location_ratio']
        return ((sig['notes_page_count'] > 0 and co < 0.3)
                or (co < 0.3 and sig['pages_with_defs'] > 0 and sig['reset_frequency'] > 0.3)
                or (co < 0.15 and sig['pages_with_defs'] > 5 and sig['reset_count'] >= 3))

    def confidence(self, sig):
        c = 0.0
        if sig['notes_page_count'] > 0:
            c += 0.3
        if sig['co_location_ratio'] < 0.1:
            c += 0.3
        if sig['reset_count'] > 0:
            c += 0.2
        if sig['def_clustering_ratio'] < 0.2:
            c += 0.2
        return c

    def rejected_because(self, sig):
        return (f"no Notes-header page and co-location {sig['co_location_ratio']:.2f}/"
                f"reset-freq {sig['reset_frequency']:.2f} miss the endnote rules")

    def margin(self, sig):
        return (f"co-location {sig['co_location_ratio']:.2f} (<0.3 gate), "
                f"notes-pages {sig['notes_page_count']}, reset-freq {sig['reset_frequency']:.2f}")


class DocumentEndnotesClassifier(PdfClassifier):
    name = 'document_endnotes'
    plain = ('All the notes clustered on a few pages at the very END of the book, while the markers are '
             'scattered through the body (near-zero co-location). Classic failure: hard to tell from a '
             'per-chapter end-list when there are no chapter headers to split on.')
    would_need = 'definitions clustered on very few trailing pages with near-zero co-location'

    def matches(self, sig):
        if sig['co_location_ratio'] < 0.15 and sig['def_clustering_ratio'] < 0.1:
            return True
        # SHORT-DOC branch: def_clustering is defs-pages / total-pages, so one endnotes page in a
        # 6-page article reads 0.17 and misses the <0.1 gate on arithmetic alone. Small ABSOLUTE
        # def-page count (1–2), zero co-location, and several ref-bearing pages is the same
        # trailing-endnotes shape (42be715c / 0fb751c1: markers strictly in order, list at the end).
        if (sig['co_location_ratio'] < 0.15
                and sig['pages_with_both'] == 0
                and sig['pages_with_defs'] in (1, 2)
                and sig['pages_with_refs'] >= 2):
            return True
        # TRAILING-BLOCK branch: a LONG endnotes section (f1aafdde: 7 def pages on a 31-page
        # report, refs 1..57 strictly ascending then defs 1..57 at the back) blows both the
        # def-clustering arithmetic AND the 1-2-page count — but every def page sitting AFTER
        # the last in-text ref page IS the document-endnotes shape, however long the section.
        # Interleaved layouts (page-bottom, chapter endnotes) score low on the ratio.
        return (sig['co_location_ratio'] < 0.15
                and sig['pages_with_both'] == 0
                and sig['pages_with_defs'] >= 3
                and sig['pages_with_refs'] >= 3
                and sig.get('trailing_def_page_ratio', 0.0) >= 0.9)

    def confidence(self, sig):
        c = 0.0
        if sig['co_location_ratio'] < 0.05:
            c += 0.3
        if sig['def_clustering_ratio'] < 0.05:
            c += 0.3
        if sig['notes_page_count'] == 0:
            c += 0.2
        if sig['reset_count'] == 0:
            c += 0.2
        return c

    def rejected_because(self, sig):
        return (f"co-location {sig['co_location_ratio']:.2f} (need <0.15) and "
                f"def-clustering {sig['def_clustering_ratio']:.2f} (need <0.1; or 1-2 def pages "
                f"with zero co-location on a short doc — here {sig.get('pages_with_defs', 0)} def "
                f"page(s), {sig.get('pages_with_both', 0)} shared)")

    def margin(self, sig):
        return (f"co-location {sig['co_location_ratio']:.2f} (<0.15 gate), "
                f"def-clustering {sig['def_clustering_ratio']:.2f} (<0.1 gate)")


class UnknownClassifier(PdfClassifier):
    # Fall-through default — consulted only after every specific classifier misses.
    name = 'unknown'
    plain = ('Fall-through: the signals matched no specific footnote layout, so assembly does generic '
             'cleanup only. Low confidence — a prime review candidate; the real layout is probably a '
             'near-miss of one of the others (check the margins).')
    would_need = 'signals that fail every specific classifier'

    def matches(self, sig):
        return True

    def confidence(self, sig):
        return 0.0

    def rejected_because(self, sig):
        return 'a specific classifier matched'

    def margin(self, sig):
        return (f"FALL-THROUGH: no classifier matched (co {sig['co_location_ratio']:.2f}, "
                f"reset-freq {sig['reset_frequency']:.2f}, notes-pages {sig['notes_page_count']}, "
                f"def-clustering {sig['def_clustering_ratio']:.2f}). LOW confidence — prime review candidate.")


PDF_CLASSIFIERS = [
    NoneClassifier(),
    WackStemClassifier(),
    PageBottomClassifier(),
    ChapterEndnotesClassifier(),
    DocumentEndnotesClassifier(),
]


_UNKNOWN_CLASSIFIER = UnknownClassifier()


# By-name lookup for the fork-story (covers all _PDF_CLASSES incl. the fall-through unknown).
_PDF_CLASSIFIERS_BY_NAME = {c.name: c for c in PDF_CLASSIFIERS}
_PDF_CLASSIFIERS_BY_NAME[_UNKNOWN_CLASSIFIER.name] = _UNKNOWN_CLASSIFIER


def _pdf_classification_story(chosen, sig):
    """Build the falsifiable fork-story for the PDF footnote-layout decision: why each OTHER layout
    was rejected, what evidence would flip it, and a near-miss margin. Now sourced from the per-class
    PdfClassifier units (each owns its rejected_because / would_need / margin). Iterates _PDF_CLASSES
    so the `considered` order is unchanged. Mirrors strategy.py:_strategy_considered. Pure read of
    the already-computed (rounded) signals."""
    considered = [{'option': k,
                   'rejected_because': _PDF_CLASSIFIERS_BY_NAME[k].rejected_because(sig),
                   'would_need': _PDF_CLASSIFIERS_BY_NAME[k].would_need}
                  for k in _PDF_CLASSES if k != chosen]
    return _PDF_RATIONALE[chosen], considered, _PDF_CLASSIFIERS_BY_NAME[chosen].margin(sig)


def classify_footnotes(response_dict):
    """Classify footnote style from raw OCR JSON before assembly.

    Returns a dict with classification, confidence, signals, page_summary, and the
    fork-story fields (rationale, considered, margin) consumed by assessment.json.
    """
    pages = response_dict["pages"]
    total_pages = len(pages)

    # --- Step 1: Per-page signal collection ---
    page_data = []  # list of {refs, defs, trailing_number}
    # A verso running head that prints its folio first ("18 Introduction", "60 The Networked
    # Information Economy") has exactly the shape of an "N Text" note definition. Read as one, it
    # put a fake def numbered with the PAGE NUMBER on every other page of the-wealth-of-networks,
    # which sized every chapter of the chapter_endnotes offsets (60, 152, 290 …) and left 204 of
    # 205 notes unlinked. The line carrying this page's own folio is page chrome — the same rule
    # assembly applies (pdf_shared.strip_running_head_folio_line), so both phases agree.
    folio_offset = running_head_folio_offset(pages)
    for page_idx, page in enumerate(pages):
        md_raw = page.get("markdown", "")
        md_raw, _ = strip_running_head_folio_line(md_raw, page_idx, folio_offset)
        header = page.get("header") or ""
        # The ONE per-page ref/def detector (pdf_shared.collect_page_refs_and_defs), shared
        # with renumber_chunk_footnotes: caret-rendering normalization plus the pinpoint /
        # TOC-entry / date-line guards. This function and the chunk renumberer carrying
        # DRIFTING copies of this scan is how deloitte2025independent got a false +13
        # renumber AND an unknown classification from the same junk signals.
        refs, defs = collect_page_refs_and_defs(md_raw)
        md = convert_bare_caret_footnotes(convert_footnotes(md_raw))

        # Trailing standalone number (page number candidate)
        trailing_num = None
        last_line = md.rstrip().rsplit('\n', 1)[-1].strip()
        if re.match(r'^\d{1,4}$', last_line):
            trailing_num = int(last_line)

        # Notes header detection
        has_notes_header = bool(
            re.search(r'\bNotes\b', header) or re.search(r'\bNOTES\b', header)
        )

        page_data.append({
            "refs": refs,
            "defs": defs,
            "trailing_number": trailing_num,
            "has_notes_header": has_notes_header,
        })

    # --- Step 2: Aggregate signals ---
    pages_with_refs = sum(1 for p in page_data if p["refs"])
    pages_with_defs = sum(1 for p in page_data if p["defs"])
    pages_with_both = sum(
        1 for p in page_data if p["refs"] & p["defs"]
    )

    co_location_ratio = (
        pages_with_both / pages_with_refs if pages_with_refs > 0 else 0.0
    )
    def_clustering_ratio = pages_with_defs / total_pages if total_pages > 0 else 0.0

    # Reset detection: when the lowest ref number on a page <= previous page's lowest ref
    reset_count = 0
    prev_min_ref = None
    for p in page_data:
        if p["refs"]:
            cur_min = min(p["refs"])
            if prev_min_ref is not None and cur_min <= prev_min_ref:
                reset_count += 1
            prev_min_ref = cur_min

    reset_frequency = reset_count / pages_with_refs if pages_with_refs > 0 else 0.0

    # Notes pages
    notes_page_indices = [i for i, p in enumerate(page_data) if p["has_notes_header"]]
    notes_page_count = len(notes_page_indices)

    # Positional endnote signal: what fraction of def-bearing pages sit AFTER the last
    # ref-bearing page? A back-of-book endnotes section scores 1.0 however many pages it
    # spans; page-bottom and chapter-endnote layouts interleave defs with refs and score low.
    last_ref_idx = max((i for i, p in enumerate(page_data) if p["refs"]), default=-1)
    def_page_idxs = [i for i, p in enumerate(page_data) if p["defs"]]
    trailing_def_page_ratio = (
        sum(1 for i in def_page_idxs if i > last_ref_idx) / len(def_page_idxs)
        if def_page_idxs else 0.0
    )

    # Page number detection via trailing numbers
    trailing_offsets = []
    for i, p in enumerate(page_data):
        if p["trailing_number"] is not None:
            trailing_offsets.append(p["trailing_number"] - i)

    if trailing_offsets:
        trailing_page_number_offset = median(trailing_offsets)
        matching = sum(
            1 for off in trailing_offsets if off == trailing_page_number_offset
        )
        trailing_page_number_consistency = matching / len(trailing_offsets)
    else:
        trailing_page_number_offset = None
        trailing_page_number_consistency = 0.0

    # Bibliography signal: how many pages does each ref number appear on?
    ref_page_spread = {}  # ref_number -> set of page indices
    for i, p in enumerate(page_data):
        for r in p["refs"]:
            ref_page_spread.setdefault(r, set()).add(i)

    ref_number_max_page_spread = (
        max(len(pgs) for pgs in ref_page_spread.values()) if ref_page_spread else 0
    )
    numbers_on_multiple_pages = sum(
        1 for pgs in ref_page_spread.values() if len(pgs) >= 2
    )

    all_refs = set()
    for p in page_data:
        all_refs |= p["refs"]
    max_ref_number = max(all_refs) if all_refs else 0

    # Vancouver signature: multi-number bracket groups "[1,2,3]" / "[1–3]" are how STEM papers
    # cite ("as shown [3,7,8]"). Chapter/page footnotes are one-marker-per-call and essentially
    # never carry them in quantity, so the RATIO of grouped to total bracket citations separates a
    # numbered-bibliography paper (709c9348: 9 groups / 27 singles ≈ 0.33) from a footnoted book
    # that has a stray "[5, 12]" (433d423b: 2 / 62 ≈ 0.03). Whole-doc, single-bracket refs only
    # (skip [^N] footnote markers and []( ) links).
    group_hits = single_hits = 0
    for p in pages:
        md = p.get("markdown", "")
        group_hits += len(re.findall(r'\[\d{1,3}(?:\s*[,–-]\s*\d{1,3})+\]', md))
        for m in re.finditer(r'(?<![\d.\]!])\[(\d{1,3})\](?!\()', md):
            single_hits += 1
    citation_group_ratio = (
        group_hits / (group_hits + single_hits) if (group_hits + single_hits) else 0.0
    )

    # Back-citation signature: a number cited AGAIN on a later page after the numbering has
    # already moved past it, while the sequence then RESUMES above its old high-water mark
    # (jenny2012social: [14] and [22,23] on p9 after [49]; [11] among [50]–[53]; the [9] in
    # "[9,40–42]"). A footnote/endnote is called exactly once, so a scattered handful of these is
    # the numbered-bibliography tell on a SHORT paper whose re-citations never reach the 3-page
    # spread a long one shows. Bracket groups/ranges are expanded here (collect_page_refs_and_defs
    # sees singles only) — "[22,23]" re-cited is the same evidence as "[22] [23]". The "resumes"
    # condition and the minority ratio keep chapter-endnote RESTARTS out: a restart re-uses a
    # contiguous run of low numbers (most of the next chapter) and need not climb past the old max.
    cited_by_page = []
    for i, p in enumerate(pages):
        nums = set(page_data[i]["refs"])
        for g in re.finditer(r'(?<![\d.\]!])\[(\d{1,3}(?:\s*(?:,|--|[–-])\s*\d{1,3})+)\](?!\()',
                             p.get("markdown", "")):
            for part in re.split(r'\s*,\s*', g.group(1)):
                rng = re.split(r'\s*(?:--|[–-])\s*', part)
                if len(rng) == 2 and rng[0].isdigit() and rng[1].isdigit():
                    a, b = int(rng[0]), int(rng[1])
                    if a < b and b - a <= 20:
                        nums.update(range(a, b + 1))
                elif part.strip().isdigit():
                    nums.add(int(part.strip()))
        cited_by_page.append(nums)
    later_max = [0] * (len(cited_by_page) + 1)
    for i in range(len(cited_by_page) - 1, -1, -1):
        later_max[i] = max(later_max[i + 1], max(cited_by_page[i], default=0))
    seen_nums, running_max, back_cited = set(), 0, set()
    for i, nums in enumerate(cited_by_page):
        if nums and later_max[i] > running_max:
            back_cited |= {n for n in nums if n in seen_nums and n < running_max}
        seen_nums |= nums
        running_max = max(running_max, max(nums, default=0))
    back_citation_count = len(back_cited)
    back_citation_ratio = back_citation_count / len(seen_nums) if seen_nums else 0.0

    signals = {
        "total_pages": total_pages,
        "pages_with_refs": pages_with_refs,
        "pages_with_defs": pages_with_defs,
        "pages_with_both": pages_with_both,
        "co_location_ratio": round(co_location_ratio, 4),
        "def_clustering_ratio": round(def_clustering_ratio, 4),
        "reset_count": reset_count,
        "reset_frequency": round(reset_frequency, 4),
        "notes_page_count": notes_page_count,
        "notes_page_indices": notes_page_indices,
        "trailing_page_number_offset": trailing_page_number_offset,
        "trailing_page_number_consistency": round(trailing_page_number_consistency, 4),
        "trailing_def_page_ratio": round(trailing_def_page_ratio, 4),
        "ref_number_max_page_spread": ref_number_max_page_spread,
        "numbers_on_multiple_pages": numbers_on_multiple_pages,
        "max_ref_number": max_ref_number,
        "citation_group_ratio": round(citation_group_ratio, 4),
        "back_citation_count": back_citation_count,
        "back_citation_ratio": round(back_citation_ratio, 4),
    }

    # --- Step 3+4: Classification + confidence via the PDF_CLASSIFIERS registry ---
    # The decision tree is now an ordered registry of self-describing classifier units (first match
    # wins; UnknownClassifier is the fall-through). matches()/confidence() read the UNROUNDED signals
    # (the original tree + confidence used these raw locals), so this is behaviour-identical.
    _raw = {
        "pages_with_refs": pages_with_refs,
        "pages_with_both": pages_with_both,
        "pages_with_defs": pages_with_defs,
        "co_location_ratio": co_location_ratio,
        "def_clustering_ratio": def_clustering_ratio,
        "reset_count": reset_count,
        "reset_frequency": reset_frequency,
        "notes_page_count": notes_page_count,
        "ref_number_max_page_spread": ref_number_max_page_spread,
        "numbers_on_multiple_pages": numbers_on_multiple_pages,
        "max_ref_number": max_ref_number,
        "trailing_page_number_consistency": trailing_page_number_consistency,
        "citation_group_ratio": citation_group_ratio,
        "trailing_def_page_ratio": trailing_def_page_ratio,
        "back_citation_count": back_citation_count,
        "back_citation_ratio": back_citation_ratio,
    }
    chosen_classifier = _UNKNOWN_CLASSIFIER
    for _clf in PDF_CLASSIFIERS:
        if _clf.matches(_raw):
            chosen_classifier = _clf
            break
    classification = chosen_classifier.name
    confidence = chosen_classifier.confidence(_raw)

    # --- Build page summary (only pages with refs or defs) ---
    page_summary = []
    for i, p in enumerate(page_data):
        if p["refs"] or p["defs"]:
            page_summary.append({
                "index": i,
                "refs": sorted(p["refs"]),
                "defs": sorted(p["defs"]),
                "trailing_number": p["trailing_number"],
            })

    rationale, considered, margin = _pdf_classification_story(classification, signals)

    return {
        "version": 1,
        "classification": classification,
        "confidence": round(confidence, 2),
        "signals": signals,
        "page_summary": page_summary,
        "rationale": rationale,
        "considered": considered,
        "margin": margin,
    }
