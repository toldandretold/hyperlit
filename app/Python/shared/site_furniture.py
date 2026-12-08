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
    r'.*\b(?:works|subject)\s+index)\s*[<>«»]*$', re.I)


def is_nav_block(block):
    """A block printing nothing but navigation links: every printed word is inside a link, the links
    are separated by bars or spaces only, at least one names a navigation target, and none is an
    in-page anchor (a contents line of the work itself links #fragments or names chapters)."""
    links = block.find_all('a', href=True)
    if not links or block.find(['img', 'sup', 'table']):
        return False
    outside = ''.join(t for t in block.find_all(string=True) if not t.find_parent('a'))
    if re.sub(r'[\s|·•/\-–—\[\]()]+', '', outside):
        return False
    # A link the normaliser pointed at another PAGE of the book (`data-page-link`) is still the
    # page's "Next chapter", not a contents line of the work.
    if any((a.get('href') or '').startswith('#') and not a.get('data-page-link') for a in links):
        return False
    return any(_NAV_LINK_TEXT_RE.match(a.get_text(' ', strip=True) or '') for a in links)
