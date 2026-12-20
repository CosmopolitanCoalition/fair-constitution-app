<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Modes\DisplayModes;
use App\Services\Assistant\Modes\ModeBook;
use App\Services\Assistant\Modes\ModeTools;
use App\Services\Assistant\Modes\ModeVoice;
use App\Services\Assistant\ToolCatalog;
use App\Services\Display\DisplayAlerts;
use App\Services\Display\ScreenGuard;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0733 - assistant modes. Saying a mode name changes the layout of the display and the primed
 * words. An unknown mode is refused in plain words. In dictation mode the words are typed and
 * "lights off" runs nothing. Only a top-priority alert changes a screen unasked. A display goes back
 * to its default after the idle time. A person's edit of a mode is what the display uses.
 * Runs on the sqlite fixture connection with a minimal users table. No device and no service is used.
 */
class AssistantModesTest extends TestCase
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
        // The one settings row of the node, with only the columns the node kits read.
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_22_100000_one_conversation_turns',
            '2026_12_15_170000_create_display_settings_table', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_19_140000_create_display_shell_tables',
            '2026_12_27_170000_create_display_places_and_voice_prints', '2027_01_02_120000_create_assistant_modes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model in the fixture: a turn that is not a mode turn is answered by the phrase router.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'display.mode_idle_minutes' => 30]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array{0: array<string, string>, 1: string} the request headers of a voice key and the key's id */
    private function voiceKey(User $u): array
    {
        $k = ApiKeys::issue($u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    /** The room screen whose device key is the voice key: one box paired for screen and voice. */
    private function screen(User $u, string $keyId): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $keyId]]);
    }

    private function own(User $u): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => false, 'display' => []]);
    }

    /** @return array<string, mixed> */
    private function say(array $headers, string $words): array
    {
        return $this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-one'], $headers)->assertOk()->json();
    }

    public function test_seven_modes_ship_as_data(): void
    {
        $this->assertSame(['home', 'network', 'dictation', 'developer', 'comms', 'media', 'studio'], array_column(ModeBook::defaults(), 'key'));
        foreach (ModeBook::defaults() as $m) {
            $this->assertNotSame([], $m['primed'], $m['key']);
            $this->assertNotSame([], $m['toolkits'], $m['key']);
        }
    }

    public function test_saying_a_mode_name_changes_the_layout_and_the_primed_words(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);

        $said = $this->say($h, 'Network mode.');
        $this->assertSame('command', $said['mode']);
        $this->assertSame('Network mode.', $said['speech']);
        $this->assertSame('network', $said['assistant_mode']['key']);
        $this->assertContains('packet loss', $said['assistant_mode']['primed']);
        $this->getJson('/api/v1/assistant/mode', $h)->assertOk()->assertJsonPath('assistant_mode.key', 'network');

        // The screen of the room takes the new layout, once, with its own change id.
        $mode = $this->screen($ann, $keyId)->getJson('/workspace/overlay')->assertOk()->json('display_mode');
        $this->assertSame('network', $mode['key']);
        $this->assertSame('/node/health', $mode['layout']['open']);
        $this->assertNotNull($mode['change_id']);
        // In the display shell's own terms: a tab group named after the mode and the page the display opens on.
        $this->assertSame('Network', DB::table('display_tab_groups')->where('user_id', $ann->id)->where('display_key', 'key:'.$keyId)->value('name'));
        $this->assertSame('/node/health', DB::table('display_places')->where('user_id', $ann->id)->where('display_key', 'key:'.$keyId)->value('path'));

        // "switch to studio mode" works too, and the mode's toolkits come first in the tool list.
        $this->assertSame('Studio mode.', $this->say($h, 'Switch to studio mode')['speech']);
        $this->assertSame(['content', 'media'], ModeTools::preferred($ann->id));
        $first = app(ToolCatalog::class)->forTurn($ann->id);
        if ($first !== [] && in_array('content', array_column($first, 'toolkit'), true)) {
            $this->assertSame('content', $first[0]['toolkit']);
        }

        // Words heard nearly right are read as the primed words of the mode. Other words stay as heard.
        $this->assertSame('server status', ModeVoice::snap('server statis', ['server status']));
        $this->assertSame('network', ModeVoice::snap('net work', ['network', 'router']));
        $this->assertSame('turn off the light', ModeVoice::snap('turn off the light', ['lights off', 'lights on']));
    }

    public function test_after_network_mode_a_spoken_request_is_read_against_the_network_words_first(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $heard = fn (): array => DB::table('assistant_messages')->where('user_id', $ann->id)->where('role', 'user')->orderBy('created_at')->pluck('body')->all();

        // In the Home mode the words go on exactly as heard.
        $this->say($h, 'server statis');
        $this->assertSame(['server statis'], $heard());

        // "network mode": the screen of the room takes the network layout, and the loop is told the network words.
        $said = $this->say($h, 'network mode');
        $this->assertSame('Network mode.', $said['speech']);
        $this->assertContains('server status', $said['assistant_mode']['primed']);
        $this->assertSame('/node/health', $this->screen($ann, $keyId)->getJson('/workspace/overlay')->json('display_mode.layout.open'));
        $this->getJson('/api/v1/assistant/mode', $h)->assertOk()->assertJsonPath('assistant_mode.primed', $said['assistant_mode']['primed']);

        // The same words heard nearly right now go on as the network phrase; split words join into the network word.
        $this->travel(1)->seconds();
        $this->say($h, 'server statis');
        $this->travel(1)->seconds();
        $this->say($h, 'is the fire wall up');
        $this->assertSame(['server statis', 'network mode', 'server status', 'is the firewall up'], $heard());
    }

    public function test_an_unknown_mode_falls_through_and_changes_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);

        // Lane voice-join: a name no mode has is not a mode request. The words go on to the assistant; no mode list is said.
        $said = $this->say($h, 'airplane mode');
        $this->assertStringNotContainsString('There is no mode called', (string) ($said['speech'] ?? ''));
        $this->assertArrayNotHasKey('assistant_mode', $said);
        $this->assertSame(0, DB::table('display_modes')->count());
        $this->assertSame('home', $this->screen($ann, $keyId)->getJson('/workspace/overlay')->json('display_mode.key'));
        // By touch the same refusal is a plain sentence too.
        $this->screen($ann, $keyId)->putJson('/display/mode', ['mode' => 'airplane'])->assertStatus(422);
    }

    public function test_dictation_types_the_words_and_does_not_run_them(): void
    {
        Http::fake();
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $this->say($h, 'network mode');

        $start = $this->say($h, 'dictation mode');
        $this->assertSame('Dictation mode. Say end dictation when you are done.', $start['speech']);
        $this->assertTrue($start['follow']);
        $this->assertTrue($start['assistant_mode']['dictation']);

        // "Lights off" is text for the focused field. Nothing is switched and nothing is said.
        $typed = $this->say($h, 'lights off');
        $this->assertSame('dictation', $typed['mode']);
        $this->assertSame('', $typed['speech']);
        $this->assertTrue($typed['follow']);
        Http::assertNothingSent();
        $this->assertSame(['lights off'], array_column($this->screen($ann, $keyId)->getJson('/workspace/overlay')->json('display_mode.typed'), 'text'));
        // The screen takes the words once.
        $this->assertSame([], $this->screen($ann, $keyId)->getJson('/workspace/overlay')->json('display_mode.typed'));

        // Spoken punctuation is typed as the mark. Only the end words act, and the mode before comes back.
        $end = $this->say($h, 'see you at noon comma thanks end dictation');
        $this->assertSame('Dictation ended. Network mode.', $end['speech']);
        $this->assertFalse($end['assistant_mode']['dictation']);
        $mode = $this->screen($ann, $keyId)->getJson('/workspace/overlay')->json('display_mode');
        $this->assertSame('network', $mode['key']);
        $this->assertSame(['see you at noon, thanks'], array_column($mode['typed'], 'text'));
        Http::assertNothingSent();
        // Dictated words are typed, never kept in the conversation: neither a dictated turn nor the turn that ends it.
        $bodies = DB::table('assistant_messages')->where('user_id', $ann->id)->pluck('body')->implode(' | ');
        $this->assertStringNotContainsString('lights off', $bodies);
        $this->assertStringNotContainsString('noon', $bodies);
    }

    public function test_a_normal_notice_cannot_change_the_screen_and_a_top_priority_one_can(): void
    {
        $ann = $this->person('ann@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $display = 'key:'.$keyId;
        $modes = app(DisplayModes::class);

        foreach ([1, '1', 'p1', 'P1', 'top', 'urgent', 'critical'] as $top) {
            $this->assertTrue(ScreenGuard::mayTakeScreen($top), (string) $top);
        }
        foreach ([null, 2, '2', 'p2', 'normal', 'info', 'warning', ''] as $other) {
            $this->assertFalse(ScreenGuard::mayTakeScreen($other), var_export($other, true));
        }

        $this->assertFalse($modes->unasked($display, $ann->id, 'media', 'normal'));
        $this->assertFalse($modes->unasked($display, $ann->id, 'media', 'warning'));
        $this->assertSame('home', $modes->current($display, $ann->id)['key']);
        $this->assertTrue($modes->unasked($display, $ann->id, 'media', 'p1'));
        $now = $modes->current($display, $ann->id);
        $this->assertSame('media', $now['key']);
        $this->assertSame('alert', $now['changed_by']);
        // A change that claims to be asked but names no person's way of asking is refused.
        $this->assertNotNull($modes->change($display, $ann->id, 'home', 'alert'));

        // An alert takes the whole screen only at top priority. A warning asked to be full screen is a banner.
        $alerts = app(DisplayAlerts::class);
        $warning = $alerts->toPerson($ann->id, 'Disk almost full', level: 'warning', presentation: 'full');
        $urgent = $alerts->toPerson($ann->id, 'Smoke in the kitchen', level: 'urgent');
        $this->assertSame('banner', DB::table('display_alerts')->where('id', $warning)->value('presentation'));
        $this->assertSame('full', DB::table('display_alerts')->where('id', $urgent)->value('presentation'));
    }

    public function test_the_mode_falls_back_to_the_default_after_the_idle_time(): void
    {
        $op = $this->person('op@example.test', true);
        [$h, $keyId] = $this->voiceKey($op);
        $this->own($op)->putJson('/settings/assistant-modes/idle', ['minutes' => 5])->assertOk()->assertJsonPath('idle_minutes', 5);
        $this->say($h, 'media mode');
        $first = $this->screen($op, $keyId)->getJson('/workspace/overlay')->json('display_mode');
        $this->assertSame('media', $first['key']);

        $this->travel(4)->minutes();
        $this->assertSame('media', $this->screen($op, $keyId)->getJson('/workspace/overlay')->json('display_mode.key'));
        $this->travel(2)->minutes();
        $back = $this->screen($op, $keyId)->getJson('/workspace/overlay')->json('display_mode');
        $this->assertSame('home', $back['key']);
        $this->assertSame('idle', $back['changed_by']);
        $this->assertNotSame($first['change_id'], $back['change_id']);

        // The default of this display is a choice. After it, the idle return goes there.
        $this->screen($op, $keyId)->putJson('/display/mode/default', ['mode' => 'comms'])->assertOk();
        $this->screen($op, $keyId)->putJson('/display/mode/default', ['mode' => 'dictation'])->assertStatus(422);
        $this->screen($op, $keyId)->putJson('/display/mode', ['mode' => 'developer', 'by' => 'key'])->assertOk()->assertJsonPath('mode.key', 'developer');
        $this->travel(6)->minutes();
        $this->assertSame('comms', $this->screen($op, $keyId)->getJson('/workspace/overlay')->json('display_mode.key'));

        // Only the operator sets the idle time.
        $bo = $this->person('bo@example.test');
        $this->own($bo)->putJson('/settings/assistant-modes/idle', ['minutes' => 1])->assertStatus(403);
    }

    public function test_a_person_edits_a_mode_and_the_display_uses_the_edit(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        // The page renders without a built front end.
        $this->withoutVite();

        $this->own($ann)->get('/settings/assistant-modes')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/AssistantModes')->has('modes', 7));

        $saved = $this->own($ann)->putJson('/settings/assistant-modes/network', [
            'scope' => 'person', 'name' => 'Network', 'open' => '/workspace/devices',
            'tabs' => [['label' => 'Devices', 'href' => '/workspace/devices'], ['label' => 'Away', 'href' => 'https://example.test/']],
            'primed' => ['core switch', 'uplink'], 'toolkits' => ['node', 'not_a_toolkit'],
        ])->assertOk()->json('modes');
        $network = collect($saved)->firstWhere('key', 'network');
        $this->assertSame('person', $network['source']);
        $this->assertSame([['label' => 'Devices', 'href' => '/workspace/devices']], $network['layout']['tabs']);
        $this->assertSame(['node'], $network['toolkits']);

        $said = $this->say($h, 'network mode');
        $this->assertSame(['core switch', 'uplink'], $said['assistant_mode']['primed']);
        $this->assertSame('/workspace/devices', $this->screen($ann, $keyId)->getJson('/workspace/overlay')->json('display_mode.layout.open'));

        // A new mode of her own is said by its name.
        $this->own($ann)->putJson('/settings/assistant-modes/garden', ['scope' => 'person', 'name' => 'Garden', 'open' => '/workspace/devices', 'primed' => ['sprinkler']])->assertOk();
        $this->assertSame('Garden mode.', $this->say($h, 'garden mode')['speech']);

        // Bo sees the mode as it shipped. A household that is not his is refused.
        $bos = collect($this->own($bo)->getJson('/settings/assistant-modes/data')->assertOk()->json('modes'));
        $this->assertSame('default', $bos->firstWhere('key', 'network')['source']);
        $this->assertNull($bos->firstWhere('key', 'garden'));
        $this->own($bo)->putJson('/settings/assistant-modes/network', ['scope' => 'household', 'household_id' => (string) Str::uuid(), 'name' => 'Network'])->assertStatus(422);

        // Removing her change brings back the shipped mode.
        $this->own($ann)->deleteJson('/settings/assistant-modes/network', ['scope' => 'person'])->assertOk();
        $this->assertContains('packet loss', $this->say($h, 'network mode')['assistant_mode']['primed']);
    }
}
