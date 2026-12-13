<?php

namespace Tests\Feature;

use App\Contracts\LockedItems;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0608. The assistant never uses a locked item on a shared screen or in a room answer.
 *
 * One note is locked. Its title and a known word in its body must not reach the shared display,
 * a guest or the room voice loop. On the person's own device after the unlock the answer may use
 * it, and that turn is not stored in words another screen can read back.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class LockedAssistantTest extends TestCase
{
    private const TITLE = 'Orchid ledger';

    private const WORD = 'zanzibar';

    private const OPEN_NOTE = 'Garden plan';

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_22_100000_one_conversation_turns'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The lock itself is built elsewhere. The assistant reads this table when it exists.
        Schema::dropIfExists('locked_items');
        Schema::create('locked_items', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->string('kind', 16);
            $t->uuid('item_id')->index();
            $t->timestampsTz();
        });
        // No model in the fixture: the assistant answers from its own phrase router.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One open note and one locked note of this person. Returns the id of the locked note. */
    private function notes(User $u, ?string $household = null): string
    {
        $now = now();
        $locked = (string) Str::uuid();
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'title' => self::OPEN_NOTE, 'body' => 'Plant the beans in May', 'household_id' => $household, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_notes')->insert(['id' => $locked, 'user_id' => $u->id, 'title' => self::TITLE, 'body' => 'The word is '.self::WORD, 'household_id' => $household, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('locked_items')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'kind' => 'note', 'item_id' => $locked, 'created_at' => $now, 'updated_at' => $now]);

        return $locked;
    }

    private function assertHidden(string $text, string $where): void
    {
        $this->assertStringNotContainsStringIgnoringCase(self::WORD, $text, "$where: the known word of the locked note");
        $this->assertStringNotContainsStringIgnoringCase(self::TITLE, $text, "$where: the title of the locked note");
    }

    /** Every stored word of one person: turn texts, turn facts, conversation titles and summaries. */
    private function stored(User $u): string
    {
        return json_encode([
            DB::table('assistant_messages')->where('user_id', $u->id)->get(['body', 'meta', 'tool', 'mode']),
            DB::table('assistant_conversations')->where('user_id', $u->id)->get(['title', 'summary']),
        ]);
    }

    public function test_the_shared_display_gets_no_answer_that_carries_the_locked_note(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann);

        // A shared display: a kiosk session signed in as Ann. Her own unlock does not count there.
        $this->actingAs($ann)->withSession(['kiosk' => true, 'jarvis_shell' => true, LockedItems::OPEN_UNTIL => time() + 600]);
        $out = $this->postJson('/node/assistant/chat', ['message' => 'Read my notes'])->assertOk()->json();

        $this->assertSame('journal', $out['tool']);
        $this->assertStringContainsString(self::OPEN_NOTE, $out['text'], 'The open note is still read.');
        $this->assertHidden(json_encode($out), 'display');
        $this->assertStringContainsString(LockedAnswers::CLOSED, $out['text'], 'The assistant says plainly that the locked area is closed.');
        $this->assertHidden($this->stored($ann), 'display, stored');
    }

    public function test_the_room_voice_loop_gets_no_answer_that_carries_the_locked_note(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann);
        $key = ['Authorization' => 'Bearer '.ApiKeys::issue($ann->id, 'room', ['assistant:voice'])['key'], 'Accept' => 'application/json'];

        $out = $this->postJson('/api/v1/assistant/voice', ['message' => 'Read my notes'], $key)->assertOk()->json();

        $this->assertStringContainsString(self::OPEN_NOTE, (string) $out['text'], 'The open note is still read.');
        $this->assertHidden(json_encode($out), 'room');
        $this->assertHidden($this->stored($ann), 'room, stored');
    }

    public function test_a_guest_on_a_shared_display_is_not_told_a_locked_shared_note(): void
    {
        $ann = $this->person('ann@example.test');
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $ann->id, 'role' => 'head',
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // Both notes are shared with the household. One of them is locked.
        $this->notes($ann, $h);

        $read = app(AssistantAccess::class)->callAsGuest($h, 'journal', ['action' => 'list']);
        $this->assertTrue($read['allowed']);
        $this->assertTrue($read['permit']->locked->closed, 'A guest turn is always a closed surface.');
        $text = app(AssistantTools::class)->shared($read['permit'])['text'];

        $this->assertStringContainsString(self::OPEN_NOTE, $text, 'The open shared note is still read.');
        $this->assertHidden($text, 'guest');
        $this->assertStringNotContainsString(LockedAnswers::CLOSED, $text, 'A guest is not told that a member has a locked area.');

        // A task of a shared list that a member locked is not told to a guest. A task of an open shared list is.
        $now = now();
        $open = (string) Str::uuid();
        $closed = (string) Str::uuid();
        DB::table('task_projects')->insert(['id' => $open, 'user_id' => $ann->id, 'name' => 'Chores', 'household_id' => $h, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('task_projects')->insert(['id' => $closed, 'user_id' => $ann->id, 'name' => 'Gifts', 'household_id' => $h, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'project_id' => $open, 'title' => 'Bins', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'project_id' => $closed, 'title' => 'Wrap the '.self::WORD.' box', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('locked_items')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'kind' => 'task_list', 'item_id' => $closed, 'created_at' => $now, 'updated_at' => $now]);
        $tasks = app(AssistantAccess::class)->callAsGuest($h, 'tasks', ['action' => 'list']);
        $this->assertTrue($tasks['allowed']);
        $told = app(AssistantTools::class)->shared($tasks['permit'])['text'];
        $this->assertStringContainsString('Bins', $told, 'The task of the open shared list is still read.');
        $this->assertHidden($told, 'guest, task of a locked list');
    }

    public function test_the_own_device_uses_the_locked_note_only_after_the_unlock_and_does_not_store_the_turn(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann);

        // Before the unlock the person's own device is closed too.
        $before = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'Read my notes'])->assertOk()->json();
        $this->assertStringContainsString(self::OPEN_NOTE, $before['text']);
        $this->assertHidden(json_encode($before), 'own device before the unlock');
        $this->assertStringContainsString(LockedAnswers::CLOSED, $before['text']);

        // After the unlock the answer may use the locked note.
        $this->withSession([LockedItems::OPEN_UNTIL => time() + 600]);
        $after = $this->postJson('/node/assistant/chat', ['message' => 'Read my notes'])->assertOk()->json();
        $this->assertStringContainsString(self::TITLE, $after['text']);
        $this->assertStringContainsString(self::WORD, $after['text']);
        $this->assertStringNotContainsString(LockedAnswers::CLOSED, $after['text']);

        // The turn that used the locked note is stored as a fixed sentence. No screen reads the note back from the conversation.
        $this->assertHidden($this->stored($ann), 'stored');
        $this->assertStringContainsString(LockedAnswers::STORED, $this->stored($ann));
        $thread = $this->getJson('/assistant-conversation')->assertOk()->json();
        $this->assertHidden(json_encode($thread), 'conversation thread');

        // An unlock that ran out closes the area again.
        $this->withSession([LockedItems::OPEN_UNTIL => time() - 5]);
        $late = $this->postJson('/node/assistant/chat', ['message' => 'Read my notes'])->assertOk()->json();
        $this->assertHidden(json_encode($late), 'own device after the unlock ran out');
    }

    public function test_the_last_check_replaces_an_answer_that_names_a_locked_item_where_the_area_is_closed(): void
    {
        $ann = $this->person('ann@example.test');
        $locked = $this->notes($ann);
        $gate = app(LockedAnswers::class);

        // This test request has no session, as the room voice loop has none. The area is closed.
        $sealed = $gate->seal($ann->id, ['text' => 'You wrote the '.strtolower(self::TITLE).' last week.', 'mode' => 'model', 'tool' => null, 'denied' => null]);
        $this->assertSame(LockedAnswers::CLOSED, $sealed['text']);
        $this->assertSame('locked-closed', $sealed['denied']);
        $same = $gate->seal($ann->id, ['text' => 'Nothing is on your calendar today.', 'mode' => 'router', 'tool' => 'agenda', 'denied' => null]);
        $this->assertSame('Nothing is on your calendar today.', $same['text']);

        // One item: locked items are hidden here, other items pass. A person with nothing locked has nothing hidden.
        $items = app(LockedItems::class);
        $this->assertTrue($items->hides($ann->id, 'note', $locked, request()));
        $this->assertFalse($items->hides($ann->id, 'note', (string) Str::uuid(), request()));
        $this->assertFalse($gate->passes($ann->id, 'note', $locked));
        $bo = $this->person('bo@example.test');
        $this->assertFalse($gate->view($bo->id)->holds('note', 'task', 'event', 'contact'));
    }
}
