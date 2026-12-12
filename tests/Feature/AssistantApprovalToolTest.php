<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Node\NodeChoices;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An assistant tool that acts (books an event) files an approval request. It runs once, after the
 * person approves on their screen, and only while the tool is still allowed.
 */
class AssistantApprovalToolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => 'a@example.test', 'password' => Hash::make('pw'), 'timezone' => 'America/New_York', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function ask(string $uid, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, 'schedule', $args, 'model');
    }

    public function test_booking_waits_for_approval_then_runs_once(): void
    {
        $u = $this->user();
        $args = ['title' => 'Lunch with Sam', 'starts_at' => '2027-03-05 12:00', 'minutes' => 45];
        // By default the assistant only reads the calendar. Booking is refused until the person gives the write right.
        $this->assertSame('missing-right-write', $this->ask($u->id, $args)['denied']);
        app(NodeChoices::class)->put($u->id, 'stores', ['stores' => ['calendar' => ['assistant' => ['read', 'write']]]]);

        $this->assertNull($this->ask($u->id, ['title' => 'Lunch'])['denied']);
        $this->assertSame(0, DB::table('assistant_approvals')->count(), 'An incomplete request files nothing.');

        $this->assertSame('approval-pending', $this->ask($u->id, $args)['denied']);
        $this->ask($u->id, $args);
        $this->assertSame(1, DB::table('assistant_approvals')->count(), 'The same request is filed once.');
        $this->assertSame(0, DB::table('personal_events')->count());
        $id = DB::table('assistant_approvals')->value('id');

        $state = $this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $id, 'approve' => true])->assertOk()->json();
        $this->assertStringContainsString('Booked: Lunch with Sam', $state['ran']);
        $e = DB::table('personal_events')->first();
        $this->assertSame('2027-03-05 17:00:00', $e->starts_at, 'Noon in New York is stored as 17:00 UTC.');
        $this->assertSame('2027-03-05 17:45:00', $e->ends_at);
        $this->assertNull(app(AssistantService::class)->runApproved($u->id, $id), 'An approved request runs once.');
        $this->assertSame(1, DB::table('personal_events')->count());
    }

    public function test_a_rejected_request_and_a_revoked_right_book_nothing(): void
    {
        $u = $this->user();
        $choices = app(NodeChoices::class);
        $choices->put($u->id, 'stores', ['stores' => ['calendar' => ['assistant' => ['read', 'write']]]]);
        $this->ask($u->id, ['title' => 'One', 'starts_at' => '2027-03-05 09:00']);
        $this->ask($u->id, ['title' => 'Two', 'starts_at' => '2027-03-06 09:00']);
        [$one, $two] = DB::table('assistant_approvals')->orderBy('title')->orderBy('created_at')->pluck('id')->all();

        $this->assertNull($this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $one, 'approve' => false])->assertOk()->json('ran'));
        // The right is taken away after the request was made. Approving it then books nothing.
        $choices->put($u->id, 'stores', ['stores' => ['calendar' => ['assistant' => ['read']]]]);
        $ran = $this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $two, 'approve' => true])->assertOk()->json('ran');
        $this->assertStringContainsString('not given the assistant that right', $ran);
        $this->assertSame(0, DB::table('personal_events')->count());
    }
}
