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
 * Plus ONE public machine translation of it (translated_from = the commons
 * book), so the panel's Versions row has a real edition to draw from the
 * server's version_hint on its first frame, and the translation copy has a
 * real lineage for its provenance note.
 *
 * Uses the BYPASSRLS `pgsql_admin` connection (same rationale as SeedE2eFixtures).
 */
class SeedE2eSourcePanelFixture extends Command
{
    protected $signature = 'e2e:seed-source-panel-fixture';

    protected $description = 'Seed the public commons book the source-panel e2e suite opens as a non-owner (idempotent)';

    public const BOOK = 'book_e2e_source_panel_commons';

    /** A public machine translation OF the commons book — its one other edition. */
    public const TRANSLATION = 'book_e2e_source_panel_commons_zh';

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

        $zh = self::TRANSLATION;
        $zhTitle = 'Source Panel Fixture: On Commons Texts（中文）';
        $admin->table('library')->updateOrInsert(['book' => $zh], [
            'book' => $zh,
            'title' => $zhTitle,
            'author' => 'E2E Fixtures',
            'year' => 2024,
            'type' => 'article',
            'creator' => 'e2e_translator',
            'creator_token' => null,
            'visibility' => 'public',
            'listed' => false,
            'language' => 'zh-Hans',
            'license' => 'CC-BY-4.0',
            'has_nodes' => true,
            'is_publisher_uploaded' => false,
            'encrypted' => false,
            'translated_from' => $book,
            'translation_target' => 'zh-Hans',
            'human_reviewed_at' => null,
            'bibtex' => "@article{{$zh},\n  author = {E2E Fixtures},\n  title = {{$zhTitle}},\n  year = {2024}\n}",
            'annotations_updated_at' => (int) $ms,
            'timestamp' => $ms,
            'raw_json' => json_encode([
                'book' => $zh, 'title' => $zhTitle,
                'translated_from' => $book, 'translation_target' => 'zh-Hans',
                'translation_model' => 'accounts/fireworks/models/kimi-k3',
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $admin->table('nodes')->where('book', $zh)->delete();
        foreach ([['h1', '论公共文本'], ['p', '公共文本不属于任何单一账户。']] as $i => [$tag, $text]) {
            $line = ($i + 1) * 100;
            $nodeId = "{$zh}_n{$line}";
            $admin->table('nodes')->insert([
                'book' => $zh, 'startLine' => $line, 'chunk_id' => 0,
                'node_id' => $nodeId, 'type' => $tag, 'footnotes' => '[]',
                'content' => "<{$tag} id=\"{$line}\" data-node-id=\"{$nodeId}\">{$text}</{$tag}>",
                'plainText' => $text,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->info("Seeded: {$book} (public commons book, no owner) + its translation {$zh}.");

        return self::SUCCESS;
    }
}
