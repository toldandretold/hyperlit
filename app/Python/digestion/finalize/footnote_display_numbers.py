"""The importer's copy of the browser's footnote display-number rule.

Same rule, three implementations: resources/js/footnotes/footnoteCache.ts (the
reference), app/Services/Footnotes/FootnoteDisplayNumbers.php (the backfill and the
JATS lane) and this one, which finalize applies to every lane that runs
process_document.py. All three are held to
tests/fixtures/footnotes/display-numbers-parity.json.

Why: the reader's browser numbers footnotes by REFERENCE order. Lanes that numbered by
definition order (EPUB's deferred second loop) or kept printed numbers stored values
the browser then "corrected" on every load, and tried to sync for books the reader
could not edit (found through the security event log, 2026-12-23). Only the displayed
sup changes; `footnotes[].marker` keeps the printed number (see align_nodes).

Rule: nodes in numeric startLine order, each node's `footnotes` list in order, first
occurrence of an id wins; a marker that is non-empty, not '?' and not all digits
(*, †, 23a) is kept and does not advance the counter; everything else is numbered
1, 2, 3...

Content is rewritten by targeted string replacement, never re-serialised: annotation
offsets live in strip_tags(content) space, so only the marker digits may change.
"""
import re

_SUP_RE = re.compile(r'<sup\b([^>]*\bfn-count-id\s*=\s*"([^"]*)"[^>]*)>(.*?)</sup>', re.S)
# (?<![\w-]): a bare \bid would match the tail of `fn-count-id`.
_ID_RE = re.compile(r'(?<![\w-])id\s*=\s*"([^"]*)"')
_HREF_RE = re.compile(r'(?<![\w-])href\s*=\s*"#?([^"]*)"')
_COUNT_ATTR_RE = re.compile(r'(\bfn-count-id\s*=\s*")[^"]*(")')
_LINK_RE = re.compile(r'(<a\b[^>]*>).*?(</a>)', re.S)
_DIGITS_RE = re.compile(r'^\d+$')


def is_kept_marker(marker):
    return marker is not None and marker != '' and marker != '?' and not _DIGITS_RE.match(marker)


def _start_line(node):
    try:
        return float(node.get('startLine') or 0)
    except (TypeError, ValueError):
        return 0.0


def build_map(nodes):
    """footnote id -> display value (int, or the kept marker string)."""
    ordered = sorted(enumerate(nodes), key=lambda pair: (_start_line(pair[1]), pair[0]))
    mapping = {}
    counter = 1
    for _, node in ordered:
        for footnote in node.get('footnotes') or []:
            if isinstance(footnote, str):
                fid, marker = footnote, None
            elif isinstance(footnote, dict):
                fid = footnote.get('id')
                marker = footnote.get('marker')
                marker = None if marker is None else str(marker)
            else:
                continue
            if not isinstance(fid, str) or fid == '' or fid in mapping:
                continue
            if is_kept_marker(marker):
                mapping[fid] = marker
            else:
                mapping[fid] = counter
                counter += 1
    return mapping


def apply_to_content(html, mapping):
    """The node HTML with numeric sup markers set to the map's numbers, or None if unchanged."""
    if not html or not mapping:
        return None
    changed = False

    def repl(m):
        nonlocal changed
        whole, attrs, current, inner = m.group(0), m.group(1), m.group(2), m.group(3)
        if is_kept_marker(current):
            return whole
        fid = None
        im = _ID_RE.search(attrs)
        if im and im.group(1):
            fid = im.group(1)[:-3] if im.group(1).endswith('ref') else im.group(1)
        if not fid:
            hm = _HREF_RE.search(inner)
            if hm:
                fid = hm.group(1)
        value = mapping.get(fid) if fid else None
        if not isinstance(value, int) or isinstance(value, bool):
            return whole
        new = str(value)
        if new == current:
            return whole
        changed = True
        new_attrs = _COUNT_ATTR_RE.sub(lambda a: a.group(1) + new + a.group(2), attrs, count=1)
        # The browser sets the LINK's text when there is one, else the sup's whole text.
        if _LINK_RE.search(inner):
            new_inner = _LINK_RE.sub(lambda a: a.group(1) + new + a.group(2), inner, count=1)
        else:
            new_inner = new
        return '<sup' + new_attrs + '>' + new_inner + '</sup>'

    out = _SUP_RE.sub(repl, html)
    return out if changed else None


def align_nodes(nodes, plain_text_of=None):
    """Rewrite a finished node list in place so the sups READERS see carry reference-order
    numbers.

    Each node's `footnotes[].marker` is deliberately left as the number the SOURCE
    printed: the browser only reads it to tell a symbolic marker (*, †) from a numeric
    one and never displays it, so keeping it costs nothing and preserves what the
    document says (including printed gaps the audit uses to find lost markers, and the
    regression suite's hand-checked "printed note N" expectations).

    `plain_text_of(html)` recomputes a changed node's plainText the same way the lane
    built it; when None, plainText is left alone. Returns the number of nodes changed.
    """
    mapping = build_map(nodes)
    changed = 0
    for node in nodes:
        new_content = apply_to_content(node.get('content'), mapping)
        if new_content is None:
            continue
        node['content'] = new_content
        if plain_text_of is not None:
            node['plainText'] = plain_text_of(new_content)
        changed += 1
    return changed
