<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling 2026-12-19 (rubric advocate-files-on-any-case): an advocate files on a case
 * only when joined to it. An advocate may ask to join a case. A party may invite an advocate.
 * Each has an accept and a decline.
 *
 * One row per request or invitation. `origin` is `request` (the advocate asked) or `invitation`
 * (a party asked). `status` is pending, accepted or declined.
 *
 * Cost: a new, empty table. No existing row of any table is read or written. An advocate of a
 * case opened before this day is joined without a row here: the case names the advocate
 * (`cases.advocate_id`) or a party names the advocate (`case_parties.represented_by_advocate_id`),
 * and both are read at the time of the filing (App\Services\Judiciary\AdvocateJoinders).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('case_advocate_joinders')) {
            return;
        }
        Schema::create('case_advocate_joinders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id');
            $t->uuid('advocate_id');
            $t->uuid('advocate_user_id');
            $t->uuid('party_id')->nullable();
            $t->string('origin', 20);
            $t->string('status', 20);
            $t->uuid('opened_by_user_id');
            $t->uuid('answered_by_user_id')->nullable();
            $t->string('answered_as', 20)->nullable();
            $t->timestampTz('answered_at')->nullable();
            $t->text('note')->nullable();
            $t->timestampsTz();
            $t->index(['case_id', 'advocate_id'], 'case_advocate_joinders_case_advocate_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_advocate_joinders');
    }
};
