<?php

namespace Tests\Feature;

use App\Models\OrgMembership;
use App\Models\User;
use App\Services\Organizations\Discord\OrgDiscordRoles;
use App\Services\Organizations\OrgMembershipService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1106: a member of a level gets the Discord role of the level and loses it when the level ends.
 * Discord is a test double (Http::fake keeps the roles of a made-up server): no request leaves the
 * box. The real run on a real server is the operator's step. Runs on the sqlite fixture connection.
 */
class OrgDiscordRolesTest extends TestCase
{
    use SitesFixture;

    private const GUILD = '111111111111111111';

    private const ROLE_GOLD = '222222222222222222';

    private const ROLE_SILVER = '333333333333333333';

    private const ADA = '444444444444444444';

    private const BEN = '555555555555555555';

    /** A bot token for the tests. It is not a real one. */
    private const BOT = 'test-bot-token-not-real';

    /** @var array<string, list<string>> the roles of each member of the made-up server */
    private array $server = [];

    /** @var list<string> every call the made-up Discord received: "PUT member role" */
    private array $calls = [];

    /** The answer the made-up Discord gives in place of doing the change, when set. */
    private ?array $refuse = null;

    /** The Discord user ID every call fails for, or null. */
    private ?string $refuseMember = null;

    /** The roles of the made-up server, as Discord lists them. */
    private const ROLES = [
        ['id' => self::GUILD, 'name' => '@everyone', 'position' => 0, 'managed' => false],
        ['id' => self::ROLE_SILVER, 'name' => 'Silver friend', 'position' => 1, 'managed' => false],
        ['id' => self::ROLE_GOLD, 'name' => 'Gold friend', 'position' => 2, 'managed' => false],
        ['id' => '777777777777777777', 'name' => 'Club bot', 'position' => 3, 'managed' => true],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        // The sealed credentials and the accounts of an organization, on top of the site tables.
        foreach (['credential_uses', 'credential_grants', 'credential_owner_keys', 'org_accounts', 'user_secrets'] as $table) {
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
        foreach (['2026_12_12_140000_owned_credentials', '2026_12_30_100000_create_org_accounts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake(['discord.com/api/v10/users/@me/guilds' => fn (ClientRequest $request) => $request->header('Authorization')[0] === 'Bot '.self::BOT
            ? Http::response([['id' => self::GUILD, 'name' => 'Garden server', 'owner' => false]]) : Http::response(['message' => '401: Unauthorized'], 401),
            'discord.com/api/v10/guilds/*' => function (ClientRequest $request) {
            $this->assertSame('Bot '.self::BOT, $request->header('Authorization')[0] ?? null);
            if ($request->url() === 'https://discord.com/api/v10/guilds/'.self::GUILD.'/roles') {
                return Http::response(self::ROLES);
            }
            $this->assertSame(1, preg_match('#/guilds/(\d+)/members/(\d+)/roles/(\d+)$#', $request->url(), $m));
            $this->calls[] = $request->method().' '.$m[2].' '.$m[3];
            if ($m[2] === $this->refuseMember) {
                return Http::response(['message' => 'upstream'], 503);
            }
            if ($this->refuse !== null) {
                return Http::response($this->refuse['body'], $this->refuse['status']);
            }
            if ($m[1] !== self::GUILD) {
                return Http::response(['code' => 10004, 'message' => 'Unknown Guild'], 404);
            }
            $have = $this->server[$m[2]] ?? [];
            $this->server[$m[2]] = $request->method() === 'PUT' ? array_values(array_unique([...$have, $m[3]])) : array_values(array_diff($have, [$m[3]]));

            return Http::response(null, 204);
        }]);
    }

    private function org(User $agent): string
    {
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Garden Club', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $org;
    }

    private function member(string $org, User $u, ?string $level): string
    {
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $org, 'user_id' => $u->id, 'kind' => 'member', 'status' => 'active',
            'level_id' => $level, 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** An organization with two levels linked to two roles through its bot account. */
    private function club(): array
    {
        $agent = $this->person('agent@example.org');
        $org = $this->org($agent);
        $gold = $this->actingAs($agent)->postJson("/organizations/$org/levels", ['name' => 'Gold'])->assertOk()->json('id');
        $silver = $this->actingAs($agent)->postJson("/organizations/$org/levels", ['name' => 'Silver'])->assertOk()->json('id');
        $bot = (string) $this->actingAs($agent)->postJson("/organizations/$org/accounts", ['service' => 'discord_bot', 'name' => 'Club bot', 'client_secret' => self::BOT,
            'uses' => ['post', 'roles']])->assertCreated()->json('id');
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$gold", ['guild_id' => self::GUILD, 'role_id' => self::ROLE_GOLD, 'account_id' => $bot])->assertOk();
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$silver", ['guild_id' => self::GUILD, 'role_id' => self::ROLE_SILVER, 'account_id' => $bot])->assertOk();

        return compact('agent', 'org', 'gold', 'silver', 'bot');
    }

    public function test_a_member_of_a_level_gets_the_role_and_loses_it_when_the_level_ends(): void
    {
        ['agent' => $agent, 'org' => $org, 'gold' => $gold, 'silver' => $silver] = $this->club();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, $gold);

        // A member with no Discord ID has no role, and a change of their membership sends nothing.
        $this->assertSame([], $this->calls);
        // Ada writes her own Discord user ID: she gets the role of her level.
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk()
            ->assertJsonPath('mine.discord_user_id', self::ADA)->assertJsonPath('mine.has_role', true)->assertJsonPath('mine.problem', null)->assertJsonPath('manage', false)
            ->assertJsonMissingPath('levels');
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);

        // An officer moves her to another level: the old role is taken and the new one is given.
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$ada->id}/level", ['level_id' => $silver])->assertOk();
        $this->assertSame([self::ROLE_SILVER], $this->server[self::ADA]);
        // To no level: the level ended, the role is taken.
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$ada->id}/level", ['level_id' => null])->assertOk();
        $this->assertSame([], $this->server[self::ADA]);
        $this->assertSame(0, DB::table('org_discord_grants')->count());
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$ada->id}/level", ['level_id' => $gold])->assertOk();
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);

        // She leaves the organization: the role is taken.
        $this->actingAs($ada)->postJson("/organizations/$org/leave", ['note' => null])->assertOk();
        $this->assertSame([], $this->server[self::ADA]);
        $this->assertSame(0, DB::table('org_discord_grants')->count());
        // The node sent Discord ids only: every call is one of the two role calls.
        $this->assertSame(['PUT '.self::ADA.' '.self::ROLE_GOLD, 'DELETE '.self::ADA.' '.self::ROLE_GOLD, 'PUT '.self::ADA.' '.self::ROLE_SILVER,
            'DELETE '.self::ADA.' '.self::ROLE_SILVER, 'PUT '.self::ADA.' '.self::ROLE_GOLD, 'DELETE '.self::ADA.' '.self::ROLE_GOLD], $this->calls);
        foreach (Http::recorded() as [$request]) {
            $this->assertContains((string) $request->body(), ['', '[]'], 'A role call carries no body: no name, no address.');
        }
    }

    public function test_a_member_an_officer_removes_and_a_member_whose_seat_is_taken_back_lose_the_role(): void
    {
        ['agent' => $agent, 'org' => $org, 'gold' => $gold] = $this->club();
        $ada = $this->person('ada@example.org');
        $ben = $this->person('ben@example.org');
        $adaMembership = $this->member($org, $ada, $gold);
        $this->member($org, $ben, $gold);
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk();
        // One Discord account is one member: Ben cannot give Ada's ID.
        $this->actingAs($ben)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertStatus(422);
        $this->actingAs($ben)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => 'ben#1234'])->assertStatus(422);
        $this->actingAs($ben)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::BEN])->assertOk();
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);
        $this->assertSame([self::ROLE_GOLD], $this->server[self::BEN]);

        // An officer ends Ada's membership (the form F-ORG-001 path).
        app(OrgMembershipService::class)->end(OrgMembership::query()->findOrFail($adaMembership), OrgMembership::END_REASON_REMOVED);
        $this->assertSame([], $this->server[self::ADA]);
        $this->assertSame([self::ROLE_GOLD], $this->server[self::BEN]);

        // Ben holds a seat for Cy. Cy accepts, gets the role, and loses it when Ben takes the seat back.
        $cy = $this->person('cy@example.org');
        $this->actingAs($ben)->postJson("/organizations/$org/seats", ['seats' => 2, 'level_id' => $gold])->assertOk();
        $this->actingAs($ben)->postJson("/organizations/$org/seats/give", ['email' => 'cy@example.org'])->assertOk();
        $offer = $this->actingAs($cy)->getJson('/membership-offers')->assertOk()->json('offers.0.id');
        $this->actingAs($cy)->postJson("/membership-offers/$offer/accept")->assertOk();
        $this->actingAs($cy)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => '666666666666666666'])->assertOk()->assertJsonPath('mine.has_role', true);
        $this->assertSame([self::ROLE_GOLD], $this->server['666666666666666666']);
        $seat = $this->actingAs($ben)->getJson("/organizations/$org/seats")->assertOk()->json('group.given.0.id');
        $this->actingAs($ben)->deleteJson("/organizations/$org/seats/$seat")->assertOk();
        $this->assertSame([], $this->server['666666666666666666']);

        // A member who removes their Discord ID loses the role the node gave.
        $this->actingAs($ben)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => ''])->assertOk()->assertJsonPath('mine.discord_user_id', '')->assertJsonPath('mine.has_role', false);
        $this->assertSame([], $this->server[self::BEN]);
        $this->assertSame(0, DB::table('org_discord_grants')->count());
    }

    public function test_a_person_who_accepts_an_offer_at_a_level_and_a_member_list_that_changes_a_level_move_the_role(): void
    {
        ['agent' => $agent, 'org' => $org, 'gold' => $gold, 'silver' => $silver] = $this->club();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, null);
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk()->assertJsonPath('mine.has_role', false);
        $this->assertSame([], $this->calls);

        // A member list names Ada at the level Gold. She accepts the offer: the role is given.
        $csv = fn (string $level) => UploadedFile::fake()->createWithContent('members.csv', "email,level\nada@example.org,$level\n");
        $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $csv('Gold')], ['Accept' => 'application/json'])->assertOk();
        $offer = $this->actingAs($ada)->getJson('/membership-offers')->assertOk()->json('offers.0.id');
        $this->actingAs($ada)->postJson("/membership-offers/$offer/accept")->assertOk();
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);

        // The same list again with another level changes the level of the member, and the role with it.
        $this->actingAs($agent)->post("/organizations/$org/members/import", ['file' => $csv('Silver')], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame($silver, DB::table('org_memberships')->where('user_id', $ada->id)->value('level_id'));
        $this->assertSame([self::ROLE_SILVER], $this->server[self::ADA]);

        // The officer removes the link of the level: the role of its members is taken.
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$silver", ['guild_id' => '', 'role_id' => '', 'account_id' => ''])->assertOk()
            ->assertJsonPath('levels.1.role_id', '')->assertJsonPath('given', 0);
        $this->assertSame([], $this->server[self::ADA]);
    }

    public function test_a_bot_without_the_permission_leaves_one_plain_line_and_the_sweep_gives_the_role_later(): void
    {
        ['agent' => $agent, 'org' => $org, 'gold' => $gold] = $this->club();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, $gold);

        $this->refuse = ['status' => 403, 'body' => ['code' => 50013, 'message' => 'Missing Permissions']];
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk()
            ->assertJsonPath('mine.has_role', false)->assertJsonPath('mine.problem', 'The bot lacks the permission. Give the bot the right "Manage Roles" and put its own role above this role.');
        $this->assertSame(0, DB::table('org_discord_grants')->count());
        // The officers read the line with the name of the member. Another member does not.
        $this->actingAs($agent)->getJson("/organizations/$org/discord-roles")->assertOk()->assertJsonPath('manage', true)
            ->assertJsonPath('problems.0.name', 'Ada')->assertJsonPath('problems.0.message', 'The bot lacks the permission. Give the bot the right "Manage Roles" and put its own role above this role.');

        // The officer gives the bot the permission at Discord. The sweep gives the role that is owed.
        $this->refuse = null;
        $this->artisan('discord:roles-sweep', ['--limit' => 10])->expectsOutputToContain('1 roles given')->assertExitCode(0);
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);
        $this->actingAs($agent)->getJson("/organizations/$org/discord-roles")->assertOk()->assertJsonPath('problems', [])->assertJsonPath('given', 1);

        // A take that Discord could not answer stays owed: the grant is kept and the sweep takes the role later.
        $this->refuse = ['status' => 503, 'body' => ['message' => 'upstream']];
        $this->actingAs($ada)->postJson("/organizations/$org/leave", ['note' => null])->assertOk();
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);
        $this->assertSame(1, DB::table('org_discord_grants')->count());
        $this->refuse = null;
        $this->actingAs($agent)->postJson("/organizations/$org/discord-roles/check")->assertOk()->assertJsonPath('checked.taken', 1)->assertJsonPath('given', 0);
        $this->assertSame([], $this->server[self::ADA]);

        // A member who left the server: nothing is left to take, the grant goes.
        $ben = $this->person('ben@example.org');
        $this->member($org, $ben, $gold);
        $this->actingAs($ben)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::BEN])->assertOk()->assertJsonPath('mine.has_role', true);
        $this->refuse = ['status' => 404, 'body' => ['code' => 10007, 'message' => 'Unknown Member']];
        $this->actingAs($ben)->postJson("/organizations/$org/leave", ['note' => null])->assertOk();
        $this->assertSame(0, DB::table('org_discord_grants')->count());
    }

    public function test_a_member_who_writes_another_discord_id_while_discord_is_down_gets_the_role_and_the_old_account_loses_it_later(): void
    {
        ['org' => $org, 'gold' => $gold] = $this->club();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, $gold);
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk()->assertJsonPath('mine.has_role', true);

        // Discord answers no call for the old account. The role still goes to the new one, and the take stays owed.
        $this->refuseMember = self::ADA;
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::BEN])->assertOk();
        $this->assertSame([self::ROLE_GOLD], $this->server[self::BEN]);
        $this->assertSame([self::ROLE_GOLD], $this->server[self::ADA]);
        $this->assertSame(2, DB::table('org_discord_grants')->count());
        $this->refuseMember = null;
        $this->artisan('discord:roles-sweep', ['--limit' => 10])->assertExitCode(0);
        $this->assertSame([], $this->server[self::ADA]);
        $this->assertSame([self::BEN], DB::table('org_discord_grants')->pluck('discord_user_id')->all());
    }

    public function test_only_an_officer_links_a_level_and_the_organization_must_allow_the_bot_for_roles(): void
    {
        ['agent' => $agent, 'org' => $org, 'gold' => $gold, 'bot' => $bot] = $this->club();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, $gold);
        $link = ['guild_id' => self::GUILD, 'role_id' => self::ROLE_GOLD, 'account_id' => $bot];

        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/levels/$gold", $link)->assertStatus(403);
        $this->actingAs($ada)->postJson("/organizations/$org/discord-roles/check")->assertStatus(403);
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$gold", ['guild_id' => 'my server'] + $link)->assertStatus(422);
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$gold", ['role_id' => self::GUILD] + $link)->assertStatus(422); // the role of everyone
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$gold", ['account_id' => (string) Str::uuid()] + $link)->assertStatus(422);
        // A person outside the organization cannot write an ID for it.
        $this->actingAs($this->person('eve@example.org'))->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::BEN])->assertStatus(422);

        // The organization switches the use off for the bot: no link is saved, and no role is given.
        $this->actingAs($agent)->patchJson("/organizations/$org/accounts/$bot", ['uses' => ['post']])->assertOk();
        $this->actingAs($agent)->putJson("/organizations/$org/discord-roles/levels/$gold", $link)->assertStatus(422);
        $this->actingAs($agent)->getJson("/organizations/$org/discord-roles")->assertOk()->assertJsonPath('accounts.0.roles_on', false);
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk()->assertJsonPath('mine.has_role', false);
        $this->assertSame([], $this->calls);
        $this->assertStringContainsString('Give and take roles', (string) DB::table('org_discord_members')->where('user_id', $ada->id)->value('last_error'));

        // The bot token is never sent to a page.
        foreach (['/discord-roles', '/accounts'] as $path) {
            $this->assertStringNotContainsString(self::BOT, $this->actingAs($agent)->getJson("/organizations/$org$path")->assertOk()->getContent());
        }
        $this->assertTrue(OrgDiscordRoles::ready());
    }

    /** An officer chooses the server and the role by name. The answer holds no token, and a member reads nothing. */
    public function test_an_officer_chooses_the_server_and_the_role_by_name(): void
    {
        ['agent' => $agent, 'org' => $org, 'bot' => $bot] = $this->club();
        $at = "/organizations/$org/discord-roles/choices?account_id=$bot";
        $servers = $this->actingAs($agent)->getJson($at)->assertOk()->assertExactJson(['items' => [['id' => self::GUILD, 'name' => 'Garden server']], 'message' => '']);
        $this->assertStringNotContainsString(self::BOT, $servers->getContent());
        // The role of everyone and the role of the bot itself are not in the list. The highest role is first.
        $this->actingAs($agent)->getJson("$at&guild_id=".self::GUILD)->assertOk()
            ->assertExactJson(['items' => [['id' => self::ROLE_GOLD, 'name' => 'Gold friend'], ['id' => self::ROLE_SILVER, 'name' => 'Silver friend']], 'message' => '']);
        $this->actingAs($agent)->getJson("$at&guild_id=garden")->assertOk()->assertJsonPath('items', [])->assertJsonPath('message', 'An ID of Discord is a number of 15 to 20 digits.');

        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, null);
        $this->actingAs($ada)->getJson($at)->assertStatus(403);
        $this->actingAs($agent)->getJson("/organizations/$org/discord-roles/choices?account_id=".Str::uuid())->assertStatus(422);
        // The organization switches the use off: the bot answers nothing.
        $this->actingAs($agent)->patchJson("/organizations/$org/accounts/$bot", ['uses' => ['post']])->assertOk();
        $this->actingAs($agent)->getJson($at)->assertStatus(422);
        $this->assertSame([], $this->calls);
    }

    /** The guide discord-roles: its reads follow the real state, and its test asks Discord. */
    public function test_the_guide_reads_the_bot_and_the_levels_and_tests_with_one_member(): void
    {
        ['agent' => $agent, 'org' => $org, 'gold' => $gold, 'bot' => $bot] = $this->club();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada, $gold);
        $run = fn ($who, string $id) => app(\App\Services\Flows\Box\KeysGuide::class)->run($id, \App\Services\Flows\FlowHolder::person($who), ['answers' => ['org' => ['id' => $org]], 'organization_id' => $org]);
        $this->assertSame([$org], array_column($run($agent, 'keys.orgs')['items'], 'id'));
        $this->assertSame([], $run($ada, 'keys.orgs')['items']);
        $this->assertSame([true, "/organizations/$org?section=accounts#org-accounts"], [$run($agent, 'keys.bot')['done'], $run($agent, 'keys.bot')['page']]);
        $this->assertSame([true, '/organizations/mine'], [$run($agent, 'keys.roles')['done'], $run($agent, 'keys.roles')['page']]);
        $this->assertSame([false, null], [$run($ada, 'keys.bot')['done'], $run($ada, 'keys.bot')['page']]);
        $this->assertSame('refused', $run($agent, 'keys.roletest')['status']); // nobody wrote an ID yet
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk();
        $this->assertSame(['status' => 'accepted', 'words' => 'One member has a role now. Look at the server to see it.'], $run($agent, 'keys.roletest'));
        $this->assertSame('refused', $run($ada, 'keys.roletest')['status']);
        // The page of the organization is where the link leads.
        DB::table('user_secrets')->delete();
        DB::table('org_member_levels')->update(['discord_role_id' => null]);
        $this->assertFalse($run($agent, 'keys.roles')['done']);
    }
}
