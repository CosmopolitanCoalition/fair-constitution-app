<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Integrations\Integrations;
use App\Services\Routines\RoutinePipelines;
use App\Services\Routines\Routines;
use App\Support\NodeCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0677 - the pipelines page on a node with no outside workflow program. The page reads the
 * node's own routines, their runs and their step charts. No outside call is sent. An outside
 * program that is connected is a second list, and its fault is not a fault of the page.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class PipelinesPageTest extends TestCase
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
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_15_160000_create_routines', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_23_150000_routine_steps_call_tools', '2027_01_03_100000_routine_flows', '2027_01_03_110000_create_routine_sources'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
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
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make(Str::random(12)), 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A routine of two spoken lines that starts at 06:45 each day. */
    private function routine(User $u, string $name, array $more = []): string
    {
        $saved = app(Routines::class)->store((string) $u->id, null, ['name' => $name, 'steps' => [['kind' => 'say', 'text' => 'Good morning.'], ['kind' => 'say', 'text' => 'That is all.']],
            'run_at' => '06:45', 'days' => [], 'enabled' => true] + $more);
        $this->assertIsArray($saved, is_string($saved) ? $saved : '');

        return $saved['id'];
    }

    public function test_with_no_outside_program_the_page_lists_a_routine_run_by_button_and_by_time_and_sends_no_outside_call(): void
    {
        Http::fake();
        Carbon::setTestNow('2027-03-01 06:30:00');
        $a = $this->person('a@example.test');
        $this->assertNull(app(Integrations::class)->client((string) $a->id, 'n8n'), 'No outside workflow program is connected.');
        $id = $this->routine($a, 'Morning lines');

        // The page itself opens.
        $this->withoutVite();
        $this->actingAs($a)->get('/workspace/pipelines')->assertOk();

        // By button, on the routines page.
        $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk();
        // By time, on the clock of the node.
        Carbon::setTestNow('2027-03-01 06:46:00');
        $this->assertSame(1, app(Routines::class)->runDue());

        $d = $this->actingAs($a)->getJson('/workspace/api/svc/pipelines')->assertOk()->json('data');
        $this->assertFalse($d['outside']);
        $this->assertCount(1, $d['routines']);
        $this->assertSame(['id' => $id, 'name' => 'Morning lines', 'active' => true, 'steps' => 2], array_intersect_key($d['routines'][0], array_flip(['id', 'name', 'active', 'steps'])));
        $this->assertStringStartsWith('06:45', (string) $d['routines'][0]['run_at']);
        $this->assertSame('success', $d['routines'][0]['last']['status']);
        $this->assertSame('schedule', $d['routines'][0]['last']['via'], 'The newest run is the one by time.');
        $this->assertEqualsCanonicalizing(['button', 'schedule'], array_column($d['runs'], 'via'));
        $this->assertSame(['Morning lines', 'Morning lines'], array_column($d['runs'], 'name'));
        $this->assertSame(['success', 'success'], array_column($d['runs'], 'status'));

        // The outside lists still answer with a plain reason, and the page does not ask for them when "outside" is false.
        $this->actingAs($a)->getJson('/workspace/api/svc/workflows')->assertStatus(409);
        $this->actingAs($a)->getJson('/workspace/api/svc/executions')->assertStatus(409);

        // The tool catalog answers with the outside program off.
        $this->assertNotNull(ToolCatalog::find('rpk_routines'));
        $call = app(AssistantAccess::class)->call((string) $a->id, 'rpk_routines');
        $this->assertTrue($call['allowed']);
        $listed = app(AssistantTools::class)->run($call['permit'], ['action' => 'list']);
        $this->assertSame('Morning lines', collect($listed['data']['routines'])->firstWhere('id', $id)['name']);

        Http::assertNothingSent();
    }

    public function test_the_step_chart_of_a_routine_has_a_box_for_each_step_and_a_line_for_each_way(): void
    {
        Http::fake();
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $plain = $this->routine($a, 'Plain');
        $chart = $this->actingAs($a)->getJson("/workspace/api/svc/pipelines/routines/$plain")->assertOk()->json('data');
        $this->assertSame('Plain', $chart['name']);
        $this->assertSame(['say', 'say'], array_column($chart['nodes'], 'kind'));
        $this->assertSame([['from' => $chart['nodes'][0]['name'], 'to' => $chart['nodes'][1]['name']]], $chart['links']);
        // No step setting leaves the node: a box holds its id, its kind, its label and its place.
        $this->assertEqualsCanonicalizing(['name', 'kind', 'label', 'off', 'x', 'y'], array_keys($chart['nodes'][0]));
        $this->assertStringNotContainsString('Good morning', (string) json_encode($chart));

        // A test goes two ways, a stop ends the run, and a "next" jumps.
        $branch = app(Routines::class)->store((string) $a->id, null, ['name' => 'Branch', 'enabled' => false, 'steps' => [
            ['id' => 's1', 'kind' => 'set', 'name' => 'n', 'value' => '1', 'label' => 'Keep one'],
            ['id' => 's2', 'kind' => 'condition', 'test' => 'values.n == 1', 'then' => 's3', 'else' => 's4'],
            ['id' => 's3', 'kind' => 'say', 'text' => 'Yes.', 'next' => 'end'],
            ['id' => 's4', 'kind' => 'stop'],
        ]]);
        $this->assertIsArray($branch, is_string($branch) ? $branch : '');
        $chart = app(RoutinePipelines::class)->chart((string) $a->id, $branch['id']);
        $this->assertSame(['s1', 's2', 's3', 's4'], array_column($chart['nodes'], 'name'));
        $this->assertSame('Keep one', $chart['nodes'][0]['label']);
        $this->assertSame([['from' => 's1', 'to' => 's2'], ['from' => 's2', 'to' => 's3'], ['from' => 's2', 'to' => 's4']], $chart['links']);
        // Without places of their own the boxes stand in rows.
        $this->assertSame([0, 210, 420, 630], array_column($chart['nodes'], 'x'));

        // Another person sees neither the routine nor its chart nor its runs.
        $this->actingAs($a)->postJson("/workspace/routines/$plain/run")->assertOk();
        $this->actingAs($b)->getJson("/workspace/api/svc/pipelines/routines/$plain")->assertNotFound();
        $other = $this->actingAs($b)->getJson('/workspace/api/svc/pipelines')->assertOk()->json('data');
        $this->assertSame([[], []], [$other['routines'], $other['runs']]);
        Http::assertNothingSent();
    }

    public function test_a_connected_outside_program_is_a_second_list_and_its_fault_leaves_the_routines_in_place(): void
    {
        $a = $this->person('a@example.test');
        $this->routine($a, 'Morning lines');
        $this->actingAs($a)->postJson('/connections/secrets', ['name' => 'flows', 'provider' => 'n8n', 'value' => Str::random(24)])->assertCreated();
        $secret = (string) DB::table('user_secrets')->where('name', 'flows')->value('id');
        $this->putJson('/connections/services/n8n', ['config' => ['base_url' => 'http://flows.example.org'], 'secret_id' => $secret])->assertNoContent();
        Http::fake(['flows.example.org/*' => Http::response('down', 500)]);

        $d = $this->actingAs($a)->getJson('/workspace/api/svc/pipelines')->assertOk()->json('data');
        $this->assertTrue($d['outside']);
        $this->assertSame(['Morning lines'], array_column($d['routines'], 'name'));
        Http::assertNothingSent();
        // Only the second list reports the fault.
        $this->actingAs($a)->getJson('/workspace/api/svc/workflows')->assertStatus(502);
    }

    public function test_the_run_states_of_a_routine_have_words_and_the_node_catalog_names_no_outside_runner(): void
    {
        foreach (['done' => 'success', 'waiting' => 'waiting', 'resuming' => 'running', 'rejected' => 'canceled', 'expired' => 'canceled', 'stopped' => 'canceled', 'timeout' => 'error', 'limit' => 'error'] as $state => $word) {
            $this->assertSame($word, RoutinePipelines::statusWord($state));
        }
        $page = (string) file_get_contents(resource_path('js/Pages/Personal/Pipelines.vue'));
        $this->assertStringContainsString("wapi('/svc/pipelines')", $page);
        $this->assertStringContainsString('if (outside.value)', $page, 'The page asks the outside program only when one is connected.');
        $en = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertStringNotContainsStringIgnoringCase('n8n', $en['plr_intro']);

        $catalog = (string) json_encode([NodeCatalog::datastores(), NodeCatalog::bundles()]);
        $this->assertStringNotContainsString('Workflows (n8n)', $catalog);
        $this->assertStringNotContainsString('Runs the tool catalog and pipelines.', $catalog);
    }
}
