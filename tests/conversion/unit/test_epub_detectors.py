"""Unit tests for the epub_normalizer footnote DETECTOR classes — the "identifying
footnotes in epubs" stage. Each detector is exercised three ways:
  * detect() fires on its target structure (true positive)
  * detect() does NOT fire on plain prose (false-positive guard — mis-identification is
    the main failure mode here)
  * transform() extracts the expected footnote ids with the right `strategy` tag

These ran only end-to-end via the regression fixtures before; here they're isolated so a
broken detector pinpoints to one class.
"""

import epub_normalizer as E


def _logs():
    sink = []
    return sink, sink.append


# Plain prose with a couple of ordinary internal links — must NOT look like footnotes
# to any of the *specific* detectors (the heuristic fallback is excepted below).
PLAIN = ('<body><h2>Introduction</h2><p>Some ordinary prose with a '
         '<a href="#sec2">cross reference</a> to another section.</p>'
         '<h2 id="sec2">Second Section</h2><p>More prose.</p></body>')


# ---------------------------------------------------------------------------
# Epub3SemanticFootnoteDetector — epub:type attributes (W3C standard)
# ---------------------------------------------------------------------------
def test_epub3_semantic_detect_and_extract(soup):
    s = soup('<body><p>Claim<a epub:type="noteref" href="#fn1">1</a>.</p>'
             '<aside epub:type="footnote" id="fn1">the note</aside></body>')
    det = E.Epub3SemanticFootnoteDetector()
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn1']
    assert out['footnotes'][0]['strategy'] == 'epub3_semantic'
    assert out['noterefs'][0]['target_id'] == 'fn1'


def test_epub3_semantic_no_false_positive(soup):
    assert E.Epub3SemanticFootnoteDetector().detect(soup(PLAIN)) is False


# ---------------------------------------------------------------------------
# AriaRoleFootnoteDetector — role="doc-footnote"/"doc-noteref"
# ---------------------------------------------------------------------------
def test_aria_role_detect_and_extract(soup):
    s = soup('<body><p>Claim<a role="doc-noteref" href="#fn1">1</a>.</p>'
             '<aside role="doc-footnote" id="fn1">the note</aside></body>')
    det = E.AriaRoleFootnoteDetector()
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn1']
    assert out['footnotes'][0]['strategy'] == 'aria_role'


def test_aria_role_no_false_positive(soup):
    assert E.AriaRoleFootnoteDetector().detect(soup(PLAIN)) is False


# ---------------------------------------------------------------------------
# ClassPatternFootnoteDetector — CSS class names
# ---------------------------------------------------------------------------
def test_class_pattern_detect_and_extract(soup):
    s = soup('<body><p>Claim<a class="footnote-ref" href="#fn1">1</a>.</p>'
             '<p class="footnote" id="fn1">the note</p></body>')
    det = E.ClassPatternFootnoteDetector()
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert 'fn1' in [f['id'] for f in out['footnotes']]
    assert out['noterefs'][0]['target_id'] == 'fn1'


def test_class_pattern_no_false_positive(soup):
    assert E.ClassPatternFootnoteDetector().detect(soup(PLAIN)) is False


def test_class_pattern_skips_a_notes_wrapper_around_the_entries(soup):
    # Loving Justice: <div class="notes"> wraps each chapter's <div class="endnote"> entries. The
    # wrapper used to claim every child anchor, so 614 notes became 7 chapter-sized blobs.
    s = soup('<body><p>A<a class="enref" href="#en1">1</a> B<a class="enref" href="#en2">2</a></p>'
             '<div class="notes">'
             '<div class="endnote"><p class="en"><a id="en1" href="#en1r">1</a> First note.</p></div>'
             '<div class="endnote"><p class="en"><a id="en2" href="#en2r">2</a> Second note.</p></div>'
             '</div></body>')
    _, log = _logs()
    out = E.ClassPatternFootnoteDetector().transform(s, log)
    by_id = {f['id']: f['element'].get_text(' ', strip=True) for f in out['footnotes']}
    assert set(by_id) == {'en1', 'en2'}
    assert 'Second' not in by_id['en1'] and 'First' not in by_id['en2']


PUBPUB = ('<body><p>Claim.<span class="footnote" data-node-type="footnote" '
          'data-value="&lt;p&gt;Searle 1980.&lt;/p&gt;">1</span> Again.<span class="footnote" '
          'data-node-type="footnote" data-value="&lt;p&gt;&lt;em&gt;Id&lt;/em&gt;.&lt;/p&gt;">2</span>{extra}</p>'
          '<section id="footnotes" class="pub-notes"><h1>Footnotes</h1><ol>'
          '<li><p><span id="fn-0-bottom"><span></span></span></p><p>Searle 1980.</p>'
          '<p><a href="#fn-0-inline" class="return-link">↩︎</a></p></li>'
          '<li><p><span id="fn-1-bottom"><span></span></span></p><p><em>Id</em>.</p>'
          '<p><a href="#fn-1-inline" class="return-link">↩︎</a></p></li>'
          '</ol></section></body>')


def test_pubpub_pairs_markers_with_the_end_list_by_order_and_text(soup):
    s = soup(PUBPUB.format(extra=''))
    det = E.PubPubInlineNoteFootnoteDetector()
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn-0-bottom', 'fn-1-bottom']
    assert [r['target_id'] for r in out['noterefs']] == ['fn-0-bottom', 'fn-1-bottom']
    assert out['noterefs'][0]['element'].name == 'a'                 # linker converts only <a>/<sup>
    assert 'data-value' not in out['noterefs'][0]['element'].attrs   # the note copy leaves the body
    assert out['footnotes'][0]['element'].get_text(' ', strip=True) == 'Searle 1980.'   # no ↩︎, no shell


def test_pubpub_leaves_a_marker_unlinked_when_order_and_text_disagree(soup):
    # A third marker whose note text is "Id." again: order says entry 2 (absent), and two entries
    # are not free for it — "Id." recurs, so text alone must not choose. Unlinked, never guessed.
    s = soup(PUBPUB.format(extra='<span class="footnote" data-node-type="footnote" '
                                 'data-value="&lt;p&gt;Unknown note.&lt;/p&gt;">3</span>'))
    _, log = _logs()
    out = E.PubPubInlineNoteFootnoteDetector().transform(s, log)
    assert len(out['noterefs']) == 2


def test_class_pattern_does_not_register_a_whole_notes_section(soup):
    s = soup('<body><section id="footnotes" class="pub-notes"><h1>Footnotes</h1><ol>'
             '<li><p>One.</p></li><li><p>Two.</p></li></ol></section></body>')
    _, log = _logs()
    out = E.ClassPatternFootnoteDetector().transform(s, log)
    assert 'footnotes' not in [f['id'] for f in out['footnotes']]


def test_class_pattern_keeps_a_single_nested_note_whole(soup):
    # One note wrapped twice (div.footnote > p.fn) is NOT a container: keep the outer element so
    # every paragraph of a multi-paragraph note survives.
    s = soup('<body><div class="footnote"><p class="fn"><a id="fn1" href="#r1">1</a> Para one.</p>'
             '<p>Para two.</p></div></body>')
    _, log = _logs()
    out = E.ClassPatternFootnoteDetector().transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn1']
    assert 'Para two.' in out['footnotes'][0]['element'].get_text(' ', strip=True)


# ---------------------------------------------------------------------------
# NotesClassFootnoteDetector — <p class="notes"> with child anchor + backlink
# ---------------------------------------------------------------------------
def test_notes_class_detect_and_extract(soup):
    s = soup('<body><p class="notes"><a id="n1" href="#ref1">1</a> the note</p></body>')
    det = E.NotesClassFootnoteDetector()
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['n1']
    assert out['footnotes'][0]['strategy'] == 'notes_class'


def test_notes_class_requires_backlink(soup):
    # anchor without an href (no backlink) is NOT treated as a footnote definition
    s = soup('<body><p class="notes"><a id="n1">1</a> the note</p></body>')
    out = E.NotesClassFootnoteDetector().transform(s, _logs()[1])
    assert out['footnotes'] == []


def test_notes_class_no_false_positive(soup):
    assert E.NotesClassFootnoteDetector().detect(soup(PLAIN)) is False


# ---------------------------------------------------------------------------
# BlindNotesFootnoteDetector — "blind notes": no in-text marker; the back-of-book
# note carries the only link (a reversed <p class="link_to_text"> back-link to an
# empty <span id> body anchor). Pairs by the back-link id; injects numbered markers.
# ---------------------------------------------------------------------------
def test_blind_notes_detect_and_pair(soup):
    # Body has an empty, hrefless anchor; the note links BACK to it (reversed).
    s = soup('<body><p>Claim by <span id="EndnotePhraseInText0"/>some critics.</p>'
             '<ol class="blindnotes"><li class="x13-BM-Endnotes">'
             '<p class="x13-BM-Endnotes">the note text</p>'
             '<p class="link_to_text"><a href="#EndnotePhraseInText0">GO TO NOTE REFERENCE IN TEXT</a></p>'
             '</li></ol></body>')
    det = E.BlindNotesFootnoteDetector()
    assert det.detect(s) is True
    out = det.transform(s, _logs()[1])
    # definition keyed by the back-link target id, paired with an in-text marker of the same id
    assert [f['id'] for f in out['footnotes']] == ['EndnotePhraseInText0']
    assert out['footnotes'][0]['strategy'] == 'blind_notes'
    assert [n['target_id'] for n in out['noterefs']] == ['EndnotePhraseInText0']
    # empty marker → routes the linker's numeric branch (sequential <sup> injection)
    assert out['noterefs'][0]['original_marker'] == ''
    # the bare <span> anchor was swapped to an <a> so the shared converter can rewrite it
    assert out['noterefs'][0]['element'].name == 'a'
    # the reversed back-link is stripped so "GO TO NOTE…" can't leak into the note content
    assert s.find('p', class_='link_to_text') is None


def test_blind_notes_definition_without_anchor_is_orphan_def(soup):
    # A note whose back-link target is missing from the body → registered as a definition
    # only (the linker counts it as orphaned), never a phantom marker.
    s = soup('<body><p>Prose with no anchor.</p>'
             '<ol class="blindnotes"><li class="x13-BM-Endnotes">'
             '<p class="x13-BM-Endnotes">dangling note</p>'
             '<p class="link_to_text"><a href="#EndnotePhraseInText9">GO TO NOTE REFERENCE IN TEXT</a></p>'
             '</li></ol></body>')
    out = E.BlindNotesFootnoteDetector().transform(s, _logs()[1])
    assert [f['id'] for f in out['footnotes']] == ['EndnotePhraseInText9']
    assert out['noterefs'] == []


def test_blind_notes_marker_relocated_to_sentence_end(soup):
    # The anchor sits BEFORE its key phrase; the marker must move to the end of the sentence.
    s = soup('<body><p>The model is contested by <span id="X0"/>several critics who favour '
             'openness. A later sentence follows.</p>'
             '<ol class="blindnotes"><li class="x13-BM-Endnotes"><p>the note</p>'
             '<p class="link_to_text"><a href="#X0">GO TO NOTE REFERENCE IN TEXT</a></p></li></ol></body>')
    E.BlindNotesFootnoteDetector().transform(s, _logs()[1])
    a = s.find('a', id='X0')
    prev = a.previous_sibling
    assert isinstance(prev, str) and prev.rstrip().endswith('favour openness.')


def test_blind_notes_between_blocks_anchor_moves_inline(soup):
    # Anchor between paragraphs would convert to a stray top-level <sup>; it must move INTO text.
    s = soup('<body><p>Prior paragraph ends here.</p><span id="X1"/>'
             '<p>The next sentence carries the note. And more.</p>'
             '<ol class="blindnotes"><li class="x13-BM-Endnotes"><p>note</p>'
             '<p class="link_to_text"><a href="#X1">GO TO NOTE REFERENCE IN TEXT</a></p></li></ol></body>')
    E.BlindNotesFootnoteDetector().transform(s, _logs()[1])
    a = s.find('a', id='X1')
    assert a.parent.name == 'p'  # now inline in the following paragraph, not a body-level sibling


def test_blind_notes_same_sentence_markers_keep_ascending_order(soup):
    # Two anchors in one sentence resolve to the same full stop — order must stay ascending.
    s = soup('<body><p>A claim <span id="X0"/>and another <span id="X1"/>point all here. Next.</p>'
             '<ol class="blindnotes">'
             '<li class="x13-BM-Endnotes"><p>n0</p><p class="link_to_text"><a href="#X0">GO</a></p></li>'
             '<li class="x13-BM-Endnotes"><p>n1</p><p class="link_to_text"><a href="#X1">GO</a></p></li>'
             '</ol></body>')
    E.BlindNotesFootnoteDetector().transform(s, _logs()[1])
    p = s.find('p')
    assert [a.get('id') for a in p.find_all('a', id=True)] == ['X0', 'X1']


def test_blind_notes_no_false_positive(soup):
    assert E.BlindNotesFootnoteDetector().detect(soup(PLAIN)) is False


# ---------------------------------------------------------------------------
# TableFootnoteDetector — table layouts
# ---------------------------------------------------------------------------
def test_table_detect_by_class(soup):
    s = soup('<body><table class="footnotes"><tr><td>'
             '<a id="fn1" href="#r1">1</a> the note</td></tr></table></body>')
    assert E.TableFootnoteDetector().detect(s) is True


def test_table_no_false_positive(soup):
    s = soup('<body><table class="data"><tr><td>plain cell</td></tr></table></body>')
    assert E.TableFootnoteDetector().detect(s) is False


# ---------------------------------------------------------------------------
# PandocFootnoteDetector — <section class="footnotes">
# ---------------------------------------------------------------------------
def test_pandoc_detect(soup):
    s = soup('<body><section class="footnotes"><ol><li id="fn1">note</li></ol></section></body>')
    assert E.PandocFootnoteDetector().detect(s) is True


def test_pandoc_no_false_positive(soup):
    assert E.PandocFootnoteDetector().detect(soup(PLAIN)) is False


# ---------------------------------------------------------------------------
# EndnoteCharactersFootnoteDetector — <span class="EndnoteCharacters">
# ---------------------------------------------------------------------------
def test_endnote_characters_detect(soup):
    s = soup('<body><p>Claim<a href="#n1"><span class="EndnoteCharacters">1</span></a>.</p>'
             '<p><a id="n1"></a>the note</p></body>')
    assert E.EndnoteCharactersFootnoteDetector().detect(s) is True


def test_endnote_characters_no_false_positive(soup):
    assert E.EndnoteCharactersFootnoteDetector().detect(soup(PLAIN)) is False


# ---------------------------------------------------------------------------
# EnoteFootnoteDetector — <sup class="enote...">
# ---------------------------------------------------------------------------
def test_enote_detect(soup):
    s = soup('<body><p>Claim<sup class="enote"><a href="#n1">1</a></sup>.</p>'
             '<p id="n1">the note</p></body>')
    assert E.EnoteFootnoteDetector().detect(s) is True


def test_enote_no_false_positive(soup):
    # a plain superscript (no enote class) must not trip it
    s = soup('<body><p>E = mc<sup>2</sup>.</p></body>')
    assert E.EnoteFootnoteDetector().detect(s) is False


# ---------------------------------------------------------------------------
# AnchorHeadingFootnoteDetector — <hN id=X>Note N</hN> + content, linked by <a href=#X>
# ---------------------------------------------------------------------------
def test_anchor_heading_detect_and_extract(soup):
    s = soup('<body><p>Claim<a href="#n33">Note 33</a>.</p>'
             '<h2 id="n33">Note 33</h2><p>the note content</p></body>')
    det = E.AnchorHeadingFootnoteDetector()
    assert det.detect(s) is True
    out = det.transform(s, _logs()[1])
    assert any(f['id'] == 'n33' for f in out['footnotes'])


def test_anchor_heading_requires_linked_heading(soup):
    # "Note 33" heading exists but nothing links to its id -> not a footnote definition
    s = soup('<body><h2 id="n33">Note 33</h2><p>content</p></body>')
    assert E.AnchorHeadingFootnoteDetector().detect(s) is False


# ---------------------------------------------------------------------------
# HeuristicFootnoteDetector — always-on fallback
# ---------------------------------------------------------------------------
def test_heuristic_always_detects(soup):
    assert E.HeuristicFootnoteDetector().detect(soup(PLAIN)) is True


# ---------------------------------------------------------------------------
# Cross-detector false-positive sweep: on plain prose, NO specific detector fires.
# ---------------------------------------------------------------------------
def test_no_specific_detector_fires_on_plain_prose(soup):
    specific = [
        E.Epub3SemanticFootnoteDetector, E.AriaRoleFootnoteDetector,
        E.ClassPatternFootnoteDetector, E.NotesClassFootnoteDetector,
        E.BlindNotesFootnoteDetector,
        E.TableFootnoteDetector, E.PandocFootnoteDetector,
        E.EndnoteCharactersFootnoteDetector, E.EnoteFootnoteDetector,
        E.AnchorHeadingFootnoteDetector,
    ]
    fired = [d.__name__ for d in specific if d().detect(soup(PLAIN))]
    assert fired == []


# ---------------------------------------------------------------------------
# Assessment "considered" set: every footnote detector must declare its would_need
# (the markup it keys on), so the no-footnotes diagnostic never has a gap.
# ---------------------------------------------------------------------------
def test_detector_needs_covers_every_footnote_detector():
    import inspect
    detectors = [name for name, obj in inspect.getmembers(E, inspect.isclass)
                 if name.endswith('FootnoteDetector')]
    needs = E.EpubNormalizer._DETECTOR_NEEDS
    missing = [d for d in detectors if d not in needs]
    assert missing == [], f"_DETECTOR_NEEDS missing would_need for: {missing}"
    assert len(detectors) >= 10


# ---------------------------------------------------------------------------
# SectionNumberHeadingDetector — bold, section-numbered blocks in a non-<p> wrapper
# (the christian2014digital scheme: <blockquote class="calibre_21"><span class="bold">1.1. …)
# ---------------------------------------------------------------------------
def test_section_number_heading_levels_from_numbering(soup):
    s = soup('<body>'
             '<blockquote class="calibre_21"><a href="#x"><span class="bold">1. Introduction</span></a></blockquote>'
             '<blockquote class="calibre_21"><span class="bold">1.1. The Need for Studying Digital Labour</span></blockquote>'
             '<blockquote class="calibre_21"><span class="bold">2.3.2.1. Use-Value and Value</span></blockquote>'
             '<blockquote class="calibre_21"><span class="bold">PART I Theoretical Foundations</span></blockquote>'
             '</body>')
    det = E.SectionNumberHeadingDetector()
    assert det.detect(s) is True
    det.transform(s, _logs()[1])
    got = [(h.name, h.get_text(strip=True)) for h in s.find_all(['h1', 'h2', 'h3', 'h4'])]
    assert ('h1', '1. Introduction') in got               # depth 1 → h1
    assert ('h2', '1.1. The Need for Studying Digital Labour') in got
    assert ('h4', '2.3.2.1. Use-Value and Value') in got  # depth 4 → h4
    assert ('h1', 'PART I Theoretical Foundations') in got # PART → h1
    # the TOC back-link is stripped — a heading is not a link
    assert s.find('h1', string=None).find('a') is None


def test_section_number_heading_skips_toc_and_body(soup):
    # the discriminators: a body line with no bold, an un-numbered bold quote, and a real
    # container (block child) — none should become headings (esp. the non-bold TOC twin).
    s = soup('<body>'
             '<blockquote class="toc"><a href="#x">1.1. The Need for Studying Digital Labour</a></blockquote>'  # TOC: no bold
             '<p>711 Third Avenue, New York, NY 10017</p>'                       # body <p> starting with a number
             '<blockquote><span class="bold">An epigraph with no section number</span></blockquote>'
             '<blockquote><p>2.1 a real paragraph container</p></blockquote>'
             '</body>')
    det = E.SectionNumberHeadingDetector()
    assert det.detect(s) is False
    det.transform(s, _logs()[1])
    assert s.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']) == []


def test_heading_needs_covers_section_number_detector():
    # the human-readable heading index must describe this detector (anti-drift, like footnotes above)
    assert 'SectionNumberHeadingDetector' in E.EpubNormalizer._HEADING_NEEDS


# ---------------------------------------------------------------------------
# StyledSectionTitleHeadingDetector — bold section-title <p> (BIBLIOGRAPHY/INDEX/…) → h1
# (christian2014digital: 'BIBLIOGRAPHY' as a bold <p> hid the 573-entry reference list)
# ---------------------------------------------------------------------------
_REF_ENTRY = ('Adorno, Theodor W. 1968/2003. Late capitalism or industrial society? '
              'The fundamental question of the present structure of society.')


def test_section_title_detector_converts_real_section_heading(soup):
    # 'BIBLIOGRAPHY' as a bold styled <p> followed by reference CONTENT → h1 (TOC back-link stripped)
    s = soup('<body>'
             '<p class="x"><a href="#t"><span class="calibre1"><span class="bold">BIBLIOGRAPHY</span></span></a></p>'
             f'<p>{_REF_ENTRY}</p><p>{_REF_ENTRY}</p>'
             '</body>')
    det = E.StyledSectionTitleHeadingDetector()
    assert det.detect(s) is True
    det.transform(s, _logs()[1])
    assert [h.get_text(strip=True) for h in s.find_all('h1')] == ['BIBLIOGRAPHY']
    assert s.find('h1').find('a') is None       # TOC back-link stripped


def test_section_title_detector_skips_toc_entry(soup):
    # the false positive this closes: a bold 'glossary' TOC entry — same title text, but FOLLOWED BY
    # MORE nav links (other TOC entries), not section content → must NOT become a heading.
    s = soup('<body>'
             '<p class="toc"><a href="glossary.xhtml#g"><b>glossary</b></a></p>'
             '<p class="toc"><a href="index.xhtml#i"><b>index</b></a></p>'
             '<p class="toc"><a href="notes.xhtml#n"><b>notes</b></a></p>'
             '</body>')
    det = E.StyledSectionTitleHeadingDetector()
    assert det.detect(s) is False
    det.transform(s, _logs()[1])
    assert s.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']) == []


def test_section_title_detector_no_false_positive(soup):
    # a bold REFERENCE ENTRY, and prose that merely mentions a section word, must NOT convert
    s = soup('<body>'
             f'<p><span class="bold">{_REF_ENTRY}</span></p>'                     # bold but not a bare title
             '<p>See the bibliography for the full list of references below.</p>' # mentions it, not a title
             f'<p>Bibliography</p><p>{_REF_ENTRY}</p>'                            # title text but NOT bold
             '</body>')
    det = E.StyledSectionTitleHeadingDetector()
    assert det.detect(s) is False
    det.transform(s, _logs()[1])
    assert s.find_all(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']) == []


def test_heading_needs_covers_section_title_detector():
    assert 'StyledSectionTitleHeadingDetector' in E.EpubNormalizer._HEADING_NEEDS


# ---------------------------------------------------------------------------
# _document_profile — the raw structural fingerprint (tags + classes + shape signals)
# ---------------------------------------------------------------------------
# ---------------------------------------------------------------------------
# NavStripper — drop page-list / landmarks machine-nav (else page anchors → false footnotes)
# (rudolph1981finance: a 478-anchor page-list put 66 false <sup footnote-ref> at the front)
# ---------------------------------------------------------------------------
def test_nav_stripper_removes_machine_nav_keeps_toc(soup):
    s = soup('<body>'
             '<nav epub:type="toc"><ol><li><a href="#c1">Chapter 1</a></li></ol></nav>'
             '<nav epub:type="page-list"><ol><li><a href="#page_406">406</a></li>'
             '<li><a href="#page_407">407</a></li></ol></nav>'
             '<nav epub:type="landmarks"><ol><li><a href="#cover">Cover</a></li></ol></nav>'
             '<p>body</p></body>')
    det = E.NavStripper()
    assert det.detect(s) is True
    out = det.transform(s, _logs()[1])
    assert out['navs_removed'] == 2 and out['anchors_removed'] == 3
    navs = s.find_all('nav')
    assert len(navs) == 1 and 'toc' in (navs[0].get('epub:type') or '')     # toc kept
    assert s.find('a', href='#page_406') is None                            # page-list gone
    assert s.find('a', href='#cover') is None                               # landmarks gone


def test_nav_stripper_noop_without_machine_nav(soup):
    s = soup('<body><nav epub:type="toc"><a href="#c1">Chapter 1</a></nav><p>x</p></body>')
    assert E.NavStripper().detect(s) is False


# ---------------------------------------------------------------------------
# AriaHiddenOrnamentRemover — drop decorative aria-hidden scene-break glyphs (PRH "—" overhang)
# ---------------------------------------------------------------------------
def test_aria_hidden_ornament_removed_keeps_hr_and_text(soup):
    # PRH scene break: <hr> + decorative aria-hidden em-dash + the next paragraph.
    s = soup('<body><hr class="transition"/>'
             '<div aria-hidden="true" class="x04-Space-Break-Orn">—</div>'
             '<p class="x04-Space-Break-FL">On Musk’s list was a real sentence.</p></body>')
    det = E.AriaHiddenOrnamentRemover()
    assert det.detect(s) is True
    det.transform(s, _logs()[1])
    assert s.find('hr') is not None                       # the real scene break survives
    assert s.find(attrs={'aria-hidden': 'true'}) is None  # the decorative ornament is gone
    assert 'On Musk' in s.get_text()                      # real content untouched


def test_aria_hidden_keeps_real_words_and_structure(soup):
    # aria-hidden on something with actual words, or wrapping block content, must NOT be dropped.
    s = soup('<body>'
             '<div aria-hidden="true">Important spoken caption text</div>'
             '<div aria-hidden="true"><p>nested real paragraph</p></div>'
             '</body>')
    E.AriaHiddenOrnamentRemover().transform(s, _logs()[1])
    assert 'Important spoken caption text' in s.get_text()
    assert s.find('p') is not None


def test_aria_hidden_ornament_no_false_positive(soup):
    assert E.AriaHiddenOrnamentRemover().detect(soup(PLAIN)) is False


def test_document_profile_fingerprints_faked_headings(soup):
    # a Calibre-style book: 0 real headings, bold styled <p> section titles → "headings are faked" signal
    s = soup('<body>'
             '<p class="calibre_"><span class="bold">BIBLIOGRAPHY</span></p>'
             '<p class="calibre_45">Adorno, Theodor W. 1968. Late capitalism. Frankfurt: Suhrkamp.</p>'
             '<p class="calibre_45">Marx, Karl. 1867. Capital. London: Penguin.</p>'
             '</body>')
    prof = E._document_profile(s)
    assert prof['shape_signals']['semantic_headings'] == 0       # no real <h*>
    assert prof['shape_signals']['bold_short_blocks'] >= 1       # the bold 'BIBLIOGRAPHY' title
    assert prof['tag_histogram']['p'] == 3
    assert prof['top_classes']['p.calibre_45'] == 2              # publisher fingerprint surfaces


# ---------------------------------------------------------------------------
# Resilience: one detector throwing must NOT kill the whole conversion. The error is reported in the
# `[detector-error]` format the vibe loop captures + feeds back to the model.
# ---------------------------------------------------------------------------
def test_report_detector_error_emits_model_facing_line(capsys):
    class _Boom:
        name = 'BoomFootnoteDetector'
    logs, log = _logs()
    try:
        raise AttributeError("'NoneType' object has no attribute 'find_next'")
    except AttributeError as e:
        E._report_detector_error(_Boom(), e, log)
    err = capsys.readouterr().err
    assert '[detector-error] BoomFootnoteDetector raised AttributeError' in err   # header the model sees
    assert 'find_next' in err                                                     # the actual cause
    assert any('[detector-error]' in m for m in logs)                             # also in the debug log


# ---------------------------------------------------------------------------
# InlineAnchorNoteFootnoteDetector — empty <a id=X></a> + following note block, linked by <a href=#X><sup>
# ---------------------------------------------------------------------------
def test_inline_anchor_note_detect_extract_and_pair(soup):
    s = soup('<body>'
             '<p>Claim<a href="#fn1"><sup>1</sup></a> and<a href="#fn2"><sup>2</sup></a>.</p>'
             '<h2>NOTES</h2>'
             '<a id="fn1"> </a><p class="smallhangingpara">1 First note text.</p>'
             '<a id="fn2"> </a><p class="smallhangingpara">2 Second note text.</p>'
             '</body>')
    det = E.InlineAnchorNoteFootnoteDetector()
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn1', 'fn2']     # paired by EXPLICIT id, in order
    assert out['footnotes'][0]['strategy'] == 'inline_anchor_note'
    body = out['footnotes'][0]['element'].get_text(strip=True)
    assert body == 'First note text.'                                # content from following block, '1 ' stripped


def test_inline_anchor_note_excludes_toc_links(soup):
    # A TOC <a><sup> link whose target is a chapter HEADING (no following note block) is NOT a footnote.
    s = soup('<body>'
             '<nav><a href="#ch1"><sup>I.</sup></a></nav>'
             '<a id="ch1"></a><h1>Chapter One</h1><p>Body text.</p>'
             '</body>')
    det = E.InlineAnchorNoteFootnoteDetector()
    assert det.detect(s) is False
    _, log = _logs()
    assert det.transform(s, log)['footnotes'] == []


def test_inline_anchor_note_ignores_non_sup_link_targets(soup):
    # A page-nav / cross-ref <a href> (NO <sup>) pointing at an empty anchor must not make it a footnote.
    s = soup('<body>'
             '<a href="#pg1">go to page</a>'
             '<a id="pg1"> </a><p>Page one starts here.</p>'
             '</body>')
    det = E.InlineAnchorNoteFootnoteDetector()
    assert det.detect(s) is False
    _, log = _logs()
    assert det.transform(s, log)['footnotes'] == []


def test_inline_anchor_note_never_restructures_an_anchor_inside_running_text(soup):
    """marxists.org's MECW notes: the id target sits INSIDE the note's paragraph. The 'following block'
    here is not a block at all — `find_next_siblings()` returns only the ELEMENTS of the sentence, so
    wrapping them lifted every <em>/<strong> out of the prose and left the words behind: "The German
    People's Party, established…" was stored as "The , established…" (Critique of the Gotha Programme,
    11 of 14 notes). No count can see that. The note belongs to the block-based detectors."""
    html = ('<body>'
            '<p>Claim<sup class="enote"><a href="#n5">[5]</a></sup>.</p>'
            '<h3>Notes</h3>'
            '<p class="fst"><a id="n5"></a><strong>5.</strong> The <em>German People’s Party</em>, '
            'established in <a href="x.htm">September 1868</a>, embraced the democrats.</p>'
            '</body>')
    s = soup(html)
    before = str(s.find('p', class_='fst'))
    det = E.InlineAnchorNoteFootnoteDetector()
    _, log = _logs()

    assert det.transform(s, log)['footnotes'] == []
    assert str(s.find('p', class_='fst')) == before                  # byte-for-byte untouched
    assert det.detect(s) is False

    # The block-based detector takes the whole paragraph, sentence intact.
    enote = E.EnoteFootnoteDetector().transform(s, log)
    assert [f['id'] for f in enote['footnotes']] == ['n5']
    assert 'The German People’s Party, established in September 1868, embraced' in \
        ' '.join(enote['footnotes'][0]['element'].get_text(' ').split()).replace(' ,', ',')


def test_inline_anchor_note_still_takes_the_block_that_follows_an_anchor_in_a_container(soup):
    # The scheme's real shape is unaffected, including inside a <div> that also holds other blocks.
    s = soup('<body><p>Claim<a href="#fn1"><sup>1</sup></a>.</p>'
             '<div class="notes"><a id="fn1"></a><p>1 First note, with <em>emphasis</em> in place.</p></div></body>')
    det = E.InlineAnchorNoteFootnoteDetector()
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn1']
    assert out['footnotes'][0]['element'].get_text() == 'First note, with emphasis in place.'


# ---------------------------------------------------------------------------
# AnchoredFootnoteScheme — the declarative factory the two detectors above are now instances of
# ---------------------------------------------------------------------------
def test_anchored_scheme_inline_anchor_via_factory(soup):
    s = soup('<body><p>x<a href="#fn1"><sup>1</sup></a></p>'
             '<a id="fn1"> </a><p class="smallhangingpara">1 note one.</p></body>')
    det = E.AnchoredFootnoteScheme(name='X', marker='sup-link', definition='empty-anchor')
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fn1']
    assert out['footnotes'][0]['element'].get_text(strip=True) == 'note one.'   # number stripped (empty-anchor default)


def test_anchored_scheme_note_heading_via_factory(soup):
    s = soup('<body><p>x<a href="#n1">Note 1</a></p>'
             '<h2 id="n1">Note 1</h2><p>The note body.</p><h2>Next chapter</h2></body>')
    det = E.AnchoredFootnoteScheme(name='Y', marker='any-href', definition='note-heading')
    assert det.detect(s) is True
    _, log = _logs()
    out = det.transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['n1']
    assert out['footnotes'][0]['element'].get_text(strip=True) == 'The note body.'
    assert s.find('a', href='#n1').get_text(strip=True) == '1'                  # 'Note 1' marker normalised → '1'


def test_anchored_scheme_rejects_unknown_enum():
    import pytest
    with pytest.raises(ValueError):
        E.AnchoredFootnoteScheme(name='Z', marker='bogus', definition='empty-anchor')
    with pytest.raises(ValueError):
        E.AnchoredFootnoteScheme(name='Z', marker='sup-link', definition='bogus')
    with pytest.raises(ValueError):
        E.AnchoredFootnoteScheme(name='Z', marker='sup-link', definition='empty-anchor', content='nope')


# ---------------------------------------------------------------------------
# HeuristicFootnoteDetector, pattern 7 — the definition is wherever the marker POINTS.
# marxists.org prints a dozen definition shapes; these are the ones no shape-based pattern knew
# (prod 2026-11-26: 662 dead "[1]" links across 21 books, 344 of them in the Grundrisse).
# ---------------------------------------------------------------------------
def _pointed(soup, html):
    s = soup(html)
    _, log = _logs()
    out = E.HeuristicFootnoteDetector().transform(s, log)
    return s, [f['id'] for f in out['footnotes'] if f['strategy'] == 'heuristic_pointed_definition'], out


def test_a_marker_pointing_at_a_block_that_opens_with_the_same_number_is_a_note(soup):
    # Grundrisse: an EMPTY id anchor inside a span, then "1." — no backlink, no "Notes" heading.
    _, ids, out = _pointed(soup, '<body><p>the Robinsonades, <a href="#p018_p018-note1">[1]</a> which express</p>'
                                 '<p><span class="term">Introduction</span></p>'
                                 '<p><span class="term"><a id="p018_p018-note1"></a>1.</span> Utopias on the lines of Defoe.</p></body>')
    assert ids == ['p018_p018-note1']
    assert out['footnotes'][0]['element'].get_text(' ', strip=True).endswith('Utopias on the lines of Defoe.')


def test_a_reciprocal_pair_whose_id_sits_on_an_empty_anchor_is_a_note(soup):
    # Marx's doctoral thesis: "(1)" in parentheses; the definition's id is on an empty anchor beside its backlink.
    _, ids, _ = _pointed(soup, '<body><p>the true thing.” <sup class="anote"><a href="#n1" id="n1b">(1)</a></sup> But</p>'
                               '<p><a id="n1"></a> <sup class="anote"><a href="#n1b">(1)</a></sup> Aristotle, On the Soul.</p></body>')
    assert ids == ['n1']                                # and the backlink (pointing BACKWARD) minted nothing


def test_an_unlinked_number_in_a_span_is_dropped_and_a_typo_marker_is_printed_whole(soup):
    # The Bakuninists at Work: the marker reads "2]" and the note's number is a plain span.
    s, ids, out = _pointed(soup, '<body><p>the Geneva Congress. <a href="#n2">2]</a></p>'
                                 '<h3>Notes</h3><p><a id="n2"></a><span class="term">2</span> On July 1, 1873, the Council met.</p></body>')
    assert ids == ['n2']
    assert out['footnotes'][0]['element'].get_text(' ', strip=True) == 'On July 1, 1873, the Council met.'
    assert out['noterefs'][0]['original_marker'] == '[2]'


def test_a_numbered_link_that_points_at_prose_or_backward_is_not_a_note(soup):
    _, ids, _ = _pointed(soup, '<body><p id="top">1848 was a year.</p>'
                               '<p>See chapter <a href="#c2">2</a> and section <a href="#s3">[3]</a>, or go <a href="#top">[1]</a> back.</p>'
                               '<h2 id="c2">Chapter Two</h2><p id="s3">Three things follow from this.</p>'
                               '<p>Mid-paragraph target: prose first <a id="x4"></a>4. then more. <a href="#x4">[4]</a></p></body>')
    assert ids == []


def test_a_marker_whose_target_opens_with_a_different_number_is_not_a_note(soup):
    _, ids, _ = _pointed(soup, '<body><p>claim <a href="#n5">[5]</a></p><p><a id="n5"></a>6. Some other note.</p></body>')
    assert ids == []


# ---------------------------------------------------------------------------
# EnoteFootnoteDetector — Lenin's "footnote-as-sidebar": the note printed INSIDE its marker's paragraph
# ---------------------------------------------------------------------------
def test_a_sidebar_note_is_lifted_out_of_its_paragraph_and_the_placeholder_removed(soup):
    s = soup('<body><p>features of a “Marsh”.<sup class="enote"><a href="#fw1" id="bk1">[2]</a></sup> '
             '<span class="footnote-as-sidebar"> <sup class="endnote"><a href="#bk1" id="fw1">[2]</a></sup> '
             'There are people in our Party today.</span> A consequence followed.</p>'
             '<h3>Notes</h3><p class="endnote"><sup class="endnote"><a href="#bk1">[2]</a></sup>'
             '<em>Note: This footnote has been moved into the body of the document.</em></p></body>')
    _, log = _logs()
    out = E.EnoteFootnoteDetector().transform(s, log)
    assert [f['id'] for f in out['footnotes']] == ['fw1']
    note = out['footnotes'][0]['element']
    assert note.name == 'p' and 'There are people in our Party today.' in note.get_text()
    body = s.find('p')
    assert 'There are people' not in body.get_text() and 'A consequence followed.' in body.get_text()
    assert 'moved into the' not in s.get_text()
    assert s.find('span', class_='footnote-as-sidebar') is None


def test_an_empty_anchor_linked_only_from_below_is_a_backlink_target_not_a_definition(soup):
    # Left-Wing Communism: `<a id="b1"></a>` marks the spot in the BODY the note's backlink returns to.
    # Read as a marker, that backlink made the body paragraphs after the anchor "the note".
    s = soup('<body><p>The old Iskra.</p><a id="b1"></a><p>Body text that follows the anchor.</p>'
             '<h3>Notes</h3><a id="n1"></a><p class="endnote"><sup class="endnote"><a href="#b1">[1]</a></sup> The note.</p>'
             '</body>')
    det = E.InlineAnchorNoteFootnoteDetector()
    _, log = _logs()
    out = det.transform(s, log) if det.detect(s) else {'footnotes': []}
    assert [f['id'] for f in out['footnotes']] == []
    assert s.find('p', string='Body text that follows the anchor.') is not None


def test_an_anchor_standing_just_before_the_note_identifies_it(soup):
    # 1844 Manuscripts: the id anchor sits BETWEEN paragraphs. On Afghanistan: it closes the
    # previous note, or sits inside the "Footnotes" heading.
    _, ids, out = _pointed(soup, '<body><p>humanity <a href="#p011_p011-fn06">[6]</a>, and <a href="#p011_p011-fn07">[7]</a>; clans<a href="#p011_p011-fn08">[8]</a>.</p>'
                                 '<h3>Footnotes <a id="p011_p011-fn06"> </a></h3>'
                                 '<p class="fst"><span class="term">6.</span> The expression was borrowed.'
                                 '<a id="p011_p011-fn07"> </a></p>'
                                 '<p class="fst"><span class="term">7.</span> Marx uses the term.</p>'
                                 '<a id="p011_p011-fn08"> </a>'
                                 '<p class="fst"><span class="term">8.</span> Engels uses the term.</p></body>')
    assert ids == ['p011_p011-fn06', 'p011_p011-fn07', 'p011_p011-fn08']
    assert [f['element'].get_text(' ', strip=True)[:8] for f in out['footnotes']] == ['The expr', 'Marx use', 'Engels u']


def test_an_anchor_before_a_block_that_opens_with_another_number_is_not_a_note(soup):
    _, ids, _ = _pointed(soup, '<body><p>claim <a href="#fn5">[5]</a></p><a id="fn5"> </a><p>6. Some other note.</p>'
                               '<p>more <a href="#fn9">[9]</a></p><p>Prose first.<a id="fn9"></a></p><p>Then text, then</p><p>9. a note far away.</p></body>')
    assert ids == []


def test_a_star_pointing_at_an_anchor_before_an_unnumbered_note_identifies_it(soup):
    # Letters of Marx and Engels: the editor's note follows the signature and prints no marker.
    _, ids, out = _pointed(soup, '<body><p>started by the death of Brown<a href="#p001_p001-note"><b>*</b></a>, and in Russia.</p>'
                                 '<p class="sig">Your<br/>K. M.</p>'
                                 '<a id="p001_p001-note"></a>'
                                 '<p class="information">BROWN, JOHN (1800-59). American revolutionary.</p>'
                                 '<p>about the Fenians<a href="#p042_p042-note">[*]</a>. The vile deeds</p>'
                                 '<a id="p042_p042-note"></a>'
                                 '<p class="information">A group of Fenians were sentenced to death.</p></body>')
    assert ids == ['p001_p001-note', 'p042_p042-note']
    assert [f['element'].get_text(' ', strip=True)[:12] for f in out['footnotes']] == ['BROWN, JOHN ', 'A group of F']


def test_an_unnumbered_block_is_a_note_only_for_a_star_and_never_under_another_marker(soup):
    # A NUMBER pointing at an anchor before unmarked prose is a cross-reference ("see section 3"),
    # and a star before a block that opens with another note's number points somewhere else.
    _, ids, _ = _pointed(soup, '<body><p>see <a href="#p002_p002-sec">3</a> below, and<a href="#p002_p002-n">*</a></p>'
                               '<a id="p002_p002-sec"></a><p>The third section opens here.</p>'
                               '<a id="p002_p002-n"></a><p>4. Some other note.</p></body>')
    assert ids == []


def test_a_notes_own_backlink_never_makes_the_paragraph_after_its_marker_a_note(soup):
    # Capital, chapter 1: the note's backlink "A." returns to an empty anchor closing a body
    # paragraph, and the NEXT paragraph happens to open with the word "A".
    s, ids, out = _pointed(soup, '<body><p>the labour incorporated in it. <sup class="enote"><a href="#p011_p011-A">[A]</a></sup><a id="p011_p011-12b"> </a></p>'
                                 '<p>A thing can be a use value, without having value.</p>'
                                 '<p class="information"><span class="info"><a href="#p011_p011-12b" id="p011_p011-A">A.</a></span> The following passage occurs.</p></body>')
    assert 'p011_p011-12b' not in [f['id'] for f in out['footnotes']]
    assert not any(f['element'].get_text().startswith('A thing') for f in out['footnotes'])


def test_an_anchor_that_follows_the_printed_number_identifies_the_note(soup):
    # The Campaign for the German Imperial Constitution: the number, THEN the anchor.
    _, ids, out = _pointed(soup, '<body><p>the "March Clubs",<sup class="enote"><a href="#n135">[135]</a></sup> swore</p>'
                                 '<p class="fst"><span class="term">135</span><a id="n135"></a> The March Association was founded.</p></body>')
    assert ids == ['n135']
    assert out['footnotes'][0]['element'].get_text(' ', strip=True) == 'The March Association was founded.'


def test_a_verse_number_reached_from_a_cross_reference_is_not_a_note(soup):
    # A study Bible: "13.8–18" in an outline links forward to verse 18, which opens with its own number
    # as a link — to somewhere else. Two verses were taken out of the text as notes.
    _, ids, _ = _pointed(soup, '<body><p>The prayers (<a href="#v8" id="x8">13.8</a>–<a href="#v18" id="x18">18</a>).</p>'
                               '<p><sup><a class="StartVersenum" id="v1" href="#x1">1</a></sup>In the second year.</p>'
                               '<p id="x1">Outline.</p>'
                               '<p><sup><a class="StartVersenum" id="v18" href="#v1">18</a></sup> And all Israel cried out mightily.</p></body>')
    assert ids == []


def test_a_link_target_standing_between_blocks_is_seated_in_the_block_it_precedes(soup):
    # marxists.org prints section anchors BETWEEN blocks; a book is one node per block, so the
    # anchor was dropped and the contents link went dead (Grundrisse: 34 of 297).
    s = soup('<body><p><a href="#s3">Third Observation</a> and <a href="#end">the end</a></p>'
             '<a id="s3"></a><a id="unused"></a><h5>Third Observation</h5><p>Text.<a id="in"></a></p><a name="end"></a></body>')
    assert E.seat_loose_link_targets(s) == 2
    assert s.find('h5').find('a', id='s3') is not None and s.find('h5').get_text() == 'Third Observation'
    assert s.find_all('p')[-1].find('a', id='end') is not None          # nothing follows: the last block takes it
    assert s.find('a', id='unused').parent.name == 'body'               # nothing links to it: left alone


# ---------------------------------------------------------------------------
# Index page LOCATORS are not note markers (Grundrisse: ~1,000 locators read as refs, then the
# reverse-definition lookup cut 31 body paragraphs out as their "definitions").
# ---------------------------------------------------------------------------
def _bare_refs(soup, html):
    s = soup(html)
    _, log = _logs()
    out = E.HeuristicFootnoteDetector().transform(s, log)
    return [r['original_marker'] for r in out['noterefs'] if r['strategy'] == 'heuristic_bare_symbol_link']


def test_index_entry_locators_are_not_noterefs(soup):
    assert _bare_refs(soup, '<body><p><em>Ager Publicus</em>, <a href="#c4" id="i1">471</a>, '
                            '<a href="#c5" id="i2">483</a>, <a href="#c6" id="i3">490</a></p>'
                            '<p>Darimon, Alfred, <a href="#c7" id="i4">115</a></p></body>') == []


def test_a_glued_bare_number_marker_still_counts(soup):
    # the marker shape locators must not swallow: glued to the text, or after a comma in PROSE
    assert _bare_refs(soup, '<body><p>De la réforme des banques, Paris, 1856.<a href="#n1" id="r1">1</a></p>'
                            '<p>the Robinsonades, <a href="#n2" id="r2">2</a> which express the idea that '
                            'society is made of individuals. And more prose follows here.</p></body>') == ['1', '2']


def test_table_header_cell_marker_is_not_a_note_row(soup):
    # 'Date¹ | Author²' in a data table: the first cell carries text besides its anchor, so it is an
    # in-text marker, not a note number — taking 'Author²' as the definition orphaned the real note
    s = soup('<body><table><tr><td><p><em>Date</em><a href="#n1" id="m1"><sup>1</sup></a></p></td>'
             '<td><p><em>Author</em><a href="#n2" id="m2"><sup>2</sup></a></p></td></tr></table></body>')
    _, log = _logs()
    assert E.TableFootnoteDetector().transform(s, log)['footnotes'] == []
