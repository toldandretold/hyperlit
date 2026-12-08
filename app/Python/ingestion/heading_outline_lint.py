"""Heading-outline lint: is a converted book's heading HIERARCHY (the reader's ToC) right?

The regression suite's hard checks cover footnotes, references and citations; its golden
snapshot notices that headings CHANGED but cannot say whether they are good. A flat ToC
(the-wealth-of-networks, 2026-12-04: every Part, Chapter, section and subsection at ##) passed
every check and was captured as the golden. This module judges the outline itself, from two
kinds of evidence:

CONTENTS CHECKS — the book's own printed Contents (parsed from the OCR pages by the same
`_collect_toc_titles` the converter uses) is the ground truth for chapters and parts:
  contents_missing      a numbered Contents chapter (or a Part) has no heading in the body
  contents_level        a chapter heading is not at the level the chapters share, or a Part
                        sits below the chapters
  contents_order        chapter headings appear out of their printed order
  flat_outline          sections share the chapters' level (chapters do not stand above them)
  contents_entry_heading a printed Contents LINE ("1. Introduction … 1") became a heading

NAV CHECKS — an EPUB carries its own outline (toc.ncx / nav.xhtml), a better reference than any
printed Contents; entries are matched to headings by label:
  nav_missing           a top-level nav division has no heading (grouping nodes and front-matter
                        pages — cover, title page, copyright — excluded)
  nav_level             a nav entry's heading is not below its nav parent's, or siblings under
                        one nav parent sit at different levels (relational — depth numbers are
                        not comparable across one NCX)
  nav_order             matched headings appear out of the nav's order

STRUCTURE CHECKS — every book, Contents or not:
  empty_heading         a heading with no text (a blank ToC entry)
  level_skip            a heading two or more levels below the one before it (h1 → h3)
  number_heading        a heading that is only a page number (bare arabic, no period)
  numeral_sibling_levels  untitled numbered sections (I, II, III … / 1., 2., 3. …) — siblings
                        — that sit at different levels
  chrome_heading        print-production or publication chrome as a heading (typesetter slug
                        with a timestamp, 'pg N #', URL / DOI / ISSN, copyright line)
  running_head_repeat   the same heading text (folio stripped) three or more times — a running
                        head the converter kept; counts the extra occurrences

Everything is computed over the BODY: the back-of-book notes / bibliography / index (from the
last such top-level divider) are excluded, because notes legitimately reuse chapter titles.

A finding is a place to look, not a verdict — the regression comparator ratchets the COUNT per
fixture (see run_regression.compare_heading_outline), so a book's known debt is declared and
any increase fails.
"""
import re

_HEADING_RE = re.compile(r'^(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$')
_BACK_MATTER_RE = re.compile(
    r'(?i)^[*_\s]*(?:(?:foot|end)?notes|bibliography|references|works cited|index|'
    r'general index|subject index|name index)\b')
_CHROME_RE = re.compile(
    r'(?i)\b\d{1,2}/\d{1,2}/\d{2,4}\s+\d{1,2}:\d{2}\s*[AP]M\b|^pg\s+\d+\s*#|https?://|www\.|'
    r'\b(?:ISSN|ISBN|DOI)\b|©|\ball rights reserved\b|Plate\s*#')
# a bare ARABIC number with no period — a page number. Untitled section numerals ('II', '2.')
# are legitimate headings; their failure mode is levels, checked by numeral_sibling_levels.
_NUMBER_ONLY_RE = re.compile(r'^[*_\s]*\d{1,4}[*_\s]*$')
_ROMAN_VALUES = {'i': 1, 'v': 5, 'x': 10, 'l': 50, 'c': 100}


def numeral_value(text):
    """Value of an UNTITLED section numeral heading ('IV', 'IV.', '3.', '(3)'), else None."""
    t = re.sub(r'[*_\s()]', '', text or '').rstrip('.')
    if re.fullmatch(r'\d{1,3}', t) and (text.strip().endswith('.') or '(' in text):
        return int(t)
    if re.fullmatch(r'(?i)[ivxl]{1,6}', t):
        vals = [_ROMAN_VALUES[c] for c in t.lower()]
        total = sum(-v if i + 1 < len(vals) and v < vals[i + 1] else v for i, v in enumerate(vals))
        return total
    return None


def numeral_runs(heads):
    """Runs of untitled numeral headings counting 1, 2, 3 … (or I, II, III …) in order:
    [[(index, level, text), …], …] — each run is one set of SIBLINGS."""
    runs, cur = [], []
    for idx, (_i, lvl, t) in enumerate(heads):
        v = numeral_value(t)
        if v is None:
            continue
        if cur and v == numeral_value(cur[-1][2]) + 1:
            cur.append((idx, lvl, t))
        else:
            if len(cur) >= 3:
                runs.append(cur)
            cur = [(idx, lvl, t)] if v == 1 else []
    if len(cur) >= 3:
        runs.append(cur)
    return runs
# Generic section names a book legitimately repeats once per chapter.
_REPEATABLE_RE = re.compile(
    r'(?i)^(?:introduction|conclusions?|summary|notes|references|bibliography|further reading|'
    r'exercises|chapter exercises|review exercises|questions|discussion|abstract|background|'
    r'methods?|results|acknowledg\w*|appendix\b.*|key terms|key concepts|sources|'
    r'(?:end)?notes|bibliographical note|suggested reading|overview|case study|'
    r'learning objectives|chapter summary|study questions|activities|figure|table|example|'
    r'guided practice|tip|note)$')


def _plain(text):
    t = re.sub(r'<[^>]+>', '', text or '')
    t = re.sub(r'\[\^\d+\]', '', t)
    return re.sub(r'[*_`]+', '', t).strip()


def parse_headings(md):
    """[(line_index, level, plain_text)] for every ATX heading outside fenced code."""
    out, fenced = [], False
    for i, line in enumerate((md or '').split('\n')):
        if line.lstrip().startswith('```'):
            fenced = not fenced
            continue
        if fenced:
            continue
        m = _HEADING_RE.match(line)
        if m:
            text = _plain(m.group(2))
            if text:
                out.append((i, len(m.group(1)), text))
    return out


def _body(heads):
    """Headings before the back matter: cut at the LAST run of top-level back-matter dividers
    (a table's own 'Notes' mid-chapter is not where the body ends)."""
    if not heads:
        return heads
    top = min(l for _i, l, _t in heads)
    cut = len(heads)
    for k in range(len(heads) - 1, -1, -1):
        _i, lvl, t = heads[k]
        if lvl == top and _BACK_MATTER_RE.match(t):
            cut = k
        elif lvl == top and k < cut:
            break
    # never cut away more than half the document's headings on that evidence alone
    return heads[:cut] if cut >= len(heads) // 2 else heads


def _running_key(text):
    t = text.casefold()
    # a FOLIO is a bare page number set off by space or a rule ('56 The Networked …',
    # 'Introduction | 23') — never a dotted section number or a verse range ('1.1–2: Salutation.'),
    # which are part of the title and differ between genuinely different sections
    t = re.sub(r'^\s*(?:\d{1,4}|[ivxlc]{1,6})(?:\s*\|\s*|\s+)(?=\D)', '', t)
    t = re.sub(r'(?:\s*\|\s*|\s+)(?:\d{1,4}|[ivxlc]{1,6})\s*$', '', t)
    return re.sub(r'\s+', ' ', t).strip(' .:|')


def structure_findings(md):
    """{check: [example, …]} for the structure checks."""
    heads = _body(parse_headings(md))
    f = {'level_skip': [], 'number_heading': [], 'chrome_heading': [], 'running_head_repeat': [],
         'numeral_sibling_levels': []}
    for run in numeral_runs(heads):
        levels = [l for _k, l, _t in run]
        mode = max(set(levels), key=levels.count)
        f['numeral_sibling_levels'].extend(
            f'{t} at h{l} (siblings h{mode})' for _k, l, t in run if l != mode)
    prev = None
    for _i, lvl, t in heads:
        if prev is not None and lvl > prev + 1:
            f['level_skip'].append(f'h{prev}→h{lvl} {t[:60]}')
        prev = lvl
        if _NUMBER_ONLY_RE.match(t) and not re.fullmatch(r'[*_\s]*(?:1[5-9]|20)\d\d[*_\s]*', t):
            f['number_heading'].append(t)
        if _CHROME_RE.search(t):
            f['chrome_heading'].append(t[:80])
    # A running head is the same text carrying DIFFERENT page numbers ('56 The Networked …',
    # '58 The Networked …'). Identical repeats are not counted: a journal issue legitimately
    # repeats 'About the Authors' / 'Keywords' once per article.
    seen = {}
    for _i, _lvl, t in heads:
        k = _running_key(t)
        # the remainder must be a TITLE: 'Chapter 2' / 'Chapter 3', 'VOLUME V', 'Exercise 1.22'
        # are labels whose number is their identity, not a folio
        # …and 'Gui Luan – Chapter 255' is a chapter's title, its number a label, not a folio
        if (len(k) < 4 or len(k.split()) < 2 or _REPEATABLE_RE.match(k)
                or re.search(r'(?i)\b(?:chapter|part|book|volume|section|episode|act|scene|lecture|lesson)$', k)):
            continue
        seen.setdefault(k, []).append(t)
    for k, occ in seen.items():
        numbered = {o for o in occ if _running_key(o) != re.sub(r'\s+', ' ', o.casefold()).strip(' .:|')}
        if len(occ) >= 3 and len(numbered) >= 2:
            f['running_head_repeat'].extend(occ[1:])
    return f


def contents_findings(md, pages):
    """{check: [example, …]} for the Contents checks; {} when the book has no printed Contents
    (or the OCR pages are unavailable)."""
    if not pages:
        return {}
    try:
        from ingestion.pdf.assembly import _collect_toc_titles, _toc_key, _TOC_ENTRY_RE, _norm_title
    except Exception:
        return {}
    titles, toc_pages, numbered, all_keys, _part_before = _collect_toc_titles(pages)
    if not toc_pages or len(numbered) < 3:
        return {}
    f = {'contents_missing': [], 'contents_level': [], 'contents_order': [],
         'flat_outline': [], 'contents_entry_heading': []}
    all_heads = parse_headings(md)

    # Contents LINES that became headings (title + page number, title in the Contents)
    entry_idx = set()
    for idx, (_i, _l, t) in enumerate(all_heads):
        m = _TOC_ENTRY_RE.match(t)
        if m and re.search(r'\d\s*$', t) and not re.fullmatch(
                r'(?i)\W*(?:chapter|part|book|section|volume|appendix)\W*', m.group(1)):
            nt = _norm_title(m.group(1))
            if nt in titles or re.sub(r'^\d+[.)]\s*', '', nt) in titles:
                f['contents_entry_heading'].append(t[:80])
                entry_idx.add(idx)

    # body = after the Contents heading (when the Contents itself was emitted as a heading)
    start = 0
    for idx, (_i, _l, t) in enumerate(all_heads):
        if re.match(r'(?i)^(?:table of )?contents$', t):
            start = idx + 1
            break
    heads = [h for k, h in enumerate(all_heads) if k >= start and k not in entry_idx]
    heads = _body(heads)

    def match(key):
        for k, (_i, lvl, t) in enumerate(heads):
            hk = _toc_key(t)
            if hk == key or (len(hk) >= 8 and (key.startswith(hk) or hk.startswith(key))):
                return k, lvl, t
        return None

    # Contents entries come in TIERS (target level from the Contents grammar: '1. Title' top,
    # '1.1 …' one down, …). Each tier is checked against itself; only the TOP tier (the chapters)
    # and the Parts must be present — deeper entries are often list-of-tables lines.
    # Which printed pages does THIS file hold? An excerpt (one chapter, a page sample) carries
    # the whole book's Contents; an entry whose printed page lies outside the file cannot be
    # expected in it. Folio offset from the running heads, else from trailing page numbers.
    in_file = _page_range_test(pages, toc_pages, _TOC_ENTRY_RE, _norm_title, _toc_key)

    tiers = {}
    for key, (full, tlevel) in numbered.items():
        tiers.setdefault(tlevel, []).append((key, full))
    top = min(tiers)
    hits_by_tier = {}
    for tlevel, entries in sorted(tiers.items()):
        for key, full in entries:
            hit = match(key)
            if hit is None:
                if (tlevel == top and not re.match(r'(?i)^(?:table of |brief )?contents$', full)
                        and in_file(key)):
                    f['contents_missing'].append(full[:80])
            else:
                hits_by_tier.setdefault(tlevel, []).append((hit[0], hit[1], full))
    part_keys = [k for k in all_keys if re.match(r'(?i)^part\b', k)]
    part_hits = []
    for key in part_keys:
        hit = match(key)
        if hit is None:
            if in_file(key):
                f['contents_missing'].append(key[:80])
        else:
            part_hits.append(hit)

    tier_level = {}
    for tlevel, hits in hits_by_tier.items():
        levels = [l for _k, l, _t in hits]
        mode = max(set(levels), key=levels.count)
        tier_level[tlevel] = mode
        for _k, l, full in hits:
            if l != mode:
                f['contents_level'].append(f'h{l} (its Contents tier is h{mode}) {full[:60]}')
    # deeper Contents tiers must sit deeper in the outline
    ordered = sorted(tier_level.items())
    for (ta, la), (tb, lb) in zip(ordered, ordered[1:]):
        if lb <= la:
            f['contents_level'].append(f'Contents tier {tb} at h{lb}, not below tier {ta} (h{la})')

    chapter_hits = hits_by_tier.get(top, [])
    if chapter_hits:
        chap_level = tier_level[top]
        for _k, l, t in part_hits:
            if l > chap_level:
                f['contents_level'].append(f'part at h{l} below chapters (h{chap_level}) {t[:50]}')
        order = [k for k, _l, _t in chapter_hits]
        f['contents_order'].extend(
            chapter_hits[j][2][:60] for j in range(1, len(order)) if order[j] < order[j - 1])
        # flat: between the first and last chapter, unlisted sections at the chapters' level
        first, last = min(order), max(order)
        listed = set(order) | {k for k, _l, _t in part_hits} | {
            k for hs in hits_by_tier.values() for k, _l, _t in hs}
        same = [t for k, (_i, l, t) in enumerate(heads)
                if first < k < last and k not in listed and l <= chap_level]
        if len(chapter_hits) >= 3 and len(same) >= 2 * len(chapter_hits):
            f['flat_outline'].append(
                f'{len(same)} section heading(s) at or above the chapters\' level h{chap_level}')
    return f


def _page_range_test(pages, toc_pages, entry_re, norm_title, toc_key):
    """key -> bool: is this Contents entry's printed page inside the file? True when unknown."""
    printed = {}
    for i in toc_pages:
        for line in (pages[i].get('markdown', '') or '').split('\n'):
            line = re.sub(r'^#{1,6}\s+', '', line.strip())
            m = entry_re.match(line)
            if m:
                num = re.search(r'(\d{1,4})\s*$', line)
                if num:
                    printed[toc_key(norm_title(m.group(1)))] = int(num.group(1))
    offset = None
    try:
        from ingestion.pdf.pdf_shared import running_head_folio_offset
        offset = running_head_folio_offset(pages)
    except Exception:
        offset = None
    if offset is None:
        # trailing page numbers: the dominant (last-line number - page index)
        offs = {}
        for i, pg in enumerate(pages):
            lines = [l.strip() for l in (pg.get('markdown', '') or '').split('\n') if l.strip()]
            if lines and re.fullmatch(r'\d{1,4}', lines[-1]):
                o = int(lines[-1]) - i
                offs[o] = offs.get(o, 0) + 1
        if offs:
            o, n = max(offs.items(), key=lambda kv: kv[1])
            if n >= 5:
                offset = o
    if offset is None:
        return lambda key: True
    lo, hi = offset, offset + len(pages) - 1

    def test(key):
        p = printed.get(key)
        if p is None:
            for k, v in printed.items():          # prefix-tolerant, like the heading match
                if len(k) >= 8 and (k.startswith(key) or key.startswith(k)):
                    p = v
                    break
        return p is None or lo <= p <= hi
    return test


def outline_from_nodes(nodes_jsonl_path):
    """The heading outline of a book that never had a main-text.md (epub / docx / html): one ATX
    line per <hN> node, in order. Empty headings are kept as a bare '#' so empty_heading sees them."""
    import json
    lines = []
    with open(nodes_jsonl_path, encoding='utf-8') as fh:
        for line in fh:
            try:
                node = json.loads(line)
            except ValueError:
                continue
            m = re.match(r'\s*<h([1-6])\b[^>]*>(.*?)</h\1>', node.get('content', '') or '', re.S)
            if m:
                # A footnote marker in a heading is the BOOK-WIDE number, not part of the title: a
                # marxists.org chapter "‘On the Concept of the Derived Function’¹" became the heading
                # text "…Function’2" against a nav label "…Function’ 1" (the source's own number),
                # and every titled-with-a-note chapter read as nav_missing (9 in the Mathematical
                # Manuscripts) while each was in the book.
                inner = re.sub(r'<sup\b[^>]*\bfootnote-ref\b[^>]*>.*?</sup>', '', m.group(2), flags=re.S)
                text = re.sub(r'\s+', ' ', _plain(inner))
                lines.append(('#' * int(m.group(1)) + ' ' + text).rstrip())
            else:
                lines.append('p')
    return '\n'.join(lines)


_NAV_FRONT_MATTER_RE = re.compile(
    r'(?i)^(?:cover|cover page|title|title page|half ?title(?: page)?|copyright(?: page)?|'
    r'dedication|epigraph|(?:table of )?contents|front matter|back matter|about the (?:author|publisher)s?|'
    r'also by .*|praise for .*|start)$')


def epub_nav_entries(epub_path):
    """[(depth, label, src)] from an EPUB's toc.ncx (else its EPUB3 nav.xhtml). epub_path is an
    unpacked directory or a .epub file. [] when there is none."""
    import os
    import zipfile
    import xml.etree.ElementTree as ET
    files = {}
    try:
        if os.path.isdir(epub_path):
            for root, _d, names in os.walk(epub_path):
                for n in names:
                    if n.lower().endswith(('.ncx', '.xhtml', '.html', '.htm')):
                        files[os.path.join(root, n)] = None
            read = lambda k: open(k, 'rb').read()
        else:
            zf = zipfile.ZipFile(epub_path)
            for n in zf.namelist():
                if n.lower().endswith(('.ncx', '.xhtml', '.html', '.htm')):
                    files[n] = None
            read = zf.read
    except Exception:
        return []

    def strip_ns(root):
        for el in root.iter():
            if isinstance(el.tag, str):
                el.tag = re.sub(r'\{.*?\}', '', el.tag)
        return root

    out = []
    for k in [k for k in files if k.lower().endswith('.ncx')][:1]:
        try:
            root = strip_ns(ET.fromstring(read(k)))
        except Exception:
            continue

        def walk(node, depth):
            for np in node.findall('navPoint'):
                t = np.find('navLabel/text')
                c = np.find('content')
                out.append((depth, re.sub(r'\s+', ' ', (t.text or '') if t is not None else '').strip(),
                            c.get('src', '') if c is not None else ''))
                walk(np, depth + 1)
        nav_map = root.find('navMap')
        if nav_map is not None:
            walk(nav_map, 1)
    if out:
        return out
    for k in files:
        if k.lower().endswith('.ncx'):
            continue
        try:
            data = read(k)
        except Exception:
            continue
        if b'epub:type="toc"' not in data and b"epub:type='toc'" not in data:
            continue
        try:
            root = strip_ns(ET.fromstring(data))
        except Exception:
            continue
        for nav in root.iter('nav'):
            if 'toc' not in ' '.join(v for a, v in nav.attrib.items() if a.endswith('type')):
                continue

            def walk_ol(ol, depth):
                for li in ol.findall('li'):
                    a = li.find('a') if li.find('a') is not None else li.find('span')
                    if a is not None:
                        out.append((depth, re.sub(r'\s+', ' ', ''.join(a.itertext())).strip(), a.get('href', '')))
                    for sub in li.findall('ol'):
                        walk_ol(sub, depth + 1)
            ol = nav.find('ol')
            if ol is not None:
                walk_ol(ol, 1)
            return out
    return out


def _nav_norm(t):
    return re.sub(r'[\W_]+', ' ', (t or '').casefold()).strip()


_NAV_FILENAME_RE = re.compile(r'(?i)^\S+\.x?html?$')


def _nav_label_norm(label):
    """A nav label as a TITLE: a file name ("ch03.htm" — what the marxists.org stitcher wrote for a
    page with no heading, 22 of them in the Grundrisse) is no title at all, and a bracketed note number
    copied in from the heading ("The Leipzig Council [37] I") is not part of one."""
    label = (label or '').strip()
    if _NAV_FILENAME_RE.match(label):
        return ''
    return _nav_norm(re.sub(r'\[\d{1,4}[a-z*]?\]', ' ', label))


def nav_findings(md, nav):
    """{check: [example, …]} comparing the outline with the EPUB's own nav ({} when too small)."""
    nav = [(d, l, s) for d, l, s in (nav or []) if l]
    if len(nav) < 3:
        return {}
    f = {'nav_missing': [], 'nav_level': [], 'nav_order': []}
    heads = parse_headings(md)
    norms = [_nav_norm(t) for _i, _l, t in heads]
    exact = {}
    for k, n in enumerate(norms):
        exact.setdefault(n, []).append(k)
    used = set()
    hits = {}          # nav index -> heading index
    last = -1

    def find(ln, after):
        cands = [k for k in exact.get(ln, ()) if k not in used]
        fwd = [k for k in cands if k > after]
        if fwd or cands:
            return (fwd or cands)[0]
        if len(ln) < 4:
            return None
        best = None
        for k, n in enumerate(norms):
            if k in used or not n:
                continue
            short, long_ = (n, ln) if len(n) <= len(ln) else (ln, n)
            if len(short) >= 4 and (long_.startswith(short) or long_.endswith(short)):
                if k > after:
                    return k
                if best is None:
                    best = k
        return best

    for idx, (d, label, _src) in enumerate(nav):
        ln = _nav_label_norm(label)
        if not ln:
            continue
        k = find(ln, last)
        if k is not None:
            used.add(k)
            hits[idx] = k
            last = k
    top = min(d for d, _l, _s in nav)
    # A label three or more top-level entries share names no division: the marxists.org stitcher
    # labels each page by its first heading, and where every page opens with the author's name the
    # nav reads "Vladimir Ilyich Lenin" ten times. Once that running head is dropped from the book,
    # none of them may count as a missing division. (Only here: a sub-section shared under many
    # parents — "Case Notes" under every case — is a real heading and still judged for its level.)
    shared = {}
    for d, label, _s in nav:
        if d == top:
            shared[_nav_label_norm(label)] = shared.get(_nav_label_norm(label), 0) + 1
    for idx, (d, label, src) in enumerate(nav):
        if d != top or idx in hits or _NAV_FRONT_MATTER_RE.match(label.strip()) or not _nav_label_norm(label):
            continue
        if shared.get(_nav_label_norm(label), 0) >= 3:
            continue
        # a grouping node ('Front Matter', 'Part One' as a bare container) opens the same file
        # its first child does and has no heading of its own
        nxt = nav[idx + 1] if idx + 1 < len(nav) else None
        if nxt and nxt[0] > d and nxt[2].split('#')[0] == src.split('#')[0] and '#' not in src:
            continue
        f['nav_missing'].append(label[:80])
    # Levels are judged RELATIONALLY — a nav's depth numbers are not comparable across a whole
    # book (one NCX uses depth 2 for front-matter pages AND for 'Ps 1'), but nesting is: a
    # matched entry sits below its nearest matched nav ancestor, and siblings under one parent
    # share a level.
    stack = []         # [(depth, nav idx)] of matched ancestors
    siblings = {}      # parent nav idx (or None) -> [(level, label)]
    for idx, (d, label, _src) in enumerate(nav):
        while stack and stack[-1][0] >= d:
            stack.pop()
        if idx not in hits:
            continue
        lvl = heads[hits[idx]][1]
        parent = stack[-1][1] if stack else None
        if parent is not None and lvl <= heads[hits[parent]][1]:
            f['nav_level'].append(f'h{lvl} not below its nav parent '
                                  f'(h{heads[hits[parent]][1]} {nav[parent][1][:30]}) {label[:50]}')
        siblings.setdefault(parent, []).append((lvl, label))
        stack.append((d, idx))
    for _parent, sibs in siblings.items():
        levels = [l for l, _lab in sibs]
        mode = max(set(levels), key=levels.count)
        f['nav_level'].extend(f'h{l} (its nav siblings h{mode}) {lab[:60]}' for l, lab in sibs if l != mode)
    order = [hits[i] for i in sorted(hits)]
    labels = [nav[i][1] for i in sorted(hits)]
    f['nav_order'].extend(labels[j][:60] for j in range(1, len(order)) if order[j] < order[j - 1])
    return f


def empty_heading_findings(md):
    out, fenced = [], False
    for i, line in enumerate((md or '').split('\n')):
        if line.lstrip().startswith('```'):
            fenced = not fenced
            continue
        if fenced:
            continue
        m = re.match(r'^(#{1,6})(?:[ \t]+(.*))?$', line)
        if m and not _plain(m.group(2) or '').strip('# \t'):
            out.append(f'line {i + 1}: empty h{len(m.group(1))}')
    return {'empty_heading': out}


def lint_outline(md, pages=None, nav=None):
    """All checks → {check: [examples]} (empty lists dropped)."""
    out = {}
    for part in (structure_findings(md), empty_heading_findings(md), contents_findings(md, pages),
                 nav_findings(md, nav)):
        for k, v in part.items():
            if v:
                out[k] = v
    return out


def counts(findings):
    return {k: len(v) for k, v in sorted(findings.items()) if v}
