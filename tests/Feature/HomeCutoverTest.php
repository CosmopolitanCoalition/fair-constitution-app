<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\HomeCutover\HomeCutover;
use App\Services\Household\Households;
use App\Services\Integrations\DeviceActions;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0667: the home cut-over list. A list shows each device of the home, the day it was seen
 * working on this box and the day it was moved. No device has a move day before its seen day.
 *
 * The devices are made up: a made-up light controller answers through Http::fake. No real device
 * of a person is entered. Runs on the sqlite fixture connection with a minimal users table.
 */
class HomeCutoverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['home_cutover_devices', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_13_120000_create_households', '2027_01_29_120200_create_home_cutover_devices'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Carbon::setTestNow(Carbon::parse('2027-02-10 12:00:00', 'UTC'));
        Http::preventStrayRequests();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst((string) strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function home(User $u): string
    {
        return (string) app(Households::class)->home((string) $u->id)->id;
    }

    private function joins(string $household, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $u->id, 'role' => $role, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** A made-up light controller, connected by this person. */
    private function light(User $u): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'wled', 'config' => json_encode(['host' => '192.0.2.10', '_label' => 'Porch light']),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function device(string $household, string $name): object
    {
        return DB::table('home_cutover_devices')->where('household_id', $household)->where('name', $name)->first();
    }

    public function test_the_list_shows_each_device_with_its_seen_day_and_its_move_day(): void
    {
        $sam = $this->person('sam@example.org');
        $home = $this->home($sam);
        $this->actingAs($sam)->get('/household/cutover')->assertOk();
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Hall thermostat', 'old_system' => 'Old home server'])->assertOk();
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Garage door', 'old_system' => 'Old home server'])->assertOk()
            ->assertJsonPath('households.0.counts', ['all' => 2, 'seen' => 0, 'moved' => 0])->assertJsonPath('households.0.complete', false);
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'hall thermostat'])->assertStatus(422);

        $door = $this->device($home, 'Garage door')->id;
        $thermostat = $this->device($home, 'Hall thermostat')->id;
        // Sam saw the garage door work two days ago, and moves it today.
        $this->actingAs($sam)->putJson("/household/cutover/$door/seen", ['day' => '2027-02-08'])->assertOk()->assertJsonPath('households.0.devices.0.state', 'seen');
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", [])->assertOk();
        $view = $this->actingAs($sam)->getJson('/household/cutover/data')->assertOk()->json();
        $this->assertSame(['all' => 2, 'seen' => 1, 'moved' => 1], $view['households'][0]['counts']);
        $rows = collect($view['households'][0]['devices'])->keyBy('name');
        $this->assertSame(['2027-02-08', 'owner', '2027-02-10', 'moved', true], [$rows['Garage door']['seen_on'], $rows['Garage door']['seen_how'], $rows['Garage door']['moved_on'], $rows['Garage door']['state'], $rows['Garage door']['order_ok']]);
        $this->assertSame([null, null, 'waiting', 'Old home server'], [$rows['Hall thermostat']['seen_on'], $rows['Hall thermostat']['moved_on'], $rows['Hall thermostat']['state'], $rows['Hall thermostat']['old_system']]);
        $this->assertFalse($view['households'][0]['complete'], 'The old system stays until every device is moved.');

        // The last device is seen and moved: the list is complete.
        $this->actingAs($sam)->putJson("/household/cutover/$thermostat/seen", [])->assertOk();
        $this->actingAs($sam)->putJson("/household/cutover/$thermostat/moved", ['day' => '2027-02-10'])->assertOk()->assertJsonPath('households.0.complete', true);
    }

    public function test_no_device_gets_a_move_day_before_its_seen_day(): void
    {
        $sam = $this->person('sam@example.org');
        $home = $this->home($sam);
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Garage door'])->assertOk();
        $door = $this->device($home, 'Garage door')->id;

        // With no seen day the move is refused, with any day.
        foreach ([[], ['day' => '2027-02-10'], ['day' => '2027-01-01']] as $body) {
            $this->actingAs($sam)->putJson("/household/cutover/$door/moved", $body)->assertStatus(422)
                ->assertJsonPath('message', 'This device was not seen working on this box yet. A device is moved only after it was seen working.');
        }
        $this->assertNull($this->device($home, 'Garage door')->moved_on);

        $this->actingAs($sam)->putJson("/household/cutover/$door/seen", ['day' => '2027-02-08'])->assertOk();
        // A move day before the seen day is refused. The same day and a later day are taken. A day in the future is refused.
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['day' => '2027-02-07'])->assertStatus(422)
            ->assertJsonPath('message', 'The device was seen working on 2027-02-08. The move day cannot be before that day.');
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['day' => '2027-02-11'])->assertStatus(422);
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['day' => '2027-02-30'])->assertStatus(422);
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['day' => 'yesterday'])->assertStatus(422);
        $this->assertNull($this->device($home, 'Garage door')->moved_on);
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['day' => '2027-02-08'])->assertOk();
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['day' => '2027-02-09'])->assertOk();

        // Once moved, the seen day cannot go after the move day, and cannot be taken away.
        $this->actingAs($sam)->putJson("/household/cutover/$door/seen", ['day' => '2027-02-10'])->assertStatus(422);
        $this->actingAs($sam)->putJson("/household/cutover/$door/seen", ['clear' => true])->assertStatus(422);
        $this->actingAs($sam)->putJson("/household/cutover/$door/seen", ['day' => '2027-02-11'])->assertStatus(422); // the future
        $row = $this->device($home, 'Garage door');
        $this->assertSame(['2027-02-08', '2027-02-09'], [substr((string) $row->seen_on, 0, 10), substr((string) $row->moved_on, 0, 10)]);

        // Every row of the table holds the rule.
        foreach (DB::table('home_cutover_devices')->whereNotNull('moved_on')->get() as $d) {
            $this->assertNotNull($d->seen_on);
            $this->assertGreaterThanOrEqual(substr((string) $d->seen_on, 0, 10), substr((string) $d->moved_on, 0, 10));
        }
        // The move day is taken away first, then the seen day.
        $this->actingAs($sam)->putJson("/household/cutover/$door/moved", ['clear' => true])->assertOk();
        $this->actingAs($sam)->putJson("/household/cutover/$door/seen", ['clear' => true])->assertOk()->assertJsonPath('households.0.devices.0.state', 'waiting');
    }

    public function test_the_seen_day_comes_from_a_real_answer_of_the_device_or_a_command_that_worked(): void
    {
        $sam = $this->person('sam@example.org');
        $home = $this->home($sam);
        $this->light($sam);
        $this->actingAs($sam)->getJson('/household/cutover/data')->assertOk()->assertJsonPath('connections', [['key' => 'wled', 'name' => 'Porch light']]);
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Porch light', 'connection' => 'wled'])->assertOk()->assertJsonPath('households.0.devices.0.can_check', true);
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Lamp', 'connection' => 'hue'])->assertStatus(422); // not a connection of the person
        $light = $this->device($home, 'Porch light')->id;

        // The device does not answer: no seen day.
        Http::fake(['192.0.2.10/*' => Http::response('', 500)]);
        $this->actingAs($sam)->postJson("/household/cutover/$light/check")->assertStatus(422);
        $this->assertNull($this->device($home, 'Porch light')->seen_on);
        // A command that fails sets nothing either.
        $this->assertNotSame('', app(DeviceActions::class)->control((string) $sam->id, 'wled', 'on'));
        $this->assertNull($this->device($home, 'Porch light')->seen_on);

        // The device answers the check: seen today, from the answer.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['192.0.2.10/json/info' => Http::response(['ver' => '0.14.0']), '192.0.2.10/json/state' => Http::response(['on' => true])]);
        $this->actingAs($sam)->postJson("/household/cutover/$light/check")->assertOk()->assertJsonPath('checked', 'Connected.')
            ->assertJsonPath('households.0.devices.0.seen_on', '2027-02-10')->assertJsonPath('households.0.devices.0.seen_how', 'answer');

        // A command that works marks a device that has no seen day yet.
        $this->actingAs($sam)->putJson("/household/cutover/$light/seen", ['clear' => true])->assertOk();
        $this->assertSame('', app(DeviceActions::class)->control((string) $sam->id, 'wled', 'on'));
        $row = $this->device($home, 'Porch light');
        $this->assertSame(['2027-02-10', 'command'], [substr((string) $row->seen_on, 0, 10), $row->seen_how]);

        // A device with no connection has no check: a person marks it.
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Old radio'])->assertOk();
        $this->actingAs($sam)->postJson('/household/cutover/'.$this->device($home, 'Old radio')->id.'/check')->assertStatus(422);
        $this->assertNull($this->device($home, 'Old radio')->seen_on);
    }

    public function test_one_household_cannot_read_or_change_the_list_of_another_and_a_child_only_reads(): void
    {
        $sam = $this->person('sam@example.org');
        $kim = $this->person('kim@example.org');
        $child = $this->person('lee@example.org');
        $home = $this->home($sam);
        $other = $this->home($kim);
        $this->joins($home, $child, 'child');
        $this->actingAs($sam)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Garage door'])->assertOk();
        $door = $this->device($home, 'Garage door')->id;

        // Kim reads her own list only, and changes nothing of Sam's.
        $mine = $this->actingAs($kim)->getJson('/household/cutover/data')->assertOk();
        $this->assertStringNotContainsString('Garage door', $mine->getContent());
        $this->assertStringNotContainsString($home, $mine->getContent());
        $this->actingAs($kim)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Spy camera'])->assertStatus(422);
        foreach ([['put', "/household/cutover/$door/seen"], ['put', "/household/cutover/$door/moved"], ['post', "/household/cutover/$door/check"], ['delete', "/household/cutover/$door"]] as [$method, $path]) {
            $this->actingAs($kim)->json($method, $path, [])->assertStatus(422)->assertJsonPath('message', 'That device is not on a list of your household.');
        }
        $this->assertSame(1, DB::table('home_cutover_devices')->count());
        $this->assertNull($this->device($home, 'Garage door')->seen_on);

        // A child of the household reads the list and changes nothing.
        $this->actingAs($child)->getJson('/household/cutover/data')->assertOk()->assertJsonFragment(['name' => 'Garage door'])->assertJsonFragment(['may_edit' => false]);
        $this->actingAs($child)->putJson("/household/cutover/$door/seen", [])->assertStatus(422)->assertJsonPath('message', 'Only the head or an adult of the household changes the cut-over list.');
        $this->actingAs($child)->postJson('/household/cutover', ['household_id' => $home, 'name' => 'Toy'])->assertStatus(422);

        // A command of Kim's own light never marks a row of Sam's household.
        $this->light($kim);
        HomeCutover::commandWorked((string) $kim->id, 'wled');
        $this->assertNull($this->device($home, 'Garage door')->seen_on);
        $this->signedOut();
    }

    private function signedOut(): void
    {
        app('auth')->forgetGuards();
        $this->get('/household/cutover')->assertRedirect();
    }
}
