<?php

namespace Tests\Feature;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Messages\Translation\MessageSources;
use App\Services\Rooms\RoomRules;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0504 - the rules of a room of messages (operator ruling 2026-12-20: "standard messaging rules
 * apply"). The admins of a private room set who reads the earlier messages: every member, or each
 * member from the time that member joined. The room names its admins: everybody, one person or a
 * few people, and an admin changes that.
 *
 * This file holds the private room (the room page, the messages inbox, the floating messenger and
 * the translate control). The group conversation is in DirectMessagesTest.
 * Runs on the sqlite fixture connection with hand-made tables. The homeserver is a stand-in that
 * answers the timeline of the room.
 */
class RoomRulesTest extends TestCase
{
    private const ROOM = '!family:fixture.test';

    private string $space;

    private User $ann;

    private User $bo;

    private User $cy;

    /** @var array<string, string> name => membership id */
    private array $seat = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'social_spaces', 'social_memberships', 'matrix_rooms'] as $table) {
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
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role')->default('member');
            $t->uuid('block_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id')->nullable();
            $t->string('matrix_alias')->nullable();
            $t->string('room_type');
            $t->string('room_version')->nullable();
            $t->string('entity_type');
            $t->uuid('entity_id')->nullable();
            $t->string('space_type')->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('is_encrypted')->default(false);
            $t->boolean('is_seated')->default(false);
            $t->boolean('is_activated')->default(false);
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_130000_create_dock_states_table', '2027_01_26_110000_room_rules'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        // Ann made the room two hours ago and Bo joined then. Cy joined ten minutes ago.
        $this->ann = $this->person('ann');
        $this->bo = $this->person('bo');
        $this->cy = $this->person('cy');
        $this->space = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $this->space, 'space_type' => 'group', 'title' => 'Family', 'is_private' => true,
            'owner_user_id' => $this->ann->id, 'status' => 'open', 'created_at' => now()->subHours(2), 'updated_at' => now()]);
        $this->join($this->ann, now()->subHours(2), 'owner');
        $this->join($this->bo, now()->subHours(2));
        $this->join($this->cy, now()->subMinutes(10));
        DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => self::ROOM, 'room_type' => MatrixRoom::ROOM_USER_PRIVATE,
            'entity_type' => MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => $this->space, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);

        // The room holds one message from an hour ago and one from five minutes ago, newest first as the homeserver gives them.
        $events = [
            $this->event('$late', 'late word', now()->subMinutes(5)),
            $this->event('$early', 'early word', now()->subHour()),
        ];
        $this->mock(MatrixClientService::class, function ($m) use ($events) {
            $m->shouldReceive('getMessages')->andReturn(['chunk' => $events]);
            $m->shouldReceive('getEvent')->andReturnUsing(fn ($room, $id) => collect($events)->firstWhere('event_id', $id) + ['room_id' => $room]);
            $m->shouldIgnoreMissing();
        });
        $this->mock(MatrixPostingGateService::class, function ($m) {
            $m->shouldReceive('localpartFor')->andReturnUsing(fn ($u) => 'u-'.strtolower((string) $u->name));
            $m->shouldReceive('matrixUserId')->andReturnUsing(fn ($u) => '@u-'.strtolower((string) $u->name).':fixture.test');
            $m->shouldIgnoreMissing();
        });
        config(['cga.lan_url' => null]);
        Cache::flush();

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst($name), 'email' => $name.'@example.org', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function join(User $who, Carbon $at, string $role = 'member'): void
    {
        $this->seat[strtolower((string) $who->name)] = $id = (string) Str::uuid();
        DB::table('social_memberships')->insert(['id' => $id, 'space_id' => $this->space, 'user_id' => $who->id, 'role' => $role, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function event(string $id, string $body, Carbon $at): array
    {
        return ['event_id' => $id, 'type' => 'm.room.message', 'sender' => '@u-ann:fixture.test', 'origin_server_ts' => $at->getTimestampMs(),
            'content' => ['msgtype' => 'm.text', 'body' => $body]];
    }

    /** The props of the room page for one person. */
    private function page(User $reader): array
    {
        return $this->actingAs($reader)->withHeaders(['X-Inertia' => 'true'])->get('/civic/rooms/'.$this->space)->assertOk()->json('props');
    }

    /** @return list<string> the texts a person reads on the room page, oldest first */
    private function texts(User $reader): array
    {
        return array_column($this->page($reader)['messages'], 'body');
    }

    /** @return list<string> the texts a person reads in the floating messenger */
    private function dock(User $reader): array
    {
        return array_column($this->actingAs($reader)->getJson('/messenger/conversations/private:'.$this->space.'/messages')->assertOk()->json('messages'), 'body');
    }

    private function set(User $by, array $body)
    {
        return $this->actingAs($by)->postJson('/civic/rooms/'.$this->space.'/rules', $body);
    }

    public function test_an_admin_sets_the_history_rule_on_the_room_page_and_a_person_who_is_not_an_admin_cannot(): void
    {
        // The first rule: every member reads the earlier messages, and the person who made the room is the one admin.
        $rules = $this->page($this->ann)['rules'];
        $this->assertSame(['all', 'one', [$this->seat['ann']], true, '/civic/rooms/'.$this->space.'/rules'],
            [$rules['history'], $rules['admins'], $rules['admin_members'], $rules['can_set'], $rules['url']]);
        $this->assertFalse($this->page($this->bo)['rules']['can_set']);
        // The page names each person by a membership id, so an admin can pick admins.
        $this->assertEqualsCanonicalizing(array_values($this->seat), array_column($this->page($this->ann)['members'], 'member_id'));

        // Bo is in the room and is not an admin. Di is not in the room.
        $this->set($this->bo, ['history' => 'joined'])->assertStatus(403);
        $this->set($this->person('di'), ['history' => 'joined'])->assertNotFound();
        $this->assertSame('all', $this->page($this->cy)['rules']['history']);
        $this->set($this->ann, ['history' => 'sometimes'])->assertStatus(422);

        $this->assertSame('joined', $this->set($this->ann, ['history' => 'joined'])->assertOk()->json('rules.history'));
        $this->assertSame('joined', $this->page($this->bo)['rules']['history'], 'every member reads the rule');
        $this->assertSame(1, DB::table('room_rules')->where('room_kind', RoomRules::PRIVATE_ROOM)->where('room_id', $this->space)->count());
    }

    public function test_a_person_who_joins_a_room_reads_the_earlier_messages_only_when_the_rule_says_so(): void
    {
        // "Earlier history" is the first rule: Cy, who joined after the first message, reads both.
        $this->assertSame(['early word', 'late word'], $this->texts($this->cy));
        $this->assertSame(['early word', 'late word'], $this->dock($this->cy));
        // Di joins now. The messenger list of Di shows the last message of the room, and the list is kept for a few seconds.
        $di = $this->person('di');
        $this->join($di, now());
        $this->assertStringContainsString('late word', (string) $this->actingAs($di)->getJson('/messenger/conversations')->assertOk()->json('rows.0.preview'));

        $this->set($this->ann, ['history' => 'joined'])->assertOk();

        // "From joining": Cy reads only the message that came after Cy joined. Ann and Bo were there and read both.
        $this->assertSame(['early word', 'late word'], $this->texts($this->ann));
        $this->assertSame(['early word', 'late word'], $this->dock($this->bo), 'this answer is now the kept answer of the room');
        $this->assertSame(['late word'], $this->texts($this->cy));
        $this->assertSame(['late word'], $this->dock($this->cy), 'the kept answer of the room is cut for each reader');

        // The translate control gives no text of an earlier message.
        $sources = app(MessageSources::class);
        $place = $sources->place($this->cy, 'room', self::ROOM);
        $this->assertNotNull($place);
        $this->assertNull($sources->text($this->cy, 'room', self::ROOM, '$early', $place));
        $this->assertSame('late word', $sources->text($this->cy, 'room', self::ROOM, '$late', $place));
        $this->assertSame('early word', $sources->text($this->bo, 'room', self::ROOM, '$early', $sources->place($this->bo, 'room', self::ROOM)));

        // The transcript of a call that ended before Cy joined is not read by Cy. One that ended after is.
        $transcripts = app(\App\Services\Transcripts\MeetingTranscripts::class);
        $call = fn ($closed) => (object) ['room_kind' => 'private', 'room_id' => $this->space, 'is_private' => true, 'closed_at' => $closed, 'started_by_user_id' => $this->ann->id];
        $this->assertFalse($transcripts->mayReadTranscript($this->cy, $call(now()->subMinutes(30))));
        $this->assertTrue($transcripts->mayReadTranscript($this->bo, $call(now()->subMinutes(30))));
        $this->assertTrue($transcripts->mayReadTranscript($this->cy, $call(now()->subMinutes(2))));

        // Di, who joined after both messages, reads nothing of the room yet: the room page, the inbox line and the
        // messenger list. The list that was kept before the change of the rule is not used.
        $this->assertSame([], $this->texts($di));
        $this->assertSame([], $this->dock($di));
        // W-0579: the rooms list is data for the Messages page. The old page address redirects there.
        $inbox = fn (User $who) => $this->actingAs($who)->getJson('/civic/rooms/list')->assertOk()->json('rooms.0.preview');
        $this->assertNull($inbox($di));
        $this->assertNotNull($inbox($this->cy));
        $this->assertNull($this->actingAs($di)->getJson('/messenger/conversations')->assertOk()->json('rows.0.preview'));
        $this->assertStringContainsString('late word', (string) $this->actingAs($this->cy)->getJson('/messenger/conversations')->assertOk()->json('rows.0.preview'));

        // The admin opens the earlier history: the same people read all of it.
        $this->set($this->ann, ['history' => 'all'])->assertOk();
        $this->assertSame(['early word', 'late word'], $this->texts($this->cy));
        $this->assertSame(['early word', 'late word'], $this->dock($di));
        $this->assertSame('early word', $sources->text($this->cy, 'room', self::ROOM, '$early', $place));
        $this->assertTrue($transcripts->mayReadTranscript($this->cy, $call(now()->subMinutes(30))));
    }

    public function test_the_admins_of_a_room_are_everybody_one_person_or_a_few_and_an_admin_changes_the_set(): void
    {
        // Everybody: every member is an admin, so Bo and Cy now set the rules.
        $this->set($this->bo, ['admins' => 'everyone'])->assertStatus(403);
        $rules = $this->set($this->ann, ['admins' => 'everyone'])->assertOk()->json('rules');
        $this->assertSame('everyone', $rules['admins']);
        $this->assertEqualsCanonicalizing(array_values($this->seat), $rules['admin_members']);
        $this->assertTrue($this->page($this->cy)['rules']['can_set']);
        $this->set($this->cy, ['history' => 'joined'])->assertOk();

        // One person: Bo names Bo. Ann, who made the room, is no longer an admin.
        $this->set($this->bo, ['admins' => 'one', 'admin_members' => [$this->seat['ann'], $this->seat['bo']]])->assertStatus(422);
        $this->set($this->bo, ['admins' => 'one', 'admin_members' => [(string) Str::uuid()]])->assertStatus(422);
        $this->set($this->bo, ['admins' => 'nobody'])->assertStatus(422);
        $rules = $this->set($this->bo, ['admins' => 'one', 'admin_members' => [$this->seat['bo']]])->assertOk()->json('rules');
        $this->assertSame(['one', [$this->seat['bo']]], [$rules['admins'], $rules['admin_members']]);
        $this->set($this->ann, ['history' => 'all'])->assertStatus(403);
        $this->set($this->cy, ['admins' => 'everyone'])->assertStatus(403);
        $this->assertFalse($this->page($this->ann)['rules']['can_set']);

        // A few: Bo names Ann and Bo. Cy is not an admin.
        $this->set($this->bo, ['admins' => 'few', 'admin_members' => [$this->seat['bo']]])->assertStatus(422);
        $rules = $this->set($this->bo, ['admins' => 'few', 'admin_members' => [$this->seat['ann'], $this->seat['bo']]])->assertOk()->json('rules');
        $this->assertSame('few', $rules['admins']);
        $this->assertEqualsCanonicalizing([$this->seat['ann'], $this->seat['bo']], $rules['admin_members']);
        $this->set($this->ann, ['history' => 'all'])->assertOk();
        $this->set($this->cy, ['history' => 'joined'])->assertStatus(403);
        $this->assertSame('all', $this->page($this->cy)['rules']['history'], 'the history rule stays when the admin set changes');

        // A room is never left with no admin: the one admin leaves, and the person who made the room is the admin again.
        $this->set($this->ann, ['admins' => 'one', 'admin_members' => [$this->seat['bo']]])->assertOk();
        $this->set($this->ann, ['history' => 'joined'])->assertStatus(403);
        $this->actingAs($this->bo)->post('/civic/rooms/'.$this->space.'/leave');
        $this->assertSame([$this->seat['ann']], $this->page($this->ann)['rules']['admin_members']);
        $this->set($this->ann, ['history' => 'joined'])->assertOk();
    }

    public function test_the_rule_and_the_control_are_the_same_for_each_kind_of_room_that_holds_them(): void
    {
        // One store holds the rule of a private room and of a group conversation, and the two pages show one panel.
        $this->assertSame(['all', 'joined'], RoomRules::HISTORIES);
        $this->assertSame(['everyone', 'one', 'few'], RoomRules::ADMIN_MODES);
        $panel = "import RoomRulesPanel from '@/Components/Messages/RoomRulesPanel.vue';";
        $this->assertStringContainsString($panel, (string) file_get_contents(resource_path('js/Pages/Civic/PrivateRoom.vue')));
        $this->assertStringContainsString($panel, (string) file_get_contents(resource_path('js/Pages/Personal/Messages.vue')));
        foreach (['app/Services/Social/PrivateRoomService.php' => 'RoomRules::PRIVATE_ROOM', 'app/Services/Messages/DirectMessages.php' => 'RoomRules::CONVERSATION'] as $file => $kind) {
            $this->assertStringContainsString($kind, (string) file_get_contents(base_path($file)));
        }
        // A node before its database update keeps the first rule and offers no control.
        Schema::drop('room_rule_admins');
        Schema::drop('room_rules');
        $rules = $this->page($this->ann)['rules'];
        $this->assertSame(['all', false], [$rules['history'], $rules['can_set']]);
        $this->assertSame(['early word', 'late word'], $this->texts($this->cy));
    }
    /** W-0579: the rooms list has no page of its own. The old address redirects to Messages, and the rows are data for that page. */
    public function test_the_old_rooms_page_redirects_to_messages_and_the_list_is_data_for_members_only(): void
    {
        // The old address sends the person to the one Messages page, for a page visit and with the share step of a new room.
        $this->actingAs($this->ann)->get('/civic/rooms')->assertRedirect('/messages');
        $this->actingAs($this->ann)->get('/civic/rooms?created='.$this->space)->assertRedirect('/messages?created='.$this->space);
        // A value that is not an id is dropped, so no outside text reaches the next address.
        $this->actingAs($this->ann)->get('/civic/rooms?created=https://example.org')->assertRedirect('/messages');
        // The status line of the step before (a room was left, a room was made) is kept for the page that remains.
        $this->actingAs($this->ann)->withSession(['status' => 'You left the room.', '_flash' => ['old' => ['status'], 'new' => []]])
            ->get('/civic/rooms')->assertRedirect('/messages')->assertSessionHas('status', 'You left the room.');

        // The list: a member gets the room with its real fields. The owner mark follows the person.
        $rows = $this->actingAs($this->ann)->getJson('/civic/rooms/list?created='.$this->space)->assertOk()
            ->assertJsonPath('rooms.0.id', $this->space)->assertJsonPath('rooms.0.title', 'Family')
            ->assertJsonPath('rooms.0.is_owner', true)->assertJsonPath('rooms.0.memberCount', 3)
            ->assertJsonPath('created.id', $this->space)->json('rooms');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('late word', (string) $rows[0]['preview']);
        $this->actingAs($this->bo)->getJson('/civic/rooms/list')->assertOk()->assertJsonPath('rooms.0.is_owner', false)->assertJsonPath('created', null);

        // A person outside gets no row, and the share step never names a room the person is not in.
        $zed = $this->person('zed');
        $this->actingAs($zed)->getJson('/civic/rooms/list?created='.$this->space)->assertOk()->assertExactJson(['rooms' => [], 'created' => null]);
        // A guest is sent to sign in.
        auth()->logout();
        $this->getJson('/civic/rooms/list')->assertStatus(401);

        // The route of the old page holds no page any more, and the page file is gone.
        $this->assertStringContainsString('PrivateRoomController@index', (string) \Illuminate\Support\Facades\Route::getRoutes()->getByName('civic.rooms.index')->getActionName());
        $this->assertFileDoesNotExist(resource_path('js/Pages/Civic/PrivateRooms.vue'));
        $this->assertStringContainsString('<RoomsList', (string) file_get_contents(resource_path('js/Pages/Personal/Messages.vue')));
    }
}
