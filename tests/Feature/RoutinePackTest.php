<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Permit;
use App\Services\Assistant\ToolCatalog;
use App\Services\Credentials\ServiceUses;
use App\Services\Parity\ParityList;
use App\Services\Routines\Pack\PackParity;
use App\Services\Routines\Pack\Placeholders;
use App\Services\Routines\Pack\RoutinePack;
use App\Services\Routines\Pack\RoutineStarter;
use App\Services\Routines\RoutineFlow;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane routine-pack (W-0677). The built-in routine templates, the import of the flows of a
 * feature package as routines, the placeholders that take the place of personal values, the
 * parity of the flows, and the tool that lists and starts routines.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class RoutinePackTest extends TestCase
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
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A tool runner that records each call and gives a fixed answer. No real tool runs. */
    private function fakeTools(): AssistantTools
    {
        $fake = new class extends AssistantTools
        {
            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public array $calls = [];

            public function run(Permit $permit, array $args = []): array
            {
                $this->calls[] = [$permit->toolId, $args];

                return ['text' => 'Faked '.$permit->toolId.'.', 'data' => ['tool' => $permit->toolId]];
            }
        };
        app()->instance(AssistantTools::class, $fake);

        return $fake;
    }

    /** A package of one or more flows, as the text of a file. */
    private function package(array $flows, array $more = []): string
    {
        return (string) json_encode(['format' => 'cga-feature-package', 'version' => 1, 'features' => [['name' => 'Agenda'], ['name' => 'Music']], 'flows' => $flows] + $more);
    }

    private function import(User $u, string $text): array
    {
        return $this->actingAs($u)->postJson('/workspace/routines/pack/import', ['text' => $text])->assertOk()->json('report');
    }

    /** A value that looks like a key. It is made from pieces, so no scan of the repository reads it as one. */
    private static function fakeKey(): string
    {
        return implode('', ['Qz7', 'Lm2', 'Xc9', 'Vb4', 'Nk8', 'Wd3', 'Rf6', 'Ty1']);
    }

    public function test_each_built_in_template_validates_and_runs_in_dry_mode(): void
    {
        $fake = $this->fakeTools();
        $a = $this->person('a@example.test');
        $this->assertCount(8, RoutinePack::TEMPLATES);
        foreach (array_keys(RoutinePack::TEMPLATES) as $id) {
            $path = RoutinePack::folder().'/'.$id.'.json';
            $this->assertFileExists($path);
            $text = (string) file_get_contents($path);
            // A template holds no personal value: no address, no way to reach a person, no key.
            $this->assertSame([], ParityList::problems($text), $id);
            $this->assertFalse(Placeholders::looksSecret($text), $id);
            $file = RoutinePack::file($id);
            $this->assertSame(['cga-routine', 2], [$file['format'], $file['version']], $id);
            // Every placeholder of the file has a known kind and a default.
            foreach (Placeholders::keys($file) as $key) {
                $this->assertNotNull(Placeholders::kindOf($key), "$id $key");
                $this->assertArrayHasKey($key, RoutinePack::TEMPLATES[$id], "$id $key");
            }

            // Filled with its defaults, the file has the stored shape, and no step is approved in advance.
            $filled = RoutinePack::filled($id);
            $this->assertIsArray($filled, $id);
            $this->assertSame([], Placeholders::keys($filled), $id);
            $this->assertNull(RoutinePack::check($filled), $id);

            // A dry run walks every step. Nothing that changes something runs, nothing is stored.
            $rid = (string) Str::uuid();
            DB::table('routines')->insert(['id' => $rid, 'user_id' => $a->id, 'name' => 'T '.$id, 'enabled' => true, 'steps' => json_encode($filled['steps']),
                'created_at' => now(), 'updated_at' => now()]);
            $test = app(Routines::class)->dryRun((string) $a->id, $rid);
            $this->assertSame('done', $test['status'], $id);
            $this->assertCount(count($filled['steps']), $test['steps'], $id);
            foreach ($test['steps'] as $s) {
                $this->assertContains($s['outcome'], ['ran', 'dry', 'skipped'], $id.' '.$s['step_id'].' '.($s['reason'] ?? ''));
            }
        }
        $this->assertSame(0, DB::table('routine_runs')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('personal_tasks')->count());
        // Only tool calls that change nothing ran in the dry runs.
        $this->assertNotSame([], $fake->calls);
        foreach ($fake->calls as [$tool, $args]) {
            $this->assertFalse(RoutineTools::changes(ToolCatalog::find($tool), $args), $tool);
        }
    }

    public function test_a_template_is_added_in_two_steps_with_its_places_filled(): void
    {
        $a = $this->person('a@example.test');
        $list = $this->actingAs($a)->getJson('/workspace/routines/pack/templates')->assertOk()->json('templates');
        $this->assertSame(array_keys(RoutinePack::TEMPLATES), array_column($list, 'id'));
        $morning = collect($list)->firstWhere('id', 'morning_brief');
        $this->assertSame([['key' => 'time', 'kind' => 'time', 'default' => '07:00']], $morning['fills']);

        // A time that is not hour:minute, and a key in any place, are refused.
        $this->actingAs($a)->postJson('/workspace/routines/pack/templates/morning_brief', ['values' => ['time' => 'soon']])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines/pack/templates/media_evening', ['values' => ['room' => self::fakeKey()]])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines/pack/templates/no_such_one', ['values' => []])->assertStatus(422);
        $this->assertSame(0, DB::table('routines')->count());

        $id = (string) $this->actingAs($a)->postJson('/workspace/routines/pack/templates/timer_chain', ['name' => 'Tea and rest', 'values' => ['minutes' => '4', 'minutes_2' => '20']])->assertOk()->json('id');
        $row = DB::table('routines')->where('id', $id)->first();
        $this->assertSame('Tea and rest', $row->name);
        $this->assertTrue((bool) $row->enabled);
        $steps = json_decode((string) $row->steps, true);
        $this->assertSame([4, 20], array_values(array_filter(array_map(fn ($s) => $s['minutes'] ?? null, $steps))));
        $this->assertSame(['template', 'timer_chain'], [DB::table('routine_sources')->where('routine_id', $id)->value('source'), DB::table('routine_sources')->where('routine_id', $id)->value('ref')]);
    }

    public function test_a_package_flow_with_a_tool_call_maps_to_a_routine_that_runs_with_a_faked_tool(): void
    {
        Carbon::setTestNow('2027-03-01 06:00:00');
        $fake = $this->fakeTools();
        $a = $this->person('a@example.test');
        $report = $this->import($a, $this->package([[
            'key' => 'tools-agenda', 'name' => 'Agenda read', 'group' => 'tools',
            'trigger' => ['kind' => 'time', 'at' => '07:15', 'days' => [1, 2, 3, 4, 5]],
            'steps' => [
                ['key' => 'read', 'kind' => 'tool', 'tool' => 'agenda', 'args' => ['days' => 2]],
                ['key' => 'check', 'kind' => 'condition', 'test' => 'steps.p1.outcome == "ran"', 'then' => 'good', 'else' => 'end'],
                ['key' => 'good', 'kind' => 'say', 'text' => 'The agenda was read.'],
            ],
        ]]));
        $this->assertSame(1, $report['made']);
        $this->assertSame(2, $report['features']);
        $flow = $report['flows'][0];
        $this->assertNull($flow['problem']);
        $this->assertSame(['mapped', 'mapped', 'mapped'], array_column($flow['lines'], 'state'));

        $row = DB::table('routines')->where('id', $flow['routine_id'])->first();
        // A routine from a package starts switched off, with the trigger of the flow.
        $this->assertFalse((bool) $row->enabled);
        $this->assertSame(['07:15', '1,2,3,4,5'], [$row->run_at, $row->days]);
        $steps = json_decode((string) $row->steps, true);
        $this->assertSame(['tool', 'agenda', ['days' => 2]], [$steps[0]['kind'], $steps[0]['tool'], $steps[0]['args']]);
        $this->assertSame(['p3', 'end'], [$steps[1]['then'], $steps[1]['else']]);
        $this->assertFalse((bool) ($steps[0]['pre_approved'] ?? false));

        // Not covered before it ran.
        $this->assertFalse(app(PackParity::class)->flows((string) $a->id)[0]['covered']);

        // By button: the faked tool answers and the test step takes the "then" way.
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/{$row->id}/run")->assertOk()->json('said');
        $this->assertStringContainsString('Faked agenda.', $said);
        $this->assertStringContainsString('The agenda was read.', $said);
        $this->assertSame([['agenda', ['days' => 2]]], $fake->calls);
        $this->assertSame('done', DB::table('routine_runs')->where('routine_id', $row->id)->value('status'));

        // By time, once it is switched on.
        DB::table('routines')->where('id', $row->id)->update(['enabled' => true]);
        Carbon::setTestNow('2027-03-01 07:16:00');
        $this->assertSame(1, app(Routines::class)->runDue());
        $this->assertSame(1, DB::table('routine_runs')->where('routine_id', $row->id)->where('via', 'schedule')->count());

        // The parity list marks the flow as covered: its routine exists, has nothing to fill and ran.
        $parity = app(PackParity::class)->flows((string) $a->id);
        $this->assertSame([['tools-agenda', 'Agenda read', 'tools', true]], array_map(fn ($f) => [$f['key'], $f['name'], $f['group'], $f['covered']], $parity));
    }

    public function test_an_unmapped_kind_is_reported_and_not_dropped(): void
    {
        $a = $this->person('a@example.test');
        $report = $this->import($a, $this->package([
            [
                'name' => 'Evening pod',
                'nodes' => [
                    ['name' => 'At half six', 'type' => 'n8n-nodes-base.scheduleTrigger', 'parameters' => ['rule' => ['interval' => [['field' => 'days', 'triggerAtHour' => 6, 'triggerAtMinute' => 30]]]]],
                    ['name' => 'Shape it', 'type' => 'n8n-nodes-base.code', 'parameters' => ['jsCode' => 'return items;']],
                    ['name' => 'Ask the box', 'type' => 'n8n-nodes-base.httpRequest', 'parameters' => ['url' => 'http://192.168.1.20:8123/api/states'],
                        'credentials' => ['httpHeaderAuth' => ['id' => '7', 'name' => 'Box header']]],
                    ['name' => 'Pause', 'type' => 'n8n-nodes-base.wait', 'parameters' => ['amount' => 10, 'unit' => 'minutes']],
                ],
                'connections' => [
                    'At half six' => ['main' => [[['node' => 'Shape it', 'type' => 'main', 'index' => 0]]]],
                    'Shape it' => ['main' => [[['node' => 'Ask the box', 'type' => 'main', 'index' => 0]]]],
                    'Ask the box' => ['main' => [[['node' => 'Pause', 'type' => 'main', 'index' => 0]]]],
                ],
            ],
            ['key' => 'odd', 'name' => 'Odd one', 'group' => 'pods', 'steps' => [['kind' => 'teleport', 'text' => 'Go']]],
        ]));
        $this->assertSame(2, $report['made']);

        // The flow of the outside program: code and the outside call are marked steps, the wait is mapped.
        $pod = $report['flows'][0];
        $this->assertSame(['marked', 'marked', 'mapped'], array_column($pod['lines'], 'state'));
        $this->assertStringContainsString('program code', (string) $pod['lines'][0]['reason']);
        $this->assertStringContainsString('outside web address', (string) $pod['lines'][1]['reason']);
        $this->assertTrue(collect($pod['left_out'])->contains(fn ($l) => str_contains($l, 'stored sign-in (httpHeaderAuth)')));
        $row = DB::table('routines')->where('id', $pod['routine_id'])->first();
        $this->assertSame('06:30', $row->run_at);
        $steps = json_decode((string) $row->steps, true);
        $this->assertCount(3, $steps);
        $this->assertSame(['say', 'say', 'wait'], array_column($steps, 'kind'));
        $this->assertStringContainsString('not filled in yet', $steps[0]['text']);
        $this->assertSame(10, $steps[2]['minutes']);
        // Nothing of the outside call or of its sign-in was copied.
        $this->assertStringNotContainsString('192.168', (string) $row->steps);
        $this->assertStringNotContainsString('Box header', (string) DB::table('routine_sources')->where('routine_id', $row->id)->value('report'));

        // A step of a kind this node does not know is a marked step that names the kind.
        $odd = $report['flows'][1];
        $this->assertSame([['marked']], [array_column($odd['lines'], 'state')]);
        $this->assertStringContainsString('teleport', (string) $odd['lines'][0]['reason']);
        $oddSteps = json_decode((string) DB::table('routines')->where('id', $odd['routine_id'])->value('steps'), true);
        $this->assertSame('To fill in', $oddSteps[0]['label']);
        $this->assertFalse(collect(app(PackParity::class)->flows((string) $a->id))->firstWhere('key', 'odd')['covered']);

        // A file that is not a package is refused, and nothing is made.
        foreach (['not json', json_encode(['format' => 'other', 'version' => 1, 'flows' => [[]]]), $this->package([], ['run' => 'x'])] as $bad) {
            $this->actingAs($a)->postJson('/workspace/routines/pack/import', ['text' => $bad])->assertStatus(422);
        }
        $this->assertSame(2, DB::table('routines')->count());
    }

    public function test_a_value_that_looks_like_a_credential_or_an_address_is_replaced_by_a_placeholder(): void
    {
        $a = $this->person('a@example.test');
        $key = self::fakeKey();
        $report = $this->import($a, $this->package([[
            'key' => 'pods-tea', 'name' => 'Tea pod', 'group' => 'pods',
            'steps' => [
                ['kind' => 'media', 'action' => 'play', 'what' => 'Jazz', 'where' => 'Kitchen'],
                ['kind' => 'say', 'text' => 'Call Anna when the tea is ready'],
                ['kind' => 'tool', 'tool' => 'journal', 'args' => ['action' => 'add', 'body' => 'Check the box at 10.0.0.5']],
                ['kind' => 'set', 'name' => 'token', 'value' => $key],
            ],
        ]]));
        $flow = $report['flows'][0];
        $this->assertNotNull($flow['routine_id']);
        $stored = (string) DB::table('routines')->where('id', $flow['routine_id'])->value('steps');
        foreach (['Kitchen', 'Anna', '10.0.0.5', $key] as $value) {
            $this->assertStringNotContainsString($value, $stored);
            $this->assertStringNotContainsString($value, (string) json_encode($report));
        }
        foreach (['[[room_1]]', '[[text_1]]', '[[address_1]]', '[[secret_1]]'] as $token) {
            $this->assertStringContainsString($token, $stored);
        }
        // The report lists each one, with its kind and where it was.
        $fills = collect($flow['fills'])->keyBy('key');
        $this->assertSame(['room', 'text', 'address', 'secret'], $fills->pluck('kind')->values()->all());
        $this->assertTrue($fills->every(fn ($f) => $f['open'] && $f['where'] !== ''));

        // The person fills the room. A key is never filled in: only an empty value takes it out.
        $this->actingAs($a)->postJson("/workspace/routines/pack/fills/{$flow['routine_id']}", ['values' => ['secret_1' => $key]])->assertStatus(422);
        $open = $this->actingAs($a)->postJson("/workspace/routines/pack/fills/{$flow['routine_id']}", ['values' => ['room_1' => 'Den', 'secret_1' => '']])->assertOk()->json('open');
        $this->assertSame(['text_1', 'address_1'], array_column($open, 'key'));
        $stored = (string) DB::table('routines')->where('id', $flow['routine_id'])->value('steps');
        $this->assertStringContainsString('Den', $stored);
        $this->assertStringNotContainsString('[[secret_1]]', $stored);

        // Another person cannot read or fill it.
        $b = $this->person('b@example.test');
        $this->actingAs($b)->getJson("/workspace/routines/pack/fills/{$flow['routine_id']}")->assertNotFound();
        $this->actingAs($b)->postJson("/workspace/routines/pack/fills/{$flow['routine_id']}", ['values' => ['text_1' => 'x']])->assertStatus(422);
    }

    public function test_the_tool_catalog_lists_the_routine_as_startable_by_button_and_by_time(): void
    {
        Carbon::setTestNow('2027-03-01 06:30:00');
        $a = $this->person('a@example.test');
        $id = (string) $this->actingAs($a)->postJson('/workspace/routines/pack/templates/morning_brief', ['values' => ['time' => '06:45']])->assertOk()->json('id');

        $tool = ToolCatalog::find('rpk_routines');
        $this->assertNotNull($tool);
        $this->assertSame('built', $tool['status']);
        $d = app(AssistantAccess::class)->call((string) $a->id, 'rpk_routines');
        $this->assertTrue($d['allowed']);
        $out = app(AssistantTools::class)->run($d['permit'], ['action' => 'list']);
        $listed = collect($out['data']['routines'])->firstWhere('id', $id);
        $this->assertSame('Morning brief', $listed['name']);
        $this->assertContains('button', $listed['starts']);
        $this->assertContains('time', $listed['starts']);
        $this->assertContains('voice', $listed['starts']);
        $this->assertStringContainsString('starts by button, at 06:45', $out['text']);

        // A routine cannot start a routine with this tool.
        $inside = ServiceUses::within(ServiceUses::ROUTINES, fn () => app(AssistantTools::class)->run($d['permit'], ['action' => 'start', 'name' => 'morning brief']));
        $this->assertSame('A routine cannot start another routine.', $inside['text']);
        $this->assertSame(0, DB::table('routine_runs')->count());

        // It starts by the button of the tool, and by its time. The tools of its steps are faked here.
        $this->fakeTools();
        $said = app(RoutineStarter::class)->tool((string) $a->id, ['action' => 'start', 'name' => 'morning brief']);
        $this->assertStringContainsString('Faked agenda.', $said['text']);
        $this->assertSame('button', DB::table('routine_runs')->where('routine_id', $id)->value('via'));
        Carbon::setTestNow('2027-03-01 06:46:00');
        $this->assertSame(1, app(Routines::class)->runDue());
        $this->assertSame(1, DB::table('routine_runs')->where('routine_id', $id)->where('via', 'schedule')->count());
        $this->assertTrue(RoutineFlow::ready());
    }
}
