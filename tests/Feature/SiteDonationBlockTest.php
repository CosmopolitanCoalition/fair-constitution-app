<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W-1046: the site of an organization has a donation block with amounts the giver chooses, a goal
 * bar and a chart of the gifts, and each gift is a record of the organization. Stripe is a test
 * double in its test mode. Runs on the sqlite fixture connection.
 */
class SiteDonationBlockTest extends TestCase
{
    use MoneyFixture, SiteBuildHelpers, SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moneyTables();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The giver gives an amount and Stripe reports it. */
    private function give(string $button, string $amount, string $event): void
    {
        $this->postJson("/pay/$button/checkout", ['amount' => $amount])->assertOk();
        $this->stripeNotice($this->payAtStripe(), $event)->assertOk();
    }

    public function test_a_gift_moves_the_goal_bar_and_the_chart_and_is_a_record_of_the_organization(): void
    {
        Carbon::setTestNow('2027-02-10 12:00:00');
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $this->connectStripe($agent, 'organization', $org);
        $plain = $this->payButton($agent, 'organization', $org, ['name' => 'Seeds', 'amount' => '4']);
        $gift = $this->payButton($agent, 'organization', $org, ['name' => 'Give to the garden', 'kind' => 'gift', 'minimum' => '2', 'suggested' => ['50', '10', '25']]);
        $site = $this->madeSite($agent, 'garden', 'Garden Club', 'organization', $org);
        $this->assertSame([['id' => $gift, 'name' => 'Give to the garden', 'currency' => 'USD']], $site['gift_buttons']);
        $block = ['kind' => 'donate', 'data' => ['title' => 'A new greenhouse', 'text' => 'Help us build it.', 'button' => $gift, 'goal' => '200', 'chart' => true]];
        // A plain pay button is no donation, and a goal is a number.
        $this->saveBlocks($agent, $site, $site['front_page_id'], [['kind' => 'donate', 'data' => ['button' => $plain]]])->assertStatus(422);
        $this->saveBlocks($agent, $site, $site['front_page_id'], [['kind' => 'donate', 'data' => ['button' => $gift, 'goal' => 'much']]])->assertStatus(422);
        $this->saveBlocks($agent, $site, $site['front_page_id'], [$block])->assertOk();
        $this->publishMade($agent, $site);
        $this->fakeStripe();
        $this->signOut();

        // No gift yet: the goal and the amounts, and no chart.
        $html = $this->get('/site/garden')->assertOk()->assertSee('A new greenhouse')->assertSee('0.00 USD of 200.00 USD (0 percent)')->assertSee('No gift yet.')->assertDontSee('Gifts by month')->getContent();
        foreach (['10.00', '25.00', '50.00'] as $amount) {
            $this->assertStringContainsString('href="/pay/'.$gift.'?amount='.$amount.'"', $html);
        }
        $this->assertStringContainsString('href="/pay/'.$gift.'"', $html);
        // The pay page takes the amount of the link. It does not take an amount below the lowest one.
        $this->assertSame('25.00', $this->get("/pay/$gift?amount=25.00")->viewData('page')['props']['amount']);
        $this->assertNull($this->get("/pay/$gift?amount=1")->viewData('page')['props']['amount']);
        $this->postJson("/pay/$gift/checkout", ['amount' => '1'])->assertStatus(422)->assertJsonPath('message', 'The lowest amount is 2.00 USD.');

        // Two gifts now, one gift two months ago, and a payment that is no gift.
        $this->give($gift, '25', 'evt_1');
        $this->give($gift, '37.50', 'evt_2');
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->give($gift, '100', 'evt_3');
        Carbon::setTestNow('2027-02-10 12:00:00');
        $this->postJson("/pay/$plain/checkout")->assertOk();
        $this->stripeNotice($this->payAtStripe(), 'evt_4')->assertOk();

        $check = function () {
            $html = $this->get('/site/garden')->assertOk()->assertSee('162.50 USD of 200.00 USD (81 percent)')->assertSee('3 gifts.')->assertSee('Gifts by month')->getContent();
            $this->assertStringContainsString('width="81%"', $html);
            // December holds the largest sum, January holds none, February holds two gifts.
            preg_match_all('/<th scope="row">([^<]+)<\/th>.*?site-bar-fill" width="(\d+)%" height="14".*?site-gift-amount">([^<]+)</s', $html, $rows, PREG_SET_ORDER);
            $this->assertSame([['December 2026', '100', '100.00 USD'], ['January 2027', '0', '0.00 USD'], ['February 2027', '62', '62.50 USD']], array_map(fn ($r) => array_slice($r, 1), $rows));
            $this->assertStringNotContainsString('Pat Payer', $html);
            // The page runs no script.
            $this->assertStringNotContainsString('<script', $html);
        };
        $check();
        // A repeated notice counts once.
        $this->stripeNotice('cs_test_000001', 'evt_1')->assertOk();
        $this->stripeNotice('cs_test_000001', 'evt_1_again')->assertOk();
        $check();

        // Each gift is a payment record of the organization. Its agent reads the list; a stranger does not.
        $owner = ['owner_type' => 'organization', 'owner_id' => $org];
        $reports = $this->actingAs($agent)->getJson('/connections/payments/data?'.http_build_query($owner))->assertOk()->json('reports');
        $this->assertCount(4, $reports);
        $gifts = array_values(array_filter($reports, fn ($r) => $r['kind'] === 'gift'));
        $this->assertEqualsCanonicalizing(['25.00 USD', '37.50 USD', '100.00 USD'], array_column($gifts, 'amount'));
        $this->assertSame(['Give to the garden'], array_values(array_unique(array_column($gifts, 'button'))));
        $this->assertSame(3, DB::table('payment_reports')->where($owner)->where('kind', 'gift')->count());
        $this->actingAs($this->person('stranger@example.org'))->getJson('/connections/payments/data?'.http_build_query($owner))->assertForbidden();
    }

    public function test_a_collection_counts_its_own_days_and_takes_no_gift_after_the_last_day(): void
    {
        Carbon::setTestNow('2027-02-10 12:00:00');
        $ann = $this->person('ann@example.org');
        $this->connectStripe($ann, 'user', $ann->id);
        // A donation has no fixed amount.
        $owner = ['owner_type' => 'user', 'owner_id' => $ann->id, 'provider' => 'stripe', 'currency' => 'USD', 'interval' => 'once', 'name' => 'X'];
        $this->actingAs($ann)->postJson('/connections/payments/buttons', $owner + ['kind' => 'gift', 'amount' => '5'])->assertStatus(422);
        $this->actingAs($ann)->postJson('/connections/payments/buttons', $owner + ['minimum' => '20', 'suggested' => ['10']])->assertStatus(422);
        $gift = $this->payButton($ann, 'user', $ann->id, ['name' => 'Gift', 'kind' => 'gift']);
        $site = $this->madeSite($ann, 'ann', 'Ann');
        $data = ['button' => $gift, 'goal' => '10', 'from' => '2027-02-01', 'until' => '2027-02-28', 'chart' => false];
        $this->saveBlocks($ann, $site, $site['front_page_id'], [['kind' => 'donate', 'data' => ['until' => '2027-01-01'] + $data]])->assertStatus(422);
        $this->saveBlocks($ann, $site, $site['front_page_id'], [['kind' => 'donate', 'data' => $data]])->assertOk();
        $this->publishMade($ann, $site);
        $this->fakeStripe();
        $this->signOut();
        Carbon::setTestNow('2027-01-15 12:00:00');
        $this->give($gift, '7', 'evt_1');
        Carbon::setTestNow('2027-02-28 20:00:00');
        $this->give($gift, '15', 'evt_2');

        // The gift of January is outside. A sum past the goal fills the bar and no more.
        $html = $this->get('/site/ann')->assertOk()->assertSee('15.00 USD of 10.00 USD (150 percent)')->assertSee('One gift.')->assertSee('The last day is 2027-02-28.')->assertSee('Choose an amount')->assertDontSee('Gifts by month')->getContent();
        $this->assertStringContainsString('width="100%" height="16"', $html);
        $this->assertStringNotContainsString('width="150%"', $html);
        Carbon::setTestNow('2027-03-01 00:00:01');
        $this->get('/site/ann')->assertOk()->assertSee('This collection ended on 2027-02-28.')->assertDontSee('Choose an amount');
    }
}
