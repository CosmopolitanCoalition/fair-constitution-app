<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Admin\Actions\ClearRouteCache;
use App\Services\Admin\AdminCommands;
use App\Services\Assistant\Approvals;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0552 and W-0553. Maintenance actions come from a fixed catalogue, run for the node owner only,
 * never on a shared display, and a change waits for the owner's yes. The assistant lab keeps the
 * owner's notes and exports them as plain text.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class AdminCommandLabTest extends TestCase
{
    /** Counts the runs of the stand-in change action. */
    private \ArrayObject $ran;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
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
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_14_140000_create_display_pins_table', '2026_12_15_170000_create_display_settings_table',
            '2026_12_16_170000_create_admin_command_runs_and_lab_notes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model in the fixture, and the failed jobs list is read from the fixture connection.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'queue.failed.database' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The change action of these tests is a stand-in that counts its runs and changes nothing on the box.
        $this->ran = $ran = new \ArrayObject(['n' => 0]);
        $this->app->bind(ClearRouteCache::class, fn () => new class($ran) extends ClearRouteCache
        {
            public function __construct(private \ArrayObject $ran) {}

            public function run(array $args): string
            {
                $this->ran['n']++;

                return 'Cleared. token=abc123';
            }
        });
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_a_person_who_is_not_the_owner_is_refused(): void
    {
        $dana = $this->person('dana@example.test');

        // The catalogue is readable. The record and the actions are not.
        $this->actingAs($dana)->get('/node/commands')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Commands')
            ->where('can_use', false)->has('actions', count(AdminCommands::ACTIONS))->has('runs', 0));
        $this->getJson('/node/commands/data')->assertForbidden();
        $this->postJson('/node/commands/run', ['action' => 'disk_use'])->assertForbidden();
        $this->postJson('/node/commands/run', ['action' => 'clear_route_cache'])->assertForbidden();

        $this->get('/node/lab')->assertForbidden();
        $this->get('/node/lab/export')->assertForbidden();
        $this->postJson('/node/lab', ['kind' => 'idea', 'body' => 'x'])->assertForbidden();

        $this->assertSame(0, DB::table('admin_command_runs')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('assistant_lab_notes')->count());
        $this->assertSame(0, $this->ran['n']);
    }

    public function test_a_shared_display_is_refused_even_for_the_owner(): void
    {
        $owner = $this->person('op@example.test', true);

        // A display the owner signed in to fully.
        $this->actingAs($owner)->withSession(['kiosk' => true, 'jarvis_shell' => true]);
        $this->postJson('/node/commands/run', ['action' => 'disk_use'])->assertForbidden();
        $this->getJson('/node/commands/data')->assertForbidden();
        $this->get('/node/lab')->assertForbidden();
        $this->postJson('/node/lab', ['kind' => 'idea', 'body' => 'x'])->assertForbidden();
        $reply = $this->postJson('/node/assistant/chat', ['message' => 'Please clear the route cache'])->assertOk()->json();
        $this->assertSame('admin-display', $reply['denied']);

        // A display a PIN opened.
        $this->withSession(['kiosk' => true, 'display' => ['opened_by' => 'pin']]);
        $this->postJson('/node/commands/run', ['action' => 'disk_use'])->assertForbidden();

        $this->assertSame(0, DB::table('admin_command_runs')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('assistant_lab_notes')->count());
        $this->assertSame(0, $this->ran['n']);
    }

    public function test_an_unknown_action_or_a_wrong_value_is_refused_and_nothing_runs(): void
    {
        $owner = $this->person('op@example.test', true);

        $this->actingAs($owner)->postJson('/node/commands/run', ['action' => 'rm -rf /'])->assertStatus(422);
        $this->postJson('/node/commands/run', ['action' => 'shell', 'args' => ['command' => 'ls']])->assertStatus(422);
        $this->postJson('/node/commands/run', [])->assertStatus(422);
        // The retry action takes a job id and nothing else.
        $this->postJson('/node/commands/run', ['action' => 'retry_failed_job', 'args' => ['job' => '1; drop table users']])->assertStatus(422);

        $this->assertNull(app(AdminCommands::class)->action('shell'));
        $this->assertNull(app(AdminCommands::class)->match('What is the weather today?'));
        $this->assertSame(0, DB::table('admin_command_runs')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());
    }

    public function test_a_read_action_runs_at_once_and_is_recorded(): void
    {
        $owner = $this->person('op@example.test', true);

        $res = $this->actingAs($owner)->postJson('/node/commands/run', ['action' => 'disk_use'])->assertOk()->json();
        $this->assertSame('done', $res['result']['status']);
        $this->assertNull($res['result']['approval']);
        $this->assertNotSame('', (string) $res['result']['text']);

        $row = DB::table('admin_command_runs')->first();
        $this->assertSame($owner->id, $row->user_id);
        $this->assertSame('disk_use', $row->action);
        $this->assertSame('done', $row->status);
        $this->assertSame('page', $row->via);
        $this->assertSame($res['result']['text'], $row->output);
        $this->assertNotNull($row->finished_at);
        $this->assertSame(0, DB::table('assistant_approvals')->count(), 'A read needs no approval.');

        // The record reaches the owner's page.
        $this->assertSame('disk_use', $res['runs'][0]['action']);
        $this->getJson('/node/commands/data')->assertOk()->assertJsonPath('runs.0.status', 'done')->assertJsonPath('can_use', true);
    }

    public function test_a_change_action_waits_for_approval_then_runs_once_and_is_recorded(): void
    {
        $owner = $this->person('op@example.test', true);

        $res = $this->actingAs($owner)->postJson('/node/commands/run', ['action' => 'clear_route_cache'])->assertOk()->json();
        $this->assertSame('waiting', $res['result']['status']);
        $this->assertStringContainsString('php artisan route:clear', (string) $res['result']['approval']['detail'], 'The approval shows exactly what will run.');
        $this->assertSame('high', $res['result']['approval']['risk']);
        $id = $res['result']['approval']['id'];
        $this->assertSame(0, $this->ran['n'], 'Nothing runs before the yes.');
        $this->assertSame('waiting', DB::table('admin_command_runs')->value('status'));
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $id)->value('status'));

        // The same change asked again is filed once.
        $again = $this->postJson('/node/commands/run', ['action' => 'clear_route_cache'])->assertOk()->json();
        $this->assertSame($id, $again['result']['approval']['id']);
        $this->assertSame(1, DB::table('admin_command_runs')->count());

        // A spoken yes does not approve it.
        $this->assertStringContainsString('screen', (string) app(Approvals::class)->spoken($owner->id, 'approve'));
        $this->assertSame(0, $this->ran['n']);

        // A shared display does not decide it.
        $this->withSession(['kiosk' => true]);
        $this->postJson('/workspace/overlay/decide', ['id' => $id, 'approve' => true])->assertForbidden();
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $id)->value('status'));
        $this->assertSame(0, $this->ran['n']);

        // The owner approves on their own screen. The action runs once and the result is kept, with the key hidden.
        $this->withSession(['kiosk' => false]);
        $done = $this->postJson('/workspace/overlay/decide', ['id' => $id, 'approve' => true])->assertOk()->json();
        $this->assertSame('Cleared. token=[hidden]', $done['ran']);
        $this->assertSame(1, $this->ran['n']);
        $row = DB::table('admin_command_runs')->first();
        $this->assertSame('done', $row->status);
        $this->assertSame($owner->id, $row->user_id);
        $this->assertSame('php artisan route:clear', $row->preview);
        $this->assertSame('Cleared. token=[hidden]', $row->output);

        // A second yes finds nothing to decide.
        $this->postJson('/workspace/overlay/decide', ['id' => $id, 'approve' => true])->assertStatus(409);
        $this->assertSame(1, $this->ran['n']);
    }

    public function test_a_rejected_change_never_runs(): void
    {
        $owner = $this->person('op@example.test', true);

        $res = $this->actingAs($owner)->postJson('/node/commands/run', ['action' => 'clear_route_cache'])->assertOk()->json();
        $this->postJson('/workspace/overlay/decide', ['id' => $res['result']['approval']['id'], 'approve' => false])->assertOk()->assertJsonPath('ran', null);

        $this->assertSame(0, $this->ran['n']);
        $this->assertSame('rejected', DB::table('admin_command_runs')->value('status'));
    }

    public function test_the_owner_asks_the_assistant_and_another_persons_approval_is_not_theirs(): void
    {
        $owner = $this->person('op@example.test', true);
        $other = $this->person('op2@example.test', true);

        $read = $this->actingAs($owner)->postJson('/node/assistant/chat', ['message' => 'Show disk use, please.'])->assertOk()->json();
        $this->assertSame('admin', $read['tool']);
        $this->assertNull($read['denied']);
        $this->assertSame('chat', DB::table('admin_command_runs')->where('action', 'disk_use')->value('via'));

        $change = $this->postJson('/node/assistant/chat', ['message' => 'Clear the route cache'])->assertOk()->json();
        $this->assertSame('approval-pending', $change['denied']);
        $this->assertSame(['id', 'title', 'detail', 'risk', 'expires_at'], array_keys($change['approval']));
        $this->assertSame(0, $this->ran['n']);

        // A second owner account cannot decide a request that is not theirs.
        $this->actingAs($other)->postJson('/workspace/overlay/decide', ['id' => $change['approval']['id'], 'approve' => true])->assertStatus(409);
        $this->assertSame(0, $this->ran['n']);
        $this->getJson('/node/commands/data')->assertOk()->assertJsonCount(0, 'runs');
    }

    public function test_the_owner_keeps_lab_notes_and_exports_them(): void
    {
        $owner = $this->person('op@example.test', true);
        $other = $this->person('op2@example.test', true);
        $turn = (string) Str::uuid();
        $foreign = (string) Str::uuid();
        foreach ([[$owner, $turn, 'The meeting is on Tuesday.'], [$other, $foreign, 'Not yours.']] as [$who, $messageId, $body]) {
            $conversation = (string) Str::uuid();
            DB::table('assistant_conversations')->insert(['id' => $conversation, 'user_id' => $who->id, 'title' => 'T', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('assistant_messages')->insert(['id' => $messageId, 'conversation_id' => $conversation, 'user_id' => $who->id, 'role' => 'assistant', 'body' => $body, 'created_at' => now()]);
        }

        $this->actingAs($owner)->get('/node/lab')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Lab')
            ->where('ready', true)->has('notes', 0)->has('turns', 1)->where('turns.0.id', $turn));

        $this->postJson('/node/lab', ['kind' => 'idea', 'body' => 'Read my shopping list aloud.'])->assertOk()->assertJsonCount(1, 'notes');
        $this->postJson('/node/lab', ['kind' => 'fault', 'body' => 'You got this wrong. It is on Wednesday.', 'turn_id' => $turn])->assertOk()->assertJsonCount(2, 'notes');
        // A turn of another person cannot be attached. A kind outside the list is refused.
        $this->postJson('/node/lab', ['kind' => 'fault', 'body' => 'x', 'turn_id' => $foreign])->assertStatus(422);
        $this->postJson('/node/lab', ['kind' => 'order', 'body' => 'x'])->assertStatus(422);
        $this->assertSame(2, DB::table('assistant_lab_notes')->count());

        $fault = DB::table('assistant_lab_notes')->where('kind', 'fault')->first();
        $this->assertSame($turn, $fault->turn_id);
        $this->assertSame('The meeting is on Tuesday.', $fault->turn_text);
        $this->assertSame('open', $fault->status);

        $file = $this->get('/node/lab/export')->assertOk();
        $this->assertStringContainsString('text/plain', (string) $file->headers->get('Content-Type'));
        $text = (string) $file->getContent();
        $this->assertStringContainsString('Read my shopping list aloud.', $text);
        $this->assertStringContainsString('Turn id: '.$turn, $text);
        $this->assertStringContainsString('The meeting is on Tuesday.', $text);

        // The owner sets a status. A dropped note leaves the file. Another account cannot touch the note.
        $idea = DB::table('assistant_lab_notes')->where('kind', 'idea')->value('id');
        $this->patchJson("/node/lab/$idea", ['status' => 'dropped'])->assertOk();
        $this->patchJson("/node/lab/$idea", ['status' => 'approved'])->assertStatus(422);
        $this->assertStringNotContainsString('shopping list', (string) $this->get('/node/lab/export')->getContent());
        $this->actingAs($other)->patchJson("/node/lab/{$fault->id}", ['status' => 'done'])->assertNotFound();
        $this->assertStringNotContainsString('Wednesday', (string) $this->get('/node/lab/export')->getContent());
        $this->assertSame('open', DB::table('assistant_lab_notes')->where('id', $fault->id)->value('status'));
    }
}
