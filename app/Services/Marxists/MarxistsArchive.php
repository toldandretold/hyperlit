<?php

namespace App\Services\Marxists;

use App\Services\CanonicalVersions\AutoVersionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The marxists.org ARCHIVE on Hyperlit, and the authors its bulk import knows how to list
 * (docs/marxists-import.md).
 *
 * The archive is an ordinary maintainer archive: a system-owned public shelf + an
 * `archive_sources` row, so it has a hero page at /a/marxists-org and is reviewed lane by lane
 * in /maintainer/shelf-import like any other imported collection. Bulk-imported works are added
 * to it; the page credits the Marxists Internet Archive and every book links back to its own
 * contents page there.
 */
class MarxistsArchive
{
    public const SLUG = 'marxists-org';

    public const SHELF_NAME = 'marxists.org';

    public const DISPLAY_NAME = 'Marxists Internet Archive';

    /** Where the archive's texts come from — the panel's citation title links here. */
    public const SOURCE_URL = 'https://www.marxists.org/';

    /**
     * Authors the bulk import can list: the page on marxists.org that lists their works, and the
     * credit to assume for a page that names no author. `default_credit` is null for the
     * Marx/Engels archive on purpose — it holds two people's works under one folder, so a page
     * with no credit of its own is left unlinked rather than filed under Marx.
     *
     * `selected` is the author's Selected Works page, where marxists.org has one: the editors'
     * own choice of the works that matter. Works it links are flagged in the ledger so they can
     * be imported on their own (`marxists:import --selected`) instead of every letter and note.
     *
     * @var array<string, array{listing: string, default_credit: ?string, label: string, selected?: string}>
     */
    public const AUTHORS = [
        'marx' => [
            'label' => 'Karl Marx (and Engels — the Marx/Engels archive)',
            'listing' => 'https://www.marxists.org/archive/marx/works/date/index.htm',
            'selected' => 'https://www.marxists.org/archive/marx/works/sw/index.htm',
            'default_credit' => null,
        ],
        'lenin' => [
            'label' => 'V. I. Lenin',
            'listing' => 'https://www.marxists.org/archive/lenin/by-date.htm',
            'selected' => 'https://www.marxists.org/archive/lenin/works/sw/index.htm',
            'default_credit' => 'Vladimir Lenin',
        ],
        'trotsky' => [
            'label' => 'Leon Trotsky',
            'listing' => 'https://www.marxists.org/archive/trotsky/works/index.htm',
            'selected' => 'https://www.marxists.org/archive/trotsky/works/sw.htm',
            'default_credit' => 'Leon Trotsky',
        ],
        'luxemburg' => [
            'label' => 'Rosa Luxemburg',
            'listing' => 'https://www.marxists.org/archive/luxemburg/index.htm',
            'default_credit' => 'Rosa Luxemburg',
        ],
        'clr-james' => [
            'label' => 'C. L. R. James',
            'listing' => 'https://www.marxists.org/archive/james-clr/index.htm',
            'default_credit' => 'C.L.R. James',
        ],
        // Added 2026-11-30. None has a Selected Works page (M. N. Roy's is three PDFs); each
        // index page IS the author's listing, and the largest (Connolly) is about 315 works.
        'lafargue' => [
            'label' => 'Paul Lafargue',
            'listing' => 'https://www.marxists.org/archive/lafargue/index.htm',
            'default_credit' => 'Paul Lafargue',
        ],
        'kautsky' => [
            'label' => 'Karl Kautsky',
            'listing' => 'https://www.marxists.org/archive/kautsky/index.htm',
            'default_credit' => 'Karl Kautsky',
        ],
        'deleon' => [
            'label' => 'Daniel De Leon',
            'listing' => 'https://www.marxists.org/archive/deleon/index.htm',
            'default_credit' => 'Daniel De Leon',
        ],
        'zetkin' => [
            'label' => 'Clara Zetkin',
            'listing' => 'https://www.marxists.org/archive/zetkin/index.htm',
            'default_credit' => 'Clara Zetkin',
        ],
        'plekhanov' => [
            'label' => 'G. V. Plekhanov',
            'listing' => 'https://www.marxists.org/archive/plekhanov/index.htm',
            'default_credit' => 'Georgi Plekhanov',
        ],
        'connolly' => [
            'label' => 'James Connolly',
            'listing' => 'https://www.marxists.org/archive/connolly/index.htm',
            'default_credit' => 'James Connolly',
        ],
        'kollontai' => [
            'label' => 'Alexandra Kollontai',
            'listing' => 'https://www.marxists.org/archive/kollonta/index.htm',
            'default_credit' => 'Alexandra Kollontai',
        ],
        'roy' => [
            'label' => 'M. N. Roy',
            'listing' => 'https://www.marxists.org/archive/roy/index.htm',
            'default_credit' => 'M. N. Roy',
        ],
        'padmore' => [
            'label' => 'George Padmore',
            'listing' => 'https://www.marxists.org/archive/padmore/index.htm',
            'default_credit' => 'George Padmore',
        ],
        'draper' => [
            'label' => 'Hal Draper',
            'listing' => 'https://www.marxists.org/archive/draper/index.htm',
            'default_credit' => 'Hal Draper',
        ],
        'lukacs' => [
            'label' => 'Georg Lukács',
            'listing' => 'https://www.marxists.org/archive/lukacs/index.htm',
            'default_credit' => 'Georg Lukács',
        ],
        'gramsci' => [
            'label' => 'Antonio Gramsci',
            'listing' => 'https://www.marxists.org/archive/gramsci/index.htm',
            'default_credit' => 'Antonio Gramsci',
        ],
    ];

    private static function db()
    {
        return DB::connection('pgsql_admin');
    }

    /**
     * One author's listing config: written into AUTHORS, or added since with `marxists:add-author`
     * (the `marxists_sources` table). Every caller asks here, never AUTHORS directly.
     *
     * @return array{listing: string, default_credit: ?string, label: string, selected?: string}|null
     */
    public static function author(string $slug): ?array
    {
        if (isset(self::AUTHORS[$slug])) {
            return self::AUTHORS[$slug];
        }
        $row = self::db()->table('marxists_sources')->where('slug', $slug)->first();

        return $row ? self::fromRow($row) : null;
    }

    /** @return array<string, array{listing: string, default_credit: ?string, label: string, selected?: string}> */
    public static function authors(): array
    {
        $all = self::AUTHORS;
        foreach (self::db()->table('marxists_sources')->orderBy('slug')->get() as $row) {
            $all[$row->slug] ??= self::fromRow($row);
        }

        return $all;
    }

    /** The author folder a listing sits in: https://www.marxists.org/archive/x/ or …/reference/archive/x/. */
    public static function rootOf(string $url): ?string
    {
        return preg_match('#^(https://www\.marxists\.org/(?:reference/)?archive/[^/]+/)#', $url, $m) ? $m[1] : null;
    }

    private static function fromRow(object $row): array
    {
        return array_filter([
            'label' => (string) $row->label,
            'listing' => (string) $row->listing_url,
            'selected' => $row->selected_url ? (string) $row->selected_url : null,
            'default_credit' => $row->default_credit !== null ? (string) $row->default_credit : null,
        ], fn ($v, $k) => $v !== null || $k === 'default_credit', ARRAY_FILTER_USE_BOTH);
    }

    /** The archive's shelf, creating the shelf and its /a/ page on first use. */
    public static function ensureShelf(): string
    {
        $existing = self::db()->table('archive_sources')->where('slug', self::SLUG)->value('shelf_id');
        if ($existing) {
            return (string) $existing;
        }

        return self::db()->transaction(function () {
            $shelfId = self::db()->table('shelves')
                ->where('creator', AutoVersionResolver::CREATOR)->where('slug', self::SLUG)->value('id');

            if (! $shelfId) {
                $shelfId = (string) Str::uuid();
                self::db()->table('shelves')->insert([
                    'id' => $shelfId,
                    'creator' => AutoVersionResolver::CREATOR,
                    'creator_token' => null,
                    'name' => self::SHELF_NAME,
                    'slug' => self::SLUG,
                    'description' => 'Works imported from the Marxists Internet Archive (marxists.org).',
                    'visibility' => 'public',
                    'default_sort' => 'recent',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            self::db()->table('archive_sources')->insert([
                'id' => (string) Str::uuid(),
                'shelf_id' => $shelfId,
                'slug' => self::SLUG,
                'display_name' => self::DISPLAY_NAME,
                'about' => 'Texts from the <a href="https://www.marxists.org/">Marxists Internet Archive</a>, '
                    . 'a volunteer-run library of Marxist writing. Each text here links back to its page on marxists.org '
                    . 'and carries the licence that page states.',
                'source_url' => self::SOURCE_URL,
                'certified_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return (string) $shelfId;
        });
    }
}
