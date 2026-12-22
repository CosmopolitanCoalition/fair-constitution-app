<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Broadcast\BroadcastSchedules;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Matrix\MatrixPostingGateService;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane scheduled-stream (W-0645). A broadcast of a room planned for a set time: it starts on every
 * saved place at the start time and stops at the end time, through the same start and stop methods
 * the room page uses. The stream server is read through its jobs list, as RoomBroadcastTest does.
 */
class ScheduledBroadcastTest extends TestCase
{
    private const SECRET = 'test-stream-server-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['room_broadcast.secret' => self::SECRET, 'room_broadcast.quality' => '720', 'room_broadcast.pipes' => sys_get_temp_dir().'/bc-'.Str::random(6)]);
        foreach (['org_staff_grants', 'org_memberships', 'organizations', 'matrix_rooms', 'social_spaces', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_13_110000_create_room_broadcasts_table', '2026_12_30_130000_create_broadcast_schedules', '2026_12_30_100000_create_org_accounts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The owner of a private room is read from these two tables.
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('owner_user_id')->nullable();
        });
        // The organization tables, with only the columns the delegation rule reads.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->gateOpens(true);
    }

    /** The room gate has its own tests. Here every room named "!open" admits the person while $open is true. */
    private function gateOpens(bool $open): void
    {
        $this->app->bind(MatrixPostingGateService::class, fn () => new class($open) extends MatrixPostingGateService
        {
            public function __construct(private readonly bool $open) {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (! $this->open || ! str_starts_with($matrixRoomId, '!open')) {
                    throw new \RuntimeException('no');
                }
            }
        });
    }

    private function user(): User
    {
        $u = new User;
        $u->forceFill(['id' => (string) Str::uuid(), 'name' => 'P '.Str::random(4), 'email' => Str::random(8).'@example.test', 'password' => 'x'])->save();

        return $u;
    }

    /** A saved stream place of the person, with its key in the person's own vault, or under the given credential. */
    private function place(User $u, string $provider, string $label, string $key, ?string $secretId = null): void
    {
        $secretId ??= PersonalSecrets::keep((string) $u->id, 'Stream key '.$label, 'rtmp', $key);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider,
            'config' => json_encode(['server' => 'rtmps://live.example.test/app', 'label' => $label]), 'secret_id' => $secretId, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A credential held by an owner other than the person who uses it. */
    private function ownedCredential(string $holderId, string $ownerType, string $ownerId, string $value): string
    {
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal($ownerType, $ownerId, $id, $value) + [
            'id' => $id, 'user_id' => $holderId, 'name' => 'Shared key '.Str::random(4), 'provider' => 'rtmp', 'hint' => SecretVault::hint($value),
            'owner_type' => $ownerType, 'owner_id' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param  array<string, mixed>  $extra */
    private function plan(User $u, array $accounts, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/broadcasts/schedules', $extra + [
            'room' => '!open:x', 'title' => 'Town hall', 'on_node' => false, 'accounts' => $accounts,
            'starts_at' => now()->addHour()->startOfMinute()->toIso8601String(), 'ends_at' => now()->addHours(2)->startOfMinute()->toIso8601String(),
        ]);
    }

    private function jobs(): string
    {
        return (string) $this->withHeaders(['X-Broadcast-Secret' => self::SECRET])->get('/internal/broadcast/jobs')->getContent();
    }

    private function tickNow(): array
    {
        return app(BroadcastSchedules::class)->tick();
    }

    public function test_at_the_start_time_the_stream_starts_on_both_targets_and_stops_at_the_end_time(): void
    {
        $u = $this->user();
        $this->place($u, 'rtmp.club', 'Club channel', 'key-aaa');
        $this->place($u, 'rtmp.team', 'Team page', 'key-bbb');
        $res = $this->plan($u, ['rtmp.club', 'rtmp.team'])->assertStatus(201);
        $this->assertStringNotContainsString('key-', $res->getContent());
        $id = $res->json('schedule.id');
        $this->assertSame(['scheduled', [['key' => 'rtmp.club', 'name' => 'Club channel'], ['key' => 'rtmp.team', 'name' => 'Team page']]], [$res->json('schedule.status'), $res->json('schedule.targets')]);
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertStringNotContainsString('key-', json_encode($row));

        // Another person in the room sees the next scheduled broadcast, with no account names.
        $member = $this->user();
        $seen = $this->actingAs($member)->getJson('/broadcasts/schedules?room='.urlencode('!open:x'))->assertOk();
        $this->assertSame(['Town hall', 'scheduled', ['Stream target (RTMP)']], [$seen->json('next.title'), $seen->json('next.status'), $seen->json('next.places')]);
        $this->assertStringNotContainsString('Club channel', $seen->getContent());
        $this->assertSame([], $seen->json('mine'));
        // A person who may not enter the room sees nothing of it.
        $this->assertNull($this->actingAs($member)->getJson('/broadcasts/schedules?room='.urlencode('!closed:x'))->json('next'));

        // Before the start time nothing goes out.
        $this->tickNow();
        $this->assertSame('', $this->jobs());

        $this->travelTo(\Illuminate\Support\Carbon::parse($row->starts_at));
        $this->assertSame(1, $this->tickNow()['started']);
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame(['running', 1], [$row->status, (int) $row->attempts]);
        $b = DB::table('room_broadcasts')->find($row->broadcast_id);
        $this->assertSame([(string) $u->id, '!open:x', 'Town hall', 'browser'], [(string) $b->user_id, $b->room, $b->title, $b->source]);
        $jobs = $this->jobs();
        $this->assertStringContainsString('[f=flv:onfail=ignore]rtmps://live.example.test/app/key-aaa', $jobs);
        $this->assertStringContainsString('[f=flv:onfail=ignore]rtmps://live.example.test/app/key-bbb', $jobs);
        $this->assertStringStartsWith($row->broadcast_id."\t", $jobs);
        $this->assertTrue($this->actingAs($u)->getJson('/broadcasts/schedules?room='.urlencode('!open:x'))->json('mine.0.broadcast_live'));

        // The browser in the call sends pieces. Thirty seconds later it still runs.
        DB::table('room_broadcasts')->where('id', $b->id)->update(['status' => 'live', 'last_chunk_at' => now()]);
        $this->travel(30)->seconds();
        $this->tickNow();
        $this->assertSame('running', DB::table('broadcast_schedules')->where('id', $id)->value('status'));

        $this->travelTo(\Illuminate\Support\Carbon::parse($row->ends_at));
        $this->assertSame(1, $this->tickNow()['stopped']);
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame(['done', 'schedule'], [$row->status, $row->stopped_by]);
        $b = DB::table('room_broadcasts')->find($row->broadcast_id);
        $this->assertSame(['ended', 'schedule', null], [$b->status, $b->ended_by, $b->sealed_addresses]);
        $this->assertSame('', $this->jobs());
    }

    public function test_a_cancelled_schedule_does_not_start(): void
    {
        $u = $this->user();
        $this->place($u, 'rtmp.club', 'Club channel', 'key-aaa');
        $id = $this->plan($u, ['rtmp.club'])->assertStatus(201)->json('schedule.id');
        $starts = DB::table('broadcast_schedules')->where('id', $id)->value('starts_at');

        $stranger = $this->user();
        $this->actingAs($stranger)->postJson('/broadcasts/schedules/'.$id.'/cancel')->assertStatus(403);
        $this->actingAs($u)->postJson('/broadcasts/schedules/'.$id.'/cancel')->assertOk()->assertJsonPath('schedule.status', 'cancelled');
        $this->actingAs($u)->postJson('/broadcasts/schedules/'.$id.'/cancel')->assertStatus(422);

        $this->travelTo(\Illuminate\Support\Carbon::parse($starts)->addSeconds(5));
        $this->tickNow();
        $this->assertSame(0, DB::table('room_broadcasts')->count());
        $this->assertSame('cancelled', DB::table('broadcast_schedules')->where('id', $id)->value('status'));
        $this->assertSame('', $this->jobs());
    }

    public function test_a_broadcast_started_by_a_schedule_can_be_stopped_by_hand(): void
    {
        $u = $this->user();
        $this->place($u, 'rtmp.club', 'Club channel', 'key-aaa');
        $id = $this->plan($u, ['rtmp.club'])->assertStatus(201)->json('schedule.id');
        $this->travelTo(\Illuminate\Support\Carbon::parse(DB::table('broadcast_schedules')->where('id', $id)->value('starts_at')));
        $this->tickNow();
        $bid = DB::table('broadcast_schedules')->where('id', $id)->value('broadcast_id');
        DB::table('room_broadcasts')->where('id', $bid)->update(['status' => 'live', 'last_chunk_at' => now()]);

        // The ordinary stop route of the broadcast.
        $this->actingAs($u)->postJson('/broadcasts/'.$bid.'/stop')->assertOk();
        $this->tickNow();
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame(['done', 'owner'], [$row->status, $row->stopped_by]);
        $this->assertSame('', $this->jobs());
    }

    public function test_a_person_without_the_right_cannot_schedule(): void
    {
        $u = $this->user();
        $this->place($u, 'rtmp.club', 'Club channel', 'key-aaa');
        // A room the person may not enter.
        $this->plan($u, ['rtmp.club'], ['room' => '!closed:x'])->assertStatus(403);
        // A place that is not one of the person's own.
        $this->plan($u, ['rtmp.nobody'])->assertStatus(422);
        $this->plan($u, [], ['on_node' => false])->assertStatus(422);
        $this->plan($u, ['rtmp.club'], ['ends_at' => now()->addMinutes(30)->toIso8601String()])->assertStatus(422);
        $this->plan($u, ['rtmp.club'], ['starts_at' => now()->subHour()->toIso8601String()])->assertStatus(422);

        // An organization the person does not act for.
        $agent = $this->user();
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Town choir', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->plan($u, ['rtmp.club'], ['owner_type' => 'organization', 'owner_id' => $org])->assertStatus(403);
        $this->assertSame(0, DB::table('broadcast_schedules')->count());

        // The organization's agent schedules with a place that uses the organization's own key. A personal key is refused.
        $this->place($agent, 'rtmp.choir', 'Choir channel', '', $this->ownedCredential((string) $agent->id, 'organization', $org, 'key-org'));
        $this->place($agent, 'rtmp.own', 'Own channel', 'key-own');
        $this->plan($agent, ['rtmp.own'], ['owner_type' => 'organization', 'owner_id' => $org])->assertStatus(422);
        $res = $this->plan($agent, ['rtmp.choir'], ['owner_type' => 'organization', 'owner_id' => $org])->assertStatus(201);
        $this->assertSame('Town choir', $res->json('schedule.owner'));

        // A person the organization gave the task sees and cancels it. Without the task, nothing.
        $staff = $this->user();
        $this->actingAs($staff)->postJson('/broadcasts/schedules/'.$res->json('schedule.id').'/cancel')->assertStatus(403);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => BroadcastSchedules::ORG_TASK, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([$res->json('schedule.id')], collect($this->actingAs($staff)->getJson('/broadcasts/schedules')->json('mine'))->pluck('id')->all());
        $this->actingAs($staff)->postJson('/broadcasts/schedules/'.$res->json('schedule.id').'/cancel')->assertOk();
    }

    public function test_a_schedule_of_an_organization_streams_to_the_accounts_the_organization_keeps(): void
    {
        $agent = $this->user();
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Town choir', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $add = fn (string $name, string $key) => app(\App\Services\Organizations\OrgAccounts::class)->add($agent, $org, 'rtmp', $name, ['server' => 'rtmps://live.example.test/app'], $key, null)['id'];
        [$one, $two] = [$add('Choir channel', 'org-key-one'), $add('Choir page', 'org-key-two')];

        // A person the organization gave the publishing task sees both places. A person outside it sees none.
        $staff = $this->user();
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $staff->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => BroadcastSchedules::ORG_TASK, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $targets = app(\App\Services\Broadcast\StreamTargets::class);
        $this->assertSame(['org:'.$one, 'org:'.$two], array_column($targets->accounts((string) $staff->id), 'key'));
        $this->assertSame([], $targets->accounts((string) $this->user()->id));
        $this->assertIsArray($targets->address((string) $this->user()->id, 'org:'.$one));

        $owner = ['owner_type' => 'organization', 'owner_id' => $org];
        $id = $this->plan($staff, ['org:'.$one, 'org:'.$two], $owner)->assertStatus(201)->json('schedule.id');
        $starts = \Illuminate\Support\Carbon::parse(DB::table('broadcast_schedules')->where('id', $id)->value('starts_at'));
        $this->travelTo($starts);
        $this->assertSame(1, $this->tickNow()['started']);
        $jobs = $this->jobs();
        $this->assertStringContainsString('rtmps://live.example.test/app/org-key-one', $jobs);
        $this->assertStringContainsString('rtmps://live.example.test/app/org-key-two', $jobs);
        $this->assertStringNotContainsString('org-key', (string) json_encode(DB::table('room_broadcasts')->get()));
        $this->assertSame(['Stream target (RTMP)'], $this->actingAs($this->user())->getJson('/broadcasts/schedules?room='.urlencode('!open:x'))->json('next.places'));
        // The officers read each use in the log of the account.
        $this->assertSame(2, DB::table('credential_uses')->where('actor_id', $staff->id)->where('use', 'stream')->where('outcome', 'ok')->count());
        app(\App\Services\Broadcast\Broadcasts::class)->end((string) DB::table('broadcast_schedules')->where('id', $id)->value('broadcast_id'), 'owner');

        // The organization takes the task back before the next one: it does not start.
        $next = $this->plan($staff, ['org:'.$one], $owner + ['room' => '!open:y'])->assertStatus(201)->json('schedule.id');
        DB::table('org_staff_grants')->update(['status' => 'withdrawn']);
        $this->travelTo(\Illuminate\Support\Carbon::parse(DB::table('broadcast_schedules')->where('id', $next)->value('starts_at')));
        $this->tickNow();
        $this->assertSame('failed', DB::table('broadcast_schedules')->where('id', $next)->value('status'));
    }

    public function test_a_removed_target_stops_the_start_with_a_plain_sentence(): void
    {
        $u = $this->user();
        $this->place($u, 'rtmp.club', 'Club channel', 'key-aaa');
        $this->place($u, 'rtmp.team', 'Team page', 'key-bbb');
        $id = $this->plan($u, ['rtmp.club', 'rtmp.team'])->assertStatus(201)->json('schedule.id');
        DB::table('user_integrations')->where('user_id', $u->id)->where('provider', 'rtmp.team')->delete();

        $this->travelTo(\Illuminate\Support\Carbon::parse(DB::table('broadcast_schedules')->where('id', $id)->value('starts_at')));
        $this->assertSame(1, $this->tickNow()['failed']);
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame(['failed', 'The place "Team page" was removed, so the broadcast does not start.'], [$row->status, $row->last_error]);
        $this->assertSame(0, DB::table('room_broadcasts')->count());
        $this->assertSame($row->last_error, $this->actingAs($u)->getJson('/broadcasts/schedules')->json('mine.0.last_error'));
    }

    public function test_a_place_whose_share_ended_does_not_start(): void
    {
        $u = $this->user();
        $owner = $this->user();
        $credential = $this->ownedCredential((string) $owner->id, 'user', (string) $owner->id, 'key-shared');
        $grant = (string) Str::uuid();
        DB::table('credential_grants')->insert(['id' => $grant, 'credential_id' => $credential, 'grantee_type' => 'user', 'grantee_id' => $u->id,
            'uses' => json_encode(['connect']), 'granted_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->place($u, 'rtmp.shared', 'Shared channel', '', $credential);
        $id = $this->plan($u, ['rtmp.shared'])->assertStatus(201)->json('schedule.id');

        DB::table('credential_grants')->where('id', $grant)->update(['revoked_at' => now()]);
        $this->travelTo(\Illuminate\Support\Carbon::parse(DB::table('broadcast_schedules')->where('id', $id)->value('starts_at')));
        $this->tickNow();
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame(['failed', 'The share of the account behind "Shared channel" ended, so the broadcast does not start.'], [$row->status, $row->last_error]);
        $this->assertSame(0, DB::table('room_broadcasts')->count());
    }

    public function test_a_failed_start_says_why_and_is_tried_again_a_few_times(): void
    {
        $u = $this->user();
        $this->place($u, 'rtmp.club', 'Club channel', 'key-aaa');
        $id = $this->plan($u, ['rtmp.club'])->assertStatus(201)->json('schedule.id');
        $starts = \Illuminate\Support\Carbon::parse(DB::table('broadcast_schedules')->where('id', $id)->value('starts_at'));

        // At the start time the room refuses the person. The reason is kept and the start is tried again.
        $this->gateOpens(false);
        $this->travelTo($starts);
        $this->tickNow();
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame(['scheduled', 1, 'The broadcast did not start. You are not in this room.'], [$row->status, (int) $row->attempts, $row->last_error]);
        $this->tickNow(); // within the same minute nothing is tried
        $this->assertSame(1, (int) DB::table('broadcast_schedules')->where('id', $id)->value('attempts'));

        // The room admits the person again: the second try starts. Nobody sends the picture, so the broadcast ends for lack of it.
        $this->gateOpens(true);
        $this->travelTo($starts->copy()->addMinute());
        $this->tickNow();
        $this->assertSame(['running', 2], [DB::table('broadcast_schedules')->where('id', $id)->value('status'), (int) DB::table('broadcast_schedules')->where('id', $id)->value('attempts')]);
        $this->travelTo($starts->copy()->addMinutes(3));
        $this->tickNow();
        $row = DB::table('broadcast_schedules')->find($id);
        // The third and last try starts in the same pass and keeps the reason of the one before.
        $this->assertSame(['running', 3], [$row->status, (int) $row->attempts]);
        $this->assertStringStartsWith('Nobody sent the picture of the room.', (string) $row->last_error);
        $this->travelTo($starts->copy()->addMinutes(5));
        $this->tickNow();
        $row = DB::table('broadcast_schedules')->find($id);
        $this->assertSame('failed', $row->status);
        $this->assertStringStartsWith('Nobody sent the picture of the room.', (string) $row->last_error);
        $this->assertSame(0, DB::table('room_broadcasts')->where('status', '!=', 'ended')->count());
        $this->assertSame('', $this->jobs());
    }
}
