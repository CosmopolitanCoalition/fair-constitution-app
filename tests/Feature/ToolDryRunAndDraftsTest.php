<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\ToolDrafts;
use App\Services\Assistant\ToolDryRun;
use App\Services\Assistant\VoiceCommands;
use App\Services\Node\NodeChoices;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Work row W-0525 - the tool registry, the dry run and the drafted tools.
 *
 * The tools page and the registry call of an automation workflow read one list (ToolCatalog).
 * A switch of the owner saves and shows in both. A dry run from the page runs a reading tool and
 * never runs a changing tool. A drafted tool is inactive and is published only after its owner
 * approves the request on their own approval card.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class ToolDryRunAndDraftsTest extends TestCase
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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_15_160000_create_routines', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_23_150000_routine_steps_call_tools', '2027_01_28_120000_create_assistant_tool_drafts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The headers of an automation that holds a key of the person with these scopes. */
    private function key(User $u, array $scopes): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 'workflow', $scopes)['key'], 'Accept' => 'application/json'];
    }

    /** Makes a routine through the page's own route. Returns its id. */
    private function routine(User $u, string $name, string $says): string
    {
        $this->actingAs($u)->postJson('/workspace/routines', ['name' => $name, 'steps' => [['kind' => 'say', 'text' => $says]]])->assertOk();

        return (string) DB::table('routines')->where('user_id', $u->id)->where('name', $name)->value('id');
    }

    /** The person says words to the assistant. Null when the words start nothing. */
    private function say(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    private function dry(User $u, string $tool, array $values = []): array
    {
        return $this->actingAs($u)->postJson('/settings/tools/dry', ['id' => $tool, 'values' => $values])->assertOk()->json('dry');
    }

    /** The state of one drafted tool as the page lists it. */
    private function stateOf(User $u, string $draftId): ?string
    {
        return collect($this->actingAs($u)->getJson('/settings/tools/list')->assertOk()->json('drafts'))->firstWhere('id', $draftId)['state'] ?? null;
    }

    public function test_the_page_and_the_registry_call_of_a_workflow_read_one_list_and_a_switch_of_the_owner_saves_in_both(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $catalog = array_column(ToolCatalog::all(), 'id');

        // The page.
        $page = [];
        $this->actingAs($ann)->get('/settings/tools')->assertOk()->assertInertia(function (Assert $p) use (&$page) {
            $page = $p->toArray()['props'];

            return $p->component('Personal/AssistantTools')->has('drafts', 0)->has('draft_routines', 0);
        });
        $this->assertSame($catalog, array_column($page['tools'], 'id'), 'The page lists the registry, in its order.');

        // The registry call. It needs a key of the person with the chat scope.
        $this->getJson('/api/v1/assistant/tool-catalog')->assertUnauthorized();
        $this->getJson('/api/v1/assistant/tool-catalog', $this->key($ann, ['tasks:read']))->assertForbidden();
        $key = $this->key($ann, ['assistant:chat']);
        $api = $this->getJson('/api/v1/assistant/tool-catalog', $key)->assertOk()->json('data');
        $this->assertSame($catalog, array_column($api['tools'], 'id'), 'The workflow reads the same registry.');
        $this->assertSame(array_keys(ToolCatalog::TOOLKITS), array_column($api['toolkits'], 'id'));
        foreach (['name', 'does', 'reads', 'writes', 'class', 'needs_approval', 'status', 'phrases', 'on'] as $field) {
            $this->assertSame(array_column($page['tools'], $field, 'id'), array_column($api['tools'], $field, 'id'), "The two lists agree on: {$field}.");
        }
        $this->assertTrue(collect($api['tools'])->firstWhere('id', 'agenda')['on']);

        // The owner switches a tool off, then a toolkit. Each switch saves and both lists show it.
        $this->actingAs($ann)->postJson('/settings/tools/switch', ['scope' => 'me', 'kind' => 'tool', 'id' => 'agenda', 'on' => false])->assertOk();
        $this->actingAs($ann)->postJson('/settings/tools/switch', ['scope' => 'me', 'kind' => 'toolkit', 'id' => 'tasks', 'on' => false])->assertOk();
        $saved = collect($this->actingAs($ann)->getJson('/settings/tools/list')->assertOk()->json('tools'))->keyBy('id');
        $api = collect($this->getJson('/api/v1/assistant/tool-catalog', $key)->assertOk()->json('data.tools'))->keyBy('id');
        foreach (['agenda' => false, 'tasks' => false, 'contacts' => true] as $tool => $on) {
            $this->assertSame($on, $saved[$tool]['on'], $tool);
            $this->assertSame($on, $api[$tool]['on'], $tool);
        }
        // The switch is of its owner alone. Another person still has the tool.
        $this->assertTrue(collect($this->getJson('/api/v1/assistant/tool-catalog', $this->key($bo, ['assistant:chat']))->json('data.tools'))->firstWhere('id', 'agenda')['on']);
        // Switched on again, it is on in both.
        $this->actingAs($ann)->postJson('/settings/tools/switch', ['scope' => 'me', 'kind' => 'tool', 'id' => 'agenda', 'on' => true])->assertOk();
        $this->assertTrue(collect($this->getJson('/api/v1/assistant/tool-catalog', $key)->json('data.tools'))->firstWhere('id', 'agenda')['on']);
    }

    public function test_a_dry_run_from_the_page_runs_a_reading_tool_and_never_runs_a_changing_tool(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $ann = $this->person('ann@example.test');
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $ann->id, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'calendar_id' => $cal, 'title' => 'Lunch',
            'starts_at' => '2027-03-01 12:00:00', 'ends_at' => '2027-03-01 13:00:00', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);

        // The page gives each tool the values its dry run takes.
        $tools = collect($this->actingAs($ann)->getJson('/settings/tools/list')->assertOk()->json('tools'))->keyBy('id');
        $this->assertSame('days', $tools['agenda']['args'][0]['name']);
        $this->assertSame(['action', 'title'], array_column($tools['tasks']['args'], 'name'));

        // A reading tool runs, and the page shows its answer.
        $read = $this->dry($ann, 'agenda', ['days' => 1]);
        $this->assertSame(['agenda', 'ran', false], [$read['tool'], $read['outcome'], $read['asks_first']]);
        $this->assertStringContainsString('Lunch', $read['said']);
        // The reading action of a changing tool runs too.
        $this->assertSame('ran', $this->dry($ann, 'tasks', ['action' => 'list'])['outcome']);

        // A changing tool is not run. Nothing is added and no approval card is filed.
        $change = $this->dry($ann, 'tasks', ['action' => 'add', 'title' => 'Buy milk']);
        $this->assertSame('would_change', $change['outcome']);
        $this->assertSame(['action' => 'add', 'title' => 'Buy milk'], $change['values']);
        $this->assertSame((string) ToolCatalog::find('tasks')['writes'], $change['said']);
        // A tool the person has no right to use now would not run, for the reason a real call gives.
        $noRight = $this->dry($ann, 'schedule', ['title' => 'Dentist', 'starts_at' => '2027-03-02 12:00']);
        $this->assertSame('refused', $noRight['outcome']);
        $this->assertStringStartsWith('missing-right', (string) $noRight['reason']);
        // The person lets the assistant book on their calendar. A tool that asks first says so. It is not run and files no card.
        app(NodeChoices::class)->put((string) $ann->id, 'stores', ['stores' => ['calendar' => ['assistant' => ['read', 'write']]]]);
        $book = $this->dry($ann, 'schedule', ['title' => 'Dentist', 'starts_at' => '2027-03-02 12:00']);
        $this->assertSame(['would_change', true], [$book['outcome'], $book['asks_first']]);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame(1, DB::table('personal_events')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());

        // A value that is missing or wrong is said, as a real call says it.
        $this->assertSame('incomplete', $this->dry($ann, 'tasks', ['action' => 'add'])['outcome']);
        $this->assertSame('incomplete', $this->dry($ann, 'schedule', ['title' => 'Dentist'])['outcome']);

        // A tool the owner switched off would not run. The dry run records no refusal.
        $this->actingAs($ann)->postJson('/settings/tools/switch', ['scope' => 'me', 'kind' => 'tool', 'id' => 'agenda', 'on' => false])->assertOk();
        $off = $this->dry($ann, 'agenda', ['days' => 1]);
        $this->assertSame(['refused', 'switched-off', 'You switched that tool off.'], [$off['outcome'], $off['reason'], $off['said']]);
        $this->assertSame(0, DB::table('assistant_refusals')->count());

        // Every outcome the service can give is one the page has words for.
        $en = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        foreach (ToolDryRun::OUTCOMES as $outcome) {
            $this->assertArrayHasKey('tdr_out_'.$outcome, $en);
        }
        // A tool that is not in the registry has no dry run. A guest has none.
        $this->actingAs($ann)->postJson('/settings/tools/dry', ['id' => 'no_such_tool'])->assertNotFound();
        auth()->logout();
        $this->postJson('/settings/tools/dry', ['id' => 'agenda'])->assertUnauthorized();
    }

    public function test_a_drafted_tool_is_inactive_and_is_published_only_after_its_owner_approves(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $routine = $this->routine($ann, 'Leaving', 'Lights off and doors locked');
        $theirs = $this->routine($bo, 'Their routine', 'Hello from Bo');
        $body = ['name' => 'Leave the house', 'does' => 'Runs my leaving routine.', 'routine_id' => $routine, 'phrases' => ['I am leaving now!', 'Time to go']];

        // A draft names a routine of its own owner, and phrases of two words or more.
        $this->actingAs($ann)->postJson('/settings/tools/drafts', ['routine_id' => $theirs] + $body)->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/tools/drafts', ['phrases' => ['go']] + $body)->assertStatus(422);
        $this->assertSame(0, DB::table('assistant_tool_drafts')->count());

        // The draft appears on the page, inactive. Its words start nothing and no card is filed.
        $id = (string) $this->actingAs($ann)->postJson('/settings/tools/drafts', $body)->assertOk()->json('drafted');
        $listed = collect($this->actingAs($ann)->getJson('/settings/tools/list')->json('drafts'))->firstWhere('id', $id);
        $this->assertSame(['inactive', false, 'Leaving', ['i am leaving now', 'time to go'], 'person'], [$listed['state'], $listed['active'], $listed['routine'], $listed['phrases'], $listed['drafted_by']]);
        $this->assertNull($this->say($ann, 'I am leaving now'));
        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('routine_runs')->count());
        // Two drafts of one person never share a phrase.
        $this->actingAs($ann)->postJson('/settings/tools/drafts', ['name' => 'Second'] + $body)->assertStatus(422);

        // Another person does not see it and cannot ask to publish it or remove it.
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/tools/list')->json('drafts'));
        $this->actingAs($bo)->postJson("/settings/tools/drafts/$id/publish")->assertNotFound();
        $this->actingAs($bo)->deleteJson("/settings/tools/drafts/$id")->assertNotFound();

        // The owner asks to publish. A card waits. The tool is still inactive.
        $card = (string) $this->actingAs($ann)->postJson("/settings/tools/drafts/$id/publish")->assertOk()->json('approval');
        $row = DB::table('assistant_approvals')->where('id', $card)->first();
        $this->assertSame([(string) $ann->id, 'pending', ToolDrafts::CARD_KIND, 'Publish the tool: Leave the house'], [(string) $row->user_id, $row->status, $row->kind, $row->title]);
        foreach (['It starts your routine: Leaving', 'Phrases: i am leaving now, time to go', 'Drafted by you.'] as $line) {
            $this->assertStringContainsString($line, (string) $row->detail);
        }
        $this->assertSame('waiting', $this->stateOf($ann, $id));
        $this->assertNull($this->say($ann, 'Time to go'));
        // A second ask keeps the one card.
        $this->assertSame($card, (string) $this->actingAs($ann)->postJson("/settings/tools/drafts/$id/publish")->assertOk()->json('approval'));
        $this->assertSame(1, DB::table('assistant_approvals')->count());
        // Another person cannot decide the card of the owner.
        $this->actingAs($bo)->postJson('/workspace/overlay/decide', ['id' => $card, 'approve' => true])->assertStatus(409);
        $this->assertSame('waiting', $this->stateOf($ann, $id));

        // The owner refuses. The tool stays inactive.
        $this->actingAs($ann)->postJson('/workspace/overlay/decide', ['id' => $card, 'approve' => false])->assertOk();
        $this->assertSame('inactive', $this->stateOf($ann, $id));
        $this->assertNull($this->say($ann, 'Time to go'));

        // A request that runs out publishes nothing.
        $late = (string) $this->actingAs($ann)->postJson("/settings/tools/drafts/$id/publish")->assertOk()->json('approval');
        $this->assertNotSame($card, $late);
        $this->travel(ToolDrafts::CARD_MINUTES + 1)->minutes();
        $this->assertSame('inactive', $this->stateOf($ann, $id));
        $this->assertNull($this->say($ann, 'Time to go'));

        // The owner asks again and approves on their own card. Now the tool is active and its words start the routine.
        $yes = (string) $this->actingAs($ann)->postJson("/settings/tools/drafts/$id/publish")->assertOk()->json('approval');
        $this->actingAs($ann)->postJson('/workspace/overlay/decide', ['id' => $yes, 'approve' => true])->assertOk();
        $this->assertSame('active', $this->stateOf($ann, $id));
        $this->assertSame(ToolDrafts::PUBLISHED, DB::table('assistant_tool_drafts')->where('id', $id)->value('status'));
        $this->assertStringContainsString('Lights off and doors locked', (string) $this->say($ann, 'Time to go.'));
        $this->assertStringContainsString('Lights off and doors locked', (string) $this->say($ann, 'I am leaving now'));
        $this->assertSame(2, DB::table('routine_runs')->where('routine_id', $routine)->where('user_id', $ann->id)->where('via', 'voice')->count());
        // The words of the owner's tool start nothing for another person.
        $this->assertNull($this->say($bo, 'Time to go'));

        // The owner withdraws it. It is inactive again.
        $this->actingAs($ann)->deleteJson("/settings/tools/drafts/$id")->assertOk();
        $this->assertSame('withdrawn', $this->stateOf($ann, $id));
        $this->assertNull($this->say($ann, 'Time to go'));
        $this->assertSame(2, DB::table('routine_runs')->count());
    }

    public function test_a_workflow_drafts_a_tool_with_a_key_and_only_the_owner_on_their_own_card_publishes_it(): void
    {
        $ann = $this->person('ann@example.test');
        $routine = $this->routine($ann, 'Evening', 'Good evening');
        $body = ['name' => 'Evening tool', 'does' => 'Runs the evening routine.', 'routine_id' => $routine, 'phrases' => ['start the evening']];

        // A key without the scope to request an approval drafts nothing.
        $this->postJson('/api/v1/assistant/tool-catalog/drafts', $body, $this->key($ann, ['assistant:chat']))->assertForbidden();
        $this->assertSame(0, DB::table('assistant_tool_drafts')->count());

        $made = $this->postJson('/api/v1/assistant/tool-catalog/drafts', $body, $this->key($ann, ['approvals:request']))->assertCreated()->json('data');
        $this->assertSame(['waiting', false], [$made['state'], $made['active']]);
        $card = DB::table('assistant_approvals')->where('id', $made['approval_id'])->first();
        $this->assertSame(['pending', ToolDrafts::CARD_KIND], [$card->status, $card->kind]);
        $this->assertNotNull($card->api_key_id, 'The card names the key that asked.');
        $this->assertStringContainsString('Drafted by an automation that holds one of your keys.', (string) $card->detail);

        // The registry lists the draft as inactive, and its words start nothing.
        $read = $this->key($ann, ['assistant:chat']);
        $draft = fn () => collect($this->getJson('/api/v1/assistant/tool-catalog', $read)->assertOk()->json('data.drafts'))->firstWhere('id', $made['id']);
        $this->assertSame(['waiting', false], [$draft()['state'], $draft()['active']]);
        $this->assertNull($this->say($ann, 'Start the evening'));
        // The catalog of built tools is not changed by a draft.
        $this->assertNull(ToolCatalog::find($made['id']));
        $this->assertSame('automation', collect($this->actingAs($ann)->getJson('/settings/tools/list')->json('drafts'))->firstWhere('id', $made['id'])['drafted_by']);
        auth()->logout();

        // A key decides no card: the API has no route that approves. The owner approves on their own screen.
        $this->postJson('/workspace/overlay/decide', ['id' => $made['approval_id'], 'approve' => true], $this->key($ann, ['approvals:request', 'assistant:chat']))->assertUnauthorized();
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $card->id)->value('status'));
        $this->actingAs($ann)->postJson('/workspace/overlay/decide', ['id' => $made['approval_id'], 'approve' => true])->assertOk();
        $this->assertSame(['active', true], [$draft()['state'], $draft()['active']]);
        $this->assertStringContainsString('Good evening', (string) $this->say($ann, 'Start the evening'));

        // A routine that is removed takes its tool with it: the words start nothing.
        $this->actingAs($ann)->deleteJson("/workspace/routines/$routine")->assertOk();
        $this->assertNull($this->say($ann, 'Start the evening'));
    }
}
