<?php

namespace App\Console\Commands\Import;

use App\Services\Import\FileImporter;
use App\Services\Import\Kinds\PostsImporter;

/**
 * W-0827. import:posts: a person's own posts from the outbox file of a Mastodon account export.
 *
 *   php artisan import:posts person@example.test /path/on/this/box/outbox.json --dry-run
 *   php artisan import:posts person@example.test /path/on/this/box/outbox.json
 *
 * Each post takes its original date. The audience is "only me"; with --public it is everyone on
 * this box. Reads only the local file given. Makes no network call. A second run writes nothing new.
 */
class ImportPostsCommand extends ImportCommand
{
    protected $description = 'Bring a person\'s posts in from the export file of another platform, at their original dates.';

    protected static function commandName(): string
    {
        return 'import:posts';
    }

    protected function importer(): FileImporter
    {
        $importer = app(PostsImporter::class);
        // The audience of this run: only the person, or with --public everyone on this box.
        $importer->audience = $this->option('public') ? 'public' : 'me';

        return $importer;
    }

    protected static function shape(string $name): string
    {
        return parent::shape($name).'
            {--public : Everyone on this box reads the posts (without it, only the person reads them)}';
    }
}
