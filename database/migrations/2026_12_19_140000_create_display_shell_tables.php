<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The display shell (W-0555): tab groups a person keeps on one display, and the alerts a display shows.
 *
 * display_tab_groups       one named group of page tabs, for one person on one display
 * display_alerts           one alert with a level, a way to show it and an audience
 * display_alert_dismissals who dismissed which alert, so it leaves that person's queue only
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('display_tab_groups')) {
            Schema::create('display_tab_groups', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // The key of the display's own sign-in key, or "own" for the person's own devices.
                $t->string('display_key', 64);
                $t->string('name', 60);
                $t->unsignedSmallInteger('position')->default(0);
                // A JSON list of tabs. Each tab is a label and a path on this node.
                $t->text('tabs');
                $t->timestampsTz();
                $t->index(['user_id', 'display_key', 'position']);
            });
        }
        if (! Schema::hasTable('display_alerts')) {
            Schema::create('display_alerts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // info, warning or urgent.
                $t->string('level', 16)->default('info');
                // banner or full (the whole screen).
                $t->string('presentation', 16)->default('banner');
                $t->string('title', 120);
                $t->text('body')->nullable();
                // person, household, guests (a household and the guests at its display) or node.
                $t->string('audience_kind', 16);
                // The person or the household. Null for the node.
                $t->uuid('audience_id')->nullable();
                // The part of the application that raised it, in one word.
                $t->string('source', 40)->default('system');
                $t->uuid('created_by')->nullable();
                $t->timestampTz('expires_at')->nullable();
                $t->timestampsTz();
                $t->index(['audience_kind', 'audience_id', 'created_at']);
            });
        }
        if (! Schema::hasTable('display_alert_dismissals')) {
            Schema::create('display_alert_dismissals', function (Blueprint $t) {
                $t->uuid('alert_id');
                $t->uuid('user_id');
                $t->timestampTz('dismissed_at');
                $t->primary(['alert_id', 'user_id']);
                $t->index('user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('display_alert_dismissals');
        Schema::dropIfExists('display_alerts');
        Schema::dropIfExists('display_tab_groups');
    }
};
