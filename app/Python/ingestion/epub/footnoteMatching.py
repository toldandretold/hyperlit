"""Phase 2 — footnote matching. The run-all detector fan: every detector runs; any whose
markup is present fires and contributes footnotes (deduped by id; multiple can fire;
HeuristicFootnoteDetector is the fallback). FootnoteConverter then renders the detected
notes into Hyperlit's canonical format + links them. See EpubNormalizer._DETECTOR_NEEDS
for the exact markup each looks for."""
import os
import re
import time
import random
import string
import json
from bs4 import BeautifulSoup, NavigableString, Tag
import bleach
from ingestion.epub.epub_base import EpubTransform
from digestion.footnoteLinking.footnote_link_rules import link_epub_footnotes


class Epub3SemanticFootnoteDetector(EpubTransform):
    """
    Detects footnotes using EPUB3 epub:type semantic attributes.

    This is the W3C standard way - most reliable when present.
    Looks for epub:type="footnote", epub:type="endnote", epub:type="noteref"

    Reference: https://www.w3.org/TR/epub-ssv-11/
    """

    name = "Epub3SemanticFootnoteDetector"
    description = "Detect footnotes via epub:type attributes (W3C EPUB3 spec)"
    plain = ('EPUB3\'s W3C-standard scheme: elements tagged epub:type="footnote" / "noteref". The '
             'cleanest, most reliable signal — present in well-made modern EPUBs; runs first.')

    def detect(self, soup) -> bool:
        return bool(soup.find(attrs={'epub:type': True}))

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []

        for elem in soup.find_all(attrs={'epub:type': True}):
            epub_type = elem.get('epub:type', '').lower()

            # Footnote/endnote definitions
            if any(t in epub_type for t in ['footnote', 'endnote', 'note']) and 'noteref' not in epub_type:
                elem_id = elem.get('id', '')
                if elem_id:
                    footnotes.append({
                        'id': elem_id,
                        'element': elem,
                        'type': 'endnote' if 'endnote' in epub_type else 'footnote',
                        'strategy': 'epub3_semantic'
                    })
                    log(f"    Found {footnotes[-1]['type']} (epub:type): id={elem_id}")

            # Note references
            elif 'noteref' in epub_type:
                href = elem.get('href', '')
                if href.startswith('#'):
                    noterefs.append({
                        'element': elem,
                        'target_id': href[1:],
                        'original_marker': elem.get_text(strip=True),
                        'strategy': 'epub3_semantic'
                    })

        return {'footnotes': footnotes, 'noterefs': noterefs}


class AriaRoleFootnoteDetector(EpubTransform):
    """
    Detects footnotes using ARIA role attributes.

    Looks for role="doc-footnote", role="doc-endnote", role="doc-noteref"
    """

    name = "AriaRoleFootnoteDetector"
    description = "Detect footnotes via ARIA role attributes"
    plain = ('Accessibility-tagged footnotes: role="doc-footnote" / "doc-noteref" ARIA attributes. '
             'Common in EPUBs built for screen-readers; nearly as reliable as the epub:type scheme.')

    def detect(self, soup) -> bool:
        return bool(soup.find(attrs={'role': re.compile(r'^doc-(foot|end)?note')}))

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []

        for elem in soup.find_all(attrs={'role': True}):
            role = elem.get('role', '').lower()

            if role in ['doc-footnote', 'doc-endnote']:
                elem_id = elem.get('id', '')
                if elem_id:
                    footnotes.append({
                        'id': elem_id,
                        'element': elem,
                        'type': 'endnote' if 'endnote' in role else 'footnote',
                        'strategy': 'aria_role'
                    })
                    log(f"    Found {footnotes[-1]['type']} (role): id={elem_id}")

            elif role == 'doc-noteref':
                href = elem.get('href', '')
                if href.startswith('#'):
                    noterefs.append({
                        'element': elem,
                        'target_id': href[1:],
                        'original_marker': elem.get_text(strip=True),
                        'strategy': 'aria_role'
                    })

        return {'footnotes': footnotes, 'noterefs': noterefs}


# A note marker as printed: a number, a lone letter, a short roman numeral, a star/dagger run — bare,
# bracketed or followed by a dot. Anything else (a person's NAME) is a word link.
_NOTE_MARKER_TEXT_RE = re.compile(
    r'^[\[\(]?\s*(?:\d{1,4}[a-z]?|\d{1,3}[*†‡]{1,3}|[a-z]|(?:aa|bb|cc|dd|ee|ff|gg|hh|ii|jj|kk|ll|mm|nn|oo|pp|qq|rr|ss|tt|uu|vv|ww|xx|yy|zz)|[ivxlc]{1,6}|[*†‡§¶#]+\d*)\s*[\]\)]?\.?$', re.I)


def _inbound_texts(soup):
    """fragment id -> [text of every in-document link pointing at it]."""
    out = {}
    for a in soup.find_all('a', href=True):
        href = a['href']
        if '#' in href:
            out.setdefault(href.split('#', 1)[1], []).append(a.get_text(strip=True))
    return out


def _bracketed(a_tag) -> bool:
    """`[` printed right before the link and `]` right after it."""
    prev, nxt = a_tag.previous_sibling, a_tag.next_sibling
    return (isinstance(prev, NavigableString) and str(prev).rstrip().endswith('[')
            and isinstance(nxt, NavigableString) and str(nxt).lstrip().startswith(']'))


def _drop_printed_brackets(a_tag):
    """Remove the `[` / `]` printed around a link that has just been confirmed as a note marker."""
    prev, nxt = a_tag.previous_sibling, a_tag.next_sibling
    if isinstance(prev, NavigableString) and isinstance(nxt, NavigableString):
        p, n = str(prev), str(nxt)
        if p.rstrip().endswith('[') and n.lstrip().startswith(']'):
            cut = p.rstrip()
            prev.replace_with(NavigableString(cut[:-1] + p[len(cut):]))
            lead = len(n) - len(n.lstrip())
            nxt.replace_with(NavigableString(n[:lead] + n.lstrip()[1:]))


_REFERENCE_SECTION_RE = re.compile(r'^(?:references|bibliography|works cited|literature cited|sources|reference list)\s*:?$', re.I)


def _text_after_in(block, target) -> bool:
    """Does `block` print anything after `target`?"""
    seen = False
    for node in block.descendants:
        if node is target:
            seen = True
        elif seen and isinstance(node, NavigableString) and node.strip() and target not in node.parents:
            return True
    return False


def _text_before_in(block, target) -> bool:
    """Does `block` print anything before `target`?"""
    for node in block.descendants:
        if node is target:
            return False
        if isinstance(node, NavigableString) and node.strip():
            return True
    return False


def _is_glossary_entry(anchor_ids, inbound) -> bool:
    """A note-classed block whose anchors are reached ONLY by name links is a glossary entry, not a
    footnote. Trotsky's The War and the International (marxists.org) prints a "Glossary of Names" as
    `<p class="endnote"><strong><a id="bkerensky" href="#fkerensky">Kerensky</a>, Alexander
    (1881–1970):</strong> …` with the body's "Alexander <a href="#bkerensky">Kerensky</a>" pointing at
    it. Taken as footnotes, all 18 entries were orphaned (a name is never converted into a marker)
    and their targets vanished, so 95 name links went dead. Left as text, the name stays a working
    link to the printed entry. Refuses when ANY inbound link is marker-shaped, or nothing links in."""
    # An EMPTY link prints nothing, so it is no marker either way: the glossary's own
    # `<a href="#fobrenovich" id="bobrenovich"></a><strong>Obrenovich:</strong>` points back at a
    # name link inside the Karageorgevitch entry, and counting it made that entry a "note" — its
    # name became a marker "[Karageorgevitch]" and "(See Karageorgevitch)" lost its word.
    texts = [t for i in anchor_ids for t in inbound.get(i, []) if t]
    if not texts:
        return False
    return all(not _NOTE_MARKER_TEXT_RE.match(t) and len(re.sub(r'\W', '', t)) >= 3 for t in texts)


class ClassPatternFootnoteDetector(EpubTransform):
    """
    Detects footnotes by CSS class name patterns.

    Looks for classes like "footnote", "endnote", "fn1", "noteref", etc.
    """

    name = "ClassPatternFootnoteDetector"
    description = "Detect footnotes via CSS class patterns"
    plain = ('Footnotes identified by CSS class NAMES containing footnote / endnote / fn. The most '
             'common publisher scheme, but broad — so it runs AFTER the precise semantic/ARIA ones to '
             'avoid grabbing the wrong elements.')

    FOOTNOTE_PATTERNS = [
        r'\bfootnotes?\d*\b', r'\bfoot-notes?\d*\b', r'\bfn\d*\b',
        r'\bendnotes?\d*\b', r'\bend-notes?\d*\b', r'\ben\d*\b',
        r'\bnotes?\d*\b', r'\bannotations?\b'
    ]

    NOTEREF_PATTERNS = [
        r'\bnoteref\b', r'\bfootnote-ref\b', r'\bfnref\b',
        r'\bendnoteref\b', r'\bendnote-ref\b'
    ]

    def detect(self, soup) -> bool:
        for elem in soup.find_all(['aside', 'div', 'section', 'p', 'li', 'a', 'ol', 'ul']):
            class_str = ' '.join(elem.get('class', []))
            if any(re.search(p, class_str, re.I) for p in self.FOOTNOTE_PATTERNS + self.NOTEREF_PATTERNS):
                return True
        return False

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []
        seen_ids = set()
        inbound = _inbound_texts(soup)

        # First, handle list containers (<ol class="footnotes">, <ul class="footnotes">)
        # These contain <li> children where the footnote ID is on a child <a> tag
        for list_elem in soup.find_all(['ol', 'ul']):
            class_str = ' '.join(list_elem.get('class', []))
            if any(re.search(p, class_str, re.I) for p in self.FOOTNOTE_PATTERNS):
                log(f"    Found footnotes list container: <{list_elem.name} class=\"{class_str}\">")
                # Process each <li> child as a potential footnote
                for li in list_elem.find_all('li', recursive=False):
                    # The footnote ID is typically on a child <a> tag, not the <li> itself
                    # Pattern: <li><p class="NTX"><a id="front1_fm7-1">1</a>. Content...</p></li>
                    for child_a in li.find_all('a', id=True):
                        child_id = child_a.get('id', '')
                        if child_id and child_id not in seen_ids:
                            seen_ids.add(child_id)
                            footnotes.append({
                                'id': child_id,
                                'element': li,  # Use <li> as the footnote element
                                'type': 'footnote',
                                'strategy': 'class_pattern_list_item'
                            })
                            log(f"    Found footnote (list item): id={child_id}")

        def _is_note_class(el):
            cs = ' '.join(el.get('class', []))
            return bool(cs) and any(re.search(p, cs, re.I) for p in self.FOOTNOTE_PATTERNS)

        for elem in soup.find_all(['aside', 'div', 'section', 'p', 'li']):
            if _is_note_class(elem):
                # A WRAPPER around the note entries is not itself a note. Loving Justice
                # (NYU Press) nests each chapter's notes as
                #     <div class="notes"><div class="endnote"><p><a id="en1" …>1</a> …</p></div> …
                # and "notes" matches \bnotes?\b, so the wrapper — first in document order —
                # claimed EVERY child anchor id, each registered against the whole wrapper;
                # the real <div class="endnote"> entries then found their ids already seen.
                # 614 notes came out as 7 (one blob per chapter). An element holding two or
                # more note-class descendants that each carry an anchor id is a container:
                # skip it and let the entries register. (One nested note — a
                # <div class="footnote"><p class="fn"> pair — keeps the outer element, so a
                # multi-paragraph note keeps all its paragraphs.)
                inner = [d for d in elem.find_all(['aside', 'div', 'section', 'p', 'li'])
                         if _is_note_class(d) and (d.get('id') or d.find('a', id=True))]
                # Same for a whole NOTES SECTION: PubPub's <section id="footnotes" class="pub-notes">
                # holds an <h1>Footnotes</h1> and an <ol> of entries; registered as one "note", it was
                # linked from the ToC's "Footnotes" entry — a wrong link, and the only one that book got.
                is_section = elem.name in ('section', 'div', 'aside') and (
                    elem.find(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']) is not None
                    or any(len(lst.find_all('li', recursive=False)) >= 2 for lst in elem.find_all(['ol', 'ul'])))
                if len(inner) >= 2 or is_section:
                    log(f"    Skipping note container <{elem.name} class=\"{' '.join(elem.get('class', []))}\">"
                        f" ({len(inner)} note entries inside)")
                    continue
                elem_id = elem.get('id', '')

                # A footnote definition is ONE element — register it once. Prefer the
                # element's child anchor id(s) as the linkable target: in the very common
                # publisher pattern
                #     <p class="footnote" id="ORI0000971"><a id="fnN" href="#refN">N</a>. …</p>
                # the in-text marker's href points at the CHILD anchor (fnN), while the
                # element's own id is just the publisher's internal handle that nothing
                # references. Registering BOTH ids made every such note a DUPLICATE
                # definition (same <p>), of which only the child-anchor copy could win the
                # marker — the other was orphaned (edward2016orientalism: 835 "defs" for
                # 414 real notes, 414/835 matched). So register child-anchor id(s) when
                # present, else fall back to the element's own id.
                child_anchor_ids = [a.get('id', '') for a in elem.find_all('a', id=True)
                                    if a.get('id', '')]
                # A REFERENCE LIST styled with the notes' class: Luxemburg's Marxist Theory and the
                # Proletariat prints `<h2>References</h2><p class="endnote"><a id="Engels1886">Engels,
                # Friedrich. 1886. Ludwig Feuerbach…</a></p>`, cited in the body as "Engels (<a
                # href="#Engels1886">1886</a>)". Taken as notes, the uncited entry was an orphan and
                # the citation's year was deleted as a stray link.
                section = elem.find_previous(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])
                if section is not None and _REFERENCE_SECTION_RE.match(section.get_text(' ', strip=True)):
                    continue
                if child_anchor_ids and _is_glossary_entry(child_anchor_ids, inbound):
                    log(f"    Skipping glossary entry <{elem.name} class=\"{' '.join(elem.get('class', []))}\">"
                        f" (reached only by name links, e.g. id={child_anchor_ids[0]})")
                    # Marked, so the bibliography scan never reads "Name, First (1871–1919): …" as a reference.
                    elem['role'] = 'doc-glossary'
                    continue
                # A LINK standing inside the note's text is a reference out of it, not the note's
                # address. Two marxists.org shapes: note 9 of Trotsky's The War and the International
                # runs "…in the words of <a id="fmoltke" href="#bmoltke">Moltke</a>, Chief of Staff…"
                # — registered as an alias of note 9, the glossary's link back to it read as that
                # note's backlink and was deleted, and the glossary entry lost its name ("<strong>,
                # Helmuth von, General…"); and Walters' Foreword cites sub-notes from inside a note
                # (`…Yuryev <a id="bk04a" href="#fw04a">[4a]</a>, and…`), so a CONTINUATION paragraph
                # holding only such a marker became a note of its own that nothing cites (three
                # orphans). The address is an anchor with no link of its own, or the one that OPENS
                # the block; a block whose every anchor is a mid-text link registers nothing.
                # …and an EMPTY anchor that closes the block, prose before it and nothing after, is the
                # NEXT note's address: Left-Wing Communism ends note 32 with `…p. 395). <a id="p008-f33">
                # </a></p>` and prints note 33 in the following paragraph. Registered here, marker [33]
                # opened note 32's text. Pattern 7 of the heuristic detector takes that anchor as one
                # standing before its note.
                addresses = [a.get('id') for a in elem.find_all('a', id=True)
                             if a.get('id') and (not a.get('href') or not _text_before_in(elem, a))
                             and not (not a.get('href') and not a.get_text(strip=True)
                                      and _text_before_in(elem, a) and not _text_after_in(elem, a))]
                if child_anchor_ids and not addresses:
                    continue
                child_anchor_ids = addresses
                if child_anchor_ids:
                    for child_id in child_anchor_ids:
                        if child_id not in seen_ids:
                            seen_ids.add(child_id)
                            footnotes.append({
                                'id': child_id,
                                'element': elem,  # Use parent as the footnote element
                                'type': 'footnote',
                                'strategy': 'class_pattern_child_anchor'
                            })
                            log(f"    Found footnote (class, child anchor): id={child_id}")
                elif elem_id and elem_id not in seen_ids:
                    seen_ids.add(elem_id)
                    footnotes.append({
                        'id': elem_id,
                        'element': elem,
                        'type': 'footnote',
                        'strategy': 'class_pattern'
                    })
                    log(f"    Found footnote (class): id={elem_id}")

        for elem in soup.find_all('a'):
            class_str = ' '.join(elem.get('class', []))
            if any(re.search(p, class_str, re.I) for p in self.NOTEREF_PATTERNS):
                href = elem.get('href', '')
                if href.startswith('#'):
                    noterefs.append({
                        'element': elem,
                        'target_id': href[1:],
                        'original_marker': elem.get_text(strip=True),
                        'strategy': 'class_pattern'
                    })

        return {'footnotes': footnotes, 'noterefs': noterefs}


class PubPubInlineNoteFootnoteDetector(EpubTransform):
    """
    PubPub (KFG's open-access publishing platform) EPUB exports.

    The in-text marker is a bare span with no link, carrying a COPY of its note:
        <span id="dl62oxpcap" class="footnote" data-node-type="footnote"
              data-value="&lt;p&gt;A thought-experiment …&lt;/p&gt;">2</span>
    and the notes are an ordered list at the end whose back-links point at ids that do not exist:
        <section id="footnotes" class="pub-notes"><ol>
          <li><p><span id="fn-1-bottom">…</span></p><p>A thought-experiment …</p>
              <p><a href="#fn-1-inline" class="return-link">↩︎</a></p></li> …

    Nothing addresses anything, so no other detector can link them (Deconstructing Legal Text:
    1 of 126 notes, and that one was the whole section, linked from the ToC). Pairing: marker i
    takes list entry i when their TEXTS agree (data-value vs the entry), else the one entry whose
    text alone matches it, else nothing. Order alone is not trusted — legal notes repeat "Id." and
    "supra" constantly, which is also why text alone is not trusted either.
    """

    name = "PubPubInlineNoteFootnoteDetector"
    description = "Detect PubPub data-value note spans and pair them with the notes list"
    plain = ('PubPub exports: the in-text marker is a <span class="footnote" data-value="…"> carrying a copy '
             'of its note, and the notes are an end list with no working links. Paired by order AND text.')

    _BOTTOM_RE = re.compile(r'(?:^|_)fn-\d+-bottom$')

    @staticmethod
    def _norm(text):
        return re.sub(r'\W+', '', (text or '').replace('↩︎', '').replace('↩', '')).lower()

    def detect(self, soup) -> bool:
        return soup.find('span', attrs={'data-node-type': 'footnote'}) is not None

    def transform(self, soup, log) -> dict:
        markers = soup.find_all('span', attrs={'data-node-type': 'footnote'})
        entries = []
        for span in soup.find_all('span', id=self._BOTTOM_RE):
            li = span.find_parent('li')
            if li is None:
                continue
            if not li.get('id'):
                li['id'] = span['id']
                del span['id']
            holder = span.find_parent('p')
            if holder is not None and holder.find_parent('li') is li and not holder.get_text(strip=True):
                holder.decompose()      # PubPub's empty placeholder shell, not note text
            entries.append(li)
        texts = [self._norm(li.get_text(' ', strip=True)) for li in entries]
        by_text = {}
        for j, t in enumerate(texts):
            by_text.setdefault(t, []).append(j)

        footnotes, noterefs, used = [], [], set()
        skipped = 0
        for i, m in enumerate(markers):
            v = self._norm(BeautifulSoup(m.get('data-value', ''), 'html.parser').get_text(' ', strip=True))
            j = None
            if v and i < len(texts) and texts[i] == v and i not in used:
                j = i
            elif v:
                free = [k for k in by_text.get(v, []) if k not in used]
                if len(free) == 1:
                    j = free[0]
            if j is None:
                skipped += 1
                continue
            used.add(j)
            li = entries[j]
            for back in li.find_all('a', class_='return-link'):
                holder = back.find_parent('p')
                (holder if holder is not None and holder.get_text(strip=True) in ('↩︎', '↩') else back).decompose()
            # convert_noteref_element emits a marker only from <a>/<sup>; the span's copy of the note
            # is redundant once it is paired, and must not ride into the body text.
            m.name = 'a'
            for attr in ('data-value', 'data-node-type', 'data-date-structured-value', 'class'):
                if attr in m.attrs:
                    del m[attr]
            m['href'] = '#' + li['id']
            footnotes.append({'id': li['id'], 'element': li, 'type': 'footnote', 'strategy': 'pubpub_inline'})
            noterefs.append({'element': m, 'target_id': li['id'],
                             'original_marker': m.get_text(strip=True), 'strategy': 'pubpub_inline'})
        log(f"    PubPub notes: {len(markers)} marker(s), {len(entries)} list entr(y/ies), "
            f"{len(noterefs)} paired, {skipped} left unlinked (no order+text or unique-text match)")
        return {'footnotes': footnotes, 'noterefs': noterefs}


class NotesClassFootnoteDetector(EpubTransform):
    """
    Detects footnotes in publisher format where:
    - <p class="notes"> contains the footnote definition
    - First <a id="..."> inside has the footnote ID
    - The anchor typically has a backlink to the reference

    Common in academic publishers (Melbourne University Press, etc.)
    where footnotes are in a separate notes section.
    """

    name = "NotesClassFootnoteDetector"
    description = "Detect footnotes in <p class='notes'> with child anchor ID"
    plain = ('Publisher format: <p class="notes"> definition paragraphs whose child anchor back-links to '
             'the in-text marker. Matched by the structure (note paragraph + backlink), not a footnote class.')

    def detect(self, soup) -> bool:
        return bool(soup.find('p', class_='notes'))

    def transform(self, soup, log) -> dict:
        footnotes = []
        seen_ids = set()

        for p in soup.find_all('p', class_='notes'):
            # Look for first anchor with an ID inside this paragraph
            first_a = p.find('a', id=True)
            if first_a:
                fn_id = first_a.get('id', '')
                # Verify it has a backlink (typical footnote pattern)
                has_backlink = bool(first_a.get('href', '').strip())

                if fn_id and fn_id not in seen_ids and has_backlink:
                    seen_ids.add(fn_id)
                    footnotes.append({
                        'id': fn_id,
                        'element': p,
                        'type': 'endnote',
                        'strategy': 'notes_class'
                    })
                    log(f"    Found endnote (notes class): id={fn_id}")

        log(f"    Total: {len(footnotes)} definitions")
        return {'footnotes': footnotes, 'noterefs': []}


# A sentence terminator: . ! ? (optionally repeated) plus any trailing closing quotes/brackets.
# Used to drop a blind-notes marker at the END of the sentence its anchor opens (the anchor sits
# BEFORE a key phrase, sometimes between blocks), instead of mid-phrase or as a stray node.
_SENTENCE_END = re.compile(r'[.!?]+["\'”’\)\]]*')


def _is_sentence_end(text, m):
    """True iff match `m` in `text` is a real sentence boundary — followed by whitespace/end and
    not a lone initial ("J. Smith") or abbreviation dot. (Decimals like "3.5" can't match: the
    char after the dot isn't whitespace.)"""
    end = m.end()
    if end < len(text) and not text[end].isspace():
        return False
    start = m.start()
    if text[start] == '.' and start >= 1 and text[start - 1].isupper() and (start < 2 or not text[start - 2].isalpha()):
        return False  # single-letter initial (e.g. "J." / the "S." in "U.S.")
    return True


def _relocate_anchor_to_sentence_end(anchor, max_chars=3000):
    """Move the empty marker `anchor` to just AFTER the end of the sentence it opens — the first
    real sentence terminator at/after it in reading order — so the injected <sup> lands inline in
    running text (conventional placement) rather than mid-phrase or as a top-level node. When
    several markers resolve to the SAME sentence end, they are kept in ascending order (processed
    low-to-high, each inserted after the markers already placed there). Stops at the endnotes
    section and after `max_chars`. Returns True if it relocated."""
    seen = 0
    for node in anchor.next_elements:
        if not isinstance(node, NavigableString):
            continue
        if node.find_parent(attrs={'role': 'doc-endnotes'}) or node.find_parent('ol', class_='blindnotes'):
            break  # don't hunt for a full stop inside the notes themselves
        text = str(node)
        for m in _SENTENCE_END.finditer(text):
            if _is_sentence_end(text, m):
                idx = m.end()
                before, after = text[:idx], text[idx:]
                anchor.extract()
                nb = NavigableString(before)
                node.replace_with(nb)
                if after:
                    nb.insert_after(NavigableString(after))
                # Skip past any markers already placed at this same sentence end so numbers stay
                # ascending (whitespace between them is also skipped).
                cursor = nb
                while cursor.next_sibling is not None:
                    nxt = cursor.next_sibling
                    if isinstance(nxt, NavigableString) and not str(nxt).strip():
                        cursor = nxt
                    elif getattr(nxt, 'name', None) == 'a' and nxt.has_attr('data-blindnote-mark'):
                        cursor = nxt
                    else:
                        break
                anchor['data-blindnote-mark'] = '1'  # temp tag; gone once converted to <sup>
                cursor.insert_after(anchor)
                return True
        seen += len(text)
        if seen > max_chars:
            break
    return False


class BlindNotesFootnoteDetector(EpubTransform):
    """
    Detects "blind notes" endnotes — a print-layout convention (Penguin Random House / InDesign
    export) where the body has NO visible or forward marker at all. Each in-text reference is an
    empty, hrefless anchor (e.g. <span id="EndnotePhraseInTextN"/>) sitting before a key phrase;
    the note lives in a back-of-book endnotes section (<ol class="blindnotes"> /
    <li class="…-Endnotes">) and carries the ONLY link — a REVERSED back-link
    <p class="link_to_text"><a href="#EndnotePhraseInTextN">GO TO NOTE REFERENCE IN TEXT</a>.

    Every forward-marker detector keys on a body-side marker (epub:type="noteref", role,
    <sup>, <a href="#note">), so it sees nothing here and ALL such notes are dropped. We pair
    each note to its in-text anchor by the back-link's target id, register the note as a
    definition and the (rewritten) anchor as a noteref with an EMPTY marker — which routes the
    linker's numeric branch to inject the missing sequential <sup>, giving the book clickable,
    numbered footnotes it never had.

    The anchor sits BEFORE its key phrase and a minority sit BETWEEN paragraphs (so an in-place
    <sup> would become a stray top-level node). We therefore RELOCATE each marker to the end of
    the sentence it opens (first . ! ? in reading order) — conventional placement that also keeps
    every marker inline in running text.
    """

    name = "BlindNotesFootnoteDetector"
    description = "Detect 'blind notes' endnotes linked only by a reversed back-link (no in-text marker)"
    plain = ('Blind-notes scheme (trade non-fiction): the body has NO clickable marker — only an empty '
             '<span id> anchor — and the back-of-book note carries the sole link, a reversed "GO TO NOTE '
             'REFERENCE IN TEXT" back-link. We pair by that back-link\'s id and inject the missing numbered marker.')

    def detect(self, soup) -> bool:
        # The blindnotes list wrapper, or any reversed-back-link note paragraph (the defining signal).
        if soup.find('ol', class_='blindnotes'):
            return True
        for p in soup.find_all('p', class_='link_to_text'):
            a = p.find('a', href=True)
            if a and a.get('href', '').startswith('#'):
                return True
        return False

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []
        seen_targets = set()

        # Each note definition is a block carrying a reversed back-link to its in-text anchor.
        for link_p in list(soup.find_all('p', class_='link_to_text')):
            backlink = link_p.find('a', href=True)
            if not backlink or not backlink.get('href', '').startswith('#'):
                continue
            target = backlink['href'][1:]
            if not target or target in seen_targets:
                continue
            seen_targets.add(target)

            # Register the enclosing note item as the definition (whole block extracted + removed).
            note_el = link_p.find_parent('li') or link_p.parent
            if note_el is None:
                continue

            # Drop the reversed back-link so "GO TO NOTE REFERENCE IN TEXT" can't leak into content.
            link_p.decompose()

            footnotes.append({'id': target, 'element': note_el, 'type': 'endnote', 'strategy': 'blind_notes'})

            # The in-text marker is the empty anchor the back-link pointed at. Swap the bare <span>
            # for an empty <a> so the shared converter (which only rewrites <a>/<sup>) emits the <sup>.
            anchor = soup.find(id=target)
            if anchor is None:
                # No surviving in-text anchor → definition only (the linker counts it as orphaned).
                continue
            if anchor.name != 'a':
                new_a = soup.new_tag('a', id=target)
                anchor.replace_with(new_a)
                anchor = new_a
            # Drop the marker at the end of the sentence it opens (keeps it inline; avoids a stray
            # top-level <sup> when the anchor sits between blocks).
            _relocate_anchor_to_sentence_end(anchor)
            noterefs.append({'element': anchor, 'target_id': target, 'original_marker': '', 'strategy': 'blind_notes'})

        log(f"    Total: {len(footnotes)} blind-notes definitions ({len(noterefs)} with in-text markers)")
        return {'footnotes': footnotes, 'noterefs': noterefs}


# A note table's first cell: the note's number or symbol, bracketed or not ("12", "[a]", "*3", "iv.").
_TABLE_NOTE_LABEL_RE = re.compile(r'^[\[(]?\s*(?:\d{1,4}[a-z]?|[a-z]{1,2}|(?=[ivxlc])c{0,3}(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})|[*†‡§¶#]{1,4}\d{0,3})\s*[\])]?\.?$', re.I)


class TableFootnoteDetector(EpubTransform):
    """
    Detects footnotes in table-based layouts.

    Common in publisher EPUBs (Pluto Press, Penguin, etc.) where footnotes
    are presented as a two-column table:
    - First <td>: anchor with footnote ID and backlink
    - Second <td>: footnote content

    Example:
    <table class="note">
      <tr>
        <td><a href="#part0008_rintfn1" id="part0018_split_000_intfn1">1</a></td>
        <td><p class="noindent">James Joyce, <i>Ulysses</i>...</p></td>
      </tr>
    </table>
    """

    name = "TableFootnoteDetector"
    description = "Detect footnotes in table-based layouts"
    plain = ('Footnotes laid out as a two-column TABLE — the marker/number in one cell, the note text in '
             'the other (e.g. Pluto Press). Identified by the table\'s class or its first-cell anchors.')

    def detect(self, soup) -> bool:
        # Look for tables that might contain footnotes
        for table in soup.find_all('table'):
            class_str = ' '.join(table.get('class', [])).lower()
            # Common footnote table classes
            if any(x in class_str for x in ['note', 'footnote', 'endnote', 'fn']):
                return True
            # Also check if table contains anchors with backlinks (heuristic)
            first_td = table.find('td')
            if first_td:
                anchor = first_td.find('a', href=True, id=True)
                if anchor:
                    return True
        return False

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []
        seen_ids = set()

        for table in soup.find_all('table'):
            for tr in table.find_all('tr'):
                tds = tr.find_all('td')
                if len(tds) < 2:
                    continue

                # First td should contain anchor with ID
                first_td = tds[0]
                anchor = first_td.find('a', id=True)
                if not anchor:
                    continue

                fn_id = anchor.get('id', '')
                href = anchor.get('href', '')

                # In a note table the first cell IS the note number. A cell that carries other text
                # ('Date¹' in a data table's header row) holds an in-text MARKER, and taking its
                # neighbour ('Author²') as the definition orphans the real note (Grundrisse's
                # Chronology of the Works of Marx and Engels).
                if first_td.get_text(strip=True) != anchor.get_text(strip=True):
                    continue
                # …and that number is a MARKER: "12", "[a]", "*3" — never a chapter title. A
                # contents table has the same shape (a linked entry, then its page number), and
                # once links between pages became in-book `#…-page-top` anchors its rows passed the
                # backlink test below: every Lenin contents page's page numbers ("327", "329"…)
                # became orphan notes (2026-12-09 reconvert, 45 of them in four books).
                if not _TABLE_NOTE_LABEL_RE.match(anchor.get_text(strip=True)):
                    continue

                # Verify it has a backlink (typical footnote pattern)
                has_backlink = bool(href and href.startswith('#'))

                if fn_id and fn_id not in seen_ids and has_backlink:
                    seen_ids.add(fn_id)

                    # Second td contains the content
                    content_td = tds[1]

                    footnotes.append({
                        'id': fn_id,
                        'element': content_td,  # Use content td as element
                        'anchor_element': anchor,  # Keep reference to anchor
                        'type': 'endnote',
                        'strategy': 'table_footnote'
                    })
                    log(f"    Found footnote (table): id={fn_id}")

        log(f"    Total: {len(footnotes)} definitions")
        return {'footnotes': footnotes, 'noterefs': noterefs}


class PandocFootnoteDetector(EpubTransform):
    """
    Detects Pandoc-style footnotes.

    Pandoc generates a <section class="footnotes"> or <div class="footnotes">
    containing an ordered list of footnotes.
    """

    name = "PandocFootnoteDetector"
    description = "Detect Pandoc-style footnotes section"
    plain = ('The standard Pandoc / HTML <section class="footnotes"> (or <div class="footnotes">) block — '
             'what Word→pandoc and many conversion tools emit. Very common for DOCX-sourced EPUBs.')

    def detect(self, soup) -> bool:
        return bool(
            soup.find('section', class_='footnotes') or
            soup.find('div', class_='footnotes')
        )

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []

        fn_section = soup.find('section', class_='footnotes')
        if not fn_section:
            fn_section = soup.find('div', class_='footnotes')

        if fn_section:
            for li in fn_section.find_all('li'):
                li_id = li.get('id', '')
                if li_id:
                    footnotes.append({
                        'id': li_id,
                        'element': li,
                        'type': 'footnote',
                        'strategy': 'pandoc'
                    })
                    log(f"    Found footnote (Pandoc): id={li_id}")

        # Find matching references
        for a_tag in soup.find_all('a', href=re.compile(r'^#fn')):
            href = a_tag.get('href', '')
            if href.startswith('#'):
                target_id = href[1:]
                if any(fn['id'] == target_id for fn in footnotes):
                    noterefs.append({
                        'element': a_tag,
                        'target_id': target_id,
                        'original_marker': a_tag.get_text(strip=True),
                        'strategy': 'pandoc'
                    })

        return {'footnotes': footnotes, 'noterefs': noterefs}


class EndnoteCharactersFootnoteDetector(EpubTransform):
    """
    Detects Microsoft Word/Calibre endnotes using EndnoteCharacters class.

    Pattern for in-text references:
    <a class="pcalibre ..." href="#target_id" id="ref_id">
      <span class="EndnoteCharacters">N</span>
    </a>

    Pattern for endnote definitions (at start of paragraph):
    <p class="MsoNormal">
      <a class="pcalibre ..." href="#ref_id" id="target_id">
        <span class="EndnoteCharacters">N</span>
      </a> Content...
    </p>

    Key distinction:
    - References: anchor is inline within text, href points to definition
    - Definitions: anchor is at START of paragraph, has backlink href to reference
    """

    name = "EndnoteCharactersFootnoteDetector"
    description = "Detect Word/Calibre endnotes via EndnoteCharacters class"
    plain = ('InDesign / Word export: footnote markers wrapped in <span class="EndnoteCharacters">. A '
             'specific vendor signal — when present it is unambiguous.')

    def detect(self, soup) -> bool:
        return bool(soup.find('span', class_='EndnoteCharacters'))

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []
        seen_fn_ids = set()
        seen_ref_targets = set()

        # Find all anchors containing EndnoteCharacters spans
        for a_tag in soup.find_all('a', href=True):
            span = a_tag.find('span', class_='EndnoteCharacters')
            if not span:
                continue

            a_id = a_tag.get('id', '')
            href = a_tag.get('href', '')

            # Determine if this is a reference or a definition
            # Definitions: at start of paragraph AND have both id and backlink href
            parent = a_tag.parent
            is_at_para_start = self._is_at_paragraph_start(a_tag, parent)

            if is_at_para_start and a_id and href.startswith('#'):
                # This is an endnote DEFINITION
                if a_id not in seen_fn_ids:
                    seen_fn_ids.add(a_id)
                    # The parent paragraph contains the footnote content
                    footnotes.append({
                        'id': a_id,
                        'element': parent,  # The <p> containing the definition
                        'type': 'endnote',
                        'strategy': 'endnote_characters'
                    })
                    log(f"    Found endnote def (EndnoteCharacters): id={a_id}")
            elif href.startswith('#'):
                # This is an in-text REFERENCE
                target_id = href[1:]
                # Track target for definition lookup, but allow multiple refs to same target
                seen_ref_targets.add(target_id)
                # Capture original marker text (e.g., "1", "43a", "*")
                marker_text = span.get_text(strip=True) if span else ''
                noterefs.append({
                    'element': a_tag,
                    'target_id': target_id,
                    'strategy': 'endnote_characters',
                    'original_marker': marker_text
                })

        log(f"    Total: {len(footnotes)} definitions, {len(noterefs)} references")
        return {'footnotes': footnotes, 'noterefs': noterefs}

    def _is_at_paragraph_start(self, a_tag, parent):
        """Check if the anchor is at the start of its parent paragraph."""
        if not parent or parent.name not in ['p', 'div']:
            return False

        # Get all content before this anchor
        for sibling in parent.children:
            if sibling == a_tag:
                return True  # Nothing substantial before it
            if hasattr(sibling, 'name') and sibling.name:
                return False  # Another element before it
            if isinstance(sibling, str) and sibling.strip():
                return False  # Non-whitespace text before it

        return False


# Block-level elements that can hold an endnote definition. Headings are included
# because some Calibre exports render each note as <hN><a id="nX">N.</a> text</hN>.
_ENOTE_DEF_CONTAINERS = ['p', 'div', 'li', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6']


_SIDEBAR_PLACEHOLDER_RE = re.compile(r'this footnote has been moved into the\s+body of the document', re.I)


def _lift_sidebar_notes(soup):
    """Lenin's Collected Works pages print an author's footnote INSIDE the paragraph, right after its
    marker — `…a "Marsh".<sup class="enote"><a href="#fw1" id="bk1">[2]</a></sup> <span
    class="footnote-as-sidebar"><sup class="endnote"><a href="#bk1" id="fw1">[2]</a></sup> There are
    people…</span>` — and leave `<p class="endnote">[2] Note: This footnote has been moved into the
    body of the document.</p>` where it used to stand. A definition inside its own reference's
    paragraph can never be extracted (One Step Forward: every such note ran on as body text with two
    dead "[2]" links). Each sidebar becomes a paragraph of its own directly after the one it sat in,
    and the placeholder goes."""
    last_for_host = {}
    lifted = 0
    for span in soup.find_all('span', class_=lambda c: c and 'footnote-as-sidebar' in c):
        host = span.find_parent(('p', 'li', 'dd', 'td', 'blockquote', 'div'))
        if host is None or not span.get_text(strip=True):
            continue
        note = soup.new_tag('p')
        note['class'] = 'endnote'
        for child in list(span.contents):
            note.append(child.extract())
        span.decompose()
        # A stray quote typed into the note's own marker (`<sup class="endnote">"<a>[2]</a></sup>`,
        # One Step Forward p.14) makes it read `"[2]`, and the pair is never matched.
        head = note.find('sup')
        if head is not None:
            for text in list(head.find_all(string=True, recursive=False)):
                if re.fullmatch(r'[\s"\'“”‘’]+', str(text)):
                    text.extract()
        if host.name == 'p':
            last_for_host.get(id(host), host).insert_after(note)
            last_for_host[id(host)] = note
        else:
            host.append(note)
        lifted += 1
    for p_tag in soup.find_all('p'):
        if _SIDEBAR_PLACEHOLDER_RE.search(p_tag.get_text(' ', strip=True)) and len(p_tag.get_text(strip=True)) < 120:
            p_tag.decompose()
    return lifted


def _split_shared_notes(soup):
    """One note printed for two references: `<p><a href="#n3" id="3">3.</a>, <a href="#n4" id="4">4.</a>
    See Appendix II, p. 334.</p>` (Dialectics of Nature). Each anchor is the definition end of its own
    reciprocal pair, but a block yields one note, so the second marker stayed a bare link and the first
    note read ", 4. See Appendix II…". Each anchor gets its own copy of the note, in reading order.
    Only when the block OPENS with the run and nothing but commas, "and" or spaces stand between the
    anchors — a link inside the note's prose is never a second head."""
    def head_link(node):
        # The numbered link itself, or a short wrapper holding only it (`<span class="term"><a>5.</a></span>`,
        # Dialectics of Nature p.18).
        if not isinstance(node, Tag):
            return None
        a = node if node.name == 'a' else (node.find('a') if node.name in ('span', 'sup', 'b', 'strong') else None)
        if a is None or not a.get('id') or not a.get('href') or node.get_text(strip=True) != a.get_text(strip=True):
            return None
        return a if _POINTED_MARKER_RE.match(_marker_core(a.get_text()) or '') else None

    split = 0
    for block in soup.find_all('p'):
        heads, rest = [], []
        children = list(block.children)
        i = 0
        while i < len(children):
            c = children[i]
            if head_link(c) is not None:
                heads.append(c)
                i += 1
                continue
            if heads and isinstance(c, NavigableString) and re.fullmatch(r'[\s,]*(?:and)?[\s,]*', str(c)) \
                    and i + 1 < len(children) and head_link(children[i + 1]) is not None:
                i += 1
                continue
            rest = children[i:]
            break
        if len(heads) < 2 or not rest or not ''.join(
                (x.get_text() if isinstance(x, Tag) else str(x)) for x in rest).strip():
            continue
        body_html = ''.join(x.output_ready() if isinstance(x, NavigableString) else str(x) for x in rest)
        anchor = block
        for head in heads:
            note = soup.new_tag('p')
            for k, v in block.attrs.items():
                note[k] = v
            note.append(head.extract())
            note.append(NavigableString(' '))
            for piece in BeautifulSoup(body_html, 'html.parser').contents:
                note.append(piece)
            anchor.insert_after(note)
            anchor = note
        block.decompose()
        split += len(heads)
    return split


def _is_note_head(node) -> bool:
    """A note's opening marker as it stands in a <br/>-separated run: a `sup.enote` (bare, or wrapped
    in a short `span.info`) whose link carries an id — the definition end of a reciprocal pair. Its
    whole text is the marker, so a wrapper holding prose is never a head."""
    if not isinstance(node, Tag):
        return False
    sup = node if (node.name == 'sup' and 'enote' in (node.get('class') or [])) else None
    if sup is None:
        if node.name != 'span' or len(node.get_text(strip=True)) > 6:
            return False
        sup = node.find('sup', class_=lambda c: c and 'enote' in c)
        if sup is None:
            return False
    a = sup.find('a', href=True)
    return bool(a and a.get('id'))


def _links_back_to_reference(head, soup, order) -> bool:
    """The head's link and its target point at each other, and the target stands EARLIER in the
    document — the definition end of a reciprocal pair, never the reference end."""
    sup = head if head.name == 'sup' else head.find('sup')
    a = sup.find('a', href=True) if sup else None
    if not a or not a.get('id') or '#' not in a['href']:
        return False
    target = soup.find(id=a['href'].split('#', 1)[1])
    if target is None or target.name != 'a' or not target.get('href', '').endswith('#' + a['id']):
        return False
    return order.get(id(target), 10**9) < order.get(id(a), -1)


def _split_br_note_runs(soup):
    """Marx's Mathematical Manuscripts prints a page's notes as ONE `<p class="information">`, each
    note opened by `<span class="info"><sup class="enote"><a id=… href=…>3</a></sup></span>` and
    separated from the next by a `<br/>`. A definition is a BLOCK to every detector, so only the
    first note of the run was ever extracted and the rest ran on as its text (168 notes in the
    source, 27 in the book). Each head that follows a `<br/>` starts a paragraph of its own, carrying
    the block's class; the run's first note stays where it is. Refuses a block with fewer than two
    heads, and a head that neither follows a `<br/>` nor links BACK to its reference (a marker in
    running prose is a reference: it points forward). The backward test alone catches the source's
    slips — note 88 of the same work follows no `<br/>` and used to run on as note 87's text."""
    order = None
    split = 0
    for block in soup.find_all(['p', 'div']):
        children = list(block.children)
        heads = []
        for i, child in enumerate(children):
            if not _is_note_head(child):
                continue
            prev = next((c for c in reversed(children[:i])
                         if not (isinstance(c, NavigableString) and not c.strip())), None)
            if prev is None or (isinstance(prev, Tag) and prev.name == 'br'):
                heads.append(i)
                continue
            if order is None:
                order = {id(el): n for n, el in enumerate(soup.find_all(True))}
            if _links_back_to_reference(child, soup, order):
                heads.append(i)
        if len(heads) < 2:
            continue
        anchor = block
        bounds = heads + [len(children)]
        for start, end in zip(bounds[1:-1], bounds[2:]):
            segment = children[start:end]
            while segment and (
                (isinstance(segment[-1], Tag) and segment[-1].name == 'br')
                or (isinstance(segment[-1], NavigableString) and not segment[-1].strip())
            ):
                segment[-1].extract()
                segment.pop()
            note = soup.new_tag(block.name)
            if block.get('class'):
                note['class'] = list(block.get('class'))
            for node in segment:
                note.append(node.extract())
            anchor.insert_after(note)
            anchor = note
            split += 1
        # The <br/> that separated the first note from the second now trails the block.
        for c in reversed(list(block.children)):
            if isinstance(c, NavigableString) and not c.strip():
                continue
            if isinstance(c, Tag) and c.name == 'br':
                c.extract()
                continue
            break
    return split


class EnoteFootnoteDetector(EpubTransform):
    """
    Detects footnotes using <sup class="enote"> pattern.

    Common in Calibre-converted epubs from Marxists.org:
    - References: <sup class="enote"><a href="#n8">[8]</a></sup>
    - Definitions: <p><a id="n8"><span>8</span></a> Content here...</p>

    The "enote" class indicates endnote references.
    """

    name = "EnoteFootnoteDetector"
    description = "Detect enote class footnotes (Marxists.org format)"
    plain = ('Marxists.org format: <sup class="enote…"> superscript markers. A site-specific scheme — '
             'the reason this corpus has its own detector.')

    def detect(self, soup) -> bool:
        """Check if document has enote-class superscripts."""
        return bool(soup.find('sup', class_=lambda c: c and 'enote' in c))

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []
        seen_fn_ids = set()
        seen_ref_targets = set()

        lifted = _lift_sidebar_notes(soup)
        if lifted:
            log(f"    Lifted {lifted} sidebar note(s) out of their paragraphs")
        split = _split_br_note_runs(soup)
        if split:
            log(f"    Split {split} note(s) out of <br/>-separated note runs")
        shared = _split_shared_notes(soup)
        if shared:
            log(f"    Gave {shared} reference(s) sharing one printed note a copy each")

        # Pattern 1: <sup class="enote..."><a href="#nX">
        for sup in soup.find_all('sup', class_=lambda c: c and 'enote' in c):
            a_tag = sup.find('a', href=True)
            if not a_tag:
                # Check if sup is inside an anchor (Pattern 2)
                parent_a = sup.find_parent('a', href=True)
                if parent_a:
                    a_tag = parent_a
                else:
                    continue

            href = a_tag.get('href', '')
            if not href.startswith('#'):
                continue

            target_id = href[1:]  # Remove #
            # Track target for definition lookup, but allow multiple refs to same target
            seen_ref_targets.add(target_id)

            # Extract original marker text (e.g., "[8]" or "8")
            marker_text = sup.get_text(strip=True)
            # Strip brackets if present: "[8]" -> "8"
            if marker_text.startswith('[') and marker_text.endswith(']'):
                marker_text = marker_text[1:-1]
            marker_text = marker_text.strip()

            # Use the anchor as element if sup is inside it, otherwise use sup
            element = a_tag if sup.find_parent('a') == a_tag else sup

            noterefs.append({
                'element': element,
                'target_id': target_id,
                'strategy': 'enote_class',
                'original_marker': marker_text
            })

        # Find matching definitions: <a id="nX"> or <a name="nX"> at paragraph start
        # Pattern: <p><a id="n8"><span>8</span></a> Definition content...</p>
        # Also handle inverted pattern: <a href="#nX"> (definition links back to reference)
        for target_id in seen_ref_targets:
            fn_anchor = None
            parent = None

            # Strategy 1: Look for anchor with this id (normal pattern)
            fn_anchor = soup.find('a', id=target_id)
            if not fn_anchor:
                fn_anchor = soup.find('a', attrs={'name': target_id})

            if fn_anchor:
                # Find parent block. Some Calibre exports (e.g. Marxists.org) render
                # each endnote definition as a heading: <h1><a id="nX">1.</a> text</h1>,
                # so headings must count as definition containers too.
                parent = fn_anchor.parent
                while parent and parent.name not in _ENOTE_DEF_CONTAINERS:
                    parent = parent.parent

                # Verify anchor is at/near start of paragraph
                if parent and not self._is_at_paragraph_start(fn_anchor, parent):
                    parent = None  # Reset if not at start

                # Strategy 1b: Anchor is sibling before paragraph (common pattern)
                # <a id="X"></a><p>Content...</p>
                if not parent and fn_anchor.parent:
                    next_sib = fn_anchor.find_next_sibling()
                    if next_sib and next_sib.name in ['p', 'div', 'blockquote']:
                        parent = next_sib

            # Strategy 2: Inverted pattern - definition has href pointing back to reference
            # Look for <a href="#target_id"> at paragraph start in Notes section
            if not parent:
                # Find anchors with href pointing to this target
                back_link = '#' + target_id
                for a_tag in soup.find_all('a', href=back_link):
                    # Skip if this is the original reference (inside a sup)
                    if a_tag.find_parent('sup'):
                        continue

                    # Find parent block (headings count — see note above).
                    candidate_parent = a_tag.parent
                    while candidate_parent and candidate_parent.name not in _ENOTE_DEF_CONTAINERS:
                        candidate_parent = candidate_parent.parent

                    if candidate_parent and self._is_at_paragraph_start(a_tag, candidate_parent):
                        fn_anchor = a_tag
                        parent = candidate_parent
                        break

            if not parent:
                continue

            if target_id not in seen_fn_ids:
                seen_fn_ids.add(target_id)
                footnotes.append({
                    'id': target_id,
                    'element': parent,
                    'type': 'endnote',
                    'strategy': 'enote_class'
                })

        log(f"    Total: {len(footnotes)} definitions, {len(noterefs)} references")
        return {'footnotes': footnotes, 'noterefs': noterefs}

    def _is_at_paragraph_start(self, anchor, parent):
        """Check if anchor is at or near the start of its parent element."""
        if not parent:
            return False

        # Nothing printed may precede the anchor anywhere inside the block — including inside a
        # wrapper it shares. The old walk accepted any anchor found inside the block's FIRST child,
        # so a centred equation `<p><i>d(uz) udz + zdu .<sup><a id="back58">58</a></sup></i></p>`
        # read as "opens with the anchor", and a definition's backlink (which points at that
        # reference's id) made the reference's own paragraph a footnote (Marx's Mathematical
        # Manuscripts: three equations and a section line became notes).
        if anchor is parent:
            return True
        for node in parent.descendants:
            if node is anchor:
                return True
            if isinstance(node, NavigableString) and node.strip():
                return False
        return False


_HEADINGS = ('h1', 'h2', 'h3', 'h4', 'h5', 'h6')


class AnchoredFootnoteScheme(EpubTransform):
    """A DECLARATIVE detector for the id-ANCHORED footnote family — the recurring shape where an in-text
    marker links to a definition by an explicit href↔id, and the note content sits at a known place. It is
    configured with plain string/bool ENUMS (no callables), so the vibe loop can op:register a whole new
    scheme as ONE expression and it's schema-validatable. The two hand-written detectors below are now thin
    subclasses of it; a novel id-anchored scheme is `AnchoredFootnoteScheme(name=…, marker=…, definition=…)`.

    Pairs ONLY by id (never by number → survives per-chapter renumbering), and consolidates each definition
    into a `<div id=X>` so the standard FootnoteConverter extracts + links it. Returns `{'footnotes': [...],
    'noterefs': []}`.

    Parameters (see __init__ for validation):
      marker      'sup-link' — <a href="#X"> carrying a <sup> (footnote-specific; avoids page-nav over-match)
                  'any-href' — every <a href="#X"> (rely on the DEFINITION side to discriminate)
      definition  'empty-anchor' — an EMPTY <a id=X></a> (note text is in the FOLLOWING block)
                  'note-heading' — <hN id=X>Note N</hN> (note text is in the FOLLOWING block)
      content     'following-siblings' (the only shape so far — gather following siblings up to a boundary)
      boundary    'heading' | 'heading-or-anchor' — where the content stops (defaults by definition)
      strip_number / normalize_marker — drop the leading "1 " from the note / rewrite a "Note 33" marker→"33"
                  (both default by definition; expose so a new scheme can tune them)
    """

    _NOTE_HEADING_RE = re.compile(r'^(?:end)?note\s+\d+\.?$', re.I)
    _NOTE_MARKER_RE = re.compile(r'^(?:end)?note\s+(\d+)$', re.I)
    _LEADING_NUM_RE = re.compile(r'^\s*\d{1,4}[.\)\s]\s*')

    # Blocks that hold running text (an anchor inside one is inline), and block-level tags (the
    # next one of these after an anchor is "the following block").
    _PROSE_PARENTS = {'p', 'li', 'dd', 'dt', 'td', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figcaption', 'caption'}
    _BLOCK_TAGS = {'p', 'div', 'blockquote', 'ul', 'ol', 'dl', 'table', 'pre', 'figure', 'section', 'article',
                   'aside', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr'}

    _MARKERS = {'sup-link', 'any-href', 'styled-superscript'}
    _DEFINITIONS = {'empty-anchor', 'note-heading', 'self-anchored-block'}
    _CONTENTS = {'following-siblings', 'self'}
    _BOUNDARIES = {'heading', 'heading-or-anchor'}
    # A self-anchored-block definition's text begins with the note number ("1. ", "12) ").
    _NUM_PREFIX_RE = re.compile(r'^\s*\d{1,4}[.\)\s]')

    def __init__(self, definition, marker='sup-link', content='following-siblings', boundary=None,
                 strip_number=None, normalize_marker=None, note_type='footnote', strategy=None,
                 name=None, description=None, plain=None):
        if marker not in self._MARKERS:
            raise ValueError(f"AnchoredFootnoteScheme: marker must be one of {sorted(self._MARKERS)}, got {marker!r}")
        if definition not in self._DEFINITIONS:
            raise ValueError(f"AnchoredFootnoteScheme: definition must be one of {sorted(self._DEFINITIONS)}, "
                             f"got {definition!r}")
        # A self-anchored-block carries its content IN the id-bearing block, so it defaults to content='self'.
        if definition == 'self-anchored-block' and content == 'following-siblings':
            content = 'self'
        if content not in self._CONTENTS:
            raise ValueError(f"AnchoredFootnoteScheme: content must be one of {sorted(self._CONTENTS)}, "
                             f"got {content!r}")
        # Defaults derived from the definition (reproduce the two hand-written detectors exactly):
        if boundary is None:
            boundary = 'heading-or-anchor' if definition == 'empty-anchor' else 'heading'
        if boundary not in self._BOUNDARIES:
            raise ValueError(f"AnchoredFootnoteScheme: boundary must be one of {sorted(self._BOUNDARIES)}, "
                             f"got {boundary!r}")
        # name/description/plain may come from the arg (model's direct use) OR a subclass CLASS attribute
        # (the two hand-written detectors below — the pipeline-map/notes generators read them off the class).
        if name is not None:
            self.name = name
        if description is not None:
            self.description = description
        if plain is not None:
            self.plain = plain
        if not getattr(self, 'name', None):
            self.name = f"AnchoredFootnoteScheme({marker}/{definition})"
        if not getattr(self, 'description', None) or self.description == 'Base transform class':
            self.description = f"id-anchored footnotes ({marker} → {definition})"
        if not getattr(self, 'plain', None):
            self.plain = self.description
        self.marker = marker
        self.definition = definition
        self.content = content
        self.boundary = boundary
        self.strip_number = (definition in ('empty-anchor', 'self-anchored-block')) \
            if strip_number is None else bool(strip_number)
        self.normalize_marker = (definition == 'note-heading') if normalize_marker is None else bool(normalize_marker)
        self.note_type = note_type
        self.strategy = strategy or definition.replace('-', '_')
        # empty-anchor requires a TEXT-bearing following block (TOC exclusion); note-heading just needs a
        # following block to exist — and its detect() doesn't gate on content (matches the originals). A
        # self-anchored-block IS its own content, so presence of a linked def block is enough.
        self._require_text = (definition == 'empty-anchor')
        self._detect_requires_content = (definition == 'empty-anchor')
        # Style context for the 'styled-superscript' marker (a CSS-superscript <a>, not a literal <sup>).
        # Injected by the pipeline via set_style_context; None ⇒ fall back to a literal <sup>.
        self.profiler = None
        self.toc = None

    def set_style_context(self, profiler, toc_index):
        self.profiler = profiler
        self.toc = toc_index

    def _is_superscript_marker(self, a):
        """A footnote marker styled as superscript by CSS (vertical-align:super, read from the StyleProfiler).
        This is exactly the case the literal-<sup> detectors (sup-link) MISS — so we deliberately do NOT fall
        back to a literal <sup> here, keeping this scheme non-overlapping with them (a book whose markers ARE
        literal <sup> stays with InlineAnchorNote/Heuristic, unchanged). The CSS superscript is also what
        separates a footnote marker from an ordinary same-shaped page-reference link (which is not superscript)."""
        if self.profiler is None:
            return False
        sig = self.profiler.fingerprint(a)
        return sig is not None and sig.vertical_align == 'super'

    @staticmethod
    def _is_empty_anchor(a):
        return a.name == 'a' and a.get('id') and not a.get('href') and a.get_text(strip=True) == ''

    def _linked_ids(self, soup):
        ids = set()
        for a in soup.find_all('a', href=True):
            href = a.get('href', '')
            if '#' not in href:
                continue
            target = href.split('#', 1)[1]
            if self.marker == 'sup-link':
                if a.find('sup') or a.find_parent('sup'):
                    ids.add(target)
            elif self.marker == 'styled-superscript':
                if self._is_superscript_marker(a):
                    ids.add(target)
            elif href.startswith('#'):                         # 'any-href'
                ids.add(target)
        if self.definition == 'empty-anchor' and ids:
            ids = self._drop_backlink_targets(soup, ids)
        return ids

    @staticmethod
    def _drop_backlink_targets(soup, ids):
        """An empty anchor that is only ever linked from BELOW it is not a definition: it is the spot in
        the body a note's backlink returns to. Lenin's Collected Works pages print `<a id="1.1"></a>` in
        the text and `<sup><a href="#1.1">[1]</a></sup> The old Iskra…` in the notes; read as a marker,
        that backlink made the body paragraphs after the anchor "the note" (Left-Wing Communism: 45
        runs of body text taken for definitions, and the 53 real notes orphaned because their markers
        were now inside one). A marker stands before its note."""
        order, by_id, first_link = {}, {}, {}
        for i, t in enumerate(soup.find_all(True)):
            order[id(t)] = i
            if t.get('id'):
                by_id.setdefault(t['id'], t)
            href = t.get('href', '') if t.name == 'a' else ''
            if '#' in href:
                first_link.setdefault(href.split('#', 1)[1], i)
        kept = set()
        for target in ids:
            el = by_id.get(target)
            if el is None or first_link.get(target, 0) < order[id(el)]:
                kept.add(target)
        return kept

    def _definitions(self, soup, linked):
        """(element, id) pairs for definitions whose id is marker-linked, in document order."""
        if self.definition == 'empty-anchor':
            for a in soup.find_all('a', id=True):
                if a.get('id') in linked and self._is_empty_anchor(a):
                    yield a, a.get('id')
        elif self.definition == 'note-heading':
            for h in soup.find_all(list(_HEADINGS)):
                if h.get('id') in linked and self._NOTE_HEADING_RE.match(h.get_text(strip=True)):
                    yield h, h.get('id')
        else:                                                  # 'self-anchored-block'
            # The id sits ON the content block. A high-confidence marker (a CSS-superscript / <sup> link) has
            # ALREADY vouched the target is a note (page-refs aren't superscript), so we accept any non-heading
            # block it points at. A low-confidence 'any-href' marker still needs the block's text to start with
            # the note number (so a heading/page anchor that happens to be linked isn't grabbed).
            require_num = self.marker not in ('styled-superscript', 'sup-link')
            for el in soup.find_all(['div', 'p', 'blockquote', 'li']):
                eid = el.get('id')
                if eid not in linked or el.name in _HEADINGS:
                    continue
                txt = el.get_text(strip=True)
                if not txt:
                    continue
                if require_num and not self._NUM_PREFIX_RE.match(txt):
                    continue
                yield el, eid

    @staticmethod
    def _is_inline_in_prose(a):
        """An empty anchor sitting INSIDE a block of running text — `<p><a id=X></a><strong>5.</strong>
        The <em>German People's Party</em>, established…</p>` — as opposed to standing BEFORE the note's
        block. The 'empty-anchor' definition means the latter. Here the note IS the anchor's own block,
        and its following ELEMENT siblings are fragments of the sentence: gathering them into a wrapper
        lifted every <em>/<strong>/<a> out of the prose and left the words behind ("The , established…"
        — marxists.org's Critique of the Gotha Programme, 11 of 14 notes). `find_next_siblings()` never
        returns text nodes, so the damage was invisible to every count. Such a note belongs to the
        block-based detectors (EnoteFootnoteDetector claims the block when the anchor opens it)."""
        parent = a.parent
        if parent is None:
            return False
        if parent.name in AnchoredFootnoteScheme._PROSE_PARENTS:
            return True                       # an anchor inside a paragraph is part of that paragraph
        # In a flow container (body / div / section): inline only if running text follows it before
        # the next block — `<div><a id=X></a>5. The <em>Party</em>…</div>`.
        for sib in a.next_siblings:
            if isinstance(sib, NavigableString):
                if str(sib).strip():
                    return True
            elif sib.name in AnchoredFootnoteScheme._BLOCK_TAGS:
                return False
        return False

    def _collect_content(self, el, linked):
        if self.definition == 'empty-anchor' and self._is_inline_in_prose(el):
            return []                                          # not this scheme's shape — never restructure it
        # The next note's anchor ends this one even when its marker is not one of OURS: Left-Wing
        # Communism's note 19 is cited only from inside Lenin's own note *2, further down, so its
        # anchor was dropped as a backlink target — and note 18 swallowed note 19 whole.
        root = el
        while root.parent is not None:
            root = root.parent
        if getattr(self, '_targets_of', None) is not root:
            self._targets_of = root
            self._all_targets = {a['href'].split('#', 1)[1] for a in root.find_all('a', href=True)
                                 if '#' in a['href']}
        sibs = []
        for sib in el.find_next_siblings():
            if sib.name in _HEADINGS:
                break
            if (self.boundary == 'heading-or-anchor' and self._is_empty_anchor(sib)
                    and (sib.get('id') in linked or sib.get('id') in self._all_targets)):
                break                                          # the next footnote's anchor
            # …or the next note's BLOCK, when its target is not an empty anchor before it but the
            # note's own label inside it: Left-Wing Communism's note *2 is `<a id="p005-id2"></a>
            # <p class="endnote"><sup><a href="#p005-b2" id="p005-f2">[*2]</a></sup> Karl Erler…`, and
            # the marker links `#p005-f2`. Note 21 ran on over all of it to the end of the page, so
            # its popup reprinted note *2 with a second, dead [19] marker inside.
            if (sibs and self.boundary == 'heading-or-anchor'
                    and _opens_a_note(sib, linked | self._all_targets)):
                break
            if sibs and (sib.has_attr('data-page-start') or sib.find(attrs={'data-page-start': True})):
                break                                          # a note never runs onto the next page
            sibs.append(sib)
        while len(sibs) > 1 and self._is_empty_anchor(sibs[-1]):
            sibs.pop()                                         # the NEXT note's id target stays where it is
        return sibs

    def _has_content(self, sibs):
        if self._require_text:
            return any(s.get_text(strip=True) for s in sibs)   # excludes anchor-before-heading TOC targets
        return bool(sibs)

    def detect(self, soup) -> bool:
        linked = self._linked_ids(soup)
        if not linked:
            return False
        for el, _id in self._definitions(soup, linked):
            if not self._detect_requires_content:
                return True
            if self._has_content(self._collect_content(el, linked)):
                return True
        return False

    def transform(self, soup, log) -> dict:
        linked = self._linked_ids(soup)
        footnotes = []
        for el, note_id in list(self._definitions(soup, linked)):   # materialise before mutating
            if self.content == 'self':
                # The id-bearing block IS the note. Retag it <aside> so SectionUnwrapper (which runs next and
                # div.unwrap()s plain containers) PRESERVES it — otherwise the captured element is emptied
                # before linking. Keeps id + content; the converter's extract_footnote_content() pulls the
                # children and strips the leading "N." number.
                el.name = 'aside'
                self._strip_self_backlink(el)
                if self.strip_number:
                    self._strip_leading_number(el)
                footnotes.append({'id': note_id, 'element': el,
                                  'type': self.note_type, 'strategy': self.strategy})
                continue
            content_sibs = self._collect_content(el, linked)
            if not self._has_content(content_sibs):
                continue
            wrapper = soup.new_tag('div')
            wrapper['id'] = note_id
            for sib in content_sibs:
                wrapper.append(sib.extract())
            if self.strip_number:
                self._strip_leading_number(wrapper)
            el.replace_with(wrapper)
            footnotes.append({'id': note_id, 'element': wrapper,
                              'type': self.note_type, 'strategy': self.strategy})
        if self.normalize_marker:
            # Rewrite a verbose "Note 33" marker → "33" so the converter renders a clean numeric superscript.
            fn_ids = {fn['id'] for fn in footnotes}
            for a in soup.find_all('a', href=True):
                href = a.get('href', '')
                if href.startswith('#') and href[1:] in fn_ids:
                    m = self._NOTE_MARKER_RE.match(a.get_text(strip=True))
                    if m:
                        a.string = m.group(1)
        log(f"    Total: {len(footnotes)} {self.strategy} definitions")
        return {'footnotes': footnotes, 'noterefs': []}

    _BACKLINK_RE = re.compile(r'^[\s\[]*[←↩⤴⬆]')   # a self-anchored def often opens with "[←N]" back-link

    def _strip_self_backlink(self, el):
        """Remove a leading back-link from a self-anchored note (e.g. `[<a href="#ref">←1</a>] text` → `text`).
        The back-arrow anchor points back to the in-text marker — noise once the note is its own block."""
        removed = False
        for a in list(el.find_all('a')):
            if self._BACKLINK_RE.match(a.get_text(strip=True) or ''):
                a.decompose()
                removed = True
        if not removed:
            return    # don't touch brackets in notes that legitimately open with "[" (no back-link)
        # Strip the leading whitespace/brackets the removed "[ … ]" anchor left behind (split across nodes).
        for ns in list(el.descendants):
            if not isinstance(ns, NavigableString) or not str(ns).strip():
                continue
            cleaned = re.sub(r'^[\s\[\]]+', '', str(ns))
            if cleaned != str(ns):
                ns.replace_with(cleaned)
            if cleaned.strip():
                break

    def _strip_leading_number(self, wrapper):
        """Drop the leading footnote number (e.g. '1 ') from the note text — redundant with the marker."""
        for ns in wrapper.descendants:
            if isinstance(ns, NavigableString) and ns.strip():
                new = self._LEADING_NUM_RE.sub('', str(ns), count=1)
                if new != str(ns):
                    ns.replace_with(new)
                return


class AnchorHeadingFootnoteDetector(AnchoredFootnoteScheme):
    """Endnotes as <hN id=X>Note N</hN> + following content, linked by an in-text <a href="#X">Note N</a>.
    A Calibre/InDesign export shape; matched by id correspondence (not number). Now a thin instance of the
    AnchoredFootnoteScheme family (definition='note-heading')."""

    # CLASS attributes (the pipeline-map / notes generators + _DETECTOR_NEEDS test read these off the class).
    name = 'AnchorHeadingFootnoteDetector'
    description = "Endnotes as <hN id=X>Note N</hN> + content, linked by <a href=#X>"
    plain = ('Endnotes written as HEADINGS: <hN id=X>Note N</hN> + its content, linked by an in-text '
             '<a href="#X">. Matched by id correspondence (not number), so it survives per-chapter '
             'numbering restarts.')

    def __init__(self):
        super().__init__(marker='any-href', definition='note-heading',
                         note_type='endnote', strategy='anchor_heading')


class InlineAnchorNoteFootnoteDetector(AnchoredFootnoteScheme):
    """Footnotes whose definition is an EMPTY inline <a id=X></a> anchor followed by the note paragraph,
    linked by an in-text <a href="#X"><sup>N</sup></a> (schumpeter's scheme). Now a thin instance of the
    AnchoredFootnoteScheme family (marker='sup-link', definition='empty-anchor')."""

    name = 'InlineAnchorNoteFootnoteDetector'
    description = "Footnotes as empty <a id=X></a> + following note block, linked by <a href=#X><sup>"
    plain = ('Footnotes whose definition is an EMPTY inline <a id=X></a> anchor followed by the note '
             'paragraph, linked by an in-text <a href="#X"><sup>N</sup></a>. Matched by id '
             'correspondence (never by number); a TOC link’s target has no following note block.')

    def __init__(self):
        super().__init__(marker='sup-link', definition='empty-anchor',
                         note_type='footnote', strategy='inline_anchor_note')


class StyledSuperscriptFootnoteDetector(AnchoredFootnoteScheme):
    """The Stage-2 companion to StyleHeadingDetector — footnotes in obfuscated EPUBs where the in-text marker
    is an inline <a href="#X">N</a> styled as SUPERSCRIPT by CSS (vertical-align:super) rather than a literal
    <sup>, and the definition is a numbered self-anchored block <div id="X">N. text…</div>.

    The superscript styling (read from the StyleProfiler) is what distinguishes a footnote marker from an
    ordinary same-shaped page-reference link (Gramsci has thousands of `see pp. 382` links that are NOT
    superscript). A thin instance of the AnchoredFootnoteScheme family
    (marker='styled-superscript', definition='self-anchored-block'). Inert without CSS."""

    name = 'StyledSuperscriptFootnoteDetector'
    description = "Footnotes via CSS-superscript <a> markers + numbered self-anchored <div id=X> defs"
    plain = ('Footnotes in OBFUSCATED EPUBs: the in-text marker is an <a href="#X">N</a> styled superscript '
             'by CSS (vertical-align:super) — NOT a literal <sup> — and the definition is a numbered block '
             '<div id="X">N. text</div>. The superscript style separates real markers from look-alike '
             'page-reference links. Reads the CSS via the StyleProfiler; inert without it.')

    def __init__(self):
        super().__init__(marker='styled-superscript', definition='self-anchored-block', content='self',
                         strip_number=True, note_type='footnote', strategy='styled_superscript')

    def detect(self, soup) -> bool:
        if self.profiler is None or not getattr(self.profiler, 'has_css', False):
            return False
        return super().detect(soup)


_POINTED_DEF_BLOCKS = ('p', 'li', 'dd', 'blockquote', 'td', 'div')
# "1*" too: Trotsky's and Draper's own notes on marxists.org are numbered 1*, 2*… beside the editors' 1, 2…
# (The First Five Years of the Communist International, Marx and the Economic-Jew Stereotype).
_POINTED_MARKER_RE = re.compile(r'^(?:note|\d{1,3}[a-z]?|\d{1,3}[*†‡]{1,3}|[*†‡§¶#]{1,6}\d{0,3}|[a-z]|(?:aa|bb|cc|dd|ee|ff|gg|hh|ii|jj|kk|ll|mm|nn|oo|pp|qq|rr|ss|tt|uu|vv|ww|xx|yy|zz))$', re.I)
_POINTED_SYMBOL_RE = re.compile(r'^[*†‡§¶#]{1,6}$')
# The marker a definition block opens with, then the note itself: "1. Text", "[1] Text", "(1) Text", "* Text".
_POINTED_OPENING_RE = re.compile(r'^(?:[\[(]\s*){0,2}(\d{1,3}[*†‡]{1,3}|\d{1,3}[a-z]?|[*†‡§¶#]{1,6}\d{0,3}|[a-z]|(?:aa|bb|cc|dd|ee|ff|gg|hh|ii|jj|kk|ll|mm|nn|oo|pp|qq|rr|ss|tt|uu|vv|ww|xx|yy|zz))\s*[\])]?\.?\s+\S', re.I)


def _marker_core(text):
    """"[12]", "(12)", "12." and the typo "12]" are one marker: 12."""
    return re.sub(r'[\s\[\]().]', '', text or '')


def _drop_unlinked_opening_marker(block, core):
    """`<a id="n2"></a><span class="term">2</span> On July 1…` — the note's number in a plain span, no
    link. The linker strips a marker that is a link, a <sup> or bold, and deliberately never a bare
    span (three letters of prose in a span are not a marker). Here the span is KNOWN to be the marker:
    it opens the block the reference points at and reads exactly as that reference does."""
    for child in block.children:
        if isinstance(child, NavigableString):
            if str(child).strip():
                return
            continue
        if child.name == 'a' and not child.get('href') and not child.get_text(strip=True):
            continue
        if (child.name in ('span', 'i', 'em', 'small', 'font') and child.find(True) is None
                and _marker_core(child.get_text()).lower() == core.lower()):
            child.decompose()
        return


_CONTINUATION_MAX = 4
_ENDS_LIKE_PROSE_RE = re.compile(r'[.!?…;:][\s"\'”’)\]]*$')


def _opens_a_note(el, targeted):
    """`el` is where another note begins: it is, or opens with, an element some link points at."""
    if el.get('id') in targeted or (el.name == 'a' and el.get('name') in targeted):
        return True
    for t in el.find_all(True):
        if t.get('id') in targeted or (t.name == 'a' and t.get('name') in targeted):
            return not _text_before(el, t)
    return False


def _note_continuation(block, targeted):
    """The paragraphs that carry a note on past its first one. Taken only when they are SANDWICHED:
    the run ends where the next note begins. A run that ends at a heading, at the next source page
    (`data-page-start`, set by the normaliser for stitched books) or at the end of its container may
    be the text that follows the notes, and is left out — the last note of a page is never extended.
    Each paragraph must be prose with no link target of its own, and the run is short."""
    if block.name not in ('p', 'blockquote'):
        return []
    run = []
    for sib in block.next_siblings:
        if isinstance(sib, NavigableString):
            if str(sib).strip():
                return []
            continue
        if sib.name == 'br':
            continue
        if sib.has_attr('data-page-start') or sib.find(attrs={'data-page-start': True}):
            return []
        if _opens_a_note(sib, targeted):
            return run
        words = sib.get_text(' ', strip=True)
        if _POINTED_OPENING_RE.match(words):
            return run      # "12. [Translator advised this note should be removed.]" — a note of its own, unlinked
        if (sib.name not in ('p', 'blockquote') or not words or len(run) >= _CONTINUATION_MAX
                or not _ENDS_LIKE_PROSE_RE.search(words)       # "NOTEBOOK II: The Chapter on Money (continuation)"
                or any(_marker_core(a.get_text()) and _POINTED_MARKER_RE.match(_marker_core(a.get_text()))
                       for a in sib.find_all('a', href=True) if '#' in a['href'])):
            return []       # a heading set as a paragraph, or body text carrying markers of its own
        run.append(sib)
    return []


def _text_before(block, target):
    """Whatever prose `block` prints before `target` — empty when the anchor opens the block."""
    seen = []
    for node in block.descendants:
        if node is target:
            break
        if isinstance(node, str):
            seen.append(node)
    return ''.join(seen).strip()


class HeuristicFootnoteDetector(EpubTransform):
    """
    Fallback heuristic footnote detection.

    Uses patterns when no semantic markup is present:
    - Superscript links to anchors (<sup><a>) or links containing superscripts (<a><sup>)
    - Links with small numeric text (likely footnote refs)
    - Elements with IDs matching footnote patterns (fn1, en0001en, filepos*, etc.)
    - Paragraphs starting with numbered anchors (endnote definitions)
    """

    name = "HeuristicFootnoteDetector"
    description = "Fallback heuristic footnote detection"
    plain = ('The always-on FALLBACK: numbered-list / superscript / id-pattern heuristics, used only when '
             'no specific scheme matched. Least reliable — if this is the ONLY detector that fired, the '
             'EPUB is a prime review candidate (a real scheme may have been missed).')

    ID_PATTERNS = [
        r'^fn\d+$', r'^footnote\d+$', r'^note\d+$',
        r'^en\d+$', r'^endnote\d+$',
        r'^fn:\d+$', r'^footnote-\d+$',
        r'^en\d+en$', r'^fn\d+fn$',  # Publisher patterns like en0001en
        r'^filepos\d+$',  # Calibre file position anchors
        r'^[a-z]+\d*fn\d+$',  # Chapter-prefixed: chapter01fn1, introductionfn5
        r'^[a-z]+\d*-fn-?\d+$',  # With dashes: chapter01-fn1, chapter-fn-1
        r'^pg\d+fn\d+$',  # Penguin format: pg400fn39 (page+fn+number)
        r'^pg\d+_fn\d+$',  # Penguin reference format: pg202_fn1
        r'.*intfn\d+$',  # Publisher internal: part0018_split_000_intfn1
        r'.*_FTN-\d+$',  # Publisher FTN format: FTN-1, FTN-2 (Haymarket Books) - prefixed after merge
        r'^FTN-\d+$',  # Publisher FTN format without prefix
        r'.*_fn\d+_\d+$',  # Publisher format with suffixes: part0031_fn87_01
        r'.*fn\d+_\d+$',  # Similar without leading underscore
    ]

    def detect(self, soup) -> bool:
        # Always run as fallback
        return True

    def transform(self, soup, log) -> dict:
        footnotes = []
        noterefs = []
        # Keyed by the LINK, not its target: a note may be referenced twice (Anti-Dühring cites its
        # note 46 from two places) and the second marker was left a dead link.
        seen_ref_ids = set()
        seen_fn_ids = set()

        # Pattern 1a: <sup><a href="#..."> - superscript containing link
        # Skip when inner <a> has a class attribute — in EPUBs, verse numbers use
        # <sup><a class="StartVersenum"> while footnote refs use plain <a> without class.
        for sup in soup.find_all('sup'):
            a_tag = sup.find('a')
            if a_tag and not a_tag.get('class'):
                href = a_tag.get('href', '')
                target_id = self._extract_target_id(href)
                if target_id and id(a_tag) not in seen_ref_ids:
                    seen_ref_ids.add(id(a_tag))
                    noterefs.append({
                        'element': sup,
                        'target_id': target_id,
                        'original_marker': sup.get_text(strip=True),  # Preserve *, †, etc.
                        'strategy': 'heuristic_sup_a'
                    })

        # Pattern 1b: <a><sup> - link containing superscript (Calibre pattern)
        for a_tag in soup.find_all('a'):
            sup = a_tag.find('sup')
            if sup:
                href = a_tag.get('href', '')
                target_id = self._extract_target_id(href)
                if target_id and id(a_tag) not in seen_ref_ids:
                    seen_ref_ids.add(id(a_tag))
                    # Use the <a> as the element since it wraps the sup
                    noterefs.append({
                        'element': a_tag,
                        'target_id': target_id,
                        'original_marker': a_tag.get_text(strip=True),  # Preserve *, †, etc.
                        'strategy': 'heuristic_a_sup'
                    })

        # Pattern 2: ID-based detection for footnote definitions
        # Include 'a' for publisher formats where footnote ID is on anchor (e.g., Haymarket Books)
        for elem in soup.find_all(['p', 'div', 'li', 'aside', 'section', 'blockquote', 'td', 'a']):
            elem_id = elem.get('id', '')
            if elem_id and elem_id not in seen_fn_ids:
                if any(re.match(p, elem_id, re.I) for p in self.ID_PATTERNS):
                    seen_fn_ids.add(elem_id)
                    footnotes.append({
                        'id': elem_id,
                        'element': elem,
                        'type': 'footnote',
                        'strategy': 'heuristic_id'
                    })
                    log(f"    Found footnote def (heuristic id): id={elem_id}")

        # Pattern 3: Paragraphs/blockquotes that ARE footnote definitions
        # Calibre endnote pattern: <p><span><a id="filepos...">1</a>. Content here...</span></p>
        # Key distinction: The footnote NUMBER appears at the START of the element
        # followed by a period and the actual footnote text.
        for elem in soup.find_all(['p', 'blockquote']):
            # Get the text content to check if it starts with a number and period
            elem_text = elem.get_text(strip=True)

            # Check if text starts with "N. " or "N " pattern (footnote definition)
            match = re.match(r'^(\d+)[.\s]', elem_text)
            if not match:
                continue

            fn_num = match.group(1)

            # Now look for the anchor with matching number
            first_a = None
            for child in elem.descendants:
                if hasattr(child, 'name') and child.name == 'a':
                    if child.get_text(strip=True) == fn_num:
                        first_a = child
                        break

            if first_a and first_a.get('id'):
                a_id = first_a.get('id')
                if a_id not in seen_fn_ids:
                    # Additional check: the anchor should have a back-link href
                    # (points back to the in-text reference)
                    has_backlink = first_a.get('href', '').strip() != ''

                    if has_backlink and any(re.match(p, a_id, re.I) for p in self.ID_PATTERNS):
                        seen_fn_ids.add(a_id)
                        footnotes.append({
                            'id': a_id,
                            'element': elem,
                            'type': 'endnote',
                            'strategy': 'heuristic_numbered_anchor'
                        })
                        log(f"    Found endnote def: id={a_id}, num={fn_num}")

        # Pattern 4: Cross-file footnote links (href="pg0XXXfn.html#pgXXXfnYY")
        # Common in Penguin Classics and similar publisher formats
        for a_tag in soup.find_all('a', href=re.compile(r'fn\.html#')):
            href = a_tag.get('href', '')
            target_id = self._extract_target_id(href)
            if target_id and id(a_tag) not in seen_ref_ids:
                seen_ref_ids.add(id(a_tag))
                noterefs.append({
                    'element': a_tag,
                    'target_id': target_id,
                    'original_marker': a_tag.get_text(strip=True),  # Preserve *, †, etc.
                    'strategy': 'heuristic_cross_file_fn'
                })

        # Pattern 5: Bare <a href="#..."> with short symbol/number content (no <sup>)
        # Matches asterisks (*), daggers (†‡), numbers, letters used as footnote refs
        # Also matches bracketed numbers like [1], [2] (common in Marxists.org, Calibre EPUBs)
        # Examples: <a href="#fn1">*</a>, <a href="#note1">1</a>, <a href="#fn2">†</a>, <a href="#intro1">[1]</a>
        # "[*1]": a second, starred series beside the numbered one (The Poverty of Philosophy).
        footnote_symbols = re.compile(r'^(?:\[note\]|\[[a-zA-Z]\]|\[?\d+\]|\[\d{1,3}[a-z]\]|\[(?:aa|bb|cc|dd|ee|ff|gg|hh|ii|jj|kk|ll|mm|nn|oo|pp|qq|rr|ss|tt|uu|vv|ww|xx|yy|zz)\]|\(\d+\)|\[?[*†‡]{1,3}\d{1,3}\]?|\[?\d{1,3}[*†‡]{1,3}\]?|[\[(]?[*†‡§¶#]{1,3}[\])]?|[a-zA-Z]{1,3}\.?)$')
        # "[1*]": an AUTHOR's note series beside the editors' numbered one (Trotsky's The First Five
        # Years of the Communist International, Draper's Marx and the Economic-Jew Stereotype). A verse
        # number never carries a star, so a starred number is a marker even on a classed link
        # (Draper's are `<a class="mia" href="#na">[1*]</a>`).
        starred_number = re.compile(r'^\[?\d{1,3}[*†‡]{1,3}\]?$')
        # "[4a]" (bracketed only): a sub-note added under note 4, cited from inside it (Walters'
        # Foreword to Trotsky's Military Writings vol. 4 — nine notes orphaned without it).
        # Bare digits only when the <a> has an id (indicating a back-linkable reference)
        bare_digit = re.compile(r'^\d{1,3}\.?$')
        for a_tag in soup.find_all('a', href=True):
            # Skip if already in <sup> (handled by Pattern 1a)
            if a_tag.find_parent('sup'):
                continue
            # Skip if contains <sup> (handled by Pattern 1b)
            if a_tag.find('sup'):
                continue
            # Skip if has class — verse numbers and navigation links have classes
            if a_tag.get('class') and not starred_number.match(a_tag.get_text(strip=True)):
                continue

            href = a_tag.get('href', '')
            target_id = self._extract_target_id(href)
            if not target_id or id(a_tag) in seen_ref_ids:
                continue

            # Check if link text looks like a footnote reference
            link_text = a_tag.get_text(strip=True)
            is_match = footnote_symbols.match(link_text)
            # For bare digits (no brackets/symbols), require an id attribute —
            # real footnote refs need an id for back-linking, verse cross-refs often don't
            if not is_match and bare_digit.match(link_text) and a_tag.get('id'):
                is_match = True
            # …or brackets printed around the link: `[<a href="#en176">176</a>]` (the MECW editors'
            # notes of The Civil War in France's drafts — seven left as plain links). A verse
            # cross-reference is never bracketed like this; pattern 7 still has to find a block that
            # opens with the same number before it becomes a note.
            bracketed = False
            if not is_match and bare_digit.match(link_text) and _bracketed(a_tag):
                is_match = bracketed = True
            if is_match and self._is_page_locator(a_tag):
                is_match = False
            if is_match:
                seen_ref_ids.add(id(a_tag))
                noterefs.append({
                    'element': a_tag,
                    'target_id': target_id,
                    # "2]" is a typo for "[2]" (The Bakuninists at Work); print it whole.
                    'original_marker': (('[' + link_text) if re.match(r'^\d+\]$', link_text)
                                        else link_text.strip('[]') if starred_number.match(link_text) else link_text),
                    'strategy': 'heuristic_bare_symbol_link',
                    'bracketed': bracketed,
                })

        # Pattern 6: Footnote definitions under a "Footnotes"/"Notes" heading
        # Common in Calibre EPUBs and Marxists.org format:
        #   <h4>Footnotes</h4>
        #   <p><a href="#backlink" id="intro1">[1]</a> Definition content...</p>
        #   <p><span><a href="#backlink" id="b1">[1]</a></span> Definition content...</p>
        # These definitions have non-standard IDs (intro1, b1, d1) that don't match
        # typical footnote ID patterns, but are clearly footnotes by context.
        footnote_heading_texts = {'footnotes', 'footnote', 'notes', 'endnotes'}
        for heading in soup.find_all(['h3', 'h4', 'h5', 'h6']):
            heading_text = heading.get_text(strip=True).lower()
            if heading_text not in footnote_heading_texts:
                continue

            # Collect following siblings until next heading
            for sibling in heading.find_next_siblings():
                if sibling.name in ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']:
                    break

                if sibling.name not in ['p', 'div']:
                    continue

                # Look for an anchor with an id attribute at/near the start
                # Handles both <a id="..."> and <span><a id="..."></span>
                first_a = sibling.find('a', id=True)
                if not first_a:
                    continue
                # "At/near the start" is the claim: a marker standing mid-paragraph is a REFERENCE
                # out of this block. Walters' Foreword continues note 1 as an indented quotation
                # that cites sub-notes [2]–[4] from its middle, and the quotation became "note 2",
                # orphaned, while the real note 2 was found elsewhere.
                if _text_before_in(sibling, first_a):
                    continue

                a_id = first_a.get('id')
                if not a_id or a_id in seen_fn_ids:
                    continue

                # Verify this anchor has a backlink href (points back to the
                # in-text reference) and contains a short marker like [1]
                has_backlink = first_a.get('href', '').startswith('#')
                marker_text = first_a.get_text(strip=True)
                # "[*1]" too: a second, starred series under the same heading (The Poverty of Philosophy).
                looks_like_marker = bool(re.match(r'^\[?[*†‡]{0,3}\d+\]?$', marker_text))

                if has_backlink and looks_like_marker:
                    seen_fn_ids.add(a_id)
                    footnotes.append({
                        'id': a_id,
                        'element': sibling,
                        'type': 'footnote',
                        'strategy': 'heuristic_footnotes_heading'
                    })
                    log(f"    Found footnote def (under heading): id={a_id}")

        # Pattern 7: the definition is wherever the marker POINTS.
        # Every pattern above recognises a definition by its SHAPE (an id pattern, a "Notes" heading,
        # a backlink on the id-bearing anchor), and marxists.org alone prints a dozen shapes:
        #   <p><span class="term"><a id="note1"></a>1.</span> text</p>            (Grundrisse)
        #   <p><a id="1"></a> <sup class="anote"><a href="#1b">(1)</a></sup> text</p>  (doctoral thesis)
        #   <p><a id="n2"></a><span class="term">2</span> text</p>               (Bakuninists at Work)
        #   <h1>Notes</h1><p><a href="#a1" id="1"><span class="note">[1]</span></a> text</p>  (Palmerston)
        # What they share needs no shape: a marker-text link points FORWARD at an anchor that opens
        # another block, and that block opens with the SAME marker. A contents link fails the marker
        # test, a cross-reference lands mid-paragraph or on a block that opens with prose, and a
        # definition's own backlink points backward.
        order = None
        targeted = None
        for nr in list(noterefs):
            target_id = nr.get('target_id')
            if not target_id or target_id in seen_fn_ids:
                continue
            core = _marker_core(nr.get('original_marker') or '')
            if not _POINTED_MARKER_RE.match(core):
                continue
            if order is None:
                # One pass over the book, not one search per marker: a long book has thousands of
                # markers and a search each took a 300-second conversion past its timeout.
                order, by_id = {}, {}
                for i, t in enumerate(soup.find_all(True)):
                    order[id(t)] = i
                    for key in (t.get('id'), t.get('name') if t.name == 'a' else None):
                        if key:
                            by_id.setdefault(key, t)
            target = by_id.get(target_id)
            if target is None:
                continue
            block = target if target.name in _POINTED_DEF_BLOCKS else target.find_parent(_POINTED_DEF_BLOCKS)
            ref_el = nr.get('element')
            if ref_el is None or (block is not None and ref_el.find_parent(_POINTED_DEF_BLOCKS) is block):
                continue
            # A definition's own backlink points BACKWARD, at the marker — which is a link. A note that
            # stands before its marker (Anti-Dühring's editorial notes are the page before Engels'
            # own, which cite them) is reached at an EMPTY anchor, which no marker is.
            is_bare_anchor = target.name == 'a' and not target.get('href') and not target.get_text(strip=True)
            if order.get(id(target), -1) <= order.get(id(ref_el), 0) and not is_bare_anchor:
                continue
            if block is None and not is_bare_anchor:
                continue
            # …but a link that OPENS its own block and points backward is that block's backlink,
            # whatever it lands on. Capital prints `<span class="info"><a href="#12b" id="A">A.</a>
            # </span> The following passage…` and the marker's spot is an empty anchor closing a
            # body paragraph — so "A." read as a marker, and the next paragraph, "A thing can be a
            # use value, without having value", opened with "the same marker" and left the text
            # as note [A] (prod 2026-11-26).
            if is_bare_anchor and order.get(id(target), -1) <= order.get(id(ref_el), 0):
                ref_block = ref_el.find_parent(_POINTED_DEF_BLOCKS)
                if ref_block is not None and not _text_before(ref_block, ref_el):
                    continue
            # `<p><span class="term">135</span><a id="135"></a> The March Association…` (The Campaign
            # for the German Imperial Constitution): the anchor follows the printed number, and the
            # number is all that precedes it.
            before = _text_before(block, target) if (block is not None and target is not block) else ''
            if before and _marker_core(before).lower() == core.lower():
                before = ''
            stands_before = False
            if is_bare_anchor and (block is None or before):
                stands_before = True
                # The anchor stands just BEFORE the note rather than inside it: between two
                # paragraphs (`<a id="fn06"> </a><p><span class="term">6.</span> …`, the 1844
                # Manuscripts), closing the previous note, or inside the "Footnotes" heading
                # (On Afghanistan). The note is then the next block, with nothing printed between.
                nxt = target.find_next(_POINTED_DEF_BLOCKS)
                between = ''
                for node in target.next_elements:
                    if node is nxt:
                        break
                    if isinstance(node, str):
                        between += node
                block = nxt if (nxt is not None and not between.strip()) else None
                if block is None or ref_el.find_parent(_POINTED_DEF_BLOCKS) is block:
                    continue
            elif before:
                continue
            opening = _POINTED_OPENING_RE.match(block.get_text(' ', strip=True))
            named = False
            if not opening or _marker_core(opening.group(1)).lower() != core.lower():
                # `…the death of Brown<a href="#p001-note"><b>*</b></a>, and…` then, after the letter's
                # signature, `<a id="p001-note"></a><p class="information">BROWN, JOHN (1800-59).
                # American revolutionary…` (Letters of Marx and Engels): the note prints NO marker.
                # A star is never a contents entry or a cross-reference, so a star that points
                # forward at an anchor standing just before a block needs no opening marker to
                # vouch for it — only that the block does not open with some OTHER note's marker
                # (a lone opening letter is prose: "A thing can be…").
                unmarked = (stands_before and _POINTED_SYMBOL_RE.match(core)
                            and order.get(id(target), -1) > order.get(id(ref_el), 0)
                            and (not opening or len(opening.group(1)) == 1 and opening.group(1).isalpha()))
                # `…rotten farce <a href="#p031-note">[note]</a>, Caussidière…` and, after the
                # signature, `<p><a id="p031-note"></a><span class="term"><a href="#p031-cite">Note</a>
                # </span>: Referring to Hegel…` (Letters of Marx and Engels): the marker is the WORD,
                # and the note opens with the same word. Its backlink is vouched for below.
                # The same with a star: `…alienated labor<a href="#p009-note"><b>*</b></a>.` and the
                # note opening `<a href="#p009-9a" id="p009-note"><span class="info">Note:</span></a>
                # MECW has…` (A Contribution to the Critique of Political Economy).
                named = ((core.lower() == 'note' or _POINTED_SYMBOL_RE.match(core))
                         and order.get(id(target), -1) > order.get(id(ref_el), 0)
                         and re.match(r'^note\b', block.get_text(' ', strip=True), re.I))
                if not unmarked and not named:
                    continue
            # When the opening marker is itself a link, it is the note's BACKLINK and returns to this
            # marker. A verse number is the same shape and is not: `<a class="StartVersenum"
            # id="est13_18" href="#esther13_1">18</a>And all Israel cried out…`, reached from a
            # cross-reference "13.8–18", links somewhere else that exists (a study Bible lost two
            # verses to this). A backlink to an id that exists nowhere is a broken backlink, still a note.
            opener = target if (target.name == 'a' and target.get('href')) else next(
                (a for a in block.find_all('a', href=True)
                 if _marker_core(a.get_text()).lower() == core.lower() and not _text_before(block, a)), None)
            if opener is not None and opener.get('class'):
                continue    # a classed number link is a verse number here, as in pattern 1a — even one whose outline entry links back
            if opener is not None:
                back = by_id.get(self._extract_target_id(opener.get('href', '')) or '')
                ref_link = ref_el if ref_el.name == 'a' else (ref_el.find('a') or ref_el)
                # A backlink that lands on an EMPTY anchor names a spot, not another link: the one
                # beside the marker (`[<a href="#n1">1</a>]<a id="r1"></a>`, James's State Capitalism
                # and World Revolution) or the top of the page (Engels' Origin of the Family). Only a
                # backlink to some OTHER link — a verse number's outline entry — says "not this note".
                bare_back = (back is not None and back.name == 'a' and not back.get('href')
                             and not back.get_text(strip=True))
                # …and a note labelled with the WORD "Note" is no verse, whatever its backlink says:
                # the Critique of Political Economy's "Note:" links note 9's marker, a copying slip.
                if back is not None and back is not ref_link and back is not ref_el and not bare_back and not named:
                    continue
            _drop_unlinked_opening_marker(block, core)
            if nr.get('bracketed'):
                _drop_printed_brackets(nr['element'])     # "[<a>176</a>]" reads as the marker alone
            seen_fn_ids.add(target_id)
            # A note that runs to more than one paragraph: Engels/Marx 1842's note 1 continues
            # "Excerpts from the speeches by the deputies … are cited from Sitzungs-Protokolle…" in a
            # paragraph of its own, which the popup left out.
            if targeted is None:
                targeted = {a['href'].split('#', 1)[1] for a in soup.find_all('a', href=True) if '#' in a['href']}
            more = _note_continuation(block, targeted)
            if more:
                wrapper = soup.new_tag('div')
                block.insert_before(wrapper)
                wrapper.append(block.extract())
                for para in more:
                    wrapper.append(para.extract())
                block = wrapper
            footnotes.append({
                'id': target_id,
                'element': block,
                'type': 'footnote',
                'strategy': 'heuristic_pointed_definition'
            })
            log(f"    Found footnote def (marker points at it): id={target_id}")

        log(f"    Total: {len(footnotes)} definitions, {len(noterefs)} references")
        return {'footnotes': footnotes, 'noterefs': noterefs}

    _LOCATOR_BEFORE = re.compile(r'(?:,|;|–|—)\s+$|(?:–|—)$')
    _LOCATOR_SEP_AFTER = re.compile(r'^\s*[,;]\s*$')
    _DIGITS = re.compile(r'^\d{1,4}(?:\s*[–—-]\s*\d{1,4})?$')

    @classmethod
    def _is_page_locator(cls, a_tag):
        """An index entry's page LOCATOR ('Ager Publicus, 471, 483, 490') — a bare number link that
        is NOT a footnote marker. A marker is glued to the text it annotates ('Paris, 1856.1'); a
        locator follows a list separator AND a space, or sits in a comma-separated run of number
        links. Missing this, Grundrisse's index registered ~1,000 locators as note references and
        the reverse-definition lookup then took 31 BODY PARAGRAPHS they pointed at as footnote
        definitions — cutting them (and the real markers inside them) out of the text."""
        if not cls._DIGITS.match(a_tag.get_text(strip=True)):
            return False          # '[1]', '*', 'a' are marker shapes; an index locator is a bare number
        nxt = a_tag.next_sibling
        if isinstance(nxt, NavigableString) and cls._LOCATOR_SEP_AFTER.match(str(nxt)):
            after = nxt.next_sibling
            if getattr(after, 'name', None) == 'a' and cls._DIGITS.match(after.get_text(strip=True)):
                return True       # one of a comma-separated RUN of number links
        prev = a_tag.previous_sibling
        if not (isinstance(prev, NavigableString) and cls._LOCATOR_BEFORE.search(str(prev))):
            return False
        # After a separator is only index-shaped when the BLOCK is an index entry: other number links
        # in it, or hardly any text besides its links ('Darimon, Alfred, 115'). Prose that happens to
        # put a marker after a comma ('the Robinsonades, 1 which…') keeps its marker.
        block = a_tag.find_parent(['p', 'li', 'div', 'dd', 'td']) or a_tag.parent
        links = [x for x in block.find_all('a') if cls._DIGITS.match(x.get_text(strip=True))]
        if len(links) >= 2:
            return True
        rest = block.get_text(' ', strip=True).replace(a_tag.get_text(strip=True), '', 1)
        return len(rest) <= 60 and not re.search(r'[.!?]\s+\w', rest)

    def _extract_target_id(self, href):
        """Extract target ID from href, handling cross-file links."""
        if not href:
            return None

        # Handle #target (same file)
        if href.startswith('#'):
            return href[1:]

        # Handle file.html#target (cross-file) - extract just the anchor
        if '#' in href:
            return href.split('#')[-1]

        return None


class FootnoteConverter(EpubTransform):
    """
    Converts detected footnotes to Hyperlit's canonical format.

    This runs AFTER all footnote detectors and converts the accumulated
    footnotes/noterefs to the format expected by Hyperlit:

    In-text reference:
        <sup fn-count-id="1" id="Fn{timestamp}_{random}" class="footnote-ref">1</sup>

    Footnote definition (stored in footnotes.json):
        {
            "footnoteId": "Fn{timestamp}_{random}",
            "content": "<a fn-count-id=\"1\" id=\"...\"></a><p>Content...</p>"
        }

    This transform modifies the HTML in-place and builds the footnotes_json
    data structure for later output.
    """

    name = "FootnoteConverter"
    description = "Convert footnotes to Hyperlit format"

    def __init__(self):
        self.book_id = None
        self.footnotes_json = []
        self._linking_stats = None  # detected vs linked vs orphaned — recorded into assessment.json

    def detect(self, soup) -> bool:
        # This is run manually after pipeline, not auto-detected
        return False

    def convert(self, soup, all_footnotes, all_noterefs, book_id, log, keep_definitions=False) -> dict:
        """Convert footnotes to Hyperlit format — delegates to the FOOTNOTE_LINK_RULES registry
        (conversion/footnote_link_rules.py), where each linking step is an independently-testable,
        loop-registerable LinkRule (the monolith this replaced is where the aarushi bug lived)."""
        self.book_id = book_id
        result = link_epub_footnotes(soup, all_footnotes, all_noterefs, book_id, log, keep_definitions)
        self.footnotes_json = result['footnotes_json']
        self._linking_stats = result['linking_stats']
        return {'footnotes_json': result['footnotes_json'], 'id_mapping': result['id_mapping']}

    def transform(self, soup, log) -> dict:
        # This method exists for interface compatibility but
        # the actual work is done by convert() which takes more params
        return {'footnotes_json': []}
