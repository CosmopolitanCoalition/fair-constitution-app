<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Admin\Lab\BoxAdmin;
use App\Services\Admin\Lab\HostBoxAdmin;
use App\Services\Assistant\Brain\HostAgentProcess;
use App\Services\Assistant\Brain\HostBridge;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0553: the change lab on a box where the app runs in a container.
 *
 * There the working copy and the live tree are on the host. The lab sends each of its fixed verbs
 * to the box service on the same machine (POST /lab, device-control/host_lab.py), which runs
 * box_admin.py in the host account. This test runs the real ChangeLab and the real HostBoxAdmin.
 * The box service is a stand-in behind Http::fake that answers the way box_admin.py does. The
 * Python side has its own pins: device-control/test_host_lab.py.
 *
 * Proven here: a change is staged and checked and nothing is deployed; the deploy step goes out only
 * after the owner approves that exact diff; the rollback step goes out on the owner's word; the call
 * carries a verb and its values and never a command; a box that has not allowed the lab says so in
 * plain words; outside a container the program runs on this machine as before.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class ChangeLabBridgeTest extends TestCase
{
    private const BOX = 'http://box.example.test:8765';

    /** @var list<array<string, mixed>> every call the stand-in box service received */
    private array $sent = [];

    /** The diff in the working copy on the host. */
    private string $tree = '';

    /** The reason the stand-in refuses with, or null when it runs the verb. */
    private ?string $refuse = null;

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
        Schema::dropIfExists('coding_agent_runs');
        Schema::dropIfExists('coding_agent_settings');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_14_140000_create_display_pins_table', '2026_12_15_170000_create_display_settings_table',
            '2026_12_16_160000_create_coding_agent_tables', '2026_12_16_170000_create_admin_command_runs_and_lab_notes',
            '2027_01_03_190000_create_change_lab_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'queue.failed.database' => null,
            // The fact of a container, said by the setting: the box service is set and the bridge is on.
            'assistant.program.bridge' => 'on', 'services.device.url' => self::BOX, 'services.device.token' => 'box-token-for-tests-only']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        Http::fake(function (OutRequest $r) {
            if ($r->url() !== self::BOX.'/lab') {
                return Http::response(['error' => 'not faked'], 500);
            }
            $d = $r->data();
            $this->sent[] = $d + ['_token' => $r->header('X-Device-Token')[0] ?? null];
            if ($this->refuse !== null) {
                return Http::response(['error' => 'refused', 'reason' => $this->refuse], $this->refuse === 'busy' ? 429 : 409);
            }
            $hash = hash('sha256', $this->tree);
            $said = match ($d['verb']) {
                'tree-status' => ['ok' => true, 'tree' => true, 'base' => str_repeat('a', 40), 'agent' => false, 'agent_program' => null, 'php' => true],
                'tree-open' => ['ok' => true, 'base' => str_repeat('a', 40)],
                'tree-diff' => ['ok' => true, 'diff' => $this->tree, 'files' => ['app/Services/Feed/Example.php'], 'hash' => $hash],
                'tree-check' => ['ok' => true, 'hash' => $hash, 'checks' => [['name' => 'php -l app/Services/Feed/Example.php', 'ok' => true, 'output' => 'No syntax errors detected']]],
                // Like the real deploy step: the diff on standard input and the working copy must both hold the approved hash.
                'tree-apply' => hash('sha256', (string) $d['input']) === $d['args'][2] && $hash === $d['args'][2]
                    ? ['ok' => true, 'base' => str_repeat('a', 40), 'db_marker' => null, 'rollback' => ['box_admin.py', 'lab', 'tree-rollback', $d['args'][0]], 'output' => 'backup made, change applied']
                    : ['ok' => false, 'error' => 'The change is not the approved one.'],
                'tree-rollback' => ['ok' => true, 'base' => str_repeat('a', 40), 'output' => 'rolled back'],
                default => ['ok' => false, 'error' => 'unknown verb'],
            };

            return Http::response(['started' => true, 'exit' => $said['ok'] ? 0 : 1, 'output' => "a line of the program\n".json_encode($said)."\n", 'errors' => '', 'timed_out' => false, 'cut' => false]);
        });
    }

    private function owner(): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Op', 'email' => 'op@example.test', 'password' => Hash::make('pw'), 'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function diff(string $line = 'return 2;'): string
    {
        $path = 'app/Services/Feed/Example.php';

        return "diff --git a/$path b/$path\nindex 1111111..2222222 100644\n--- a/$path\n+++ b/$path\n@@ -1,2 +1,2 @@\n-return 1;\n+$line\n";
    }

    /** @return list<string> the verbs the box service received, in order */
    private function verbs(): array
    {
        return array_column($this->sent, 'verb');
    }

    /** The owner switches the lab on and stages the change that is in the working copy. Returns the proposal row. */
    private function staged(User $owner, array $tests = []): object
    {
        $this->actingAs($owner);
        $this->postJson('/node/lab/changes/settings', ['enabled' => true])->assertOk();
        $id = $this->postJson('/node/lab/changes/stage', ['summary' => 'Change the example', 'tests' => $tests])->assertOk()->json('proposal');

        return DB::table('change_lab_proposals')->where('id', $id)->first();
    }

    public function test_in_a_container_the_lab_uses_the_box_service(): void
    {
        $box = app(BoxAdmin::class);
        $this->assertInstanceOf(HostBoxAdmin::class, $box);
        $this->assertTrue($box->bridged());
        $status = $box->status();
        $this->assertTrue($status['ok'] && $status['tree'] && $status['php']);
        $this->assertSame(['tree-status'], $this->verbs());
        // The call carries the verb, its values, the input and the limits, with the key of the box. Never a command.
        $this->assertSame(['_token', 'args', 'input', 'max_bytes', 'seconds', 'verb'], collect($this->sent[0])->keys()->sort()->values()->all());
        $this->assertSame('box-token-for-tests-only', $this->sent[0]['_token']);
        $this->assertSame([], $this->sent[0]['args']);
    }

    public function test_a_change_is_staged_and_checked_and_nothing_is_deployed_before_the_owner_approves(): void
    {
        $this->tree = $this->diff();
        $p = $this->staged($this->owner(), ['tests/Feature/HouseholdTest.php']);

        $this->assertSame('staged', $p->status);
        $this->assertSame($this->tree, $p->diff);
        $this->assertSame(hash('sha256', $this->tree), $p->diff_hash);
        $this->assertSame('No syntax errors detected', json_decode($p->checks, true)[0]['output']);
        // The working copy was read and checked on the host. The named test went as a value of the check verb.
        $this->assertContains('tree-diff', $this->verbs());
        $check = collect($this->sent)->firstWhere('verb', 'tree-check');
        $this->assertSame(['tests/Feature/HouseholdTest.php'], $check['args']);
        // No deploy step left the node.
        $this->assertNotContains('tree-apply', $this->verbs());
        $this->assertNotContains('tree-rollback', $this->verbs());
    }

    public function test_the_deploy_step_goes_out_only_after_the_owner_approves_that_exact_diff(): void
    {
        $this->tree = $this->diff();
        $owner = $this->owner();
        $p = $this->staged($owner);

        // A wrong hash is not an approval: nothing goes out.
        $this->postJson("/node/lab/changes/{$p->id}/approve", ['hash' => str_repeat('0', 64)])->assertStatus(409);
        $this->assertNotContains('tree-apply', $this->verbs());

        $this->postJson("/node/lab/changes/{$p->id}/approve", ['hash' => $p->diff_hash])->assertOk();
        $apply = collect($this->sent)->firstWhere('verb', 'tree-apply');
        $this->assertSame([$p->id, '--hash', $p->diff_hash], $apply['args']);
        $this->assertSame($this->tree, $apply['input']);
        $row = DB::table('change_lab_proposals')->where('id', $p->id)->first();
        $this->assertSame('applied', $row->status);
        $this->assertSame($owner->id, $row->approved_by);
        // The step that undoes it is recorded with the change.
        $this->assertSame('box_admin.py lab tree-rollback '.$p->id, $row->rollback_command);

        // The owner rolls back: one rollback verb with the id of the change.
        $this->postJson('/node/lab/changes/rollback')->assertOk()->assertJsonPath('rolled', $p->id);
        $this->assertSame([$p->id], collect($this->sent)->firstWhere('verb', 'tree-rollback')['args']);
        $this->assertSame('rolled_back', DB::table('change_lab_proposals')->where('id', $p->id)->value('status'));
    }

    public function test_a_working_copy_that_changed_after_the_approval_is_not_deployed(): void
    {
        $this->tree = $this->diff();
        $p = $this->staged($this->owner());
        // The working copy changes on the host after the owner read the diff.
        $this->tree = $this->diff('return 3;');
        $this->postJson("/node/lab/changes/{$p->id}/approve", ['hash' => $p->diff_hash])->assertOk();
        $this->assertNotSame('applied', DB::table('change_lab_proposals')->where('id', $p->id)->value('status'));
    }

    public function test_a_box_that_has_not_allowed_the_lab_says_so(): void
    {
        $this->tree = $this->diff();
        $this->refuse = 'lab-off';
        $p = $this->staged($this->owner());
        $this->assertSame('failed', $p->status);
        $this->assertStringContainsString('python3 host-admin/box_admin.py lab bridge-on', (string) $p->result);
        $this->assertSame(['tree-diff'], array_values(array_intersect($this->verbs(), ['tree-diff', 'tree-check', 'tree-apply'])));

        // A lab step that already runs: the owner reads that, and nothing is applied.
        $this->refuse = 'busy';
        $this->assertSame('The lab already runs another step. Wait until it ends, then try again.', app(BoxAdmin::class)->open()['error']);
        // Each sentence the owner may read is in the English catalogue.
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $reasons = (new \ReflectionClassConstant(HostBoxAdmin::class, 'BRIDGE_REASONS'))->getValue();
        foreach ([...array_values($reasons), 'The box service refused the lab step.'] as $sentence) {
            $this->assertArrayHasKey($sentence, $catalogue);
        }
    }

    public function test_a_verb_outside_the_list_never_leaves_the_node(): void
    {
        $bridge = app(HostBridge::class);
        foreach ([['run', 'rm -rf /'], ['agent-set', 'sh'], ['bridge-on'], ['stage', 'x'], []] as $verb) {
            $this->assertSame('bad-verb', $bridge->lab($verb, '', 30, 4096)['reason']);
        }
        $this->assertSame([], $this->sent);
        // The list is the list of the box service.
        preg_match('/^VERBS = \(([^)]*)\)/m', (string) file_get_contents(base_path('device-control/host_lab.py')), $m);
        preg_match_all('/"([a-z-]+)"/', $m[1] ?? '', $names);
        $this->assertSame(HostBridge::LAB_VERBS, $names[1]);
    }

    public function test_outside_a_container_the_program_runs_on_this_machine(): void
    {
        config(['assistant.program.bridge' => 'off']);
        $process = new class extends HostAgentProcess
        {
            public array $calls = [];

            public function run(array $argv, string $folder, string $input, int $seconds, int $maxBytes): array
            {
                $this->calls[] = $argv;

                return ['exit' => 0, 'output' => json_encode(['ok' => true, 'tree' => true, 'base' => str_repeat('b', 40), 'agent' => false, 'php' => true]), 'errors' => '', 'timed_out' => false, 'cut' => false, 'started' => true];
            }
        };
        $this->app->instance(HostAgentProcess::class, $process);
        $box = app(HostBoxAdmin::class);
        $this->assertFalse($box->bridged());
        $this->assertSame(str_repeat('b', 40), $box->status()['base']);
        $this->assertSame([[(string) config('change_lab.python', 'python3'), base_path('host-admin/box_admin.py'), 'lab', 'tree-status']], $process->calls);
        $this->assertSame([], $this->sent);
    }
}
