<?php

namespace App\Services\Hypercites;

use App\Services\Annotations\AnnotationReattachmentService;

/**
 * Re-run hypercite matching for ONE downloaded case, offline: the case carries
 * the exact inputs QuoteDetector::detect received and the whole cited book, so
 * no database is touched. Used three ways — the case export (to record what
 * today's code does), `hypercite:replay` (to iterate on a fix) and the fixture
 * regression test (HyperciteCaseReplayTest).
 *
 * A case's expectation is the reviewer's, from the reject form:
 *  - `review.expected_quote` → the matcher must settle on that quotation;
 *  - `review.expected_status` = `no_match` / `no_quote` → it must refuse rather
 *    than link something wrong (the "never a confident wrong link" bar).
 * A case with neither is `unlabelled`: the replay still shows what happens.
 */
class HyperciteCaseReplayer
{
    public function __construct(
        private QuoteDetector $quotes,
        private CandidateDetector $detector,
    ) {}

    /**
     * @param array<string, mixed> $case
     * @return array{
     *   status: string, quote: ?array, matched_text: ?string, top_location: ?array,
     *   detect_trace: ?array, resolve_trace: ?array, verdict: string, verdict_reason: string
     * }
     */
    public function replay(array $case): array
    {
        $in = $case['detector_input'] ?? null;
        if (! is_array($in)) {
            return $this->finish($case, 'no_input', null, null, null, null, null);
        }

        $detectTrace = null;
        $quote = $this->quotes->detect(
            (string) $in['plainText'],
            (int) $in['marker_offset'],
            (array) $in['node'],
            (array) ($in['prev_nodes'] ?? []),
            (array) ($in['next_nodes'] ?? []),
            array_map('intval', (array) ($in['marker_offsets'] ?? [])),
            $in['cited_title'] ?? null,
            $detectTrace,
        );
        if ($quote === null) {
            return $this->finish($case, 'no_quote', null, null, null, $detectTrace, null);
        }

        $citedNodes = array_map(fn ($n) => (object) $n, (array) ($case['cited']['nodes'] ?? []));
        $resolveTrace = null;
        ['locations' => $locations, 'matched_text' => $matched] =
            $this->detector->resolveQuote($quote, $citedNodes, $in['cited_title'] ?? null, $resolveTrace);

        if ($locations === []) {
            return $this->finish($case, 'no_match', $quote, null, null, $detectTrace, $resolveTrace);
        }

        return $this->finish($case, 'matched', $quote, $matched, $locations[0], $detectTrace, $resolveTrace, $locations);
    }

    private function finish(array $case, string $status, ?array $quote, ?string $matched, ?array $top, ?array $detectTrace, ?array $resolveTrace, array $locations = []): array
    {
        [$verdict, $reason] = $this->verdict($case['review'] ?? [], $status, $matched);

        return [
            'status'         => $status,
            'quote'          => $quote,
            'matched_text'   => $matched,
            'top_location'   => $top,
            'locations'      => array_map(fn (array $l) => array_intersect_key($l, array_flip(['quote', 'node_ids', 'method', 'score'])), $locations),
            'detect_trace'   => $detectTrace,
            'resolve_trace'  => $resolveTrace,
            'verdict'        => $verdict,
            'verdict_reason' => $reason,
        ];
    }

    /** @return array{0: string, 1: string} [pass|fail|unlabelled, why] */
    private function verdict(array $review, string $status, ?string $matched): array
    {
        $expectedQuote = trim((string) ($review['expected_quote'] ?? ''));
        $expectedStatus = (string) ($review['expected_status'] ?? '');

        if ($expectedQuote !== '') {
            if ($status !== 'matched') {
                return ['fail', "expected a match on the quote, got {$status}"];
            }

            return self::sameQuote($matched ?? '', $expectedQuote)
                ? ['pass', 'matched the expected quotation']
                : ['fail', 'matched a different span than the expected quotation'];
        }

        if (in_array($expectedStatus, ['no_match', 'no_quote'], true)) {
            // Either refusal satisfies "don't link anything": what matters is
            // that nothing got matched.
            return $status === 'matched'
                ? ['fail', "expected no link, but it matched \"{$matched}\""]
                : ['pass', "refused ({$status})"];
        }

        return ['unlabelled', 'no expected_quote / expected_status in the case'];
    }

    /**
     * The reviewer types the expected quote by hand, so compare loosely: same
     * text after normalisation, or one containing the other at ≥80% length
     * (a reviewer drops a trailing word, or the detector keeps a closing period).
     */
    public static function sameQuote(string $a, string $b): bool
    {
        $norm = fn (string $s): string => mb_strtolower(trim(AnnotationReattachmentService::normalize($s)['text'], " \t\n.,;:"));
        $x = $norm($a);
        $y = $norm($b);
        if ($x === '' || $y === '') {
            return false;
        }
        if ($x === $y) {
            return true;
        }
        $ratio = min(mb_strlen($x), mb_strlen($y)) / max(mb_strlen($x), mb_strlen($y));

        return $ratio >= 0.8 && (str_contains($x, $y) || str_contains($y, $x));
    }
}
