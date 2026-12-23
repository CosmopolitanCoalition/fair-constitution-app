<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Sites\SiteToolkits;
use App\Services\Sites\ToolkitFulfilment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1050: a person asks for a toolkit with a form of a node site. The officers see the state of
 * each request. The public map shows counts by place and no private detail.
 *
 * The places are made-up rows of a made-up place table: the test reads them and changes none.
 * The print service is a made-up class. Every outside call would fail the test.
 */
class SiteToolkitsTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private string $poland;

    private string $kenya;

    private string $peru;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
            $t->string('iso_code')->nullable();
            $t->smallInteger('adm_level')->default(4);
            $t->uuid('parent_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([
            '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $earth = (string) Str::uuid();
        [$this->poland, $this->kenya, $this->peru] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        DB::table('jurisdictions')->insert([
            ['id' => $earth, 'name' => 'Earth', 'iso_code' => null, 'adm_level' => 0, 'parent_id' => null],
            ['id' => $this->poland, 'name' => 'Poland', 'iso_code' => 'POL', 'adm_level' => 1, 'parent_id' => $earth],
            ['id' => $this->kenya, 'name' => 'Kenya', 'iso_code' => 'KEN', 'adm_level' => 1, 'parent_id' => $earth],
            ['id' => $this->peru, 'name' => 'Peru', 'iso_code' => 'PER', 'adm_level' => 1, 'parent_id' => $earth],
            ['id' => (string) Str::uuid(), 'name' => 'Mazowieckie', 'iso_code' => null, 'adm_level' => 2, 'parent_id' => $this->poland],
        ]);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Queue::fake();
        Http::fake();
        $this->travelTo(Carbon::parse('2027-02-01 12:00:00', 'UTC'));
    }

    private const FIELDS = [
        ['label' => 'Your name', 'type' => 'text', 'required' => true],
        ['label' => 'Postal address', 'type' => 'long', 'required' => true],
        ['label' => 'Country', 'type' => 'place', 'required' => true],
    ];

    /** A published site with the toolkit request form and the map block. Returns [site, form block id]. */
    private function toolkitSite(User $u, string $slug = 'toolkits'): array
    {
        $site = $this->madeSite($u, $slug, 'Toolkit site');
        $this->saveBlocks($u, $site, $site['front_page_id'], [
            ['kind' => 'form', 'data' => ['title' => 'Ask for a toolkit', 'toolkit' => true, 'fields' => self::FIELDS]],
            ['kind' => 'toolkitmap', 'data' => ['title' => 'Where the toolkits go']],
        ])->assertOk();
        $this->publishMade($u, $site);
        $this->signOut();

        return [$site, $this->blockId($site, $site['front_page_id'], 'form')];
    }

    /** A visitor opens the page, waits, fills the form in and sends it. */
    private function ask(string $slug, string $block, string $name, string $address, string $place)
    {
        $html = (string) $this->get("/site/$slug")->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="stamp" value="([^"]+)"/', $html, $m));
        $this->travel(5)->seconds();

        return $this->post("/site/$slug/forms/$block", ['stamp' => html_entity_decode($m[1]), 'f' => ['f1' => $name, 'f2' => $address, 'f3' => $place]]);
    }

    /** Old requests straight into the table, for counts. */
    private function oldRows(array $site, string $placeId, string $placeName, int $n, string $state = 'asked'): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('site_toolkit_requests')->insert(['id' => (string) Str::uuid(), 'site_id' => $site['id'], 'place_id' => $placeId, 'place_name' => $placeName, 'state' => $state,
                'details' => encrypt('[]', false), 'source' => 'import', 'asked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_a_request_is_made_with_the_form_and_an_officer_follows_its_state(): void
    {
        $owner = $this->person('owner@example.org');
        [$site, $block] = $this->toolkitSite($owner);

        // The form offers the places one level below the whole map, and no other row.
        $html = (string) $this->get('/site/toolkits')->assertOk()->getContent();
        foreach (['Poland', 'Kenya', 'Peru'] as $name) {
            $this->assertStringContainsString('>'.$name.'</option>', $html);
        }
        $this->assertStringNotContainsString('Mazowieckie', $html);
        $this->assertStringNotContainsString('>Earth<', $html);

        // A place that is not on the list is refused. A good request is kept.
        $this->ask('toolkits', $block, 'Vera Visitor', '1 Bean Street, Krakow', (string) Str::uuid())->assertRedirect("/site/toolkits?form=$block&problem=place");
        $this->assertSame(0, DB::table('site_toolkit_requests')->count());
        $sent = $this->ask('toolkits', $block, 'Vera Visitor', '1 Bean Street, Krakow', $this->poland);
        $row = DB::table('site_toolkit_requests')->first();
        $sent->assertRedirect("/site/toolkits?sent=$block&request={$row->id}");
        $this->assertSame([$site['id'], $this->poland, 'Poland', 'asked', 'form'], [$row->site_id, $row->place_id, $row->place_name, $row->state, $row->source]);
        // The answers are not kept in plain text.
        $this->assertStringNotContainsString('Vera', (string) $row->details);
        $this->assertStringNotContainsString('Bean Street', (string) $row->details);

        // The officer reads the request and moves it: approved, sent with a tracking code, received.
        $base = "/settings/sites/{$site['id']}/toolkit-requests";
        $list = $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('view.counts.asked', 1)->json('requests');
        $this->assertSame(['Poland', 'asked', ['approved', 'refused']], [$list[0]['place'], $list[0]['state'], $list[0]['next']]);
        $this->assertSame(['Vera Visitor', '1 Bean Street, Krakow', 'Poland'], array_column($list[0]['details'], 'value'));
        $id = $list[0]['id'];
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'sent'])->assertStatus(422); // not approved yet
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'approved', 'tracking' => 'RR123'])->assertStatus(422); // a code goes with "sent"
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'approved'])->assertOk()->assertJsonPath('view.counts.approved', 1);
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'sent', 'tracking' => 'RR123456789PL'])->assertOk();
        $this->assertStringNotContainsString('RR123456789PL', (string) DB::table('site_toolkit_requests')->value('tracking'));
        $this->actingAs($owner)->getJson("$base?state=sent")->assertOk()->assertJsonPath('requests.0.tracking', 'RR123456789PL');
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'received'])->assertOk()->assertJsonPath('view.counts.received', 1);
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'refused'])->assertStatus(422);
        $this->actingAs($owner)->getJson("$base?state=received")->assertOk()->assertJsonPath('requests.0.tracking', 'RR123456789PL');

        // The person who asked opens the private address with no sign-in: the state of now, and nothing private.
        $this->signOut();
        $page = $this->get("/site/toolkits?request=$id")->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $html = (string) $page->getContent();
        $this->assertStringContainsString('Your toolkit was received.', $html);
        $this->assertStringContainsString('Place: Poland. Asked on 2027-02-01.', $html);
        foreach (['Vera', 'Bean Street', 'RR123456789PL'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
        foreach ([(string) Str::uuid(), 'not-a-code'] as $code) {
            $this->get("/site/toolkits?request=$code")->assertOk()->assertSee('No request was found at this address.')->assertDontSee('Your toolkit was received.');
        }
        $this->get('/site/toolkits')->assertOk()->assertDontSee('No request was found at this address.');

        // Another person does not read or change the requests of this site.
        $other = $this->person('other@example.org');
        $this->actingAs($other)->getJson($base)->assertStatus(404);
        $this->actingAs($other)->putJson("$base/$id", ['state' => 'sent'])->assertStatus(404);
        $this->actingAs($other)->postJson("$base/import", ['columns' => ['place' => 'Country', 'name' => 'Name'], 'rows' => [['Country' => 'Peru', 'Name' => 'X']]])->assertStatus(404);
        $this->assertSame('received', DB::table('site_toolkit_requests')->value('state'));
        Http::assertNothingSent();
    }

    public function test_the_next_page_of_the_list_loses_no_request_of_the_same_moment(): void
    {
        $owner = $this->person('owner@example.org');
        [$site] = $this->toolkitSite($owner);
        $this->oldRows($site, $this->peru, 'Peru', SiteToolkits::PAGE + 7); // one moment for all, as in an old list with one day
        $base = "/settings/sites/{$site['id']}/toolkit-requests";
        $first = $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('more', true)->json('requests');
        $next = $this->actingAs($owner)->getJson("$base?before=".$first[SiteToolkits::PAGE - 1]['id'])->assertOk()->assertJsonPath('more', false)->json('requests');
        $this->assertCount(7, $next);
        $this->assertCount(SiteToolkits::PAGE + 7, array_unique(array_column([...$first, ...$next], 'id')));
    }

    public function test_the_public_map_shows_counts_by_place_and_no_private_detail(): void
    {
        $owner = $this->person('owner@example.org');
        [$site, $block] = $this->toolkitSite($owner);
        $this->ask('toolkits', $block, 'Vera Visitor', '1 Bean Street, Krakow', $this->poland)->assertRedirectContains("/site/toolkits?sent=$block&request=");
        $id = (string) DB::table('site_toolkit_requests')->value('id');
        $this->actingAs($owner)->putJson("/settings/sites/{$site['id']}/toolkit-requests/$id", ['state' => 'approved'])->assertOk();
        $this->actingAs($owner)->putJson("/settings/sites/{$site['id']}/toolkit-requests/$id", ['state' => 'sent', 'tracking' => 'RR123456789PL'])->assertOk();
        $this->signOut();
        $this->oldRows($site, $this->poland, 'Poland', 6);                 // Poland: 7
        $this->oldRows($site, $this->kenya, 'Kenya', SiteToolkits::MIN_SHOWN - 1); // Kenya: under the limit
        $this->oldRows($site, $this->peru, 'Peru', 5);
        $this->oldRows($site, $this->peru, 'Peru', 3, 'refused');          // refused requests are not counted

        $counts = app(SiteToolkits::class)->counts($site['id']);
        $this->assertSame([['Poland', 7], ['Peru', 5]], array_map(fn ($p) => [$p['name'], $p['count']], $counts['places']));
        $this->assertSame([16, true, 7], [$counts['total'], $counts['hidden'], $counts['max']]);

        $html = (string) $this->get('/site/toolkits')->assertOk()->getContent();
        $map = substr($html, (int) strpos($html, 'Where the toolkits go'));
        $this->assertStringContainsString('<th scope="row">Poland</th><td>7</td>', $map);
        $this->assertStringContainsString('<th scope="row">Peru</th><td>5</td>', $map);
        $this->assertStringNotContainsString('<th scope="row">Kenya</th>', $map);
        $this->assertStringContainsString('A place with fewer than 5 requests is not shown.', $map);
        // No name, no address, no tracking code, no id of a request on the public page.
        foreach (['Vera', 'Bean Street', 'Krakow', 'RR123456789PL', $id] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
        // With the middle point of each place the sheet carries one dot a place: the place, never a person.
        app()->instance('sites.toolkits.points', fn (array $ids) => [$this->poland => [19.4, 52.1], $this->peru => [-75.0, -9.2]]);
        $html = (string) $this->get('/site/toolkits')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, '<circle '));
        $this->assertStringContainsString('<circle cx="398.8" cy="75.8"', $html);
        $this->assertStringContainsString('<title>Poland: 7</title>', $html);
        app()->forgetInstance('sites.toolkits.points');
        // The place rows were read only.
        $this->assertSame(5, DB::table('jurisdictions')->count());
        $this->assertSame('Poland', DB::table('jurisdictions')->where('id', $this->poland)->value('name'));
    }

    public function test_old_requests_come_in_by_chunks_with_the_columns_the_owner_matched(): void
    {
        $owner = $this->person('owner@example.org');
        [$site] = $this->toolkitSite($owner);
        $base = "/settings/sites/{$site['id']}/toolkit-requests";
        $columns = ['name' => 'Full Name', 'address' => 'Ship To', 'place' => 'Country', 'state' => 'Status', 'asked_on' => 'Date', 'tracking' => 'Tracking #'];
        $rows = [
            ['Full Name' => 'Ada Old', 'Ship To' => '2 Old Road', 'Country' => 'poland', 'Status' => 'Shipped', 'Date' => '2024-03-05', 'Tracking #' => 'OLD-1'],
            ['Full Name' => 'Ben Old', 'Ship To' => '3 Old Road', 'Country' => 'KEN', 'Status' => 'pending', 'Date' => '2024-04-01', 'Tracking #' => ''],
            ['Full Name' => 'Cy Old', 'Ship To' => '4 Old Road', 'Country' => 'Atlantis', 'Status' => 'on hold', 'Date' => 'soon', 'Tracking #' => ''],
            ['Full Name' => '', 'Ship To' => '', 'Country' => '', 'Status' => '', 'Date' => '', 'Tracking #' => ''],
        ];
        $this->actingAs($owner)->postJson("$base/import", ['columns' => ['name' => 'Full Name'], 'rows' => $rows])->assertStatus(422); // no place column matched
        $this->actingAs($owner)->postJson("$base/import", ['columns' => $columns, 'rows' => $rows])->assertOk()
            ->assertJsonPath('result', ['added' => 3, 'same' => 0, 'empty' => 1, 'no_place' => 1, 'state_unknown' => 1])->assertJsonPath('view.total', 3);
        // The same chunk again adds nothing: a stopped file is sent again with no double row.
        $this->actingAs($owner)->postJson("$base/import", ['columns' => $columns, 'rows' => $rows])->assertOk()->assertJsonPath('result.added', 0)->assertJsonPath('result.same', 3);
        $this->assertSame(3, DB::table('site_toolkit_requests')->count());

        $byName = collect($this->actingAs($owner)->getJson($base)->assertOk()->json('requests'))->keyBy(fn ($r) => $r['details'][0]['value']);
        $this->assertSame(['Poland', true, 'sent', 'OLD-1', 'import'], [$byName['Ada Old']['place'], $byName['Ada Old']['place_known'], $byName['Ada Old']['state'], $byName['Ada Old']['tracking'], $byName['Ada Old']['source']]);
        $this->assertSame(['Full Name', 'Ship To'], array_column($byName['Ada Old']['details'], 'label'));
        $this->assertStringStartsWith('2024-03-05', $byName['Ada Old']['asked_at']);
        $this->assertSame(['Kenya', 'asked'], [$byName['Ben Old']['place'], $byName['Ben Old']['state']]);
        $this->assertSame(['Atlantis', false, 'asked'], [$byName['Cy Old']['place'], $byName['Cy Old']['place_known'], $byName['Cy Old']['state']]);
        $this->assertNull(DB::table('site_toolkit_requests')->where('place_name', 'Atlantis')->value('place_id'));

        // One call takes one chunk and no more.
        $many = array_map(fn ($i) => ['Full Name' => "Person $i", 'Ship To' => "$i Road", 'Country' => 'Peru', 'Status' => '', 'Date' => '', 'Tracking #' => ''], range(1, SiteToolkits::IMPORT_CHUNK + 1));
        $this->actingAs($owner)->postJson("$base/import", ['columns' => $columns, 'rows' => $many])->assertStatus(422);
        $this->actingAs($owner)->postJson("$base/import", ['columns' => $columns, 'rows' => array_slice($many, 0, SiteToolkits::IMPORT_CHUNK)])->assertOk()->assertJsonPath('result.added', SiteToolkits::IMPORT_CHUNK);
        $this->actingAs($owner)->postJson("$base/import", ['columns' => $columns, 'rows' => array_slice($many, SiteToolkits::IMPORT_CHUNK)])->assertOk()->assertJsonPath('result.added', 1);
        $this->assertSame(SiteToolkits::IMPORT_CHUNK + 1, app(SiteToolkits::class)->counts($site['id'])['places'][0]['count']);
        Http::assertNothingSent();
    }

    public function test_an_approved_request_goes_to_the_print_service_only_when_one_is_connected(): void
    {
        $owner = $this->person('owner@example.org');
        [$site, $block] = $this->toolkitSite($owner);
        $this->ask('toolkits', $block, 'Vera Visitor', '1 Bean Street, Krakow', $this->poland)->assertRedirectContains("/site/toolkits?sent=$block&request=");
        $id = (string) DB::table('site_toolkit_requests')->value('id');
        $base = "/settings/sites/{$site['id']}/toolkit-requests";

        // No print service on this box: the editor says so, and the order is refused.
        $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('view.service', null);
        $this->actingAs($owner)->putJson("$base/$id", ['state' => 'approved'])->assertOk();
        $this->actingAs($owner)->postJson("$base/$id/send")->assertStatus(422)
            ->assertJsonPath('message', 'No print service is connected on this box yet. Send the toolkit yourself, then mark the request as sent.');

        // A made-up print service. It refuses once, then takes the order.
        $fake = new class implements ToolkitFulfilment
        {
            public array $orders = [];

            public bool $up = false;

            public function name(): string
            {
                return 'Made-up print house';
            }

            public function send(array $request): array
            {
                $this->orders[] = $request;

                return $this->up ? ['ok' => true, 'tracking' => 'MADE-UP-42', 'message' => 'Order 42 taken.'] : ['ok' => false, 'tracking' => null, 'message' => 'The address is not complete.'];
            }
        };
        app()->instance(ToolkitFulfilment::class, $fake);
        $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('view.service', 'Made-up print house');
        $this->actingAs($owner)->postJson("$base/$id/send")->assertStatus(422)->assertJsonPath('message', 'The print service did not take the order: The address is not complete.');
        $this->assertSame('approved', DB::table('site_toolkit_requests')->value('state'));
        $fake->up = true;
        $this->actingAs($owner)->postJson("$base/$id/send")->assertOk()->assertJsonPath('said', 'Order 42 taken.')->assertJsonPath('view.counts.sent', 1);
        $this->assertSame(['Poland', ['Vera Visitor', '1 Bean Street, Krakow', 'Poland']], [$fake->orders[1]['place'], array_column($fake->orders[1]['details'], 'value')]);
        $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('requests.0.state', 'sent')->assertJsonPath('requests.0.tracking', 'MADE-UP-42');
        // A request that is sent is not ordered a second time.
        $this->actingAs($owner)->postJson("$base/$id/send")->assertStatus(422);
        $this->assertCount(2, $fake->orders);
        Http::assertNothingSent();
    }

    public function test_a_toolkit_request_form_needs_one_place_field(): void
    {
        $owner = $this->person('owner@example.org');
        $site = $this->madeSite($owner, 'toolkits', 'Toolkit site');
        $this->saveBlocks($owner, $site, $site['front_page_id'], [['kind' => 'form', 'data' => ['title' => 'Ask', 'toolkit' => true, 'fields' => [['label' => 'Name', 'type' => 'text']]]]])
            ->assertStatus(422)->assertJsonPath('message', 'Block 1: A toolkit request needs one field of the type "Place".');
        // A plain form with no place field still makes no request.
        $this->saveBlocks($owner, $site, $site['front_page_id'], [['kind' => 'form', 'data' => ['title' => 'Write', 'fields' => [['label' => 'Name', 'type' => 'text', 'required' => true]]]]])->assertOk();
        $this->publishMade($owner, $site);
        $this->signOut();
        $block = $this->blockId($site, $site['front_page_id'], 'form');
        $html = (string) $this->get('/site/toolkits')->assertOk()->getContent();
        preg_match('/name="stamp" value="([^"]+)"/', $html, $m);
        $this->travel(5)->seconds();
        $this->post("/site/toolkits/forms/$block", ['stamp' => html_entity_decode($m[1]), 'f' => ['f1' => 'Vera']])->assertRedirect("/site/toolkits?sent=$block");
        $this->assertSame([1, 0], [DB::table('site_form_entries')->count(), DB::table('site_toolkit_requests')->count()]);
        // The requests leave with the site.
        $this->oldRows($site, $this->peru, 'Peru', 2);
        $this->actingAs($owner)->deleteJson("/settings/sites/{$site['id']}")->assertOk();
        $this->assertSame(0, DB::table('site_toolkit_requests')->count());
    }
}
