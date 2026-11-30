"""The 'fusion' footnote layout: a single back-of-book Notes section split by chapter (definitions
clustered at the END like document_endnotes, but numbering restarts per chapter like chapter_endnotes).

This file PROVES the pipeline handles it — rather than assuming. FIXED: the classifier picks
chapter_endnotes, and the chapter-offset assembler now applies ONE offset to a pure single-chapter
notes page (only splitting per-def on a genuine two-chapter transition — a real internal gap + a high
old-chapter-tail cluster). So a back-of-book Notes section split by chapter gets globally-unique
definition numbers (chapter 2's note 1 → 25, etc.).

Was a PRE-EXISTING bug in mistral_ocr.assemble_markdown's chapter-offset machinery: the notes-section
offsets were indexed into body-derived offsets (from ref-reset detection), which OCR noise can make
under-count chapters — once the index ran past them, later chapters got NO fresh offset and collided.
The fix (ChapterEndnotesAssembler.setup) anchors each new notes-chapter's offset to the highest global
number emitted so far (`running_max`), making global uniqueness PROVABLE and immune to segmentation
noise. The registry decomposition had preserved the old bug byte-for-byte.

CAVEAT — the real book corpus/production_power_and_world_order_social_forces_i (Cox, 515pp) improved
24 → 10 collisions. The OCR is NOT the problem: assess_harvest_fidelity shows we harvest 505/512 of the
def-lines OCR captured (≈99%) across 12 clean chapter restarts. The residual 10 are page_summary
DETECTION noise (false def-lines — numbered lists inside note bodies — and a couple of restarts the
`def_min < max*0.3` heuristic misses), a separate upstream layer from the offset logic this test pins.
The harvest-fidelity record classifies Cox as `assembly_collisions` (our bug, flagged), correctly.
"""

import re
from collections import Counter

import pytest

import mistral_ocr as M


def _page(md, header=""):
    return {"markdown": md, "header": header}


def _fusion_doc():
    """Body: ch1 refs 1..24 (increasing), ch2 RESTARTS 1..24. Back-of-book Notes: ch1 defs 1..24 on its
    own page, ch2 defs RESTART 1..24 on the next — chapter boundary aligned to a page boundary."""
    def refs(lo, hi):
        return "Body text " + " ".join(f"point[^{i}]" for i in range(lo, hi + 1)) + " end."
    def defs(lo, hi, lbl):
        return "\n".join(f"{i}. {lbl} note {i} text." for i in range(lo, hi + 1))
    return {"pages": [
        _page(refs(1, 10), "The Book"),
        _page(refs(11, 24), "The Book"),
        _page(refs(1, 10), "The Book"),       # ch2 reset (ref_max 10 < 24*0.5)
        _page(refs(11, 24), "The Book"),
        _page(defs(1, 24, "ch1"), "Notes"),   # back-of-book notes, ch1
        _page(defs(1, 24, "ch2"), "Notes"),   # ch2 — restarts
    ]}


def _assembled(rd):
    meta = M.classify_footnotes(rd)
    md = M.assemble_markdown(rd, classification=meta['classification'], footnote_meta=meta,
                             pdf_path=None, segment_boundaries=[], footnote_warnings=[])
    return meta, md


def test_fusion_is_classified_chapter_endnotes():
    """The classifier DOES recognise the fusion shape (this part works)."""
    meta, _ = _assembled(_fusion_doc())
    assert meta['classification'] == 'chapter_endnotes'


def test_fusion_definition_numbers_should_be_globally_unique():
    """Per-chapter offsets make every definition number unique (chapter 2's note 1 becomes 25, etc.),
    so no marker resolves to the wrong note. This now PASSES (was the collision bug)."""
    _, md = _assembled(_fusion_doc())
    def_nums = [int(n) for n in re.findall(r'^\[\^(\d+)\]\s*:', md, re.MULTILINE)]
    dupes = sorted(n for n, c in Counter(def_nums).items() if c > 1)
    assert not dupes, f"definition numbers collided across chapters: {dupes}"


# ── Notes-walk boundaries (book_1795960789201, Clark's *Academic Charisma*, closed access) ──────────

def _offsets_from(page_summary, n_pages):
    import types
    from ingestion.pdf.assembly import ChapterEndnotesAssembler
    ctx = types.SimpleNamespace(footnote_meta={'page_summary': page_summary}, pages=[{}] * n_pages,
                                def_heavy_pages=set(), notes_transition_pages={},
                                chapter_fn_offsets=None)
    ChapterEndnotesAssembler().setup(ctx)
    return ctx.chapter_fn_offsets, ctx.notes_transition_pages


def _two_chapter_summary():
    """Body: ch1 prints 1..44 but the page scan only SAW up to 42 (its last two markers unread);
    ch2 restarts at 1. Notes: ch1 1..44 on pages 20-21, then a transition page (ch1 tail 41-44 +
    ch2 1-10), then ch2 11-30."""
    return [
        {'index': 2, 'refs': list(range(1, 22)), 'defs': []},
        {'index': 3, 'refs': list(range(22, 43)), 'defs': []},
        {'index': 5, 'refs': list(range(1, 16)), 'defs': []},
        {'index': 6, 'refs': list(range(16, 31)), 'defs': []},
        {'index': 20, 'refs': [], 'defs': list(range(1, 21))},
        {'index': 21, 'refs': [], 'defs': list(range(21, 41))},
        {'index': 22, 'refs': [], 'defs': [41, 42, 43, 44] + list(range(1, 11))},
        {'index': 23, 'refs': [], 'defs': list(range(11, 31))},
    ]


def test_body_and_notes_share_each_chapters_offset():
    offs, _ = _offsets_from(_two_chapter_summary(), 40)
    # chapter 2's body takes the offset its notes do — widened to the notes' 44, not the body's 42
    assert offs[5] == 44 and offs[23] == 44


def test_a_stray_numbered_line_after_the_notes_does_not_unpair_the_chapters():
    """Clark's Acknowledgments print "4 April 2005" 66 pages after the notes. Read as a def page and a
    reset, it made 13 notes sections for 12 body chapters, pairing failed, and every marker after
    chapter 1 opened a note 2..12 places away (the reported "society.44" opened the previous
    chapter's last note instead of Gockel)."""
    summary = _two_chapter_summary() + [{'index': 38, 'refs': [], 'defs': [4]}]
    offs, _ = _offsets_from(summary, 40)
    assert offs[5] == offs[23] == 44


def test_a_genuinely_split_notes_run_keeps_both_halves():
    """Only a run that is a sliver of the notes is ignored: a notes section interrupted by plates
    keeps its second half, whose chapter still needs its section."""
    summary = _two_chapter_summary()
    summary[-1] = {'index': 30, 'refs': [], 'defs': list(range(11, 31))}   # ch2 notes after a gap
    offs, _ = _offsets_from(summary, 40)
    assert offs[30] == 44


def test_a_short_chapter_tail_that_continues_the_previous_page_is_a_transition():
    """Clark p.554: chapter 10's notes 28-31 above "CHAPTER ELEVEN" 1-21. The gap (7) is under 30% of
    27, but 28 carries straight on from the previous page's 27 — the tail keeps chapter 10's offset."""
    summary = [
        {'index': 2, 'refs': list(range(1, 28)), 'defs': []},
        {'index': 3, 'refs': [1, 2, 3], 'defs': []},
        {'index': 4, 'refs': list(range(4, 22)), 'defs': []},
        {'index': 10, 'refs': [], 'defs': list(range(1, 28))},
        {'index': 11, 'refs': [], 'defs': [28, 29, 30, 31] + list(range(1, 22))},
    ]
    _, transitions = _offsets_from(summary, 20)
    assert transitions.get(11) == (28, 0, 31)


# ── Chapter marker gap-fill from the text layer ───────────────────────────────────────────────────

def _gapfill(combined, page_texts, page_offsets=(0, 0, 10, 10), chapter_offsets=(0, 10),
             body_pages=range(0, 4)):
    from ingestion.pdf.assembly import fill_chapter_marker_gaps_from_layer
    return fill_chapter_marker_gaps_from_layer(combined, page_texts, list(page_offsets),
                                               list(chapter_offsets), body_pages)


_NOTES = "\n\n# Notes\n\n" + "\n\n".join(f"[^{n}]: Note {n}." for n in range(1, 21))


def test_a_dropped_marker_between_two_survivors_is_replanted():
    """Clark p.41: the OCR kept ⁵ and ⁹; the layer prints "…the lecture catalogue.6 The next…"."""
    body = ("Embodied.[^5] Then the lecture catalogue. The next thing came. "
            "Power acquired. Above all, chairs.[^9] End.")
    layer = {0: "the lecture catalogue.6 The next thing came. Power acquired.7 Above all"}
    out, n = _gapfill(body + _NOTES, layer)
    assert n == 2
    assert "lecture catalogue.[^6] The next" in out and "acquired.[^7] Above" in out


def test_nothing_is_planted_outside_a_gap_or_across_chapters():
    # 6 is missing but no surviving marker follows it in chapter 1 → no gap to fill
    body = "Embodied.[^5] Then the lecture catalogue. The next thing came."
    out, n = _gapfill(body + _NOTES, {0: "the lecture catalogue.6 The next"})
    assert n == 0
    # chapter 1's [^9] and chapter 2's [^12] (local 2) do not bound a gap for 10 or 11
    body = "Chairs.[^9] Then the lecture catalogue. The next thing.[^12]"
    out, n = _gapfill(body + _NOTES, {2: "the lecture catalogue.1 The next"})
    assert n == 0


def test_an_ambiguous_seam_is_skipped():
    body = ("Embodied.[^5] The catalogue. The rest. And the catalogue. The end. "
            "Chairs.[^7] Done.")
    out, n = _gapfill(body + _NOTES, {0: "the catalogue.6 The rest"})
    assert n == 0 and out == body + _NOTES


def test_a_number_already_linked_or_without_a_note_is_not_planted():
    body = "Embodied.[^5] The catalogue. The rest.[^6] More. Chairs.[^9]"
    out, n = _gapfill(body + _NOTES, {0: "The catalogue.6 The rest"})
    assert n == 0
    notes_without_7 = _NOTES.replace("[^7]: Note 7.", "")
    body = "Embodied.[^6] The catalogue. The rest. Chairs.[^9]"
    out, n = _gapfill(body + notes_without_7, {0: "The catalogue.7 The rest"})
    assert n == 0


def test_the_chapter_offset_is_applied_to_the_layers_local_number():
    """Chapter 2 starts at offset 10: the layer's printed 3 is global 13."""
    body = "Opening.[^12] The archive. Thus it went. Closing.[^14]"
    out, n = _gapfill(body + _NOTES, {2: "The archive.3 Thus it went"})
    assert n == 1 and "archive.[^13] Thus" in out
