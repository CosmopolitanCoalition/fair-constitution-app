<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Speech accuracy of the room voice loop (W-0551, lane voice-loop).
 *
 * voice_accuracy_runs keeps one measurement: how many test phrases were read, how many words
 * they hold, how many words speech to text got wrong, the share of words heard right, and
 * when it ran. The test phrases are made by the node's own speech output. No recording of a
 * person is used, so a row holds no personal data. The system page shows the newest row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voice_accuracy_runs')) {
            return;
        }
        Schema::create('voice_accuracy_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestampTz('measured_at')->index();
            $t->unsignedSmallInteger('phrases');
            $t->unsignedSmallInteger('failed')->default(0);
            $t->unsignedInteger('words');
            $t->unsignedInteger('errors');
            $t->decimal('accuracy', 5, 2);
            $t->string('transcriber', 120);
            $t->json('results')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_accuracy_runs');
    }
};
