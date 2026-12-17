<?php

namespace Tests\Feature\Rooms;

use App\Models\GuestCallSeat;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Matrix\LiveKitTokenService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Rooms\GuestCalls;
use App\Services\Rooms\LiveFloorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Setup flow 17 and 19 (W-0782, W-0784, steps G1, G3, G6): the real room rules of a guest call.
 * GuestCallFixture names each room's facts directly; this test runs the real GuestCalls instead,
 * over hand-made legislature, committee, private room and Matrix room tables on the sqlite fixture
 * connection. It covers how a room is found, who may make a link, who is the room host, and that
 * a link maker never holds the room-wide 'Stop new guests' and removes only their own guests.
 * The board chair and the presiding judge run through the real RoomFloorService and BoardRoomAccess,
 * and the host panel of a private room or board tells nothing to a person outside it.
 */
class GuestCallRoomRulesTest extends TestCase
{
    use GuestCallFixture;

    private GuestCalls $real;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();

        Schema::dropIfExists('legislatures');
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('speaker_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('legislature_members');
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('committees');
        Schema::create('committees', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('name');
            $t->string('status')->default('seated');
            $t->uuid('chair_member_id')->nullable();
            $t->uuid('alternate_member_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('committee_meetings');
        Schema::create('committee_meetings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->string('status')->default('open');
            $t->timestampsTz();
        });
        Schema::dropIfExists('committee_seats');
        Schema::create('committee_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->uuid('member_id');
            $t->string('status')->default('seated');
            $t->timestampTz('vacated_at')->nullable();
            $t->timestampsTz();
        });
        Schema::dropIfExists('matrix_rooms');
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id')->nullable();
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->boolean('is_encrypted')->default(false);
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('social_spaces');
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('space_type');
            $t->string('title');
            $t->boolean('is_private')->default(true);
            $t->uuid('owner_user_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('social_memberships');
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role')->default('member');
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        // The board and court room rules (W-0782): the real RoomFloorService and BoardRoomAccess read these.
        Schema::dropIfExists('departments');
        Schema::create('departments', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->boolean('is_cgc')->default(false);
            $t->boolean('ip_is_public_domain')->nullable();
            $t->text('settings')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('boards');
        Schema::create('boards', function ($t) {
            $t->uuid('id')->primary();
            $t->string('boardable_type');
            $t->uuid('boardable_id');
            $t->uuid('chair_seat_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('board_seats');
        Schema::create('board_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('board_id');
            $t->uuid('holder_user_id')->nullable();
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('court_cases');
        Schema::create('court_cases', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->default('paneled');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('panels');
        Schema::create('panels', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id');
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('panel_judges');
        Schema::create('panel_judges', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('panel_id');
            $t->uuid('user_id');
            $t->boolean('is_presiding')->default(false);
            $t->string('status')->default('seated');
            $t->string('screening_result')->default('cleared');
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        // The floor view reads a person's call handle; the Matrix identity tables are not part of this test.
        $this->mock(MatrixPostingGateService::class, function ($m) {
            $m->shouldReceive('matrixUserId')->andReturn('@u-fixture:fixture.test');
            $m->shouldIgnoreMissing();
        });

        $this->real = new GuestCalls(app(LiveKitTokenService::class), app(LiveFloorService::class));
        $this->app->instance(GuestCalls::class, $this->real);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }

    private function matrixRoom(string $type, string $entityId, bool $encrypted = false): string
    {
        $roomId = '!'.Str::random(12).':fixture.test';
        $this->row('matrix_rooms', ['matrix_room_id' => $roomId, 'entity_type' => $type, 'entity_id' => $entityId, 'is_encrypted' => $encrypted]);

        return $roomId;
    }

    /** @return array{legislature:string,meeting:string,chair:User,alternate:User,member:User} */
    private function hearing(string $meetingStatus = 'open'): array
    {
        $legislature = $this->row('legislatures', ['status' => 'active']);
        // A short tag keeps each person's address unique when a test makes two hearings.
        $tag = Str::lower(Str::random(4));
        $chair = $this->person('Chloe'.$tag);
        $alternate = $this->person('Alma'.$tag);
        $member = $this->person('Mo'.$tag);
        $chairId = $this->row('legislature_members', ['legislature_id' => $legislature, 'user_id' => $chair->id]);
        $alternateId = $this->row('legislature_members', ['legislature_id' => $legislature, 'user_id' => $alternate->id]);
        $memberId = $this->row('legislature_members', ['legislature_id' => $legislature, 'user_id' => $member->id]);
        $committee = $this->row('committees', ['legislature_id' => $legislature, 'name' => 'Water', 'chair_member_id' => $chairId, 'alternate_member_id' => $alternateId]);
        foreach ([$chairId, $alternateId, $memberId] as $seat) {
            $this->row('committee_seats', ['committee_id' => $committee, 'member_id' => $seat]);
        }
        $meeting = $this->row('committee_meetings', ['committee_id' => $committee, 'status' => $meetingStatus]);

        return ['legislature' => $legislature, 'meeting' => $meeting, 'chair' => $chair, 'alternate' => $alternate, 'member' => $member];
    }

    public function test_a_committee_hearing_is_found_and_its_chair_and_alternate_are_the_hosts(): void
    {
        $h = $this->hearing();
        $matrix = $this->matrixRoom(MatrixRoom::ENTITY_COMMITTEE_MEETING, $h['meeting']);
        $visitor = $this->person('Vic');

        $ref = $this->real->room('committee', $h['meeting']);
        $this->assertNotNull($ref);
        $this->assertSame('Water hearing', $ref['title']);
        $this->assertSame('/rooms/committee/'.$h['meeting'], $ref['path']);
        $this->assertTrue($ref['open']);
        $this->assertFalse($ref['private']);
        $this->assertFalse($ref['encrypted']);
        $this->assertSame($matrix, $ref['matrix_room_id']);

        $this->assertTrue($this->real->isHost($h['chair'], $ref));
        $this->assertTrue($this->real->isHost($h['alternate'], $ref));
        $this->assertFalse($this->real->isHost($h['member'], $ref), 'A plain committee member is not the host.');
        $this->assertFalse($this->real->isHost($visitor, $ref));
        $this->assertTrue($this->real->mayInvite($visitor, $ref), 'Any signed-in person may invite to a public hearing (G1).');
    }

    public function test_an_adjourned_hearing_is_closed_and_an_encrypted_room_takes_no_link(): void
    {
        $closed = $this->hearing('adjourned');
        $this->matrixRoom(MatrixRoom::ENTITY_COMMITTEE_MEETING, $closed['meeting']);
        $this->assertFalse($this->real->room('committee', $closed['meeting'])['open']);

        $sealed = $this->hearing();
        $this->matrixRoom(MatrixRoom::ENTITY_COMMITTEE_MEETING, $sealed['meeting'], true);
        $ref = $this->real->room('committee', $sealed['meeting']);
        $this->assertTrue($ref['encrypted']);
        $this->assertFalse($this->real->mayInvite($sealed['chair'], $ref));
        $this->actingAs($sealed['chair'])->postJson('/rooms/guests/link', ['kind' => 'committee', 'id' => $sealed['meeting'], 'life' => 'call'])
            ->assertStatus(422)->assertJsonPath('error', 'An encrypted room never takes a guest.');

        $this->assertNull($this->real->room('committee', (string) Str::uuid()));
        $this->assertNull($this->real->room('nowhere', (string) Str::uuid()));
    }

    public function test_the_speaker_presides_a_chamber_and_a_plain_member_does_not(): void
    {
        $legislature = $this->row('legislatures', ['status' => 'active']);
        $speaker = $this->person('Sam');
        $member = $this->person('Mo');
        $speakerSeat = $this->row('legislature_members', ['legislature_id' => $legislature, 'user_id' => $speaker->id]);
        $this->row('legislature_members', ['legislature_id' => $legislature, 'user_id' => $member->id]);
        DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $speakerSeat]);
        $this->matrixRoom(MatrixRoom::ENTITY_LEGISLATURE, $legislature);

        $ref = $this->real->room('legislature', $legislature);
        $this->assertSame('Legislative chamber', $ref['title']);
        $this->assertTrue($ref['open']);
        $this->assertTrue($this->real->isHost($speaker, $ref));
        $this->assertFalse($this->real->isHost($member, $ref));
        $this->assertTrue($this->real->mayInvite($member, $ref));

        DB::table('legislatures')->where('id', $legislature)->update(['status' => 'dissolved']);
        $this->assertFalse($this->real->room('legislature', $legislature)['open']);
    }

    public function test_a_private_room_takes_links_from_members_and_its_owner_is_the_host(): void
    {
        $owner = $this->person('Olga');
        $member = $this->person('Mo');
        $stranger = $this->person('Stan');
        $space = $this->row('social_spaces', ['space_type' => 'group', 'title' => 'Family', 'is_private' => true, 'owner_user_id' => $owner->id, 'status' => 'open']);
        foreach ([$owner, $member] as $person) {
            $this->row('social_memberships', ['space_id' => $space, 'user_id' => $person->id]);
        }
        $this->matrixRoom(MatrixRoom::ENTITY_SOCIAL_SPACE, $space);

        $ref = $this->real->room('private', $space);
        $this->assertSame('Family', $ref['title']);
        $this->assertTrue($ref['private']);
        $this->assertTrue($this->real->mayInvite($member, $ref));
        $this->assertFalse($this->real->mayInvite($stranger, $ref));
        $this->assertTrue($this->real->isHost($owner, $ref));
        $this->assertFalse($this->real->isHost($member, $ref));

        $this->actingAs($stranger)->postJson('/rooms/guests/link', ['kind' => 'private', 'id' => $space, 'life' => 'call'])->assertStatus(422);
        $link = $this->actingAs($member)->postJson('/rooms/guests/link', ['kind' => 'private', 'id' => $space, 'life' => 'call', 'admit_each' => false])
            ->assertOk()->json();
        $this->assertTrue($link['admit_each'], 'A private room always admits each guest.');
    }

    public function test_a_link_maker_in_a_real_hearing_never_holds_the_room_wide_controls(): void
    {
        $h = $this->hearing();
        $this->matrixRoom(MatrixRoom::ENTITY_COMMITTEE_MEETING, $h['meeting']);
        $maker = $this->person('Vic');
        $room = ['kind' => 'committee', 'id' => $h['meeting']];

        $chairCode = $this->codeOf($this->actingAs($h['chair'])->postJson('/rooms/guests/link', $room + ['life' => 'call'])->assertOk()->json());
        $makerCode = $this->codeOf($this->actingAs($maker)->postJson('/rooms/guests/link', $room + ['life' => 'call'])->assertOk()->json());
        $this->joinAs($chairCode, 'Ana')->assertOk();
        $this->newBrowser();
        $this->joinAs($makerCode, 'Ben')->assertOk();

        $panel = $this->actingAs($maker)->getJson('/rooms/guests/panel?kind=committee&id='.$h['meeting'])->assertOk()->json();
        $this->assertFalse($panel['is_host']);
        $this->assertFalse($panel['can_stop']);
        $this->assertSame(['Ben'], array_column($panel['guests'], 'name'));

        $this->actingAs($maker)->postJson('/rooms/guests/stop', $room + ['stopped' => true])->assertStatus(403);
        $this->actingAs($h['chair'])->postJson('/rooms/guests/stop', $room + ['stopped' => true])->assertOk();
        $this->actingAs($maker)->postJson('/rooms/guests/stop', $room + ['stopped' => false])->assertStatus(403);
        $this->assertTrue($this->real->stopped($this->real->room('committee', $h['meeting'])), "A link maker cannot clear the chair's stop.");

        $this->actingAs($maker)->postJson('/rooms/guests/remove-all', $room)->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $this->seatOf('Ana')->status);
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $this->seatOf('Ben')->status);
        $this->actingAs($h['member'])->postJson('/rooms/guests/remove-all', $room)->assertStatus(403);
        $this->actingAs($h['alternate'])->postJson('/rooms/guests/remove-all', $room)->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(GuestCallSeat::STATUS_REMOVED, $this->seatOf('Ana')->status);
    }

    /** @return array{board:string,chair:User,member:User,chairSeat:string} */
    private function board(string $type = 'departments'): array
    {
        $tag = Str::lower(Str::random(4));
        $owner = $this->row($type, $type === 'organizations' ? ['is_cgc' => false] : []);
        $chair = $this->person('Cara'.$tag);
        $member = $this->person('Max'.$tag);
        $board = $this->row('boards', ['boardable_type' => $type, 'boardable_id' => $owner, 'status' => 'active']);
        $chairSeat = $this->row('board_seats', ['board_id' => $board, 'holder_user_id' => $chair->id, 'status' => 'seated']);
        $this->row('board_seats', ['board_id' => $board, 'holder_user_id' => $member->id, 'status' => 'seated']);
        DB::table('boards')->where('id', $board)->update(['chair_seat_id' => $chairSeat]);
        $this->matrixRoom(MatrixRoom::ENTITY_BOARD, $board);

        return ['board' => $board, 'chair' => $chair, 'member' => $member, 'chairSeat' => $chairSeat];
    }

    public function test_the_board_chair_hosts_a_board_room_and_a_plain_seat_holder_does_not(): void
    {
        $b = $this->board();
        $visitor = $this->person('Vic');

        $ref = $this->real->room('board', $b['board']);
        $this->assertSame('Board meeting', $ref['title']);
        $this->assertFalse($ref['private'], 'A department board is a public body.');
        $this->assertTrue($ref['open']);
        $this->assertTrue($this->real->isHost($b['chair'], $ref));
        $this->assertFalse($this->real->isHost($b['member'], $ref), 'A seat holder who is not the chair is not the host.');
        $this->assertFalse($this->real->isHost($visitor, $ref));
        $this->assertTrue($this->real->mayInvite($b['member'], $ref));
        $this->assertFalse($this->real->mayInvite($visitor, $ref), 'Only a seated member makes a board link (G1).');

        // The real rule path through the routes: the chair admits; a plain seat holder cannot.
        $code = $this->codeOf($this->actingAs($b['chair'])->postJson('/rooms/guests/link', ['kind' => 'board', 'id' => $b['board'], 'life' => 'call', 'admit_each' => true])->assertOk()->json());
        $this->joinAs($code, 'Gus')->assertOk();
        $seat = $this->seatOf('Gus');
        $this->assertSame(GuestCallSeat::STATUS_WAITING, $seat->status);
        $this->actingAs($b['member'])->postJson('/rooms/guests/'.$seat->id.'/admit')->assertStatus(403);
        $this->actingAs($b['chair'])->postJson('/rooms/guests/'.$seat->id.'/admit')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $seat->fresh()->status);

        // A chair whose seat ended is no longer the host.
        DB::table('board_seats')->where('id', $b['chairSeat'])->update(['status' => 'removed']);
        $this->assertFalse($this->real->isHost($b['chair'], $this->real->room('board', $b['board'])));
        DB::table('boards')->where('id', $b['board'])->update(['status' => 'dissolved']);
        $this->assertFalse($this->real->room('board', $b['board'])['open']);
    }

    public function test_the_presiding_judge_hosts_a_court_room_and_another_judge_does_not(): void
    {
        $case = $this->row('court_cases', ['title' => 'Doe v. Roe', 'status' => 'paneled']);
        $panel = $this->row('panels', ['case_id' => $case, 'status' => 'seated']);
        $presiding = $this->person('Pia');
        $judge = $this->person('Jo');
        $visitor = $this->person('Vic');
        $presidingRow = $this->row('panel_judges', ['panel_id' => $panel, 'user_id' => $presiding->id, 'is_presiding' => true]);
        $this->row('panel_judges', ['panel_id' => $panel, 'user_id' => $judge->id, 'is_presiding' => false]);
        $this->matrixRoom(MatrixRoom::ENTITY_CASE, $case);

        $ref = $this->real->room('court', $case);
        $this->assertSame('Doe v. Roe', $ref['title']);
        $this->assertSame('/rooms/court/'.$case, $ref['path']);
        $this->assertFalse($ref['private']);
        $this->assertTrue($ref['open']);
        $this->assertTrue($this->real->isHost($presiding, $ref));
        $this->assertFalse($this->real->isHost($judge, $ref), 'A judge who does not preside is not the host.');
        $this->assertFalse($this->real->isHost($visitor, $ref));
        $this->assertTrue($this->real->mayInvite($visitor, $ref), 'Any signed-in person may invite to a public court room (G1).');

        $code = $this->codeOf($this->actingAs($presiding)->postJson('/rooms/guests/link', ['kind' => 'court', 'id' => $case, 'life' => 'call', 'admit_each' => true])->assertOk()->json());
        $this->joinAs($code, 'Gus')->assertOk();
        $seat = $this->seatOf('Gus');
        $this->actingAs($judge)->postJson('/rooms/guests/'.$seat->id.'/admit')->assertStatus(403);
        $this->actingAs($presiding)->postJson('/rooms/guests/'.$seat->id.'/admit')->assertOk();
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $seat->fresh()->status);

        // A presiding judge who is not cleared, or the judge of a closed case, is not the host.
        DB::table('panel_judges')->where('id', $presidingRow)->update(['screening_result' => 'pending']);
        $this->assertFalse($this->real->isHost($presiding, $this->real->room('court', $case)));
        DB::table('panel_judges')->where('id', $presidingRow)->update(['screening_result' => 'cleared']);
        DB::table('court_cases')->where('id', $case)->update(['status' => 'closed']);
        $closed = $this->real->room('court', $case);
        $this->assertFalse($closed['open']);
        $this->assertFalse($this->real->isHost($presiding, $closed));
    }

    public function test_the_host_panel_of_a_private_room_or_board_tells_nothing_to_a_person_outside_it(): void
    {
        $owner = $this->person('Olga');
        $member = $this->person('Mo');
        $stranger = $this->person('Stan');
        $space = $this->row('social_spaces', ['space_type' => 'group', 'title' => 'Family secrets', 'is_private' => true, 'owner_user_id' => $owner->id, 'status' => 'open']);
        foreach ([$owner, $member] as $person) {
            $this->row('social_memberships', ['space_id' => $space, 'user_id' => $person->id]);
        }
        $this->matrixRoom(MatrixRoom::ENTITY_SOCIAL_SPACE, $space);

        $refused = $this->actingAs($stranger)->getJson('/rooms/guests/panel?kind=private&id='.$space)
            ->assertNotFound()->assertJsonPath('message', 'This room does not exist.');
        $this->assertStringNotContainsString('Family secrets', $refused->getContent());
        // The same answer as an id that names no room.
        $this->actingAs($stranger)->getJson('/rooms/guests/panel?kind=private&id='.Str::uuid())
            ->assertNotFound()->assertJsonPath('message', 'This room does not exist.');
        $this->actingAs($member)->getJson('/rooms/guests/panel?kind=private&id='.$space)->assertOk()->assertJsonPath('room.title', 'Family secrets');
        $this->actingAs($owner)->getJson('/rooms/guests/panel?kind=private&id='.$space)->assertOk()->assertJsonPath('is_host', true);

        // A private organization's board: only its seat holders read the panel.
        $b = $this->board('organizations');
        $this->assertTrue($this->real->room('board', $b['board'])['private']);
        $this->actingAs($stranger)->getJson('/rooms/guests/panel?kind=board&id='.$b['board'])
            ->assertNotFound()->assertJsonPath('message', 'This room does not exist.');
        $this->actingAs($b['member'])->getJson('/rooms/guests/panel?kind=board&id='.$b['board'])->assertOk()->assertJsonPath('can_invite', true);
        $this->actingAs($b['chair'])->getJson('/rooms/guests/panel?kind=board&id='.$b['board'])->assertOk()->assertJsonPath('is_host', true);

        // A public room keeps its panel open to every signed-in person.
        $h = $this->hearing();
        $this->matrixRoom(MatrixRoom::ENTITY_COMMITTEE_MEETING, $h['meeting']);
        $this->actingAs($stranger)->getJson('/rooms/guests/panel?kind=committee&id='.$h['meeting'])->assertOk()->assertJsonPath('can_invite', true);
    }
}
