# Pipeline structure — GENERATED from the folders

> Built by `gen_pipeline_tree.py` from the actual `app/Python/{ingestion,digestion,shared}/`
> tree + the decision registries in each module. Do NOT hand-edit — re-run the generator. A
> no-drift test pins it. (57 per-unit `plain` notes feed the LLM report + the viewer.)

## ingestion/ — read each input format → the common HTML (one folder per format)
```
heading_outline_lint.py — Heading-outline lint: is a converted book's heading HIERARCHY (the reader's ToC) right?…
epub/
  bibliographyDetection.py — Phase 3 — bibliography section DETECTION (finds the references/bibliography section in t…
  epub_base.py — Zero-import leaf — the EpubTransform base class ONLY
  epub_normalizer.py — EPUB ingestion orchestrator — runs TRANSFORM_PIPELINE to turn an .epub into main-text.html  · registries: TRANSFORM_PIPELINE
  finalNormalisation.py — Phase 4 — final normalisation
  footnoteMatching.py — Phase 2 — footnote matching
  headingMatching.py — Phase 1 — heading matching
  structuralNormalisation.py — Phase 1 — structural normalisation
  styleProfiler.py — Phase ① helper — the "universal key" for cooked EPUBs: read the CSS and classify element…
html/
  ar5iv_preprocessor.py — ar5iv → Hyperlit preprocessor
markdown_and_pdf_to_html/
  simple_md_to_html.py — Really simple Markdown to HTML converter that treats footnotes as plain text
marxists/
  stitch.py — marxists.org: ONE work, shattered over many pages -> ONE EPUB the existing epub pipeline…
pdf/
  assembly.py — Phase ② — assemble the markdown per layout  · registries: PDF_ASSEMBLERS
  audit_lost_text.py — Read-only audit: which converted PDF books are missing text their PDF prints, and why
  classification.py — Phase ① — decide the PDF footnote LAYOUT  · registries: PDF_CLASSIFIERS
  heading_geometry.py — Phase ② — HEADING GEOMETRY: the PDF's own type styles as the universal key for the secti…
  link_checks.py — Checks a count cannot make: does each marker open the note the PDF prints for it, and di…
  mistral_ocr.py — Convert a PDF to markdown using Mistral OCR
  ocrFetch.py — Phase ⓪ — Mistral OCR acquisition: fetch the OCR JSON (chunking PDFs over the 50MB API l…
  page_repair.py — Pages the OCR stopped short on — found against the PDF's own text layer, and re-read
  pdf_shared.py — Zero-import leaf — shared PDF substrate: superscript map, the OCR/text-normalisation hel…
  quote_geometry.py — GEOMETRIC blockquote detection from the source PDF — the layout truth Mistral throws away
  recovery.py — Phase ③ — footnote RECOVERY + fidelity: resurrect mangled/missed notes from the PDF byte…
word/
  normalize_docx_headings.py — Give pandoc the headings a DOCX already declares
  strip_docx_metadata.py — Strip metadata from DOCX files for privacy and security
```

## digestion/ — the shared pipeline over that HTML: extract → link → audit → emit
```
_doc_shared.py — Zero-orchestrator-import leaf: small helpers shared by the digestion DocPasses, kept OUT…
process_document.py — Digestion orchestrator — runs the DOC_PASSES pipeline over the ingested HTML  · registries: DOC_PASSES
bibliographyExtraction/
  bib_passes.py — Digestion — BIBLIOGRAPHY-extraction DocPasses (the STEM numeric-ref branch + the standar…
  bibliography.py — Bibliography / reference-list extraction (PASS 1A)
  grobid_client.py — GROBID client for bibliography extraction — the ML-backed alternative to the regex refer…
citationLinking/
  citation_link_rules.py — Citation linking as an ordered `LinkRule` registry (Decomposition C of the LINKING-layer…  · registries: CITATION_LINK_RULES
  citation_pass.py — Digestion — citation-LINKING DocPass (wrap (Author Year)/[Author Year] against the bibli…
  citations.py — Citation linking: wrap in-text references like (Author 2009) / [Author 2009] in <a class…
finalAudit/
  audit.py — Footnote-linking audit: detect gaps, duplicates, and unmatched refs/defs
  audit_pass.py — Digestion — AUDIT DocPass (validate footnote linking; write audit.json + conversion_stat…
  source_fidelity.py — Is the converted book what its SOURCE says? For a born-digital source we hold page by pa…
finalize/
  finalize.py — Digestion — FINAL stage
  footnote_display_numbers.py — The importer's copy of the browser's footnote display-number rule
footnoteExtraction/
  footnote_passes.py — Digestion — footnote-EXTRACTION DocPasses (whole-document / sectioned strategies + map f…
  footnotes.py — Footnote extraction by strategy (whole-document and sequential)
footnoteLinking/
  footnote_link_pass.py — Digestion — footnote-LINKING DocPass (link markers to definitions via MARKER_LINK_RULES)
  footnote_link_rules.py — EPUB footnote LINKING as an ordered registry of LinkRule units (was the monolithic `Foot…  · registries: FOOTNOTE_LINK_RULES, MARKER_LINK_RULES
load/
  heading_outline.py — Repair the heading OUTLINE every HTML-borne book shares (docx, epub, html, md — and pdf,…
  load.py — Digestion — LOAD / input prep (the first DocPasses)
markdownSource/
  markdown_source_passes.py — Digestion — passes that run ONLY for a user's own Markdown file (`--markdown-source`)
strategySelection/
  strategy.py — Footnote-strategy selection + the numbering-linkability guard + bibliography-heading det…  · registries: STRATEGY_RULES
  strategy_pass.py — Digestion — footnote-STRATEGY-selection DocPass (analyze structure -> STRATEGY_RULES; se…
```

## shared/ — cross-cutting helpers used by both ingestion and digestion
```
assessment.py — The conversion decision-trace collector
fnids.py — The ONE generator for footnote element ids — collision-proof by construction
link_base.py — Shared base for the LINKING-stage rule registries
mojibake.py — Undo UTF-8 text that was read as cp1252 ("mojibake"): "Kolâ€™man" -> "Kol’man", "AnnÃ¤he…
pipeline_base.py — Shared base for the ORCHESTRATION-stage pass registry
refkeys.py — Citation reference-key generation + bibliography-entry detection
sanitize.py — HTML sanitization + inner-HTML extraction
site_furniture.py — Website furniture a stitched source carries that is not the work: navigation lines
```
