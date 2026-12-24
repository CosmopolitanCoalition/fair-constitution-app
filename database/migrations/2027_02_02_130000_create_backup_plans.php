<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0511, W-0513: the backup plan the owner sets on the Backups page. One row for each kind of
 * backup the owner changed: how often it runs, at which hour, and how many copies stay. A kind with
 * no row follows config/backup.php.
 *
 * asked_at and test_asked_at hold a wish of the owner ("now"). The scheduler reads them each minute.
 * backup_events gets the time a copy was removed from the second place. The column is empty on every
 * row that exists, so no row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('backup_plans')) {
            Schema::create('backup_plans', function (Blueprint $t) {
                $t->string('kind', 16)->primary(); // people|matrix|files|database
                $t->boolean('enabled')->default(true);
                $t->string('every', 16); // hourly|six_hours|daily|weekly|monthly
                $t->unsignedSmallInteger('hour')->default(3);
                $t->unsignedSmallInteger('weekday')->default(0); // 0 is Sunday
                $t->unsignedSmallInteger('keep')->nullable(); // copies on this box
                $t->unsignedSmallInteger('keep_days')->nullable(); // days on the second place; 0 keeps all
                $t->string('timezone', 64)->default('UTC');
                $t->timestampTz('asked_at')->nullable();
                $t->timestampTz('test_asked_at')->nullable();
                $t->uuid('set_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (Schema::hasTable('backup_events') && ! Schema::hasColumn('backup_events', 'removed_at')) {
            Schema::table('backup_events', fn (Blueprint $t) => $t->timestampTz('removed_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('backup_events', 'removed_at')) {
            Schema::table('backup_events', fn (Blueprint $t) => $t->dropColumn('removed_at'));
        }
        Schema::dropIfExists('backup_plans');
    }
};
