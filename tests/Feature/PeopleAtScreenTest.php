<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Display\SpeakerGate;
use App\Services\Display\VoicePrints;
use App\Services\Household\SharedDisplay;
use App\Support\ApiKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0538 - several people at one shared display.
 *
 * Each person's place and tab group come back when they take the display again, and are hidden
 * while another person has it. A guest leaves no row. A voice match proposes a person and the display
 * asks: a weak match asks who it is, a private act asks for a PIN or passkey, and a locked area, a
 * payment or a vote is refused. A voice print is enrolled and deleted by its owner.
 * Runs on the sqlite fixture connection with a minimal users table. A faked room loop sends prints.
 */
class PeopleAtScreenTest extends LeakTestWorld
{
    private const DIMS = 16;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUsersTable();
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
        $this->loadMigrations([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_27_170000_create_display_places_and_voice_prints',
        ]);
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->quietMiddleware();
    }

    /** A print that points along one axis, with a small change, so three samples are not the same. */
    private static function axis(int $i, float $noise = 0.0): array
    {
        $v = array_fill(0, self::DIMS, 0.0);
        $v[$i] = 1.0;
        $v[($i + 5) % self::DIMS] = $noise;

        return $v;
    }

    private function enrolAxis(User $who, int $i): void
    {
        app(VoicePrints::class)->enrol((string) $who->id, [self::axis($i, 0.01), self::axis($i, 0.02), self::axis($i, 0.03)], 'test-model');
    }

    /** The headers of a room loop that holds a voice key of $owner. */
    private function roomKey(User $owner): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue((string) $owner->id, 'room', ['assistant:voice'])['key'], 'Accept' => 'application/json'];
    }

    /** The household's TV, signed in as $under, before anybody took it over. */
    private function tv(User $under, string $household): static
    {
        return $this->actingAs($under)->withSession(['kiosk' => true, 'display' => ['device' => 'living-room', 'household' => $household]]);
    }

    public function test_each_person_gets_their_own_place_and_tab_group_back(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        app(SharedDisplay::class)->setPin((string) $ann->id, '2580');
        app(SharedDisplay::class)->setPin((string) $bo->id, '4071');

        $this->tv($ann, $home);
        $group = $this->postJson('/display/shell/groups', ['name' => 'Kitchen', 'tabs' => [['label' => 'Notes', 'href' => '/workspace/notes']]])->assertOk()->json('groups.0.id');
        $this->putJson('/display/place', ['path' => '/workspace/notes', 'group_id' => $group])->assertOk()->assertJsonPath('place.group_id', $group);
        // A place is a page of this node, never another site, the picker or guest mode.
        $this->putJson('/display/place', ['path' => 'https://other.example/'])->assertStatus(422);
        $this->putJson('/display/place', ['path' => '//other.example/x'])->assertStatus(422);
        $this->putJson('/display/place', ['path' => '/display/guest'])->assertStatus(422);
        $this->putJson('/display/place', ['path' => '/workspace/../display/guest'])->assertStatus(422);

        // Bo takes the display. He has no place yet: the display opens on the start page, with none of Ann's groups.
        $this->postJson('/display/unlock', ['user_id' => $bo->id, 'pin' => '4071'])->assertOk()->assertJsonPath('redirect', '/workspace');
        $this->assertAuthenticatedAs($bo);
        $this->assertNull($this->getJson('/display/place')->assertOk()->json('place'));
        $this->assertSame([], $this->getJson('/display/shell')->assertOk()->json('groups'));
        // Ann's group cannot be his open group. It is dropped from his place.
        $this->putJson('/display/place', ['path' => '/workspace/calendar', 'group_id' => $group])->assertOk()->assertJsonPath('place.group_id', null);

        // Ann comes back to her page and her group.
        $this->postJson('/display/unlock', ['user_id' => $ann->id, 'pin' => '2580'])->assertOk()->assertJsonPath('redirect', '/workspace/notes');
        $this->assertAuthenticatedAs($ann);
        $this->getJson('/display/place')->assertOk()->assertJsonPath('place.path', '/workspace/notes')->assertJsonPath('place.group_id', $group);
        $this->assertSame(['Kitchen'], array_column($this->getJson('/display/shell')->assertOk()->json('groups'), 'name'));

        // Bo comes back to his.
        $this->postJson('/display/unlock', ['user_id' => $bo->id, 'pin' => '4071'])->assertOk()->assertJsonPath('redirect', '/workspace/calendar');
        $this->assertEqualsCanonicalizing([(string) $ann->id, (string) $bo->id], DB::table('display_places')->pluck('user_id')->map(fn ($v) => (string) $v)->all());
        $this->assertSame(['key:living-room'], DB::table('display_places')->distinct()->pluck('display_key')->all());
    }

    public function test_a_guest_leaves_no_row_after_leaving_or_after_the_idle_time(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        app(SharedDisplay::class)->setPin((string) $bo->id, '4071');
        $this->tv($ann, $home);
        $this->putJson('/display/place', ['path' => '/workspace/tasks'])->assertOk();
        $before = $this->snapshot();

        foreach (['leave', 'idle'] as $end) {
            $this->postJson('/display/guest')->assertOk();
            $this->assertSame('guest', session('display.mode'));
            // What a guest may try: read the shared page, keep a place, make a group, enrol a voice, ask the assistant.
            $this->getJson('/display/guest/data')->assertOk();
            $this->putJson('/display/place', ['path' => '/workspace/notes'])->assertStatus(403);
            $this->getJson('/display/place')->assertStatus(403);
            $this->postJson('/display/shell/groups', ['name' => 'Guest group'])->assertStatus(403);
            $this->postJson('/settings/voice-print/start')->assertStatus(403);
            $this->deleteJson('/settings/voice-print')->assertStatus(403);
            $this->postJson('/node/assistant/chat', ['message' => 'add a task buy milk'])->assertOk();
            $this->postJson('/node/assistant/chat', ['message' => 'show the tasks'])->assertOk();
            $end === 'leave' ? $this->postJson('/display/guest/leave')->assertOk() : $this->postJson('/display/idle/lock')->assertOk()->assertJsonPath('locked', true);
            $this->assertSame('locked', session('display.mode'));
            $this->assertSame($before, $this->snapshot(), "A guest left a row behind ($end).");
            $this->postJson('/display/unlock', ['user_id' => $bo->id, 'pin' => '4071'])->assertOk();
            $before = $this->snapshot();
        }
    }

    public function test_bo_at_the_display_cannot_read_anns_private_items_by_voice_or_by_any_display_path(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $items = $this->plant($ann);
        app(SharedDisplay::class)->setPin((string) $ann->id, '2580');
        app(SharedDisplay::class)->setPin((string) $bo->id, '4071');
        $this->enrolAxis($ann, 0);
        $this->enrolAxis($bo, 1);
        $annPlace = '/workspace/notes?open='.$items['note']['id'];

        $this->tv($ann, $home);
        $this->putJson('/display/place', ['path' => $annPlace])->assertOk();
        $this->postJson('/display/unlock', ['user_id' => $bo->id, 'pin' => '4071'])->assertOk();
        $this->assertAuthenticatedAs($bo);

        // Ann speaks in the room. The loop proposes her strongly. A private act still asks for her PIN or passkey.
        $loop = $this->roomKey($ann);
        $heard = $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(0), 'act' => 'private', 'model' => 'test-model'], $loop)->assertOk();
        $heard->assertJsonPath('proposed.user_id', (string) $ann->id)->assertJsonPath('strength', 'strong')->assertJsonPath('ask', 'unlock');
        $this->assertNoLeak($items, $heard, 'the proposal to the room loop');
        $shown = $this->getJson('/display/speaker')->assertOk()->assertJsonPath('speaker.name', 'Ann')->assertJsonPath('speaker.ask', 'unlock');
        $this->assertNoLeak($items, $shown, 'the speaker question on the display');

        // A tap on her name opens nothing private. A locked area, a payment and a vote are refused.
        $this->postJson('/display/speaker/answer', ['user_id' => $ann->id, 'act' => 'private'])->assertStatus(409)->assertJsonPath('ask', 'unlock');
        $this->assertAuthenticatedAs($bo);
        foreach (['locked', 'payment', 'vote'] as $act) {
            $this->postJson('/display/speaker/answer', ['user_id' => $ann->id, 'act' => $act])->assertStatus(403)->assertJsonPath('ask', 'refuse');
            $refused = $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(0), 'act' => $act, 'model' => 'test-model'], $loop)->assertOk();
            $refused->assertJsonPath('ask', 'refuse');
        }
        // While the loop heard a refused act, a tap cannot name it an open act.
        $this->postJson('/display/speaker/answer', ['user_id' => $ann->id, 'act' => 'open'])->assertStatus(403)->assertJsonPath('ask', 'refuse');
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(0), 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()->assertJsonPath('ask', 'none');
        // An open act goes on. It is still Bo who is signed in.
        $this->postJson('/display/speaker/answer', ['user_id' => $ann->id, 'act' => 'open'])->assertOk()->assertJsonPath('ask', 'none');
        $this->assertAuthenticatedAs($bo);
        // The display stays opened by Bo's PIN. A voice is never a way the display was opened.
        $this->assertSame('pin', session('display.opened_by'));

        // Every path the display has, read by Bo: none holds Ann's items or her place.
        foreach (['/workspace/api/notes', '/workspace/api/tasks', '/workspace/api/contacts', '/workspace/api/events', '/display/place', '/display/shell',
            '/display/shell/alerts', '/display/people', '/display/speaker', '/display/idle', '/settings/voice-print/data'] as $path) {
            $answer = $this->getJson($path);
            $this->assertNoLeak($items, $answer, "$path while Bo has the display");
            $this->assertStringNotContainsString($items['note']['id'], (string) $answer->getContent(), "$path shows Ann's place.");
            $this->assertStringNotContainsString('ciphertext', (string) $answer->getContent(), "$path shows a sealed print.");
        }
        $this->assertNoLeak($items, $this->get('/workspace?part=display', ['X-Inertia' => 'true']), 'the display home page');

        // Ann gets her place back with her own PIN only.
        $this->postJson('/display/unlock', ['user_id' => $ann->id, 'pin' => '2580'])->assertOk()->assertJsonPath('redirect', $annPlace);
        $this->assertAuthenticatedAs($ann);
    }

    /** A room box as it ships has no speaker model and sends no print. */
    public function test_a_room_box_with_no_speaker_model_asks_who_it_is_only_in_a_household_of_two_or_more(): void
    {
        $ann = $this->person('ann@example.test');
        $loop = $this->roomKey($ann);
        // Ann lives alone: nobody is asked, and the box is told when to ask the node again.
        $this->postJson('/api/v1/assistant/speaker', ['act' => 'open', 'model' => ''], $loop)->assertOk()
            ->assertJsonPath('ask', 'none')->assertJsonPath('say', '')->assertJsonPath('proposed', null)
            ->assertJsonPath('again_s', \App\Http\Controllers\Personal\Api\SpeakerApiController::AGAIN_SECONDS);
        // A private act still asks to unlock, also in a household of one person.
        $this->postJson('/api/v1/assistant/speaker', ['act' => 'private'], $loop)->assertOk()->assertJsonPath('ask', 'unlock');

        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $this->postJson('/api/v1/assistant/speaker', ['act' => 'open', 'model' => ''], $this->roomKey($ann))->assertOk()
            ->assertJsonPath('proposed', null)->assertJsonPath('strength', 'none')->assertJsonPath('ask', 'who')
            ->assertJsonPath('say', 'Who is speaking? Tap your name on the screen.')->assertJsonMissingPath('again_s');
        $this->tv($ann, $home)->getJson('/display/speaker')->assertOk()->assertJsonPath('speaker.ask', 'who');
        // A private act with no print: the display asks for the PIN or the passkey, as with a print.
        $this->postJson('/api/v1/assistant/speaker', ['act' => 'private'], $this->roomKey($ann))->assertOk()->assertJsonPath('ask', 'unlock');
        // A print that is too short is still refused.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => [0.1], 'act' => 'open'], $this->roomKey($ann))->assertStatus(422);
    }

    public function test_a_weak_match_or_no_print_asks_who_it_is(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $loop = $this->roomKey($ann);
        $mixed = self::axis(0);
        $mixed[1] = 1.0;

        // Nobody enrolled yet: everything works by asking.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => $mixed, 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()
            ->assertJsonPath('proposed', null)->assertJsonPath('strength', 'none')->assertJsonPath('ask', 'who')->assertJsonPath('say', 'Who is speaking? Tap your name on the screen.');

        $this->enrolAxis($ann, 0);
        $this->enrolAxis($bo, 1);
        // Halfway between Ann and Bo: a weak match. The display asks.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => $mixed, 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()
            ->assertJsonPath('strength', 'weak')->assertJsonPath('ask', 'who');
        $this->tv($ann, $home)->getJson('/display/speaker')->assertOk()->assertJsonPath('speaker.ask', 'who');
        // A voice like nobody's.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(7), 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()
            ->assertJsonPath('proposed', null)->assertJsonPath('ask', 'who');
        // A print of another model is never compared.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(0), 'act' => 'open', 'model' => 'other-model'], $loop)->assertOk()
            ->assertJsonPath('strength', 'none');
        // A strong match for an open act goes on without a question. An act the node does not know counts as private.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(0), 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()
            ->assertJsonPath('proposed.name', 'Ann')->assertJsonPath('ask', 'none');
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(0), 'act' => 'something', 'model' => 'test-model'], $loop)->assertOk()
            ->assertJsonPath('act', 'private')->assertJsonPath('ask', 'unlock');

        // The tap answers the loop. A person outside the household cannot be tapped.
        $this->postJson('/api/v1/assistant/speaker', ['vector' => $mixed, 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk();
        $this->assertNull($this->getJson('/api/v1/assistant/speaker/answer', $loop)->assertOk()->json('answer'));
        $cy = $this->person('cy@example.test');
        $this->tv($ann, $home)->postJson('/display/speaker/answer', ['user_id' => $cy->id, 'act' => 'open'])->assertNotFound();
        $this->tv($ann, $home)->postJson('/display/speaker/answer', ['user_id' => $bo->id, 'act' => 'open'])->assertOk();
        $this->getJson('/api/v1/assistant/speaker/answer', $loop)->assertOk()->assertJsonPath('answer.name', 'Bo');
        // A session that is not a shared display has no speaker question.
        $this->actingAs($ann)->withSession(['kiosk' => false])->getJson('/display/speaker')->assertStatus(403);

        $this->assertSame('none', SpeakerGate::ask('strong', 'open'));
        $this->assertSame('who', SpeakerGate::ask('weak', 'open'));
        $this->assertSame('unlock', SpeakerGate::ask('strong', 'private'));
        $this->assertSame('refuse', SpeakerGate::ask('strong', 'vote'));
    }

    public function test_a_person_enrols_their_voice_by_choice_and_deletes_it(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $home = $this->sameHousehold($ann, $bo);
        $loop = $this->roomKey($ann);
        $samples = [self::axis(3, 0.01), self::axis(3, 0.02), self::axis(3, 0.03)];

        // Nobody started an enrolment: the room loop cannot make a print for anybody.
        $this->getJson('/api/v1/assistant/speaker/enrol', $loop)->assertOk()->assertJsonPath('pending', false);
        $this->postJson('/api/v1/assistant/speaker/enrol', ['samples' => $samples, 'model' => 'test-model'], $loop)->assertStatus(409);

        // Bo starts it from his own device. The page shows no print yet.
        $this->actingAs($bo)->withSession(['kiosk' => false])->getJson('/settings/voice-print/data')->assertOk()
            ->assertJsonPath('print.enrolled', false)->assertJsonPath('can_enrol', true);
        $this->actingAs($bo)->get('/settings/voice-print', ['X-Inertia' => 'true'])->assertOk();
        $this->actingAs($bo)->postJson('/settings/voice-print/start')->assertOk()->assertJsonPath('waiting', true);
        $this->getJson('/api/v1/assistant/speaker/enrol', $loop)->assertOk()->assertJsonPath('pending', true)->assertJsonPath('name', 'Bo');

        // Bad samples are refused and nothing is kept.
        $this->postJson('/api/v1/assistant/speaker/enrol', ['samples' => array_slice($samples, 0, 2), 'model' => 'test-model'], $loop)->assertStatus(422);
        $this->postJson('/api/v1/assistant/speaker/enrol', ['samples' => [$samples[0], $samples[1], array_slice($samples[2], 0, 15)], 'model' => 'test-model'], $loop)->assertStatus(422);
        $this->postJson('/api/v1/assistant/speaker/enrol', ['samples' => [$samples[0], $samples[1], array_fill(0, self::DIMS, 0.0)], 'model' => 'test-model'], $loop)->assertStatus(422);
        $this->assertSame(0, DB::table('voice_prints')->count());

        $this->postJson('/api/v1/assistant/speaker/enrol', ['samples' => $samples, 'model' => 'test-model'], $loop)->assertCreated()->assertJsonPath('enrolled', true);
        $this->getJson('/api/v1/assistant/speaker/enrol', $loop)->assertOk()->assertJsonPath('pending', false);
        $row = DB::table('voice_prints')->where('user_id', $bo->id)->first();
        $this->assertNotNull($row);
        $this->assertSame([16, 3, 'test-model'], [(int) $row->dims, (int) $row->samples, (string) $row->model]);
        // The print is sealed with Bo's own owner key: no number of it is readable in the row.
        $this->assertStringStartsWith('v2.', (string) $row->ciphertext);
        $this->assertStringNotContainsString('[', (string) $row->ciphertext);
        $this->assertSame(['user', (string) $bo->id], [(string) $row->owner_type, (string) $row->owner_id]);

        $page = $this->actingAs($bo)->getJson('/settings/voice-print/data')->assertOk()->assertJsonPath('print.enrolled', true)->assertJsonPath('print.samples', 3);
        $this->assertStringNotContainsString('ciphertext', (string) $page->getContent());
        $this->assertStringNotContainsString('wrapped', (string) $page->getContent());
        $this->actingAs($ann)->getJson('/settings/voice-print/data')->assertOk()->assertJsonPath('print.enrolled', false);
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(3), 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()->assertJsonPath('proposed.name', 'Bo');

        // A display opened with a PIN, or a guest, cannot start an enrolment for anybody.
        $this->actingAs($bo)->withSession(['kiosk' => true, 'display' => ['household' => $home, 'opened_by' => 'pin', 'device' => 'tv']])
            ->postJson('/settings/voice-print/start')->assertStatus(403);
        $this->actingAs($bo)->withSession(['kiosk' => true, 'display' => ['household' => $home, 'mode' => 'guest', 'device' => 'tv']])
            ->postJson('/settings/voice-print/start')->assertStatus(403);

        // Bo deletes it. The room loop no longer knows his voice.
        $this->actingAs($bo)->withSession(['kiosk' => false, 'display' => []])->deleteJson('/settings/voice-print')->assertOk()->assertJsonPath('print.enrolled', false);
        $this->assertSame(0, DB::table('voice_prints')->count());
        $this->postJson('/api/v1/assistant/speaker', ['vector' => self::axis(3), 'act' => 'open', 'model' => 'test-model'], $loop)->assertOk()->assertJsonPath('strength', 'none');
    }

    /**
     * Every row of every table, as one text per table. The list of signed-in sessions is left out:
     * it belongs to the person under the display, and a test request with actingAs touches it.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $out = [];
        foreach (array_column(Schema::getTables(), 'name') as $table) {
            if (in_array($table, ['user_sessions', 'sqlite_sequence'], true)) {
                continue;
            }
            $out[$table] = md5((string) json_encode(DB::table($table)->get()->map(fn ($r) => (array) $r)->sortBy(fn ($r) => json_encode($r))->values()));
        }
        ksort($out);

        return $out;
    }
}
