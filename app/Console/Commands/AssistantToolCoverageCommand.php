<?php

namespace App\Console\Commands;

use App\Services\Assistant\FormCoverage;
use Illuminate\Console\Command;

/**
 * W-0602 - prints every constitutional form with the assistant tool that can file it: a tool of
 * its own, the general form tool, or none. With --write it writes the list to the pinned file
 * the desk reads (tests/fixtures/assistant_form_coverage.json). A note is required then, so a
 * change of the list is never silent. It reads code only. No database is read.
 *
 *   php artisan assistant:tool-coverage
 *   php artisan assistant:tool-coverage --write --note="The general form tool now files F-IND-016."
 */
class AssistantToolCoverageCommand extends Command
{
    protected $signature = 'assistant:tool-coverage {--write : Write the list to the pinned file} {--note= : Why the list changed. Required with --write} {--json : Print the list as JSON}';

    protected $description = 'List every constitutional form and the assistant tool that can file it: own tool, general form tool or none.';

    public function handle(): int
    {
        $rows = FormCoverage::rows();
        $none = FormCoverage::withNoTool();
        if ($this->option('json')) {
            $this->line((string) json_encode(['total_forms' => count($rows), 'state' => FormCoverage::state(), 'with_no_tool' => $none, 'forms' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $words = ['own' => 'own tool', 'general' => 'general form tool', 'none' => 'no tool'];
            foreach ($rows as $r) {
                $this->line(sprintf('%-10s %-20s %s%s', $r['id'], '['.$words[$r['via']].']', $r['name'], $r['tool'] !== null ? ' ('.$r['tool'].')' : ''));
            }
            $this->newLine();
            $this->info(sprintf('%d forms. With a tool: %d. With no tool: %d. The general form tool is %s on this node.',
                count($rows), count($rows) - count($none), count($none), FormCoverage::generalBuilt() ? 'built' : 'not built'));
        }
        if (! $this->option('write')) {
            return self::SUCCESS;
        }
        $note = trim((string) $this->option('note'));
        if ($note === '') {
            $this->error('Give a note with --note="..." that says why the list changed. Nothing was written.');

            return self::FAILURE;
        }
        $this->info('Written: '.FormCoverage::write($note));

        return self::SUCCESS;
    }
}
