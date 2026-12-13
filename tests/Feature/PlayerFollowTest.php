<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Display\DisplayAlerts;
use App\Services\Media\PlayPositions;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0594 - the player position and the alert state follow the person: a position saved in one
 * session is offered in another session of the same person and to nobody else, a finished item is
 * not offered, the save rate is limited, a record holds only the named fields, and an alert
 * dismissed in one session is gone for the person in a second session.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class PlayerFollowTest extends TestCase
{
    private const FILM = ['path' => 'Films/One.mp4', 'kind' => 'video', 'name' => 'One.mp4'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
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
        // The one settings row of the node, with only the columns the node profile reads and writes.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('play_positions');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_22_160000_create_play_positions'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The person on their own device: no kiosk flag and no display state. */
    private function own(User $u): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => false, 'display' => []]);
    }

    /** A TV kiosk named by its device key, signed in as the person. */
    private function onDisplay(User $u, string $device, array $more = []): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $device] + $more]);
    }

    private function savePos(User $u, array $more): \Illuminate\Testing\TestResponse
    {
        return $this->own($u)->putJson('/workspace/media/position', self::FILM + $more);
    }

    public function test_a_position_saved_in_one_session_is_offered_in_another_session_of_the_same_person_only(): void
    {
        // A browser with nobody signed in reaches none of these addresses.
        $this->getJson('/workspace/media/continue')->assertStatus(401);
        $this->putJson('/workspace/media/position', self::FILM + ['position' => 50, 'length' => 7200, 'event' => 'pause'])->assertStatus(401);
        $this->assertSame(0, DB::table('play_positions')->count());

        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');

        // Ann stops the film in the middle on her own device.
        $this->savePos($a, ['position' => 3725.6, 'length' => 7200, 'event' => 'pause'])->assertOk()->assertJson(['kept' => true, 'finished' => false]);

        // Her TV is another session of the same person. It gets the offer.
        $offer = $this->onDisplay($a, 'living-room')->getJson('/workspace/media/position?path='.urlencode('Films/One.mp4'))->assertOk()->json('offer');
        $this->assertSame(3725, $offer['position']);
        $this->assertSame(7200, $offer['length']);
        $list = $this->onDisplay($a, 'living-room')->getJson('/workspace/media/continue')->assertOk()->json('items');
        $this->assertSame([['Films/One.mp4', 'video', 'One.mp4', 3725, 7200]], array_map(fn ($i) => [$i['path'], $i['kind'], $i['name'], $i['position'], $i['length']], $list));

        // Bo gets no offer and an empty list. Bo cannot remove Ann's position.
        $this->assertNull($this->own($b)->getJson('/workspace/media/position?path='.urlencode('Films/One.mp4'))->assertOk()->json('offer'));
        $this->assertSame([], $this->own($b)->getJson('/workspace/media/continue')->assertOk()->json('items'));
        $this->own($b)->deleteJson('/workspace/media/position', ['path' => 'Films/One.mp4'])->assertOk()->assertJson(['removed' => false]);
        $this->assertSame(1, DB::table('play_positions')->where('user_id', $a->id)->count());
        $this->assertSame(0, DB::table('play_positions')->where('user_id', $b->id)->count());

        // The TV goes on and stops later. Her own device now gets the later position.
        $this->travel(5)->minutes();
        $this->onDisplay($a, 'living-room')->putJson('/workspace/media/position', self::FILM + ['position' => 4000, 'length' => 7200, 'event' => 'stop'])->assertOk();
        $this->assertSame(4000, $this->own($a)->getJson('/workspace/media/position?path='.urlencode('Films/One.mp4'))->json('offer.position'));
        $this->assertSame(1, DB::table('play_positions')->where('user_id', $a->id)->count());

        // "Start again" takes the position away for every session of Ann.
        $this->own($a)->deleteJson('/workspace/media/position', ['path' => 'Films/One.mp4'])->assertOk()->assertJson(['removed' => true]);
        $this->assertNull($this->onDisplay($a, 'living-room')->getJson('/workspace/media/position?path='.urlencode('Films/One.mp4'))->json('offer'));

    }

    public function test_a_finished_item_and_an_item_only_just_begun_are_not_offered(): void
    {
        $a = $this->person('ann@example.test');
        $path = '/workspace/media/position?path='.urlencode('Films/One.mp4');

        // The person only just began: nothing to resume.
        $this->savePos($a, ['position' => 4, 'length' => 7200, 'event' => 'stop'])->assertOk()->assertJson(['kept' => true]);
        $this->assertNull($this->own($a)->getJson($path)->json('offer'));
        $this->assertSame([], $this->own($a)->getJson('/workspace/media/continue')->json('items'));

        // The middle is offered.
        $this->savePos($a, ['position' => 3000, 'length' => 7200, 'event' => 'pause'])->assertOk();
        $this->assertSame(3000, $this->own($a)->getJson($path)->json('offer.position'));

        // The last part of the film counts as finished. A finished item is marked and not offered.
        $this->savePos($a, ['position' => 6900, 'length' => 7200, 'event' => 'pause'])->assertOk()->assertJson(['kept' => true, 'finished' => true]);
        $this->assertNull($this->own($a)->getJson($path)->json('offer'));
        $this->assertSame([], $this->own($a)->getJson('/workspace/media/continue')->json('items'));
        $row = DB::table('play_positions')->where('user_id', $a->id)->first();
        $this->assertTrue((bool) $row->finished);
        $this->assertSame(0, (int) $row->position_seconds);

        // The person plays it again: it is offered again, until the end event marks it finished.
        $this->savePos($a, ['position' => 1200, 'length' => 7200, 'event' => 'pause'])->assertOk()->assertJson(['finished' => false]);
        $this->assertSame(1200, $this->own($a)->getJson($path)->json('offer.position'));
        $this->savePos($a, ['position' => 1300, 'length' => null, 'event' => 'ended'])->assertOk()->assertJson(['finished' => true]);
        $this->assertNull($this->own($a)->getJson($path)->json('offer'));

        // A short song is not kept at all.
        $this->own($a)->putJson('/workspace/media/position', ['path' => 'Music/song.mp3', 'kind' => 'audio', 'name' => 'song.mp3', 'position' => 90, 'length' => 200, 'event' => 'pause'])
            ->assertOk()->assertJson(['kept' => false, 'reason' => 'short']);
        $this->assertSame(1, DB::table('play_positions')->count());
    }

    public function test_the_save_rate_is_limited_and_the_rows_of_one_person_are_bounded(): void
    {
        $a = $this->person('ann@example.test');

        // While the film plays, a second save inside 15 seconds is not written.
        $this->savePos($a, ['position' => 100, 'length' => 7200, 'event' => 'tick'])->assertOk()->assertJson(['kept' => true]);
        $this->savePos($a, ['position' => 105, 'length' => 7200, 'event' => 'tick'])->assertOk()->assertJson(['kept' => false, 'reason' => 'too_soon']);
        $this->travel(10)->seconds();
        $this->savePos($a, ['position' => 110, 'length' => 7200, 'event' => 'tick'])->assertOk()->assertJson(['kept' => false]);
        $this->assertSame(100, (int) DB::table('play_positions')->value('position_seconds'));
        // A pause is always written.
        $this->savePos($a, ['position' => 111, 'length' => 7200, 'event' => 'pause'])->assertOk()->assertJson(['kept' => true]);
        $this->assertSame(111, (int) DB::table('play_positions')->value('position_seconds'));
        // After 15 seconds the next save while playing is written.
        $this->travel(16)->seconds();
        $this->savePos($a, ['position' => 127, 'length' => 7200, 'event' => 'tick'])->assertOk()->assertJson(['kept' => true]);
        $this->assertSame(127, (int) DB::table('play_positions')->value('position_seconds'));

        // Every address of the lane has its own named limit, so it shares no count with another route.
        $routes = app('router')->getRoutes();
        foreach (['workspace.media.position' => 'throttle:60,1,jv-plf-offer', 'workspace.media.position.save' => 'throttle:30,1,jv-plf-save',
            'workspace.media.position.forget' => 'throttle:30,1,jv-plf-forget', 'workspace.media.continue' => 'throttle:30,1,jv-plf-continue'] as $name => $limit) {
            $route = $routes->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains($limit, $route->gatherMiddleware(), $name);
            $this->assertContains('auth', $route->gatherMiddleware(), $name);
        }

        // An unknown event, an unknown kind and a path that climbs out are refused.
        $this->savePos($a, ['position' => 1, 'event' => 'anything'])->assertStatus(422);
        $this->own($a)->putJson('/workspace/media/position', ['path' => 'a.jpg', 'kind' => 'image', 'position' => 1, 'event' => 'pause'])->assertStatus(422);
        $this->own($a)->putJson('/workspace/media/position', ['path' => '../secret.mp4', 'kind' => 'video', 'position' => 500, 'event' => 'pause'])->assertOk()->assertJson(['kept' => false]);

        // One person keeps a bounded number of rows. The oldest row leaves first.
        $svc = app(PlayPositions::class);
        $this->travel(1)->minutes();
        for ($i = 0; $i < PlayPositions::MAX_ROWS + 3; $i++) {
            $svc->save($a->id, ['path' => "Films/more-$i.mp4", 'kind' => 'video', 'name' => "more-$i.mp4"], 600, 7200, 'pause');
        }
        $this->assertSame(PlayPositions::MAX_ROWS, DB::table('play_positions')->where('user_id', $a->id)->count());
        $this->assertNull($svc->offer($a->id, 'Films/One.mp4'));
        $this->assertLessThanOrEqual(PlayPositions::MAX_LIST, count($svc->continueList($a->id, 500)));
    }

    public function test_a_position_record_is_the_persons_own_and_holds_only_the_named_fields(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');

        // The table has these columns and no other. Nothing in it can hold a secret, a ballot or a message.
        $columns = Schema::getColumnListing('play_positions');
        sort($columns);
        $this->assertSame(['created_at', 'finished', 'id', 'item_hash', 'kind', 'length_seconds', 'name', 'path', 'position_seconds', 'updated_at', 'user_id'], $columns);

        // Anything else the browser sends is dropped. The person in the request body is ignored: the row is the signed-in person's.
        $this->savePos($a, ['position' => 900, 'length' => 7200, 'event' => 'pause', 'user_id' => $b->id, 'password' => 'never-kept-1', 'token' => 'never-kept-2', 'pin' => 'never-kept-4', 'ranking' => ['x', 'y'], 'note' => 'never-kept-3'])->assertOk();
        $rows = DB::table('play_positions')->get();
        $this->assertCount(1, $rows);
        $this->assertSame((string) $a->id, (string) $rows[0]->user_id);
        $stored = json_encode($rows->all());
        foreach (['never-kept-1', 'never-kept-2', 'never-kept-3', 'never-kept-4', 'ranking', (string) $b->id] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        // A shared display with a guest, or locked, saves nothing on the node and reads no position.
        $guest = ['household' => (string) Str::uuid(), 'mode' => 'guest'];
        $this->onDisplay($a, 'living-room', $guest)->putJson('/workspace/media/position', self::FILM + ['position' => 2000, 'length' => 7200, 'event' => 'pause'])->assertStatus(403);
        $this->onDisplay($a, 'living-room', $guest)->getJson('/workspace/media/position?path='.urlencode('Films/One.mp4'))->assertStatus(403);
        $this->onDisplay($a, 'living-room', $guest)->getJson('/workspace/media/continue')->assertStatus(403);
        $this->onDisplay($a, 'living-room', ['mode' => 'locked'])->deleteJson('/workspace/media/position', ['path' => 'Films/One.mp4'])->assertStatus(403);
        $this->assertSame(900, (int) DB::table('play_positions')->value('position_seconds'));

        // The positions of a person leave with the person, and only theirs.
        $svc = app(PlayPositions::class);
        $svc->save($b->id, self::FILM, 500, 7200, 'pause');
        $this->assertSame(1, $svc->forgetPerson($a->id));
        $this->assertSame(0, DB::table('play_positions')->where('user_id', $a->id)->count());
        $this->assertSame(500, $svc->offer($b->id, 'Films/One.mp4')['position']);
    }

    public function test_an_alert_dismissed_in_one_session_is_gone_for_the_person_in_a_second_session(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $alerts = app(DisplayAlerts::class);
        $mine = $alerts->toPerson($a->id, 'The backup finished');
        $all = $alerts->toNode('The node restarts soon', level: 'warning');
        $titles = fn ($response) => array_column($response->assertOk()->json('alerts'), 'title');

        // Both of Ann's sessions show both alerts.
        $this->assertEqualsCanonicalizing(['The backup finished', 'The node restarts soon'], $titles($this->own($a)->getJson('/display/shell/alerts')));
        $this->assertEqualsCanonicalizing(['The backup finished', 'The node restarts soon'], $titles($this->onDisplay($a, 'living-room')->getJson('/display/shell/alerts')));

        // Ann dismisses both on her own device. Her TV hides them at its next read.
        $this->own($a)->postJson("/display/shell/alerts/$mine/dismiss")->assertOk();
        $this->own($a)->postJson("/display/shell/alerts/$all/dismiss")->assertOk();
        $this->assertSame([], $titles($this->onDisplay($a, 'living-room')->getJson('/display/shell/alerts')));
        $this->assertSame([], $titles($this->onDisplay($a, 'kitchen')->getJson('/display/shell/alerts')));

        // The dismissal is Ann's only. Bo still sees the node alert.
        $this->assertSame(['The node restarts soon'], $titles($this->own($b)->getJson('/display/shell/alerts')));
        // The record of a dismissal names the alert, the person and the time, and nothing else.
        $columns = Schema::getColumnListing('display_alert_dismissals');
        sort($columns);
        $this->assertSame(['alert_id', 'dismissed_at', 'user_id'], $columns);
    }
}
