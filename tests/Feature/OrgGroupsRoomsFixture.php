<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Matrix\MatrixClientService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114, lane 4: the tables of the groups and rooms of an organization on the sqlite fixture
 * connection, and a made-up Discord server. No request leaves the box.
 */
trait OrgGroupsRoomsFixture
{
    use SitesFixture;

    /** The made-up server: the roles of each person, and the name they show. @var array<string, array{roles: list<string>, nick: ?string}> */
    protected array $people = [];

    /** @var list<string> every call Discord received: "GET /guilds/..." */
    protected array $calls = [];

    /** Every read of a person gets this answer when set. */
    protected ?array $refusePerson = null;

    /** @var array<string, array> the parts of the made-up server a test changes */
    protected array $serverParts = [];

    protected static function gid(int $n): string
    {
        return '1000000000000000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }

    protected function groupsTables(): void
    {
        $this->sitesTables();
        foreach (['org_discord_links', 'org_discord_setups', 'org_room_leaves', 'org_room_audiences', 'org_rooms', 'org_group_members', 'org_groups', 'room_rules', 'room_rule_admins', 'invites',
            'social_memberships', 'social_spaces', 'matrix_rooms', 'credential_uses', 'credential_grants', 'credential_owner_keys', 'org_accounts', 'user_secrets'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('user_secrets', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('name', 80);
            $t->string('provider', 40);
            $t->text('ciphertext');
            $t->string('hint', 8)->nullable();
            $t->timestampTz('last_revealed_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('space_type', 16);
            $t->string('title', 200);
            $t->string('status', 12)->default('open');
            $t->boolean('is_private')->default(false);
            $t->uuid('owner_org_id')->nullable();
            $t->uuid('owner_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role', 16)->default('member');
            $t->uuid('block_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id')->nullable();
            $t->string('room_type')->nullable();
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->string('space_type')->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('is_encrypted')->default(false);
            $t->timestampTz('tombstoned_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_12_140000_owned_credentials', '2026_12_30_100000_create_org_accounts', '2027_02_02_170000_create_org_groups_and_discord_setup'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The message server of this box is not there in a test: a room has no channel yet.
        $this->mock(MatrixClientService::class)->shouldIgnoreMissing();
        Cache::flush();
        $this->discord();
    }

    /** Roles: 1 Gardeners, 2 Board, 3 Blue, 4 a bot, 5 Admin. Channels: see channels(). */
    protected function discord(): void
    {
        $this->serverParts = [
            'about' => ['id' => self::gid(0), 'name' => 'Garden server', 'approximate_member_count' => 57],
            'roles' => [
                ['id' => self::gid(0), 'name' => '@everyone', 'position' => 0, 'managed' => false, 'permissions' => (string) ((1 << 10) | (1 << 11) | (1 << 20))],
                ['id' => self::gid(3), 'name' => 'Blue', 'position' => 1, 'managed' => false, 'permissions' => '0'],
                ['id' => self::gid(1), 'name' => 'Gardeners', 'position' => 2, 'managed' => false, 'permissions' => '0'],
                ['id' => self::gid(2), 'name' => 'Board', 'position' => 3, 'managed' => false, 'permissions' => '0'],
                ['id' => self::gid(4), 'name' => 'Music bot', 'position' => 4, 'managed' => true, 'permissions' => '0'],
                ['id' => self::gid(5), 'name' => 'Admin', 'position' => 5, 'managed' => false, 'permissions' => '8'],
            ],
            'channels' => [
                ['id' => self::gid(20), 'name' => 'Talk', 'type' => 4, 'position' => 0],
                ['id' => self::gid(21), 'name' => 'general', 'type' => 0, 'position' => 0, 'parent_id' => self::gid(20), 'topic' => 'About everything', 'permission_overwrites' => []],
                ['id' => self::gid(22), 'name' => 'board-only', 'type' => 0, 'position' => 1, 'parent_id' => self::gid(20), 'permission_overwrites' => [
                    ['id' => self::gid(0), 'type' => 0, 'allow' => '0', 'deny' => (string) (1 << 10)], ['id' => self::gid(2), 'type' => 0, 'allow' => (string) (1 << 10), 'deny' => '0'],
                    ['id' => self::gid(4), 'type' => 0, 'allow' => (string) (1 << 10), 'deny' => '0'], ['id' => self::gid(77), 'type' => 1, 'allow' => (string) (1 << 10), 'deny' => '0']]],
                ['id' => self::gid(23), 'name' => 'Voice garden', 'type' => 2, 'position' => 0, 'permission_overwrites' => [
                    ['id' => self::gid(0), 'type' => 0, 'allow' => '0', 'deny' => (string) (1 << 20)], ['id' => self::gid(1), 'type' => 0, 'allow' => (string) (1 << 20), 'deny' => '0']]],
                ['id' => self::gid(24), 'name' => 'admins', 'type' => 0, 'position' => 5, 'permission_overwrites' => [['id' => self::gid(0), 'type' => 0, 'allow' => '0', 'deny' => (string) (1 << 10)]]],
            ],
        ];
        Http::preventStrayRequests();
        Http::fake(['discord.com/api/v10/*' => function (ClientRequest $request) {
            $path = substr($request->url(), strlen('https://discord.com/api/v10'));
            $this->calls[] = $request->method().' '.$path;
            if (($request->header('Authorization')[0] ?? '') !== 'Bot test-bot-token-not-real') {
                return Http::response(['message' => '401: Unauthorized', 'code' => 0], 401);
            }
            $at = '/guilds/'.self::gid(0);
            if (preg_match('#^'.$at.'/members/(\d+)$#', $path, $m)) {
                if ($this->refusePerson !== null) {
                    return Http::response(...$this->refusePerson);
                }
                $p = $this->people[$m[1]] ?? null;

                return $p === null ? Http::response(['message' => 'Unknown Member', 'code' => 10007], 404)
                    : Http::response(['roles' => $p['roles'], 'nick' => $p['nick'] ?? null, 'user' => ['id' => $m[1], 'username' => 'user'.$m[1], 'global_name' => null]]);
            }

            return match ($path) {
                $at.'?with_counts=true' => Http::response($this->serverParts['about']),
                $at.'/roles' => Http::response($this->serverParts['roles']),
                $at.'/channels' => Http::response($this->serverParts['channels']),
                default => Http::response(['message' => 'Missing Access', 'code' => 50001], 403),
            };
        }]);
    }

    /** @return array{agent: User, org: string} */
    protected function club(): array
    {
        $agent = $this->person('agent@example.org');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Garden Club', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return compact('agent', 'org');
    }

    protected function member(string $org, User $u, ?string $level = null): string
    {
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $org, 'user_id' => $u->id, 'kind' => 'member', 'status' => 'active',
            'level_id' => $level, 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function level(User $agent, string $org, string $name): string
    {
        return (string) $this->actingAs($agent)->postJson("/organizations/$org/levels", ['name' => $name])->assertOk()->json('id');
    }

    protected function bot(User $agent, string $org, array $uses = ['post', 'roles'], string $name = 'Club bot'): string
    {
        return (string) $this->actingAs($agent)->postJson("/organizations/$org/accounts", ['service' => 'discord_bot', 'name' => $name, 'client_secret' => 'test-bot-token-not-real', 'uses' => $uses])->assertCreated()->json('id');
    }

    /** @return list<string> the emails of the people in the room with this name */
    protected function inRoom(string $name): array
    {
        return DB::table('social_memberships as m')->join('social_spaces as s', 's.id', '=', 'm.space_id')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('s.title', $name)->whereNull('m.deleted_at')->orderBy('u.email')->pluck('u.email')->map(fn ($v) => strstr((string) $v, '@', true))->all();
    }

    protected function roomId(string $name): string
    {
        return (string) DB::table('social_spaces')->where('title', $name)->value('id');
    }
}
