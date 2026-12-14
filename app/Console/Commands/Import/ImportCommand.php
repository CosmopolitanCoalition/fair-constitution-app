<?php

namespace App\Console\Commands\Import;

use App\Models\User;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportRunner;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * Lane import-tools (W-0665). The shared part of the import commands (import:notes,
 * import:contacts, import:calendar, import:tasks, import:chat, import:routines).
 *
 * Each command runs on the box for ONE person, named by the email address of their account, and
 * reads ONLY the local folder or file given as the source. A web address or a network share is
 * refused. No network call is made. The run is bounded (--limit), goes on where it stopped (a
 * small state file), prints its counts as it goes, and --dry-run writes nothing.
 */
abstract class ImportCommand extends Command
{
    /** The name of the command, for example "import:notes". */
    abstract protected static function commandName(): string;

    /** The kind this command imports. */
    abstract protected function importer(): FileImporter;

    public function __construct()
    {
        $this->signature = static::shape(static::commandName());
        parent::__construct();
    }

    public function handle(ImportRunner $runner): int
    {
        $person = $this->person();
        if ($person === null) {
            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $result = $runner->run($this->importer(), $person, (string) $this->argument('source'), $dry,
            max(0, (int) $this->option('limit')), (bool) $this->option('fresh'), fn (string $line) => $this->line($line));

        return $this->finishWith($result);
    }

    /** The person the import is for, or null after an error line. */
    protected function person(): ?User
    {
        $row = RealPeople::byEmail((string) $this->argument('email'));
        $user = $row !== null ? User::query()->find($row->id) : null;
        if ($user === null) {
            $this->error('No account on this node has that email address.');
        }

        return $user;
    }

    /** Prints the end of a run and gives the exit code. */
    protected function finishWith(array $result): int
    {
        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }
        foreach ($result['problems'] ?? [] as $problem) {
            $this->warn('  '.$problem);
        }
        $this->info($result['message']);

        return self::SUCCESS;
    }

    /** The arguments and options every import command has, after its name. */
    protected static function shape(string $name): string
    {
        return $name.'
            {email : The email address of the person the import is for}
            {source : A folder or a file on this box}
            {--dry-run : Show what would be written, and write nothing}
            {--limit=0 : Stop after this many files; the same line goes on later}
            {--fresh : Start again from the first file (items brought in before are still skipped)}';
    }
}
