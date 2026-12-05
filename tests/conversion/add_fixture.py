#!/usr/bin/env python3
"""
Add a new conversion regression test fixture.

Copies ocr_response.json (preferred) or debug_converted.html from a source
directory — or, for an EPUB / Word / Markdown upload, its original.{md,docx,epub}
(staged as input.*, the file run_regression.py's lane detection keys on) — runs the
appropriate pipeline to generate current outputs, and saves a manifest with extracted stats.

Usage:
    # From a book in resources/markdown/ (has ocr_response.json → full pipeline test)
    python3 tests/conversion/add_fixture.py \\
        --name "bracket_citations_no_fn" \\
        --source "resources/markdown/SOME-UUID" \\
        --description "Bracket [Author, Year] citations, no footnotes"

    # From a directory with just debug_converted.html (HTML-only test)
    python3 tests/conversion/add_fixture.py \\
        --name "sectioned_footnotes" \\
        --source "/path/to/files" \\
        --description "Sectioned footnotes with HR separators"
"""

import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
FIXTURES_DIR = os.path.join(SCRIPT_DIR, 'fixtures')
# Git-ignored twin tree for fixtures whose BOOK CONTENT is not provably redistributable
# (ocr_response.json IS the full text of the work). run_regression.py discovers both trees,
# so a local fixture is a full regression test — it just never reaches the public repo.
FIXTURES_LOCAL_DIR = os.path.join(SCRIPT_DIR, 'fixtures-local')
PROJECT_ROOT = os.path.abspath(os.path.join(SCRIPT_DIR, '..', '..'))
PROCESS_SCRIPT = os.path.join(PROJECT_ROOT, 'app', 'Python', 'process_document.py')
MISTRAL_OCR_SCRIPT = os.path.join(PROJECT_ROOT, 'app', 'Python', 'mistral_ocr.py')
MD_TO_HTML_SCRIPT = os.path.join(PROJECT_ROOT, 'app', 'Python', 'simple_md_to_html.py')


# Upload originals with a regression lane, in the order prod's own source detection picks between
# them when a book somehow holds two (ImportController::reconvertInfo — md, docx, epub). The value
# is the input filename run_regression.py's _detect_pipeline() keys its lane on.
SOURCE_ORIGINALS = [
    ('original.md', 'input.md', 'md'),
    ('original.docx', 'input.docx', 'docx'),
    ('original.epub', 'input.epub', 'epub'),
]
# Converted by PandocConversionJob into another format before app/Python sees them — no lane.
UNLANED_ORIGINALS = ['original.doc', 'original.odt', 'original.rtf']


def _find_source_original(source_dir):
    for src_name, input_name, pipeline in SOURCE_ORIGINALS:
        path = os.path.join(source_dir, src_name)
        if os.path.isfile(path):
            return path, input_name, pipeline
    return None


def _prepare_fixture_dir(fixture_dir):
    """Read what a maintainer DECLARED about an existing fixture (it survives a re-capture),
    then clear the directory. Returns the declared dict."""
    declared = {}
    old_manifest = os.path.join(fixture_dir, 'manifest.json')
    if os.path.isfile(old_manifest):
        try:
            old = json.load(open(old_manifest))
            declared = {k: old[k] for k in ('known_debt',) if k in old}
            for k in ('max_unmatched_defs', 'heading_lint', 'footnote_links'):
                if k in old.get('expected', {}):
                    declared[k] = old['expected'][k]
            if old.get('description') and not str(old['description']).startswith('pulled prod case'):
                declared['description'] = old['description']
        except (ValueError, OSError):
            declared = {}
    if os.path.exists(fixture_dir):
        print(f'Warning: Fixture directory already exists: {fixture_dir}')
        if not sys.stdin.isatty():
            print('Non-interactive: overwriting with the newer bundle.')
        else:
            if input('Overwrite? [y/N] ').strip().lower() != 'y':
                print('Aborted.')
                sys.exit(0)
        shutil.rmtree(fixture_dir)
    return declared


def _capture_source_fixture(args, source_input, book_id, fixture_dir):
    """EPUB / DOCX / MD case: stage the uploaded original as the fixture input and freeze the
    current output as golden, using run_regression.py's OWN lane runners so the capture converts
    exactly the way every later replay will (two copies of the pipeline invocation would drift)."""
    sys.path.insert(0, SCRIPT_DIR)
    import run_regression as rr

    src_path, input_name, pipeline = source_input
    print(f'Pipeline: {pipeline} ({os.path.basename(src_path)})')
    declared = _prepare_fixture_dir(fixture_dir)
    os.makedirs(os.path.join(fixture_dir, 'golden'), exist_ok=True)
    shutil.copy2(src_path, os.path.join(fixture_dir, input_name))
    print(f'Copied {os.path.basename(src_path)} → {input_name} '
          f'({os.path.getsize(os.path.join(fixture_dir, input_name)):,} bytes)')

    fixture = {'name': args.name, 'dir': fixture_dir, 'pipeline': pipeline,
               'manifest': {'book_id': book_id}}
    with tempfile.TemporaryDirectory(prefix=f'conv_fixture_{args.name}_') as tmp_dir:
        error = rr.RUNNERS[pipeline](fixture, tmp_dir)
        if isinstance(error, str) and error.startswith('skipped'):
            print(f'Pipeline unavailable ({error}) — is pandoc installed?')
            shutil.rmtree(fixture_dir)
            sys.exit(1)
        if error:
            print(f'Pipeline failed at {error["stage"]} (exit {error["returncode"]}):')
            print((error.get('stderr') or error.get('stdout') or '')[-1000:])
            shutil.rmtree(fixture_dir)
            sys.exit(1)
        rr.normalize_outputs(tmp_dir)
        for fname in rr.write_goldens(fixture, tmp_dir):
            print(f'  golden/{fname}')

        stats_path = os.path.join(tmp_dir, 'conversion_stats.json')
        stats = json.load(open(stats_path)) if os.path.isfile(stats_path) else {}
        audit_path = os.path.join(tmp_dir, 'audit.json')
        audit_gaps = len(json.load(open(audit_path)).get('gaps', [])) if os.path.isfile(audit_path) else 0

    manifest = {
        'name': args.name,
        'description': declared.get('description', args.description),
        **({'license': args.license_note} if args.license_note else {}),
        'book_id': book_id,
        'citation_style': stats.get('citation_style', 'unknown'),
        'footnote_strategy': stats.get('footnote_strategy', 'unknown'),
        'pipeline': pipeline,
        'expected': {
            'references_count': stats.get('references_found', 0),
            'citations_linked': stats.get('citations_linked', 0),
            'citations_total': stats.get('citations_total', 0),
            'footnotes_count': stats.get('footnotes_matched', 0),
            'audit_gaps': audit_gaps,
            **{k: declared[k] for k in ('max_unmatched_defs', 'heading_lint', 'footnote_links') if k in declared},
        },
        **({'known_debt': declared['known_debt']} if 'known_debt' in declared else {}),
    }
    with open(os.path.join(fixture_dir, 'manifest.json'), 'w') as f:
        json.dump(manifest, f, indent=4, ensure_ascii=False)

    print(f'\nFixture created: {fixture_dir}')
    print(f'  Pipeline: {pipeline}')
    print(f'  Footnotes: {manifest["expected"]["footnotes_count"]}')
    print(f'  Strategy: {manifest["footnote_strategy"]}')
    print(f'\nRun tests: python3 tests/conversion/run_regression.py --fixture {args.name}')


def main():
    parser = argparse.ArgumentParser(description='Add a new conversion regression test fixture')
    parser.add_argument('--name', required=True, help='Fixture name (e.g. bracket_citations_no_fn)')
    parser.add_argument('--source', required=True,
                        help='Path to directory containing ocr_response.json or debug_converted.html')
    parser.add_argument('--description', required=True, help='Short description of this fixture')
    parser.add_argument('--book-id', help='Book ID for processing (defaults to fixture name)')
    parser.add_argument('--local', action='store_true',
                        help='Write to the git-ignored fixtures-local/ tree (book content not '
                             'provably open-license — full regression locally, never committed)')
    parser.add_argument('--license-note',
                        help='Provenance note recorded in the manifest (e.g. "cc-by (committable)" '
                             'or "green OA, no known license -> local-only")')
    args = parser.parse_args()

    # Resolve source path
    source_dir = args.source
    if not os.path.isabs(source_dir):
        source_dir = os.path.join(PROJECT_ROOT, source_dir)

    book_id = args.book_id or args.name
    fixture_dir = os.path.join(FIXTURES_LOCAL_DIR if args.local else FIXTURES_DIR, args.name)
    golden_dir = os.path.join(fixture_dir, 'golden')

    # Determine what input is available
    has_ocr = os.path.isfile(os.path.join(source_dir, 'ocr_response.json'))
    has_html = os.path.isfile(os.path.join(source_dir, 'debug_converted.html'))

    if not has_ocr and not has_html:
        # An EPUB / Word / Markdown upload has no OCR cache — its replayable input is the
        # ORIGINAL file the user uploaded, which every case bundle carries (BookExport copies
        # the whole artifact dir). Before this, every non-PDF case was "capture manually".
        source_input = _find_source_original(source_dir)
        if source_input is None:
            unsupported = [n for n in UNLANED_ORIGINALS if os.path.isfile(os.path.join(source_dir, n))]
            if unsupported:
                print(f'Error: {unsupported[0]} has no regression lane (prod converts it via pandoc '
                      f'to another format first) — capture that intermediate manually.')
            else:
                print(f'Error: No ocr_response.json, debug_converted.html or original.{{epub,docx,md}} '
                      f'found in {source_dir}')
            sys.exit(1)
        _capture_source_fixture(args, source_input, book_id, fixture_dir)
        return

    pipeline = 'full' if has_ocr else 'html'
    print(f'Pipeline: {pipeline} ({"ocr_response.json" if has_ocr else "debug_converted.html"})')

    # What a maintainer DECLARED about this fixture survives a re-capture. A second pull of the
    # same book (a later lint sample, a re-export) used to rewrite the manifest from scratch,
    # silently dropping "known_debt" and the allowed-orphan count — and the fixture then went
    # red for debt that had been diagnosed and written down (three fixtures, 2026-11-23).
    declared = {}
    _old_manifest = os.path.join(fixture_dir, 'manifest.json')
    if os.path.isfile(_old_manifest):
        try:
            _old = json.load(open(_old_manifest))
            declared = {k: _old[k] for k in ('known_debt',) if k in _old}
            if 'max_unmatched_defs' in _old.get('expected', {}):
                declared['max_unmatched_defs'] = _old['expected']['max_unmatched_defs']
            if _old.get('description') and not str(_old['description']).startswith('pulled prod case'):
                declared['description'] = _old['description']
        except (ValueError, OSError):
            declared = {}

    if os.path.exists(fixture_dir):
        print(f'Warning: Fixture directory already exists: {fixture_dir}')
        # `book:import-cases` runs this with no tty (and a batch can legitimately carry two tars of
        # the SAME book — a re-export after a second triage pass). Asking there raised EOFError and
        # the capture was reported as failed; the newer bundle is what the maintainer just asked us
        # to look at, so take it.
        if not sys.stdin.isatty():
            print('Non-interactive: overwriting with the newer bundle.')
        else:
            response = input('Overwrite? [y/N] ').strip().lower()
            if response != 'y':
                print('Aborted.')
                sys.exit(0)
        shutil.rmtree(fixture_dir)

    os.makedirs(golden_dir, exist_ok=True)

    # Copy input files
    if has_ocr:
        shutil.copy2(
            os.path.join(source_dir, 'ocr_response.json'),
            os.path.join(fixture_dir, 'ocr_response.json')
        )
        ocr_size = os.path.getsize(os.path.join(fixture_dir, 'ocr_response.json'))
        print(f'Copied ocr_response.json ({ocr_size:,} bytes)')
    else:
        shutil.copy2(
            os.path.join(source_dir, 'debug_converted.html'),
            os.path.join(fixture_dir, 'input.html')
        )
        print(f'Copied input.html')

    # Copy footnote_meta.json if it exists
    fn_meta = os.path.join(source_dir, 'footnote_meta.json')
    if os.path.isfile(fn_meta):
        shutil.copy2(fn_meta, os.path.join(fixture_dir, 'footnote_meta.json'))
        print('Copied footnote_meta.json')

    # Copy quote_geometry.json (geometric-blockquote cache, written at convert time from the
    # source PDF) if it exists — PDF-less replays use it to reproduce the geometry pass.
    geo = os.path.join(source_dir, 'quote_geometry.json')
    if os.path.isfile(geo):
        shutil.copy2(geo, os.path.join(fixture_dir, 'quote_geometry.json'))
        print('Copied quote_geometry.json')

    # heading_geometry.json — the other PDF-layout side channel (type styles → headings the OCR
    # left plain + printed section numbers it dropped), cached at convert time for the same reason.
    head_geo = os.path.join(source_dir, 'heading_geometry.json')
    if os.path.isfile(head_geo):
        shutil.copy2(head_geo, os.path.join(fixture_dir, 'heading_geometry.json'))
        print('Copied heading_geometry.json')

    # ocr_repairs.json — page_repair's re-reads of the bands the OCR skipped (paid API calls,
    # made at convert time). Without it a replay with no API key cannot repeat them, and the
    # fixture would assert a book missing the notes production recovered.
    repairs = os.path.join(source_dir, 'ocr_repairs.json')
    if os.path.isfile(repairs):
        shutil.copy2(repairs, os.path.join(fixture_dir, 'ocr_repairs.json'))
        print('Copied ocr_repairs.json')

    # The SOURCE PDF, when the case carries one. Assembly's recovery paths read the PDF's own
    # text layer (page-bottom definitions the OCR missed, the footnote-MARKER rescue, mangled-URL
    # repair), and a PDF-less replay silently skips all of them — 7fa30289 replayed to ONE
    # footnote where production produced nine, so the fixture could not have caught its own bug.
    # Its presence sets manifest "stage_pdf", which is what run_regression.py reads.
    staged_pdf = None
    if pipeline == 'full':
        for pdf_name in ('original.pdf', 'source.pdf'):
            src_pdf = os.path.join(source_dir, pdf_name)
            if os.path.isfile(src_pdf):
                staged_pdf = os.path.join(fixture_dir, 'source.pdf')
                shutil.copy2(src_pdf, staged_pdf)
                print(f'Copied {pdf_name} → source.pdf '
                      f'({os.path.getsize(staged_pdf):,} bytes) — pypdf recovery will replay')
                break

    # Run the pipeline to generate golden outputs
    print(f'Running pipeline with book_id={book_id}...')

    with tempfile.TemporaryDirectory(prefix=f'conv_fixture_{args.name}_') as tmp_dir:
        if pipeline == 'full':
            # Copy OCR to tmp for mistral_ocr.py
            shutil.copy2(
                os.path.join(fixture_dir, 'ocr_response.json'),
                os.path.join(tmp_dir, 'ocr_response.json')
            )

            # Stage 1: mistral_ocr.py — the staged PDF when we have one (recovery paths),
            # /dev/null otherwise (cached-OCR-only replay).
            # Seeded like run_regression.py, or the expectations recorded here are one roll of
            # set-iteration order the replay may never reproduce. The re-read cache comes along.
            fixture_repairs = os.path.join(fixture_dir, 'ocr_repairs.json')
            if os.path.isfile(fixture_repairs):
                shutil.copy2(fixture_repairs, os.path.join(tmp_dir, 'ocr_repairs.json'))
            result = subprocess.run(
                [sys.executable, MISTRAL_OCR_SCRIPT, staged_pdf or '/dev/null', tmp_dir],
                capture_output=True, text=True, timeout=600,
                env={**os.environ, 'PYTHONHASHSEED': '0'},
            )
            if result.returncode != 0:
                print(f'mistral_ocr.py failed: {result.stderr[-500:]}')
                shutil.rmtree(fixture_dir)
                sys.exit(1)
            # With an API key present this run may RE-READ bands the OCR skipped (page_repair)
            # and the expectations below then include that text — so the fixture must carry
            # the cache, or the replay (which strips the key) converts a different book.
            # 2026-11-30: six archive cases recorded counts no replay could reach (reshaping-nam
            # "5 footnotes" vs 0) because the re-reads were made here and thrown away.
            tmp_repairs = os.path.join(tmp_dir, 'ocr_repairs.json')
            if os.path.isfile(tmp_repairs) and not os.path.isfile(fixture_repairs):
                shutil.copy2(tmp_repairs, fixture_repairs)
                print('Kept ocr_repairs.json from this run (bands re-read during capture)')

            # Stage 2: simple_md_to_html.py
            md_path = os.path.join(tmp_dir, 'main-text.md')
            html_path = os.path.join(tmp_dir, 'intermediate.html')
            result = subprocess.run(
                [sys.executable, MD_TO_HTML_SCRIPT, md_path, html_path],
                capture_output=True, text=True, timeout=120,
            )
            if result.returncode != 0:
                print(f'simple_md_to_html.py failed: {result.stderr[-500:]}')
                shutil.rmtree(fixture_dir)
                sys.exit(1)

            # Stage 3: process_document.py
            result = subprocess.run(
                [sys.executable, PROCESS_SCRIPT, html_path, tmp_dir, book_id],
                capture_output=True, text=True, timeout=120,
            )
        else:
            # HTML-only: copy footnote_meta and run process_document.py
            if os.path.isfile(fn_meta):
                shutil.copy2(fn_meta, os.path.join(tmp_dir, 'footnote_meta.json'))

            input_html = os.path.join(fixture_dir, 'input.html')
            result = subprocess.run(
                [sys.executable, PROCESS_SCRIPT, input_html, tmp_dir, book_id],
                capture_output=True, text=True, timeout=120,
            )

        if result.returncode != 0:
            print(f'Pipeline failed (exit code {result.returncode}):')
            print(result.stderr[-1000:] if result.stderr else result.stdout[-1000:])
            shutil.rmtree(fixture_dir)
            sys.exit(1)

        # Copy golden outputs
        for filename in ['references.json', 'audit.json']:
            src = os.path.join(tmp_dir, filename)
            if os.path.isfile(src):
                shutil.copy2(src, os.path.join(golden_dir, filename))
                print(f'  golden/{filename} ({os.path.getsize(src):,} bytes)')

        # Read conversion stats for manifest
        stats_path = os.path.join(tmp_dir, 'conversion_stats.json')
        stats = json.load(open(stats_path)) if os.path.isfile(stats_path) else {}

        # Read audit for gap count
        audit_path = os.path.join(tmp_dir, 'audit.json')
        audit_gaps = 0
        if os.path.isfile(audit_path):
            audit = json.load(open(audit_path))
            audit_gaps = len(audit.get('gaps', []))

    # Create manifest
    manifest = {
        'name': args.name,
        'description': args.description,
        **({'license': args.license_note} if args.license_note else {}),
        'book_id': book_id,
        'citation_style': stats.get('citation_style', 'unknown'),
        'footnote_strategy': stats.get('footnote_strategy', 'unknown'),
        'pipeline': pipeline,
        **({'stage_pdf': True} if staged_pdf else {}),
        'expected': {
            'references_count': stats.get('references_found', 0),
            'citations_linked': stats.get('citations_linked', 0),
            'citations_total': stats.get('citations_total', 0),
            'footnotes_count': stats.get('footnotes_matched', 0),
            'audit_gaps': audit_gaps,
        },
    }

    if 'max_unmatched_defs' in declared:
        manifest['expected']['max_unmatched_defs'] = declared['max_unmatched_defs']
    if 'known_debt' in declared:
        manifest['known_debt'] = declared['known_debt']
    if 'description' in declared:
        manifest['description'] = declared['description']
    if declared:
        print(f'  Kept declared: {", ".join(sorted(declared))}')

    manifest_path = os.path.join(fixture_dir, 'manifest.json')
    with open(manifest_path, 'w') as f:
        json.dump(manifest, f, indent=4, ensure_ascii=False)

    print(f'\nFixture created: {fixture_dir}')
    print(f'  Pipeline: {pipeline}')
    print(f'  References: {manifest["expected"]["references_count"]}')
    print(f'  Citations: {manifest["expected"]["citations_linked"]}/{manifest["expected"]["citations_total"]}')
    print(f'  Footnotes: {manifest["expected"]["footnotes_count"]}')
    print(f'  Strategy: {manifest["footnote_strategy"]}')
    print(f'  Style: {manifest["citation_style"]}')
    print(f'\nRun tests: python3 tests/conversion/run_regression.py')


if __name__ == '__main__':
    main()
