<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\BundlePrograms;
use App\Services\Node\NodeMeasure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0526 - the programs that bundles run on the box. The page records a request. The host step takes
 * it through `node:bundle-host claim` and writes back what it did and saw through `report`. The page
 * then shows a plain health result and figures marked as measured, or as an estimate while nothing
 * was measured. Stopping a program keeps its data. No test here runs docker or opens a real address.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class NodeBundleProgramsTest extends TestCase
{
    /** What the pretend probe answers. */
    public static bool $answers = true;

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
            '2026_12_03_140000_create_user_integrations_table', '2026_12_13_120000_create_households',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_25_110000_create_node_bundle_requests', '2027_01_24_170000_node_bundle_requests_lease'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // A pretend probe. No test here connects to a real address.
        self::$answers = true;
        $this->app->bind(BundlePrograms::class, fn () => new class extends BundlePrograms
        {
            protected function reachable(string $host, int $port): bool
            {
                return NodeBundleProgramsTest::$answers;
            }
        });
    }

    protected function tearDown(): void
    {
        foreach (['node_bundle_requests', 'node_measure_samples'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The host step takes the oldest waiting request. Returns its plan, or an empty array. */
    private function hostClaims(?int $lease = null): array
    {
        $this->assertSame(0, Artisan::call('node:bundle-host', ['step' => 'claim'] + ($lease === null ? [] : ['--lease' => $lease])));

        return json_decode(trim(Artisan::output()), true);
    }

    /** The host step reports what it did and saw. */
    private function hostReports(?string $id, array $state, string $message = 'Done.', bool $failed = false, ?string $program = null): void
    {
        $args = ['step' => 'report', '--state' => json_encode($state), '--message' => $message];
        if ($id !== null) {
            $args['id'] = $id;
        }
        if ($program !== null) {
            $args['--program'] = $program;
        }
        if ($failed) {
            $args['--failed'] = true;
        }
        // Each report is one second after the step before it, so "newest" has one answer.
        $this->travel(1)->seconds();
        $this->assertSame(0, Artisan::call('node:bundle-host', $args), Artisan::output());
    }

    private function running(string $memory = '45.1MiB / 7.6GiB'): array
    {
        return ['services' => ['mediamtx' => ['running' => true, 'health' => 'none', 'memory' => $memory, 'processes' => 12]], 'folders' => ['storage/app/broadcast' => 2097152]];
    }

    public function test_every_program_names_a_real_profile_and_real_bundles(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        foreach (BundlePrograms::PROGRAMS as $id => $program) {
            $this->assertStringContainsString('profiles: ["'.$program['profile'].'"]', $compose, "$id names a profile that is not in docker-compose.yml.");
            foreach ($program['services'] as $service) {
                $this->assertMatchesRegularExpression('/^  '.preg_quote($service, '/').':$/m', $compose, "$id names a service that is not in docker-compose.yml.");
            }
            foreach ($program['bundles'] as $bundle) {
                $this->assertNotNull(\App\Services\Node\Bundles::find($bundle), "$id names an unknown bundle.");
            }
            $this->assertGreaterThan(0, $program['estimate_mb']);
        }
        // The host step allows only these profiles. The list here stays inside that set.
        $script = (string) file_get_contents(base_path('scripts/ops/bundle_supervisor.py'));
        foreach (BundlePrograms::PROGRAMS as $program) {
            $this->assertStringContainsString('"'.$program['profile'].'"', $script);
        }
    }

    /**
     * Setup flow wave V2 (W-0781): each compose service has one owner program, so a stop of one
     * program never stops a service of another. The call server (livekit) belongs to call_server.
     */
    public function test_each_compose_service_has_one_owner_program(): void
    {
        foreach (BundlePrograms::owners() as $service => $programs) {
            $this->assertCount(1, $programs, "$service is named by ".implode(' and ', $programs).'.');
        }
        $this->assertSame(['call_server'], BundlePrograms::owners()['livekit']);
        $this->assertSame(['chat_calls'], BundlePrograms::owners()['matrix']);
        $this->assertSame(['chat_calls'], BundlePrograms::owners()['mas']);
        $this->assertSame(['call_server'], BundlePrograms::with('chat_calls'));
        $this->assertSame([], BundlePrograms::with('call_server'));
    }

    /**
     * Setup flow wave V2 (W-0781): matrix and mas carry a compose profile, so a plain
     * `docker compose up -d` (a later installer run) does not start them again after a stop.
     */
    public function test_the_chat_services_carry_the_voice_profile_in_compose(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        foreach (['matrix', 'mas', 'livekit'] as $service) {
            $this->assertSame(1, preg_match('/^  '.$service.':\R((?:    .*\R|\R)*?)(?=^  \S|\z)/m', $compose, $m), "$service is not a service in docker-compose.yml.");
            $this->assertMatchesRegularExpression('/^    profiles: \["voice"\]/m', $m[1], "$service has no voice profile.");
        }
    }

    public function test_a_chat_start_asks_for_the_call_server_and_a_chat_stop_leaves_it(): void
    {
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'chat_calls', 'action' => 'start'])->assertOk();
        $this->assertSame(['call_server', 'chat_calls'], DB::table('node_bundle_requests')->where('status', 'pending')->orderBy('program')->pluck('program')->all());
        $this->assertSame(['start'], DB::table('node_bundle_requests')->distinct()->pluck('action')->all());

        // The host takes the asked program first, then the call server.
        $first = $this->hostClaims();
        $this->assertSame('chat_calls', $first['program']);
        $this->assertSame(['matrix', 'mas'], $first['services']);
        $this->hostReports($first['id'], ['services' => ['matrix' => ['running' => true], 'mas' => ['running' => true]], 'folders' => []], 'Started.');
        $second = $this->hostClaims();
        $this->assertSame('call_server', $second['program']);
        $this->assertSame(['livekit'], $second['services']);
        $this->hostReports($second['id'], ['services' => ['livekit' => ['running' => true]], 'folders' => []], 'Started.');
        $this->assertTrue(app(BundlePrograms::class)->callsReady());

        // A stop of chat and calls asks for no stop of the call server.
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'chat_calls', 'action' => 'stop'])->assertOk();
        $pending = DB::table('node_bundle_requests')->where('status', 'pending')->get(['program', 'action']);
        $this->assertCount(1, $pending);
        $this->assertSame(['chat_calls', 'stop'], [$pending[0]->program, $pending[0]->action]);

        // The server tools of the setup flow (S7.4) say what runs.
        $tools = collect(app(BundlePrograms::class)->serverTools())->keyBy('id');
        $this->assertSame(BundlePrograms::SERVER_TOOLS, $tools->keys()->all());
        $this->assertSame('waiting', $tools['chat_calls']['state']);
        $this->assertSame('running', $tools['call_server']['state']);
        $this->assertSame('ready', $tools['stream_server']['state']);
        $this->assertSame(['call_server'], $tools['chat_calls']['with']);
    }

    public function test_the_operator_request_waits_for_the_host_and_a_person_cannot_ask(): void
    {
        $operator = $this->person('op@example.test', true);
        $dana = $this->person('dana@example.test');

        $this->actingAs($dana)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertForbidden();
        $this->assertSame(0, DB::table('node_bundle_requests')->count());

        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk()
            ->assertJsonPath('programs.0.id', 'stream_server')
            ->assertJsonPath('programs.0.health.waiting.action', 'start')
            ->assertJsonPath('programs.0.health.waiting.status', 'pending');
        $row = DB::table('node_bundle_requests')->first();
        $this->assertSame(['stream_server', 'start', 'pending', 'page', (string) $operator->id], [$row->program, $row->action, $row->status, $row->via, $row->requested_by]);

        // A second wish before the host ran replaces the first. The host never starts and stops in a row.
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'stop'])->assertOk();
        $this->assertSame(1, DB::table('node_bundle_requests')->count());
        $this->assertSame('stop', DB::table('node_bundle_requests')->value('action'));

        // A wrong program or action changes nothing.
        $this->postJson('/node/bundles/programs/request', ['program' => 'no_such', 'action' => 'start'])->assertNotFound();
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'delete'])->assertStatus(422);
        $this->assertSame(1, DB::table('node_bundle_requests')->count());

        // The host step takes the request and gets the compose plan. Nothing else waits after that.
        $plan = $this->hostClaims();
        $this->assertSame(['id' => $row->id, 'action' => 'stop', 'program' => 'stream_server', 'profile' => 'broadcast', 'services' => ['mediamtx'], 'folders' => ['storage/app/broadcast']], $plan);
        $this->assertSame('running', DB::table('node_bundle_requests')->value('status'));
        $this->assertSame([], $this->hostClaims());
    }

    public function test_adding_a_bundle_for_everyone_asks_the_host_to_start_its_program(): void
    {
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator)->postJson('/node/bundles/set', ['bundle' => 'streaming', 'scope' => 'node', 'action' => 'install'])->assertOk()
            ->assertJsonPath('programs.0.health.waiting.action', 'start');
        $row = DB::table('node_bundle_requests')->first();
        $this->assertSame(['stream_server', 'start', 'bundle'], [$row->program, $row->action, $row->via]);

        // A bundle with no program files no request.
        $this->postJson('/node/bundles/set', ['bundle' => 'tasks_notes', 'scope' => 'node', 'action' => 'install'])->assertOk();
        $this->assertSame(1, DB::table('node_bundle_requests')->count());

        // A person's own choice never asks the host.
        $dana = $this->person('dana@example.test');
        $this->actingAs($dana)->postJson('/node/bundles/set', ['bundle' => 'streaming', 'scope' => 'me', 'action' => 'remove'])->assertOk();
        $this->assertSame(1, DB::table('node_bundle_requests')->count());
    }

    public function test_the_health_result_is_shown_on_the_page_and_by_the_check(): void
    {
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator)->get('/node/bundles')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Bundles')
            ->has('programs', count(BundlePrograms::PROGRAMS))->where('can_programs', true)
            ->where('programs.0.health.state', 'unknown')->where('programs.0.health.ok', null)
            ->where('programs.0.health.lines.0', 'The host has not reported on this program yet.'));

        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();
        $plan = $this->hostClaims();
        $this->hostReports($plan['id'], $this->running(), 'Started.');

        $this->get('/node/bundles')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Bundles')
            ->where('programs.0.health.state', 'running')->where('programs.0.health.ok', true)->where('programs.0.health.waiting', null)
            ->where('programs.0.health.lines.0', 'The host reports it running.')
            ->where('programs.0.requests.0.status', 'done')->where('programs.0.requests.0.message', 'Started.'));

        // The check asks the program on its port now.
        $check = $this->postJson('/node/bundles/programs/check', ['program' => 'stream_server'])->assertOk()->assertJsonCount(1, 'checks')->json('checks.0');
        $this->assertTrue($check['ok']);
        $this->assertContains('It answers on port 1935.', $check['lines']);

        self::$answers = false;
        $check = $this->postJson('/node/bundles/programs/check', ['program' => 'stream_server'])->assertOk()->json('checks.0');
        $this->assertFalse($check['ok']);
        $this->assertContains('It does not answer on port 1935.', $check['lines']);

        // A container whose own health check fails is reported plainly.
        $this->hostReports(null, ['services' => ['mediamtx' => ['running' => true, 'health' => 'unhealthy']]], 'Report from the host timer.', false, 'stream_server');
        $check = $this->postJson('/node/bundles/programs/check', ['program' => 'stream_server'])->assertOk()->json('checks.0');
        $this->assertSame('unhealthy', $check['state']);
        $this->assertContains('The host reports it running, but its own health check fails.', $check['lines']);

        // A failed request says so.
        $this->postJson('/node/bundles/programs/request', ['program' => 'tunnel', 'action' => 'start'])->assertOk();
        $plan = $this->hostClaims();
        $this->hostReports($plan['id'], [], 'The tunnel has no token file.', true);
        $check = $this->postJson('/node/bundles/programs/check', ['program' => 'tunnel'])->assertOk()->json('checks.0');
        $this->assertFalse($check['ok']);
        $this->assertContains('The last request to start it did not succeed. The tunnel has no token file.', $check['lines']);
        // The tunnel only connects outward. The check does not probe it.
        $this->assertNull($check['answers']);

        // Everyone signed in reads the health. Only the operator gets the buttons.
        $dana = $this->person('dana@example.test');
        $this->actingAs($dana)->get('/node/bundles')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can_programs', false)->where('programs.0.health.state', 'unhealthy'));
        $this->postJson('/node/bundles/programs/check', [])->assertOk()->assertJsonCount(count(BundlePrograms::PROGRAMS), 'checks');
    }

    public function test_removing_stops_the_program_and_keeps_the_data_rows(): void
    {
        $operator = $this->person('op@example.test', true);
        $uid = (string) $operator->id;
        $this->actingAs($operator)->postJson('/node/bundles/set', ['bundle' => 'streaming', 'scope' => 'node', 'action' => 'install'])->assertOk();
        $start = $this->hostClaims();
        $this->hostReports($start['id'], $this->running(), 'Started.');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => 'rtmp', 'enabled' => true,
            'config' => json_encode(['url' => 'rtmp://example.test/live']), 'created_at' => now(), 'updated_at' => now()]);
        $samples = DB::table(NodeMeasure::TABLE)->count();
        $this->assertGreaterThan(0, $samples);

        // Blocking the bundle for everyone asks the host to stop its program.
        $this->postJson('/node/bundles/set', ['bundle' => 'streaming', 'scope' => 'node', 'action' => 'block'])->assertOk();
        $stop = $this->hostClaims();
        $this->assertSame('stop', $stop['action']);
        $this->hostReports($stop['id'], ['services' => ['mediamtx' => ['running' => false, 'health' => 'none']], 'folders' => ['storage/app/broadcast' => 2097152]], 'Stopped. The data is kept.');

        $check = $this->postJson('/node/bundles/programs/check', ['program' => 'stream_server'])->assertOk()->json('checks.0');
        $this->assertSame('stopped', $check['state']);
        $this->assertContains('The host reports it stopped. Its data is kept.', $check['lines']);

        // Nothing was deleted: the connection, the bundle choice, the earlier request and every measurement stay.
        $this->assertSame(1, DB::table('user_integrations')->where('user_id', $uid)->count());
        $this->assertSame('blocked', DB::table('node_bundles')->where(['owner' => 'node', 'bundle' => 'streaming'])->value('state'));
        $this->assertSame(['done', 'done'], DB::table('node_bundle_requests')->orderBy('requested_at')->pluck('status')->all());
        $this->assertGreaterThanOrEqual($samples, DB::table(NodeMeasure::TABLE)->count());

        // The operator starts it again. The same data folder is reported.
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();
        $again = $this->hostClaims();
        $this->hostReports($again['id'], $this->running(), 'Started.');
        $this->assertSame(2097152, $this->postJson('/node/bundles/programs/check', [])->json('programs.0.figures.disk_bytes'));
    }

    public function test_figures_are_marked_measured_or_estimate(): void
    {
        $operator = $this->person('op@example.test', true);
        $programs = app(BundlePrograms::class);

        // Nothing measured yet: the estimate is shown and marked. The data on disk is not measured.
        $figures = $programs->figures('stream_server');
        $this->assertSame(['memory_bytes' => 300 * 1048576, 'memory_kind' => 'estimate', 'memory_at' => null, 'disk_bytes' => null, 'disk_kind' => 'none', 'disk_at' => null], $figures);

        // The host reports a running container: its memory and its data folder are measured.
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();
        $plan = $this->hostClaims();
        $this->hostReports($plan['id'], $this->running('64MiB / 1GiB'), 'Started.');
        $figures = $programs->figures('stream_server');
        $this->assertSame('measured', $figures['memory_kind']);
        $this->assertSame(64 * 1048576, $figures['memory_bytes']);
        $this->assertNotNull($figures['memory_at']);
        $this->assertSame('measured', $figures['disk_kind']);
        $this->assertSame(2097152, $figures['disk_bytes']);
        $sample = DB::table(NodeMeasure::TABLE)->where('service', 'mediamtx')->whereNotNull('memory_bytes')->first();
        $this->assertSame(['bundle', 'measured', 1073741824], [$sample->source, $sample->memory_kind, (int) $sample->memory_limit_bytes]);

        // A row of the node measurement counts too: the call server measured by node:measure shows as measured.
        DB::table(NodeMeasure::TABLE)->insert(['id' => (string) Str::uuid(), 'service' => 'livekit', 'source' => 'host', 'memory_bytes' => 90 * 1048576,
            'memory_kind' => 'measured', 'memory_limit_bytes' => null, 'processes' => 9, 'disk_bytes' => null, 'detail' => null, 'sampled_at' => now()]);
        $this->get('/node/bundles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('programs.0.figures.memory_kind', 'measured')
            ->where('programs.1.id', 'chat_calls')
            ->where('programs.2.id', 'call_server')->where('programs.2.figures.memory_kind', 'measured')->where('programs.2.figures.memory_bytes', 90 * 1048576)
            ->where('programs.3.id', 'tunnel')->where('programs.3.figures.memory_kind', 'estimate'));

        // A report with a service or folder that is not the program's own is cleaned before it is stored.
        $this->hostReports(null, ['services' => ['postgres' => ['running' => true, 'memory' => '9GiB']], 'folders' => ['/etc' => 5]], 'Odd.', false, 'relay');
        $state = json_decode((string) DB::table('node_bundle_requests')->where('program', 'relay')->value('state'), true);
        $this->assertSame(['services' => ['relay' => ['running' => false, 'health' => 'missing', 'memory' => null, 'processes' => null]], 'folders' => []], $state);
        $this->assertSame(0, DB::table(NodeMeasure::TABLE)->where('service', 'postgres')->count());
    }

    public function test_calls_by_telephone_are_one_optional_program_with_no_open_port(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        $p = BundlePrograms::find('phone_calls');
        $this->assertSame([['phone_stream', 'livekit_sip'], 'phone', ['call_server'], []], [$p['services'], $p['profile'], $p['with'], $p['bundles']]);
        foreach ($p['services'] as $service) {
            $this->assertSame(1, preg_match('/^  '.$service.':\R((?:    .*\R|\R)*?)(?=^  \S|\z)/m', $compose, $m));
            $this->assertStringContainsString('profiles: ["phone"]', $m[1]);
            $this->assertStringContainsString('mem_limit:', $m[1]);
            $this->assertStringNotContainsString("\n    ports:", $m[1], 'No telephone port of the box is open to the outside.');
        }
        $this->assertStringContainsString('phone_room.py:/bridge/statecraft_voice/phone_room.py:ro', $compose);
        $this->assertStringContainsString('livekit/sip:v', $compose);
        $this->assertStringContainsString('REDIS_HOST: ${LIVEKIT_REDIS_HOST:-}', $compose, 'A box without this program starts its call server as before.');
        $this->assertStringContainsString('"phone_calls": [', (string) file_get_contents(base_path('scripts/ops/bundle_supervisor.py')));
    }

    public function test_a_check_keeps_a_waiting_start_and_a_lost_host_step_does_not_wait_for_ever(): void
    {
        $operator = $this->person('op@example.test', true);
        $programs = app(BundlePrograms::class);

        // A check asked while a start waits does not replace the start.
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'check'])->assertOk();
        $this->assertSame(['start'], DB::table('node_bundle_requests')->pluck('action')->all());

        // The host takes the start and never reports. The next request it takes closes the lost one.
        $lost = $this->hostClaims();
        $this->travel(1)->seconds();
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'stop'])->assertOk();
        $next = $this->hostClaims();
        $this->assertSame('stop', $next['action']);
        $this->assertSame('failed', DB::table('node_bundle_requests')->where('id', $lost['id'])->value('status'));
        $this->hostReports($next['id'], ['services' => ['mediamtx' => ['running' => false, 'health' => 'none']]], 'Stopped. The data is kept.');
        $this->assertNull($programs->health('stream_server')['waiting']);

        // A waiting row of a program this version does not know is closed and does not hold up the next row.
        DB::table('node_bundle_requests')->insert(['id' => (string) Str::uuid(), 'program' => 'gone', 'action' => 'start', 'status' => 'pending', 'via' => 'page',
            'requested_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/node/bundles/programs/request', ['program' => 'tunnel', 'action' => 'start'])->assertOk();
        $this->assertSame('tunnel', $this->hostClaims()['program']);
        $this->assertSame('failed', DB::table('node_bundle_requests')->where('program', 'gone')->value('status'));

        // Only the newest timer report of a program is kept.
        $this->hostReports(null, [], 'Report from the host timer.', false, 'relay');
        $this->hostReports(null, [], 'Report from the host timer.', false, 'relay');
        $this->assertSame(1, DB::table('node_bundle_requests')->where('program', 'relay')->count());
    }

    /**
     * W-0526: two copies of the host step (the system service and a run by hand) never close each
     * other's request. A step that names a lease holds the program until the lease runs out; the
     * other copy leaves that program waiting and takes the next program. After the lease runs out
     * the held request counts as lost and is closed, as before.
     */
    public function test_two_host_steps_do_not_close_each_others_request(): void
    {
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();

        // Copy A takes the start and holds it ten minutes.
        $a = $this->hostClaims(600);
        $this->assertSame('stream_server', $a['program']);
        $this->assertNotNull(DB::table('node_bundle_requests')->where('id', $a['id'])->value('lease_until'));

        // While A works, a stop of the same program and a start of the tunnel are asked.
        $this->travel(1)->seconds();
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'stop'])->assertOk();
        $this->travel(1)->seconds();
        $this->postJson('/node/bundles/programs/request', ['program' => 'tunnel', 'action' => 'start'])->assertOk();

        // Copy B leaves the held program alone and takes the tunnel. A's request is still running.
        $b = $this->hostClaims(600);
        $this->assertSame('tunnel', $b['program']);
        $this->assertSame('running', DB::table('node_bundle_requests')->where('id', $a['id'])->value('status'));
        $this->assertSame([], $this->hostClaims(600));

        // A reports: its request closes as done, not as lost.
        $this->hostReports($a['id'], $this->running(), 'Started.');
        $this->assertSame('done', DB::table('node_bundle_requests')->where('id', $a['id'])->value('status'));

        // Now the waiting stop is taken.
        $stop = $this->hostClaims(600);
        $this->assertSame(['stream_server', 'stop'], [$stop['program'], $stop['action']]);

        // A step that never reports holds the program only until its lease runs out.
        $this->travel(1)->seconds();
        $this->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();
        $this->assertSame([], $this->hostClaims(600));
        $this->travel(601)->seconds();
        $next = $this->hostClaims(600);
        $this->assertSame(['stream_server', 'start'], [$next['program'], $next['action']]);
        $this->assertSame('failed', DB::table('node_bundle_requests')->where('id', $stop['id'])->value('status'));

        // A lease that is not a whole number of seconds is refused.
        $this->assertSame(1, Artisan::call('node:bundle-host', ['step' => 'claim', '--lease' => 'soon']));
    }
}
