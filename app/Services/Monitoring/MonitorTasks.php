<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane monitoring (W-0724): the tasks a monitored problem opens.
 *
 * Each source owner has one task list named "Machines and network". It is a row of task_projects,
 * the same table every task list lives in: a household's list carries household_id, an
 * organization's list carries organization_id and no person, a person's list carries only the
 * person. A problem opens one task in that list. The caller makes sure it is called once for each
 * problem. When the problem ends the task is closed, or noted when someone closed it already.
 */
class MonitorTasks
{
    public const LIST_NAME = 'Machines and network';

    /** Opens the task for one problem. Returns the task id, or null when this node has no task tables. */
    public function open(object $source, string $title, string $notes, int $priority): ?string
    {
        if (! Schema::hasTable('personal_tasks') || ! Schema::hasTable('task_projects')) {
            return null;
        }
        $listId = $this->listFor($source);
        // A task in an organization's list has no person as its owner, like every task of that list.
        $orgList = $source->owner_type === 'organization' && Schema::hasColumn('task_projects', 'organization_id');
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert([
            'id' => $id, 'user_id' => $orgList ? null : (string) $source->user_id, 'project_id' => $listId,
            'title' => mb_substr($title, 0, 240), 'notes' => mb_substr($notes, 0, 4000), 'status' => 'open',
            'priority' => max(1, min(5, $priority === 0 ? 3 : $priority)),
            'external_source' => 'monitoring', 'external_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Adds one line to the notes of a task. The state of the task stays. */
    public function note(string $taskId, string $note): void
    {
        if (! Schema::hasTable('personal_tasks')) {
            return;
        }
        $notes = DB::table('personal_tasks')->where('id', $taskId)->value('notes');
        if ($notes !== null) {
            DB::table('personal_tasks')->where('id', $taskId)->update(['notes' => mb_substr(trim((string) $notes."\n".$note), -4000), 'updated_at' => now()]);
        }
    }

    /** Closes the task of a problem that ended. A task someone already closed gets a note only. */
    public function close(string $taskId, string $note): void
    {
        if (! Schema::hasTable('personal_tasks')) {
            return;
        }
        $task = DB::table('personal_tasks')->where('id', $taskId)->first(['id', 'status', 'notes']);
        if (! $task) {
            return;
        }
        $notes = trim((string) $task->notes."\n".$note);
        $set = ['notes' => mb_substr($notes, -4000), 'updated_at' => now()];
        if ($task->status === 'open') {
            $set += ['status' => 'done', 'completed_at' => now()];
        }
        DB::table('personal_tasks')->where('id', $taskId)->update($set);
    }

    /** The "Machines and network" list of the source owner, made on first use. */
    private function listFor(object $source): string
    {
        $q = DB::table('task_projects')->where('name', self::LIST_NAME);
        $row = ['id' => (string) Str::uuid(), 'name' => self::LIST_NAME, 'created_at' => now(), 'updated_at' => now()];
        if ($source->owner_type === 'household' && Schema::hasColumn('task_projects', 'household_id')) {
            $q->where('household_id', $source->owner_id);
            $row += ['user_id' => (string) $source->user_id, 'household_id' => (string) $source->owner_id];
        } elseif ($source->owner_type === 'organization' && Schema::hasColumn('task_projects', 'organization_id')) {
            $q->where('organization_id', $source->owner_id);
            $row += ['user_id' => null, 'organization_id' => (string) $source->owner_id];
        } else {
            $q->where('user_id', $source->user_id);
            if (Schema::hasColumn('task_projects', 'household_id')) {
                $q->whereNull('household_id');
            }
            if (Schema::hasColumn('task_projects', 'organization_id')) {
                $q->whereNull('organization_id');
            }
            $row += ['user_id' => (string) $source->user_id];
        }
        $found = $q->value('id');
        if ($found) {
            return (string) $found;
        }
        DB::table('task_projects')->insert($row);

        return $row['id'];
    }
}
