<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1053: the node purges the edge cache of a site when a page is published, through the owner's
 * own connection. The edge service is a test double (Http::fake): no request leaves the box.
 * Runs on the sqlite fixture connection.
 */
class SiteEdgeCacheTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private const ZONE = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        config(['queue.default' => 'sync']);
    }

    /** A Cloudflare connection of the person for one domain. Returns its id. */
    private function connection(User $u, string $domain, bool $enabled = true): string
    {
        $id = (string) Str::uuid();
        DB::table('user_integrations')->insert(['id' => $id, 'user_id' => $u->id, 'provider' => 'cloudflare', 'config' => json_encode(['zone' => $domain]),
            'enabled' => $enabled, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function edge(bool $purgeOk = true): void
    {
        Http::fake([
            'api.cloudflare.com/client/v4/zones?*' => Http::response(['success' => true, 'result' => [['id' => self::ZONE, 'name' => 'example.org']]]),
            'api.cloudflare.com/client/v4/zones/'.self::ZONE.'/purge_cache' => $purgeOk
                ? Http::response(['success' => true, 'result' => ['id' => self::ZONE]])
                : Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'Authentication error']]], 403),
        ]);
    }

    /** @return list<list<string>> the address lists of the purge requests sent */
    private function purged(): array
    {
        $out = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/purge_cache')) {
                $this->assertSame('POST', $request->method());
                $out[] = $request->data()['files'];
            }
        }

        return $out;
    }

    public function test_a_publish_purges_the_pages_of_the_site_through_the_owners_connection(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $mine = $this->connection($ann, 'example.org');
        $bos = $this->connection($bo, 'example.org');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'About', 'slug' => 'about'])->assertOk();
        $this->verifiedHost($site, 'www.example.org');
        $this->verifiedHost($site, 'example.org');
        $this->verifiedHost($site, 'ann.example.net'); // not in the domain of the connection
        DB::table('site_hosts')->insert(['id' => (string) Str::uuid(), 'site_id' => $site['id'], 'host' => 'new.example.org', 'state' => 'pending',
            'verify_token' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        // With no connection chosen a publish sends nothing.
        $this->edge();
        $this->publishMade($ann, $site);
        Http::assertNothingSent();

        // An editor picks one of their own connections. The connection of another person is refused.
        $data = $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->assertOk()->json('edge');
        $this->assertSame([true, [['id' => $mine, 'label' => 'example.org', 'domain' => 'example.org', 'valid' => true]], null], [$data['ready'], $data['choices'], $data['current']]);
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $bos])->assertStatus(422)
            ->assertJsonPath('message', 'Choose one of your own Cloudflare connections.');
        $this->actingAs($bo)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $bos])->assertNotFound();
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $mine])->assertOk()->assertJsonPath('edge.current', $mine);
        Http::assertNothingSent();

        // The publish: one lookup of the domain, then one purge that names each page on each verified host name of that domain.
        $this->publishMade($ann, $site);
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'GET' && str_starts_with($r->url(), 'https://api.cloudflare.com/client/v4/zones?') && $r['name'] === 'example.org');
        $this->assertSame([[
            'https://example.org/', 'https://example.org/about', 'https://www.example.org/', 'https://www.example.org/about',
        ]], $this->purged());
        // Every request went to the edge service of the connection, and to no other computer.
        foreach (Http::recorded() as [$request]) {
            $this->assertStringStartsWith('https://api.cloudflare.com/client/v4/', $request->url());
        }
        $edge = $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->json('edge');
        $this->assertSame([true, 'The edge cache dropped 4 addresses of this site.'], [$edge['ok'], $edge['message']]);
        $this->assertNotNull($edge['checked_at']);

        // The owner takes the connection off: the next publish sends nothing.
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => null])->assertOk()->assertJsonPath('edge.current', null)->assertJsonPath('edge.ok', null);
        $this->edge();
        Http::fake();
        $before = count(Http::recorded());
        $this->publishMade($ann, $site);
        $this->assertCount($before, Http::recorded());
    }

    public function test_a_purge_that_fails_never_stops_the_publish_and_the_editor_says_why(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->verifiedHost($site, 'www.example.org');
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $this->connection($ann, 'example.org')])->assertOk();

        $this->edge(false);
        $this->publishMade($ann, $site);
        $this->signOut();
        $this->get('/site/ann-site')->assertOk();
        $edge = $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->json('edge');
        $this->assertSame([false, 'Cloudflare refused the purge (answer 403). 0 of 1 addresses were purged.'], [$edge['ok'], $edge['message']]);
    }

    public function test_the_edge_service_does_not_answer_or_does_not_know_the_domain(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->verifiedHost($site, 'www.example.org');
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $this->connection($ann, 'example.org')])->assertOk();

        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => []])]);
        $this->publishMade($ann, $site);
        $this->assertSame('Cloudflare did not find the domain example.org for this token.', DB::table('sites')->where('id', $site['id'])->value('edge_message'));
        $this->assertSame([], $this->purged());

        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('no route'));
        $this->publishMade($ann, $site);
        $this->assertSame('Cloudflare did not answer. The edge cache keeps its copies until they run out.', DB::table('sites')->where('id', $site['id'])->value('edge_message'));
        $this->assertFalse((bool) DB::table('sites')->where('id', $site['id'])->value('edge_ok'));
    }

    public function test_no_purge_is_sent_when_the_person_who_connected_it_no_longer_edits_the_site(): void
    {
        $agent = $this->person('agent@example.test');
        $staff = $this->person('staff@example.test');
        $org = $this->madeOrg($agent, 'Bean Club');
        $grant = (string) Str::uuid();
        DB::table('org_staff_grants')->insert(['id' => $grant, 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => 'profile', 'status' => 'active',
            'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $site = $this->madeSite($agent, 'bean-club', 'Bean Club', 'organization', $org);
        $this->verifiedHost($site, 'www.example.org');
        $this->actingAs($staff)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $this->connection($staff, 'example.org')])->assertOk();

        $this->edge();
        $this->publishMade($agent, $site);
        $this->assertCount(1, $this->purged());

        // The staff grant ends. The connection of that person is used no more.
        DB::table('org_staff_grants')->where('id', $grant)->update(['status' => 'revoked']);
        $this->edge();
        Http::fake();
        $before = count(Http::recorded());
        $this->publishMade($agent, $site);
        $this->assertCount($before, Http::recorded());
        $edge = $this->actingAs($agent)->getJson("/settings/sites/{$site['id']}/data")->json('edge');
        $this->assertSame([false, 'The person who connected Cloudflare no longer edits this site. An editor chooses a connection again.'], [$edge['ok'], $edge['message']]);
        // A connection that is off, or has no domain, is not offered as a valid choice.
        $off = $this->connection($this->person('cy@example.test'), 'not a domain');
        $this->assertFalse(app(\App\Services\Sites\SiteEdgeCache::class)->choices(User::query()->where('email', 'cy@example.test')->first())[0]['valid']);
    }

    public function test_a_long_list_of_addresses_goes_in_requests_of_thirty(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        for ($i = 1; $i <= 15; $i++) {
            $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/pages", ['title' => "Page $i", 'slug' => "page-$i"])->assertOk();
        }
        $this->verifiedHost($site, 'www.example.org');
        $this->verifiedHost($site, 'example.org');
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/edge", ['integration_id' => $this->connection($ann, 'example.org')])->assertOk();
        $this->edge();
        $this->publishMade($ann, $site);
        // 16 pages on 2 host names: 32 addresses, in one request of 30 and one of 2.
        $this->assertSame([30, 2], array_map('count', $this->purged()));
        $this->assertSame('The edge cache dropped 32 addresses of this site.', DB::table('sites')->where('id', $site['id'])->value('edge_message'));
    }

    public function test_a_table_check_keeps_only_a_yes(): void
    {
        // A box before the database update: each check says no, and the pages still work.
        foreach (['site_form_entries', 'site_event_rules', 'personal_events', 'personal_calendars'] as $table) {
            \Illuminate\Support\Facades\Schema::dropIfExists($table);
        }
        \Illuminate\Support\Facades\Schema::table('sites', fn ($t) => $t->dropColumn(['edge_integration_id', 'edge_ok', 'edge_message', 'edge_checked_at']));
        $checks = fn () => [\App\Services\Sites\SiteForms::ready(), \App\Services\Sites\SiteEvents::ready(), \App\Services\Sites\SiteEvents::rulesReady(), \App\Services\Sites\SiteEdgeCache::ready()];
        $this->assertSame([false, false, false, false], $checks());
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->assertSame([[], [], 0, false], [$site['calendars'], $site['events'], $site['form_entries_new'], $site['edge']['ready']]);
        $this->publishMade($ann, $site);
        // The update runs while the process lives: the next call says yes.
        \Illuminate\Support\Facades\Schema::create('personal_calendars', fn ($t) => $t->uuid('id')->primary());
        \Illuminate\Support\Facades\Schema::create('personal_events', fn ($t) => $t->uuid('id')->primary());
        (require base_path('database/migrations/2027_01_25_210000_site_events_forms_edge.php'))->up();
        $this->assertSame([true, true, true, true], $checks());
    }
}
