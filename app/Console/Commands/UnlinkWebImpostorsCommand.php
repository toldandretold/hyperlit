<?php

namespace App\Console\Commands;

use App\Services\CanonicalVersions\VersionPointerRegistry;
use App\Services\Licensing\HostingPolicy;
use App\Services\OpenAlex\LibraryStubWriter;
use App\Support\WorkTypes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Undo web pages recorded as versions of BOOKS.
 *
 * `LibraryStubWriter::createStubDirect` used to dedupe a citation stub by title+year against the
 * WHOLE library. A WebFetch page is stored under the cited reference's own title/author/year, so
 * the Open Library wave adopted it as the book's stub and `linkStubToCanonical` linked it to the
 * book's canonical — Wikipedia's "Decoding Reality" became Vedral's book, Routledge's shop page
 * became "Times of the Technoculture" (tripleC, 2026-12-04). Both paths are fixed; this repairs
 * what they already wrote:
 *
 *  1. the web row loses its canonical link (and any version pointer naming it);
 *  2. each bibliography / footnote row that resolved by an IDENTIFIER method but points its
 *     foundation_source at the web row is repointed to a real citation stub of the work, linked
 *     to the same canonical (footnotes reach their canonical ONLY through that row).
 *
 * Rows that resolved BY the web fetch (web_fetch / brave_search) keep the page: there it is
 * honestly what the citation was checked against. Dry run by default.
 */
class UnlinkWebImpostorsCommand extends Command
{
    protected $signature = 'library:unlink-web-impostors
        {--apply : Write the changes (default: dry run)}
        {--book=* : Only these web rows — named rows are unlinked even when their work is not a book}';

    protected $description = 'Unlink web pages recorded as versions of books and repoint their citations (dry run by default)';

    /** The identifier-backed scan methods (CitationScanBibliographyJob::CANONICAL_FOUNDATION_BY_METHOD). */
    private const IDENTIFIER_METHODS = ['doi', 'openalex', 'openalex_referenced', 'open_library', 'semantic_scholar'];

    private const SOURCE_BY_FOUNDATION = [
        'openalex_ingest' => 'openalex',
        'open_library_ingest' => 'open_library',
        'semantic_scholar_ingest' => 'semantic_scholar',
    ];

    public function handle(LibraryStubWriter $stubs): int
    {
        $db = DB::connection('pgsql_admin');
        $apply = (bool) $this->option('apply');
        $books = array_values(array_filter((array) $this->option('book')));

        $rows = $db->table('library as l')
            ->join('canonical_source as c', 'c.id', '=', 'l.canonical_source_id')
            ->where(fn ($q) => $q->where('l.type', 'web_source')->orWhere('l.creator', HostingPolicy::WEB_CREATOR))
            ->where(fn ($q) => $q->whereNull('c.type')->orWhere('c.type', '!=', 'web'))
            ->when($books, fn ($q) => $q->whereIn('l.book', $books))
            ->orderBy('l.book')
            ->get(['l.book', 'l.title', 'l.url', 'l.visibility', 'c.id as cid', 'c.title as ctitle', 'c.author as cauthor',
                'c.year as cyear', 'c.type as ctype', 'c.open_library_key', 'c.foundation_source']);

        // Only a BOOK can't be a web page (App\Support\WorkTypes). A page linked to an article or
        // an untyped work may well BE it — an Al Jazeera op-ed, a full text on marx2mao — or may be a
        // repository record page; that takes a human, so it is listed and left alone.
        // Naming a row with --book IS that human decision.
        [$rows, $unsure] = $rows->partition(fn ($r) => WorkTypes::isBook($r->ctype) || $books !== []);
        foreach ($unsure as $r) {
            $this->line(sprintf('  left linked (not a book — check by hand): %s  "%s" (%s) → [%s]',
                $r->book, $r->title, $r->url ?: 'no url', $r->ctype ?: 'untyped'));
        }

        $repointed = 0;
        foreach ($rows as $r) {
            $refs = [];
            foreach (['bibliography' => 'referenceId', 'footnotes' => 'footnoteId'] as $table => $key) {
                foreach ($db->table($table)->where('foundation_source', $r->book)
                    ->whereIn('match_method', self::IDENTIFIER_METHODS)->get(['book', $key]) as $ref) {
                    $refs[] = [$table, $key, $ref->book, $ref->{$key}];
                }
            }
            $this->line(sprintf('%s  "%s" (%s, %s) → canonical "%s" [%s]  %d citation(s) to repoint',
                $r->book, $r->title, $r->url ?: 'no url', $r->visibility, $r->ctitle, $r->ctype ?: 'untyped', count($refs)));

            if (! $apply) {
                $repointed += count($refs);
                continue;
            }

            $db->transaction(function () use ($db, $stubs, $r, $refs, &$repointed) {
                foreach (VersionPointerRegistry::precedenceColumns() as $column) {
                    $db->table('canonical_source')->where('id', $r->cid)->where($column, $r->book)->update([$column => null]);
                }
                $db->table('library')->where('book', $r->book)->update([
                    'canonical_source_id' => null, 'canonical_match_method' => null,
                    'canonical_match_score' => null, 'canonical_matched_at' => null,
                ]);
                if ($refs === []) {
                    return;
                }

                $stub = $stubs->createOrFindStub([
                    'title' => $r->ctitle ?: $r->title,
                    'author' => $r->cauthor,
                    'year' => $r->cyear,
                    'type' => $r->ctype,
                    'open_library_key' => $r->open_library_key,
                    'source' => self::SOURCE_BY_FOUNDATION[$r->foundation_source] ?? 'canonical',
                ]);
                if (! $stub || $stub === $r->book) {
                    $this->warn("  no citation stub could be made for {$r->book}; its citations keep the page");

                    return;
                }
                $db->table('library')->where('book', $stub)->whereNull('canonical_source_id')
                    ->update(['canonical_source_id' => $r->cid, 'canonical_match_method' => 'web_impostor_repair']);
                foreach ($refs as [$table, $key, $book, $id]) {
                    $db->table($table)->where('book', $book)->where($key, $id)->update(['foundation_source' => $stub]);
                    $repointed++;
                }
            });
        }

        $this->info(sprintf('%s %d web row(s) linked to a book; %d citation(s) %s.',
            $apply ? 'Unlinked' : 'Would unlink', $rows->count(), $repointed, $apply ? 'repointed' : 'to repoint'));
        if (! $apply && $rows->isNotEmpty()) {
            $this->line('Dry run. Re-run with --apply, then re-run hypercite "detect candidates".');
        }

        return self::SUCCESS;
    }
}
