<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Str;

/**
 * The held-work + node writers the /maintainer/hypercites e2e seeders share
 * (`e2e:seed-hypercite-console`, `e2e:seed-hypercite-soak`). Rows are written
 * on `pgsql_admin` exactly as a journal harvest leaves them: a canonical
 * source in the journal, a public unlisted version book, plain nodes.
 */
trait SeedsE2eHyperciteFixtures
{
    /** Upsert a canonical + held public version book; returns the canonical id. */
    private function work($admin, object $user, string $journalId, string $book, string $title): string
    {
        $canonicalId = $admin->table('library')->where('book', $book)->value('canonical_source_id');

        if (! $canonicalId) {
            $canonicalId = (string) Str::uuid();
            $admin->table('canonical_source')->insert([
                'id'                => $canonicalId,
                'title'             => $title,
                'journal_source_id' => $journalId,
                'is_oa'             => true,
                'auto_version_book' => $book,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        }

        $existing = $admin->table('library')->where('book', $book)->exists();
        $row = [
            'title'               => $title,
            'author'              => 'E2E Fixtures',
            'creator'             => $user->name,
            'creator_token'       => $user->user_token,
            'visibility'          => 'public',
            'listed'              => false,
            'has_nodes'           => true,
            'type'                => 'book',
            'raw_json'            => '[]',
            'timestamp'           => (int) round(microtime(true) * 1000),
            'canonical_source_id' => $canonicalId,
        ];
        if ($existing) {
            $admin->table('library')->where('book', $book)->update($row);
        } else {
            $admin->table('library')->insert($row + ['book' => $book, 'created_at' => now()]);
        }

        return $canonicalId;
    }

    private function node($admin, string $book, string $nodeId, int $line, string $html, string $type = 'p', int $chunk = 1): void
    {
        $admin->table('nodes')->insert([
            'book'       => $book,
            'node_id'    => $nodeId,
            'chunk_id'   => $chunk,
            'startLine'  => $line,
            'content'    => $html,
            'plainText'  => strip_tags($html),
            'type'       => $type,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
