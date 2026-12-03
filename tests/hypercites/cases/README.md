# Hypercite case drop-folder — matcher mistakes pulled from prod

Files here (`hypercite-case-<book>-<id>.json`) are **hypercite cases** downloaded from the `/maintainer/hypercites/…` workbench: **✕ reject** downloads one after recording the verdict, **⤓ case** downloads one without a verdict. Everything here except this README is git-ignored — cases carry other people's text and are local working material.

## What a case is

One candidate citation, self-contained and replayable with no database:

- `candidate` — the stored `hypercite_candidates` row: what the matcher picked (`quote_text`), where (`match_locations`), how (`match_method`, `match_score`).
- `review` — the reviewer's answer. `expected_quote` is the quotation it SHOULD have matched (typed into "should have matched…" before rejecting); `expected_status` (`no_match` / `no_quote`, set by hand) means it should have linked NOTHING; `note` is free text. This is what PASS/FAIL is measured against.
- `citing` — the citing book's library row, the bibliography/footnote entry for `reference_id`, and the citing node.
- `detector_input` — exactly what `QuoteDetector::detect` received: the paragraph's plainText, the marker offset, every marker offset in the node, the neighbouring nodes (blockquote attribution) and the cited title.
- `cited` — the cited book's library row, title, and ALL its nodes (the question a bad match raises is "was the real quotation anywhere in here?").
- `config` — `config/hypercites.php` at export time.
- `trace` — the server's replay of the matcher at export time.

## The loop

1. `php artisan hypercite:import-cases --downloads` — sweeps `~/Downloads/hypercite-case-*.json` here, replays each, prints the trace, moves them to `ingested/`.
2. Read the trace. **Spans the detector examined** lists every quoted span in reach of the marker, kept or refused with a reason (`too_short`, `too_far_from_marker`, `owned_by_other_marker`, `title_of_cited_work`). **Locator** lists every kept reading with what the full ladder (exact → normalised → straddle → fuzzy) found for it and where. Every reading that matched is offered in the workbench's picker, each location tagged with its quote: strictly-found readings first (longest first), then fuzzy-only ones by score, each reading's best location before any second-best. Location 0 is the default `replay:` line.
3. Decide which layer is wrong. Wrong span chosen → `QuoteDetector` (`detectInline`, `spanOwner`, the title-span rule). Right span offered but not first → the reading order in `CandidateDetector::resolveQuote`. Right span, wrong place or no place → `QuoteLocator` (stages, `rank`). Thresholds → `config/hypercites.php` (try them first with `hypercite:replay --case-config` vs current).
4. Fix, then `php artisan hypercite:replay tests/hypercites/cases/ingested/<file>` until it PASSes (exit 1 while it FAILs).
5. Lock it in: copy the file back here and run `php artisan hypercite:import-cases --fixture`. It goes to `tests/Feature/Hypercites/fixtures/cases/` (run by `HyperciteCaseReplayTest`) when both books' licences allow committing them, otherwise to the git-ignored `tests/hypercites/cases-local/`, which `HyperciteCaseReplayTest` also replays on any machine that has it (absent in CI). The cited book is trimmed to the nodes that matter, but only if the trimmed copy replays to the same outcome. A fixture needs an `expected_quote` or `expected_status`, or it asserts nothing. For a case whose text can't be committed, write a SYNTHETIC fixture of the same shape (see `title-then-quote-gotha.json`).
6. Run `php artisan test tests/Feature/Hypercites` — every earlier case must still pass.
7. After deploying, put the fix onto the case itself without re-scanning the journal: **↻ re-detect** on the candidate in the workbench, or `php artisan hypercite:redetect <candidate.id>` on prod. It re-derives that one row in place, rejected or not (a row owning a minted hypercite must be reverted first). A full journal detect still leaves rejected rows alone unless the citing paragraph changed.

## Rules

- Never "fix" a case by matching something plausible: a refusal (`no_match` / no quote) is always better than a confident wrong link. A case whose right answer is "link nothing" is a valid fixture (`expected_status`).
- A rule that tells a title from a quotation must not fire on `“quote” (Author 2020)` — the most common way to attribute a quotation puts the marker right after the closing mark.
