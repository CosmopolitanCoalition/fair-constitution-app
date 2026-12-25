<?php

namespace Tests\Feature;

use App\Models\OrgMembership;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Invites\InviteService;
use App\Services\Organizations\Groups\OrgRooms;
use App\Services\Organizations\OrgMembershipService;
use App\Services\Rooms\GuestCalls;
use App\Services\Social\PrivateRoomService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/** W-1114, lane 4: groups inside an organization, and rooms whose people follow from the members, the levels and the groups. */
class OrgGroupsRoomsTest extends TestCase
{
    use OrgGroupsRoomsFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->groupsTables();
    }

    public function test_the_people_of_a_room_follow_the_level_the_group_and_the_membership(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $gold = $this->level($agent, $org, 'Gold');
        [$ada, $ben] = [$this->person('ada@example.org'), $this->person('ben@example.org')];
        $adaIn = $this->member($org, $ada, $gold);
        $this->member($org, $ben);
        $team = $this->actingAs($agent)->postJson("/organizations/$org/groups", ['name' => 'Garden team', 'about' => 'Beds and tools'])->assertOk()->json('id');

        foreach ([['Everyone', ['members' => true]], ['Gold room', ['levels' => [$gold]]], ['Team room', ['groups' => [$team]]], ['Officers', ['officers' => true]]] as [$name, $audience]) {
            $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => $name, 'audience' => $audience])->assertOk();
        }
        // An empty choice is not guessed.
        $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Nobody', 'audience' => ['levels' => []]])->assertStatus(422);
        $this->assertSame(['ada', 'agent', 'ben'], $this->inRoom('Everyone'));
        $this->assertSame(['ada', 'agent'], $this->inRoom('Gold room'));
        $this->assertSame(['agent'], $this->inRoom('Team room'));
        $this->assertSame(['agent'], $this->inRoom('Officers'));

        // Ben enters the group and with it the room. He sees his rooms and his group, and not the others.
        $this->actingAs($agent)->putJson("/organizations/$org/groups/$team/members/{$ben->id}")->assertOk()->assertJsonPath('groups.0.members', 1);
        $this->assertSame(['agent', 'ben'], $this->inRoom('Team room'));
        $seen = $this->actingAs($ben)->getJson("/organizations/$org/groups")->assertOk()->assertJsonPath('manage', false)->assertJsonPath('groups.0.name', 'Garden team');
        $this->assertSame(['Everyone', 'Team room'], array_column($seen->json('rooms'), 'name'));
        $seen->assertJsonMissingPath('rooms.0.audience');
        $this->actingAs($agent)->getJson("/organizations/$org/groups/$team/members")->assertOk()->assertJsonPath('members.0.user_id', (string) $ben->id)->assertJsonPath('members.0.by', 'officer');

        // Ada loses her level, and the room of the level. Then she leaves the organization, and every room.
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$ada->id}/level", ['level_id' => null])->assertOk();
        $this->assertSame(['agent'], $this->inRoom('Gold room'));
        app(OrgMembershipService::class)->end(OrgMembership::query()->findOrFail($adaIn), OrgMembership::END_REASON_REMOVED);
        $this->assertSame(['agent', 'ben'], $this->inRoom('Everyone'));

        // Ben leaves the organization: he is in no group any more.
        $this->actingAs($ben)->postJson("/organizations/$org/leave", ['note' => null])->assertOk();
        $this->assertSame(0, DB::table('org_group_members')->count());
        $this->assertSame(['agent'], $this->inRoom('Team room'));
        $this->assertSame([], $this->calls, 'No call left the box.');
    }

    public function test_a_room_that_loses_its_group_is_for_the_officers_and_never_for_more_people(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $ben = $this->person('ben@example.org');
        $this->member($org, $ben);
        $team = $this->actingAs($agent)->postJson("/organizations/$org/groups", ['name' => 'Garden team'])->json('id');
        $this->actingAs($agent)->postJson("/organizations/$org/groups", ['name' => 'garden TEAM'])->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/groups/$team/members/{$ben->id}")->assertOk();
        $room = $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Team room', 'audience' => ['groups' => [$team]]])->json('id');
        $this->assertSame(['agent', 'ben'], $this->inRoom('Team room'));

        $this->actingAs($agent)->deleteJson("/organizations/$org/groups/$team")->assertOk()->assertJsonPath('rooms.0.audience.officers', true);
        $this->assertSame(['agent'], $this->inRoom('Team room'));

        $this->actingAs($agent)->putJson("/organizations/$org/rooms/$room", ['name' => 'Open room', 'audience' => ['members' => true]])->assertOk()->assertJsonPath('rooms.0.audience.members', true);
        $this->assertSame(['agent', 'ben'], $this->inRoom('Open room'));
        $this->actingAs($agent)->deleteJson("/organizations/$org/rooms/$room")->assertOk()->assertJsonPath('rooms', []);
        $this->assertSame([], $this->inRoom('Open room'));
        $this->assertSame('archived', DB::table('social_spaces')->where('id', $room)->value('status'));
    }

    public function test_a_person_who_loses_the_membership_task_or_the_agency_leaves_the_rooms_at_once(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Officers', 'audience' => ['officers' => true]])->assertOk();
        $ben = $this->person('ben@example.org');
        $model = \App\Models\Organization::query()->findOrFail($org);
        $rail = app(\App\Services\Organizations\OrgDelegationService::class);

        Schema::table('org_staff_grants', function ($t) {
            foreach (['granted_at', 'revoked_at'] as $c) {
                Schema::hasColumn('org_staff_grants', $c) || $t->timestampTz($c)->nullable();
            }
            foreach (['granted_by_user_id', 'revoked_by_user_id', 'end_reason'] as $c) {
                Schema::hasColumn('org_staff_grants', $c) || $t->string($c)->nullable();
            }
        });
        $rail->grant($model, $agent, (string) $ben->id, \App\Domain\Organizations\StaffTask::MEMBERSHIP);
        $this->assertSame(['agent', 'ben'], $this->inRoom('Officers'));
        $rail->revoke($model, (string) $ben->id, \App\Domain\Organizations\StaffTask::MEMBERSHIP, $agent);
        $this->assertSame(['agent'], $this->inRoom('Officers'));

        $handler = app(\App\Domain\Forms\Handlers\OrganizationProfileManagement::class);
        (new \ReflectionMethod($handler, 'reassignAgent'))->invoke($handler, $model, ['agent_user_id' => (string) $ben->id]);
        $this->assertSame(['ben'], $this->inRoom('Officers'));
    }

    public function test_a_person_who_leaves_a_room_is_not_put_back_until_they_ask(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $ben = $this->person('ben@example.org');
        $this->member($org, $ben);
        $room = $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Everyone', 'audience' => ['members' => true]])->json('id');

        app(PrivateRoomService::class)->leave(SocialSpace::query()->findOrFail($room), $ben);
        app(OrgRooms::class)->sweep(10);
        app(OrgRooms::class)->syncPerson($org, (string) $ben->id);
        $this->assertSame(['agent'], $this->inRoom('Everyone'));
        $this->actingAs($ben)->getJson("/organizations/$org/groups")->assertJsonPath('rooms.0.in', false);

        $this->actingAs($ben)->postJson("/organizations/$org/rooms/$room/enter")->assertOk()->assertJsonPath('rooms.0.in', true);
        $this->assertSame(['agent', 'ben'], $this->inRoom('Everyone'));
        // Two runs enter nobody twice.
        app(OrgRooms::class)->syncRoom($org, $room);
        $this->assertSame(['agent', 'ben'], $this->inRoom('Everyone'));

        // A stranger does not enter, and does not learn that the room is there.
        $this->actingAs($this->person('eve@example.org'))->postJson("/organizations/$org/rooms/$room/enter")->assertNotFound();
        $this->assertSame(['agent', 'ben'], $this->inRoom('Everyone'));
    }

    public function test_only_officers_change_groups_and_rooms_and_bring_guests(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        [$ben, $cy] = [$this->person('ben@example.org'), $this->person('cy@example.org')];
        $this->member($org, $ben);
        $this->member($org, $cy);
        $room = $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Everyone', 'audience' => ['members' => true]])->json('id');
        $this->actingAs($ben)->postJson("/organizations/$org/groups", ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($ben)->postJson("/organizations/$org/rooms", ['name' => 'Mine', 'audience' => ['members' => true]])->assertForbidden();
        $this->actingAs($ben)->deleteJson("/organizations/$org/rooms/$room")->assertForbidden();
        // A level or a group of another organization is refused.
        $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Odd', 'audience' => ['groups' => [(string) Str::uuid()]]])->assertStatus(422);

        $calls = app(GuestCalls::class);
        $ref = ['kind' => 'private', 'id' => $room, 'encrypted' => false];
        $this->assertFalse($calls->mayInvite($ben, $ref));
        $this->assertFalse($calls->isHost($ben, $ref));
        $this->assertTrue($calls->mayInvite($agent, $ref));
        $this->assertTrue($calls->isHost($agent, $ref));
        // No invite link opens the room to a stranger, not even one of an officer.
        $destination = new \ReflectionMethod(InviteService::class, 'spaceDestination');
        foreach ([$agent, $ben] as $who) {
            try {
                $destination->invoke(app(InviteService::class), $who, ['space_id' => $room]);
                $this->fail('A room of an organization has no invite link.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('belongs to an organization', $e->getMessage());
            }
        }
        // The rules of the room belong to the officers too.
        $rooms = app(PrivateRoomService::class);
        $space = SocialSpace::query()->findOrFail($room);
        $this->assertSame(403, $rooms->setRules($space, $ben, ['history' => 'joined'])['status']);

        // A person who gets the membership task comes in; one who loses it leaves the officers' room at the next run.
        $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Officers', 'audience' => ['officers' => true]])->assertOk();
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $cy->id, 'task' => 'membership', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0, Artisan::call('org:rooms-sweep'));
        $this->assertSame(['agent', 'cy'], $this->inRoom('Officers'));
        DB::table('org_staff_grants')->update(['status' => 'revoked']);
        Artisan::call('org:rooms-sweep');
        $this->assertSame(['agent'], $this->inRoom('Officers'));
    }

    public function test_the_list_of_own_rooms_names_the_organization_and_makes_no_channel(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $this->actingAs($agent)->postJson("/organizations/$org/rooms", ['name' => 'Everyone', 'audience' => ['members' => true]])->assertOk();
        $this->partialMock(\App\Services\Matrix\MatrixPostingGateService::class)->shouldReceive('matrixUserId')->andReturn('@u-agent:example.org');
        $this->actingAs($agent)->getJson('/civic/rooms/list')->assertOk()->assertJsonPath('rooms.0.title', 'Everyone')
            ->assertJsonPath('rooms.0.organization', 'Garden Club')->assertJsonPath('rooms.0.is_owner', false)->assertJsonPath('rooms.0.preview', null);
        $this->assertSame(0, DB::table('matrix_rooms')->count());
    }

    public function test_a_box_without_the_tables_says_so_and_breaks_nothing(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        (require base_path('database/migrations/2027_02_02_170000_create_org_groups_and_discord_setup.php'))->down();
        app()->forgetInstance('org.rooms.ready');
        $ben = $this->person('ben@example.org');
        $this->member($org, $ben);
        $this->actingAs($agent)->getJson("/organizations/$org/groups")->assertOk()->assertJsonPath('ready', false)->assertJsonPath('rooms', []);
        $this->actingAs($agent)->postJson("/organizations/$org/groups", ['name' => 'X'])->assertStatus(422);
        $this->actingAs($agent)->getJson("/organizations/$org/discord-setup")->assertOk()->assertJsonPath('mine.ready', false);
        $this->actingAs($ben)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::gid(50)])->assertOk();
        $this->actingAs($ben)->postJson("/organizations/$org/leave", ['note' => null])->assertOk();
    }
}
