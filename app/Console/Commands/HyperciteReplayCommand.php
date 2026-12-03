<?php

namespace App\Console\Commands;

use App\Services\Hypercites\HyperciteCaseReplayer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Re-run hypercite matching on a downloaded case, offline (no database): the
 * case carries the detector's exact inputs and the whole cited book. Prints
 * what the detector saw, which reading it preferred, what the locator found
 * for each, and PASS/FAIL against the reviewer's expected quote. Exit 1 on
 * FAIL, so it sits in a fix → replay loop. See tests/hypercites/cases/README.md.
 */
class HyperciteReplayCommand extends Command
{
    protected $signature = 'hypercite:replay
        {case* : Case file(s) (hypercite-case-*.json) or directories of them}
        {--case-config : Replay under the config snapshot captured at export instead of the current config/hypercites.php}
        {--json : Print the raw replay result as JSON}';

    protected $description = 'Replay hypercite matching for downloaded case files (offline)';

    public function handle(HyperciteCaseReplayer $replayer): int
    {
        $files = [];
        foreach ((array) $this->argument('case') as $path) {
            if (is_dir($path)) {
                $files = array_merge($files, glob(rtrim($path, '/') . '/hypercite-case-*.json') ?: [], glob(rtrim($path, '/') . '/*.json') ?: []);
            } elseif (is_file($path)) {
                $files[] = $path;
            } else {
                $this->error("Not found: {$path}");

                return self::FAILURE;
            }
        }
        $files = array_values(array_unique($files));

        $failed = 0;
        foreach ($files as $file) {
            $case = json_decode((string) file_get_contents($file), true);
            if (! is_array($case) || ($case['case_kind'] ?? null) !== 'hypercite') {
                $this->warn('Skipped (not a hypercite case): ' . basename($file));

                continue;
            }

            $result = $this->replayUnder($case, $replayer);
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                self::render($this, $case, $result, basename($file));
            }
            if ($result['verdict'] === 'fail') {
                $failed++;
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function replayUnder(array $case, HyperciteCaseReplayer $replayer): array
    {
        if (! $this->option('case-config') || ! is_array($case['config'] ?? null)) {
            return $replayer->replay($case);
        }
        $saved = config('hypercites');
        config(['hypercites' => array_replace($saved, $case['config'])]);
        try {
            return $replayer->replay($case);
        } finally {
            config(['hypercites' => $saved]);
        }
    }

    /** Shared with hypercite:import-cases. */
    public static function render(Command $out, array $case, array $result, string $label): void
    {
        $c = $case['candidate'] ?? [];
        $out->newLine();
        $out->line("<options=bold>── {$label}</>");
        $out->line('  citing: ' . ($c['citing_book'] ?? '?') . ' — ' . Str::limit((string) ($case['citing']['library']['title'] ?? ''), 70));
        $out->line('  cited:  ' . ($c['cited_book'] ?? '?') . ' — ' . Str::limit((string) ($case['cited']['title'] ?? ''), 70));
        $out->line('  ref:    ' . ($c['reference_id'] ?? '?') . ' — ' . Str::limit(strip_tags((string) ($case['citing']['reference']['content'] ?? '')), 90));

        $in = $case['detector_input'] ?? null;
        if (is_array($in)) {
            $plain = (string) $in['plainText'];
            $m = (int) $in['marker_offset'];
            $out->line('  paragraph: …' . mb_substr($plain, max(0, $m - 220), min(220, $m)) . '<fg=yellow>⟦marker⟧</>' . mb_substr($plain, $m, 160) . '…');
        }

        $out->line('  stored:   ' . ($c['status'] ?? '?') . ' / ' . ($c['match_method'] ?? '-') . ' — "' . Str::limit((string) ($c['quote_text'] ?? ''), 90) . '"');
        $review = $case['review'] ?? [];
        if (! empty($review['expected_quote']) || ! empty($review['expected_status']) || ! empty($review['note'])) {
            $out->line('  reviewer: expected ' . (! empty($review['expected_quote']) ? '"' . $review['expected_quote'] . '"' : ($review['expected_status'] ?: '—'))
                . (! empty($review['note']) ? '  · note: ' . $review['note'] : ''));
        }

        $out->line('  <fg=cyan>spans the detector examined:</>');
        foreach ((array) ($result['detect_trace']['spans'] ?? []) as $span) {
            $mark = ($span['kept'] ?? false) ? '<fg=green>✓</>' : '<fg=red>✗</>';
            $why = ($span['kept'] ?? false) ? '' : ' (' . ($span['reason'] ?? '?') . ')';
            $meta = isset($span['distance']) ? " [dist {$span['distance']}, len {$span['len']}]" : '';
            $out->line("    {$mark} \"" . Str::limit((string) $span['text'], 90) . "\"{$meta}{$why}");
        }
        if ($result['quote'] ?? null) {
            $out->line('  nearest reading: "' . Str::limit((string) $result['quote']['text'], 90) . '" (' . $result['quote']['kind'] . ')');
        }

        $out->line('  <fg=cyan>locator (every reading, full ladder):</>');
        foreach ((array) ($result['resolve_trace']['tries'] ?? []) as $try) {
            $loc = $try['locations'][0] ?? null;
            $where = $loc ? ' → ' . ($loc['method'] ?? '?') . ' ' . round((float) ($loc['score'] ?? 0), 3) . ' @ ' . implode(',', array_map(fn ($id) => self::nodeLabel($case, $id), (array) $loc['node_ids'])) : '';
            $out->line("    [{$try['mode']}] \"" . Str::limit((string) $try['text'], 70) . "\" — {$try['found']} found{$where}");
        }

        $color = ['pass' => 'green', 'fail' => 'red'][$result['verdict']] ?? 'yellow';
        $offered = array_values(array_unique(array_filter(array_column((array) ($result['locations'] ?? []), 'quote'))));
        if (count($offered) > 1) {
            $out->line('  picker offers ' . count($offered) . ' quotations: ' . implode(' | ', array_map(fn ($q) => '"' . Str::limit($q, 50) . '"', $offered)));
        }
        $out->line("  replay:   {$result['status']}" . ($result['matched_text'] ? ' — "' . Str::limit($result['matched_text'], 90) . '"' : ''));
        $out->line("  <fg={$color};options=bold>" . strtoupper($result['verdict']) . "</> — {$result['verdict_reason']}");
    }

    private static function nodeLabel(array $case, string $nodeId): string
    {
        foreach ((array) ($case['cited']['nodes'] ?? []) as $n) {
            if (($n['node_id'] ?? null) === $nodeId) {
                return ($n['type'] ?? 'node') . '#' . ($n['startLine'] ?? '?') . ' "' . Str::limit((string) ($n['plainText'] ?? ''), 40) . '"';
            }
        }

        return $nodeId;
    }
}
