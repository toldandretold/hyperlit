<?php

/**
 * The Python converter's language profiles are GENERATED from StopwordProfiles. If this fails,
 * run `php artisan translation:export-stopwords` and commit the regenerated file.
 */

use App\Console\Commands\StopwordProfilesExportCommand;

test('the committed stopword_profiles.generated.json matches StopwordProfiles', function () {
    $path = dirname(__DIR__, 3) . '/' . StopwordProfilesExportCommand::PATH;
    expect(is_file($path))->toBeTrue();
    expect(file_get_contents($path))->toBe(StopwordProfilesExportCommand::render());
});
