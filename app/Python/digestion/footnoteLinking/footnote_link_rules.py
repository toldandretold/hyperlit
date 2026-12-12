"""EPUB footnote LINKING as an ordered registry of LinkRule units (was the monolithic
`FootnoteConverter.convert`). Each rule is a small, independently unit-testable step that mutates a
shared `FootnoteLinkContext`; the registry order IS the pipeline order. A new EPUB footnote variant
is absorbed by ADDING a rule (op:add + op:register into FOOTNOTE_LINK_RULES), not by editing a
300-line method — which is what no model could do reliably (the aarushi nested-noteref bug lived here).

This is a PURE extraction of the original method — the rules preserve its exact logic and ordering,
including the in-place mutation of the caller's `all_footnotes` list (reverse-definition appends to
it, and epub_normalizer's `_write_assessment` reads it afterwards).
"""
import re

from bs4 import BeautifulSoup, NavigableString

from shared.link_base import LinkRule, run_link_rules     # was `.link_base` (link_base moved to shared/)
from shared.fnids import footnote_id

_BLOCK_TAGS = {'p', 'div', 'li', 'aside', 'section', 'blockquote', 'td'}


# ---------------------------------------------------------------------------
# Shared context (the state the monolith threaded through its phases)
# ---------------------------------------------------------------------------
class FootnoteLinkContext:
    def __init__(self, soup, all_footnotes, all_noterefs, book_id, keep_definitions=False):
        self.soup = soup
        self.book_id = book_id
        # The source asked for its notes to STAY printed where they stand (see DefinitionElementRemover).
        self.keep_definitions = keep_definitions
        # SAME list reference (not a copy): reverse-definition appends in place, and
        # epub_normalizer._write_assessment reads `all_footnotes` after convert() returns.
        self.all_footnotes = all_footnotes
        self.all_noterefs = all_noterefs               # reverse-mapping REASSIGNS this (new list)
        self.all_footnote_ids = {fn.get('id', '') for fn in all_footnotes if fn.get('id')}
        self.id_aliases = {}                            # second id on a definition -> the id it was registered under
        self.id_mapping = {}                            # old_id -> {new_id, count, content, element, ...}
        self.footnotes_json = []
        self.used_ref_ids = set()
        self.linked_targets = set()                     # def ids that got a SURVIVING in-text link
        self.converted_refs = 0
        self.numeric_count = 1
        self.backlinks_excluded = 0
        self.nested_excluded = 0
        self.linking_stats = None


# ---------------------------------------------------------------------------
# Helper functions (were FootnoteConverter methods — pure, no instance state)
# ---------------------------------------------------------------------------
# A definition's own printed marker, as the whole text of its leading link/superscript:
# "5" / "5." / "[5]" / "(5)" / "5)" / "91a" / "[A]" / "*" / "a.".
# A run of SYMBOLS may be longer than three: a page with five notes marks them * ** *** **** *****
# (marxists.org, Theories of Surplus-Value), and "****" left in place printed the note as
# "**** In the manuscript: …". Letters stay capped at three — a longer run of letters is a word.
_SYMBOL_MARKER = r'[\*†‡§¶#+]{1,8}'
# "[1.]": the full stop may stand INSIDE the bracket (A Contribution to the Critique, 1859 — 55 notes
# printed "[30] [1.] Not only…" with the source's own label left in, in the popup and the notes section).
_LEADING_MARKER_RE = re.compile(r'^(?:[\[(]?\d+[a-zA-Z]?\.?[\])]?\.?|[\[(][a-zA-Z]{1,3}[\])]\.?|[\*†‡§¶#a-zA-Z]{1,3}\.?|[\[(]?' + _SYMBOL_MARKER + r'[\])]?\.?'
                                r'|[\[(]?[\*†‡]{1,3}\d{1,3}[\])]?\.?'      # "[*1]": a second, starred series
                                r'|[\[(]?\d{1,3}[\*†‡]{1,3}[\])]?\.?'   # "1*.": an author's series beside the editors' (Trotsky, Draper)
                                # "XIII." / "9α.": Draper's own notes are roman beside the editors' arabic,
                                # and a note added after 9 is 9α (Marx and Engels on Women's Liberation).
                                # Left in, the label was a backlink to an anchor the conversion removed.
                                r'|[\[(]?[ivxlcIVXLC]{1,7}[\])]?\.?|[\[(]?\d{1,3}[α-ω][\])]?\.?)$')
# Inline wrappers a publisher puts AROUND that link (marxists.org: <span class="info"><a …>1.</a></span>).
_MARKER_WRAPPERS = ('span', 'b', 'strong', 'small', 'font')
# The number printed BOLD with no link at all — `<a id="n5"></a><strong>5.</strong> The German…`
# (marxists.org's MECW notes). Digits are required: three letters of bold prose are not a marker.
_BOLD_NUMBER_RE = re.compile(r'^[\[(]?(\d{1,4})[a-zA-Z]?\.?[\])]?\.?$')


def _marker_core(elem):
    """The <a>/<sup> that IS the definition's printed marker, when `elem` is it or merely wraps it.

    A wrapper only counts when the marker link is ALL it holds — `<span>The</span> rest` is prose,
    and three letters of prose match the symbol-marker shape, so a bare span is never a marker."""
    while elem is not None and elem.name in _MARKER_WRAPPERS:
        # An empty id anchor beside the marker prints nothing (The German Ideology:
        # `<span class="term"><a id="p79"></a><a href="#3a">3.</a></span>`), so it does not stop the
        # wrapper holding "only the marker" — the note was reprinted "[18] 3. N.B. — …" before.
        # …nor does the label's own full stop set beside the link (`<span class="term"><a id="n1"></a>
        # <a href="#r1">1</a>.</span>`, James's State Capitalism and World Revolution).
        children = [c for c in elem.children
                    if ((hasattr(c, 'name') and c.name and not _is_empty_anchor(c))
                        or (isinstance(c, NavigableString) and str(c).strip(' \n\t.:)')))]
        if len(children) != 1 or not getattr(children[0], 'name', None):
            return None
        elem = children[0]
    if elem is None or elem.name not in ('a', 'sup'):
        return None
    text = elem.get_text().strip()
    if _LEADING_MARKER_RE.match(text):
        return elem
    # The note's label is the WORD its marker printed — "[note]" in the text, `<a href="#p031-cite">
    # Note</a>: Referring to Hegel…` opening the note (Letters of Marx and Engels). Only as a BACKLINK:
    # a note may well open with the plain word "Note".
    if elem.name == 'a' and (elem.get('href') or '').startswith('#') and text.lower().rstrip(':') == 'note':
        return elem
    return None


def _is_bold_number(elem):
    """`<strong>5.</strong>` / `<b>[12]</b>` opening a definition: the note's printed number, unlinked.
    A four-digit number that reads as a YEAR is left alone — a note can open "<b>1848.</b> The…"."""
    if elem is None or elem.name not in ('strong', 'b'):
        return False
    m = _BOLD_NUMBER_RE.match(elem.get_text().strip())
    return bool(m) and not (len(m.group(1)) == 4 and 1500 <= int(m.group(1)) <= 2099)


def _is_empty_anchor(elem):
    """The definition's own id target — `<a id="n5"></a>` — which carries no text and so cannot be
    what the note opens with: the marker, if any, is whatever follows it."""
    return (elem is not None and elem.name == 'a' and not elem.get('href')
            and not elem.get_text(strip=True) and not elem.find(True))


def strip_leading_footnote_number(content):
    """Remove leading footnote numbers/symbol markers from a definition's content
    ('5. Text' / '[5] Text' / '<sup>5</sup>. Text' / '* Text' → 'Text').

    The marker is the SOURCE's number for the note; Hyperlit numbers notes itself, across the whole
    book, so a printed "1." left in the text contradicts the marker the reader just tapped (every
    chapter of a marxists.org work restarts at 1). It is usually a back-link to the reference —
    `<a href="#ref">1.</a>`, `<sup><a …>(1)</a></sup>`, `<a class="anote">[1]</a>` — sometimes
    inside an inline wrapper."""
    if not content:
        return content
    soup = BeautifulSoup(content, 'html.parser')

    def strip_marker_element(container):
        first_elem = None
        for child in container.children:
            if hasattr(child, 'name') and child.name:
                if _is_empty_anchor(child):
                    continue                    # the id target, not the opening of the note
                first_elem = child
                break
            elif isinstance(child, NavigableString) and str(child).strip():
                break
        core = _marker_core(first_elem) if first_elem is not None else None
        if core is not None and core is not first_elem and first_elem.find(_is_empty_anchor):
            # Keep the wrapper's empty id anchor(s) — something may link to them — and drop only
            # the marker and the wrapper around it.
            core.decompose()
            for t in list(first_elem.find_all(string=True, recursive=False)):
                if not str(t).strip(' \n\t.:)'):
                    t.extract()             # the label's own "." goes with it
            next_sib = first_elem.next_sibling
            first_elem.unwrap()
            if next_sib and isinstance(next_sib, NavigableString):
                next_sib.replace_with(re.sub(r'^[\.\s]+', '', str(next_sib)))
            return True
        # The note's label as a plain word in a span ("<span class="info">Note:</span> MECW has…" —
        # its backlink was dead and unwrapped first). Only the WHOLE wrapper reading "Note:".
        if (first_elem is not None and core is None and first_elem.name in _MARKER_WRAPPERS
                and re.match(r'^note[:.]$', first_elem.get_text(strip=True), re.I)):
            core = first_elem
        if first_elem is not None and (core is not None or _is_bold_number(first_elem)):
            next_sib = first_elem.next_sibling
            first_elem.decompose()
            if next_sib and isinstance(next_sib, NavigableString):
                text = str(next_sib)
                # "Note: Referring…" — a word label is followed by a colon, a number by a dot.
                next_sib.replace_with(re.sub(r'^\s*:\s*|^[\.\s]+', '', text))
            return True
        return False

    strip_marker_element(soup)
    for p_tag in soup.find_all('p'):
        strip_marker_element(p_tag)
    content = str(soup)
    # The note's own empty id anchor may stand before a PLAIN-TEXT number: Engels' Condition of the
    # Working Class prints `<p><a id="p012-9"></a>9. Dr. Cowan, …`, and the number was printed in the note.
    lead = re.match(r'^(?:\s*<a id="[^"]*">\s*</a>)*', content).group(0)
    content = content[len(lead):]
    for pattern in (r'^\s*\[\d+\.?\]\s*\.?\s*', r'^\s*\d+\.\s+', r'^\s*\d+\s*\)\s*',
                    r'^\s*\(\d+\)\s*', r'^\s*[\*†‡§¶#]+\s*'):
        content = re.sub(pattern, '', content, count=1)
    return (lead.strip() + content.strip()) if lead.strip() else content.strip()


def extract_footnote_content(elem, old_id):
    """Extract a footnote definition's content (handling the empty/numeric/symbol <a>-marker case
    where the content is in following siblings, and stripping back-links + leading markers)."""
    if elem.name == 'a':
        elem_text = elem.get_text(strip=True)
        is_empty = not elem_text
        is_numeric = bool(re.match(r'^\d+\.?$', elem_text))
        is_symbol_marker = bool(re.match(r'^(?:[\*†‡§¶#a-zA-Z]{1,3}|' + _SYMBOL_MARKER + r')\.?$', elem_text))
        if is_empty or is_numeric or is_symbol_marker:
            sibling_content = []
            for sibling in elem.next_siblings:
                if hasattr(sibling, 'name') and sibling.name:
                    if sibling.name == 'a' and sibling.get('id'):
                        break
                    sibling_content.append(str(sibling))
                elif str(sibling).strip():
                    # output_ready, not str(): str() of a text node UN-escapes it, and the next
                    # parse reads "&lt;As Opdyke calls …&gt;" as a tag and drops the words.
                    sibling_content.append(sibling.output_ready().strip())
            if sibling_content:
                return ''.join(sibling_content)

    content_parts = []
    for child in elem.children:
        # `child.name`, not hasattr: a text node HAS a `name` (None), so hasattr sent every loose
        # run of text down the tag branch and through str(), which un-escapes it.
        if getattr(child, 'name', None):
            if child.name == 'a':
                if ('backlink' in child.get('class', []) or child.get('epub:type', '') == 'backlink'
                        or child.get('role', '') == 'doc-backlink'):
                    continue
            content_parts.append(str(child))
        else:
            # Escaped (see above): Marx's <insertions> are text, and must stay text. Not stripped:
            # the space between two runs ("Jahrbuch, <sup>2</sup> 1896") is part of the text.
            content_parts.append(child.output_ready())
    content = ''.join(content_parts).strip()
    if not content:
        content = elem.decode_contents()
    content = strip_leading_footnote_number(content)
    if content and not content.startswith('<p') and not content.startswith('<div'):
        content = f'<p>{content}</p>'
    return content


def convert_noteref_element(elem, new_id, fn_count, soup) -> bool:
    """Convert an in-text reference to the canonical <sup class="footnote-ref">. Returns True iff a
    marker was actually emitted — False if the element was detached (so the caller doesn't count a
    phantom conversion that orphans the definition)."""
    if elem.parent is None:
        return False
    # The marker hugs the word it follows ("Rochefort¹"), so the space before it goes. But the
    # source's space may have been the only thing parting the two WORDS — "Laguerre [11]and",
    # "Bolchevisme [9] Apr." — and dropping it printed "Laguerre¹¹and" and left "Laguerreand" in
    # every plain-text use of the paragraph (search, audio, the source check). Where the source set
    # the marker apart from its words, the space is kept on the far side instead.
    spaced = bool(re.search(r'\s$', elem.get_text() or ''))
    prev = elem.previous_sibling
    if prev and isinstance(prev, NavigableString):
        stripped = prev.rstrip()
        if stripped != prev:
            spaced = True
            prev.replace_with(NavigableString(stripped))
    if elem.name == 'sup':
        elem.clear()
        elem['fn-count-id'] = str(fn_count)
        elem['id'] = new_id
        elem['class'] = 'footnote-ref'
        elem.string = str(fn_count)
        if spaced:
            _space_after_marker(elem)
        return True
    elif elem.name == 'a':
        new_sup = soup.new_tag('sup')
        new_sup['fn-count-id'] = str(fn_count)
        new_sup['id'] = new_id
        new_sup['class'] = 'footnote-ref'
        new_sup.string = str(fn_count)
        elem.replace_with(new_sup)
        if spaced:
            _space_after_marker(new_sup)
        return True
    return False


def _space_after_marker(sup):
    """Put a space between a converted marker and a WORD glued to its far side. Punctuation and
    text that already starts with a space are left alone ("Rochefort¹, Déroulède")."""
    nxt = sup.next_sibling
    if isinstance(nxt, NavigableString) and type(nxt) is NavigableString and re.match(r'\w', str(nxt)):
        nxt.replace_with(NavigableString(' ' + str(nxt)))


def _new_fn_id():
    return footnote_id()


# ---------------------------------------------------------------------------
# The rules (one phase each — order matters; the registry list IS the order)
# ---------------------------------------------------------------------------
class ReverseDefinitionLookup(LinkRule):
    name = 'reverse_definition'
    description = "Find footnote definitions whose id matches a ref target but no detector caught them."

    def apply(self, ctx, log=None):
        unmatched_targets = set()
        for ref in ctx.all_noterefs:
            target_id = ref.get('target_id', '')
            if target_id and target_id not in ctx.all_footnote_ids:
                unmatched_targets.add(target_id)
        if not unmatched_targets:
            return
        log(f"  Reverse-definition lookup: {len(unmatched_targets)} unmatched targets")
        id_lookup = {e.get('id', ''): e for e in ctx.soup.find_all(id=True) if e.get('id')}
        found = skipped = 0
        for target_id in unmatched_targets:
            elem = id_lookup.get(target_id)
            if elem is None:
                continue
            if elem.name not in _BLOCK_TAGS:
                skipped += 1
                continue
            ctx.all_footnotes.append({'id': target_id, 'element': elem,
                                      'type': 'footnote', 'strategy': 'reverse_definition'})
            ctx.all_footnote_ids.add(target_id)
            found += 1
        log(f"  Found {found} definitions via reverse-definition lookup (skipped {skipped} non-block elements)")


class ReverseRefMapping(LinkRule):
    name = 'reverse_mapping'
    description = "Find <a href='#fnId'> in-text refs no detector caught (skipping definition backlinks)."

    def apply(self, ctx, log=None):
        seen_ref_targets = {ref.get('target_id', '') for ref in ctx.all_noterefs}
        additional_refs = []
        for a_tag in ctx.soup.find_all('a', href=True):
            href = a_tag.get('href', '')
            if not href.startswith('#'):
                continue
            target_id = href[1:]
            if target_id in seen_ref_targets or target_id not in ctx.all_footnote_ids:
                continue
            is_backlink = any(re.search(r'\b(footnote|endnote|note)\b', ' '.join(p.get('class', [])), re.I)
                              for p in a_tag.parents)
            if is_backlink:
                continue
            seen_ref_targets.add(target_id)
            additional_refs.append({'element': a_tag, 'target_id': target_id,
                                    'original_marker': a_tag.get_text(strip=True), 'strategy': 'reverse_mapping'})
        # A marker the source forgot to LINK, found from the note's side. Draper's Marx and the
        # Economic-Jew Stereotype (marxists.org) prints `<a class="mia" id="fd">[4*]</a>` with no href,
        # and `<a id="f23" ref="#n23">[23]</a>` (a typo for href) — yet each note opens with a backlink
        # to that very anchor (`<a href="#fd" id="nd">4*.</a>`). The backlink names the anchor and the
        # anchor prints the note's own marker: two independent agreements, so it is the reference.
        # Refused when the anchor already links somewhere, prints a different marker, or sits inside
        # the note itself.
        def core(t):
            return re.sub(r'[\s\[\]().]', '', t or '')
        for fn in ctx.all_footnotes:
            fid, elem = fn.get('id', ''), fn.get('element')
            if not fid or elem is None or fid in seen_ref_targets:
                continue
            back = next((a for a in elem.find_all('a', href=True) if _marker_core(a) is not None), None)
            if back is None or not back.get('href', '').startswith('#'):
                continue
            if elem.get_text(strip=True)[:len(back.get_text(strip=True))] != back.get_text(strip=True):
                continue                                  # the backlink must OPEN the note
            target = ctx.soup.find(id=back['href'][1:])
            if (target is None or target.name != 'a' or target.get('href')
                    or target in elem.descendants
                    or not core(target.get_text()) or core(target.get_text()) != core(back.get_text())):
                continue
            seen_ref_targets.add(fid)
            additional_refs.append({'element': target, 'target_id': fid,
                                    # "[23]" -> "23", so a numbered note is renumbered book-wide
                                    # like every other one instead of printing the source's 23
                                    # beside the book's own note 23.
                                    'original_marker': target.get_text(strip=True).strip('[]()'),
                                    'strategy': 'reverse_mapping_unlinked_marker'})
        ctx.all_noterefs = ctx.all_noterefs + additional_refs
        log(f"  Found {len(additional_refs)} additional refs via reverse-mapping, total: {len(ctx.all_noterefs)}")


class MarkerBacklinkStripper(LinkRule):
    name = 'marker_backlink_strip'
    description = ("Remove a note's label when it links back to the in-text marker citing that note — "
                   "decided by where it points, whatever it prints ({1} / 4, / 1: / Return to Text).")

    # A label is one token ("{1}", "4,", "1:") up to this long, or a back-link word ("Return to Text").
    # Anything else linking back to the marker is words the note says ("as stated above") and is kept.
    _MAX_LABEL = 20

    def apply(self, ctx, log=None):
        """The marker becomes a Hyperlit footnote and loses its id, so the note's way back to it is a
        dead link — in the popup and in the notes section alike. Label SHAPES were matched one source
        at a time ("5." / "[5]" / "(5)" / "[1.]"…) and every new one leaked: `{1}` (Lenin's Collected
        Works, 25 notes in one book), `4,` (Trotsky), `1:` (Walters), `&gt;2.` (Dialectics of Nature),
        a trailing "Return to Text" after an empty-anchor note (Engels 1844). Where it POINTS is what
        makes it a back-link: at the marker that cites this very note. Its id goes with it, as it did
        when the shape matched: cross-references reach a note through the id mapping, not the DOM."""
        marker_target = {}
        for nr in ctx.all_noterefs:
            el, target = nr.get('element'), nr.get('target_id', '')
            if el is None or not target:
                continue
            target = ctx.id_aliases.get(target, target)
            carriers = [el] + el.find_all(id=True)
            parent = el.parent
            while parent is not None and parent.name in ('sup', 'span', 'small') and len(carriers) < 6:
                carriers.append(parent)
                parent = parent.parent
            for c in carriers:
                if c.get('id'):
                    marker_target.setdefault(c['id'], target)
        if not marker_target:
            return
        stripped = 0
        for fn in ctx.all_footnotes:
            fid, elem = fn.get('id', ''), fn.get('element')
            if not fid or elem is None or elem.parent is None:
                continue
            ids = {fid} | set(fn.get('alias_ids') or ())
            scope = [elem]
            if elem.name == 'a' and not elem.get_text(strip=True):
                for sib in elem.next_siblings:      # the note is the text AFTER its empty anchor
                    if getattr(sib, 'name', None) == 'a' and sib.get('id'):
                        break
                    if getattr(sib, 'name', None):
                        scope.append(sib)
            for block in scope:
                for a_tag in list(block.find_all('a', href=True)) + ([block] if block.name == 'a' and block.get('href') else []):
                    href = a_tag.get('href', '')
                    if not href.startswith('#') or marker_target.get(href[1:]) not in ids:
                        continue
                    label = re.sub(r'\s+', ' ', a_tag.get_text()).strip()   # "Return⏎to Text" (Engels 1844)
                    if _BACKLINK_WORD_RE.match(label) or (' ' not in label and len(label) <= self._MAX_LABEL):
                        self._strip(a_tag, elem)
                        stripped += 1
                    elif ' ' in label and a_tag is not elem and len(label.split(' ', 1)[0]) <= 6:
                        # The link wraps the label AND the note's first words — Grundrisse prints
                        # `<a href="#ref" …>4. 50</a>: material of labour`. Only the label goes; the
                        # words stay, unlinked ("50: material…").
                        a_tag.replace_with(NavigableString(label.split(' ', 1)[1]))
                        stripped += 1
        if stripped:
            log(f"  Removed {stripped} note label(s) linking back to their own marker")

    @staticmethod
    def _strip(a_tag, note):
        leading = not _text_before_in(note, a_tag)
        # A wrapper that prints only the label (`<sup><a …>[13]</a></sup>`) goes with it.
        target = a_tag
        while (target.parent is not None and target.parent is not note
               and target.parent.name in ('sup', 'span', 'small', 'b', 'strong')
               and target.parent.get_text(strip=True) == a_tag.get_text(strip=True)
               and not target.parent.get('id')):
            target = target.parent
        prev, nxt = target.previous_sibling, target.next_sibling
        if a_tag is note:
            del a_tag['href']
            a_tag.clear()
        else:
            target.decompose()
        after = str(nxt) if isinstance(nxt, NavigableString) else None
        # "[<a>RETURN</a>]": the printed brackets go too.
        if (isinstance(prev, NavigableString) and str(prev).rstrip().endswith('[')
                and after is not None and after.lstrip().startswith(']')):
            prev.replace_with(NavigableString(str(prev).rstrip()[:-1].rstrip()))
            after = after.lstrip()[1:]
        # The label's own punctuation after it ("<a>1</a>. The…", "<a>1</a>: The…").
        if leading and after is not None:
            after = re.sub(r'^\s*[.,:;)\]]+\s*', '', after)
        if after is not None and after != str(nxt):
            nxt.replace_with(NavigableString(after))


def _text_before_in(container, target):
    """Whatever `container` prints before `target` (for an empty-anchor note, the anchor's siblings)."""
    if container is target:
        return ''
    seen = []
    nodes = container.descendants if target in container.descendants else container.next_elements
    for node in nodes:
        if node is target:
            break
        if isinstance(node, NavigableString):
            seen.append(str(node))
    return ''.join(seen).strip()


class IdMappingBuilder(LinkRule):
    name = 'id_mapping'
    description = "Assign each definition a new Hyperlit id + extract its content (the link decision table)."

    def apply(self, ctx, log=None):
        count = 1
        for fn in ctx.all_footnotes:
            old_id = fn.get('id', '')
            if not old_id:
                continue
            elem = fn.get('element')
            content_html = extract_footnote_content(elem, old_id) if elem else ""
            ctx.id_mapping[old_id] = {'new_id': _new_fn_id(), 'count': count,
                                      'content': content_html, 'element': elem}
            for alias in fn.get('alias_ids') or ():
                ctx.id_aliases.setdefault(alias, old_id)   # a second id on the same note
            count += 1


class NoterefConverter(LinkRule):
    name = 'noteref_convert'
    description = ("Convert each in-text reference to <sup>, skipping detached/backlink/nested ones "
                  "(the nested-dedup that fixed aarushi) and handling multiply-referenced defs.")

    def apply(self, ctx, log=None):
        # A noteref INSIDE a definition is a back-pointer; one nested in another ref is a double-detect.
        def_elem_ids = {id(fn['element']) for fn in ctx.all_footnotes if fn.get('element') is not None}
        noteref_elem_ids = {id(nr['element']) for nr in ctx.all_noterefs if nr.get('element') is not None}

        # Built before any marker is converted (a converted marker loses its id).
        marker_hops = {a['id']: a['href'][1:] for a in ctx.soup.find_all('a', id=True, href=True)
                       if a['href'].startswith('#')}

        def resolve(target_id, elem=None):
            if target_id not in ctx.id_mapping:
                target_id = ctx.id_aliases.get(target_id, target_id)
            if target_id not in ctx.id_mapping and elem is not None:
                # A marker pointing at ANOTHER marker of the same note: Left-Wing Communism's second
                # "[30]" links `#p008-b30`, the id of the first [30], which links the note. Follow
                # one hop to where that marker goes.
                hop = marker_hops.get(target_id)
                if hop is not None:
                    hop = ctx.id_aliases.get(hop, hop)
                    note = ctx.id_mapping.get(hop, {}).get('element')
                    # …never back into the note this link stands in: a note's own backlink points at
                    # its marker, which points at the note (`<td><a href="#ref1" id="fn1">1</a></td>`).
                    own = (elem.get('id') == hop or note is elem
                           or (note is not None and any(anc is note for anc in elem.parents)))
                    if hop in ctx.id_mapping and not own:
                        return hop
            return target_id if target_id in ctx.id_mapping else None

        def link(noteref, target_id):
            elem = noteref['element']
            original_marker = noteref.get('original_marker', '')
            mapping = ctx.id_mapping[target_id]
            new_id = mapping['new_id']
            if new_id in ctx.used_ref_ids:
                new_id = _new_fn_id()
                mapping.setdefault('_duplicate_entries', []).append(new_id)
            ctx.used_ref_ids.add(new_id)
            if original_marker and not original_marker.isdigit():
                display_marker = original_marker
                mapping['original_marker'] = original_marker
            else:
                display_marker = ctx.numeric_count
                mapping['original_marker'] = None
                ctx.numeric_count += 1
            mapping['display_marker'] = display_marker
            if convert_noteref_element(elem, new_id, display_marker, ctx.soup):
                ctx.converted_refs += 1
                ctx.linked_targets.add(target_id)

        inside_a_definition = []
        for noteref in ctx.all_noterefs:
            target_id = noteref.get('target_id', '')
            elem = noteref.get('element')
            if not target_id or not elem:
                continue
            if elem.parent is None:
                continue
            host = next((anc for anc in elem.parents if id(anc) in def_elem_ids), None)
            if host is not None:
                inside_a_definition.append((noteref, host))
                continue
            if any(id(anc) in noteref_elem_ids for anc in elem.parents):
                ctx.nested_excluded += 1
                continue
            target_id = resolve(target_id, elem)
            if target_id is not None:
                link(noteref, target_id)

        # A link inside a definition is normally its back-pointer. It is a real citation when it
        # points at ANOTHER definition that nothing in the body cites: an editor's note on the
        # author's own footnote (Lenin's "…in Schmollers Jahrbuch,[29] 1896.—Lenin", where [29] is
        # the editors'). Only where the notes stay printed in the text, so the marker is ordinary
        # body content, and only for a note that would otherwise be orphaned.
        for noteref, host in inside_a_definition:
            target_id = resolve(noteref.get('target_id', '')) if ctx.keep_definitions else None
            elem = noteref['element']
            # …and when the note it cites is ALREADY cited from the body, it is a second marker for that
            # note, numbered as the first: The Civil War in France's editors' note "al" ends
            # "“Decentralization” should read “Décembrization.” [122]", citing endnote 122, which the body
            # cites too — left as a link to the old id it was dead, then printed as plain "[122]".
            if (target_id is not None and target_id in ctx.linked_targets and elem.parent is not None
                    and ctx.id_mapping[target_id].get('element') is not host
                    and not _CROSS_REF_RE.match(elem.get_text(strip=True))     # "see fn." keeps its word: CrossReferenceLinker
                    and not any(id(anc) in noteref_elem_ids for anc in elem.parents)):
                mapping = ctx.id_mapping[target_id]
                new_id = _new_fn_id()
                ctx.used_ref_ids.add(new_id)
                if convert_noteref_element(elem, new_id, mapping.get('display_marker', mapping['count']), ctx.soup):
                    mapping.setdefault('_duplicate_entries', []).append(new_id)
                    for old_id, m in ctx.id_mapping.items():
                        if m.get('element') is host:
                            m['content'] = extract_footnote_content(host, old_id)
                continue
            if (target_id is None or target_id in ctx.linked_targets or elem.parent is None
                    or ctx.id_mapping[target_id].get('element') is host
                    or any(id(anc) in noteref_elem_ids for anc in elem.parents)):
                ctx.backlinks_excluded += 1
                continue
            link(noteref, target_id)
            # The host's content was extracted before this marker existed; take it again, or the
            # reprinted note shows the dead link (which StrayLinkCleaner then empties).
            for old_id, mapping in ctx.id_mapping.items():
                if mapping.get('element') is host:
                    mapping['content'] = extract_footnote_content(host, old_id)


# A note citing ANOTHER note by number, as a link: "Peretz (<a href="#n1">n1</a>), v. II, p. 229" —
# note 1 is where the work is cited in full (Draper's Israel's Arab Minority, 37 of them). The text is
# a reference, not a marker shape, so no detector took it, and the stray-link pass deleted it with its
# words: "Peretz (), v. II, p. 229".
# …or with no number at all: "Kirk (see <a href="#nb">fn.</a> on p. 90)", "(See <a>footnote</a> on p. 90)".
# "Cf. footnote 19" (Luxemburg's Polish Question foreword) and "Notes 21" (Trotsky's First Five Years) name
# their note in full; left unrecognised, each was a dead link printed as plain words.
_CROSS_REF_RE = re.compile(r'^(?:ref\.?\s*)?(?:(?:n|fn|notes?|footnote)\.?\s*\d{1,4}[a-z]?|fn\.?|footnote|note)$', re.I)


# A note's way back, printed as a WORD: "… gas lighting. [<a href="#p000-f1">RETURN</a>]" (Lafargue's
# Public Services). It points at the marker's old id, which the conversion replaces, so it is a dead
# link at the end of every note — in the printed notes and in each popup alike.
_BACKLINK_WORD_RE = re.compile(r'^(?:return|back|top|back to text|return to text|↩|↑|\^)$', re.I)


class BacklinkWordStripper(LinkRule):
    name = 'backlink_word_strip'
    description = 'Remove a note\'s "[RETURN]" / "↩" backlink (and its printed brackets) before the note is read.'

    def apply(self, ctx, log=None):
        stripped = 0
        for fn in ctx.all_footnotes:
            elem = fn.get('element')
            if elem is None:
                continue
            for a_tag in list(elem.find_all('a', href=True)):
                if not a_tag['href'].startswith('#') or not _BACKLINK_WORD_RE.match(a_tag.get_text(strip=True)):
                    continue
                prev, nxt = a_tag.previous_sibling, a_tag.next_sibling
                if (isinstance(prev, NavigableString) and str(prev).rstrip().endswith('[')
                        and isinstance(nxt, NavigableString) and str(nxt).lstrip().startswith(']')):
                    prev.replace_with(NavigableString(str(prev).rstrip()[:-1].rstrip()))
                    nxt.replace_with(NavigableString(str(nxt).lstrip()[1:]))
                a_tag.decompose()
                stripped += 1
        if stripped:
            log(f"  Removed {stripped} word backlink(s) (\"[RETURN]\") from notes")


class CrossReferenceLinker(LinkRule):
    name = 'cross_reference_link'
    description = ("Turn a link that cites another note by number (\"n1\", \"note 7\") into a marker that "
                   "opens that note, instead of a dead link the stray-link pass would delete.")

    def apply(self, ctx, log=None):
        hosts = {id(fn['element']): fn['element'] for fn in ctx.all_footnotes if fn.get('element') is not None}
        touched, linked = [], 0
        for a_tag in list(ctx.soup.find_all('a', href=True)):
            href = a_tag.get('href', '')
            if not href.startswith('#') or a_tag.parent is None:
                continue
            target_id = href[1:]
            if target_id not in ctx.id_mapping:
                target_id = ctx.id_aliases.get(target_id, target_id)
            mapping = ctx.id_mapping.get(target_id)
            if mapping is None or not _CROSS_REF_RE.match(a_tag.get_text(strip=True)):
                continue
            host = next((anc for anc in a_tag.parents if id(anc) in hosts), None)
            if host is not None and mapping.get('element') is host:
                continue                    # the note's own label pointing at itself
            # "(See Note 40)" keeps its word: the reader then sees "See Note ⁴⁰" with the book's own
            # number for that note. "n1" is shorthand for the number alone.
            word = re.match(r'^\s*(footnote|notes?|fn\.)', a_tag.get_text(), re.I)
            if word:
                a_tag.insert_before(NavigableString(word.group(1) + ' '))
            new_id = _new_fn_id()
            ctx.used_ref_ids.add(new_id)
            if convert_noteref_element(a_tag, new_id, mapping.get('display_marker', mapping['count']), ctx.soup):
                mapping.setdefault('_duplicate_entries', []).append(new_id)
                ctx.linked_targets.add(target_id)
                linked += 1
                if host is not None:
                    touched.append(host)
        # A citing note's content was extracted before its cross-reference became a marker.
        for host in touched:
            for old_id, mapping in ctx.id_mapping.items():
                if mapping.get('element') is host:
                    mapping['content'] = extract_footnote_content(host, old_id)
        if linked:
            log(f"  Linked {linked} cross-reference(s) to other notes")


class LinkingStatsRecorder(LinkRule):
    name = 'linking_stats'
    description = "Record detected-vs-linked-vs-orphaned — the signal that routes a fixer to the LINKER."

    def apply(self, ctx, log=None):
        orphaned = [fn.get('id') for fn in ctx.all_footnotes
                    if fn.get('id') and fn['id'] not in ctx.linked_targets]
        ctx.linking_stats = {
            'detected_footnotes': len(ctx.all_footnotes),
            'detected_noterefs': len(ctx.all_noterefs),
            'backlinks_excluded': ctx.backlinks_excluded,
            'nested_excluded': ctx.nested_excluded,
            'linked': ctx.converted_refs,
            'orphaned_defs': len(orphaned),
            'orphaned_sample': orphaned[:8],
        }
        log(f"  Converted {ctx.converted_refs} in-text references "
            f"({ctx.backlinks_excluded} backlinks + {ctx.nested_excluded} nested refs excluded); "
            f"{len(orphaned)} orphaned")


class FootnotesJsonBuilder(LinkRule):
    name = 'footnotes_json'
    description = "Emit footnotes.json entries (with duplicate entries for multiply-referenced defs)."

    def apply(self, ctx, log=None):
        for old_id, mapping in ctx.id_mapping.items():
            new_id = mapping['new_id']
            display_marker = mapping.get('display_marker', mapping['count'])
            original_marker = mapping.get('original_marker')
            content = mapping['content']
            entry = {'footnoteId': new_id, 'content': f'<a fn-count-id="{display_marker}" id="{new_id}"></a>' + content}
            if original_marker:
                entry['originalMarker'] = original_marker
            ctx.footnotes_json.append(entry)
            for dup_id in mapping.get('_duplicate_entries', []):
                dup = {'footnoteId': dup_id,
                       'content': f'<a fn-count-id="{display_marker}" id="{dup_id}"></a>' + content}
                if original_marker:
                    dup['originalMarker'] = original_marker
                ctx.footnotes_json.append(dup)


class DefinitionElementRemover(LinkRule):
    name = 'definition_remove'
    description = ("Decompose each definition element from the body (its content is now in footnotes.json) — "
                   "or, when the source asks to keep its notes, leave each printed in place under its book-wide number.")

    def apply(self, ctx, log=None):
        kept = 0
        for mapping in ctx.id_mapping.values():
            elem = mapping.get('element')
            if not (elem and elem.parent):
                continue
            if ctx.keep_definitions and _print_definition_in_place(ctx.soup, elem, mapping):
                kept += 1
                continue
            elem.decompose()
        if kept and log:
            log(f"  Kept {kept} footnote definitions printed in place")


# DPUB-ARIA's role for a footnote. `role` is one of the few attributes the EPUB normaliser's
# sanitiser lets through to main-text.html, which is how the mark reaches the digestion stage.
KEPT_NOTE_ROLE = 'doc-footnote'


def _print_definition_in_place(soup, elem, mapping):
    """A notes section the reader expects to find at the foot of the text (marxists.org: "Notes",
    then the notes). Removing every definition left a bare "Notes" heading over nothing. The note is
    reprinted from its EXTRACTED content — the source's own number already stripped — under the same
    book-wide number its marker shows, because the source's numbers restart every chapter and would
    contradict the marker the reader tapped. Plain "[N] " text: it is a printed note, not a second
    marker (a `sup[fn-count-id]` here would be counted and renumbered as one). False = nothing to
    print, so the caller removes the element as before."""
    content = BeautifulSoup(mapping.get('content') or '', 'html.parser')
    # Extracted content opens with the note's own id target (`<a fn-count-id id></a>`). It is not
    # the note: left in, it was taken for the first block, the real paragraph was nested inside a
    # second <p>, and the label and role landed on the wrong element.
    blocks = [c for c in content.contents
              if (getattr(c, 'name', None) and not _is_empty_anchor(c)) or (not getattr(c, 'name', None) and str(c).strip())]
    if not blocks or not content.get_text(strip=True):
        return False
    # The marker may already be printed in brackets ("[1]"); never "[[1]]".
    marker = str(mapping.get('display_marker', mapping['count'])).strip().strip('[]()')
    label = f"[{marker}] "
    first = blocks[0]
    if getattr(first, 'name', None) in ('p', 'div', 'blockquote', 'li'):
        first.insert(0, NavigableString(label))
    else:
        wrapper = soup.new_tag('p')
        wrapper.append(NavigableString(label))
        for b in blocks:
            wrapper.append(b.extract())
        blocks = [wrapper]
    for b in blocks:
        # Read by the bibliography scan (`KEPT_NOTE_ROLE`): an editorial note that opens with a name
        # and carries a year ("Ulyanova, Maria Ilyinichna (1878-1937)—…") is entry-shaped, and
        # three of this letter's seven notes were minted as a bibliography before this marked them.
        if getattr(b, 'name', None):
            b['role'] = KEPT_NOTE_ROLE
    elem.replace_with(*[b.extract() if b.parent is not None else b for b in blocks])
    return True


# Three or more letters in a row: a word, not a marker ("12.", "[*]", "iv", "↩").
_STRAY_LINK_WORDS_RE = re.compile(r'[^\W\d_]{3,}')


class StrayLinkCleaner(LinkRule):
    name = 'stray_link_clean'
    description = "Remove leftover <a href='#defId'> links to extracted definitions (+ their empty wrappers)."

    def apply(self, ctx, log=None):
        removed_ids = set(ctx.id_mapping.keys()) | set(ctx.id_aliases.keys())
        hosts = {id(m['element']) for m in ctx.id_mapping.values() if m.get('element') is not None}
        stray = 0
        for a_tag in list(ctx.soup.find_all('a', href=True)):
            href = a_tag.get('href', '')
            if not (href.startswith('#') and href[1:] in removed_ids):
                continue
            container = a_tag.parent
            # A backlink prints only the note's number ("4.", "^", "↩") and goes. A cross-reference
            # prints WORDS — "(See <a href="#b40">Note 40</a>)" in Trotsky's The War and the
            # International — and deleting it left "(See )". Words stay, unlinked. So does anything
            # OUTSIDE a note: a backlink lives in its note, and a body link to a "note" is a
            # citation — Luxemburg's "Engels (<a href="#Engels1886">1886</a>)" lost its year.
            inside_note = any(id(anc) in hosts for anc in a_tag.parents)
            if _STRAY_LINK_WORDS_RE.search(a_tag.get_text()) or not inside_note:
                a_tag.unwrap()
                stray += 1
                continue
            a_tag.decompose()
            stray += 1
            if (container is not None and container.name in ('p', 'li', 'div')
                    and not container.get_text(strip=True)
                    and not container.find(['img', 'figure', 'table'])):
                container.decompose()
        if stray:
            log(f"  Removed {stray} stray links to extracted footnote definitions")


# Ordered registry — the pipeline order. A new EPUB footnote variant = register a new rule here.
FOOTNOTE_LINK_RULES = [
    BacklinkWordStripper(),
    ReverseDefinitionLookup(),
    ReverseRefMapping(),
    MarkerBacklinkStripper(),
    IdMappingBuilder(),
    NoterefConverter(),
    CrossReferenceLinker(),
    LinkingStatsRecorder(),
    FootnotesJsonBuilder(),
    DefinitionElementRemover(),
    StrayLinkCleaner(),
]


def link_epub_footnotes(soup, all_footnotes, all_noterefs, book_id, log, keep_definitions=False):
    """Run the footnote-linking pipeline. Returns {footnotes_json, id_mapping, linking_stats}.
    The thin `FootnoteConverter.convert` shell calls this."""
    if not all_footnotes and not all_noterefs:
        log("  No footnotes to convert")
        return {'footnotes_json': [], 'id_mapping': {}, 'linking_stats': None}
    log(f"  Converting {len(all_footnotes)} footnotes, {len(all_noterefs)} references (detected)")
    ctx = FootnoteLinkContext(soup, all_footnotes, all_noterefs, book_id, keep_definitions)
    run_link_rules(FOOTNOTE_LINK_RULES, ctx, log)
    log(f"  Generated {len(ctx.footnotes_json)} footnote entries for JSON")
    return {'footnotes_json': ctx.footnotes_json, 'id_mapping': ctx.id_mapping,
            'linking_stats': ctx.linking_stats}


# ===========================================================================
# B. In-text MARKER linking (was conversion/footnotes.py:link_footnotes) — wiring
#    <a href="#fnN">, <sup>N</sup>, and [^id] markers to their definitions, strategy-aware.
# ===========================================================================
_FN_HREF_RE = re.compile(r'^#fn(\d+)')
_BRACKET_MARKER_RE = re.compile(r'\[\^?(\w+)\]')


class MarkerLinkContext:
    def __init__(self, soup, all_elements, strategy, global_footnote_map,
                 sequential_footnote_map, sectioned_footnote_map, footnote_sections):
        self.soup = soup
        self.all_elements = all_elements
        self.strategy = strategy
        self.global_footnote_map = global_footnote_map
        self.sequential_footnote_map = sequential_footnote_map
        self.sectioned_footnote_map = sectioned_footnote_map
        self.footnote_sections = footnote_sections
        self._element_pos = {id(elem): i for i, elem in enumerate(all_elements)}
        self._ref_section_markers = None    # lazy — see _marker_numbers_by_ref_section
        self.ref_section_positions = []
        if strategy == 'sequential':
            for marker in soup.find_all('a', class_='footnoteSectionStart'):
                section_num = marker.get('id', '').replace('fnRefSection_', '')
                self.ref_section_positions.append((self._elem_position(marker), section_num))
            self.ref_section_positions.sort(key=lambda x: x[0])

    def _elem_position(self, element):
        pos = self._element_pos.get(id(element))
        if pos is not None:
            return pos
        parent = element.parent
        while parent:
            pos = self._element_pos.get(id(parent))
            if pos is not None:
                return pos
            parent = parent.parent
        return 0

    def find_footnote_data(self, identifier, current_element=None):
        if self.strategy == 'whole_document':
            if identifier in self.global_footnote_map:
                print(f"Found footnote {identifier} in whole-document mode")
                return self.global_footnote_map[identifier]
            print(f"Could not find footnote {identifier} in whole-document mode "
                  f"(available: {list(self.global_footnote_map.keys())[:10]}...)")
            return None
        elif self.strategy == 'sequential':
            return self._find_in_sequential(identifier, current_element)
        return self._find_in_sections(identifier, current_element)

    def _ref_section_at(self, pos):
        section_num = None
        for section_pos, num in self.ref_section_positions:
            if section_pos <= pos:
                section_num = num
            else:
                break
        return section_num

    def _marker_numbers_by_ref_section(self):
        """{ref section -> set of the marker numbers cited in it}, built once, on first need.

        Safe to build mid-linking: a marker already wired is a <sup> whose text is its number,
        one not yet reached is still bracket text, and both are counted."""
        if self._ref_section_markers is None:
            index = {}

            def note(identifier, element):
                if identifier.isdigit():
                    section = self._ref_section_at(self._elem_position(element))
                    if section:
                        index.setdefault(section, set()).add(int(identifier))

            for a_tag in self.soup.find_all('a', href=_FN_HREF_RE):
                note(_FN_HREF_RE.match(a_tag['href']).group(1), a_tag)
            for sup_tag in self.soup.find_all('sup'):
                note(sup_tag.get_text(strip=True), sup_tag)
            for text_node in self.soup.find_all(string=True):
                text = str(text_node)
                if '[' not in text or text_node.parent.name in ('style', 'script', 'a'):
                    continue
                for match in _BRACKET_MARKER_RE.finditer(text):
                    # A definition line ("[^N]: text") is not a marker — same test the linker uses.
                    if (text[match.end():match.end() + 5].strip().startswith(':')
                            and text[:match.start()].strip() == ''):
                        continue
                    note(match.group(1), text_node.parent)
            self._ref_section_markers = index
        return self._ref_section_markers

    @staticmethod
    def _continues(earlier, later, number):
        """`later` carries ON from `earlier` and `number` sits in their overlap: a seam repeat
        (… 86, 87 | 87, 88 …). A RESTART begins again at or below where `earlier` began, so a
        chaptered book's "note 3 of every chapter" never reads as a seam."""
        return (bool(earlier) and bool(later)
                and min(later) > min(earlier) and max(later) > max(earlier)
                and min(later) <= number <= max(earlier))

    def _seam_repeat_holder(self, identifier, section_num, holders):
        """The def section a marker belongs to when its number is REPEATED across a seam.

        One continuously-numbered run of notes can be cut where a number repeats (the OCR emits
        87 at the end of one chapter's block and again at the head of the next), in the markers
        AND in the definitions, at the same number. Then there are exactly two markers' sections
        and two definitions' sections, each pair continuing the other — and the earlier marker
        is the earlier note. f07b7fff carried nine such numbers; first-match linked both markers
        of each to the earlier note, a wrong link and an orphan apiece. Anything short of that
        exact shape is not determinable and returns None."""
        if len(holders) != 2 or not identifier.isdigit() or not section_num:
            return None
        number = int(identifier)
        markers = self._marker_numbers_by_ref_section()
        citing = [num for _, num in self.ref_section_positions if number in markers.get(num, ())]
        if len(citing) != 2 or section_num not in citing:
            return None
        earlier, later = ([int(k) for k in self.sequential_footnote_map[h] if k.isdigit()]
                          for h in holders)
        if not self._continues(earlier, later, number):
            return None
        if not self._continues(markers[citing[0]], markers[citing[1]], number):
            return None
        return holders[citing.index(section_num)]

    def _find_in_sequential(self, identifier, current_element):
        current_pos = self._elem_position(current_element)
        section_num = self._ref_section_at(current_pos)
        if section_num and identifier in self.sequential_footnote_map.get(section_num, {}):
            print(f"Found footnote {identifier} in sequential section {section_num} (pos {current_pos})")
            return self.sequential_footnote_map[section_num][identifier]
        # Cross-section fallback. Ref sections and def sections are cut independently (each on its
        # OWN number restart), so they do not always pair by ordinal: an out-of-order definition
        # ("[^3]:" printed before "[^1]:") splits one run of notes into two def sections while the
        # markers stay one ref section (7fa30289). The fallback is what links those — but only
        # when the number exists in exactly ONE section. With several holders, "the first one" is
        # a guess, and it wired a Foreword marker to a numbered-list item 30 pages on
        # (book_1794776136517). Ambiguous → no link.
        holders = [sec_id for sec_id, sec_map in self.sequential_footnote_map.items()
                   if identifier in sec_map]
        if len(holders) == 1:
            print(f"Fallback: found footnote {identifier} in section {holders[0]}")
            return self.sequential_footnote_map[holders[0]][identifier]
        if holders:
            seam_holder = self._seam_repeat_holder(identifier, section_num, holders)
            if seam_holder:
                print(f"Seam repeat: footnote {identifier} of ref section {section_num} "
                      f"pairs with def section {seam_holder}")
                return self.sequential_footnote_map[seam_holder][identifier]
            print(f"Ambiguous: footnote {identifier} exists in sections {holders}, none of them "
                  f"this marker's own (section {section_num}) — left unlinked")
            return None
        print(f"Could not find footnote {identifier} in sequential mode (section {section_num})")
        return None

    def _find_in_sections(self, identifier, current_element):
        current_pos = self._elem_position(current_element)
        for section in self.footnote_sections:
            if (current_pos >= section.get('text_start_idx', 0)
                    and current_pos < section.get('text_end_idx', len(self.all_elements))):
                if identifier in self.sectioned_footnote_map.get(section['id'], {}):
                    return self.sectioned_footnote_map[section['id']][identifier]
        if 'traditional' in self.sectioned_footnote_map and identifier in self.sectioned_footnote_map['traditional']:
            return self.sectioned_footnote_map['traditional'][identifier]
        return None


class AnchorLinkConverter(LinkRule):
    name = 'anchor_link'
    description = "Wire existing <a href='#fnN'> markers to their definition as <sup class='footnote-ref'>."

    def apply(self, ctx, log=None):
        for a_tag in ctx.soup.find_all('a', href=re.compile(r'^#fn\d+')):
            identifier_match = re.search(r'(\d+)', a_tag.get('href', ''))
            if not identifier_match:
                continue
            identifier = identifier_match.group(1)
            text_content = a_tag.get_text(strip=True)
            footnote_data = ctx.find_footnote_data(identifier, a_tag)
            if footnote_data and text_content == identifier:
                ctx.__dict__.setdefault('anchor_linked_ids', set()).add(identifier)
                new_sup = ctx.soup.new_tag('sup', id=footnote_data['unique_fn_id'])
                new_sup['fn-count-id'] = identifier
                new_sup['class'] = 'footnote-ref'
                if 'section_id' in footnote_data:
                    new_sup['fn-section-id'] = footnote_data['section_id']
                new_sup.string = text_content
                a_tag.replace_with(new_sup)


class SupTagLinkConverter(LinkRule):
    name = 'sup_link'
    description = "Wire bare <sup>N</sup> markers to their definition (in place)."

    def apply(self, ctx, log=None):
        for sup_tag in ctx.soup.find_all('sup'):
            if 'footnote-ref' in sup_tag.get('class', []) or sup_tag.find('a', class_='footnote-ref'):
                continue
            identifier = sup_tag.get_text(strip=True)
            # A bare <sup>N</sup> whose note an EXPLICIT marker already cites is typed text, not
            # a second marker: Federal Discrimination Law's tables carry "interest²⁸¹⁶" and "No
            # damages awarded²²⁹", superscripts left over from an earlier draft, while Word's own
            # footnotes 2816 and 229 are cited elsewhere. Linking them wired two stray numbers to
            # unrelated notes.
            if identifier in ctx.__dict__.get('anchor_linked_ids', ()):
                continue
            footnote_data = ctx.find_footnote_data(identifier, sup_tag)
            if footnote_data:
                sup_tag['id'] = footnote_data['unique_fn_id']
                sup_tag['fn-count-id'] = identifier
                sup_tag['class'] = sup_tag.get('class', []) + ['footnote-ref']
                if 'section_id' in footnote_data:
                    sup_tag['fn-section-id'] = footnote_data['section_id']


class BracketTextNodeLinker(LinkRule):
    name = 'bracket_link'
    description = "Wire [^id] / [id] markers in text nodes (gated, skipping definitions like [^id]:)."

    def apply(self, ctx, log=None):
        _fn_full_text = ctx.soup.get_text()
        _has_bracket_fn = re.search(r'\[\^?\w+\]', _fn_full_text)
        del _fn_full_text
        if not _has_bracket_fn:
            print("  ⏭️ No [^identifier] patterns found — skipping text node scan for footnotes")
        # A bare "[N]" is a marker only in a document that HAS no explicit markers (pasted text,
        # where the bracket is the only form there is). Once the anchor / sup rules have linked
        # real markers, a bracketed number in the prose is something else — and in law it is
        # everywhere: "[1979] 2 NZLR 531", "[2000] FCA 1775". Federal Discrimination Law (Word
        # footnotes, 3,381 real markers) came out with 8,711: every bracketed year and paragraph
        # number below 3,382 was wired to the note of that number, one note to 290 places. Only
        # the unambiguous "[^N]" form survives explicit markers.
        explicit = ctx.soup.find('sup', class_='footnote-ref') is not None
        bracket_re = re.compile(r'\[\^(\w+)\]' if explicit else r'\[\^?(\w+)\]')
        for text_node in (ctx.soup.find_all(string=True) if _has_bracket_fn else []):
            if not text_node.parent.name in ['style', 'script', 'a']:
                text = str(text_node)
                matches = list(bracket_re.finditer(text))
                if matches:
                    new_content = []
                    last_index = 0
                    for match in matches:
                        identifier = match.group(1)
                        match_end = match.end()
                        following_text = text[match_end:match_end + 5].strip()
                        # A leaked DEFINITION line ("[^N]: text") is skipped — but ONLY when the
                        # marker OPENS the text node. An INLINE marker whose sentence just continues
                        # with a colon ("…case study[^10]: over a century…") has text before it and
                        # MUST still link — otherwise a marker that lands right before a sentence's
                        # colon silently drops (ad752a46 note 10).
                        if following_text.startswith(':') and text[:match.start()].strip() == '':
                            print(f"Skipping footnote definition pattern: {match.group(0)}:")
                            continue
                        footnote_data = ctx.find_footnote_data(identifier, text_node.parent)
                        if footnote_data:
                            new_content.append(NavigableString(text[last_index:match.start()]))
                            new_sup = ctx.soup.new_tag('sup', id=footnote_data['unique_fn_id'])
                            new_sup['fn-count-id'] = identifier
                            new_sup['class'] = 'footnote-ref'
                            if 'section_id' in footnote_data:
                                new_sup['fn-section-id'] = footnote_data['section_id']
                            new_sup.string = identifier
                            new_content.append(new_sup)
                            last_index = match.end()
                        else:
                            continue
                    if new_content:
                        new_content.append(NavigableString(text[last_index:]))
                        text_node.replace_with(*new_content)


# Ordered registry — a new in-text marker shape = register a new rule here.
MARKER_LINK_RULES = [
    AnchorLinkConverter(),
    SupTagLinkConverter(),
    BracketTextNodeLinker(),
]


def link_marker_footnotes(soup, all_elements, strategy, global_footnote_map,
                          sequential_footnote_map, sectioned_footnote_map, footnote_sections):
    """Run the in-text marker-linking pipeline (the thin `link_footnotes` shell calls this)."""
    ctx = MarkerLinkContext(soup, all_elements, strategy, global_footnote_map,
                            sequential_footnote_map, sectioned_footnote_map, footnote_sections)
    run_link_rules(MARKER_LINK_RULES, ctx)
