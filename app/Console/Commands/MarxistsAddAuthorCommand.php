<?php

namespace App\Console\Commands;

use App\Services\Authors\AuthorRegistry;
use App\Services\Marxists\MarxistsArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Make one more marxists.org author listable by the bulk import (docs/marxists-import.md) — a
 * row in `marxists_sources`, not a code change. The author record comes from Wikidata (every
 * spelling, so the pages' credits link without a hand-kept list), and the folder may be in the
 * main archive (/archive/guevara/) or the Reference section (/reference/archive/stalin/).
 */
class MarxistsAddAuthorCommand extends Command
{
    protected $signature = 'marxists:add-author {folder : the author\'s folder, e.g. reference/archive/stalin or archive/guevara}
                            {--wikidata= : Wikidata QID of the person, e.g. Q855}
                            {--slug= : ledger key and /a/ page (default: the folder name)}
                            {--name= : display name (default: the Wikidata label)}
                            {--selected= : the author\'s Selected Works page, if marxists.org has one}
                            {--credit= : the credit to use when a page names nobody (default: the display name)}';

    protected $description = 'Add a marxists.org author to the bulk import (then marxists:list <slug>).';

    public function handle(AuthorRegistry $registry): int
    {
        $folder = self::folder((string) $this->argument('folder'));
        $listing = 'https://www.marxists.org/' . $folder . 'index.htm';
        if (MarxistsArchive::rootOf($listing) !== 'https://www.marxists.org/' . $folder) {
            $this->error("\"{$this->argument('folder')}\" is not an author folder (archive/<name> or reference/archive/<name>).");

            return self::FAILURE;
        }
        $selected = $this->option('selected') ? (string) $this->option('selected') : null;
        if ($selected !== null && ! str_starts_with($selected, 'https://www.marxists.org/' . $folder)) {
            $this->error("The Selected Works page must be inside {$folder}.");

            return self::FAILURE;
        }
        if (! $this->option('wikidata') && ! $this->option('name')) {
            $this->error('Give --wikidata=Q… (preferred: it brings every spelling) or at least --name=.');

            return self::FAILURE;
        }

        $slug = (string) ($this->option('slug') ?: basename(rtrim($folder, '/')));
        if (isset(MarxistsArchive::AUTHORS[$slug])) {
            $this->error("\"{$slug}\" is already a built-in author.");

            return self::FAILURE;
        }

        try {
            $author = $registry->ensure($slug, $this->option('name'), $this->option('wikidata'));
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($author->slug !== $slug) {
            $this->warn("That person is already the author \"{$author->slug}\" (/a/{$author->slug}); the works will link there.");
        }

        $name = (string) $author->display_name;
        DB::connection('pgsql_admin')->table('marxists_sources')->updateOrInsert(['slug' => $slug], [
            'label' => $name,
            'listing_url' => $listing,
            'selected_url' => $selected,
            'default_credit' => (string) ($this->option('credit') ?: $name),
            'updated_at' => now(),
        ]);

        $aliases = json_decode((string) $author->aliases, true) ?: [];
        $this->info("{$name}  →  {$listing}");
        $this->line('  wikidata: ' . ($author->wikidata_qid ?: '—') . '   ' . count($aliases) . ' spellings: '
            . implode(' · ', array_slice($aliases, 0, 8)) . (count($aliases) > 8 ? ' …' : ''));
        if ($selected) {
            $this->line("  selected works: {$selected}");
        }
        $this->line("Next: php artisan marxists:list {$slug}");

        return self::SUCCESS;
    }

    /** 'reference/archive/stalin', '/reference/archive/stalin/', a full URL or its index.htm → 'reference/archive/stalin/'. */
    public static function folder(string $raw): string
    {
        $path = trim((string) preg_replace('#^https?://(www\.)?marxists\.org#i', '', trim($raw)));
        $path = (string) preg_replace('#/index\.html?$#i', '', $path);
        $path = trim($path, '/');
        if (! str_contains($path, 'archive/')) {
            $path = 'archive/' . $path;
        }

        return $path . '/';
    }
}
