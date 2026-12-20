<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Display\ScreenLayouts;
use App\Services\Display\SpokenUndo;
use App\Services\Display\UndoActions;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane layouts-undo (W-0734, W-0735): screen layouts by voice and by touch, "back" to the earlier
 * layout, and "undo that" for the last device, media or mode action of one person on one display.
 * Home Assistant is faked. Runs on the sqlite fixture connection with a minimal users table.
 */
class ScreenLayoutsUndoTest extends TestCase
{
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_15_160000_create_routines',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_19_140000_create_display_shell_tables', '2027_01_02_130000_create_display_layouts_and_undo'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => null,
            'display.layout_tile_min_width' => 320, 'display.layout_tile_min_height' => 220, 'display.undo_seconds' => 120]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function say(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    /** @return array<string, mixed> the person's layout on their own devices */
    private function layoutOf(User $u): array
    {
        return app(ScreenLayouts::class)->state((string) $u->id, 'own');
    }

    /** A Home Assistant connection with one kitchen light that is on. */
    private function homeAssistant(User $u): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'home_assistant',
            'config' => json_encode(['base_url' => 'http://ha.test']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake([
            'ha.test/api/states' => Http::response([['entity_id' => 'light.kitchen', 'state' => 'on', 'attributes' => ['friendly_name' => 'Kitchen']]]),
            'ha.test/api/services/*' => Http::response([]),
        ]);
    }

    public function test_quad_then_a_page_on_screen_two_then_close_screen_two_reflows_to_three(): void
    {
        $a = $this->person('ann@example.test');
        $this->assertSame('', $this->say($a, 'Quad layout.'));
        $this->assertSame('quad', $this->layoutOf($a)['layout']);
        $this->assertCount(4, $this->layoutOf($a)['tiles']);

        $this->assertSame('', $this->say($a, 'Put the calendar on screen 2.'));
        $tiles = $this->layoutOf($a)['tiles'];
        $this->assertSame(['page', '/workspace/calendar'], [$tiles[1]['kind'], $tiles[1]['href']]);
        $this->assertSame(1, $this->layoutOf($a)['focus'], 'The tile that was filled takes the focus.');

        // A connected outside service goes in a tile by its name. The assistant panel is a tile like any other.
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'zabbix',
            'config' => json_encode(['base_url' => 'https://monitor.example.test/zabbix']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('', $this->say($a, 'put zabbix on screen 3'));
        $this->assertSame(['connection', 'https://monitor.example.test/zabbix'], [$this->layoutOf($a)['tiles'][2]['kind'], $this->layoutOf($a)['tiles'][2]['href']]);
        $this->assertSame('', $this->say($a, 'put the assistant on screen four'));
        $this->assertSame('assistant', $this->layoutOf($a)['tiles'][3]['kind']);
        $this->assertSame('This layout has 4 screens. Pick a screen from 1 to 4.', $this->say($a, 'put the calendar on screen 6'));

        $this->assertSame('', $this->say($a, 'close screen 2'));
        $state = $this->layoutOf($a);
        $this->assertSame('three', $state['layout']);
        $this->assertSame(['empty', 'connection', 'assistant'], array_column($state['tiles'], 'kind'), 'The tiles after the closed one moved up.');

        // The same layout is read and changed by touch on the screens page.
        $this->actingAs($a)->getJson('/display/layout')->assertOk()->assertJsonPath('layout', 'three')->assertJsonPath('tiles.2.kind', 'assistant');
        $this->actingAs($a)->putJson('/display/layout/tiles/1', ['choice' => 'assistant'])->assertOk()->assertJsonPath('tiles.0.kind', 'assistant');
        $this->actingAs($a)->putJson('/display/layout/tiles/1', ['choice' => 'page:/not/a/launcher/page'])->assertStatus(422);
        $this->actingAs($a)->deleteJson('/display/layout/tiles/3')->assertOk()->assertJsonPath('layout', 'split');

        // Another person's layout is their own.
        $b = $this->person('bo@example.test');
        $this->assertSame('single', $this->layoutOf($b)['layout']);
    }

    /** @return array{0: array<string, string>, 1: string} the request headers of a room voice key and the key's id */
    private function voiceKey(User $u): array
    {
        $k = \App\Support\ApiKeys::issue($u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    /** One spoken turn through the room voice route. @return array<string, mixed> */
    private function spoken(array $h, string $words): array
    {
        return $this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-room'], $h)->assertOk()->json();
    }

    public function test_spoken_quad_layout_then_zabbix_on_screen_two_then_close_screen_two(): void
    {
        $a = $this->person('ann@example.test');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'zabbix',
            'config' => json_encode(['base_url' => 'https://monitor.example.test/zabbix']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        [$h, $keyId] = $this->voiceKey($a);
        $room = app(ScreenLayouts::class);

        $this->spoken($h, 'quad layout');
        $state = $room->state((string) $a->id, 'key:'.$keyId);
        $this->assertSame('quad', $state['layout']);
        $this->assertCount(4, $state['tiles'], 'Four tiles show.');

        $this->spoken($h, 'put Zabbix on screen 2');
        $state = $room->state((string) $a->id, 'key:'.$keyId);
        $this->assertSame(['connection', 'https://monitor.example.test/zabbix'], [$state['tiles'][1]['kind'], $state['tiles'][1]['href']], 'Tile 2 holds Zabbix.');

        $this->spoken($h, 'put the assistant on screen 3');
        $this->assertSame('assistant', $room->state((string) $a->id, 'key:'.$keyId)['tiles'][2]['kind'], 'The assistant panel is one tile.');

        $this->spoken($h, 'close screen 2');
        $state = $room->state((string) $a->id, 'key:'.$keyId);
        $this->assertSame('three', $state['layout']);
        $this->assertSame(['empty', 'assistant', 'empty'], array_column($state['tiles'], 'kind'), 'The rest reflow: the tiles after screen 2 moved up.');
        $this->assertSame(1, count(array_filter($state['tiles'], fn ($t) => $t['kind'] === 'assistant')));

        // "back" returns the layout before the last change, through the same spoken route.
        $this->spoken($h, 'back');
        $state = $room->state((string) $a->id, 'key:'.$keyId);
        $this->assertSame('quad', $state['layout']);
        $this->assertSame('connection', $state['tiles'][1]['kind']);
    }

    public function test_spoken_lights_off_then_undo_that_turns_them_back_on(): void
    {
        $a = $this->person('ann@example.test');
        $this->homeAssistant($a);
        [$h] = $this->voiceKey($a);

        $this->assertSame('Done.', $this->spoken($h, 'turn off the kitchen lights')['speech']);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/light/turn_off') && $r['entity_id'] === 'light.kitchen');
        $this->assertSame('Undone.', $this->spoken($h, 'undo that')['speech']);
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/light/turn_on') && $r['entity_id'] === 'light.kitchen');
    }

    public function test_a_layout_too_large_for_the_screen_is_refused_in_plain_words(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a)->putJson('/display/layout/viewport', ['width' => 800, 'height' => 600])->assertOk();
        $r = $this->actingAs($a)->putJson('/display/layout', ['layout' => 'eight'])->assertStatus(422);
        $this->assertStringContainsString('The eight screens layout does not fit this screen.', (string) $r->json('message'));
        $this->assertStringContainsString('This screen fits: one screen, side by side, top and bottom, three screens, four screens.', (string) $r->json('message'));
        $this->assertSame('single', $this->layoutOf($a)['layout']);
        // By voice the same sentence is said.
        $this->assertStringContainsString('does not fit this screen', (string) $this->say($a, 'six screens'));
        // A layout that fits is taken.
        $this->actingAs($a)->putJson('/display/layout', ['layout' => 'quad'])->assertOk()->assertJsonPath('layout', 'quad');
        $this->assertSame(['single', 'split', 'vsplit', 'three', 'quad'], ScreenLayouts::fitting(800, 600));
    }

    public function test_back_restores_the_layout_before_the_last_change(): void
    {
        $a = $this->person('ann@example.test');
        $this->assertSame('', $this->say($a, 'split screen'));
        $this->assertSame('', $this->say($a, 'put notes on screen 1'));
        $this->assertSame('', $this->say($a, 'quad layout'));
        $this->assertSame('quad', $this->layoutOf($a)['layout']);

        // "Back" soon after a layout change returns to the earlier layout, with its tiles.
        $this->assertSame('', $this->say($a, 'back'));
        $this->assertSame('split', $this->layoutOf($a)['layout']);
        $this->assertSame('/workspace/notes', $this->layoutOf($a)['tiles'][0]['href']);
        $this->actingAs($a)->postJson('/display/layout/back')->assertOk()->assertJsonPath('layout', 'split')->assertJsonPath('tiles.0.kind', 'empty');
        $this->actingAs($a)->postJson('/display/layout/back')->assertOk()->assertJsonPath('layout', 'single');
        $this->actingAs($a)->postJson('/display/layout/back')->assertStatus(422)->assertJsonPath('message', 'There is no earlier layout on this display.');

        // Long after the last change, "back" is the page back it always was.
        $this->travel(10)->minutes();
        $this->assertSame('', $this->say($a, 'go back'));
        $this->assertSame('back', VoiceCommands::screenAct((string) $a->id)['act']);
    }

    public function test_lights_off_then_undo_turns_them_on_through_the_device_path(): void
    {
        $a = $this->person('ann@example.test');
        $this->homeAssistant($a);

        $this->assertSame('Done.', $this->say($a, 'Turn off the kitchen lights.'));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/light/turn_off') && $r['entity_id'] === 'light.kitchen');
        $row = DB::table('display_undo_actions')->where('user_id', $a->id)->first();
        $this->assertSame(['entity' => 'light.kitchen', 'state' => 'on'], json_decode((string) $row->prior, true), 'The state the action replaced was read before the change.');
        $this->assertSame('turn on the kitchen lights', $row->inverse);

        $this->assertSame('Undone.', $this->say($a, 'Undo that.'));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/light/turn_on') && $r['entity_id'] === 'light.kitchen');
        $this->assertSame(1, DB::table('display_undo_actions')->where('user_id', $a->id)->count(), 'The words undo said were not kept as a new action.');
        $this->assertSame('There is nothing to undo.', $this->say($a, 'undo that'));

        // A mode change reads the person's own choice before it changes.
        $this->assertSame('Done.', $this->say($a, 'short answers'));
        $this->assertSame('Undone.', $this->say($a, 'undo'));
        $this->assertTrue(empty(app(\App\Services\Node\NodeChoices::class)->get((string) $a->id, 'voice')['short']));
    }

    public function test_undo_after_the_window_says_it_is_too_late(): void
    {
        $a = $this->person('ann@example.test');
        $this->homeAssistant($a);
        config(['display.undo_seconds' => 60]);
        $this->assertSame('Done.', $this->say($a, 'turn off the kitchen lights'));
        $this->travel(2)->minutes();
        $this->assertSame('It is too late to undo that. Undo works for 1 minute after an action.', $this->say($a, 'undo that'));
        Http::assertNotSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/light/turn_on'));
    }

    public function test_undo_of_a_sent_message_is_refused(): void
    {
        $a = $this->person('ann@example.test');
        $this->assertSame('message', app(SpokenUndo::class)->before((string) $a->id, 'send a text to bo saying hello')['kind']);
        app(UndoActions::class)->record((string) $a->id, 'own', 'message', 'send a text to bo saying hello', null, null);
        $this->assertSame('I cannot undo that. A message, a post or a purchase cannot be taken back.', $this->say($a, 'undo that'));
        $this->actingAs($a)->postJson('/display/undo')->assertOk()->assertJsonPath('done', false)
            ->assertJsonPath('said', 'I cannot undo that. A message, a post or a purchase cannot be taken back.');

        // An action whose earlier state was not read is not undone either, and undo does not reach past it.
        $this->travel(1)->seconds();
        app(UndoActions::class)->record((string) $a->id, 'own', 'device', 'pause', null, null);
        $this->assertSame('I cannot undo that. I did not read what it changed, so I do not know how to set it back.', $this->say($a, 'undo that'));
    }

    public function test_a_second_person_cannot_undo_the_first_persons_action(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $this->homeAssistant($a);
        // Both speak to the same room display through its voice key.
        request()->attributes->set('api_key_id', 'room-key-1');
        $this->assertSame('Done.', $this->say($a, 'turn off the kitchen lights'));
        $this->assertSame('key:room-key-1', DB::table('display_undo_actions')->where('user_id', $a->id)->value('display_key'));

        $this->assertSame('That was done by another person. Only they can undo it.', $this->say($b, 'undo that'));
        Http::assertNotSent(fn (OutRequest $r) => str_ends_with($r->url(), '/api/services/light/turn_on'));
        $this->assertSame('That was done by another person. Only they can undo it.', app(UndoActions::class)->undo((string) $b->id, 'key:room-key-1'));
        // The first person still can.
        $this->assertSame('Undone.', $this->say($a, 'undo that'));
        request()->attributes->remove('api_key_id');
    }
}
