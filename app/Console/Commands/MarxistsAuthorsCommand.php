<?php

namespace App\Console\Commands;

use App\Services\Marxists\MarxistsArchive;
use App\Services\SourceImport\Content\MarxistsStitcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What to import next: every author the marxists.org author index links, beside what we hold.
 * Reads that one page; the main archive and the Reference section (Stalin, Mao, the anarchists,
 * the philosophers) both appear, marked by section.
 */
class MarxistsAuthorsCommand extends Command
{
    protected $signature = 'marxists:authors {--section= : archive or reference}
                            {--missing : only authors the bulk import does not know yet}
                            {--find= : only names containing this}';

    protected $description = 'List the authors marxists.org has, and which the bulk import already covers.';

    public function handle(MarxistsStitcher $stitcher): int
    {
        $result = $stitcher->siteAuthors();
        if (! ($result['ok'] ?? false)) {
            $this->error('Could not read the site\'s author index: ' . ($result['error'] ?? '?'));

            return self::FAILURE;
        }

        $held = [];   // root URL => ledger slug
        foreach (MarxistsArchive::authors() as $slug => $config) {
            if ($root = MarxistsArchive::rootOf($config['listing'])) {
                $held[$root] = $slug;
            }
        }
        $counts = DB::connection('pgsql_admin')->table('marxists_works')
            ->selectRaw("author, count(*) as total, count(*) filter (where status = 'imported') as imported")
            ->groupBy('author')->get()->keyBy('author');

        $section = $this->option('section');
        $find = mb_strtolower((string) $this->option('find'));
        $shown = 0;
        foreach ($result['authors'] as $a) {
            $root = 'https://www.marxists.org' . $a['root'];
            $slug = $held[$root] ?? null;
            if (($section && $a['section'] !== $section) || ($this->option('missing') && $slug !== null)
                || ($find !== '' && ! str_contains(mb_strtolower($a['name']), $find))) {
                continue;
            }
            $status = '';
            if ($slug !== null) {
                $c = $counts[$slug] ?? null;
                $status = $c ? "  [{$slug}: {$c->imported} of {$c->total} imported]" : "  [{$slug}: not listed yet]";
            }
            $this->line(sprintf('  %-9s %-34s %s%s', $a['section'], $a['name'], ltrim($a['root'], '/'), $status));
            $shown++;
        }
        $this->line("{$shown} of " . count($result['authors']) . ' authors on the site index.'
            . ' Add one: php artisan marxists:add-author <folder> --wikidata=Q…');

        return self::SUCCESS;
    }
}
