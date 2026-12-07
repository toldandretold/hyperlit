"""Undo UTF-8 text that was read as cp1252 ("mojibake"): "Kolâ€™man" -> "Kol’man", "AnnÃ¤herung" -> "Annäherung",
"x₁â†’x" -> "x₁→x".

The damage is exact and so is the repair: each UTF-8 multi-byte character became two to four cp1252
characters — a lead (Â..ô) then continuation characters (cp1252's reading of bytes 0x80–0xBF) — so a run
of that shape is encoded back to cp1252 and decoded as UTF-8. A run is only replaced when that round
trip succeeds STRICTLY, so ordinary text with an accented capital ("Ãlvaro", "Âge") is never touched:
real words do not continue a lead letter with a run of continuation bytes that happens to be valid UTF-8.

Found on marxists.org (Marx's Mathematical Manuscripts, 2026-12-06): pages served as UTF-8 that do not
say so in their first 2 KB were decoded as cp1252 by the stitcher — 10 of the work's 30 pages.
"""
import re

# cp1252's reading of every byte a UTF-8 continuation can take (0x80–0xBF); five bytes are undefined
# in cp1252 and decode to nothing, so they cannot occur in mojibake text either.
_CONT = ''.join(bytes([b]).decode('cp1252') for b in range(0x80, 0xC0)
                if b not in (0x81, 0x8D, 0x8F, 0x90, 0x9D))
# A UTF-8 lead byte (0xC2–0xF4) read as cp1252 is the character of the same code point.
_RUN_RE = re.compile('(?:[Â-ô][' + re.escape(_CONT) + ']{1,3})+')
# Cheap pre-check, so clean text (nearly all of it) costs one search.
_HINT_RE = re.compile('[Â-ô][' + re.escape(_CONT) + ']')


def _undo(match):
    run = match.group(0)
    try:
        return run.encode('cp1252').decode('utf-8')
    except (UnicodeEncodeError, UnicodeDecodeError):
        return run


# The closing double quote ” is E2 80 9D, and 0x9D has no cp1252 character: a lenient decode left
# "â€\ufffd" (the replacement mark) and the byte is gone. Of the five characters that sequence could
# have been (U+2001, U+200D, U+200F, U+2010, U+201D), only ” occurs in running prose ("derivativeâ€�").
_LOST_CLOSE_QUOTE = '\u00e2\u20ac\ufffd'


def repair_mojibake(text):
    """`text` with every strictly-reversible mojibake run decoded; unchanged when there is none."""
    if not text or not _HINT_RE.search(text):
        return text
    return _RUN_RE.sub(_undo, text.replace(_LOST_CLOSE_QUOTE, '\u201d'))


def has_mojibake(text):
    """True when `text` holds a run that repair_mojibake would change."""
    return bool(text) and repair_mojibake(text) != text


# An entity escaped twice in the page ("pp. 141&amp;ndash,142" — Draper on marxists.org) prints as
# the literal text "&ndash,". Decoded when its name is a real HTML entity, with or without the
# semicolon; a typo ("&ndahs420") or a lone capital ("AT&T", "R&D") is left exactly as printed.
_LITERAL_ENTITY_RE = re.compile(r'&([A-Za-z][A-Za-z0-9]{1,9});?')


def repair_literal_entities(text):
    """`text` with each literal named entity ("&ndash", "&mdash;") replaced by its character."""
    if not text or '&' not in text:
        return text
    from html.entities import html5

    def sub(m):
        ch = html5.get(m.group(1) + ';')
        return ch if ch is not None else m.group(0)

    return _LITERAL_ENTITY_RE.sub(sub, text)
