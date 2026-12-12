"""EPUB ingestion orchestrator — runs TRANSFORM_PIPELINE to turn an .epub into main-text.html.

EPUB Normalizer - Transform Pipeline Architecture
==================================================

THE PROBLEM:
EPUBs come from many sources (Calibre, Pandoc, InDesign, publishers, etc.) and each
produces wildly different HTML. There's no standard - just CSS that makes things
"look right" in readers. We need to extract semantic meaning from this chaos.

THE SOLUTION:
A pipeline of independent, composable transforms. Each transform:
1. DETECTS if a specific problem/pattern exists in this EPUB
2. TRANSFORMS the HTML to fix it (if detected)

This is NOT a "detect source → use module" system (like academic journal parsers)
because the same tool (e.g., Calibre) produces different output depending on input.
Instead, we detect FEATURES and apply relevant fixes compositionally.

ADDING NEW TRANSFORMS:
1. Create a new class inheriting from EpubTransform
2. Implement detect(soup) -> bool
3. Implement transform(soup, log_fn) -> None
4. Add it to TRANSFORM_PIPELINE in the order it should run
5. That's it - it won't affect other transforms

TRANSFORM ORDER MATTERS:
- Structural fixes (unwrapping fake containers) should run BEFORE content detection
- Content detection (footnotes, bibliography) runs on cleaned structure
- Final normalization (headings) runs last

CURRENT TRANSFORMS:
Phase 1 - Structural Fixes:
- CalibreBlockquoteUnwrapper: Fixes Calibre's <blockquote class="calibreN"> abuse
- CalibreSpanHeadingDetector: Converts <span class="calibre5/8"> font-sized spans to h1/h2
- EmptyElementRemover: Removes empty <div> and <p> spacers (Calibre uses for layout)
- AriaHiddenOrnamentRemover: Drops decorative aria-hidden scene-break ornaments (stray "—" nodes)
- SpanUnwrapper: Unwraps remaining <span class="calibreN"> styling wrappers
- CalibreClassStripper: Strips all calibreN classes from elements (clean output)
- DivToSemanticConverter: Converts divs with semantic class names to proper elements
- CSSClassHeadingDetector: Converts <p class="h/title/fmtitle"> to proper headings
- ImageProcessor: Copies images to public storage, fixes paths, converts divs to <figure>
- SectionUnwrapper: Unwraps section/div containers so each p/h is a separate node

Phase 2 - Footnote Detection:
- Epub3SemanticFootnoteDetector: Uses epub:type attributes (W3C standard)
- AriaRoleFootnoteDetector: Uses role="doc-footnote" etc.
- ClassPatternFootnoteDetector: Matches common CSS class patterns
- NotesClassFootnoteDetector: Publisher format with <p class="notes"><a id="...">
- BlindNotesFootnoteDetector: "Blind notes" — reversed back-link only, no in-text marker (PRH/InDesign)
- TableFootnoteDetector: Table-based footnotes (two-column layout)
- PandocFootnoteDetector: Handles <section class="footnotes"> structure
- EndnoteCharactersFootnoteDetector: Word/Calibre <span class="EndnoteCharacters">
- EnoteFootnoteDetector: Marxists.org enote class format
- HeuristicFootnoteDetector: Fallback based on ID patterns and superscripts

Phase 3 - Other Detection:
- BibliographyDetector: Finds reference/bibliography sections

Phase 4 - Final Normalization:
- HeadingNormalizer: Fixes heading hierarchy gaps (h1 -> h4 becomes h1 -> h2)
- DeadInternalLinkUnwrapper: Removes dead internal links, keeps external URLs

DEBUG OUTPUT:
Each transform logs when it fires and what it does. Check epub_normalizer_debug.txt
in the output directory to see which transforms ran.

Author: Built iteratively while importing problematic EPUBs
"""

import sys
import os
import re
import time
import random
import string
import json
from urllib.parse import unquote
from abc import ABC, abstractmethod
from ebooklib import epub, ITEM_DOCUMENT, ITEM_STYLE, ITEM_NAVIGATION
from bs4 import BeautifulSoup, NavigableString
import bleach

from digestion.footnoteLinking.footnote_link_rules import link_epub_footnotes
from ingestion.epub.styleProfiler import StyleProfiler, TocIndex, spine_id_prefix
from shared.mojibake import repair_mojibake, repair_literal_entities
from shared.site_furniture import is_nav_block, unlinked_contents_run

# marxists.org's page footer, as a paragraph of its own: "Last updated on: 28.12.2006".
# "Last updated on: 28.12.2006", "Last updated on 11 September 2020" — a date and nothing else.
# The placeholder marxists.org leaves in a page's Notes section when it set the note beside its
# paragraph instead (`<span class="footnote-as-sidebar">`): Lenin's One Step Forward, Two Steps Back.
_MOVED_NOTE_PLACEHOLDER_RE = re.compile(r'^\W*(?:\[\w{1,4}\]\s*)?note:\s*this footnote has been moved into the body of the document\W*$', re.I)
_NOTES_HEADING_TEXT_RE = re.compile(r'^\s*(?:end\s*)?notes?\s*$', re.I)
# Every marxists.org paragraph class the keep-notes lane may set as a <blockquote>. The lint
# (ConversionLint::QUOTE_SOURCE_CLASSES) must know each one, or the source's own quotation split
# mid-sentence reads as a false blockquote: `indentb` was taught to the converter alone and two
# real quotations were listed on prod (2026-12-12). Held identical by ConversionLintTest.
MARXISTS_QUOTE_CLASSES = ('quote', 'quoteb', 'quotec', 'quoted', 'indentb')

_LAST_UPDATED_RE = re.compile(r'^\s*last\s+updated(?:\s+on)?\s*:?\s*[\w.,\/ -]{0,24}\d{4}\s*\.?\s*$', re.I)

def _decompose_keeping_ids(el):
    """Remove furniture but keep every id it carried that something LINKS to: a page's first element
    is where a link to that page lands (`_link_to_page`), and it is often exactly the running head or
    nav line being removed. The id moves onto the next element (a bare anchor between blocks would be
    an empty node of its own); only when that one already has an id does an empty anchor stand in."""
    root = el
    while root.parent is not None:
        root = root.parent
    linked = {a['href'][1:] for a in root.find_all('a', href=True) if a['href'].startswith('#')}
    ids = [i for i in ([el['id']] if el.get('id') else []) + [d['id'] for d in el.find_all(id=True)]
           if i in linked]
    # Never onto a `<br/>` / `<hr/>`: a book node is never built from one, so the id went with it
    # (C.L.R. James, The Gathering Forces: every page's "Top of the page" pointed at the breadcrumb
    # `<p class="toplink"><a id="p001-top">MIA</a> > …</p>`, followed by a `<br/>`).
    # …nor onto an empty paragraph or a "* * *" divider (Draper's appendix pages open: breadcrumb,
    # `<p> </p>`, two running heads, `<p class="c"><strong>* * *</strong></p>`, then the appendix).
    nxt = el.find_next_sibling(True)
    while nxt is not None and (nxt.name in ('br', 'hr', 'wbr')
                               or (nxt.name == 'p' and not nxt.find(['img', 'table'])
                                   and not re.sub(r'[\s*·•⁂—–-]+', '', nxt.get_text()))):
        nxt = nxt.find_next_sibling(True)
    for i in ids:
        if nxt is not None and i.endswith('page-top'):
            # A page's LANDING anchor stays an empty anchor opening the block (`_link_to_page`): as the
            # block's own id, a link "A" to it read as a note marker and the block as note A
            # ("Appendixes A and B", Draper's Hidden History — the appendix page's divider became note A).
            nxt.insert(0, BeautifulSoup('', 'html.parser').new_tag('a', id=i))
        elif nxt is not None and not nxt.get('id'):
            nxt['id'] = i
        else:
            el.insert_before(BeautifulSoup('', 'html.parser').new_tag('a', id=i))
    el.decompose()


def _page_blocks(content):
    """A page's long blocks as comparison keys: words only, so whitespace and markup do not count."""
    body = BeautifulSoup(content, 'html.parser')
    out = []
    for el in body.find_all(['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'li', 'td']):
        if el.find(['p', 'blockquote', 'li', 'table']):
            continue
        key = ' '.join(re.findall(r'\w+', el.get_text(' ', strip=True).lower()))
        if len(key) >= 40:
            out.append(key)
    return out


def _reprints_earlier_pages(content, seen_blocks):
    """A page whose text an earlier page already printed: marxists.org ends the Results of the Direct
    Production Process with Marx's "Unplaced Footnotes" AND publishes them as a page of their own,
    and the stitcher took both. Records the page's blocks in `seen_blocks` when it is kept."""
    blocks = _page_blocks(content)
    if len(blocks) >= 5 and sum(1 for b in blocks if b in seen_blocks) * 10 >= len(blocks) * 8:
        return True
    seen_blocks.update(blocks)
    return False


# =============================================================================
# SECURITY: HTML Sanitization Config
# =============================================================================

ALLOWED_TAGS = [
    'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code',
    'a', 'em', 'strong', 'i', 'b', 'u', 'sub', 'sup', 'span', 'aside',
    'ul', 'ol', 'li', 'br', 'hr', 'img', 'table', 'caption', 'thead', 'tbody',
    'tr', 'th', 'td', 'figure', 'figcaption', 'cite', 'q', 'abbr', 'mark',
    'section', 'nav', 'article', 'header', 'footer', 'div'
]

ALLOWED_ATTRS = {
    'a': ['href', 'title', 'id', 'class', 'epub:type', 'role', 'fn-count-id'],
    'img': ['src', 'alt', 'title', 'width', 'height'],
    'td': ['colspan', 'rowspan'],
    'th': ['colspan', 'rowspan'],
    'aside': ['epub:type', 'role', 'id', 'class'],
    'section': ['epub:type', 'role', 'id', 'class'],
    'sup': ['id', 'class', 'epub:type', 'fn-count-id'],
    '*': ['id', 'class', 'epub:type', 'role', 'fn-count-id']
}

# Safe URL protocols for href and src attributes
ALLOWED_PROTOCOLS = ['http', 'https', 'mailto', '#']

# Dangerous URL patterns that should be stripped
DANGEROUS_URL_PATTERNS = re.compile(
    r'^(javascript|vbscript|data|file):', re.IGNORECASE
)


def sanitize_url(url):
    """
    Sanitize a URL to prevent XSS.
    Returns None if URL is dangerous, otherwise returns the URL.
    """
    if not url:
        return url

    url = url.strip()

    # Allow fragment-only links (#id)
    if url.startswith('#'):
        return url

    # Block dangerous protocols
    if DANGEROUS_URL_PATTERNS.match(url):
        return None

    return url


def sanitize_html(html_string):
    """Sanitize HTML to prevent XSS from malicious EPUB content."""
    # First pass: bleach sanitization
    cleaned = bleach.clean(
        html_string,
        tags=ALLOWED_TAGS,
        attributes=ALLOWED_ATTRS,
        strip=True
    )

    # Second pass: sanitize URLs in href and src attributes
    soup = BeautifulSoup(cleaned, 'html.parser')

    # Sanitize href attributes
    for elem in soup.find_all(href=True):
        safe_url = sanitize_url(elem['href'])
        if safe_url is None:
            del elem['href']
        else:
            elem['href'] = safe_url

    # Sanitize src attributes (especially important for img)
    for elem in soup.find_all(src=True):
        safe_url = sanitize_url(elem['src'])
        if safe_url is None:
            # For images, remove the element entirely if src is dangerous
            if elem.name == 'img':
                elem.decompose()
            else:
                del elem['src']
        else:
            elem['src'] = safe_url

    return str(soup)

# ===========================================================================
# PHASE MODULES (folders mirror the decision tree)
# The EpubTransform base lives in the epub_base.py leaf (zero internal imports,
# so the runpy-as-__main__ backend path cannot deadlock). The transform/detector
# classes live in phase-named siblings; both are re-exported here so
# TRANSFORM_PIPELINE, the EpubNormalizer orchestrator, and the visual-tree
# generators all see them under `epub_normalizer`.
# ===========================================================================
from ingestion.epub.epub_base import EpubTransform  # noqa: E402,F401
from ingestion.epub.structuralNormalisation import (  # noqa: E402,F401
    NavStripper,
    ProseSuperscriptUnwrapper,
    CalibreBlockquoteUnwrapper,
    EmptyElementRemover,
    AriaHiddenOrnamentRemover,
    SpanUnwrapper,
    ImageProcessor,
    SectionUnwrapper,
    CalibreClassStripper,
)
from ingestion.epub.headingMatching import (  # noqa: E402,F401
    CalibreSpanHeadingDetector,
    SectionNumberHeadingDetector,
    StyledSectionTitleHeadingDetector,
    DivToSemanticConverter,
    CSSClassHeadingDetector,
    StyleHeadingDetector,
    NavWholeFileTitlePromoter,
    NavLabelHeadingMerger,
    NavDepthHeadingLeveler,
)
from ingestion.epub.footnoteMatching import (  # noqa: E402,F401
    Epub3SemanticFootnoteDetector,
    AriaRoleFootnoteDetector,
    ClassPatternFootnoteDetector,
    PubPubInlineNoteFootnoteDetector,
    NotesClassFootnoteDetector,
    BlindNotesFootnoteDetector,
    TableFootnoteDetector,
    PandocFootnoteDetector,
    EndnoteCharactersFootnoteDetector,
    EnoteFootnoteDetector,
    AnchoredFootnoteScheme,                # the declarative id-anchored family (vibe loop can op:register one)
    AnchorHeadingFootnoteDetector,
    InlineAnchorNoteFootnoteDetector,
    StyledSuperscriptFootnoteDetector,
    HeuristicFootnoteDetector,
    FootnoteConverter,
    _TABLE_NOTE_LABEL_RE,                  # "is this text a note label" (1, a, iv, *)
)
from ingestion.epub.bibliographyDetection import (  # noqa: E402,F401
    BibliographyDetector,
)
from ingestion.epub.finalNormalisation import (  # noqa: E402,F401
    HeadingNormalizer,
    DeadInternalLinkUnwrapper,
    TypographicUrlRepairer,
)




# =============================================================================
# TRANSFORM PIPELINE CONFIGURATION
# =============================================================================

# Order matters! Structural fixes first, then detection, then normalization
TRANSFORM_PIPELINE = [
    # Phase 1: Structural fixes (fix container abuse, unwrap fake elements)
    NavStripper(),                     # Drop page-list/landmarks machine-nav (else page anchors → false footnotes)
    ProseSuperscriptUnwrapper(),       # A <sup> holding sentences is not a marker (MIA sets paragraphs raised)
    CalibreBlockquoteUnwrapper(),      # Unwrap <blockquote class="calibreN">
    CalibreSpanHeadingDetector(),      # Convert <span class="calibre5/8"> to headings
    SectionNumberHeadingDetector(),    # Bold section-numbered <blockquote>/<div> (1.1. Title) → headings
    StyledSectionTitleHeadingDetector(),  # Bold section titles (BIBLIOGRAPHY/INDEX/NOTES…) → h1 (unblocks bib extraction)
    EmptyElementRemover(),              # Remove empty <div> and <p> spacers
    AriaHiddenOrnamentRemover(),        # Drop decorative aria-hidden scene-break ornaments (stray "—")
    SpanUnwrapper(),                    # Unwrap remaining styling-only spans
    CalibreClassStripper(),             # Strip calibreN classes from all elements
    StyleHeadingDetector(),             # FALLBACK: recover headings from the CSS font hierarchy — MUST run
                                        # before DivToSemanticConverter (which converts <div>→<p> + resets the
                                        # classNN this reads); after CalibreClassStripper (touches only calibreN)
    DivToSemanticConverter(),           # Convert semantic class divs to proper elements
    CSSClassHeadingDetector(),          # Convert CSS-classed <p> to headings (publisher formats)
    ImageProcessor(),                   # Copy images to storage, fix paths, convert to <figure>
    StyledSuperscriptFootnoteDetector(),  # CSS-superscript markers + numbered self-anchored defs — MUST run
                                        # before SectionUnwrapper (which div.unwrap()s the id-bearing def blocks)
    NavWholeFileTitlePromoter(),        # A whole-file nav title printed as plain <p>s (NOTEBOOK I / October 1857) → heading
    NavLabelHeadingMerger(),            # One chapter title split over consecutive headings, joined when the nav label is their join
    NavDepthHeadingLeveler(),           # Levels from the toc.ncx nesting when <hN> contradicts it — MUST run
                                        # before SectionUnwrapper (nav targets are often the container ids it drops)
    SectionUnwrapper(),                 # Unwrap section/div containers for node chunking

    # Phase 2: Footnote detection (multiple strategies, results accumulate)
    Epub3SemanticFootnoteDetector(),
    AriaRoleFootnoteDetector(),
    PubPubInlineNoteFootnoteDetector(),  # PubPub: <span data-value> markers + unlinked end list (before ClassPattern)
    ClassPatternFootnoteDetector(),
    NotesClassFootnoteDetector(),       # Publisher format: <p class="notes"><a id="...">
    BlindNotesFootnoteDetector(),        # Blind notes: reversed "GO TO NOTE…" back-link, no in-text marker (PRH)
    TableFootnoteDetector(),            # Table-based footnotes (Pluto Press, etc.)
    PandocFootnoteDetector(),
    EndnoteCharactersFootnoteDetector(),  # Word/Calibre EndnoteCharacters format
    EnoteFootnoteDetector(),               # Marxists.org enote class format
    AnchorHeadingFootnoteDetector(),       # <hN id=X>Note N</hN> + content, linked by <a href=#X>
    InlineAnchorNoteFootnoteDetector(),    # empty <a id=X></a> + following note block, linked by <a href=#X><sup>
    HeuristicFootnoteDetector(),

    # Phase 3: Other content detection
    BibliographyDetector(),

    # Phase 4: Final normalization
    HeadingNormalizer(),
    DeadInternalLinkUnwrapper(),        # Remove dead internal links (runs AFTER footnote conversion)
    TypographicUrlRepairer(),           # Strip thin/zero-width spaces the typesetter put INSIDE URLs —
                                        # they make a link unfetchable, so the citation resolver falls
                                        # back to metadata and the reviewer judges on a TITLE
]


# =============================================================================
# MAIN NORMALIZER CLASS
# =============================================================================

def _report_detector_error(transform, exc, log):
    """A TRANSFORM_PIPELINE detector raised at runtime. Log it loudly to the debug file AND emit a
    `[detector-error]` line + a short traceback to stderr — the vibe loop captures that and feeds the exact
    exception back to the model so it can fix its detector (instead of seeing a blank all-zeros conversion).
    The caller skips this one detector and continues, so a single bad detector is never fatal."""
    import traceback
    name = getattr(transform, 'name', type(transform).__name__)
    head = f"[detector-error] {name} raised {type(exc).__name__}: {exc}"
    tail = ''.join(traceback.format_exception(type(exc), exc, exc.__traceback__)[-3:])
    try:
        log(f"\n⚠ {head}\n{tail}")
    except Exception:
        pass
    print(head, file=sys.stderr)
    print(tail, file=sys.stderr)


def _count_footnote_markers(soup):
    """Count candidate footnote MARKERS (noterefs) in the soup — anchors whose href targets a footnote-ish
    id, plus epub:type=noteref elements. Used by the structural-fidelity check: a big DROP across the
    Phase-1 structural transforms means a cleanup step DETACHED noterefs before detection could use them."""
    seen = set()
    for a in soup.find_all('a', href=True):
        href = a.get('href', '')
        if href.startswith('#') and re.search(r'(?:fn|ftn|foot|note|end|ref)', href, re.I):
            seen.add(id(a))
    for el in soup.find_all(attrs={'epub:type': True}):
        if 'noteref' in str(el.get('epub:type', '')).lower():
            seen.add(id(el))
    return len(seen)


def _document_profile(soup):
    """A STRUCTURAL FINGERPRINT of the RAW combined EPUB — the tags + classes the publisher actually used,
    captured BEFORE the transform pipeline strips/rewrites them. Cheap (one pass). Two uses: (1) a snapshot
    a human (or the diagnostic LLM) can read to see how THIS book fakes structure — e.g. headings as bold
    styled <p>, calibre_NN classes, a toc class; (2) the basis for the 'is this a scheme we handle?' read —
    a high `bold_short_blocks` with near-zero `semantic_headings` means the headings are faked and may be
    unrecognised. The falsifiable structure-vs-OUTPUT contradiction (e.g. reference-shaped paragraphs not
    extracted) is computed downstream in digestion (process_document StructuralCoverageAssessment), which is
    where the produced counts live."""
    from collections import Counter
    body = soup.body if soup.body else soup
    tags, classes = Counter(), Counter()
    bold_short = 0
    for el in body.find_all(True):
        tags[el.name] += 1
        for c in (el.get('class') or []):
            classes[f'{el.name}.{c}'] += 1
        if el.name in ('p', 'blockquote', 'div'):
            if (el.find(['b', 'strong']) or el.find('span', class_='bold')):
                t = el.get_text(strip=True)
                if t and len(t) < 80 and not el.find(['p', 'div', 'blockquote', 'table']):
                    bold_short += 1
    semantic_headings = sum(tags.get(f'h{i}', 0) for i in range(1, 7))
    return {
        'tag_histogram': dict(tags.most_common()),
        'top_classes': dict(classes.most_common(40)),
        'shape_signals': {
            'semantic_headings': semantic_headings,        # real <h1>-<h6> the publisher used (often 0)
            'bold_short_blocks': bold_short,               # heading-LOOKING styled <p>/<blockquote> (faked headings)
            'paragraphs': tags.get('p', 0),
            'blockquotes': tags.get('blockquote', 0),
            'divs': tags.get('div', 0),
        },
    }


_TARGET_SEAT_BLOCKS = ('p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'blockquote', 'dd', 'dt',
                       'td', 'th', 'pre', 'figcaption')


def seat_loose_link_targets(soup):
    """A cross-reference's landing spot is often an EMPTY anchor standing BETWEEN blocks —
    `</p><a id="s3"></a><h5>Third Observation</h5>` (marxists.org prints its section anchors this
    way). A book is stored as one node per block, so an anchor that belongs to no block is dropped
    and every link to it goes dead: the Grundrisse's analytical contents lost 34 of 297 links, and
    Left-Wing Communism's appendix contents all of them. Move each such anchor into the block it
    stands before (the last block, when nothing follows). Only anchors something still links to:
    footnote ids are already consumed by this point, and an unreferenced anchor is not worth a
    change to the stored text. Returns how many moved."""
    wanted = {a['href'][1:] for a in soup.find_all('a', href=True) if a['href'].startswith('#') and len(a['href']) > 1}
    if not wanted:
        return 0
    moved = 0
    for a in list(soup.find_all('a')):
        key = a.get('id') or a.get('name')
        if (not key or key not in wanted or a.get('href') or a.get_text(strip=True)
                or a.find(True) is not None or a.find_parent(_TARGET_SEAT_BLOCKS) is not None):
            continue
        seat = a.find_next(_TARGET_SEAT_BLOCKS)
        if seat is not None:
            seat.insert(0, a.extract())
        else:
            seat = a.find_previous(_TARGET_SEAT_BLOCKS)
            if seat is None:
                continue
            seat.append(a.extract())
        if not a.get('id'):
            a['id'] = key
        moved += 1
    return moved


class EpubNormalizer:
    """
    Main EPUB normalizer that runs the transform pipeline.

    Handles both:
    - Extracted EPUB directories (epub_original/)
    - Direct .epub files (using EbookLib)
    """

    def __init__(self, input_path, output_dir, book_id=None):
        self.input_path = input_path
        self.output_dir = output_dir
        # The base images resolve against. Normally output_dir (== the book dir on a normal import, so
        # images resolve). The vibe APPLY writes to a SEPARATE temp out dir, so it sets HYPERLIT_SOURCE_ROOT
        # to the book dir (which holds epub_original/) — otherwise images can't be found and srcs come out as
        # broken ../../../-to-epub_original paths. Env-gated so ONLY the apply changes; normal import +
        # the regression harness are untouched.
        self.source_root = os.environ.get('HYPERLIT_SOURCE_ROOT') or output_dir
        self.book_id = book_id or f"book_{int(time.time())}"
        self.is_directory = os.path.isdir(input_path)
        self.combined_soup = None
        self.debug_log = None
        self._source_pages = []   # (spine file, raw xhtml) as loaded — the source the fidelity check reads
        self._page_starts = set()  # id() of each source page's first element in the combined soup
        self._page_first = {}      # page file name -> (its first element, id prefix): where a link to the page lands
        self.results = {}  # Accumulated results from all transforms
        # The "universal key" for cooked EPUBs — populated by the loaders (CSS + toc.ncx collection),
        # consumed by style-driven detectors via set_style_context(). None/empty ⇒ those detectors no-op.
        self._raw_css = ""
        self._toc_ncx_xml = None
        self.style_profiler = None
        self.toc_index = None

    def _progress(self, pct, stage, detail=""):
        """Emit a machine-readable progress line for the PHP job runner."""
        import json as _json
        print("PROGRESS:" + _json.dumps({"percent": pct, "stage": stage, "detail": detail}), flush=True)

    def process(self):
        """Run the full normalization pipeline."""
        debug_log_path = os.path.join(self.output_dir, 'epub_normalizer_debug.txt')

        with open(debug_log_path, 'w', encoding='utf-8') as debug_log:
            self.debug_log = debug_log
            self._log("=" * 70)
            self._log("EPUB NORMALIZER - Transform Pipeline")
            self._log("=" * 70)
            self._log(f"Input: {self.input_path}")
            self._log(f"Output: {self.output_dir}")
            self._log(f"Book ID: {self.book_id}")
            self._log(f"Mode: {'Extracted directory' if self.is_directory else '.epub file'}")
            self._log("")

            try:
                # Step 1: Load and combine EPUB content
                self._log("--- Loading EPUB Content ---")
                self._progress(5, "epub_load", "Loading EPUB content")
                if self.is_directory:
                    self._load_from_directory()
                else:
                    self._load_from_epub_file()

                # Build the "universal key" from the collected CSS + toc.ncx. Both no-op gracefully when
                # absent (the whole existing corpus has no CSS), so style-driven detectors stay inert there.
                self.style_profiler = StyleProfiler.from_css_text(self._raw_css)
                self.toc_index = TocIndex.from_ncx(self._toc_ncx_xml)
                if self.style_profiler.has_css:
                    self._log(f"StyleProfiler: {len(self.style_profiler._class_rules)} class styles parsed; "
                              f"TocIndex: {self.toc_index.navpoint_count} navPoints")

                # Step 1b: Snapshot the RAW structural fingerprint (tags + classes the publisher used) BEFORE
                # the pipeline strips them — a human/LLM-readable record of how this book fakes structure.
                try:
                    if self.combined_soup is not None:
                        profile = _document_profile(self.combined_soup)
                        with open(os.path.join(self.output_dir, 'document_profile.json'), 'w', encoding='utf-8') as f:
                            json.dump(profile, f, ensure_ascii=False, indent=2)
                        self._log(f"Document profile: {profile['shape_signals']}")
                except Exception as e:
                    self._log(f"Warning: could not write document_profile.json: {e}")

                # Step 2: Run transform pipeline
                self._log("\n--- Running Transform Pipeline ---")
                self._progress(15, "epub_transforms", "Normalizing document structure")
                self._run_pipeline()
                self._progress(30, "epub_transforms", "Transforms complete")

                # Step 3: Convert footnotes to Hyperlit format
                self._log("\n--- Converting Footnotes ---")
                self._progress(35, "epub_footnotes", "Detecting footnotes")
                self._convert_footnotes()
                if getattr(self, 'keep_notes', False):
                    bare = self._unlink_markers_to_untranscribed_notes()
                    if bare:
                        self._log(f"Printed {bare} marker(s) whose note the source page never transcribed as plain text")
                    emptied = self._drop_placeholder_notes_sections()
                    if emptied:
                        self._log(f"Removed {emptied} 'Notes' heading(s) whose notes the source moved into the body")
                for el in self.combined_soup.find_all(attrs={'data-page-start': True}):
                    del el['data-page-start']
                fn_count = len(self.results.get('footnotes_json', []))
                self._progress(35, "epub_footnotes", f"Detected {fn_count} footnotes")

                moved = seat_loose_link_targets(self.combined_soup)
                if moved:
                    self._log(f"Seated {moved} link target(s) that stood between blocks")

                # Step 4: Sanitize for security
                self._log("\n--- Sanitizing HTML ---")
                self._progress(40, "epub_sanitize", "Sanitizing HTML")
                # Serialize the BODY's contents, not the whole document. The scaffold this soup
                # was built from carries `<title>Combined EPUB</title>`, and the sanitizer strips
                # disallowed TAGS while keeping their TEXT — so main-text.html opened with the
                # literal string "Combined EPUB". It was invisible only because root-level loose
                # text used to be dropped by node generation; now that such text is preserved, the
                # leak would become the first node of every EPUB book.
                body = self.combined_soup.body
                final_html = (body.decode_contents() if body
                              else str(self.combined_soup))
                sanitized_html = sanitize_html(final_html)
                self._log(f"Sanitized: {len(final_html)} -> {len(sanitized_html)} chars")

                # Step 5: Write output
                self._log("\n--- Writing Output ---")
                self._progress(43, "epub_write", "Writing output files")
                output_file = os.path.join(self.output_dir, 'main-text.html')
                with open(output_file, 'w', encoding='utf-8') as f:
                    f.write(sanitized_html)
                self._log(f"Output: {output_file}")

                # Step 6: Write footnotes.json
                self._write_footnotes_json()

                # The source, page by page, for the fidelity check process_document runs once the book
                # is written (digestion/finalAudit/source_fidelity.py). Only for a source we hold page by
                # page AND trust as the text (the marxists.org stitcher's, marked by keep_notes): a
                # publisher's EPUB carries covers, navigation and front matter the book drops on purpose.
                if getattr(self, 'keep_notes', False) and self._source_pages:
                    try:
                        from digestion.finalAudit.source_fidelity import write_witness
                        witness = write_witness(self.output_dir,
                                                [(n, repair_mojibake(h)) for n, h in self._source_pages])
                        self._log(f"Source witness: {sum(len(p['blocks']) for p in witness['pages'])} blocks, "
                                  f"{len(witness['notes'])} note references, {witness['images']} images")
                    except Exception as e:     # a witness is a check, never a reason to fail the import
                        self._log(f"Warning: source witness not written: {e}")
                self._progress(45, "epub_complete", "EPUB normalization complete")

                # Summary
                self._log("\n" + "=" * 70)
                self._log("COMPLETE")
                self._log("=" * 70)
                self._log_summary()

            except Exception as e:
                self._log(f"\n--- ERROR ---\n{str(e)}")
                import traceback
                self._log(traceback.format_exc())
                raise

    def _log(self, message):
        """Log to both console and debug file."""
        print(message)
        if self.debug_log:
            self.debug_log.write(message + "\n")

    def _run_pipeline(self):
        """Run all transforms in the pipeline."""
        all_footnotes = []
        all_noterefs = []
        # Running guards for the footnote accumulation below: dedupe by ID *and* by source
        # element identity. The element guard is the structural invariant — see the comment
        # at the accumulation site.
        seen_fn_ids = set()
        seen_fn_elements = set()
        fn_by_element = {}
        self._fn_element_dups = 0

        # Track every footnote DETECTOR's detect() verdict (and how many it found) so the
        # assessment can record the "considered but rejected" set — the detectors that ran
        # and matched nothing. detect() is captured at the detector's own position in the
        # pipeline, which is the real decision (the soup mutates as we go).
        fn_detector_results = []

        # Structural-transform FIDELITY: snapshot the footnote-marker count of the RAW combined soup, then
        # again right before the FIRST footnote detector runs (i.e. after the Phase-1 structural transforms).
        # A big drop means a structural cleanup step detached noterefs before detection — recorded as a
        # flagged fork in _write_assessment so the fix-loop is sent to structuralNormalisation.py.
        self._markers_before = _count_footnote_markers(self.combined_soup)
        self._markers_after_structural = None
        self._last_structural = None

        # marxists.org texts stitched before the stitcher decoded UTF-8 pages properly carry mojibake
        # in their stored EPUB ("Kolâ€™man"); a reconvert repairs it here. Scoped to that source:
        # the repair is exact, but it is the only source known to need it.
        if getattr(self, 'keep_notes', False):
            repaired = 0
            for node in list(self.combined_soup.find_all(string=True)):
                if type(node) is not NavigableString:
                    continue        # a comment / doctype: never turned into printed text
                fixed = repair_literal_entities(repair_mojibake(str(node)))
                if fixed != str(node):
                    node.replace_with(NavigableString(fixed))
                    repaired += 1
            if repaired:
                self._log(f"Repaired mis-decoded characters (mojibake) in {repaired} text run(s)")
            # Each page's "Last updated on: 28.12.2006" footer, which books stitched before the
            # stitcher dropped it still carry (`p.updat`, or the bare line with nothing else in it).
            footers = [p for p in self.combined_soup.find_all('p')
                       if 'updat' in (p.get('class') or [])
                       or _LAST_UPDATED_RE.match(p.get_text(' ', strip=True))]
            for p in footers:
                self._remove_block(p)
            if footers:
                self._log(f"Removed {len(footers)} 'Last updated on' page footer(s)")
            # Quotations. marxists.org sets a displayed quotation as `<p class="quoteb">` / "quote" /
            # "quotec" / "quoted" and indents it in its own stylesheet, which the stitched EPUB does
            # not carry — so a quotation that completes its lead-in sentence ("Morgan concluded that
            # the family ⏎ is the creature of the social system…", Draper) read as a sentence cut in
            # two, in the book and in the source pane alike.
            loose = self._wrap_loose_notes()
            if loose:
                self._log(f"Set {loose} note(s) standing between blocks in a paragraph of their own")
            self._mark_placeholder_notes_sections()
            unstrayed = self._drop_stray_marker_angles()
            if unstrayed:
                self._log(f"Dropped a stray '<'/'>' from {unstrayed} note marker(s)")
            opened = self._drop_stray_note_openers()
            if opened:
                self._log(f"Dropped a stray bracket before {opened} note's back-link")
            retargeted = self._retarget_mistyped_marker_links()
            if retargeted:
                self._log(f"Pointed {retargeted} marker(s) at the note their label and its backlink both name")
            quoted = self._wrap_quote_runs()
            if quoted:
                self._log(f"Set {quoted} marxists.org quotation paragraph(s) as blockquotes")
            # A note set INSIDE a heading: `<h5>Theses adopted by the Eighth Congress … in March 1919<br/>
            # <span class="inote">[Included in Volume I, which covers 1918, because … – L.T.]</span></h5>`
            # (Trotsky's Military Writings). The heading became a 250-character "title" in the outline;
            # the note is a paragraph under it.
            lifted = self._lift_heading_notes()
            if lifted:
                self._log(f"Moved {lifted} note(s) set inside a heading to a paragraph under it")
            # A heading whose words ARE the link to a note: `<h2><a href="#n1">Debates on the Law on
            # Thefts of Wood</a></h2>` (Proceedings of the Sixth Rhine Province Assembly). No marker
            # detector reads a title as a marker, so note 1 was the one note with no popup.
            titled = self._mark_heading_note_links()
            if titled:
                self._log(f"Gave {titled} heading(s) linked to a note the note's marker")
            # A section break typeset as a heading: `<h4>* * *</h4>` — and in Kautsky's Prospects of
            # the Russian Revolution, `<h4>* * * <h3>Notes</h3></h4>`. In the outline it is a heading
            # with no words; it is a divider.
            rules = self._demote_rule_headings()
            if rules:
                self._log(f"Set {rules} section-break heading(s) ('* * *') as dividers")
            # Each chapter's "Next chapter | Contents" and "<Author> Internet Archive | Marxists
            # Internet Archive" lines, which the stitcher's footer selectors do not catch when a
            # page sets them as plain headings.
            navs = [b for b in self.combined_soup.find_all(['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div'])
                    if not b.find(['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div']) and is_nav_block(b)]
            for b in navs:
                self._remove_block(b)
            if navs:
                self._log(f"Removed {len(navs)} page navigation line(s)")
            # A contents page whose entries the stitcher unlinked: "Contents" followed by nothing but
            # headings — Prefaces, Introduction, Part I: Philosophy … Notes, Cover pages (Anti-
            # Dühring). Left in, every part was listed twice in the book's contents, the first time
            # empty. The book's own outline is its contents.
            stripped_toc = 0
            for label in list(self.combined_soup.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])):
                if label.parent is None:
                    continue
                found = unlinked_contents_run(label, stop=lambda el: id(el) in self._page_starts)
                if found is None:
                    continue
                run, kept = found
                for h in [label] + run:
                    if any(h is k for k in kept):
                        h.name = 'p'
                    else:
                        self._remove_block(h)
                stripped_toc += 1
            if stripped_toc:
                self._log(f"Removed {stripped_toc} unlinked contents list(s) set as headings")
            # A running head: each chapter page opening by reprinting the work's title or its author
            # above its own heading — "Historical Role of Islam: An Essay on Islamic Culture" (Roy),
            # "Vladimir Ilyich Lenin / What Is To Be Done? / BURNING QUESTIONS of our MOVEMENT"
            # (Lenin). Stitched, the contents listed each of them once per chapter. A heading that
            # opens most pages is kept where it first stands and dropped everywhere after.
            dropped = self._drop_running_heads()
            if dropped:
                self._log(f"Removed {dropped} running-head heading(s) repeated at the top of each page")

        for transform in TRANSFORM_PIPELINE:
            if self._markers_after_structural is None and transform.name.endswith('FootnoteDetector'):
                self._markers_after_structural = _count_footnote_markers(self.combined_soup)
            elif self._markers_after_structural is None:
                self._last_structural = transform.name   # the last Phase-1 transform before detection
            # Set context for transforms that need it. output_dir is where the
            # media/ handoff dir goes (BookImageStore ingests from {output_dir}/media).
            if isinstance(transform, ImageProcessor):
                transform.set_context(self.book_id, self.source_root, self.output_dir)
            # Hand style-driven detectors the parsed CSS + toc.ncx (duck-typed, so any future
            # style-aware transform opts in just by defining set_style_context).
            if hasattr(transform, 'set_style_context'):
                transform.set_style_context(self.style_profiler, self.toc_index)

            detected = False
            found_here = 0
            try:
                detected = transform.detect(self.combined_soup)
                if detected:
                    self._log(f"\n[{transform.name}]")
                    result = transform.transform(self.combined_soup, self._log)

                    # Accumulate footnotes from all detectors
                    if 'footnotes' in result:
                        found_here = len(result['footnotes'])
                        for fn in result['footnotes']:
                            fid = fn.get('id')
                            elem = fn.get('element')
                            # Deduplicate by ID (same note found by two detectors).
                            if fid in seen_fn_ids:
                                continue
                            # STRUCTURAL INVARIANT — one source element = one footnote definition.
                            # A footnote's content is serialized FROM its element, so two footnotes
                            # built from the SAME element produce identical content; the second can
                            # never win an in-text marker and just orphans. This catches the whole
                            # duplicate-definition class UPSTREAM of any single detector — including a
                            # future vibe-registered one that slips — not just the dual-id shape that
                            # bit edward2016orientalism (<p class="footnote" id> + child <a id>, both
                            # registered → 835 defs for 414 notes). Recorded (never silent): the count
                            # rides into the assessment so a real multi-note CONTAINER mis-modelled as
                            # one element shows up as dropped notes rather than passing unnoticed.
                            if elem is not None and id(elem) in seen_fn_elements:
                                self._fn_element_dups += 1
                                # The dropped id is still an ADDRESS of the note that was kept. One
                                # paragraph can carry two ids — an old empty `<a id="11">` beside the
                                # `<a id="fw11">` its marker actually points at (Left-Wing Communism)
                                # — and whichever a detector registered first won: 53 of 70 notes
                                # orphaned because every marker pointed at the id that lost.
                                kept = fn_by_element.get(id(elem))
                                if kept is not None and fid:
                                    kept.setdefault('alias_ids', []).append(fid)
                                self._log(f"    [dedup] dropped footnote id={fid}: shares its source "
                                          f"element with an already-registered note (duplicate definition)")
                                continue
                            seen_fn_ids.add(fid)
                            if elem is not None:
                                seen_fn_elements.add(id(elem))
                                fn_by_element[id(elem)] = fn
                            all_footnotes.append(fn)

                    if 'noterefs' in result:
                        # Deduplicate by element identity (same DOM node found by multiple detectors)
                        seen_noteref_elements = {id(nr['element']) for nr in all_noterefs if nr.get('element')}
                        for nr in result['noterefs']:
                            elem = nr.get('element')
                            if elem and id(elem) not in seen_noteref_elements:
                                seen_noteref_elements.add(id(elem))
                                all_noterefs.append(nr)
                            elif not elem:
                                all_noterefs.append(nr)

                    # Store other results
                    self.results[transform.name] = result
            except Exception as e:
                # RESILIENCE: one detector throwing must NOT kill the whole conversion — skip it, keep the
                # rest running. Critical for the vibe loop (a model-ADDED detector that crashes would
                # otherwise wipe the conversion to all-zeros) and for production (a real book that trips one
                # detector's edge case still converts via the others). The [detector-error] line is fed back
                # to the model so it can fix its detector.
                _report_detector_error(transform, e, self._log)
                detected, found_here = False, 0

            if transform.name.endswith('FootnoteDetector'):
                fn_detector_results.append(
                    {'name': transform.name, 'detected': bool(detected), 'found': found_here})

        self.results['all_footnotes'] = all_footnotes
        self.results['all_noterefs'] = all_noterefs
        self.results['fn_detector_results'] = fn_detector_results

    def _convert_footnotes(self):
        """Convert detected footnotes to Hyperlit format."""
        all_footnotes = self.results.get('all_footnotes', [])
        all_noterefs = self.results.get('all_noterefs', [])

        converter = FootnoteConverter()
        result = converter.convert(
            self.combined_soup,
            all_footnotes,
            all_noterefs,
            self.book_id,
            self._log,
            keep_definitions=getattr(self, 'keep_notes', False),
        )

        self.results['footnotes_json'] = result.get('footnotes_json', [])
        self.results['id_mapping'] = result.get('id_mapping', {})
        self._write_assessment(all_footnotes, all_noterefs, converter._linking_stats)

    # Maps a detected footnote's `strategy` tag back to the responsible detector class,
    # so the decision-trace `code_ref` points an LLM/human straight at the module.
    _STRATEGY_DETECTOR = {
        'epub3_semantic': 'Epub3SemanticFootnoteDetector', 'aria_role': 'AriaRoleFootnoteDetector',
        'class_pattern': 'ClassPatternFootnoteDetector', 'notes_class': 'NotesClassFootnoteDetector',
        'blind_notes': 'BlindNotesFootnoteDetector',
        'table_footnote': 'TableFootnoteDetector', 'pandoc': 'PandocFootnoteDetector',
        'endnote_characters': 'EndnoteCharactersFootnoteDetector', 'enote_class': 'EnoteFootnoteDetector',
        'anchor_heading': 'AnchorHeadingFootnoteDetector', 'reverse_definition': 'FootnoteConverter (reverse-definition)',
    }

    # The markup each footnote detector keys on — the `would_need` for the "considered but
    # rejected" set. For an EPUB that yields NO footnotes, this list IS the diagnostic: it
    # tells the LLM exactly which note-markup shapes were searched for and matched nothing,
    # to compare against what the source actually contains.
    _DETECTOR_NEEDS = {
        'Epub3SemanticFootnoteDetector': 'epub:type="footnote"/"noteref" attributes (EPUB3 W3C semantics)',
        'AriaRoleFootnoteDetector': 'role="doc-footnote"/"doc-noteref" ARIA attributes',
        'PubPubInlineNoteFootnoteDetector': '<span class="footnote" data-node-type="footnote" data-value=…> markers + a PubPub end list of <li><span id="fn-N-bottom"> entries',
        'ClassPatternFootnoteDetector': 'elements with footnote/endnote/fn CSS class names',
        'NotesClassFootnoteDetector': '<p class="notes"> definitions with a child anchor that has a backlink',
        'BlindNotesFootnoteDetector': 'a back-of-book note (<ol class="blindnotes">) whose only link is a reversed <p class="link_to_text"><a href="#X"> back-link to an empty <span id="X"/> in-text anchor (no forward marker)',
        'TableFootnoteDetector': 'a table whose class or first-cell anchors mark it as footnotes',
        'PandocFootnoteDetector': '<section class="footnotes"> or <div class="footnotes"> (Pandoc/standard HTML)',
        'EndnoteCharactersFootnoteDetector': '<span class="EndnoteCharacters"> (InDesign export)',
        'EnoteFootnoteDetector': '<sup class="enote…"> superscript markers',
        'AnchorHeadingFootnoteDetector': '<hN id=X>Note N</hN> definitions linked by an <a href="#X"> marker',
        'InlineAnchorNoteFootnoteDetector': 'empty <a id=X></a> + following note block, linked by an <a href="#X"><sup> marker',
        'StyledSuperscriptFootnoteDetector': 'CSS-superscript <a href="#X">N</a> markers (vertical-align:super) + numbered self-anchored <div id="X">N. text</div> defs (obfuscated EPUBs)',
        'HeuristicFootnoteDetector': 'numbered-list / superscript heuristics (always-on fallback)',
    }

    # Human-readable notes (the `plain` convention) for the two EPUB tree nodes, used both in the
    # fork-records (node_help) and by the notes generator / LLM failure report.
    _DETECTION_PLAIN = (
        "Find which markup SCHEME marks this EPUB's footnotes — epub3 semantic (epub:type), ARIA role, "
        "CSS class, anchor heading, notes class, table, etc. — then link each marker to its definition "
        "by id. EPUB detects by markup, not physical layout. Classic failure: the source uses a scheme "
        "no specific detector matches, so only the always-on heuristic fires (less reliable).")
    _LINKING_PLAIN = (
        "Detection found the definitions — but did a surviving in-text marker actually link to each? A "
        "large orphaned share means the noteref markers were absent or detached before conversion: route "
        "fixes to FootnoteConverter, NOT the detectors (detection can read 'success' while linking drops "
        "notes).")
    _STRUCTURAL_PLAIN = (
        "Before any footnote detection, 'open up' the publisher's messy HTML: unwrap Calibre fake "
        "blockquotes/spans, strip styling-only classes, relocate images, and unwrap section "
        "containers. This runs FIRST because the detectors match on clean structure — and the soup "
        "keeps mutating, so order matters.")
    _HEADINGS_PLAIN = (
        "Publishers rarely use real <h1>/<h2>/<h3> for titles — they fake them with big fonts, bold "
        "spans, or styled divs. These detectors (Phase 1, before footnotes) recover the real heading "
        "level so the document's outline survives into the markdown/HTML. Each fires if its markup is "
        "present; HeadingNormalizer then fixes any level GAPS (h1 → h4 becomes h1 → h2).")
    _OVERVIEW_PLAIN = (
        "The whole EPUB ingestion job — turn a publisher's .epub into one clean main-text.html for "
        "digestion. It is NOT just footnote detection: ⓪ unzip the .epub + combine its spine documents "
        "into one HTML, ① structurally normalise (unwrap Calibre/publisher cruft), ② recover real "
        "headings (h1/h2/h3) from faked ones, ③ detect the footnote SCHEME (run-all markup detectors), "
        "④ mark the bibliography section, ⑤ final-normalise (heading gaps + dead links). Each phase is "
        "its own file (folders mirror the tree); expand to see them. Footnote/citation LINKING and "
        "bibliography extraction happen later in digestion.")
    _LOAD_PLAIN = (
        "Step 0 — before anything else: an .epub is a ZIP. Unzip it, read META-INF/container.xml to find "
        "the OPF, then read the OPF's manifest + SPINE (the publisher's reading order), and concatenate "
        "the spine's XHTML documents — in spine order — into ONE combined HTML soup. Every later phase "
        "operates on that single combined document. (`_load_from_epub_file` for a .epub; "
        "`_load_from_directory` for an already-extracted folder.) Classic failure: spine order ignored or "
        "a document missing → chapters out of order or dropped.")
    _BIBDETECT_PLAIN = (
        "Phase 3 — find WHERE the references/bibliography section is (via epub:type=\"bibliography\", "
        "ARIA role=\"doc-bibliography\", or a heading like 'References'/'Bibliography'). This only MARKS "
        "the section in the EPUB; pulling out the individual entries and linking (Author Year) citations "
        "to them happens centrally in digestion/, not here. Lives in bibliographyDetection.py.")
    _FINALNORM_PLAIN = (
        "Phase 4 — run LAST, after detection: HeadingNormalizer closes heading-level gaps (h1 → h4 "
        "becomes h1 → h2) and DeadInternalLinkUnwrapper unwraps <a> links whose target no longer exists. "
        "These touch the whole document, so they run once everything else has settled. The two classes "
        "live in headingMatching.py and structuralNormalisation.py respectively.")
    # The heading-detection strategies (Phase 1) — recover real <h1>/<h2>/<h3> from the varied ways
    # publishers fake headings. Keyed by class name → the markup-and-level map each one looks for.
    _HEADING_NEEDS = {
        'NavWholeFileTitlePromoter': 'a toc.ncx entry naming a WHOLE file whose first 1–3 short paragraphs, '
                                     'joined, equal its label (NOTEBOOK I / October 1857) → one heading',
        'NavLabelHeadingMerger': 'consecutive same-level headings (number / title / subtitle) whose joined text '
                                 'equals the toc.ncx label of the nav entry pointing at the first',
        'NavDepthHeadingLeveler': 'toc.ncx nesting depth → heading level, only when the <hN> markup '
                                  'contradicts the nav; unlisted headings go beneath the listed one before them',
        'CalibreSpanHeadingDetector': 'font-sized <span> classes → calibre5 (1.67em) → h1, '
                                      'calibre8 (1.29em) → h2, bold → h3',
        'SectionNumberHeadingDetector': 'bold section-numbered <blockquote>/<div> (1.→h1, 1.1.→h2, '
                                        '2.3.2.1.→h4; PART/CHAPTER → h1) — the non-<p> wrapper scheme',
        'StyledSectionTitleHeadingDetector': 'bold section-title <p>/<blockquote> (BIBLIOGRAPHY, REFERENCES, '
                                             'NOTES, INDEX, APPENDIX…) → h1 — unblocks bibliography extraction',
        'CSSClassHeadingDetector': 'CSS-classed <p> → title/fmtitle/bmtitle/con → h1, publisher '
                                   'h1 → h3, h2 → h4 (publisher classes are RELATIVE, not HTML levels)',
        'DivToSemanticConverter': 'styled <div> classes (USFM/publisher) → mt/mt1 → h1, mt2 → h2, '
                                  's/s1 → h3, psalmlabel → h2; or a numbered class (heading2 → h2)',
        'StyleHeadingDetector': 'CSS font HIERARCHY (obfuscated EPUBs): rank styles by prominence vs the body '
                                'baseline (size/weight/family/centre/caps) → tiers become h1/h2/h3, anchored '
                                'by toc.ncx; fallback, only on a TOC shortfall',
    }

    def _write_assessment(self, all_footnotes, all_noterefs, linking=None):
        """Emit the EPUB stage's footnote forks to assessment.json: (1) which DETECTOR identified
        the notes + the "considered but rejected" set, and (2) the LINKING outcome — how many
        detected definitions actually received a surviving in-text link vs were orphaned. (2) is
        the signal that was missing: detection can read 'success' while linking silently drops
        notes, mis-routing a fixer to the detectors instead of FootnoteConverter.
        process_document.py seeds from this file so the final trace spans the whole pipeline."""
        from collections import Counter
        fn_results = self.results.get('fn_detector_results', [])
        fired = [r['name'] for r in fn_results if r['detected'] and r['found'] > 0]
        # Roads not taken: footnote detectors that matched nothing (skip the always-on heuristic).
        considered = [
            {'option': f"identify footnotes via {r['name']}",
             'rejected_because': ('detect() matched but it extracted 0 definitions' if r['detected']
                                  else 'its structural signal was absent in this EPUB'),
             'would_need': self._DETECTOR_NEEDS.get(r['name'], 'its target markup')}
            for r in fn_results
            if (not r['detected'] or r['found'] == 0) and r['name'] != 'HeuristicFootnoteDetector'
        ]
        by_strategy = Counter(fn.get('strategy', 'unknown') for fn in all_footnotes)
        records = []
        if not all_footnotes:
            records.append({
                'seq': 0, 'module': 'epub_footnote_detection',
                'code_ref': 'footnoteMatching.py:HeuristicFootnoteDetector',
                'decision': 'no footnotes detected',
                'rationale': f'{len(all_noterefs)} reference(s) seen but 0 definitions resolved by any '
                             f'of {len(fn_results)} footnote detectors',
                'evidence': {'noterefs': len(all_noterefs), 'detectors_run': len(fn_results),
                             'detector_results': fn_results},
                'question': "Which detector identifies this EPUB's footnotes?",
                'considered': considered,
                'node_help': self._DETECTION_PLAIN,
                'confidence': 0.0,
                'margin': 'FALL-THROUGH: 0 definitions from any detector — compare the source note markup '
                          'against each considered detector\'s would_need (the shapes searched for)'})
        else:
            only_heuristic = fired == ['HeuristicFootnoteDetector']
            records.append({
                'seq': 0, 'module': 'epub_footnote_detection',
                'code_ref': f'footnoteMatching.py:{fired[0] if fired else "HeuristicFootnoteDetector"}',
                'decision': f'{len(all_footnotes)} footnote(s) via {", ".join(fired) or "heuristic fallback"}',
                'rationale': 'detector(s) matched the source markup',
                'evidence': {'total_footnotes': len(all_footnotes), 'by_strategy': dict(by_strategy),
                             'duplicate_defs_dropped': getattr(self, '_fn_element_dups', 0),
                             'detector_results': fn_results},
                'question': "Which detector identifies this EPUB's footnotes?",
                'considered': considered,
                'node_help': self._DETECTION_PLAIN,
                'confidence': 0.5 if only_heuristic else 0.85,
                'margin': ('only the always-on Heuristic fallback fired — a specific detector would be '
                           'more reliable; verify against the considered shapes' if only_heuristic
                           else f'{len(fired)} specific detector(s) matched: {", ".join(fired)}')})
            # Granular per-strategy counts (attribution to each responsible detector).
            for strat, n in by_strategy.items():
                det = self._STRATEGY_DETECTOR.get(strat.split('_')[0] if strat.startswith('heuristic') else strat,
                                                  'HeuristicFootnoteDetector' if strat.startswith('heuristic') else strat)
                records.append({'seq': len(records), 'module': 'epub_footnote_detection',
                                'code_ref': f'footnoteMatching.py:{det}',
                                'decision': f'{n} footnote definition(s) via {strat}',
                                'rationale': f'{det} matched the source markup',
                                'evidence': {'count': n, 'strategy': strat}})
        # (2) The LINKING outcome — the signal that was missing. A large orphaned share means
        # detection found the definitions but FootnoteConverter linked no surviving in-text marker
        # to them (their noterefs were absent or detached before conversion) — route fixes HERE.
        if linking and linking.get('detected_footnotes'):
            od, tot = linking['orphaned_defs'], linking['detected_footnotes']
            faulty = od > max(2, 0.05 * tot)
            records.append({
                'seq': len(records), 'module': 'footnote_linking',
                'code_ref': 'footnoteMatching.py:FootnoteConverter.convert',
                'node_help': self._LINKING_PLAIN,
                'decision': (f"{linking['linked']} reference(s) linked; {od} definition(s) ORPHANED"
                             if faulty else f"all {tot} definition(s) linked"),
                'rationale': ('detection found the definitions, but FootnoteConverter linked no '
                              'surviving in-text reference to these — their noteref elements were '
                              'absent or detached (parent=None) before conversion'
                              if faulty else 'every detected definition received a surviving in-text link'),
                'evidence': linking,
                'question': 'Did every detected footnote definition get a surviving in-text link?',
                'considered': ([{
                    'option': 'link these definitions',
                    'rejected_because': 'no surviving noteref resolved to their id at conversion time',
                    'would_need': 'an in-text element pointing to the definition id that SURVIVES to '
                                  'FootnoteConverter — check _convert_noteref_element skips (parent=None) '
                                  'and the transform order that may detach noterefs before linking'}]
                    if faulty else []),
                'confidence': round(max(0.0, 1 - od / max(tot, 1)), 2),
                'margin': (f'{od} of {tot} definitions have NO in-text link — DETECTION succeeded but '
                           f'LINKING dropped them (fix FootnoteConverter, not the detectors)'
                           if faulty else f'all {tot} definitions linked — sound')})
        # (3) STRUCTURAL fidelity — did a Phase-1 cleanup step DETACH footnote markers before detection
        # could use them? (The EPUB analogue of the PDF harvest-fidelity check.) Conservative: only fires
        # on a material drop, so a doc that simply has few/no markers is never flagged.
        mb = getattr(self, '_markers_before', 0) or 0
        ma = getattr(self, '_markers_after_structural', None)
        if ma is not None and mb >= 5 and ma < mb * 0.5:
            records.append({
                'seq': len(records), 'module': 'epub_structural_fidelity',
                'code_ref': 'structuralNormalisation.py',
                'node_help': self._STRUCTURAL_PLAIN,
                'decision': f'{mb - ma} of {mb} footnote marker(s) DETACHED during structural normalisation',
                'rationale': (f'the raw EPUB had {mb} footnote-marker anchors, but only {ma} survived the '
                              f'Phase-1 structural transforms (last: {self._last_structural}) before footnote '
                              f'detection ran. A structural cleanup step unwrapped/removed the noterefs, so '
                              f'detection + linking can never wire them — fix the structural transform, not '
                              f'the detector.'),
                'evidence': {'markers_raw': mb, 'markers_after_structural': ma,
                             'last_structural_transform': self._last_structural},
                'question': 'Did a structural cleanup step detach footnote markers before detection?',
                'confidence': 0.3,
                'margin': f'{mb}->{ma} markers across structural normalisation — a transform dropped noterefs'})
        try:
            with open(os.path.join(self.output_dir, 'assessment.json'), 'w', encoding='utf-8') as f:
                json.dump({'records': records}, f, ensure_ascii=False, indent=2)
        except Exception as e:
            self._log(f"  Could not write assessment.json: {e}")

    def _write_footnotes_json(self):
        """Write footnotes.json file."""
        footnotes_json = self.results.get('footnotes_json', [])

        if not footnotes_json:
            self._log("  No footnotes to write")
            return

        # Security: Sanitize footnote content before writing to JSON
        sanitized_footnotes = []
        for fn in footnotes_json:
            sanitized_fn = {
                'footnoteId': fn.get('footnoteId', ''),
                'content': sanitize_html(fn.get('content', ''))
            }
            sanitized_footnotes.append(sanitized_fn)

        footnotes_file = os.path.join(self.output_dir, 'footnotes.json')
        with open(footnotes_file, 'w', encoding='utf-8') as f:
            json.dump(sanitized_footnotes, f, indent=2, ensure_ascii=False)

        self._log(f"  Wrote {len(sanitized_footnotes)} footnotes to {footnotes_file}")

    def _log_summary(self):
        """Log a summary of what was found/fixed."""
        footnotes = self.results.get('all_footnotes', [])
        noterefs = self.results.get('all_noterefs', [])

        self._log(f"Total footnotes detected: {len(footnotes)}")
        self._log(f"Total note references: {len(noterefs)}")

        # Count by strategy
        if footnotes:
            strategies = {}
            for fn in footnotes:
                s = fn.get('strategy', 'unknown')
                strategies[s] = strategies.get(s, 0) + 1
            self._log("Footnotes by detection strategy:")
            for s, count in sorted(strategies.items()):
                self._log(f"  {s}: {count}")

    def _load_from_directory(self):
        """Load EPUB content from an extracted directory."""
        import xml.etree.ElementTree as ET

        # Find OPF
        container_path = os.path.join(self.input_path, 'META-INF', 'container.xml')
        if not os.path.exists(container_path):
            raise FileNotFoundError("META-INF/container.xml not found")

        tree = ET.parse(container_path)
        root = tree.getroot()
        for elem in root.iter():
            elem.tag = re.sub(r'\{.*?\}', '', elem.tag)

        rootfile = root.find('rootfiles/rootfile')
        if rootfile is None:
            raise ValueError("Could not find <rootfile> in container.xml")

        opf_path = os.path.join(self.input_path, rootfile.get('full-path'))
        opf_dir = os.path.dirname(opf_path)
        self._log(f"OPF: {opf_path}")

        # Parse OPF
        tree = ET.parse(opf_path)
        root = tree.getroot()
        for elem in root.iter():
            elem.tag = re.sub(r'\{.*?\}', '', elem.tag)

        # A source may ask for its notes to stay printed at the foot of the text as well as being
        # linked (`<meta name="hyperlit:keep-notes" content="true"/>` — the marxists.org stitcher).
        self.keep_notes = any(
            m.get('name') == 'hyperlit:keep-notes' and (m.get('content') or '').lower() == 'true'
            for m in root.findall('.//metadata/meta'))
        # EPUBs stitched before the flag existed carry no such meta; the stitcher's provenance file
        # beside them says the same thing, so an ordinary reconvert of those books prints their notes.
        if os.path.exists(os.path.join(self.output_dir, 'marxists_provenance.json')):
            self.keep_notes = True
        manifest = {item.get('id'): item.get('href') for item in root.findall('.//manifest/item')}
        spine = [item.get('idref') for item in root.findall('.//spine/itemref')]
        self._log(f"Manifest: {len(manifest)} items, Spine: {len(spine)} items")

        # Collect the stylesheet(s) + toc.ncx for the StyleProfiler / TocIndex (the "universal key").
        # Best-effort: a missing/broken CSS or ncx must NEVER break the conversion (the style detectors
        # just no-op without it). Resolve hrefs relative to the OPF dir.
        try:
            css_parts = []
            for item in root.findall('.//manifest/item'):
                mtype = (item.get('media-type') or '').strip().lower()
                href = item.get('href')
                if not href:
                    continue
                path = os.path.normpath(os.path.join(opf_dir, unquote(href)))
                if mtype == 'text/css' and os.path.exists(path):
                    with open(path, 'r', encoding='utf-8', errors='replace') as cf:
                        css_parts.append(cf.read())
                elif mtype == 'application/x-dtbncx+xml' and self._toc_ncx_xml is None and os.path.exists(path):
                    with open(path, 'r', encoding='utf-8', errors='replace') as nf:
                        self._toc_ncx_xml = nf.read()
            self._raw_css = "\n".join(css_parts)
        except Exception as e:
            self._log(f"Warning: CSS/toc collection failed: {e}")

        # Combine spine items
        self.combined_soup = BeautifulSoup(
            '<html><head><title>Combined EPUB</title></head><body></body></html>',
            'html.parser'
        )
        body = self.combined_soup.body

        # Build global ID map: original_id -> prefixed_id
        global_id_map = {}
        loaded_files = set()
        seen_blocks = set()       # every long block printed so far (see _reprints_earlier_pages)

        for idref in spine:
            if idref not in manifest:
                continue

            file_href = manifest[idref]
            # OPF manifest hrefs are percent-encoded URIs (e.g. "Chapter%2001.xhtml" for a file
            # named "Chapter 01.xhtml"). Decode before touching the filesystem, or files with spaces
            # in their names silently fail os.path.exists and get dropped from the spine. NOTE: keep the
            # ENCODED file_href for spine_id_prefix below — TocIndex feeds the equally-encoded ncx src
            # to the same helper, so both sides must derive the prefix from the same (encoded) form.
            file_path = os.path.normpath(os.path.join(opf_dir, unquote(file_href)))

            if not os.path.exists(file_path):
                continue
            # One file listed twice in the spine is one chapter, not two (EPUBs the marxists.org
            # stitcher wrote before it de-duplicated its spine repeat a page — the whole of The Case
            # of Leon Trotsky's report was printed twice).
            if file_path in loaded_files:
                self._log(f"Skipping repeated spine entry: {file_href}")
                continue
            loaded_files.add(file_path)

            try:
                with open(file_path, 'r', encoding='utf-8') as f:
                    content = f.read()
                if getattr(self, 'keep_notes', False) and _reprints_earlier_pages(content, seen_blocks):
                    self._log(f"Skipping page already printed in full by an earlier page: {file_href}")
                    continue
                self._source_pages.append((file_href, content))

                item_soup = BeautifulSoup(content, 'html.parser')
                item_body = item_soup.body if item_soup.body else item_soup

                if item_body:
                    # Generate prefix from file name to avoid duplicate IDs across chapters
                    # (SHARED with TocIndex via spine_id_prefix so toc.ncx targets resolve identically).
                    file_prefix = spine_id_prefix(file_href)

                    # Collect all IDs in this chapter (before prefixing)
                    local_ids = set()
                    for elem in item_body.find_all(id=True):
                        local_ids.add(elem['id'])
                    for elem in item_body.find_all(attrs={'name': True}):
                        if elem.name == 'a':
                            local_ids.add(elem['name'])

                    # Prefix all IDs to make them unique, add to global map
                    for elem in item_body.find_all(id=True):
                        orig_id = elem['id']
                        prefixed_id = file_prefix + orig_id
                        global_id_map[orig_id] = prefixed_id
                        elem['id'] = prefixed_id
                    for elem in item_body.find_all(attrs={'name': True}):
                        if elem.name == 'a':
                            orig_name = elem['name']
                            prefixed_name = file_prefix + orig_name
                            global_id_map[orig_name] = prefixed_name
                            elem['name'] = prefixed_name

                    # Fix internal links - same-file references get prefixed now
                    for a_tag in item_body.find_all('a', href=True):
                        href = a_tag['href']
                        if '#' in href:
                            target = href.split('#', 1)[-1]
                            if target in local_ids:
                                # Same-file reference - prefix immediately
                                a_tag['href'] = '#' + file_prefix + target

                    # Fix image paths
                    for img in item_body.find_all('img', src=True):
                        src = img['src']
                        if not src.startswith(('http', 'data:')):
                            img_path = os.path.normpath(os.path.join(os.path.dirname(file_href), src))
                            # Relative to the SOURCE root (holds epub_original/), NOT output_dir — so the apply's
                            # temp out dir can't turn this into a ../../../ path ImageProcessor then rejects.
                            final_path = os.path.relpath(os.path.join(opf_dir, img_path), self.source_root)
                            img['src'] = final_path

                    page_name = file_href
                    first = True
                    for child in list(item_body.children):
                        if hasattr(child, 'name') and child.name:
                            if first:
                                self._page_starts.add(id(child))   # where one source page ends and the next begins
                                if getattr(self, 'keep_notes', False):
                                    child['data-page-start'] = file_prefix or '1'    # the page's id prefix; read by the note detector and the nav leveller, removed after notes
                                first = False
                            # Where a link to this page lands: its first element that PRINTS something.
                            # A leading `<br/>` or `<hr/>` is dropped when the book is cut into nodes,
                            # and the id with it (the Communist Manifesto's pages open with `<br/>`).
                            # …and not the page's nav line or breadcrumb ("MIA > Archive > Draper"), which
                            # is removed later and would take the landing anchor with it.
                            if child.name not in ('br', 'hr') and (child.get_text(strip=True) or child.find('img')) \
                                    and not is_nav_block(child):
                                self._page_first.setdefault(os.path.basename(unquote(page_name)), (child, file_prefix))
                            body.append(child)
                        elif type(child) is NavigableString and re.search(r'\w', child):
                            # Text standing straight under <body>, between blocks — the words of a note
                            # whose `<p>` the page forgot: `</h3> <a id="n1"></a><strong>[1]</strong> Polish
                            # name: Wroclaw. <p>…` (Letters of Marx and Engels, 1846). Copying only the
                            # TAGS kept the anchor and the "[1]" and dropped the note's words. Comments
                            # and doctypes are subclasses, so they stay out; so does a run with no letter
                            # or digit — a stray ">" between two blocks (Mathematical Manuscripts) is markup
                            # debris, not words.
                            body.append(NavigableString(str(child)))

            except Exception as e:
                self._log(f"Error loading {file_path}: {e}")

        # Second pass: Fix cross-file hrefs using the global ID map
        # Same-file references were already prefixed in the first pass
        for a_tag in body.find_all('a', href=True):
            href = a_tag['href']
            if '#' in href:
                # Check if this is already a prefixed reference (starts with #prefix_)
                # If so, skip it - it was already handled as a same-file reference
                fragment = href.split('#', 1)[-1]

                # If the fragment contains the original unprefixed ID, look it up
                if fragment in global_id_map:
                    a_tag['href'] = '#' + global_id_map[fragment]
                elif not href.startswith('#'):
                    # Has filename prefix (like "ch02.htm#n1") - strip and use fragment
                    a_tag['href'] = '#' + fragment
            else:
                self._link_to_page(a_tag)

    def _link_to_page(self, a_tag):
        """A link to a whole PAGE of the book (`<a href="p027.xhtml">[See Appendix II…]</a>`, Trotsky's
        History of the Russian Revolution) lands on that page's first element. It used to be
        unwrapped as dead once the pages were combined — and with it went the id it carried, which
        the appendix's own "(to the chapter Re-arming the Party)" link points back at."""
        href = a_tag.get('href', '')
        if not href or href.startswith(('http://', 'https://', 'mailto:', 'data:')) or ':' in href.split('/')[0]:
            return
        hit = self._page_first.get(os.path.basename(unquote(href)))
        if hit is None:
            return
        first, prefix = hit
        # The landing spot is an empty anchor INSIDE the element, not an id ON it: an id on a page's
        # opening heading changes how the contents file is matched to it (the German Ideology's "IV"
        # dropped a level). An empty anchor opening a heading is a shape every detector already skips.
        target = first.get('id')
        if not target:
            target = prefix + 'page-top'
            if not first.find('a', id=target):
                first.insert(0, BeautifulSoup('', 'html.parser').new_tag('a', id=target))
        a_tag['href'] = '#' + target
        a_tag['data-page-link'] = '1'

    _QUOTE_CLASSES = set(MARXISTS_QUOTE_CLASSES) - {'indentb'}     # indentb: only when not mostly links (below)

    def _wrap_quote_runs(self):
        """Set each quote-class paragraph as a <blockquote>. One blockquote PER paragraph, not per run:
        a blockquote is one node, and a quotation running to many paragraphs would become one huge
        node instead of one per paragraph as it is now. A paragraph already in a blockquote stays."""
        wrapped = 0
        for p in self.combined_soup.find_all('p'):
            classes = set(p.get('class') or [])
            if p.find_parent('blockquote'):
                continue
            if not (self._QUOTE_CLASSES & classes):
                # `p.indentb` is the site's other indented block, and nearly always a quotation: 110 of
                # 115 in the 1844 Manuscripts, 97 of 100 in James's Trotskyism in the United States.
                # The rest are contents lines made of links ("Wages of Labour  Profit of Capital",
                # Wage-Labour's contents) — those stay paragraphs.
                if 'indentb' not in classes:
                    continue
                text = p.get_text(' ', strip=True)
                linked = sum(len(a.get_text(strip=True)) for a in p.find_all('a', href=True))
                if not text or linked > len(text) * 0.6:
                    continue
            p.wrap(self.combined_soup.new_tag('blockquote'))
            wrapped += 1
        return wrapped

    def _lift_heading_notes(self):
        """Move each `span.inote` out of a heading into a paragraph right after it, with the `<br/>`s
        that set it on its own line. A heading that would be left with no words keeps its note."""
        lifted = 0
        for h in self.combined_soup.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']):
            notes = [s for s in h.find_all('span', class_='inote')]
            if not notes:
                continue
            rest = h.get_text(' ', strip=True)
            for note in notes:
                rest = rest.replace(note.get_text(' ', strip=True), '', 1)
            if not re.search(r'\w', rest):
                continue
            anchor = h
            for note in notes:
                for side in ('previous_sibling', 'next_sibling'):
                    sib = getattr(note, side)
                    while sib is not None and isinstance(sib, NavigableString) and not sib.strip():
                        sib = getattr(sib, side)
                    if getattr(sib, 'name', None) == 'br':
                        sib.decompose()
                para = self.combined_soup.new_tag('p', attrs={'class': 'inote'})
                para.append(note.extract())
                anchor.insert_after(para)
                anchor = para
                lifted += 1
        return lifted

    _LABEL_NUMBER_RE = re.compile(r'^\W*(\d{1,4})\W*$')

    def _remove_block(self, el):
        """Remove a furniture block, keeping both things a source page's FIRST element carries: the ids
        links land on (`_decompose_keeping_ids`), and the mark that a new page starts here
        (`_page_starts`, `data-page-start`). The breadcrumb that opens most marxists.org pages
        ("MIA > Archive > C.L.R. James") took the page boundary with it, so every page of The
        Gathering Forces read as one and its running heads ("C.L.R. James / The Gathering Forces")
        were never recognised as repeating."""
        if id(el) in self._page_starts or el.get('data-page-start'):
            nxt = el.find_next_sibling(True)
            if nxt is not None and id(nxt) not in self._page_starts and not nxt.get('data-page-start'):
                self._page_starts.add(id(nxt))
                if el.get('data-page-start'):
                    nxt['data-page-start'] = el['data-page-start']
            self._page_starts.discard(id(el))
        _decompose_keeping_ids(el)

    _LOOSE_NOTE_LABEL_RE = re.compile(r'^\s*(?:\[\s*\*?\d{1,3}[a-z]?\s*\]|\(\s*\d{1,3}\s*\)|\*{1,4}|\d{1,3}\.)')
    _LOOSE_RUN_STOP = frozenset(('p', 'div', 'blockquote', 'ul', 'ol', 'dl', 'table', 'hr', 'pre', 'section',
                                 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figure', 'center'))

    def _wrap_loose_notes(self):
        """A note set between blocks rather than in one: `</h3> <a id="p013-n1"></a><strong>[1]</strong>
        Polish name: Wroclaw. <p class="fst"><a id="p013-n2"></a>…` (Letters of Marx and Engels, 1846 —
        the page's first note lost its `<p>`). Every note detector reads a definition as a BLOCK that
        carries the id, so note 1 was no note, its text was in no node, and its marker opened nothing.
        Wrap the run — the empty anchor up to the next block — in a paragraph of its own. Only a run
        that opens with a note's label, so a loose section anchor is left to seat_loose_link_targets."""
        wrapped = 0
        for a in list(self.combined_soup.find_all('a')):
            if (a.parent is None or not (a.get('id') or a.get('name')) or a.get('href')
                    or a.get_text(strip=True) or a.find(True) is not None
                    or a.find_parent(_TARGET_SEAT_BLOCKS) is not None):
                continue
            run = [a]
            sib = a.next_sibling
            while sib is not None and not (getattr(sib, 'name', None) in self._LOOSE_RUN_STOP):
                run.append(sib)
                sib = sib.next_sibling
            text = ''.join(x.get_text() if getattr(x, 'name', None) else str(x) for x in run[1:])
            if not self._LOOSE_NOTE_LABEL_RE.match(text) or len(text.strip()) < 4:
                continue
            p = self.combined_soup.new_tag('p')
            a.insert_before(p)
            for x in run:
                p.append(x.extract())
            wrapped += 1
        return wrapped

    _STRAY_ANGLE_MARKER_RE = re.compile(r'^\s*[<>]\s*(\[\d{1,3}[a-z]?\])\s*$|^\s*(\[\d{1,3}[a-z]?\])\s*[<>]\s*$')

    def _drop_stray_marker_angles(self):
        """`<a href="#p009-n1" id="p009-f1">&lt;[1]</a>` (Trotsky's Problems of the Chinese Revolution): a
        transcriber's stray "<" glued to the marker, which then matched no marker shape — the note it
        opens ("Stenographic report, p.205.") was an orphan. Only an in-page link whose WHOLE text is a
        bracketed marker plus one angle bracket is touched."""
        fixed = 0
        for a in self.combined_soup.find_all('a', href=True):
            if '#' not in a['href'] or a['href'].startswith(('http://', 'https://')) or a.find(True):
                continue
            m = self._STRAY_ANGLE_MARKER_RE.match(a.get_text())
            if m:
                a.string = m.group(1) or m.group(2)
                fixed += 1
        return fixed

    _BRACKETED_LABEL_RE = re.compile(r'^\s*[\[(]\s*\*?\d{1,3}[a-z]?\s*[\])]\s*$')

    def _drop_stray_note_openers(self):
        """`<p><a id="p007-1"></a> (<sup class="anote"><a href="#p007-1b">(1)</a></sup> Diogenes Laertius,
        X, 54…` (Marx's doctoral thesis): a transcriber's stray "(" before a note's own back-link, which
        already prints its brackets. A note's back-link is recognised only where it OPENS the note, so
        the popup read "((1) Diogenes…" with a dead "(1)" link inside it. Dropped only when the block
        opens with an empty anchor, the lone bracket, then a link whose whole text is a bracketed label."""
        fixed = 0
        for p in self.combined_soup.find_all(['p', 'div', 'li', 'dd']):
            kids = [c for c in p.children if not (isinstance(c, NavigableString) and not c.strip())]
            if len(kids) < 3:
                continue
            a0, stray, link = kids[0], kids[1], kids[2]
            if not (getattr(a0, 'name', None) == 'a' and a0.get('id') and not a0.get('href')
                    and not a0.get_text(strip=True)):
                continue
            if not (type(stray) is NavigableString and stray.strip() in ('(', '[')):
                continue
            inner = link if getattr(link, 'name', None) == 'a' else (
                link.find('a', href=True) if getattr(link, 'name', None) in ('sup', 'span', 'strong', 'b') else None)
            if (inner is None or not inner.get('href') or not self._BRACKETED_LABEL_RE.match(inner.get_text())
                    or link.get_text(strip=True) != inner.get_text(strip=True)):
                continue
            stray.replace_with(NavigableString(' '))
            fixed += 1
        return fixed

    def _retarget_mistyped_marker_links(self):
        """A marker whose href names the WRONG note, outvoted by the two other things the page says.
        Draper, The Hidden History of the Equal Rights Amendment: `<a href="#n4" id="f5">[5]</a>` — the
        transcriber typed n4 — while note 5 prints "5." and links back to `#f5`. Followed as written,
        marker [5] opened note 4 and note 5 was an orphan. Retargeted only when all three agree: the
        marker's label and the backlinking note's label are the same number, exactly one note links
        back to the marker, and the note the href names prints a different number."""
        soup = self.combined_soup
        by_id = {el['id']: el for el in soup.find_all(id=True)}
        back_to = {}
        for a in soup.find_all('a', href=True, id=True):
            if a['href'].startswith('#'):
                back_to.setdefault(a['href'][1:], []).append(a)
        fixed = 0
        for a in soup.find_all('a', href=True, id=True):
            href = a['href']
            if not href.startswith('#'):
                continue
            label = self._LABEL_NUMBER_RE.match(a.get_text(strip=True))
            target = by_id.get(href[1:])
            backs = [b for b in back_to.get(a['id'], []) if b is not a]
            if not label or target is None or len(backs) != 1 or backs[0] is target:
                continue
            want = label.group(1)
            back_label = self._LABEL_NUMBER_RE.match(backs[0].get_text(strip=True))
            if not back_label or back_label.group(1) != want:
                continue
            # A marker linked to ITSELF (Luxemburg, Martinique: `<a href="#p000-f1" id="p000-f1">[1]</a>`)
            # opens nothing; the note that links back to it is the only note it can mean.
            if target is not a:
                target_label = self._LABEL_NUMBER_RE.match(target.get_text(strip=True))
                if not target_label or target_label.group(1) == want:
                    continue
            a['href'] = '#' + backs[0]['id']
            fixed += 1
        return fixed

    _SECTION_END_TAGS = ('h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr')

    def _section_blocks(self, heading):
        """The siblings under a heading, up to the next heading / rule / source page."""
        out = []
        for sib in heading.next_siblings:
            if not getattr(sib, 'name', None):
                if str(sib).strip():
                    out.append(sib)
                continue
            if sib.name in self._SECTION_END_TAGS or sib.has_attr('data-page-start'):
                break
            out.append(sib)
        return out

    def _mark_placeholder_notes_sections(self):
        """A "Notes" heading whose every note is marxists.org's placeholder for a note it moved into
        the body ("Note: This footnote has been moved into the body of the document."). Marked here,
        before notes are detected, so it is removed only if it is still empty afterwards."""
        for h in self.combined_soup.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']):
            if not _NOTES_HEADING_TEXT_RE.match(h.get_text(' ', strip=True)):
                continue
            texts = [b.get_text(' ', strip=True) if hasattr(b, 'get_text') else str(b).strip()
                     for b in self._section_blocks(h)]
            texts = [t for t in texts if t.replace('\xa0', '').strip()]
            if texts and all(_MOVED_NOTE_PLACEHOLDER_RE.match(t) for t in texts):
                h['data-placeholder-notes'] = '1'

    def _drop_placeholder_notes_sections(self):
        """Lenin's One Step Forward, Two Steps Back printed an empty "Notes" heading at the end of a
        chapter: the source set both of Lenin's notes beside their paragraphs and left only placeholders
        under it. Only a heading marked as placeholder-only AND left with no words under it goes; a Notes
        section that really lost its notes stays, for the lint to find."""
        dropped = 0
        for h in self.combined_soup.find_all(attrs={'data-placeholder-notes': True}):
            del h['data-placeholder-notes']
            rest = self._section_blocks(h)
            if any((b.get_text(strip=True) if hasattr(b, 'get_text') else str(b).strip()).replace('\xa0', '')
                   for b in rest):
                continue
            for b in rest:
                if hasattr(b, 'decompose'):
                    self._remove_block(b)
            self._remove_block(h)
            dropped += 1
        return dropped

    _BARE_MARKER_LABEL_RE = re.compile(r'^[\[(]?\d{1,3}[a-z]?[\])]?$')

    def _unlink_markers_to_untranscribed_notes(self):
        """A marker link whose target is an empty anchor with no printed words after it on its page.
        Lukács's Democratisation Today and Tomorrow ends its last page with fifteen bare anchors
        (`<a id="n33">&nbsp;</a><a id="n34">&nbsp;</a>…`): marxists.org never transcribed the notes,
        and markers [34]–[47] were live links that opened nothing. They are printed as the page
        prints them, unlinked. Runs after note detection, so a note it found is already a marker;
        reads the page boundaries (`data-page-start`), so a note printed on its page is never
        mistaken for missing."""
        soup = self.combined_soup
        by_id = {el['id']: el for el in soup.find_all(id=True)}
        unlinked, orphaned = 0, []
        for a in list(soup.find_all('a', href=True)):
            href = a['href']
            if '#' not in href or href.startswith(('http://', 'https://')):
                continue
            if not self._BARE_MARKER_LABEL_RE.match(a.get_text(strip=True)):
                continue
            target = by_id.get(unquote(href.split('#', 1)[1]))
            if target is None or target is a or target.get_text(strip=True).replace('\xa0', ''):
                continue
            printed = False
            for nxt in target.next_elements:
                if getattr(nxt, 'get', None) and nxt.get('data-page-start'):
                    break
                if isinstance(nxt, NavigableString) and type(nxt) is NavigableString \
                        and nxt.strip().replace('\xa0', ''):
                    printed = True
                    break
            if printed:
                continue
            a.unwrap()
            unlinked += 1
            orphaned.append(target)
        # The bare anchors those links pointed at now anchor nothing; left in, each stood alone between
        # blocks and became an empty node of the book (32 of them after Lukács's last paragraph).
        if orphaned:
            still = {x['href'].split('#', 1)[1] for x in soup.find_all('a', href=True) if '#' in x['href']}
            for t in orphaned:
                if t.parent is not None and t.name == 'a' and t.get('id') not in still \
                        and not t.get_text(strip=True).replace('\xa0', '') and not t.find(True):
                    t.decompose()
        return unlinked

    def _mark_heading_note_links(self):
        """A link inside a heading whose text is WORDS and whose target is a printed note (an anchor
        followed by the note's `span.term` label) is unwrapped, and the note's own marker — `[1]`, `[a]`,
        as the page prints its markers — is set after it, as a link to the note. A link whose text is
        already a marker is left to the marker detectors."""
        marked = 0
        for h in self.combined_soup.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']):
            for a in list(h.find_all('a', href=True)):
                href = a['href']
                if '#' not in href or href.startswith(('http://', 'https://')):
                    continue
                words = a.get_text(' ', strip=True)
                if not re.search(r'[^\W\d]{2}', words) or _TABLE_NOTE_LABEL_RE.match(words):
                    continue
                target = self.combined_soup.find(id=href.split('#', 1)[1])
                if target is None:
                    continue
                term = target.find_next_sibling('span', class_='term') if target.name == 'a' else None
                label = term.get_text(strip=True) if term else ''
                if not label or not _TABLE_NOTE_LABEL_RE.match(label):
                    continue
                marker = self.combined_soup.new_tag('a', href=href)
                marker.string = f'[{label}]'
                a.insert_after(marker)
                a.insert_after(' ')
                a.unwrap()
                marked += 1
        return marked

    _RULE_TEXT_RE = re.compile(r'^[\s*·•.⁂_—–\-~=]+$')

    def _demote_rule_headings(self):
        """A heading whose OWN text is only rule characters becomes `<p class="asterism">`; any heading
        or block nested inside it (malformed source) is kept, after it."""
        demoted = 0
        blocks = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'blockquote', 'ul', 'ol', 'table']
        for h in list(self.combined_soup.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])):
            if h.parent is None:
                continue
            nested = [c for c in h.find_all(blocks, recursive=False)]
            own = ''.join(str(t) for t in h.find_all(string=True, recursive=True)
                          if not any(n in t.parents for n in nested))
            if not own.strip() or not self._RULE_TEXT_RE.match(own):
                continue
            para = self.combined_soup.new_tag('p', attrs={'class': 'asterism'})
            para.string = re.sub(r'\s+', ' ', own).strip()
            anchor = para
            h.insert_before(para)
            for n in nested:
                anchor.insert_after(n.extract())
                anchor = n
            # Keep any id something links to — as an EMPTY anchor: its text is already the divider
            # (Dialectics of Nature: `<a id="p010-art">* * *</a>` printed the asterism twice).
            for a in h.find_all('a', id=True):
                para.insert(0, self.combined_soup.new_tag('a', id=a['id']))
            h.decompose()
            demoted += 1
        return demoted

    def _drop_running_heads(self):
        """See the call site. Pages are told apart by `_page_starts`; a page's OPENING headings are the
        ones before its first block of prose."""
        heading_tags = ('h1', 'h2', 'h3', 'h4', 'h5', 'h6')
        key = lambda h: re.sub(r'\W+', ' ', h.get_text(' ', strip=True)).strip().lower()
        pages, current = [], None
        for el in list(self.combined_soup.body.children if self.combined_soup.body else []):
            if not getattr(el, 'name', None):
                continue
            if id(el) in self._page_starts or current is None:
                current = {'open': True, 'heads': []}
                pages.append(current)
            if not current['open']:
                continue
            if el.name in heading_tags:
                current['heads'].append(el)
            elif 'asterism' in (el.get('class') or []):
                continue    # a "* * *" divider between the running heads and the page's own (The Gathering Forces)
            elif el.get_text(strip=True) or el.find(['img', 'table']):
                current['open'] = False
        if len(pages) < 3:
            return 0
        seen_on = {}
        for i, page in enumerate(pages):
            for k in {key(h) for h in page['heads'] if key(h)}:
                seen_on.setdefault(k, []).append(i)
        # Repeated across the book (the author, the work's title) — or over one PART of it: a
        # section's label reprinted at the top of each of its chapters, on consecutive pages
        # ("III. What Is Socialism?" over five chapters of The Gathering Forces).
        running = {k for k, on in seen_on.items()
                   if len(on) >= 3 and (len(on) * 2 >= len(pages) or on[-1] - on[0] == len(on) - 1)}
        dropped, kept = 0, set()
        for page in pages:
            # Only the run of repeated headings that OPENS the page: a label repeated under each
            # page's own title ("Engels to Schlüter" / "Abstract", Letters of Marx and Engels) is a
            # section of that page, not a running head.
            for h in page['heads']:
                k = key(h)
                if k not in running:
                    break
                if k in kept:
                    self._remove_block(h)
                    dropped += 1
                else:
                    kept.add(k)
        return dropped

    def _load_from_epub_file(self):
        """Load EPUB content from a .epub file using EbookLib."""
        book = epub.read_epub(self.input_path)
        self._log(f"Title: {book.get_metadata('DC', 'title')}")
        # Same decision as the directory path (see _load_from_directory): the stitcher's flag in
        # the package file, or its provenance file beside the output. Production always converts
        # the extracted directory; without this a packed .epub run silently dropped the printed notes.
        self.keep_notes = os.path.exists(os.path.join(self.output_dir, 'marxists_provenance.json'))
        try:
            import zipfile
            with zipfile.ZipFile(self.input_path) as z:
                for name in z.namelist():
                    if name.lower().endswith('.opf'):
                        opf = z.read(name).decode('utf-8', 'replace')
                        if re.search(r'name="hyperlit:keep-notes"\s+content="true"', opf, re.I):
                            self.keep_notes = True
        except Exception as e:
            self._log(f"Warning: could not read the package file for keep-notes: {e}")

        # Collect stylesheet(s) + toc.ncx for the StyleProfiler / TocIndex. Best-effort (never fatal).
        try:
            css_parts = []
            for item in book.get_items_of_type(ITEM_STYLE):
                try:
                    css_parts.append(item.get_content().decode('utf-8', errors='replace'))
                except Exception:
                    pass
            self._raw_css = "\n".join(css_parts)
            for item in book.get_items_of_type(ITEM_NAVIGATION):
                try:
                    self._toc_ncx_xml = item.get_content().decode('utf-8', errors='replace')
                    break
                except Exception:
                    pass
        except Exception as e:
            self._log(f"Warning: CSS/toc collection failed: {e}")

        self.combined_soup = BeautifulSoup(
            '<html><head><title>Combined EPUB</title></head><body></body></html>',
            'html.parser'
        )
        body = self.combined_soup.body

        # Build global ID map: original_id -> prefixed_id
        global_id_map = {}

        spine_items = [item for item in book.get_items() if item.get_type() == ITEM_DOCUMENT]
        self._log(f"Spine items: {len(spine_items)}")

        loaded_names = set()
        seen_blocks = set()
        for item in spine_items:
            # Two manifest items naming one file are one chapter (see _load_from_directory).
            if item.get_name() in loaded_names:
                self._log(f"Skipping repeated spine entry: {item.get_name()}")
                continue
            loaded_names.add(item.get_name())
            try:
                content = item.get_content().decode('utf-8')
                if getattr(self, 'keep_notes', False) and _reprints_earlier_pages(content, seen_blocks):
                    self._log(f"Skipping page already printed in full by an earlier page: {item.get_name()}")
                    continue
                self._source_pages.append((item.get_name(), content))
                item_soup = BeautifulSoup(content, 'html.parser')
                item_body = item_soup.body if item_soup.body else item_soup

                if item_body:
                    # Generate prefix from item name to avoid duplicate IDs across chapters
                    item_name = item.get_name()
                    file_prefix = spine_id_prefix(item_name)

                    # Collect all IDs in this chapter (before prefixing)
                    local_ids = set()
                    for elem in item_body.find_all(id=True):
                        local_ids.add(elem['id'])
                    for elem in item_body.find_all(attrs={'name': True}):
                        if elem.name == 'a':
                            local_ids.add(elem['name'])

                    # Prefix all IDs to make them unique, add to global map
                    for elem in item_body.find_all(id=True):
                        orig_id = elem['id']
                        prefixed_id = file_prefix + orig_id
                        global_id_map[orig_id] = prefixed_id
                        elem['id'] = prefixed_id
                    for elem in item_body.find_all(attrs={'name': True}):
                        if elem.name == 'a':
                            orig_name = elem['name']
                            prefixed_name = file_prefix + orig_name
                            global_id_map[orig_name] = prefixed_name
                            elem['name'] = prefixed_name

                    # Fix internal links - same-file references get prefixed now
                    for a_tag in item_body.find_all('a', href=True):
                        href = a_tag['href']
                        if '#' in href:
                            target = href.split('#', 1)[-1]
                            if target in local_ids:
                                a_tag['href'] = '#' + file_prefix + target

                    for img in item_body.find_all('img', src=True):
                        src = img['src']
                        if not src.startswith(('http', 'data:')):
                            item_dir = os.path.dirname(item_name)
                            img['src'] = os.path.normpath(os.path.join(item_dir, src))

                    page_name = item_name
                    first = True
                    for child in list(item_body.children):
                        if hasattr(child, 'name') and child.name:
                            if first:
                                self._page_starts.add(id(child))   # where one source page ends and the next begins
                                if getattr(self, 'keep_notes', False):
                                    child['data-page-start'] = file_prefix or '1'    # the page's id prefix; read by the note detector and the nav leveller, removed after notes
                                first = False
                            # Where a link to this page lands: its first element that PRINTS something.
                            # A leading `<br/>` or `<hr/>` is dropped when the book is cut into nodes,
                            # and the id with it (the Communist Manifesto's pages open with `<br/>`).
                            # …and not the page's nav line or breadcrumb ("MIA > Archive > Draper"), which
                            # is removed later and would take the landing anchor with it.
                            if child.name not in ('br', 'hr') and (child.get_text(strip=True) or child.find('img')) \
                                    and not is_nav_block(child):
                                self._page_first.setdefault(os.path.basename(unquote(page_name)), (child, file_prefix))
                            body.append(child)
                        elif type(child) is NavigableString and re.search(r'\w', child):
                            # Text standing straight under <body>, between blocks — the words of a note
                            # whose `<p>` the page forgot: `</h3> <a id="n1"></a><strong>[1]</strong> Polish
                            # name: Wroclaw. <p>…` (Letters of Marx and Engels, 1846). Copying only the
                            # TAGS kept the anchor and the "[1]" and dropped the note's words. Comments
                            # and doctypes are subclasses, so they stay out; so does a run with no letter
                            # or digit — a stray ">" between two blocks (Mathematical Manuscripts) is markup
                            # debris, not words.
                            body.append(NavigableString(str(child)))

            except Exception as e:
                self._log(f"Error loading {item.get_name()}: {e}")

        # Second pass: Fix cross-file hrefs using the global ID map
        for a_tag in body.find_all('a', href=True):
            href = a_tag['href']
            if '#' in href:
                fragment = href.split('#', 1)[-1]
                if fragment in global_id_map:
                    a_tag['href'] = '#' + global_id_map[fragment]
                elif not href.startswith('#'):
                    a_tag['href'] = '#' + fragment
            else:
                self._link_to_page(a_tag)


# =============================================================================
# MAIN
# =============================================================================

def main():
    if len(sys.argv) < 2:
        print("EPUB Normalizer - Transform Pipeline")
        print("")
        print("Usage: python epub_normalizer.py <epub_or_dir> [output_dir] [book_id]")
        print("")
        print("Arguments:")
        print("  epub_or_dir  Path to .epub file or extracted EPUB directory")
        print("  output_dir   Output directory (default: parent of input)")
        print("  book_id      Book ID for footnote IDs (default: auto-generated)")
        sys.exit(1)

    input_path = sys.argv[1]

    # Determine output directory
    if os.path.isdir(input_path):
        output_dir = os.path.dirname(input_path)
    else:
        output_dir = os.path.dirname(input_path)

    if len(sys.argv) >= 3:
        output_dir = sys.argv[2]

    book_id = sys.argv[3] if len(sys.argv) >= 4 else None

    # Validate
    if os.path.isdir(input_path):
        container_path = os.path.join(input_path, 'META-INF', 'container.xml')
        if not os.path.exists(container_path):
            print(f"Error: {input_path} is not a valid EPUB directory")
            print("Expected META-INF/container.xml")
            sys.exit(1)

    # Run normalizer
    normalizer = EpubNormalizer(input_path, output_dir, book_id)
    normalizer.process()


if __name__ == '__main__':
    main()
