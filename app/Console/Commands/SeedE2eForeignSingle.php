<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Seed the "foreign single hypercite" fixture for
 * tests/e2e/specs/workflows/hypercite-single-deeplink.spec.js. Idempotent.
 *
 *   php artisan e2e:seed-foreign-single
 *
 * The spec exercises the deep-link path to a hypercite the viewer does NOT own
 * whose relationshipStatus is still 'single'. Such rows are excluded from every
 * bulk sync payload by the always-on singles filter
 * (DatabaseToIndexedDBController::getHypercites), so only the deep-link pin /
 * target exemption can deliver them. Before this command the spec needed a
 * hand-made row (E2E_HC_BOOK / E2E_HC_TARGET) and skipped on every run.
 *
 * Seeds (all via the BYPASSRLS `pgsql_admin` connection):
 *   - a non-admin user `e2eforeignauthor` (never the e2e user — the whole point
 *     is that the viewer is NOT the creator)
 *   - a PUBLIC book owned by that user, with a below-the-fold paragraph
 *   - one 'single' hypercite on that paragraph, created by that user, cited nowhere
 *
 * The book's content carries NO <u> — the client renders the underline from the
 * hypercite record, exactly as for a real single. Re-seeding resets nodes and
 * hypercites, so app runs that synced edits onto the book can't poison it.
 */
class SeedE2eForeignSingle extends Command
{
    protected $signature = 'e2e:seed-foreign-single';

    protected $description = 'Seed a public book owned by another user carrying a foreign "single" hypercite (idempotent)';

    public const USERNAME = 'e2eforeignauthor';
    public const EMAIL = 'e2e-foreign-author@redteam.local';
    public const BOOK = 'book_e2e_foreign_single';
    public const HYPERCITE_ID = 'hypercite_e2eforeign1';
    public const TARGET_LINE = 2000;

    private const QUOTE = 'a single hypercite is the residue of a copy event that nobody has pasted yet';

    public function handle(): int
    {
        $db = DB::connection('pgsql_admin');

        $user = $db->table('users')->where('email', self::EMAIL)->first();
        if (! $user) {
            $db->table('users')->insert([
                'name'              => self::USERNAME,
                'email'             => self::EMAIL,
                'email_verified_at' => now(),
                // Nobody logs in as this account; a random password keeps it inert.
                'password'          => Hash::make(Str::random(40)),
                'user_token'        => (string) Str::uuid(),
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
            $user = $db->table('users')->where('email', self::EMAIL)->first();
        }
        $db->table('users')->where('id', $user->id)->update(['is_admin' => false]);

        $book = self::BOOK;
        $nowMs = (int) (microtime(true) * 1000);
        $db->table('library')->updateOrInsert(['book' => $book], [
            'book'                   => $book,
            'title'                  => 'E2E Foreign Single Fixture',
            'author'                 => 'E2E Fixtures',
            'type'                   => 'book',
            'creator'                => $user->name,
            'creator_token'          => $user->user_token,
            'visibility'             => 'public',
            'listed'                 => false,
            'license'                => 'all-rights-reserved',
            'language'               => 'en',
            'has_nodes'              => true,
            'is_publisher_uploaded'  => false,
            'encrypted'              => false,
            'annotations_updated_at' => $nowMs,
            'timestamp'              => (string) $nowMs,
            'raw_json'               => json_encode(['book' => $book]),
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);

        // RESET nodes + hypercites (deterministic every seed).
        $db->table('nodes')->where('book', $book)->delete();
        $db->table('hypercites')->where('book', $book)->delete();

        $node = fn (int $line, string $tag, string $text) => [
            'book'       => $book,
            'startLine'  => $line,
            'chunk_id'   => 0,
            'node_id'    => "{$book}_e2efix_{$line}",
            'type'       => $tag,
            'content'    => '<' . $tag . ' id="' . $line . '" data-node-id="' . $book . '_e2efix_' . $line . '">' . $text . '</' . $tag . '>',
            'plainText'  => $text,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $rows = [$node(100, 'h1', 'E2E Foreign Single Fixture')];
        // Filler so the target sits below the fold — "renders and scrolls to it"
        // has nothing to prove if the whole book fits on one screen.
        foreach (range(1, 18) as $i) {
            $rows[] = $node(100 + $i * 100, 'p', "Filler paragraph {$i}. " . str_repeat('This fixture needs real scroll depth so that landing on the deep-linked hypercite is distinguishable from the top of the book. ', 3));
        }
        $targetText = 'Here is the passage: ' . self::QUOTE . ', and the deep link must still find it.';
        $rows[] = $node(self::TARGET_LINE, 'p', $targetText);
        $rows[] = $node(self::TARGET_LINE + 100, 'p', 'Closing paragraph after the target.');
        foreach ($rows as $row) {
            $db->table('nodes')->insert($row);
        }

        $nodeId = "{$book}_e2efix_" . self::TARGET_LINE;
        $start = mb_strpos($targetText, self::QUOTE);
        $db->table('hypercites')->insert([
            'book'               => $book,
            'hyperciteId'        => self::HYPERCITE_ID,
            'node_id'            => json_encode([$nodeId]),
            'charData'           => json_encode([$nodeId => ['charStart' => $start, 'charEnd' => $start + mb_strlen(self::QUOTE)]]),
            'citedIN'            => json_encode([]),
            'hypercitedText'     => self::QUOTE,
            'relationshipStatus' => 'single',
            'creator'            => $user->name,
            'creator_token'      => $user->user_token,
            'time_since'         => now()->timestamp,
            'raw_json'           => json_encode([]),
        ]);

        $this->info('Seeded ' . self::BOOK . ' with foreign single ' . self::HYPERCITE_ID . ' (creator ' . $user->name . ').');
        // Machine-readable line for specs that want to parse it.
        $this->line('E2E_HC_BOOK=' . self::BOOK);
        $this->line('E2E_HC_TARGET=' . self::HYPERCITE_ID);

        return self::SUCCESS;
    }
}
