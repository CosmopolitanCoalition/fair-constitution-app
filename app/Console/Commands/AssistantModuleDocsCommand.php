<?php

namespace App\Console\Commands;

use App\Services\Assistant\ModuleDocs;
use Illuminate\Console\Command;

/**
 * Work row W-0520: writes one document for each module of the assistant (ModuleDocs has the contract).
 * It reads code only. No database is read.
 *
 *   php artisan assistant:module-docs
 *   php artisan assistant:module-docs --check
 */
class AssistantModuleDocsCommand extends Command
{
    protected $signature = 'assistant:module-docs {--check : Write nothing. End with 1 when a document is missing or differs from the tool list}';

    protected $description = 'Write the document of each assistant module from the tool list.';

    public function handle(): int
    {
        $root = base_path();
        if ($this->option('check')) {
            $stale = ModuleDocs::stale($root);
            foreach ($stale as $rel) {
                $this->error('stale: '.$rel);
            }
            $this->line($stale === [] ? 'Every module document matches the tool list.' : 'Run php artisan assistant:module-docs.');

            return $stale === [] ? self::SUCCESS : self::FAILURE;
        }
        $files = ModuleDocs::files();
        if (! is_dir($root.'/'.ModuleDocs::DIR)) {
            mkdir($root.'/'.ModuleDocs::DIR, 0775, true);
        }
        // A document of a module that is gone is removed, so the folder holds the living modules only.
        foreach (glob($root.'/'.ModuleDocs::DIR.'/*.md') ?: [] as $path) {
            if (! isset($files[ModuleDocs::DIR.'/'.basename($path)])) {
                unlink($path);
                $this->line('removed '.ModuleDocs::DIR.'/'.basename($path));
            }
        }
        foreach ($files as $rel => $content) {
            file_put_contents($root.'/'.$rel, $content);
            $this->line('wrote '.$rel);
        }

        return self::SUCCESS;
    }
}
