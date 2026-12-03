<?php

namespace App\Services\Hypercites;

use App\Models\CanonicalSource;
use App\Services\CanonicalVersions\BestVersionService;
use App\Services\CitationReview\Phases\CitationParser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Walk one collection's citation graph (a journal or a public shelf — see
 * DetectionScope) and persist `hypercite_candidates`: every in-text citation
 * in a citing book whose cited work we ALSO hold, with quote detection
 * (QuoteDetector) and an attempted location of the quote in the cited text
 * (QuoteLocator). The /maintainer/hypercites console reviews the result;
 * HyperciteMinter applies approvals.
 *
 * Match scope: cited works match against ANY held book (not just the
 * collection) — that is what makes the most-cited tab's "import this source"
 * pay off on the very next detect. `is_internal` (cited work is also in the
 * collection) is stamped per candidate for filtering.
 *
 * Runs on a queue worker (DetectHyperciteCandidatesJob). All reads/writes via
 * pgsql_admin — worker context has no RLS session.
 */
class CandidateDetector
{
    /**
     * How many nodes either side of a citing node are handed to QuoteDetector
     * for blockquote attribution. Only the CONTIGUOUS blockquote run starting
     * at the immediate neighbour is ever used, so this bounds the run length
     * rather than the reach — a blockquote separated from its marker by an
     * ordinary paragraph is still (correctly) not attributed.
     */
    private const NEIGHBOUR_WINDOW = 4;

    public function __construct(
        private CitationParser $parser,
        private QuoteDetector $quotes,
        private QuoteLocator $locator,
        private BestVersionService $versions,
    ) {}

    /**
     * @param ?int $deadline unix timestamp to stop taking NEW citing books at.
     *        A first run over a whole journal scans ~every bibliography (LLM +
     *        external APIs, minutes per article) and cannot fit one queue job —
     *        so the run stops itself with time to spare and the JOB dispatches
     *        its own continuation; every stage is idempotent (scanned books
     *        skip the scan, candidates upsert), so the next slice resumes.
     * @param ?ScanBilling $billing set for a requester-pays run: each bibliography scan
     *        is metered and charged to the run's user after it succeeds, and scanning
     *        stops (the walk does not) when they run out of credit. Null = unbilled.
     * @return array<string,int> counts for the run row (`stopped_early` =
     *         books not reached when the budget ran out; `skipped_oversized` =
     *         bibliographies too large to scan in any slice, needing an
     *         out-of-band `citation:scan-bibliography`; `deferred_scans` =
     *         scans this slice declined to START for want of remaining budget,
     *         which the NEXT slice picks up first)
     */
    public function detect(DetectionScope $scope, string $runId, ?int $deadline = null, ?ScanBilling $billing = null): array
    {
        $db = DB::connection('pgsql_admin');

        $counts = [
            'articles' => 0, 'scanned' => 0,
            'pairs' => 0, 'candidates' => 0, 'with_quote' => 0,
            'matched' => 0, 'no_match' => 0, 'skipped_footnote_only' => 0,
            // Books whose bibliography was too large to scan inside a slice, and books whose
            // scan was deferred for want of budget. Both are reported rather than silent:
            // a run that quietly declined to scan its biggest books reads as full coverage.
            'skipped_oversized' => 0, 'deferred_scans' => 0,
            // Rows this run did not re-derive (their citation is gone) — deleted, see pruneUnseen().
            'pruned' => 0,
        ];
        if ($billing) {
            // A requester-pays run (the shelf-owner workbench): scans declined because the
            // payer ran out of credit are reported, never silently skipped.
            $counts['skipped_no_credit'] = 0;
        }

        $citing = $scope->citingEntries($this->versions);
        $total = count($citing);

        // Which SLICE this is. A budget-capped run re-dispatches itself on the same run row and
        // walks the scope list from the top again (already-scanned books fall through fast), so
        // n/total restarts — without the pass number the console's bar would look like it went
        // backwards mid-run. Read once, from whatever the previous slice left behind.
        $pass = $this->passNumber($db, $runId);

        // Cache of cited-book node lists (one cited work is typically cited by
        // many books of the same collection).
        $citedNodesCache = [];
        $walked = [];

        foreach ($citing as $i => $entry) {
            if ($deadline !== null && time() >= $deadline && $counts['articles'] > 0) {
                $counts['stopped_early'] = count($citing) - $i;
                break;
            }
            $citingBook = $entry['book'];
            $citingCanonicalId = $entry['canonical_id'];
            $counts['articles']++;
            $walked[$citingBook] = true;

            $title = Str::limit((string) ($entry['title'] ?? ''), 80);
            $this->step($db, $runId, "scanning {$citingBook} — " . Str::limit((string) ($entry['title'] ?? ''), 60), $counts, [
                'phase' => 'scanning',
                'pass'  => $pass,
                'n'     => $i + 1,
                'total' => $total,
                'book'  => $citingBook,
                'title' => $title !== '' ? $title : $citingBook,
            ]);

            // ── Ensure the bibliography has been resolved to canonicals ──
            // Conversion extracts bibliography ROWS but never matches them —
            // only citation:scan-bibliography stamps canonical_source_id (the
            // Source Network Harvester's stage 1; journal:harvest never runs
            // it). So the trigger is "any entry never ATTEMPTED" (all match
            // columns null — a scanned-but-unmatched entry carries
            // match_method='no_match'), not "no rows". Footnote-only books
            // scan once ever, tracked via citation_scans.
            if ($this->needsBibliographyScan($citingBook)) {
                // ── Two refusals BEFORE the expensive step ──
                // Neither `continue`s: the scan is what we decline, not the book. Whatever its
                // bibliography already resolves to still produces candidates below, so a
                // partially-scanned book (the tripleC bundle had 130 of 973 rows attempted)
                // contributes what it has instead of nothing.
                // Size the book the way the SCAN will: CitationScanBibliographyCommand works
                // the bibliography when it has one and falls back to footnotes when it doesn't,
                // so a guard counting only bibliography rows would wave a 2,000-footnote book
                // straight through the lane it was built to protect.
                $refRows = $db->table('bibliography')->where('book', $citingBook)->count()
                    ?: $db->table('footnotes')->where('book', $citingBook)->count();
                $verdict = self::scanVerdict($refRows, $deadline, time(), $this->maxScanRows(), $this->scanReserve());

                if ($verdict === self::SCAN_OVERSIZED) {
                    // Too big to ever fit a slice. See config/hypercites.php — this is the
                    // whole-issue-bundle guard, and it is measured on OUR extraction because
                    // no upstream flag distinguishes these.
                    $counts['skipped_oversized']++;
                    Log::warning('hypercites: bibliography too large to scan in a slice', [
                        'run' => $runId, 'book' => $citingBook, 'rows' => $refRows,
                        'limit' => $this->maxScanRows(),
                        'hint' => "php artisan citation:scan-bibliography {$citingBook}",
                    ]);
                } elseif ($verdict === self::SCAN_DEFER) {
                    // Enough budget to walk the book, not enough to safely finish a scan.
                    // Defer it — the next slice starts from the top and reaches it first.
                    $counts['deferred_scans']++;
                } elseif ($billing && ! $billing->canAffordScan()) {
                    // Requester-pays and out of credit: decline the SCAN, keep the book —
                    // whatever its bibliography already resolves to still yields candidates.
                    $counts['skipped_no_credit']++;
                } else {
                    // The expensive step, and the one worth naming separately: minutes per article
                    // against an LLM plus external lookups, and it is the whole reason a first pass
                    // over a journal takes hours. The console shows it as its own phase.
                    $this->step($db, $runId, "resolving bibliography of {$citingBook} (LLM + external lookups)", $counts, [
                        'phase' => 'resolving',
                        'pass'  => $pass,
                        'n'     => $i + 1,
                        'total' => $total,
                        'book'  => $citingBook,
                        'title' => $title !== '' ? $title : $citingBook,
                        'refs'  => $refRows,
                    ]);
                    $billing?->begin();
                    $exit = Artisan::call('citation:scan-bibliography', ['target' => $citingBook]);
                    if ($exit !== 0) {
                        // A failed scan is never charged (house rule: failed work is free).
                        Log::warning('hypercites: scan-bibliography failed', ['book' => $citingBook, 'exit' => $exit]);
                        continue;
                    }
                    $counts['scanned']++;
                    $billing?->chargeFor($citingBook);
                }
            }

            // ── refId → held cited work ──
            $refMap = $this->heldCitedWorksByRefId($citingBook, $citingCanonicalId);
            if ($refMap === []) {
                $counts['pruned'] += $this->pruneUnseen($db, $citingBook, $runId);
                continue;
            }
            $counts['pairs'] += count(array_unique(array_column($refMap, 'canonical_id')));

            // ── Parse markers + neighbouring-node context ──
            $parsed = $this->parser->parseCitationNodes($citingBook);
            if ($parsed === []) {
                $counts['pruned'] += $this->pruneUnseen($db, $citingBook, $runId);
                continue;
            }
            $nodesById = [];
            $order = [];
            foreach ($db->table('nodes')->where('book', $citingBook)
                ->orderBy('startLine')->get(['node_id', 'content', 'plainText', 'type']) as $i => $n) {
                $nodesById[$n->node_id] = $n;
                $order[$n->node_id] = $i;
            }
            $orderedIds = array_keys($order);

            $occurrence = []; // refId => running index across nodes

            foreach ($parsed as $entry) {
                $nodeId = $entry['node_id'];
                $plain = $entry['plainText'];
                // Every marker in this node — a quote belongs to the citation
                // that attributes it, so the detector needs to know which
                // OTHER citations stand between a quote and each marker.
                $allMarkerOffsets = array_map('intval', array_values($entry['citationPositions']));

                // Neighbour window, built ONCE per node rather than per marker
                // (it depends only on position). QuoteDetector walks it for a
                // contiguous blockquote run — a quotation split over several
                // <blockquote> siblings is one quote, and passing only the
                // immediate neighbour truncated it to its last paragraph.
                $idx = $order[$nodeId] ?? null;
                $citingShape = $this->nodeShape($nodesById[$nodeId] ?? null, $nodeId, $plain);
                [$prevNodes, $nextNodes] = $this->neighbourWindow($nodesById, $orderedIds, $idx);

                foreach ($entry['citationPositions'] as $refId => $markerOffset) {
                    if (! isset($refMap[$refId])) {
                        continue;
                    }
                    $cited = $refMap[$refId];
                    $occurrence[$refId] = ($occurrence[$refId] ?? -1) + 1;

                    $quote = $this->quotes->detect(
                        $plain,
                        (int) $markerOffset,
                        $citingShape,
                        $prevNodes,
                        $nextNodes,
                        // ALL markers, ours included: the detector decides which
                        // citation a quote belongs to. Co-citations share one
                        // offset ("(A 2020; B 2021)"), so both legitimately own it.
                        $allMarkerOffsets,
                        // A quoted span that IS the cited title names the work,
                        // it does not quote it (QuoteDetector::isTitleSpan).
                        $cited['title'] ?? null,
                    );

                    [$claimStart, $claimEnd] = $this->quotes->sentenceBounds($plain, (int) $markerOffset);

                    $row = $scope->rowColumns() + [
                        'citing_canonical_source_id' => $citingCanonicalId,
                        'cited_canonical_source_id'  => $cited['canonical_id'],
                        'citing_book'                => $citingBook,
                        'cited_book'                 => $cited['book'],
                        'is_internal'                => $scope->isInternal($cited['canonical_id'], $cited['book']),
                        'reference_id'               => $refId,
                        'occurrence_index'           => $occurrence[$refId],
                        'citing_node_id'             => $nodeId,
                        'marker_offset'              => (int) $markerOffset,
                        'claim_start'                => $claimStart,
                        'claim_end'                  => $claimEnd,
                        'has_quote'                  => $quote !== null,
                        'quote_kind'                 => $quote['kind'] ?? null,
                        'quote_text'                 => $quote['text'] ?? null,
                        'quote_node_id'              => $quote['node_id'] ?? null,
                        'citing_content_hash'        => sha1((string) ($nodesById[$nodeId]->content ?? '')),
                        'match_locations'            => null,
                        'match_location_index'       => 0,
                        'match_node_ids'             => null,
                        'match_char_data'            => null,
                        'match_method'               => null,
                        'match_score'                => null,
                        'match_occurrences'          => null,
                        'cited_content_hash'         => null,
                        'status'                     => 'pending',
                        'detection_run_id'           => $runId,
                    ];

                    if ($quote !== null) {
                        $counts['with_quote']++;
                        // `type` rides along for the front-matter ranking, and
                        // the fetch is cached per cited book, so it is free.
                        $citedNodes = $citedNodesCache[$cited['book']]
                            ??= $db->table('nodes')->where('book', $cited['book'])
                                ->orderBy('startLine')->get(['node_id', 'content', 'plainText', 'type'])->all();

                        ['locations' => $locations, 'matched_text' => $matchedText] =
                            $this->resolveQuote($quote, $citedNodes, $cited['title'] ?? null);

                        if ($locations !== []) {
                            $counts['matched']++;
                            // Each location carries its OWN stale guard: the
                            // reviewer can move the target, and mint() checks
                            // the hash of whichever node set is selected.
                            foreach ($locations as $i => $location) {
                                $locations[$i]['cited_content_hash'] =
                                    $this->hashNodes($citedNodes, $location['node_ids']);
                            }
                            $row['quote_text'] = $matchedText;
                            $row['match_locations'] = json_encode($locations);
                            $row['match_occurrences'] = count($locations);
                            $row = array_merge($row, MatchLocations::mirror($locations, 0));
                            $row['status'] = 'matched';
                        } else {
                            $counts['no_match']++;
                            $row['status'] = 'no_match';
                        }
                    }

                    $this->upsert($db, $row);
                    $counts['candidates']++;
                }
            }

            $counts['pruned'] += $this->pruneUnseen($db, $citingBook, $runId);
        }

        // The walk reached the end of the scope: rows on books it no longer walks (a copy that
        // is not the work's best version any more, a member that left the shelf) describe
        // candidates no detect will ever refresh. A budget-capped slice that stopped early
        // proves nothing about the books it did not reach, and an owner-restricted walk
        // skips books it cannot see, so neither prunes.
        if (! isset($counts['stopped_early']) && $scope->walksWholeScope()) {
            $counts['pruned'] += $this->pruneOutsideWalk($db, $scope, array_keys($walked));
        }

        return $counts;
    }

    /**
     * Delete this book's candidates that the run just finished did NOT re-derive.
     *
     * A row is keyed (citing_book, reference_id, occurrence_index), so a re-detect
     * updates in place every citation it still finds — including the new node id after a
     * reconvert. A row it does not find again (the reconvert dropped or renumbered that
     * occurrence, the reference stopped resolving to a held work) used to be left alone,
     * pointing at a paragraph that no longer exists: the console flagged it `stale` and
     * "re-run detect" — which is exactly what could never clear it. Re-detecting the whole
     * journal on 2026-12-04 left every one of those rows standing.
     *
     * A row that still owns a minted hypercite is never deleted here — its ↗ is live in a
     * book, and only an explicit revert gives that up.
     */
    private function pruneUnseen($db, string $citingBook, string $runId): int
    {
        return $db->table('hypercite_candidates')
            ->where('citing_book', $citingBook)
            ->whereNull('hypercite_id')
            ->where(fn ($q) => $q->whereNull('detection_run_id')->orWhere('detection_run_id', '!=', $runId))
            ->delete();
    }

    /** @param list<string> $walkedBooks */
    private function pruneOutsideWalk($db, DetectionScope $scope, array $walkedBooks): int
    {
        $column = $scope->journalSourceId !== null ? 'journal_source_id' : 'shelf_id';
        $id = $scope->journalSourceId ?? $scope->shelfId;

        return $db->table('hypercite_candidates')
            ->where($column, $id)
            ->whereNull('hypercite_id')
            ->when($walkedBooks !== [], fn ($q) => $q->whereNotIn('citing_book', $walkedBooks))
            ->delete();
    }

    public const SCAN_OK = 'scan';
    public const SCAN_OVERSIZED = 'oversized';
    public const SCAN_DEFER = 'defer';

    /**
     * Whether this slice may START a bibliography scan for a book — the whole guard, as a pure
     * function, because the bug it prevents is a TIMING bug and timing bugs are only testable
     * when the clock is an argument.
     *
     * Two distinct refusals, deliberately not collapsed into one:
     *   • `oversized` is permanent — no slice will ever fit this book, so re-running does not
     *     help and an operator has to scan it out-of-band.
     *   • `defer` is incidental — this slice is simply too late in its budget, and the NEXT
     *     slice will do it. Reporting them separately is the difference between "we declined
     *     24 books forever" and "we pushed 3 books to the next pass".
     *
     * An unbudgeted run (`$deadline === null`, the CLI's `--sync` path) never defers: there is
     * no continuation to defer TO, so deferring would silently drop the book.
     */
    /**
     * Locate EVERY reading of a detected quote in the cited text, and merge the
     * results into the one ranked location list the occurrence picker steps
     * through — each location tagged with the reading (`quote`) it belongs to.
     *
     * Readings are the distinct quoted spans the detector kept for this marker:
     * two quotations in one sentence ("as X put it, 'A' … 'B'"), or competing
     * closers of one single-quoted span (`learners'` reads like a closing
     * mark). The old rule stopped at the first reading that matched strictly
     * and only fuzzy-searched the nearest one, so the second quotation of a
     * sentence was either never searched or never shown — the reviewer could
     * only reject. Now every reading gets the full ladder (exact → normalised
     * → straddle → fuzzy) and the reviewer chooses.
     *
     * Order: readings found strictly first (longest first — a longer verbatim
     * span is better evidence than its own prefix), then fuzzy-only readings
     * by score. The list opens with each reading's BEST location, so stepping
     * the picker shows every quotation before any reading's second-best
     * occurrence; location 0 is the default the mirror columns carry. A
     * location overlapping one already kept (a shorter competing closer landing
     * on the same words) is dropped, so `match_occurrences` still counts
     * places, not readings.
     *
     * Pure over its arguments (the locator reads only config), which is what
     * lets `hypercite:replay` re-run it offline from a downloaded case.
     *
     * @param array{kind:string, text:string, candidates?:string[]} $quote
     * @param array<int, object> $citedNodes ordered by startLine
     * @param ?array $trace filled with each reading tried and what the locator
     *        returned for it
     * @return array{locations: list<array>, matched_text: string}
     */
    public function resolveQuote(array $quote, array $citedNodes, ?string $citedTitle, ?array &$trace = null): array
    {
        $readings = $quote['candidates'] ?? [$quote['text']];
        if (! in_array($quote['text'], $readings, true)) {
            $readings[] = $quote['text'];
        }
        $trace = ['tries' => [], 'matched_text' => null, 'via' => null];

        $found = [];
        foreach ($readings as $order => $reading) {
            $locations = $this->locator->locateAll(
                $citedNodes,
                $this->searchText($quote['kind'], $reading),
                citedTitle: $citedTitle,
            );
            $trace['tries'][] = self::traceTry($reading, 'full_ladder', $locations);
            if ($locations !== []) {
                $strict = ($locations[0]['method'] ?? '') !== 'fts_fuzzy';
                $found[] = [
                    'reading'   => $reading,
                    'strict'    => $strict,
                    'best'      => (float) ($locations[0]['score'] ?? 0),
                    'order'     => $order,
                    'locations' => array_map(fn (array $l) => $l + ['quote' => $reading], $locations),
                ];
            }
        }

        if ($found === []) {
            return ['locations' => [], 'matched_text' => $quote['text']];
        }

        // Strict before fuzzy; strict keeps the detector's longest-first order,
        // fuzzy goes by score.
        usort($found, function (array $a, array $b): int {
            if ($a['strict'] !== $b['strict']) {
                return $a['strict'] ? -1 : 1;
            }

            return $a['strict']
                ? $a['order'] <=> $b['order']
                : $b['best'] <=> $a['best'];
        });

        $merged = [];
        $keep = function (array $location) use (&$merged): void {
            foreach ($merged as $kept) {
                if (self::overlaps($kept, $location)) {
                    return;
                }
            }
            $merged[] = $location;
        };
        foreach ($found as $f) {
            $keep($f['locations'][0]);
        }
        foreach ($found as $f) {
            foreach (array_slice($f['locations'], 1) as $location) {
                $keep($location);
            }
        }
        $merged = array_slice($merged, 0, max(1, (int) config('hypercites.max_match_locations', 12)));

        $matched = (string) $merged[0]['quote'];
        $trace['matched_text'] = $matched;
        $trace['via'] = count(array_unique(array_column($merged, 'quote'))) > 1 ? 'several_readings' : 'one_reading';

        return ['locations' => $merged, 'matched_text' => $matched];
    }

    /**
     * Re-run detection for ONE candidate with today's code, in place — so a
     * matcher fix can be applied to the citation that prompted it without
     * re-scanning a whole collection. Same pipeline as detect() (QuoteDetector
     * → resolveQuote → MatchLocations::mirror), against the books' CURRENT
     * content, writing the same columns detect() writes.
     *
     * Unlike a collection re-detect, an explicit re-detect DOES re-derive a
     * `rejected` row: the operator asked for this one by name (the review note
     * is kept as labelled data). A row that owns a minted hypercite is refused —
     * revert first — for the same reason upsert() never re-derives one: a fresh
     * `matched` would put a second ↗ one click away.
     *
     * @return array{ok: bool, refusal?: string, status?: string, quote_text?: ?string, occurrences?: int, readings?: int}
     */
    public function redetectOne(string $candidateId): array
    {
        $db = DB::connection('pgsql_admin');
        $c = $db->table('hypercite_candidates')->where('id', $candidateId)->first();
        if (! $c) {
            return ['ok' => false, 'refusal' => 'not_found'];
        }
        if ($c->hypercite_id) {
            return ['ok' => false, 'refusal' => 'owns_hypercite'];
        }

        $input = $this->detectorInputFor($c->citing_book, $c->citing_node_id, (string) $c->reference_id);
        if ($input === null) {
            // The citing node or its marker is gone (edited / reconverted): only a
            // collection re-detect can re-key the citation.
            return ['ok' => false, 'refusal' => 'citation_not_found'];
        }

        $citedTitle = $this->citedTitleFor($c->cited_canonical_source_id, $c->cited_book);
        $quote = $this->quotes->detect(
            $input['plainText'],
            $input['marker_offset'],
            $input['node'],
            $input['prev_nodes'],
            $input['next_nodes'],
            $input['marker_offsets'],
            $citedTitle,
        );
        [$claimStart, $claimEnd] = $this->quotes->sentenceBounds($input['plainText'], $input['marker_offset']);

        $row = [
            'marker_offset'      => $input['marker_offset'],
            'claim_start'        => $claimStart,
            'claim_end'          => $claimEnd,
            'has_quote'          => $quote !== null,
            'quote_kind'         => $quote['kind'] ?? null,
            'quote_text'         => $quote['text'] ?? null,
            'quote_node_id'      => $quote['node_id'] ?? null,
            'citing_content_hash' => sha1((string) ($input['node']['content'] ?? '')),
            'match_locations'    => null,
            'match_occurrences'  => null,
            'status'             => 'pending',
            'error'              => null,
            'updated_at'         => now(),
        ] + MatchLocations::mirror([], 0);

        $readings = 0;
        if ($quote !== null) {
            $citedNodes = $db->table('nodes')->where('book', $c->cited_book)
                ->orderBy('startLine')->get(['node_id', 'content', 'plainText', 'type'])->all();
            ['locations' => $locations, 'matched_text' => $matched] = $this->resolveQuote($quote, $citedNodes, $citedTitle);

            if ($locations !== []) {
                foreach ($locations as $i => $location) {
                    $locations[$i]['cited_content_hash'] = $this->hashNodes($citedNodes, $location['node_ids']);
                }
                $row = array_merge($row, [
                    'quote_text'        => $matched,
                    'match_locations'   => json_encode($locations),
                    'match_occurrences' => count($locations),
                    'status'            => 'matched',
                ], MatchLocations::mirror($locations, 0));
                $readings = count(array_unique(array_column($locations, 'quote')));
            } else {
                $row['status'] = 'no_match';
            }
        }

        $db->table('hypercite_candidates')->where('id', $candidateId)->whereNull('hypercite_id')->update($row);

        return [
            'ok'          => true,
            'status'      => $row['status'],
            'quote_text'  => $row['quote_text'],
            'occurrences' => (int) ($row['match_occurrences'] ?? 0),
            'readings'    => $readings,
        ];
    }

    /** Do two locations cover any of the same characters of the same node? */
    private static function overlaps(array $a, array $b): bool
    {
        foreach ((array) ($a['char_data'] ?? []) as $nodeId => $span) {
            $other = $b['char_data'][$nodeId] ?? null;
            if ($other !== null
                && $span['charStart'] < $other['charEnd']
                && $other['charStart'] < $span['charEnd']) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array> $found */
    private static function traceTry(string $text, string $mode, array $found): array
    {
        return [
            'text'      => $text,
            'mode'      => $mode,
            'found'     => count($found),
            'locations' => array_map(fn (array $l) => [
                'node_ids'  => $l['node_ids'] ?? [],
                'method'    => $l['method'] ?? null,
                'score'     => $l['score'] ?? null,
                'char_data' => $l['char_data'] ?? null,
            ], array_slice($found, 0, 5)),
        ];
    }

    /**
     * Everything QuoteDetector::detect is handed for ONE citation, rebuilt
     * from the database exactly as detect() builds it — the hypercite case
     * export captures this so a case replays offline against the same inputs.
     * Null when the citing node or the marker can no longer be found (the
     * citing book was edited or reconverted since detection).
     *
     * @return ?array{plainText:string, marker_offset:int, node:array, prev_nodes:array, next_nodes:array, marker_offsets:int[]}
     */
    public function detectorInputFor(string $citingBook, string $nodeId, string $refId): ?array
    {
        $db = DB::connection('pgsql_admin');

        $entry = null;
        foreach ($this->parser->parseCitationNodes($citingBook) as $parsed) {
            if ($parsed['node_id'] === $nodeId) {
                $entry = $parsed;
                break;
            }
        }
        if ($entry === null || ! isset($entry['citationPositions'][$refId])) {
            return null;
        }

        $nodesById = [];
        $order = [];
        foreach ($db->table('nodes')->where('book', $citingBook)
            ->orderBy('startLine')->get(['node_id', 'content', 'plainText', 'type']) as $i => $n) {
            $nodesById[$n->node_id] = $n;
            $order[$n->node_id] = $i;
        }
        [$prev, $next] = $this->neighbourWindow($nodesById, array_keys($order), $order[$nodeId] ?? null);

        return [
            'plainText'      => $entry['plainText'],
            'marker_offset'  => (int) $entry['citationPositions'][$refId],
            'node'           => $this->nodeShape($nodesById[$nodeId] ?? null, $nodeId, $entry['plainText']),
            'prev_nodes'     => $prev,
            'next_nodes'     => $next,
            'marker_offsets' => array_map('intval', array_values($entry['citationPositions'])),
        ];
    }

    /**
     * The title detection hands the locator and the detector for a cited work:
     * the canonical's title, else the held version's library title — the same
     * fallback heldCitedWorksByRefId applies.
     */
    public function citedTitleFor(?string $canonicalId, string $citedBook): ?string
    {
        $title = $canonicalId
            ? CanonicalSource::on('pgsql_admin')->find($canonicalId)?->title
            : null;

        return $title ?: DB::connection('pgsql_admin')->table('library')->where('book', $citedBook)->value('title');
    }

    public static function scanVerdict(int $refRows, ?int $deadline, int $now, int $maxRows, int $reserve): string
    {
        if ($refRows > $maxRows) {
            return self::SCAN_OVERSIZED;
        }
        if ($deadline !== null && $now + $reserve > $deadline) {
            return self::SCAN_DEFER;
        }

        return self::SCAN_OK;
    }

    /** Reference-row ceiling above which a bibliography is never scanned inside a slice. */
    private function maxScanRows(): int
    {
        return (int) config('hypercites.max_bibliography_scan_rows', 400);
    }

    /** Slice budget that must remain before a new bibliography scan may START. */
    private function scanReserve(): int
    {
        return (int) config('hypercites.scan_reserve_seconds', 900);
    }

    public function needsBibliographyScan(string $book): bool
    {
        $db = DB::connection('pgsql_admin');

        $hasUnattempted = $db->table('bibliography')
            ->where('book', $book)
            ->whereNull('match_method')
            ->whereNull('canonical_source_id')
            ->whereNull('source_id')
            ->whereNull('foundation_source')
            ->exists();
        if ($hasUnattempted) {
            return true;
        }
        if ($db->table('bibliography')->where('book', $book)->exists()) {
            return false; // every entry was attempted (or is already linked)
        }

        // No bibliography at all: footnote-carrying books get ONE scan ever
        // (classification sets is_citation; unmatched footnotes keep null
        // match columns, so re-checking those would loop). Empty books never scan.
        return $db->table('footnotes')->where('book', $book)->exists()
            && ! $db->table('citation_scans')->where('book', $book)->where('status', 'completed')->exists();
    }

    /**
     * Map the citing book's referenceIds to HELD cited works: bibliography
     * direct canonical + foundation_source stub join (the same two bibliography
     * branches HarvestEligibility's union uses), plus citation-classified
     * footnotes via their stub (footnotes have no canonical_source_id column —
     * their footnoteId IS the refId CitationParser emits for footnote-only
     * books). Self-citations are excluded.
     *
     * @return array<string, array{canonical_id:string, book:string, title:?string}>
     */
    private function heldCitedWorksByRefId(string $citingBook, ?string $citingCanonicalId): array
    {
        $db = DB::connection('pgsql_admin');

        $refToCanonical = [];
        $refType = []; // what the citing bibliography says the reference IS (llm_metadata.type)

        foreach ($db->table('bibliography as b')
            ->leftJoin('library as l', 'l.book', '=', 'b.foundation_source')
            ->where('b.book', $citingBook)
            ->get(['b.referenceId', 'b.canonical_source_id', 'b.llm_metadata', 'l.canonical_source_id as stub_canonical_id']) as $r) {
            $cid = $r->canonical_source_id ?: $r->stub_canonical_id;
            if ($cid && $cid !== $citingCanonicalId) {
                $refToCanonical[$r->referenceId] = $cid;
                $meta = is_string($r->llm_metadata) ? json_decode($r->llm_metadata, true) : null;
                $refType[$r->referenceId] = is_array($meta) ? ($meta['type'] ?? null) : null;
            }
        }

        foreach ($db->table('footnotes as f')
            ->join('library as l', 'l.book', '=', 'f.foundation_source')
            ->where('f.book', $citingBook)
            ->where('f.is_citation', true)
            ->whereNotNull('l.canonical_source_id')
            ->get(['f.footnoteId', 'l.canonical_source_id']) as $r) {
            if ($r->canonical_source_id !== $citingCanonicalId && ! isset($refToCanonical[$r->footnoteId])) {
                $refToCanonical[$r->footnoteId] = $r->canonical_source_id;
            }
        }

        if ($refToCanonical === []) {
            return [];
        }

        // Resolve each distinct cited canonical to its readable version, once.
        // The TITLE rides along for QuoteLocator's front-matter ranking — a
        // node containing the work's own title is its title block or a running
        // head, never the passage someone quoted.
        $held = [];
        foreach (array_unique($refToCanonical) as $cid) {
            $canonical = CanonicalSource::on('pgsql_admin')->find($cid);
            $resolved = $canonical ? $this->versions->bestPublicContentVersion($canonical) : null;
            if ($resolved) {
                $lib = $db->table('library')->where('book', $resolved['book'])->first(['title', 'type']);
                $held[$cid] = [
                    'book'     => $resolved['book'],
                    'title'    => $canonical->title ?: $lib?->title,
                    'is_web'   => ($lib?->type ?? null) === 'web_source',
                    'bookish'  => self::isBookType($canonical->type),
                ];
            }
        }

        $out = [];
        foreach ($refToCanonical as $refId => $cid) {
            // A web page held for a BOOK is a page ABOUT the book — a Wikipedia
            // article, a publisher's shop page — never its text. Matching against
            // it lands quotes on a table of contents (a chapter title IS the
            // quoted phrase surprisingly often): tripleC's "Information is
            // Physical" → Wikipedia's Decoding Reality, "the cybernetic
            // imagination of capitalism" → Routledge's Times of the Technoculture
            // listing, both rejected 2026-12-04. A web copy stays a target for
            // what a web page can actually be: an article, a report, a site.
            if (isset($held[$cid]) && $held[$cid]['is_web']
                && ($held[$cid]['bookish'] || self::isBookType($refType[$refId] ?? null))) {
                continue;
            }
            if (isset($held[$cid]) && $held[$cid]['book'] !== $citingBook) {
                $out[$refId] = [
                    'canonical_id' => $cid,
                    'book'         => $held[$cid]['book'],
                    'title'        => $held[$cid]['title'],
                ];
            }
        }

        return $out;
    }

    /** Reference / canonical types whose text a web page cannot be. */
    public static function isBookType(?string $type): bool
    {
        return in_array(strtolower((string) $type), [
            'book', 'book-chapter', 'book-section', 'monograph', 'edited-book',
            'reference-book', 'book-part', 'thesis', 'dissertation',
        ], true);
    }

    /**
     * The neighbour nodes QuoteDetector may attribute a blockquote from: up to
     * NEIGHBOUR_WINDOW either side, in DOCUMENT order. The detector decides how
     * far the blockquote run actually extends; this just supplies the window.
     *
     * @param array<string, object> $nodesById
     * @param string[] $orderedIds
     * @return array{0: array<int, array>, 1: array<int, array>} [prev, next]
     */
    private function neighbourWindow(array $nodesById, array $orderedIds, ?int $idx): array
    {
        if ($idx === null) {
            return [[], []];
        }

        $prev = [];
        for ($k = max(0, $idx - self::NEIGHBOUR_WINDOW); $k < $idx; $k++) {
            $prev[] = $this->nodeShape($nodesById[$orderedIds[$k]] ?? null, $orderedIds[$k]);
        }

        $next = [];
        $last = min(count($orderedIds) - 1, $idx + self::NEIGHBOUR_WINDOW);
        for ($k = $idx + 1; $k <= $last; $k++) {
            $next[] = $this->nodeShape($nodesById[$orderedIds[$k]] ?? null, $orderedIds[$k]);
        }

        return [$prev, $next];
    }

    /**
     * Blockquotes search on a capped prefix; inline quotes search whole. The
     * text arriving here is ALREADY cleaned of the citing author's furniture
     * (QuoteDetector::blockquoteText), so the cap now falls on real quoted
     * words. Consequence to know: for a blockquote longer than the cap, the
     * located `match_char_data` — and so the minted hypercite's highlight on
     * the cited side — covers the prefix, not the whole passage.
     */
    private function searchText(?string $kind, string $text): string
    {
        return $kind === 'blockquote'
            ? mb_substr($text, 0, (int) config('hypercites.blockquote_search_cap', 600))
            : $text;
    }

    /** @param string[] $nodeIds */
    private function hashNodes(array $citedNodes, array $nodeIds): string
    {
        $wanted = array_flip($nodeIds);
        $parts = [];
        foreach ($citedNodes as $n) {
            if (isset($wanted[$n->node_id])) {
                $parts[] = (string) ($n->content ?? '');
            }
        }

        return sha1(implode("\x00", $parts));
    }

    /**
     * `content` rides along so QuoteDetector::blockquoteText can rebuild a
     * multi-paragraph blockquote's text with its paragraph separators intact —
     * `plainText` has already lost them (`get_text(strip=True)` / `strip_tags`
     * join `</p><p>` with nothing at all).
     *
     * Both blockquote checks are load-bearing: the div-editor save path writes
     * `'type' => $item['type'] ?? null` (DbNodeController), so an edited node's
     * type can legitimately be null while its content still opens <blockquote>.
     *
     * @return array{node_id:string, plainText:string, content:string, is_blockquote:bool}
     */
    private function nodeShape(?object $node, string $nodeId, ?string $decodedPlain = null): array
    {
        $plain = $decodedPlain ?? html_entity_decode(
            (string) ($node->plainText ?? ''),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        $content = (string) ($node->content ?? '');

        return [
            'node_id'       => $nodeId,
            'plainText'     => $plain,
            'content'       => $content,
            'is_blockquote' => ($node->type ?? null) === 'blockquote'
                || str_starts_with(ltrim($content), '<blockquote'),
        ];
    }

    /**
     * Upsert on the stable key, honouring human verdicts: `rejected` rows are
     * labeled data and survive re-runs untouched; rows that still OWN a minted
     * hypercite survive while the citing node matches the hash they were
     * applied against, and once it drifts they are parked at `pending`
     * (flagged) and stay there across every later re-detect — a re-derived
     * `matched` would make a second mint on the same citation one click away.
     *
     * A chosen OCCURRENCE is a human verdict too, and is carried across by
     * carryOccurrenceChoice().
     */
    private function upsert($db, array $row): void
    {
        $existing = $db->table('hypercite_candidates')
            ->where('citing_book', $row['citing_book'])
            ->where('reference_id', $row['reference_id'])
            ->where('occurrence_index', $row['occurrence_index'])
            ->first(['id', 'status', 'citing_content_hash', 'hypercite_id',
                'match_locations', 'match_location_index']);

        if (! $existing) {
            $row['id'] = (string) Str::uuid();
            $row['created_at'] = now();
            $row['updated_at'] = now();
            $db->table('hypercite_candidates')->insert($row);

            return;
        }

        $hashChanged = $existing->citing_content_hash !== $row['citing_content_hash'];

        if ($existing->status === 'rejected' && ! $hashChanged) {
            $this->markSeen($db, $existing->id, $row);

            return;
        }
        // Keyed on OWNERSHIP (hypercite_id), not on status. A row that still
        // owns a minted hypercite must never be re-derived into an approvable
        // state: unchanged content is the usual no-op, and once the citing node
        // moves the row is parked at `pending` and flagged — and STAYS parked
        // on every later re-detect.
        //
        // The old code keyed on `status === 'applied'` and so demoted only
        // once. The very next detect saw `pending`, matched neither special
        // case, and fell through to the generic update below — which carries
        // `status = 'matched'`. A row with a live hypercite was approvable
        // again, and one click minted a SECOND ↗ onto the same citation
        // (Balarin/Rodríguez, GSCJ). Ownership is cleared only by an explicit
        // revert (HyperciteMinter::unmint).
        if ($existing->hypercite_id) {
            if ($existing->status === 'applied' && ! $hashChanged) {
                $this->markSeen($db, $existing->id, $row);

                return;
            }
            $row['status'] = 'pending';
            $row['error'] = 'content_changed_since_apply';
        }

        $row = $this->carryOccurrenceChoice($row, $existing);

        $row['updated_at'] = now();
        $db->table('hypercite_candidates')->where('id', $existing->id)->update($row);
    }

    /**
     * A row whose verdict stands (rejected, or applied, with unchanged content) is left
     * as it is — except for WHERE it is and WHICH run saw it. A reconvert that reproduces a
     * paragraph byte for byte still mints it a new node id, and without the new id the row
     * reads `stale`; without the run id pruneUnseen() would delete a live verdict.
     *
     * @param array<string, mixed> $row
     */
    private function markSeen($db, string $id, array $row): void
    {
        $db->table('hypercite_candidates')->where('id', $id)->update([
            'citing_node_id'   => $row['citing_node_id'],
            'marker_offset'    => $row['marker_offset'],
            'quote_node_id'    => $row['quote_node_id'],
            'detection_run_id' => $row['detection_run_id'],
        ]);
    }

    /**
     * Carry a reviewer's chosen occurrence across a re-detect.
     *
     * Detection always ranks its fresh list and mirrors index 0, which is right
     * for a new row and wrong for a reviewed one: a reviewer who stepped past
     * the title block to the body occurrence would silently be moved back to
     * the title block by the next run, with nothing in the UI to show it had
     * happened. The table's contract is that human verdicts survive a re-run —
     * that is why `rejected` early-returns above — and a picked occurrence is
     * exactly such a verdict.
     *
     * The choice is matched by PLACE, not by index: ranking is not stable
     * across runs (a reconvert can add or remove occurrences), so index 3 in
     * the old list is not index 3 in the new one. When the chosen place is gone
     * from the cited text entirely, the fresh top-ranked location stands — the
     * reviewer will see the candidate re-surface as `matched` and can re-pick.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function carryOccurrenceChoice(array $row, object $existing): array
    {
        $priorIndex = (int) ($existing->match_location_index ?? 0);
        if ($priorIndex === 0) {
            return $row;
        }

        $prior = MatchLocations::decode($existing->match_locations ?? null);
        $chosen = $prior[$priorIndex] ?? null;
        if ($chosen === null) {
            return $row;
        }

        $fresh = MatchLocations::decode($row['match_locations'] ?? null);
        $stillAt = MatchLocations::indexOfPlace($fresh, $chosen);
        if ($stillAt === null) {
            return $row;
        }

        return array_merge($row, MatchLocations::mirror($fresh, $stillAt));
    }

    /**
     * One beat of the run, written to the run row: the prose line (`step_detail`, the fallback
     * for any console that has not learned the column) AND the same beat as fields (`progress`),
     * which is what the console's panel draws its bar and tallies from.
     *
     * `$beat` carries phase/pass/n/total/book/title; the running tallies are folded in here so
     * every call site does not have to remember them. Written on the SAME update as step_detail
     * so the two can never disagree about which book is in hand.
     *
     * @param array<string,int>   $counts
     * @param array<string,mixed> $beat
     */
    private function step($db, string $runId, string $detail, array $counts, array $beat = []): void
    {
        $fields = [
            'step_detail' => $detail,
            'counts'      => json_encode($counts),
            'updated_at'  => now(),
        ];

        if ($beat !== []) {
            $fields['progress'] = json_encode($beat + [
                'candidates' => $counts['candidates'] ?? 0,
                'matched'    => $counts['matched'] ?? 0,
                'no_match'   => $counts['no_match'] ?? 0,
                'with_quote' => $counts['with_quote'] ?? 0,
                'scanned'    => $counts['scanned'] ?? 0,
            ]);
        }

        $db->table('hypercite_runs')->where('id', $runId)->update($fields);
    }

    /**
     * Slice number for this pass: one more than whatever the previous slice recorded.
     *
     * Deliberately derived from the row rather than passed down from the job — the job
     * re-dispatches itself with the same constructor arguments, so a counter threaded through it
     * would have to be added to the queue payload and would be wrong for the CLI's --sync path.
     */
    private function passNumber($db, string $runId): int
    {
        $prior = $db->table('hypercite_runs')->where('id', $runId)->value('progress');
        $decoded = json_decode((string) $prior, true);

        return is_array($decoded) ? ((int) ($decoded['pass'] ?? 1)) + 1 : 1;
    }
}
