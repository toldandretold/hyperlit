<?php

namespace App\Services\OpenAlex;

/**
 * What an OpenAlex work id stands for TODAY.
 *
 * OpenAlex merges duplicate works after the fact: tripleC's early articles were listed twice when
 * we enumerated the journal (2026-08-17) — one work per DOI, e.g. W2169505014 under
 * 10.31269/triplec.v12i1.503 and W4239293103 under 10.31269/vol12iss1pp238-264 — and since then
 * W4239293103 answers as W2169505014. A record still carrying a retired id is the same work as
 * the record carrying the survivor; that is OpenAlex's verdict, and the only one the dedupe acts on.
 *
 * Batch first (`ids.openalex:` filter, 50 a request): every id that comes back as itself is live.
 * Only ids missing from those results get a single lookup, whose response names the surviving
 * work. A lookup that fails is UNKNOWN — never read as "merged" or "live".
 */
class OpenAlexMergeResolver
{
    public function __construct(private OpenAlexHttpClient $http) {}

    /**
     * @param  list<string>  $ids  OpenAlex work ids ("W123…" or the full URL)
     * @return array<string, ?string>  id => the id it resolves to now (itself when live), or null when unknown
     */
    public function currentIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map([self::class, 'shortId'], $ids))));
        $out = array_fill_keys($ids, null);

        foreach (array_chunk($ids, 50) as $chunk) {
            $response = $this->http->retryableGet(OpenAlexHttpClient::BASE_URL . '/works', [
                'filter' => 'ids.openalex:' . implode('|', $chunk),
                'per_page' => count($chunk),
                'select' => 'id',
            ]);
            if (! $response->successful()) {
                continue;     // the singles below still get their chance
            }
            foreach ((array) $response->json('results') as $work) {
                $id = self::shortId((string) ($work['id'] ?? ''));
                if ($id !== '' && array_key_exists($id, $out)) {
                    $out[$id] = $id;
                }
            }
        }

        foreach ($out as $id => $current) {
            if ($current !== null) {
                continue;
            }
            $response = $this->http->retryableGet(OpenAlexHttpClient::BASE_URL . '/works/' . $id, ['select' => 'id']);
            if ($response->successful()) {
                $now = self::shortId((string) ($response->json('id') ?? ''));
                $out[$id] = $now !== '' ? $now : null;
            }
        }

        return $out;
    }

    /** "https://openalex.org/W123" → "W123". */
    public static function shortId(string $id): string
    {
        return preg_match('~(W\d+)\s*$~i', trim($id), $m) ? strtoupper($m[1]) : '';
    }
}
