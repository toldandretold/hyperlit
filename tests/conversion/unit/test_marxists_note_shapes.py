"""marxists.org note shapes found in the 2026-12-06 shelf lint (marxists-org archive), each run END TO
END through the same two scripts a real import runs (epub_normalizer.py -> process_document.py) on an
EPUB packed by the stitcher's own `pack_epub`, so the keep-notes flag and spine prefixing are real.

Every case is the real markup of the work it names, cut down. Each asserts the thing a reader sees:
every note linked to the RIGHT text, no orphan, no dead link, and no word of the source lost.
"""
import json
import os
import re
import subprocess
import sys
import zipfile

import pytest

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))
PY = os.path.join(ROOT, 'app', 'Python')
sys.path.insert(0, PY)

from ingestion.marxists import stitch  # noqa: E402


def convert(tmp_path, pages):
    """pages: [(title, body html)] -> (nodes [html], footnotes [{footnoteId, content}], audit)."""
    meta = {'title': 'Test Work', 'author': 'Tester', 'index_url': 'https://www.marxists.org/archive/t/index.htm',
            'language': 'en'}
    chapters = [(f'p{i:03d}.xhtml', title, body) for i, (title, body) in enumerate(pages)]
    src = tmp_path / 'epub_original'
    src.mkdir()
    epub = tmp_path / 'original.epub'
    epub.write_bytes(stitch.pack_epub(meta, chapters, {}))
    zipfile.ZipFile(epub).extractall(src)
    for script, args in (('epub_normalizer.py', [str(src), str(tmp_path), 'shapetest']),
                         ('process_document.py', [str(tmp_path / 'main-text.html'), str(tmp_path), 'shapetest'])):
        run = subprocess.run([sys.executable, os.path.join(PY, script), *args], capture_output=True, text=True)
        assert run.returncode == 0, run.stderr[-2000:]
    nodes = [json.loads(l)['content'] for l in (tmp_path / 'nodes.jsonl').read_text().splitlines() if l.strip()]
    fpath, apath = tmp_path / 'footnotes.json', tmp_path / 'audit.json'
    footnotes = json.loads(fpath.read_text()) if fpath.exists() else []
    audit = json.loads(apath.read_text()) if apath.exists() else {}
    return nodes, footnotes, audit


def text(html):
    flat = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', html)).strip()
    return re.sub(r'\s+([,.;:)])', r'\1', flat)          # a tag boundary is not a space before punctuation


def linked(nodes, footnotes):
    """[(marker text, its note's text)] in reading order, for body markers."""
    by_id = {f['footnoteId']: text(f['content']) for f in footnotes}
    out = []
    for n in nodes:
        if 'role="doc-footnote"' in n:
            continue
        for m in re.finditer(r'<sup class="footnote-ref" fn-count-id="([^"]*)" id="([^"]+)"', n):
            out.append((m.group(1), by_id.get(m.group(2), '')))
    return out


def dead_links(nodes):
    ids = set(re.findall(r'\bid="([^"]+)"', ' '.join(nodes)))
    return [h for n in nodes for h in re.findall(r'href="#([^"]+)"', n) if h not in ids]


def test_a_paragraph_holding_a_run_of_notes_is_one_note_per_br(tmp_path):
    """Marx's Mathematical Manuscripts: a page's notes are ONE <p class="information"> separated by
    <br/>. Only the first note was ever extracted — 27 of 168 in the book — and note 88's source
    forgets its <br/>, so it is recognised by its link pointing BACK at its reference."""
    body = ('<h1>On the Differential</h1>'
            '<p>Let x increase.<sup class="enote"><a href="p000.xhtml#p000-note1" id="p000-back_note1">1</a></sup> '
            'The factor was finite.<sup class="enote"><a href="p000.xhtml#p000-note2" id="p000-back_note2">2</a></sup> '
            'A second remark.<sup class="enote"><a href="p000.xhtml#p000-asterisk" id="p000-back_asterisk">*</a></sup> '
            'And a last one.<sup class="enote"><a href="p000.xhtml#p000-note3" id="p000-back_note3">3</a></sup></p>'
            '<p style="text-align: center;"><i>d(uz) udz + zdu .<sup class="enote"><a href="p000.xhtml#p000-note4" id="p000-back_note4">4</a></sup></i></p>'
            '<p class="information">'
            '<span class="info"><sup class="enote"><a href="p000.xhtml#p000-back_note1" id="p000-note1">1</a></sup></span> '
            'The manuscript was written in 1881 for Engels.<br/>'
            '<span class="info"><sup class="enote"><a href="p000.xhtml#p000-back_note2" id="p000-note2">2</a></sup></span> '
            'A finite difference is a non-zero difference.<br/>'
            '<span class="info"><sup class="enote"><a href="p000.xhtml#p000-back_asterisk" id="p000-asterisk">*</a></sup></span> '
            'In French in the original. - Trans.<br/>'
            '<span class="info"><sup class="enote"><a href="p000.xhtml#p000-back_note3" id="p000-note3">3</a></sup></span> '
            'Marx distinguishes two sides of each equation.'
            '\t<span class="info"><sup class="enote"><a href="p000.xhtml#p000-back_note4" id="p000-note4">4</a></sup></span> '
            'In Hind’s textbook the method is not illustrated.</p>')
    nodes, footnotes, audit = convert(tmp_path, [('On the Differential', body)])
    got = linked(nodes, footnotes)
    assert [t[:24] for _m, t in got] == ['The manuscript was writt', 'A finite difference is a',
                                        'In French in the origina', 'Marx distinguishes two s',
                                        'In Hind’s textbook the m']
    assert not audit.get('unmatched_defs') and not dead_links(nodes)
    # The equation that CARRIES marker 4 is body text, not a note (the old paragraph-start test
    # accepted an anchor anywhere inside the block's first child).
    assert any('d(uz) udz + zdu' in n and 'role="doc-footnote"' not in n for n in nodes)


def test_a_glossary_of_names_stays_printed_with_working_name_links(tmp_path):
    """Trotsky's The War and the International: body names link to a "Glossary of Names". Taken as
    footnotes, every entry orphaned and 95 name links went dead; a name link INSIDE a real note
    became that note's alias and the glossary entry lost its name ("<strong>, Helmuth von…"); and
    "(See <a>Note 40</a>)" lost its words."""
    body = ('<p>Paul <a href="p000.xhtml#p000-bmilyukov" id="p000-fmilyukov">Milyukov</a> negotiated.'
            '<sup class="enote"><a href="p000.xhtml#p000-b1" id="p000-f1">[1]</a></sup> '
            'The feud of the <a href="p000.xhtml#p000-bkarageorge" id="p000-fkarageorge">Karageorgevitch</a>es.'
            '<sup class="enote"><a href="p000.xhtml#p000-b2" id="p000-f2">[2]</a></sup></p>'
            '<p class="endnote"><a href="p000.xhtml#p000-f1" id="p000-b1">1.</a> In the words of '
            '<a href="p000.xhtml#p000-bmoltke" id="p000-fmoltke">Moltke</a>, Chief of Staff, a fight for hegemony.</p>'
            '<p class="endnote"><a href="p000.xhtml#p000-f2" id="p000-b2">2.</a> The Stuttgart Conference took place '
            'in 1907, (See <a href="p000.xhtml#p000-b1">Note 1</a>): the Copenhagen Conference in 1910.</p>'
            '<h3>Glossary of Names</h3>'
            '<p class="endnote"><strong><a href="p000.xhtml#p000-fmilyukov" id="p000-bmilyukov">Milyukov</a>, Paul '
            '(1859–1943):</strong> Leader of the Constitutional Democrats.</p>'
            '<p class="endnote"><strong><a href="p000.xhtml#p000-fmoltke" id="p000-bmoltke">Moltke</a>, Helmuth von '
            '(1848–1916):</strong> German Chief of Staff.</p>'
            '<p class="endnote"><strong><a href="p000.xhtml#p000-fkarageorge" id="p000-bkarageorge">Karageorgevitch:</a>'
            '</strong> The ruling family of Serbia, rivals of the '
            '<a href="p000.xhtml#p000-bobrenovich" id="p000-fobrenovich">Obrenoviches</a>.</p>'
            '<p class="endnote"><a href="p000.xhtml#p000-fobrenovich" id="p000-bobrenovich"></a>'
            '<strong>Obrenovich:</strong> Alternative ruling family of Serbia. '
            '(See <a href="p000.xhtml#p000-bkarageorge">Karageorgevitch</a>)</p>')
    nodes, footnotes, audit = convert(tmp_path, [('The War', body)])
    assert len(footnotes) == 2 and not audit.get('unmatched_defs')
    assert [t[:20] for _m, t in linked(nodes, footnotes)] == ['In the words of Molt', 'The Stuttgart Confer']
    assert not dead_links(nodes)
    flat = text(' '.join(nodes))
    assert 'Moltke, Helmuth von' in flat and 'Milyukov, Paul' in flat
    assert '(See Note 1)' in flat and '(See Karageorgevitch)' in flat
    assert '[Karageorgevitch]' not in flat


def test_starred_author_notes_and_an_unlinked_marker_pair_with_their_notes(tmp_path):
    """Trotsky's The First Five Years / Draper's Marx and the Economic-Jew Stereotype: the author's own
    notes are numbered 1*, 2* beside the editors' 1, 2 (Draper's on classed links), and Draper's
    `<a class="mia" id="fd">[4*]</a>` and `<a id="f23" ref="#n23">[23]</a>` forgot their href — the
    note's backlink names them and they print its marker, so they pair. The book-wide numbering
    never shows the source's 23 beside its own."""
    body = ('<p>The minority rushes ahead. <span class="note"><a href="p000.xhtml#p000-tn1" id="p000-tf1">[1*]</a></span> '
            'Leon called it a people-class. <a class="mia" href="p000.xhtml#p000-na" id="p000-fa">[2*]</a> '
            'Who can object to this? <a class="mia" id="p000-fd">[4*]</a> '
            'The editors add one.<sup class="enote"><a href="p000.xhtml#p000-n1" id="p000-f1">[1]</a></sup> '
            'The commercial stereotype. <a id="p000-f23" ref="#n23">[23]</a> Lessing was dead.</p>'
            '<h3>Notes</h3>'
            '<p class="endnote"><a href="p000.xhtml#p000-tf1" id="p000-tn1">1*.</a> Paul Levi came forward with a criticism.</p>'
            '<p class="note"><a href="p000.xhtml#p000-fa" id="p000-na">2*.</a> Abram Leon wrote in 1942.</p>'
            '<p class="note"><a href="p000.xhtml#p000-fd" id="p000-nd">4*.</a> See page 200 for two citations.</p>'
            '<p class="note"><a href="p000.xhtml#p000-f1" id="p000-n1">1.</a> Silberner, M. Hess, p. 34.</p>'
            '<p class="note"><a href="p000.xhtml#p000-f23" id="p000-n23">23.</a> Waldman: Goethe, pp. 246–268.</p>')
    nodes, footnotes, audit = convert(tmp_path, [('Starred', body)])
    got = linked(nodes, footnotes)
    assert [t[:16] for _m, t in got] == ['Paul Levi came f', 'Abram Leon wrote', 'See page 200 for',
                                        'Silberner, M. He', 'Waldman: Goethe,']
    assert not audit.get('unmatched_defs') and not dead_links(nodes)
    numbers = [m for m, _t in got if m.isdigit()]
    assert len(numbers) == len(set(numbers))                  # no number opens two different notes
    assert not any(re.match(r'\s*1\*\.', t) for _m, t in got)  # the note no longer opens with "1*."


def test_sub_notes_cited_inside_a_note_link_and_continuations_stay_with_their_note(tmp_path):
    """Walters' Foreword (Trotsky's Military Writings vol. 4): note 4 cites sub-note "[4a]" from its
    middle, and note 1 continues into an indented quotation that cites [2] — neither the paragraph
    holding a sub-note marker nor the quotation is a note of its own."""
    body = ('<p>Estonia made peace.<sup class="enote"><a href="p000.xhtml#p000-fw04" id="p000-bk04">[4]</a></sup> '
            'The Far East.<sup class="enote"><a href="p000.xhtml#p000-fw01" id="p000-bk01">[1]</a></sup></p>'
            '<h3>Endnotes</h3>'
            '<p class="endnote"><a href="p000.xhtml#p000-bk01" id="p000-fw01">1.</a> The situation was briefly as follows:</p>'
            '<p class="quoteb">In the spring of 1920 the guerrillas held the territory'
            '<sup class="enote"><a href="p000.xhtml#p000-fw02" id="p000-bk02"><span class="note">[2]</span></a></sup>, '
            'and the Japanese withdrew.</p>'
            '<p class="endnote"><a href="p000.xhtml#p000-bk02" id="p000-fw02">2.</a> The Far Eastern Republic.</p>'
            '<p class="endnote"><a href="p000.xhtml#p000-bk04" id="p000-fw04">4.</a> Peace was signed in the town of Yuryev '
            '<a href="p000.xhtml#p000-fw04a" id="p000-bk04a"><span class="note">[4a]</span></a>, and ratified.</p>'
            '<p class="endnote">The RSFSR paid Lithuania three million gold roubles.</p>'
            '<p class="endnote"><a href="p000.xhtml#p000-bk04a" id="p000-fw04a">4a.</a> Usually called the Treaty of Dorpat.</p>')
    nodes, footnotes, audit = convert(tmp_path, [('Foreword', body)])
    assert not audit.get('unmatched_defs'), audit.get('unmatched_defs')
    notes = {text(f['content'])[:22] for f in footnotes}
    assert {'Peace was signed in th', 'The situation was brie', 'The Far Eastern Republ',
            'Usually called the Tre'} <= notes
    assert not any(n.startswith('In the spring of 1920') for n in notes)
    assert not any(n.startswith('The RSFSR paid') for n in notes)


def test_a_printed_note_drops_its_source_number_beside_an_empty_anchor(tmp_path):
    """The German Ideology: `<span class="term"><a id="p79"></a><a href="#3a">3.</a></span>` — the empty
    page anchor beside the number hid the number from the stripper, and the note was reprinted
    "[18] 3. N.B. — …" with a dead backlink."""
    body = ('<p>The development already attained.<sup class="enote"><a href="p000.xhtml#p000-3" id="p000-3a">'
            '<span class="NOTE">[3]</span></a></sup></p>'
            '<p class="fst"><span class="term"><a id="p000-p79"></a>\n<a href="p000.xhtml#p000-3a" id="p000-3">3.</a></span> '
            'N.B. — It must not be forgotten that the serf’s need of existing.</p>')
    nodes, footnotes, audit = convert(tmp_path, [('Ideology', body)])
    assert not audit.get('unmatched_defs') and not dead_links(nodes)
    printed = next(n for n in nodes if 'role="doc-footnote"' in n)
    assert re.search(r'\[\d+\]\s*(?:<a id="[^"]+"></a>\s*)?N\.B\.', printed), printed


def test_a_rule_drawn_in_type_is_not_a_heading(tmp_path):
    """Marx's Mathematical Manuscripts sets `<h4>____________</h4>` and `<h3>. . . .</h3>` between
    sections: blank entries in the table of contents. They stay printed, as paragraphs."""
    body = ('<h1>Some Supplements</h1><p>First section text that is long enough.</p>'
            '<h4>____________</h4><p>Second section text.</p><h3>.\t.\t.\t.</h3><h2>III. Lagrange’s Theory</h2>')
    nodes, _f, _a = convert(tmp_path, [('Supplements', body)])
    headings = [text(n) for n in nodes if re.match(r'\s*<h[1-6]', n)]
    assert headings == ['Some Supplements', 'III. Lagrange’s Theory']
    assert any('____________' in n for n in nodes)


def test_the_stitcher_labels_a_page_by_its_heading_without_markers_or_by_nothing():
    """The Grundrisse's contents read "ch03.htm", "f115-150.htm"… (the FILE NAME was the fallback for a
    page with no heading) and "The Chapter on Capital [18]" (the heading's note marker)."""
    from bs4 import BeautifulSoup
    page = lambda html: BeautifulSoup(html, 'lxml')
    assert stitch.page_label(page('<h1>The Chapter on Capital <sup class="enote"><a href="#n18">[18]</a></sup></h1>')) \
        == 'The Chapter on Capital'
    assert stitch.page_label(page('<h2>The Leipzig Council [37]</h2>')) == 'The Leipzig Council'
    assert stitch.page_label(page('<html><head><title>Notebook III</title></head><body><p>text</p></body></html>')) \
        == 'Notebook III'
    assert stitch.page_label(page('<p>a continuation page with no heading</p>')) is None
    epub = stitch.pack_epub({'title': 'W', 'author': 'A', 'index_url': 'https://www.marxists.org/x/index.htm',
                             'language': 'en'}, [('p000.xhtml', 'Intro', '<p>x</p>'), ('p001.xhtml', None, '<p>y</p>')], {})
    import io
    z = zipfile.ZipFile(io.BytesIO(epub))
    ncx = next(z.read(n).decode() for n in z.namelist() if n.endswith('.ncx'))
    assert ncx.count('<navPoint') == 1 and 'p001.xhtml' not in ncx


# ---------------------------------------------------------------- round two (2026-12-07)

def test_mis_decoded_characters_are_repaired_and_genuine_accents_left_alone():
    """Marx's Mathematical Manuscripts: 10 of 30 pages were UTF-8 decoded as cp1252 ("Kolâ€™man")."""
    from shared.mojibake import repair_mojibake
    assert repair_mojibake('Kolâ€™man, AnnÃ¤herungswert, x₁â†’x, point de dÃ©part, 0, 1, 2 â€¦') \
        == 'Kol’man, Annäherungswert, x₁→x, point de départ, 0, 1, 2 …'
    assert repair_mojibake('“derivativeâ€�') == '“derivative”'     # the lost 0x9D byte
    for clean in ('Ãlvaro Siza', 'Âge', 'naïve café', '— “quoted” …'):
        assert repair_mojibake(clean) == clean
    # …and the stitcher reads an undeclared UTF-8 page as UTF-8.
    assert stitch.decode('<p>Kol’man über</p>'.encode('utf-8')) == '<p>Kol’man über</p>'
    assert stitch.decode('<p>“cp1252”</p>'.encode('cp1252')) == '<p>“cp1252”</p>'


def test_a_book_stitched_with_mojibake_is_repaired_on_reconvert(tmp_path):
    nodes, _f, _a = convert(tmp_path, [('Page', '<p>The mathematician E. Kolâ€™man wrote of the AnnÃ¤herungswert.</p>')])
    assert any('Kol’man' in n and 'Annäherungswert' in n for n in nodes)


def test_the_last_updated_footer_is_not_text_and_a_repeated_spine_page_is_printed_once(tmp_path):
    """Walters' Foreword printed "Last updated on: 28.12.2006" 43 times; The Case of Leon Trotsky's
    report was stitched twice (its foreword's sub-contents and the main contents both link it)."""
    report = '<h2>Report</h2><p>Your sub-commission, which was empowered to go to Mexico, took the testimony.</p>'
    meta = {'title': 'T', 'author': 'A', 'index_url': 'https://www.marxists.org/x/index.htm', 'language': 'en'}
    epub = stitch.pack_epub(meta, [('p000.xhtml', 'Intro', '<p>Introduction text here.</p><p class="updat">Last updated on: 28.12.2006</p>'),
                                   ('p001.xhtml', 'Report', report), ('p001.xhtml', 'Report', report)], {})
    src = tmp_path / 'epub_original'
    src.mkdir()
    zipfile.ZipFile(__import__('io').BytesIO(epub)).extractall(src)
    for script, args in (('epub_normalizer.py', [str(src), str(tmp_path), 'dup']),
                         ('process_document.py', [str(tmp_path / 'main-text.html'), str(tmp_path), 'dup'])):
        subprocess.run([sys.executable, os.path.join(PY, script), *args], capture_output=True, text=True, check=True)
    flat = ' '.join(json.loads(l)['content'] for l in (tmp_path / 'nodes.jsonl').read_text().splitlines() if l.strip())
    assert flat.count('Your sub-commission') == 1
    assert 'Last updated' not in flat


def test_a_bracketed_number_link_to_an_editors_note_is_a_marker(tmp_path):
    """The Civil War in France's drafts: `[<a href="notes.htm#en176">176</a>]` → the MECW notes page."""
    nodes, footnotes, audit = convert(tmp_path, [
        ('Draft', '<p>Before the conclusion at Frankfort of the peace treaty,[<a href="p001.xhtml#p001-en176">176</a>] '
                  'he appealed to the provinces.</p>'),
        ('Notes', '<p class="information"><span class="info"><a id="p001-en176">176.</a></span> '
                  'The peace treaty of Frankfort signed on May 10, 1871.</p>')])
    got = linked(nodes, footnotes)
    assert [t[:24] for _m, t in got] == ['The peace treaty of Fran']
    assert not audit.get('unmatched_defs')
    body = next(n for n in nodes if 'peace treaty,' in n)
    assert ',[<sup' not in body and '</sup>]' not in body          # the printed brackets went with the link


# ---------------------------------------------------------------- the source-fidelity check itself

def _fidelity(tmp_path, pages):
    convert(tmp_path, pages)
    return json.loads((tmp_path / 'source_fidelity.json').read_text())


def test_source_fidelity_is_silent_on_a_faithful_book(tmp_path):
    """Drop capitals, one-letter words, short notes, a run of notes in one paragraph, a table's cells
    and a literal entity were each a false alarm while the check was being built."""
    r = _fidelity(tmp_path, [('Page',
        '<p><span class="cap">T</span>he voice that speaks in this book is the voice of one man alone.</p>'
        '<p><span class="cap">A</span> conference of the military delegates met in Moscow that week.</p>'
        '<p>Although his treatise appeared in 1744 (see p.15<sup class="enote"><a href="p000.xhtml#p000-a4" id="p000-b4">*4</a></sup>), '
        'the method prevailed.<sup class="enote"><a href="p000.xhtml#p000-a5" id="p000-b5">*5</a></sup></p>'
        '<table><tr><td><p>d) Right is that which man considers right</p></td><td><p>Right is that which I consider right.</p></td></tr></table>'
        '<p>McLellan: Marx before Marxism (1970), pp. 141&amp;ndash,142; also his edition of the Early Texts.</p>'
        '<p class="information"><span class="info"><sup class="enote"><a href="p000.xhtml#p000-b4" id="p000-a4">*4</a></sup></span> See p.76<br/>'
        '<span class="info"><sup class="enote"><a href="p000.xhtml#p000-b5" id="p000-a5">*5</a></sup></span> Ibid.</p>')])
    assert r['checked']['notes'] == 2
    assert not r['lost_text'] and not r['wrong_note'] and not r['marker_lost'] and not r['lost_page']


def test_source_fidelity_reports_lost_text_a_lost_marker_and_a_wrong_note(tmp_path):
    """Exercised directly on a written book: the comparison, not the converter, is under test."""
    from digestion.finalAudit import source_fidelity as sf
    src = ('<p>The first chapter has a sentence that the book will keep entirely intact.</p>'
           '<p>The second paragraph is one the converter silently dropped from the book.</p>'
           '<p>A claim about the Stuttgart Conference of the Second International.<a href="p000.xhtml#n1" id="r1">[1]</a> '
           'And a claim about the Copenhagen Conference held three years later.<a href="p000.xhtml#n2" id="r2">[2]</a></p>'
           '<p id="n1"><a href="p000.xhtml#r1">1.</a> Stuttgart took place in 1907.</p>'
           '<p id="n2"><a href="p000.xhtml#r2">2.</a> Copenhagen took place in 1910.</p>')
    sf.write_witness(str(tmp_path), [('p000.xhtml', src)])
    nodes = ['<p>The first chapter has a sentence that the book will keep entirely intact.</p>',
             '<p>A claim about the Stuttgart Conference of the Second International.'
             '<sup class="footnote-ref" fn-count-id="1" id="F2">1</sup> And a claim about the Copenhagen '
             'Conference held three years later.</p>']
    (tmp_path / 'nodes.jsonl').write_text('\n'.join(json.dumps({'content': n}) for n in nodes))
    (tmp_path / 'footnotes.jsonl').write_text(json.dumps({'footnoteId': 'F2', 'content': '<p>Copenhagen took place in 1910.</p>'}))
    r = sf.assess(str(tmp_path))
    # the dropped paragraph, and the Stuttgart note the book no longer holds anywhere
    assert [x['excerpt'][:20] for x in r['lost_text']] == ['The second paragraph', 'Stuttgart took place']
    assert [x['marker'] for x in r['wrong_note']] == ['[1]']          # Stuttgart's marker opens Copenhagen's note
    assert [x['marker'] for x in r['marker_lost']] == ['[2]']         # the Copenhagen sentence kept, its marker gone


def test_angle_brackets_in_a_note_keep_their_words(tmp_path):
    # Theories of Surplus-Value (MECW): Marx's own insertions are printed in <angle brackets>, escaped
    # in the page as &lt;…&gt;. The note writer re-serialised loose text with str(), which UN-escapes
    # it, so the next parse read "<As Opdyke calls … labour”.>" as a tag and the note shipped as
    # "||486| |486||" (prod lint 2026-12-07: the shelf's one "marker opens the wrong footnote").
    body = (
        '<p>For Mr. <em>Opdyke</em>, a typical Yankee,<sup class="enote"><a href="#_ftn3" id="_ftnref3">*</a></sup>'
        ' landed property or rent becomes the legal reflection of capital.</p>'
        '<p>Body text with &lt;an insertion of Marx’s&gt; stays too.</p>'
        '<hr/>'
        '<p><a href="#_ftnref3" id="_ftn3">*</a> <span class="context">||486|</span> &lt;As Opdyke calls landed\n'
        'property “the legalised reflection of the capital”, so “capital is the legalised\n'
        'reflection of other people’s labour”.&gt; <span class="context">|486||</span></p>'
    )
    nodes, footnotes, _ = convert(tmp_path, [('Chapter', body)])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 1
    assert 'As Opdyke calls landed property' in pairs[0][1]
    assert 'other people’s labour' in pairs[0][1]
    assert any('an insertion of Marx’s' in n for n in nodes)


def test_editors_letter_notes_carry_on_past_z_as_doubled_letters(tmp_path):
    # Theories of Surplus-Value, Part II: the editors' lettered notes run a…z and then aa, bb … zz
    # (60 markers over three chapters). Single letters were linked; doubled ones stayed bare links
    # and every one of their notes printed nowhere near its text (prod lint 2026-12-07).
    body = (
        '<p>It would be<a href="#_ftn27" id="_ftnref27">[z]</a> true, and it would'
        '<a href="#_ftn28" id="_ftnref28">[aa]</a> be strictly true, he says.'
        '<a href="#_ftn29" id="_ftnref29">[bb]</a></p>'
        '<hr/>'
        '<p><a href="#_ftnref27" id="_ftn27">[z]</a> The manuscript has “is”.—Ed.</p>'
        '<p><a href="#_ftnref28" id="_ftn28">[aa]</a> The manuscript has “Then” instead of “it will be”.—Ed.</p>'
        '<p><a href="#_ftnref29" id="_ftn29">[bb]</a> The manuscript has “his” instead of “of the”.—Ed.</p>'
    )
    # Through the stitcher's own page step, as a crawl does: it is what turns a reciprocal pair into
    # a note marker before the EPUB is packed.
    from bs4 import BeautifulSoup
    page = BeautifulSoup(body, 'lxml').body
    stats = __import__('collections').Counter()
    stitch.normalise_reciprocal_notes(page, stats)
    stitch.normalise_one_way_notes(page, stats)
    nodes, footnotes, _ = convert(tmp_path, [('Chapter', page.decode_contents())])
    pairs = linked(nodes, footnotes)
    # A superscript the reader taps, printed bare: "aa", not "[aa]".
    assert [m for m, _ in pairs] == ['z', 'aa', 'bb']
    notes = [n for _, n in pairs]
    assert len(notes) == 3
    assert 'has “is”' in notes[0]
    assert '“Then” instead of “it will be”' in notes[1]
    assert '“his” instead of “of the”' in notes[2]
    assert not any('[aa]' in t or '[bb]' in t for t in notes)


def test_source_fidelity_reads_a_sidebar_note_as_a_note_not_as_its_paragraph(tmp_path):
    # One Step Forward, Two Steps Back: MIA prints a long note INSIDE the paragraph, in a
    # span.footnote-as-sidebar right after its marker, and the paragraph carries on after it; a
    # "moved into the body" placeholder stands where the note was. The book keeps every word (the
    # note is reprinted where it sits), but the check read the paragraph with the note inside it,
    # so the words across the seam matched nothing: 60 "text missing" findings on two Lenin books
    # (prod lint 2026-12-07), every one a false alarm.
    r = _fidelity(tmp_path, [('Page',
        '<p>Comrade Martov said half the Congress was prepared to overthrow the Programme Committee. Precisely.'
        '<sup class="enote"><a href="p000.xhtml#p000-fw1" id="p000-bk1">[2]</a></sup>\n'
        '<span class="footnote-as-sidebar">\n<sup class="endnote"><a href="p000.xhtml#p000-bk1" id="p000-fw1">[2]</a></sup>'
        ' Martov added: “On this occasion much harm was done by Plekhanov’s witticism about asses.”\n</span>\n'
        'The immediate cause of the conflict was indeed trifling, yet it did become a matter of principle.</p>'
        '<p>The next paragraph carries on the argument about the voting at the Congress.</p>'
        '<p class="information">Note: This footnote has been moved into the body of the document.</p>')])
    assert r['checked']['notes'] == 1
    assert not r['lost_text'], r['lost_text']
    assert not r['marker_lost'] and not r['wrong_note']


def test_a_stray_quote_in_the_notes_own_marker_does_not_unlink_it(tmp_path):
    # One Step Forward, Two Steps Back p.14: `<sup class="endnote">"<a …>[2]</a></sup>` — a stray
    # quote typed into the definition's marker. The pair is still a reciprocal pair; the marker
    # stayed a bare "[2]" link instead (prod 2026-12-07).
    nodes, footnotes, _ = convert(tmp_path, [('Chapter',
        '<p>All the delegates declared that this did not mean the endorsement of the editorial board, but only of the trend,'
        '<sup class="enote"><a href="p000.xhtml#p000-fw1" id="p000-bk1">[2]</a></sup> '
        '<span class="footnote-as-sidebar"> <sup class="endnote">"<a href="p000.xhtml#p000-bk1" id="p000-fw1">[2]</a></sup>'
        ' See Minutes, p. 140, Akimov’s speech on the election of the Central Organ.</span> '
        'and not a single protest was raised against these declarations.</p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 1                       # numbered book-wide, so it reads "1", not the page's "2"
    assert 'Akimov’s speech on the election' in pairs[0][1]
    assert '[2]' not in ''.join(nodes)            # no dead link left behind


def test_square_brackets_in_a_reference_id_do_not_unlink_its_note(tmp_path):
    # Dialectics of Nature p.18: `<a href="#p018-5" id="p018-[5]">[5]</a>`, its note linking back to
    # `#p018-[5]`. A reciprocal pair like any other, left a bare link (prod 2026-12-07).
    nodes, footnotes, _ = convert(tmp_path, [('Chapter',
        '<p>Hegel treats the antagonism of mechanism and teleology as a long superseded standpoint.'
        '<sup class="enote"><a href="p000.xhtml#p000-5" id="p000-[5]">[5]</a></sup> Hence Haeckel copied incorrectly.</p>'
        '<p class="fst"><span class="term"><a href="p000.xhtml#p000-[5]" id="p000-5">5.</a></span> See Appendix II, p. 330.</p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 1 and 'See Appendix II, p. 330' in pairs[0][1]
    assert '[5]' not in ''.join(nodes)


def test_one_note_printed_for_two_markers_serves_both(tmp_path):
    # Dialectics of Nature p.7: `<p><a id="p007-3">3.</a>, <a id="p007-4">4.</a> See Appendix II, p. 334.</p>`
    # — the editors print ONE note for two references. Marker 3 was linked; marker 4 stayed a bare link.
    nodes, footnotes, _ = convert(tmp_path, [('Chapter',
        '<p>Faraday says the action in both cases may, hereafter, prove to be the same."'
        ' <sup class="enote"><a href="p000.xhtml#p000-3" id="p000-n3">[3]</a></sup></p>'
        '<p>Its angry self is exhibited by every body when excited. (Philosophy of Nature, paragraph 324.)'
        ' <sup class="enote"><a href="p000.xhtml#p000-4" id="p000-n4">[4]</a></sup></p>'
        '<p class="fst"><a href="p000.xhtml#p000-n3" id="p000-3"><span class="term">3.</span></a>, '
        '<a href="p000.xhtml#p000-n4" id="p000-4"><span class="term">4.</span></a> See Appendix II, p. 334.</p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 2
    assert all('See Appendix II, p. 334' in n for _, n in pairs)
    assert '[3]' not in ''.join(nodes) and '[4]' not in ''.join(nodes)


def test_one_note_for_two_markers_with_each_number_in_a_term_span(tmp_path):
    # Dialectics of Nature p.18: the same shape with each number wrapped — `<span class="term"><a …>4.</a>
    # </span>, <span class="term"><a href="#p018-[5]" …>5.</a></span> See Appendix 11, p. 330.` Marker 5
    # vanished and note 4 read ", 5. See Appendix 11" (prod 2026-12-07).
    nodes, footnotes, _ = convert(tmp_path, [('Chapter',
        '<p>Treating it as a long superseded standpoint, in his History of Philosophy.'
        '<sup class="enote"><a href="p000.xhtml#p000-4" id="p000-[4]">[4]</a></sup> Hence Haeckel copied incorrectly.</p>'
        '<p>Otherwise treating it as a long superseded standpoint.<sup class="enote"><a href="p000.xhtml#p000-5" id="p000-[5]">[5]</a></sup>'
        ' Hence he arrived at the beautiful result.</p>'
        '<p class="fst"><span class="term"><a href="p000.xhtml#p000-[4]" id="p000-4">4.</a></span>,\n'
        '<span class="term"><a href="p000.xhtml#p000-[5]" id="p000-5">5.</a></span> See Appendix 11, p. 330.</p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 2
    assert all(n.startswith('See Appendix 11, p. 330') for _, n in pairs), pairs


def test_source_fidelity_ignores_a_note_marker_word_and_a_stray_doctype(tmp_path):
    # Capital: MIA marks a note "[note]" — linked, and printed as the superscript "note", not as a word.
    # The Case of Leon Trotsky: a `<!DOCTYPE HTML PUBLIC …>` stranded mid-sentence in a letter, which
    # the book rightly drops. Both read as "text missing" (prod lint 2026-12-07).
    r = _fidelity(tmp_path, [('Page',
        '<p>The religious world is but the reflex of the real world.<sup class="enote">'
        '<a href="p000.xhtml#p000-note" id="p000-noteb">[note]</a></sup> And for a society based upon commodities.</p>'
        '<p>Agradecemos la invitación para nombrar una persona que en <!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.0 Transitional//EN">'
        ' representación de nuestra Organización asista a las sesiones.</p>'
        '<p><a href="p000.xhtml#p000-noteb" id="p000-note">[note]</a> Compare the fetishism of commodities.</p>')])
    assert not r['lost_text'], r['lost_text']
    assert not r['marker_lost'] and not r['wrong_note']


def test_a_twice_escaped_entity_prints_as_its_character_and_a_typo_as_printed(tmp_path):
    # Draper, Marx and the Economic-Jew Stereotype: "pp. 141&amp;ndash,142" in the page. The dash used
    # to appear only because the note writer un-escaped text (the same accident that deleted Marx's
    # <insertions>); it is now decoded on purpose. "&ndahs420" is a typo and stays as printed.
    nodes, _, _ = convert(tmp_path, [('Chapter',
        '<p>McLellan: Marx before Marxism (1970), pp. 141&amp;ndash,142; and pp. 419&amp;ndahs;420; AT&amp;T.</p>')])
    body = ' '.join(nodes)
    assert '141–,142' in body
    assert '419&amp;ndahs;420' in body and 'AT&amp;T' in body
