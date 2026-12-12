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
    # Two notes, plus the second entry for note 1 that "(See Note 1)" now opens (2026-12-08: a note
    # citing another note by number links it, instead of leaving the words dead).
    assert len(footnotes) == 3 and not audit.get('unmatched_defs')
    assert [t[:20] for _m, t in linked(nodes, footnotes)] == ['In the words of Molt', 'The Stuttgart Confer']
    assert not dead_links(nodes)
    flat = text(' '.join(nodes))
    assert 'Moltke, Helmuth von' in flat and 'Milyukov, Paul' in flat
    assert '(See Karageorgevitch)' in flat
    two = next(f for f in footnotes if 'Stuttgart' in f['content'])
    see = re.search(r'\(See Note\s*<sup class="footnote-ref" fn-count-id="[^"]+" id="([^"]+)"', two['content'])
    assert see and 'In the words of' in next(f['content'] for f in footnotes if f['footnoteId'] == see.group(1))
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


# ---------------------------------------------------------------- the 2026-12-08 sample (lint v16)

def test_a_marker_set_apart_from_its_words_keeps_them_apart(tmp_path):
    # Lafargue, The Boulanger Question: "Laguerre <sup>[11]</sup>and others" — the space BEFORE the
    # marker is dropped (it hugs its word), and with it the only space between "Laguerre" and "and".
    # Draper, Out of Their Own Mouths: "Bolchevisme\n<sup><a>[9] </a></sup>Apr. 1" — the space inside.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>Laur of La France, Laguerre <sup class="enote"><a href="p000.xhtml#p000-n11" id="p000-f11">[11]</a></sup>'
        'and others sang the praises of Boulanger. And the Cahiers du Bolchevisme\n<sup class="enote">'
        '<a href="p000.xhtml#p000-n12" id="p000-f12">[12] </a></sup>Apr. 1, 1935, p. 402, agreed. Rochefort '
        '<sup class="enote"><a href="p000.xhtml#p000-n13" id="p000-f13">[13]</a></sup>, Déroulède.</p>'
        '<p class="information"><a href="p000.xhtml#p000-f11" id="p000-n11">11.</a> Former secretary to Louis Blanc.</p>'
        '<p class="information"><a href="p000.xhtml#p000-f12" id="p000-n12">12.</a> The party monthly.</p>'
        '<p class="information"><a href="p000.xhtml#p000-f13" id="p000-n13">13.</a> Henri Rochefort.</p>')])
    body = next(n for n in nodes if 'Laguerre' in n)
    plain = re.sub(r'<sup[^>]*>.*?</sup>', '', body)
    assert 'Laguerre and others' in plain
    assert 'Bolchevisme Apr. 1' in plain
    assert 'Rochefort, Déroulède' in plain                    # punctuation still hugs the marker
    assert len(linked(nodes, footnotes)) == 3


def test_words_before_the_first_year_of_a_parenthesis_are_kept(tmp_path):
    # Lenin, Disruption of Unity: "(as was the case, for example, during the discussion of the slogan:
    # a Duma, or Cadet, Ministry, in 1906, or … in 1907)" — two years, so the citation scanner split it
    # at ", Capital" and dropped every part before the first year: "(Ministry, in 1906, …".
    nodes, _, _ = convert(tmp_path, [('Page',
        '<p>They disputed among themselves in the united workers’ organisations (as was the case, for example, '
        'during the discussion of the slogan: a Duma, or Cadet, Ministry, in 1906, or during the elections of '
        'delegates to the London Congress in 1907), and questions were decided by a majority vote.</p>'
        '<p>The younger generation of workers should know exactly whom they are dealing with, when individuals '
        'come before them with claims that since 1908 have been refuted, and in 1912 again.</p>')])
    assert '(as was the case, for example, during the discussion of the slogan: a Duma, or Cadet, Ministry, in 1906' in text(' '.join(nodes))


def test_a_paragraph_set_inside_a_superscript_is_prose_and_its_own_marker_still_links(tmp_path):
    # Lenin, Eighth Congress of the R.C.P.(B.): two body paragraphs wrapped in `<sup class="endnote">`.
    # The whole paragraph became a "marker" numbered by its own text, and note [11] inside it lost its link.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p><sup class="endnote">Theoretically, Comrade Bukharin understands this perfectly and says that the programme '
        'must be concrete. If Marx said of manufacture that it was a superstructure on mass small production,'
        '<sup class="enote"><a href="p000.xhtml#p000-fw11" id="p000-bk11"><sup class="endnote">[11]</sup></a></sup> '
        'imperialism is a superstructure on the old capitalism.</sup></p>'
        '<p class="endnote"><a href="p000.xhtml#p000-bk11" id="p000-fw11">[11]</a> See Karl Marx, Capital, Vol. 1, p. 368.</p>')])
    body = next(n for n in nodes if 'Theoretically' in n)
    assert 'fn-count-id="Theoretically' not in body
    assert body.startswith('<p') and 'Theoretically, Comrade Bukharin' in text(body)
    assert [t[:20] for _m, t in linked(nodes, footnotes)] == ['See Karl Marx, Capit']


def test_a_note_marked_note_opens_its_note_without_the_label(tmp_path):
    # Letters of Marx and Engels: "…rotten farce <a href="#p031-note">[note]</a>, Caussidière…" and,
    # after the signature, `<a id="p031-note"></a><span class="term"><a href="#p031-cite">Note</a></span>:
    # Referring to Hegel…`. It stayed a link to the back of the book.
    nodes, footnotes, _ = convert(tmp_path, [('Letter',
        '<p>Everything is re-enacted twice over, once as grand tragedy and the second time as rotten farce '
        '<a href="p000.xhtml#p000-note" id="p000-cite">[note]</a>, Caussidière for Danton.</p>'
        '<p class="sig">Your F. E.</p>'
        '<p class="information"><a id="p000-note"></a><span class="term"><a href="p000.xhtml#p000-cite">Note</a></span>: '
        'Referring to Hegel, Lectures on the Philosophy of History.</p>')])
    got = linked(nodes, footnotes)
    assert len(got) == 1 and got[0][1].startswith('Referring to Hegel')
    farce = next(n for n in nodes if 'rotten farce' in n)
    assert '<a href' not in farce                     # a marker now, not a link to the back of the book


def test_roman_and_greek_lettered_note_labels_are_stripped(tmp_path):
    # Draper, Marx and Engels on Women's Liberation: his own notes are roman beside the editors' arabic,
    # and 9α was added after 9. Each note kept its label as a link back to an anchor the conversion had
    # removed — tapping it jumped to the end of the book.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>Engels explained to a feminist <a href="p000.xhtml#p000-nm" id="p000-fm">[XIII]</a>: equal wages. '
        'At bottom it was private interest. <a href="p000.xhtml#p000-n9a" id="p000-f9a">[9α]</a></p>'
        '<p class="note"><a href="p000.xhtml#p000-fm" id="p000-nm">XIII.</a> This was Gertrud Guillaume-Schack.</p>'
        '<p class="note"><a href="p000.xhtml#p000-f9a" id="p000-n9a">9α.</a> E: Cond. Wkg. Cl., 179-180.</p>')])
    notes = [t for _m, t in linked(nodes, footnotes)]
    assert notes == ['This was Gertrud Guillaume-Schack.', 'E: Cond. Wkg. Cl., 179-180.']
    assert not any('href="#' in f['content'] for f in footnotes)


def test_a_note_citing_another_note_by_number_opens_that_note(tmp_path):
    # Draper, Israel's Arab Minority: "8. Peretz (<a href="#n1">n1</a>), v. II, p. 229." — note 1 cites
    # the work in full. The link was deleted with its words: "Peretz (), v. II, p. 229".
    r_nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>Land was seized under the absentee laws.<a href="p000.xhtml#p000-n1" id="p000-f1">[1]</a> '
        'Much of it was confiscated.<a href="p000.xhtml#p000-n8" id="p000-f8">[8]</a></p>'
        '<p class="note"><a href="p000.xhtml#p000-f1" id="p000-n1">1.</a> Don Peretz, Israel and the Palestine Arabs, Washington, 1958.</p>'
        '<p class="note"><a href="p000.xhtml#p000-f8" id="p000-n8">8.</a> Peretz (<a href="p000.xhtml#p000-n1">n1</a>), v. II, p. 229.</p>')])
    eight = next(f for f in footnotes if 'v. II, p. 229' in f['content'])
    m = re.search(r'Peretz \(<sup class="footnote-ref" fn-count-id="[^"]+" id="([^"]+)"', eight['content'])
    assert m, eight['content']
    target = next(f for f in footnotes if f['footnoteId'] == m.group(1))
    assert 'Don Peretz, Israel and the Palestine Arabs' in target['content']
    r = json.loads((tmp_path / 'source_fidelity.json').read_text())
    assert not r['wrong_note'] and not r['lost_text'] and not r['marker_lost']


def test_page_navigation_lines_and_the_repeated_work_title_are_not_the_book(tmp_path):
    # Roy, Historical Role of Islam: every chapter ends `<h4><a>Next chapter</a> | <a>Contents</a></h4>
    # <h5><a>MN Roy Internet Archive</a> | <a>Marxists Internet Archive</a></h5>` and opens by
    # reprinting the work's title as a heading — the contents listed each of them once per chapter.
    title = '<h3>Historical Role of Islam:<br/>An Essay on Islamic Culture</h3>'
    nav = ('<h4><a href="p00{n}.xhtml">Next chapter</a>\xa0|\xa0<a href="p000.xhtml">Contents</a></h4>'
           '<h5><a href="https://www.marxists.org/archive/roy/index.htm">MN Roy Internet Archive</a>\xa0|\xa0'
           '<a href="https://www.marxists.org/index.htm">Marxists Internet Archive</a></h5>')
    pages = [(f'Chapter {i}', f'{title}<h2>Chapter {i}: Part {i}</h2><p>The phenomenal success of Islam, '
                              f'chapter {i}, was primarily due to its revolutionary significance.</p>' + nav.format(n=i + 1))
             for i in range(3)]
    nodes, _, _ = convert(tmp_path, pages)
    flat = text(' '.join(nodes))
    assert 'Next chapter' not in flat and 'Internet Archive' not in flat
    assert flat.count('An Essay on Islamic Culture') == 1
    r = json.loads((tmp_path / 'source_fidelity.json').read_text())
    assert not r['lost_text'], r['lost_text']


def test_a_page_an_earlier_page_already_printed_is_stitched_once(tmp_path):
    # Marx, Results of the Direct Production Process: the site ends the Results page with Marx's
    # "Unplaced Footnotes" and also publishes them as a page of their own; both were stitched.
    unplaced = ''.join(f'<p>Unplaced footnote number {i}: the real increase or reduction in the working '
                       f'population during the ten-year period, item {i}.</p>' for i in range(6))
    nodes, _, _ = convert(tmp_path, [('Results', '<h2>Results</h2><p>The direct production process is the '
                                                 'unity of labour process and valorisation process.</p>' + unplaced),
                                     ('Unplaced', '<h2>Unplaced Footnotes</h2>' + unplaced)])
    assert text(' '.join(nodes)).count('Unplaced footnote number 3:') == 1


def test_an_unlinked_contents_page_is_not_a_run_of_empty_headings(tmp_path):
    # Anti-Dühring: the contents page's entries, unlinked, as headings — every part was listed twice in
    # the book's contents, the first time with nothing under it ("Notes" with nothing under it).
    nodes, _, _ = convert(tmp_path, [
        ('Title', '<h1>Anti-Dühring</h1><p>Herr Eugen Dühring’s Revolution in Science, written in 1877.</p>'
                  '<h3>Contents</h3><h4>Prefaces</h4><h4>Introduction</h4><h3>Part I: Philosophy</h3><h3>Notes</h3>'),
        ('Prefaces', '<h3>Prefaces</h3><h1>I — London, June 11 1878</h1><p>The following work is by no means the '
                     'fruit of any inner urge.</p>')])
    heads = [text(n) for n in nodes if re.match(r'<h[1-6]', n)]
    assert 'Contents' not in heads and 'Notes' not in heads and 'Part I: Philosophy' not in heads
    assert 'I — London, June 11 1878' in heads and 'Prefaces' in heads


def test_source_fidelity_matches_a_marker_whose_words_are_mostly_figures(tmp_path):
    # Luxemburg, The Accumulation of Capital: "… = 1,760c + 880v = 2,640 Total: 8,690(1)" — the witness's
    # stretch before the marker folds to under 24 letters, the book's key to 24, and they never met.
    r = _fidelity(tmp_path, [('Page',
        '<table><tr><td><p class="quoter">I. (4,400c + 440c) + (1,100v + 110v) = 4,840c + 1,210v = 6,050<br/>'
        'II. (1,600c + 50c + 110c) + 800v + 25v + 55v) = 1,760c + 880v = 2,640<br/>'
        'Total: 8,690<sup class="enote"><a href="p000.xhtml#p000-foot-1" id="p000-doc-1">(1)</a></sup></p></td></tr></table>'
        '<p>This quotation is given at length since it shows very clearly how Marx effects accumulation.</p>'
        '<p class="endnote"><a href="p000.xhtml#p000-doc-1" id="p000-foot-1">1.</a> Capital, vol.ii, pp.598-9.</p>')])
    assert not r['marker_lost'] and not r['wrong_note'], r


# ---------------------------------------------------------------- the 2026-12-08 second sample

def test_a_bracketed_letter_link_is_a_marker(tmp_path):
    # Engels' Debates on the Law on Thefts of Wood: `…le remède même." <a href="#p000-na">[a]</a>` and
    # `<p><a id="p000-na"></a><span class="term">a</span> "There are two kinds of corruption…"`. A
    # bracketed single letter was not a marker shape, so all nine editors' notes stayed links.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>"Il y a deux genres de corruption," says Montesquieu. <a href="p000.xhtml#p000-na">[a]</a></p>'
        '<p>People are put in separate boxes <a href="p000.xhtml#p000-nb">[b]</a>, and the noble are sawn.</p>'
        '<h3>Notes</h3>'
        '<p class="fst"><a id="p000-na"></a><span class="term">a</span> "There are two kinds of corruption," says Montesquieu.</p>'
        '<p class="fst"><a id="p000-nb"></a><span class="term">b</span> A pun on the German word Kasten.</p>')])
    assert [t[:24] for _m, t in linked(nodes, footnotes)] == ['"There are two kinds of ', 'A pun on the German word']
    assert not dead_links(nodes)
    r = json.loads((tmp_path / 'source_fidelity.json').read_text())
    assert r['checked']['notes'] == 2                     # fold("[a]") was '' — letter notes were never checked


def test_a_backlink_landing_on_an_empty_anchor_still_vouches_for_its_note(tmp_path):
    # James, State Capitalism and World Revolution: `[<a href="#n1">1</a>]<a id="r1"></a>` — the note's
    # backlink lands on the empty anchor BESIDE the marker; and its label is `<span class="term"><a
    # id="n1"></a><a href="#r1">1</a>.</span>`, full stop inside. Engels' Origin of the Family: the
    # backlink lands on an empty anchor at the top of the page. Both stayed links.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<a id="p000-top"></a><h2>Preface</h2>'
        '<p>Marx’s essential critique of Hegel. [<a href="p000.xhtml#p000-n1">1</a>]<a id="p000-r1"></a> Only the proletariat.</p>'
        '<p>Morgan’s Ancient Society <span class="note"><a href="p000.xhtml#p000-1"><sup class="enote">[2]</sup></a></span> received the same treatment.</p>'
        '<h3>Notes</h3>'
        '<p class="information"><span class="term"><a id="p000-n1"></a><a href="p000.xhtml#p000-r1">1</a>.</span> Cf. "Critique of the Hegelian Dialectic".</p>'
        '<a id="p000-1"></a><p class="fst"><strong><a href="p000.xhtml#p000-top">[2]</a></strong> Ancient Society, or Researches in the Lines of Human Progress.</p>')])
    notes = [t for _m, t in linked(nodes, footnotes)]
    assert notes == ['Cf. "Critique of the Hegelian Dialectic".', 'Ancient Society, or Researches in the Lines of Human Progress.']
    assert not dead_links(nodes)
    r = json.loads((tmp_path / 'source_fidelity.json').read_text())
    assert r['checked']['notes'] >= 1 and not r['wrong_note'] and not r['marker_lost']


def test_a_star_pointing_at_a_note_that_opens_with_the_word_note(tmp_path):
    # A Contribution to the Critique of Political Economy: `…alienated labor<a href="#p009-note"><b>*</b></a>.`
    # and `<p class="information"><a href="#p009-9a" id="p009-note"><span class="info">Note:</span></a>
    # MECW has…`. The star stayed a link to the back of the book.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>He fails to recognize in money the direct embodiment of this alienated labor<a href="p000.xhtml#p000-note"><b>*</b></a>. He therefore fails.</p>'
        '<h3>Note</h3>'
        '<p class="information"><a href="p000.xhtml#p000-9a" id="p000-note"><span class="info">Note:</span></a> MECW has “he is bound to mistake money”.</p>')])
    got = linked(nodes, footnotes)
    assert len(got) == 1 and got[0][1].startswith('MECW has')
    assert not dead_links(nodes)


def test_a_marker_pointing_at_another_marker_and_an_anchor_closing_the_previous_note(tmp_path):
    # Left-Wing Communism: the second "[30]" links `#p008-b30` — the FIRST [30]'s id, not the note; and
    # note 32 ends `…p. 395). <a id="p008-f33"></a></p>`, the address of note 33 printed in the next
    # paragraph. Marker [33] opened note 32's text: a wrong link.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>The political flair necessary for the speedy solution of complex problems.<sup class="enote">'
        '<a href="p000.xhtml#p000-id30" id="p000-b30">[30]</a></sup></p>'
        '<p>“What childish innocence it is!” (Frederick Engels, “Programme of the Blanquist Communards”,'
        '<sup class="endnote"><a href="p000.xhtml#p000-b30">[30]</a></sup> from the German newspaper).</p>'
        '<p>We were together with them at Zimmerwald and Kienthal,<sup class="endnote"><a href="p000.xhtml#p000-f33">[33]</a></sup> and issued joint manifestos.</p>'
        '<p class="endnote"><sup class="enote"><a href="p000.xhtml#p000-b30" id="p000-id30">[30]</a></sup> See Marx/Engels, Werke, Bd. 18, S.533.</p>'
        '<p class="endnote">Lenin is referring to Engels’s letter to Sorge of November 29, 1886 (Selected Correspondence, p. 395). <a id="p000-f33"></a></p>'
        '<p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-b33">[33]</a></sup> The reference is to the conferences in Zimmerwald and Kienthal.</p>')])
    got = [t[:24] for _m, t in linked(nodes, footnotes)]
    assert got == ['See Marx/Engels, Werke, ', 'See Marx/Engels, Werke, ', 'The reference is to the ']


def test_a_return_backlink_is_dropped_from_its_note(tmp_path):
    # Lafargue, Public Services: every note ends "[<a href="#p000-f1">RETURN</a>]" — a link to the
    # marker's old id, dead once the marker is converted.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>Since the Opéra-Comique disaster,<sup class="enote"><a href="p000.xhtml#p000-fn1" id="p000-f1">[1]</a></sup> '
        'the City Council did nothing at all about the lighting.</p><h2>Notes</h2>'
        '<p class="information"><a id="p000-fn1">1.</a> On 25 May 1887 the Opera House burnt down. [<a href="p000.xhtml#p000-f1">RETURN</a>]</p>')])
    assert [t for _m, t in linked(nodes, footnotes)] == ['On 25 May 1887 the Opera House burnt down.']
    assert 'RETURN' not in ' '.join(nodes) and not dead_links(nodes)
    r = json.loads((tmp_path / 'source_fidelity.json').read_text())
    assert not r['lost_text'], r['lost_text']


def test_a_reference_list_in_the_notes_class_is_not_notes_and_its_citations_keep_their_years(tmp_path):
    # Luxemburg, Marxist Theory and the Proletariat: `<h2>References</h2><p class="endnote"><a
    # id="Engels1886">Engels, Friedrich. 1886. …</a></p>`, cited "Engels (<a href="#Engels1886">1886</a>)".
    # Taken as notes, the uncited entry was an orphan and the citation's year was deleted: "Engels ()".
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p>In his Feuerbach, Engels (<a href="p000.xhtml#p000-Engels1886">1886</a>) formulated the essence of philosophy.</p>'
        '<h2>References</h2>'
        '<p class="endnote"><a id="p000-Engels1887">Engels, Friedrich. 1887/88. Anti-Dühring. London: Lawrence &amp; Wishart.</a></p>'
        '<p class="endnote"><a id="p000-Engels1886">Engels, Friedrich. 1886. Ludwig Feuerbach and the End of Classical German Philosophy.</a></p>')])
    assert re.search(r'Engels \(<a class="in-text-citation" href="#engels1886">1886</a>\) formulated', ' '.join(nodes))
    assert not footnotes and not audit.get('unmatched_defs')


def test_a_link_to_another_page_lands_on_it_and_its_spot_survives(tmp_path):
    # Trotsky, The History of the Russian Revolution: chapter 16's `<a href="p001.xhtml" id="app2">[See
    # Appendix II…]</a>`, and the appendix heading's "(to the chapter <a href="p000.xhtml#app2">Re-arming
    # the Party</a>)". A page link was unwrapped as dead, and its id with it — both ends went dead.
    nodes, _, _ = convert(tmp_path, [
        ('Re-arming the Party', '<h1>Chapter 16: Re-arming the Party</h1><p>The April theses of Lenin were condemned as '
                                'Trotskyist. <a href="p001.xhtml" id="p000-app2">[See Appendix II for more]</a></p>'),
        ('Appendix II', '<h1>Appendix II (to the chapter <a href="p000.xhtml#p000-app2">Re-arming the Party</a>)</h1>'
                        '<p>In a New York daily paper, Novy Mir, the author of this book attempted an analysis.</p>')])
    flat = ' '.join(nodes)
    assert not dead_links(nodes)
    assert re.search(r'<a href="#[^"]+"[^>]*>\[See Appendix II', flat)
    assert re.search(r'<a href="#[^"]*app2"><?[^>]*>?Re-arming', flat) or 'href="#p000_p000-app2"' in flat


def test_a_note_ends_at_the_next_notes_anchor_even_when_that_note_is_cited_from_below(tmp_path):
    # Left-Wing Communism: `<a id="p005-18"></a><p>[18] Horner, Karl—Anton Pannekoek.</p><a id="p005-19">
    # </a><p>[19] Kommunistische Arbeiterzeitung…</p>`, note 19 cited only from inside Lenin's own note
    # *2 further down. Its anchor was dropped as a backlink target, and note 18 swallowed note 19.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>Such are Laufenberg, Horner<sup class="endnote"><a href="p000.xhtml#p000-18">[18]</a></sup> and Karl '
        'Erler,<sup class="endnote"><a href="p000.xhtml#p000-id2" id="p000-b2">[*2]</a></sup> in Germany.</p>'
        '<a id="p000-18"></a><p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-18.1">[18]</a></sup> Horner, Karl—Anton Pannekoek.</p>'
        '<a id="p000-19"></a><p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-f19">[19]</a></sup> Kommunistische Arbeiterzeitung—organ of the anarcho-syndicalists.</p>'
        '<a id="p000-id2"></a><p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-b2">[*2]</a></sup> Karl Erler, '
        '“The Dissolution of the Party”, Kommunistische Arbeiterzeitung,<sup class="endnote"><a href="p000.xhtml#p000-19" id="p000-f19">[19]</a></sup> Hamburg.</p>')])
    eighteen = next(f for f in footnotes if 'Pannekoek' in f['content'])
    assert 'Arbeiterzeitung' not in eighteen['content']


def test_a_word_cross_reference_to_a_note_opens_it_and_keeps_its_word(tmp_path):
    # Draper, Israel's Arab Minority: "Kirk (see <a href="#nb">fn.</a> on p. 90)" and "(See <a
    # href="#nb">footnote</a> on p. 90)" — dead links in the note popups.
    nodes, footnotes, _ = convert(tmp_path, [('Page',
        '<p>Wait till they could return to a conquered land. <sup class="enote"><a href="p000.xhtml#p000-nb" id="p000-fb">[b]</a></sup> '
        'Others were expelled.<sup class="enote"><a href="p000.xhtml#p000-ng" id="p000-fg">[g]</a></sup></p>'
        '<p class="note"><a href="p000.xhtml#p000-fb" id="p000-nb">b.</a> For quotes purporting to show this, see the pamphlet.</p>'
        '<p class="note"><a href="p000.xhtml#p000-fg" id="p000-ng">g.</a> Kirk (see <a href="p000.xhtml#p000-nb">fn.</a> on p. 90) adds that expulsions took place.</p>')])
    g = next(f for f in footnotes if 'Kirk' in f['content'])
    m = re.search(r'see fn\.\s*<sup class="footnote-ref" fn-count-id="[^"]+" id="([^"]+)"', g['content'])
    assert m, g['content']
    assert 'For quotes purporting' in next(f['content'] for f in footnotes if f['footnoteId'] == m.group(1))
    assert not dead_links(nodes + [f['content'] for f in footnotes])
    r = json.loads((tmp_path / 'source_fidelity.json').read_text())
    assert not r['lost_text'] and not r['wrong_note'], r


def test_a_link_to_a_page_that_opens_with_a_break_lands_on_its_first_words(tmp_path):
    # The Communist Manifesto's pages open with `<br/>`: given the landing id, it vanished with the
    # break when the book was cut into nodes, and every link to the page went dead.
    nodes, _, _ = convert(tmp_path, [
        ('Prefaces', '<h1>Prefaces</h1><p>The Manifesto was published as the platform of the Communist '
                     'League. <a href="p001.xhtml">Read the Manifesto</a></p>'),
        ('Manifesto', '<br/><h1>Manifesto of the Communist Party</h1><p>A spectre is haunting Europe — the spectre of communism.</p>')])
    assert not dead_links(nodes)
    assert re.search(r'<a href="#[^"]+"[^>]*>Read the Manifesto</a>', ' '.join(nodes))


def test_a_marxists_org_quotation_paragraph_is_a_blockquote(tmp_path):
    # Draper, Marx and Engels on Women's Liberation: "Morgan concluded that the family" then
    # `<p class="quoteb">is the creature of the social system…</p>`. The site indents quotations from
    # its own stylesheet, which the stitched page lacks, so the quotation read as a sentence cut in two.
    nodes, _, _ = convert(tmp_path, [('Page',
        '<p>In this book the chapter on The Family closes with the words of Morgan. Morgan concluded that the family</p>'
        '<p class="quoteb">is the creature of the social system, and will reflect its culture.</p>'
        '<p class="quote">A second paragraph of the same quotation, quoted at length here.</p>'
        '<p>So the family and sexual relations will change.</p>')])
    quotes = [n for n in nodes if n.startswith('<blockquote')]
    assert len(quotes) == 2 and 'creature of the social system' in quotes[0]
    assert not any(n.startswith('<p') and 'creature of the social' in n for n in nodes)


def test_a_note_citing_another_note_reads_clean_against_its_source(tmp_path):
    """Trotsky's War and the International: note 2 reads "4th August 1914: See <a>note 1</a>." The
    converter keeps the word beside the marker it makes ("See note¹"); the witness dropped the link
    whole ("See ."), so every such note read as lost text AND as a marker opening the wrong note
    (2026-12-09 reconvert: lost text 7 → 18, wrong note 0 → 1, all of them this shape)."""
    r = _fidelity(tmp_path, [('Page',
        '<p>The French Revolutionary Wars established the nation-state in Europe.<a href="#n1" id="r1">[1]</a> '
        'Until August 1914 the Habsburgs claimed a liberating mission in the Balkans.<a href="#n2" id="r2">[2]</a></p>'
        '<p id="n1"><a href="#r1">1.</a> Revolutions and wars: the French Revolutionary Wars of 1789 to 1815.</p>'
        '<p id="n2"><a href="#r2">2.</a> 4th August 1914: See <a href="#n1">note 1</a>. On June 28, 1914 a Bosnian '
        'student assassinated the Archduke at Sarajevo.</p>')])
    assert r['checked']['notes'] == 2
    assert not r['lost_text'], r['lost_text']
    assert not r['wrong_note'], r['wrong_note']


def test_a_contents_table_is_not_a_table_of_notes(tmp_path):
    """Lenin's contents pages are a table: a linked chapter title, then its page number (or the cover
    image, rowspan). Once links between pages became in-book page-top anchors, each row passed the
    note-table test — "327" and the cover became orphan notes (2026-12-09: 45 orphans, one lost image)."""
    nodes, footnotes, _audit = convert(tmp_path, [
        ('Contents', '<table class="t2h-toc">'
                     '<tr><td><span class="toc"><a href="p001.xhtml" id="p000-01">Famine Is Approaching</a></span></td>'
                     '<td>327</td></tr>'
                     '<tr><td><span class="toc"><a href="p002.xhtml" id="p000-02">Complete Government Inactivity</a></span></td>'
                     '<td>329</td></tr></table>'),
        ('Famine Is Approaching', '<p>Russia is threatened with an inevitable catastrophe. The railways are incredibly disrupted.</p>'),
        ('Complete Government Inactivity', '<p>Everybody says this. Everybody admits it. Everybody has decided it is so.</p>'),
    ])
    assert footnotes == [], footnotes
    contents = next(n for n in nodes if 'Famine Is Approaching' in n and '<table' in n)
    assert '327' in contents and '329' in contents


def test_a_real_table_of_notes_still_links(tmp_path):
    """The control: a note table (number cell with a backlink, then the note) is still read as notes."""
    nodes, footnotes, _audit = convert(tmp_path, [('Page',
        '<p>Joyce wrote of the city in exhaustive detail.<a href="#fn1" id="r1">1</a></p>'
        '<table class="note"><tr><td><a href="#r1" id="fn1">1</a></td>'
        '<td><p>James Joyce, Ulysses, Shakespeare and Company, Paris, 1922.</p></td></tr></table>')])
    assert [t[:11] for _m, t in linked(nodes, footnotes)] == ['James Joyce']


def test_a_note_set_inside_a_heading_becomes_a_paragraph_under_it(tmp_path):
    """Trotsky's Military Writings: `<h5>Theses adopted … in March 1919<br/><span class="inote">[Included
    in Volume I … – L.T.]</span></h5>` made a 250-character heading (confirmed on the workbench, 2026-12-09)."""
    nodes, _footnotes, _audit = convert(tmp_path, [('Our Policy',
        '<h2>OUR POLICY IN CREATING THE ARMY</h2>'
        '<h5>Theses adopted by the Eighth Congress of the Russian Communist Party in March 1919<br/>'
        '<span class="inote">[Included in Volume I, which covers 1918, because they generalize the experience of '
        'that year. – <em>L.T.</em>]</span><br/></h5>'
        '<p>The old Social-Democratic program called for the establishment of a militia of the whole people.</p>'
        # a heading that is NOTHING but a note keeps it: lifting it would leave an empty heading
        '<h4><span class="inote">[Section omitted by the editors]</span></h4>'
        '<p>The Red Army was built on the ruins of the old army, which had collapsed entirely by then.</p>')])
    heading = next(n for n in nodes if 'Theses adopted' in n)
    assert heading.startswith('<h') and 'Included in Volume I' not in heading
    note = nodes[nodes.index(heading) + 1]
    assert note.startswith('<p') and 'Included in Volume I' in text(note)
    assert any(n.startswith('<h') and 'Section omitted' in n for n in nodes)


def test_a_section_break_set_as_a_heading_is_a_divider_printed_once(tmp_path):
    """`<h4>* * *</h4>` is a divider, not a heading with no words (Kautsky's Prospects of the Russian
    Revolution, whose source even nests `<h3>Notes</h3>` inside it). Inside a linked anchor
    (`<h3><a id="art">* * *</a></h3>`, Dialectics of Nature) it must print ONCE and keep its id."""
    nodes, _footnotes, _audit = convert(tmp_path, [('Page',
        '<p>The peasant is the unknown variable in the equation of the Russian Revolution, and we cannot yet solve it.</p>'
        '<h3><a id="art">* * *</a></h3>'
        '<p>Come what may, we hope that the essential rights and freedoms of democracy will be preserved for all.</p>')])
    dividers = [n for n in nodes if '* * *' in n]
    assert len(dividers) == 1 and dividers[0].startswith('<p'), dividers
    assert text(dividers[0]).count('*') == 3
    assert 'art' in dividers[0]                       # the id something may link to survives
    assert not any(n.startswith('<h') and not text(n).strip('* ') for n in nodes)


def test_a_heading_linked_to_a_note_gets_its_marker_and_letter_notes_keep_their_letters(tmp_path):
    """Engels/Marx 1842, Proceedings of the Sixth Rhine Province Assembly: the article's title IS the link
    to note 1 (`<h2><a href="#n1">Debates on the Law on Thefts of Wood</a></h2>`), so note 1 was the one
    note in the book with no popup. The title keeps its words and gains the `[1]` marker; the editor's
    lettered notes keep their letters and the MECW notes keep their printed numbers."""
    nodes, footnotes, audit = convert(tmp_path, [('Article',
        '<h1>Proceedings of the Sixth Rhine Province Assembly.</h1>'
        '<h2><a href="p000.xhtml#p000-n1">Debates on the Law on Thefts of Wood</a></h2>'
        '<p>So far we have described two big political dramatic actions of the Assembly, '
        '<a href="p000.xhtml#p000-n2">[2]</a> its confusions over freedom of the press. '
        'There are two kinds of corruption. <a href="p000.xhtml#p000-na">[a]</a></p>'
        '<p>The Assembly then debated the law on the theft of wood at very great length indeed.</p>'
        '<h3>NOTES</h3>'
        '<p class="fst"><a id="p000-n1"></a><span class="term">1</span> One of the series of articles by Marx '
        'on the proceedings of the Rhine Province Assembly.</p>'
        '<p>Excerpts from the speeches by the deputies to the Assembly are cited from the Sitzungs-Protokolle.</p>'
        '<p class="fst"><a id="p000-n2"></a><span class="term">2</span> The second article, banned by the censors.</p>'
        '<p class="fst"><a id="p000-na"></a><span class="term">a</span> Montesquieu, De l\'esprit des lois.</p>')])
    got = linked(nodes, footnotes)
    assert [(m, t[:20]) for m, t in got] == [('[1]', 'One of the series of'), ('[2]', 'The second article, '),
                                             ('[a]', 'Montesquieu, De l\'es')], got
    title = next(n for n in nodes if 'Debates on the Law' in n)
    assert title.startswith('<h2') and text(title).startswith('Debates on the Law on Thefts of Wood')
    assert not audit.get('unmatched_defs')
    assert not dead_links(nodes)
    assert any('NOTES' in n for n in nodes)                     # the printed notes section stays
    # note 1 runs to a second paragraph: the popup carries both, and the printed section prints it once
    assert 'Excerpts from the speeches' in got[0][1]
    assert sum('Excerpts from the speeches' in n for n in nodes) == 1


def test_a_page_that_follows_its_last_note_is_not_taken_into_it(tmp_path):
    """Only paragraphs that end at the NEXT note are a note's continuation. Text after the last note of a
    page, or after a heading, stays where it is."""
    nodes, footnotes, _audit = convert(tmp_path, [
        ('One', '<p>The peasants gathered wood as they always had. <a href="p000.xhtml#p000-n1">[1]</a></p>'
                '<h3>Notes</h3>'
                '<p><a id="p000-n1"></a><span class="term">1</span> Customary rights to fallen wood.</p>'),
        ('Two', '<p>A paragraph opening the next page must never become part of the last note.</p>'
                '<p>Nor may the one after it, however short the page is.</p>')])
    got = linked(nodes, footnotes)
    assert len(got) == 1 and got[0][1] == 'Customary rights to fallen wood.', got


def test_a_note_that_cites_another_note_by_word_is_not_a_wrong_link(tmp_path):
    # Trotsky, The War and the International, note 14: "4th August 1914: See <a>note 9</a>. On June 28…".
    # The book keeps "See note" + the marker; the check read the note as "See ." and listed its
    # correct link as opening a different note.
    r = _fidelity(tmp_path, [('Page',
        '<p>Russia was preparing for war long before the assassination at Sarajevo.<a href="p000.xhtml#p000-b9" id="p000-a9">[9]</a> '
        'It was certainly not out of consideration for the liberating mission of the Habsburgs. Until August 1914<a href="p000.xhtml#p000-b14" id="p000-a14">[14]</a> the parties held.</p>'
        '<p class="note"><a href="p000.xhtml#p000-a9" id="p000-b9">[9]</a> <strong>Sarajevo:</strong> The capital of Bosnia, annexed by Austria in 1908.</p>'
        '<p class="note"><a href="p000.xhtml#p000-a14" id="p000-b14">[14]</a> <strong>4th August 1914:</strong> See <a href="p000.xhtml#p000-b9">note 9</a>. '
        'On June 28, 1914 a Bosnian student Gavrilo Princip assassinated Austrian Archduke Franz Ferdinand.</p>')])
    assert not r['wrong_note'], r['wrong_note']


def test_a_marker_whose_note_the_page_never_transcribed_is_printed_unlinked(tmp_path):
    # Lukács, Democratisation Today and Tomorrow: the last page ends in bare anchors for notes 33-47,
    # none of them transcribed. [34] was a live link that opened nothing.
    nodes, _f, _a = convert(tmp_path, [('Page',
        '<p>So far, we have attempted to clarify in outline just one group of consequences.<a href="p000.xhtml#p000-n34">[34]</a> '
        'It is only after this economic upheaval that the process can begin.</p>'
        '<p>The degree to which that future is reached rests on the communist movement.</p>\n'
        '<a id="p000-n34">\u00a0</a>')])
    body = next(n for n in nodes if 'one group of consequences' in n)
    assert '[34]' in text(body)
    assert '<a ' not in body or 'n34' not in body
    assert all(text(n) for n in nodes), nodes      # the orphaned anchors are not empty nodes


def test_a_notes_heading_left_only_with_moved_note_placeholders_goes(tmp_path):
    # Lenin, One Step Forward, Two Steps Back: the page sets its notes beside their paragraphs and its
    # Notes section holds only "this footnote has been moved into the body" placeholders.
    nodes, footnotes, _a = convert(tmp_path, [('Page',
        '<p>In each of these stages the circumstances of the struggle are materially different, and the struggle gives place '
        'to an all-pervading squabble<sup class="enote"><a href="p000.xhtml#p000-fw1" id="p000-bk1">[1]</a></sup>\n'
        '<span class="footnote-as-sidebar">\n<sup class="endnote"><a href="p000.xhtml#p000-bk1" id="p000-fw1">[1]</a></sup> '
        'The difficult problem of drawing a line between squabbling and differences of principle now solves itself.\n</span>\n'
        ' in which nothing is decided.</p>\n'
        '<p>One step forward, two steps back. It happens in the lives of individuals.</p>\n'
        '<hr class="section"/>\n<h3>Notes</h3>\n'
        '<p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-bk1">[1]</a></sup><em>Note: This footnote has been moved into the body of the document.</em> </p>\n'
        '<p class="margin-bottom"> </p>'),
        ('Next', '<h1>Appendix</h1><p>The appendix opens with a paragraph of its own words.</p>')])
    assert not any(text(n) == 'Notes' for n in nodes), [text(n)[:40] for n in nodes]
    assert not any('moved into the body' in text(n) for n in nodes)


def test_a_notes_heading_whose_notes_are_real_stays(tmp_path):
    nodes, _f, _a = convert(tmp_path, [('Page',
        '<p>The congress met in the summer of that year.<sup class="endnote"><a href="p000.xhtml#p000-n1" id="p000-f1">[1]</a></sup> It argued.</p>\n'
        '<h3>Notes</h3>\n'
        '<p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-f1" id="p000-n1">[1]</a></sup> See Minutes of the Second Congress, p. 20.</p>')])
    assert any(text(n) == 'Notes' for n in nodes)


def test_untagged_page_titles_take_their_contents_level(tmp_path):
    # Engels, The Condition of the Working Class in England: each page titles itself at its own level
    # (h1 here, h3 there) with no id, so the toc.ncx leveller matched too few headings to act and the
    # contents mixed levels for sibling chapters.
    pages = [('Preface to the American Edition', '<h1>Preface to the American Edition</h1><p>' + 'The words of the preface. ' * 8 + '</p><h3>The Labor Movement in America</h3><p>' + 'Its words. ' * 10 + '</p>'),
             ('Preface to the English Edition', '<h1>Preface to the English Edition</h1><p>' + 'The words of the preface. ' * 8 + '</p>'),
             ('Preface to the Second German Edition', '<h3>Preface to the Second German Edition</h3><p>' + 'The words of the preface. ' * 8 + '</p>'),
             ('Introduction', '<h1>Introduction</h1><p>' + 'The words of the introduction. ' * 8 + '</p>')]
    nodes, _f, _a = convert(tmp_path, pages)
    level = {text(n): n[1:3] for n in nodes if re.match(r'<h[1-6]', n)}
    titles = ['Preface to the American Edition', 'Preface to the English Edition', 'Preface to the Second German Edition', 'Introduction']
    assert len({level[t] for t in titles}) == 1, level
    assert level['The Labor Movement in America'] > level['Introduction'], level


def test_a_contents_link_lands_on_a_page_that_opens_with_a_paragraph(tmp_path):
    # Letters of Marx and Engels: 1840: four letters open with their "Source: MECW…" paragraph, not a
    # heading, and the page's landing id was dropped with that paragraph's own id.
    nodes, _f, _a = convert(tmp_path, [
        ('Letters', '<h1>Letters of Marx and Engels: 1840</h1><p><a class="mecw" href="p001.xhtml">Engels To Marie Engels. August 4</a></p>'),
        ('To Marie Engels', '<p class="information"><span class="info">Source</span>: MECW Volume 2, p. 501</p><p>Dear Marie, now I must tell you at once that the letter came.</p>')])
    link = next(n for n in nodes if 'August 4' in n)
    target = re.search(r'href="#([^"]+)"', link).group(1)
    assert any(f'id="{target}"' in n for n in nodes if n is not link), target


def test_an_archive_and_index_footer_is_not_the_book(tmp_path):
    # Roy, The Awakening of the East: the page closes on links to the author's archive, a subject
    # page and a periodical's index — "MN Roy Archive | Marxism and Anti-Imperialism in India  The Call Index".
    nodes, _f, _a = convert(tmp_path, [('Page',
        '<p>So, the awakening of the East is perhaps the fifth act of the World Revolution.</p>\n<p> </p>\n'
        '<h4><a href="https://www.marxists.org/archive/roy/index.htm">MN Roy Archive</a>  |  '
        '<a href="https://www.marxists.org/subject/india/index.htm">Marxism and Anti-Imperialism in India </a> <br/> '
        '<a href="https://www.marxists.org/history/international/social-democracy/call/index.htm">The Call Index</a></h4>')])
    assert not any('Roy Archive' in text(n) or 'Call Index' in text(n) for n in nodes), [text(n) for n in nodes]


def test_a_marker_whose_href_names_the_wrong_note_opens_the_note_its_label_and_backlink_name(tmp_path):
    # Draper, The Hidden History of the Equal Rights Amendment: marker [5] links #n4 (a typo), while
    # note 5 prints "5." and links back to the marker. Followed as written, [5] opened note 4.
    nodes, footnotes, _a = convert(tmp_path, [('Page',
        '<p>The Bureau surveyed the street car conductors of that year.<sup class="enote"><a href="p000.xhtml#p000-n4" id="p000-f4">[4]</a></sup> '
        'Adjustments have been made, as in the elimination of night work for women.<sup class="enote"><a href="p000.xhtml#p000-n4" id="p000-f5">[5]</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        '<p class="note"><a href="p000.xhtml#p000-f4" id="p000-n4">4.</a> Women’s Bureau Bulletin, No. 11, Women Street Car Conductors and Ticket Agents, Washington, D.C., 1921.</p>\n'
        '<p class="note"><a href="p000.xhtml#p000-f5" id="p000-n5">5.</a> This passage is from Bulletin, No. 11, the first listed in the preceding note.</p>')])
    pairs = linked(nodes, footnotes)
    assert any('first listed in the preceding note' in t for _m, t in pairs), pairs
    assert sum('Women Street Car Conductors' in t for _m, t in pairs) == 1, pairs


def test_the_breadcrumb_over_a_page_is_not_the_book(tmp_path):
    # Draper, The Hidden History of the ERA: "MIA > Archive > Draper > E.R.A" over every page.
    nodes, _f, _a = convert(tmp_path, [('Page',
        '<p class="toplink"><a href="https://www.marxists.org/index.htm">MIA</a>  &gt;  '
        '<a href="https://www.marxists.org/archive/index.htm">Archive</a>  &gt;  '
        '<a href="https://www.marxists.org/archive/draper/index.htm">Draper</a></p>'
        '<h1>1. The Two Kinds of Feminism</h1><p>The E.R.A. was first proposed in 1923 by the National Woman’s Party.</p>')])
    assert not any('Archive' in text(n) and 'Draper' in text(n) for n in nodes), [text(n) for n in nodes]


def test_a_contents_entry_carrying_a_note_keeps_the_contents_list_out_of_the_outline(tmp_path):
    # Marx's Mathematical Manuscripts: the unlinked contents list stopped at its first entry carrying a
    # note marker and left the rest as empty headings; the entry's note is cited from nowhere else.
    r = _fidelity(tmp_path, [('Contents',
        '<h1>Marx’s Mathematical Manuscripts</h1>'
        '<h2>Table of Contents</h2>\n<h3>The Manuscripts</h3>\n<h4>Two Manuscripts on Differential Calculus</h4>\n'
        '<h4>On the history of Differential Calculus<sup class="enote"><a href="p000.xhtml#p000-n1" id="p000-f1">1</a></sup></h4>\n'
        '<h4>Taylor’s Theorem, MacLaurin’s Theorem and Lagrange’s Theory of Derived Functions</h4>\n'
        '<h4>Hegel on Calculus</h4>\n'
        '<p class="note"><a href="p000.xhtml#p000-f1" id="p000-n1">1.</a> With his manuscript On the Differential, Marx fulfilled a promise to write.</p>'),
        ('Publisher', '<h1>Publisher’s Note</h1><p>The major part of this volume has been translated from the Russian edition of 1968.</p>')])
    nodes = [json.loads(l)['content'] for l in (tmp_path / 'nodes.jsonl').read_text().splitlines() if l.strip()]
    heads = [text(n) for n in nodes if re.match(r'<h[1-6]', n)]
    assert 'Hegel on Calculus' not in heads and 'Table of Contents' not in heads, heads
    assert any('On the history of Differential Calculus' in text(n) for n in nodes)   # kept, as a paragraph
    assert not r['lost_text'], r['lost_text']


def test_a_link_to_a_page_that_opens_with_a_breadcrumb_still_lands(tmp_path):
    # Draper, The Hidden History of the ERA: "as discussed in the <a href="p001.xhtml">Preface</a>" landed
    # on the Preface page's breadcrumb, which is removed as a nav line — and the link went with it.
    crumb = ('<p class="toplink"><a href="https://www.marxists.org/index.htm">MIA</a> &gt; '
             '<a href="https://www.marxists.org/archive/index.htm">Archive</a> &gt; '
             '<a href="https://www.marxists.org/archive/draper/index.htm">Draper</a></p>')
    nodes, _f, _a = convert(tmp_path, [
        ('One', crumb + '<h1>1. The Two Kinds of Feminism</h1><p>Professor Hewlett, as discussed in the <a href="p001.xhtml">Preface</a>, uses the term otherwise.</p>'),
        ('Preface', crumb + '<h1>Preface: A Personal View</h1><p>This book began as a talk given in Berkeley in the late 1970s.</p>')])
    link = next(n for n in nodes if 'as discussed in the' in n)
    m = re.search(r'href="#([^"]+)"[^>]*>Preface', link)
    assert m, link
    assert any(f'id="{m.group(1)}"' in n for n in nodes if n is not link)


_JAMES_CRUMB = ('<p class="toplink"><a href="https://www.marxists.org/index.htm" id="{p}-top">MIA</a>  &gt;  '
                '<a href="https://www.marxists.org/archive/index.htm">Archive</a>  &gt;  '
                '<a href="https://www.marxists.org/archive/james-clr/index.htm">C.L.R. James</a></p>\n<br/>\n')


def _james_page(p, section, title, words):
    return (_JAMES_CRUMB.format(p=p) + '<h4>C.L.R. James</h4>\n<h3>The Gathering Forces</h3>\n<h4>* * *</h4>\n'
            f'<h2>{section}</h2>\n<h1>{title}</h1>\n<p class="fst">{words}</p>\n'
            f'<p class="next"><a href="#{p}-top">Top of the page</a></p>')


def test_a_top_of_page_link_still_lands_once_the_breadcrumb_it_pointed_at_is_gone(tmp_path):
    # C.L.R. James, The Gathering Forces: "Top of the page" links the breadcrumb's `id="p001-top"`, and a
    # `<br/>` follows the breadcrumb. Removed as a nav line, its id moved onto the <br/> — which never
    # becomes a node — and 17 links per book landed nowhere (prod lint 2026-12-11, 8 → 17).
    nodes, _f, _a = convert(tmp_path, [
        ('One', _james_page('p000', 'II. Contemporary International Class Struggles', 'The United States of America',
                            'Not Congress but the Supreme Court has mirrored some vital changes in American life.')),
        ('Two', _james_page('p001', 'II. Contemporary International Class Struggles', 'Negro Americans Take the Lead',
                            'The Supreme Court is a conservative institution. Let there be no mistake about that.'))])
    ids = {i for n in nodes for i in re.findall(r'\bid="([^"]+)"', n)}
    hrefs = [h for n in nodes for h in re.findall(r'href="#([^"]+)"', n)]
    assert hrefs and all(h in ids for h in hrefs), (hrefs, sorted(ids))


def test_running_heads_over_every_page_and_over_one_part_are_printed_once(tmp_path):
    # The Gathering Forces again: each chapter page reprints the author, the work's title, a "* * *" and
    # its section's label above its own title. Removing the breadcrumb that opened each page took the
    # page boundary with it, so all pages read as one and none of it repeated; and the divider ended the
    # page's opening before the section label was reached.
    s2, s3 = 'II. Contemporary International Class Struggles', 'III. What Is Socialism?'
    pages = [(t, _james_page(f'p{i:03d}', s, t, f'The chapter called {t} opens with a sentence of its own, number {i}.'))
             for i, (s, t) in enumerate([(s2, 'The United States of America'), (s2, 'Negro Americans Take the Lead'),
                                         (s2, 'The Weight of Asia'), (s3, 'Cuba'), (s3, 'The Hungarian Revolution'),
                                         (s3, 'What Is Marxism?')])]
    nodes, _f, _a = convert(tmp_path, pages)
    heads = [text(n) for n in nodes if re.match(r'<h[1-6]', n)]
    assert heads.count('C.L.R. James') <= 1 and heads.count('The Gathering Forces') <= 1, heads
    assert heads.count(s2) == 1 and heads.count(s3) == 1, heads
    for t in ('The United States of America', 'Cuba', 'What Is Marxism?'):
        assert t in heads, heads


def test_an_indentb_quotation_is_a_blockquote_and_an_indentb_contents_line_is_not(tmp_path):
    # Marx, 1844 Manuscripts ("Human Requirements and Division of Labour"): Smith and Say quoted in
    # p.indentb — 110 of the book's 115 are quotations; the rest are contents lines made of links.
    nodes, _f, _a = convert(tmp_path, [('Page',
        '<p class="indentb"><a href="p000.xhtml#w">Wages of Labour</a> <a href="p000.xhtml#p">Profit of Capital</a></p>\n'
        '<p class="fst">Let us now consider what the political economists say of exchange.</p>\n'
        '<p class="indentb">“If every family produced all that it consumed, society could keep going although no exchange of any sort took place.”</p>\n'
        '<p>Thus J. B. Say.</p>')])
    quote = next(n for n in nodes if 'If every family produced' in n)
    assert quote.startswith('<blockquote'), quote
    contents = next(n for n in nodes if 'Wages of Labour' in n)
    assert not contents.startswith('<blockquote'), contents


def test_fidelity_follows_a_mistyped_marker_href_to_the_note_its_label_and_backlink_name(tmp_path):
    # James, World Revolution (introduction): marker [3] links #n31 by mistake; note "3." links back to it.
    # The converter opens note 3 — right — and the witness, following the href literally, called it wrong.
    r = _fidelity(tmp_path, [('Page',
        '<p>He relied on the rich collection brought back by Harry Wicks from the Lenin School in Moscow, whose expertise he thanks in his preface. '
        '<sup class="enote"><a href="p000.xhtml#p000-n31" id="p000-a3">[3]</a></sup> '
        'His description of Nin, Maurin and Andrade as prominent leaders would appear over optimistic. '
        '<sup class="enote"><a href="p000.xhtml#p000-n31" id="p000-a31">[31]</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        '<p class="information"><a href="p000.xhtml#p000-a3" id="p000-n3">3.</a> Below, p. xii; cf. Harry Wicks, 1905–1989: A Memorial, London 1989.</p>\n'
        '<p class="information"><a href="p000.xhtml#p000-a31" id="p000-n31">31.</a> Cf. The Spanish Civil War: The View from the Left, Socialist Platform, 1992.</p>')])
    assert not r['wrong_note'], r['wrong_note']


def test_a_marker_linked_to_itself_opens_the_note_that_links_back_to_it(tmp_path):
    # Luxemburg, Martinique: `<a href="#p000-f1" id="p000-f1">[1]</a>` — the marker links to itself, and
    # note "1." links back to it. The note was an orphan and the marker opened nothing.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p>In the sea off the east coast of Africa lies a volcanic island – Madagascar: 15 years ago '
        '<a href="p000.xhtml#p000-f1" id="p000-f1">[1]</a> there we saw the disconsolate Republic who weeps for her lost children.</p>\n'
        '<hr/>\n<p class="endnote"><a href="p000.xhtml#p000-f1" id="p000-n1">1.</a> In the printed source: “50 years ago”. '
        'However, the German text reads: “vor fünfzehn Jahren”.</p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 1 and 'vor fünfzehn Jahren' in pairs[0][1], pairs
    assert not audit.get('unmatched_defs'), audit


def test_a_marker_with_a_stray_angle_bracket_still_opens_its_note(tmp_path):
    # Trotsky, Problems of the Chinese Revolution: `<a href="#p009-n1" id="p009-f1">&lt;[1]</a>` — the
    # stray "<" left the marker unrecognised and "Stenographic report, p.205." an orphan.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="quoteb">“... the Communist Party of China and the Young Communist League immediately adopted a unanimous resolution against Trotskyism.” '
        '<span class="note"><a href="p000.xhtml#p000-n1" id="p000-f1">&lt;[1]</a></span></p>\n'
        '<p>The rest of the article goes on in its own words for a while longer.</p>\n'
        '<p class="endnote"><a href="p000.xhtml#p000-f1" id="p000-n1">1.</a> Stenographic report, p.205.</p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 1 and 'Stenographic report' in pairs[0][1], pairs
    assert not audit.get('unmatched_defs'), audit
    assert '&lt;' not in ''.join(nodes), nodes


def test_a_note_standing_between_blocks_keeps_its_words_and_its_marker(tmp_path):
    # Letters of Marx and Engels, 1846: the page's first note lost its `<p>` — `</h3> <a id="p013-n1"></a>
    # <strong>[1]</strong> Polish name: Wroclaw. <p class="fst">…`. The loader copied only the body's TAGS,
    # so the note's words were dropped, and with no block to read it as a note, marker [1] opened nothing.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">Your news about Belgium, London and Breslau <a href="p000.xhtml#p000-n1">[1]</a> was of '
        'great interest to me. <a href="p000.xhtml#p000-n2">[2]</a> I told Ewerbeck and Bernays.</p>\n'
        '<h3> NOTES<br/> <em>From MECW</em></h3> <a id="p000-n1"></a><strong>[1]</strong> Polish name: Wroclaw.  \n'
        '<p class="fst"><a id="p000-n2"></a><strong>[2]</strong> The letter of Marx to Engels of 15 June.</p>')])
    pairs = linked(nodes, footnotes)
    assert [n for _, n in pairs] == ['Polish name: Wroclaw.', 'The letter of Marx to Engels of 15 June.'], pairs
    assert not audit.get('unmatched_defs'), audit
    assert not dead_links(nodes), dead_links(nodes)


def test_text_standing_straight_under_the_body_is_not_dropped(tmp_path):
    # The same loader bug without a note: words between two blocks were lost from every EPUB.
    nodes, _, _ = convert(tmp_path, [('Page',
        '<p>The first paragraph of the page, in its own block.</p>\n'
        'A sentence the page set between two blocks, with no paragraph around it.\n'
        '<p>The last paragraph of the page.</p>')])
    assert 'A sentence the page set between two blocks' in text(' '.join(nodes)), nodes


def test_a_stray_bracket_before_a_notes_backlink_is_not_printed_in_the_note(tmp_path):
    # Marx, Difference Between the Democritean and Epicurean Philosophy of Nature: `<a id="p007-1"></a>
    # (<sup class="anote"><a href="#p007-1b">(1)</a></sup> Diogenes Laertius, X, 54.` — the stray "("
    # kept the back-link from being read as the note's opening, so the popup printed "((1) Diogenes…"
    # with a dead "(1)" link inside it.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p>Epicurus assumes a qualitative change of the atoms.<sup class="anote"><a href="p000.xhtml#p000-1" id="p000-1b">(1)</a></sup> '
        'And the atoms keep their size.<sup class="anote"><a href="p000.xhtml#p000-2" id="p000-2b">(2)</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        '<p class="fst"><a id="p000-1"></a> (<sup class="anote"><a href="p000.xhtml#p000-1b">(1)</a></sup> Diogenes Laertius, X, 54. For every quality changes, but the atoms do not change.</p>\n'
        '<p class="fst"><a id="p000-2"></a> <sup class="anote"><a href="p000.xhtml#p000-2b">(2)</a></sup> Lucretius, On the Nature of Things, II, 861.</p>')])
    pairs = linked(nodes, footnotes)
    assert [n for _, n in pairs] == ['Diogenes Laertius, X, 54. For every quality changes, but the atoms do not change.',
                                     'Lucretius, On the Nature of Things, II, 861.'], pairs
    assert not audit.get('unmatched_defs'), audit


def test_a_backlink_label_with_its_full_stop_inside_the_bracket_is_not_printed_in_the_note(tmp_path):
    # A Contribution to the Critique of Political Economy (1859): `<a href="#p005-1a" id="p005-1"><span
    # class="NOTE">[1.]</span></a> "Not only…"`. The label stripper knew "[1]" and "1." but not "[1.]",
    # so all 55 notes opened with the source's own number — "[30] [1.] Not only…" — in the popup and the
    # printed notes section alike.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">money appeared to be merely a symbol of prices.<sup class="enote"><a href="p000.xhtml#p000-1" '
        'id="p000-1a"><span class="NOTE">[1]</span></a></sup> Since all commodities are notional money.'
        '<sup class="enote"><a href="p000.xhtml#p000-2" id="p000-2a"><span class="NOTE">[2]</span></a></sup></p>\n'
        '<h3>FOOTNOTES</h3>\n'
        '<p class="information"> <a href="p000.xhtml#p000-1a" id="p000-1"><span class="NOTE">[1.]</span></a> '
        '"Not only are precious metals tokens of things." A. Genovesi, Lezioni di Economia Civile, 1765.</p>\n'
        '<p class="information"> <a href="p000.xhtml#p000-2a" id="p000-2"><span class="NOTE">[2.]</span></a> '
        'Gold and silver are "universal wealth". Petty, Political Arithmetick, p. 242.</p>')])
    pairs = linked(nodes, footnotes)
    assert [n for _, n in pairs] == ['"Not only are precious metals tokens of things." A. Genovesi, Lezioni di Economia Civile, 1765.',
                                     'Gold and silver are "universal wealth". Petty, Political Arithmetick, p. 242.'], pairs
    assert '[1.]' not in text(' '.join(nodes)) and '[2.]' not in text(' '.join(nodes)), nodes
    assert not audit.get('unmatched_defs'), audit


@pytest.mark.parametrize('label,tail', [
    ('{1}', ''),                                   # Lenin, Collected Works vol. 41 (lenin 1917, 25 notes)
    ('4,', ''),                                    # Trotsky, The First Five Years of the Communist International
    ('1:', ''),                                    # Walters' foreword, How the Revolution Armed, vol. 3
    ('&gt;2.', ''),                                # Engels, Dialectics of Nature
])
def test_a_notes_label_linking_back_to_its_marker_is_not_printed_whatever_it_prints(tmp_path, label, tail):
    # The marker becomes a Hyperlit footnote and loses its id, so the note's label — a link back to it —
    # was a dead link that the dead-link pass then printed as plain text: "[42] 4, Chernov was…".
    # Recognised by WHERE it points (the marker citing this note), not by what it prints.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">Tseretelli and Chernov.<sup class="enote"><a href="p000.xhtml#p000-n4" id="p000-f4">[4]</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        f'<p class="endnote"><a href="p000.xhtml#p000-f4" id="p000-n4">{label}</a> Chernov was the founder of the Social '
        'Revolutionary Party.</p>')])
    pairs = linked(nodes, footnotes)
    assert [n for _, n in pairs] == ['Chernov was the founder of the Social Revolutionary Party.'], pairs
    printed = [text(n) for n in nodes if 'role="doc-footnote"' in n]
    assert printed == ['[1] Chernov was the founder of the Social Revolutionary Party.'], printed
    assert not any('href="#p000' in n for n in nodes), nodes
    assert not audit.get('unmatched_defs'), audit


def test_a_return_to_text_link_after_an_empty_anchor_note_is_not_printed(tmp_path):
    # Engels, The Condition of the Working Class in England: `<p><a id="p012-1"></a>1. When as here…
    # <a href="#p012-[1]">Return to Text</a></p>`. The note is the text AFTER its empty anchor, so the
    # word-backlink pass, which looked inside the definition element, never saw it — and the source breaks
    # the link's words over a line, which its "return to text" pattern did not allow.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">But when society <a href="p000.xhtml#p000-1" id="p000-[1]"><sup class="enote">[1]</sup></a> places '
        'hundreds of proletarians in such a position.</p>\n'
        '<h3>Notes</h3>\n'
        '<p><a id="p000-1"></a>1. When as here I speak of society as a responsible whole. '
        '<a href="p000.xhtml#p000-[1]">Return\nto Text</a> </p>')])
    pairs = linked(nodes, footnotes)
    assert len(pairs) == 1 and 'Return' not in pairs[0][1], pairs
    assert 'Return' not in text(' '.join(nodes)), nodes


def test_an_empty_anchor_note_ends_where_the_next_note_opens_on_its_own_label(tmp_path):
    # Left-Wing Communism: note 21 is `<a id="p005-21"></a><p class="endnote">… The Congress…</p>` + more
    # paragraphs, then Lenin's own note *2, whose target is the label INSIDE its block (`<a id="p005-id2">
    # </a><p class="endnote"><sup><a href="#p005-b2" id="p005-f2">[*2]</a></sup> Karl Erler…`). Note 21
    # ran on over note *2 to the end of the page; its popup reprinted it with a second, dead [19].
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">The Ninth Congress<sup class="endnote"><a href="p000.xhtml#p000-21">[21]</a></sup> and '
        'Karl Erler.<sup class="endnote"><a href="p000.xhtml#p000-f2" id="p000-b2">[*2]</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        '<a id="p000-21"></a>\n'
        '<p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-20-21">[21]</a></sup> The Congress was held in Moscow.</p>\n'
        '<p class="endnote">On April 5 the Congress concluded its work.</p>\n'
        '<a id="p000-id2"></a>\n'
        '<p class="endnote"><sup class="endnote"><a href="p000.xhtml#p000-b2" id="p000-f2">[*2]</a></sup> Karl Erler, '
        '“The Dissolution of the Party”, Hamburg, February 7, 1920.</p>')])
    notes = {m: n for m, n in linked(nodes, footnotes)}
    congress = next(n for n in notes.values() if 'Congress was held' in n)
    assert 'Erler' not in congress, notes
    assert any(n.startswith('Karl Erler') for n in notes.values()), notes


def test_a_note_citing_another_by_footnote_number_links_to_it(tmp_path):
    # Luxemburg's foreword to The Polish Question: `Cf. <a href="#p000-foot-19">footnote 19</a>.`
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">Jez-Milkowski,<sup class="enote"><a href="p000.xhtml#p000-foot-19" id="p000-body-19">[19]</a></sup> '
        'and later the nationalists.<sup class="enote"><a href="p000.xhtml#p000-foot-27" id="p000-body-27">[27]</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        '<p class="note"><sup><a href="p000.xhtml#p000-body-19" id="p000-foot-19">[19]</a></sup> Zygmunt Milkowski, 1824-1915.</p>\n'
        '<p class="note"><sup><a href="p000.xhtml#p000-body-27" id="p000-foot-27">[27]</a></sup> Cf. '
        '<a href="p000.xhtml#p000-foot-19">footnote 19</a>.</p>')])
    cf = next(f['content'] for f in footnotes if 'Cf.' in f['content'])
    assert 'class="footnote-ref"' in cf and 'href=' not in cf, cf
    assert text(cf).startswith('Cf. footnote'), cf


def test_a_note_citing_an_endnote_the_body_also_cites_carries_a_second_marker_for_it(tmp_path):
    # The Civil War in France: the editors' note "al" ends `“Decentralization” should read “Décembrization.”
    # <sup class="enote">[<a href="p011.xhtml#p011-en122">122</a>]</sup>`, and endnote 122 is cited from the
    # body as well. A marker inside a note was linked only when its note had no other citation, so this one
    # stayed a link to an id the conversion removed — and was then printed as plain "[122]".
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">The methods of December.<sup class="enote">[<a href="p000.xhtml#p000-en122">122</a>]</sup> '
        'And the Decentralization<sup class="enote"><a href="p000.xhtml#p000-al">al</a></sup> of the state.</p>\n'
        '<h3>Notes</h3>\n'
        '<p class="information"><span class="info"><a id="p000-al">al.</a></span> “Decentralization” should read '
        '“Décembrization.” <sup class="enote">[<a href="p000.xhtml#p000-en122">122</a>]</sup></p>\n'
        '<p class="information"><span class="info"><a id="p000-en122">122.</a></span> This means a coup d’état.</p>')])
    al = next(f['content'] for f in footnotes if 'Décembrization' in f['content'])
    assert 'class="footnote-ref"' in al and 'href=' not in al, al
    first = next(m for m, n in linked(nodes, footnotes) if n.startswith('This means a coup'))
    assert re.search(r'fn-count-id="' + re.escape(first) + '"', al.split('</a>', 1)[1]), (first, al)


def test_a_backlink_wrapping_the_label_and_the_first_words_keeps_the_words(tmp_path):
    # Grundrisse (Calibre EPUB): `<a href="…#gru0003048" id="gru0003865">4. 50</a>: material of labour; 10: …`
    # — the source's link takes in the note's first number. The label goes; "50:" is the note's.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">The three parts of capital.<sup class="enote"><a href="p000.xhtml#p000-n4" id="p000-f4">[4]</a></sup></p>\n'
        '<h3>Notes</h3>\n'
        '<p class="endnote"><a href="p000.xhtml#p000-f4" id="p000-n4">4. 50</a>: material of labour; 10: instrument of labour.</p>')])
    pairs = linked(nodes, footnotes)
    assert [n for _, n in pairs] == ['50: material of labour; 10: instrument of labour.'], pairs


def test_a_plain_number_after_a_notes_empty_anchor_is_not_printed_in_the_note(tmp_path):
    # Engels, The Condition of the Working Class in England: `<p><a id="p012-9"></a>9. Dr. Cowan, Vital
    # Statistics of Glasgow. …</p>` — the number is text, not a link, after the note's own id target.
    nodes, footnotes, audit = convert(tmp_path, [('Page',
        '<p class="fst">The death-rate of Glasgow <a href="p000.xhtml#p000-9" id="p000-[9]"><sup class="enote">[9]</sup></a> rose.</p>\n'
        '<h3>Notes</h3>\n'
        '<p><a id="p000-9"></a>9. Dr. Cowan, Vital Statistics of Glasgow.</p>')])
    pairs = linked(nodes, footnotes)
    assert [n for _, n in pairs] == ['Dr. Cowan, Vital Statistics of Glasgow.'], pairs
