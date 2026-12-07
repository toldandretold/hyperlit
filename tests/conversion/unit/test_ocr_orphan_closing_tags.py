"""Mistral OCR closes tags that were never opened: SICP prints its syntax in angle brackets
(⟨predicate⟩, ⟨body⟩), which the OCR reads as LaTeX `$\\langle$body$\\rangle$` — and then ends the
passage with `</alternative></consequent></predicate></predicate>` as if they had been HTML. Those
closers used to vanish by accident (the note writer un-escaped text, and the re-parse stripped them
together with real words like "<return>"); once that was fixed they printed as visible junk at the
end of the notes. A closing tag with no opener on its page is OCR noise and is removed."""
import os
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))
sys.path.insert(0, os.path.join(ROOT, 'app', 'Python'))

from ingestion.pdf.assembly import strip_orphan_closing_tags  # noqa: E402


def test_closers_with_no_opener_are_removed():
    md = 'and $\\langle$alternative$\\rangle$ must be single expressions.</alternative></consequent></predicate></predicate>'
    assert strip_orphan_closing_tags(md) == 'and $\\langle$alternative$\\rangle$ must be single expressions.'


def test_real_markup_keeps_its_closers():
    md = 'H<sub>2</sub>O and x<sup>3</sup>, a <table><tr><td>cell</td></tr></table> and <em>stress</em>.'
    assert strip_orphan_closing_tags(md) == md


def test_angle_bracket_syntax_keeps_its_words_and_loses_the_invented_closers():
    # The openers are SICP's text, not markup: an opener on the page proves nothing for a name no
    # page element can have — nor for <body>, which a page never contains.
    md = '(if <predicate> <consequent> <alternative>) and (lambda w <body>) here.</alternative></consequent></body>'
    assert strip_orphan_closing_tags(md) == '(if <predicate> <consequent> <alternative>) and (lambda w <body>) here.'


def test_an_opener_on_another_page_does_not_count():
    assert strip_orphan_closing_tags('in the variables</body></var>') == 'in the variables'
