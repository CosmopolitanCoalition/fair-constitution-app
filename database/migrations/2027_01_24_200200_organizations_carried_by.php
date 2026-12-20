<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1043: an organization a box template carries.
 *
 * organizations.carried_by  "template" for the Cosmopolitan Party Foundation and the Cosmopolitan
 *                           Coalition of United Earth when a box made them from its template
 *                           (App\Services\Node\TemplateOrganizations). Null for every organization
 *                           a person registered.
 *
 * One nullable column: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organizations') && ! Schema::hasColumn('organizations', 'carried_by')) {
            Schema::table('organizations', function (Blueprint $t) {
                $t->string('carried_by', 12)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('organizations') && Schema::hasColumn('organizations', 'carried_by')) {
            Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn('carried_by'));
        }
    }
};
