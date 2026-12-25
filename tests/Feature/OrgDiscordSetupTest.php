<?php

namespace Tests\Feature;

use App\Services\Organizations\Discord\DiscordRights;
use App\Services\Organizations\Discord\OrgDiscordPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114, lane 4: a Discord server becomes groups and rooms after a preview, and a member who proved
 * their Discord account is in the groups of their roles. Discord is made up; nothing is written on it.
 */
class OrgDiscordSetupTest extends TestCase
{
    use OrgGroupsRoomsFixture;

    private const ADA = '444444444444444444';

    private const BEN = '555555555555555555';

    protected function setUp(): void
    {
        parent::setUp();
        $this->groupsTables();
    }

    protected function tearDown(): void
    {
        // Nothing in this lane may write on the Discord server.
        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => ! str_starts_with($c, 'GET '))));
        parent::tearDown();
    }

    private function read($agent, string $org, ?string $bot = null): array
    {
        return $this->actingAs($agent)->postJson("/organizations/$org/discord-setup", ['account_id' => $bot ?? $this->bot($agent, $org), 'guild_id' => self::gid(0)])->assertOk()->json('preview');
    }

    private function by(array $rows, string $discordName): array
    {
        return collect($rows)->firstWhere('discord_name', $discordName) ?? [];
    }

    public function test_the_preview_shows_everything_and_makes_nothing(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $p = $this->read($agent, $org);

        $this->assertSame(['id' => self::gid(0), 'name' => 'Garden server', 'people' => 57], $p['server']);
        // The highest role first, without the role of everyone and the role of a bot.
        $this->assertSame(['Admin', 'Board', 'Gardeners', 'Blue'], array_column($p['roles'], 'discord_name'));
        $this->assertSame(['group', 'new'], [$p['roles'][1]['to'], $p['roles'][1]['state']]);
        $this->assertStringContainsString('gives no right to manage', implode(' ', $p['roles'][0]['notes']));
        // The categories are sections, and the channels have their audience.
        $this->assertSame(['Voice garden', 'admins', 'general', 'board-only'], [$p['channels'][1]['discord_name'], $p['channels'][0]['discord_name'], $p['channels'][2]['discord_name'], $p['channels'][3]['discord_name']]);
        $general = $this->by($p['channels'], 'general');
        $this->assertSame([true, 'Talk', 'About everything'], [$general['everyone'], $general['section'], $general['about']]);
        $board = $this->by($p['channels'], 'board-only');
        $this->assertSame([false, ['Board']], [$board['everyone'], $board['seen_by_names']]);
        $this->assertStringContainsString('(1). These rules do not come along', implode(' ', $board['notes']));
        $this->assertSame(['Gardeners'], $this->by($p['channels'], 'Voice garden')['seen_by_names']);
        $this->assertStringContainsString('for the officers only', implode(' ', $this->by($p['channels'], 'admins')['notes']));
        $this->assertSame(['levels' => 0, 'groups' => 4, 'rooms' => 4], $p['makes']);

        foreach (['org_groups', 'org_rooms', 'org_discord_links', 'social_spaces'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        // Three reads of the server and none of a person.
        $this->assertCount(3, $this->calls);
        $this->assertStringNotContainsString('test-bot-token', (string) DB::table('org_discord_setups')->value('snapshot'));
    }

    public function test_the_officer_changes_the_preview_and_applies_it_once(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $gold = $this->level($agent, $org, 'Gold');
        $ben = $this->person('ben@example.org');
        $this->member($org, $ben);
        $bot = $this->bot($agent, $org);
        $first = $this->read($agent, $org, $bot);
        $url = "/organizations/$org/discord-setup/{$first['id']}";

        $p = $this->actingAs($agent)->putJson($url, [
            'roles' => [self::gid(5) => ['to' => 'skip'], self::gid(3) => ['to' => 'skip'], self::gid(2) => ['to' => 'level', 'id' => $gold], self::gid(1) => ['to' => 'new_group', 'name' => 'Garden team']],
            'channels' => [self::gid(24) => ['to' => 'skip'], self::gid(23) => ['to' => 'new_room', 'name' => 'Garden voice']],
        ])->assertOk()->json('preview');
        $this->assertSame(['levels' => 0, 'groups' => 1, 'rooms' => 3], $p['makes']);
        $this->assertSame('links', $this->by($p['roles'], 'Board')['state']);

        // The old preview is not applied, and a member applies nothing.
        $this->actingAs($agent)->postJson("$url/apply", ['stamp' => $first['stamp']])->assertStatus(409);
        $this->actingAs($ben)->postJson("$url/apply", ['stamp' => $p['stamp']])->assertForbidden();
        $this->assertSame(0, DB::table('org_groups')->count());

        $this->actingAs($agent)->postJson("$url/apply", ['stamp' => $p['stamp']])->assertOk()
            ->assertJsonPath('made', ['levels' => 0, 'groups' => 1, 'rooms' => 3, 'links' => 5, 'ended' => 0]);
        $this->assertSame(['Garden team'], DB::table('org_groups')->pluck('name')->all());
        $this->assertSame(['agent', 'ben'], $this->inRoom('general'));
        $this->assertSame(['agent'], $this->inRoom('board-only'));
        $rooms = collect($this->actingAs($agent)->getJson("/organizations/$org/groups")->json('rooms'))->keyBy('name');
        $this->assertSame([['id' => $gold, 'name' => 'Gold']], $rooms['board-only']['audience']['levels']);
        $this->assertSame('Garden team', $rooms['Garden voice']['audience']['groups'][0]['name']);
        $this->assertSame('Talk', $rooms['general']['section']);

        // A second reading and a second apply make nothing twice.
        $again = $this->read($agent, $org, $bot);
        $this->assertSame(['levels' => 0, 'groups' => 2, 'rooms' => 1], $again['makes'], 'What was skipped is offered again.');
        $this->assertSame('linked', $this->by($again['channels'], 'general')['state']);
        $again = $this->actingAs($agent)->putJson($url, ['roles' => [self::gid(5) => ['to' => 'skip'], self::gid(3) => ['to' => 'skip']], 'channels' => [self::gid(24) => ['to' => 'skip']]])->json('preview');
        $this->actingAs($agent)->postJson("$url/apply", ['stamp' => $again['stamp']])->assertOk()
            ->assertJsonPath('made', ['levels' => 0, 'groups' => 0, 'rooms' => 0, 'links' => 0, 'ended' => 0]);
        $this->assertSame([1, 3, 5], [DB::table('org_groups')->count(), DB::table('org_rooms')->count(), DB::table('org_discord_links')->count()]);
        $this->actingAs($agent)->getJson("/organizations/$org/discord-setup")->assertOk()->assertJsonCount(5, 'links')->assertJsonPath('servers.0.name', 'Garden server');
    }

    public function test_a_preview_is_old_when_something_changed_and_a_wrong_choice_is_refused(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $p = $this->read($agent, $org);
        $url = "/organizations/$org/discord-setup/{$p['id']}";
        $this->actingAs($agent)->postJson("/organizations/$org/groups", ['name' => 'board'])->assertOk();
        $this->actingAs($agent)->postJson("$url/apply", ['stamp' => $p['stamp']])->assertStatus(409);
        // The group with the same name is used and not made a second time.
        $p = $this->actingAs($agent)->getJson($url)->assertOk()->json('preview');
        $this->assertSame(['links', 'board'], [$this->by($p['roles'], 'Board')['state'], $this->by($p['roles'], 'Board')['name']]);

        $this->actingAs($agent)->putJson($url, ['roles' => [self::gid(2) => ['to' => 'group', 'id' => (string) Str::uuid()]]])->assertStatus(422);
        $this->actingAs($agent)->putJson($url, ['roles' => [self::gid(66) => ['to' => 'skip']]])->assertStatus(422);
        $this->actingAs($agent)->putJson($url, ['channels' => [self::gid(21) => ['to' => 'new_room', 'for' => 'world']]])->assertStatus(422);

        // The officer keeps one open channel for the officers. The room is then not for every member.
        $ben = $this->person('ben@example.org');
        $this->member($org, $ben);
        $p = $this->actingAs($agent)->putJson($url, ['channels' => [self::gid(21) => ['to' => 'new_room', 'for' => 'officers']]])->assertOk()->json('preview');
        $this->actingAs($agent)->postJson("$url/apply", ['stamp' => $p['stamp']])->assertOk();
        $this->assertSame(['agent'], $this->inRoom('general'));

        // The box forgets the server. The groups and the rooms stay.
        $this->actingAs($agent)->deleteJson($url)->assertOk()->assertJsonPath('links', [])->assertJsonPath('servers', []);
        $this->assertSame(4, DB::table('org_groups')->count());
    }

    public function test_the_bot_needs_the_word_of_the_organization_and_a_refusal_of_discord_is_a_sentence(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        $off = $this->bot($agent, $org, ['post'], 'Posts only');
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup", ['account_id' => $off, 'guild_id' => self::gid(0)])->assertStatus(422);
        $this->assertSame([], $this->calls);
        $on = $this->bot($agent, $org);
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup", ['account_id' => $on, 'guild_id' => self::gid(9)])->assertStatus(422)
            ->assertJsonPath('message', 'The bot cannot reach this server. Invite the bot to the server.');
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup", ['account_id' => $on, 'guild_id' => 'my server'])->assertStatus(422);
        $this->assertSame(0, DB::table('org_discord_setups')->count());
    }

    /** The club after the setup: roles Board and Gardeners became groups with their rooms. */
    private function ready(): array
    {
        $c = $this->club();
        $p = $this->read($c['agent'], $c['org']);
        $this->actingAs($c['agent'])->postJson("/organizations/{$c['org']}/discord-setup/{$p['id']}/apply", ['stamp' => $p['stamp']])->assertOk();
        $this->calls = [];

        return $c + ['setup' => $p['id']];
    }

    public function test_a_typed_id_opens_nothing_and_a_code_in_the_name_proves_the_account(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->ready();
        $ada = $this->person('ada@example.org');
        $this->member($org, $ada);
        $this->people[self::ADA] = ['roles' => [self::gid(2)], 'nick' => 'Ada'];

        // The ID alone gives nothing: anybody could type the ID of a board member.
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk();
        app(OrgDiscordPeople::class)->sweep(10);
        $this->assertSame([], $this->calls);
        $this->assertSame(['agent'], $this->inRoom('board-only'));

        $code = $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/code")->assertOk()->assertJsonPath('code.servers.0', 'Garden server')->json('code.code');
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/check")->assertStatus(422);
        $this->people[self::ADA]['nick'] = 'Ada '.strtolower($code);
        $this->travel(31)->minutes();
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/check")->assertStatus(422);
        $code = $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/code")->json('code.code');
        $this->people[self::ADA]['nick'] = 'Ada '.strtolower($code);
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/check")->assertOk()->assertJsonPath('mine.proved', true)->assertJsonPath('mine.proof', 'name');
        $this->assertSame(['ada', 'agent'], $this->inRoom('board-only'));

        // The role goes on Discord: the next run ends the group and the room.
        $this->people[self::ADA]['roles'] = [self::gid(1)];
        $this->artisan('org:rooms-sweep')->assertSuccessful();
        $this->assertSame(['agent'], $this->inRoom('board-only'));
        $this->assertSame(['ada', 'agent'], $this->inRoom('Voice garden'));

        // Discord is busy: nothing changes. She left the server: the groups end.
        $this->refusePerson = [['message' => 'busy'], 503];
        $this->assertTrue(app(OrgDiscordPeople::class)->sweep(10)['stopped']);
        $this->assertSame(['ada', 'agent'], $this->inRoom('Voice garden'));
        $this->refusePerson = null;
        unset($this->people[self::ADA]);
        app(OrgDiscordPeople::class)->sweep(10);
        $this->assertSame(['agent'], $this->inRoom('Voice garden'));

        // Another ID needs its own proof.
        $this->people[self::BEN] = ['roles' => [self::gid(2)], 'nick' => null];
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::BEN])->assertOk();
        app(OrgDiscordPeople::class)->sweep(10);
        $this->assertSame(['agent'], $this->inRoom('board-only'));
    }

    public function test_an_officer_confirms_a_member_and_an_entry_of_an_officer_outlives_the_role(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->ready();
        [$ada, $ben] = [$this->person('ada@example.org'), $this->person('ben@example.org')];
        $this->member($org, $ada);
        $this->member($org, $ben);
        $this->people[self::ADA] = ['roles' => [self::gid(2), self::gid(1)], 'nick' => 'Ada of the garden'];
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk();

        $this->actingAs($agent)->getJson("/organizations/$org/discord-setup/waiting")->assertOk()->assertJsonPath('waiting.0.user_id', (string) $ada->id)
            ->assertJsonPath('waiting.0.discord_name', 'Ada of the garden / user'.self::ADA);
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/waiting/{$ada->id}")->assertForbidden();
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/waiting/{$ben->id}")->assertNotFound();
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/waiting/{$ada->id}")->assertOk()->assertJsonPath('people.proved', 1)->assertJsonPath('people.members', 2);
        $this->assertSame(['ada', 'agent'], $this->inRoom('board-only'));

        // The officer cannot take out a person a role keeps in, and says so.
        $board = DB::table('org_groups')->where('name', 'Board')->value('id');
        $this->actingAs($agent)->deleteJson("/organizations/$org/groups/$board/members/{$ada->id}")->assertStatus(422);
        // The officer puts her in the group by hand. The role goes, and she stays.
        $this->actingAs($agent)->putJson("/organizations/$org/groups/$board/members/{$ada->id}")->assertOk();
        $this->people[self::ADA]['roles'] = [];
        app(OrgDiscordPeople::class)->sweep(10);
        $this->assertSame(['ada', 'agent'], $this->inRoom('board-only'));
        $this->assertSame(['agent'], $this->inRoom('Voice garden'));

        // The link of a role ends: the people it brought in stay.
        $this->people[self::ADA]['roles'] = [self::gid(1)];
        app(OrgDiscordPeople::class)->sweep(10);
        $link = DB::table('org_discord_links')->where('kind', 'role')->where('discord_name', 'Gardeners')->value('id');
        $this->actingAs($agent)->deleteJson("/organizations/$org/discord-setup/links/$link")->assertOk();
        $this->people[self::ADA]['roles'] = [];
        app(OrgDiscordPeople::class)->sweep(10);
        $this->assertSame(['ada', 'agent'], $this->inRoom('Voice garden'));
    }

    public function test_the_own_discord_sign_in_proves_the_account_and_beats_a_typed_id(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->ready();
        [$ada, $eve] = [$this->person('ada@example.org'), $this->person('eve@example.org')];
        $this->member($org, $ada);
        $this->member($org, $eve);
        $this->people[self::ADA] = ['roles' => [self::gid(2)], 'nick' => null];
        $this->actingAs($eve)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk();
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/account")->assertStatus(422);

        // A stand-in for the connected Discord account of Ada.
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ada->id, 'provider' => 'discord', 'config' => '{}', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $client = Http::fake(['own.discord.test/*' => Http::response(['id' => self::ADA])])->baseUrl('https://own.discord.test');
        $this->partialMock(\App\Services\Integrations\Integrations::class)->shouldReceive('client')->with((string) $ada->id, 'discord')->andReturn($client);

        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/me/account")->assertOk()->assertJsonPath('mine.proof', 'account')->assertJsonPath('mine.discord_user_id', self::ADA);
        $this->assertSame([(string) $ada->id], DB::table('org_discord_members')->pluck('user_id')->all());
        $this->assertSame(['ada', 'agent'], $this->inRoom('board-only'));
        // Now nobody takes it by typing.
        $this->actingAs($eve)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertStatus(422);
    }

    public function test_a_role_gives_a_level_only_to_a_person_without_one(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->club();
        [$gold, $silver] = [$this->level($agent, $org, 'Gold'), $this->level($agent, $org, 'Silver')];
        $p = $this->read($agent, $org);
        $url = "/organizations/$org/discord-setup/{$p['id']}";
        $p = $this->actingAs($agent)->putJson($url, ['roles' => [self::gid(2) => ['to' => 'level', 'id' => $gold]]])->json('preview');
        $this->actingAs($agent)->postJson("$url/apply", ['stamp' => $p['stamp']])->assertOk();

        foreach ([['ada', self::ADA, null], ['ben', self::BEN, $silver], ['cy', '666666666666666666', null]] as [$name, $id, $level]) {
            $u = $this->person("$name@example.org");
            $this->member($org, $u, $level);
            $this->people[$id] = ['roles' => [self::gid(2)], 'nick' => null];
            $this->actingAs($u)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => $id])->assertOk();
            if ($name === 'cy') {
                DB::table('org_member_levels')->where('id', $gold)->update(['locked_at' => now()]);
            }
            $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/waiting/{$u->id}")->assertOk();
        }
        $levels = DB::table('org_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->orderBy('u.email')->pluck('m.level_id')->all();
        $this->assertSame([$gold, $silver, null], $levels);
        $this->assertSame(['ada', 'agent'], $this->inRoom('board-only'));
    }

    public function test_invitations_go_out_only_when_an_officer_orders_them(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->ready();
        foreach (['ada', 'ben'] as $name) {
            $this->member($org, $this->person("$name@example.org"));
        }
        $ada = \App\Models\User::query()->where('email', 'ada@example.org')->firstOrFail();
        $this->actingAs($ada)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => self::ADA])->assertOk();
        $this->calls = [];
        $told = [];
        $this->mock(\App\Services\Notifier\Notifier::class)->shouldReceive('toPerson')->andReturnUsing(function (string $who, string $source, int $p, $title, $body, $key, array $o) use (&$told) {
            $told[] = [$who, $title(), $o['open']];
            $this->assertStringContainsString('Garden Club', $body());

            return null;
        });
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/ask")->assertForbidden();
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/ask")->assertOk()->assertJsonPath('asked', 1);
        $ben = (string) DB::table('users')->where('email', 'ben@example.org')->value('id');
        $this->assertSame([[$ben, 'Link your Discord account', '/organizations/mine']], $told);
        // A second press in the same week tells nobody.
        $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/ask")->assertStatus(422);
        $this->assertCount(1, $told);
        $this->assertSame([], $this->calls);
        $this->actingAs($ada)->postJson("/organizations/$org/discord-setup/invite", [])->assertForbidden();

        // The officer gets a link that asks to join, and a text. The box posts it nowhere.
        Schema::dropIfExists('invites');
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // An organization with a structure has members to join; the ledger of the box is not part of this test.
        Schema::table('organizations', fn ($t) => $t->string('structure')->nullable());
        DB::table('organizations')->update(['structure' => \App\Models\Organization::STRUCTURE_NONPROFIT]);
        $this->mock(\App\Services\AuditService::class)->shouldIgnoreMissing()->shouldReceive('append')->andReturn(new \App\Models\AuditEntry);
        $invite = $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/invite", ['days' => 7])->assertOk()->json('invite');
        $this->assertSame(1, DB::table('invites')->count());
        $this->assertStringContainsString($invite['url'], $invite['text']);
        $this->assertStringStartsWith('Garden Club has its own place now', $invite['text']);
        $this->assertSame([], $this->calls);
    }

    public function test_the_links_and_groups_of_a_person_are_in_the_export_and_go_with_a_closed_account(): void
    {
        ['agent' => $agent, 'org' => $org] = $this->ready();
        [$ada, $ben] = [$this->person('ada@example.org'), $this->person('ben@example.org')];
        foreach ([[$ada, self::ADA], [$ben, self::BEN]] as [$u, $id]) {
            $this->member($org, $u);
            $this->people[$id] = ['roles' => [self::gid(2)], 'nick' => null];
            $this->actingAs($u)->putJson("/organizations/$org/discord-roles/me", ['discord_user_id' => $id])->assertOk();
            $this->actingAs($agent)->postJson("/organizations/$org/discord-setup/waiting/{$u->id}")->assertOk();
        }
        DB::table('org_discord_members')->update(['proof_code' => 'SECRETCODE']);
        $copy = app(\App\Services\Account\ExportSections::class)->build('connections', (string) $ada->id)['connections/organization-groups.json'];
        $this->assertStringContainsString(self::ADA, $copy);
        $this->assertStringNotContainsString(self::BEN, $copy);
        $this->assertStringNotContainsString('SECRETCODE', $copy);
        $this->assertCount(1, json_decode($copy, true)['groups']);

        (require base_path('database/migrations/2027_01_06_130000_create_account_exports_and_closures.php'))->up();
        DB::table('account_closures')->insert(['id' => (string) Str::uuid(), 'user_id' => $ada->id, 'status' => 'closed', 'closed_at' => now()->subDays(40), 'purge_after' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Services\Account\AccountPurge::class)->work(20);
        foreach (['org_discord_members', 'org_group_members'] as $table) {
            $this->assertSame([(string) $ben->id], DB::table($table)->pluck('user_id')->all(), $table);
        }
    }

    public function test_the_rights_of_a_channel_are_counted_as_discord_counts_them(): void
    {
        $role = fn (string $id, int $rights, bool $bot = false) => ['id' => $id, 'name' => $id, 'position' => 1, 'managed' => $bot, 'rights' => $rights];
        $rule = fn (string $id, int $allow, int $deny) => ['id' => $id, 'person' => false, 'allow' => $allow, 'deny' => $deny];
        $of = fn (array $roles, array $rules, int $type = 0) => DiscordRights::of(['id' => 'g', 'roles' => $roles], ['type' => $type, 'rules' => $rules]);
        $v = DiscordRights::VIEW;

        $this->assertTrue($of([$role('g', $v)], [])['everyone']);
        // The server hides everything, and one role has the right to see.
        $this->assertSame(['a'], $of([$role('g', 0), $role('a', $v), $role('b', 0)], [])['roles']);
        // The channel takes the right from everyone, so the right of the role on the server does not help.
        $this->assertSame([], $of([$role('g', $v), $role('a', $v)], [$rule('g', 0, $v)])['roles']);
        $this->assertSame(['b'], $of([$role('g', $v), $role('a', $v), $role('b', 0)], [$rule('g', 0, $v), $rule('b', $v, 0)])['roles']);
        // A role that is refused does not see it. Bots and administrators are not named.
        $this->assertSame([], $of([$role('g', 0), $role('a', $v), $role('bot', $v, true), $role('adm', 8)], [$rule('a', 0, $v)])['roles']);
        // A voice channel needs the right to connect.
        $this->assertFalse($of([$role('g', $v)], [], 2)['everyone']);
        $this->assertTrue($of([$role('g', $v | DiscordRights::CONNECT)], [], 2)['everyone']);
    }
}
