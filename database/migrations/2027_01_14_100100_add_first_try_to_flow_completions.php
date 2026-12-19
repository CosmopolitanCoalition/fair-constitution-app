<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF8: the check score of a person's FIRST finished practice of a flow, kept once. The progress
 * page shows "right the first time" from it. Two counts only: no answer is kept.
 * The columns of the last finish (right_count, question_count) stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flow_completions') || Schema::hasColumn('flow_completions', 'first_right_count')) {
            return;
        }
        Schema::table('flow_completions', function (Blueprint $t) {
            $t->unsignedSmallInteger('first_right_count')->nullable();
            $t->unsignedSmallInteger('first_question_count')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('flow_completions', 'first_right_count')) {
            Schema::table('flow_completions', function (Blueprint $t) {
                $t->dropColumn(['first_right_count', 'first_question_count']);
            });
        }
    }
};
