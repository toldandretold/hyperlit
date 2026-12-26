"""Digestion — FINAL stage. The last DocPasses, run after AUDIT: flag structure-vs-output
contradictions (StructuralCoverageAssessment), remove ALL spans before the DB (StripStylingSpans),
build the node chunks (GenerateNodeChunks), and sanitize + write the artifacts (SanitizeAndWrite).
Turns the processed soup into nodes.jsonl / footnotes.jsonl / references.json + the report files.
Extracted from process_document.py (the orchestrator now just imports these into DOC_PASSES)."""
import base64
import copy
import json
import os
import re
from urllib.parse import unquote
from bs4 import BeautifulSoup, NavigableString
from PIL import Image as PILImage
from shared.assessment import ASSESSMENT
from shared.refkeys import is_likely_reference
from shared.sanitize import sanitize_html
from shared.pipeline_base import DocPass
from digestion._doc_shared import emit_progress
from digestion.finalize.footnote_display_numbers import align_nodes as align_footnote_display_numbers


def _latex_to_readable(payload):
    """A `<latex>` element's `data-math` payload as readable prose: `88.1\\%` → `88.1%`.

    Not a LaTeX engine — just enough to stop a statistic reading as markup in search results and
    embeddings. Anything it cannot simplify it passes through rather than mangling."""
    t = payload.strip()
    t = re.sub(r'^\$+|\$+$', '', t).strip()                 # $…$ / $$…$$ delimiters
    t = re.sub(r'\\(?:text|mathrm|mathit|mbox)\{([^{}]*)\}', r'\1', t)
    t = re.sub(r'\\[,;:!]|\\quad|\\qquad', ' ', t)          # spacing macros
    t = t.replace(r'\%', '%').replace(r'\$', '$').replace(r'\&', '&').replace(r'\#', '#')
    # Purely typographic macros carry no meaning — drop them. Everything else keeps its NAME
    # (backslash removed): '\Delta t' must not become a bare 't', which would read as a different
    # quantity; 'Delta t' is both honest and searchable.
    t = re.sub(r'\\(?:l?dots|cdots|ldotp|hfill|noindent|displaystyle|left|right)\b', ' ', t)
    t = re.sub(r'\\[,;:!]', ' ', t)
    t = re.sub(r'\\([a-zA-Z]+)', r'\1', t)
    t = t.replace('{', '').replace('}', '')
    t = re.sub(r'\s+', ' ', t)
    t = re.sub(r',(\s*,)+', ',', t)          # a dropped \ldots leaves 'p_1, p_2, , p_n'
    return re.sub(r'\s+([,.;:])', r'\1', t).strip()


# Elements that exist to GROUP block content rather than to be content themselves. A node is a
# paragraph / heading / list / quote / figure — never the wrapper that holds a hundred of them.
_GROUPING_WRAPPERS = {'article', 'section', 'main', 'div', 'header', 'footer', 'body'}
# Seeing one of these as a direct child is the proof that the wrapper is grouping rather than
# being a content unit of its own — `<div class="license"><a><img/></a></div>` has no block child
# and stays ONE node, which is right.
# `img` is here because in this node model a standalone image IS a block: the PDF lane emits
# top-level <img> nodes, and folding them into a <p> would retype every one of them for no gain.
# `li`/`dt`/`dd` likewise — the footnote pass lifts `<li>` definitions OUT of their list to sit at
# the root as nodes of their own ("Unwrapping N traditional footnote items"), and treating those
# as loose inline content merged a document's two footnotes into a single paragraph.
_BLOCK_CHILDREN = {'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'dl', 'blockquote',
                   'pre', 'table', 'figure', 'figcaption', 'hr', 'aside', 'nav', 'img',
                   'li', 'dt', 'dd'} | _GROUPING_WRAPPERS


def _wrap_loose_inline_runs(el, soup):
    """Give every RUN of loose inline content inside `el` a `<p>` of its own.

    Runs, not individual nodes: a wrapper holding `…text… <a>1982</a> , 436). …text…` is ONE
    sentence, and wrapping each text node separately would leave the anchors as bare siblings —
    which then become their own nodes, tearing a paragraph into `<p>He as…` / `<a>1982</a>` /
    `<p>, 436)…` and stripping the citation's class on the way (the node loop deletes `class` from
    the node it is building). Whitespace-only runs are left alone rather than wrapped, or the
    newlines between blocks become empty nodes.
    """
    run = []

    def flush():
        if not run:
            return
        # A run with no text is whitespace or a stray <br> — leave it where it is rather than
        # minting an empty node. (A bare `<a id="x"></a>` link target is likewise left alone; it
        # is already its own node today and moving it would break the anchor.)
        text = ''.join(n.get_text() if hasattr(n, 'get_text') else str(n) for n in run)
        if text.strip():
            holder = soup.new_tag('p')
            run[0].insert_before(holder)
            for n in run:
                holder.append(n.extract())
        run.clear()

    for child in list(el.children):
        if getattr(child, 'name', None) in _BLOCK_CHILDREN:
            flush()
        else:
            run.append(child)
    flush()


def flatten_grouping_wrappers(content_root, soup, max_depth=12):
    """Promote block content out of structural wrappers so each block becomes its own node.

    Node generation takes the DIRECT CHILDREN of the content root, one node each. Every lane that
    produces flat HTML (markdown, PDF-via-markdown, pandoc) satisfies that; a real publisher file
    does not. A Taylor & Francis EPUB is `<article><section id="bodymatter">…100 paragraphs…`, so
    the whole book arrived as TWO nodes of ~60k chars each — and it failed silently, because the
    references still extracted (that scan is recursive) so the import looked healthy. Any
    `<article>`-wrapped HTML import had the same collapse; this is not an EPUB-only bug.

    A wrapper is unwrapped only when it DIRECTLY contains block-level content, so a wrapper that is
    genuinely one unit survives (`<div class="license"><a><img/></a></div>` stays one node). Loose
    inline content is re-homed into paragraphs first — `find_all(recursive=False)` returns Tags
    only, so bare text promoted to the root would be dropped on the floor entirely.
    """
    wrapper_names = sorted(_GROUPING_WRAPPERS)
    unwrapped = 0
    # The root needs the same treatment as any wrapper, and it needed it BEFORE this function
    # existed: `find_all(recursive=False)` returns Tags only, so loose text at the root was
    # silently DROPPED, while a loose `<a>` became a node of its own — 5,654 of them in one real
    # EPUB, each an in-text citation torn out of its sentence and stripped of its class by the
    # node loop. Run it first (for what is already loose) and again after unwrapping.
    _wrap_loose_inline_runs(content_root, soup)
    for _ in range(max_depth):
        targets = [el for el in content_root.find_all(wrapper_names, recursive=False)
                   if any(getattr(c, 'name', None) in _BLOCK_CHILDREN for c in el.children)]
        if not targets:
            break
        for el in targets:
            _wrap_loose_inline_runs(el, soup)
            # The wrapper's own id is a live link target (an EPUB nav points at
            # `#index_bodymatter`) — re-home it INSIDE the first block it contained, the same
            # trick the node loop below uses to preserve a heading's original id. Inserting it at
            # the wrapper's position instead would mint an empty node.
            wrapper_id = el.get('id')
            first_block = next((c for c in el.children
                                if getattr(c, 'name', None) in _BLOCK_CHILDREN), None)
            if wrapper_id and not str(wrapper_id).isdigit() and first_block is not None:
                first_block.insert(0, soup.new_tag('a', id=wrapper_id))
            el.unwrap()
            unwrapped += 1
        # Unwrapping just promoted that wrapper's own loose runs to the root.
        _wrap_loose_inline_runs(content_root, soup)
    if unwrapped:
        print(f"  \U0001F4D0 Flattened {unwrapped} grouping wrapper(s) so block content becomes nodes")
    return unwrapped


def node_plain_text(node):
    """The node's text as a reader would say it — the basis of `plainText`.

    Two reasons this is not `node.get_text(strip=True)`, which is what it used to be:

    1. `<latex data-math="…"></latex>` is an EMPTY element by design (KaTeX renders from the
       attribute), so math contributed ZERO characters — `"… matched the queries.  $88.1\\%$  of
       the posts"` stored as `"… matched the queries.of the posts"`. 13k elements corpus-wide.
    2. `strip=True` strips each text node individually and THEN concatenates, destroying real
       whitespace around inline elements: `queries.  <latex/>  of the` became `queries.of the`,
       `the <em>Journal</em> of X` became `theJournalof X`. ~12.7% of stored nodes are affected.

    The remedy is to keep the document's OWN whitespace (plain `get_text()`, no separator) and
    merely collapse runs. A separator is deliberately NOT used: passing `' '` invents spaces the
    document never had — `(<a>1999</a>)` would become `( 1999 )`, which breaks the very
    `mb_strpos` lookup this is meant to fix. Where the source glues deliberately, as a superscript
    marker does in `capitalism<sup>7</sup>`, staying glued is the faithful rendering.

    `plainText` is not cosmetic: it backs full-text search, embeddings / AI context, and
    BackendHighlightService's `mb_strpos` offset lookup — glued text makes a highlight's anchor
    text unfindable. The stored `content` is untouched (it must keep the LaTeX for KaTeX), so this
    works on a COPY. Mirrors `resources/js/integrity/verifier.ts` textContentCanonical, which
    canonicalises the same elements via `data-math` on the front end."""
    clone = copy.copy(node)
    for el in clone.find_all('latex'):
        raw = el.get('data-math') or ''
        try:
            payload = base64.b64decode(raw).decode('utf-8')
        except Exception:
            payload = raw                      # not base64 — use it as-is rather than dropping it
        readable = _latex_to_readable(payload)
        # Substitute only a short QUANTITY — a percentage, a count, an ordinal. Symbolic maths
        # renders to macro soup ('fracmathdsE(y | y>y^*)', 'p_1, p_2, , p_n') which is pure noise
        # in an FTS index and an embedding, so it keeps contributing nothing, as before. A digit
        # plus a short length is what separates '88.1%' from a display equation. `latex-block` is
        # excluded entirely for the same reason: a standalone equation is never prose.
        if readable and len(readable) <= 32 and re.search(r'\d', readable):
            el.string = readable
    return re.sub(r'\s+', ' ', clone.get_text()).strip()


class StructuralCoverageAssessment(DocPass):
    name = 'structural_coverage'
    description = ('[standard] Flag FALSIFIABLE structure-vs-output contradictions: structure that is clearly '
                  'PRESENT in the document but absent from the OUTPUT. The flagship case — many reference-shaped '
                  'paragraphs exist but almost none were extracted → the reference section was never FOUND '
                  '(its "Bibliography"/"References" header is a styled <p>, not an <h*>, so the scan misses it). '
                  'Routes the fix to heading detection instead of the reference matcher.')
    plain = ('Cross-checks what the document CONTAINS against what conversion PRODUCED. A pile of '
             'reference-shaped paragraphs with ~0 references extracted means the reference list was not '
             'located — usually because its section header is a styled <p>, not a real <h*> heading. This is '
             'the signal that tells a human (or the fix-loop) to look at HEADING DETECTION, not bibliography '
             'matching. Diagnostic only — never changes the conversion output.')

    # Conservative thresholds: only fire on an unmistakable contradiction (avoid noise on small/odd docs).
    MIN_REF_SHAPED = 10          # need a real pile of reference-looking paragraphs
    EXTRACTED_RATIO = 0.1        # ...of which ~none (<=10%) were extracted
    MIN_FN_IN_LIST = 10          # footnote markers inside <li> beyond this = a list/index/nav matched as footnotes

    def apply(self, ctx):
        if ctx.is_stem:          # STEM uses numeric [N] refs, counted differently
            return
        soup = ctx.soup
        if soup is None:
            return
        ref_shaped = sum(1 for p in soup.find_all('p') if is_likely_reference(p))
        extracted = len(ctx.references_data or [])
        if ref_shaped >= self.MIN_REF_SHAPED and extracted <= max(2, ref_shaped * self.EXTRACTED_RATIO):
            ASSESSMENT.record(
                module='structural_coverage',
                # Routes to bibliography.py (the scan that failed to locate the section); _DECOMPOSITION_SIBLINGS
                # pairs it with headingMatching.py (the usual real fix — recognise the styled-<p> section header).
                code_ref='bibliography.py:_find_reference_paragraphs',
                decision='faulty',
                rationale=(f'{ref_shaped} reference-shaped paragraphs are present in the document but only '
                           f'{extracted} were extracted — the reference list was not located. Its header is '
                           f'likely a STYLED <p> (e.g. a bold "BIBLIOGRAPHY"/"REFERENCES"), not an <h*>, so '
                           f'the heading-based scan in _find_reference_paragraphs skips it. Fix where the '
                           f'section HEADER is recognised (heading detection), not the reference matcher.'),
                evidence={'reference_shaped_paragraphs': ref_shaped, 'references_extracted': extracted},
                question='Was the reference list FOUND?',
                considered=[{'option': 'reference section located by its heading',
                             'rejected_because': f'only {extracted} of ~{ref_shaped} reference-shaped paragraphs were extracted',
                             'would_need': 'an <h1>-<h6> (or a recognised styled-<p>) "References"/"Bibliography" '
                                           'heading sitting above the entries'}],
                confidence=0.2,
                node_help=self.plain,
            )
            print(f"⚠️ structural_coverage: {ref_shaped} reference-shaped paragraphs but only {extracted} extracted "
                  f"— reference section likely not recognised (styled-<p> header?)")

        # CONTRADICTION 2: footnote references inside LIST ITEMS. Real footnote markers sit in body <p> text;
        # a pile of them inside <li> means a numbered list / index / nav (e.g. an EPUB page-list) was matched
        # as footnotes (rudolph1981finance: a page-list's page-numbers became 66 false <sup class="footnote-ref">).
        # NavStripper removes TAGGED page-list/landmarks navs upstream; this catches the UNTAGGED variants and
        # routes the fix to footnote DETECTION, not the linker.
        fn_in_list = sum(1 for sup in soup.find_all('sup', class_='footnote-ref') if sup.find_parent('li'))
        if fn_in_list >= self.MIN_FN_IN_LIST:
            ASSESSMENT.record(
                module='structural_coverage',
                code_ref='footnoteMatching.py:ClassPatternFootnoteDetector',
                decision='faulty',
                rationale=(f'{fn_in_list} footnote references are inside <li> list items — real footnote markers '
                           f'live in body <p> text, so this many in lists means a numbered list / index / '
                           f'navigation (e.g. an EPUB page-list of page numbers) was matched as footnotes. Fix '
                           f'in footnote DETECTION (exclude nav/list anchors), not the linker.'),
                evidence={'footnote_refs_in_list_items': fn_in_list},
                question='Are these footnote references real, or list/nav entries?',
                considered=[{'option': 'the in-<li> markers are genuine footnotes',
                             'rejected_because': f'{fn_in_list} footnote refs sit inside list items, not body prose',
                             'would_need': 'the markers to appear in running <p> text, not as bare <li> entries'}],
                confidence=0.2,
                node_help=self.plain,
            )
            print(f"⚠️ structural_coverage: {fn_in_list} footnote refs inside <li> — a list/index/nav matched as "
                  f"footnotes (check footnote detection / nav stripping)")


def _span_role(span):
    """Work out what a styling <span> was FOR, from its class / inline style, so the meaning survives as a
    SEMANTIC tag instead of being flattened: 'i' (italic), 'b' (bold), or None (meaningless → just unwrap).
    Publishers express these as class names ('italic'/'bold'/'sc') or inline CSS.

    NOTE: underline is deliberately NOT promoted to <u>. The app reserves <u> for the HYPERCITE system
    (citation markup), so a publisher underline must flatten to plain text — emitting <u> here would
    collide with hypercites. (Underline is presentational anyway; losing it is harmless.)"""
    blob = (' '.join(span.get('class') or []) + ' ' + (span.get('style') or '')).lower()
    if 'italic' in blob or re.search(r'font-style\s*:\s*italic', blob):
        return 'i'
    if 'bold' in blob or re.search(r'font-weight\s*:\s*(bold|[6-9]00)', blob):
        return 'b'
    return None


def _unwrap_spans(soup):
    """Remove EVERY <span> so none reach the DB, but DON'T lose meaning:
      • a styling span we can read (class/style says italic/bold) → the semantic tag <i>/<b>
        (so an italicised title stays italic instead of going flat; underline is NOT promoted — see _span_role);
      • a span carrying an id is an anchor target (page/CFI/bib markers) → an empty <a id> jump-target is
        left in its place (internal links still resolve);
      • anything else → unwrapped to plain text.
    Returns (removed, promoted)."""
    removed = promoted = 0
    for span in list(soup.find_all('span')):
        sid = span.get('id')
        if sid:
            anchor = soup.new_tag('a')          # preserve the anchor target as an empty <a> (not a <span>)
            anchor['id'] = sid
            span.insert_before(anchor)
            del span['id']
        role = _span_role(span)
        if role:
            span.name = role                     # <span class="italic">…</span> → <i>…</i>
            span.attrs = {}                      # the tag now carries the meaning; class/style are noise
            promoted += 1
        else:
            span.unwrap()                        # drop the <span> tag, keep its text content
        removed += 1
    return removed, promoted


def _strip_spans_html(html):
    """Same, for an HTML STRING (footnote / reference content captured as a string before this pass)."""
    if not html or '<span' not in html:
        return html
    frag = BeautifulSoup(html, 'html.parser')
    _unwrap_spans(frag)
    return str(frag)


class StripStylingSpans(DocPass):
    name = 'strip_styling_spans'
    description = ('[always] FINAL span removal — unwrap every <span> (keeping its text) so NONE reach the '
                  'database, across ALL of it: node content AND footnote / reference content. In our pipeline '
                  'spans are styling-only; left in they fragment text and break downstream consumers (e.g. a '
                  'heading whose text sits inside <span>s never shows in the table of contents). Runs LAST in '
                  'the SHARED backend, AFTER all detection/linking that might key on span styling, so EPUB / '
                  'PDF / HTML / DOCX are ALL covered in one place. (EPUB has an earlier SpanUnwrapper, but it '
                  'only catches calibre/class-less spans; this is the universal guarantee.) id-bearing spans '
                  'are kept — they are anchor link targets.')
    plain = ('Removes ALL <span>s at the very end so none reach the DB — node, footnote AND reference content. '
             'But preserves meaning: a span we can read as italic/bold becomes <i>/<b>, and an id-bearing span '
             'becomes an empty <a> anchor; the rest unwrap to plain text. (Underline is NOT promoted — <u> is '
             'reserved for the hypercite system.) Spans fragment text / break the TOC. Universal backend.')

    def apply(self, ctx):
        soup = ctx.soup
        if soup is None:
            return
        stripped, promoted = _unwrap_spans(soup)                         # node content (the main body)
        # footnote + reference content are captured as HTML STRINGS earlier (before this pass), then
        # serialized by SanitizeAndWrite from ctx — strip those too so sub-books / bibliography are clean.
        for bucket in (ctx.footnotes_data, ctx.all_footnotes_data, ctx.references_data):
            for item in (bucket or []):
                if isinstance(item, dict) and item.get('content'):
                    item['content'] = _strip_spans_html(item['content'])
        if stripped:
            print(f"🧹 Removed {stripped} <span>(s) from node content "
                  f"({promoted} promoted to <i>/<b>/<u>, rest unwrapped) — none reach the database")
        return {'spans_stripped': stripped, 'spans_promoted': promoted}


class GenerateNodeChunks(DocPass):
    name = 'generate_node_chunks'
    description = 'PASS 3 — walk the body into node chunks (numeric ids, extracted refs/footnotes, images).'

    def apply(self, ctx):
        soup = ctx.soup
        output_dir = ctx.output_dir
        book_id = ctx.book_id
        # ====================================================================
        # PASS 3: GENERATE FINAL JSON OUTPUT
        # ====================================================================
        emit_progress(78, "doc_json_gen", "Building node chunks")
        print("\n--- PASS 3: Generating Final JSON Output ---")
        # Use the passed book_id parameter instead of generating a new one
        node_chunks_data = []
        start_line_counter = 0
        CHUNK_SIZE = 50
        content_root = soup.body if soup.body else soup

        # One node per direct child — so the block content has to BE a direct child.
        flatten_grouping_wrappers(content_root, soup)

        # Rewrite bare image src to servable route path: img-1.jpeg → /{book_id}/media/img-1.jpeg
        # Also inject width/height from file on disk to prevent layout shift
        media_prefix = f'/{book_id}/media/'
        for img_tag in content_root.find_all('img'):
            src = img_tag.get('src', '')
            if not src:
                continue
            if not src.startswith('/') and not src.startswith('http'):
                filename = src
                rewrite = True
            elif src.startswith(media_prefix):
                # Already absolutised by an upstream lane (ar5iv, vibeConverter,
                # article harvester) — still inject dims, never rewrite src.
                filename = src[len(media_prefix):]
                rewrite = False
            else:
                continue
            if not img_tag.get('width') or not img_tag.get('height'):
                img_path = os.path.join(output_dir, 'media', filename)
                try:
                    with PILImage.open(img_path) as pil_img:
                        w, h = pil_img.size
                        img_tag['width'] = str(w)
                        img_tag['height'] = str(h)
                except Exception:
                    pass  # image missing or unreadable (e.g. SVG) — skip silently
            if rewrite:
                img_tag['src'] = f'{media_prefix}{src}'

        # Every id an in-page link points at. A block's own id is overwritten with its node number
        # below, so one that something LINKS to is kept as an anchor inside it — not only on headings.
        # A stitched page's link target is its first printing block (`p004_page-top`), and for four of
        # the Letters of Marx and Engels: 1840 that block is a paragraph: the contents' links to those
        # letters landed nowhere.
        linked_ids = {a['href'][1:] for a in content_root.find_all('a', href=True)
                      if a['href'].startswith('#') and len(a['href']) > 1}

        for node in content_root.find_all(recursive=False):
            if isinstance(node, NavigableString) and not node.strip(): continue
            start_line_counter += 1
            chunk_id = (start_line_counter - 1) // CHUNK_SIZE
            node_key = f"{book_id}_{start_line_counter}"

            # Store original ID if it exists (for anchor preservation)
            original_id = node.get('id') if node.has_attr('id') else None

            # Remove ALL class attributes from the node and its children to clean up EPUB styling
            if node.has_attr('class'):
                del node['class']

            # Also remove class attributes from all nested elements EXCEPT functional classes
            preserved_classes = {'in-text-citation', 'footnote-ref', 'bib-entry', 'pageNumber'}
            for nested_element in node.find_all():
                if nested_element.has_attr('class'):
                    # Keep only functional classes, remove styling classes
                    element_classes = nested_element.get('class', [])
                    if isinstance(element_classes, str):
                        element_classes = element_classes.split()
                    functional_classes = [c for c in element_classes if c in preserved_classes]
                    if functional_classes:
                        nested_element['class'] = functional_classes
                    else:
                        del nested_element['class']

            # FORCE all elements to get numerical IDs (overwrite any existing non-numerical IDs)

            node['id'] = start_line_counter

            # Only the TOP-LEVEL node owns an id. Strip phantom ids off any
            # DESCENDANTS: upstream passes (preprocess_html, EPUB heading
            # numbering, etc.) can stamp sequential numeric ids on <p>/<div>/
            # <button> nested inside wrappers like <figure>/<a>. Left in place,
            # the editor bolts a data-node-id onto each at save time, creating a
            # ghost node that shadows the real one — so e.g. deleting a broken
            # image targets the ghost and the real node is never updated (the
            # image returns on refresh). Meaningful ids (FnXXX, bib anchors,
            # hypercite_…) are non-numeric and survive.
            for descendant in node.find_all(True):
                desc_id = descendant.get('id')
                if desc_id and str(desc_id).isdigit():
                    del descendant['id']
                if descendant.has_attr('data-node-id'):
                    del descendant['data-node-id']


            # For specific element types, preserve the original ID as an anchor for backwards compatibility
            if original_id and (
                (node.name == 'li' and node.find('a', attrs={'fn-count-id': True})) or
                (node.name == 'p' and node.find('a', class_='bib-entry')) or
                (node.name and node.name.startswith('h')) or
                (original_id in linked_ids and node.name not in ('hr', 'br', 'img'))
            ):
                # Only add anchor if original_id was not already numerical
                if not original_id.isdigit():
                    original_anchor = soup.new_tag('a', id=original_id)
                    node.insert(0, original_anchor)

            references_in_node = []
            for a in node.find_all('a', class_='in-text-citation'):
                data_refs = a.get('data-refs')
                if data_refs:
                    references_in_node.extend(data_refs.split(','))
                else:
                    references_in_node.append(a['href'].lstrip('#'))
            # Extract footnote IDs and markers from sup elements
            # Store as objects {id, marker} to support non-numeric markers (*, 23a, etc.)
            # This enables dynamic renumbering for numeric footnotes while preserving symbolic markers
            footnotes_in_node = []
            for sup in node.find_all('sup'):
                # Get marker from fn-count-id attribute
                marker = sup.get('fn-count-id', '')
                # New format: sup has id directly and class="footnote-ref"
                if sup.get('class') and 'footnote-ref' in sup.get('class', []):
                    footnote_id = sup.get('id', '')
                    if footnote_id:
                        footnotes_in_node.append({'id': footnote_id, 'marker': marker})
                else:
                    # Old format: anchor inside sup with class="footnote-ref"
                    fn_link = sup.find('a', class_='footnote-ref')
                    if fn_link and fn_link.get('href'):
                        footnote_id = fn_link['href'].lstrip('#')
                        if footnote_id:
                            footnotes_in_node.append({'id': footnote_id, 'marker': marker})
            node_object = {
                "id": node_key, "book": book_id, "chunk_id": chunk_id,
                "startLine": start_line_counter, "content": str(node),
                "references": references_in_node, "footnotes": footnotes_in_node,
                "hypercites": [], "hyperlights": [],
                "plainText": node_plain_text(node),
                "type": node.name if hasattr(node, 'name') else 'p'
            }
            node_chunks_data.append(node_object)

        # Store the numbers the reader's browser will compute (reference order), or every
        # reader renumbers this book on load and tries to sync it. One rule, three
        # implementations: see footnote_display_numbers.py.
        aligned = align_footnote_display_numbers(
            node_chunks_data,
            plain_text_of=lambda html: node_plain_text(BeautifulSoup(html, 'html.parser')),
        )
        if aligned:
            print(f"  \U0001F522 Aligned footnote numbers to reference order in {aligned} node(s)")

        ctx.node_chunks_data = node_chunks_data


_INTERNAL_LINK_RE = re.compile(r'<a\b([^>]*)>(.*?)</a>', re.S)
_HREF_FRAGMENT_RE = re.compile(r'''\bhref\s*=\s*["']#([^"']*)["']''')
_ID_ATTR_RE = re.compile(r'''<[^>]*?\s(?:id|name)\s*=\s*["']([^"']+)["']''')
_KEEP_ID_RE = re.compile(r'''\s(id|name)\s*=\s*["']([^"']+)["']''')
# Links the reader resolves itself rather than by scrolling to an id in the book: a citation opens its
# bibliography entry (its own checks own a citation that lands nowhere — compare_citation_anchors),
# a hypercite / hyperlight / footnote id opens a popup or another book.
_SELF_RESOLVING_TARGET_RE = re.compile(r'^(?:Fn|hypercite_|HL_)')


def _plain(html):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', '', html)).strip()


class UnlinkDeadInternalLinks(DocPass):
    name = 'unlink_dead_internal_links'
    description = ('Unlink every in-page link (href="#…") whose target is in no node, footnote or reference of '
                   'the finished book: keep its text, drop the link, record it in dead_links.json.')
    plain = ('A link that goes nowhere is worse than no link: the reader clicks "[1]" or a contents line and '
             'nothing happens. Whatever the source meant by it, if its landing spot did not survive conversion '
             'the words stay and the link goes. Each one is written to dead_links.json, so the conversion lint '
             'still lists it — an unlinked "[1]" is usually a note the converter failed to match, and hiding '
             'the symptom must not hide the defect. Universal backend: every lane.')

    def apply(self, ctx):
        nodes = ctx.node_chunks_data or []
        footnotes = ctx.footnotes_data or []
        references = ctx.references_data or []
        targets = set()
        for n in nodes:
            targets.update(_ID_ATTR_RE.findall(n.get('content') or ''))
        for bucket, key in ((footnotes, 'footnoteId'), (references, 'referenceId')):
            for item in bucket:
                if not isinstance(item, dict):
                    continue
                if item.get(key):
                    targets.add(str(item[key]))
                targets.update(_ID_ATTR_RE.findall(item.get('content') or ''))

        dead = []

        def unlink(html, where):
            def repl(m):
                attrs, inner = m.group(1), m.group(2)
                h = _HREF_FRAGMENT_RE.search(attrs)
                if not h or 'citation' in attrs or 'hypercite' in attrs or 'footnote-ref' in attrs:
                    return m.group(0)
                target = h.group(1)
                if (target in targets or unquote(target) in targets
                        or _SELF_RESOLVING_TARGET_RE.match(target) or not target):
                    return m.group(0)
                dead.append({**where, 'target': target, 'label': _plain(inner)[:80]})
                # The link's OWN id may be something else's landing spot (a note's back-link carries
                # the note's id): keep it as an empty anchor in front of the words.
                keep = ''.join(f' {k}="{v}"' for k, v in _KEEP_ID_RE.findall(attrs))
                return (f'<a{keep}></a>' if keep else '') + inner
            return _INTERNAL_LINK_RE.sub(repl, html)

        # Footnote markers name the node that carries them, so a dead link inside a note can be located.
        marker_line = {}
        for n in nodes:
            for fn in n.get('footnotes') or []:
                if isinstance(fn, dict) and fn.get('id'):
                    marker_line.setdefault(fn['id'], n.get('startLine'))
        for n in nodes:
            html = n.get('content') or ''
            if 'href' in html:
                before = len(dead)
                n['content'] = unlink(html, {'in': 'node', 'startLine': n.get('startLine'), 'context': ''})
                for row in dead[before:]:
                    row['context'] = _plain(html)[:200]
        for f in footnotes:
            html = f.get('content') if isinstance(f, dict) else None
            if html and 'href' in html:
                before = len(dead)
                f['content'] = unlink(html, {'in': 'footnote', 'footnoteId': f.get('footnoteId'),
                                             'startLine': marker_line.get(f.get('footnoteId')), 'context': ''})
                for row in dead[before:]:
                    row['context'] = _plain(html)[:200]

        if ctx.output_dir:
            os.makedirs(ctx.output_dir, exist_ok=True)
            with open(os.path.join(ctx.output_dir, 'dead_links.json'), 'w', encoding='utf-8') as fh:
                json.dump(dead, fh, ensure_ascii=False)
        if dead:
            print(f"🔗 Unlinked {len(dead)} in-page link(s) whose target is not in the book (text kept; "
                  f"listed in dead_links.json)")
        return {'dead_links_unlinked': len(dead)}


class SanitizeAndWrite(DocPass):
    name = 'sanitize_and_write'
    description = 'Sanitize all HTML + write references.json / footnotes.jsonl / nodes.jsonl + dump the assessment.'

    def apply(self, ctx):
        output_dir = ctx.output_dir
        node_chunks_data = ctx.node_chunks_data
        references_data = ctx.references_data
        footnotes_data = ctx.footnotes_data

        emit_progress(80, "doc_sanitize", "Sanitizing output")
        print("\n--- Sanitizing and writing JSON output files ---")
        os.makedirs(output_dir, exist_ok=True)

        # Security: Sanitize all HTML content before writing to JSON
        sanitized_references = [
            {"referenceId": r.get("referenceId", ""), "content": sanitize_html(r.get("content", ""))}
            for r in references_data
        ]
        sanitized_footnotes = [
            {"footnoteId": f.get("footnoteId", ""), "content": sanitize_html(f.get("content", ""))}
            for f in footnotes_data
        ]
        total_nodes = len(node_chunks_data)
        sanitized_nodes = []
        for i, node in enumerate(node_chunks_data):
            sanitized_node = node.copy()
            sanitized_node["content"] = sanitize_html(node.get("content", ""))
            sanitized_nodes.append(sanitized_node)
            if (i + 1) % 5000 == 0:
                emit_progress(80 + int((i / total_nodes) * 4), "doc_sanitize", f"Sanitized {i + 1} / {total_nodes} nodes")

        emit_progress(84, "doc_json_write", "Writing output files")

        # Preserve a populated references.json written by an upstream step in the same
        # run (e.g. ar5iv_preprocessor.py translates LaTeXML bibitems into Hyperlit's
        # bib shape before process_document.py runs). Only fall back to our own
        # extracted references when no usable file already exists. The import pipeline
        # deletes references.json at the start of every import/reconvert, so a file
        # present here was written deliberately this run. Mirrors the guard the legacy
        # html_footnote_processor.py applied on the old HTML path.
        references_path = os.path.join(output_dir, 'references.json')
        existing_refs = None
        if os.path.exists(references_path):
            try:
                with open(references_path, 'r', encoding='utf-8') as f:
                    existing_refs = json.load(f)
            except Exception:
                existing_refs = None
        if isinstance(existing_refs, list) and existing_refs:
            print(f"Keeping existing references.json with {len(existing_refs)} entries")
        else:
            with open(references_path, 'w', encoding='utf-8') as f:
                json.dump(sanitized_references, f, ensure_ascii=False)
            print(f"Successfully created {references_path}")

        # Write footnotes as JSONL for memory-efficient PHP streaming
        footnotes_path = os.path.join(output_dir, 'footnotes.jsonl')
        with open(footnotes_path, 'w', encoding='utf-8') as f:
            for fn in sanitized_footnotes:
                f.write(json.dumps(fn, ensure_ascii=False) + '\n')
        print(f"Successfully created {footnotes_path}")

        # Write nodes as JSONL (one JSON object per line) for memory-efficient PHP streaming
        nodes_path = os.path.join(output_dir, 'nodes.jsonl')
        with open(nodes_path, 'w', encoding='utf-8') as f:
            for node in sanitized_nodes:
                f.write(json.dumps(node, ensure_ascii=False) + '\n')
        print(f"Successfully created {nodes_path}")
        emit_progress(85, "doc_json_written", f"Written {len(sanitized_nodes)} nodes, {len(sanitized_footnotes)} footnotes, {len(sanitized_references)} references")

        # Decision-trace: what the pipeline decided, in which module, and why.
        ASSESSMENT.dump(output_dir)
        print(f"Successfully created {os.path.join(output_dir, 'assessment.json')} ({len(ASSESSMENT.records)} records)")
