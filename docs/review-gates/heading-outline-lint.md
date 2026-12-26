# A converted book's heading OUTLINE is judged, not just snapshotted

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**A converted book's heading OUTLINE is judged, not just snapshotted** → the regression suite's `headings` comparator (`app/Python/ingestion/heading_outline_lint.py`) checks every fixture's ToC against its printed Contents — or, for an EPUB, its own `toc.ncx` nesting — (chapters/parts present, in order, at consistent levels, not flat) and for structural defects (empty headings, level skips, page-number / chrome / running-head headings, untitled-numeral siblings at different levels). Every lane is judged: epub/docx/html/md outlines are read from `nodes.jsonl`, since only PDF writes a `main-text.md`. It is a RATCHET: each fixture's counts live in `expected.heading_lint`; a rise fails, a fall asks you to lower it (`--update-heading-baseline`). The golden alone certified a completely flat ToC (the-wealth-of-networks, 2026-12-04). When a conversion change moves headings, run `--heading-report` and read the changed outlines before accepting goldens. *Guardrails (pytest + regression, not vitest):* `tests/conversion/unit/test_heading_outline_lint.py` + the `headings` comparator in `tests/conversion/run_regression.py`. Details: `tests/conversion/README.md` §"Heading-outline lint".
