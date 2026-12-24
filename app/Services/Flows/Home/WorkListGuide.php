<?php

namespace App\Services\Flows\Home;

use App\Services\Flows\FlowHolder;
use App\Services\Tasks\TaskActor;
use App\Services\Tasks\TaskBook;
use Illuminate\Support\Facades\DB;

/**
 * W-1109: the services of the work-list flow (resources/flows/work-list.json).
 *
 *   tasks.list.make  makes one task list of the person and its first task through TaskBook, the one
 *                    write path of the Task lists page. With numbers, the letters are the first
 *                    letter of the name and a dash.
 *   tasks.list.read  (read) the list made last by that name: how many tasks are open, and their titles.
 */
final class WorkListGuide
{
    /** How many tasks the read names. */
    private const NAMED = 5;

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'tasks.list.make' => $this->make($holder, $payload),
            'tasks.list.read' => $this->read($holder, $payload),
        };
    }

    private function make(FlowHolder $holder, array $p): array
    {
        $name = trim((string) ($p['name'] ?? ''));
        $title = trim((string) ($p['title'] ?? ''));
        if ($name === '' || $title === '') {
            return ['status' => 'refused', 'reason' => $name === '' ? __('Type a name for the list.') : __('Tell me what the task is.')];
        }
        if (! TaskBook::ready()) {
            return ['status' => 'refused', 'reason' => __('This box needs its database update first.')];
        }
        $book = app(TaskBook::class);
        $letter = preg_match('/\p{L}/u', $name, $m) === 1 ? mb_strtoupper($m[0]) : 'T';
        $made = DB::transaction(function () use ($book, $holder, $name, $title, $letter, $p) {
            $list = $book->createList($holder->user, ['name' => $name] + (($p['numbers'] ?? '') === 'yes' ? ['number_prefix' => $letter.'-'] : []));

            return is_string($list) ? $list : $book->create($holder->user, ['title' => mb_substr($title, 0, 240), 'project_id' => (string) $list->id], TaskActor::person((string) $holder->userId()));
        });

        return is_string($made) ? ['status' => 'refused', 'reason' => $made]
            : ['status' => 'accepted', 'words' => __('The list :name is made. First task: :task.', ['name' => $name, 'task' => trim($made->number.' '.$made->title)])];
    }

    private function read(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $name = trim((string) ($p['answers']['name']['name'] ?? ''));
        $list = DB::table('task_projects')->where('user_id', $uid)->where('name', $name)->orderByDesc('created_at')->first();
        if ($list === null || ! TaskBook::ready()) {
            return ['status' => 'read', 'words' => __('That list was not found.')];
        }
        $found = app(TaskBook::class)->search($uid, ['project_id' => (string) $list->id, 'status' => 'open', 'per_page' => self::NAMED]);

        return ['status' => 'read', 'words' => trans_choice('{1} :name: :count open task.|[0,*] :name: :count open tasks.', $found['meta']['total'], ['name' => $list->name, 'count' => $found['meta']['total']])
            .' '.implode(' ', array_map(fn ($t) => trim($t['number'].' '.$t['title'], ' .').'.', $found['data']))];
    }
}
