<?php

use App\Services\Authors\MarxistsAuthors;
use App\Services\Marxists\MarxistsArchive;

/*
 * An author added to the bulk import (MarxistsArchive::AUTHORS) whose fallback credit is missing
 * from the credit map would import every uncredited page (De Leon's carry no credit at all) with
 * nobody linked, and so nothing on their /a/ page.
 */
it('maps every bulk-import author\'s fallback credit to an author page', function () {
    foreach (MarxistsArchive::AUTHORS as $key => $config) {
        if ($config['default_credit'] === null) {
            continue; // the Marx/Engels archive: two people, so an uncredited page stays unlinked
        }
        expect(MarxistsAuthors::identify($config['default_credit']))->not->toBeNull("{$key}: {$config['default_credit']}");
    }
});

it('reads the credit spellings the new authors\' pages actually print', function () {
    $cases = [
        'G.V. Plekhanov' => 'plekhanov', 'Georgi Plekhanov' => 'plekhanov',
        'MN Roy' => 'mn-roy', 'M.N. Roy' => 'mn-roy',
        'Georg Lukacs' => 'lukacs', 'Georg Lukács' => 'lukacs',
        'Alexandra Kollontai' => 'kollontai', 'Daniel De Leon' => 'deleon',
    ];
    foreach ($cases as $credit => $slug) {
        expect(array_column(MarxistsAuthors::identify($credit) ?? [], 'slug'))->toBe([$slug], $credit);
    }
    // "Hal Draper, Harold Draper" — one person under two names is one link.
    expect(array_column(MarxistsAuthors::identify('Hal Draper, Harold Draper'), 'slug'))->toBe(['draper']);
});
