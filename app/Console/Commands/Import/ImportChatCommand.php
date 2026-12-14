<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\ChatImporter;

/**
 * Lane import-tools (W-0665). import:chat: Chat or assistant history from a JSON lines file (.jsonl): one message a line as
 * {"conversation": "...", "role": "user" or "assistant", "text": "...", "at": "2025-03-01T10:00:00Z"}.
 * Each conversation is kept as a saved conversation marked as imported.
 *
 *   php artisan import:chat person@example.test /path/on/this/box --dry-run
 *   php artisan import:chat person@example.test /path/on/this/box
 *
 * Reads only the local folder or file given. Makes no network call. A second run writes nothing new.
 */
class ImportChatCommand extends ImportCommand
{
    protected $description = 'Bring chat or assistant history in from a JSON lines file on this box.';

    protected static function commandName(): string
    {
        return 'import:chat';
    }

    protected function importer(): FileImporter
    {
        return app(ChatImporter::class);
    }
}
