<?php

namespace App\Services\Footnotes;

/**
 * The server's copy of the browser's footnote display-number rule
 * (resources/js/footnotes/footnoteCache.ts buildFootnoteMap + footnoteDom.ts
 * applyFootnoteMapToStoredHTML). Same rule, three implementations — TS (reference),
 * this, and app/Python/digestion/finalize/footnote_display_numbers.py — all held to
 * tests/fixtures/footnotes/display-numbers-parity.json.
 *
 * Why it exists: footnote numbers are computed in the browser by REFERENCE order, but
 * importers stored them in DEFINITION (or printed) order. On about a third of books the
 * two disagreed, so every reader's browser renumbered on load and tried to sync the
 * result — refused for anyone but the owner, on every load (found through the security
 * event log, 2026-12-23). Storing what the browser computes makes the renumber a no-op.
 *
 * The rule: nodes in numeric startLine order, each node's `footnotes` array in order,
 * the first occurrence of an id wins. A marker that is non-empty, not '?' and not all
 * digits (*, †, 23a) is KEPT and does not advance the counter; everything else is
 * numbered 1, 2, 3...
 *
 * Only the displayed sup changes. `nodes.footnotes[].marker` keeps the number the SOURCE
 * printed: the browser reads it only to tell a symbolic marker from a numeric one and never
 * shows it, so it is the one place the document's own numbering (and its gaps) survives.
 *
 * Content is rewritten by targeted string replacement, never re-serialised through a
 * DOM parser: hyperlight/hypercite offsets live in strip_tags(content) space, so the
 * only characters that may change are the marker digits themselves.
 */
final class FootnoteDisplayNumbers
{
    private const SUP_RE = '/<sup\b([^>]*\bfn-count-id\s*=\s*"([^"]*)"[^>]*)>(.*?)<\/sup>/s';

    /**
     * @param  iterable<array{startLine: mixed, footnotes: mixed}|object>  $nodes
     * @return array<string, int|string> footnote id => display value
     */
    public static function mapFor(iterable $nodes): array
    {
        $rows = [];
        foreach ($nodes as $node) {
            $node = (array) $node;
            $footnotes = $node['footnotes'] ?? [];
            if (is_string($footnotes)) {
                $footnotes = json_decode($footnotes, true) ?: [];
            }
            $rows[] = [(float) ($node['startLine'] ?? 0), is_array($footnotes) ? $footnotes : []];
        }
        // Stable sort by numeric startLine (JS Array.prototype.sort is stable too).
        $indexed = array_keys($rows);
        usort($indexed, fn ($a, $b) => ($rows[$a][0] <=> $rows[$b][0]) ?: ($a <=> $b));

        $map = [];
        $counter = 1;
        foreach ($indexed as $i) {
            foreach ($rows[$i][1] as $footnote) {
                if (is_string($footnote)) {
                    $id = $footnote;
                    $marker = null;
                } elseif (is_array($footnote)) {
                    $id = $footnote['id'] ?? null;
                    $marker = isset($footnote['marker']) ? (string) $footnote['marker'] : null;
                } else {
                    continue;
                }
                if (! is_string($id) || $id === '' || array_key_exists($id, $map)) {
                    continue;
                }
                if (self::isKeptMarker($marker)) {
                    $map[$id] = $marker;
                } else {
                    $map[$id] = $counter++;
                }
            }
        }

        return $map;
    }

    /**
     * Rewrite numeric sup markers in one node's HTML to the map's numbers.
     *
     * @param  array<string, int|string>  $map
     * @return string|null the new HTML, or null when nothing changed
     */
    public static function applyToContent(?string $html, array $map): ?string
    {
        if ($html === null || $html === '' || $map === []) {
            return null;
        }

        $changed = false;
        $out = preg_replace_callback(self::SUP_RE, function (array $m) use ($map, &$changed) {
            [$whole, $attrs, $current, $inner] = $m;
            if (self::isKeptMarker($current)) {
                return $whole;
            }

            $id = null;
            // (?<![\w-]): `\bid` would match the tail of `fn-count-id` (the hyphen is a word boundary).
            if (preg_match('/(?<![\w-])id\s*=\s*"([^"]*)"/', $attrs, $im) && $im[1] !== '') {
                $id = str_ends_with($im[1], 'ref') ? substr($im[1], 0, -3) : $im[1];
            }
            if (($id === null || $id === '') && preg_match('/(?<![\w-])href\s*=\s*"#?([^"]*)"/', $inner, $hm)) {
                $id = $hm[1];
            }
            if ($id === null || $id === '' || ! array_key_exists($id, $map) || ! is_int($map[$id])) {
                return $whole;
            }

            $new = (string) $map[$id];
            if ($new === $current) {
                return $whole;
            }
            $changed = true;

            $newAttrs = preg_replace('/(\bfn-count-id\s*=\s*")[^"]*(")/', '${1}'.$new.'${2}', $attrs, 1);
            // The browser sets the LINK's text when there is one, else the sup's whole text.
            if (preg_match('/<a\b[^>]*>.*?<\/a>/s', $inner)) {
                $newInner = preg_replace('/(<a\b[^>]*>).*?(<\/a>)/s', '${1}'.$new.'${2}', $inner, 1);
            } else {
                $newInner = $new;
            }

            return '<sup'.$newAttrs.'>'.$newInner.'</sup>';
        }, $html);

        return $changed && is_string($out) ? $out : null;
    }

    public static function isKeptMarker(?string $marker): bool
    {
        return $marker !== null && $marker !== '' && $marker !== '?' && ! preg_match('/^\d+$/', $marker);
    }
}
