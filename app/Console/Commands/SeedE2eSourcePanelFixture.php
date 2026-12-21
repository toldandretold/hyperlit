<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seed the book the source-panel e2e suite opens as a NON-owner
 * (tests/e2e/specs/sourceContainer/*). Idempotent; a test seam that refuses
 * production.
 *
 *   php artisan e2e:seed-source-panel-fixture
 *
 * A public COMMONS book — system-created (`canonicalizer_v1`, a system
 * conversion method), so nobody's account owns it. That is the shape that
 * renders the most panel for a reader who is not the owner: the citation,
 * downloads, the librarian line, reader actions and the commons tools (AI
 * citation review + harvester) inside the Tools drawer. The suite opens it
 * both logged in (the e2e user is not its creator) and anonymously.
 *
 * Uses the BYPASSRLS `pgsql_admin` connection (same rationale as SeedE2eFixtures).
 */
class SeedE2eSourcePanelFixture extends Command
{
    protected $signature = 'e2e:seed-source-panel-fixture';

    protected $description = 'Seed the public commons book the source-panel e2e suite opens as a non-owner (idempotent)';

    public const BOOK = 'book_e2e_source_panel_commons';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('e2e:seed-source-panel-fixture is a test seam and never runs in production.');

            return self::FAILURE;
        }

        $admin = DB::connection('pgsql_admin');
        $book = self::BOOK;
        $now = now();
        $ms = (string) (int) (microtime(true) * 1000);
        $title = 'Source Panel Fixture: On Commons Texts';

        $admin->table('library')->updateOrInsert(['book' => $book], [
            'book' => $book,
            'title' => $title,
            'author' => 'E2E Fixtures',
            'year' => 2024,
            'type' => 'article',
            'journal' => 'Journal of E2E Studies',
            'creator' => 'canonicalizer_v1',
            'creator_token' => null,
            'conversion_method' => 'jats_fulltext',
            'visibility' => 'public',
            'listed' => false,
            'language' => 'en',
            'license' => 'CC-BY-4.0',
            'has_nodes' => true,
            'is_publisher_uploaded' => false,
            'encrypted' => false,
            'bibtex' => "@article{{$book},\n  author = {E2E Fixtures},\n  title = {{$title}},\n  journal = {Journal of E2E Studies},\n  year = {2024}\n}",
            'annotations_updated_at' => (int) $ms,
            'timestamp' => $ms,
            'raw_json' => json_encode(['book' => $book, 'title' => $title]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $admin->table('nodes')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
        $paras = [
            ['h1', 'On Commons Texts'],
            ['p', 'A commons text is one no single account owns; whoever enriches it pays for their run, and every reader benefits.'],
            ['p', 'This fixture exists so the source panel can be opened by someone who is not its owner, and measured.'],
            ['p', 'Nothing in the panel should move once it is on screen: late answers belong in a drawer, or in a slot reserved from the start.'],
        ];
        foreach ($paras as $i => [$tag, $text]) {
            $line = ($i + 1) * 100;
            $nodeId = "{$book}_n{$line}";
            $admin->table('nodes')->insert([
                'book' => $book, 'startLine' => $line, 'chunk_id' => 0,
                'node_id' => $nodeId, 'type' => $tag, 'footnotes' => '[]',
                'content' => "<{$tag} id=\"{$line}\" data-node-id=\"{$nodeId}\">{$text}</{$tag}>",
                'plainText' => $text,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->info("Seeded: {$book} (public commons book, no owner).");

        return self::SUCCESS;
    }
}
