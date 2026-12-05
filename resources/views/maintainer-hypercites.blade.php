<!DOCTYPE html>
{{-- hx-root gives <html> a definite height: the three-pane grid is sized in
     percent, and without it the panes grow to the whole candidate list (the
     same descendant-selector trap the journal-import console hit). --}}
@php($isDetail = (bool) ($journalSlug || $shelfId))
{{-- $owner is set ONLY by ShelfWorkbench\HyperciteController (/a/{slug}/hypercites): the
     shelf owner's view of this same page. It removes the operator-only controls
     (auto-approve, bulk import, the /maintainer nav) and points the script at the
     owner API. Removed server-side, not hidden — an owner must not be shown a control
     whose endpoint does not exist for them. --}}
@php($owner = $owner ?? null)
<html lang="en" class="hx-root{{ $isDetail ? ' hx-root-detail' : '' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hypercites — Hyperlit</title>
    <meta name="robots" content="noindex">
    @vite(['resources/css/pages/maintainer-hypercites.css'])
</head>
<body class="{{ $isDetail ? 'hx-detail' : 'hx-index' }}">
    @include('partials.maintainer-theme')

    <header class="hx-header">
        <h1 id="hx-title">Hypercites</h1>
        <span class="hx-header-sub" id="hx-journal-meta"></span>

        @if ($isDetail)
        <div class="hx-journal-actions">
            <button type="button" id="hx-detect"
                    title="Walk this collection's citation graph: find citations of works we hold, detect quotes, and try to locate each quote in the cited text. Free — no publisher is contacted.">⌕ detect candidates</button>
            @if (! $owner)
            <label class="hx-auto-approve" title="Also mint every candidate the auto-approve policy clears: exact verbatim match, single occurrence, real quote length. Off by default — the point of this page is that you review first.">
                <input type="checkbox" id="hx-auto-approve"> auto-approve exact
            </label>
            @endif
            <span class="hx-actions-status" id="hx-run-status" role="status" aria-live="polite"></span>
        </div>

        <nav class="hx-tabs" role="tablist">
            <button type="button" id="hx-tab-candidates" class="hx-tab hx-tab-active" role="tab" aria-selected="true">candidates</button>
            <button type="button" id="hx-tab-mostcited" class="hx-tab" role="tab" aria-selected="false">most cited</button>
        </nav>
        @endif

        <nav class="hx-header-nav">
            @if ($owner)
            <a href="{{ $owner['archiveUrl'] }}">&larr; back to the library</a>
            @elseif ($isDetail)
            <a href="/maintainer/hypercites">&larr; all collections</a>
            @if ($journalSlug)
            <a id="hx-journal-import-link" href="/maintainer/journal-import/{{ $journalSlug }}">journal import →</a>
            @endif
            @else
            <a href="/maintainer/journal-import">journal import →</a>
            <a href="/maintainer/citations">citations →</a>
            <a href="/maintainer/conversion">conversions →</a>
            @endif
            @if (! $owner)
            <a href="/maintainer" title="Every workbench">all workbenches</a>
            @endif
        </nav>
        <button type="button" id="hx-help-toggle" aria-expanded="false" aria-controls="hx-help-panel" title="How this works">?</button>
    </header>

    @if (! $isDetail)
    {{-- INDEX: pick a collection — a journal, or a public shelf. --}}
    <main class="hx-index-main">
        <h3 class="hx-group-title">journals</h3>
        <div id="hx-journals-list" role="list"></div>
        <p class="hx-empty" id="hx-journals-empty" hidden>No journals in the registry yet —
            run <code>journal:sync-registry</code>, then import articles on
            <a href="/maintainer/journal-import">/maintainer/journal-import</a>.</p>
        <h3 class="hx-group-title">public shelves</h3>
        <div id="hx-shelves-list" role="list"></div>
        <p class="hx-empty" id="hx-shelves-empty" hidden>No public shelves yet.</p>
    </main>
    @else
    {{-- DETAIL: candidate list drives two REAL readers — the article that cites
         (left pane) and the article that is cited (right pane). --}}
    <div class="hx-columns" id="hx-columns">
        <aside class="hx-list" id="hx-list">
            {{-- Candidates tab --}}
            <div id="hx-candidates-tab">
                <div class="hx-list-head">
                    <span id="hx-count">…</span>
                    <button type="button" id="hx-batch-approve" hidden
                            title="Approve every listed candidate the policy clears (exact match, single occurrence, real quote). The server re-checks each one.">✓ approve listed</button>
                </div>
                <div class="hx-filters" id="hx-filters">
                    <select id="hx-filter-status" aria-label="Filter by status">
                        <option value="">all statuses</option>
                        <option value="matched" selected>matched</option>
                        <option value="pending">pending (no quote)</option>
                        <option value="no_match">quote not found</option>
                        <option value="applied">applied</option>
                        <option value="rejected">rejected</option>
                        <option value="failed">failed</option>
                    </select>
                    <select id="hx-filter-method" aria-label="Filter by match method">
                        <option value="">any method</option>
                        <option value="exact">exact</option>
                        <option value="normalized">normalized</option>
                        <option value="fts_fuzzy">fuzzy</option>
                    </select>
                    <label class="hx-chk"><input type="checkbox" id="hx-filter-internal"
                        title="Only citations of works that are ALSO in this collection"> internal only</label>
                </div>
                <div id="hx-candidates-list" role="list"></div>
                <p class="hx-empty" id="hx-candidates-empty" hidden>No candidates yet — press
                    <strong>⌕ detect candidates</strong> above. It scans every imported article's
                    citations against the works we hold. Free.</p>

                {{-- The permanent record: every applied hypercite of this collection,
                     independent of the working filter above — approving means the
                     result OUTLIVES the review session. Click to review / revert. --}}
                <div class="hx-applied" id="hx-applied-section" hidden>
                    <h3 class="hx-group-title">✓ applied hypercites (<span id="hx-applied-count">0</span>)</h3>
                    <div id="hx-applied-list" role="list"></div>
                </div>
            </div>

            {{-- Most-cited tab --}}
            <div id="hx-mostcited-tab" hidden>
                <div class="hx-list-head">
                    <span id="hx-mostcited-count">…</span>
                    <button type="button" id="hx-check-all" class="hx-import-btn"
                        title="An index (OpenAlex) lists these as open access. This asks the publisher's registry deposit, and opens the repository copies, to see which really are — one at a time.">check claimed-open</button>
                    @if (! $owner)
                    <span class="hx-mc-bulk">
                        <select id="hx-bulk-limit" title="How many of the importable works to attempt in one run">
                            <option value="5" selected>next 5</option>
                            <option value="25">next 25</option>
                            <option value="100">next 100</option>
                            <option value="0">all listed</option>
                        </select>
                        <button type="button" id="hx-import-all"
                            title="Import the most-cited external OA works in one run, collected onto a public 'Cited by:' shelf for assessment. PDF fetch + OCR is charged to you.">⇩ import all OA</button>
                    </span>
                    @endif
                </div>
                <div class="hx-list-head">
                    <span class="hx-actions-status" id="hx-mc-status" role="status" aria-live="polite"></span>
                    <a id="hx-assess-link" hidden>assess imports →</a>
                </div>
                <p class="hx-mostcited-note">Counts come from resolved bibliographies — run a
                    detect first or they undercount. <strong>⇩ import</strong> fetches an external
                    OA work so the next detect can match quotes against it.</p>
                <div class="hx-group-head">
                    <h3 class="hx-group-title">external works</h3>
                    @if ($owner)
                    <button type="button" id="hx-download-all" class="hx-import-btn" disabled
                        title="Import every work below that is confirmed open, one after another. A PDF copy needs OCR, which is charged to you. Run 'check claimed-open' first to confirm more of them.">⇩ download all</button>
                    <label class="hx-chk" title="Imported works also go onto this shelf (as well as your 'Imported works' shelf). Applies to the single import buttons too.">
                        <input type="checkbox" id="hx-to-shelf" checked> add to this shelf</label>
                    @endif
                </div>
                <div id="hx-external-list" role="list"></div>
                <h3 class="hx-group-title">this journal's own articles</h3>
                <div id="hx-internal-list" role="list"></div>
            </div>

            {{-- Selected candidate: the evidence + the verdict buttons. --}}
            <div class="hx-selected" id="hx-selected" hidden>
                <div class="hx-selected-meta" id="hx-selected-meta"></div>
                <blockquote class="hx-selected-quote" id="hx-selected-quote"></blockquote>
                @unless ($owner)
                {{-- Why it's wrong, for the case file ✕ reject downloads. Optional: the
                     expected quote is the case's right answer (`hypercite:replay` PASS/FAIL),
                     and both are stored on the row as labelled data. --}}
                <div class="hx-reject-why">
                    <input type="text" id="hx-expected-quote" autocomplete="off" placeholder="should have matched… (optional)" aria-label="Quotation this citation should have matched (optional)">
                    <input type="text" id="hx-reject-note" autocomplete="off" placeholder="note (optional)" aria-label="Why this candidate is wrong (optional)">
                </div>
                @endunless
                <div class="hx-selected-actions">
                    {{-- Occurrence picker. A quote can appear many times in the
                         cited work and only a human can say which one the
                         citing author meant; the ranked default is the body
                         occurrence, not the title block it used to land on.
                         Hidden unless there is a choice to make. --}}
                    <span class="hx-occurrence" id="hx-occurrence" hidden>
                        <button type="button" class="hx-occ-btn" id="hx-occ-prev" aria-label="Previous occurrence">↑</button>
                        <span class="hx-occ-count" id="hx-occ-count" role="status" aria-live="polite"></span>
                        <button type="button" class="hx-occ-btn" id="hx-occ-next" aria-label="Next occurrence">↓</button>
                    </span>
                    <button type="button" id="hx-approve" title="Mint the hypercite: the quoted passage in the cited article becomes the target, and a ↗ appears after the citation marker in the citing article.">✓ hypercite</button>
                    <button type="button" id="hx-reject" title="Not a valid link — recorded, and kept as labeled data for the auto-approve policy.@unless ($owner) Downloads the matching case (php artisan hypercite:import-cases --downloads).@endunless">✕ reject</button>
                    @unless ($owner)
                    <button type="button" id="hx-redetect" title="Re-run today's matcher on THIS citation only and update it in place — gets a matcher fix onto this case without re-scanning the journal. Re-derives a rejected row too; an applied one must be reverted first.">↻ re-detect</button>
                    <button type="button" id="hx-case" title="Download this candidate's matching case without a verdict — for a wrong LOCATION, or a good match worth keeping as a fixture. php artisan hypercite:import-cases --downloads">⤓ case</button>
                    @endunless
                    <button type="button" id="hx-revert" hidden title="Undo this hypercite: the ↗ is removed from the citing article and the link deleted; the candidate returns to matched for re-review.">↩ revert</button>
                    <span class="hx-actions-status" id="hx-selected-status" role="status" aria-live="polite"></span>
                </div>
            </div>
        </aside>

        <div class="hx-col-resizer" data-resize="list" role="separator" aria-orientation="vertical" tabindex="0"
             aria-label="Resize the list column" title="Drag to resize · double-click to reset"></div>

        <section class="hx-pane">
            <div class="hx-pane-label" id="hx-citing-label">citing article</div>
            <iframe id="hx-citing" title="Citing article" src="about:blank"></iframe>
            <div class="hx-pane-placeholder" id="hx-citing-placeholder">select a candidate</div>
        </section>

        <div class="hx-col-resizer" data-resize="citing" role="separator" aria-orientation="vertical" tabindex="0"
             aria-label="Resize the citing and cited readers" title="Drag to resize · double-click to reset"></div>

        <section class="hx-pane">
            <div class="hx-pane-label" id="hx-cited-label">cited article</div>
            <iframe id="hx-cited" title="Cited article" src="about:blank"></iframe>
            <div class="hx-pane-placeholder" id="hx-cited-placeholder">select a candidate</div>
        </section>
    </div>
    @endif

    {{-- What a detect run is DOING, while it does it — the same panel the import console grew for
         the same reason, and this run is the longer of the two: a first pass over a journal runs a
         bibliography scan (LLM + external lookups, minutes per article) for every book, then walks
         every citation in it. All of that used to arrive as one sentence in the header strip with
         no denominator, so a four-hour run looked identical to a dead queue worker.

         Bottom-RIGHT and fixed, because the candidate list scrolls and progress you have to scroll
         to find is progress you stop trusting. Not a modal: it reports, it never blocks, it takes
         no focus, and it survives a reload because the poll is re-attached from `active_run`. --}}
    <div class="hx-run-panel" id="hx-run-panel" hidden>
        <div class="hx-run-head">
            <strong id="hx-run-title"></strong>
            <button type="button" id="hx-run-close" aria-label="Close run progress" hidden>✕</button>
        </div>
        <div class="hx-run-bar"><div class="hx-run-bar-fill" id="hx-run-bar-fill"></div></div>
        {{-- The live region is this line ALONE, not the panel: announcing the whole panel every
             2.5s poll would re-read the bar and the tallies on every tick. The count plus the book
             in hand is the sentence worth hearing. --}}
        <div class="hx-run-line" role="status" aria-live="polite">
            <span class="hx-run-count" id="hx-run-count"></span>
            <span class="hx-run-current" id="hx-run-current"></span>
        </div>
        <div class="hx-run-tallies" id="hx-run-tallies"></div>
        <div class="hx-run-note" id="hx-run-note" hidden></div>
    </div>

    <div class="hx-help-panel" id="hx-help-panel" hidden>
        <h2>Reading this page <button type="button" id="hx-help-close" aria-label="Close help">✕</button></h2>
        <ol>
            <li><strong>⌕ detect candidates</strong> walks every held book of this collection (a journal's imported articles, or a public shelf's items): each book's resolved citations are intersected with the works we hold (any held book, not just this collection), each in-text marker becomes a candidate, quotes near markers are detected, and each quote is searched for in the cited text. Re-running is safe — it upserts, and your verdicts survive.</li>
            <li><strong>One row per citation site.</strong> A quote badge means the citation carries a direct quote; the method badge (exact / normalized / fuzzy) says how the quote was found in the cited text. Rows without a quote are context — reviewable, not appliable.</li>
            <li><strong>Click a row</strong> to load the citing article (left, at the citation's paragraph) beside the cited article (right, at the matched passage). Both are the real reader.</li>
            <li><strong>✓ hypercite</strong> mints it: a hypercite row on the cited article and a ↗ link after the citation marker in the citing one. <strong>✕ reject</strong> records the no — rejections survive re-detects and train the auto-approve policy.@unless ($owner) It also downloads the candidate's <em>case</em> (fill in "should have matched…" first and it becomes the case's expected answer); <code>php artisan hypercite:import-cases --downloads</code> replays it locally and shows why the matcher chose what it chose. <strong>⤓ case</strong> downloads one without a verdict, and <strong>↻ re-detect</strong> re-runs today's matcher on just that citation (no journal re-scan).@endunless</li>
            <li><strong>A 409 on approve</strong> means a book changed since detection (usually a reconvert) — press detect again and re-review.</li>
            <li><strong>most cited</strong> ranks the works this collection's books cite. Import the big external OA ones, re-run detect, and their quotes become matchable too.</li>
        </ol>
        @if ($owner)
        <p class="hx-help-doc"><strong>What you can approve.</strong> A hypercite edits the citing book, so you can approve only where the citing book is your own and the cited one is either another book of yours or a published work held in the commons. Other rows are listed so you can see the citation graph, with ✓ disabled and the reason shown.</p>
        <p class="hx-help-doc"><strong>What costs credit.</strong> Detection itself is free. A book whose references have never been resolved needs a bibliography scan first, billed at metered cost; you are shown how many books need one before anything runs. Importing a cited work may run OCR, billed as any import.</p>
        @else
        <p class="hx-help-doc">Design: plan file + <code>docs/journal-harvest.md</code></p>
        @endif
    </div>

    <script>window.__hyperciteConsole = { slug: @json($journalSlug), shelfId: @json($shelfId), scopeLabel: @json($scopeLabel), apiBase: @json($owner['apiBase'] ?? null) };</script>
    @vite(['resources/js/workbenches/hypercites/main.ts'])
</body>
</html>
