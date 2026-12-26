<?php

namespace App\Services\Footnotes;

use App\Jobs\WarmBookCacheJob;
use App\Services\Annotations\CharDataRecalculator;
use App\Services\BookCache;
use App\Services\E2ee\EncryptedBookGuard;
use Illuminate\Support\Facades\DB;

/**
 * Rewrites ONE stored book so its footnote numbers are the ones a reader's browser
 * computes (FootnoteDisplayNumbers — reference order). After this, the browser's
 * renumber is a no-op for the book, crawlers and the prerender see the same numbers
 * as JS readers, and no reader's browser tries to sync a "correction".
 *
 * Mirrors exactly what the browser rewrites: the main-text sups. `footnotes[].marker`
 * keeps the printed number (FootnoteDisplayNumbers explains why), and the empty
 * `<a fn-count-id>` anchor inside a footnote's own definition is invisible and the
 * browser never touches it either, so both are left.
 *
 * Per changed node: content, plainText (only when the stored plainText is
 * one of the two derivations we can reproduce — otherwise it is left and counted), and
 * the hyperlight/hypercite offsets (CharDataRecalculator — the marker digits are part of
 * the text those offsets measure, so "146" → "5" moves everything after it).
 * Per changed book: library.timestamp bump, BookCache invalidate, rewarm.
 *
 * The nodes versioning trigger is left ON: the old numbering is honestly a prior
 * version, and disabling it would take a table-wide lock on prod.
 */
final class FootnoteDisplayNumberAligner
{
    public function __construct(private BookCache $cache) {}

    /**
     * @return array{book: string, nodes_changed: int, plaintext_updated: int, plaintext_kept: int, annotations_moved: int, skipped: ?string, sample: ?array}
     */
    public function alignBook(string $book, bool $apply): array
    {
        $report = [
            'book' => $book, 'nodes_changed' => 0, 'plaintext_updated' => 0,
            'plaintext_kept' => 0, 'annotations_moved' => 0, 'skipped' => null, 'sample' => null,
        ];

        if (EncryptedBookGuard::isEncrypted($book)) {
            $report['skipped'] = 'encrypted';

            return $report;
        }

        $db = DB::connection('pgsql_admin');
        $rows = $db->table('nodes')
            ->where('book', $book)
            ->select('node_id', 'startLine', 'content', 'footnotes', 'plainText')
            ->get();
        if ($rows->isEmpty()) {
            return $report;
        }

        $map = FootnoteDisplayNumbers::mapFor($rows->all());
        if ($map === []) {
            return $report;
        }

        $updates = [];
        $contents = [];
        foreach ($rows as $row) {
            $newContent = FootnoteDisplayNumbers::applyToContent($row->content, $map);
            if ($newContent === null) {
                continue;
            }

            $set = ['content' => $newContent];
            $newPlain = self::rederivePlainText($row->plainText, (string) $row->content, $newContent);
            if ($newPlain !== null) {
                $set['plainText'] = $newPlain;
                $report['plaintext_updated']++;
            } else {
                $report['plaintext_kept']++;
            }
            if ($row->node_id) {
                $contents[(string) $row->node_id] = ['old' => (string) $row->content, 'new' => $newContent];
            }

            $report['nodes_changed']++;
            if ($report['sample'] === null) {
                // A window around the first marker that changed, not the node's opening.
                $before = strip_tags((string) $row->content);
                $after = strip_tags($newContent);
                $at = strspn($before ^ $after, "\0");
                $from = max(0, $at - 60);
                $report['sample'] = [
                    'startLine' => (string) $row->startLine,
                    'before' => '…'.substr($before, $from, 120).'…',
                    'after' => '…'.substr($after, $from, 120).'…',
                ];
            }
            $updates[] = [$row, $set];
        }

        if (! $apply || $updates === []) {
            return $report;
        }

        $db->transaction(function () use ($db, $book, $updates) {
            foreach ($updates as [$row, $set]) {
                $q = $db->table('nodes')->where('book', $book);
                $row->node_id ? $q->where('node_id', $row->node_id) : $q->where('startLine', $row->startLine);
                $q->update($set + ['updated_at' => now()]);
            }
        });

        if ($contents !== []) {
            $report['annotations_moved'] = CharDataRecalculator::recalcForNodes($book, $contents);
        }

        $nowMs = (int) round(microtime(true) * 1000);
        $db->table('library')->where('book', $book)->update([
            'timestamp' => DB::raw('GREATEST('.$nowMs.', COALESCE(timestamp, 0) + 1)'),
        ]);
        $this->cache->invalidate($book);
        WarmBookCacheJob::dispatch($book);

        return $report;
    }

    /**
     * The new plainText, or null when the stored one is not a derivation we can
     * reproduce (a library card's citation text, a crafted review summary, a latex
     * node's readable form) — then it is left alone rather than guessed at.
     */
    private static function rederivePlainText(?string $stored, string $oldContent, string $newContent): ?string
    {
        if ($stored === null) {
            return null;
        }
        // The editor-sync / harvest derivation (EncryptedBookGuard::plainTextFor).
        if ($stored === strip_tags($oldContent)) {
            return strip_tags($newContent);
        }
        // The Python importer's derivation (finalize.node_plain_text): decoded text,
        // whitespace runs collapsed, trimmed.
        $py = fn (string $html) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($stored === $py($oldContent)) {
            return $py($newContent);
        }

        return null;
    }
}
