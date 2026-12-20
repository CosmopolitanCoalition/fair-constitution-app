<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Memories;
use App\Services\Assistant\Memory\StoreTurn;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\StorePolicy;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0517 (with W-0531) - the assistant memory store and the stores of other owners.
 *
 * A note kept in a turn in which the assistant read a shared store names that store. The note
 * is shown and used only while the owner's policy lets the person read the store. When the
 * person leaves the household the note is closed: the page shows no text, the assistant does
 * not recall it, and the person can still delete it. The owner's rule for the time after the
 * relationship decides: "keep read" opens it, "sealed" closes it until the owner releases it,
 * the default closes it. A note of the person's own words is never closed.
 *
 * Runs on the sqlite fixture connection with hand-made tables.
 */
class AssistantMemoryStoreTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_100000_create_assistant_memories', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_23_170000_create_store_policies',
            '2026_12_28_130000_assistant_memory_source_turn_and_auto_kinds', '2027_01_25_100000_assistant_memory_store_source_and_removal_mark'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No role is needed for a household store. The role facts read tables this fixture does not have.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : \App\Services\RoleService::derive(authenticated: true, hasActiveClaim: false, hasActiveAssociation: false,
                    hasLegislatureSeat: false, hasOrgAgency: false, hasOrgMembership: false, hasOwnerBoardSeat: false);
            }
        });
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One tool call through the assistant, as the drawer and the voice loop make it. */
    private function ask(string $uid, string $tool, array $args = []): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, $tool, $args, 'router');
    }

    /** A household of $head with one shared note, and $member in it. Returns its id. */
    private function household(User $head, User $member): string
    {
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$member, 'adult']] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $u->id, 'role' => $role,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'household_id' => $h, 'body' => 'The gate code is on the fridge', 'created_at' => now(), 'updated_at' => now()]);

        return $h;
    }

    private function listed(User $u): array
    {
        return collect($this->actingAs($u)->getJson('/settings/memory/list')->assertOk()->json('memories'))->keyBy('id')->all();
    }

    public function test_a_note_from_a_shared_store_closes_when_the_person_loses_the_store_and_follows_the_owner_rule(): void
    {
        $head = $this->person('hana@example.test');
        $ben = $this->person('ben@example.test');
        $h = $this->household($head, $ben);
        $memories = app(Memories::class);
        $policy = app(StorePolicy::class);
        $uid = (string) $ben->id;

        // The store of the notes is the person's own: the assistant reads and writes it for its person.
        $this->assertTrue(app(AssistantAccess::class)->decideStore($uid, 'assistant_memory', 'read')['allowed']);
        $this->assertTrue(app(AssistantAccess::class)->decideStore($uid, 'assistant_memory', 'write')['allowed']);

        // A note in Ben's own words, in a turn that read no shared store. It names no store.
        app(OneConversation::class)->begin($uid, 'Remember that I like oolong tea.', 'text', ['id' => null, 'kind' => 'web']);
        $own = $memories->keep($uid, 'I like oolong tea', null, 'Remember that I like oolong tea.');
        $this->assertNull(DB::table('assistant_memories')->where('id', $own['id'])->value('from_stores'));

        // A new turn. The assistant reads the household notes for Ben, and Ben has it keep a note in that turn.
        app(OneConversation::class)->begin($uid, 'Read the household notes.', 'text', ['id' => null, 'kind' => 'web']);
        $this->assertSame([], app(StoreTurn::class)->marks(), 'a new turn starts with no store read');
        $this->assertStringContainsString('gate code', $this->ask($uid, 'journal', ['action' => 'list'])['text']);
        $this->assertSame([['store' => 'household_notes', 'kind' => 'household', 'id' => $h]], app(StoreTurn::class)->marks());
        $note = $memories->keep($uid, 'The gate code is on the fridge', null, 'Remember that the gate code is on the fridge.');
        $this->assertSame([['store' => 'household_notes', 'kind' => 'household', 'id' => $h]],
            json_decode((string) DB::table('assistant_memories')->where('id', $note['id'])->value('from_stores'), true));
        // A note written on the page has no turn and names no store. The next turn starts clean.
        $typed = $this->actingAs($ben)->postJson('/settings/memory', ['text' => 'The bins go out on Monday'])->assertOk()->json('memories');
        $this->assertNull(DB::table('assistant_memories')->where('id', collect($typed)->firstWhere('text', 'The bins go out on Monday')['id'])->value('from_stores'));
        app(OneConversation::class)->begin($uid, 'Hello.', 'text', ['id' => null, 'kind' => 'web']);
        $this->assertSame([], app(StoreTurn::class)->marks());

        // While Ben is a member the note is open: the page shows it and the assistant recalls it.
        $this->assertSame('The gate code is on the fridge', $this->listed($ben)[$note['id']]['text']);
        $this->assertNull($this->listed($ben)[$note['id']]['closed']);
        $this->assertSame([$note['id']], array_column($memories->recall($uid, 'gate code'), 'id'));
        $this->assertStringContainsString('gate code', $memories->promptBlock($uid, 'what is the gate code'));

        // Ben leaves the household. The default rule is no access: the note is closed.
        DB::table('household_members')->where('user_id', $uid)->update(['status' => 'left', 'updated_at' => now()]);
        $closed = $this->listed($ben)[$note['id']];
        $this->assertSame(['', false, 'lost', null], [$closed['text'], $closed['readable'], $closed['closed'], $closed['said']]);
        $this->assertSame([], $memories->recall($uid, 'gate code'), 'a closed note is not recalled');
        $this->assertSame('', $memories->promptBlock($uid, 'what is the gate code'), 'a closed note joins no prompt');
        $this->assertStringNotContainsString('gate code', (string) app(AssistantService::class)->reply($uid, 'What do you know about the gate code?', [], [])['text']);
        $this->assertSame(['deleted' => [], 'matched' => 0], $memories->forget($uid, 'gate code'));
        // Ben's own notes are open as before.
        $this->assertSame('I like oolong tea', $this->listed($ben)[$own['id']]['text']);
        $this->assertSame([$own['id']], array_column($memories->recall($uid, 'oolong tea'), 'id'));
        // Pinning a closed note opens nothing.
        $this->actingAs($ben)->patchJson("/settings/memory/{$note['id']}", ['pinned' => true])->assertOk();
        $this->assertSame('', $this->listed($ben)[$note['id']]['text']);
        $this->assertSame('', $memories->promptBlock($uid, 'what is the gate code'));

        // The head sets "keep read" for former members: the owner's rule opens the note.
        $this->assertNull($policy->set((string) $head->id, 'household', $h, 'household_notes', 'members', 'read_only'));
        $this->assertSame('The gate code is on the fridge', $this->listed($ben)[$note['id']]['text']);
        $this->assertSame([$note['id']], array_column($memories->recall($uid, 'gate code'), 'id'));

        // The head seals the store: the note is closed until the head releases it.
        $this->assertNull($policy->set((string) $head->id, 'household', $h, 'household_notes', 'members', 'sealed'));
        $sealed = $this->listed($ben)[$note['id']];
        $this->assertSame(['', false, 'sealed'], [$sealed['text'], $sealed['readable'], $sealed['closed']]);
        $this->assertSame([], $memories->recall($uid, 'gate code'));
        $this->assertNull($policy->set((string) $head->id, 'household', $h, 'household_notes', 'members', 'sealed', true));
        $this->assertSame('The gate code is on the fridge', $this->listed($ben)[$note['id']]['text']);

        // Back to the default. The note is closed again. Ben can still delete it: it is his.
        $this->assertNull($policy->set((string) $head->id, 'household', $h, 'household_notes', 'members', 'drop'));
        $this->assertSame('lost', $this->listed($ben)[$note['id']]['closed']);
        $this->actingAs($ben)->deleteJson("/settings/memory/{$note['id']}")->assertOk();
        $this->assertSame(0, DB::table('assistant_memories')->where('id', $note['id'])->count(), 'a note that never left this box is removed as a whole row');
    }

    public function test_new_text_on_a_closed_note_is_the_persons_own_and_another_person_never_sees_the_note(): void
    {
        $head = $this->person('hana@example.test');
        $ben = $this->person('ben@example.test');
        $h = $this->household($head, $ben);
        $memories = app(Memories::class);
        $uid = (string) $ben->id;
        app(OneConversation::class)->begin($uid, 'Read the household notes.', 'text', ['id' => null, 'kind' => 'web']);
        $this->ask($uid, 'journal', ['action' => 'list']);
        $note = $memories->keep($uid, 'The gate code is on the fridge', null, 'Remember that the gate code is on the fridge.');

        // The head never sees Ben's note, open or closed.
        $this->assertSame([], $this->listed($head));
        $this->actingAs($head)->deleteJson("/settings/memory/{$note['id']}")->assertNotFound();

        DB::table('household_members')->where('user_id', $uid)->update(['status' => 'left', 'updated_at' => now()]);
        $this->assertSame('lost', $this->listed($ben)[$note['id']]['closed']);
        // Ben writes new text on the note. The new words are his own. The old text and its source turn are gone.
        $this->actingAs($ben)->patchJson("/settings/memory/{$note['id']}", ['text' => 'Ask Hana for the gate code'])->assertOk();
        $row = DB::table('assistant_memories')->where('id', $note['id'])->first();
        $this->assertNull($row->from_stores);
        $this->assertNull($row->source_turn);
        $this->assertSame('owner', $row->source);
        $after = $this->listed($ben)[$note['id']];
        $this->assertSame(['Ask Hana for the gate code', true, null], [$after['text'], $after['readable'], $after['closed']]);
    }
}
