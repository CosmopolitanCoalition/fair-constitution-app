<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Modes\DisplayModes;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Voice\PhraseOrder;
use App\Services\Assistant\VoiceCommands;
use App\Services\Display\DisplayActs;
use App\Services\Display\Launcher;
use App\Services\Display\ScreenLayouts;
use App\Services\Watches\Watches;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\SpokenCommandBox;
use Tests\TestCase;

/**
 * Lane voice-join. The spoken commands and the typed path read the same words the same way.
 *
 *   - A phrase table pins which spoken command takes each phrase (timers, calendar, devices,
 *     media, modes, layouts, watches, network, content and posts).
 *   - A mode name nobody has, a "tell me when" question and a task that holds the word
 *     "acknowledge" go on to the right place.
 *   - Layout, tile, back, undo and mode are assistant tools, run by the same code as the spoken words.
 *   - A voice key and the kiosk browser of the same box name one display.
 *   - A spoken network tool writes the same audit entry as a typed one.
 *   - Machines and network and the display box open from the launcher and by voice.
 *   - A room's default mode is followed by each of its screens unless the screen set its own.
 *
 * Runs on the sqlite fixture connection with a minimal users table. Every outside service is faked.
 */
class VoicePhraseOrderTest extends TestCase
{
    use SpokenCommandBox;

    /** The kiosk browser of the box whose device key is the voice key: one box paired for screen and voice. */
    private function screen(User $u, string $keyId): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $keyId]]);
    }

    /** @return array<string, mixed> */
    private function say(array $headers, string $words): array
    {
        return $this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-one'], $headers)->assertOk()->json();
    }

    /** Lane display (W-0741): the room loop has no page session. Its key names the display, and the person of the key manages it. */
    public function test_a_drive_is_ejected_through_the_voice_key_of_the_display(): void
    {
        config(['services.device.url' => 'http://device.test', 'services.device.token' => 'test-device-token']);
        Http::swap(new \Illuminate\Http\Client\Factory); // the fixture has a fake of its own
        Http::fake(fn (\Illuminate\Http\Client\Request $r) => Http::response(($r['action'] ?? '') === 'list' ? ['drives' => [['id' => 'sdb1', 'disk' => 'sdb', 'label' => 'STICK']]] : ['id' => 'sdb1', 'ejected' => true]));
        $ann = $this->person('ann@example.test');
        [$headers, $keyId] = $this->voiceKey($ann);
        $this->assertStringContainsString('It is safe to pull out the drive STICK.', json_encode($this->say($headers, 'eject the usb drive')));
        Http::assertSent(fn (\Illuminate\Http\Client\Request $r) => ($r['action'] ?? '') === 'eject' && $r['display'] === $keyId && $r['caller']['level'] === 'manager');
    }

    // ── Part 3: the phrase table ──────────────────────────────────────────────────────────────

    /**
     * W-0677: the words of each channel template reach its routine through the spoken commands. A mapped
     * phrase is asked last, so a built-in command that took the same words would hide the routine.
     */
    public function test_the_words_of_the_channel_templates_reach_their_routines(): void
    {
        $ann = $this->person('ann@example.test');
        [, $keyId] = $this->voiceKey($ann);
        foreach (['text_my_day', 'telegram_my_day', 'whatsapp_my_day', 'text_person', 'call_person', 'alexa_brief'] as $id) {
            $file = json_decode((string) file_get_contents(\App\Services\Routines\Pack\RoutinePack::folder().'/'.$id.'.json'), true);
            $rid = (string) Str::uuid();
            DB::table('routines')->insert(['id' => $rid, 'user_id' => $ann->id, 'name' => $file['name'], 'phrase' => $file['phrase'], 'steps' => json_encode([['kind' => 'say', 'text' => 'Reached.']]),
                'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->assertSame('routine_phrase', $this->takes($ann, $keyId, $file['phrase']), $id);
            $this->assertSame(['voice'], DB::table('routine_runs')->where('routine_id', $rid)->pluck('via')->all(), $id);
        }
    }

    public function test_the_phrase_table_pins_which_command_takes_each_phrase(): void
    {
        $ann = $this->person('ann@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $table = [
            // Timers and alarms.
            'set a ten minute timer' => 'timers',
            'how much time is left' => 'timers',
            'cancel the eggs timer' => 'timers',
            'wake me up at 7 am' => 'timers',
            'what timers do i have' => 'timers',
            // Calendar. "Reschedule the meeting" is a calendar request for the assistant, never a post.
            'next week' => 'calendar',
            'show the month view' => 'calendar',
            'go to today' => 'calendar',
            'previous day' => 'calendar',
            'reschedule the meeting' => null,
            // Room devices and home devices.
            'volume up' => 'devices',
            'mute the microphone' => 'devices',
            'turn the camera off' => 'devices',
            'turn on the porch light' => 'home',
            // Media.
            'pause the video' => 'player',
            'next song' => 'player',
            'skip this song' => 'player',
            'stop' => 'player',
            'what time is it' => 'clock',
            'what day is it' => 'clock',
            'turn down the volume' => 'devices',
            'full screen' => 'player',
            'leave full screen' => 'player',
            'make it full screen' => 'player',
            'subtitles off' => 'player',
            'rewind' => 'player',
            // Modes. A mode name nobody has goes on: "dark mode" reaches the home devices, "airplane mode" the assistant.
            'network mode' => 'modes',
            'switch to studio mode' => 'modes',
            'leave this mode' => 'modes',
            'airplane mode' => null,
            'turn on dark mode' => 'home',
            // Layouts and undo.
            'quad layout' => 'layouts',
            'put the calendar on screen 2' => 'layouts',
            'close screen 2' => 'layouts',
            'previous layout' => 'layouts',
            'undo that' => 'layouts',
            // Watches. A question that starts with "tell me" is not a watch.
            'tell me if wan latency goes above 80 ms' => 'watches',
            'list my watches' => 'watches',
            'cancel that watch' => 'watches',
            'alert me when' => 'watches',
            'tell me when the next election is' => null,
            'tell me if it will rain tomorrow' => null,
            // Network.
            'what problems are open' => 'network',
            'acknowledge the disk problem' => 'network',
            'which access point is the phone on' => 'network',
            'graph wan latency for the last day' => 'network',
            // Tasks. "Acknowledge" inside a task is part of the task.
            'add a task acknowledge the invoice' => 'tasks',
            'add a task call the plumber' => 'tasks',
            // Pages and content.
            'open the calendar' => 'navigate',
            'open machines' => 'navigate',
            'open the display box' => 'navigate',
            'search my mail for invoice' => 'lists',
            // Lane guide-core: the guide of an outside service. Words that name no service go on.
            'connect my facebook page' => 'connect',
            'set up twilio' => 'connect',
            'link our instagram account' => 'connect',
            'connect my shoes' => null,
            // Lane display (W-0741, W-0730): drives and Bluetooth of the display box. A device that is not paired goes on.
            'eject the usb drive' => 'box',
            'what usb drives are plugged in' => 'box',
            'open the usb stick' => 'box',
            'show the files on the usb drive' => 'box',
            'pair a bluetooth speaker' => 'box',
            'pair my new headset' => 'box',
            'open the bluetooth settings' => 'box',
            'connect to the bluetooth speaker' => 'box',
            'connect my headset' => null,
            // Work row W-1108: the answers for a connection that is offered. They stand before the tasks, the guide
            // of a service still opens by its own words, and words that name no connection go on.
            'remind me tomorrow to connect telegram' => 'connections',
            'do not offer sonos again' => 'connections',
            'what is connected' => 'connections',
            'remind me tomorrow to connect the garden hose' => null,
            // Work row W-0545: the person's own room. With no private room in front only these two are taken;
            // "turn the camera off" and "mute the microphone" above stay with the room devices.
            'start my personal room' => 'room',
            'start up my personal room' => 'room',
            'go live' => 'room',
            'invite a guest' => null,
            'stop the broadcast' => null,
            // Posts and clips are for the assistant and its tools.
            'write a post about the fair' => null,
            'schedule the post for friday' => null,
            'make a vertical clip of the first minute' => null,
        ];
        $this->assertGreaterThanOrEqual(40, count($table));
        $got = [];
        foreach ($table as $words => $want) {
            $got[$words] = $this->takes($ann, $keyId, (string) $words);
        }
        $this->assertSame($table, $got);
    }

    public function test_a_watch_is_asked_about_only_when_the_words_clearly_ask_for_one(): void
    {
        foreach (['tell me when', 'tell me if', 'alert me when', 'notify me if the door opens', 'tell me whenever the wan drops', 'let me know when'] as $clear) {
            $this->assertTrue(PhraseOrder::clearlyAsksForWatch($clear), $clear);
        }
        foreach (['tell me when the next election is', 'tell me if it will rain tomorrow', 'tell me what changed', 'let me know how the game went', 'tell me who won'] as $question) {
            $this->assertFalse(PhraseOrder::clearlyAsksForWatch($question), $question);
        }
        $this->assertTrue(PhraseOrder::startsCommand('acknowledge the disk problem', ['acknowledge', 'ack']));
        $this->assertTrue(PhraseOrder::startsCommand('please acknowledge it', ['acknowledge', 'ack']));
        $this->assertFalse(PhraseOrder::startsCommand('add a task acknowledge the invoice', ['acknowledge', 'ack']));
        $this->assertFalse(PhraseOrder::startsCommand('acknowledged', ['acknowledge', 'ack']));
    }

    public function test_the_typed_router_keeps_acknowledge_to_whole_commands_and_reschedule_from_posts(): void
    {
        $ann = $this->person('ann@example.test');
        $svc = app(AssistantService::class);

        $this->assertSame('tasks', $svc->reply((string) $ann->id, 'Add a task acknowledge the invoice')['tool']);
        $this->assertSame(NetworkTools::ACK, $svc->reply((string) $ann->id, 'Acknowledge the disk problem')['tool']);
        $this->assertFalse(str_starts_with((string) ($svc->reply((string) $ann->id, 'Reschedule the meeting')['tool'] ?? ''), 'ptl_'));
        // A mode name nobody has is not the mode tool.
        $this->assertNotSame(DisplayActs::MODE, $svc->reply((string) $ann->id, 'Airplane mode')['tool'] ?? null);
    }

    // ── Part 2: the screen acts as assistant tools ────────────────────────────────────────────

    public function test_layout_tile_back_undo_and_mode_are_catalog_tools_with_one_handler(): void
    {
        $ids = array_column(ToolCatalog::all(), 'id');
        $handlers = (new \ReflectionClassConstant(AssistantTools::class, 'HANDLERS'))->getValue();
        foreach (DisplayActs::TOOLS as $id) {
            $this->assertContains($id, $ids);
            $this->assertContains($id, $handlers);
            $row = collect(ToolCatalog::all())->firstWhere('id', $id);
            $this->assertSame('built', $row['status'], $id);
            $this->assertSame('screens', $row['toolkit'], $id);
        }
        // The schema of each tool the model may call, and the watches schema next to them.
        $method = new \ReflectionMethod(AssistantService::class, 'toolSchemas');
        $method->setAccessible(true);
        $schemas = collect($method->invoke(app(AssistantService::class), (string) $this->person('ann@example.test')->id))
            ->mapWithKeys(fn ($s) => [$s['function']['name'] => (array) $s['function']['parameters']['properties']]);
        $this->assertSame(array_keys(ScreenLayouts::LAYOUTS), $schemas[DisplayActs::LAYOUT]['layout']['enum'] ?? null);
        $this->assertArrayHasKey('tile', $schemas[DisplayActs::PLACE] ?? []);
        $this->assertArrayHasKey('what', $schemas[DisplayActs::PLACE] ?? []);
        $this->assertArrayHasKey('tile', $schemas[DisplayActs::CLOSE] ?? []);
        $this->assertArrayHasKey('mode', $schemas[DisplayActs::MODE] ?? []);
        $this->assertArrayHasKey('text', $schemas['wch_watches'] ?? []);
    }

    public function test_the_typed_tool_and_the_spoken_words_change_the_layout_the_same_way(): void
    {
        $ann = $this->person('ann@example.test');
        $uid = (string) $ann->id;
        $svc = app(AssistantService::class);

        // Typed: the phrase router reads the layout words and runs the layout tool.
        $typed = $svc->reply($uid, 'Quad layout');
        $this->assertSame(DisplayActs::LAYOUT, $typed['tool']);
        $this->assertSame('The layout is now '.ScreenLayouts::NAMES['quad'].'.', $typed['text']);
        $key = app(DisplayActs::class)->layoutKey($uid);
        $this->assertSame('quad', app(ScreenLayouts::class)->state($uid, $key)['layout']);

        // Spoken: the same act, so the same layout and the same history.
        $this->assertNotNull(app(VoiceCommands::class)->handle($uid, 'split layout', 'UTC'));
        $this->assertSame('split', app(ScreenLayouts::class)->state($uid, $key)['layout']);

        // The tool goes back exactly as "previous layout" does.
        $this->assertSame('The earlier layout is back.', $svc->reply($uid, 'Previous layout')['text']);
        $this->assertSame('quad', app(ScreenLayouts::class)->state($uid, $key)['layout']);

        // The model's own call with values runs the same checks: a tile out of range is refused in plain words.
        $said = app(DisplayActs::class)->run($uid, DisplayActs::CLOSE, ['tile' => 12]);
        $this->assertStringContainsString('from 1 to 8', $said['text']);
    }

    public function test_the_mode_tool_and_the_spoken_mode_change_one_display_and_an_unknown_mode_changes_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        // Typed on a person's own device, with no room screen, the tool says where a mode belongs and changes nothing.
        // (Read before any request below: the last request stays the current one.)
        $this->assertStringContainsString('room screen', app(DisplayActs::class)->modeByName((string) $ann->id, 'media'));
        $this->assertSame(0, DB::table('display_modes')->count());

        $this->assertSame('Network mode.', $this->say($h, 'Network mode.')['speech']);
        $this->assertSame('network', app(DisplayModes::class)->current('key:'.$keyId, (string) $ann->id)['key']);

        // Only the display of the box holds a mode.
        $this->assertSame(0, DB::table('display_modes')->where('display_key', '!=', 'key:'.$keyId)->count());
        $said = $this->say($h, 'Airplane mode');
        $this->assertArrayNotHasKey('assistant_mode', $said);
        $this->assertSame('network', app(DisplayModes::class)->current('key:'.$keyId, (string) $ann->id)['key']);

    }

    // ── Part 4: one display key ───────────────────────────────────────────────────────────────

    public function test_the_voice_key_and_the_kiosk_browser_name_one_display(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);

        // Spoken on the box: the kiosk browser of the same box shows it.
        $this->say($h, 'Quad layout');
        $this->screen($ann, $keyId)->getJson('/display/layout')->assertOk()->assertJsonPath('layout', 'quad');

        // Touched on the kiosk: the spoken "previous layout" on the same box goes back from it.
        $this->screen($ann, $keyId)->putJson('/display/layout', ['layout' => 'split'])->assertOk();
        $this->say($h, 'Previous layout');
        $this->screen($ann, $keyId)->getJson('/display/layout')->assertOk()->assertJsonPath('layout', 'quad');

        // Everything is kept under the one name of the box.
        $this->assertSame(['key:'.$keyId], DB::table('display_layouts')->where('user_id', $ann->id)->pluck('display_key')->unique()->values()->all());
    }

    // ── Part 5: one audit entry ───────────────────────────────────────────────────────────────

    public function test_a_spoken_network_tool_writes_the_same_audit_entry_as_a_typed_one(): void
    {
        $ann = $this->person('ann@example.test');
        $uid = (string) $ann->id;
        $ran = fn () => array_values(array_filter($this->audit->rows, fn ($r) => $r[0] === 'assistant' && $r[1] === 'tool.run'));

        $this->assertNotNull(app(VoiceCommands::class)->handle($uid, 'what problems are open', 'UTC'));
        $spoken = $ran();
        $this->assertCount(1, $spoken);
        $this->assertSame([['tool' => NetworkTools::PROBLEMS], $uid], [$spoken[0][2], $spoken[0][3]]);

        app(AssistantService::class)->reply($uid, 'What problems are open?');
        $both = $ran();
        $this->assertCount(2, $both);
        $this->assertSame($both[0], $both[1]);
    }

    // ── Part 6: the launcher and the spoken open ──────────────────────────────────────────────

    public function test_machines_and_the_display_box_are_launcher_pages_that_open_by_voice(): void
    {
        $pages = collect(app(Launcher::class)->pages())->keyBy('id');
        $this->assertSame('/machines', $pages['machines']['href'] ?? null);
        $this->assertSame('/display/box', $pages['box']['href'] ?? null);
        $this->assertSame('/machines', app(Launcher::class)->spoken('machines and network'));
        $this->assertSame('/display/box', app(Launcher::class)->spoken('the display box'));
        $this->assertNull(app(Launcher::class)->spoken('the moon'));
        // Every launcher page has its label in the English catalogue.
        $labels = json_decode((string) file_get_contents(base_path('resources/js/i18n/locales/en/c_personal.json')), true);
        foreach (['machines', 'box'] as $id) {
            $this->assertArrayHasKey('scp_page_'.$id, $labels);
        }

        $ann = $this->person('ann@example.test');
        $this->assertSame('', app(VoiceCommands::class)->handle((string) $ann->id, 'open machines and network', 'UTC'));
        $this->assertSame('/machines', Cache::get('jarvis:act:'.$ann->id)['arg'] ?? null);
    }

    // ── Part 7: the default mode of a room ────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} the household id and the room id; $head heads it, $child is a child in it. */
    private function room(User $head, User $child, string $keyId): array
    {
        $household = (string) Str::uuid();
        DB::table('households')->insert(['id' => $household, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$child, 'child']] as [$who, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $who->id, 'role' => $role,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $room = (string) Str::uuid();
        DB::table('home_rooms')->insert(['id' => $room, 'household_id' => $household, 'name' => 'Living room', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        $device = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $device, 'user_id' => $head->id, 'name' => 'Wall screen', 'kind' => 'tv',
            'code_hash' => hash('sha256', $device.'code'), 'poll_hash' => hash('sha256', $device.'poll'),
            'status' => 'paired', 'allowed' => 'both', 'api_key_id' => $keyId,
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('home_room_devices')->insert(['id' => (string) Str::uuid(), 'room_id' => $room, 'household_id' => $household, 'kind' => 'screen',
            'device_id' => $device, 'owner_id' => $head->id, 'name' => 'Wall screen', 'created_at' => now(), 'updated_at' => now()]);

        return [$household, $room];
    }

    public function test_each_screen_follows_the_room_default_unless_it_set_its_own(): void
    {
        $head = $this->person('head@example.test');
        $child = $this->person('kid@example.test');
        [, $keyId] = $this->voiceKey($head);
        [, $room] = $this->room($head, $child, $keyId);
        $display = 'key:'.$keyId;
        $modes = app(DisplayModes::class);

        $this->assertSame('home', $modes->current($display, (string) $head->id)['default']);

        // The head sets the room's default. A child reads it and cannot change it. Dictation is never a default.
        $this->actingAs($head)->putJson('/settings/assistant-modes/rooms/'.$room, ['mode' => 'media'])->assertOk()
            ->assertJsonPath('rooms.0.default', 'media')->assertJsonPath('rooms.0.screens', 1);
        $this->actingAs($child)->getJson('/settings/assistant-modes/rooms')->assertOk()->assertJsonPath('rooms.0.default', 'media')->assertJsonPath('rooms.0.may_edit', false);
        $this->actingAs($child)->putJson('/settings/assistant-modes/rooms/'.$room, ['mode' => 'network'])->assertStatus(422);
        $this->actingAs($head)->putJson('/settings/assistant-modes/rooms/'.$room, ['mode' => 'dictation'])->assertStatus(422);
        $this->actingAs($head)->putJson('/settings/assistant-modes/rooms/'.$room, ['mode' => 'airplane'])->assertStatus(422);

        // The screen of the room follows it.
        $this->assertSame('media', $modes->current($display, (string) $head->id)['default']);
        $this->assertSame('media', $modes->current($display, (string) $head->id)['key']);

        // The screen sets its own default, which wins over the room's.
        $this->screen($head, $keyId)->putJson('/display/mode/default', ['mode' => 'network'])->assertOk();
        $this->assertSame('network', $modes->current($display, (string) $head->id)['default']);

        // The screen follows its room again.
        $this->screen($head, $keyId)->deleteJson('/display/mode/default')->assertOk()->assertJsonPath('screen.own_default', false);
        $this->assertSame('media', $modes->current($display, (string) $head->id)['default']);

        // A screen in no room keeps Home.
        [, $otherKey] = $this->voiceKey($head);
        $this->assertSame('home', $modes->current('key:'.$otherKey, (string) $head->id)['default']);
    }
}
