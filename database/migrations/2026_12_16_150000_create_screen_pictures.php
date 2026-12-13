<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pictures of the screen that a person told the assistant to keep (W-0566). A picture that the
 * person did not ask to keep never gets a row. The bytes live on the private disk under
 * people/<person id>/screens/<picture id>. Every read goes by the person's id and the picture's id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('screen_pictures')) {
            return;
        }
        Schema::create('screen_pictures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id'); // the person who shared and kept the picture
            $t->string('name', 180);
            $t->string('mime', 40);
            $t->unsignedBigInteger('bytes');
            $t->string('path', 255);
            $t->string('page', 200)->nullable(); // the page the person was on
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['user_id', 'deleted_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screen_pictures');
    }
};
