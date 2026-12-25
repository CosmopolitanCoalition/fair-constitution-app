<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\AccountPurge;
use App\Services\Ads\AdAccounts;
use App\Services\Ads\AdCampaigns;
use App\Services\Integrations\ServiceScopes;
use App\Services\Organizations\OrgAccounts;
use App\Support\CredentialVault;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114, lane 5: paid ads for own posts. An ad is made paused, starts only after a named person confirmed the
 * exact total, and stops always. A stand-in answers in the place of each platform and keeps what it was told,
 * so a test reads there if an ad is on. No real service is called; every key, name and number is made up.
 */
class OutsideAdsTest extends TestCase
{
    use OutsideArchiveFixture;

    /** @var array<string, array<string, mixed>> the campaigns the stand-in holds, by id */
    private array $there = [];

    /** @var list<OutRequest> */
    private array $asked = [];

    /** @var array<string, mixed> how the stand-in behaves: down, spend, before (a function that runs before it answers) */
    private array $mood = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        foreach (['2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_30_100000_create_org_accounts', '2026_12_30_110000_create_outside_posts', '2027_02_02_150000_create_outside_archive_accounts', '2027_02_02_180000_create_outside_ads'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Http::swap(new Factory);
        Http::fake(function (OutRequest $r) {
            $this->asked[] = $r;
            if (isset($this->mood['before'])) {
                $f = $this->mood['before'];
                $f($r);
            }
            if (! empty($this->mood['down'])) {
                return Http::response(['error' => ['message' => 'down']], 503);
            }

            return Http::response(...$this->answer($r));
        });
        $this->travelTo(Carbon::parse('2026-06-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->clearArchive();
        parent::tearDown();
    }

    // ── The stand-ins ────────────────────────────────────────────────────────────────────────

    /** @return array{0: mixed, 1?: int, 2?: array<string, string>} */
    private function answer(OutRequest $r): array
    {
        $host = (string) parse_url($r->url(), PHP_URL_HOST);
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $d = $r->data();
        $write = $r->method() !== 'GET';
        $keep = function (string $id, string $state, mixed $total): void {
            $this->there[$id] = ['state' => $state, 'total' => $total];
        };
        $spend = $this->mood['spend'] ?? 0;

        return match (true) {
            $host === 'graph.facebook.com' => match (true) {
                str_ends_with($path, '/me/adaccounts') => [['data' => [['account_id' => '900', 'name' => 'Garden ads', 'currency' => 'EUR', 'account_status' => 1], ['account_id' => '901', 'name' => 'Closed', 'currency' => 'EUR', 'account_status' => 2]]]],
                str_ends_with($path, '/me/accounts') => [['data' => [['id' => '55', 'instagram_business_account' => ['id' => '66']]]]],
                str_ends_with($path, '/campaigns') => [tap(['id' => 'c1'], fn () => $keep('c1', $d['status'], $d['lifetime_budget']))],
                str_ends_with($path, '/adsets') => [['id' => 's1']],
                str_ends_with($path, '/adcreatives') => [['id' => 'k1']],
                str_ends_with($path, '/ads') => [['id' => 'a1']],
                str_ends_with($path, '/insights') => [['data' => [['spend' => (string) $spend, 'impressions' => '1200', 'reach' => '900', 'clicks' => '31']]]],
                str_ends_with($path, '/c1') && $write => [tap(['success' => true], fn () => $this->there['c1']['state'] = $d['status'])],
                str_ends_with($path, '/c1') => [['status' => $this->there['c1']['state'], 'lifetime_budget' => (string) $this->there['c1']['total']]],
                default => [['error' => ['message' => 'unknown', 'code' => 100]], 400],
            },
            $host === 'api.linkedin.com' => match (true) {
                str_ends_with($path, '/adAccounts') => [['elements' => [['id' => 700, 'name' => 'Club ads', 'currency' => 'USD', 'status' => 'ACTIVE']]]],
                str_ends_with($path, '/adCampaignGroups') => [[], 201, ['x-restli-id' => 'g1']],
                str_ends_with($path, '/adCampaigns') => [tap([], fn () => $keep('l1', $d['status'], $d['totalBudget']['amount'])), 201, ['x-restli-id' => 'l1']],
                str_ends_with($path, '/creatives') => [[], 201, ['x-restli-id' => 'k1']],
                str_ends_with($path, '/adTargetingEntities') => [['elements' => [['name' => 'East Germany Region', 'urn' => 'urn:li:geo:1'], ['name' => 'Germany', 'urn' => 'urn:li:geo:101']]]],
                str_ends_with($path, '/adAnalytics') => [['elements' => [['costInLocalCurrency' => (string) $spend, 'impressions' => 1200, 'clicks' => 31]]]],
                str_ends_with($path, '/adCampaigns/l1') && $write => [tap([], fn () => $this->there['l1']['state'] = $d['patch']['$set']['status']), 204],
                str_ends_with($path, '/adCampaigns/l1') => [['status' => $this->there['l1']['state'], 'totalBudget' => ['amount' => $this->there['l1']['total']]]],
                default => [['message' => 'unknown'], 400],
            },
            $host === 'ads-api.reddit.com' => match (true) {
                str_ends_with($path, '/me/businesses') => [['data' => [['id' => 'b1']]]],
                str_ends_with($path, '/businesses/b1/ad_accounts') => [['data' => [['id' => 'a2_1', 'name' => 'Club ads', 'currency' => 'USD']]]],
                str_ends_with($path, '/campaigns') => [tap(['data' => ['id' => 'r1']], fn () => $keep('r1', $d['data']['configured_status'], $d['data']['goal_value']))],
                str_ends_with($path, '/ad_groups') => [['data' => ['id' => 'g1']]],
                str_ends_with($path, '/ads') => [['data' => ['id' => 'a1']]],
                str_ends_with($path, '/reports') => [['data' => ['metrics' => [['spend' => $spend * 1000000, 'impressions' => 1200, 'reach' => 900, 'clicks' => 31]]]]],
                str_ends_with($path, '/campaigns/r1') && $write => [tap(['data' => []], fn () => $this->there['r1']['state'] = $d['data']['configured_status'])],
                str_ends_with($path, '/campaigns/r1') => [['data' => ['configured_status' => $this->there['r1']['state'], 'goal_value' => $this->there['r1']['total']]]],
                default => [['message' => 'unknown'], 400],
            },
            $host === 'api.pinterest.com' => match (true) {
                str_ends_with($path, '/pins/123456789') => [['is_owner' => $this->mood['owner'] ?? true]],
                str_ends_with($path, '/ad_accounts') => [['items' => [['id' => '800', 'name' => 'Pins', 'currency' => 'USD']]]],
                str_ends_with($path, '/analytics') => [[['SPEND_IN_MICRO_DOLLAR' => $spend * 1000000, 'TOTAL_IMPRESSION' => 1200, 'TOTAL_CLICKTHROUGH' => 31]]],
                str_ends_with($path, '/campaigns') && $r->method() === 'POST' => [tap(['items' => [['data' => ['id' => 'p1']]]], fn () => $keep('p1', $d[0]['status'], $d[0]['lifetime_spend_cap']))],
                str_ends_with($path, '/campaigns') => [tap(['items' => [['data' => ['id' => 'p1']]]], fn () => $this->there['p1']['state'] = $d[0]['status'])],
                str_ends_with($path, '/campaigns/p1') => [['status' => $this->there['p1']['state'], 'lifetime_spend_cap' => $this->there['p1']['total']]],
                str_ends_with($path, '/ad_groups') => [['items' => [['data' => ['id' => 'g1']]]]],
                str_ends_with($path, '/ads') => [['items' => [['data' => ['id' => 'a1']]]]],
                default => [['message' => 'unknown'], 400],
            },
            default => [['error' => 'no such address: '.$r->url()], 404],
        };
    }

    private function connect(User $u, string $service, array $config = [], bool $on = true): string
    {
        $token = (string) Str::uuid();
        DB::table('user_secrets')->insert(['id' => $token, 'user_id' => $u->id, 'name' => $service.' sign-in', 'provider' => $service, 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]
            + CredentialVault::seal('user', (string) $u->id, $token, (string) json_encode(['access_token' => 'made-up-access', 'expires_at' => time() + 900000000])));
        $id = (string) Str::uuid();
        DB::table('user_integrations')->insert(['id' => $id, 'user_id' => $u->id, 'provider' => $service, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            'config' => json_encode($config + ['client_id' => 'made-up-app', '_token_id' => $token] + ($on ? ['_ads' => true] : []))]);

        return $id;
    }

    /** An account of an organization that is signed in. */
    private function orgAccount(User $agent, string $org, array $uses): string
    {
        $made = app(OrgAccounts::class)->add($agent, $org, 'facebook', 'Our Page', ['client_id' => 'made-up-app', 'page_id' => '55'], 'made-up-word', $uses);
        $this->assertTrue($made['ok'], $made['message'] ?? '');
        $row = DB::table('org_accounts')->where('id', $made['id'])->first();
        DB::table('user_secrets')->where('id', $row->credential_id)->update(CredentialVault::seal('organization', $org, (string) $row->credential_id, (string) json_encode(['access_token' => 'made-up-access', 'expires_at' => time() + 900000000])));
        DB::table('org_accounts')->where('id', $made['id'])->update(['connected_at' => now(), 'connected_by' => $agent->id]);

        return $made['id'];
    }

    private function sent(string $ownerType, string $ownerId, string $by, string $platform, string $outsideId, string $kind, string $ref): string
    {
        $id = (string) Str::uuid();
        DB::table('outside_posts')->insert(['id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'created_by' => $by, 'platform' => $platform, 'body' => 'The garden opens on Sunday.', 'fields' => '{}', 'attachments' => '[]',
            'account_kind' => $kind, 'account_ref' => $ref, 'state' => 'sent', 'outside_id' => $outsideId, 'sent_at' => now(), 'publish_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function plan(string $account, string $pays, array $post, array $more = []): array
    {
        return $more + ['owner' => 'me', 'account_id' => $account, 'ad_account' => $pays, 'name' => 'Open day', 'total' => '25.50', 'post' => $post, 'countries' => ['DE'], 'category' => 'none', 'ends_at' => '2026-06-15T12:00:00Z'];
    }

    /** A made and paused ad of a person for a Facebook post. @return array{0: User, 1: string, 2: string} */
    private function paused(): array
    {
        $ann = $this->person('ann');
        $account = $this->connect($ann, 'facebook', ['page_id' => '55']);
        $id = $this->actingAs($ann)->postJson('/posts/ads', $this->plan($account, '900', ['kind' => 'sent', 'id' => $this->sent('user', $ann->id, $ann->id, 'facebook', '55_77', 'connection', 'facebook')]))->assertOk()->json('ad.id');
        $this->postJson("/posts/ads/$id/make")->assertOk()->assertJsonPath('ad.state', 'making');
        $this->clock();
        $this->assertSame('paused', $this->row($id)->state);

        return [$ann, $id, $account];
    }

    private function running(): array
    {
        [$ann, $id, $account] = $this->paused();
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk()->assertJsonPath('ad.state', 'starting');
        $this->clock();
        $this->assertSame(['running', 'ACTIVE'], [$this->row($id)->state, $this->there['c1']['state']]);

        return [$ann, $id, $account];
    }

    private function clock(): void
    {
        Artisan::call('ads:work');
    }

    private function row(string $id): object
    {
        return DB::table('outside_ad_campaigns')->where('id', $id)->first();
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_ads_are_off_until_the_owner_switches_them_on(): void
    {
        $ann = $this->person('ann');
        $id = $this->connect($ann, 'facebook', ['page_id' => '55'], false);
        $x = $this->connect($ann, 'x');
        $list = collect($this->actingAs($ann)->getJson('/posts/ads')->assertOk()->json('accounts'))->keyBy('platform');
        $this->assertSame([true, false, true], [$list['facebook']['can'], $list['facebook']['on'], str_contains($list['facebook']['permission']['sign_in'], 'more=ads')]);
        // A service whose ads need another sign-in says so, and cannot be switched on.
        $this->assertSame([false, false], [$list['x']['can'], $list['x']['on']]);
        $this->assertNotEmpty($list['x']['why']);
        $this->putJson("/posts/ads/accounts/$x", ['on' => true])->assertStatus(422);

        $this->getJson("/posts/ads/accounts/$id")->assertStatus(422);
        $this->assertSame([], $this->asked, 'nothing is asked while ads are off');
        $this->putJson("/posts/ads/accounts/$id", ['on' => true])->assertOk();
        $this->assertSame(['900'], array_column($this->getJson("/posts/ads/accounts/$id")->assertOk()->json('ad_accounts'), 'id'), 'a closed ad account is not offered');
        // Another person sees and switches nothing of it.
        $bob = $this->person('bob');
        $this->actingAs($bob)->putJson("/posts/ads/accounts/$id", ['on' => false])->assertStatus(422);
        $this->getJson('/posts/ads?owner='.$this->organization($ann))->assertNotFound();
        $this->assertTrue(json_decode(DB::table('user_integrations')->where('id', $id)->value('config'), true)['_ads']);
    }

    public function test_the_normal_sign_in_never_asks_for_the_permission_of_the_ads(): void
    {
        $this->assertSame('a,b', AdAccounts::scopes('facebook', 'a,b', false, 'connection_id', (string) Str::uuid()));
        $this->assertSame('a,b,ads_management', AdAccounts::scopes('facebook', 'a,b', true, 'connection_id', (string) Str::uuid()));
        $this->assertSame('identity adsread adsedit', AdAccounts::scopes('reddit.two', 'identity', true, 'connection_id', (string) Str::uuid()));
        $this->assertSame('tweet.read', AdAccounts::scopes('x', 'tweet.read', true, 'connection_id', (string) Str::uuid()));
    }

    public function test_an_ad_is_made_paused_with_the_hard_total_and_starts_only_after_the_exact_total_is_confirmed(): void
    {
        [$ann, $id] = $this->paused();
        $this->assertSame(['state' => 'PAUSED', 'total' => 2550], $this->there['c1']);
        $set = collect($this->asked)->first(fn ($r) => str_ends_with($r->url(), '/adsets'))->data();
        $this->assertSame([['countries' => ['DE']], 18, ['facebook']], [$set['targeting']['geo_locations'], $set['targeting']['age_min'], $set['targeting']['publisher_platforms']]);
        $this->assertSame(['Ann', 'Ann'], [$set['dsa_payor'], $set['dsa_beneficiary']]);
        $this->assertStringStartsWith('2026-06-15T12:00:00', $set['end_time']);
        $this->assertSame('55_77', collect($this->asked)->first(fn ($r) => str_ends_with($r->url(), '/adcreatives'))->data()['object_story_id']);

        $this->clock();
        $this->assertSame('PAUSED', $this->there['c1']['state'], 'no clock starts an ad');
        foreach ([['25', 'EUR'], ['25.51', 'EUR'], ['25.50', 'USD'], ['', 'EUR']] as [$total, $currency]) {
            $this->postJson("/posts/ads/$id/start", ['total' => $total, 'currency' => $currency])->assertStatus(422);
        }
        $this->clock();
        $this->assertSame(['paused', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);

        $this->postJson("/posts/ads/$id/start", ['total' => '25,50', 'currency' => 'eur'])->assertOk();
        $this->assertSame('PAUSED', $this->there['c1']['state']);
        $this->clock();
        $ad = $this->getJson("/posts/ads/$id")->assertOk()->json();
        $this->assertSame(['running', 'Ann', true, '25.50 EUR'], [$ad['state'], $ad['confirmed_by'], $ad['is_ad'], $ad['total_label']]);
        $this->assertSame('ACTIVE', $this->there['c1']['state']);

        $this->mood['spend'] = '4.20';
        $this->travel(6)->minutes();
        $this->clock();
        $got = $this->getJson("/posts/ads/$id")->json('results');
        $this->assertSame([420, 1200, 900, 31, '4.20 EUR', '21.30 EUR'], [$got['spent'], $got['seen'], $got['reached'], $got['pressed'], $got['spent_label'], $got['left_label']]);

        $this->postJson("/posts/ads/$id/stop")->assertOk()->assertJsonPath('ad.state', 'stopped')->assertJsonPath('ad.stopped_by', 'Ann');
        $this->assertSame('PAUSED', $this->there['c1']['state']);
        // The row keeps no key, and nothing of a card is asked anywhere.
        $this->assertStringNotContainsString('made-up-access', json_encode($this->row($id)));
        $this->assertTrue($ann->exists);
    }

    public function test_a_total_changed_at_the_service_is_not_started(): void
    {
        [, $id] = $this->paused();
        $this->there['c1']['total'] = 999900;
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $this->clock();
        $this->assertSame(['paused', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
        $this->assertStringContainsString('different total', $this->getJson("/posts/ads/$id")->json('message'));
    }

    public function test_a_stop_goes_on_until_the_service_says_yes_also_with_ads_switched_off_and_a_step_running(): void
    {
        [, $id, $account] = $this->running();
        $this->mood['down'] = true;
        DB::table('outside_ad_campaigns')->where('id', $id)->update(['lease_until' => now()->addHour()]);
        $this->postJson("/posts/ads/$id/stop")->assertOk()->assertJsonPath('ad.state', 'stopping');
        $this->assertNotNull($this->getJson("/posts/ads/$id")->json('message'));
        $this->assertSame('ACTIVE', $this->there['c1']['state']);
        $this->deleteJson("/posts/ads/$id")->assertStatus(409);
        // The use is switched off and the connection too: the stop still reaches the service.
        $this->putJson("/posts/ads/accounts/$account", ['on' => false])->assertOk();
        DB::table('user_integrations')->where('id', $account)->update(['enabled' => false]);
        for ($i = 0; $i < 20; $i++) {
            $this->travel(5)->minutes();
            $this->clock();
        }
        $this->assertSame('stopping', $this->row($id)->state, 'a stop is never given up');
        $this->mood['down'] = false;
        $this->travel(5)->minutes();
        $this->clock();
        $this->assertSame(['stopped', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
    }

    public function test_a_stop_during_the_start_wins(): void
    {
        [, $id] = $this->paused();
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $done = false;
        $this->mood['before'] = function (OutRequest $r) use ($id, &$done): void {
            // The person presses stop while the call that turns the ad on is on its way.
            if (! $done && $r->method() === 'POST' && ($r->data()['status'] ?? '') === 'ACTIVE' && str_ends_with($r->url(), '/c1')) {
                $done = true;
                $this->postJson("/posts/ads/$id/stop")->assertOk();
            }
        };
        $this->clock();
        $this->assertTrue($done);
        $this->assertSame(['stopped', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);

        // An ad that is on again some minutes later (a late call landed) is stopped again.
        $this->mood['before'] = null;
        unset($this->mood['before']);
        $this->there['c1']['state'] = 'ACTIVE';
        $this->travel(6)->minutes();
        $this->clock();
        $this->assertSame(['stopped', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
        // It starts again only with a new confirmation.
        $this->travel(2)->days();
        $this->clock();
        $this->assertSame('PAUSED', $this->there['c1']['state']);
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $this->clock();
        $this->assertSame('ACTIVE', $this->there['c1']['state']);
    }

    public function test_an_ad_stops_at_its_total_and_at_its_end(): void
    {
        [, $id] = $this->running();
        $this->mood['spend'] = '25.50';
        $this->travel(6)->minutes();
        $this->clock();
        $this->assertSame(['stopped', 'limit', 'PAUSED'], [$this->row($id)->state, $this->row($id)->end_reason, $this->there['c1']['state']]);
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertStatus(409);
    }

    public function test_an_ad_past_its_end_is_stopped_also_when_no_result_comes(): void
    {
        [, $id] = $this->running();
        $this->travel(6)->days();
        $this->clock();
        $this->assertSame(['stopped', 'ended', 'PAUSED'], [$this->row($id)->state, $this->row($id)->end_reason, $this->there['c1']['state']]);
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertStatus(409);
    }

    public function test_a_start_with_no_answer_ends_in_a_stop_and_a_making_that_stops_goes_on_from_its_place(): void
    {
        $ann = $this->person('ann');
        $account = $this->connect($ann, 'facebook', ['page_id' => '55']);
        $id = $this->actingAs($ann)->postJson('/posts/ads', $this->plan($account, '900', ['kind' => 'sent', 'id' => $this->sent('user', $ann->id, $ann->id, 'facebook', '55_77', 'connection', 'facebook')]))->json('ad.id');
        $this->postJson("/posts/ads/$id/make");
        $this->mood['before'] = fn (OutRequest $r) => $this->mood['down'] = str_ends_with($r->url(), '/adcreatives');
        $this->clock();
        $this->assertSame('making', $this->row($id)->state);
        unset($this->mood['before'], $this->mood['down']);
        $this->travel(3)->minutes();
        $this->clock();
        $this->assertSame('paused', $this->row($id)->state);
        $this->assertCount(1, array_filter($this->asked, fn ($r) => str_ends_with($r->url(), '/campaigns')), 'the campaign is made one time');

        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $this->mood['down'] = true;
        for ($i = 0; $i < 6; $i++) {
            $this->travel(3)->minutes();
            $this->clock();
        }
        $this->assertSame('stopping', $this->row($id)->state);
        $this->mood['down'] = false;
        $this->travel(2)->minutes();
        $this->clock();
        $this->assertSame(['stopped', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
    }

    public function test_removing_or_stopping_the_connection_or_closing_the_account_stops_the_ad_first(): void
    {
        [$ann, $id] = $this->running();
        app(ServiceScopes::class)->stop((string) $ann->id, 'facebook');
        $this->clock();
        $this->assertSame(['stopped', 'account', 'PAUSED'], [$this->row($id)->state, $this->row($id)->end_reason, $this->there['c1']['state']]);
        app(ServiceScopes::class)->start((string) $ann->id, 'facebook');

        $go = function () use ($id): void {
            $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
            $this->clock();
            $this->assertSame('ACTIVE', $this->there['c1']['state']);
        };
        $go();
        AdCampaigns::ownerClosed((string) $ann->id);
        $this->assertSame(['owner', 'PAUSED'], [$this->row($id)->end_reason, $this->there['c1']['state']]);
        $go();
        $this->deleteJson('/connections/services/facebook')->assertNoContent();
        $this->assertSame(['stopped', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
        $this->assertFalse(DB::table('user_integrations')->where('user_id', $ann->id)->exists());
    }

    public function test_a_connection_that_a_linked_box_takes_back_stops_its_ad_first(): void
    {
        [$ann, $id] = $this->running();
        Schema::dropIfExists('credential_home_keys');
        Schema::create('credential_home_keys', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('from_server_id');
            $t->uuid('wire_id');
            $t->uuid('owner_user_id');
            $t->text('made_integrations');
        });
        foreach (['credential_home_copies', 'credential_home_uses'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->uuid('from_server_id')->nullable();
                $t->uuid('wire_id')->nullable();
            });
        }
        [$server, $wire] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('credential_home_keys')->insert(['id' => (string) Str::uuid(), 'from_server_id' => $server, 'wire_id' => $wire, 'owner_user_id' => $ann->id, 'made_integrations' => json_encode([$this->row($id)->connection_id])]);
        $this->assertSame(200, app(\App\Services\Credentials\Homes\HeldCredentials::class)->receiveRemove($server, ['wire_id' => $wire])[0]);
        $this->assertSame(['stopped', 'account', 'PAUSED'], [$this->row($id)->state, $this->row($id)->end_reason, $this->there['c1']['state']]);
        $this->assertFalse(DB::table('user_integrations')->where('user_id', $ann->id)->exists());
    }

    public function test_an_account_that_goes_while_the_service_is_silent_says_that_the_ad_must_be_looked_at(): void
    {
        [, $id] = $this->running();
        $this->mood['down'] = true;
        $this->deleteJson('/connections/services/facebook')->assertNoContent();
        $ad = $this->getJson("/posts/ads/$id")->json();
        $this->assertSame(['stopped', 'lost', false], [$ad['state'], $ad['end_reason'], $ad['can']['start']]);
        $this->assertStringContainsString('can no longer reach', $ad['message']);
        $this->assertStringStartsWith('https://', $ad['manage']);
    }

    public function test_in_an_organization_a_publisher_prepares_and_only_an_officer_confirms(): void
    {
        [$ann, $bob, $cid] = [$this->person('ann'), $this->person('bob'), $this->person('cid')];
        $org = $this->organization($ann, $bob, $cid);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $bob->id, 'task' => 'publishing', 'created_at' => now(), 'updated_at' => now()]);
        $account = $this->orgAccount($ann, $org, ['read', 'post']);
        $in = $this->plan($account, '900', ['kind' => 'sent', 'id' => $this->sent('organization', $org, $bob->id, 'facebook', '55_77', 'org_account', $account)], ['owner' => $org]);

        $this->actingAs($cid)->postJson('/posts/ads', $in)->assertForbidden();
        $this->actingAs($bob)->postJson('/posts/ads', $in)->assertStatus(422); // the use is off
        $this->putJson("/posts/ads/accounts/$account", ['owner' => $org, 'on' => true])->assertStatus(422); // only an officer switches it
        $this->actingAs($ann)->putJson("/posts/ads/accounts/$account", ['owner' => $org, 'on' => true])->assertOk();
        $this->assertSame(['read', 'post', 'ads'], json_decode(DB::table('org_accounts')->where('id', $account)->value('uses'), true));

        $id = $this->actingAs($bob)->postJson('/posts/ads', $in)->assertOk()->assertJsonPath('ad.advertiser', 'The Garden Club')->json('ad.id');
        $this->postJson("/posts/ads/$id/make")->assertOk();
        $this->clock();
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertForbidden();
        $this->actingAs($cid)->postJson("/posts/ads/$id/stop")->assertNotFound();
        $this->actingAs($ann)->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        // The officer loses the word before the clock comes: nothing starts.
        DB::table('organizations')->where('id', $org)->update(['agent_user_id' => $cid->id]);
        $this->clock();
        $this->assertSame(['paused', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
        DB::table('organizations')->where('id', $org)->update(['agent_user_id' => $ann->id]);
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $this->clock();
        $this->assertSame('ACTIVE', $this->there['c1']['state']);
        // A publisher may stop. The use log names the ads.
        $this->actingAs($bob)->postJson("/posts/ads/$id/stop")->assertOk()->assertJsonPath('ad.state', 'stopped');
        $this->assertTrue(DB::table('credential_uses')->where('use', 'ads')->where('actor_id', $ann->id)->where('outcome', 'ok')->exists());

        // The account is removed while an ad runs: the ad stops first. A new account has ads off.
        $this->actingAs($ann)->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $this->clock();
        $this->assertSame('ACTIVE', $this->there['c1']['state']);
        $this->assertTrue(app(OrgAccounts::class)->remove($ann, $org, $account)['ok']);
        $this->assertSame(['stopped', 'PAUSED'], [$this->row($id)->state, $this->there['c1']['state']]);
        $new = app(OrgAccounts::class)->add($ann, $org, 'facebook', 'Second Page', ['client_id' => 'made-up-app'], 'made-up-word', null);
        $this->assertNotContains('ads', json_decode(DB::table('org_accounts')->where('id', $new['id'])->value('uses'), true));
    }

    public function test_an_ad_of_a_dissolved_organization_stops(): void
    {
        $ann = $this->person('ann');
        $org = $this->organization($ann);
        $account = $this->orgAccount($ann, $org, ['read', 'post', 'ads']);
        $id = $this->actingAs($ann)->postJson('/posts/ads', $this->plan($account, '900', ['kind' => 'sent', 'id' => $this->sent('organization', $org, $ann->id, 'facebook', '77', 'org_account', $account)], ['owner' => $org]))->assertOk()->json('ad.id');
        $this->postJson("/posts/ads/$id/make")->assertOk();
        $this->clock();
        // The number of a photo with no Page in it takes the Page of the account the post went out on.
        $this->assertSame('55_77', collect($this->asked)->first(fn ($r) => str_ends_with($r->url(), '/adcreatives'))->data()['object_story_id']);
        $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => 'EUR'])->assertOk();
        $this->clock();
        DB::table('organizations')->where('id', $org)->update(['status' => 'dissolved']);
        $this->travel(6)->minutes();
        $this->clock();
        $this->assertSame(['stopped', 'owner', 'PAUSED'], [$this->row($id)->state, $this->row($id)->end_reason, $this->there['c1']['state']]);
    }

    public function test_only_an_own_post_that_is_out_is_promoted_and_the_rules_of_each_service_hold(): void
    {
        [$ann, $bob] = [$this->person('ann'), $this->person('bob')];
        $fb = $this->connect($ann, 'facebook', ['page_id' => '55']);
        $mine = $this->sent('user', $ann->id, $ann->id, 'facebook', '55_77', 'connection', 'facebook');
        $try = fn (array $post, array $more = [], string $account = '', string $pays = '900') => $this->actingAs($ann)->postJson('/posts/ads', $this->plan($account ?: $fb, $pays, $post, $more));

        $try(['kind' => 'sent', 'id' => $this->sent('user', $bob->id, $bob->id, 'facebook', '1_2', 'connection', 'facebook')])->assertStatus(422);
        $try(['kind' => 'link', 'id' => '123456789'])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $this->sent('user', $ann->id, $ann->id, 'reddit', 'abc', 'connection', 'reddit')])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], [], '', '901')->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], ['ends_at' => '2026-06-10T20:00:00Z'])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], ['ends_at' => '2027-06-10T20:00:00Z'])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], ['category' => 'jobs', 'age_min' => 30])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], ['total' => '0.50'])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], ['category' => null])->assertStatus(422);
        $try(['kind' => 'sent', 'id' => $mine], ['age_min' => 30, 'age_max' => 40])->assertOk();

        foreach ([['message', false], ['post', true]] as [$kind, $other]) {
            $a = (string) Str::uuid();
            DB::table('outside_archive_posts')->insert(['id' => $a, 'owner_type' => 'user', 'owner_id' => $ann->id, 'platform' => 'facebook', 'source_key' => str_pad($kind, 64, 'x'), 'outside_id' => '5', 'kind' => $kind, 'by_other' => $other, 'body' => 'x', 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $try(['kind' => 'archive', 'id' => $a])->assertStatus(422);
        }
        $a = (string) Str::uuid();
        DB::table('outside_archive_posts')->insert(['id' => $a, 'owner_type' => 'user', 'owner_id' => $ann->id, 'platform' => 'facebook', 'source_key' => str_repeat('y', 64), 'outside_id' => '55_9', 'kind' => 'post', 'by_other' => false, 'body' => 'An old post', 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $try(['kind' => 'archive', 'id' => $a])->assertOk()->assertJsonPath('ad.post.text', 'An old post');

        $li = $this->connect($ann, 'linkedin', ['post_as' => 'page', 'page_id' => '4711']);
        $post = ['kind' => 'sent', 'id' => $this->sent('user', $ann->id, $ann->id, 'linkedin', 'urn:li:share:1', 'connection', 'linkedin')];
        $try($post, ['category' => 'politics'], $li, '700')->assertStatus(422);
        $try($post, ['age_min' => 30], $li, '700')->assertStatus(422);
        DB::table('user_integrations')->where('id', $li)->update(['config' => json_encode(['page_id' => null, 'post_as' => 'profile'] + json_decode(DB::table('user_integrations')->where('id', $li)->value('config'), true))]);
        $try($post, [], $li, '700')->assertStatus(422);
    }

    /** Every other sender: made paused with the hard total, on after the confirmation, off after the stop. */
    public function test_each_service_makes_starts_reads_and_stops(): void
    {
        $ann = $this->person('ann');
        $this->mood['spend'] = '3.25';
        $all = [
            ['instagram', [], '900', 'EUR', 'c1', 2550, '17', 'PAUSED'],
            ['linkedin', ['post_as' => 'page', 'page_id' => '4711'], '700', 'USD', 'l1', '25.50', 'urn:li:share:1', 'PAUSED'],
            ['reddit', [], 'a2_1', 'USD', 'r1', 25500000, 'abc', 'PAUSED'],
            ['pinterest', [], '800', 'USD', 'p1', 25500000, null, 'PAUSED'],
        ];
        foreach ($all as [$service, $config, $pays, $currency, $campaign, $total, $outside]) {
            $account = $this->connect($ann, $service, $config);
            $post = $outside === null ? ['kind' => 'link', 'id' => 'https://www.pinterest.com/pin/a-garden--123456789/'] : ['kind' => 'sent', 'id' => $this->sent('user', $ann->id, $ann->id, $service, $outside, 'connection', $service)];
            $id = $this->actingAs($ann)->postJson('/posts/ads', $this->plan($account, $pays, $post))->assertOk()->json('ad.id');
            $this->postJson("/posts/ads/$id/make")->assertOk();
            $this->clock();
            $this->assertSame('paused', $this->row($id)->state, $service.': '.$this->row($id)->message);
            $this->assertSame(['state' => 'PAUSED', 'total' => $total], $this->there[$campaign], $service);
            $this->postJson("/posts/ads/$id/start", ['total' => '25.50', 'currency' => $currency])->assertOk();
            $this->clock();
            $this->assertSame('ACTIVE', $this->there[$campaign]['state'], $service);
            $this->travel(6)->minutes();
            $this->clock();
            $this->assertSame([325, 1200, 31], array_values(array_intersect_key($this->getJson("/posts/ads/$id")->json('results'), ['spent' => 1, 'seen' => 1, 'pressed' => 1])), $service);
            $this->postJson("/posts/ads/$id/stop")->assertOk()->assertJsonPath('ad.state', 'stopped');
            $this->assertSame('PAUSED', $this->there[$campaign]['state'], $service);
        }
        $ask = fn (string $end) => collect($this->asked)->first(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), $end));
        $this->assertSame('66', collect($this->asked)->first(fn ($r) => str_ends_with($r->url(), '/adcreatives'))->data()['instagram_user_id']);
        $li = $ask('/adAccounts/700/adCampaigns');
        $this->assertSame(['urn:li:geo:101'], $li->data()['targetingCriteria']['include']['and'][0]['or']['urn:li:adTargetingFacet:locations']);
        $this->assertSame(['NOT_POLITICAL', 'urn:li:organization:4711'], [$li->data()['politicalIntent'], $li->data()['associatedEntity']]);
        $this->assertCount(1, $li->header('LinkedIn-Version'));
        $this->assertSame('t3_abc', $ask('/ad_accounts/a2_1/ads')->data()['data']['post_id']);
        $this->assertSame('123456789', $ask('/ad_accounts/800/ads')->data()[0]['pin_id']);
    }

    public function test_a_pin_of_another_person_is_refused(): void
    {
        $ann = $this->person('ann');
        $this->mood['owner'] = false;
        $id = $this->actingAs($ann)->postJson('/posts/ads', $this->plan($this->connect($ann, 'pinterest'), '800', ['kind' => 'link', 'id' => '123456789']))->assertOk()->json('ad.id');
        $this->postJson("/posts/ads/$id/make");
        $this->clock();
        $this->assertSame(['failed', []], [$this->row($id)->state, $this->there]);
        $this->assertStringContainsString('not yours', $this->getJson("/posts/ads/$id")->json('message'));
    }

    public function test_the_rows_of_a_person_go_with_the_account(): void
    {
        $plan = (new \ReflectionMethod(AccountPurge::class, 'plan'))->invoke(app(AccountPurge::class));
        $this->assertSame(['outside_ad_campaigns', 'outside_post_figures'], array_values(array_intersect(array_column($plan, 0), ['outside_ad_campaigns', 'outside_post_figures'])));
    }
}
