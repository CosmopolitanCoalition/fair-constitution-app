<?php

namespace App\Console\Commands;

use App\Services\Assistant\Forms\FormFields;
use Illuminate\Console\Command;

/**
 * W-0595 - prints every form of the registry with its coverage by the assistant's field list:
 * covered, refused (never filed by the general tool), no handler, or not covered.
 * A covered form is printed with its fields, their types and their required marks.
 * It reads the registry and the field list only. No database is read.
 */
class AssistantFormCoverageCommand extends Command
{
    protected $signature = 'assistant:form-coverage {--json : Print the list as JSON} {--covered : Print only the covered forms}';

    protected $description = 'List every constitutional form with its assistant field list: covered or not, the fields and the count (read-only).';

    public function handle(): int
    {
        $rows = FormFields::coverage();
        $counts = array_count_values(array_column($rows, 'status')) + ['covered' => 0, 'refused' => 0, 'no_handler' => 0, 'not_covered' => 0];
        if ($this->option('covered')) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['status'] === 'covered'));
        }
        if ($this->option('json')) {
            $this->line((string) json_encode(['total' => array_sum($counts), 'counts' => $counts, 'forms' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $words = ['covered' => 'covered', 'refused' => 'never by the assistant', 'no_handler' => 'no handler', 'not_covered' => 'not covered'];
        foreach ($rows as $r) {
            $this->line(sprintf('%-10s %-14s %s%s', $r['id'], '['.$words[$r['status']].']', $r['name'],
                $r['status'] === 'covered' ? ' ('.count($r['fields']).' fields)' : ''));
            if ($r['reason'] !== null) {
                $this->line('             '.$r['reason']);
            }
            foreach ($r['fields'] as $f) {
                $mark = $f['required'] ? 'required' : ($f['needed_when'] !== null || $f['needed_unless'] !== null ? 'required in some cases' : 'optional');
                $this->line(sprintf('             - %-20s %-9s %-22s %s (%s)%s', $f['name'], $f['type'], $mark, $f['label'], $f['source'],
                    $f['choices'] !== null ? ' ['.implode(', ', $f['choices']).']' : ''));
            }
        }
        $this->newLine();
        $this->info(sprintf('%d forms. Covered: %d. Never by the assistant: %d. No handler: %d. Not covered: %d.',
            array_sum($counts), $counts['covered'], $counts['refused'], $counts['no_handler'], $counts['not_covered']));

        return self::SUCCESS;
    }
}
