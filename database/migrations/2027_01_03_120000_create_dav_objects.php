<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane dav-sync (W-0680): calendar and contact sync with phone and desktop apps.
 *
 *   - dav_objects keeps the last text a phone app sent for one event or one contact card. The
 *     event or the card itself stays in personal_events or crm_contacts, as the app writes it.
 *     The kept text holds the fields the node has no column for (a repeat rule, a reminder, a
 *     second phone number, a birthday), so a phone gets them back unchanged. item_stamp is a hash
 *     of the item's columns at the moment the text was kept. When the app changes the item later,
 *     the hash differs and the node writes its own values over the kept text.
 *   - Two indexes let a sync read the changes of one calendar or of one person's contacts by
 *     time, without reading the whole table.
 *
 * Every step is guarded, so a second run does nothing and a fixture that lacks a table still works.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dav_objects')) {
            Schema::create('dav_objects', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 12); // event | contact
                $t->uuid('item_id');
                $t->uuid('user_id')->nullable(); // the person whose app sent the text
                $t->string('collection_id', 80); // a calendar id, or "book:<person id>" for a person's contacts
                $t->string('name', 200); // the file name the app chose, for example "ABC-123.ics"
                $t->string('uid', 255)->nullable(); // the UID inside the text
                $t->boolean('repeats')->default(false); // the event has a repeat rule
                $t->text('raw');
                $t->char('item_stamp', 40);
                $t->timestampsTz();
                $t->unique(['collection_id', 'name']);
                $t->index(['kind', 'item_id']);
                $t->index(['collection_id', 'repeats']);
            });
        }
        if (Schema::hasTable('personal_events') && Schema::hasColumn('personal_events', 'calendar_id') && ! Schema::hasIndex('personal_events', 'personal_events_dav_sync_idx')) {
            Schema::table('personal_events', function (Blueprint $t) {
                $t->index(['calendar_id', 'updated_at'], 'personal_events_dav_sync_idx');
            });
        }
        if (Schema::hasTable('crm_contacts') && Schema::hasColumn('crm_contacts', 'user_id') && ! Schema::hasIndex('crm_contacts', 'crm_contacts_dav_sync_idx')) {
            Schema::table('crm_contacts', function (Blueprint $t) {
                $t->index(['user_id', 'updated_at'], 'crm_contacts_dav_sync_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_contacts') && Schema::hasIndex('crm_contacts', 'crm_contacts_dav_sync_idx')) {
            Schema::table('crm_contacts', function (Blueprint $t) {
                $t->dropIndex('crm_contacts_dav_sync_idx');
            });
        }
        if (Schema::hasTable('personal_events') && Schema::hasIndex('personal_events', 'personal_events_dav_sync_idx')) {
            Schema::table('personal_events', function (Blueprint $t) {
                $t->dropIndex('personal_events_dav_sync_idx');
            });
        }
        Schema::dropIfExists('dav_objects');
    }
};
