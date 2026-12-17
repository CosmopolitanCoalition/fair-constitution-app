<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/*
 * W-0788: the Learn tracks at install. Before this, only the S8.1 save seeded them, so a box
 * that skipped the community part had no lessons.
 *
 * Migrations are the place install-time seeds already run inside the app (the clock registry,
 * 2026_08_08_220000_seed_clock_registry): every install path runs php artisan migrate. This
 * calls learn:seed --fresh-only, which seeds only a box with no Learn tracks and no seated role
 * holder, so an update never arms the training gate on a played world. A second run writes
 * nothing. config cga.education.seed_at_install (CGA_LEARN_SEED_AT_INSTALL) turns it off.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! config('cga.education.seed_at_install', true)) {
            return;
        }
        Artisan::call('learn:seed', ['--fresh-only' => true]);
    }

    public function down(): void
    {
        // The tracks stay: they are content, and a person may have trained on them.
    }
};
