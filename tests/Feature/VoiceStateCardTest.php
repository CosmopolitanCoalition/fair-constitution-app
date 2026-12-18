<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\TurnResult;
use App\Services\Assistant\Voice\VoiceBox;
use App\Services\Assistant\Voice\VoiceLoopState;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane wi-voice-state-card.
 *
 * FIX 1: the voice loop reports "transcribing" between listening and thinking. The state is kept for
 * each box, so two boxes of one owner do not overwrite each other, and a screen shows its own box.
 * A browser that is not bound to a box shows the newest loop of the person.
 * FIX 2: a turn that made a record carries it as {kind, id, title, list, link}, typed and spoken. A
 * spoken turn puts the card on the screen of its own box. Undo uses the routes the pages use.
 * Runs on the sqlite fixture connection with a minimal users table. No device and no service is used.
 */
class VoiceStateCardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['device_pairings', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_22_100000_one_conversation_turns',
            '2026_12_17_120000_create_device_pairings', '2026_12_19_130000_add_layout_to_device_pairings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /**
     * A voice key. Paired: the key of one box paired for screen and voice, as DevicePairing makes it.
     *
     * @return array{0: array<string, string>, 1: string} the request headers and the key id
     */
    private function box(User $u, bool $paired = true): array
    {
        $k = ApiKeys::issue($u->id, 'room', $paired ? ['kiosk:login', 'assistant:voice'] : ['assistant:voice']);
        if ($paired) {
            $device = (string) Str::uuid();
            DB::table('device_pairings')->insert([
                'id' => $device, 'user_id' => $u->id, 'name' => 'Box '.substr($device, 0, 4), 'kind' => 'display',
                'code_hash' => hash('sha256', $device.'code'), 'poll_hash' => hash('sha256', $device.'poll'),
                'status' => 'paired', 'allowed' => 'both', 'api_key_id' => $k['id'], 'layout' => 'standard',
                'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    /** The overlay of the screen a device key opened. */
    private function screen(User $u, string $keyId): array
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $keyId]])->getJson('/workspace/overlay')->assertOk()->json();
    }

    /** The overlay of a browser that is not bound to a box. */
    private function own(User $u): array
    {
        return $this->actingAs($u)->withSession(['kiosk' => false, 'display' => []])->getJson('/workspace/overlay')->assertOk()->json();
    }

    public function test_transcribing_is_a_state_between_listening_and_thinking_with_the_microphone_closed(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $id] = $this->box($ann);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening', 'mic' => 'open'], $h)->assertOk();
        $this->assertSame(['listening', 'open'], [$this->screen($ann, $id)['voice']['state'], $this->screen($ann, $id)['voice']['mic']]);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'transcribing', 'heard' => 'add milk'], $h)->assertOk();
        $o = $this->screen($ann, $id);
        $this->assertSame(['transcribing', 'closed', 'transcribing', 'add milk'], [$o['voice']['state'], $o['voice']['mic'], $o['presence']['state'], $o['presence']['heard']]);
        $this->assertContains('transcribing', VoiceLoopState::STATES);
    }

    public function test_two_boxes_of_one_owner_keep_their_own_state_and_each_screen_reads_its_own_box(): void
    {
        $ann = $this->person('ann@example.test');
        [$hA, $a] = $this->box($ann);
        [$hB, $b] = $this->box($ann);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening', 'mic' => 'open'], $hA)->assertOk();
        $this->postJson('/api/v1/assistant/presence', ['state' => 'speaking', 'heard' => 'what time is it', 'reply' => 'It is noon.'], $hB)->assertOk();
        // The heartbeat of box B does not overwrite box A.
        $this->postJson('/api/v1/assistant/presence', ['state' => 'speaking', 'beat' => true], $hB)->assertOk();

        $this->assertSame(['listening', 'listening'], [$this->screen($ann, $a)['voice']['state'], $this->screen($ann, $a)['presence']['state']]);
        $this->assertSame(['speaking', 'speaking'], [$this->screen($ann, $b)['voice']['state'], $this->screen($ann, $b)['presence']['state']]);
        $this->assertSame('', $this->screen($ann, $a)['presence']['heard'], 'The words of box B do not show on box A.');
        // A browser that is not bound to a box shows the newest loop of the person.
        $this->assertSame('speaking', $this->own($ann)['voice']['state']);
        // The busy check of the notifier still reads the newest loop of the person.
        $this->assertSame('speaking', app(VoiceLoopState::class)->view((string) $ann->id)['state']);
    }

    public function test_a_screen_whose_box_has_no_loop_shows_the_loop_that_is_not_a_paired_device_never_another_box(): void
    {
        $ann = $this->person('ann@example.test');
        [$hMain] = $this->box($ann, paired: false);
        [$hA, $a] = $this->box($ann);
        [, $tv] = $this->box($ann);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'thinking'], $hMain)->assertOk();
        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening'], $hA)->assertOk();

        // The TV has no loop of its own. It shows the main box's own loop, not the loop of box A.
        $this->assertSame('thinking', $this->screen($ann, $tv)['voice']['state']);
        $this->assertSame('listening', $this->screen($ann, $a)['voice']['state']);
    }

    public function test_the_box_of_a_key(): void
    {
        $ann = $this->person('ann@example.test');
        [, $paired] = $this->box($ann);
        [, $plain] = $this->box($ann, paired: false);
        $this->assertSame(['box' => 'key:'.$paired, 'bound' => true], VoiceBox::ofKey((string) $ann->id, $paired));
        $this->assertSame(['box' => 'key:'.$plain, 'bound' => false], VoiceBox::ofKey((string) $ann->id, $plain));
        // A turn another box relayed here has no key: only a browser that is not bound shows it.
        $this->assertSame(['box' => null, 'bound' => true], VoiceBox::ofKey((string) $ann->id, ''));
        $this->assertSame(['vlp:loop:u'], VoiceBox::writeKeys('vlp:loop', 'u', ['box' => null, 'bound' => true]));
        $this->assertSame(['vlp:loop:u:box:key:k', 'vlp:loop:u', 'vlp:loop:u:unbound'], VoiceBox::writeKeys('vlp:loop', 'u', ['box' => 'key:k', 'bound' => false]));
        $this->assertSame(['vlp:loop:u:box:key:k', 'vlp:loop:u:unbound'], VoiceBox::readKeys('vlp:loop', 'u', 'key:k'));
    }

    public function test_a_typed_task_carries_its_card_and_undo_takes_it_back_as_the_person(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $out = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'add a task call the bank'])->assertOk()->json();
        $id = (string) DB::table('personal_tasks')->where('user_id', $ann->id)->value('id');
        // Lane wj-typed-acts: a typed turn runs the task command first, as a spoken turn does, so the title is written as the command writes it.
        $this->assertSame(['kind' => 'task', 'id' => $id, 'title' => 'Call the bank', 'list' => 'Tasks', 'link' => '/workspace/tasks'], $out['result']);

        // Another person cannot take it back. The owner can, through the route the task page uses.
        $this->actingAs($bo)->deleteJson("/workspace/api/tasks/$id")->assertNotFound();
        $this->actingAs($ann)->deleteJson("/workspace/api/tasks/$id")->assertNoContent();
        $this->assertNotNull(DB::table('personal_tasks')->where('id', $id)->value('deleted_at'));
    }

    public function test_a_typed_note_carries_its_card(): void
    {
        $ann = $this->person('ann@example.test');
        $out = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'Add: the gate code changed', 'screen' => ['path' => '/workspace/notes', 'title' => 'Notes', 'text' => 'x']])->assertOk()->json();
        $this->assertSame('journal', $out['tool']);
        $this->assertSame(['note', (string) DB::table('personal_notes')->value('id'), 'Notes', '/workspace/notes'], [$out['result']['kind'], $out['result']['id'], $out['result']['list'], $out['result']['link']]);
    }

    public function test_a_turn_that_makes_nothing_carries_no_card(): void
    {
        $ann = $this->person('ann@example.test');
        $out = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'what are my tasks'])->assertOk()->json();
        $this->assertArrayNotHasKey('result', $out);
    }

    public function test_a_spoken_task_carries_its_card_to_the_screen_of_its_own_box_only(): void
    {
        $ann = $this->person('ann@example.test');
        [$hA, $a] = $this->box($ann);
        [, $b] = $this->box($ann);
        $out = $this->postJson('/api/v1/assistant/voice', ['message' => 'add milk to my list'], $hA)->assertOk()->json();
        $id = (string) DB::table('personal_tasks')->where('user_id', $ann->id)->value('id');
        $this->assertSame(['task', $id, 'Milk', 'Tasks', '/workspace/tasks'], [$out['result']['kind'], $out['result']['id'], $out['result']['title'], $out['result']['list'], $out['result']['link']]);

        $card = $this->screen($ann, $a)['result'];
        $this->assertSame(['task', $id, 'Milk'], [$card['kind'], $card['id'], $card['title']]);
        $this->assertTrue(Str::isUuid($card['n']));
        $this->assertNull($this->screen($ann, $b)['result'], 'The card does not show on the screen of another box.');
        $this->assertSame($id, $this->own($ann)['result']['id']);
    }

    public function test_a_card_from_another_box_is_checked_and_marked_as_remote(): void
    {
        $id = (string) Str::uuid();
        $this->assertSame(['kind' => 'task', 'id' => $id, 'title' => 'Milk', 'list' => 'Tasks', 'link' => '/workspace/tasks', 'remote' => true],
            TurnResult::clean(['kind' => 'task', 'id' => strtoupper($id), 'title' => ' Milk ', 'list' => 'Tasks', 'link' => 'https://elsewhere.test', 'extra' => 'x'], true));
        $this->assertNull(TurnResult::clean(['kind' => 'shell', 'id' => $id, 'title' => 'x'], true));
        $this->assertNull(TurnResult::clean(['kind' => 'task', 'id' => '../etc', 'title' => 'x'], true));
        $this->assertNull(TurnResult::clean('task', true));
    }
}
