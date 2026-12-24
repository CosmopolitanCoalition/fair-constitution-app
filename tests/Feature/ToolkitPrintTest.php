<?php

namespace Tests\Feature;

use App\Mail\ToolkitOrderList;
use App\Models\User;
use App\Services\Integrations\Integrations;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Sites\SiteToolkits;
use App\Services\Sites\Toolkit\ToolkitParcel;
use App\Services\Sites\Toolkit\ToolkitPrint;
use App\Services\Sites\Toolkit\ToolkitTools;
use App\Services\Sites\Toolkit\TrepStar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1050: the toolkits of a site are made and sent through the print service of the owner, or from a
 * list. No test calls a real service: every answer is made up from the public document of TrepStar, and
 * a call that no fake answers fails the test. The key and the people are made up.
 */
class ToolkitPrintTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private const KEY = 'TS_KEY_made_up_0000';

    private string $usa;

    private string $peru;

    private string $odd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        foreach (['jurisdictions', 'user_integrations', 'personal_events', 'personal_calendars'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
            $t->string('iso_code')->nullable();
            $t->smallInteger('adm_level')->default(4);
            $t->uuid('parent_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $earth = (string) Str::uuid();
        [$this->usa, $this->peru, $this->odd] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        DB::table('jurisdictions')->insert([
            ['id' => $earth, 'name' => 'Earth', 'iso_code' => null, 'adm_level' => 0, 'parent_id' => null],
            ['id' => $this->usa, 'name' => 'United States', 'iso_code' => 'USA', 'adm_level' => 1, 'parent_id' => $earth],
            ['id' => $this->peru, 'name' => 'Peru', 'iso_code' => 'PER', 'adm_level' => 1, 'parent_id' => $earth],
            ['id' => $this->odd, 'name' => 'Sampleland', 'iso_code' => null, 'adm_level' => 1, 'parent_id' => $earth],
        ]);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2027-02-03 12:00:00', 'UTC'));
    }

    private function site(User $u, string $slug = 'toolkits'): object
    {
        $made = $this->madeSite($u, $slug, 'Toolkit site');

        return DB::table('sites')->where('id', $made['id'])->first();
    }

    /** One request with its answers. Returns its id. */
    private function request(object $site, array $parts = [], string $state = 'approved', ?string $place = null, string $placeName = 'Peru'): string
    {
        $parts += ['name' => 'Vera Visitor', 'address' => '1 Bean Street', 'city' => 'Lima', 'postcode' => '15001', 'email' => 'vera@example.test'];
        $id = (string) Str::uuid();
        DB::table('site_toolkit_requests')->insert(['id' => $id, 'site_id' => $site->id, 'place_id' => $place ?? $this->peru, 'place_name' => $placeName, 'state' => $state, 'source' => 'form',
            'details' => encrypt(json_encode(array_map(fn ($k, $v) => ['label' => 'Field '.$k, 'value' => $v, 'part' => $k], array_keys($parts), $parts)), false),
            'asked_at' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The person saves the key on the guide page of the service. Returns the id of the connection. */
    private function connect(User $u): string
    {
        $this->actingAs($u)->putJson('/connections/services/trepstar', ['config' => [], 'secret_value' => self::KEY])->assertNoContent();

        return (string) DB::table('user_integrations')->where('user_id', $u->id)->where('provider', 'trepstar')->value('id');
    }

    private function useTrepStar(User $u, object $site, string $mode = 'test', array $more = []): string
    {
        $id = $this->connect($u);
        $this->actingAs($u)->putJson("/settings/sites/{$site->id}/toolkit-print", $more + ['way' => 'trepstar', 'integration_id' => $id, 'products' => [['id' => '66750', 'quantity' => 1], ['id' => '66760', 'quantity' => 3]],
            'mail' => 'rtrackstandard', 'mode' => $mode])->assertOk()->assertJsonPath('print.service', 'TrepStar')->assertJsonPath('print.mode', $mode);

        return $id;
    }

    private function statusXml(array $rows): string
    {
        $x = '<?xml version="1.0"?><Response>';
        foreach (array_values($rows) as $i => $r) {
            $n = $i + 1;
            $x .= "<Status$n>";
            foreach ($r + ['ErrorNum' => '0', 'ErrorDesc' => '', 'CustName' => 'Vera Visitor', 'OrderStatusErrNum' => '0', 'TrackingID' => ''] as $k => $v) {
                $x .= "<$k>$v</$k>";
            }
            $x .= "</Status$n>";
        }

        return $x.'</Response>';
    }

    public function test_a_test_order_goes_to_the_service_with_the_right_values_and_the_request_waits(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $id = $this->request($site, ['company' => 'Bean Club', 'region' => 'Lima Province']);
        $this->useTrepStar($ann, $site);
        Http::fake([TrepStar::ORDER_URL => Http::response('<html>order summary [SUCCESS] ok</html>')]);
        $base = "/settings/sites/{$site->id}/toolkit-requests";
        // The page shows a test order. A call that asks for a real one is refused, and nothing leaves the box.
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertStatus(422);
        Http::assertNothingSent();
        $said = $this->postJson("$base/$id/send", ['mode' => 'test'])->assertOk()->json('said');
        $this->assertStringContainsString('Nothing is made and nothing is billed.', $said);

        Http::assertSentCount(1);
        Http::assertSent(function ($r) {
            $d = $r->data();
            $this->assertSame('POST', $r->method());
            $this->assertSame(TrepStar::ORDER_URL, $r->url(), 'The key is never in the address.');
            $this->assertSame([self::KEY, 'cdfulfill', 'url', 'test', '66750x66760', '1x3', 'rtrackstandard'],
                [$d['API_KEY'], $d['source'], $d['ordermethod'], $d['mode'], $d['productid'], $d['quantity'], $d['typeMailMethod']]);
            $this->assertSame(['Vera Visitor', 'Bean Club', '1 Bean Street', 'Lima', 'Lima Province', '15001', 'PE'], [$d['name'], $d['co'], $d['addr'], $d['city'], $d['st'], $d['zip'], $d['country']]);
            // The service gets no email address while the owner has not switched the mail on.
            $this->assertSame(['', '0', '0'], [$d['email'], $d['bSendOrderNotificationEmail'], $d['nprice']]);
            $this->assertLessThanOrEqual(50, strlen($d['Invoice']));
            $this->assertStringStartsWith('tk-', $d['Invoice']);

            return true;
        });
        $row = $this->getJson($base)->assertOk()->json('requests.0');
        $this->assertSame(['approved', 'test', 'placed', false], [$row['state'], $row['order']['mode'], $row['order']['state'], $row['order']['open']]);
        // A second test order is allowed and has an order number of its own.
        $this->postJson("$base/$id/send", ['mode' => 'test'])->assertOk();
        $this->assertSame(2, DB::table('site_toolkit_orders')->distinct()->count('ref'));
        $this->assertStringNotContainsString(self::KEY, json_encode([$this->getJson($base)->json(), DB::table('site_toolkit_services')->get(), DB::table('site_toolkit_orders')->get()]));
    }

    public function test_a_real_order_is_made_once_and_the_parcel_moves_the_request(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $id = $this->request($site);
        $this->useTrepStar($ann, $site, 'prod', ['notify' => true]);
        $refs = [];
        $status = ['OrderStatus' => 'Processing'];
        Http::fake([
            TrepStar::ORDER_URL => function ($r) use (&$refs) {
                $refs[] = $r['Invoice'];

                return Http::response('[SUCCESS]');
            },
            TrepStar::STATUS_URL => function ($r) use (&$status) {
                return Http::response($this->statusXml([$status + ['Invoice' => $r['Invoice']]]));
            },
        ]);
        $base = "/settings/sites/{$site->id}/toolkit-requests";
        // No word "prod" in the call: a real order is not made by an old page or by a slip.
        $this->postJson("$base/$id/send")->assertStatus(422)->assertJsonPath('message', 'This site makes real orders now. A real order costs money. Confirm it.');
        $this->assertSame([], $refs);
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertOk()->assertJsonPath('print.open', 1);
        Http::assertSent(fn ($r) => $r['mode'] === 'prod' && $r['email'] === 'vera@example.test' && $r['bSendOrderNotificationEmail'] === '1');
        // The second press orders nothing.
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertStatus(422)->assertJsonPath('message', 'This toolkit is ordered already.');
        $this->assertCount(1, $refs);
        // The person who asked reads that it is being made, and nothing else.
        $this->assertTrue(app(SiteToolkits::class)->publicState($site->id, $id)['making']);
        // An ordered toolkit is not refused by mistake.
        $this->putJson("$base/$id", ['state' => 'refused'])->assertStatus(422)->assertJsonPath('message', 'This toolkit is ordered. Cancel the order first, then change the request.');

        // The schedule follows the order: being made, then on its way with the tracking code.
        $this->artisan('sites:toolkit-orders')->assertSuccessful();
        $this->assertSame('making', DB::table('site_toolkit_orders')->value('state'));
        $this->assertSame('approved', DB::table('site_toolkit_requests')->value('state'));
        $status = ['OrderStatus' => 'SHIPPED', 'TrackingID' => '9400111202530525069711'];
        $this->postJson("/settings/sites/{$site->id}/toolkit-print/check")->assertOk()->assertJsonPath('checked.changed', 1)->assertJsonPath('view.counts.sent', 1);
        $row = $this->getJson("$base?state=sent")->json('requests.0');
        $this->assertSame(['9400111202530525069711', 'done', false], [$row['tracking'], $row['order']['state'], $row['order']['open']]);
        $public = app(SiteToolkits::class)->publicState($site->id, $id);
        $this->assertSame(['sent', false], [$public['state'], $public['making']]);
        $this->assertStringNotContainsString('9400', json_encode($public));
        // Nothing is open, so the next run asks nothing.
        $this->artisan('sites:toolkit-orders')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_an_answer_that_is_not_clear_never_leads_to_a_second_order(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $id = $this->request($site);
        $this->useTrepStar($ann, $site, 'prod');
        $known = $trouble = false;
        $orders = 0;
        Http::fake([
            TrepStar::ORDER_URL => function () use (&$orders) {
                $orders++;
                throw new ConnectionException('timed out with '.self::KEY);
            },
            TrepStar::STATUS_URL => function ($r) use (&$known, &$trouble) {
                if ($trouble) {
                    return Http::response($this->statusXml([['ErrorNum' => '500', 'Invoice' => $r['Invoice']]]));
                }

                return Http::response($this->statusXml([$known ? ['OrderStatus' => 'HOLD', 'Invoice' => $r['Invoice']] : ['ErrorNum' => '300', 'Invoice' => $r['Invoice']]]));
            },
        ]);
        $base = "/settings/sites/{$site->id}/toolkit-requests";
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertOk();
        $this->assertSame('unsure', DB::table('site_toolkit_orders')->value('state'));
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertStatus(422);
        $this->assertSame(1, $orders);
        // Right after the call "not there" settles nothing.
        app(ToolkitPrint::class)->follow($site);
        $this->assertSame('unsure', DB::table('site_toolkit_orders')->value('state'));
        // The order did arrive: it waits for money, and the officer reads why.
        $known = true;
        app(ToolkitPrint::class)->follow($site);
        $this->assertSame('hold', DB::table('site_toolkit_orders')->value('state'));
        $this->assertStringContainsString('waits for money', $this->getJson($base)->json('requests.0.order.note'));

        // A trouble of the service itself says nothing about the order: it does not count as "it is there".
        DB::table('site_toolkit_orders')->update(['state' => 'unsure']);
        $trouble = true;
        app(ToolkitPrint::class)->follow($site);
        $this->assertSame('unsure', DB::table('site_toolkit_orders')->value('state'));
        $trouble = false;

        // The other way: the service does not know the order after a while. Then the request is free again.
        DB::table('site_toolkit_orders')->update(['state' => 'unsure']);
        $known = false;
        $this->travel(ToolkitPrint::SETTLE_MINUTES + 1)->minutes();
        app(ToolkitPrint::class)->follow($site);
        $this->assertSame(['failed', null], [DB::table('site_toolkit_orders')->value('state'), DB::table('site_toolkit_orders')->value('live_key')]);
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertOk();
        $this->assertSame(2, $orders);
        // An officer who cancelled the order at the service frees the request by hand.
        $this->postJson("$base/$id/release")->assertOk()->assertJsonPath('print.open', 0);
        $this->postJson("$base/$id/release")->assertStatus(422);
        $this->assertStringNotContainsString(self::KEY, json_encode(DB::table('site_toolkit_orders')->get()));
    }

    public function test_a_refusal_is_a_plain_sentence_and_never_repeats_the_key(): void
    {
        $say = function (string $body) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake([TrepStar::ORDER_URL => Http::response($body)]);

            return (new TrepStar(self::KEY, [['id' => '1', 'quantity' => 1]]))->send(['ref' => 'tk-1', 'parcel' => ['name' => 'A'], 'mode' => 'prod']);
        };
        $no = fn (string $code, string $text) => "[ERRORMSGBEGIN] ERRCODE#$code [FAILURE] $text [ERRORMSGEND]";
        $wrong = $say($no('000661', "You specified a value for the API_KEY '".self::KEY."' but it does not match."));
        $this->assertSame([false, 'failed', 'TrepStar refused the key.'], [$wrong['ok'], $wrong['state'], $wrong['message']]);
        $this->assertSame('That product number is not in the TrepStar account of this key.', $say($no('000555', 'x'))['message']);
        $this->assertSame('TrepStar refused the order (code 009999).', $say($no('009999', 'x '.self::KEY))['message']);
        // The order number is new for each order, so "duplicate" means that this order is there.
        $this->assertSame('placed', $say($no('000035', 'This is a duplicate Order.'))['state']);
        $this->assertSame('unsure', $say('<html>maintenance</html>')['state']);
        $this->assertSame('failed', (new TrepStar(self::KEY, []))->send(['ref' => 'x', 'parcel' => []])['state']);
        $this->assertNotEmpty(TrepStar::UNVERIFIED);
    }

    public function test_the_state_answer_is_read_for_many_orders_in_one_call(): void
    {
        Http::fake([TrepStar::STATUS_URL => Http::response($this->statusXml([
            ['Invoice' => 'a', 'OrderStatus' => 'ERROR', 'OrderStatusErrNum' => '20'], ['Invoice' => 'b', 'OrderStatus' => 'ERROR', 'OrderStatusErrNum' => '10'],
            ['Invoice' => '<![CDATA[c]]>', 'OrderStatus' => 'Shipped', 'TrackingID' => '94 00<b>'], ['Invoice' => 'other', 'OrderStatus' => 'HOLD'],
        ]))]);
        $r = (new TrepStar(self::KEY))->statuses(['a', 'b', 'c']);
        $this->assertSame(['a' => 'test', 'b' => 'error', 'c' => 'shipped'], array_map(fn ($o) => $o['state'], $r['orders']));
        $this->assertStringNotContainsString('<', $r['orders']['c']['tracking']);
        Http::assertSent(fn ($q) => $q['Invoice'] === 'a[*|*]b[*|*]c' && $q['function'] === 'getOrderStatusByInvoice' && $q->method() === 'POST');
        Http::assertSentCount(1);
    }

    public function test_a_section_with_no_order_number_goes_to_the_order_of_its_place(): void
    {
        // Section 2 is not in the answer. Section 3 is the third number, never the second.
        Http::fake([TrepStar::STATUS_URL => Http::response('<R><Status1><ErrorNum>0</ErrorNum><OrderStatus>HOLD</OrderStatus></Status1><Status3><ErrorNum>0</ErrorNum><OrderStatus>SHIPPED</OrderStatus></Status3></R>')]);
        $this->assertSame(['a' => 'hold', 'c' => 'shipped'], array_map(fn ($o) => $o['state'], (new TrepStar(self::KEY))->statuses(['a', 'b', 'c'])['orders']));
    }

    public function test_a_request_that_was_refused_in_the_same_moment_is_not_ordered(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $id = $this->request($site);
        $this->useTrepStar($ann, $site, 'prod');
        $read = DB::table('site_toolkit_requests')->where('id', $id)->first(); // one officer reads "approved"
        app(SiteToolkits::class)->setState($site, (string) $ann->id, $id, 'refused'); // another one refuses it
        $parcel = app(SiteToolkits::class)->parcelGuess($read);
        try {
            app(ToolkitPrint::class)->order($site, (string) $ann->id, $read, [], $parcel, 'prod');
            $this->fail('A refused request was ordered.');
        } catch (\App\Services\Sites\SiteRefused $e) {
            $this->assertSame('Approve the request first.', $e->getMessage());
        }
        $this->assertSame(0, DB::table('site_toolkit_orders')->count());
        Http::assertNothingSent();
    }

    public function test_a_part_that_is_too_long_is_never_cut_on_the_way_to_a_parcel(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $long = str_repeat('Long Street ', 10).'House 7';
        $id = $this->request($site, ['address' => $long]);
        $this->useTrepStar($ann, $site, 'prod');
        $base = "/settings/sites/{$site->id}/toolkit-requests";
        $this->assertSame(['address'], $this->getJson($base)->json('requests.0.parcel_missing'));
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertStatus(422);
        $good = ['name' => 'Vera Visitor', 'address' => $long, 'city' => 'Lima', 'country' => 'per'];
        $this->putJson("$base/$id/parcel", ['parcel' => $good])->assertStatus(422)->assertJsonPath('message', 'This part of the address is too long: street and number. It holds up to 100 letters.');
        $this->assertSame(0, DB::table('site_toolkit_parcels')->count());
        // A code of three letters becomes the two letters the service takes.
        $this->putJson("$base/$id/parcel", ['parcel' => ['address' => 'House 7'] + $good])->assertOk()->assertJsonPath('request.parcel.country', 'PE');
        $this->assertSame(['region', 'postcode'], ToolkitParcel::missing(ToolkitParcel::clean(['country' => 'USA'] + $good)));
        Http::assertNothingSent();
    }

    public function test_the_key_test_orders_nothing(): void
    {
        $ann = $this->person('ann@example.org');
        $this->connect($ann);
        $num = '300';
        Http::fake([TrepStar::STATUS_URL => function ($r) use (&$num) {
            return Http::response($this->statusXml([['ErrorNum' => $num, 'Invoice' => $r['Invoice']]]));
        }]);
        $ping = fn () => app(Integrations::class)->ping((string) $ann->id, 'trepstar');
        $this->assertTrue($ping()['ok']);
        $num = '200';
        $this->assertSame([false, 'TrepStar refused the key.'], [$ping()['ok'], $ping()['message']]);
        $num = '999';
        $this->assertFalse($ping()['ok'], 'A number the document does not name is no yes.');
        Http::assertNotSent(fn ($r) => $r->url() === TrepStar::ORDER_URL);
    }

    public function test_only_an_editor_with_their_own_connection_sets_the_print_service(): void
    {
        $ann = $this->person('ann@example.org');
        $bob = $this->person('bob@example.org');
        $org = $this->madeOrg($ann, 'Sample garden club');
        $made = $this->madeSite($ann, 'garden', 'Garden site', 'organization', $org);
        $site = DB::table('sites')->where('id', $made['id'])->first();
        $hers = $this->connect($ann);
        $his = $this->connect($bob);
        $put = "/settings/sites/{$site->id}/toolkit-print";
        $good = ['way' => 'trepstar', 'integration_id' => $hers, 'products' => [['id' => '66750', 'quantity' => 1]], 'mode' => 'prod'];
        $this->actingAs($bob)->putJson($put, $good)->assertStatus(404);
        $this->postJson("$put/list", ['by_mail' => false])->assertStatus(404);
        $this->postJson("$put/check")->assertStatus(404);
        $this->actingAs($ann)->putJson($put, ['integration_id' => $his] + $good)->assertStatus(422)->assertJsonPath('message', 'Choose one of your own print service connections.');
        $this->putJson($put, ['products' => [['id' => '66750x1', 'quantity' => 1]]] + $good)->assertStatus(422);
        $this->putJson($put, ['products' => [['id' => '1', 'quantity' => 200], ['id' => '2', 'quantity' => 100]]] + $good)->assertStatus(422);
        $this->putJson($put, ['way' => 'email', 'email' => 'not an address'])->assertStatus(422);
        $this->putJson($put, $good)->assertOk();

        // Ann no longer acts for the club. Her key orders nothing more for it.
        $id = $this->request($site);
        DB::table('organizations')->where('id', $org)->update(['agent_user_id' => $bob->id]);
        $this->actingAs($bob)->postJson("/settings/sites/{$site->id}/toolkit-requests/$id/send", ['mode' => 'prod'])->assertStatus(422)
            ->assertJsonPath('message', 'The person who connected the print service no longer edits this site. An editor chooses a connection again.');
        $this->assertSame(0, DB::table('site_toolkit_orders')->count());
        Http::assertNothingSent();
    }

    public function test_the_parcel_address_is_read_corrected_and_checked_before_an_order(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $id = $this->request($site, ['city' => '', 'postcode' => ''], 'approved', $this->usa, 'United States');
        $this->useTrepStar($ann, $site, 'prod');
        $base = "/settings/sites/{$site->id}/toolkit-requests";
        $row = $this->getJson($base)->json('requests.0');
        $this->assertSame(['US', ['city', 'region', 'postcode']], [$row['parcel']['country'], $row['parcel_missing']]);
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertStatus(422)->assertJsonPath('message', 'The parcel address is not complete. Missing: city, state or province, postcode.');
        $this->assertSame(0, DB::table('site_toolkit_orders')->count());
        $this->putJson("$base/$id/parcel", ['parcel' => ['name' => 'Vera Visitor', 'address' => "2 Oak Road\nFlat 3", 'city' => 'Springfield', 'region' => 'MN', 'postcode' => '55001', 'country' => 'us', 'email' => 'no address']])
            ->assertOk()->assertJsonPath('request.parcel.address', '2 Oak Road, Flat 3')->assertJsonPath('request.parcel.country', 'US')->assertJsonPath('request.parcel.email', '')->assertJsonPath('request.parcel_missing', []);
        $this->assertStringNotContainsString('Oak Road', (string) DB::table('site_toolkit_parcels')->value('parcel'));
        Http::fake([TrepStar::ORDER_URL => Http::response('[SUCCESS]')]);
        $this->postJson("$base/$id/send", ['mode' => 'prod'])->assertOk();
        Http::assertSent(fn ($r) => $r['addr'] === '2 Oak Road, Flat 3' && $r['st'] === 'MN');

        // A form with no marks: plain labels are read. A place with no code goes by its name.
        $guess = ToolkitParcel::guess([['label' => 'Your name', 'value' => 'Ada'], ['label' => 'Postal address', 'value' => '1 Road'], ['label' => 'City', 'value' => 'Town']], null, 'Sampleland');
        $this->assertSame(['Ada', '1 Road', 'Town', 'Sampleland', []], [$guess['name'], $guess['address'], $guess['city'], $guess['country'], ToolkitParcel::missing($guess)]);
        $this->assertSame(['PL', 'KE', null], [ToolkitParcel::twoLetters('POL'), ToolkitParcel::twoLetters('KEN'), ToolkitParcel::twoLetters('??')]);
        // The orders and the addresses leave with the site.
        $this->deleteJson("/settings/sites/{$site->id}")->assertOk();
        $this->assertSame([0, 0, 0], [DB::table('site_toolkit_orders')->count(), DB::table('site_toolkit_parcels')->count(), DB::table('site_toolkit_services')->count()]);
    }

    public function test_the_list_for_a_print_shop_holds_each_approved_request_once(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $this->request($site, ['name' => '=SUM(A1)', 'address' => '1 "Bean", Street']);
        $this->request($site, ['name' => 'Ben Whole']);
        $this->request($site, ['name' => 'Cy Half', 'city' => '']);
        $this->request($site, ['name' => 'Dee Waits'], 'asked');
        $put = "/settings/sites/{$site->id}/toolkit-print";
        // Pieces left over from the print service are not in this list: the page does not show them for this way.
        $this->actingAs($ann)->putJson($put, ['way' => 'file', 'products' => [['id' => '66750', 'quantity' => 3]]])->assertOk();
        $list = $this->postJson("$put/list", ['by_mail' => false])->assertOk()->assertJsonPath('print.open', 2)->json('list');
        $this->assertSame([2, 1], [$list['count'], $list['left']]);
        $lines = array_map('str_getcsv', array_filter(explode("\r\n", ltrim($list['csv'], "\u{FEFF}"))));
        $this->assertSame(['order', 'name', 'company', 'address', 'city', 'region', 'postcode', 'country', 'email', 'quantity'], $lines[0]);
        $names = array_column(array_slice($lines, 1), 1);
        $this->assertSame(['1', '1'], array_column(array_slice($lines, 1), 9));
        sort($names);
        $this->assertSame(["'=SUM(A1)", 'Ben Whole'], $names, 'A cell a sheet program would run is kept as text.');
        $this->postJson("$put/list", ['by_mail' => false])->assertStatus(422)->assertJsonPath('message', 'No approved request has a whole address. Correct the addresses first.');

        // By email: the same list, to the one address the owner saved.
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'box@example.test']);
        $this->request($site, ['name' => 'Eve Next']);
        $this->postJson("$put/list", ['by_mail' => true])->assertStatus(422); // no address saved
        $this->putJson($put, ['way' => 'email', 'email' => 'shop@example.test'])->assertOk();
        $this->postJson("$put/list", ['by_mail' => true])->assertOk()->assertJsonPath('list.count', 1)->assertJsonPath('list.csv', null);
        Mail::assertSent(ToolkitOrderList::class, function (ToolkitOrderList $m) {
            $body = $m->render();
            $this->assertStringNotContainsString('Eve', $body, 'The address is in the file only.');
            $this->assertCount(1, $m->attachments());

            return $m->hasTo('shop@example.test') && $m->count === 1;
        });
        // The officer marks the parcel as sent by hand: the order is done.
        $id = DB::table('site_toolkit_orders')->where('way', 'email')->value('request_id');
        $this->putJson("/settings/sites/{$site->id}/toolkit-requests/$id", ['state' => 'sent', 'tracking' => 'RR1'])->assertOk();
        $this->assertSame('done', DB::table('site_toolkit_orders')->where('request_id', $id)->value('state'));
        Http::assertNothingSent();
    }

    public function test_the_old_list_brings_the_parts_of_the_address(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->site($ann);
        $base = "/settings/sites/{$site->id}/toolkit-requests";
        $columns = ['name' => 'N', 'address' => 'Street', 'city' => 'Town', 'region' => 'St', 'postcode' => 'Zip', 'company' => 'Co', 'place' => 'Country'];
        $rows = [['N' => 'Ada Old', 'Street' => '2 Old Road', 'Town' => 'Springfield', 'St' => 'MN', 'Zip' => '55001', 'Co' => '', 'Country' => 'USA']];
        $this->actingAs($ann)->postJson("$base/import", ['columns' => $columns, 'rows' => $rows])->assertOk()->assertJsonPath('result.added', 1);
        $this->postJson("$base/import", ['columns' => $columns, 'rows' => $rows])->assertOk()->assertJsonPath('result.same', 1);
        $row = $this->getJson($base)->json('requests.0');
        $this->assertSame([[], 'US', 'Springfield', 'MN', '55001'], [$row['parcel_missing'], $row['parcel']['country'], $row['parcel']['city'], $row['parcel']['region'], $row['parcel']['postcode']]);
    }

    public function test_the_form_marks_the_parts_and_the_public_page_shows_no_mark(): void
    {
        $ann = $this->person('ann@example.org');
        $made = $this->madeSite($ann, 'toolkits', 'Toolkit site');
        $this->saveBlocks($ann, $made, $made['front_page_id'], [['kind' => 'form', 'data' => ['title' => 'Ask', 'toolkit' => true, 'fields' => [
            ['label' => 'Who', 'type' => 'text', 'required' => true, 'part' => 'name'], ['label' => 'Where to', 'type' => 'text', 'part' => 'address'],
            ['label' => 'Town', 'type' => 'text', 'part' => 'city'], ['label' => 'Odd', 'type' => 'text', 'part' => 'role'], ['label' => 'Land', 'type' => 'place', 'required' => true, 'part' => 'name'],
        ]]]])->assertOk();
        $this->publishMade($ann, $made);
        $this->signOut();
        $block = $this->blockId($made, $made['front_page_id'], 'form');
        $html = (string) $this->get('/site/toolkits')->assertOk()->getContent();
        preg_match('/name="stamp" value="([^"]+)"/', $html, $m);
        $this->travel(5)->seconds();
        $this->post("/site/toolkits/forms/$block", ['stamp' => html_entity_decode($m[1]), 'f' => ['f1' => 'Vera Visitor', 'f2' => '1 Bean Street', 'f3' => 'Lima', 'f4' => 'x', 'f5' => $this->peru]])->assertRedirect();
        $row = $this->actingAs($ann)->getJson("/settings/sites/{$made['id']}/toolkit-requests")->json('requests.0');
        $this->assertSame(['Vera Visitor', '1 Bean Street', 'Lima', 'PE', []], [$row['parcel']['name'], $row['parcel']['address'], $row['parcel']['city'], $row['parcel']['country'], $row['parcel_missing']]);

        // The person who asked: while the toolkit is ordered the page says so. No name and no order number.
        DB::table('site_toolkit_requests')->update(['state' => 'approved']);
        DB::table('site_toolkit_orders')->insert(['id' => (string) Str::uuid(), 'site_id' => $made['id'], 'request_id' => $row['id'], 'way' => 'file', 'mode' => 'prod', 'ref' => 'tk-secret-ref', 'live_key' => $row['id'],
            'state' => 'handed', 'created_at' => now(), 'updated_at' => now()]);
        $this->signOut();
        $html = (string) $this->get('/site/toolkits?request='.$row['id'])->assertOk()->getContent();
        $this->assertStringContainsString('Your toolkit is being made. It is not sent yet.', $html);
        foreach (['Vera', 'Bean Street', 'tk-secret-ref'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
    }

    public function test_the_page_shows_the_sites_of_the_person_only(): void
    {
        $ann = $this->person('ann@example.org');
        $bob = $this->person('bob@example.org');
        $site = $this->site($ann);
        $props = fn (string $q = '') => $this->withoutVite()->get('/settings/toolkits'.$q)->assertOk()->viewData('page');
        $this->actingAs($ann);
        $page = $props();
        $this->assertSame(['Personal/Toolkits', $site->id, 'test'], [$page['component'], $page['props']['site'], $page['props']['print']['mode']]);
        $this->actingAs($bob);
        $page = $props('?site='.$site->id);
        $this->assertSame([null, []], [$page['props']['site'], $page['props']['sites']]);
        $this->signOut();
        $this->get('/settings/toolkits')->assertRedirect();
    }

    public function test_the_assistant_reads_the_queue_without_a_name_and_acts_on_one_request(): void
    {
        $ann = $this->person('ann@example.org');
        $bob = $this->person('bob@example.org');
        $site = $this->site($ann);
        $first = $this->request($site, [], 'asked');
        $second = $this->request($site, ['name' => 'Ada Second'], 'asked', $this->usa, 'United States');
        DB::table('site_toolkit_requests')->where('id', $second)->update(['asked_at' => now()->subDay()]);
        $tools = app(ToolkitTools::class);
        $u = (string) $ann->id;
        $text = $tools->run($u, 'tkr_queue', [])['text'];
        $this->assertStringContainsString('Toolkit site: 2 wait for an answer', $text);
        $this->assertStringContainsString('Peru, asked on 2027-01-31', $text);
        $this->assertStringNotContainsString('Vera', $text);
        $this->assertStringNotContainsString('Bean', $text);
        $this->assertSame('You edit no site with toolkit requests.', $tools->run((string) $bob->id, 'tkr_queue', [])['text']);

        // The words of the person: the next one, one by place, one by name. A name that is not there is nobody.
        $said = $tools->prepared($u, ToolkitTools::words('Approve the next toolkit'));
        $this->assertSame(['approve', $first], [$said['action'], $said['request_id']]);
        $this->assertSame('Vera Visitor, Peru, 2027-01-31', $said['request']);
        $this->assertSame($second, $tools->prepared($u, ['action' => 'approve', 'which' => 'Ada Second'])['request_id']);
        $this->assertSame($second, $tools->prepared($u, ToolkitTools::words('refuse the toolkit for the United States'))['request_id']);
        $nobody = $tools->prepared($u, ['action' => 'approve', 'which' => 'Zed Nobody']);
        $this->assertNotNull($tools->missing($u, $nobody));
        $this->assertNotNull($tools->missing($u, $tools->prepared($u, ['action' => 'burn'])));
        $this->assertNull($tools->missing($u, $said));

        // Another person cannot use the card of Ann.
        $this->assertSame('That site was not found.', $tools->run((string) $bob->id, 'tkr_act', $said)['text']);
        $this->assertSame('The request is approved.', $tools->run($u, 'tkr_act', $said)['text']);
        $this->assertStringContainsString('changed in between', $tools->run($u, 'tkr_act', $said)['text']);

        // An order: the card says if it costs money, and a setting that changed since stops it.
        $order = ['action' => 'order', 'which' => 'Vera Visitor'];
        $this->assertStringContainsString('No print service is connected', $tools->missing($u, $tools->prepared($u, $order)));
        $this->useTrepStar($ann, $site, 'test');
        $test = $tools->prepared($u, $order);
        $this->assertSame(['test', false], [$test['mode'], ToolkitTools::costsMoney('tkr_act', $test)]);
        $this->useTrepStar($ann, $site, 'prod');
        $this->assertStringContainsString('A real order costs money. Confirm it.', $tools->run($u, 'tkr_act', $test)['text']);
        Http::assertNothingSent();
        $real = $tools->prepared($u, $order);
        $this->assertSame(['A real order. It costs money.', true], [$real['order'], ToolkitTools::costsMoney('tkr_act', $real)]);
        Http::fake([TrepStar::ORDER_URL => Http::response('[SUCCESS]')]);
        $this->assertStringContainsString('TrepStar took the order.', $tools->run($u, 'tkr_act', $real)['text']);
        $this->assertSame('This toolkit is ordered already.', $tools->missing($u, $tools->prepared($u, $order)));
        Http::assertSentCount(1);
        // The ordered toolkit stays approved until its parcel leaves. "The next one" is the next that has no order.
        $tools->run($u, 'tkr_act', ['action' => 'approve', 'request_id' => $second]);
        $this->assertSame($second, $tools->prepared($u, ToolkitTools::words('Order the next toolkit'))['request_id']);
    }
}
