<?php

namespace App\Services\Books;

use App\Services\BookAccess;
use App\Services\E2ee\EncryptedBookGuard;
use App\Services\Security\NodeHtmlSanitizer;
use App\Services\Security\SecurityEvent;
use App\Models\User;
use App\Services\Shelves\OwnShelf;
use App\Support\UsernameKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Save these search results as a book" — the floppy button in the search
 * dropdown (resources/js/search/searchBox.ts). Writes a PRIVATE standalone
 * book of the results onto the user's own "Search results" shelf.
 *
 * REFS, NOT CONTENT: the client names each hit ({book, node_id?, startLine?})
 * and the server re-reads the passage + title/author from the database. A
 * forged payload therefore can't put words in a source's mouth. Each passage
 * is a PREVIEW like the dropdown's (semantic: the first 300 chars; full text:
 * ts_headline's window around the match, query words in bold), and every
 * distinct source goes through BookAccess (fails closed) — a ref to a book the
 * caller can't read is dropped and recorded.
 *
 * Links are PLAIN links (no hypercites — nothing is written into the source
 * books) that behave like the live result: full-text links carry
 * data-highlight-query so the reader opens with the match highlighted
 * (LinkNavigationHandler → search/pendingHighlight.ts); semantic links land on
 * the #startLine paragraph only, exactly as the dropdown does.
 */
class SearchResultsBook
{
    public const SHELF_NAME = 'Search results';

    private const MODE_LABEL = [
        'semantic' => 'Semantic search',
        'fulltext' => 'Full-text search',
        'library'  => 'Titles & authors',
    ];

    /**
     * @param array{kind: string, id?: ?string, name?: ?string}|null $scope what was searched (null = everything)
     * @param array<int, array{book: string, node_id?: ?string, startLine?: mixed, match?: ?int}> $refs
     * @return array{book: string, title: string, count: int, shelf: array{id: string, name: string}}|null
     *         null when no ref survived the access filter
     */
    public function create($user, Request $request, string $query, string $mode, ?array $scope, array $refs): ?array
    {
        $admin = DB::connection('pgsql_admin');

        // ---- access: one decision per distinct source book
        $allowed = [];
        foreach (array_unique(array_map(fn ($r) => (string) $r['book'], $refs)) as $book) {
            if (!BookAccess::canAccessBookContent($book, $request)) {
                SecurityEvent::record(SecurityEvent::ACCESS_BOOK_DENIED, ['op' => 'save_search_results'], $book);
                continue;
            }
            // The server only holds ciphertext for an encrypted book — there
            // is no passage to quote (search never returns one anyway).
            if (EncryptedBookGuard::isEncrypted($book)) continue;
            $allowed[$book] = true;
        }

        $meta = $this->bookMeta(array_keys($allowed));

        // ---- resolve each ref to a fresh node (library mode: book only)
        $items = [];
        foreach ($refs as $ref) {
            $book = (string) $ref['book'];
            if (!isset($allowed[$book])) continue;
            $item = ['book' => $book, 'meta' => $meta[$book] ?? null, 'match' => $ref['match'] ?? null, 'node' => null];
            if ($mode !== 'library') {
                $item['node'] = $this->findNode($book, $ref['node_id'] ?? null, $ref['startLine'] ?? null);
                if (!$item['node']) continue;
            }
            $items[] = $item;
        }
        if (empty($items)) return null;

        $bookId = ServerBookId::mint();
        $title = 'Search: ' . Str::limit($query, 80);
        $where = $this->resolveScope($user, $scope);
        $blocks = $this->buildBlocks($query, $mode, $where, $items);

        $admin->table('library')->insert([
            'book'          => $bookId,
            'creator'       => $user->name,
            'creator_token' => null,
            'visibility'    => 'private',
            'listed'        => false,
            'title'         => $title,
            'author'        => $user->name,
            'type'          => 'book',
            // The search's scope is the book's "publisher" — the source panel
            // prints it, linked (publisher_url: bibtexProcessor).
            'publisher'     => $where['label'],
            'year'          => (string) now()->year,
            'bibtex'        => $this->bibtex($bookId, $user->name, $title, $where),
            'has_nodes'     => true,
            // Never searchable, never embedded (SearchableBooks /
            // EmbeddingEligibility) — it is a copy of other books' passages.
            'generated_kind' => 'search_results',
            'raw_json'      => json_encode([]),
            'timestamp'     => (int) round(microtime(true) * 1000),
            // created_at explicitly: the query builder doesn't fill Eloquent
            // timestamps and a NULL pins the book to the top of "recent".
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        foreach ($blocks as $idx => $html) {
            $nodeId = (string) Str::uuid();
            // id = startLine, as every stored node carries: the ToC (headings
            // endpoint + tocContainer scan) only lists headings with an id.
            $html = NodeHtmlSanitizer::clean(
                preg_replace('/^<([a-zA-Z][a-zA-Z0-9]*)/', '<$1 id="' . ($idx + 1) . '" data-node-id="' . $nodeId . '"', $html, 1)
            ) ?? '';
            $admin->table('nodes')->insert([
                'book'       => $bookId,
                'chunk_id'   => 0,
                'startLine'  => $idx + 1,
                'node_id'    => $nodeId,
                'content'    => $html,
                'plainText'  => trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $shelf = OwnShelf::ensureAndAppend($user, self::SHELF_NAME, 'search-results', 'Search results you saved.', $bookId);

        return ['book' => $bookId, 'title' => $title, 'count' => count($items), 'shelf' => $shelf];
    }

    /** @return array<string, object> book => {title, author, kind} — sub-books borrow the parent's card */
    private function bookMeta(array $books): array
    {
        if (empty($books)) return [];
        $roots = array_map(fn ($b) => str_contains($b, '/') ? strstr($b, '/', true) : $b, $books);
        $rows = DB::connection('pgsql_admin')->table('library')
            ->whereIn('book', array_unique(array_merge($books, $roots)))
            ->get(['book', 'title', 'author'])
            ->keyBy('book');

        $out = [];
        foreach ($books as $book) {
            $isSub = str_contains($book, '/');
            $row = $rows[$isSub ? strstr($book, '/', true) : $book] ?? $rows[$book] ?? null;
            $kind = !$isSub ? '' : (str_contains($book, '/HL_') ? 'Highlight in ' : 'Footnote in ');
            $out[$book] = (object) [
                'title'  => trim((string) ($row->title ?? '')) ?: 'Untitled',
                'author' => trim((string) ($row->author ?? '')) ?: 'Unknown',
                'kind'   => $kind,
            ];
        }
        return $out;
    }

    /** node_id is the identity; startLine only when the ref carries no id. */
    private function findNode(string $book, ?string $nodeId, $startLine): ?object
    {
        $q = DB::connection('pgsql_admin')->table('nodes')->where('book', $book);
        if ($nodeId !== null && $nodeId !== '') {
            $q->where('node_id', $nodeId);
        } elseif ($startLine !== null && is_numeric($startLine)) {
            $q->where('startLine', $startLine);
        } else {
            return null;
        }
        return $q->first(['startLine', 'plainText', 'content']);
    }

    /** @return string[] one top-level HTML block per node */
    /**
     * What was searched → {label, url}, resolved HERE from ids (never a client
     * label or URL). A shelf the caller can't see (private, not theirs) and an
     * unknown user fall back to the unscoped label rather than leak a name.
     *
     * @return array{label: string, url: string}
     */
    private function resolveScope($user, ?array $scope): array
    {
        $all = ['label' => 'All of Hyperlit', 'url' => '/'];
        $kind = $scope['kind'] ?? 'all';

        if ($kind === 'shelf' && !empty($scope['id'])) {
            $s = DB::connection('pgsql_admin')->table('shelves as s')
                ->leftJoin('archive_sources as a', 'a.shelf_id', '=', 's.id')
                ->leftJoin('journal_sources as j', 'j.shelf_id', '=', 's.id')
                ->where('s.id', $scope['id'])
                ->first(['s.name', 's.slug', 's.creator', 's.visibility', 'a.slug as archive_slug', 'a.display_name as archive_name',
                    'j.slug as journal_slug', 'j.display_name as journal_name']);
            if (!$s || ($s->visibility !== 'public' && $s->creator !== $user->name)) return $all;
            if ($s->archive_slug) return ['label' => 'Archive: ' . ($s->archive_name ?: $s->name), 'url' => '/a/' . $s->archive_slug];
            if ($s->journal_slug) return ['label' => 'Journal: ' . ($s->journal_name ?: $s->name), 'url' => '/j/' . $s->journal_slug];
            return ['label' => 'Shelf: ' . $s->name, 'url' => '/u/' . UsernameKey::forUrl((string) $s->creator) . '/shelf/' . $s->slug];
        }

        if ($kind === 'user' && !empty($scope['name'])) {
            $u = User::findByNamePublic((string) $scope['name']);
            if (!$u) return $all;
            return ['label' => 'Library: ' . $u->name, 'url' => '/u/' . UsernameKey::forUrl((string) $u->name)];
        }

        return $all;
    }

    /** A stored entry so the source panel prints scope + link without guessing (braces can't nest). */
    private function bibtex(string $bookId, string $author, string $title, array $where): string
    {
        $v = fn (string $x) => str_replace(['{', '}'], '', $x);
        return "@book{{$bookId},\n"
            . "  author = {{$v($author)}},\n"
            . "  title = {{$v($title)}},\n"
            . '  year = {' . now()->year . "},\n"
            . "  publisher = {{$v($where['label'])}},\n"
            . "  publisher_url = {{$v($where['url'])}}\n"
            . '}';
    }

    /** @param array{label: string, url: string} $where */
    private function buildBlocks(string $query, string $mode, array $where, array $items): array
    {
        $count = count($items);
        $unit = $mode === 'library' ? ($count === 1 ? 'text' : 'texts') : ($count === 1 ? 'passage' : 'passages');
        $metaLine = implode(' · ', array_filter([
            self::MODE_LABEL[$mode] ?? $mode,
            '<a href="' . e($where['url']) . '">' . e($where['label']) . '</a>',
            now()->format('j F Y'),
            "{$count} {$unit}",
        ]));

        $blocks = [
            '<p><b>Search</b>: “' . e(Str::limit($query, 500)) . '”</p>',
            '<p><i>' . $metaLine . '</i></p>',
        ];

        if ($mode === 'library') {
            $li = '';
            foreach ($items as $it) {
                $li .= '<li><a href="' . e($this->bookHref($it['book'])) . '"><i>' . e($it['meta']->title) . '</i></a> — ' . e($it['meta']->author) . '</li>';
            }
            $blocks[] = '<ul>' . $li . '</ul>';
            return $blocks;
        }

        if ($mode === 'semantic') {
            // Flat ranked list — rank IS the signal (same as the dropdown).
            foreach ($items as $it) {
                $blocks[] = $this->quoteBlock($this->leadPreview($this->nodeText($it['node'])));
                $match = is_numeric($it['match']) ? ' · ' . max(0, min(100, (int) $it['match'])) . '% match' : '';
                $blocks[] = '<p>' . e($it['meta']->author) . ', <a href="' . e($this->bookHref($it['book'], $it['node']->startLine)) . '">'
                    . e($it['meta']->kind) . '<i>' . e($it['meta']->title) . '</i></a>' . $match . '</p>';
            }
            return $blocks;
        }

        // Full text: grouped by book, in first-appearance order (the dropdown's grouping).
        $groups = [];
        foreach ($items as $it) $groups[$it['book']][] = $it;
        foreach ($groups as $book => $group) {
            $m = $group[0]['meta'];
            $blocks[] = '<h2>' . e($m->kind) . e($m->title) . ' — ' . e($m->author) . '</h2>';
            foreach ($group as $it) {
                // "open ↗" closes the passage itself (after its "…"), as one block.
                $line = (string) $it['node']->startLine;
                $open = ' <a class="search-saved-open" href="' . e($this->bookHref($book, $line)) . '" data-highlight-query="' . e($query) . '" data-start-line="' . e($line) . '">open ↗</a>';
                $blocks[] = $this->quoteBlock($this->matchPreview($this->nodeText($it['node']), $query) . $open);
            }
        }
        return $blocks;
    }

    private const PREVIEW_CHARS = 300; // = the semantic endpoint's LEFT(plainText, 300)
    private const HL_START = "\u{E000}";  // private-use sentinels: ts_headline doesn't
    private const HL_STOP  = "\u{E001}";  // escape, so mark first, escape, THEN bold

    private function nodeText(object $node): string
    {
        $text = trim((string) ($node->plainText ?? ''));
        return $text !== '' ? $text : trim(html_entity_decode(strip_tags((string) $node->content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** $inner is already-escaped HTML. */
    private function quoteBlock(string $inner): string
    {
        // Class = the dropdown snippet's look (search.css "Saved search books").
        return '<blockquote class="search-saved-passage">' . $inner . '</blockquote>';
    }

    /** Semantic: the paragraph's opening, cut at a word boundary — the dropdown's excerpt. */
    private function leadPreview(string $text): string
    {
        if (mb_strlen($text) <= self::PREVIEW_CHARS) return e($text);
        $cut = mb_substr($text, 0, self::PREVIEW_CHARS);
        $sp = mb_strrpos($cut, ' ');
        if ($sp !== false && $sp > self::PREVIEW_CHARS * 0.6) $cut = mb_substr($cut, 0, $sp);
        return e(rtrim($cut, " \t\n,;:")) . '…';
    }

    /**
     * Full text: the same ts_headline window the dropdown shows (MaxWords=35,
     * MinWords=15), with the query words in <b>. Exact ('simple') config when
     * the paragraph matches it, else stemmed ('english') — the search's own
     * fallback order. Ellipses mark where the window cuts the paragraph.
     */
    private function matchPreview(string $text, string $query): string
    {
        $tsQuery = app(\App\Services\SearchService::class)->buildTsQuery($query);
        if ($tsQuery === '' || $text === '') return $this->leadPreview($text);

        $opts = 'StartSel=' . self::HL_START . ', StopSel=' . self::HL_STOP . ', MaxWords=35, MinWords=15';
        try {
            $row = DB::connection('pgsql_admin')->selectOne("
                SELECT CASE WHEN to_tsvector('simple', ?) @@ to_tsquery('simple', ?)
                    THEN ts_headline('simple', ?, to_tsquery('simple', ?), ?)
                    ELSE ts_headline('english', ?, to_tsquery('english', ?), ?)
                END AS hl
            ", [$text, $tsQuery, $text, $tsQuery, $opts, $text, $tsQuery, $opts]);
        } catch (\Throwable $e) {
            return $this->leadPreview($text);
        }
        $hl = trim((string) ($row->hl ?? ''));
        if ($hl === '') return $this->leadPreview($text);

        $bare = str_replace([self::HL_START, self::HL_STOP], '', $hl);
        $pre  = str_starts_with($text, $bare) ? '' : '…';
        $post = str_ends_with($text, $bare) ? '' : '…';
        $html = str_replace([self::HL_START, self::HL_STOP], ['<b>', '</b>'], e($hl));
        return $pre . $html . $post;
    }

    /** Same URL the dropdown builds: `/${encodeURIComponent(book)}#startLine`. */
    private function bookHref(string $book, $startLine = null): string
    {
        return '/' . rawurlencode($book) . ($startLine !== null && $startLine !== '' ? '#' . $startLine : '');
    }
}
