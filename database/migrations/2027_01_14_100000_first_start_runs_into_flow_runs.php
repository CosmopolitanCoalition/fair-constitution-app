<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF7: the first start runs on the guided-flow engine. Its runs move into flow_runs
 * (flow_id 'first-start', run mode 'real', no subject), and the table first_start_runs is dropped.
 * What replaces it: flow_runs, read and written by App\Services\Flows\FlowRuns.
 *
 * flow_runs gets four columns, for every flow:
 *   variant     the variant of the flow the run follows (the first start: box | owner | person).
 *               The host of the flow sets it when the run is made (App\Services\Flows\FlowHost).
 *   claim_hash  only on a run the box holds before any account: the hash of the token of the one
 *               device that runs it (App\Services\Flows\BoxClaim). Null: no device has it yet.
 *   claimed_at  the last time that device used the run. An old claim may be taken by another device.
 *   claim_outside  true when that device was outside the home network when it claimed or last used
 *               the run: a device on the home network may then take the run at once.
 *
 * The rows are copied in bounded batches. A first-start row whose holder already has a first-start
 * row in flow_runs is passed over, so the migration is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flow_runs')) {
            return;
        }
        Schema::table('flow_runs', function (Blueprint $t) {
            if (! Schema::hasColumn('flow_runs', 'variant')) {
                $t->string('variant', 20)->nullable();
            }
            if (! Schema::hasColumn('flow_runs', 'claim_hash')) {
                $t->string('claim_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('flow_runs', 'claimed_at')) {
                $t->timestampTz('claimed_at')->nullable();
            }
            if (! Schema::hasColumn('flow_runs', 'claim_outside')) {
                $t->boolean('claim_outside')->default(false);
            }
        });
        if (! Schema::hasTable('first_start_runs')) {
            return;
        }

        // The owner made in the middle of the box run went on with the box list while the box run was open.
        $boxOpen = DB::table('first_start_runs')->where('holder', 'box')->whereNull('finished_at')->exists();
        DB::table('first_start_runs')->orderBy('id')->chunkById(200, function ($rows) use ($boxOpen) {
            foreach ($rows as $r) {
                $has = DB::table('flow_runs')->where('holder', $r->holder)->where('flow_id', 'first-start')
                    ->where('mode', 'real')->where('subject_ref', '')->exists();
                if ($has) {
                    continue;
                }
                $variant = in_array($r->mode, ['box', 'owner', 'person'], true) ? $r->mode : 'person';
                if ($variant === 'owner' && $boxOpen && $r->finished_at === null) {
                    $variant = 'box';
                }
                DB::table('flow_runs')->insert([
                    'id' => (string) Str::uuid(), 'flow_id' => 'first-start', 'flow_version' => 1,
                    'holder' => $r->holder, 'user_id' => $r->user_id, 'mode' => 'real', 'subject_ref' => '',
                    'at' => $r->at, 'answers' => $r->answers ?? '{}', 'acts' => '{}', 'pass' => 1, 'variant' => $variant,
                    'finished_at' => $r->finished_at, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at,
                ]);
            }
        });
        Schema::drop('first_start_runs');
    }

    public function down(): void
    {
        if (! Schema::hasTable('flow_runs')) {
            return;
        }
        if (! Schema::hasTable('first_start_runs')) {
            Schema::create('first_start_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('holder', 60)->unique();
                $t->uuid('user_id')->nullable()->index();
                $t->string('mode', 10);
                $t->string('at', 40)->nullable();
                $t->jsonb('answers')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
            DB::table('flow_runs')->where('flow_id', 'first-start')->where('mode', 'real')->where('subject_ref', '')
                ->orderBy('id')->chunkById(200, function ($rows) {
                    foreach ($rows as $r) {
                        DB::table('first_start_runs')->insertOrIgnore([
                            'id' => $r->id, 'holder' => $r->holder, 'user_id' => $r->user_id,
                            'mode' => $r->holder === 'box' ? 'box' : (in_array($r->variant, ['owner', 'person'], true) ? $r->variant : 'owner'),
                            'at' => $r->at, 'answers' => $r->answers, 'finished_at' => $r->finished_at,
                            'created_at' => $r->created_at, 'updated_at' => $r->updated_at,
                        ]);
                    }
                });
            DB::table('flow_runs')->where('flow_id', 'first-start')->delete();
        }
        Schema::table('flow_runs', function (Blueprint $t) {
            foreach (['variant', 'claim_hash', 'claimed_at', 'claim_outside'] as $c) {
                if (Schema::hasColumn('flow_runs', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
