<?php

namespace App\Console\Commands;

use App\Services\Translation\BookLanguageDetector;
use App\Services\Translation\StopwordProfiles;
use Illuminate\Console\Command;

/**
 * Writes the function-word language profiles (App\Services\Translation\StopwordProfiles) and the
 * detector's thresholds to a generated JSON file the Python converter reads, so "what language
 * is this passage in" has ONE vocabulary on both sides. The PDF page repair uses it to tell a
 * foreign-language passage (a quotation's original in a note) from a garbled text layer.
 * tests/Unit/Translation/StopwordProfilesExportParityTest.php fails when the committed file is
 * stale — re-run this and commit the result.
 */
class StopwordProfilesExportCommand extends Command
{
    protected $signature = 'translation:export-stopwords {--check : exit non-zero if the committed file is stale}';

    protected $description = 'Generate app/Python/ingestion/stopword_profiles.generated.json from StopwordProfiles';

    public const PATH = 'app/Python/ingestion/stopword_profiles.generated.json';

    public function handle(): int
    {
        $path = base_path(self::PATH);
        $content = self::render();

        if ($this->option('check')) {
            $ok = is_file($path) && file_get_contents($path) === $content;
            $this->line($ok ? 'stopword_profiles.generated.json is up to date.' : 'stopword_profiles.generated.json is STALE — run php artisan translation:export-stopwords');

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        file_put_contents($path, $content);
        $this->info('Wrote ' . self::PATH);

        return self::SUCCESS;
    }

    public static function render(): string
    {
        return json_encode([
            '_generated' => 'php artisan translation:export-stopwords — do not edit by hand',
            'min_token_rate' => BookLanguageDetector::MIN_TOKEN_RATE,
            'min_distinct' => BookLanguageDetector::MIN_DISTINCT,
            'margin' => BookLanguageDetector::MARGIN,
            'profiles' => StopwordProfiles::all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
    }
}
