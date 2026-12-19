<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF8: a published lesson (education_modules) may name a guided flow as its practice part
 * (the id of a file in resources/flows). When it does, passing the lesson also needs the person's
 * practice of that flow finished with every check question right
 * (App\Services\Flows\Offers\LessonPractice). Null: the lesson is graded as before.
 *
 * It only adds a condition to passing a lesson. It opens no gate and moves no gate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('education_modules') || Schema::hasColumn('education_modules', 'practice_flow')) {
            return;
        }
        Schema::table('education_modules', function (Blueprint $t) {
            $t->string('practice_flow', 40)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('education_modules', 'practice_flow')) {
            Schema::table('education_modules', function (Blueprint $t) {
                $t->dropColumn('practice_flow');
            });
        }
    }
};
