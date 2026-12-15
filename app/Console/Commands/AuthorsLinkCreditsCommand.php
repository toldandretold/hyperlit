<?php

namespace App\Console\Commands;

use App\Services\Authors\AuthorLinker;
use App\Services\Authors\AuthorRegistry;
use App\Services\Authors\PrintedCreditScan;
use Illuminate\Console\Command;

/**
 * Put public books on the author pages their printed credit names (docs/authors.md §"Linking by
 * printed credit"). A name links only when it is an exact multi-token spelling that ONE author
 * we hold records (AuthorRegistry::findByName) — never a bare surname, never a name two authors
 * share, and it never creates an author. A dry run unless --apply; undo one with
 * `authors:link {book} {slug} --unlink`. `library.author` is never touched.
 */
class AuthorsLinkCreditsCommand extends Command
{
    protected $signature = 'authors:link-credits {slug? : only this author (default: every author we hold)}
                            {--creator= : only books this user owns}
                            {--include-system : also harvested system books}
                            {--limit=0 : stop after this many links}
                            {--apply : write the links (default: a dry run that lists them)}';

    protected $description = 'Link public books to held authors by their printed credit (dry run by default).';

    public function handle(AuthorRegistry $registry, AuthorLinker $linker): int
    {
        $only = null;
        if ($slug = $this->argument('slug')) {
            $only = $registry->findBySlug((string) $slug);
            if (! $only) {
                $this->error("No author \"{$slug}\". Add one with authors:add {$slug} --wikidata=Q…");

                return self::FAILURE;
            }
        }
        $apply = (bool) $this->option('apply');
        $limit = (int) $this->option('limit');
        $cache = [];
        $found = 0;
        $byAuthor = [];

        foreach (PrintedCreditScan::books((bool) $this->option('include-system'), $this->option('creator')) as $row) {
            foreach (PrintedCreditScan::names((string) $row->author) as $position => $name) {
                $author = $cache[$name] ??= ($registry->findByName($name) ?: false);
                if (! $author || ($only && $author->id !== $only->id)) {
                    continue;
                }
                $already = \Illuminate\Support\Facades\DB::connection('pgsql_admin')->table('book_authors')
                    ->where('book', $row->book)->where('author_id', $author->id)->exists();
                if ($already) {
                    continue;
                }
                $found++;
                $byAuthor[$author->slug] = ($byAuthor[$author->slug] ?? 0) + 1;
                $this->line(sprintf('  %s  /a/%-16s  %s  — "%s"  (%s)', $apply ? 'linked' : 'would link', $author->slug,
                    $row->book, mb_strimwidth((string) $row->title, 0, 60, '…'), $row->author));
                if ($apply) {
                    $linker->link($row->book, $author->id, 'author', 'credit', $position);
                }
                if ($limit > 0 && $found >= $limit) {
                    break 2;
                }
            }
        }

        $this->line(($apply ? 'Linked ' : 'Would link ') . "{$found} book(s)"
            . ($byAuthor ? ': ' . implode(', ', array_map(fn ($s, $n) => "{$s} {$n}", array_keys($byAuthor), $byAuthor)) : '') . '.'
            . ($apply || ! $found ? '' : '  Read the list, then run again with --apply.'));

        return self::SUCCESS;
    }
}
