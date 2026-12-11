"""Website furniture a stitched source carries that is not the work: navigation lines.

Shared by the EPUB normaliser (which removes them) and the source-fidelity witness (which must not
then count them as text the book lost). One rule, so the two can never disagree.
"""
import re

# A page's navigation line, as marxists.org prints it under every chapter: `<h4><a>Next chapter</a> |
# <a>Contents</a></h4><h5><a>MN Roy Internet Archive</a> | <a>Marxists Internet Archive</a></h5>`
# (Roy's Historical Role of Islam). Stitched in, each became a HEADING in the book's contents.
_NAV_LINK_TEXT_RE = re.compile(
    r'^(?:next|previous|prev|forward|back|up|top|home|index|contents|table of contents|'
    r'(?:next|previous|prev|last|first)\s+(?:chapter|section|part|page|article|letter)|'
    r'(?:back\s+to|return\s+to)\b.*|.*\binternet\s+archive|.*\barchive\s+index|'
    r'.*\b(?:works|subject)\s+index|'
    # "MN Roy Archive | Marxism and Anti-Imperialism in India <br/> The Call Index" (Roy's The
    # Awakening of the East): an author's archive and a periodical's index, each its own link.
    r'.+\s+(?:archive|index)|'
    # The breadcrumb over every page: "MIA > Archive > Draper > E.R.A" (Draper's Hidden History).
    r'mia|archive)\s*[<>«»]*$', re.I)


def is_nav_block(block):
    """A block printing nothing but navigation links: every printed word is inside a link, the links
    are separated by bars or spaces only, at least one names a navigation target, and none is an
    in-page anchor (a contents line of the work itself links #fragments or names chapters)."""
    links = block.find_all('a', href=True)
    if not links or block.find(['img', 'sup', 'table']):
        return False
    outside = ''.join(t for t in block.find_all(string=True) if not t.find_parent('a'))
    if re.sub(r'[\s|·•/\-–—\[\]()<>«»›‹]+', '', outside):     # "MIA > Archive > Draper": a breadcrumb's arrows
        return False
    # A link the normaliser pointed at another PAGE of the book (`data-page-link`) is still the
    # page's "Next chapter", not a contents line of the work.
    if any((a.get('href') or '').startswith('#') and not a.get('data-page-link') for a in links):
        return False
    return any(_NAV_LINK_TEXT_RE.match(a.get_text(' ', strip=True) or '') for a in links)


_HEADINGS = ('h1', 'h2', 'h3', 'h4', 'h5', 'h6')
_CONTENTS_LABEL_RE = re.compile(r'^\s*(?:table of )?contents:?\s*$', re.I)


def unlinked_contents_run(label, stop=None):
    """A contents page whose entries the stitcher unlinked: a "Contents" heading followed by nothing
    but headings — Prefaces, Introduction, Part I … (Anti-Dühring). Returns (entries, kept): every
    entry the run holds, and those of them to keep as a paragraph rather than drop — an entry whose
    only link is a NOTE marker ("On the history of Differential Calculus<sup><a>49</a></sup>", Marx's
    Mathematical Manuscripts), whose note is cited from nowhere else. None when `label` is not such a
    list (fewer than three entries). `stop(el)` ends the run (the normaliser: a new source page).

    Shared by the normaliser (which removes the list) and the source-fidelity witness (which must
    not then count its entries as text the book lost)."""
    if label.name not in _HEADINGS or not _CONTENTS_LABEL_RE.match(label.get_text(' ', strip=True)):
        return None
    run, kept = [], []
    for sib in label.find_next_siblings():
        if stop is not None and stop(sib):
            break
        if sib.name in _HEADINGS and not sib.find('a', href=True):
            run.append(sib)
            continue
        if sib.name in _HEADINGS and all(a.find_parent('sup') is not None for a in sib.find_all('a', href=True)):
            run.append(sib)
            kept.append(sib)
            continue
        if not sib.get_text(strip=True) and not sib.find(['img', 'table']):
            continue
        break
    return (run, kept) if len(run) >= 3 else None

