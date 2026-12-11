<?php

namespace App\Services\Conversion;

/**
 * What a born-digital source (an EPUB, a saved HTML page) itself says about its structure, so the
 * lint can tell "the converter did this" from "the source prints it this way".
 *
 * A PDF has no structure to ask — its paragraphs are the converter's reading of ink — so every
 * split sentence there is the converter's. An EPUB is different: its paragraphs, headings and
 * raised numbers are the publisher's markup, and a converter that carries them over faithfully
 * has done its job even when the result looks wrong. marxists.org's Civil War in France breaks
 * "…contrived to grasp in the name of his ⏎ bastards, a large succession…" into two `<p>`s at a
 * manuscript page break; Theories of Surplus-Value prints a note number as a bare `<sup>` with
 * no note behind it. Neither is something a converter fix could change, and listing them beside
 * real defects buries the real ones (prod 2026-11-26: 217 of ~470 findings on the first
 * marxists.org shelf).
 *
 * Read with regular expressions, not a DOM: this runs for every book of a shelf, the answer is
 * a few sets of folded strings, and a tolerant scan is right for markup we do not control.
 */
class SourceWitness
{
    private const OPENING_CHARS = 40;
    private const BLOCKS = 'p|li|h[1-6]|blockquote|dd|dt|td|th|div|pre|caption|figcaption';

    /**
     * @return array{blocks: array<string, string>, headings: list<string>, bare_sups: array<string, true>, quotes?: array<string, true>, mojibake?: array<string, true>, block_counts?: array<string, int>}|null
     *         null when the book has no born-digital source on disk
     */
    public static function for(string $book): ?array
    {
        $documents = self::documents(resource_path("markdown/{$book}"));
        if ($documents === []) {
            return null;
        }

        $out = ['blocks' => [], 'headings' => [], 'bare_sups' => [], 'quotes' => [], 'mojibake' => [], 'block_counts' => []];
        foreach ($documents as $html) {
            self::read($html, $out);
        }

        return $out;
    }

    /** @param array{blocks: array<string, string>, headings: list<string>, bare_sups: array<string, true>, quotes?: array<string, true>, mojibake?: array<string, true>, block_counts?: array<string, int>} $out */
    public static function read(string $html, array &$out): void
    {
        // Every block's opening words. A paragraph of the converted book that opens the same way
        // was a block of its own in the source.
        if (preg_match_all('/<(?:' . self::BLOCKS . ')\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$tag, $at]) {
                $opening = self::opening(substr($html, $at + strlen($tag), 600));
                if (strlen($opening) >= 8) {
                    // How often the source prints a block opening this way: a passage the source
                    // itself repeats (one article quoted in two prefaces) is not a page stitched twice.
                    // Counted per opening tag, so a <blockquote><p> pair counts once.
                    if (stripos($tag, '<blockquote') !== 0 && stripos($tag, '<div') !== 0) {
                        $out['block_counts'][$opening] = ($out['block_counts'][$opening] ?? 0) + 1;
                    }
                    // The block's styling class, kept so a block the source starts mid-sentence can
                    // say WHICH style did it ("" when unstyled; never null, so isset() still works).
                    $class = preg_match('/\bclass="([^"]*)"/i', $tag, $cm) ? trim($cm[1]) : '';
                    if (($out['blocks'][$opening] ?? '') === '' || $out['blocks'][$opening] === true) {
                        $out['blocks'][$opening] = $class;
                    }
                }
                // A source <blockquote> keys on nothing above: its opening stops at the <p> inside it,
                // and that <p class="fst"> then overwrites the class. So its quoted text is recorded
                // on its own — Connolly's "observe a day's fast…" and Draper's "came mostly from the
                // big-bourgeois circles…" are quotations the SOURCE sets inside their lead-in sentence,
                // and both were listed as false blockquotes and checked by hand only to be real.
                if (stripos($tag, '<blockquote') === 0) {
                    $inner = preg_replace('/^(?:\s*<(?:p|div)\b[^>]*>)+/i', '', substr($html, $at + strlen($tag), 600)) ?? '';
                    $quoted = self::opening($inner);
                    if (strlen($quoted) >= 8) {
                        $out['quotes'][$quoted] = true;
                    }
                }
            }
        }
        if (preg_match_all('/<(h[1-6])\b[^>]*>(.*?)<\/\1>/is', $html, $m)) {
            foreach ($m[2] as $inner) {
                // Without its note marker, as the lint reads the book's heading: "Postal telegram to
                // Comrade Polonsky [1], copies to …" (Walters' Military Writings vol. 4) folded with its
                // "1" and never matched the book's renumbered heading, so the source's own long title
                // was listed as a paragraph promoted to a heading.
                $folded = self::fold(preg_replace('/<sup\b[^>]*>.*?<\/sup>/is', '', $inner) ?? $inner);
                if (strlen($folded) >= 8) {
                    $out['headings'][] = $folded;
                }
            }
        }
        // Mis-decoded text the source page itself prints ("Cadets Â la Struve", Lenin): the book
        // carried it over faithfully, and the lint should say whose it is.
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match_all(ConversionLint::MOJIBAKE, $plain, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$run, $at]) {
                $out['mojibake'][ConversionLint::mojibakeKey(substr($plain, 0, $at), $run)] = true;
            }
        }
        // A raised number the source never linked to anything.
        if (preg_match_all('/<sup\b[^>]*>\s*(\d{1,3})\s*<\/sup>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $i => [$tag, $at]) {
                $out['bare_sups'][self::supKey(substr($html, max(0, $at - 400), min(400, $at)), $m[1][$i][0])] = true;
            }
        }
    }

    /** The folded opening of a run of markup — what `blocks` is keyed by. */
    public static function opening(string $markup): string
    {
        // Stop at the block's own end, so a short paragraph is not keyed with its neighbour's words.
        $markup = preg_split('/<\/?(?:' . self::BLOCKS . '|table|ul|ol)\b/i', $markup, 2)[0] ?? '';
        // A note marker reads "[1]" in the source and whatever the book renumbered it to here.
        $markup = preg_replace('/<sup\b[^>]*>.*?<\/sup>/is', '', $markup) ?? $markup;

        return substr(self::fold($markup), 0, self::OPENING_CHARS);
    }

    /** Identity of one raised number: the words just before it, and the number. */
    public static function supKey(string $markupBefore, string $number): string
    {
        // Only the words of its OWN block: the book holds one block per node, so the paragraph
        // before is not there to compare.
        $pieces = preg_split('/<\/?(?:' . self::BLOCKS . '|table|ul|ol)\b[^>]*>/i', $markupBefore) ?: [''];

        return substr(self::fold((string) end($pieces)), -24) . '^' . $number;
    }

    public static function fold(string $markup): string
    {
        $text = html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower($text)) ?? '';
    }

    /** @return list<string> the source's documents, as markup */
    private static function documents(string $dir): array
    {
        // A PDF's book may also hold the landing page it was fetched from. That page is not
        // what was converted and must never vouch for the conversion.
        if (is_file("{$dir}/original.pdf")) {
            return [];
        }
        // The import already unpacked the EPUB beside the original.
        $unpacked = glob("{$dir}/epub_original/{*,*/*,*/*/*}.{xhtml,html,htm}", GLOB_BRACE) ?: [];
        if ($unpacked !== []) {
            return array_values(array_filter(array_map(fn ($p) => (string) @file_get_contents($p), $unpacked)));
        }

        if (is_file("{$dir}/original.epub") && class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            $out = [];
            if ($zip->open("{$dir}/original.epub") === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (preg_match('/\.x?html?$/i', $name)) {
                        $out[] = (string) $zip->getFromIndex($i);
                    }
                }
                $zip->close();
            }
            if ($out !== []) {
                return $out;
            }
        }

        foreach (['original.html', 'fetched_page.html'] as $file) {
            if (is_file("{$dir}/{$file}")) {
                return [(string) file_get_contents("{$dir}/{$file}")];
            }
        }

        return [];
    }
}
