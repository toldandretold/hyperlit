<?php

namespace App\Console\Commands;

use App\Services\Hypercites\CandidateDetector;
use Illuminate\Console\Command;

/**
 * Re-run hypercite detection for specific candidates with today's code, in
 * place (CandidateDetector::redetectOne) — the terminal twin of the
 * workbench's ↻ re-detect. For getting a matcher fix onto the case that
 * prompted it without re-scanning a whole journal.
 */
class HyperciteRedetectCommand extends Command
{
    protected $signature = 'hypercite:redetect {candidate* : hypercite_candidates id(s) (candidate.id in a case file)}';

    protected $description = 'Re-detect individual hypercite candidates in place';

    public function handle(CandidateDetector $detector): int
    {
        $failed = 0;
        foreach ((array) $this->argument('candidate') as $id) {
            $r = $detector->redetectOne($id);
            if (! $r['ok']) {
                $this->error("{$id}: refused ({$r['refusal']})");
                $failed++;

                continue;
            }
            $this->line("{$id}: {$r['status']}"
                . ($r['quote_text'] ? ' — "' . mb_strimwidth($r['quote_text'], 0, 80, '…') . '"' : '')
                . ($r['occurrences'] ? " · {$r['occurrences']} location(s)" : '')
                . ($r['readings'] > 1 ? " across {$r['readings']} quotations" : ''));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
