<?php

namespace App\Services\Import;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lane import-tools (W-0665). What the import page shows: the commands with the exact line to run
 * on the box, and the last runs with their counts. It reads at most one page of runs and the email
 * addresses of the people of those runs by their ids. It never reads the whole users table.
 */
class ImportTools
{
    /** The commands, in the order the page lists them, with the file endings each one reads. */
    public const COMMANDS = [
        ['kind' => 'notes', 'command' => 'import:notes', 'endings' => ['.md', '.markdown', '.txt'], 'source' => '/path/to/notes-folder'],
        ['kind' => 'contacts', 'command' => 'import:contacts', 'endings' => ['.vcf'], 'source' => '/path/to/contacts.vcf'],
        ['kind' => 'calendar', 'command' => 'import:calendar', 'endings' => ['.ics'], 'source' => '/path/to/calendar.ics'],
        ['kind' => 'tasks', 'command' => 'import:tasks', 'endings' => ['.txt', '.md', '.todo', '.ics'], 'source' => '/path/to/tasks-folder'],
        ['kind' => 'media', 'command' => 'import:media', 'endings' => [], 'source' => '/path/to/photos-folder'],
        ['kind' => 'chat', 'command' => 'import:chat', 'endings' => ['.jsonl'], 'source' => '/path/to/history.jsonl'],
        ['kind' => 'posts', 'command' => 'import:posts', 'endings' => ['.json'], 'source' => '/path/to/outbox.json'],
        ['kind' => 'routines', 'command' => 'import:routines', 'endings' => ['.json'], 'source' => '/path/to/routines-folder'],
    ];

    public function __construct(private readonly ImportLedger $ledger) {}

    /** @return array<string, mixed> */
    public function view(User $user, bool $operator): array
    {
        $email = (string) $user->email;
        $commands = array_map(fn ($c) => $c + [
            'dry_line' => 'php artisan '.$c['command'].' '.$email.' '.$c['source'].' --dry-run',
            'line' => 'php artisan '.$c['command'].' '.$email.' '.$c['source'],
        ], self::COMMANDS);
        $runs = $this->ledger->recent($operator ? null : (string) $user->getKey());
        // The email address of each person in the list, read by id for the runs on this page only.
        $ids = array_values(array_unique(array_column($runs, 'user_id')));
        $emails = $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->pluck('email', 'id')->map(fn ($e) => (string) $e)->all();
        $runs = array_map(fn ($r) => $r + ['person' => $emails[$r['user_id']] ?? null, 'mine' => $r['user_id'] === (string) $user->getKey()], $runs);

        return ['ready' => $this->ledger->ready(), 'is_operator' => $operator, 'commands' => $commands, 'runs' => $runs];
    }
}
