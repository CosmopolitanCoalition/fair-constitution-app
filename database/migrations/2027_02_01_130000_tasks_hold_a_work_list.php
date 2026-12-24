<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1109: a task list holds a whole list of work.
 *
 *   - task_projects gets the form of its numbers (prefix, digits, the next number), its own set of
 *     statuses, its sections, and the head of the file it was imported from.
 *   - personal_tasks gets a number, a section, a kind, a state (one of the statuses of the list), a
 *     blocker, the text that says when it is done, who it is given to, its place in the order, and
 *     the parts of an imported row that have no column of their own.
 *   - task_dependencies holds "this task waits on that one".
 *   - task_history holds who changed what, with the date.
 *
 * Every new column is optional and has no default, so PostgreSQL changes the catalog only and
 * writes no existing row. The two indexes on personal_tasks are built without a lock on writes.
 * Every step is guarded, so a run that was stopped goes on where it was.
 */
return new class extends Migration
{
    /** An index built without a write lock cannot run inside a transaction. */
    public $withinTransaction = false;

    private const LIST_COLUMNS = ['number_prefix', 'number_digits', 'next_number', 'statuses', 'sections', 'file_head'];

    private const TASK_COLUMNS = ['number', 'section', 'work_kind', 'state', 'blocker', 'done_when', 'assignee_kind', 'assignee_id', 'assignee_name',
        'sort_order', 'position', 'work', 'import_hash'];

    public function up(): void
    {
        if (Schema::hasTable('task_projects') && ! Schema::hasColumn('task_projects', 'number_prefix')) {
            Schema::table('task_projects', function (Blueprint $t) {
                $t->string('number_prefix', 16)->nullable(); // set: the tasks of this list have numbers
                $t->unsignedSmallInteger('number_digits')->nullable();
                $t->unsignedInteger('next_number')->nullable();
                // json, not jsonb: jsonb changes the order of the keys, and the export gives the file back as it came.
                $t->json('statuses')->nullable();
                $t->json('sections')->nullable();
                $t->json('file_head')->nullable();
            });
        }
        if (Schema::hasTable('personal_tasks') && ! Schema::hasColumn('personal_tasks', 'number')) {
            Schema::table('personal_tasks', function (Blueprint $t) {
                $t->string('number', 40)->nullable();
                $t->string('section', 80)->nullable();
                $t->string('work_kind', 40)->nullable();
                $t->string('state', 24)->nullable();
                $t->string('blocker', 60)->nullable();
                $t->text('done_when')->nullable();
                $t->string('assignee_kind', 12)->nullable(); // person|agent
                $t->uuid('assignee_id')->nullable();
                $t->string('assignee_name', 120)->nullable();
                $t->integer('sort_order')->nullable();
                $t->integer('position')->nullable(); // the place of the row in the imported file
                $t->json('work')->nullable();
                $t->char('import_hash', 64)->nullable();
            });
        }
        if (Schema::hasTable('personal_tasks')) {
            $this->index('personal_tasks_list_number_uq', 'personal_tasks', 'project_id, number', true);
            $this->index('personal_tasks_assignee_idx', 'personal_tasks', 'assignee_id', false);
        }
        if (! Schema::hasTable('task_dependencies')) {
            Schema::create('task_dependencies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('task_id');
                $t->uuid('project_id')->nullable()->index();
                $t->uuid('needs_id')->nullable()->index(); // empty: the number is not in the list yet
                $t->string('needs_number', 40)->nullable();
                $t->unsignedSmallInteger('place')->default(0);
                $t->timestampTz('created_at')->nullable();
                $t->index(['task_id', 'place']);
                $t->foreign('task_id')->references('id')->on('personal_tasks')->cascadeOnDelete();
            });
        }
        if (! Schema::hasTable('task_history')) {
            Schema::create('task_history', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('task_id');
                $t->uuid('project_id')->nullable()->index();
                $t->unsignedInteger('seq');
                $t->string('on_date', 40)->nullable(); // the day as the line gives it
                $t->text('note')->nullable();
                $t->string('by_kind', 12)->nullable(); // person|agent, empty for a line of an imported file
                $t->uuid('by_id')->nullable(); // the person, or the person the agent acts for
                $t->string('by_name', 120)->nullable(); // the name of the agent
                $t->json('changes')->nullable();
                $t->json('extra')->nullable(); // the other parts of an imported line
                $t->boolean('imported')->default(false);
                $t->timestampTz('created_at')->nullable();
                $t->unique(['task_id', 'seq']);
                $t->foreign('task_id')->references('id')->on('personal_tasks')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('task_history');
        Schema::dropIfExists('task_dependencies');
        foreach (['personal_tasks_list_number_uq', 'personal_tasks_assignee_idx'] as $name) {
            DB::statement('drop index if exists '.$name);
        }
        foreach (['personal_tasks' => self::TASK_COLUMNS, 'task_projects' => self::LIST_COLUMNS] as $table => $columns) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $columns[0])) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($columns));
            }
        }
    }

    private function index(string $name, string $table, string $columns, bool $unique): void
    {
        $kind = $unique ? 'unique index' : 'index';
        if (DB::getDriverName() !== 'pgsql') {
            DB::statement("create $kind if not exists $name on $table ($columns)");

            return;
        }
        // A build that was stopped leaves an index that is not valid. It is dropped and built again.
        $valid = DB::selectOne('select i.indisvalid as ok from pg_class c join pg_index i on i.indexrelid = c.oid where c.oid = to_regclass(?)', [$name]);
        if ($valid !== null && ! $valid->ok) {
            DB::statement("drop index concurrently if exists $name");
        }
        DB::statement("create $kind concurrently if not exists $name on $table ($columns)");
    }
};
