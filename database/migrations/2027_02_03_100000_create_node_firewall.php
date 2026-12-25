<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1112 - what the owner chose on the page "What is open". One row for the box.
 *
 * mode is watch or closed. revision names the choice, and kept is the revision the owner said "keep" to.
 * reaches is JSON: service id in App\Services\Node\ExposedServices => reach. before is the choice that
 * comes back when the owner does not keep a new one. A new table only: no existing row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_firewall')) {
            return;
        }
        Schema::create('node_firewall', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('mode', 12)->default('watch');
            $t->string('revision', 40);
            $t->string('kept', 40)->nullable();
            $t->text('reaches')->nullable();
            $t->text('before')->nullable();
            $t->uuid('set_by')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_firewall');
    }
};
