<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0682: a household and an organization keep a contact list.
 *
 * A contact of a group list is a row of crm_contacts, the table a person's own contacts live in.
 * Its household_id or organization_id names the owner and its user_id is empty, the same as a
 * calendar of a household or an organization. No read of "my contacts" by user_id returns it.
 *
 *   - crm_contacts.user_id becomes optional.
 *   - crm_contacts.household_id and crm_contacts.organization_id name the group that owns a row.
 *   - crm_contacts.copied_from_id and crm_contacts.copied_from_label note where a copy came from.
 *     A copy is a row of its own. It never follows the row it was copied from.
 *
 * Every step is guarded, so a second run does nothing and a fixture that lacks the table still works.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_contacts')) {
            return;
        }
        if (Schema::hasColumn('crm_contacts', 'user_id')) {
            if (DB::getDriverName() === 'pgsql') {
                // One catalog change. No row is rewritten.
                DB::statement('alter table "crm_contacts" alter column "user_id" drop not null');
            } else {
                Schema::table('crm_contacts', function (Blueprint $t) {
                    $t->uuid('user_id')->nullable()->change();
                });
            }
        }
        foreach (['household_id', 'organization_id'] as $column) {
            if (! Schema::hasColumn('crm_contacts', $column)) {
                Schema::table('crm_contacts', function (Blueprint $t) use ($column) {
                    $t->uuid($column)->nullable()->index();
                });
            }
        }
        if (! Schema::hasColumn('crm_contacts', 'copied_from_id')) {
            Schema::table('crm_contacts', function (Blueprint $t) {
                $t->uuid('copied_from_id')->nullable();
            });
        }
        if (! Schema::hasColumn('crm_contacts', 'copied_from_label')) {
            Schema::table('crm_contacts', function (Blueprint $t) {
                $t->string('copied_from_label', 200)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('crm_contacts')) {
            return;
        }
        // The rows a group owns have no person as owner. They leave with the columns.
        foreach (['household_id', 'organization_id'] as $column) {
            if (Schema::hasColumn('crm_contacts', $column)) {
                DB::table('crm_contacts')->whereNotNull($column)->delete();
                Schema::table('crm_contacts', function (Blueprint $t) use ($column) {
                    $t->dropIndex('crm_contacts_'.$column.'_index');
                });
                Schema::table('crm_contacts', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
        foreach (['copied_from_id', 'copied_from_label'] as $column) {
            if (Schema::hasColumn('crm_contacts', $column)) {
                Schema::table('crm_contacts', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
        // user_id stays optional. Putting the rule back would fail on any row that has no person.
    }
};
