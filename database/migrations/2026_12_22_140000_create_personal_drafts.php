<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0592 - drafts that follow the person.
 *
 * personal_drafts  one unsent text of one person. `draft_key` names the kind and the target,
 *                  for example message:<conversation>, post:new or mail:new. The text and its
 *                  small extra fields are sealed in `sealed`. A row is removed on send, on
 *                  discard and after 30 days. Only the person's own signed-in sessions read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personal_drafts')) {
            return;
        }
        Schema::create('personal_drafts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('draft_key', 190);
            $t->text('sealed');
            $t->timestampsTz();
            // One draft for one key of one person. Every read starts from the person's id.
            $t->unique(['user_id', 'draft_key']);
            $t->index(['user_id', 'updated_at']);
            // The daily removal of old drafts reads by age.
            $t->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_drafts');
    }
};
