<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\RoutinesImporter;

/**
 * Lane import-tools (W-0665). import:routines: Routine files (feature packages, .json) through the routine pack importer. Each flow becomes a
 * routine of the person, switched off until the person looks at it.
 *
 *   php artisan import:routines person@example.test /path/on/this/box --dry-run
 *   php artisan import:routines person@example.test /path/on/this/box
 *
 * Reads only the local folder or file given. Makes no network call. A second run writes nothing new.
 */
class ImportRoutinesCommand extends ImportCommand
{
    protected $description = 'Bring routines in from routine package files on this box.';

    protected static function commandName(): string
    {
        return 'import:routines';
    }

    protected function importer(): FileImporter
    {
        return app(RoutinesImporter::class);
    }
}
