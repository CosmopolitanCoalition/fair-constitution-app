<?php

use App\Services\Household\HouseholdRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * household-rules lane (W-0719): who decides each household setting.
 *
 * household_setting_rules: one row for each household and setting. The rule is "one" (one adult
 * acts alone) or "two" (one adult asks and a second adult confirms). A household with no row for
 * a setting has not chosen yet. Households made before this change get rows that hold the rule
 * they had: "head" (only a head acts), "all" (every adult agrees) and "member" (any member but a
 * guest). The row "rules" says who changes the rules of such a household. Behaviour does not change.
 *
 * households.request_days: how many days a request for a second person stays open.
 *
 * household_proposals gets three columns: needs ("two" for a request that a second adult
 * confirms, empty for an act that waits for every adult), setting, and expires_at.
 *
 * The rows of existing households are written in bounded chunks. A run that stops is run again:
 * a household that already has rows is passed over.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('households')) {
            return;
        }
        if (! Schema::hasTable('household_setting_rules')) {
            Schema::create('household_setting_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id');
                $t->string('setting', 24); // membership | shared_spaces | succession | joining | registration | credentials | site | spending | profile | rules
                $t->string('rule', 8); // one | two, or a rule kept from before: head | all | member
                $t->uuid('chosen_by')->nullable(); // empty on rows written by this migration
                $t->timestampsTz();
                $t->unique(['household_id', 'setting']);
            });
        }
        if (! Schema::hasColumn('households', 'request_days')) {
            Schema::table('households', function (Blueprint $t) {
                $t->unsignedSmallInteger('request_days')->default(HouseholdRules::REQUEST_DAYS);
            });
        }
        if (Schema::hasTable('household_proposals')) {
            Schema::table('household_proposals', function (Blueprint $t) {
                if (! Schema::hasColumn('household_proposals', 'needs')) {
                    $t->string('needs', 8)->nullable();
                }
                if (! Schema::hasColumn('household_proposals', 'setting')) {
                    $t->string('setting', 24)->nullable();
                }
                if (! Schema::hasColumn('household_proposals', 'expires_at')) {
                    $t->timestampTz('expires_at')->nullable();
                }
            });
        }
        $this->backfill();
    }

    /** Writes the rule each existing household has today into per-setting rows, one chunk at a time. */
    private function backfill(): void
    {
        $hasRule = Schema::hasColumn('households', 'decision_rule');
        $columns = $hasRule ? ['id', 'decision_rule'] : ['id'];
        $done = 0;
        $started = microtime(true);
        DB::table('households')->select($columns)->chunkById(500, function ($rows) use ($hasRule, &$done, $started) {
            $ids = $rows->pluck('id')->map(fn ($v) => (string) $v)->all();
            $have = DB::table('household_setting_rules')->whereIn('household_id', $ids)->distinct()->pluck('household_id')->map(fn ($v) => (string) $v)->all();
            $insert = [];
            foreach ($rows as $row) {
                if (in_array((string) $row->id, $have, true)) {
                    continue;
                }
                foreach (HouseholdRules::fromPreset($hasRule ? (string) ($row->decision_rule ?? '') : '') as $setting => $rule) {
                    $insert[] = ['id' => (string) Str::uuid(), 'household_id' => (string) $row->id, 'setting' => $setting, 'rule' => $rule,
                        'chosen_by' => null, 'created_at' => now(), 'updated_at' => now()];
                }
            }
            DB::transaction(function () use ($insert) {
                foreach (array_chunk($insert, 500) as $part) {
                    DB::table('household_setting_rules')->insert($part);
                }
            });
            $done += count($ids);
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                fwrite(STDOUT, sprintf("  household rules: %d households  %.1fs\n", $done, microtime(true) - $started));
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_setting_rules');
        if (Schema::hasTable('households') && Schema::hasColumn('households', 'request_days')) {
            Schema::table('households', fn (Blueprint $t) => $t->dropColumn('request_days'));
        }
        if (Schema::hasTable('household_proposals')) {
            foreach (['needs', 'setting', 'expires_at'] as $column) {
                if (Schema::hasColumn('household_proposals', $column)) {
                    Schema::table('household_proposals', fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
