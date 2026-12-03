<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SeedsE2eHyperciteFixtures;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seed (and RESET) the fixture for the long-session hypercite review soak
 * (tests/e2e/specs/maintainer/hypercite-review-soak.spec.js): a journal whose
 * candidates make the two reader panes do every kind of switch a reviewer
 * puts them through in a sitting:
 *
 *   - THREE cited books, so the cited pane changes BOOK between rows (the
 *     console spec's fixture cites one book, so a wrong-book pane was
 *     invisible to it);
 *   - citing books carrying TWO candidates against different cited books, so
 *     the citing pane takes its same-document path (the about:blank hop)
 *     while the cited pane switches book;
 *   - a candidate with THREE match locations (the ↑↓ occurrence picker);
 *   - a BLOCKQUOTE candidate (whole-node mark on a node other than the
 *     citation's);
 *   - every target deep in a 160-node book (second chunk), so the hash jump
 *     has to load and scroll, not just render the first chunk.
 *
 * Its own journal slug and book ids — the console spec's `.first()` row is
 * untouched. Prints the candidates as a manifest on the last line
 * (`MANIFEST {json}`) so the spec never hard-codes an id twice.
 */
class SeedE2eHyperciteSoak extends Command
{
    use SeedsE2eHyperciteFixtures;

    protected $signature = 'e2e:seed-hypercite-soak {--email= : e2e user email (default: E2E_USER_EMAIL or what@na.com)}';

    protected $description = 'Seed the multi-book candidate fixture for the /maintainer/hypercites soak e2e (idempotent)';

    public const JOURNAL_SLUG = 'e2e-hypercite-soak';

    private const NODES_PER_BOOK = 160;

    /** Cited books: book id => [title, author, year, quote, the node lines carrying the quote]. */
    private const CITED = [
        'book_e2e_hxs_cited_a' => ['Soak Cited Alpha', 'Alvarez', 2019,
            'the enclosure of the digital commons proceeds by stealth', [130]],
        'book_e2e_hxs_cited_b' => ['Soak Cited Beta', 'Baptiste', 2020,
            'platform labour is organised through algorithmic management', [120]],
        // Three occurrences, ranked body-first like the detector: 140, then 20, then 155.
        'book_e2e_hxs_cited_c' => ['Soak Cited Gamma', 'Castells', 2021,
            'the general intellect becomes a source of rent extraction', [140, 20, 155]],
    ];

    /**
     * Citing books and their candidates: [cited book, citing node line, kind].
     * Kind `inline` = a quoted span beside the citation; `blockquote` = the
     * quote is the node BEFORE the citation's paragraph; `multi` = inline with
     * every occurrence of the cited quote offered.
     */
    private const CITING = [
        'book_e2e_hxs_citing_1' => ['Soak Citing One', [
            ['book_e2e_hxs_cited_a', 110, 'inline'],
            ['book_e2e_hxs_cited_b', 125, 'inline'],
        ]],
        'book_e2e_hxs_citing_2' => ['Soak Citing Two', [
            ['book_e2e_hxs_cited_c', 105, 'multi'],
        ]],
        'book_e2e_hxs_citing_3' => ['Soak Citing Three', [
            ['book_e2e_hxs_cited_a', 115, 'inline'],
            ['book_e2e_hxs_cited_c', 128, 'inline'],
        ]],
        'book_e2e_hxs_citing_4' => ['Soak Citing Four', [
            ['book_e2e_hxs_cited_b', 119, 'blockquote'],
        ]],
        'book_e2e_hxs_citing_5' => ['Soak Citing Five', [
            ['book_e2e_hxs_cited_c', 108, 'inline'],
            ['book_e2e_hxs_cited_a', 130, 'inline'],
        ]],
        'book_e2e_hxs_citing_6' => ['Soak Citing Six', [
            ['book_e2e_hxs_cited_b', 112, 'inline'],
            ['book_e2e_hxs_cited_c', 122, 'inline'],
        ]],
    ];

    public function handle(): int
    {
        $email = $this->option('email') ?: env('E2E_USER_EMAIL', 'what@na.com');
        $admin = DB::connection('pgsql_admin');

        $user = $admin->table('users')->where('email', $email)->first();
        if (! $user) {
            $this->error("No user with email {$email} — create the e2e user first (see tests/e2e/README.md).");

            return self::FAILURE;
        }
        if (! ($user->is_admin ?? false)) {
            $admin->table('users')->where('id', $user->id)->update(['is_admin' => true]);
        }

        // ── Wipe the previous run ──
        $citingBooks = array_keys(self::CITING);
        $citedBooks = array_keys(self::CITED);
        $allBooks = array_merge($citingBooks, $citedBooks);
        $admin->table('hypercite_candidates')->whereIn('citing_book', $citingBooks)->delete();
        $admin->table('hypercites')->whereIn('book', $citedBooks)->delete();
        $admin->table('nodes')->whereIn('book', $allBooks)->delete();
        $admin->table('bibliography')->whereIn('book', $allBooks)->delete();

        // ── Journal ──
        $journalId = $admin->table('journal_sources')->where('slug', self::JOURNAL_SLUG)->value('id');
        if (! $journalId) {
            $journalId = (string) Str::uuid();
            $admin->table('journal_sources')->insert([
                'id'                 => $journalId,
                'openalex_source_id' => 'SE2EHXS',
                'display_name'       => 'E2E Hypercite Soak Journal',
                'publisher'          => 'E2E Press',
                'slug'               => self::JOURNAL_SLUG,
                'is_diamond'         => true,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
        }

        // ── Cited books: filler prose with the quote planted at its lines ──
        $cited = [];
        foreach (self::CITED as $book => [$title, $author, $year, $quote, $lines]) {
            $canonical = $this->work($admin, $user, $journalId, $book, $title);
            $locations = [];
            for ($line = 1; $line <= self::NODES_PER_BOOK; $line++) {
                $nodeId = "{$book}_n{$line}";
                $text = in_array($line, $lines, true)
                    ? "Paragraph {$line} of {$title}. Here the argument is that {$quote} in every case examined."
                    : "Paragraph {$line} of {$title}. " . $this->filler($line);
                $html = '<p id="' . $line . '" data-node-id="' . $nodeId . '">' . e($text) . '</p>';
                $this->node($admin, $book, $nodeId, $line, $html, 'p', $this->chunkOf($line));
                if (in_array($line, $lines, true)) {
                    $start = mb_strpos($text, $quote);
                    $locations[$line] = [
                        'node_ids'           => [$nodeId],
                        'char_data'          => [$nodeId => ['charStart' => $start, 'charEnd' => $start + mb_strlen($quote)]],
                        'method'             => 'exact',
                        'score'              => 1.0,
                        'cited_content_hash' => sha1($html),
                    ];
                }
            }
            // Ranked order = the order the lines are declared in.
            $cited[$book] = [
                'canonical' => $canonical,
                'title'     => $title,
                'author'    => $author,
                'year'      => $year,
                'quote'     => $quote,
                'locations' => array_map(fn ($l) => $locations[$l], $lines),
            ];
        }

        // ── Citing books + candidates ──
        $manifest = [];
        foreach (self::CITING as $book => [$title, $cands]) {
            $canonical = $this->work($admin, $user, $journalId, $book, $title);
            $special = [];
            foreach ($cands as [$citedBook, $line, $kind]) {
                $special[$line] = [$citedBook, $kind];
                if ($kind === 'blockquote') {
                    $special[$line - 1] = [$citedBook, 'blockquote-body'];
                }
            }

            for ($line = 1; $line <= self::NODES_PER_BOOK; $line++) {
                $nodeId = "{$book}_n{$line}";
                $chunk = $this->chunkOf($line);
                if (! isset($special[$line])) {
                    $html = '<p id="' . $line . '" data-node-id="' . $nodeId . '">Paragraph ' . $line . ' of '
                        . e($title) . '. ' . e($this->filler($line + 7)) . '</p>';
                    $this->node($admin, $book, $nodeId, $line, $html, 'p', $chunk);
                    continue;
                }

                [$citedBook, $kind] = $special[$line];
                $c = $cited[$citedBook];
                $ref = 'ref_' . substr($citedBook, -1) . $c['year'];
                $cite = '(<a href="#' . $ref . '" class="in-text-citation">' . $c['author'] . ', ' . $c['year'] . '</a>: 12)';

                if ($kind === 'blockquote-body') {
                    $html = '<blockquote id="' . $line . '" data-node-id="' . $nodeId . '"><p>' . e(ucfirst($c['quote'])) . ', and the record shows it plainly.</p></blockquote>';
                    $this->node($admin, $book, $nodeId, $line, $html, 'blockquote', $chunk);
                    continue;
                }

                $html = $kind === 'blockquote'
                    ? '<p id="' . $line . '" data-node-id="' . $nodeId . '">So writes ' . $c['author'] . ' ' . $cite . ', closing the passage above.</p>'
                    : '<p id="' . $line . '" data-node-id="' . $nodeId . '">At line ' . $line . ' the study notes that "'
                        . e($c['quote']) . '" ' . $cite . ' before moving on.</p>';
                $this->node($admin, $book, $nodeId, $line, $html, 'p', $chunk);

                $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $marker = mb_strlen(html_entity_decode(
                    strip_tags(substr($html, 0, (int) strpos($html, '<a href="#' . $ref . '"'))),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ));
                $locations = $kind === 'multi' ? $c['locations'] : [$c['locations'][0]];
                $quoteNode = $kind === 'blockquote' ? "{$book}_n" . ($line - 1) : $nodeId;

                if (! $admin->table('bibliography')->where('book', $book)->where('referenceId', $ref)->exists()) {
                    $admin->table('bibliography')->insert([
                        'book'                => $book,
                        'referenceId'         => $ref,
                        'content'             => "{$c['author']} ({$c['year']}) {$c['title']}.",
                        'canonical_source_id' => $c['canonical'],
                        'match_method'        => 'doi',
                        'created_at'          => now(),
                        'updated_at'          => now(),
                    ]);
                }

                $id = (string) Str::uuid();
                $first = $locations[0];
                $admin->table('hypercite_candidates')->insert([
                    'id'                         => $id,
                    'journal_source_id'          => $journalId,
                    'citing_canonical_source_id' => $canonical,
                    'cited_canonical_source_id'  => $c['canonical'],
                    'citing_book'                => $book,
                    'cited_book'                 => $citedBook,
                    'is_internal'                => true,
                    'reference_id'               => $ref,
                    'occurrence_index'           => 0,
                    'citing_node_id'             => $nodeId,
                    'marker_offset'              => $marker,
                    'claim_start'                => 0,
                    'claim_end'                  => mb_strlen($plain),
                    'has_quote'                  => true,
                    'quote_kind'                 => $kind === 'blockquote' ? 'blockquote' : 'inline',
                    'quote_text'                 => $c['quote'],
                    'quote_node_id'              => $quoteNode,
                    'citing_content_hash'        => sha1($html),
                    'match_node_ids'             => json_encode($first['node_ids']),
                    'match_char_data'            => json_encode($first['char_data']),
                    'match_method'               => 'exact',
                    'match_score'                => 1.0,
                    'match_occurrences'          => count($locations),
                    'match_locations'            => json_encode($locations),
                    'match_location_index'       => 0,
                    'cited_content_hash'         => $first['cited_content_hash'],
                    'status'                     => 'matched',
                    'created_at'                 => now(),
                    'updated_at'                 => now(),
                ]);

                $manifest[] = [
                    'id'             => $id,
                    'citing_book'    => $book,
                    'citing_title'   => $title,
                    'cited_book'     => $citedBook,
                    'cited_title'    => $c['title'],
                    'citing_node_id' => $nodeId,
                    'quote_node_id'  => $quoteNode,
                    'quote_kind'     => $kind === 'blockquote' ? 'blockquote' : 'inline',
                    'quote'          => $c['quote'],
                    'cited_nodes'    => array_map(fn ($l) => $l['node_ids'][0], $locations),
                ];
            }
        }

        $this->info('Seeded /maintainer/hypercites/' . self::JOURNAL_SLUG . ' with ' . count($manifest)
            . ' matched candidates across ' . count(self::CITING) . ' citing books → ' . count(self::CITED) . ' cited books.');
        $this->line('MANIFEST ' . json_encode(['slug' => self::JOURNAL_SLUG, 'candidates' => $manifest]));

        return self::SUCCESS;
    }

    /** ~100 nodes per chunk, the reader's own batching. */
    private function chunkOf(int $line): int
    {
        return intdiv($line - 1, 100);
    }

    private function filler(int $n): string
    {
        $lines = [
            'The fieldwork ran across two seasons and four sites.',
            'Interviews were transcribed and coded in two passes.',
            'Nothing here bears on the citation under review.',
            'The archive holds the correspondence for the period.',
            'Several respondents declined to be recorded.',
        ];

        return $lines[$n % count($lines)];
    }
}
