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
    use \Tests\Support\MadeUpLanguage;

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
        $this->assertCount(24, RoutinePack::TEMPLATES);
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
            // A template with a question goes one way at each test step, so it walks fewer steps than it has.
            $asks = in_array('ask', array_column($filled['steps'], 'kind'), true);
            $asks ? $this->assertGreaterThan(2, count($test['steps']), $id) : $this->assertCount(count($filled['steps']), $test['steps'], $id);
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

    /**
     * W-0677: the flows of the earlier assistant (its pods, its device flows, its tool flows) exist as
     * routines. Each one runs by button and by time, with no outside workflow program and no call out.
     */
    public function test_each_flow_of_the_earlier_assistant_runs_by_button_and_by_time_with_no_outside_program(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        Carbon::setTestNow('2027-03-01 06:00:00');
        $fake = $this->fakeTools();
        $a = $this->person('a@example.test');
        $this->connect($a, 'media');
        $flows = ['calendar_weeks' => ['agenda'], 'mail_overview' => ['inbox_summary'], 'projects_overview' => ['tasks'], 'today_board' => ['agenda', 'inbox_summary', 'server_status', 'nvc_problems'],
            'machine_check' => ['server_status', 'nvc_problems'], 'device_switch' => ['pac_device'], 'television' => ['play', 'pause', 'volume', 'pac_device'], 'film_time' => ['play'],
            'play_in_room' => ['mus_play'], 'sound_remote' => ['play', 'pause', 'next', 'volume']];
        $this->assertSame(0, DB::table('user_integrations')->where('provider', 'n8n')->count());
        foreach ($flows as $id => $tools) {
            $steps = RoutinePack::file($id)['steps'];
            $this->assertSame($tools, array_values(array_unique(array_filter(array_column($steps, 'tool')))), $id);
            $values = array_map(fn ($v) => $v === '' ? 'Kitchen' : $v, RoutinePack::TEMPLATES[$id]);
            $rid = (string) $this->actingAs($a)->postJson('/workspace/routines/pack/templates/'.$id, ['values' => $values])->assertOk()->json('id');
            // By button. A flow that only reads runs to its end. One that changes something, or asks, waits for the person.
            $this->actingAs($a)->postJson("/workspace/routines/{$rid}/run")->assertOk();
            $this->assertContains(DB::table('routine_runs')->where('routine_id', $rid)->where('via', 'button')->value('status'), ['done', 'waiting'], $id);
            // By time, once it is switched on and has a time of day.
            Carbon::setTestNow('2027-03-01 06:00:00');
            DB::table('routines')->where('id', $rid)->update(['enabled' => true, 'run_at' => '07:15', 'last_run_at' => null]);
            Carbon::setTestNow('2027-03-01 07:16:00');
            $this->assertSame(1, app(Routines::class)->runDue(), $id);
            $this->assertContains(DB::table('routine_runs')->where('routine_id', $rid)->where('via', 'schedule')->value('status'), ['done', 'waiting'], $id);
            DB::table('routines')->where('id', $rid)->update(['enabled' => false]);
            Carbon::setTestNow('2027-03-01 06:00:00');
        }
        $this->assertContains(['agenda', ['days' => 42]], $fake->calls);
        foreach ($fake->calls as [$tool, $args]) {
            $this->assertFalse(RoutineTools::changes(ToolCatalog::find($tool), $args), $tool);
        }
        // The pipelines page lists them all from the node itself.
        $page = app(\App\Services\Routines\RoutinePipelines::class);
        $this->assertCount(count($flows), $page->routines((string) $a->id));
        $this->assertFalse($page->outsideConnected((string) $a->id));
    }

    /** Every choice of a question leads to its own act, and an answer to a waiting run goes on with that act. */
    public function test_each_answer_of_a_remote_leads_to_its_own_step(): void
    {
        $fake = $this->fakeTools();
        $a = $this->person('a@example.test');
        foreach (['device_switch', 'television', 'sound_remote'] as $id) {
            $file = RoutinePack::filled($id, ['device' => 'lamp', 'room' => 'Kitchen']);
            $rid = (string) Str::uuid();
            DB::table('routines')->insert(['id' => $rid, 'user_id' => $a->id, 'name' => $id, 'enabled' => true, 'steps' => json_encode($file['steps']), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($file['steps'][0]['choices'] as $i => $choice) {
                $test = app(Routines::class)->dryRun((string) $a->id, $rid, ['ask' => $choice]);
                $last = end($test['steps']);
                $this->assertSame(['tool', 'do_'.($i + 1)], [$last['kind'], $last['step_id']], $id.' '.$choice);
            }
        }
        $this->assertSame([], $fake->calls);

        // A real run waits for the answer. The page shows the question and its choices.
        $this->actingAs($a)->postJson("/workspace/routines/{$rid}/run")->assertOk();
        $run = collect(app(Routines::class)->list((string) $a->id))->firstWhere('id', $rid)['last_run'];
        $this->assertSame(['waiting', 'open', 6], [$run['status'], $run['question']['state'], count($run['question']['choices'])]);
        $this->actingAs($a)->postJson("/workspace/routines/runs/{$run['id']}/answer", ['choice' => 'Louder'])->assertOk();
        // "Louder" changes something, so the run now waits for the yes of the person on that step.
        $card = DB::table('assistant_approvals')->where('user_id', $a->id)->where('status', 'pending')->first();
        $this->assertSame(['volume', ['where' => 'Kitchen', 'direction' => 'up']], [$card->tool, json_decode($card->tool_args, true)]);
        $this->assertSame([], $fake->calls);
    }

    /** A template that needs a service the person has not connected is kept switched off, and the page says what to connect. */
    public function test_a_template_with_an_open_need_is_added_switched_off_with_a_note(): void
    {
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $this->connect($b, 'google');
        $needs = array_column($this->actingAs($a)->getJson('/workspace/routines/pack/templates')->assertOk()->json('templates'), 'needs', 'id');
        $this->assertSame(['mail', 'monitoring', 'device', null], [$needs['mail_overview'], $needs['machine_check'], $needs['television'], $needs['today_board']]);

        // The device is not connected, so its name is not known yet. The routine is kept all the same, switched off.
        $j = $this->actingAs($a)->postJson('/workspace/routines/pack/templates/television', ['values' => ['device' => 'television']])->assertOk()->json();
        $this->assertSame('device', $j['needs']);
        $row = collect($j['routines'])->firstWhere('id', $j['id']);
        $this->assertSame([false, 'device'], [$row['enabled'], $row['needs']]);
        // It cannot be switched on while the device is missing.
        $r = DB::table('routines')->where('id', $j['id'])->first();
        $on = app(Routines::class)->store((string) $a->id, $j['id'], ['name' => $r->name, 'steps' => json_decode($r->steps, true), 'enabled' => true]);
        $this->assertIsString($on);
        $this->assertStringContainsString('Switch a home device is not complete', $on);
        // A step never brings the "off" mark along by itself.
        $this->assertIsString(app(\App\Services\Routines\RoutineFlow::class)->clean((string) $a->id, [['kind' => 'tool', 'tool' => 'agenda', 'args' => [], 'off' => true]]));

        // The account of another person opens nothing. The person's own account does.
        $mail = $this->actingAs($a)->postJson('/workspace/routines/pack/templates/mail_overview', ['values' => []])->assertOk()->json('id');
        $this->assertSame('mail', app(RoutinePack::class)->waiting((string) $a->id)[$mail]);
        $this->connect($a, 'google');
        $this->assertArrayNotHasKey($mail, app(RoutinePack::class)->waiting((string) $a->id));
        $this->assertNull($this->actingAs($a)->postJson('/workspace/routines/pack/templates/mail_overview', ['name' => 'Mail two', 'values' => []])->json('needs'));
    }

    /**
     * W-0677, wave Q: the channel flows of the earlier assistant (its outbound gateway for texts, calls,
     * Telegram and WhatsApp, and its Alexa channel) are routines of the node. Each one is added
     * switched off with what to connect, until the person's own account of that service is connected.
     * Then each one has its words for the voice, runs by button and by time, and sends nothing before
     * the person says yes. No outside workflow program takes part and nothing is called.
     */
    public function test_each_channel_flow_is_off_until_its_account_is_connected_then_runs_by_button_by_time_and_by_voice(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        Carbon::setTestNow('2027-03-01 06:00:00');
        $fake = $this->fakeTools();
        $a = $this->person('a@example.test');
        Schema::dropIfExists('api_keys');
        Schema::create('api_keys', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->text('scopes');
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampTz('expires_at')->nullable();
        });
        // Template, what it needs, the tool that sends, and the words that start it by voice.
        $flows = [
            'text_my_day' => ['texts', 'texts', 'text me my day'],
            'telegram_my_day' => ['telegram', 'chn_send', 'send my day to telegram'], 'whatsapp_my_day' => ['whatsapp', 'chn_send', 'send my day to whatsapp'],
            'text_person' => ['texts', 'texts', 'send my text'], 'call_person' => ['phone', 'phone', 'place my call'],
            'alexa_brief' => ['alexa', null, 'short briefing'],
        ];
        $this->assertSame([], array_diff_key($flows, RoutinePack::NEEDS));
        // A routine keeps no number and no mail address of a person: the receiver is the name of a contact.
        $this->actingAs($a)->postJson('/workspace/routines/pack/templates/call_person', ['values' => ['name' => '+15550100123']])->assertStatus(422);
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'name' => 'Sam Example', 'email' => 'sam@example.test', 'phone' => '+15550100123', 'contact_class' => 'standard', 'created_at' => now(), 'updated_at' => now()]);
        $fills = ['name' => 'Sam Example', 'address' => '-1001234567', 'time' => '07:15', 'text' => 'I am on my way.'];
        $list = collect($this->actingAs($a)->getJson('/workspace/routines/pack/templates')->assertOk()->json('templates'))->keyBy('id');
        $off = [];
        foreach ($flows as $id => [$need, $tool, $phrase]) {
            // Nothing is connected: the page says what to connect and the routine is kept switched off.
            $this->assertSame([$need, $phrase], [$list[$id]['needs'], $list[$id]['phrase']], $id);
            $res = $this->actingAs($a)->postJson('/workspace/routines/pack/templates/'.$id, ['values' => array_intersect_key($fills, RoutinePack::TEMPLATES[$id])]);
            $this->assertSame(200, $res->status(), $id.' '.$res->getContent());
            $j = $res->json();
            $this->assertSame($need, $j['needs'], $id);
            $this->assertFalse((bool) DB::table('routines')->where('id', $j['id'])->value('enabled'), $id);
            $off[$id] = $j['id'];
            // A routine that is switched off does not start by its words.
            $this->assertNull(app(Routines::class)->byPhrase((string) $a->id, $phrase), $id);
        }
        $this->assertSame(array_values(array_unique(array_column($flows, 0))), array_values(array_unique(array_values(app(RoutinePack::class)->waiting((string) $a->id)))));

        // The person connects each account. An Alexa skill is a key of the person with the Alexa scope.
        foreach (['texts', 'telegram', 'whatsapp'] as $provider) {
            $this->connect($a, $provider);
        }
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'phone', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            'config' => json_encode(['base_url' => 'http://phone.example.test', 'sip_domain' => 'sip.example.test'])]);
        DB::table('api_keys')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'scopes' => json_encode(['assistant:alexa'])]);
        $this->assertSame([], app(RoutinePack::class)->waiting((string) $a->id));
        $this->assertSame(0, DB::table('user_integrations')->where('provider', 'n8n')->count());
        DB::table('routines')->whereIn('id', $off)->delete();

        foreach ($flows as $id => [$need, $tool, $phrase]) {
            $res = $this->actingAs($a)->postJson('/workspace/routines/pack/templates/'.$id, ['values' => array_intersect_key($fills, RoutinePack::TEMPLATES[$id])]);
            $this->assertSame(200, $res->status(), $id.' '.$res->getContent());
            $j = $res->json();
            $this->assertNull($j['needs'], $id);
            $rid = (string) $j['id'];
            $this->assertTrue((bool) DB::table('routines')->where('id', $rid)->value('enabled'), $id);
            // By voice: the words of the routine find it.
            $this->assertSame($rid, (string) app(Routines::class)->byPhrase((string) $a->id, $phrase)?->id, $id);
            // By button. A flow that sends waits for the yes of the person. The Alexa briefing only reads and ends.
            DB::table('routines')->where('id', $rid)->update(['run_at' => null, 'last_run_at' => null]);
            $this->actingAs($a)->postJson("/workspace/routines/{$rid}/run")->assertOk();
            $this->assertSame($tool === null ? 'done' : 'waiting', DB::table('routine_runs')->where('routine_id', $rid)->where('via', 'button')->value('status'), $id);
            if ($tool !== null) {
                $card = DB::table('assistant_approvals')->where('user_id', $a->id)->where('status', 'pending')->orderByDesc('created_at')->first();
                $this->assertSame($tool, $card->tool, $id);
                $args = json_decode((string) $card->tool_args, true);
                $this->assertSame(in_array($need, ['telegram', 'whatsapp'], true) ? '-1001234567' : 'Sam Example', $args['to'], $id);
                if (str_ends_with($id, '_my_day')) {
                    // The words that go out are the briefing the first step read.
                    $this->assertStringContainsString('Faked agenda.', (string) ($args['body'] ?? $args['text']), $id);
                }
                DB::table('assistant_approvals')->where('id', $card->id)->update(['status' => 'rejected']);
            }
            // By time.
            DB::table('routines')->where('id', $rid)->update(['run_at' => '07:15', 'last_run_at' => null]);
            Carbon::setTestNow('2027-03-01 07:16:00');
            $this->assertSame(1, app(Routines::class)->runDue(), $id);
            $this->assertContains(DB::table('routine_runs')->where('routine_id', $rid)->where('via', 'schedule')->value('status'), ['done', 'waiting'], $id);
            DB::table('routines')->where('id', $rid)->update(['enabled' => false]);
            DB::table('assistant_approvals')->where('user_id', $a->id)->update(['status' => 'rejected']);
            Carbon::setTestNow('2027-03-01 06:00:00');
        }
        // Nothing went out: every tool call that ran only read.
        foreach ($fake->calls as [$ran, $args]) {
            $this->assertFalse(RoutineTools::changes(ToolCatalog::find($ran), $args), $ran);
        }
        // A revoked Alexa key closes the need again.
        DB::table('api_keys')->update(['revoked_at' => now()]);
        $this->assertSame(['alexa'], app(RoutinePack::class)->openNeeds((string) $a->id, ['alexa', 'texts']));
    }

    /**
     * W-0677: the tool "Send on a messaging channel" sends one text through the person's own Telegram
     * bot or WhatsApp Business number, straight from this box. It says what is missing before a card,
     * it is of the asking class, and a routine step of it is never approved in advance.
     */
    public function test_the_channel_tool_sends_through_the_persons_own_telegram_or_whatsapp_connection(): void
    {
        $a = $this->person('a@example.test');
        $send = app(\App\Services\Outside\ChannelSend::class);
        $tool = ToolCatalog::find('chn_send');
        $this->assertSame(['A', 'built', 'phone'], [$tool['class'], $tool['status'], $tool['toolkit']]);
        $this->assertTrue(RoutineTools::changes($tool, ['channel' => 'telegram', 'to' => '-1001234567', 'text' => 'Hi']));
        $this->assertFalse(ToolCatalog::preApprovable($tool));
        $this->assertContains('chn_send', array_column(RoutineTools::ARGS['chn_send'], 'name') === ['channel', 'to', 'text'] ? ['chn_send'] : []);

        // What is missing, in order: the channel, the receiver, its form, the words, the connection.
        $this->assertStringContainsString('Telegram or WhatsApp', (string) $send->missing((string) $a->id, ['channel' => 'pigeon']));
        $this->assertStringContainsString('Which Telegram chat', (string) $send->missing((string) $a->id, ['channel' => 'telegram']));
        $this->assertStringContainsString('not a Telegram chat number', (string) $send->missing((string) $a->id, ['channel' => 'telegram', 'to' => 'my chat', 'text' => 'Hi']));
        $this->assertStringContainsString('country code', (string) $send->missing((string) $a->id, ['channel' => 'whatsapp', 'to' => '12', 'text' => 'Hi']));
        $this->assertStringContainsString('What should the message say', (string) $send->missing((string) $a->id, ['channel' => 'telegram', 'to' => '@examplechannel']));
        $this->assertStringContainsString('Telegram is not connected', (string) $send->missing((string) $a->id, ['channel' => 'telegram', 'to' => '@examplechannel', 'text' => 'Hi']));
        $this->assertStringContainsString('WhatsApp is not connected', (string) $send->missing((string) $a->id, ['channel' => 'whatsapp', 'to' => '+15550100123', 'text' => 'Hi']));
        \Illuminate\Support\Facades\Http::fake();
        $this->assertSame([], $send->run((string) $a->id, ['channel' => 'telegram', 'to' => '-1001234567', 'text' => 'Hi'])['data']);
        \Illuminate\Support\Facades\Http::assertNothingSent();

        // Connected: one call to each service, with the receiver and the words, and the answer names no key.
        $this->connect($a, 'telegram');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'whatsapp', 'config' => json_encode(['phone_number_id' => '100200300']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($send->missing((string) $a->id, ['channel' => 'Telegram', 'to' => '-1001234567', 'text' => 'Hi']));
        $t = $send->run((string) $a->id, ['channel' => 'telegram', 'to' => '-1001234567', 'text' => 'The day is clear.']);
        $w = $send->run((string) $a->id, ['channel' => 'whatsapp', 'to' => '+1 (555) 010-0123', 'text' => 'The day is clear.']);
        $this->assertSame(['Sent on Telegram.', 'Sent on WhatsApp.'], [$t['text'], $w['text']]);
        $this->assertSame([true, true], [$t['data']['sent'], $w['data']['sent']]);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://api.telegram.org/bot') && str_ends_with($r->url(), '/sendMessage')
            && $r['chat_id'] === '-1001234567' && $r['text'] === 'The day is clear.');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/100200300/messages') && str_contains($r->url(), 'graph.facebook.com')
            && $r['to'] === '15550100123' && $r['messaging_product'] === 'whatsapp' && $r['text'] === ['body' => 'The day is clear.']);

        // The service refuses, or does not answer: the sentence says nothing was sent.
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['ok' => false], 403)]);
        $this->assertStringContainsString('Nothing was sent', $send->run((string) $a->id, ['channel' => 'telegram', 'to' => '-1001234567', 'text' => 'Hi'])['text']);
    }

    /** A connection row of a person. It holds no key. */
    private function connect(User $u, string $provider): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider, 'config' => '{}', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Wave R: a template becomes a routine in the language of the person, in any script. */
    public function test_a_template_is_added_in_the_language_of_the_person(): void
    {
        $a = $this->person('a@example.test');
        $pack = app(RoutinePack::class);
        $this->inXx(['Morning brief' => 'ملخص الصباح', 'Good night' => 'تصبح على خير', 'good morning' => 'صباح الخير', 'Good morning.' => 'صباح الخير.']);
        $listed = collect($pack->list((string) $a->id))->keyBy('id');
        $this->assertSame(['ملخص الصباح', 'xx Greeting'], [$listed['morning_brief']['name'], $listed['morning_brief']['steps'][0]['label']]);

        $saved = $pack->add((string) $a->id, 'morning_brief', ['time' => '07:30']);
        $this->assertIsArray($saved, is_string($saved) ? $saved : '');
        $row = DB::table('routines')->where('id', $saved['id'])->first();
        $this->assertSame('ملخص الصباح', $row->name);
        $steps = json_decode((string) $row->steps, true);
        $this->assertSame(['صباح الخير.', 'xx Have a good day.'], [$steps[0]['text'], $steps[2]['text']]);
        // Two names in another script are two names. The same name twice is refused.
        $this->assertIsArray($pack->add((string) $a->id, 'good_night', []));
        $this->assertSame('xx You already have a routine with that name.', $pack->add((string) $a->id, 'morning_brief', ['time' => '08:00']));
    }
}
