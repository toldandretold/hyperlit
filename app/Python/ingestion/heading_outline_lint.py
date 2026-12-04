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

STRUCTURE CHECKS — every book, Contents or not:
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
    t = re.sub(r'^\s*(?:\d{1,4}(?:\.\d+)*|[ivxlc]{1,6})\b[\s.:|]*', '', t)
    t = re.sub(r'[\s.:|]*\b(?:\d{1,4}(?:\.\d+)*|[ivxlc]{1,6})\s*$', '', t)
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
        if len(k) < 4 or len(k.split()) < 2 or _REPEATABLE_RE.match(k):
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


def lint_outline(md, pages=None):
    """All checks → {check: [examples]} (empty lists dropped)."""
    out = {}
    for part in (structure_findings(md), contents_findings(md, pages)):
        for k, v in part.items():
            if v:
                out[k] = v
    return out


def counts(findings):
    return {k: len(v) for k, v in sorted(findings.items()) if v}
