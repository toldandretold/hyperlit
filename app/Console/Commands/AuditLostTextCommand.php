<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Which converted PDF books are missing text their PDF prints — and whose fault it is. READ-ONLY.
 *
 * Mistral OCR stops short on some pages (most often it skips the page-foot note block under the
 * footnote rule), and nothing downstream can see a passage that was never read. Every PDF
 * conversion keeps original.pdf, the raw ocr_response.json and the converted main-text.md, so
 * this compares each book against its PDF's own text layer — no API call, nothing written to a
 * book — and puts every missing run down to one of two causes:
 *
 *   ocr_skipped     the raw OCR never held it. New conversions repair this themselves
 *                   (ingestion/pdf/page_repair.py); a reconvert repairs an existing book.
 *   converter_lost  the OCR read it and the converter dropped it — a converter bug to fix.
 *
 * Books with no usable text layer (scans) cannot be checked and are counted as such.
 *
 *   php artisan conversion:audit-lost-text                          # every PDF book
 *   php artisan conversion:audit-lost-text --journal=triplec --json=storage/app/lost-text.jsonl
 */
class AuditLostTextCommand extends Command
{
    protected $signature = 'conversion:audit-lost-text
        {--journal= : Journal slug, display-name fragment or journal_sources id}
        {--shelf= : Shelf id}
        {--book= : One book}
        {--limit=0 : Stop after N books (0 = all)}
        {--top=25 : Books to list, worst first}
        {--json= : Write one JSON row per checked book to this file}
        {--batch=20 : Books per Python process}';

    protected $description = 'Read-only: find PDF books missing text their PDF prints, and say whether the OCR or the converter lost it';

    public function handle(): int
    {
        $db = DB::connection('pgsql_admin');
        $books = $this->scope($db);
        if ($books === null) {
            return self::FAILURE;
        }
        // Only books whose artifacts make them checkable: a PDF conversion keeps all three.
        $dirs = [];
        foreach ($books as $row) {
            $dir = resource_path("markdown/{$row->book}");
            if (File::exists("{$dir}/original.pdf") && File::exists("{$dir}/ocr_response.json")
                && File::exists("{$dir}/main-text.md")) {
                $dirs[$row->book] = $dir;
            }
        }
        if ($dirs === []) {
            $this->info('No PDF conversions in scope.');
            return self::SUCCESS;
        }
        $this->line(count($dirs) . ' PDF book(s) to check (of ' . count($books) . ' in scope). Read-only; no API calls.');

        $rows = [];
        $bar = $this->output->createProgressBar(count($dirs));
        foreach (array_chunk($dirs, max(1, (int) $this->option('batch')), true) as $chunk) {
            $process = new Process(
                array_merge(['python3', '-m', 'ingestion.pdf.audit_lost_text'], array_values($chunk)),
                base_path('app/Python'),
            );
            $process->setTimeout(60 * count($chunk) + 60);
            $process->run();
            foreach (preg_split('/\R/', $process->getOutput()) as $line) {
                $row = json_decode(trim($line), true);
                if (is_array($row) && isset($row['book'])) {
                    $rows[$row['book']] = $row;
                }
            }
            if (! $process->isSuccessful()) {
                $this->newLine();
                $this->warn('  a batch failed: ' . substr(trim($process->getErrorOutput()), -300));
            }
            $bar->advance(count($chunk));
        }
        $bar->finish();
        $this->newLine(2);

        $titles = $books->pluck('title', 'book');
        $journals = $books->pluck('journal', 'book');
        if ($path = $this->option('json')) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, collect($rows)->map(fn ($r) => json_encode($r + [
                'title' => $titles[$r['book']] ?? null, 'journal' => $journals[$r['book']] ?? null,
            ]))->implode("\n") . "\n");
            $this->line("Wrote {$path}");
        }
        $this->report($rows, $titles, $journals);
        return self::SUCCESS;
    }

    private function report(array $rows, $titles, $journals): void
    {
        $status = collect($rows)->countBy(fn ($r) => $r['status'] ?? 'error');
        $ok = collect($rows)->filter(fn ($r) => ($r['status'] ?? '') === 'ok');
        $ocr = $ok->filter(fn ($r) => $r['ocr_skipped_chars'] > 0);
        $conv = $ok->filter(fn ($r) => $r['converter_lost_chars'] > 0);
        $any = $ok->filter(fn ($r) => $r['ocr_skipped_chars'] + $r['converter_lost_chars'] > 0);

        $this->info('Checked ' . $ok->count() . ' book(s) against their PDF text layer.');
        foreach ($status as $s => $n) {
            if ($s !== 'ok') {
                $this->line("  not checkable — {$s}: {$n}");
            }
        }
        $pct = $ok->count() ? round(100 * $any->count() / $ok->count(), 1) : 0;
        $this->line("Missing text: {$any->count()} book(s) ({$pct}%).");
        $this->line('  OCR skipped it:          ' . $ocr->count() . ' book(s), ' . number_format($ocr->sum('ocr_skipped_chars')) . ' chars — a reconvert re-reads these pages');
        $this->line('  converter dropped it:    ' . $conv->count() . ' book(s), ' . number_format($conv->sum('converter_lost_chars')) . ' chars — converter bugs');
        $this->line('  already re-read before:  ' . $ok->filter(fn ($r) => $r['repaired_before'] ?? false)->count() . ' book(s)');

        $byJournal = $any->groupBy(fn ($r) => $journals[$r['book']] ?? '(no journal)')
            ->map->count()->sortDesc()->take(12);
        if ($byJournal->isNotEmpty()) {
            $this->newLine();
            $this->line('Affected books by journal:');
            foreach ($byJournal as $j => $n) {
                $this->line("  {$n}  {$j}");
            }
        }

        $top = $any->sortByDesc(fn ($r) => $r['ocr_skipped_chars'] + $r['converter_lost_chars'])
            ->take((int) $this->option('top'));
        if ($top->isNotEmpty()) {
            $this->newLine();
            $this->line('Worst first:');
            foreach ($top as $r) {
                $title = mb_strimwidth((string) ($titles[$r['book']] ?? ''), 0, 60, '…');
                $this->line(sprintf('  %6d ocr %5d conv  %s  %s', $r['ocr_skipped_chars'],
                    $r['converter_lost_chars'], $r['book'], $title));
                $ex = $r['examples'][0] ?? null;
                if ($ex) {
                    $this->line('         p' . $ex['page'] . ' [' . $ex['cause'] . '] ' . mb_strimwidth($ex['excerpt'], 0, 110, '…'));
                }
            }
        }
    }

    /** @return \Illuminate\Support\Collection<int, object>|null */
    private function scope($db)
    {
        $q = $db->table('library as l')
            ->leftJoin('canonical_source as cs', 'cs.id', '=', 'l.canonical_source_id')
            ->leftJoin('journal_sources as js', 'js.id', '=', 'cs.journal_source_id')
            ->where('l.has_nodes', true)->where('l.book', 'not like', '%/%')
            ->where(fn ($w) => $w->whereNull('l.visibility')->orWhere('l.visibility', '!=', 'deleted'));
        if ($book = $this->option('book')) {
            $q->where('l.book', $book);
        }
        if ($shelf = $this->option('shelf')) {
            $q->whereIn('l.book', fn ($s) => $s->select('book')->from('shelf_items')->where('shelf_id', $shelf));
        }
        if ($journal = $this->option('journal')) {
            $isUuid = (bool) preg_match('/^[0-9a-f-]{36}$/i', $journal);
            $src = $db->table('journal_sources')
                ->when($isUuid, fn ($w) => $w->where('id', $journal))
                ->when(! $isUuid, fn ($w) => $w->where('slug', $journal)->orWhere('display_name', 'ilike', "%{$journal}%"))
                ->first(['id', 'display_name']);
            if (! $src) {
                $this->error("No journal_sources row matches '{$journal}'.");
                return null;
            }
            $this->line("Journal: {$src->display_name}");
            $q->where('cs.journal_source_id', $src->id);
        }
        if (($limit = (int) $this->option('limit')) > 0) {
            $q->limit($limit);
        }
        return $q->orderBy('l.book')->get(['l.book', 'l.title', 'js.display_name as journal']);
    }
}
