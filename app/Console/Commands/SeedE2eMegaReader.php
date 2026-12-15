<?php

namespace App\Console\Commands;

use App\Models\PgHyperlight;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seed the two deterministic books the mega-reader e2e suite drives
 * (tests/e2e/specs/workflows/mega-reader.spec.js). Idempotent — every run RESETS both books,
 * their footnote / annotation sub-books and anything earlier runs created on them (highlights
 * made inside footnote cards, synced sub-book library rows). A test seam: refuses production.
 *
 *   php artisan e2e:seed-mega-reader
 *
 * A (book_e2e_mega_a, owned by the e2e user):
 *   - MEGA_NODES paragraphs over several chunks, so the rail's whole-book list must outgrow
 *     what is rendered (the list is built from IndexedDB, not the DOM);
 *   - a footnote on every other paragraph, in the current format (the <sup>'s id IS the
 *     footnoteId), each with preview_nodes AND sub-book nodes — opening a card must read, never
 *     create on the server;
 *   - three highlights with annotation sub-books (the first note cites a work; the third note has
 *     a footnote that cites one), plus a highlight inside footnote 2 whose note cites one, and a
 *     citation in footnote 3's own text — citations at every depth, each reference keyed by its
 *     sub-book;
 *   - one ↗ citing link to B (a coupled hypercite), so following it opens B as a book column.
 * B (book_e2e_mega_b): the cited book, holding the hypercite row whose underline is the ↗'s target.
 */
class SeedE2eMegaReader extends Command
{
    protected $signature = 'e2e:seed-mega-reader
        {--email= : e2e user email (default: E2E_USER_EMAIL or what@na.com)}
        {--positions-only : only forget saved reading positions (each test starts at the top)}';

    protected $description = 'Seed the mega-reader e2e fixture books (idempotent; resets prior runs)';

    public const BOOK_A = 'book_e2e_mega_a';

    public const BOOK_B = 'book_e2e_mega_b';

    public const HYPERCITE = 'hypercite_e2emega';

    /** A third book that ALSO cites B (making B's second passage a "poly" hypercite). */
    public const BOOK_C = 'book_e2e_mega_c';

    /** B's second passage, cited by both A (line 7) and C. */
    public const HYPERCITE_POLY = 'hypercite_e2emegapoly';

    /** The same passage of B, ALSO cited by C alone: the two overlap completely, so it renders
     *  as one `u#hypercite_overlapping_…` segment and no `u` carries either hypercite's id. */
    public const HYPERCITE_OVER = 'hypercite_e2emegaover';

    /** B line 5, cited WHOLE by C … */
    public const HYPERCITE_WIDE = 'hypercite_e2emegawide';

    /** … with one sentence inside it cited separately (by C again): a PARTIAL overlap, so the
     *  wide one renders as three pieces (before / the shared overlap / after) — the case that drew
     *  three bands into one rail card. */
    public const HYPERCITE_NARROW = 'hypercite_e2emeganarrow';

    public const WIDE_TEXT = 'A long passage of B, cited whole. Inside it one sentence is cited on its own. And then the passage carries on after it.';

    public const NARROW_TEXT = 'Inside it one sentence is cited on its own.';

    /** A passage of A (line 9) cited BACK by B and C — hypercites run in both directions. */
    public const HYPERCITE_BACK = 'hypercite_e2emegaback';

    /** A passage DEEP in A (line 901, chunk 9 — never in the first chunk), cited from C. */
    public const HYPERCITE_DEEP = 'hypercite_e2emegadeep';

    public const DEEP_LINE = 901;

    /** A passage of B cited by an ↗ INSIDE A's footnote 5 (a hypercite living in a note). */
    public const HYPERCITE_FN = 'hypercite_e2emegafn';

    public const FN_TEXT = 'A passage of B that a footnote of A cites.';

    /** Overlaps HL_e2emega_1 on paragraph 3 ("Paragraph" is under both). No note. */
    public const HL_OVERLAP = 'HL_e2emega_over';

    /** Runs to the end of paragraph 2, over its footnote marker. No note. */
    public const HL_OVER_FN = 'HL_e2emega_overfn';

    /** One work cited FOUR times in A's text: paragraphs 11, 13 (twice) and 17 — one card each. */
    public const REPEAT_CITATION_REF = 'Ref1790000000004_e2er';

    public const REPEAT_CITATION_TEXT = 'E. P. Thompson, <i>The Making of the English Working Class</i> (1963).';

    public const REPEAT_CITATION_LINES = [11, 13, 13, 17];

    /** An author-date citation inside the first highlight's note (a sub-book). */
    public const CITATION_REF = 'Ref1790000000000_e2ec';

    public const CITATION_TEXT = 'G. A. Cohen, <i>Karl Marx\'s Theory of History</i> (1979).';

    /** A footnote inside the third highlight's note, citing a work. */
    public const NOTE_FN = 'Fn1790000000900_e2en';

    public const NOTE_FN_CITATION_REF = 'Ref1790000000003_e2eg';

    public const NOTE_FN_CITATION_TEXT = 'Karl Polanyi, <i>The Great Transformation</i> (1944).';

    /** A citation written directly in footnote 3's text. */
    public const FN_CITATION_REF = 'Ref1790000000002_e2ef';

    public const FN_CITATION_TEXT = 'Rosa Luxemburg, <i>The Accumulation of Capital</i> (1913).';

    /** A highlight inside footnote 2, its note carrying a citation (three columns deep). */
    public const DEEP_HL = 'HL_e2emega_infn';

    public const DEEP_CITATION_REF = 'Ref1790000000001_e2ed';

    public const DEEP_CITATION_TEXT = 'Karl Marx, <i>Capital, Volume I</i> (1867).';

    /** Sized like the real book that felt slow (~1,100 footnotes): the suite measures THAT case. */
    public const NODES = 1100;

    /** HL_e2emega_2 is deleted by the card-delete test; HL_e2emega_3's note carries a footnote. */
    public const HIGHLIGHTS = ['HL_e2emega_1' => 3, 'HL_e2emega_2' => 41, 'HL_e2emega_3' => 61];

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('e2e:seed-mega-reader is a test seam and never runs in production.');

            return self::FAILURE;
        }

        $email = $this->option('email') ?: env('E2E_USER_EMAIL', 'what@na.com');
        $db = DB::connection('pgsql_admin');
        $user = $db->table('users')->where('email', $email)->first();
        if (! $user) {
            $this->error("No user with email {$email} — create the e2e user first (see tests/e2e/README.md).");

            return self::FAILURE;
        }

        if ($this->option('positions-only')) {
            $this->forgetPositions($db);

            return self::SUCCESS;
        }

        $this->purge($db);
        $this->seedBookA($db, $user);
        $this->seedBookB($db, $user);
        $this->seedBookC($db, $user);

        // Warm the prerender like a real, already-read book: the server then ships the first
        // chunk (↗ links included) BEFORE any script runs — the window the early-click test needs.
        foreach ([self::BOOK_A, self::BOOK_B, self::BOOK_C] as $book) {
            app(\App\Services\BookCache::class)->warm($book);
        }

        $this->info('Seeded: '.self::BOOK_A.' + '.self::BOOK_B.' + '.self::BOOK_C.' (mega-reader fixtures).');

        return self::SUCCESS;
    }

    private function purge($db): void
    {
        foreach ([self::BOOK_A, self::BOOK_B, self::BOOK_C] as $book) {
            $db->table('nodes')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
            $db->table('hyperlights')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
            $db->table('hypercites')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
            $db->table('footnotes')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
            $db->table('library')->where('book', 'like', $book.'/%')->delete();
            $db->table('bibliography')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
            // The server's file cache of the book AND its sub-books (nested under it): a stale
            // cached note would otherwise be served over the freshly seeded one.
            app(\App\Services\BookCache::class)->invalidate($book);
        }
        $this->forgetPositions($db);
    }

    /** A previous test's scroll is restored as the reader's saved position on the next load. */
    private function forgetPositions($db): void
    {
        foreach ([self::BOOK_A, self::BOOK_B, self::BOOK_C] as $book) {
            $db->table('user_reading_positions')->where('book', $book)->orWhere('book', 'like', $book.'/%')->delete();
        }
    }

    private function libraryRow(object $user, string $book, string $title): array
    {
        $now = (int) (microtime(true) * 1000);

        return [
            'book' => $book,
            'title' => $title,
            'author' => 'E2E Fixtures',
            'type' => 'book',
            'creator' => $user->name,
            'creator_token' => null,
            'visibility' => 'private',
            'listed' => false,
            'license' => 'all-rights-reserved',
            'has_nodes' => true,
            'is_publisher_uploaded' => false,
            'encrypted' => false,
            'annotations_updated_at' => $now,
            'timestamp' => (string) $now,
            'raw_json' => json_encode(['book' => $book, 'title' => $title]),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** A sub-book's own library row, as the app mints one (footnote / annotation sub-books). */
    private function subLibraryRow(object $user, string $sub): array
    {
        $item = substr($sub, strrpos($sub, '/') + 1);

        return array_merge($this->libraryRow($user, $sub, "Annotation: {$item}"), [
            'type' => 'sub_book',
            'timestamp' => '0',
        ]);
    }

    private function node(string $book, int $line, string $html, array $footnotes = [], string $type = 'p'): array
    {
        return [
            'book' => $book,
            'startLine' => $line,
            'chunk_id' => intdiv($line - 1, 100),
            'node_id' => "{$book}_e2emega_{$line}",
            'type' => $type,
            'footnotes' => json_encode($footnotes),
            'content' => $html,
            'plainText' => trim(html_entity_decode(strip_tags($html))),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function seedBookA($db, object $user): void
    {
        $book = self::BOOK_A;
        $db->table('library')->updateOrInsert(['book' => $book], $this->libraryRow($user, $book, 'E2E Mega Reader A'));

        $rows = [];
        $fnRows = [];
        $subRows = [];
        $subLibRows = [];
        $fnNumber = 0;
        $fnCitationBook = null;
        for ($line = 1; $line <= self::NODES; $line++) {
            $nodeId = "{$book}_e2emega_{$line}";
            if ($line === 1) {
                $rows[] = $this->node($book, 1, '<h1 id="1" data-node-id="'.$nodeId.'">E2E Mega Reader A</h1>', [], 'h1');

                continue;
            }
            $text = "Paragraph {$line} of the mega-reader fixture, long enough to give the reader real scroll depth so the rail has to follow it and the bands have somewhere to run.";
            $footnotes = [];
            $sup = '';
            if ($line % 2 === 0 || $line % 3 === 0) {
                $fnNumber++;
                $fnId = sprintf('Fn%013d_e2e%04d', 1790000000000 + $fnNumber, $fnNumber);
                $sub = "{$book}/{$fnId}";
                $subNodeId = "{$sub}_n1";
                // Footnote 3 carries an author-date citation of its own (its reference keyed by
                // the footnote's sub-book, as the editor stores one written there).
                $fnCite = $fnNumber === 3 ? ' (Luxemburg <a id="'.self::FN_CITATION_REF.'" class="citation-ref">1913</a>)' : '';
                if ($fnNumber === 5) {
                    $fnCite = ' Cites B.<a id="'.self::HYPERCITE_FN.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE_FN.'" class="open-icon">↗</a>';
                }
                $subHtml = '<p data-node-id="'.$subNodeId.'" id="1">Footnote '.$fnNumber.' body text — a citation the reader can open, edit and highlight inside the rail.'.$fnCite.'</p>';
                if ($fnNumber === 3) {
                    $fnCitationBook = $sub;
                }
                $footnotes[] = $fnId;
                $sup = '<sup class="footnote-ref" fn-count-id="'.$fnNumber.'" id="'.$fnId.'">'.$fnNumber.'</sup>';
                $fnRows[] = [
                    'book' => $book,
                    'footnoteId' => $fnId,
                    'sub_book_id' => $sub,
                    'content' => '<a fn-count-id="'.$fnNumber.'" id="'.$fnId.'"></a>'.$subHtml,
                    'preview_nodes' => json_encode([[
                        'book' => $sub, 'chunk_id' => 0, 'startLine' => 1, 'node_id' => $subNodeId,
                        'content' => $subHtml, 'type' => 'p', 'footnotes' => [], 'hyperlights' => [], 'hypercites' => [],
                    ]]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $subLibRows[] = $this->subLibraryRow($user, $sub);
                $subRows[] = [
                    'book' => $sub, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $subNodeId, 'type' => 'p',
                    'footnotes' => '[]', 'content' => $subHtml, 'plainText' => trim(strip_tags($subHtml)),
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            $cite = match ($line) {
                5 => ' Cited from B.<a id="'.self::HYPERCITE.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE.'" class="open-icon">↗</a>',
                7 => ' Also cited from B.<a id="'.self::HYPERCITE_POLY.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE_POLY.'" class="open-icon">↗</a>',
                default => '',
            };
            // The repeated work: one in-text citation per listed occurrence of this line.
            $repeat = '';
            foreach (self::REPEAT_CITATION_LINES as $i => $repeatLine) {
                if ($repeatLine === $line) {
                    $repeat .= ' (Thompson <a class="in-text-citation" href="#'.self::REPEAT_CITATION_REF.'">1963</a>) and more words '.$i.'.';
                }
            }
            $rows[] = $this->node($book, $line, '<p id="'.$line.'" data-node-id="'.$nodeId.'">'.$text.$repeat.$sup.$cite.'</p>', $footnotes);
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            $db->table('nodes')->insert($chunk);
        }
        foreach (array_chunk($subRows, 200) as $chunk) {
            $db->table('nodes')->insert($chunk);
        }
        $db->table('bibliography')->insert([
            'book' => $book,
            'referenceId' => self::REPEAT_CITATION_REF,
            'content' => self::REPEAT_CITATION_TEXT,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $db->table('bibliography')->insert([
            'book' => $fnCitationBook,
            'referenceId' => self::FN_CITATION_REF,
            'content' => self::FN_CITATION_TEXT,
            // Linked to a book we hold, so its card offers "Open source" (→ a book column).
            'source_id' => self::BOOK_B,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (array_chunk($fnRows, 200) as $chunk) {
            $db->table('footnotes')->insert($chunk);
        }
        // Every real footnote sub-book has its library row (the importer / first sync mints it);
        // without one the sub-book's annotations route 404s, so a highlight made inside the card
        // could never be read back — only after an EDIT of that footnote had minted the row.
        foreach (array_chunk($subLibRows, 200) as $chunk) {
            $db->table('library')->insert($chunk);
        }

        // Two highlights with annotations (each annotation is a sub-book).
        foreach (self::HIGHLIGHTS as $hlId => $line) {
            $nodeId = "{$book}_e2emega_{$line}";
            $sub = "{$book}/{$hlId}";
            // The first note carries an author-date citation, stored as the editor stores one
            // written in a note: its bibliography row is keyed by the NOTE's sub-book.
            $cite = $hlId === array_key_first(self::HIGHLIGHTS)
                ? ' (Cohen <a id="'.self::CITATION_REF.'" class="citation-ref">1979</a>)'
                : '';
            // The third note has a FOOTNOTE of its own, and that footnote cites a work: book →
            // highlight → footnote → citation (the footnote's sub-book is foundation/2/HL_…/Fn…).
            $noteFn = $hlId === 'HL_e2emega_3';
            $fnSup = $noteFn ? '<sup class="footnote-ref" fn-count-id="1" id="'.self::NOTE_FN.'">1</sup>' : '';
            $noteHtml = '<p data-node-id="'.$sub.'_n1" id="1">Annotation on paragraph '.$line.'.'.$cite.$fnSup.'</p>';
            if ($noteFn) {
                $noteFnSub = "{$book}/2/{$hlId}/".self::NOTE_FN;
                $noteFnHtml = '<p data-node-id="'.$noteFnSub.'_n1" id="1">A footnote on a note (Polanyi <a id="'.self::NOTE_FN_CITATION_REF.'" class="citation-ref">1944</a>)</p>';
                $db->table('footnotes')->insert([
                    'book' => $sub,
                    'footnoteId' => self::NOTE_FN,
                    'sub_book_id' => $noteFnSub,
                    'content' => '<a fn-count-id="1" id="'.self::NOTE_FN.'"></a>'.$noteFnHtml,
                    'preview_nodes' => json_encode([[
                        'book' => $noteFnSub, 'chunk_id' => 0, 'startLine' => 1, 'node_id' => $noteFnSub.'_n1',
                        'content' => $noteFnHtml, 'type' => 'p', 'footnotes' => [], 'hyperlights' => [], 'hypercites' => [],
                    ]]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $db->table('library')->insert($this->subLibraryRow($user, $noteFnSub));
                $db->table('nodes')->insert([
                    'book' => $noteFnSub, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $noteFnSub.'_n1', 'type' => 'p',
                    'footnotes' => '[]', 'content' => $noteFnHtml, 'plainText' => trim(strip_tags($noteFnHtml)),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $db->table('bibliography')->insert([
                    'book' => $noteFnSub,
                    'referenceId' => self::NOTE_FN_CITATION_REF,
                    'content' => self::NOTE_FN_CITATION_TEXT,
                    'source_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            if ($cite) {
                $db->table('bibliography')->insert([
                    'book' => $sub,
                    'referenceId' => self::CITATION_REF,
                    'content' => self::CITATION_TEXT,
                    'source_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            PgHyperlight::on('pgsql_admin')->create([
                'book' => $book,
                'hyperlight_id' => $hlId,
                'sub_book_id' => $sub,
                'node_id' => [$nodeId],
                'charData' => [$nodeId => ['charStart' => 0, 'charEnd' => 9]],
                'highlightedText' => 'Paragraph',
                'highlightedHTML' => 'Paragraph',
                'annotation' => 'Annotation on paragraph '.$line.'.',
                'preview_nodes' => [[
                    'book' => $sub, 'chunk_id' => 0, 'startLine' => 1, 'node_id' => $sub.'_n1',
                    'content' => $noteHtml, 'type' => 'p', 'footnotes' => [], 'hyperlights' => [], 'hypercites' => [],
                ]],
                'startLine' => (string) $line,
                'creator' => $user->name,
                'creator_token' => null,
                'time_since' => now()->timestamp,
                'raw_json' => json_encode([]),
                'hidden' => false,
            ]);
            $db->table('library')->insert($this->subLibraryRow($user, $sub));
            $db->table('nodes')->insert([
                'book' => $sub, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $sub.'_n1', 'type' => 'p',
                'footnotes' => $noteFn ? json_encode([self::NOTE_FN]) : '[]', 'content' => $noteHtml, 'plainText' => trim(strip_tags($noteHtml)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Two note-less highlights for "one click, several annotations": one overlapping
        // HL_e2emega_1, one running over paragraph 2's footnote marker.
        $p2 = "Paragraph 2 of the mega-reader fixture, long enough to give the reader real scroll depth so the rail has to follow it and the bands have somewhere to run.";
        foreach ([
            [self::HL_OVERLAP, 3, 0, 20],
            [self::HL_OVER_FN, 2, mb_strlen($p2) - 4, mb_strlen($p2) + 1],
        ] as [$hlId, $line, $start, $end]) {
            $nodeId = "{$book}_e2emega_{$line}";
            PgHyperlight::on('pgsql_admin')->create([
                'book' => $book,
                'hyperlight_id' => $hlId,
                'node_id' => [$nodeId],
                'charData' => [$nodeId => ['charStart' => $start, 'charEnd' => $end]],
                'highlightedText' => '',
                'highlightedHTML' => '',
                'annotation' => null,
                'startLine' => (string) $line,
                'creator' => $user->name,
                'creator_token' => null,
                'time_since' => now()->timestamp,
                'raw_json' => json_encode([]),
                'hidden' => false,
            ]);
        }

        // A highlight INSIDE footnote 2, whose note carries a citation: book → footnote → highlight
        // → citation is three columns deep (the shape a user reported as not opening).
        $fn2 = sprintf('Fn%013d_e2e%04d', 1790000000000 + 2, 2);
        $fnSub = "{$book}/{$fn2}";
        $fnNode = "{$fnSub}_n1";
        // A level-2 sub-book id is foundation/2/<parent item>/<item> (utilities/subBookIdHelper.ts).
        $hlSub = "{$book}/2/{$fn2}/".self::DEEP_HL;
        $deepNote = '<p data-node-id="'.$hlSub.'_n1" id="1">A note on a footnote (Marx <a id="'.self::DEEP_CITATION_REF.'" class="citation-ref">1867</a>)</p>';
        PgHyperlight::on('pgsql_admin')->create([
            'book' => $fnSub,
            'hyperlight_id' => self::DEEP_HL,
            'sub_book_id' => $hlSub,
            'node_id' => [$fnNode],
            'charData' => [$fnNode => ['charStart' => 0, 'charEnd' => 8]],
            'highlightedText' => 'Footnote',
            'highlightedHTML' => 'Footnote',
            'annotation' => 'A note on a footnote (Marx 1867)',
            'preview_nodes' => [[
                'book' => $hlSub, 'chunk_id' => 0, 'startLine' => 1, 'node_id' => $hlSub.'_n1',
                'content' => $deepNote, 'type' => 'p', 'footnotes' => [], 'hyperlights' => [], 'hypercites' => [],
            ]],
            'startLine' => '1',
            'creator' => $user->name,
            'creator_token' => null,
            'time_since' => now()->timestamp,
            'raw_json' => json_encode([]),
            'hidden' => false,
        ]);
        $db->table('library')->insert($this->subLibraryRow($user, $hlSub));
        $db->table('nodes')->insert([
            'book' => $hlSub, 'startLine' => 1, 'chunk_id' => 0, 'node_id' => $hlSub.'_n1', 'type' => 'p',
            'footnotes' => '[]', 'content' => $deepNote, 'plainText' => trim(strip_tags($deepNote)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $db->table('bibliography')->insert([
            'book' => $hlSub,
            'referenceId' => self::DEEP_CITATION_REF,
            'content' => self::DEEP_CITATION_TEXT,
            'source_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $backNode = "{$book}_e2emega_9";
        $db->table('hypercites')->insert($this->hyperciteRow($user, $book, self::HYPERCITE_BACK, $backNode, 0, 9, 'Paragraph', [
            '/'.self::BOOK_B.'#'.self::HYPERCITE_BACK,
            '/'.self::BOOK_C.'#'.self::HYPERCITE_BACK,
        ], 'poly'));

        $deepNode = "{$book}_e2emega_".self::DEEP_LINE;
        $deepText = 'Paragraph '.self::DEEP_LINE.' of the mega-reader fixture';
        $db->table('hypercites')->insert($this->hyperciteRow($user, $book, self::HYPERCITE_DEEP, $deepNode, 0, mb_strlen($deepText), $deepText, [
            '/'.self::BOOK_C.'#'.self::HYPERCITE_DEEP,
        ], 'couple'));

        $this->line("  ✓ {$book} (".self::NODES.' nodes, '.count($fnRows).' footnotes, '.count(self::HIGHLIGHTS).' highlights)');
    }

    private function seedBookB($db, object $user): void
    {
        $book = self::BOOK_B;
        $db->table('library')->updateOrInsert(['book' => $book], $this->libraryRow($user, $book, 'E2E Mega Reader B'));
        $nodeId = "{$book}_e2emega_2";
        $quoted = 'The passage the fixture book A cites, so following its arrow opens it.';
        $db->table('nodes')->insert([
            $this->node($book, 1, '<h1 id="1" data-node-id="'.$book.'_e2emega_1">E2E Mega Reader B</h1>', [], 'h1'),
            $this->node($book, 2, '<p id="2" data-node-id="'.$nodeId.'">'.$quoted.'</p>'),
            $this->node($book, 3, '<p id="3" data-node-id="'.$book.'_e2emega_3">'.self::POLY_TEXT.'</p>'),
            $this->node($book, 4, '<p id="4" data-node-id="'.$book.'_e2emega_4">B cites A back.<a id="'.self::HYPERCITE_BACK.'" href="/'.self::BOOK_A.'#'.self::HYPERCITE_BACK.'" class="open-icon">↗</a></p>'),
            $this->node($book, 5, '<p id="5" data-node-id="'.$book.'_e2emega_5">'.self::WIDE_TEXT.'</p>'),
            $this->node($book, 6, '<p id="6" data-node-id="'.$book.'_e2emega_6">'.self::FN_TEXT.'</p>'),
        ]);
        $fn5 = sprintf('Fn%013d_e2e%04d', 1790000000000 + 5, 5);
        $db->table('hypercites')->insert($this->hyperciteRow($user, $book, self::HYPERCITE_FN, "{$book}_e2emega_6", 0, mb_strlen(self::FN_TEXT), self::FN_TEXT, [
            '/'.self::BOOK_A.'/'.$fn5.'#'.self::HYPERCITE_FN,
        ], 'couple'));
        $wideNode = "{$book}_e2emega_5";
        $narrowStart = mb_strpos(self::WIDE_TEXT, self::NARROW_TEXT);
        $db->table('hypercites')->insert($this->hyperciteRow($user, $book, self::HYPERCITE_WIDE, $wideNode, 0, mb_strlen(self::WIDE_TEXT), self::WIDE_TEXT, [
            '/'.self::BOOK_C.'#'.self::HYPERCITE_WIDE,
        ], 'couple'));
        $db->table('hypercites')->insert($this->hyperciteRow($user, $book, self::HYPERCITE_NARROW, $wideNode, $narrowStart, $narrowStart + mb_strlen(self::NARROW_TEXT), self::NARROW_TEXT, [
            '/'.self::BOOK_C.'#'.self::HYPERCITE_NARROW,
        ], 'couple'));
        $db->table('hypercites')->insert([
            'book' => $book,
            'hyperciteId' => self::HYPERCITE,
            'node_id' => json_encode([$nodeId]),
            'charData' => json_encode([$nodeId => ['charStart' => 0, 'charEnd' => mb_strlen($quoted)]]),
            'citedIN' => json_encode(['/'.self::BOOK_A.'#'.self::HYPERCITE]),
            'hypercitedText' => $quoted,
            'relationshipStatus' => 'couple',
            'creator' => $user->name,
            'creator_token' => null,
            'time_since' => now()->timestamp,
            'raw_json' => json_encode([]),
        ]);

        $polyNode = "{$book}_e2emega_3";
        $db->table('hypercites')->insert([
            'book' => $book,
            'hyperciteId' => self::HYPERCITE_POLY,
            'node_id' => json_encode([$polyNode]),
            'charData' => json_encode([$polyNode => ['charStart' => 0, 'charEnd' => mb_strlen(self::POLY_TEXT)]]),
            'citedIN' => json_encode([
                '/'.self::BOOK_C.'#'.self::HYPERCITE_POLY,
                '/'.self::BOOK_A.'#'.self::HYPERCITE_POLY,
            ]),
            'hypercitedText' => self::POLY_TEXT,
            'relationshipStatus' => 'poly',
            'creator' => $user->name,
            'creator_token' => null,
            'time_since' => now()->timestamp,
            'raw_json' => json_encode([]),
        ]);

        $db->table('hypercites')->insert($this->hyperciteRow($user, $book, self::HYPERCITE_OVER, $polyNode, 0, mb_strlen(self::POLY_TEXT), self::POLY_TEXT, [
            '/'.self::BOOK_C.'#'.self::HYPERCITE_OVER,
        ], 'couple'));

        $this->line("  ✓ {$book} (cited by A via ".self::HYPERCITE.'; by A and C via '.self::HYPERCITE_POLY.', overlapped by '.self::HYPERCITE_OVER.')');
    }

    private const POLY_TEXT = 'A second passage of B, cited by both A and C.';

    /** A hypercite row (the passage lives on the CITED book; `citedIN` names its citers). */
    private function hyperciteRow(object $user, string $book, string $id, string $nodeId, int $start, int $end, string $text, array $citedIn, string $status): array
    {
        return [
            'book' => $book,
            'hyperciteId' => $id,
            'node_id' => json_encode([$nodeId]),
            'charData' => json_encode([$nodeId => ['charStart' => $start, 'charEnd' => $end]]),
            'citedIN' => json_encode($citedIn),
            'hypercitedText' => $text,
            'relationshipStatus' => $status,
            'creator' => $user->name,
            'creator_token' => null,
            'time_since' => now()->timestamp,
            'raw_json' => json_encode([]),
        ];
    }

    private function seedBookC($db, object $user): void
    {
        $book = self::BOOK_C;
        $db->table('library')->updateOrInsert(['book' => $book], $this->libraryRow($user, $book, 'E2E Mega Reader C'));
        $db->table('nodes')->insert([
            $this->node($book, 1, '<h1 id="1" data-node-id="'.$book.'_e2emega_1">E2E Mega Reader C</h1>', [], 'h1'),
            $this->node($book, 2, '<p id="2" data-node-id="'.$book.'_e2emega_2">C cites B too.<a id="'.self::HYPERCITE_POLY.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE_POLY.'" class="open-icon">↗</a></p>'),
            $this->node($book, 3, '<p id="3" data-node-id="'.$book.'_e2emega_3">And the same passage again.<a id="'.self::HYPERCITE_OVER.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE_OVER.'" class="open-icon">↗</a></p>'),
            $this->node($book, 4, '<p id="4" data-node-id="'.$book.'_e2emega_4">C cites A as well.<a id="'.self::HYPERCITE_BACK.'" href="/'.self::BOOK_A.'#'.self::HYPERCITE_BACK.'" class="open-icon">↗</a></p>'),
            $this->node($book, 5, '<p id="5" data-node-id="'.$book.'_e2emega_5">C cites a whole passage of B.<a id="'.self::HYPERCITE_WIDE.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE_WIDE.'" class="open-icon">↗</a></p>'),
            $this->node($book, 6, '<p id="6" data-node-id="'.$book.'_e2emega_6">And one sentence inside it.<a id="'.self::HYPERCITE_NARROW.'" href="/'.self::BOOK_B.'#'.self::HYPERCITE_NARROW.'" class="open-icon">↗</a></p>'),
            $this->node($book, 7, '<p id="7" data-node-id="'.$book.'_e2emega_7">C cites a passage deep in A.<a id="'.self::HYPERCITE_DEEP.'" href="/'.self::BOOK_A.'#'.self::HYPERCITE_DEEP.'" class="open-icon">↗</a></p>'),
        ]);
        $this->line("  ✓ {$book} (cites B via ".self::HYPERCITE_POLY.')');
    }
}
