#!/usr/bin/env python3
"""
Give pandoc the headings a DOCX already declares.

Pandoc's docx reader decides "is this paragraph a heading?" from the STYLE NAME — it maps
`heading 1`..`heading 9` (Word's builtin names) and nothing else. But OOXML's actual authority
on heading level is `<w:outlineLvl>`: 0-8 mean heading levels 1-9, and 9 means body text. A
journal template that defines its own paragraph style called simply "Heading" with
`<w:outlineLvl w:val="0"/>` is, by the format's own definition, a level-1 heading — and pandoc
emits a plain <p> for every one of them.

Measured on nicholls-nieo-docx (phase2-pathways, 2026-09-18): the whole article converted with
ZERO <h1>-<h6>. Downstream, everything that reads structure from headings degraded at once —
the bibliography's heading-anchored extraction never ran (its "References" heading was a <p>,
so only the weak reverse paragraph scan was left), footnote-strategy selection saw no section
headers, and the book had no title node and no chapters for the .m4b build.

So before pandoc runs, rewrite the `w:name` of any paragraph style whose effective outline
level says "heading N" to the builtin name pandoc recognises. `w:styleId` is untouched, so
every `<w:pStyle>` reference in the document stays valid; only the human-readable style NAME
changes, to the one Word itself uses for that level.

CONSERVATIVE BY CONSTRUCTION: a style already named `heading N` is left alone, and a level
whose builtin name is ALREADY claimed by another style is skipped rather than duplicated — two
styles answering to "heading 1" is an ambiguity, and guessing which one the author meant would
be worse than the plain <p> we started with.

Usage:
    python normalize_docx_headings.py input.docx [output.docx]   # defaults to in place
"""

import os
import re
import shutil
import sys
import tempfile
import zipfile

STYLES_PART = 'word/styles.xml'

# One <w:style …>…</w:style> block. Non-greedy so blocks don't swallow each other.
_STYLE_BLOCK_RE = re.compile(r'<w:style\b[^>]*>.*?</w:style>', re.DOTALL)
_STYLE_ID_RE = re.compile(r'\bw:styleId="([^"]*)"')
_STYLE_TYPE_RE = re.compile(r'\bw:type="([^"]*)"')
_NAME_RE = re.compile(r'<w:name\s+w:val="([^"]*)"\s*/>')
_BASED_ON_RE = re.compile(r'<w:basedOn\s+w:val="([^"]*)"\s*/>')
_OUTLINE_LVL_RE = re.compile(r'<w:outlineLvl\s+w:val="(\d+)"\s*/>')
# Word's builtin heading names, as pandoc matches them (case-insensitively).
_BUILTIN_HEADING_RE = re.compile(r'^heading\s*([1-9])$', re.IGNORECASE)


def _parse_styles(styles_xml):
    """{styleId: {'block', 'type', 'name', 'based_on', 'outline'}} for every declared style."""
    styles = {}
    for match in _STYLE_BLOCK_RE.finditer(styles_xml):
        block = match.group(0)
        sid = _STYLE_ID_RE.search(block)
        if not sid:
            continue
        name = _NAME_RE.search(block)
        based = _BASED_ON_RE.search(block)
        outline = _OUTLINE_LVL_RE.search(block)
        stype = _STYLE_TYPE_RE.search(block)
        styles[sid.group(1)] = {
            'block': block,
            'type': stype.group(1) if stype else '',
            'name': name.group(1) if name else '',
            'based_on': based.group(1) if based else None,
            'outline': int(outline.group(1)) if outline else None,
        }
    return styles


def _effective_outline_level(styles, style_id, _depth=0):
    """The style's own w:outlineLvl, else the nearest one it inherits. Depth-capped: a
    self-referential or circular w:basedOn chain is malformed but must not hang a conversion."""
    style = styles.get(style_id)
    if style is None or _depth > 16:
        return None
    if style['outline'] is not None:
        return style['outline']
    if style['based_on']:
        return _effective_outline_level(styles, style['based_on'], _depth + 1)
    return None


_PSTYLE_RE = re.compile(r'<w:pStyle\s+w:val="([^"]*)"\s*/>')
# A custom style that NAMES its level: "CSA heading 3", "FDL Section Heading 2", "CSA headline 4".
_NAMED_LEVEL_RE = re.compile(r'\bhead(?:ing|line)\s*([1-6])\s*$', re.IGNORECASE)


def _named_level(name):
    m = _NAMED_LEVEL_RE.search((name or '').strip())
    return int(m.group(1)) if m else None


_SZ_RE = re.compile(r'<w:sz\s+w:val="(\d+)"\s*/>')
_RPR_RE = re.compile(r'<w:rPr>(.*?)</w:rPr>', re.DOTALL)
_HEADINGISH_RE = re.compile(r'head(?:ing|line)', re.IGNORECASE)
_NOT_A_HEADING_RE = re.compile(r'table|toc|caption|header|footer|note|index', re.IGNORECASE)
_PARA_RE = re.compile(r'<w:p\b.*?</w:p>', re.DOTALL)
_TBL_RE = re.compile(r'<w:tbl\b.*?</w:tbl>', re.DOTALL)
_TEXT_RE = re.compile(r'<w:t(?:\s[^>]*)?>([^<]*)</w:t>')
_DOTTED_NUM_RE = re.compile(r'^\s*(\d{1,3}(?:\.\d{1,3})*)(?!\d)')


def _style_size(styles, style_id, default, _depth=0):
    """Effective font size (half-points) of a style: its own rPr <w:sz>, else inherited."""
    style = styles.get(style_id)
    if style is None or _depth > 16:
        return default
    block = re.sub(r'<w:pPr>.*?</w:pPr>', '', style['block'], flags=re.DOTALL)  # pPr's rPr = mark only
    rpr = _RPR_RE.search(block)
    sz = _SZ_RE.search(rpr.group(1)) if rpr else None
    if sz:
        return int(sz.group(1))
    if style['based_on']:
        return _style_size(styles, style['based_on'], default, _depth + 1)
    return default


def plan_size_ranked_renames(styles_xml, document_xml):
    """A document's OWN custom heading hierarchy, read from how its heading styles are drawn.

    Federal Discrimination Law (AHRC, Word) defines Chapter Heading 24pt, "FDL Section Heading 1"
    16pt, "FDL Section Heading 2" 14pt and "FDL abc Heading" / "FDL Roman Heading" 12pt — none
    with an outline level. Pandoc saw no headings at all; the name-digit rule then found only the
    two numbered styles, so chapters stayed paragraphs and "(a)" (based on Section Heading 2 for
    its formatting) landed level with "3.1.1".

    The candidates are the paragraph styles the document USES whose name says heading/headline
    (not table/TOC/caption/header/note styles, and not ones used mostly inside tables). They are
    ranked by effective font size, larger = higher; equal sizes share a level, except that a style
    which NEVER directly follows a larger heading but does follow its same-size sibling sits one
    deeper ("(i)" only ever comes after an "(a)"). The ranking is used only when the document
    AGREES with it, and nothing happens otherwise:
      * every style's dotted section numbers ("3", "3.1", "3.1.1") must deepen with its rank;
      * any style that names a level ("… heading 2") must keep that order, and two styles naming
        DIFFERENT levels may not share one (same font size, different named tier → names decide);
      * no builtin "heading N" style may be in use (mixing two systems is ambiguous);
      * at least two size tiers must exist.
    Returns [(style_id, old_name, 'heading N'), ...] or [] when the document does not settle it.
    """
    if not document_xml:
        return []
    styles = _parse_styles(styles_xml)
    used_list = _PSTYLE_RE.findall(document_xml)
    used = set(used_list)
    for sid in used:
        if sid in styles and _BUILTIN_HEADING_RE.match((styles[sid]['name'] or '').strip()):
            return []
    doc_default = 24
    dd = re.search(r'<w:rPrDefault>(.*?)</w:rPrDefault>', styles_xml, re.DOTALL)
    if dd and _SZ_RE.search(dd.group(1)):
        doc_default = int(_SZ_RE.search(dd.group(1)).group(1))

    in_table = {}
    for tbl in _TBL_RE.findall(document_xml):
        for sid in _PSTYLE_RE.findall(tbl):
            in_table[sid] = in_table.get(sid, 0) + 1
    counts = {}
    for sid in used_list:
        counts[sid] = counts.get(sid, 0) + 1

    cands = {}
    for sid in used:
        st = styles.get(sid)
        if not st or st['type'] != 'paragraph' or st['outline'] is not None:
            continue
        name = st['name'] or sid
        if not _HEADINGISH_RE.search(name) or _NOT_A_HEADING_RE.search(name):
            continue
        if in_table.get(sid, 0) * 2 > counts[sid]:
            continue
        cands[sid] = _style_size(styles, sid, doc_default)
    sizes = sorted(set(cands.values()), reverse=True)
    if len(cands) < 2 or len(sizes) < 2:
        return []

    # Document-order sequence of candidate headings, with their leading section number.
    seq = []
    for para in _PARA_RE.findall(document_xml):
        m = _PSTYLE_RE.search(para)
        if m and m.group(1) in cands:
            seq.append((m.group(1), ''.join(_TEXT_RE.findall(para))))
    tier = {sid: sizes.index(sz) for sid, sz in cands.items()}

    # Same-size tie-break: a style that never directly follows a LARGER heading, but follows its
    # same-size sibling, is subordinate to that sibling.
    after_bigger = {sid: 0 for sid in cands}
    after_sibling = {sid: 0 for sid in cands}
    for (a, _ta), (b, _tb) in zip(seq, seq[1:]):
        if tier[a] < tier[b]:
            after_bigger[b] += 1
        elif tier[a] == tier[b] and a != b:
            after_sibling[b] += 1
    rank = {}
    level = 0
    for t in range(len(sizes)):
        group = [sid for sid in cands if tier[sid] == t]
        heads = [sid for sid in group if after_bigger[sid] or not after_sibling[sid]]
        subs = [sid for sid in group if sid not in heads]
        if not heads:                     # nothing in the tier is anchored — no subordination
            heads, subs = group, []
        level += 1
        for sid in heads:
            rank[sid] = level
        if subs:
            level += 1
            for sid in subs:
                rank[sid] = level
    if max(rank.values()) > 6:
        return []

    # Agreement 1: dotted numbering deepens with rank.
    depth = {}
    for sid, text in seq:
        m = _DOTTED_NUM_RE.match(text)
        if m:
            depth.setdefault(sid, []).append(m.group(1).count('.') + 1)
    modal = {sid: max(set(ds), key=ds.count) for sid, ds in depth.items()}
    numbered = sorted(modal, key=lambda s: rank[s])
    for a, b in zip(numbered, numbered[1:]):
        if rank[a] < rank[b] and modal[a] >= modal[b]:
            return []
        if rank[a] == rank[b] and modal[a] != modal[b]:
            return []
    # Agreement 2: named levels keep their order.
    named = [(rank[sid], _named_level(styles[sid]['name'])) for sid in cands
             if _named_level(styles[sid]['name']) is not None]
    for (ra, na), (rb, nb) in [(x, y) for x in named for y in named]:
        if (ra < rb and na > nb) or (ra == rb and na != nb):
            # Sentencing for Child Sexual Abuse: "CSA heading 1" (chapters) and "CSA heading 2"
            # (sections) share a font size; the names know better than the sizes.
            return []
    return [(sid, styles[sid]['name'], f'heading {rank[sid]}')
            for sid in styles if sid in rank]


def plan_heading_renames(styles_xml, document_xml=None):
    """Decide which styles to rename, WITHOUT touching anything — the unit-testable half.
    Returns [(style_id, old_name, builtin_name), ...] in document order.

    A style's level comes from, in order: its OWN w:outlineLvl (the format's authority); else a
    level its NAME states ("CSA heading 3"); else an outline level it merely INHERITS. The name
    outranks inheritance because w:basedOn is how authors borrow FORMATTING: the Sentencing for
    Child Sexual Abuse report bases both "CSA heading 2" and "CSA heading 3" on Word's Heading 1,
    so by inheritance every chapter and section was level 1 — 127 headings, one flat list.

    A level is CLAIMED by a builtin "heading N" style the document actually USES (given
    document_xml; without it, by any declared one, the old rule). A template declares Heading 1-9
    whether or not anyone uses them, and an unused builtin creates no ambiguity in the output.
    Two custom styles wanting the same level: the first takes it (used styles first).
    """
    ranked = plan_size_ranked_renames(styles_xml, document_xml)
    if ranked:
        return ranked
    styles = _parse_styles(styles_xml)
    used = set(_PSTYLE_RE.findall(document_xml)) if document_xml is not None else None

    # Levels already spoken for, so we never mint a second "heading N" for a level in use.
    claimed = set()
    for style_id, style in styles.items():
        builtin = _BUILTIN_HEADING_RE.match((style['name'] or '').strip())
        if builtin and (used is None or style_id in used):
            claimed.add(int(builtin.group(1)))

    # First style at a level wins (pinned: duplicate names in the file we write back would be
    # worse). Given the document, the styles it actually USES pick first, so an unused template
    # style declared earlier can never take a level from a used one; an unused style takes a
    # level only when nothing used wanted it.
    order = list(styles.items())
    if used is not None:
        order.sort(key=lambda kv: kv[0] not in used)          # stable: used first, then unused
    renames = []
    for style_id, style in order:
        if style['type'] != 'paragraph':
            continue
        if _BUILTIN_HEADING_RE.match((style['name'] or '').strip()):
            continue                                   # already a heading pandoc will read
        if style['outline'] is not None:
            level = style['outline']                   # its own declaration
        else:
            named = _named_level(style['name'])
            level = (named - 1) if named is not None else _effective_outline_level(styles, style_id)
        if level is None or not 0 <= level <= 8:       # 9 is Word's "body text"
            continue
        target = level + 1
        if target in claimed:
            continue                                   # ambiguous — leave it alone
        claimed.add(target)
        renames.append((style_id, style['name'], f'heading {target}'))
    return renames


_TITLE_RE = re.compile(r'^title$', re.IGNORECASE)
_SUBTITLE_RE = re.compile(r'^subtitle$', re.IGNORECASE)
_TITLE_POSITION_LIMIT = 6        # the Title must be among the document's first few text paragraphs


def plan_title_renames(styles_xml, document_xml, renames):
    """Keep Word's Title / Subtitle paragraphs in the BODY.

    Pandoc lifts a paragraph styled "Title" (or "Subtitle") out of the body into document
    METADATA, so it never reaches the converted text. A user's own article ('A Non-Aligned Common
    Front: Strategic Imaginaries of the NIEO', 2026-12-05) came out headed "Abstract:" — its
    title gone from the text (only the auto-citation, which reads the metadata, still had it).

    The FIRST Title, among the document's first paragraphs, is the document's title: it becomes
    "heading 1" and every heading level in use moves down one (builtin and the renames already
    planned), so the sections sit beneath it, as Word's navigation shows them. A LATER paragraph
    in the Title style is a section heading the author dressed as a title ("References" in the
    same article): it is re-pointed at the document's own top section style. Without a first
    Title near the top, or when a shift would pass level 6, every Title paragraph is kept as an
    ordinary paragraph; so is any Subtitle. Text is never dropped.

    Returns (renames, retarget) where retarget is None or (title_style_id, section_style_id):
    every Title paragraph after the first is to be re-styled section_style_id in document.xml."""
    if not document_xml:
        return renames, None
    styles = _parse_styles(styles_xml)
    renamed = {sid: new for sid, _old, new in renames}

    def name_of(sid):
        return renamed.get(sid) or styles[sid]['name'] or sid

    title_ids = [sid for sid, st in styles.items() if st['type'] == 'paragraph'
                 and _TITLE_RE.match((st['name'] or '').strip())]
    subtitle_ids = [sid for sid, st in styles.items() if st['type'] == 'paragraph'
                    and _SUBTITLE_RE.match((st['name'] or '').strip())]
    paras = []
    for para in _PARA_RE.findall(document_xml):
        if ''.join(_TEXT_RE.findall(para)).strip():
            m = _PSTYLE_RE.search(para)
            paras.append(m.group(1) if m else None)
    title_uses = [i for i, sid in enumerate(paras) if sid in title_ids]
    used = set(paras)

    out = list(renames)
    retarget = None
    levels = {}
    for sid in used:
        if sid in styles:
            m = _BUILTIN_HEADING_RE.match((name_of(sid) or '').strip())
            if m:
                levels[sid] = int(m.group(1))
    promote = (len(title_ids) == 1 and title_uses and title_uses[0] < _TITLE_POSITION_LIMIT
               and (max(levels.values()) if levels else 0) < 6)
    if promote:
        top = min(levels.values()) if levels else None
        section_style = next((sid for sid in paras if sid in levels and levels[sid] == top), None)
        if len(title_uses) > 1:
            if section_style is None:
                promote = False          # nowhere to put the later Title paragraphs but level 1
            else:
                retarget = (title_ids[0], section_style)
    if promote:
        out = [r for r in out if r[0] not in levels]
        for sid, lvl in levels.items():
            out.append((sid, styles[sid]['name'], f'heading {lvl + 1}'))
        out.append((title_ids[0], styles[title_ids[0]]['name'], 'heading 1'))
    else:
        retarget = None
        for sid in title_ids:
            if sid in used:
                out.append((sid, styles[sid]['name'], 'Title Text'))
    for sid in subtitle_ids:
        if sid in used:
            out.append((sid, styles[sid]['name'], 'Subtitle Text'))
    return out, retarget


def retarget_later_titles(document_xml, title_id, section_id):
    """Re-style every paragraph in `title_id` after the first as `section_id` (document.xml)."""
    seen = [False]
    tag = re.compile(r'<w:pStyle\s+w:val="' + re.escape(title_id) + r'"\s*/>')

    def fix(match):
        para = match.group(0)
        if not tag.search(para):
            return para
        if not seen[0]:
            seen[0] = True
            return para
        return tag.sub(f'<w:pStyle w:val="{section_id}"/>', para, count=1)
    return _PARA_RE.sub(fix, document_xml)


def rewrite_styles_xml(styles_xml, renames):
    """Apply `renames` to the style blocks. Only the <w:name> inside the matching block moves;
    w:styleId (what every <w:pStyle> in the document points at) is deliberately untouched."""
    styles = _parse_styles(styles_xml)
    for style_id, _old_name, builtin in renames:
        style = styles.get(style_id)
        if style is None:
            continue
        block = style['block']
        if _NAME_RE.search(block):
            new_block = _NAME_RE.sub(f'<w:name w:val="{builtin}"/>', block, count=1)
        else:
            # A style may omit w:name entirely (it then defaults to its id) — give it one.
            new_block = re.sub(r'(<w:style\b[^>]*>)', rf'\1<w:name w:val="{builtin}"/>',
                               block, count=1)
        styles_xml = styles_xml.replace(block, new_block, 1)
    return styles_xml


def normalize_headings(input_path, output_path=None):
    """Rewrite outline-level styles to pandoc-readable builtin heading names.

    Returns the list of renames applied (empty when there was nothing to do). Never raises for
    a document it cannot improve — a docx with no styles part, or one already using builtin
    heading styles, is simply left as it is.
    """
    if output_path is None:
        output_path = input_path

    if not os.path.isfile(input_path):
        print(f"Error: Input file not found: {input_path}")
        return []

    with zipfile.ZipFile(input_path) as zin:
        if STYLES_PART not in zin.namelist():
            print("No word/styles.xml — nothing to normalize")
            return []
        styles_xml = zin.read(STYLES_PART).decode('utf-8', errors='replace')
        document_xml = (zin.read('word/document.xml').decode('utf-8', errors='replace')
                        if 'word/document.xml' in zin.namelist() else None)

    renames, retarget = plan_title_renames(styles_xml, document_xml,
                                           plan_heading_renames(styles_xml, document_xml))
    new_document_xml = (retarget_later_titles(document_xml, *retarget)
                        if retarget and document_xml else None)
    if not renames:
        print("DOCX heading styles already pandoc-readable — no change")
        return []

    new_styles_xml = rewrite_styles_xml(styles_xml, renames)

    # Repack through a temp file so a failure mid-write can never leave a truncated docx where
    # the original was (the in-place call is the normal one).
    fd, temp_path = tempfile.mkstemp(suffix='.docx')
    os.close(fd)
    try:
        with zipfile.ZipFile(input_path) as zin, \
                zipfile.ZipFile(temp_path, 'w', zipfile.ZIP_DEFLATED) as zout:
            for item in zin.infolist():
                data = zin.read(item.filename)
                if item.filename == STYLES_PART:
                    data = new_styles_xml.encode('utf-8')
                elif item.filename == 'word/document.xml' and new_document_xml is not None:
                    data = new_document_xml.encode('utf-8')
                zout.writestr(item, data)
        shutil.move(temp_path, output_path)
    finally:
        if os.path.exists(temp_path):
            os.remove(temp_path)

    for style_id, old_name, builtin in renames:
        print(f"  Heading style '{old_name or style_id}' -> '{builtin}' (level declared by the "
              f"document: outline level or the style's own name)")
    print(f"Normalized {len(renames)} DOCX heading style(s) for pandoc")
    return renames


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        sys.exit(1)
    normalize_headings(sys.argv[1], sys.argv[2] if len(sys.argv) > 2 else None)
    sys.exit(0)


if __name__ == '__main__':
    main()
