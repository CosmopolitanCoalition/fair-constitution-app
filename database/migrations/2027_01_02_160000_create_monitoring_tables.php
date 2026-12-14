<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane monitoring (W-0724, W-0739): machine and network monitoring from the owner's own outside services.
 *
 *   monitor_sources   one row for each Zabbix or UniFi connection a person made. It names who gets the
 *                     tasks (a person, a household or an organization), the priority table the owner
 *                     can edit, the hash of the secret for the inbound push address, and the protected
 *                     networks of a UniFi controller.
 *   monitor_problems  one row for each Zabbix problem seen, open or resolved, with the one task it opened.
 *   monitor_devices   the small table of UniFi devices: name, kind, online or offline, and uplink.
 *   monitor_clients   the clients seen on a protected network, and whether the owner knows them.
 *
 * The Zabbix and UniFi servers stay outside the node. Nothing here installs or manages them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monitor_sources')) {
            Schema::create('monitor_sources', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The person who made the connection, and its key in user_integrations ("zabbix" or "zabbix.office").
                $t->uuid('user_id');
                $t->string('provider', 24);
                // zabbix or unifi.
                $t->string('kind', 12);
                // Who gets the tasks and the signals: person, household or organization.
                $t->string('owner_type', 16)->default('person');
                $t->uuid('owner_id');
                // The priority table, as JSON. Empty means the defaults in config/monitoring.php.
                $t->text('priorities')->nullable();
                // UniFi: the network names where an unknown client raises a signal, as a JSON list.
                $t->text('protected_networks')->nullable();
                // UniFi: up, down or unknown for the internet line of the gateway.
                $t->string('wan_state', 8)->default('unknown');
                // Zabbix: the SHA-256 of the secret of the inbound push address. The secret itself is never kept.
                $t->string('push_hash', 64)->nullable();
                $t->string('push_hint', 8)->nullable();
                $t->timestampTz('polled_at')->nullable();
                // ok or failed, and a plain sentence. Never the key.
                $t->string('last_status', 12)->nullable();
                $t->string('last_message', 200)->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'provider']);
                $t->index(['owner_type', 'owner_id']);
                $t->index('polled_at');
            });
        }
        if (! Schema::hasTable('monitor_problems')) {
            Schema::create('monitor_problems', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('source_id');
                // The problem's own id in the outside service (the Zabbix event id).
                $t->string('external_id', 64);
                $t->string('host', 160);
                $t->string('name', 240);
                $t->unsignedSmallInteger('severity')->default(0);
                // 1, 2 or 3 as the notifier reads it. 0 means the owner ignores this level.
                $t->unsignedSmallInteger('priority')->default(2);
                // open or resolved.
                $t->string('status', 12)->default('open');
                $t->uuid('task_id')->nullable();
                $t->uuid('signal_id')->nullable();
                // poll or push: how the node first heard of it.
                $t->string('heard_by', 8)->default('poll');
                $t->timestampTz('opened_at')->nullable();
                $t->timestampTz('resolved_at')->nullable();
                $t->timestampsTz();
                $t->unique(['source_id', 'external_id']);
                $t->index(['source_id', 'status']);
            });
        }
        if (! Schema::hasTable('monitor_devices')) {
            Schema::create('monitor_devices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('source_id');
                $t->string('external_id', 64);
                $t->string('name', 120);
                // gateway, switch, access_point or other.
                $t->string('kind', 16)->default('other');
                $t->string('model', 60)->nullable();
                $t->string('mac', 32)->nullable();
                // online, offline or unknown.
                $t->string('state', 12)->default('unknown');
                // The external id of the device this one is connected to. Empty for the top of the tree.
                $t->string('uplink_id', 64)->nullable();
                $t->timestampTz('seen_at')->nullable();
                $t->timestampTz('changed_at')->nullable();
                $t->timestampsTz();
                $t->unique(['source_id', 'external_id']);
            });
        }
        if (! Schema::hasTable('monitor_clients')) {
            Schema::create('monitor_clients', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('source_id');
                $t->string('mac', 32);
                $t->string('name', 120)->nullable();
                $t->string('network', 80)->nullable();
                // The owner marked this client as one they know. A known client raises no signal.
                $t->boolean('known')->default(false);
                $t->timestampTz('first_seen_at')->nullable();
                $t->timestampTz('last_seen_at')->nullable();
                $t->timestampTz('alerted_at')->nullable();
                $t->timestampsTz();
                $t->unique(['source_id', 'mac']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_clients');
        Schema::dropIfExists('monitor_devices');
        Schema::dropIfExists('monitor_problems');
        Schema::dropIfExists('monitor_sources');
    }
};
