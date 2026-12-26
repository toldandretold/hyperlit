# The import-conversion decision tree

> **The folder layout IS the tree** (Phase 2 reorg): `app/Python/ingestion/<format>/` reads each format
> into common HTML; `app/Python/digestion/<stage>/` is the shared pipeline over it; `app/Python/shared/`
> is cross-cutting. The structure is therefore GENERATED from the folders —
> [`PIPELINE_STRUCTURE.generated.md`](PIPELINE_STRUCTURE.generated.md) (by `gen_pipeline_tree.py`), and
> the per-node notes from each unit's `plain` attribute ([`pipeline_notes.json`](pipeline_notes.json) by
> `gen_pipeline_tree.py`/`gen_pipeline_notes.py`). Both are drift-gated by `unit/test_pipeline_map.py`.
> The live backend still invokes the old flat script paths via thin re-export shims (see each shim's
> header). `pipeline_map.json` remains the data the completeness gate enforces; this page is the
> hand-drawn Mermaid of the decision FLOW (gates/branches), which folders alone don't capture.

**The one meta-insight (drives diagnosis):** every **frontend's** job is to produce the **backend's
input**. `process_document.py` is *HTML-in*. So `epub` / `html` / `docx` converge straight to HTML;
`pdf` / `md` take a **markdown detour** first. The *type* each frontend detects — a PDF footnote
**layout**, an EPUB footnote **scheme**, a document **strategy** — is what drives downstream linking.

> **Corollary:** if an expected artifact (a footnote, a citation) is **absent from the frontend's
> intermediate** (`main-text.md` for PDF, `main-text.html` for EPUB), the bug is **UPSTREAM in that
> frontend**. If it's **present in the intermediate but unlinked**, the bug is **downstream in the
> backend linker**. Localize before editing.

> **The PDF frontend mechanizes that corollary** via `assess_harvest_fidelity` (the `pdf.fidelity`
> node, after the assemblers). For footnotes the "absent vs present" split is three-way, and the check
> emits which one into `assessment.json` so the vibe loop routes correctly — it compares what the OCR
> captured (`page_summary` refs/defs) against what we emitted (the markdown):
>
> | verdict | meaning | whose bug | flagged? |
> |---|---|---|---|
> | `harvest_gap` | OCR captured the defs, our assembler dropped them | ours (fix harvest) | ⚑ yes |
> | `assembly_collisions` | defs emitted but global numbers aren't unique | ours (fix numbering/offset) | ⚑ yes |
> | `fidelity_loss` | OCR itself lost the defs the body references | upstream OCR ceiling | no |
> | `clean` / `no_footnotes` / `not_applicable` | nothing to fix (or non-harvesting layout) | — | no |
>
> "Demand" is anchored on the in-text **markers** (refs), not the raw def-line count — def-shaped
> lines are inflated by numbered-list noise, so a book with 0 real footnotes can show 400 `N.` lines.
> Only the two genuinely-ours buckets raise the `confidence < 0.5` flag the vibe loop chases.
>
> **`fidelity_loss` is not a dead end — it's the bucket the pypdf resurrection targets.** Before this
> verdict gives up, three layers have already tried to claw the notes back: the `.46 This`→`[^46]`
> regex (`convert_footnotes`), `scan_footnote_mojibake` (re-OCRs garbled pages via pypdf), and the
> `assemble_markdown` pypdf fallback (refs with no def → pulled from the PDF bytes). The fidelity record
> reads their outcome (`footnote_warnings`): `pypdf_unrecovered > 0` = pypdf **also** failed →
> *confirmed* upstream; `pypdf_recovery_attempted = false` = no source PDF in this run → *untested*, the
> real import may still recover some. The pypdf layers need the actual PDF, so they only run live (and
> in the opt-in `test_pdf_recovery_real.py`, `RUN_PYPDF_RECOVERY=1`); the replay harness uses
> `pdf_path=None` for determinism, which is the blind spot that test exists to cover.

---

## The live pathway

```mermaid
flowchart TD
    IMPORT([Import a file]) --> EXT{file extension?}

    subgraph CONV["① Turn the file into a common input"]
      direction TB
      EXT -->|.epub| EPUB["epub_normalizer.py<br/>footnote SCHEME · TRANSFORM_PIPELINE → FOOTNOTE_LINK_RULES<br/>→ main-text.html"]
      EXT -->|".html / .htm"| HTMLP["ar5iv_preprocessor.py<br/>arXiv only; else raw HTML"]
      EXT -->|".docx / .doc"| DOCXP["strip_docx_metadata.py + normalize_docx_headings.py + pandoc"]
      EXT -->|".md / .zip"| MDIN(["markdown input"])

      EXT -->|.pdf| OCR["mistral_ocr.py · Mistral OCR → ocr_response.json"]
      OCR --> SIG["classify_footnotes → PDF_CLASSIFIERS<br/>signals: co-location · reset-freq · def-clustering · ref-spread"]
      SIG --> G1{"any in-text refs?"}
      G1 -.->|"no ∅"| X_NONE["none → DefaultAssembler"]
      G1 -->|yes| G2{"ref-spread ≥3 · co-loc under .2 · no Notes?"}
      G2 -->|yes| X_STEM["wackSTEMbibliographyNotes → WackStemAssembler<br/>post: wrap numbered citations + definitions"]
      G2 -->|no| G3{"co-loc over .4 · resets under .1 · maxref over 10?<br/>(or co-loc over .5 · resets over .4)"}
      G3 -->|yes| X_PB["page_bottom → PageBottomAssembler<br/>per-page: renumber + split body from defs<br/>post: rejoin body + append definitions"]
      G3 -->|no| G4{"Notes header · or resets · co-loc under .3?"}
      G4 -->|yes| X_CH["chapter_endnotes → ChapterEndnotesAssembler<br/>setup: per-chapter offsets + notes transitions<br/>per-page: convert + apply offset · post: fix + rejoin"]
      G4 -->|no| G5{"co-loc under .15 · def-clustering under .1?"}
      G5 -->|yes| X_DOC["document_endnotes → DocumentEndnotesAssembler<br/>per-page: convert bracket refs · post: fix + rejoin"]
      G5 -.->|"no ✗"| X_UNK["unknown → DefaultAssembler<br/>post: normalize refs/defs + rejoin"]

      X_NONE --> REC1
      X_STEM --> REC1
      X_PB --> REC1
      X_CH --> REC1
      X_DOC --> REC1
      X_UNK --> REC1
      subgraph RECOV["footnote RECOVERY — resurrect mangled/missed notes (test_footnote_recovery.py + test_pdf_recovery_real.py)"]
        direction TB
        REC1["①markers · normalize_all_footnote_refs<br/>superscript / $^5$ / [N] / bare .46 → [^N]<br/>sequence-validated · NO pdf"]
        REC2["②mojibake defs · scan_footnote_mojibake<br/>re-OCR garbled def pages via pypdf · NEEDS pdf<br/>(runs pre-assembly) → footnote_warnings"]
        REC3["③missing defs · recover_missing_defs<br/>ref with no def → pull from pypdf · NEEDS pdf<br/>matcher = pure logic · rejects mojibake"]
        REC1 --> REC2 --> REC3
      end
      REC3 --> FID{"harvest-fidelity check<br/>assess_harvest_fidelity · whose bug is it?<br/>reads footnote_warnings → assessment.json"}
      FID -.->|"clean · no_footnotes · not_applicable"| PDFMD
      FID -->|"harvest_gap ⚑ · assembly_collisions ⚑ (OUR bug → vibe loop)"| PDFMD
      FID -.->|"fidelity_loss (only CONFIRMED once ② ③ pypdf also failed)"| PDFMD
      PDFMD(["main-text.md"]) --> M2H["simple_md_to_html.py"]
      MDIN --> M2H
    end

    EPUB -->|main-text.html| BIB
    M2H -->|intermediate.html| BIB
    HTMLP -->|html| BIB
    DOCXP -->|html| BIB

    subgraph CORE["② Shared processing — process_document.py · DOC_PASSES"]
      direction TB
      BIB["parse HTML · is_stem? · extract_bibliography · bibliography.py"]
      BIB --> STRAT{"choose strategy · STRATEGY_RULES<br/>analyze_document_structure"}
      STRAT -->|"sequential · whole_document · sectioned"| EXFN["extract footnote definitions<br/>footnotes.py + detect_footnote_sections"]
      STRAT -.->|"no_footnotes ✗ · pre_processed ∅"| EXFN
      EXFN --> GUARD{"is the numbering linkable?<br/>_footnote_numbering_is_linkable"}
      GUARD -.->|"no ∅ — extract notes, emit NO links"| EMIT
      GUARD -->|yes| LINK["link citations · CITATION_LINK_RULES<br/>link footnote markers → defs · MARKER_LINK_RULES"]
      LINK --> AUDIT["compute_footnote_audit — the verdict · audit.py"]
      AUDIT --> EMIT["nodes.jsonl · footnotes.jsonl · references.json<br/>audit.json · conversion_stats.json · assessment.json"]
    end
```

## The tree (ASCII, with dead-ends ✗ and no-ops ∅)

```
IMPORT ─ by file extension  (ProcessDocumentImportJob match)
├─ FRONTEND  (normalize → the backend's input; DETECT a "type")
│  ├─ EPUB  epub_normalizer.py        GOAL → main-text.html  (HTML of a footnote SCHEME)
│  │     orchestrator + TRANSFORM_PIPELINE; EpubTransform base in epub_base.py leaf; phase classes
│  │     split into siblings (folders mirror the tree): unzip+combine (epub_normalizer) →
│  │     structuralNormalisation.py → headingMatching.py → footnoteMatching.py → bibliographyDetection.py
│  │     → finalNormalisation.py
│  │     styleProfiler.py (zero-import leaf): the CSS "universal key" — parses the stylesheet into per-class
│  │     typographic fingerprints + toc.ncx (TocIndex); feeds StyleHeadingDetector + StyledSuperscript-
│  │     FootnoteDetector to recover headings/footnotes from OBFUSCATED (cooked) EPUBs by appearance
│  │     TRANSFORM_PIPELINE: structural-normalise → heading-detect → footnote-detect
│  │       {epub3_semantic|aria_role|class_pattern|anchor_heading|notes_class|
│  │        endnote_characters|table|heuristic | pre_processed ∅ | none ✗}  → FOOTNOTE_LINK_RULES
│  ├─ PDF   mistral_ocr.py             GOAL → main-text.md   (MARKDOWN of a footnote LAYOUT)
│  │     orchestrator + re-exports; phase classes split into siblings (folders mirror the tree):
│  │     pdf_shared.py (bases + helpers leaf) · ocrFetch.py · classification.py · assembly.py · recovery.py
│  │     quote_geometry.py (zero-import leaf): GEOMETRIC blockquotes — per-line indentation read from the
│  │       source PDF (pypdf visitor) and aligned back to the markdown; catches indentation-only quotes the
│  │       typographic heuristics can't see; inert without a PDF (fixture replays)
│  │     heading_geometry.py (zero-import leaf): GEOMETRIC headings — per-line TYPE STYLE (font+size) read
│  │       from the source PDF and aligned back to the markdown; promotes the headings the OCR left as plain
│  │       paragraphs and restores the printed section NUMBERS it dropped, using only styles this document
│  │       already marks as headings; cached to heading_geometry.json, inert without a PDF
│  │     ingestion/heading_outline_lint.py (shared): judges the heading OUTLINE (the reader's ToC) —
│  │       printed-Contents checks (chapters/parts present, in order, at consistent levels, not flat) +
│  │       structure checks (level skips, page-number/chrome/running-head headings, numeral siblings);
│  │       the regression suite's ratcheted `headings` comparator; assembly reuses numeral_runs()
│  │     link_checks.py: POST-ASSEMBLY checks against the PDF's own text that no count can make — a marker
│  │       that opens a different note than the PDF prints for it, a marker far from its note, markers out
│  │       of sequence, page text that never reached the document; writes footnote_meta.json `integrity`
│  │       (read by the conversion lint), changes nothing, inert without a PDF
│  │     page_repair.py: PAGES THE OCR STOPPED SHORT ON — each OCR page checked against the PDF's own text
│  │       layer; a skipped run (the note block under the rule, mostly) is located on the page, that band
│  │       cropped and re-read, and only the text the layer witnesses as missing is spliced back; before
│  │       classification; cached to ocr_repairs.json, cache-only with no API key, inert without a PDF
│  │     audit_lost_text.py: read-only CLI (`conversion:audit-lost-text`) — stored PDF books' missing text,
│  │       OCR-skipped vs converter-lost
│  │     OCR→ocr_response.json ∅replay · PDF_CLASSIFIERS {none|page_bottom|chapter_endnotes|
│  │       document_endnotes|wackSTEMbibliographyNotes | unknown ✗} · renumber[cond] · segments ·
│  │       PDF_ASSEMBLERS(per layout) ·
│  │       RECOVERY ①markers normalize_all_footnote_refs (no pdf) · ②mojibake scan_footnote_mojibake
│  │         (pypdf, needs pdf) · ③missing-def recover_missing_defs (pypdf, needs pdf) ·
│  │       assess_harvest_fidelity {clean|harvest_gap⚑|assembly_collisions⚑|fidelity_loss|
│  │         not_applicable | no_footnotes ∅}  →assessment.json  → simple_md_to_html.py
│  │     [tests: test_footnote_recovery.py · test_pdf_recovery_real.py(opt-in) · test_harvest_fidelity.py]
│  ├─ MD    simple_md_to_html.py → intermediate.html
│  ├─ HTML  ar5iv_preprocessor.py (arXiv only, else raw) → html
│  └─ DOCX  strip_docx_metadata.py · normalize_docx_headings.py (outlineLvl → "heading N",
│           else pandoc emits NO headings at all) + pandoc --wrap=none → html
└─ BACKEND  process_document.py (DOC_PASSES, the orchestrator) · _doc_shared.py (shared helpers)  GOAL → nodes + footnotes + references + audit + assessment
   ├─ LOAD     load.py — LoadDocument(+footnote_meta→is_stem) · SafariRtlFix · RepairHeadingOutline (heading_outline.py: empty / paragraph-in-heading / missed numbered heading / level gaps) · SplitBibliographyParagraphs · [STEM wackSTEM branch]
   ├─ EXTRACT  bibliography.py(extract_bibliography) · grobid_client.py (opt-in GROBID reference
   │           segmentation: env GROBID_URL + source PDF → ML path, regex fallback)
   │           · strategy.py(analyze_document_structure →
   │           STRATEGY_RULES {sequential|whole_document|sectioned | no_footnotes ✗ | pre_processed ∅})
   │           · footnotes.py + strategy.py(detect_footnote_sections)
   │           · _footnote_numbering_is_linkable  [GUARD → extract-but-DON'T-link ∅]
   │           [DocPasses: bib_passes.py · strategy_pass.py · footnote_passes.py]
   ├─ LINK     citations.py→CITATION_LINK_RULES · footnotes.py→MARKER_LINK_RULES
   │           PreLinkedAnchorConverter runs FIRST and is the whole story for a publisher file:
   │             a real EPUB/HTML arrives already cited (<a epub:type=biblioref href=#CIT0061>),
   │             resolved to our entry ids THROUGH THE DOM (the href is the publisher's id, never
   │             one of our generated keys) — counted into citations_total/linked via `stats`
   │           [DocPasses: citation_pass.py · footnote_link_pass.py]
   ├─ MD-SRC   digestion/markdownSource/markdown_source_passes.py — ONLY with --markdown-source (a
   │           user's own .md; the OCR lane never passes it): StripObsidianBlockIds (before the
   │           bibliography is read) · ResolveVaultCitationLinks (block links + titled links →
   │           the entry's id, before LINK) · RemoveMarkdownFootnoteDefinitions (after AUDIT:
   │           a linked `[^n]:` definition leaves the body — it is markup, not a printed note)
   ├─ AUDIT    audit.py(compute_footnote_audit → verdict)  [DocPass: audit_pass.py]
   └─ FINAL    finalize.py — structural_coverage (flag) · strip_styling_spans (no spans in DB) ·
               GenerateNodeChunks (flatten_grouping_wrappers FIRST: one node per direct child, so
                 <article>/<section> wrappers are unwrapped and loose inline runs get a <p> —
                 without it a publisher EPUB is 2 nodes of ~60k chars) ·
               footnote_display_numbers.py (footnote numbers stored in REFERENCE order — the reader's
                 rule, parity with footnoteCache.ts + FootnoteDisplayNumbers.php) ·
               sanitize.py → *.jsonl / references.json
               └─ SourceFidelityPass (digestion/finalAudit/source_fidelity.py) — only where the EPUB
                  normaliser left source_witness.json (the marxists.org lane): reads the written
                  nodes back against the source pages → source_fidelity.json for the conversion lint
```

## Per-pathway goal (what each frontend produces, and the type it detects)

- **epub** — `epub_normalizer.py`, invoked by `EpubProcessor.php:173` → `main-text.html`; detects footnote **scheme** (`TRANSFORM_PIPELINE`).
- **pdf** — `mistral_ocr.py` → `simple_md_to_html.py`, invoked by `PdfProcessor.php:61` → `main-text.md` → html; detects footnote **layout** (`PDF_CLASSIFIERS`).
- **md / zip** — `simple_md_to_html.py`, invoked by `MarkdownProcessor.php:95` → `intermediate.html`; its markers select the sequential strategy.
- **html** — `ar5iv_preprocessor.py` (conditional), invoked by `HtmlProcessor.php:75` → normalised html; distinguishes ar5iv/LaTeXML from raw.
- **marxists.org** — `ingestion/marxists/stitch.py`, invoked by `MarxistsStitcher.php` (from `StitchMarxistsWorkJob`) → `original.epub`, which then enters the **epub** pathway unchanged. It crawls ONE work's pages and rewrites the site's note shapes into the `sup.enote` scheme the EPUB detectors already know; it detects no type of its own. See `docs/marxists-import.md`.
- **docx** — `strip_docx_metadata.py` + `normalize_docx_headings.py` + `pandoc --wrap=none`, invoked by `PandocConversionJob.php:45` → html; detects no type of its own. Both python steps are non-fatal repairs of what pandoc cannot see: `w:outlineLvl` heading levels (pandoc reads the style NAME only) and pandoc's own ~72-column hard wrap (which made one reference entry look like a crammed multi-entry `<p>`).
- **(all)** — `process_document.py`, invoked by the 4 processors → nodes/footnotes/references; selects the **strategy** (`STRATEGY_RULES`).

## Decision registries (the open/closed extension points — `op:register` targets)

| registry | file | band | of |
|---|---|---|---|
| `TRANSFORM_PIPELINE` | `epub_normalizer.py` | frontend | EpubTransform footnote/structure detectors |
| `PDF_CLASSIFIERS` | `mistral_ocr.py` | frontend | PdfClassifier (footnote layout) |
| `PDF_ASSEMBLERS` | `mistral_ocr.py` | frontend | FootnoteAssembler (per layout) |
| `DOC_PASSES` | `process_document.py` | backend | DocPass (ordered backend passes) |
| `STRATEGY_RULES` | `conversion/strategy.py` | backend | StrategyRule (strategy decision) |
| `CITATION_LINK_RULES` | `conversion/citation_link_rules.py` | backend | LinkRule (citation linking) |
| `MARKER_LINK_RULES` | `conversion/footnote_link_rules.py` | backend | LinkRule (in-text marker linking) |
| `FOOTNOTE_LINK_RULES` | `conversion/footnote_link_rules.py` | backend/frontend | LinkRule (epub footnote linking) |

## Shared libraries (cross-cutting, every backend stage)

`conversion/refkeys.py` (citation keys) · `conversion/sanitize.py` (HTML/URL sanitise) ·
`conversion/fnids.py` (the ONE footnote-element-id generator — unique by construction) ·
`conversion/assessment.py` (the decision trace → `assessment.json`) ·
`conversion/pipeline_base.py` (`DocPass`) · `conversion/link_base.py` (`LinkRule`) ·
`shared/mojibake.py` (UTF-8 read as cp1252 → repaired; the marxists.org stitcher and EPUB normaliser) ·
`shared/site_furniture.py` (a stitched page's "Next chapter | Contents" lines — removed by the EPUB normaliser, skipped by the source-fidelity witness).

---

## Appendix — modules NOT in the live import pathway (accounted for, flagged)

The completeness gate forces these to be classified too. They are the "dead ends" of the *codebase*.

### Other subsystems (live, but not import-conversion)
- The **vibe self-improving loop** — the `vibeConverter/` package (invoked by `VibeConversionJob.php` via
  the `vibe_convert.py` shim, not by an import). One file per stage:
  `runtime.py` (zero-import leaf: constants + mutable run state) → `artifacts.py` (read artifacts) →
  `diagnosis.py` (flag problem forks) → `routing.py` (which modules to send + issue narration) →
  `samplers.py` (marker/def/ref evidence) → `prompt.py` (assemble the prompt) → `propose.py` (LLM call) →
  `patch.py` (AST patch engine) → `sandbox.py` (throwaway copy + re-convert) → `gate.py` (accept/reject) →
  `report.py` (persist + GitHub issue) → `loop.py` (bounded-retry orchestrator) → `apply.py` (apply +
  regenerate) → `cli.py` (CLI entry). Plus `vibe_aider.py` · `vibe_aider_gate.py` (the aider edit-gen
  engine) and `conversion/fix_categories.py` (the fix taxonomy).
- `footnote-jason.py` — the **footnotes-refresh** endpoint (`FootnotesController.php:50`).

### Legacy / superseded (still on disk — deletion candidates)
- `html_footnote_processor.py`, `preprocess_html.py` — the old HTML path; **superseded by
  `process_document.py`** (the "legacy pair" comment, `HtmlProcessor.php:106-116`).
- `epub_processor.py` — superseded by `epub_normalizer.py` (only named in a stale comment).
- `process_footnotes.py` ("STANDALONE") · `process_references.py` ("DEFINITIVE VERSION") — standalone
  pre-decomposition versions of `conversion/footnotes.py` / `conversion/bibliography.py`.

### Dead orphans (no references anywhere — deletion candidates)
- `extract_text.py` (hardcodes `king2019imperialism.pdf`) · `normalize_headings.py` · `resume.py`
  (a markdown→pdf PoC; `convert_markdown_to_pdf` is never called).

> Removing the 8 legacy/dead modules would de-clutter `app/Python` and stop them confusing the vibe
> loop's `code_ref` routing — a candidate follow-up, tracked here so they're never mistaken for live.
