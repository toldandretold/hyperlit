<?php

namespace App\Services\CanonicalVersions;

use App\Models\CanonicalSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Two canonical_source rows for ONE work, merged into one by an operator who says which is which.
 *
 * Nothing stops two records sharing a work (no UNIQUE on doi / openalex_id, and identity is often
 * reached by title), so a citation can resolve to a record with no readable copy while the copy
 * sits under its twin — tripleC's Benkler references split across two Wealth of Networks records,
 * and the one quoting article found nothing to match against (2026-12-06).
 *
 * The merge follows the convention DuplicateLaneMerger set for OpenAlex-merged articles: the
 * duplicate row is KEPT and stamped `duplicate_of` = survivor, so its identifiers stay on file as
 * the work's alternate DOI / OpenAlex id (MetadataDriftDetector reads them), and a lookup that
 * still lands on the duplicate is followed to the survivor by BestVersionService. Everything that
 * points AT the duplicate is moved to the survivor: its versions (library rows), every bibliography
 * entry and hypercite candidate resolved to it, run / import / harvest bookkeeping, and any record
 * already marked a duplicate of it (chains are flattened, never followed through two hops).
 *
 * The survivor's own identity can be corrected in the same pass (--clear-doi / --set-doi /
 * --set-openalex-id), because the usual reason two records exist is that one of them was given
 * the wrong identifier.
 *
 * Unlike DuplicateLaneMerger, no book is ever deleted: two copies of one work become two versions
 * of one canonical, and the version pointers decide which one readers get.
 */
class CanonicalMerger
{
    /** Columns that hold a canonical_source id, other than library's and canonical_source's own. */
    public const REFERENCING_COLUMNS = [
        ['bibliography', 'canonical_source_id'],
        ['hypercite_candidates', 'cited_canonical_source_id'],
        ['hypercite_candidates', 'citing_canonical_source_id'],
        ['hypercite_runs', 'canonical_source_id'],
        ['journal_import_runs', 'canonical_source_id'],
        ['work_imports', 'canonical_source_id'],
    ];

    private const IDENTITY_COLUMNS = ['doi', 'openalex_id', 'open_library_key', 'semantic_scholar_id'];

    /**
     * What a merge would do, without doing it. Throws on a merge that must not happen.
     *
     * @param  array{clear_doi?: bool, set_doi?: ?string, set_openalex_id?: ?string}  $identity
     * @return array<string, mixed>
     */
    public function plan(string $duplicateId, string $survivorId, array $identity = []): array
    {
        $db = DB::connection('pgsql_admin');
        $dup = $this->record($duplicateId, 'duplicate');
        $survivor = $this->record($survivorId, 'survivor');

        if ($dup->id === $survivor->id) {
            throw new \InvalidArgumentException('The duplicate and the survivor are the same record.');
        }
        if ($survivor->duplicate_of) {
            throw new \InvalidArgumentException(
                "The survivor {$survivor->id} is itself marked a duplicate of {$survivor->duplicate_of} — merge into that record instead."
            );
        }
        if ($dup->duplicate_of && $dup->duplicate_of !== $survivor->id) {
            throw new \InvalidArgumentException(
                "The duplicate {$dup->id} is already marked a duplicate of {$dup->duplicate_of}, not of {$survivor->id}."
            );
        }
        if (! empty($identity['clear_doi']) && ! empty($identity['set_doi'])) {
            throw new \InvalidArgumentException('Pass --clear-doi or --set-doi, not both.');
        }

        $moves = [
            'library.canonical_source_id' => $db->table('library')->where('canonical_source_id', $dup->id)->count(),
        ];
        foreach (self::REFERENCING_COLUMNS as [$table, $column]) {
            $moves["{$table}.{$column}"] = $db->table($table)->where($column, $dup->id)->count();
        }
        $moves['harvest_attempts.canonical_source_id'] = $db->table('harvest_attempts')->where('canonical_source_id', $dup->id)->count();
        $moves['canonical_source.duplicate_of'] = $db->table('canonical_source')->where('duplicate_of', $dup->id)->count();

        // Pointers the survivor lacks and the duplicate has: the book moves with its version row.
        $pointers = [];
        foreach (VersionPointerRegistry::precedenceColumns() as $col) {
            if (! $survivor->{$col} && $dup->{$col}) {
                $pointers[$col] = $dup->{$col};
            }
        }

        $identityChanges = [];
        if (! empty($identity['clear_doi']) && $survivor->doi !== null) {
            $identityChanges['doi'] = [$survivor->doi, null];
        }
        if (! empty($identity['set_doi'])) {
            $doi = self::normaliseDoi($identity['set_doi']);
            if ($doi !== $survivor->doi) {
                $identityChanges['doi'] = [$survivor->doi, $doi];
            }
        }
        if (! empty($identity['set_openalex_id']) && $identity['set_openalex_id'] !== $survivor->openalex_id) {
            $identityChanges['openalex_id'] = [$survivor->openalex_id, $identity['set_openalex_id']];
        }

        return [
            'duplicate' => $this->describe($dup),
            'survivor'  => $this->describe($survivor),
            'moves'     => $moves,
            'pointers'  => $pointers,
            'identity'  => $identityChanges,
        ];
    }

    /**
     * Carry out a merge. All moves are one transaction; the pointer re-sweep afterwards is
     * best-effort (it only fills pointers that are still empty).
     *
     * @param  array{clear_doi?: bool, set_doi?: ?string, set_openalex_id?: ?string}  $identity
     * @return array<string, mixed>  the plan that was applied, plus 'assigned' pointers from the sweep
     */
    public function apply(string $duplicateId, string $survivorId, array $identity = []): array
    {
        $plan = $this->plan($duplicateId, $survivorId, $identity);
        $dupId = $plan['duplicate']['id'];
        $survivorIdResolved = $plan['survivor']['id'];
        $db = DB::connection('pgsql_admin');

        $db->transaction(function () use ($db, $plan, $dupId, $survivorIdResolved) {
            // Only the canonical link moves — never title/visibility/timestamp, so no version's
            // cache, prerender or metadata clock is disturbed.
            $db->table('library')->where('canonical_source_id', $dupId)
                ->update(['canonical_source_id' => $survivorIdResolved]);

            foreach (self::REFERENCING_COLUMNS as [$table, $column]) {
                $db->table($table)->where($column, $dupId)->update([$column => $survivorIdResolved]);
            }

            // harvest_attempts is keyed (canonical_source_id, lane): a lane both records tried
            // keeps the survivor's own attempt, the duplicate's is dropped.
            $survivorLanes = $db->table('harvest_attempts')->where('canonical_source_id', $survivorIdResolved)->pluck('lane')->all();
            $db->table('harvest_attempts')->where('canonical_source_id', $dupId)->whereIn('lane', $survivorLanes)->delete();
            $db->table('harvest_attempts')->where('canonical_source_id', $dupId)->update(['canonical_source_id' => $survivorIdResolved]);

            // Records already marked a duplicate of the duplicate now point straight at the survivor.
            $db->table('canonical_source')->where('duplicate_of', $dupId)
                ->update(['duplicate_of' => $survivorIdResolved, 'updated_at' => now()]);

            $survivorUpdate = $plan['pointers'];
            foreach ($plan['identity'] as $col => [, $new]) {
                $survivorUpdate[$col] = $new;
            }
            if ($survivorUpdate) {
                $db->table('canonical_source')->where('id', $survivorIdResolved)
                    ->update($survivorUpdate + ['updated_at' => now()]);
            }

            // The duplicate keeps its identifiers (alternate DOI / OpenAlex id) but no longer
            // claims any version: its pointers moved to the survivor with the books.
            $clear = array_fill_keys(VersionPointerRegistry::precedenceColumns(), null);
            $db->table('canonical_source')->where('id', $dupId)
                ->update(['duplicate_of' => $survivorIdResolved, 'updated_at' => now()] + $clear);
        });

        // The moved versions may qualify for a pointer the survivor still lacks.
        $assigned = [];
        try {
            $survivor = CanonicalSource::on('pgsql_admin')->find($survivorIdResolved);
            if ($survivor) {
                $assigned = VersionPointerRegistry::syncAll($survivor);
            }
        } catch (\Throwable $e) {
            Log::warning('canonical merge: pointer sweep failed (merge itself committed)', [
                'survivor' => $survivorIdResolved, 'error' => $e->getMessage(),
            ]);
        }

        Log::info('Canonical records merged', [
            'duplicate' => $plan['duplicate'], 'survivor' => $plan['survivor'],
            'moves' => $plan['moves'], 'pointers' => $plan['pointers'], 'identity' => $plan['identity'],
            'assigned' => $assigned,
        ]);

        return $plan + ['assigned' => $assigned];
    }

    /**
     * Follow `duplicate_of` to the record that stands for the work. Bounded, so a cycle written
     * by hand can never loop; returns the input when it is not a duplicate.
     */
    public static function resolveSurvivor(CanonicalSource $canonical): CanonicalSource
    {
        $seen = [$canonical->id => true];
        $current = $canonical;
        for ($i = 0; $i < 5 && $current->duplicate_of; $i++) {
            if (isset($seen[$current->duplicate_of])) {
                break;
            }
            $next = CanonicalSource::on($current->getConnectionName())->find($current->duplicate_of);
            if (! $next) {
                break;
            }
            $seen[$next->id] = true;
            $current = $next;
        }

        return $current;
    }

    public static function normaliseDoi(string $doi): string
    {
        $doi = trim($doi);
        $doi = preg_replace('#^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)#i', '', $doi);

        return strtolower($doi);
    }

    private function record(string $id, string $role): object
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            throw new \InvalidArgumentException("The {$role} id '{$id}' is not a canonical_source uuid.");
        }
        $row = DB::connection('pgsql_admin')->table('canonical_source')->where('id', $id)->first();
        if (! $row) {
            throw new \InvalidArgumentException("No canonical_source record {$id} (the {$role}).");
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function describe(object $row): array
    {
        $versions = DB::connection('pgsql_admin')->table('library')
            ->where('canonical_source_id', $row->id)
            ->orderBy('created_at')
            ->get(['book', 'visibility', 'has_nodes', 'type'])
            ->map(fn ($l) => "{$l->book} ({$l->visibility}" . ($l->has_nodes ? ', text' : ', no text') . ($l->type ? ", {$l->type}" : '') . ')')
            ->all();

        $out = [
            'id'     => $row->id,
            'title'  => $row->title,
            'author' => $row->author,
            'year'   => $row->year,
            'type'   => $row->type,
        ];
        foreach (self::IDENTITY_COLUMNS as $col) {
            $out[$col] = $row->{$col};
        }
        foreach (VersionPointerRegistry::precedenceColumns() as $col) {
            $out[$col] = $row->{$col};
        }
        $out['versions'] = $versions;

        return $out;
    }
}
