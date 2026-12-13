<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A shared household display: the person picker, unlock by display PIN, guest mode, and each
 * person's own tabs and settings. Runs on the sqlite fixture connection with a minimal users table.
 */
class SharedDisplayTest extends TestCase
{
    private const CHAT = 'private:aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined as an adult. Returns the household id. */
    private function pair(User $a, User $b): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    /** The display of $a: a kiosk session signed in as $a. */
    private function display(User $a): void
    {
        $this->actingAs($a)->withSession(['kiosk' => true, 'jarvis_shell' => true]);
    }

    public function test_a_member_takes_over_the_display_with_their_pin(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $this->pair($a, $b);

        // Bo sets a PIN on his own sign-in. It needs his password, 4 to 8 digits, and is not trivial.
        $this->actingAs($b)->putJson('/display/pin', ['pin' => '4071', 'password' => 'wrong'])->assertStatus(422);
        $this->actingAs($b)->putJson('/display/pin', ['pin' => '12', 'password' => 'pw'])->assertStatus(422);
        $this->actingAs($b)->putJson('/display/pin', ['pin' => '1111', 'password' => 'pw'])->assertStatus(422);
        $this->actingAs($b)->putJson('/display/pin', ['pin' => '4071', 'password' => 'pw'])->assertOk()->assertJsonPath('set', true);
        $stored = (string) DB::table('display_pins')->where('user_id', $b->id)->value('pin_hash');
        $this->assertNotSame('4071', $stored);
        $this->assertTrue(Hash::check('4071', $stored));
        app(SharedDisplay::class)->setPin($c->id, '5280');

        // A session that is not a shared display cannot switch people.
        $this->actingAs($a)->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertStatus(403);
        $this->assertAuthenticatedAs($a);

        $this->display($a);
        $view = $this->getJson('/display/people')->assertOk()->json();
        $this->assertEquals(['Ann' => false, 'Bo' => true], array_column($view['people'], 'has_pin', 'name'));
        $this->assertArrayNotHasKey('email', $view['people'][0]);
        $this->assertSame($a->id, $view['me']);

        // A person outside the household cannot take the display, even with their own right PIN.
        $this->postJson('/display/unlock', ['user_id' => $c->id, 'pin' => '5280'])->assertNotFound();
        // A member with no PIN cannot be opened by PIN.
        $this->postJson('/display/unlock', ['user_id' => $a->id, 'pin' => '4071'])->assertStatus(422);

        $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertOk()->assertJsonPath('redirect', '/workspace');
        $this->assertAuthenticatedAs($b);
        $this->assertTrue(session('kiosk'), 'The display stays a display.');
        $this->assertSame('pin', session('display.opened_by'));
        $this->assertNull(session('jarvis_shell'), 'Nothing of the session before is kept.');
        $this->assertSame($b->id, $this->getJson('/display/people')->assertOk()->json('me'));

        // A display opened with a PIN cannot change the PIN, keys or sign-in settings.
        $this->putJson('/display/pin', ['pin' => '8642', 'password' => 'pw'])->assertStatus(403);
        $this->postJson('/connections/keys', ['name' => 'x', 'scopes' => ['tasks:read']])->assertStatus(403);
        $this->assertTrue(app(SharedDisplay::class)->checkPin($b->id, '4071'));
    }

    public function test_a_wrong_pin_is_throttled(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $this->pair($a, $b);
        app(SharedDisplay::class)->setPin($b->id, '4071');
        $this->display($a);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '9999'])->assertStatus(422);
        }
        // After five wrong tries, even the right PIN waits.
        $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertStatus(429)->assertJsonStructure(['message', 'retry_after']);
        $this->assertAuthenticatedAs($a);
        $this->assertNull(session('display.opened_by'));
    }

    public function test_a_guest_reads_what_is_shared_and_writes_nothing(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->assertNull(app(Households::class)->addSpace($a->id, $hid, 'tasks', 'Chores'));
        $list = DB::table('task_projects')->where('household_id', $hid)->value('id');
        $row = fn (array $more) => $more + ['id' => (string) Str::uuid(), 'user_id' => $a->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('personal_tasks')->insert($row(['title' => 'Bins', 'status' => 'open', 'priority' => 3, 'project_id' => $list]));
        DB::table('personal_tasks')->insert($row(['title' => 'Mine', 'status' => 'open', 'priority' => 3]));
        DB::table('personal_notes')->insert($row(['body' => 'Wi-Fi name is on the fridge', 'household_id' => $hid]));
        DB::table('personal_notes')->insert($row(['body' => 'Private note']));

        $this->display($a);
        $this->putJson('/messenger/state', ['open' => [self::CHAT]])->assertOk();
        $dock = DB::table('dock_states')->where('user_id', $a->id)->value('state');

        // Guest mode needs a member who can unlock the display afterwards.
        $this->postJson('/display/guest')->assertStatus(422);
        app(SharedDisplay::class)->setPin($b->id, '4071');
        $this->postJson('/display/guest')->assertOk()->assertJsonPath('redirect', '/display/guest');
        $this->assertSame('guest', session('display.mode'));

        // The guest reads the shared items and none of Ann's own.
        $data = $this->getJson('/display/guest/data')->assertOk()->json();
        $this->assertSame(['Bins'], array_column($data['tasks'], 'title'));
        $this->assertSame(['Wi-Fi name is on the fridge'], array_column($data['notes'], 'body'));
        $this->getJson('/workspace/api/tasks')->assertStatus(403);
        $this->get('/workspace')->assertRedirect('/display/guest');

        // The guest cannot write a task, a note, a dock state, a conversation or a setting.
        $this->postJson('/workspace/api/tasks', ['title' => 'From the guest'])->assertStatus(403);
        $this->postJson('/workspace/api/notes', ['body' => 'From the guest'])->assertStatus(403);
        $this->putJson('/messenger/state', ['open' => []])->assertStatus(403);
        $this->postJson('/workspace/api/conversations', [])->assertStatus(403);
        $this->putJson('/node/choices/voice', ['short' => true])->assertStatus(403);
        $this->putJson('/display/pin', ['pin' => '8642', 'password' => 'pw'])->assertStatus(403);

        // The assistant refuses the tools that write, and the tools that read a member's own data.
        $say = fn (string $m) => $this->postJson('/node/assistant/chat', ['message' => $m, 'screen' => ['path' => '/workspace/tasks']])->assertOk()->json();
        $this->assertSame('guest-read-only', $say('add a task buy milk')['denied']);
        $this->assertSame('guest-read-only', $say('take a note the gate code is 1')['denied']);
        $this->assertSame('guest-not-shared', $say('summarize my inbox')['denied']);
        $this->assertNull($say('add milk')['tool'], 'A guest has no screen context.');
        $tasks = $say('show the tasks');
        $this->assertStringContainsString('Bins', $tasks['text']);
        $this->assertStringNotContainsString('Mine', $tasks['text']);

        // Nothing the guest did is stored.
        $this->assertSame(['Bins', 'Mine'], DB::table('personal_tasks')->orderBy('title')->pluck('title')->all());
        $this->assertSame(2, DB::table('personal_notes')->count());
        $this->assertSame(0, DB::table('assistant_conversations')->count());
        $this->assertSame(0, DB::table('assistant_messages')->count());
        $this->assertSame(0, DB::table('node_choices')->count());
        $this->assertSame($dock, DB::table('dock_states')->where('user_id', $a->id)->value('state'));
        $this->assertSame(1, DB::table('dock_states')->count());

        // Leaving guest mode goes back to the picker. The guest state is gone and the display is locked.
        $this->postJson('/display/guest/leave')->assertOk()->assertJsonPath('redirect', '/display');
        $this->assertSame('locked', session('display.mode'));
        $this->getJson('/display/guest/data')->assertStatus(403);
        $this->getJson('/workspace/api/tasks')->assertStatus(403);
        $this->postJson('/node/assistant/chat', ['message' => 'show the tasks'])->assertStatus(403);
        $this->get('/workspace')->assertRedirect('/display');
        $this->assertSame('', $this->getJson('/display/people')->assertOk()->json('me'));

        // A member unlocks it and has their own full session again.
        $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertOk();
        $this->assertAuthenticatedAs($b);
        $this->assertNull(session('display.mode'));
        $this->assertSame(['Bins'], array_column($this->getJson('/workspace/api/tasks')->assertOk()->json('data'), 'title'));
    }

    public function test_each_person_has_their_own_tabs_and_settings_on_the_same_display(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $this->pair($a, $b);
        app(SharedDisplay::class)->setPin($a->id, '2580');
        app(SharedDisplay::class)->setPin($b->id, '4071');

        $this->display($a);
        $this->putJson('/messenger/state', ['open' => [self::CHAT], 'active' => self::CHAT])->assertOk();
        $this->putJson('/node/choices/voice', ['short' => true, 'read_aloud' => false])->assertOk();

        // Bo takes the display. He starts with his own empty tabs and settings.
        $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertOk();
        $this->assertSame([], $this->getJson('/messenger/state')->assertOk()->json('state.open'));
        $this->assertSame([], $this->getJson('/node/choices')->assertOk()->json());
        $this->putJson('/node/choices/voice', ['short' => false, 'read_aloud' => true])->assertOk();

        // Ann comes back to hers, unchanged.
        $this->postJson('/display/unlock', ['user_id' => $a->id, 'pin' => '2580'])->assertOk();
        $this->assertAuthenticatedAs($a);
        $this->assertSame([self::CHAT], $this->getJson('/messenger/state')->assertOk()->json('state.open'));
        $this->assertSame(['short' => true, 'read_aloud' => false], $this->getJson('/node/choices')->assertOk()->json('voice'));
        // One row per person in each store.
        $this->assertEqualsCanonicalizing([$a->id, $b->id], DB::table('dock_states')->pluck('user_id')->all());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], DB::table('node_choices')->where('key', 'voice')->pluck('user_id')->all());
    }
}
