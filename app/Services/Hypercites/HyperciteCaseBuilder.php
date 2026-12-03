<?php

namespace App\Services\Hypercites;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One hypercite candidate as a self-contained, offline-replayable case — the
 * hypercite workbench's counterpart of the conversion console's book bundle.
 * The console downloads it on reject (or on "⤓ case"); locally
 * `php artisan hypercite:import-cases --downloads` sweeps it in and
 * `hypercite:replay` re-runs the matcher on it. See tests/hypercites/cases/README.md.
 *
 * What it carries, and why:
 *  - `detector_input`: EXACTLY what QuoteDetector::detect received (rebuilt by
 *    CandidateDetector::detectorInputFor), so the replay sees the same spans;
 *  - `cited.nodes`: the WHOLE cited book — "did the real quotation occur
 *    anywhere?" is the question a bad match raises, and a slice can't answer it;
 *  - `review`: the reviewer's note / expected quote — the case's right answer;
 *  - `trace`: a replay of today's code against those inputs, so the file shows
 *    what the matcher does NOW, not only what the stored row says it did.
 *
 * Reads on pgsql_admin: an operator tool, and the cited book may be private.
 */
class HyperciteCaseBuilder
{
    public const SCHEMA_VERSION = 1;

    public function __construct(
        private CandidateDetector $detector,
        private HyperciteCaseReplayer $replayer,
    ) {}

    /** @return ?array<string, mixed> */
    public function build(string $candidateId): ?array
    {
        $db = DB::connection('pgsql_admin');

        $candidate = $db->table('hypercite_candidates')->where('id', $candidateId)->first();
        if (! $candidate) {
            return null;
        }

        $libraryRow = fn (string $book) => $db->table('library')->where('book', $book)
            ->first(['book', 'title', 'author', 'year', 'type', 'license', 'visibility', 'canonical_source_id']);

        $reference = $db->table('bibliography')->where('book', $candidate->citing_book)
            ->where('referenceId', $candidate->reference_id)
            ->first(['referenceId', 'content', 'canonical_source_id', 'foundation_source', 'match_method']);
        $referenceKind = 'bibliography';
        if (! $reference) {
            $reference = $db->table('footnotes')->where('book', $candidate->citing_book)
                ->where('footnoteId', $candidate->reference_id)
                ->first(['footnoteId', 'content', 'foundation_source', 'match_method']);
            $referenceKind = $reference ? 'footnote' : null;
        }

        $citedTitle = $this->detector->citedTitleFor($candidate->cited_canonical_source_id, $candidate->cited_book);
        $input = $this->detector->detectorInputFor(
            $candidate->citing_book,
            $candidate->citing_node_id,
            (string) $candidate->reference_id,
        );
        if ($input !== null) {
            $input['cited_title'] = $citedTitle;
        }

        $citedNodes = $db->table('nodes')->where('book', $candidate->cited_book)
            ->orderBy('startLine')
            ->get(['node_id', 'startLine', 'content', 'plainText', 'type'])
            ->map(fn ($n) => (array) $n)->all();

        $review = json_decode((string) ($candidate->review_note ?? ''), true) ?: [];

        $row = (array) $candidate;
        foreach (['match_locations', 'match_node_ids', 'match_char_data', 'review_note'] as $json) {
            if (isset($row[$json]) && is_string($row[$json])) {
                $row[$json] = json_decode($row[$json], true);
            }
        }

        $case = [
            'schema_version' => self::SCHEMA_VERSION,
            'case_kind'      => 'hypercite',
            'exported_at'    => now()->toIso8601String(),
            'scope'          => [
                'journal_slug' => $candidate->journal_source_id
                    ? $db->table('journal_sources')->where('id', $candidate->journal_source_id)->value('slug')
                    : null,
                'shelf_id'     => $candidate->shelf_id,
            ],
            'candidate' => $row,
            'review'    => [
                'verdict'         => $candidate->status === 'rejected' ? 'rejected' : null,
                'note'            => $review['note'] ?? null,
                'expected_quote'  => $review['expected_quote'] ?? null,
                // Hand-set when promoting a "should link NOTHING" case: no_match | no_quote.
                'expected_status' => $review['expected_status'] ?? null,
            ],
            'citing' => [
                'library'        => $libraryRow($candidate->citing_book),
                'reference_kind' => $referenceKind,
                'reference'      => $reference,
                'node'           => $db->table('nodes')->where('node_id', $candidate->citing_node_id)
                    ->first(['node_id', 'startLine', 'content', 'plainText', 'type']),
            ],
            'detector_input' => $input,
            'cited' => [
                'library' => $libraryRow($candidate->cited_book),
                'title'   => $citedTitle,
                'nodes'   => $citedNodes,
            ],
            'config' => config('hypercites'),
        ];

        $case['trace'] = $input !== null
            ? $this->replayer->replay($case)
            : ['status' => 'no_input', 'verdict_reason' => 'citing node or marker no longer found — book edited or reconverted since detection'];

        return $case;
    }

    /** @param array<string, mixed> $case */
    public static function filename(array $case): string
    {
        $book = Str::slug(Str::limit((string) ($case['candidate']['citing_book'] ?? 'book'), 40, ''));
        $id = substr((string) ($case['candidate']['id'] ?? 'x'), 0, 8);

        return "hypercite-case-{$book}-{$id}.json";
    }
}
