<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane media-worker (W-0633, W-0634). The media worker and content projects.
 *
 *   media_worker_switch   one row: is the media worker of this node on. Off by default.
 *   media_projects        a content project. A person owns it (user_id) or an organization owns it
 *                         (organization_id). Audience reads these two columns.
 *   media_project_items   the recordings, masters, cuts, caption files and translated caption files
 *                         of a project. Each points to a file in the owner's media folder by a path
 *                         relative to that folder.
 *   media_jobs            one job of the worker. It runs one bounded step at a time. Each step is
 *                         committed, so a stop or a kill loses one step at most.
 *
 * No table holds a media file. The files stay in the owner's media folder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_worker_switch')) {
            Schema::create('media_worker_switch', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->boolean('is_on')->default(false);
                $t->uuid('changed_by')->nullable();
                $t->timestampTz('changed_at')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('media_projects')) {
            Schema::create('media_projects', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // Exactly one of the two owners is set.
                $t->uuid('user_id')->nullable();
                $t->uuid('organization_id')->nullable();
                $t->string('name', 160);
                $t->string('status', 12)->default('active'); // active|archived
                // The folder for the files the project makes, relative to the owner's media
                // folder. Set once at creation. A new name does not move it.
                $t->string('folder', 300);
                $t->uuid('created_by');
                $t->timestampTz('archived_at')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['user_id', 'status'], 'media_projects_user_idx');
                $t->index(['organization_id', 'status'], 'media_projects_org_idx');
            });
        }

        if (! Schema::hasTable('media_project_items')) {
            Schema::create('media_project_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('project_id');
                // recording|master|cut|captions|translated_captions
                $t->string('kind', 24);
                $t->string('name', 200);
                // The file, relative to the owner's media folder. Never an absolute path.
                $t->string('path', 1000);
                // The language of a caption file, for example en or pt-br.
                $t->string('lang', 16)->nullable();
                // The item this one was made from, for example the recording of a master.
                $t->uuid('source_item_id')->nullable();
                // The job that made this item, when a job made it.
                $t->uuid('job_id')->nullable();
                $t->bigInteger('bytes')->nullable();
                $t->json('facts')->nullable();
                $t->uuid('added_by')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index(['project_id', 'kind'], 'media_project_items_project_idx');
            });
        }

        if (! Schema::hasTable('media_jobs')) {
            Schema::create('media_jobs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The kind of work. MediaJobKinds names every kind.
                $t->string('kind', 40);
                // The owner of the files: a person or an organization.
                $t->string('owner_kind', 12); // person|organization
                $t->uuid('owner_id');
                $t->uuid('project_id')->nullable();
                $t->json('input');
                // queued|running|paused|done|failed|cancelled
                $t->string('state', 12)->default('queued');
                $t->integer('steps_done')->default(0);
                $t->integer('steps_total')->default(1);
                // The measured time of the steps that finished, for the time left.
                $t->bigInteger('step_ms_total')->default(0);
                $t->integer('steps_measured')->default(0);
                // Where the next step starts. The kind of the job writes it.
                $t->json('resume')->nullable();
                $t->text('error')->nullable();
                // The last lines a program wrote when a step failed.
                $t->text('output_tail')->nullable();
                // The message that may run the next step. A newer message replaces an older one.
                $t->uuid('ticket')->nullable();
                $t->timestampTz('dispatched_at')->nullable();
                // A step in progress holds the job until this time.
                $t->timestampTz('lease_until')->nullable();
                $t->integer('attempts')->default(0);
                $t->uuid('created_by')->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['state', 'created_at'], 'media_jobs_state_idx');
                $t->index(['project_id', 'created_at'], 'media_jobs_project_idx');
                $t->index(['owner_kind', 'owner_id'], 'media_jobs_owner_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_jobs');
        Schema::dropIfExists('media_project_items');
        Schema::dropIfExists('media_projects');
        Schema::dropIfExists('media_worker_switch');
    }
};
