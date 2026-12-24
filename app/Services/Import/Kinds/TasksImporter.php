<?php

namespace App\Services\Import\Kinds;

use App\Http\Controllers\Personal\Api\TasksApiController;
use App\Models\User;
use App\Services\Dav\DavText;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use App\Services\Import\LocalSource;
use App\Services\Import\StoreCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lane import-tools (W-0665). Tasks from a simple list file or from iCalendar tasks (VTODO).
 *
 * The simple list (.txt, .md, .todo): each file is one list of the person, named after the file.
 * Each line is one task:
 *
 *     - [ ] Buy bread due:2027-01-10 !2
 *     - [x] Call the bank
 *     * Water the plants
 *     Plain text is a task too
 *         A line indented under a task is a note of that task.
 *
 * "- [x]" marks a task done. "due:YYYY-MM-DD" sets the day it is due. "!1" (high) to "!5" (low)
 * sets the priority. Empty lines and lines that start with "#" are left out.
 *
 * An iCalendar file (.ics): each VTODO is one task, with its summary, description, due time,
 * status and priority.
 *
 * Each task is saved through the tasks store (TasksApiController::store), so its checks and its
 * change-feed row apply. A list is made through the same store when the person has none of that name.
 */
class TasksImporter implements FileImporter
{
    public function kind(): string
    {
        return 'tasks';
    }

    public function endings(): array
    {
        return ['txt', 'md', 'todo', 'ics'];
    }

    public function maxBytes(): int
    {
        return 10485760;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return __('the file is not UTF-8 text.');
        }
        if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) === 'ics') {
            return $this->ics($user, $rel, $text, $ctx);
        }
        $tasks = self::parseList($text);
        if ($tasks === []) {
            return __('the file holds no task.');
        }
        $list = mb_substr(trim(pathinfo($rel, PATHINFO_FILENAME)), 0, 120);
        $seen = [];
        foreach ($tasks as $task) {
            // The same line twice in a file is two tasks. Its place among equal lines is part of its key.
            $n = $seen[$task['line']] = ($seen[$task['line']] ?? 0) + 1;
            $ctx->item(LocalSource::key($rel, $n.':'.$task['line']), $rel.': '.mb_substr($task['title'], 0, 60), function () use ($user, $task, $list, $ctx) {
                $project = $this->project($user, $list, $ctx);
                if (is_string($project) && ! \Illuminate\Support\Str::isUuid($project)) {
                    return $project;
                }

                return $this->save($user, $task + ['project_id' => $project]);
            });
        }

        return null;
    }

    /**
     * The tasks of a simple list, in order.
     *
     * @return list<array{line: string, title: string, status: string, priority: ?int, due_at: ?string, notes: ?string}>
     */
    public static function parseList(string $text): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $out = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $raw) {
            if (trim($raw) === '') {
                continue;
            }
            $indented = preg_match('/^(\t| {2,})/', $raw) === 1;
            $line = trim($raw);
            if (str_starts_with($line, '#')) {
                continue;
            }
            $bullet = preg_match('/^([-*+]|\d+[.)])\s+/', $line) === 1;
            if ($indented && ! $bullet && $out !== []) {
                $last = count($out) - 1;
                $out[$last]['notes'] = mb_substr(trim(($out[$last]['notes'] ?? '')."\n".$line), 0, 5000);

                continue;
            }
            $title = (string) preg_replace('/^([-*+]|\d+[.)])\s+/', '', $line);
            $status = 'open';
            if (preg_match('/^\[([ xX\-])\]\s*/', $title, $box)) {
                $status = strtolower($box[1]) === 'x' ? 'done' : ($box[1] === '-' ? 'cancelled' : 'open');
                $title = substr($title, strlen($box[0]));
            }
            $due = null;
            if (preg_match('/(^|\s)due:(\d{4}-\d{2}-\d{2})(?=\s|$)/', $title, $d)) {
                $due = $d[2];
                $title = str_replace($d[0], $d[1], $title);
            }
            $priority = null;
            if (preg_match('/(^|\s)!([1-5])(?=\s|$)/', $title, $p)) {
                $priority = (int) $p[2];
                $title = str_replace($p[0], $p[1], $title);
            }
            $title = mb_substr(trim((string) preg_replace('/\s+/', ' ', $title)), 0, 240);
            if ($title === '') {
                continue;
            }
            $out[] = ['line' => $line, 'title' => $title, 'status' => $status, 'priority' => $priority, 'due_at' => $due, 'notes' => null];
        }

        return $out;
    }

    /** The tasks (VTODO) of an iCalendar file. */
    private function ics(User $user, string $rel, string $text, ImportContext $ctx): ?string
    {
        $todos = Blocks::of($text, 'VTODO');
        if ($todos === []) {
            return __('the file holds no task.');
        }
        $zone = (string) ($user->timezone ?: 'UTC');
        foreach ($todos as $n => $block) {
            $label = __(':file task :number', ['file' => $rel, 'number' => $n + 1]);
            $parsed = DavText::parse($block);
            if (! $parsed['ok'] || count($parsed['items']) !== 1) {
                $ctx->refuse($label.': '.($parsed['error'] ?? __('the task cannot be read.')));

                continue;
            }
            $todo = $parsed['items'][0];
            $title = trim(DavText::unescape((string) (DavText::first($todo, 'SUMMARY')['value'] ?? '')));
            $notes = trim(DavText::unescape((string) (DavText::first($todo, 'DESCRIPTION')['value'] ?? '')));
            $status = strtoupper(trim((string) (DavText::first($todo, 'STATUS')['value'] ?? '')));
            $prio = (int) trim((string) (DavText::first($todo, 'PRIORITY')['value'] ?? '0'));
            $task = [
                'title' => mb_substr($title !== '' ? $title : __('(no title)'), 0, 240),
                'notes' => $notes !== '' ? mb_substr($notes, 0, 5000) : null,
                'status' => $status === 'COMPLETED' ? 'done' : ($status === 'CANCELLED' ? 'cancelled' : 'open'),
                'priority' => $prio >= 1 && $prio <= 9 ? (int) ceil($prio / 2) : null,
                'due_at' => self::due(DavText::first($todo, 'DUE'), $zone),
            ];
            $ctx->item(LocalSource::key($rel, $block), $label, fn () => $this->save($user, $task));
        }

        return null;
    }

    /** A DUE value as a UTC time, or null. */
    private static function due(?array $prop, string $zone): ?string
    {
        if ($prop === null) {
            return null;
        }
        $v = strtoupper(trim((string) $prop['value']));
        try {
            if (preg_match('/^\d{8}$/', $v)) {
                return CarbonImmutable::createFromFormat('!Ymd', $v, 'UTC')?->format('Y-m-d');
            }
            if (preg_match('/^(\d{8}T\d{6})Z$/', $v, $m)) {
                return CarbonImmutable::createFromFormat('Ymd\THis', $m[1], 'UTC')?->format('Y-m-d\TH:i:s\Z');
            }
            if (preg_match('/^\d{8}T\d{6}$/', $v)) {
                $tz = trim((string) ($prop['params']['TZID'][0] ?? ''), " \"/");
                try {
                    new \DateTimeZone($tz);
                } catch (\Throwable) {
                    $tz = $zone;
                }

                return CarbonImmutable::createFromFormat('Ymd\THis', $v, $tz ?: 'UTC')?->utc()->format('Y-m-d\TH:i:s\Z');
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Saves one task through the tasks store.
     *
     * @param  array<string, mixed>  $task
     * @return array{id: string}|string
     */
    private function save(User $user, array $task): array|string
    {
        $data = array_filter(array_intersect_key($task, array_flip(['title', 'notes', 'status', 'priority', 'due_at', 'project_id'])), fn ($v) => $v !== null && $v !== '');
        $answer = StoreCall::as($user, $data, fn ($r) => app(TasksApiController::class)->store($r));
        if (is_string($answer)) {
            return $answer;
        }
        $id = StoreCall::idOf($answer);

        return $id === null ? __('The task was not saved.') : ['id' => $id];
    }

    /** The id of the person's list of this name. It is made through the tasks store when missing. */
    private function project(User $user, string $name, ImportContext $ctx): ?string
    {
        if ($name === '') {
            return null;
        }
        $memo = 'project:'.$name;
        // The memo is checked against the table: a list made inside an item that was rolled back is gone.
        if (isset($ctx->memo[$memo]) && DB::table('task_projects')->where('id', $ctx->memo[$memo])->exists()) {
            return $ctx->memo[$memo];
        }
        $id = DB::table('task_projects')->where('user_id', $user->getKey())->whereNull('household_id')->where('name', $name)->value('id');
        if ($id === null) {
            $answer = StoreCall::as($user, ['name' => $name], fn ($r) => app(TasksApiController::class)->createProject($r));
            if (is_string($answer)) {
                return $answer;
            }
            $id = StoreCall::idOf($answer);
        }

        return $ctx->memo[$memo] = $id !== null ? (string) $id : null;
    }
}
