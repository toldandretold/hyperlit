#!/usr/bin/env python3
"""
Conversion Pipeline Regression Tests

Runs each fixture through its REAL conversion chain (selected by which input file
the fixture contains) and compares outputs to golden files + manifest expectations.

Pipelines (auto-detected per fixture by input file present):
    ocr_response.json   -> pdf   : mistral_ocr.py(cache) -> simple_md_to_html.py -> process_document.py
    epub_original/ |.epub-> epub  : epub_normalizer.py -> process_document.py(main-text.html)
    input.docx          -> docx  : strip_docx_metadata.py -> normalize_docx_headings.py -> pandoc -> process_document.py
    input.md            -> md    : simple_md_to_html.py -> process_document.py
    input.html          -> html  : [ar5iv_preprocessor.py] -> process_document.py

The PDF path replays the CACHED ocr_response.json — it never re-OCRs a PDF and makes
no API call, so iterating on process_document.py logic is instant.

Fixtures live under fixtures/<filetype>/<pathway>/<case>/ ; the folder tree is the
coverage map. `--coverage` reports which registered pathways have no test.

Determinism: subprocesses run with PYTHONHASHSEED=0 (stabilises reference dedup), and
the random "Fn<ts>_<rand>" footnote ids are normalised to stable FN0001.. tokens in
first-appearance order before any golden comparison (so goldens diff cleanly AND the
ordering itself is asserted).

Usage:
    python3 tests/conversion/run_regression.py
    python3 tests/conversion/run_regression.py --fixture anchor_heading
    python3 tests/conversion/run_regression.py --coverage
    python3 tests/conversion/run_regression.py --update-golden [--fixture X]
    python3 tests/conversion/run_regression.py --verbose | --json
    python3 tests/conversion/run_regression.py --fixture X --keep-output /tmp/conv
"""

import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import concurrent.futures

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
FIXTURES_DIR = os.path.join(SCRIPT_DIR, 'fixtures')
# Optional, git-ignored tree of real-content fixtures kept for richer LOCAL testing
# (proprietary books we can't host on a public repo). Discovered if present.
FIXTURES_LOCAL_DIR = os.path.join(SCRIPT_DIR, 'fixtures-local')
# Git-ignored cache of foreign-engine OCR responses (written by ocr_engine_compare.py).
# --ocr-variant <engine> replays engine-cache/<fixture-leaf>/<engine>/ocr_response.<engine>.json
# through the SAME chain instead of the fixture's committed Mistral response.
ENGINE_CACHE_DIR = os.path.join(SCRIPT_DIR, 'engine-cache')
OCR_VARIANT = None  # set from --ocr-variant in main()
PATHWAYS_JSON = os.path.join(SCRIPT_DIR, 'pathways.json')
PROJECT_ROOT = os.path.abspath(os.path.join(SCRIPT_DIR, '..', '..'))
PY_DIR = os.path.join(PROJECT_ROOT, 'app', 'Python')
PROCESS_SCRIPT = os.path.join(PY_DIR, 'process_document.py')
MISTRAL_OCR_SCRIPT = os.path.join(PY_DIR, 'mistral_ocr.py')
MD_TO_HTML_SCRIPT = os.path.join(PY_DIR, 'simple_md_to_html.py')
EPUB_NORMALIZER_SCRIPT = os.path.join(PY_DIR, 'epub_normalizer.py')
AR5IV_SCRIPT = os.path.join(PY_DIR, 'ar5iv_preprocessor.py')
STRIP_DOCX_SCRIPT = os.path.join(PY_DIR, 'strip_docx_metadata.py')
NORMALIZE_DOCX_HEADINGS_SCRIPT = os.path.join(PY_DIR, 'ingestion', 'word', 'normalize_docx_headings.py')

# Exact flags the Swift PandocConversionJob uses (keep in sync).
# --wrap=none: pandoc's default hard-wraps the HTML at ~72 cols, which makes an ordinary
# reference entry look like a newline-crammed multi-entry <p> to SplitBibliographyParagraphs.
PANDOC_BASE_FLAGS = ['--track-changes=accept', '--wrap=none']

# Matches the generated footnote ids: Fn<digits> optionally _<alnum> (and seq/s prefixes).
GENERATED_ID_RE = re.compile(r'(?:s(?:eq)?\d+_)?Fn\d+(?:_[A-Za-z0-9]+)?')

# Normalised golden artifacts that get byte-compared.
GOLDEN_FILES = ['footnotes.normalized.jsonl', 'nodes.summary.json', 'references.json']


# ---------------------------------------------------------------------------
# Subprocess helper (always with PYTHONHASHSEED=0)
# ---------------------------------------------------------------------------

def _run(cmd, timeout=300):
    env = dict(os.environ)
    env['PYTHONHASHSEED'] = '0'
    # A replay never calls the OCR API: page_repair re-reads skipped bands only with a key, and
    # with one in the shell a regression run would spend money and stop being reproducible.
    # Fixtures carry the convert-time re-reads in ocr_repairs.json instead.
    env.pop('MISTRAL_OCR_API_KEY', None)
    try:
        return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, env=env)
    except subprocess.TimeoutExpired:
        # One slow fixture is that fixture's FAILURE, not the run's: raised, it killed the whole
        # report and every fixture after it went unreported (2026-11-30, cb7aef7e).
        return subprocess.CompletedProcess(
            cmd, returncode=124, stdout='',
            stderr=f'TIMEOUT: {os.path.basename(cmd[1]) if len(cmd) > 1 else cmd[0]} ran longer '
                   f'than {timeout}s')


def _err(stage, result):
    return {'stage': stage, 'returncode': result.returncode,
            'stderr': (result.stderr or '')[-500:], 'stdout': (result.stdout or '')[-500:]}


# ---------------------------------------------------------------------------
# Fixture discovery
# ---------------------------------------------------------------------------

def _detect_pipeline(case_dir):
    """Select the pipeline by which input file the fixture contains."""
    if os.path.isfile(os.path.join(case_dir, 'ocr_response.json')):
        return 'pdf'
    if os.path.isfile(os.path.join(case_dir, 'input.epub')) or os.path.isdir(os.path.join(case_dir, 'epub_original')):
        return 'epub'
    if os.path.isfile(os.path.join(case_dir, 'input.docx')):
        return 'docx'
    if os.path.isfile(os.path.join(case_dir, 'input.md')):
        return 'md'
    if os.path.isfile(os.path.join(case_dir, 'input.html')):
        return 'html'
    return 'none'


def discover_fixtures(filter_name=None):
    """Recursively find every dir containing a manifest.json. The fixture `name`
    is its path relative to fixtures/ (e.g. 'epub/anchor_heading/eric2001the')."""
    fixtures = []
    for base in (FIXTURES_DIR, FIXTURES_LOCAL_DIR):
        if not os.path.isdir(base):
            continue
        local = base == FIXTURES_LOCAL_DIR
        for root, dirs, files in os.walk(base):
            if 'manifest.json' not in files:
                continue
            dirs[:] = []  # a fixture is a leaf; don't descend into golden/ or epub_original/
            name = os.path.relpath(root, base)
            if filter_name and filter_name not in name:
                continue
            with open(os.path.join(root, 'manifest.json')) as f:
                manifest = json.load(f)
            fixtures.append({
                'name': name + (' [local]' if local else ''),
                'dir': root,
                'manifest': manifest,
                'pipeline': _detect_pipeline(root),
            })
    fixtures.sort(key=lambda x: x['name'])
    return fixtures


# ---------------------------------------------------------------------------
# Pipeline runners (return None on success, an error dict on failure, or
# the string 'skipped' when a tool is unavailable)
# ---------------------------------------------------------------------------

_TMP_MEDIA_PREFIX_RE = re.compile(r'[^"\'\s]*/conv_test_[^/"\']*/')   # a local fixture's dir holds ' [local]'


def variant_cache_key(fixture):
    """Directory key under engine-cache/ for this fixture — the full fixture name
    with path separators flattened (leaf names alone collide: many pathways have
    a fixture called 'synthetic'). Shared with ocr_engine_compare.py."""
    return fixture['name'].replace(' [local]', '').replace(os.sep, '__')


def run_pdf_pipeline(fixture, tmp_dir):
    """Replay cached OCR: ocr_response.json -> md -> html -> process_document.
    With --ocr-variant, the staged response comes from engine-cache/ instead —
    the fixture's committed ocr_response.json is never touched either way."""
    book_id = fixture['manifest'].get('book_id', fixture['name'])
    if OCR_VARIANT:
        src = os.path.join(ENGINE_CACHE_DIR, variant_cache_key(fixture), OCR_VARIANT,
                           f'ocr_response.{OCR_VARIANT}.json')
        if not os.path.isfile(src):
            return (f'skipped: no {OCR_VARIANT} OCR for this fixture '
                    f'(expected {os.path.relpath(src, SCRIPT_DIR)} — run ocr_engine_compare.py first)')
    else:
        src = os.path.join(fixture['dir'], 'ocr_response.json')
    shutil.copy2(src, os.path.join(tmp_dir, 'ocr_response.json'))

    # Geometric-blockquote cache (written from the source PDF at convert time): stage it so the
    # PDF-less replay reproduces the geometry pass. Skipped for --ocr-variant — the block texts
    # were extracted against Mistral's rendering and may not align with a foreign engine's.
    geo = os.path.join(fixture['dir'], 'quote_geometry.json')
    if os.path.isfile(geo) and not OCR_VARIANT:
        shutil.copy2(geo, os.path.join(tmp_dir, 'quote_geometry.json'))

    # Heading-geometry cache (type styles read from the source PDF at convert time) — same contract
    # as the quote cache: stage it so a PDF-less replay still reproduces the heading pass. Fixtures
    # captured before this cache existed simply have none; a staged PDF (stage_pdf) recomputes it.
    head_geo = os.path.join(fixture['dir'], 'heading_geometry.json')
    if os.path.isfile(head_geo) and not OCR_VARIANT:
        shutil.copy2(head_geo, os.path.join(tmp_dir, 'heading_geometry.json'))

    # page_repair's cached re-reads (convert-time API calls): staged so the replay applies the
    # same recovered text production did, with no key and no network.
    repairs = os.path.join(fixture['dir'], 'ocr_repairs.json')
    if os.path.isfile(repairs) and not OCR_VARIANT:
        shutil.copy2(repairs, os.path.join(tmp_dir, 'ocr_repairs.json'))

    # GROBID experiment mode ONLY (env GROBID_URL set): stage the fixture's source PDF so the
    # bibliography pass can exercise the ML path. Deliberately NOT done by default — the default
    # suite must stay byte-identical with no PDF in the tmp dir (and CI has no GROBID server).
    if os.environ.get('GROBID_URL'):
        for pdf_name in ('source.pdf', 'original.pdf'):
            src = os.path.join(fixture['dir'], pdf_name)
            if os.path.isfile(src):
                shutil.copy2(src, os.path.join(tmp_dir, 'source.pdf'))
                break

    # Manifest "stage_pdf": true — hand assembly the real PDF instead of /dev/null, so the
    # pypdf recovery paths run (page-bottom def extraction, the footnote-MARKER rescue that
    # reads the PDF's own text layer, mangled-URL repair). Those paths are invisible to a
    # PDF-less replay: the fixture whose OCR dropped 8 of its 9 superscript markers converts to
    # one lone footnote here while converting to all nine in production, so without this every
    # recovery fix is untested. Opt-in per fixture, never default — most fixtures ship no PDF,
    # and the recovery is only interesting where the OCR actually lost something. pypdf's text
    # extraction is deterministic, so an opted-in fixture's golden stays byte-stable.
    ocr_arg = '/dev/null'
    if fixture['manifest'].get('stage_pdf') and not OCR_VARIANT:
        for pdf_name in ('source.pdf', 'original.pdf'):
            src = os.path.join(fixture['dir'], pdf_name)
            if os.path.isfile(src):
                ocr_arg = src
                break
        if ocr_arg == '/dev/null':
            return ('skipped: manifest asks for stage_pdf but no source.pdf/original.pdf '
                    'in the fixture')

    r = _run([sys.executable, MISTRAL_OCR_SCRIPT, ocr_arg, tmp_dir])
    if r.returncode != 0:
        return _err('mistral_ocr', r)

    md_path = os.path.join(tmp_dir, 'main-text.md')
    html_path = os.path.join(tmp_dir, 'intermediate.html')
    if not os.path.isfile(md_path):
        return {'stage': 'mistral_ocr', 'returncode': -1, 'stderr': 'main-text.md not produced', 'stdout': ''}

    r = _run([sys.executable, MD_TO_HTML_SCRIPT, md_path, html_path])
    if r.returncode != 0:
        return _err('md_to_html', r)
    if not os.path.isfile(html_path):
        return {'stage': 'md_to_html', 'returncode': -1, 'stderr': 'intermediate.html not produced', 'stdout': ''}

    r = _run([sys.executable, PROCESS_SCRIPT, html_path, tmp_dir, book_id])
    if r.returncode != 0:
        return _err('process_document', r)
    return None


def run_html_pipeline(fixture, tmp_dir):
    """input.html -> [ar5iv_preprocessor] -> process_document."""
    book_id = fixture['manifest'].get('book_id', fixture['name'])

    fn_meta = os.path.join(fixture['dir'], 'footnote_meta.json')
    if os.path.isfile(fn_meta):
        shutil.copy2(fn_meta, os.path.join(tmp_dir, 'footnote_meta.json'))

    src_html = os.path.join(fixture['dir'], 'input.html')
    if fixture['manifest'].get('preprocessor') == 'ar5iv':
        work = os.path.join(tmp_dir, 'input.html')
        shutil.copy2(src_html, work)
        r = _run([sys.executable, AR5IV_SCRIPT, work, tmp_dir])
        if r.returncode != 0:
            return _err('ar5iv', r)
        src_html = work

    r = _run([sys.executable, PROCESS_SCRIPT, src_html, tmp_dir, book_id])
    if r.returncode != 0:
        return _err('process_document', r)
    return None


def run_md_pipeline(fixture, tmp_dir):
    """input.md -> simple_md_to_html -> process_document --markdown-source.

    The flag is what MarkdownProcessor passes for a Markdown file someone wrote: `[^n]:` definitions
    and Obsidian block ids are markup and leave the body. (The pdf lane runs the same two scripts on
    OCR output WITHOUT it — there the notes block is part of the printed page.)"""
    book_id = fixture['manifest'].get('book_id', fixture['name'])
    md_path = os.path.join(fixture['dir'], 'input.md')
    html_path = os.path.join(tmp_dir, 'intermediate.html')

    r = _run([sys.executable, MD_TO_HTML_SCRIPT, md_path, html_path])
    if r.returncode != 0:
        return _err('md_to_html', r)
    if not os.path.isfile(html_path):
        return {'stage': 'md_to_html', 'returncode': -1, 'stderr': 'intermediate.html not produced', 'stdout': ''}

    r = _run([sys.executable, PROCESS_SCRIPT, html_path, tmp_dir, book_id, '--markdown-source'])
    if r.returncode != 0:
        return _err('process_document', r)
    return None


def run_epub_pipeline(fixture, tmp_dir):
    """epub_original/ (or input.epub) -> epub_normalizer -> process_document(main-text.html)."""
    book_id = fixture['manifest'].get('book_id', fixture['name'])
    epub_dir = os.path.join(fixture['dir'], 'epub_original')
    epub_input = epub_dir if os.path.isdir(epub_dir) else os.path.join(fixture['dir'], 'input.epub')

    r = _run([sys.executable, EPUB_NORMALIZER_SCRIPT, epub_input, tmp_dir, book_id])
    if r.returncode != 0:
        return _err('epub_normalizer', r)

    main_html = os.path.join(tmp_dir, 'main-text.html')
    if not os.path.isfile(main_html):
        return {'stage': 'epub_normalizer', 'returncode': -1, 'stderr': 'main-text.html not produced', 'stdout': ''}

    r = _run([sys.executable, PROCESS_SCRIPT, main_html, tmp_dir, book_id])
    if r.returncode != 0:
        return _err('process_document', r)
    return None


def run_docx_pipeline(fixture, tmp_dir):
    """input.docx -> strip_docx_metadata -> normalize_docx_headings -> pandoc ->
    process_document. Skips if no pandoc."""
    if not shutil.which('pandoc'):
        return 'skipped'
    book_id = fixture['manifest'].get('book_id', fixture['name'])
    work_docx = os.path.join(tmp_dir, 'input.docx')
    shutil.copy2(os.path.join(fixture['dir'], 'input.docx'), work_docx)

    _run([sys.executable, STRIP_DOCX_SCRIPT, work_docx], timeout=60)  # non-fatal
    _run([sys.executable, NORMALIZE_DOCX_HEADINGS_SCRIPT, work_docx], timeout=60)  # non-fatal

    html_path = os.path.join(tmp_dir, 'intermediate.html')
    media = os.path.join(tmp_dir, 'media')
    r = _run(['pandoc', work_docx, '-o', html_path, *PANDOC_BASE_FLAGS, f'--extract-media={media}'])
    if r.returncode != 0:
        return _err('pandoc', r)

    r = _run([sys.executable, PROCESS_SCRIPT, html_path, tmp_dir, book_id])
    if r.returncode != 0:
        return _err('process_document', r)
    return None


RUNNERS = {
    'pdf': run_pdf_pipeline,
    'html': run_html_pipeline,
    'md': run_md_pipeline,
    'epub': run_epub_pipeline,
    'docx': run_docx_pipeline,
}


# ---------------------------------------------------------------------------
# Determinism: id normalization
# ---------------------------------------------------------------------------

def _read_jsonl(path):
    rows = []
    if os.path.isfile(path):
        with open(path, encoding='utf-8') as f:
            for line in f:
                line = line.strip()
                if line:
                    rows.append(json.loads(line))
    return rows


def normalize_outputs(tmp_dir):
    """Remap random Fn ids to stable FN0001.. tokens in first-appearance (document)
    order and emit footnotes.normalized.jsonl + nodes.summary.json. Returns id_map.

    First-appearance order is deterministic (only the id *string* is random, not the
    sequence), so the remap doubles as an ordering assertion: if footnotes ever emit
    in a different order, the golden diff fails."""
    nodes = _read_jsonl(os.path.join(tmp_dir, 'nodes.jsonl'))
    footnotes = _read_jsonl(os.path.join(tmp_dir, 'footnotes.jsonl'))

    id_map = {}

    def assign(real):
        if real and real not in id_map:
            id_map[real] = f'FN{len(id_map) + 1:04d}'

    # 1) in-text references in document order, 2) any remaining definition ids.
    for node in nodes:
        for fn in (node.get('footnotes') or []):
            if isinstance(fn, dict):
                assign(fn.get('id'))
    for fn in footnotes:
        assign(fn.get('footnoteId'))

    def remap(text):
        if not isinstance(text, str):
            return text
        return GENERATED_ID_RE.sub(lambda m: id_map.get(m.group(0), m.group(0)), text)

    norm_footnotes = [{
        'footnoteId': id_map.get(fn.get('footnoteId'), fn.get('footnoteId')),
        'content': remap(fn.get('content', '')),
    } for fn in footnotes]

    type_hist = {}
    linked_nodes = []
    text_hashes = []
    for i, node in enumerate(nodes):
        ntype = node.get('type', '?')
        type_hist[ntype] = type_hist.get(ntype, 0) + 1
        node_fns = node.get('footnotes') or []
        node_refs = node.get('references') or []
        if node_fns or node_refs:
            linked_nodes.append({
                'i': node.get('startLine', i),
                'type': ntype,
                'footnotes': [{'id': id_map.get(f.get('id'), f.get('id')), 'marker': f.get('marker')}
                              for f in node_fns if isinstance(f, dict)],
                'references': node_refs,
            })
        # Per-node TEXT fingerprint. The structural fields above cannot see a
        # same-shape text mutation (a whitespace-normalising bug once mutated
        # body text corpus-wide with every golden staying green). plainText is
        # the product text; content (HTML) is the fallback for text-less nodes
        # (images, latex blocks). Random Fn ids are remapped first so the hash
        # is deterministic across runs.
        text = node.get('plainText') or node.get('content') or ''
        # pandoc writes extracted media under the run's random temp dir, so an image-only node's
        # HTML differed on every run (gene_tech_review_2018's cover image) — drop that prefix.
        text = _TMP_MEDIA_PREFIX_RE.sub('', text)
        text_hashes.append(hashlib.sha1(remap(text).encode('utf-8')).hexdigest()[:10])

    summary = {
        'node_count': len(nodes),
        'type_histogram': dict(sorted(type_hist.items())),
        'linked_nodes': linked_nodes,
        'text_hashes': text_hashes,
    }

    with open(os.path.join(tmp_dir, 'footnotes.normalized.jsonl'), 'w', encoding='utf-8') as f:
        for fn in norm_footnotes:
            f.write(json.dumps(fn, ensure_ascii=False, sort_keys=True) + '\n')
    with open(os.path.join(tmp_dir, 'nodes.summary.json'), 'w', encoding='utf-8') as f:
        json.dump(summary, f, ensure_ascii=False, indent=2, sort_keys=True)
    return id_map


# ---------------------------------------------------------------------------
# Comparators. Each returns (passed, message) or None when not applicable
# (manifest key absent) so existing fixtures stay green.
# ---------------------------------------------------------------------------

def compare_stats(fixture, tmp_dir):
    stats_path = os.path.join(tmp_dir, 'conversion_stats.json')
    expected = fixture['manifest'].get('expected', {})
    if not os.path.isfile(stats_path):
        return False, 'conversion_stats.json not produced'
    stats = json.load(open(stats_path))
    failures = []
    for expected_key, stats_key in [
        ('references_count', 'references_found'),
        ('citations_linked', 'citations_linked'),
        ('citations_total', 'citations_total'),
        ('footnotes_count', 'footnotes_matched'),
    ]:
        if expected_key in expected and stats.get(stats_key) != expected[expected_key]:
            failures.append(f'{expected_key}: expected {expected[expected_key]}, got {stats.get(stats_key)}')
    if failures:
        return False, '; '.join(failures)
    return True, 'all counts match'


def compare_reference_count(fixture, tmp_dir):
    expected = fixture['manifest'].get('expected', {})
    if 'references_count' not in expected:
        return None
    path = os.path.join(tmp_dir, 'references.json')
    if not os.path.isfile(path):
        return False, 'references.json not produced'
    actual = len(json.load(open(path)))
    if actual == expected['references_count']:
        return True, f'{actual} entries'
    return False, f'expected {expected["references_count"]}, got {actual}'


def compare_audit(fixture, tmp_dir):
    expected = fixture['manifest'].get('expected', {})
    if 'audit_gaps' not in expected:
        return None
    path = os.path.join(tmp_dir, 'audit.json')
    if not os.path.isfile(path):
        return False, 'audit.json not produced'
    gaps = len(json.load(open(path)).get('gaps', []))
    if gaps == expected['audit_gaps']:
        return True, f'{gaps} gaps'
    return False, f'expected {expected["audit_gaps"]} gaps, got {gaps}'


def compare_orphans(fixture, tmp_dir):
    """Semantic correctness gate: footnote definitions left with NO in-text link (audit.unmatched_defs).
    A golden suite only freezes whatever the converter emits, so it happily certifies a conversion
    that DETECTS notes but never LINKS them (the nested-noteref duplication bug hid 238 orphans behind
    green tests). This asserts the real thing. Default ceiling 0; a fixture with a known, accepted
    residual declares `expected.max_unmatched_defs` (documented + visible, never silent)."""
    path = os.path.join(tmp_dir, 'audit.json')
    if not os.path.isfile(path):
        return None
    ceiling = fixture['manifest'].get('expected', {}).get('max_unmatched_defs', 0)
    n = len(json.load(open(path)).get('unmatched_defs', []))
    if n <= ceiling:
        return True, f'{n} orphaned def(s)' + (f' (<= {ceiling} allowed)' if ceiling else '')
    return False, (f'{n} footnote definition(s) have NO in-text link (orphaned), max allowed '
                   f'{ceiling} — detection succeeded but linking dropped them')


HEADING_REPORT = {}          # fixture name -> {check: [examples]} (filled by compare_heading_outline)
UPDATE_HEADING_BASELINE = False


def compare_heading_outline(fixture, tmp_dir):
    """Is the heading HIERARCHY (the reader's ToC) right? — ratcheted per fixture.

    Neither the hard checks nor the golden can judge an outline: a flat ToC passed every check
    and was captured as the golden (the-wealth-of-networks, 2026-12-04). This runs the outline
    lint (app/Python/ingestion/heading_outline_lint.py — printed-Contents checks + structure
    checks) and compares each finding COUNT with the fixture's declared baseline
    `expected.heading_lint` ({check: n}; absent = 0). A count above its baseline fails; one
    below it passes with a note to lower the baseline. --update-heading-baseline records the
    current counts (debt made visible, never silent); --heading-report prints the corpus view."""
    if PY_DIR not in sys.path:
        sys.path.insert(0, PY_DIR)
    from ingestion.heading_outline_lint import lint_outline, counts, outline_from_nodes, epub_nav_entries
    md_path = os.path.join(tmp_dir, 'main-text.md')
    nodes_path = os.path.join(tmp_dir, 'nodes.jsonl')
    if os.path.isfile(md_path):
        md = open(md_path, encoding='utf-8').read()
    elif os.path.isfile(nodes_path):
        # epub / docx / html never write a main-text.md — judge the outline the reader actually gets
        md = outline_from_nodes(nodes_path)
    else:
        return None
    nav = None
    if fixture.get('pipeline') == 'epub':
        src = os.path.join(fixture['dir'], 'epub_original')
        if not os.path.isdir(src):
            src = os.path.join(fixture['dir'], 'input.epub')
        nav = epub_nav_entries(src)
    pages = None
    ocr = os.path.join(tmp_dir, 'ocr_response.json')
    if os.path.isfile(ocr):
        try:
            pages = json.load(open(ocr, encoding='utf-8')).get('pages')
        except Exception:
            pages = None
    findings = lint_outline(md, pages, nav)
    HEADING_REPORT[fixture['name']] = findings
    now = counts(findings)
    if UPDATE_HEADING_BASELINE:
        _write_heading_baseline(fixture, now)
        return True, 'baseline recorded: ' + (', '.join(f'{k}={v}' for k, v in now.items()) or 'clean')
    base = fixture['manifest'].get('expected', {}).get('heading_lint', {}) or {}
    worse = {k: (v, base.get(k, 0)) for k, v in now.items() if v > base.get(k, 0)}
    better = {k: (now.get(k, 0), b) for k, b in base.items() if now.get(k, 0) < b}
    if worse:
        detail = '; '.join(f'{k} {v} > {b} (e.g. {findings[k][-1][:60]!r})' for k, (v, b) in worse.items())
        return False, f'heading outline got WORSE: {detail}'
    msg = ', '.join(f'{k}={v}' for k, v in now.items()) or 'clean'
    if better:
        msg += ' — improved: ' + ', '.join(f'{k} {b}→{v}' for k, (v, b) in better.items()) \
               + ' (lower expected.heading_lint, or rerun with --update-heading-baseline)'
    return True, msg


def _write_heading_baseline(fixture, now):
    path = os.path.join(fixture['dir'], 'manifest.json')
    with open(path, encoding='utf-8') as fh:
        raw = fh.read()
    m = json.loads(raw)
    exp = m.setdefault('expected', {})
    if (exp.get('heading_lint') or {}) == now:
        return                                   # unchanged — leave the file byte-identical
    if now:
        exp['heading_lint'] = now
    else:
        exp.pop('heading_lint', None)
    # keep the manifest's own indentation (tracked files mix 2- and 4-space)
    ind = re.search(r'\n( +)"', raw)
    with open(path, 'w', encoding='utf-8') as fh:
        json.dump(m, fh, indent=len(ind.group(1)) if ind else 4, ensure_ascii=False)
        fh.write('\n')
    fixture['manifest'] = m


def print_heading_report():
    """Corpus view: which fixtures have a bad outline, and of what kind."""
    if not HEADING_REPORT:
        return
    totals = {}
    for f in HEADING_REPORT.values():
        for k, v in f.items():
            totals[k] = totals.get(k, 0) + len(v)
    bad = sorted(((sum(len(v) for v in f.values()), n, f) for n, f in HEADING_REPORT.items() if f),
                 key=lambda r: -r[0])
    print('\nHeading-outline report')
    print('=' * 40)
    print(f'{len(HEADING_REPORT) - len(bad)} of {len(HEADING_REPORT)} fixtures clean; findings by check:')
    for k, v in sorted(totals.items(), key=lambda kv: -kv[1]):
        n_fx = sum(1 for f in HEADING_REPORT.values() if f.get(k))
        print(f'  {k:<24} {v:>5} in {n_fx} fixture(s)')
    print('\nWorst fixtures:')
    for total, name, f in bad[:40]:
        print(f'  {total:>4}  {name}: ' + ', '.join(f'{k}={len(v)}' for k, v in f.items()))
        for k, v in f.items():
            print(f'          {k}: {v[0][:90]!r}')


def compare_strategy(fixture, tmp_dir):
    expected = fixture['manifest'].get('expected', {})
    want_strat = expected.get('footnote_strategy')
    want_style = expected.get('citation_style')
    if not want_strat and not want_style:
        return None
    path = os.path.join(tmp_dir, 'conversion_stats.json')
    if not os.path.isfile(path):
        return False, 'conversion_stats.json not produced'
    stats = json.load(open(path))
    failures = []
    if want_strat and stats.get('footnote_strategy') != want_strat:
        failures.append(f'strategy: expected {want_strat}, got {stats.get("footnote_strategy")}')
    if want_style and stats.get('citation_style') != want_style:
        failures.append(f'citation_style: expected {want_style}, got {stats.get("citation_style")}')
    if failures:
        return False, '; '.join(failures)
    return True, 'strategy/style match'


def compare_footnote_links(fixture, tmp_dir):
    """The headline check: verify SPECIFIC marker -> definition pairings, or suppression.
    Robust to random ids (uses normalized footnotes + nodes.summary)."""
    expected = fixture['manifest'].get('expected', {})
    links = expected.get('footnote_links')
    suppressed = expected.get('suppressed_footnotes')
    if not links and not suppressed:
        return None

    summary_path = os.path.join(tmp_dir, 'nodes.summary.json')
    if not os.path.isfile(summary_path):
        return False, 'nodes.summary.json not produced'
    summary = json.load(open(summary_path))

    marker_ids = {}
    total_links = 0
    for node in summary.get('linked_nodes', []):
        for fn in node.get('footnotes', []):
            total_links += 1
            marker_ids.setdefault(str(fn.get('marker')), []).append(fn.get('id'))

    if suppressed:
        if total_links == 0:
            return True, 'footnotes suppressed (0 in-text links), as expected'
        return False, f'expected suppression but found {total_links} in-text footnote links'

    # Normalise note content to plain text (strip tags, collapse whitespace) so a
    # content_contains substring matches even when it spans inline markup like <i>.
    def _plain(s):
        return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', s or '')).strip()

    content = {}
    for fn in _read_jsonl(os.path.join(tmp_dir, 'footnotes.normalized.jsonl')):
        content[fn['footnoteId']] = _plain(fn['content'])

    failures = []
    for exp in links:
        marker = str(exp['marker'])
        want = exp['content_contains']
        ids = marker_ids.get(marker, [])
        if not ids:
            failures.append(f'marker {marker!r}: no in-text link found')
            continue
        if not any(want in content.get(i, '') for i in ids):
            got = (content.get(ids[0], '') or '')[:60]
            failures.append(f'marker {marker!r}: want note containing {want!r}, got {got!r}...')
    if failures:
        return False, '; '.join(failures)
    return True, f'{len(links)} footnote link(s) correct'


def detectors_that_fired(debug_text):
    """Names of epub_normalizer detectors that actually DID something.
    A detector's section in epub_normalizer_debug.txt is bracketed [Name]; it fired if its section logs a
    'Found footnote/endnote' line, a non-zero 'Total: N', or 'Recovered N headings' (StyleHeadingDetector).
    (Just running — e.g. HeuristicFootnoteDetector always does — does not count.)"""
    fired = []
    marks = list(re.finditer(r'^\[([A-Za-z0-9_]+Detector)\]', debug_text, re.M))
    for i, m in enumerate(marks):
        section = debug_text[m.end():(marks[i + 1].start() if i + 1 < len(marks) else len(debug_text))]
        if (re.search(r'Found (?:footnote|endnote)', section) or re.search(r'Total:\s*[1-9]', section)
                or re.search(r'Recovered\s*[1-9]', section)):
            fired.append(m.group(1))
    return fired


def compare_detectors(fixture, tmp_dir):
    """EPUB only: assert the expected epub_normalizer detector(s) actually fired."""
    want = fixture['manifest'].get('expected', {}).get('detectors_fired')
    if not want:
        return None
    dbg = os.path.join(tmp_dir, 'epub_normalizer_debug.txt')
    if not os.path.isfile(dbg):
        return False, 'epub_normalizer_debug.txt not produced (not an epub run?)'
    fired = set(detectors_that_fired(open(dbg, encoding='utf-8', errors='replace').read()))
    missing = [d for d in want if d not in fired]
    if missing:
        return False, f'detectors not fired: {missing} (fired: {sorted(fired)})'
    return True, f'{len(want)} detector(s) fired'


def compare_citation_links(fixture, tmp_dir):
    """The citation twin of `footnote_links`: verify SPECIFIC in-text-year -> entry pairings.

    `citation_anchors` below only asks whether an href resolves to SOME anchor, and the goldens
    only freeze whatever the converter last emitted — neither can see a CONFIDENT WRONG link, which
    is the expensive failure here: "(Modi, 2019, 2023)" pointed both years at the 2023 entry, and
    "(2014-2019)" — a date span, not a citation at all — minted an anchor to Modi's 2019 speech.
    A phantom or misrouted pairing then feeds the citation review a claim-source pair the author
    never made. So declare them: for the paragraph containing `node_contains`, the ordered
    (anchor text, target id) pairs must be exactly `anchors`.

        "citation_links": [{"node_contains": "dog whistle",
                            "anchors": [["2024a", "modi2024a"], ["2019", "modi2019"]]}]
    """
    expected = fixture['manifest'].get('expected', {}).get('citation_links')
    if not expected:
        return None
    nodes = _read_jsonl(os.path.join(tmp_dir, 'nodes.jsonl'))
    failures = []
    for want in expected:
        needle = want['node_contains']
        hits = [n for n in nodes if needle in re.sub(r'<[^>]+>', '', n.get('content') or '')]
        if not hits:
            failures.append(f'no node contains {needle!r}')
            continue
        # Attribute ORDER is not fixed (the live book writes href first, a re-converted study copy
        # writes class first), so match both and normalise — a class-before-id assumption hid half
        # the evidence once already while this very bug was being diagnosed.
        got = [[m.group(2) or m.group(4), m.group(1) or m.group(3)] for m in re.finditer(
            r'<a[^>]*class="in-text-citation"[^>]*href="#([^"]+)"[^>]*>([^<]*)</a>'
            r'|<a[^>]*href="#([^"]+)"[^>]*class="in-text-citation"[^>]*>([^<]*)</a>',
            hits[0].get('content') or '')]
        if got != [list(p) for p in want['anchors']]:
            failures.append(f'{needle!r}: want {want["anchors"]}, got {got}')
    if failures:
        return False, '; '.join(failures)
    return True, f'{sum(len(w["anchors"]) for w in expected)} citation pairing(s) correct'


def compare_citation_anchors(fixture, tmp_dir):
    """Semantic correctness gate: every in-text citation must point at an anchor that EXISTS in the
    same document. A golden suite freezes whatever ids the converter emitted, so it certifies a
    conversion whose citation hrefs and bibliography anchors have drifted apart — and they really
    could: the entry's canonical id came from `list(set(keys))[0]`, and set() iteration over strings
    is randomised PER PROCESS, so the same book reconverted twice got a different anchor. The
    harness pins PYTHONHASHSEED=0 and production does not, which is exactly how a golden stays green
    while prod orphans its own citations. Two anchor families: author-year `bib-entry` and numbered
    STEM `wackSTEMdef` (#stemref_N).

    Reads `id` INDEPENDENTLY of attribute order. A single regex demanding class-before-id silently
    misses `<p id="CR1" class="bib-entry">` — the order the JATS lane emits — and would report every
    one of that lane's citations as dangling."""
    nodes = _read_jsonl(os.path.join(tmp_dir, 'nodes.jsonl'))
    if not nodes:
        return None
    html = ' '.join((n.get('content') or '') for n in nodes)
    hrefs = re.findall(r'class="in-text-citation" href="#([^"]+)"', html)
    if not hrefs:
        return None
    anchors = set()
    for tag in re.findall(r'<[^/!][^>]*>', html):
        cls = re.search(r'\bclass="([^"]*)"', tag)
        tid = re.search(r'\bid="([^"]+)"', tag)
        # whole-token class match: `\b` would accept 'bib-entry-note', since '-' is a word boundary
        if cls and tid and {'bib-entry', 'wackSTEMdef'} & set(cls.group(1).split()):
            anchors.add(tid.group(1))
    dangling = sorted({h for h in hrefs if h not in anchors})
    # A fixture with a KNOWN residual declares it (documented + visible, never silent) — same
    # contract as max_unmatched_defs. The two STEM survey fixtures cite [1]..[155] while the
    # reference-list extraction only reaches 81 entries, so the tail has nothing to point at.
    ceiling = fixture['manifest'].get('expected', {}).get('max_dangling_citations', 0)
    if len(dangling) <= ceiling:
        return True, (f'{len(hrefs)} citation link(s), {len(dangling)} dangling'
                      + (f' (<= {ceiling} allowed)' if ceiling else '; all anchors resolve'))
    return False, (f'{len(dangling)} citation href(s) point at no anchor in the document, max '
                   f'allowed {ceiling} (e.g. {dangling[:4]}) — bibliography ids and citation '
                   f'hrefs have drifted')


def compare_golden_files(fixture, tmp_dir):
    """Byte-compare normalized artifacts against committed goldens (catch-all).
    No-op until a fixture has been migrated to the new model (signalled by the
    presence of golden/nodes.summary.json), so legacy fixtures stay green."""
    golden_dir = os.path.join(fixture['dir'], 'golden')
    if not os.path.isfile(os.path.join(golden_dir, 'nodes.summary.json')):
        return None
    failures = []
    any_golden = False
    for fname in GOLDEN_FILES:
        gpath = os.path.join(golden_dir, fname)
        if not os.path.isfile(gpath):
            continue
        any_golden = True
        apath = os.path.join(tmp_dir, fname)
        if not os.path.isfile(apath):
            failures.append(f'{fname}: not produced')
            continue
        if open(gpath, encoding='utf-8').read() != open(apath, encoding='utf-8').read():
            failures.append(f'{fname}: differs from golden')
    if not any_golden:
        return None
    if failures:
        return False, '; '.join(failures)
    return True, 'golden files match'


COMPARATORS = [
    ('stats', compare_stats),
    ('references', compare_reference_count),
    ('audit', compare_audit),
    ('orphans', compare_orphans),
    ('strategy', compare_strategy),
    ('footnote_links', compare_footnote_links),
    ('citation_links', compare_citation_links),
    ('citation_anchors', compare_citation_anchors),
    ('detectors', compare_detectors),
    ('headings', compare_heading_outline),
    ('golden', compare_golden_files),
]


def write_goldens(fixture, tmp_dir):
    """Copy normalized artifacts into the fixture's golden/ dir (--update-golden)."""
    golden_dir = os.path.join(fixture['dir'], 'golden')
    os.makedirs(golden_dir, exist_ok=True)
    written = []
    for fname in GOLDEN_FILES:
        src = os.path.join(tmp_dir, fname)
        if os.path.isfile(src):
            shutil.copy2(src, os.path.join(golden_dir, fname))
            written.append(fname)
    return written


# ---------------------------------------------------------------------------
# Run a fixture
# ---------------------------------------------------------------------------

def run_fixture(fixture, verbose=False, update_golden=False, keep_output=None):
    """Returns (status, results, pipeline) where status is 'pass'|'fail'|'skip'."""
    results = []
    pipeline = fixture['pipeline']
    runner = RUNNERS.get(pipeline)

    if runner is None:
        return 'fail', [('pipeline', False, 'no recognised input file (ocr_response.json / input.{html,md,docx,epub} / epub_original/)')], pipeline

    with tempfile.TemporaryDirectory(prefix=f'conv_test_{fixture["name"].replace(os.sep, "_")}_') as tmp_dir:
        error = runner(fixture, tmp_dir)

        if isinstance(error, str) and error.startswith('skipped'):
            reason = error if ':' in error else f'{pipeline}: tool unavailable (pandoc) — skipped'
            return 'skip', [('pipeline', True, reason)], pipeline

        if error:
            results.append(('pipeline', False,
                            f'{error["stage"]} failed (exit {error["returncode"]}): {error.get("stderr", "")[:200]}'))
            if verbose and error.get('stdout'):
                results.append(('stdout', False, error['stdout'][-300:]))
            return 'fail', results, pipeline

        normalize_outputs(tmp_dir)

        if keep_output:
            dest = os.path.join(keep_output, fixture['name'].replace(os.sep, '_'))
            shutil.rmtree(dest, ignore_errors=True)
            shutil.copytree(tmp_dir, dest)

        if update_golden:
            written = write_goldens(fixture, tmp_dir)
            return 'pass', [('golden', True, f'wrote {", ".join(written)}')], pipeline

        all_passed = True
        for label, fn in COMPARATORS:
            # Goldens byte-freeze Mistral-derived output — meaningless for a foreign
            # engine's OCR. All manifest-expectation comparators still apply (a
            # footnote_links/stats failure there is an engine-quality finding).
            if OCR_VARIANT and label == 'golden':
                continue
            outcome = fn(fixture, tmp_dir)
            if outcome is None:
                continue
            passed, msg = outcome
            results.append((label, passed, msg))
            if not passed:
                all_passed = False

    return ('pass' if all_passed else 'fail'), results, pipeline


# ---------------------------------------------------------------------------
# Coverage report
# ---------------------------------------------------------------------------

def cmd_coverage():
    if not os.path.isfile(PATHWAYS_JSON):
        print(f'No pathway registry at {PATHWAYS_JSON}')
        return 1
    registry = json.load(open(PATHWAYS_JSON))
    expected = registry.get('pathways', [])

    have = {}
    for fx in discover_fixtures():
        parts = fx['name'].split(os.sep)
        key = '/'.join(parts[:2]) if len(parts) >= 2 else parts[0]
        have.setdefault(key, []).append(fx['name'])

    print()
    print('Conversion Pathway Coverage')
    print('=' * 40)
    covered = [p for p in expected if p in have]
    missing = [p for p in expected if p not in have]
    for p in expected:
        if p in have:
            print(f'  [x] {p}  ({len(have[p])} case{"s" if len(have[p]) != 1 else ""})')
        else:
            print(f'  [ ] {p}  -- NO TEST FILE')
    extra = sorted(k for k in have if k not in expected)
    for p in extra:
        print(f'  [?] {p}  (not in registry)')
    print()
    print('=' * 40)
    print(f'{len(covered)}/{len(expected)} registered pathways covered'
          + (f'; {len(missing)} missing' if missing else ''))
    return 0


# ---------------------------------------------------------------------------
# main
# ---------------------------------------------------------------------------

def main():
    parser = argparse.ArgumentParser(description='Run conversion pipeline regression tests')
    parser.add_argument('--fixture', help='Run only fixtures whose path contains this substring')
    parser.add_argument('--verbose', '-v', action='store_true', help='Show detailed output')
    parser.add_argument('--json', action='store_true', help='Output results as JSON')
    parser.add_argument('--coverage', action='store_true', help='Report pathway coverage and exit')
    parser.add_argument('--update-golden', action='store_true', help='Regenerate golden files instead of comparing')
    parser.add_argument('--ocr-variant',
                        help='Replay a foreign-engine OCR response from engine-cache/ '
                             '(written by ocr_engine_compare.py) instead of the fixture '
                             'ocr_response.json. PDF fixtures only; skips the golden comparator.')
    parser.add_argument('--keep-output', metavar='DIR',
                        help='Copy each fixture\'s conversion work directory to DIR/<fixture>/ '
                             'instead of discarding it. A count comparator tells you a fixture is '
                             'wrong but not HOW — this hands you the assembled markdown, '
                             'footnotes.jsonl and conversion log to read.')
    parser.add_argument('--jobs', '-j', type=int, default=max(1, (os.cpu_count() or 2) - 2),
                        help='Fixtures converted at once (default: CPU cores - 2). Each conversion is '
                             'its own subprocess in its own temp dir, so the results are identical '
                             'to a serial run; output is printed in the usual fixture order. '
                             '--jobs 1 runs them one after another.')
    parser.add_argument('--heading-report', action='store_true',
                        help='After the run, print the corpus heading-outline report (which '
                             'fixtures have a bad ToC / hierarchy, and of what kind).')
    parser.add_argument('--update-heading-baseline', action='store_true',
                        help='Record each fixture\'s current heading-outline finding counts as its '
                             'expected.heading_lint baseline (the ratchet only lets them fall).')
    parser.add_argument('--heading-report-json', metavar='PATH',
                        help='Write every fixture\'s heading-outline findings (all examples) to PATH.')
    args = parser.parse_args()

    global UPDATE_HEADING_BASELINE
    UPDATE_HEADING_BASELINE = args.update_heading_baseline

    if args.coverage:
        sys.exit(cmd_coverage())

    if args.ocr_variant and args.update_golden:
        print('--ocr-variant with --update-golden would freeze foreign-engine output '
              'as the fixture golden — refusing.', file=sys.stderr)
        sys.exit(1)

    global OCR_VARIANT
    OCR_VARIANT = args.ocr_variant

    fixtures = discover_fixtures(args.fixture)
    if OCR_VARIANT:
        fixtures = [f for f in fixtures if f['pipeline'] == 'pdf']
    if not fixtures:
        if args.json:
            print(json.dumps({'error': 'No fixtures found', 'fixtures': []}))
        else:
            print('No fixtures found.')
        sys.exit(1)

    json_results = []
    if not args.json:
        print()
        print('Conversion Pipeline Regression Tests' + (' (updating goldens)' if args.update_golden else ''))
        print('=' * 40)

    n_pass = n_fail = n_skip = 0

    def _one(fx):
        return run_fixture(fx, verbose=args.verbose, update_golden=args.update_golden,
                           keep_output=args.keep_output)

    # Threads are enough: the conversion itself runs in subprocesses (_run), so the work is
    # parallel even though the comparators share one interpreter. Futures are read in fixture
    # order, so the report reads exactly as a serial run's does.
    pool = concurrent.futures.ThreadPoolExecutor(max_workers=max(1, args.jobs))
    futures = [pool.submit(_one, fx) for fx in fixtures]
    for fixture, future in zip(fixtures, futures):
        manifest = fixture['manifest']
        style = manifest.get('citation_style', '?')
        strategy = manifest.get('footnote_strategy', '?')

        status, results, pipeline = future.result()

        if args.json:
            json_results.append({
                'name': fixture['name'], 'pipeline': pipeline, 'status': status,
                'citation_style': style, 'footnote_strategy': strategy,
                'checks': [{'name': n, 'passed': p, 'message': m} for n, p, m in results],
            })
        else:
            print(f'\n{fixture["name"]} ({style}, {strategy}) [{pipeline}]')
            for check_name, passed, msg in results:
                mark = 'PASS' if passed else 'FAIL'
                if status == 'skip':
                    mark = 'SKIP'
                print(f'  {check_name} {"." * max(1, 16 - len(check_name))} {mark} ({msg})')

        n_pass += status == 'pass'
        n_fail += status == 'fail'
        n_skip += status == 'skip'
    pool.shutdown(wait=True)

    if args.heading_report and not args.json:
        print_heading_report()
    if args.heading_report_json:
        with open(args.heading_report_json, 'w', encoding='utf-8') as fh:
            json.dump(HEADING_REPORT, fh, indent=1, ensure_ascii=False)

    if args.json:
        print(json.dumps({'total': len(fixtures), 'passed': n_pass, 'failed': n_fail,
                          'skipped': n_skip, 'fixtures': json_results}, indent=2))
    else:
        print()
        print('=' * 40)
        tail = f'{n_pass} passed, {n_fail} failed' + (f', {n_skip} skipped' if n_skip else '')
        print(('ALL PASS — ' if n_fail == 0 else '') + tail + f' ({len(fixtures)} total)')

    sys.exit(1 if n_fail > 0 else 0)


if __name__ == '__main__':
    main()
