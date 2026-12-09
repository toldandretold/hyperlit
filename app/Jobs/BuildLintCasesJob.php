<?php

namespace App\Jobs;

use App\Services\Conversion\ImportConsoleScope;
use App\Services\Conversion\LintCasesArchive;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Builds an import console's cases archive (⤓ reviewed cases / ⤓ sample cases). See
 * LintCasesArchive for why this is not done in the request.
 *
 * Rides `archive-export` for the reason BuildBookExportJob does: it is a tarball for a person who
 * is waiting, that worker is almost always idle, and it must NOT ride `default` — the consoles
 * are used exactly while a corpus-wide reconvert is draining there.
 */
class BuildLintCasesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1; // pressing the button again re-dispatches

    /** @param array{sample: bool, kinds: list<string>, per: ?int} $options */
    public function __construct(
        private ImportConsoleScope $scope,
        private array $options,
        private string $key,
    ) {
        $this->onQueue('archive-export');
    }

    public function handle(LintCasesArchive $archive): void
    {
        $started = microtime(true);
        $archive->build($this->scope, $this->options, $this->key);
        Log::info('Lint cases archive built', [
            'scope' => $this->scope->slug, 'sample' => $this->options['sample'],
            'seconds' => round(microtime(true) - $started, 1), 'state' => $archive->status($this->key),
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        app(LintCasesArchive::class)->markFailed($this->key, $e?->getMessage() ?: 'The build crashed — see logs.');
    }
}
