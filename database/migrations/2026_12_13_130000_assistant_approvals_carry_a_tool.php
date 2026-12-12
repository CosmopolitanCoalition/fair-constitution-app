<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An approval request can carry the assistant tool it stands for. When the person approves,
 * the node runs that tool once with the stored arguments and keeps what it answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_approvals', function (Blueprint $t) {
            $t->string('tool', 60)->nullable();
            $t->text('tool_args')->nullable();
            $t->text('result')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_approvals', fn (Blueprint $t) => $t->dropColumn(['tool', 'tool_args', 'result']));
    }
};
