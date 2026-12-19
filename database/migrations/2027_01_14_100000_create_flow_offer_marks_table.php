<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF8: what a person did with the guides the box offered (App\Services\Flows\Offers\FlowOffers).
 * One row per person and flow. One more row per person, flow_id "_roles", keeps the roles the box saw
 * at the last check, so a role gained later gives one notice.
 *
 * seen_at        the offer was shown on the Today page (it shows as new once)
 * snoozed_until  "Not now": hidden until this time
 * never          "Do not show again"
 * notified_at    the notice of a role gain went out for this flow
 * roles          the "_roles" row only: the role ids seen at the last check
 *
 * It keeps no answer and no score. It is the person's own: no other person reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_offer_marks')) {
            return;
        }
        Schema::create('flow_offer_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('flow_id', 40);
            $t->timestampTz('seen_at')->nullable();
            $t->timestampTz('snoozed_until')->nullable();
            $t->boolean('never')->default(false);
            $t->timestampTz('notified_at')->nullable();
            $t->text('roles')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'flow_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_offer_marks');
    }
};
