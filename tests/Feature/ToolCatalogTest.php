<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Household\Households;
use App\Support\NodeCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0525 - the tool catalog owns the tool list and the switches. The node comes first, then the
 * household, then the person. A tool that is switched off is not offered for a turn and is refused
 * when it is called. Runs on the sqlite fixture connection with a minimal users table.
 */
class ToolCatalogTest extends TestCase
{
    /** The tool names the last model request offered. */
    private array $seen = [];

    /** A tool the pretend model calls once, or null when it only answers. */
    private ?string $call = null;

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
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_120000_create_assistant_tool_switches'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The page renders its full HTML view here. A checkout with no built assets (public/build is not in git) has no Vite manifest.
        $this->withoutVite();

        // A pretend model. It records the tools it was offered. It calls one tool when the test names one.
        config(['assistant.endpoint' => 'http://model.example.test/v1', 'assistant.model' => 'test-model', 'assistant.api_key' => 'test']);
        Http::fake(function ($request) {
            $data = $request->data();
            $this->seen = array_map(fn ($t) => $t['function']['name'], $data['tools'] ?? []);
            $answered = collect($data['messages'] ?? [])->contains(fn ($m) => ($m['role'] ?? '') === 'tool');
            if ($this->call !== null && ! $answered) {
                return Http::response(['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => $this->call, 'arguments' => '{}']]]]]]]);
            }

            return Http::response(['choices' => [['message' => ['content' => 'ok']]]]);
        });
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The household $head leads, with $member in it as an adult. Returns the household id. */
    private function household(User $head, User $member): string
    {
        $hid = (string) app(Households::class)->home((string) $head->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $member->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $hid;
    }

    /** The tool names one turn offers the model. $chat carries a display or guest household when the turn is on a shared display. */
    private function offered(User $u, array $chat = []): array
    {
        $this->seen = [];
        $this->call = null;
        app(AssistantService::class)->reply((string) $u->id, 'hello', [], $chat);

        return $this->seen;
    }

    /** The pretend model calls one tool. Returns the reason the assistant refused it, or null when it ran. */
    private function called(User $u, string $tool, array $chat = []): ?string
    {
        $this->call = $tool;
        $reply = app(AssistantService::class)->reply((string) $u->id, 'hello', [], $chat);
        $this->call = null;

        return $reply['denied'];
    }

    private function flip(User $u, array $body)
    {
        return $this->actingAs($u)->postJson('/settings/tools/switch', $body);
    }

    public function test_the_catalog_and_the_handlers_agree(): void
    {
        $claimed = ToolCatalog::claimedBuilt();
        $handlers = AssistantTools::handlers();
        sort($claimed);
        sort($handlers);
        $this->assertSame($handlers, $claimed, 'Every tool with a handler is in the catalog as built or partial, and no other tool is.');

        $ids = [];
        foreach (ToolCatalog::all() as $tool) {
            $ids[] = $tool['id'];
            $this->assertArrayHasKey($tool['toolkit'], ToolCatalog::TOOLKITS, $tool['id']);
            $this->assertContains($tool['kit'], ['individual', 'household', 'organization', 'community'], $tool['id']);
            $this->assertContains($tool['status'], ['built', 'partial', 'not_built'], $tool['id']);
            $this->assertSame(AssistantTools::has($tool['id']), $tool['status'] !== 'not_built', $tool['id']);
            $this->assertSame($tool['class'] === 'A', $tool['needs_approval'], $tool['id']);
            foreach (['name', 'does', 'reads', 'writes'] as $words) {
                $this->assertNotSame('', trim($tool[$words]), "{$tool['id']} needs {$words} in plain words.");
            }
        }
        $this->assertSame($ids, array_unique($ids), 'A tool id is listed once.');
        // The older node pages read the same list.
        $this->assertSame($ids, array_column(NodeCatalog::assistantTools(), 'id'));
        // Every toolkit holds a tool.
        $this->assertSame([], array_values(array_diff(array_keys(ToolCatalog::TOOLKITS), array_column(ToolCatalog::all(), 'toolkit'))));
    }

    public function test_a_tool_a_person_switched_off_is_absent_from_the_turn_and_refused_when_called(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $this->assertContains('agenda', $this->offered($a));
        $this->assertContains('tasks', $this->offered($a));
        $this->assertNull($this->called($a, 'agenda'));

        $this->flip($a, ['scope' => 'me', 'kind' => 'tool', 'id' => 'agenda', 'on' => false])->assertOk()
            ->assertJsonPath('tools.0.id', 'agenda')->assertJsonPath('tools.0.mine_off', true)->assertJsonPath('tools.0.on', false);
        $this->assertNotContains('agenda', $this->offered($a));
        $this->assertContains('tasks', $this->offered($a));
        $this->assertSame('switched-off', $this->called($a, 'agenda'));
        // The switch is the person's own. Another person keeps the tool.
        $this->assertContains('agenda', $this->offered($b));

        // A whole toolkit switches as one.
        $this->flip($a, ['scope' => 'me', 'kind' => 'toolkit', 'id' => 'tasks', 'on' => false])->assertOk();
        $this->assertNotContains('tasks', $this->offered($a));
        $this->assertSame('switched-off', $this->called($a, 'tasks'));
        $this->assertFalse(app(AssistantAccess::class)->decide((string) $a->id, 'tasks')['allowed']);

        // Switched on again, both come back.
        $this->flip($a, ['scope' => 'me', 'kind' => 'toolkit', 'id' => 'tasks', 'on' => true])->assertOk();
        $this->flip($a, ['scope' => 'me', 'kind' => 'tool', 'id' => 'agenda', 'on' => true])->assertOk();
        $offered = $this->offered($a);
        $this->assertContains('agenda', $offered);
        $this->assertContains('tasks', $offered);

        // A tool with no handler is never offered, and an unknown id is refused.
        // Work row W-0915 built the texts tool; the provider admin tool still has no handler.
        $this->assertNotContains('admin', $offered);
        $this->assertSame('not-built', $this->called($a, 'admin'));
        $this->flip($a, ['scope' => 'me', 'kind' => 'tool', 'id' => 'nope', 'on' => false])->assertStatus(422);
        $this->flip($a, ['scope' => 'me', 'kind' => 'toolkit', 'id' => 'nope', 'on' => false])->assertStatus(422);
    }

    public function test_the_node_comes_before_the_household_and_the_household_before_the_person(): void
    {
        $op = $this->person('op@example.test', true);
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $hid = $this->household($a, $b);
        $access = fn () => app(AssistantAccess::class);

        // Only the operator sets the node's limits.
        $this->flip($a, ['scope' => 'node', 'kind' => 'tool', 'id' => 'contacts', 'on' => false])->assertForbidden();
        $this->assertContains('contacts', $this->offered($b));
        $this->flip($op, ['scope' => 'node', 'kind' => 'tool', 'id' => 'contacts', 'on' => false])->assertOk();

        // A tool the node forbids is gone for everyone, and nobody switches it on for themselves.
        $this->assertNotContains('contacts', $this->offered($b));
        $this->assertSame('node-forbids', $this->called($b, 'contacts'));
        $this->assertSame('node-forbids', $access()->decide((string) $b->id, 'contacts')['reason']);
        $this->flip($b, ['scope' => 'me', 'kind' => 'tool', 'id' => 'contacts', 'on' => true])->assertStatus(422);
        $this->flip($a, ['scope' => 'household', 'household_id' => $hid, 'kind' => 'tool', 'id' => 'contacts', 'on' => true])->assertStatus(422);
        $row = collect($this->actingAs($b)->getJson('/settings/tools/list')->assertOk()->json('tools'))->firstWhere('id', 'contacts');
        $this->assertTrue($row['node_off']);
        $this->assertFalse($row['on']);

        // Only the head sets the household's switches. They apply on the household's shared display.
        $this->flip($b, ['scope' => 'household', 'household_id' => $hid, 'kind' => 'tool', 'id' => 'agenda', 'on' => false])->assertForbidden();
        $this->flip($a, ['scope' => 'household', 'household_id' => $hid, 'kind' => 'tool', 'id' => 'agenda', 'on' => false])->assertOk()
            ->assertJsonPath('households.0.tools_off', ['agenda']);
        // Bo left the tool on for himself. On his own device it runs. On the shared display the household wins.
        $this->assertContains('agenda', $this->offered($b));
        $this->assertNotContains('agenda', $this->offered($b, ['display_household' => $hid]));
        $this->assertSame('household-off', $this->called($b, 'agenda', ['display_household' => $hid]));
        $this->assertSame('household-off', $access()->decide((string) $b->id, 'agenda', $hid)['reason']);
        $this->assertTrue($access()->decide((string) $b->id, 'agenda')['allowed']);

        // A guest on that display gets the guest tools the household left on, and is refused the other.
        $this->assertSame(['tasks', 'journal'], $this->offered($a, ['guest_household' => $hid]));
        $this->assertSame('household-off', $this->called($a, 'agenda', ['guest_household' => $hid]));

        // A person's own switch narrows only their own assistant, on any device.
        $this->flip($b, ['scope' => 'me', 'kind' => 'tool', 'id' => 'journal', 'on' => false])->assertOk();
        $this->assertNotContains('journal', $this->offered($b));
        $this->assertNotContains('journal', $this->offered($b, ['display_household' => $hid]));
        $this->assertContains('journal', $this->offered($a, ['display_household' => $hid]));

        // The node forbids a whole toolkit. The household and the person cannot bring it back.
        $this->flip($op, ['scope' => 'node', 'kind' => 'toolkit', 'id' => 'calendar', 'on' => false])->assertOk();
        $this->assertSame('node-forbids', $access()->decide((string) $b->id, 'agenda')['reason']);
        $this->assertNotContains('agenda', $this->offered($b));
        $this->flip($b, ['scope' => 'me', 'kind' => 'toolkit', 'id' => 'calendar', 'on' => true])->assertStatus(422);
        $this->flip($a, ['scope' => 'household', 'household_id' => $hid, 'kind' => 'tool', 'id' => 'agenda', 'on' => true])->assertStatus(422);

        // The operator lifts both limits. The household switch still holds on the display.
        $this->flip($op, ['scope' => 'node', 'kind' => 'toolkit', 'id' => 'calendar', 'on' => true])->assertOk();
        $this->flip($op, ['scope' => 'node', 'kind' => 'tool', 'id' => 'contacts', 'on' => true])->assertOk();
        $this->assertContains('contacts', $this->offered($b));
        $this->assertContains('agenda', $this->offered($b));
        $this->assertNotContains('agenda', $this->offered($b, ['display_household' => $hid]));
        $this->assertSame(1, DB::table('assistant_tool_switches')->count(), 'Only the household row is left.');
    }

    public function test_everyone_reads_the_page_and_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/settings/tools')->assertRedirect();
        $this->postJson('/settings/tools/switch', ['scope' => 'me', 'kind' => 'tool', 'id' => 'agenda', 'on' => false])->assertUnauthorized();

        $a = $this->person('ann@example.test');
        $this->actingAs($a)->get('/settings/tools')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/AssistantTools')
            ->has('tools', count(ToolCatalog::all()))->has('toolkits', count(ToolCatalog::TOOLKITS))
            ->where('can_node', false)->has('households', 0)
            ->where('tools.0.reads', fn ($v) => is_string($v) && $v !== ''));

        // The head of a household sees the household part. The operator sees the node part.
        app(Households::class)->home((string) $a->id);
        $this->actingAs($a)->getJson('/settings/tools/list')->assertOk()->assertJsonCount(1, 'households');
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->getJson('/settings/tools/list')->assertOk()->assertJsonPath('can_node', true);
    }
}
