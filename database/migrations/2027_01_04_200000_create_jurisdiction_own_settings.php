<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane settings-reach (W-0709): the settings a jurisdiction amended itself.
 *
 * Every jurisdiction has a constitutional_settings row, and the map import fills
 * each row with the column defaults. So a row value alone cannot say whether a
 * place chose that value or only carries the default. This table says it: one row
 * per jurisdiction and setting that the jurisdiction amended by its own act.
 *
 * A child with no row here for a setting resolves the value of its nearest
 * ancestor that has one, else the top of its chain, else the default
 * (App\Services\Settings\SettingReach). No child settings row is rewritten.
 *
 * The amendment path (EnactmentService::applySettingChangeForKey) writes a row from
 * now on. The past is filled from the setting_changes ledger by the bounded command
 * settings:reach-backfill. The table holds one row per amendment pair, so it stays
 * small next to the jurisdictions table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jurisdiction_own_settings')) {
            return;
        }

        Schema::create('jurisdiction_own_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            // The constitutional_settings column the jurisdiction amended.
            $t->string('setting_key', 64);
            // The act that made the value its own. Null only when the act is unknown.
            $t->uuid('law_id')->nullable();
            // The setting_changes ledger row of the last amendment.
            $t->uuid('setting_change_id')->nullable();
            $t->timestampTz('amended_at')->nullable();
            // act: written by the amendment path. backfill: filled from setting_changes.
            $t->string('source', 12)->default('act');
            $t->timestampsTz();

            $t->unique(['jurisdiction_id', 'setting_key'], 'jurisdiction_own_settings_pair_unique');
            $t->index('setting_key', 'jurisdiction_own_settings_key_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jurisdiction_own_settings');
    }
};
