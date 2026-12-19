<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\Schema;

/**
 * The two tables the training gate reads to know a training is published
 * (TrainingGateService::hasLiveTraining). The engine asks the gate for every gated form, so a
 * fixture that files such a form needs the tables. They are made empty: no training is published,
 * so the gate is not armed and the form is decided by its own rules, as on a box before the
 * lessons are seeded. No assertion of a test changes.
 */
trait TrainingGateTables
{
    protected function makeTrainingGateTables(): void
    {
        Schema::dropIfExists('education_modules');
        Schema::dropIfExists('education_tracks');
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
    }
}
