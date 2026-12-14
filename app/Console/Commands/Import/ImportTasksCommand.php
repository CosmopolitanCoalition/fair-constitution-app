<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\TasksImporter;

/**
 * Lane import-tools (W-0665). import:tasks: Tasks from simple list files (.txt, .md, .todo: one task a line, "- [x]" for done) and from
 * iCalendar tasks (VTODO in .ics files).
 *
 *   php artisan import:tasks person@example.test /path/on/this/box --dry-run
 *   php artisan import:tasks person@example.test /path/on/this/box
 *
 * Reads only the local folder or file given. Makes no network call. A second run writes nothing new.
 */
class ImportTasksCommand extends ImportCommand
{
    protected $description = 'Bring tasks in from simple list files or iCalendar tasks on this box.';

    protected static function commandName(): string
    {
        return 'import:tasks';
    }

    protected function importer(): FileImporter
    {
        return app(TasksImporter::class);
    }
}
