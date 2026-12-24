<?php

namespace App\Console\Commands\Tasks;

use App\Models\User;
use App\Services\Tasks\TaskBook;
use App\Services\Tasks\WorkListFile;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * W-1109: brings a list of work (the form of docs/plans/ui/tools/work.json) into a task list.
 *
 *   php artisan tasks:import-list person@example.test docs/plans/ui/tools/work.json --name="Statecraft work"
 *   php artisan tasks:import-list person@example.test docs/plans/ui/tools/work.json --name="Statecraft work" --write
 *
 * The first line only says what would happen. A second --write writes nothing new. The command acts
 * as the person named, with the rights of that person. It reads one file of this box and makes no network call.
 */
class ImportWorkListCommand extends Command
{
    protected $signature = 'tasks:import-list
        {email : The email address of the person the import is for}
        {source : The JSON file on this box}
        {--list= : The id of the list to bring it into}
        {--name=Work list : The name of the list. A list of this owner with this name is used, and one is made when there is none}
        {--household= : The id of the household that owns the list}
        {--organization= : The id of the organization that owns the list}
        {--take-file : When a task was changed here and in the file, take the file}
        {--write : Write it. Without this option nothing is written}';

    protected $description = 'Bring a list of work (work.json) into a task list. Without --write it only says what would happen.';

    public function handle(TaskBook $book, WorkListFile $file): int
    {
        if (! TaskBook::ready()) {
            return $this->stop('This box needs its database update first. Run: php artisan migrate');
        }
        $row = RealPeople::byEmail((string) $this->argument('email'));
        $user = $row !== null ? User::query()->find($row->id) : null;
        if ($user === null) {
            return $this->stop('No account on this box has that email address.');
        }
        $path = (string) $this->argument('source');
        if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
            return $this->stop('That file is not on this box, or it cannot be read.');
        }
        if (filesize($path) > WorkListFile::MAX_BYTES) {
            return $this->stop('The file is too large.');
        }
        $read = $file->read((string) file_get_contents($path));
        if (is_string($read)) {
            return $this->stop($read);
        }
        $list = $this->found($book, (string) $user->getKey());
        if ($list === false) {
            return $this->stop('That list was not found, or more than one has this name. Use --list with its id.');
        }
        if ($list !== null && ! $book->mayChangeList($user, $list)) {
            return $this->stop('This person cannot change that list.');
        }
        $write = (bool) $this->option('write');
        if ($write && $list === null) {
            $list = $book->createList($user, array_filter(['name' => (string) $this->option('name'), 'household_id' => $this->option('household'), 'organization_id' => $this->option('organization')]));
            if (is_string($list)) {
                return $this->stop($list);
            }
        }
        $take = (bool) $this->option('take-file');
        $start = microtime(true);
        $out = $write ? $file->write($user, $list, $read, $take) : $file->plan($read, $list, $take);
        $this->line(sprintf('%d rows, %d sections, %d lines of history, %d links between tasks.', $out['rows'], $out['sections'], $out['history'], $out['waits']));
        $c = $out['counts'];
        $this->line(sprintf('New: %d. Changed in the file: %d. The same: %d. Changed here and kept: %d. Changed in both: %d. Removed here: %d. Not in the file: %d.',
            $c['new'], $c['changed'], $c['same'], $c['kept'], $c['conflict'], $c['removed'], $out['not_in_file']));
        foreach ($out['named'] as $n) {
            if ($n['what'] === 'conflict' || $this->output->isVerbose()) {
                $this->line('  '.$n['what'].'  '.$n['number'].'  '.$n['title']);
            }
        }
        foreach ($out['problems'] as $problem) {
            $this->warn('  '.$problem);
        }
        $this->info($write ? sprintf('Written in %.1f s. List: %s', microtime(true) - $start, $list->id) : 'Nothing was written. Add --write to bring it in.');

        return self::SUCCESS;
    }

    /** The list named by the options, null when it is still to be made, false when it cannot be told. */
    private function found(TaskBook $book, string $userId): object|false|null
    {
        if ($this->option('list')) {
            return $book->list($userId, (string) $this->option('list')) ?? false;
        }
        [$owner, $id] = match (true) {
            (bool) $this->option('household') => ['household', (string) $this->option('household')],
            (bool) $this->option('organization') => ['organization', (string) $this->option('organization')],
            default => ['me', null],
        };
        $same = array_values(array_filter($book->lists($userId, $owner, $id), fn ($l) => $l->name === (string) $this->option('name')));

        return count($same) > 1 ? false : ($same[0] ?? null);
    }

    private function stop(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
