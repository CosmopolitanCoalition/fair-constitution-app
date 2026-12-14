<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The household kit (W-0493).
 *
 * households.org_toolkit: one setting that turns on the organization tools for a family that runs
 * as a business.
 *
 * household_proposals: an act that waits for every adult to agree, when the household decides
 * together. The act runs when the last adult agrees.
 *
 * household_succession_triggers: who takes over as head, and on which recorded event. The event is
 * recorded by a person. The hand-over is a separate act by the named person or by the other adults.
 *
 * household_preset_grants: the staff grants on the organization rail that the household preset made.
 * Only these grants are changed when the preset changes. A grant the agent made by hand stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('households')) {
            return;
        }
        if (! Schema::hasColumn('households', 'org_toolkit')) {
            Schema::table('households', function (Blueprint $t) {
                $t->boolean('org_toolkit')->default(false);
            });
        }
        if (! Schema::hasTable('household_proposals')) {
            Schema::create('household_proposals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id')->index();
                $t->string('act', 24); // invite | link | cancel_link | rename | remove_member | set_role | toolkit | set_preset
                $t->text('payload'); // the act's fields, as JSON
                $t->uuid('proposed_by');
                $t->text('agreed'); // the ids of the adults who agreed, as a JSON list
                $t->string('status', 10)->default('open'); // open | done | refused | failed
                $t->uuid('decided_by')->nullable();
                $t->string('note', 255)->nullable(); // the reason when the act failed at the end
                $t->timestampTz('decided_at')->nullable();
                $t->timestampsTz();
                $t->index(['household_id', 'status']);
            });
        }
        if (! Schema::hasTable('household_succession_triggers')) {
            Schema::create('household_succession_triggers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id')->index();
                $t->string('event', 16); // steps_down | cannot_act | away
                $t->uuid('successor_user_id');
                $t->string('status', 10)->default('armed'); // armed | recorded | done | cancelled
                $t->uuid('named_by');
                $t->uuid('from_user_id')->nullable(); // the head who hands over
                $t->uuid('recorded_by')->nullable();
                $t->timestampTz('recorded_at')->nullable();
                $t->string('note', 200)->nullable();
                $t->text('confirmed_by')->nullable(); // the ids of the other adults who confirmed, as a JSON list
                $t->uuid('handed_by')->nullable();
                $t->timestampTz('handed_at')->nullable();
                $t->string('problem', 255)->nullable(); // a refusal by the organizations module at hand-over
                $t->timestampsTz();
                $t->index(['household_id', 'status']);
            });
        }
        if (! Schema::hasTable('household_preset_grants')) {
            Schema::create('household_preset_grants', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id')->index();
                $t->uuid('user_id');
                $t->string('task', 24);
                $t->uuid('grant_id');
                $t->timestampsTz();
                $t->unique(['household_id', 'user_id', 'task']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('household_preset_grants');
        Schema::dropIfExists('household_succession_triggers');
        Schema::dropIfExists('household_proposals');
        if (Schema::hasTable('households') && Schema::hasColumn('households', 'org_toolkit')) {
            Schema::table('households', fn (Blueprint $t) => $t->dropColumn('org_toolkit'));
        }
    }
};
