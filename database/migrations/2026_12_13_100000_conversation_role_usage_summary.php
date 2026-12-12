<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Standing chats. A conversation may carry a role (a standing instruction), its own choice of
 * model, a running count of tokens used, and a summary that stands in for its older messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $t) {
            $t->text('role_text')->nullable();
            $t->string('brain', 12)->nullable(); // main|local; empty follows the person's setting
            $t->text('summary')->nullable();
            $t->timestampTz('summary_through', 6)->nullable(); // messages up to this moment are in the summary
            $t->unsignedInteger('compacted_count')->default(0);
            $t->unsignedBigInteger('tokens_in')->default(0);
            $t->unsignedBigInteger('tokens_out')->default(0);
            $t->unsignedInteger('turns')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $t) {
            $t->dropColumn(['role_text', 'brain', 'summary', 'summary_through', 'compacted_count', 'tokens_in', 'tokens_out', 'turns']);
        });
    }
};
