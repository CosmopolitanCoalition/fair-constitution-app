<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0519 - the assistant from the first login.
 *
 * node_assistant_settings holds the one row the node operator sets: whether new people get the
 * assistant on the node's own model, the model's address and name, and how many requests a person
 * may make each day. The model key lives in the credential vault (user_secrets); this table keeps
 * only the id of that vault row.
 *
 * node_assistant_usage counts the requests each person made on the node's model, one row a day.
 *
 * assistant_first_steps records that a person finished the first-login step, so it is offered once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_assistant_settings')) {
            Schema::create('node_assistant_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->boolean('enabled')->default(true);
                $t->string('endpoint', 300)->nullable();
                $t->string('model', 120)->nullable();
                $t->uuid('secret_id')->nullable();
                $t->unsignedInteger('daily_requests')->default(20); // 0 means no limit
                $t->uuid('set_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('node_assistant_usage')) {
            Schema::create('node_assistant_usage', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('day', 10); // YYYY-MM-DD in UTC
                $t->unsignedInteger('requests')->default(0);
                $t->timestampsTz();
                $t->unique(['user_id', 'day'], 'node_assistant_usage_person_day');
            });
        }
        if (! Schema::hasTable('assistant_first_steps')) {
            Schema::create('assistant_first_steps', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_first_steps');
        Schema::dropIfExists('node_assistant_usage');
        Schema::dropIfExists('node_assistant_settings');
    }
};
