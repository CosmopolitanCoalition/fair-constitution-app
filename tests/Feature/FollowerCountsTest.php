<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Followers\FollowerCounts;
use App\Services\Followers\SpokenFollowers;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\ProfileCard\ProofFetcher;
use App\Services\Sites\Blocks\FollowersBlock;
use App\Services\Sites\SiteContext;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane follower-counts: each service gives its number through the call its connector file names, the box
 * reads an account one time a day, a refusal is kept with its reason, the pages and the voice show the
 * numbers, and a site shows only what an officer picked. Runs on the sqlite fixture connection. Only fake services answer.
 */
class FollowerCountsTest extends TestCase
{
    /** @var array<string, array{0: mixed, 1?: int}> the fake answers by a part of the address, the longest part first */
    private array $answers = [];

    /** @var list<OutRequest> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['follower_counts', 'follower_sources', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_30_100000_create_org_accounts', '2027_02_01_100000_create_follower_counts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['org_memberships' => 'user_id', 'org_staff_grants' => 'grantee_user_id'] as $table => $person) {
            Schema::create($table, function ($t) use ($person) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid($person);
                $t->string('task')->nullable();
                $t->string('status')->default('active');
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        ProofFetcher::$resolver = fn () => ['93.184.216.34'];
        Http::fake(function (OutRequest $r) {
            $this->asked[] = $r;
            foreach ($this->answers as $part => $a) {
                if (str_contains($r->url(), $part)) {
                    return Http::response($a[0], $a[1] ?? 200);
                }
            }

            return Http::response(['message' => 'no such address: '.$r->url()], 404);
        });
    }

    protected function tearDown(): void
    {
        ProofFetcher::$resolver = null;
        parent::tearDown();
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent, string $name = 'Riverside Choir'): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $org, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** An account of the organization that is signed in. */
    private function account(User $agent, string $org, string $service, array $config = [], array $uses = ['read']): string
    {
        $config += ['client_id' => 'made-up-app'] + (isset(collect(ConnectorTemplates::find($service)['fields'])->keyBy('key')['base_url']) ? ['base_url' => 'https://social.example.org'] : []);
        $id = (string) $this->actingAs($agent)->postJson("/organizations/$org/accounts", ['service' => $service, 'name' => 'Main '.$service, 'config' => $config, 'client_secret' => 'made-up-secret', 'uses' => $uses])->assertCreated()->json('id');
        $cred = (string) DB::table('org_accounts')->where('id', $id)->value('credential_id');
        DB::table('user_secrets')->where('id', $cred)->update(CredentialVault::seal('organization', $org, $cred, (string) json_encode(['client_secret' => 'made-up-secret', 'access_token' => 'made-up-access', 'expires_at' => time() + 90000])));
        DB::table('org_accounts')->where('id', $id)->update(['connected_at' => now(), 'connected_by' => $agent->id]);

        return $id;
    }

    private function rowOf(User $u, string $org, string $id): array
    {
        return collect($this->actingAs($u)->getJson("/organizations/$org/reach")->assertOk()->json('rows'))->firstWhere('id', $id);
    }

    public function test_each_service_gives_its_number_through_the_call_of_its_connector_file(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $this->answers = [
            '/me/accounts' => [['data' => [['id' => '1'], ['id' => '2', 'instagram_business_account' => ['id' => '178']]]]],
            '/178?fields=followers_count' => [['followers_count' => 5210]],
            '/1001?fields=followers_count' => [['followers_count' => 340]],
            '/channels/followers?broadcaster_id=77' => [['total' => 91, 'data' => []]],
            'api.twitch.tv/helix/users' => [['data' => [['id' => '77']]]],
            '/youtube/v3/channels' => [['items' => [['statistics' => ['subscriberCount' => '12300', 'hiddenSubscriberCount' => false]]]]],
            '/user/info/?fields=open_id,follower_count' => [['data' => ['user' => ['follower_count' => 8]]]],
            '/users/me?user.fields=public_metrics' => [['data' => ['public_metrics' => ['followers_count' => 0]]]],
            '/r/choirs/about' => [['data' => ['subscribers' => 444]]],
            '/accounts/verify_credentials' => [['followers_count' => 66]],
            '/rest/networkSizes/urn' => [['firstDegreeSize' => 1200]],
            '/users/@me/guilds' => [[['id' => '5', 'name' => 'Choir Hall', 'approximate_member_count' => 250], ['id' => '6', 'name' => 'Other', 'approximate_member_count' => 3]]],
        ];
        $want = ['instagram' => 5210, 'facebook' => 340, 'twitch' => 91, 'youtube' => 12300, 'tiktok' => 8, 'x' => 0, 'reddit' => 444, 'mastodon' => 66, 'linkedin' => 1200, 'discord' => 250];
        $this->assertEqualsCanonicalizing([...array_keys($want), 'bluesky'], FollowerCounts::providers());
        $ids = [];
        foreach (array_keys($want) as $s) {
            $ids[$s] = $this->account($ann, $org, $s, $s === 'facebook' ? ['page_id' => '1001'] : []);
        }
        // Three services need to know what to count. The person says it in plain words or pastes an address.
        foreach (['reddit' => 'https://www.reddit.com/r/choirs/', 'linkedin' => 'https://www.linkedin.com/company/4567/admin/', 'discord' => 'choir hall'] as $s => $target) {
            $this->patchJson("/organizations/$org/reach/{$ids[$s]}", ['target' => $target])->assertOk()->assertJsonPath('read.ok', true);
        }
        $out = app(FollowerCounts::class)->sweep(50);
        $this->assertSame(['total' => 7, 'ok' => 7], $out, (string) json_encode(DB::table('follower_sources')->get(['provider', 'message'])));
        foreach ($want as $s => $n) {
            $this->assertSame($n, $this->rowOf($ann, $org, $ids[$s])['count'], $s);
        }
        $linked = collect($this->asked)->first(fn ($r) => str_contains($r->url(), 'networkSizes'));
        $this->assertStringContainsString('urn:li:organization:4567?edgeType=COMPANY_FOLLOWED_BY_MEMBER', $linked->url());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $linked->header('LinkedIn-Version')[0]);

        $view = $this->getJson("/organizations/$org/reach")->json();
        $this->assertSame(array_sum($want), $view['total']);
        $this->assertNull($view['change'], 'no number from 30 days before');

        // At most one time a day: a second run on the same day calls no service.
        $calls = count($this->asked);
        $this->assertSame(['total' => 0, 'ok' => 0], app(FollowerCounts::class)->sweep(50));
        $this->postJson("/organizations/$org/reach/{$ids['x']}/read")->assertStatus(422);
        $this->assertCount($calls, $this->asked);

        // The use log names the box. No answer holds a token.
        $log = $this->getJson("/organizations/$org/accounts/{$ids['twitch']}/log")->json('entries');
        $this->assertTrue(collect($log)->contains(fn ($e) => $e['who'] === 'This box' && $e['use'] === 'read' && $e['outcome'] === 'ok'));
        $this->assertStringNotContainsString('made-up-access', $this->getJson("/organizations/$org/reach")->getContent());
    }

    public function test_the_change_compares_with_the_number_of_30_days_before(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $id = $this->account($ann, $org, 'youtube');
        foreach (['2027-03-01' => '100', '2027-03-30' => '170', '2027-04-01' => '150'] as $day => $n) {
            $this->travelTo("$day 10:00:00");
            DB::table('user_secrets')->update(CredentialVault::seal('organization', $org, (string) DB::table('org_accounts')->value('credential_id'), (string) json_encode(['access_token' => 'made-up-access', 'expires_at' => time() + 90000])));
            $this->answers = ['/youtube/v3/channels' => [['items' => [['statistics' => ['subscriberCount' => $n]]]]]];
            $this->artisan('followers:read')->assertSuccessful();
        }
        $row = $this->rowOf($ann, $org, $id);
        $this->assertSame([150, '2027-04-01', 50, 'subscribers'], [$row['count'], $row['day'], $row['change'], $row['noun']]);
        $this->assertStringContainsString('rounds', $row['note']);
        $this->assertSame(3, DB::table('follower_counts')->count());
        // The list of accounts shows the same number.
        $this->assertSame(150, $this->getJson("/organizations/$org/accounts")->json('accounts.0.followers.count'));
    }

    public function test_a_refusal_keeps_its_reason_and_the_last_number_and_a_missing_permission_says_how_to_give_it(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $tik = $this->account($ann, $org, 'tiktok');
        $this->answers = ['/user/info/' => [['error' => ['code' => 'scope_not_authorized', 'message' => 'The user did not authorize the scope.']], 401]];
        app(FollowerCounts::class)->sweep(50);
        $row = $this->rowOf($ann, $org, $tik);
        $this->assertSame('permission', $row['status']);
        $this->assertStringContainsString('This count needs one more permission: user.info.stats.', $row['message']);
        $this->assertStringContainsString('did not authorize', $row['message']);

        // The normal sign-in does not ask for the permission. The sign-in for the count does.
        $scope = function (string $url) {
            parse_str((string) parse_url($this->get($url)->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $q);

            return $q['scope'];
        };
        $this->assertStringNotContainsString('user.info.stats', $scope("/organizations/$org/accounts/$tik/connect"));
        $this->assertStringContainsString('user.info.stats', $scope($row['permission']['sign_in']));

        // The person gave it: the number is read at the return, and the next normal sign-in keeps the permission.
        $this->answers = ['/user/info/' => [['data' => ['user' => ['open_id' => 'made-up-id', 'follower_count' => 900]]]], '/oauth/token' => [['access_token' => 'made-up-second', 'expires_in' => 90000]]];
        parse_str((string) parse_url($this->get($row['permission']['sign_in'])->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->get('/connections/services/tiktok/oauth/callback?code=made-up-code&state='.$q['state'])->assertRedirect("/organizations/$org?section=accounts");
        $this->assertSame([900, null], [$this->rowOf($ann, $org, $tik)['count'], $this->rowOf($ann, $org, $tik)['status']]);
        $this->assertStringContainsString('user.info.stats', $scope("/organizations/$org/accounts/$tik/connect"));

        // A later refusal keeps the last good number.
        $this->travel(1)->days();
        $this->answers = ['/user/info/' => [['message' => 'down'], 500]];
        app(FollowerCounts::class)->sweep(50);
        $row = $this->rowOf($ann, $org, $tik);
        $this->assertSame([900, 'refused'], [$row['count'], $row['status']]);
    }

    public function test_a_reason_is_in_the_language_of_the_reader_holds_no_key_and_only_an_officer_reads_it(): void
    {
        $ann = $this->person('Ann');
        $ben = $this->person('Ben');
        $org = $this->organization($ann);
        $this->join($org, $ben);
        $ig = $this->account($ann, $org, 'instagram', ['ig_user_id' => '178']);
        $fb = $this->account($ann, $org, 'facebook');
        $you = $this->account($ann, $org, 'youtube');
        $dis = $this->account($ann, $org, 'discord');
        $this->answers = [
            '/178?fields' => [['error' => ['message' => 'Malformed access token made-up-access', 'code' => 190]], 400],
            '/youtube/' => [['error' => ['code' => 403, 'message' => 'Quota exceeded', 'errors' => [['reason' => 'quotaExceeded']]]], 403],
            '/users/@me/guilds' => [[['id' => '5', 'name' => 'Private Hall', 'approximate_member_count' => 2], ['id' => '6', 'name' => 'Other', 'approximate_member_count' => 3]]],
        ];
        $this->artisan('followers:read')->assertSuccessful();
        $kept = (string) json_encode(DB::table('follower_sources')->get());
        $this->assertStringNotContainsString('made-up-access', $kept);
        $this->assertStringNotContainsString('Private Hall', $kept, 'the servers of a person are not kept');

        $row = $this->rowOf($ann, $org, $ig);
        $this->assertStringContainsString('Sign in to it again. The provider said: Malformed access token ***', $row['message']);
        app('translator')->setLoaded(['*' => ['*' => ['es' => ['The account is not signed in. Sign in to it again.' => 'La cuenta no tiene sesion.']]]]);
        app()->setLocale('es');
        $this->assertStringStartsWith('La cuenta no tiene sesion.', collect(app(FollowerCounts::class)->of('organization', $org, true)['rows'])->firstWhere('id', $ig)['message']);
        app()->setLocale('en');

        // An empty Page ID opens the settings of the account. Too many calls: no second try on this day.
        $row = $this->rowOf($ann, $org, $fb);
        $this->assertSame('setting', $row['status']);
        $this->assertStringContainsString("/connections/services/facebook/setup?owner=organization&id=$org&account=$fb&at=choose", $row['guide']);
        $this->assertSame(['limit', false], [$this->rowOf($ann, $org, $you)['status'], $this->rowOf($ann, $org, $you)['can_read']]);

        // The officer who asks sees the names once. A member sees no reason at all.
        $this->assertStringContainsString('Private Hall', $this->patchJson("/organizations/$org/reach/$dis", ['target' => 'Wrong'])->assertOk()->json('read.message'));
        foreach (["/organizations/$org/reach", "/organizations/$org/accounts"] as $url) {
            $this->assertStringNotContainsString('Malformed', $this->actingAs($ben)->getJson($url)->assertOk()->getContent());
        }
        $this->assertStringNotContainsString('Malformed', app(SpokenFollowers::class)->tool((string) $ben->id, ['text' => 'how many followers do we have'])['text']);
    }

    public function test_two_pages_are_never_compared_and_a_pasted_address_gives_the_right_id(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $fb = $this->account($ann, $org, 'facebook', ['page_id' => '1001']);
        $set = fn (string $page) => DB::table('org_accounts')->where('id', $fb)->update(['config' => json_encode(['client_id' => 'made-up-app', 'page_id' => $page])]);
        $this->answers = ['/1001?' => [['followers_count' => 9000]], '/2002?' => [['followers_count' => 10]]];
        app(FollowerCounts::class)->sweep(50);
        $set('2002');
        $row = $this->rowOf($ann, $org, $fb);
        $this->assertSame([null, true], [$row['count'], $row['can_read']]);
        $this->postJson("/organizations/$org/reach/$fb/read")->assertOk()->assertJsonPath('rows.0.count', 10);
        DB::table('follower_counts')->insert(['id' => (string) Str::uuid(), 'source_id' => DB::table('follower_sources')->value('id'), 'day' => now()->utc()->subDays(30)->toDateString(), 'count' => 8000, 'counted' => 'another.page']);
        $this->assertNull($this->rowOf($ann, $org, $fb)['change']);

        $in = $this->account($ann, $org, 'linkedin');
        $this->patchJson("/organizations/$org/reach/$in", ['target' => 'https://www.linkedin.com/company/acme-2000/'])->assertStatus(422);
        $this->patchJson("/organizations/$org/reach/$in", ['target' => 'https://www.linkedin.com/company/4567/admin/']);
        $red = $this->account($ann, $org, 'reddit');
        $this->patchJson("/organizations/$org/reach/$red", ['target' => 'https://old.reddit.com/r/choirs/comments/abc/hello/?x=1']);
        $this->assertSame(['4567', 'choirs'], [DB::table('follower_sources')->where('provider', 'linkedin')->value('target'), DB::table('follower_sources')->where('provider', 'reddit')->value('target')]);

        // An account that is removed takes its numbers with it, and an organization that is gone too.
        DB::table('org_accounts')->where('id', $fb)->update(['removed_at' => now()]);
        app(FollowerCounts::class)->sweep(50);
        $this->assertSame(0, DB::table('follower_sources')->where('org_account_id', $fb)->count());
        DB::table('organizations')->update(['deleted_at' => now()]);
        app(FollowerCounts::class)->sweep(50);
        $this->assertSame(0, DB::table('follower_sources')->count());
    }

    public function test_a_linkedin_page_account_counts_the_chosen_page_and_keeps_its_posting(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $in = $this->account($ann, $org, 'linkedin', ['post_as' => 'page', 'page_id' => '4567']);
        $this->answers = ['/rest/networkSizes/urn:li:organization:4567' => [['firstDegreeSize' => 321]]];
        $this->postJson("/organizations/$org/reach/$in/read")->assertOk()->assertJsonPath('rows.0.count', 321)->assertJsonPath('rows.0.target.value', '4567');

        // The sign-in for a Page holds the permission of the count already, so nothing is taken away from it.
        $page = 'openid profile w_organization_social rw_organization_admin';
        $this->assertSame($page, FollowerCounts::scopes('linkedin', $page, true, 'org_account_id', $in));
        $this->assertSame('rw_organization_admin', FollowerCounts::scopes('linkedin', 'openid profile w_member_social', true, 'org_account_id', $in));
    }

    public function test_the_number_of_a_site_block_follows_the_language_of_the_reader(): void
    {
        $b = ['title' => '', 'rows' => [['service_name' => 'X', 'noun' => 'followers', 'count' => 1234567]]];
        $this->assertStringContainsString('1,234,567', view('sites.blocks.followers', ['b' => $b])->render());
        if (class_exists(\NumberFormatter::class)) {
            app()->setLocale('de');
            $this->assertStringContainsString('1.234.567', view('sites.blocks.followers', ['b' => $b])->render());
        }
    }

    public function test_a_hidden_number_is_not_kept_and_too_many_calls_stop_that_service_for_the_run(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $you = $this->account($ann, $org, 'youtube');
        $this->account($ann, $org, 'x');
        $two = $this->organization($ann, 'Second');
        $this->account($ann, $two, 'x');
        $this->answers = ['/youtube/' => [['items' => [['statistics' => ['subscriberCount' => '50', 'hiddenSubscriberCount' => true]]]]], 'api.x.com' => [['title' => 'Too Many Requests'], 429]];
        app(FollowerCounts::class)->sweep(50);
        $this->assertSame([null, 'hidden'], [$this->rowOf($ann, $org, $you)['count'], $this->rowOf($ann, $org, $you)['status']]);
        $this->assertCount(1, array_filter($this->asked, fn ($r) => str_contains($r->url(), 'api.x.com')));
    }

    public function test_only_accounts_with_the_use_read_are_read_and_only_an_officer_changes_the_numbers(): void
    {
        $ann = $this->person('Ann');
        $ben = $this->person('Ben');
        $eve = $this->person('Eve');
        $org = $this->organization($ann);
        $this->join($org, $ben);
        $id = $this->account($ann, $org, 'youtube', [], ['post']);
        $this->assertSame(['total' => 0, 'ok' => 0], app(FollowerCounts::class)->sweep(50));
        $this->assertSame([], $this->asked);
        $this->assertFalse($this->rowOf($ann, $org, $id)['allowed']);

        $this->actingAs($ben)->getJson("/organizations/$org/reach")->assertOk()->assertJsonPath('can_manage', false)->assertJsonMissingPath('rows.0.can_read');
        $this->postJson("/organizations/$org/reach/$id/read")->assertForbidden();
        $this->patchJson("/organizations/$org/reach/$id", ['on_site' => true])->assertForbidden();
        $this->postJson("/organizations/$org/reach", ['service' => 'bluesky', 'name' => 'a.bsky.social'])->assertForbidden();
        $this->actingAs($eve)->getJson("/organizations/$org/reach")->assertForbidden();
        // An officer of another organization does not reach this account.
        $this->patchJson('/organizations/'.$this->organization($eve, 'Eve and friends')."/reach/$id", ['on_site' => true])->assertNotFound();
    }

    public function test_an_organization_follows_a_public_name_with_no_sign_in(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $this->answers = ['public.api.bsky.app/xrpc/app.bsky.actor.getProfile?actor=choir.bsky.social' => [['followersCount' => 31]],
            'https://mastodon.example/api/v1/accounts/lookup?acct=choir' => [['followers_count' => 12]], '/invites/AbC123?with_counts=true' => [['approximate_member_count' => 77]]];
        $this->actingAs($ann)->postJson("/organizations/$org/reach", ['service' => 'bluesky', 'name' => 'https://bsky.app/profile/choir.bsky.social'])->assertOk()->assertJsonPath('total', 31);
        $this->postJson("/organizations/$org/reach", ['service' => 'bluesky', 'name' => '@choir.bsky.social'])->assertStatus(422);
        $this->postJson("/organizations/$org/reach", ['service' => 'mastodon', 'name' => 'https://mastodon.example/@choir'])->assertOk()->assertJsonPath('total', 43);
        $this->postJson("/organizations/$org/reach", ['service' => 'discord', 'name' => 'https://discord.gg/AbC123'])->assertOk()->assertJsonPath('total', 120);
        foreach ($this->asked as $r) {
            $this->assertFalse($r->hasHeader('Authorization'));
        }
        // Not a name, a service that needs an account, and a server in the home network.
        $this->postJson("/organizations/$org/reach", ['service' => 'mastodon', 'name' => 'choir'])->assertStatus(422);
        $this->postJson("/organizations/$org/reach", ['service' => 'instagram', 'name' => 'choir'])->assertStatus(422);
        ProofFetcher::$resolver = fn () => ['192.168.1.5'];
        $calls = count($this->asked);
        $rows = $this->postJson("/organizations/$org/reach", ['service' => 'mastodon', 'name' => 'a@inside.example'])->assertOk()->json('rows');
        $this->assertCount($calls, $this->asked);
        $last = collect($rows)->firstWhere('name', 'a@inside.example');
        $this->assertNull($last['count']);
        $this->deleteJson("/organizations/$org/reach/{$last['id']}")->assertOk()->assertJsonCount(3, 'rows');
    }

    public function test_a_person_sees_the_numbers_of_the_own_connections_and_the_uses_of_the_connection_decide(): void
    {
        $ann = $this->person('Ann');
        $id = (string) Str::uuid();
        DB::table('user_integrations')->insert(['id' => $id, 'user_id' => $ann->id, 'provider' => 'bluesky', 'config' => json_encode(['handle' => 'ann.bsky.social', '_uses' => ['routines']]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->answers = ['getProfile?actor=ann.bsky.social' => [['followersCount' => 1500]]];
        app(FollowerCounts::class)->sweep(50);
        $this->assertSame([], $this->asked);
        $this->actingAs($ann)->getJson('/connections/reach')->assertOk()->assertJsonPath('rows.0.allowed', false)->assertJsonPath('total', null);

        DB::table('user_integrations')->update(['config' => json_encode(['handle' => '@ann.bsky.social'])]);
        $this->postJson("/connections/reach/$id/read")->assertOk()->assertJsonPath('total', 1500);
        $this->actingAs($this->person('Eve'))->postJson("/connections/reach/$id/read")->assertNotFound();

        // The numbers of a connection go when the connection goes.
        DB::table('user_integrations')->delete();
        app(FollowerCounts::class)->sweep(50);
        $this->assertSame([0, 0], [DB::table('follower_sources')->count(), DB::table('follower_counts')->count()]);
    }

    public function test_the_voice_gives_the_number_of_us_and_of_one_service(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $this->join($org, $ann);
        $this->account($ann, $org, 'instagram', ['ig_user_id' => '178']);
        $this->account($ann, $org, 'youtube');
        $this->answers = ['/178?fields' => [['followers_count' => 5210]], '/youtube/' => [['items' => [['statistics' => ['subscriberCount' => '40']]]]]];
        app(FollowerCounts::class)->sweep(50);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'bluesky', 'config' => json_encode(['handle' => 'ann.bsky.social']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $say = fn (string $text) => app(SpokenFollowers::class)->tool((string) $ann->id, ['text' => $text]);

        $all = $say('How many followers do we have?');
        $this->assertSame(5250, $all['data']['total']);
        $this->assertStringContainsString('In total 5,250 over 2 accounts.', $all['text']);
        $one = $say('How many people follow us on Instagram?');
        $this->assertSame([5210], array_column($one['data']['accounts'], 'count'));
        $this->assertStringContainsString('5,210 followers, read on', $one['text']);
        $this->assertStringContainsString('/organizations/'.$org, $one['text']);
        $this->assertSame(['bluesky'], array_column($say('how many followers do I have')['data']['accounts'], 'service'));
        $this->assertStringContainsString('No TikTok account is connected', $say('how many people follow us on TikTok')['text']);

        // The spoken words reach the tool through the assistant with no model.
        $route = new \ReflectionMethod(AssistantService::class, 'viaRouter');
        $this->assertSame('flc_followers', $route->invoke(app(AssistantService::class), (string) $ann->id, 'How many people follow us on Instagram?')['tool'] ?? null);
    }

    public function test_a_site_shows_only_the_chosen_accounts_an_officer_lets_it_show(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $a = $this->account($ann, $org, 'youtube');
        $b = $this->account($ann, $org, 'mastodon');
        $this->answers = ['/youtube/' => [['items' => [['statistics' => ['subscriberCount' => '4100']]]]], 'verify_credentials' => [['followers_count' => 9]]];
        app(FollowerCounts::class)->sweep(50);
        $ctx = new SiteContext((string) Str::uuid(), 'organization', $org);
        $block = app(FollowersBlock::class);
        $data = $block->clean(['title' => 'Follow us', 'accounts' => [$a, $b, 'nonsense']], $ctx);
        $this->assertSame([$a, $b], $data['accounts']);
        $this->assertNull($block->present($data, $ctx));

        $this->patchJson("/organizations/$org/reach/$a", ['on_site' => true])->assertOk();
        $shown = $block->present($data, $ctx);
        $this->assertSame([4100], array_column($shown['rows'], 'count'));
        $html = view('sites.blocks.followers', ['b' => $shown])->render();
        $this->assertStringContainsString('4,100', $html);
        $this->patchJson("/organizations/$org/reach/$a", ['on_site' => false])->assertOk();
        $this->assertNull($block->present($data, $ctx));
    }
}
