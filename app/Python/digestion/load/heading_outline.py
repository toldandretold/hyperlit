"""Repair the heading OUTLINE every HTML-borne book shares (docx, epub, html, md — and pdf, whose
markdown is already outline-repaired upstream, so this is a no-op there in practice).

The reader's ToC is built from <h1>–<h6>, and the regression suite's heading-outline lint
(ingestion/heading_outline_lint.py) judges it. Three defects survive every source format:

  empty headings     (an image-only heading — a site logo — becomes a paragraph, image kept)
                     a heading holding only anchors (an EPUB's chapter-break marker
                     `<h1 class="h1iba"><a id=…></a></h1>`): 819 blank ToC entries in one book.
                     The heading goes; its ids move onto the next block so no link target dies.
  a missed numbered  '4 Forecasting Scenarios' styled Normal by the author while '3 The Status
  heading            Quo' and '5 Adapting …' are Heading 2 and '4.1 …'–'4.4 …' follow it — so
                     4.1–4.4 hang under section 3. Promoted only when the numbering PROVES the
                     slot: siblings n-1 and n+1 at one level, a dotted 'n.x' heading after it,
                     exactly one short candidate line, no sentence ending.
  a paragraph in a   the New Oxford Annotated Bible wraps each commentary entry — '1.1–2.3:
  heading            Creation culminating in sabbath.' in bold, then a paragraph of commentary —
                     in ONE <h1>, so the ToC carried 2,900 paragraphs. A long heading that OPENS
                     with a bold run keeps the run; the rest becomes a paragraph after it.
  level gaps         'Abstract' at h6 directly under the title. Each heading is re-levelled to its
                     nearest real ancestor + 1 (tree-preserving — the same rule as the PDF lane's
                     assembly._close_heading_level_gaps); a dotted section number keeps its level.
"""
import re

from shared.pipeline_base import DocPass

_HTAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']
_BLOCKS = {'p', 'blockquote', 'ul', 'ol', 'table', 'figure', 'div', 'section', 'pre', 'dl'} | set(_HTAGS)
_TOP_NUM_RE = re.compile(r'^\s*(\d{1,2})\.?\s+(?=\S)(?!\d)')
_DOTTED_RE = re.compile(r'^\s*(\d{1,2})\.(\d{1,2})\b')


def _text(el):
    return re.sub(r'\s+', ' ', el.get_text(' ', strip=True)).strip()


def remove_empty_headings(soup):
    """Drop headings with no text (and no image); move their ids to the next block. Returns n."""
    n = 0
    for h in list(soup.find_all(_HTAGS)):
        if _text(h):
            continue
        if h.find('img') is not None:
            # an image-only heading (a site logo) is not a ToC entry: keep the image, as a paragraph
            h.name = 'p'
            n += 1
            continue
        ids = [h['id']] if h.get('id') else []
        ids += [e['id'] for e in h.find_all(id=True)]
        target = h.find_next_sibling(lambda t: getattr(t, 'name', None) in _BLOCKS)
        while target is not None and target.name in ('div', 'section', 'blockquote', 'ul', 'ol', 'dl'):
            inner = target.find(['p', 'li', 'dd', 'dt'] + _HTAGS)
            if inner is None:
                break
            target = inner
        for i, eid in enumerate(ids):
            a = soup.new_tag('a', id=eid)
            if target is not None:
                target.insert(i, a)
            else:
                h.insert_before(a)
        h.decompose()
        n += 1
    return n


_LEAD_TAGS = ('b', 'strong')


def split_paragraph_headings(soup, max_heading=160, min_rest=40):
    """A heading holding a bold lead plus body text → heading (the lead) + <p> (the rest). Returns n."""
    from bs4 import NavigableString
    n = 0
    for h in list(soup.find_all(_HTAGS)):
        full = _text(h)
        if len(full) <= max_heading:
            continue
        kids = [c for c in h.contents if not (isinstance(c, NavigableString) and not c.strip())]
        # skip leading empty anchors (ids carried over from the source)
        k = 0
        while k < len(kids) and getattr(kids[k], 'name', None) == 'a' and not kids[k].get_text(strip=True):
            k += 1
        if k >= len(kids):
            continue
        lead = kids[k]
        if getattr(lead, 'name', None) not in _LEAD_TAGS:
            continue
        lead_text = _text(lead)
        if not (3 <= len(lead_text) <= max_heading) or len(full) - len(lead_text) < min_rest:
            continue
        rest = kids[k + 1:]
        p = soup.new_tag('p')
        for c in rest:
            p.append(c.extract())
        # the leading space the source put after the bold run
        if p.contents and isinstance(p.contents[0], NavigableString):
            p.contents[0].replace_with(p.contents[0].lstrip())
        lead.unwrap()
        h.insert_after(p)
        n += 1
    return n


_NUMBER_ONLY_RE = re.compile(r'^(?:(chapter|part|book)\s+)?(\d{1,3}|[ivxlc]{1,6}|one|two|three|four|five|six|seven|'
                             r'eight|nine|ten|eleven|twelve)[.:]?$', re.IGNORECASE)
_LABEL_START_RE = re.compile(r'^\s*(?:\d|chapter\b|part\b|book\b|section\b|appendix\b)', re.IGNORECASE)


def _next_text_block(el):
    """The next block after `el` that carries text (descending into a wrapper to its first one)."""
    nxt = el.find_next(lambda t: getattr(t, 'name', None) in _BLOCKS and t.get_text(strip=True)
                       and not el in t.parents)
    while nxt is not None and nxt.name in ('div', 'section'):
        inner = nxt.find(lambda t: getattr(t, 'name', None) in _BLOCKS - {'div', 'section'} and t.get_text(strip=True))
        if inner is None:
            break
        nxt = inner
    return nxt


def merge_number_headings(soup):
    """A heading that is ONLY a chapter number ('1', 'IV', 'Chapter 3'), followed directly by a
    title heading at the same level, is that title's number: merge them ('1 The Motivations…').
    Diverse Slaveries prints '1' and 'THE MOTIVATIONS BEHIND…' as two <h1>s, so the ToC listed
    six bare numbers as chapters with nothing under them. Refused when the next heading is itself
    a label or numbered ('Chapter 1' after 'Part 1', '1.1 …'), or anything with text sits between.
    Returns n."""
    n = 0
    for h in list(soup.find_all(_HTAGS)):
        if h.parent is None:
            continue
        m = _NUMBER_ONLY_RE.match(_text(h))
        if not m:
            continue
        nxt = _next_text_block(h)
        if nxt is None or nxt.name != h.name or _LABEL_START_RE.match(_text(nxt)):
            continue
        num = _text(h).rstrip('.:')
        sep = ': ' if m.group(1) else ' '
        ids = ([h['id']] if h.get('id') else []) + [e['id'] for e in h.find_all(id=True)]
        for i, eid in enumerate(ids):
            nxt.insert(i, soup.new_tag('a', id=eid))
        first_text = next((s for s in nxt.find_all(string=True) if s.strip()), None)
        if first_text is None:
            continue
        print(f"  ↳ chapter number merged: {num!r} + {_text(nxt)[:70]!r}")
        first_text.replace_with(f'{num}{sep}{first_text.lstrip()}')
        h.decompose()
        n += 1
    return n


_LEADING_LABEL_RE = re.compile(r'^\s*(?:(?:chapter|part|book)\s+)?(?:\d{1,3}|[ivxlc]{1,6})[.:]?\s+', re.IGNORECASE)


def _is_internal_link_line(el):
    """A block whose whole text is one or more links to anchors in this document (a ToC line)."""
    links = el.find_all('a', href=re.compile(r'^#'))
    return bool(links) and sum(len(_text(a)) for a in links) >= len(_text(el)) - 1


def drop_repeated_title_headings(soup):
    """'1 Introduction' immediately followed by a same-level 'Introduction' is one chapter title
    printed twice (Federal Discrimination Law sets every chapter as two Chapter Heading
    paragraphs, numbered and bare — with the chapter's own mini Contents list between them — so the
    ToC listed each chapter twice). The repeat goes; its ids move onto the numbered heading. Only
    an EXACT repeat of the title minus its number counts, and only a Contents label or link-only
    lines may sit between them.
    Returns n."""
    n = 0
    for h in list(soup.find_all(_HTAGS)):
        if h.parent is None:
            continue
        t = _text(h)
        bare = _LEADING_LABEL_RE.sub('', t, count=1)
        if bare == t or not bare:
            continue
        nxt = _next_text_block(h)
        # Skip the chapter's own mini Contents list in between ("Contents", then paragraphs that
        # are nothing but an internal link "2.1 Introduction to the ADA 29") — and nothing else.
        hops = 0
        while (nxt is not None and nxt.name not in _HTAGS and hops < 400
               and (_text(nxt).casefold() in ('contents', 'table of contents', 'chapter contents')
                    or _is_internal_link_line(nxt))):
            nxt = _next_text_block(nxt)
            hops += 1
        if nxt is None or nxt.name != h.name or _text(nxt).casefold() != bare.casefold():
            continue
        ids = ([nxt['id']] if nxt.get('id') else []) + [e['id'] for e in nxt.find_all(id=True)]
        for eid in ids:
            h.append(soup.new_tag('a', id=eid))
        nxt.decompose()
        n += 1
    return n


def promote_missed_numbered_headings(soup):
    """'4 Title' as a paragraph between headings '3 …' and '5 …', ahead of '4.1 …'. Returns n."""
    heads = soup.find_all(_HTAGS)
    top = {}
    dotted = {}
    for h in heads:
        t = _text(h)
        m = _DOTTED_RE.match(t)
        if m:
            dotted.setdefault(int(m.group(1)), h)
            continue
        m = _TOP_NUM_RE.match(t)
        if m:
            top.setdefault(int(m.group(1)), (h, int(h.name[1])))
    n = 0
    for num, first_child in sorted(dotted.items()):
        if num in top or (num - 1) not in top:
            continue
        prev_h, level = top[num - 1]
        if (num + 1) in top and top[num + 1][1] != level:
            continue
        if (num + 1) not in top and num - 2 not in top:
            continue                      # need two numbered siblings to trust the level
        if int(first_child.name[1]) <= level:
            continue
        cands = []
        el = prev_h.find_next()
        while el is not None and el is not first_child:
            if el.name == 'p':
                t = _text(el)
                if (_TOP_NUM_RE.match(t) and int(_TOP_NUM_RE.match(t).group(1)) == num
                        and len(t) <= 120 and not re.search(r'[.!?:;,]$', t) and not el.find('sup')):
                    cands.append(el)
            el = el.find_next()
        if len(cands) == 1:
            cands[0].name = f'h{level}'
            n += 1
    return n


def close_heading_level_gaps(soup):
    """Tree-preserving gap closing (see module doc). Returns n changed."""
    stack, n = [], 0
    for h in soup.find_all(_HTAGS):
        lvl = int(h.name[1])
        while stack and stack[-1][0] >= lvl:
            stack.pop()
        new = min(stack[-1][1] + 1 if stack else lvl, lvl)
        if re.match(r'^\s*\d+(?:\.\d+)+', _text(h)):
            new = lvl
        stack.append((lvl, new))
        if new != lvl:
            h.name = f'h{new}'
            n += 1
    return n


class RepairHeadingOutline(DocPass):
    name = 'repair_heading_outline'
    description = ('Drop empty headings, merge a bare chapter number into its title, promote a provably '
                   'missed numbered heading, close level gaps.')

    def apply(self, ctx):
        soup = ctx.soup
        if soup is None:
            return
        e = remove_empty_headings(soup)
        m = merge_number_headings(soup)
        r = drop_repeated_title_headings(soup)
        s = split_paragraph_headings(soup)
        p = promote_missed_numbered_headings(soup)
        g = close_heading_level_gaps(soup)
        if e or m or r or s or p or g:
            print(f"🔧 HEADING OUTLINE: {e} empty heading(s) dropped, {m} bare chapter number(s) merged "
                  f"into their title, {r} repeated title(s) dropped, {s} paragraph(s) split out of headings, {p} numbered heading(s) "
                  f"promoted, {g} level gap(s) closed")
