<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Devices\CarGlance;
use App\Services\Devices\DeviceDisplay;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Work row W-0926 - the glance cards of the car home: the next event with a navigation link that
 * opens its place, the count of unread messages, and the next civic deadline. Each person gets
 * only their own values. The words of the cards, and the voice path, are pinned in
 * tests/js/carGlance.test.mjs.
 * Runs on the sqlite fixture connection with a minimal users table and hand-made community tables.
 */
class CarGlanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['outside_messages', 'outside_threads', 'outside_channels', 'dm_messages', 'dm_members', 'dm_conversations', 'elections', 'residency_confirmations', 'jurisdictions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_19_100000_create_direct_messages', '2026_12_19_110000_create_outside_channels_and_threads'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The community tables, with the columns the cards read.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestamp('confirmed_at')->nullable();
        });
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('status')->default('scheduled');
            $t->timestampTz('finalist_cutoff_at')->nullable();
            $t->timestampTz('ranked_closes_at')->nullable();
            $t->softDeletesTz();
        });
        config(['devices.car_navigation_url' => 'https://www.openstreetmap.org/']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function event(User $u, string $title, $from, ?string $place = null, string $status = 'confirmed'): void
    {
        $cal = DB::table('personal_calendars')->where('user_id', $u->id)->value('id');
        if ($cal === null) {
            $cal = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $u->id, 'name' => 'Own', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'calendar_id' => $cal, 'title' => $title,
            'starts_at' => $from, 'ends_at' => (clone $from)->addHour(), 'location' => $place, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** One place with the person confirmed in it. Returns the id of the place. */
    private function livesIn(User $u, string $name, int $level): string
    {
        $jid = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $jid, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => $level]);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $jid, 'is_active' => true, 'depth' => $level, 'confirmed_at' => now()]);

        return $jid;
    }

    /** A conversation on this node in which $u has $unread messages not read. */
    private function conversation(User $u, int $unread, array $member = [], string $mode = 'sealed'): void
    {
        $cid = (string) Str::uuid();
        DB::table('dm_conversations')->insert(['id' => $cid, 'kind' => 'group', 'title' => 'Group', 'created_by' => $u->id, 'mode' => $mode,
            'last_seq' => 10, 'last_activity_ms' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('dm_members')->insert($member + ['id' => (string) Str::uuid(), 'conversation_id' => $cid, 'user_id' => $u->id, 'label' => 'Me',
            'last_read_seq' => 10 - $unread, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_cards_hold_the_next_event_the_unread_count_and_the_next_civic_deadline(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');

        // Events: one that ended, one cancelled, the next one with a place, and a later one. Bo has one sooner.
        $this->event($ann, 'Ended', now()->subHours(3));
        $this->event($ann, 'Cancelled', now()->addMinutes(30), 'Nowhere', 'cancelled');
        $this->event($ann, 'Dentist', now()->addHours(2), '12 Example Street, Springfield');
        $this->event($ann, 'Later', now()->addDays(2), 'Far');
        $this->event($bo, 'Bo only', now()->addMinutes(10), 'Bo place');

        // Unread: 3 in a conversation, a muted one, one that Ann left, one in the other message mode, 2 texts, 1 mail of 2.
        $this->conversation($ann, 3);
        $this->conversation($ann, 5, ['muted_at' => now()]);
        $this->conversation($ann, 4, ['left_at' => now()]);
        $this->conversation($ann, 6, [], 'matrix');
        $this->conversation($bo, 9);
        DB::table('outside_threads')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'channel_kind' => 'sms', 'address' => '+15550100', 'unread' => 2, 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('outside_threads')->insert(['id' => (string) Str::uuid(), 'user_id' => $bo->id, 'channel_kind' => 'sms', 'address' => '+15550101', 'unread' => 7, 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ann, false], [$ann, true], [$bo, false]] as [$who, $isRead]) {
            DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $who->id, 'account' => 'own', 'external_id' => (string) Str::uuid(),
                'subject' => 'Hello', 'received_at' => now(), 'is_read' => $isRead, 'created_at' => now(), 'updated_at' => now()]);
        }

        // Deadlines: Ann lives in Springfield. Voting closes in 3 days there; an approval round closes in 1 day; one closed; one is in another place.
        $town = $this->livesIn($ann, 'Springfield', 3);
        $other = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $other, 'name' => 'Shelbyville', 'slug' => 'shelbyville', 'adm_level' => 3]);
        $soon = (string) Str::uuid();
        DB::table('elections')->insert([
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'status' => 'ranked_open', 'finalist_cutoff_at' => null, 'ranked_closes_at' => now()->addDays(3)],
            ['id' => $soon, 'jurisdiction_id' => $town, 'status' => 'approval_open', 'finalist_cutoff_at' => now()->addDay(), 'ranked_closes_at' => now()->addDays(9)],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'status' => 'certified', 'finalist_cutoff_at' => null, 'ranked_closes_at' => now()->addHour()],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $other, 'status' => 'ranked_open', 'finalist_cutoff_at' => null, 'ranked_closes_at' => now()->addMinutes(5)],
        ]);

        $g = app(CarGlance::class)->for($ann);
        $this->assertSame(['event', 'unread', 'deadline'], array_keys($g));
        $this->assertSame('Dentist', $g['event']['title']);
        $this->assertSame('12 Example Street, Springfield', $g['event']['place']);
        // The navigation link opens the place of the event.
        $this->assertSame('https://www.openstreetmap.org/search?query=12%20Example%20Street%2C%20Springfield', $g['event']['navigation_url']);
        $this->assertSame(['total' => 6, 'messages' => 3, 'texts' => 2, 'mail' => 1], $g['unread']);
        $this->assertSame(['approval', 'Springfield', '/elections/'.$soon], [$g['deadline']['kind'], $g['deadline']['place'], $g['deadline']['href']], 'The deadline that closes first, in a place the person lives in.');
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), strtotime($g['deadline']['at']), 5);

        // Bo gets Bo's own values, and no deadline: Bo lives nowhere on this node.
        $b = app(CarGlance::class)->for($bo);
        $this->assertSame('Bo only', $b['event']['title']);
        $this->assertSame(17, $b['unread']['total'], '9 messages, 7 texts and 1 mail.');
        $this->assertNull($b['deadline']);
    }

    public function test_a_person_with_nothing_gets_empty_cards_and_a_missing_table_does_not_stop_the_page(): void
    {
        $cy = $this->person('cy@example.test');
        $this->assertSame(['event' => null, 'unread' => ['total' => 0, 'messages' => 0, 'texts' => 0, 'mail' => 0], 'deadline' => null], app(CarGlance::class)->for($cy));

        // A node before a database update has no message tables. The other cards still hold their values.
        $this->event($cy, 'Walk', now()->addHour());
        Schema::dropIfExists('dm_members');
        Schema::dropIfExists('outside_threads');
        Schema::dropIfExists('elections');
        $g = app(CarGlance::class)->for($cy);
        $this->assertSame('Walk', $g['event']['title']);
        $this->assertNull($g['event']['place']);
        $this->assertNull($g['event']['navigation_url'], 'An event with no place has no navigation link.');
        $this->assertSame(0, $g['unread']['total']);
        $this->assertNull($g['deadline']);
    }

    public function test_the_navigation_link_of_a_place_follows_the_navigation_setting(): void
    {
        config(['devices.car_navigation_url' => 'geo:0,0']);
        $this->assertSame('geo:0,0?q=Town%20Hall', DeviceDisplay::carPlaceUrl('Town Hall'));
        config(['devices.car_navigation_url' => 'https://maps.example.org/find?to={place}']);
        $this->assertSame('https://maps.example.org/find?to=Town%20Hall', DeviceDisplay::carPlaceUrl('Town Hall'));
        $this->assertSame('https://maps.example.org/find?to=', DeviceDisplay::carProps()['navigation_url'], 'The mark is not part of the address of the Navigation button.');
        config(['devices.car_navigation_url' => 'https://maps.example.org/']);
        $this->assertSame('https://maps.example.org/?q=Town%20Hall', DeviceDisplay::carPlaceUrl('Town Hall'));
        // A setting that is not a web or map address falls back to the default map site. The place is always encoded.
        config(['devices.car_navigation_url' => 'javascript:alert(1)']);
        $this->assertSame('https://www.openstreetmap.org/search?query=%22%3E%3Cscript%3E', DeviceDisplay::carPlaceUrl('"><script>'));
    }

    public function test_the_car_home_and_its_data_read_carry_the_cards_of_the_signed_in_person(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->event($ann, 'Dentist', now()->addHours(2), 'Clinic');
        $this->event($bo, 'Bo only', now()->addHour(), 'Bo place');

        $this->actingAs($ann)->get('/car')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Car')
            ->where('glance.event.title', 'Dentist')->where('glance.event.navigation_url', 'https://www.openstreetmap.org/search?query=Clinic')
            ->where('glance.unread.total', 0)->where('glance.deadline', null));
        $this->getJson('/car/data')->assertOk()->assertJsonPath('glance.event.title', 'Dentist')->assertJsonPath('glance.unread.total', 0);
        $this->actingAs($bo)->getJson('/car/data')->assertOk()->assertJsonPath('glance.event.title', 'Bo only');

        $this->app['auth']->forgetGuards();
        $this->getJson('/car/data')->assertStatus(401);
    }
}
