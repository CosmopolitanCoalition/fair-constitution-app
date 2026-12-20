<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Board;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Forms\FormTools;
use App\Services\AuditService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0909: a member of a board files a motion of the organization (F-ORG-012) by voice
 * and confirms it by voice, against the real handler.
 *
 * Runs on the sqlite fixture connection, on the tables of OrgProceedingsTest with the tables of
 * the assistant. What runs for real: the form engine, the internal motion handler, the body
 * proceedings service, the permission check of the assistant, the approval card, the spoken
 * read-back and the page route POST /organizations/{organization}/proceedings. Two parts are
 * doubles, as in OrgProceedingsTest: the audit append writes one plain row, and every signed-in
 * person holds R-01 (the handler asks for no other role; the body's own rule decides).
 */
class AssistantBoardMotionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);
        foreach (['board_seats', 'boards', 'org_memberships', 'organizations', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2027_01_04_170000_create_body_proceedings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('instance_class')->default('production');
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type')->default('informal');
            $t->string('name');
            $t->string('slug');
            $t->boolean('is_cgc')->default(false);
            $t->boolean('ip_is_public_domain')->default(false);
            $t->boolean('public_domain_charter')->default(false);
            $t->uuid('agent_user_id')->nullable();
            $t->string('structure')->nullable();
            $t->string('status')->default('active');
            $t->uuid('board_id')->nullable();
            $t->text('settings')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('kind')->default('member');
            $t->string('status')->default('applied');
            $t->timestampTz('applied_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('boards', function ($t) {
            $t->uuid('id')->primary();
            $t->string('boardable_type');
            $t->uuid('boardable_id');
            $t->integer('owner_seats')->default(1);
            $t->integer('worker_seats')->default(0);
            $t->uuid('chair_seat_id')->nullable();
            $t->boolean('composition_valid')->default(true);
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('board_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('board_id');
            $t->uuid('holder_user_id')->nullable();
            $t->string('seat_class')->default('owner_elected');
            $t->string('status')->default('seated');
            $t->integer('seat_no')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                $seq = DB::table('audit_log')->insertGetId(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason], 'seq');

                return (new AuditEntry)->forceFill(['seq' => $seq, 'id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower($name).'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** An organization with a board of the given people. The first is its agent. Returns the organization id. */
    private function organization(array $board): string
    {
        $org = (string) Str::uuid();
        $boardId = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Riverside Club', 'slug' => 'riverside-'.Str::random(5), 'agent_user_id' => $board[0]->id,
            'board_id' => $boardId, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('boards')->insert(['id' => $boardId, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org, 'status' => 'active',
            'owner_seats' => count($board), 'created_at' => now(), 'updated_at' => now()]);
        foreach ($board as $i => $holder) {
            DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $boardId, 'holder_user_id' => $holder->id, 'status' => 'seated',
                'seat_no' => $i + 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $holder->id, 'kind' => 'member',
                'status' => 'active', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $org;
    }

    /** One tool call of the assistant, through the one permission check. */
    private function tool(string $uid, array $values): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, FormTools::FILE_TOOL, ['form_id' => 'F-ORG-012', 'values' => $values], 'model');
    }

    /** The motion with this text, without the columns that differ by person and by time. */
    private function motion(string $text): ?array
    {
        $row = DB::table('body_motions')->where('text', $text)->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        foreach (['id', 'text', 'proposed_by', 'opened_at', 'closes_at', 'decided_at', 'created_at', 'updated_at'] as $k) {
            unset($row[$k]);
        }
        $voters = json_decode((string) $row['voters'], true);
        sort($voters);
        $row['voters'] = $voters;

        return $row;
    }

    /** The record entries of the form, oldest first: [actor, rejected, how it was confirmed]. */
    private function filings(): array
    {
        return DB::table('audit_log')->where('ref', 'F-ORG-012')->orderBy('seq')->get()
            ->map(fn ($e) => [(string) $e->actor_user_id, (bool) $e->rejected, json_decode((string) $e->payload, true)['_confirmed_by'] ?? null])->all();
    }

    public function test_a_board_member_says_a_motion_and_a_spoken_yes_files_it_once_equal_to_the_motion_of_the_page(): void
    {
        [$ada, $bo] = [$this->person('Ada'), $this->person('Bo')];
        $org = $this->organization([$ada, $bo]);
        $approvals = app(Approvals::class);

        $asked = $this->tool($ada->id, ['action' => 'propose', 'body_type' => 'organization', 'body_id' => $org, 'text' => 'Buy the van.']);
        $this->assertSame('approval-pending', $asked['denied'], (string) $asked['text']);
        $this->assertSame('high', $asked['approval']['risk']);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $ada->id)->value('id');

        // A yes before the read-back answers nothing.
        $this->assertNull($approvals->spoken($ada->id, 'yes', 'key-one'));
        // The box reads the motion back. It says the form and the text. It says no id.
        $read = (string) $approvals->spoken($ada->id, 'approve', 'key-one');
        $this->assertStringContainsString('Form: Internal Motion.', $read);
        $this->assertStringContainsString('Text of the motion: Buy the van.', $read);
        $this->assertStringEndsWith('Shall I do it?', $read);
        $this->assertStringNotContainsString($org, $read);
        $this->assertSame(0, DB::table('body_motions')->count(), 'The read-back files nothing.');
        $this->assertNull($approvals->spoken($ada->id, 'okay', 'key-one'));
        $this->assertNull($approvals->spoken($ada->id, 'yes', 'key-two'));
        $this->assertSame(0, DB::table('body_motions')->count());

        // The spoken yes of the same key files the motion, once, with the mark of a voice confirmation.
        $this->assertSame('Approved.', $approvals->spoken($ada->id, 'Yes.', 'key-one'));
        $ran = (string) app(AssistantService::class)->runApproved($ada->id, $id);
        $this->assertStringContainsString('Filed: Internal Motion', $ran);
        $this->assertNull($approvals->spoken($ada->id, 'yes', 'key-one'));
        $this->assertNull(app(AssistantService::class)->runApproved($ada->id, $id));
        $this->assertSame(1, DB::table('body_motions')->count());
        $this->assertSame([[$ada->id, false, 'voice']], $this->filings());

        // The page: the same kind of motion by another board member, through the route the board page posts to.
        $this->actingAs($bo)->postJson("/organizations/$org/proceedings", ['form' => 'motion', 'action' => 'propose', 'text' => 'Paint the hall.'])->assertOk();
        $byVoice = $this->motion('Buy the van.');
        $byPage = $this->motion('Paint the hall.');
        $this->assertNotNull($byVoice);
        $this->assertNotNull($byPage);
        $this->assertSame($byPage, $byVoice, 'The motion of the voice path is equal to the motion of the page.');
        $this->assertSame(['organization', $org, 'open', 2], [$byVoice['body_type'], $byVoice['body_id'], $byVoice['status'], (int) $byVoice['serving']]);
        $this->assertSame($ada->id, DB::table('body_motions')->where('text', 'Buy the van.')->value('proposed_by'));
    }

    public function test_a_spoken_no_files_nothing_and_a_person_who_is_not_of_the_body_is_refused_by_the_handler(): void
    {
        $ada = $this->person('Ada');
        $org = $this->organization([$ada]);
        $approvals = app(Approvals::class);
        $values = ['action' => 'propose', 'body_type' => 'organization', 'body_id' => $org, 'text' => 'Sell the boat.'];

        $this->tool($ada->id, $values);
        $approvals->spoken($ada->id, 'approve', 'key-one');
        $this->assertSame('Rejected.', $approvals->spoken($ada->id, 'no', 'key-one'));
        $this->assertSame(0, DB::table('body_motions')->count());
        $this->assertSame([], $this->filings());

        // A person outside the body: the read-back and the yes are the same. The handler refuses, and the refusal is in the record.
        $zed = $this->person('Zed');
        $this->tool($zed->id, $values);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $zed->id)->where('status', 'pending')->value('id');
        $approvals->spoken($zed->id, 'approve', 'key-nine');
        $this->assertSame('Approved.', $approvals->spoken($zed->id, 'yes', 'key-nine'));
        $ran = (string) app(AssistantService::class)->runApproved($zed->id, $id);
        $this->assertStringContainsString('Internal Motion was refused.', $ran);
        $this->assertStringContainsString('Only a member of this body proposes a motion.', $ran);
        $this->assertSame(0, DB::table('body_motions')->count());
        $this->assertSame([[$zed->id, true, 'voice']], $this->filings());
    }
}
