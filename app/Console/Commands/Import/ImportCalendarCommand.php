<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\CalendarImporter;

/**
 * Lane import-tools (W-0665). import:calendar: Calendar events from iCalendar files (.ics). One file may hold many events.
 *
 *   php artisan import:calendar person@example.test /path/on/this/box --dry-run
 *   php artisan import:calendar person@example.test /path/on/this/box
 *
 * Reads only the local folder or file given. Makes no network call. A second run writes nothing new.
 */
class ImportCalendarCommand extends ImportCommand
{
    protected $description = 'Bring calendar events in from iCalendar files on this box.';

    protected static function commandName(): string
    {
        return 'import:calendar';
    }

    protected function importer(): FileImporter
    {
        return app(CalendarImporter::class);
    }
}
