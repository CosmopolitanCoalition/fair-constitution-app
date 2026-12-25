<?php

namespace Tests\Feature;

use App\Services\Assistant\AssistantService;
use App\Services\Flows\Box\BooksGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Organizations\Books\CostReader;
use App\Services\Organizations\Books\OpenBooks;
use App\Services\Organizations\Books\SpokenBooks;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * W-1120: the open accounts of an organization: the payments of this box, the lines written by hand,
 * the costs read from Twilio and Azure, and the words beside a donation request. Runs on the sqlite
 * fixture connection. Stripe, Twilio and Azure are test doubles. Every key and id is made up.
 */
class OpenBooksTest extends TestCase
{
    use MoneyFixture, SiteBuildHelpers, SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_book_entries', 'org_open_books', 'org_accounts'] as $t) {
            Schema::dropIfExists($t);
        }
        $this->moneyTables();
        foreach (['2026_12_30_100000_create_org_accounts', '2027_01_24_200200_organizations_carried_by', '2027_02_03_110000_create_org_open_books'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Carbon::setTestNow('2027-02-10 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(string $org): string
    {
        return "/organizations/$org/open-accounts";
    }

    private function open(object $agent, string $org, array $more = []): void
    {
        $this->actingAs($agent)->putJson($this->url($org), ['open' => true] + $more)->assertOk()->assertJsonPath('books.open', true);
    }

    private function line(array $more = []): array
    {
        return $more + ['kind' => 'cost', 'title' => 'Google Cloud', 'amount' => '12.50', 'currency' => 'USD', 'day' => '2027-01-31'];
    }

    public function test_accounts_stay_closed_until_an_officer_opens_them_and_the_two_community_organizations_start_open(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $this->actingAs($agent)->postJson($this->url($org).'/lines', $this->line())->assertOk();
        $this->signOut();
        $closed = $this->getJson($this->url($org))->assertOk()->json();
        $this->assertSame([false, null, null, [], null], [$closed['open'], $closed['costs'], $closed['receipts'], $closed['sums'], $closed['settings']]);
        $stranger = $this->person('stranger@example.org');
        $this->actingAs($stranger)->putJson($this->url($org), ['open' => true])->assertForbidden();
        $this->actingAs($stranger)->postJson($this->url($org).'/lines', $this->line())->assertForbidden();
        $this->actingAs($stranger)->postJson($this->url($org).'/read')->assertForbidden();
        $this->open($agent, $org, ['intro' => 'Every cent, for everybody.']);
        $this->signOut();
        $this->getJson($this->url($org))->assertJsonPath('intro', 'Every cent, for everybody.')->assertJsonPath('costs.lines.0.title', 'Google Cloud')->assertJsonPath('can_manage', false)->assertJsonPath('settings', null);
        $this->get($this->url($org))->assertOk();
        $this->getJson($this->url('00000000-0000-4000-8000-000000000000'))->assertNotFound();
        $this->getJson($this->url($org))->assertJsonPath('organization.is_cgc', false);

        DB::table('organizations')->where('id', $org)->update(['carried_by' => 'template']);
        DB::table('org_open_books')->delete();
        $this->getJson($this->url($org))->assertJsonPath('open', true);
        $this->actingAs($agent)->putJson($this->url($org), ['open' => false, 'intro' => 'Not ready yet.'])->assertOk()->assertJsonPath('books.intro', 'Not ready yet.');
        $this->signOut();
        $this->getJson($this->url($org))->assertJsonPath('open', false)->assertJsonPath('intro', '');
    }

    public function test_every_payment_of_the_box_is_a_receipt_with_no_payer_and_a_donation_request_shows_the_costs(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $this->connectStripe($agent, 'organization', $org);
        DB::table('payment_accounts')->update(['mode' => 'live']); // the stand-in takes real money here
        $gift = $this->payButton($agent, 'organization', $org, ['name' => 'Give', 'kind' => 'gift', 'suggested' => ['10']]);
        $plain = $this->payButton($agent, 'organization', $org, ['name' => 'Seeds', 'amount' => '4']);
        $this->fakeStripe();
        $this->postJson("/pay/$gift/checkout", ['amount' => '25'])->assertOk();
        $this->stripeNotice($this->payAtStripe(), 'evt_1')->assertOk();
        $this->postJson("/pay/$plain/checkout")->assertOk();
        $this->stripeNotice($this->payAtStripe(), 'evt_2')->assertOk();
        DB::table('payment_reports')->where('button_id', $gift)->update(['refunded_minor' => 500, 'payer_name' => 'Pat Payer']);
        $this->actingAs($agent)->putJson($this->url($org), ['open' => true, 'button_id' => $plain])->assertStatus(422);
        $this->open($agent, $org, ['button_id' => $gift]);
        $this->postJson($this->url($org).'/lines', $this->line(['amount' => '30']))->assertOk();
        $this->postJson($this->url($org).'/lines', $this->line(['kind' => 'receipt', 'title' => 'Restream sign-up credits of 2026', 'amount' => '10', 'currency' => 'EUR', 'day' => '2027-02-01']))->assertOk();
        $this->signOut();

        $r = $this->getJson($this->url($org))->assertOk();
        $this->assertStringNotContainsString('Pat', $r->getContent());
        $view = $r->json();
        $this->assertEqualsCanonicalizing([['A donation', '20.00 USD'], ['A payment', '4.00 USD'], ['Restream sign-up credits of 2026', '10.00 EUR']],
            array_map(fn ($l) => [$l['title'], $l['amount']], $view['receipts']['lines']));
        $this->assertSame([['currency' => 'EUR', 'received' => '10.00 EUR', 'paid' => '0.00 EUR', 'left' => '10.00 EUR', 'short' => false],
            ['currency' => 'USD', 'received' => '24.00 USD', 'paid' => '30.00 USD', 'left' => '-6.00 USD', 'short' => true]], $view['sums']);
        $this->assertSame(['name' => 'Give', 'href' => "/pay/$gift"], $view['donate']);
        $this->assertSame([['title' => 'Google Cloud', 'amount' => '30.00 USD']], $view['by_service']);

        // The donation block of the site of the organization says the same.
        $site = $this->madeSite($agent, 'garden', 'Garden Club', 'organization', $org);
        $this->saveBlocks($agent, $site, $site['front_page_id'], [['kind' => 'donate', 'data' => ['button' => $gift]]])->assertOk();
        $this->publishMade($agent, $site);
        $this->signOut();
        $this->get('/site/garden')->assertOk()->assertSee('Paid out this year: 30.00 USD.')->assertSee('href="'.$this->url($org).'"', false);
        // The public page of the donation button says the same, and the page of another button does not.
        $books = fn (string $button) => $this->get("/pay/$button")->assertOk()->viewData('page')['props']['books'];
        $this->assertSame(['href' => $this->url($org), 'open' => 'See every receipt and every cost', 'says' => 'Paid out this year: 30.00 USD.'], $books($gift));
        $this->assertNull($books($plain));
        // The assistant says the same, and the spoken words reach the tool with no model.
        $said = app(SpokenBooks::class)->tool((string) $agent->id, ['text' => 'What did the Garden Club pay?']);
        $this->assertStringContainsString('Garden Club, this year: received 24.00 USD, paid 30.00 USD.', $said['text']);
        $this->assertStringContainsString($this->url($org), $said['text']);
        $route = new \ReflectionMethod(AssistantService::class, 'viaRouter');
        $this->assertSame(SpokenBooks::TOOL, $route->invoke(app(AssistantService::class), (string) $agent->id, 'What did our organization pay?')['tool'] ?? null);

        $this->actingAs($agent)->putJson($this->url($org), ['open' => false])->assertOk();
        $this->signOut();
        $this->get('/site/garden')->assertOk()->assertDontSee('Paid out this year')->assertDontSee('open-accounts');
        $this->assertNull($books($gift));
    }

    /** A test key moves no money, so its payments are no receipts, also after the organization takes the live key. */
    public function test_a_payment_with_a_test_key_is_no_receipt(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $this->connectStripe($agent, 'organization', $org);
        $gift = $this->payButton($agent, 'organization', $org, ['name' => 'Give', 'kind' => 'gift', 'suggested' => ['10']]);
        $this->fakeStripe();
        $this->postJson("/pay/$gift/checkout", ['amount' => '25'])->assertOk();
        $this->stripeNotice($this->payAtStripe(), 'evt_1')->assertOk();
        $this->assertSame(1, DB::table('payment_reports')->count());
        $this->open($agent, $org);
        $amounts = fn () => array_column($this->getJson($this->url($org))->json('receipts.lines'), 'amount');
        $this->assertSame([], $amounts());
        DB::table('payment_accounts')->update(['mode' => 'live']);
        $this->assertSame([], $amounts());
        $this->postJson("/pay/$gift/checkout", ['amount' => '7'])->assertOk();
        $this->stripeNotice($this->payAtStripe(), 'evt_2')->assertOk();
        $this->assertSame(['7.00 USD'], $amounts());
        // A row from before the column has the mode of its account.
        DB::table('payment_reports')->update(['is_test' => null]);
        $this->assertCount(2, $amounts());
        DB::table('payment_accounts')->update(['mode' => 'test']);
        $this->assertSame([], $amounts());
    }

    public function test_a_connection_that_is_added_again_reads_the_same_lines(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $asked = [];
        Http::fake(function (OutRequest $r) use (&$asked) {
            $asked[] = $r->url();

            return Http::response(['usage_records' => [['start_date' => '2027-01-01', 'price' => str_contains($r->url(), 'AC2') ? '5' : '3', 'price_unit' => 'usd']]]);
        });
        $read = fn () => array_column($this->postJson($this->url($org).'/read')->assertOk()->json('books.sums'), 'paid');
        $first = $this->account($agent, $org, 'twilio_costs', ['account_sid' => 'AC1', 'key_sid' => 'SK1']);
        $this->assertSame(['3.00 USD'], $read());
        $this->deleteJson("/organizations/$org/accounts/$first")->assertOk();
        $this->account($agent, $org, 'twilio_costs', ['account_sid' => 'AC1', 'key_sid' => 'SK2']);
        $this->assertSame(['3.00 USD'], $read(), 'The same account at Twilio is not counted twice.');
        // Another account at Twilio is another cost, and its first reading goes back one year.
        $asked = [];
        $this->postJson("/organizations/$org/accounts", ['service' => 'twilio_costs', 'name' => 'Second', 'config' => ['account_sid' => 'AC2', 'key_sid' => 'SK3'], 'client_secret' => 'made-up-secret'])->assertCreated();
        $this->assertSame(['8.00 USD'], $read());
        $this->assertStringContainsString('AC2/Usage/Records/Monthly.json?Category=totalprice&StartDate=2026-03-01', implode(' ', $asked));
    }

    public function test_a_line_needs_an_amount_and_a_day_and_a_line_taken_back_stays_with_its_mark(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $this->open($agent, $org);
        foreach ([['amount' => '0'], ['amount' => 'much'], ['amount' => '-5'], ['day' => '2027-02-30'], ['day' => '2028-01-01'], ['currency' => 'XXX'], ['kind' => 'gift'], ['title' => ' ']] as $bad) {
            $this->postJson($this->url($org).'/lines', $this->line($bad))->assertStatus(422);
        }
        $this->postJson($this->url($org).'/lines', $this->line())->assertOk();
        $id = $this->postJson($this->url($org).'/lines', $this->line(['title' => 'Wrong', 'amount' => '99', 'day' => '2027-02-02']))->json('books.costs.lines.0.id');
        $other = $this->madeOrg($agent, 'Other');
        $this->deleteJson($this->url($other)."/lines/$id")->assertStatus(422);
        $v = $this->deleteJson($this->url($org)."/lines/$id")->assertOk()->json('books');
        $this->assertSame([true, 'Wrong'], [$v['costs']['lines'][0]['taken_back'], $v['costs']['lines'][0]['title']]);
        $this->assertSame('12.50 USD', $v['sums'][0]['paid']);
        $this->deleteJson($this->url($org)."/lines/$id")->assertStatus(422);
        // The years and the pages.
        for ($i = 0; $i < OpenBooks::PER_PAGE; $i++) {
            app(OpenBooks::class)->add($agent, $org, 'cost', "Line $i", '1', 'USD', '2025-06-01');
        }
        app(OpenBooks::class)->add($agent, $org, 'cost', 'First', '1', 'USD', '2025-05-01');
        $v = $this->getJson($this->url($org).'?year=2025')->json();
        $this->assertSame([[2027, 2026, 2025], true, OpenBooks::PER_PAGE], [$v['years'], $v['costs']['more'], count($v['costs']['lines'])]);
        $v = $this->getJson($this->url($org).'?year=2025&costs=2')->json();
        $this->assertSame([false, 'First'], [$v['costs']['more'], $v['costs']['lines'][0]['title']]);
    }

    private function account(object $agent, string $org, string $service, array $config): string
    {
        return (string) $this->actingAs($agent)->postJson("/organizations/$org/accounts", ['service' => $service, 'name' => $service, 'config' => $config, 'client_secret' => 'made-up-secret'])->assertCreated()->json('id');
    }

    public function test_the_costs_are_read_from_twilio_and_azure_and_a_month_is_never_counted_twice(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $price = '7.105';
        $azure = 200;
        $asked = [];
        Http::fake(function (OutRequest $r) use (&$price, &$azure, &$asked) {
            $asked[] = $r->url();
            if (str_starts_with($r->url(), 'https://api.twilio.com/2010-04-01/Accounts/AC0made0up/Usage/Records/Monthly.json')) {
                $this->assertSame('Basic '.base64_encode('SK0made0up:made-up-secret'), $r->header('Authorization')[0]);

                return Http::response(['usage_records' => [['start_date' => '2027-02-01', 'price' => $price, 'price_unit' => 'usd'], ['start_date' => '2027-01-01', 'price' => '3', 'price_unit' => 'usd'], ['start_date' => '2026-12-01', 'price' => '0', 'price_unit' => 'usd']]]);
            }
            if ($r->url() === 'https://login.microsoftonline.com/made-up-tenant/oauth2/v2.0/token') {
                return Http::response(['access_token' => 'made-up-token', 'expires_in' => 3600]);
            }
            if (str_starts_with($r->url(), 'https://management.azure.com/subscriptions/made-up-sub/providers/Microsoft.CostManagement/query')) {
                $this->assertSame('Bearer made-up-token', $r->header('Authorization')[0]);

                return Http::response(['properties' => ['columns' => [['name' => 'Cost'], ['name' => 'BillingMonth'], ['name' => 'Currency']], 'rows' => [[41.239, '2027-02-01T00:00:00', 'EUR'], [40, '2027-01-01T00:00:00', 'EUR']]]], $azure);
            }

            return Http::response([], 404);
        });
        $twilio = $this->account($agent, $org, 'twilio_costs', ['account_sid' => 'AC0made0up', 'key_sid' => 'SK0made0up']);
        $this->account($agent, $org, 'azure_costs', ['tenant' => 'made-up-tenant', 'client_id' => 'made-up-client', 'subscription_id' => 'made-up-sub']);
        $this->postJson("/organizations/$org/accounts", ['service' => 'twilio_costs', 'name' => 'x', 'config' => ['account_sid' => '../x', 'key_sid' => 'SK1'], 'client_secret' => 'y'])->assertStatus(422);

        $j = $this->postJson($this->url($org).'/read')->assertOk()->json();
        $this->assertSame([true, true], array_column($j['said'], 'ok'));
        $this->assertFalse($j['books']['open'], 'A reading opens nothing.');
        $lines = fn ($b) => array_map(fn ($l) => [$l['day'], $l['title'], $l['amount'], $l['source']], $b['costs']['lines']);
        $this->assertEqualsCanonicalizing([['2027-02-10', 'Twilio costs', '7.11 USD', 'read'], ['2027-01-31', 'Twilio costs', '3.00 USD', 'read'], ['2027-02-10', 'Microsoft Azure costs', '41.24 EUR', 'read'], ['2027-01-31', 'Microsoft Azure costs', '40.00 EUR', 'read']], $lines($j['books']));
        $this->assertStringContainsString('StartDate=2026-03-01', implode(' ', $asked));
        $this->assertStringNotContainsString('made-up-secret', json_encode($j));
        $this->deleteJson($this->url($org).'/lines/'.$j['books']['costs']['lines'][0]['id'])->assertStatus(422);

        // The daily step reads the month that still runs again, only while the accounts are open. One service that fails stops nothing.
        $price = '9';
        $azure = 500;
        $daily = fn () => app(CostReader::class)->daily(app(OpenBooks::class));
        $this->assertSame(0, $daily());
        $this->open($agent, $org);
        Carbon::setTestNow('2027-02-12 05:10:00');
        $this->assertSame(1, $daily());
        $v = $this->getJson($this->url($org))->json();
        $this->assertCount(4, $v['costs']['lines']);
        $this->assertContains(['2027-02-12', 'Twilio costs', '9.00 USD', 'read'], $lines($v));
        $this->assertContains(['2027-02-10', 'Microsoft Azure costs', '41.24 EUR', 'read'], $lines($v));
        $this->assertSame([true, false], array_column($v['settings']['accounts'], 'ok'));
        $this->assertNotNull($v['settings']['accounts'][1]['read_at'], 'the day of the last good reading stays');

        // The officer switches the use off: nothing is read any more.
        $this->patchJson("/organizations/$org/accounts/$twilio", ['uses' => []])->assertOk();
        $this->assertSame([false, false], array_column($this->postJson($this->url($org).'/read')->json('said'), 'ok'));
    }

    public function test_the_test_of_a_cost_account_calls_the_service(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        Http::fake(['https://api.twilio.com/2010-04-01/Accounts/AC1/Usage/Records/ThisMonth.json*' => Http::response(['usage_records' => []]), '*' => Http::response([], 404)]);
        $id = $this->account($agent, $org, 'twilio_costs', ['account_sid' => 'AC1', 'key_sid' => 'SK1']);
        $this->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', true);
        $offer = collect(OrgAccounts::services())->keyBy('id');
        $this->assertSame([['read'], 'accounts'], [$offer['azure_costs']['uses'], $offer['azure_costs']['group']]);
        $this->assertNotNull($offer['twilio_costs']['note']);
    }

    public function test_the_assistant_writes_a_line_after_its_card_and_only_for_a_person_who_manages_the_money(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $u = (string) $agent->id;
        $tool = app(SpokenBooks::class);
        $said = $tool->prepared($u, ['text' => 'Write down a cost of 12.50 dollars for Google Cloud.']);
        $this->assertSame(['action' => 'cost', 'organization' => 'Garden Club', 'title' => 'Google Cloud', 'amount' => '12.50', 'currency' => 'USD', 'day' => '2027-02-10', 'organization_id' => $org], $said);
        $this->assertNull($tool->missing($u, $said));
        $this->assertSame(0, DB::table('org_book_entries')->count(), 'the words alone write nothing');
        $this->assertStringContainsString('The line is written in the accounts of Garden Club.', $tool->write($u, $said)['text']);
        $this->assertSame(['cost', 'Google Cloud', 1250, 'USD'], array_values((array) DB::table('org_book_entries')->first(['kind', 'title', 'amount_minor', 'currency'])));

        // Two organizations: the name decides, and with no name the assistant asks.
        $this->madeOrg($agent, 'River Choir');
        $this->assertNotNull($tool->missing($u, ['text' => 'Add a receipt of 5 euros from the book sale']));
        $two = $tool->prepared($u, ['text' => 'Add a receipt of 5 euros from the book sale to the accounts of the Garden Club']);
        $this->assertSame(['receipt', 'the book sale', '5', 'EUR', $org], [$two['action'], $two['title'], $two['amount'], $two['currency'], $two['organization_id']]);
        $this->assertSame(['read', $org], array_values(array_intersect_key($tool->prepared($u, ['text' => 'Read our running costs of the Garden Club']), ['action' => 1, 'organization_id' => 1])));
        $this->assertNotNull($tool->missing($u, ['text' => 'Write down a cost']));
        $this->assertNotNull($tool->missing($u, ['action' => 'cost', 'title' => 'Paper', 'amount' => 'much', 'currency' => 'USD', 'organization' => 'Garden Club']));

        // The name on the card is the name of the organization the line goes to, whatever the call said.
        $mixed = $tool->prepared($u, ['organization_id' => $org, 'organization' => 'River Choir', 'action' => 'cost']);
        $this->assertSame(['Garden Club', $org], [$mixed['organization'], $mixed['organization_id']]);
        $this->assertNotNull($tool->missing($u, ['organization_id' => $org]), 'an id alone is no act');

        // A stranger with the card of the agent writes nothing.
        $stranger = $this->person('stranger@example.org');
        $this->assertNotNull($tool->missing((string) $stranger->id, ['text' => 'Write down a cost of 12.50 dollars for Google Cloud in the accounts of the Garden Club']));
        $this->assertSame('Only a person who manages the organization does this.', $tool->write((string) $stranger->id, $said)['text']);
        $this->assertSame(1, DB::table('org_book_entries')->count());
    }

    public function test_the_guide_reads_each_step_and_looks_at_the_page_as_a_visitor(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $guide = app(BooksGuide::class);
        $as = fn ($who, string $id) => $guide->run($id, FlowHolder::person($who), ['answers' => ['org' => ['id' => $org]], 'organization_id' => $org]);
        $this->assertSame([$org], array_column($as($agent, 'books.orgs')['items'], 'id'));
        $this->assertSame([false, false, false], array_map(fn ($s) => $as($agent, $s)['done'], ['books.costs', 'books.button', 'books.open']));
        $this->assertSame('refused', $as($agent, 'books.test')['status']);
        $this->open($agent, $org);
        $this->postJson($this->url($org).'/lines', $this->line())->assertOk();
        $this->assertSame([true, false, true], array_map(fn ($s) => $as($agent, $s)['done'], ['books.costs', 'books.button', 'books.open']));
        $this->assertStringContainsString('paid 12.50 USD', $as($agent, 'books.test')['words']);
        $stranger = $this->person('stranger@example.org');
        $this->assertSame([[], false, 'refused'], [$as($stranger, 'books.orgs')['items'], $as($stranger, 'books.costs')['done'], $as($stranger, 'books.test')['status']]);
    }
}
