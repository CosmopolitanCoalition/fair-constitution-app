<?php

namespace App\Services\Import;

use App\Models\User;

/**
 * Lane import-tools (W-0665). One kind of import that reads text files: notes, contacts,
 * calendar, tasks, chat history or routines.
 *
 * The runner checks the source, walks its files, keeps the state file and the run row, and calls
 * read() for each file. read() splits the file into items and hands each item to $ctx->item()
 * with its source key and the write. The write goes through the store of that kind, so its checks,
 * labels and change records apply. In a dry run the write is not called.
 */
interface FileImporter
{
    /** The kind: notes, contacts, calendar, tasks, chat or routines. */
    public function kind(): string;

    /** The file endings this kind reads, lower case without the dot. */
    public function endings(): array;

    /** The largest file this kind reads, in bytes. */
    public function maxBytes(): int;

    /**
     * Reads one file. $rel is its path relative to the source, $text its content.
     * Returns null, or one plain sentence when the file as a whole cannot be read.
     */
    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string;
}
