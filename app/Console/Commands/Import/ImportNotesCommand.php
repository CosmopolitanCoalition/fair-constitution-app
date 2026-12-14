<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\NotesImporter;

/**
 * Lane import-tools (W-0665). import:notes: Notes from a folder of text and Markdown files (.md, .markdown, .txt). Folders become labels,
 * front matter is read, and files a note links to by a relative path are copied as attachments.
 *
 *   php artisan import:notes person@example.test /path/on/this/box --dry-run
 *   php artisan import:notes person@example.test /path/on/this/box
 *
 * Reads only the local folder or file given. Makes no network call. A second run writes nothing new.
 */
class ImportNotesCommand extends ImportCommand
{
    protected $description = 'Bring notes in from a folder of text and Markdown files on this box. Folders become labels.';

    protected static function commandName(): string
    {
        return 'import:notes';
    }

    protected function importer(): FileImporter
    {
        return app(NotesImporter::class);
    }
}
