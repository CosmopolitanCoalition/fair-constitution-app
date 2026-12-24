<?php

namespace App\Console\Commands\Import;

use App\Models\User;
use App\Services\Import\MediaImport;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * Lane import-tools (W-0665). import:media: media and documents from a folder on this box into the
 * person's media folder, under "Imported/<folder name>", by the media job engine.
 *
 *   php artisan import:media person@example.test /path/on/this/box --dry-run
 *   php artisan import:media person@example.test /path/on/this/box
 *   php artisan import:media person@example.test /path/on/this/box --organization=<organization id>
 *
 * With --organization the files belong to the organization and are listed on its page (W-1037).
 * The files are copied. The source is never moved, changed or removed. The free space of the disk
 * is checked before each copy. Reads only the local folder given. Makes no network call. A second
 * run copies nothing new.
 */
class ImportMediaCommand extends Command
{
    protected $signature = 'import:media
            {email : The email address of the person the import is for}
            {source : A folder or a file on this box}
            {--organization= : The id of an organization this person manages; its page then lists the files}
            {--dry-run : Show what would be copied, and copy nothing}
            {--limit=0 : Stop after this many steps of the copy; the same line goes on later}
            {--fresh : Start a new copy job (files brought in before are still skipped)}
            {--queue : Leave the copy to the media worker instead of running it here}';

    protected $description = 'Copy media and documents in from a folder on this box into the person\'s media folder.';

    public function handle(MediaImport $media): int
    {
        $row = RealPeople::byEmail((string) $this->argument('email'));
        $user = $row !== null ? User::query()->find($row->id) : null;
        if ($user === null) {
            $this->error('No account on this node has that email address.');

            return self::FAILURE;
        }
        $result = $media->run($user, (string) $this->argument('source'), (bool) $this->option('dry-run'), max(0, (int) $this->option('limit')),
            (bool) $this->option('fresh'), (bool) $this->option('queue'), fn (string $line) => $this->line($line), $this->option('organization') ? strtolower((string) $this->option('organization')) : null);
        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }
        $this->info($result['message']);

        return self::SUCCESS;
    }
}
