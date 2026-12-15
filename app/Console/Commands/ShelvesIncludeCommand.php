<?php

namespace App\Console\Commands;

use App\Services\Shelves\ShelfSources;
use Illuminate\Console\Command;

/**
 * Include one shelf in another from the console (docs/shelf-sources.md) — how a maintainer
 * builds a topic page like /a/marxism out of /a/marxists-org and author pages. Either may be
 * named by its /a/ slug or its id.
 */
class ShelvesIncludeCommand extends Command
{
    protected $signature = 'shelves:include {shelf : the shelf receiving books (/a/ slug or id)}
                            {sources* : shelves to include (/a/ slugs or ids)}
                            {--remove : take these shelves out instead}';

    protected $description = 'Include whole shelves in a shelf (or --remove them).';

    public function handle(): int
    {
        $shelf = ShelfSources::resolve((string) $this->argument('shelf'));
        if (! $shelf) {
            $this->error('No shelf "' . $this->argument('shelf') . '".');

            return self::FAILURE;
        }
        $failed = false;
        foreach ((array) $this->argument('sources') as $ref) {
            $source = ShelfSources::resolve((string) $ref);
            if (! $source) {
                $this->error("  {$ref}: no such shelf");
                $failed = true;
                continue;
            }
            if ($this->option('remove')) {
                $this->line("  {$ref}: removed, " . ShelfSources::exclude((string) $shelf->id, (string) $source->id) . ' book(s) left');
                continue;
            }
            // The console speaks for the shelf's owner.
            $result = ShelfSources::include($shelf, $source, (string) $shelf->creator);
            $this->line($result['ok'] ? "  {$ref}: included, {$result['added']} book(s) added" : "  {$ref}: {$result['error']}");
            $failed = $failed || ! $result['ok'];
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
