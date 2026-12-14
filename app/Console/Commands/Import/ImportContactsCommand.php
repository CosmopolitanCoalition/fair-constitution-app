<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\ContactsImporter;

/**
 * Lane import-tools (W-0665). import:contacts: Contacts from vCard files (.vcf, .vcard). One file may hold many cards.
 *
 *   php artisan import:contacts person@example.test /path/on/this/box --dry-run
 *   php artisan import:contacts person@example.test /path/on/this/box
 *
 * Reads only the local folder or file given. Makes no network call. A second run writes nothing new.
 */
class ImportContactsCommand extends ImportCommand
{
    protected $description = 'Bring contacts in from vCard files on this box.';

    protected static function commandName(): string
    {
        return 'import:contacts';
    }

    protected function importer(): FileImporter
    {
        return app(ContactsImporter::class);
    }
}
