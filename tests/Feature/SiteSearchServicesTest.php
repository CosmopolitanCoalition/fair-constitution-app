<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Sites\GoogleSearchFigures;
use App\Services\Sites\SearchFigureSource;
use App\Services\Sites\SiteSearchServices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1107: the owner enters the verification mark of a search service, the front page of the
 * published site carries it, and the editor shows the search figures. The search service is a
 * test double: no request leaves the box. Runs on the sqlite fixture connection.
 */
class SiteSearchServicesTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private const GOOGLE = 'abcDEF123_-ghiJKL456mnoPQR789stuVWX012yzAB';

    private const BING = '0123456789ABCDEF0123456789ABCDEF';

    /** @var list<array<string, mixed>> the calls the made-up search service received */
    public array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
    }

    /** A made-up search service that knows one site. */
    private function service(array $answer): void
    {
        $test = $this;
        $this->app->instance(SearchFigureSource::class, new class($test, $answer) implements SearchFigureSource
        {
            public function __construct(private readonly SiteSearchServicesTest $test, private readonly array $answer) {}

            public function figures(string $userId, string $provider, array $hosts, string $fromDay, string $toDay): array
            {
                $this->test->asked[] = compact('userId', 'provider', 'hosts', 'fromDay', 'toDay');

                return $this->answer;
            }
        });
    }

    private function connection(User $u, bool $enabled = true): string
    {
        $id = (string) Str::uuid();
        DB::table('user_integrations')->insert(['id' => $id, 'user_id' => $u->id, 'provider' => 'search_console', 'config' => json_encode(['client_id' => 'x']),
            'enabled' => $enabled, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_the_owner_enters_a_mark_and_the_front_page_carries_it_after_publish(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/pages", ['title' => 'About', 'slug' => 'about'])->assertOk();
        $this->publishMade($ann, $site);
        $this->signOut();
        $this->get('/site/ann-site')->assertOk()->assertDontSee('google-site-verification', false)->assertDontSee('msvalidate.01', false);

        // The owner pastes the whole tag of Google and the token of Bing. Only the checked token is kept.
        $tag = '<meta name="google-site-verification" content="'.self::GOOGLE.'" />';
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/search-marks", ['google' => $tag, 'bing' => self::BING])->assertOk()
            ->assertJsonPath('search_services.marks.google', self::GOOGLE)->assertJsonPath('search_services.marks.bing', self::BING)
            ->assertJsonPath('search_services.live', [])   // not published yet
            ->assertJsonPath('changed', true);
        $this->assertSame(self::GOOGLE, DB::table('sites')->where('id', $site['id'])->value('verify_google'));
        $this->signOut();
        $this->get('/site/ann-site')->assertOk()->assertDontSee('google-site-verification', false);

        // After publish the front page carries both marks. Another page and the preview carry none.
        $this->publishMade($ann, $site);
        $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->assertJsonPath('search_services.live', ['google-site-verification', 'msvalidate.01']);
        $this->signOut();
        $this->get('/site/ann-site')->assertOk()
            ->assertSee('<meta name="google-site-verification" content="'.self::GOOGLE.'">', false)
            ->assertSee('<meta name="msvalidate.01" content="'.self::BING.'">', false);
        $this->get('/site/ann-site/about')->assertOk()->assertDontSee('google-site-verification', false)->assertDontSee('msvalidate.01', false);
        $this->actingAs($ann)->get("/settings/sites/{$site['id']}/preview")->assertOk()->assertDontSee('google-site-verification', false);

        // An empty value removes a mark, again at the next publish. A key that is not sent stays.
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/search-marks", ['google' => ''])->assertOk()
            ->assertJsonPath('search_services.marks.google', '')->assertJsonPath('search_services.marks.bing', self::BING);
        $this->publishMade($ann, $site);
        $this->signOut();
        $this->get('/site/ann-site')->assertOk()->assertDontSee('google-site-verification', false)->assertSee('msvalidate.01', false);
    }

    public function test_text_that_is_not_a_mark_is_refused_and_never_reaches_a_page(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        foreach ([
            ['google' => '"><script>alert(1)</script>'],
            ['google' => 'short'],
            ['google' => '<meta name="msvalidate.01" content="'.self::BING.'">'],                 // the tag of the other service
            ['google' => '<meta name="google-site-verification" content="a b&quot;c">'],
            ['bing' => self::GOOGLE],
            ['bing' => '<meta name="msvalidate.01" content="'.self::BING.'x">'],
        ] as $bad) {
            $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/search-marks", $bad)->assertStatus(422);
        }
        $this->assertNull(DB::table('sites')->where('id', $site['id'])->value('verify_google'));
        $this->assertNull(DB::table('sites')->where('id', $site['id'])->value('verify_bing'));

        // The tag in either order of its parts, with single quotes, is read.
        $this->assertSame(self::GOOGLE, SiteSearchServices::token('google', "<meta content='".self::GOOGLE."' name='google-site-verification'>"));
        $this->assertSame(self::BING, SiteSearchServices::token('bing', '<meta name="msvalidate.01" content="'.self::BING.'" />'));
        $this->assertNull(SiteSearchServices::token('yandex', self::GOOGLE));

        // A value that was changed in the stored copy is checked again on the way out.
        $this->assertSame([], SiteSearchServices::tags(['verify' => ['google' => '"><script>', 'bing' => 'zz']]));

        // A person who does not edit the site gets "not found".
        $this->actingAs($bo)->putJson("/settings/sites/{$site['id']}/search-marks", ['google' => self::GOOGLE])->assertStatus(404);
    }

    public function test_the_editor_shows_the_search_figures_of_the_owners_own_connection(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $mine = $this->connection($ann);
        $bos = $this->connection($bo);
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $this->publishMade($ann, $site);
        $this->service(['ok' => true, 'message' => 'read', 'property' => 'sc-domain:example.org', 'clicks' => 41, 'views' => 1200,
            'queries' => [['query' => 'garden beans', 'clicks' => 30, 'views' => 700], ['query' => 'ann garden', 'clicks' => 11, 'views' => 500]]]);

        $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->assertOk()
            ->assertJsonPath('search_services.ready', true)->assertJsonPath('search_services.figures', null)->assertJsonCount(1, 'search_services.choices');
        // Only one of the person's own connections can be picked.
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/search-connection", ['integration_id' => $bos])->assertStatus(422)
            ->assertJsonPath('message', 'Choose one of your own search data connections.');
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/search-connection", ['integration_id' => $mine])->assertOk()->assertJsonPath('search_services.current', $mine);

        // A site with no host name of its own has no figures: the service is not asked.
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/search-figures")->assertOk()->assertJsonPath('search_refresh.ok', false)
            ->assertJsonPath('search_services.figures.ok', false);
        $this->assertSame([], $this->asked);

        $this->verifiedHost($site, 'www.example.org');
        $this->travelTo('2027-03-10 12:00:00');
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/search-figures")->assertOk()->assertJsonPath('search_refresh.ok', true)
            ->assertJsonPath('search_services.figures.ok', true)->assertJsonPath('search_services.figures.clicks', 41)->assertJsonPath('search_services.figures.views', 1200)
            ->assertJsonPath('search_services.figures.queries.0.query', 'garden beans')->assertJsonPath('search_services.figures.queries.1.clicks', 11)
            ->assertJsonPath('search_services.figures.from', '2027-02-09')->assertJsonPath('search_services.figures.to', '2027-03-08')
            ->assertJsonPath('search_services.figures.property', 'sc-domain:example.org');
        // The service was asked for the 28 days, with the owner's connection and the verified host names only.
        $this->assertCount(1, $this->asked);
        $this->assertSame(['userId' => (string) $ann->id, 'provider' => 'search_console', 'hosts' => ['www.example.org'], 'fromDay' => '2027-02-09', 'toDay' => '2027-03-08'], $this->asked[0]);

        // A later answer that fails keeps the last good figures and says what the service answered.
        $this->service(['ok' => false, 'message' => 'The search service refused the figures (answer 403).']);
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/search-figures")->assertOk()->assertJsonPath('search_refresh.ok', false)
            ->assertJsonPath('search_services.figures.ok', false)->assertJsonPath('search_services.figures.message', 'The search service refused the figures (answer 403).')
            ->assertJsonPath('search_services.figures.clicks', 41);

        // Choosing none removes the copy.
        $this->actingAs($ann)->putJson("/settings/sites/{$site['id']}/search-connection", ['integration_id' => null])->assertOk()->assertJsonPath('search_services.figures', null);
        $this->assertSame(0, DB::table('site_search_figures')->count());
    }

    public function test_the_schedule_copies_the_oldest_first_in_bounded_steps_and_stops_for_a_person_who_left(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $org = $this->madeOrg($bo, 'Garden Club');
        // One site per owner: three people, each with a site and a connection of their own.
        foreach (['one', 'two', 'three'] as $name) {
            $owner = $this->person("$name@example.test");
            $site = $this->madeSite($owner, "site-$name", "Site $name");
            $this->publishMade($owner, $site);
            $this->verifiedHost($site, "$name.example.org");
            DB::table('sites')->where('id', $site['id'])->update(['search_integration_id' => $this->connectionFor($owner)]);
        }
        // A site of an organization, connected by a person who no longer acts for it.
        $orgSite = $this->madeSite($bo, 'club-site', 'Club', 'organization', $org);
        $this->publishMade($bo, $orgSite);
        $this->verifiedHost($orgSite, 'club.example.org');
        DB::table('sites')->where('id', $orgSite['id'])->update(['search_integration_id' => $this->connectionFor($bo)]);
        DB::table('organizations')->where('id', $org)->update(['agent_user_id' => $ann->id]);
        // A draft site is not copied.
        $draft = $this->madeSite($ann, 'ann-draft', 'Draft');
        DB::table('sites')->where('id', $draft['id'])->update(['search_integration_id' => $this->connectionFor($ann)]);

        $this->service(['ok' => true, 'message' => 'read', 'property' => 'sc-domain:example.org', 'clicks' => 1, 'views' => 2, 'queries' => []]);
        $this->artisan('sites:search-figures', ['--limit' => 2])->expectsOutputToContain('2/2')->assertExitCode(0);
        $this->assertSame(2, DB::table('site_search_figures')->count());
        $this->artisan('sites:search-figures', ['--limit' => 5])->assertExitCode(0);
        $this->assertSame(4, DB::table('site_search_figures')->count());
        $this->assertSame(3, DB::table('site_search_figures')->where('ok', true)->count());
        $club = DB::table('site_search_figures')->where('site_id', $orgSite['id'])->first();
        $this->assertFalse((bool) $club->ok);
        $this->assertStringContainsString('no longer edits this site', (string) $club->message);
        $this->assertSame(3, count($this->asked), 'The service is never asked for a person who left.');

        // A fresh copy is skipped: the next run asks nothing. A day later every site is copied again.
        $this->artisan('sites:search-figures')->expectsOutputToContain('0 of 0')->assertExitCode(0);
        $this->assertSame(3, count($this->asked));
        $this->travel(21)->hours();
        $this->artisan('sites:search-figures')->assertExitCode(0);
        $this->assertSame(6, count($this->asked));
    }

    public function test_the_real_reader_asks_the_two_calls_and_matches_a_verified_site_of_the_account(): void
    {
        Http::fake([
            'www.googleapis.com/webmasters/v3/sites' => Http::response(['siteEntry' => [
                ['siteUrl' => 'https://other.example.net/', 'permissionLevel' => 'siteOwner'],
                ['siteUrl' => 'https://www.example.org/', 'permissionLevel' => 'siteUnverifiedUser'],
                ['siteUrl' => 'sc-domain:example.org', 'permissionLevel' => 'siteFullUser'],
            ]]),
            'www.googleapis.com/webmasters/v3/sites/sc-domain%3Aexample.org/searchAnalytics/query' => function ($request) {
                return isset($request->data()['dimensions'])
                    ? Http::response(['rows' => [['keys' => ['garden beans'], 'clicks' => 30, 'impressions' => 700, 'ctr' => 0.04, 'position' => 3.2]]])
                    : Http::response(['rows' => [['clicks' => 41, 'impressions' => 1200, 'ctr' => 0.03, 'position' => 8.1]]]);
            },
        ]);
        $client = Http::baseUrl('https://www.googleapis.com/webmasters/v3')->acceptJson();
        $out = GoogleSearchFigures::read($client, ['www.example.org'], '2027-02-09', '2027-03-08');
        $this->assertSame(['ok' => true, 'message' => 'The figures were read.', 'property' => 'sc-domain:example.org', 'clicks' => 41, 'views' => 1200,
            'queries' => [['query' => 'garden beans', 'clicks' => 30, 'views' => 700]]], $out);
        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0]);
        $this->assertSame(['GET', 'POST', 'POST'], $sent->map->method()->all());
        $this->assertSame(['startDate' => '2027-02-09', 'endDate' => '2027-03-08'], $sent[1]->data());

        // An account without the site answers in plain words and asks for no figures.
        $this->assertNull(GoogleSearchFigures::match([['siteUrl' => 'https://www.example.org/', 'permissionLevel' => 'siteUnverifiedUser']], ['www.example.org']));
        $this->assertSame('https://www.example.org/', GoogleSearchFigures::match([['siteUrl' => 'https://www.example.org/', 'permissionLevel' => 'siteOwner']], ['www.example.org']));
        $this->assertNull(GoogleSearchFigures::match([['siteUrl' => 'sc-domain:example.org', 'permissionLevel' => 'siteOwner']], ['example.org.evil.test']));
        $none = GoogleSearchFigures::read($client, ['nothing.example.com'], '2027-02-09', '2027-03-08');
        $this->assertFalse($none['ok']);
        $this->assertStringContainsString('no verified site', $none['message']);
    }

    public function test_the_search_data_connection_asks_to_read_search_data_only_and_has_a_guided_setup(): void
    {
        $p = \App\Services\Integrations\Integrations::provider('search_console');
        $this->assertNotNull($p);
        $this->assertSame('https://www.googleapis.com/auth/webmasters.readonly', $p['oauth']['scopes']);
        $this->assertNotNull(\App\Services\Integrations\SetupRecipes::service('search_console'));
    }

    /** One connection per person, made once. */
    private function connectionFor(User $u): string
    {
        $id = DB::table('user_integrations')->where('user_id', $u->id)->where('provider', 'search_console')->value('id');

        return is_string($id) ? $id : $this->connection($u);
    }

    /** The guide site-search: from the mark to the figures. */
    public function test_the_guide_goes_from_the_mark_to_the_figures(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-site', 'Ann');
        $page = '/settings/sites/'.$site['id'];
        $run = fn ($who, string $id) => app(\App\Services\Flows\Box\KeysGuide::class)->run($id, \App\Services\Flows\FlowHolder::person($who), ['answers' => ['site' => ['id' => $site['id']]], 'site_id' => $site['id']]);
        $this->assertSame([$site['id']], array_column($run($ann, 'keys.sites')['items'], 'id'));
        $this->assertSame([false, $page], [$run($ann, 'keys.mark')['done'], $run($ann, 'keys.mark')['page']]);
        $this->actingAs($ann)->putJson("$page/search-marks", ['google' => self::GOOGLE])->assertOk();
        $this->assertSame('The mark is saved. Publish the site, so the search service can see it.', $run($ann, 'keys.mark')['words']);
        $this->publishMade($ann, $site);
        $this->assertTrue($run($ann, 'keys.mark')['done']);
        $this->assertSame([false, '/connections/services/search_console/setup'], [$run($ann, 'keys.figures')['done'], $run($ann, 'keys.figures')['page']]);
        $mine = $this->connection($ann);
        $this->assertFalse($run($ann, 'keys.pick')['done']);
        $this->actingAs($ann)->putJson("$page/search-connection", ['integration_id' => $mine])->assertOk();
        $this->assertTrue($run($ann, 'keys.pick')['done']);
        $this->assertSame('refused', $run($ann, 'keys.figuretest')['status']); // no host name of its own yet
        $this->verifiedHost($site, 'www.example.org');
        $this->service(['ok' => true, 'message' => 'read', 'property' => 'sc-domain:example.org', 'clicks' => 41, 'views' => 1200, 'queries' => []]);
        $this->assertSame(['status' => 'accepted', 'words' => '41 clicks and 1200 views in the last 28 days.'], $run($ann, 'keys.figuretest'));
        $bo = $this->person('bo@example.test');
        $this->assertSame([], $run($bo, 'keys.sites')['items']);
        $this->assertSame(['refused', null], [$run($bo, 'keys.figuretest')['status'], $run($bo, 'keys.mark')['page']]);
    }
}
