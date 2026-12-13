<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0603: an organization owns calendars, task lists, notes, files and media libraries.
 *
 *   - personal_calendars, task_projects and personal_notes get organization_id, beside the
 *     household_id they already have. A row has one owner: a person, a household or an organization.
 *   - user_id becomes optional on the five personal tables. A row an organization owns has no
 *     person as its owner, so no read by "my rows" ever returns it. The events of an organization's
 *     calendar and the tasks of its list have no person as owner for the same reason.
 *   - organization_media_libraries holds the named media libraries of an organization.
 *   - organization_files holds the files of an organization. A file with a library_id is one
 *     sound or video file of that library. The bytes live on the private disk under
 *     organizations/<organization id>/<file id>.
 *
 * Every step is guarded, so a second run does nothing and a fixture that lacks a table still works.
 */
return new class extends Migration
{
    private const PERSON_TABLES = ['personal_calendars', 'personal_events', 'task_projects', 'personal_tasks', 'personal_notes'];

    private const OWNED_TABLES = ['personal_calendars', 'task_projects', 'personal_notes'];

    public function up(): void
    {
        foreach (self::PERSON_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
                continue;
            }
            if (DB::getDriverName() === 'pgsql') {
                // One catalog change. No row is rewritten.
                DB::statement('alter table "'.$table.'" alter column "user_id" drop not null');
            } else {
                Schema::table($table, function (Blueprint $t) {
                    $t->uuid('user_id')->nullable()->change();
                });
            }
        }
        foreach (self::OWNED_TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'organization_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->uuid('organization_id')->nullable()->index();
                });
            }
        }
        if (! Schema::hasTable('organization_media_libraries')) {
            Schema::create('organization_media_libraries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id')->index();
                $t->string('name', 120);
                $t->uuid('created_by')->nullable(); // the officer who made the library
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        if (! Schema::hasTable('organization_files')) {
            Schema::create('organization_files', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('library_id')->nullable()->index(); // set: a sound or video file of that media library
                $t->uuid('user_id')->nullable(); // the officer who added the file
                $t->string('name', 180);
                $t->string('mime', 120);
                $t->unsignedBigInteger('bytes');
                $t->string('path', 255);
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['organization_id', 'deleted_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_files');
        Schema::dropIfExists('organization_media_libraries');
        foreach (self::OWNED_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'organization_id')) {
                continue;
            }
            // The rows an organization owns have no person as owner. They leave with the column.
            // The tasks of an organization's list go first: deleting the list would only unlink them.
            if ($table === 'task_projects' && Schema::hasTable('personal_tasks')) {
                DB::table('personal_tasks')->whereNull('user_id')
                    ->whereIn('project_id', fn ($q) => $q->select('id')->from('task_projects')->whereNotNull('organization_id'))->delete();
            }
            DB::table($table)->whereNotNull('organization_id')->delete();
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex($table.'_organization_id_index');
            });
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('organization_id');
            });
        }
        // user_id stays optional. Putting the rule back would fail on any row that has no person.
    }
};
