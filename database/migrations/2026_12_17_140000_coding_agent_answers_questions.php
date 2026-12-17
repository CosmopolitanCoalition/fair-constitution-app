<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane wb-agent - the owner's setting "Use this program to answer my questions". When it is on, the
 * owner's agent program on the box (Claude Code, with the owner's own sign-in) answers the owner's
 * ordinary questions when no model key of the owner's own answers. Off by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('coding_agent_settings') && ! Schema::hasColumn('coding_agent_settings', 'answer_questions')) {
            Schema::table('coding_agent_settings', function (Blueprint $t) {
                $t->boolean('answer_questions')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('coding_agent_settings', 'answer_questions')) {
            Schema::table('coding_agent_settings', function (Blueprint $t) {
                $t->dropColumn('answer_questions');
            });
        }
    }
};
