<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Things an assistant or a build session wants a yes for. Only the owner's screen or voice decides. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_approvals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->uuid('api_key_id')->nullable();
            $t->string('kind', 24)->default('action');
            $t->string('title', 200);
            $t->text('detail')->nullable();
            $t->string('risk', 8)->default('normal');
            $t->string('status', 10)->default('pending');
            $t->string('decided_via', 8)->nullable();
            $t->timestampTz('expires_at');
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_approvals');
    }
};
