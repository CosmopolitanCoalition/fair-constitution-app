<?php

namespace App\Console\Commands\Tasks;

use App\Services\Tasks\TaskBook;
use App\Services\Tasks\WorkListFile;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * W-1109: writes a task list as a file in the form of docs/plans/ui/tools/work.json.
 *
 *   php artisan tasks:export-list person@example.test <list id> /path/on/this/box/work.json
 *
 * A list that was imported and not changed gives the same bytes back. The file holds the names of
 * the people and the agents who changed a task here.
 */
class ExportWorkListCommand extends Command
{
    protected $signature = 'tasks:export-list
        {email : The email address of a person who sees the list}
        {list : The id of the list}
        {target : The file to write on this box}';

    protected $description = 'Write a task list as a file in the form of work.json.';

    public function handle(TaskBook $book, WorkListFile $file): int
    {
        $row = RealPeople::byEmail((string) $this->argument('email'));
        $list = $row !== null && TaskBook::ready() ? $book->list((string) $row->id, (string) $this->argument('list')) : null;
        if ($list === null) {
            $this->error('That person sees no such list on this box.');

            return self::FAILURE;
        }
        $target = (string) $this->argument('target');
        // Written beside the target and moved, so a stopped export never leaves half a file.
        $part = $target.'.part';
        if (str_contains($target, '://') || @file_put_contents($part, $file->export($list)) === false || ! @rename($part, $target)) {
            $this->error('The file could not be written.');

            return self::FAILURE;
        }
        $this->info('Written: '.$target);

        return self::SUCCESS;
    }
}
