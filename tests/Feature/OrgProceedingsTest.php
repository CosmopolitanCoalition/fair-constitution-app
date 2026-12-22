<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Board;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Household\Households;
use App\Services\Rooms\BoardRoomAccess;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane org-proceedings (W-0697, W-0699). An organization chooses public or private meetings through
 * its settings act. An organization or a household decides motions under its own rule, holds
 * recorded meetings, and hears internal disputes. Runs on the sqlite fixture connection.
 */
class OrgProceedingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['cases', 'board_seats', 'boards', 'org_memberships', 'organizations', 'instance_settings', 'audit_log', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2027_01_04_170000_create_body_proceedings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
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
        // The courts' own table. An internal dispute must leave it empty.
        Schema::create('cases', function ($t) {
            $t->uuid('id')->primary();
            $t->string('title')->nullable();
            $t->timestamps();
        });

        // The audit chain is a PostgreSQL statement. Here an append writes one plain row, so a test can read what was recorded.
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        // Every signed-in person holds R-01. The agent of an organization also holds R-23.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }

                return DB::table('organizations')->where('agent_user_id', $user->getKey())->exists() ? ['R-01', 'R-23'] : ['R-01'];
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

    /** An organization with its agent on a one-seat board, and the given active members. Returns [org id, board id]. */
    private function organization(User $agent, array $members = []): array
    {
        $org = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Riverside Club', 'slug' => 'riverside-'.Str::random(5), 'agent_user_id' => $agent->id,
            'board_id' => $board, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $board, 'holder_user_id' => $agent->id, 'status' => 'seated',
            'seat_no' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $m) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $m->id, 'kind' => 'member',
                'status' => 'active', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return [$org, $board];
    }

    /** The officer changes an organization setting through its settings act, F-ORG-001. */
    private function setting(User $officer, string $org, string $key, $value): void
    {
        app(ConstitutionalEngine::class)->file('F-ORG-001', $officer, ['action' => 'update_settings', 'organization_id' => $org, 'key' => $key, 'value' => $value]);
    }

    private function orgAct(User $u, string $org, array $data)
    {
        return $this->actingAs($u)->postJson("/organizations/$org/proceedings", $data);
    }

    private function motionId(string $text): string
    {
        return (string) DB::table('body_motions')->where('text', $text)->value('id');
    }

    /**
     * The board room page reads the chat homeserver and the live floor. Those are outside programs,
     * so each is a double here. The access decision (BoardRoomAccess and the controller) is the real one.
     */
    private function boardRoomDoubles(): void
    {
        Schema::dropIfExists('matrix_rooms');
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->string('space_type')->nullable();
            $t->string('room_type')->nullable();
            $t->string('matrix_room_id')->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('is_encrypted')->default(false);
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        \Illuminate\Support\Facades\Bus::fake();
        $posting = $this->createMock(\App\Services\Matrix\MatrixPostingGateService::class);
        $posting->method('matrixUserIdsFor')->willReturn([]);
        $posting->method('matrixUserId')->willReturn('@member:example.org');
        $this->app->instance(\App\Services\Matrix\MatrixPostingGateService::class, $posting);
        $names = $this->createMock(\App\Services\Rooms\PublicRoomNames::class);
        $names->method('forUsers')->willReturn([]);
        $names->method('forHandles')->willReturn([]);
        $this->app->instance(\App\Services\Rooms\PublicRoomNames::class, $names);
        $floor = $this->createMock(\App\Services\Rooms\RoomFloorService::class);
        $floor->method('view')->willReturn(['queue' => [], 'floorHolder' => null, 'activeWitness' => null, 'canRequest' => false,
            'canPreside' => false, 'myHandRaised' => false, 'displayNames' => []]);
        $this->app->instance(\App\Services\Rooms\RoomFloorService::class, $floor);
        foreach ([\App\Services\Matrix\SocialTopologyReconcilerService::class, \App\Services\Matrix\MatrixClientService::class,
            \App\Services\Rooms\LiveFloorService::class, \App\Services\Matrix\PublicVoiceRoomAccess::class] as $class) {
            $this->app->instance($class, $this->createMock($class));
        }
    }

    private function asGuest(): void
    {
        app('auth')->forgetGuards();
    }

    public function test_an_officer_sets_meetings_public_and_a_visitor_opens_the_board_room_then_private_closes_it(): void
    {
        $agent = $this->person('Ada');
        [$org, $boardId] = $this->organization($agent);
        $board = Board::query()->findOrFail($boardId);
        $rooms = app(BoardRoomAccess::class);

        // The route lets a visitor reach the board room. The controller decides with isPublic.
        $this->assertContains('auth', app('router')->getRoutes()->getByName('rooms.board')->excludedMiddleware());
        $this->assertFalse($rooms->isPublic($board), 'Private is the default.');
        $this->getJson("/organizations/$org/proceedings")->assertForbidden();

        $this->setting($agent, $org, 'meetings_public', '1');
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-ORG-001')->where('rejected', false)->exists(), 'The choice is a recorded act of the organization.');
        $this->assertTrue($rooms->isPublic($board));
        $this->asGuest();
        $this->getJson("/organizations/$org/proceedings")->assertOk()->assertJsonPath('can.read', true)->assertJsonPath('public', true);

        $this->setting($agent, $org, 'meetings_public', '0');
        $this->assertFalse($rooms->isPublic($board), 'Private closes the board room again at the next read.');
        $this->asGuest();
        $this->getJson("/organizations/$org/proceedings")->assertForbidden();
        // Members still enter.
        $this->actingAs($agent)->getJson("/organizations/$org/proceedings")->assertOk()->assertJsonPath('can.read', true);
    }

    public function test_a_motion_passes_under_each_rule_and_fails_one_vote_short(): void
    {
        $agent = $this->person('Ada');
        $members = [$this->person('Bo'), $this->person('Cy'), $this->person('Di'), $this->person('Ed')];
        [$org] = $this->organization($agent, $members);
        $voters = array_merge([$agent], $members);
        $serving = count($voters);
        $needed = [
            'majority' => ConstitutionalValidator::quorum($serving),
            'supermajority' => ConstitutionalValidator::supermajority($serving),
            'unanimity' => $serving,
        ];
        foreach ($needed as $rule => $required) {
            $this->setting($agent, $org, 'motion_rule', $rule);
            foreach (['pass' => $required, 'short' => $required - 1] as $case => $yes) {
                $text = "Buy a new boat ($rule, $case)";
                $this->orgAct($members[0], $org, ['form' => 'motion', 'action' => 'propose', 'text' => $text])->assertOk();
                $id = $this->motionId($text);
                $this->assertSame($required, (int) DB::table('body_motions')->where('id', $id)->value('required_yes'), "$rule threshold");
                foreach ($voters as $i => $v) {
                    $this->orgAct($v, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => $i < $yes ? 'yes' : 'no'])->assertOk();
                }
                $this->assertSame($case === 'pass' ? 'adopted' : 'failed', DB::table('body_motions')->where('id', $id)->value('status'), "$rule $case");
            }
        }
        // Each member's vote is on the record the members read.
        $view = $this->actingAs($members[1])->getJson("/organizations/$org/proceedings")->assertOk()->json();
        $this->assertCount($serving, $view['motions'][0]['votes']);
    }

    public function test_a_household_of_two_needs_both_under_every_rule(): void
    {
        $a = $this->person('Ann');
        $b = $this->person('Ben');
        $hid = app(Households::class)->home($a->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $b->id, 'role' => 'adult',
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $act = fn (User $u, array $data) => $this->actingAs($u)->postJson("/household/$hid/proceedings", $data);
        // Only a head changes how the household decides.
        $act($b, ['form' => 'motion', 'action' => 'set_household_rules', 'motion_rule' => 'unanimity', 'is_public' => false])->assertStatus(422);
        foreach (['majority', 'supermajority', 'unanimity'] as $rule) {
            $act($a, ['form' => 'motion', 'action' => 'set_household_rules', 'motion_rule' => $rule, 'is_public' => false])->assertOk();
            foreach (['one' => ['yes', 'no'], 'both' => ['yes', 'yes']] as $case => $values) {
                $text = "Paint the kitchen ($rule, $case)";
                $act($a, ['form' => 'motion', 'action' => 'propose', 'text' => $text])->assertOk();
                $id = $this->motionId($text);
                $act($a, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => $values[0]])->assertOk();
                $act($b, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => $values[1]])->assertOk();
                $this->assertSame($case === 'both' ? 'adopted' : 'failed', DB::table('body_motions')->where('id', $id)->value('status'), "$rule $case");
            }
        }
    }

    public function test_a_non_member_cannot_propose_or_vote(): void
    {
        $agent = $this->person('Ada');
        $member = $this->person('Bo');
        $outsider = $this->person('Zed');
        [$org] = $this->organization($agent, [$member]);
        $this->orgAct($outsider, $org, ['form' => 'motion', 'action' => 'propose', 'text' => 'Let me in'])->assertStatus(422);
        $this->assertSame(0, DB::table('body_motions')->count());
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-ORG-012')->where('rejected', true)->exists(), 'The refusal is recorded.');
        $this->orgAct($member, $org, ['form' => 'motion', 'action' => 'propose', 'text' => 'Meet on Fridays'])->assertOk();
        $id = $this->motionId('Meet on Fridays');
        $this->orgAct($outsider, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'yes'])->assertStatus(422);
        $this->assertSame(0, DB::table('body_motion_votes')->count());
        // A vote is not changed.
        $this->orgAct($member, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'yes'])->assertOk();
        $this->orgAct($member, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'no'])->assertStatus(422);
    }

    public function test_the_record_of_a_private_body_is_not_shown_to_the_public(): void
    {
        $agent = $this->person('Ada');
        $member = $this->person('Bo');
        $outsider = $this->person('Zed');
        [$org] = $this->organization($agent, [$member]);
        $this->orgAct($member, $org, ['form' => 'motion', 'action' => 'propose', 'text' => 'Secret plan'])->assertOk();

        // A signed-in person who is not a member reads the page with no record.
        $this->actingAs($outsider)->getJson("/organizations/$org/proceedings")->assertOk()
            ->assertJsonPath('can.read', false)->assertJsonPath('motions', [])->assertJsonPath('meetings', []);
        $this->asGuest();
        $this->getJson("/organizations/$org/proceedings")->assertForbidden();
        $this->actingAs($member)->getJson("/organizations/$org/proceedings")->assertOk()->assertJsonCount(1, 'motions');

        // A public body shows motions to everyone. Disputes stay with the members.
        $this->setting($agent, $org, 'meetings_public', '1');
        $this->orgAct($member, $org, ['form' => 'dispute', 'action' => 'file', 'title' => 'Noise', 'statement' => 'Too loud at night'])->assertOk();
        $this->asGuest();
        $this->getJson("/organizations/$org/proceedings")->assertOk()->assertJsonCount(1, 'motions')->assertJsonPath('cases', []);
    }

    public function test_a_meeting_holds_its_motions_and_closes_with_minutes_from_the_record(): void
    {
        $agent = $this->person('Ada');
        $member = $this->person('Bo');
        [$org] = $this->organization($agent, [$member]);
        $this->orgAct($member, $org, ['form' => 'meeting', 'action' => 'open', 'title' => 'Spring meeting', 'agenda' => ['Budget', 'Picnic']])->assertOk();
        $meeting = (string) DB::table('body_meetings')->value('id');
        $this->orgAct($member, $org, ['form' => 'meeting', 'action' => 'open', 'title' => 'Second', 'agenda' => []])->assertStatus(422);
        $this->orgAct($member, $org, ['form' => 'motion', 'action' => 'propose', 'text' => 'Hold a picnic', 'meeting_id' => $meeting])->assertOk();
        $id = $this->motionId('Hold a picnic');
        $this->orgAct($member, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'yes'])->assertOk();
        // Closing the meeting counts the open motion. The agent did not vote, which counts as a no.
        $this->orgAct($member, $org, ['form' => 'meeting', 'action' => 'close', 'meeting_id' => $meeting])->assertOk();
        $row = DB::table('body_meetings')->where('id', $meeting)->first();
        $this->assertSame('adjourned', $row->status);
        $this->assertStringContainsString('Budget', $row->minutes);
        $this->assertStringContainsString('Hold a picnic', $row->minutes);
        $this->assertSame('failed', DB::table('body_motions')->where('id', $id)->value('status'));
    }

    /** Work row W-0892: the board of an organization has its own page. Its seats vote there; the other members do not. */
    public function test_the_board_holds_its_own_meeting_and_only_its_seats_vote(): void
    {
        $agent = $this->person('Ada');
        $member = $this->person('Bo');
        [$org, $board] = $this->organization($agent, [$member]);
        DB::table('boards')->where('id', $board)->update(['chair_seat_id' => DB::table('board_seats')->where('board_id', $board)->value('id')]);
        $url = "/organizations/$org/board-proceedings";
        $this->actingAs($agent)->getJson($url)->assertOk()->assertJsonPath('body.type', 'board')->assertJsonPath('can.officer', true)
            ->assertJsonPath('thresholds.serving', 1);
        $this->actingAs($member)->getJson($url)->assertOk()->assertJsonPath('can.read', false)->assertJsonPath('can.propose', false);
        $this->asGuest();
        $this->getJson($url)->assertForbidden();

        $act = fn (User $u, array $data) => $this->actingAs($u)->postJson($url, $data);
        $act($member, ['form' => 'meeting', 'action' => 'open', 'title' => 'Not mine'])->assertStatus(422);
        $act($agent, ['form' => 'meeting', 'action' => 'open', 'title' => 'Board evening'])->assertOk();
        $meeting = (string) DB::table('body_meetings')->sole()->id;
        $act($member, ['form' => 'motion', 'action' => 'propose', 'text' => 'Not mine', 'meeting_id' => $meeting])->assertStatus(422);
        $act($agent, ['form' => 'motion', 'action' => 'propose', 'text' => 'Paint the hall', 'meeting_id' => $meeting])->assertOk();
        $id = $this->motionId('Paint the hall');
        $act($member, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'no'])->assertStatus(422);
        // The motion belongs to the board, so the page of the organization does not act on it.
        $this->orgAct($agent, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'yes'])->assertStatus(422);
        $act($agent, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => 'yes'])->assertOk();
        $this->assertSame('adopted', DB::table('body_motions')->where('id', $id)->value('status'));
        $act($agent, ['form' => 'dispute', 'action' => 'file', 'title' => 'Noise', 'statement' => 'Too loud'])->assertStatus(422);
        $act($agent, ['form' => 'meeting', 'action' => 'close', 'meeting_id' => $meeting])->assertOk();
        $this->assertStringContainsString('Paint the hall', (string) DB::table('body_meetings')->value('minutes'));

        // An organization with no board has no such page.
        DB::table('organizations')->where('id', $org)->update(['board_id' => null]);
        $this->actingAs($agent)->getJson($url)->assertNotFound();
    }

    public function test_an_internal_dispute_records_its_outcome_and_creates_nothing_in_the_courts(): void
    {
        $agent = $this->person('Ada');
        [$bo, $cy, $di] = [$this->person('Bo'), $this->person('Cy'), $this->person('Di')];
        [$org] = $this->organization($agent, [$bo, $cy, $di]);
        $this->orgAct($bo, $org, ['form' => 'dispute', 'action' => 'file', 'title' => 'Shared shed', 'statement' => 'Cy keeps the key', 'against_user_id' => $cy->id])->assertOk();
        $case = (string) DB::table('body_cases')->value('id');
        // Only an officer names hearers, and a side does not hear its own dispute.
        $this->orgAct($di, $org, ['form' => 'dispute', 'action' => 'name_hearers', 'case_id' => $case, 'hearers' => [$di->id]])->assertStatus(422);
        $this->orgAct($agent, $org, ['form' => 'dispute', 'action' => 'name_hearers', 'case_id' => $case, 'hearers' => [$cy->id]])->assertStatus(422);
        $this->orgAct($agent, $org, ['form' => 'dispute', 'action' => 'name_hearers', 'case_id' => $case, 'hearers' => [$di->id]])->assertOk();
        // Only a named hearer records the outcome.
        $this->orgAct($bo, $org, ['form' => 'dispute', 'action' => 'decide', 'case_id' => $case, 'outcome' => 'Bo wins'])->assertStatus(422);
        $this->orgAct($di, $org, ['form' => 'dispute', 'action' => 'decide', 'case_id' => $case, 'outcome' => 'Both keep a key'])->assertOk();
        $row = DB::table('body_cases')->where('id', $case)->first();
        $this->assertSame('decided', $row->status);
        $this->assertSame('Both keep a key', $row->outcome);
        $this->assertSame(0, DB::table('cases')->count(), 'An internal dispute is not a court case.');
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-ORG-014')->where('rejected', false)->count() >= 3);
    }

    /**
     * W-0697 through the pages a person uses. The officer saves 'Meetings are public' with the request
     * the proceedings page sends to the organization settings. A signed-out visitor then opens the
     * board room itself and its record. Set back to private, the visitor is refused at both, and a
     * seated member still enters both.
     */
    public function test_the_settings_request_of_the_page_opens_and_closes_the_board_room_for_a_visitor(): void
    {
        $this->boardRoomDoubles();
        $agent = $this->person('Ada');
        $member = $this->person('Bo');
        [$org, $boardId] = $this->organization($agent, [$member]);
        $this->withoutVite();

        // The label the officer sees, and the request it sends.
        $catalog = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertSame('Meetings are public', $catalog['opr_public_label']);
        $page = (string) file_get_contents(resource_path('js/Pages/Proceedings/Body.vue'));
        $this->assertStringContainsString("['meetings_public', rules.value.is_public ? '1' : '0']", $page);
        $this->actingAs($agent)->get("/organizations/$org/proceedings")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Proceedings/Body')->where('settingsHref', "/organizations/$org/settings")->where('proceedings.can.officer', true));

        // A member who is no officer cannot change it.
        $this->actingAs($member)->postJson("/organizations/$org/settings", ['key' => 'meetings_public', 'value' => '1'])->assertStatus(422);
        $this->asGuest();
        $this->get("/rooms/board/$boardId")->assertForbidden();

        $this->actingAs($agent)->post("/organizations/$org/settings", ['key' => 'meetings_public', 'value' => '1'])->assertRedirect();
        $this->asGuest();
        // The visitor opens the board room. The page names the record, and the visitor opens that too.
        $this->get("/rooms/board/$boardId")->assertOk()->assertInertia(fn ($p) => $p->component('Rooms/Institution')
            ->where('variant', 'board')->where('canJoin', false)->where('recordHref', "/organizations/$org/proceedings"));
        $this->get("/organizations/$org/proceedings")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Proceedings/Body')->where('proceedings.public', true)->where('proceedings.can.read', true));
        // A visitor reads. A visitor never speaks or joins the call.
        $this->postJson("/rooms/board/$boardId/call-token")->assertStatus(401);

        $this->actingAs($agent)->post("/organizations/$org/settings", ['key' => 'meetings_public', 'value' => '0'])->assertRedirect();
        $this->asGuest();
        $this->get("/rooms/board/$boardId")->assertForbidden();
        $this->get("/organizations/$org/proceedings")->assertForbidden();
        // Members still enter: the seated board member enters the board room, and a member reads the record.
        $this->actingAs($agent)->get("/rooms/board/$boardId")->assertOk()->assertInertia(fn ($p) => $p->where('canJoin', true));
        $this->actingAs($member)->getJson("/organizations/$org/proceedings")->assertOk()->assertJsonPath('can.read', true);
    }

    /**
     * W-0699: the result and each vote are on the organization's page and on the household's page,
     * and a recorded meeting with an agenda runs with no constitutional clock.
     */
    public function test_the_result_and_the_votes_show_on_the_page_of_the_body_and_no_clock_is_used(): void
    {
        // No clock table exists on this fixture, and the clock service refuses every call.
        $this->assertFalse(Schema::hasTable('clock_timers'));
        $clocks = $this->createMock(\App\Services\ClockService::class);
        $clocks->expects($this->never())->method($this->anything());
        $this->app->instance(\App\Services\ClockService::class, $clocks);
        $this->withoutVite();

        $agent = $this->person('Ada');
        [$bo, $cy] = [$this->person('Bo'), $this->person('Cy')];
        [$org] = $this->organization($agent, [$bo, $cy]);
        $this->setting($agent, $org, 'motion_rule', 'majority');
        $this->orgAct($bo, $org, ['form' => 'meeting', 'action' => 'open', 'title' => 'Autumn meeting', 'agenda' => ['Boat', 'Dues']])->assertOk();
        $meeting = (string) DB::table('body_meetings')->value('id');
        $this->orgAct($bo, $org, ['form' => 'motion', 'action' => 'propose', 'text' => 'Buy a boat', 'meeting_id' => $meeting])->assertOk();
        $id = $this->motionId('Buy a boat');
        foreach ([[$agent, 'yes'], [$bo, 'yes'], [$cy, 'no']] as [$voter, $value]) {
            $this->orgAct($voter, $org, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $id, 'value' => $value])->assertOk();
        }
        $this->orgAct($bo, $org, ['form' => 'meeting', 'action' => 'close', 'meeting_id' => $meeting])->assertOk();

        // The organization page links to the record, and the record page shows the result and each vote.
        $this->assertStringContainsString('/organizations/${organization.id}/proceedings', (string) file_get_contents(resource_path('js/Pages/Organizations/OrgDetail.vue')));
        $this->actingAs($cy)->get("/organizations/$org/proceedings")->assertOk()->assertInertia(fn ($p) => $p->component('Proceedings/Body')
            ->where('backHref', "/organizations/$org")
            ->where('proceedings.rule', 'majority')
            ->where('proceedings.motions.0.text', 'Buy a boat')
            ->where('proceedings.motions.0.status', 'adopted')
            ->where('proceedings.motions.0.rule', 'majority')
            ->where('proceedings.motions.0.yes', 2)->where('proceedings.motions.0.no', 1)->where('proceedings.motions.0.required_yes', 2)
            ->where('proceedings.motions.0.votes', fn ($votes) => collect($votes)->sortBy('name')->values()->all()
                === [['name' => 'Ada', 'value' => 'yes'], ['name' => 'Bo', 'value' => 'yes'], ['name' => 'Cy', 'value' => 'no']])
            ->where('proceedings.meetings.0.title', 'Autumn meeting')
            ->where('proceedings.meetings.0.agenda', ['Boat', 'Dues'])
            ->where('proceedings.meetings.0.status', 'adjourned'));
        $this->assertStringContainsString('Buy a boat', (string) DB::table('body_meetings')->where('id', $meeting)->value('minutes'));

        // The same for a household: a motion, both adults vote, and a recorded meeting with an agenda.
        $a = $this->person('Ann');
        $b = $this->person('Ben');
        $hid = app(Households::class)->home($a->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $b->id, 'role' => 'adult',
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $act = fn (User $u, array $data) => $this->actingAs($u)->postJson("/household/$hid/proceedings", $data);
        $act($a, ['form' => 'meeting', 'action' => 'open', 'title' => 'Sunday table', 'agenda' => ['Holiday']])->assertOk();
        $home = (string) DB::table('body_meetings')->where('body_type', 'household')->value('id');
        $act($b, ['form' => 'motion', 'action' => 'propose', 'text' => 'Go to the sea', 'meeting_id' => $home])->assertOk();
        $hm = $this->motionId('Go to the sea');
        $act($a, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $hm, 'value' => 'yes'])->assertOk();
        $act($b, ['form' => 'motion', 'action' => 'vote', 'motion_id' => $hm, 'value' => 'yes'])->assertOk();
        $act($a, ['form' => 'meeting', 'action' => 'close', 'meeting_id' => $home])->assertOk();
        $this->assertStringContainsString("/household/\${h.id}/proceedings", (string) file_get_contents(resource_path('js/Pages/Personal/Household.vue')));
        $this->actingAs($b)->get("/household/$hid/proceedings")->assertOk()->assertInertia(fn ($p) => $p->component('Proceedings/Body')
            ->where('backHref', '/household')
            ->where('proceedings.motions.0.text', 'Go to the sea')
            ->where('proceedings.motions.0.status', 'adopted')
            ->where('proceedings.motions.0.votes', fn ($votes) => collect($votes)->sortBy('name')->values()->all()
                === [['name' => 'Ann', 'value' => 'yes'], ['name' => 'Ben', 'value' => 'yes']])
            ->where('proceedings.meetings.0.agenda', ['Holiday'])
            ->where('proceedings.meetings.0.status', 'adjourned'));
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-ORG-013')->where('rejected', false)->count() >= 4, 'Each meeting open and close is a recorded act.');
    }
}
