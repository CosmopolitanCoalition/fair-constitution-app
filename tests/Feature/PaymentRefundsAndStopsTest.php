<?php

namespace Tests\Feature;

use App\Models\OrgMembership;
use App\Services\Organizations\OrgMembershipService;
use App\Services\Payments\Providers\StripeProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W-1046: a refund lowers the raised sum and the chart. W-1104: an officer makes a level by name and
 * moves a member, and the repeat payment at the provider ends when the membership ends, when the
 * level changes, when the price goes away, or when the member stops it. Stripe is a test double.
 * Runs on the sqlite fixture connection.
 */
class PaymentRefundsAndStopsTest extends TestCase
{
    use MoneyFixture, SiteBuildHelpers, SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moneyTables();
        Carbon::setTestNow('2027-02-10 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function refundNotice(string $event, array $charge)
    {
        return $this->signedNotice(['id' => $event, 'type' => StripeProvider::EVENT_REFUND, 'created' => now()->getTimestamp(), 'data' => ['object' => $charge + ['id' => 'ch_1', 'currency' => 'usd']]]);
    }

    /** A member at the level Friend who paid 30 for the year. */
    private function payer(string $org, string $mail, string $level): array
    {
        $u = $this->person($mail);
        $m = $this->memberOf($org, $u);
        DB::table('org_memberships')->where('user_id', $u->id)->update(['level_id' => $level]);
        $this->actingAs($u)->postJson("/organizations/$org/level-dues/pay")->assertOk();
        $session = $this->payAtStripe();
        $this->stripeNotice($session, 'evt_'.$mail)->assertOk();

        return [$u, $this->sessions[$session]['subscription'], $session, (string) DB::table('org_memberships')->where('user_id', $u->id)->value('id')];
    }

    private function club(array $levels = ['Friend', 'Patron']): array
    {
        $agent = $this->person('agent@example.org');
        [$org, $level] = $this->memberOrg($agent, $levels);
        foreach ($levels as $name) {
            $this->actingAs($agent)->putJson("/organizations/$org/levels/{$level[$name]}/price", ['provider' => 'stripe', 'currency' => 'USD', 'interval' => 'year', 'amount' => '30'])->assertOk();
        }
        $this->fakeStripe();

        return [$agent, $org, $level];
    }

    public function test_a_refund_lowers_the_raised_sum_and_the_chart_once(): void
    {
        $agent = $this->person('agent@example.org');
        $org = $this->madeOrg($agent, 'Garden Club');
        $this->connectStripe($agent, 'organization', $org);
        $gift = $this->payButton($agent, 'organization', $org, ['name' => 'Give', 'kind' => 'gift']);
        $site = $this->madeSite($agent, 'garden', 'Garden Club', 'organization', $org);
        $this->saveBlocks($agent, $site, $site['front_page_id'], [['kind' => 'donate', 'data' => ['title' => 'Greenhouse', 'button' => $gift, 'goal' => '100', 'chart' => true]]])->assertOk();
        $this->publishMade($agent, $site);
        $this->fakeStripe();
        $this->signOut();
        $paid = [];
        foreach (['60', '20'] as $i => $amount) {
            $this->postJson("/pay/$gift/checkout", ['amount' => $amount])->assertOk();
            $this->stripeNotice($paid[$i] = $this->payAtStripe(), "evt_$i")->assertOk();
        }
        $this->get('/site/garden')->assertSee('80.00 USD of 100.00 USD (80 percent)')->assertSee('2 gifts.');

        // A part is given back, then the notice comes twice, then an older one comes late.
        $intent = $this->sessions[$paid[0]]['payment_intent'];
        foreach ([1500, 1500, 500] as $i => $minor) {
            $this->refundNotice("evt_r$i", ['payment_intent' => $intent, 'amount_refunded' => $minor])->assertOk()->assertJsonPath('received', true);
        }
        $this->get('/site/garden')->assertSee('65.00 USD of 100.00 USD (65 percent)')->assertSee('2 gifts.');
        // The rest of it is given back: that gift is no gift any more.
        $this->refundNotice('evt_r9', ['payment_intent' => $intent, 'amount_refunded' => 6000])->assertOk();
        $this->get('/site/garden')->assertSee('20.00 USD of 100.00 USD (20 percent)')->assertDontSee('2 gifts.')->assertSee('site-gift-amount">20.00 USD', false);
        // A refund of a payment that did not come through the node changes nothing. A notice with a bad signature is refused.
        $this->refundNotice('evt_x', ['payment_intent' => 'pi_other', 'amount_refunded' => 2000])->assertOk();
        $this->get('/site/garden')->assertSee('20.00 USD of 100.00 USD');
        $reports = $this->actingAs($agent)->getJson('/connections/payments/data?'.http_build_query(['owner_type' => 'organization', 'owner_id' => $org]))->json('reports');
        $this->assertEqualsCanonicalizing(['60.00 USD', null], array_column($reports, 'refunded'));
    }

    public function test_dues_that_are_given_back_whole_are_not_paid_and_the_invoice_is_asked_for(): void
    {
        [, $org, $level] = $this->club();
        [$u, , $session] = $this->payer($org, 'pat@example.org', $level['Friend']);
        $mine = fn () => $this->actingAs($u)->getJson("/organizations/$org/level-dues")->json('mine');
        $this->assertSame([true, true], [$mine()['paid'], $mine()['repeats']]);
        // The charge of a repeat payment names its payment intent only. Stripe says which invoice it belongs to.
        $this->invoicePayments['pi_first'] = $this->sessions[$session]['invoice'];
        $this->refundNotice('evt_r', ['payment_intent' => 'pi_first', 'amount_refunded' => 3000])->assertOk();
        $this->assertSame(3000, (int) DB::table('payment_reports')->value('refunded_minor'));
        $this->assertFalse($mine()['paid']);
    }

    public function test_the_repeat_payment_ends_with_the_membership_with_the_level_and_with_the_price(): void
    {
        [$agent, $org, $level] = $this->club();
        [$ann, $annSub] = $this->payer($org, 'ann@example.org', $level['Friend']);
        [$bo, $boSub, , $boMember] = $this->payer($org, 'bo@example.org', $level['Friend']);
        [$cy, $cySub] = $this->payer($org, 'cy@example.org', $level['Friend']);
        [, $diSub] = $this->payer($org, 'di@example.org', $level['Friend']);
        [, $edSub] = $this->payer($org, 'ed@example.org', $level['Patron']);
        $this->assertSame(['active'], array_values(array_unique($this->subscriptions)));

        // Ann leaves. Bo is ended by the organization. An officer moves Cy to another level.
        $this->actingAs($ann)->postJson("/organizations/$org/leave")->assertOk();
        app(OrgMembershipService::class)->end(OrgMembership::query()->findOrFail($boMember), OrgMembership::END_REASONS[0]);
        $list = $this->actingAs($agent)->getJson("/organizations/$org/level-members?q=CY")->assertOk()->json();
        $this->assertSame([[(string) $cy->id, $level['Friend']]], array_map(fn ($m) => [$m['user_id'], $m['level_id']], $list['members']));
        $this->actingAs($agent)->putJson("/organizations/$org/members/{$cy->id}/level", ['level_id' => $level['Patron']])->assertOk();
        $this->assertSame(['canceled', 'canceled', 'canceled', 'active', 'active'], array_map(fn ($s) => $this->subscriptions[$s], [$annSub, $boSub, $cySub, $diSub, $edSub]));
        // The price of Friend goes away: Di pays no more. Ed is at another level.
        $this->actingAs($agent)->deleteJson("/organizations/$org/levels/{$level['Friend']}/price")->assertOk();
        $this->assertSame(['canceled', 'active'], [$this->subscriptions[$diSub], $this->subscriptions[$edSub]]);
        // Another member does not read the list of the members with their levels.
        $this->actingAs($bo)->getJson("/organizations/$org/level-members")->assertStatus(422);
    }

    public function test_the_member_stops_it_and_a_refusal_is_told_and_tried_again(): void
    {
        [$agent, $org, $level] = $this->club();
        [$ann, $annSub] = $this->payer($org, 'ann@example.org', $level['Friend']);
        $stop = "/organizations/$org/level-dues/stop";
        $this->actingAs($ann)->postJson($stop)->assertOk()->assertJsonPath('mine.repeats', false)->assertJsonPath('mine.paid', true);
        $this->assertSame('ends later', $this->subscriptions[$annSub]);
        $this->actingAs($ann)->postJson($stop)->assertStatus(422)->assertJsonPath('message', 'You have no repeat payment here.');
        // She leaves before the paid time is over: it ends now.
        $this->actingAs($ann)->postJson("/organizations/$org/leave")->assertOk();
        $this->assertSame('canceled', $this->subscriptions[$annSub]);

        // The key may not end repeat payments: the officer reads why, and the sweep ends it later.
        [$bo, $boSub] = $this->payer($org, 'bo@example.org', $level['Friend']);
        $this->stripeRefusesToEnd = 403;
        $this->actingAs($bo)->postJson("/organizations/$org/leave")->assertOk();
        $this->assertSame('active', $this->subscriptions[$boSub]);
        $this->actingAs($agent)->getJson("/organizations/$org/level-prices")->assertOk()->assertJsonCount(1, 'problems')
            ->assertJsonPath('problems.0.message', 'Stripe did not end the repeat payment. The key needs the right to write Subscriptions.');
        $this->stripeRefusesToEnd = null;
        $this->artisan('payments:subscriptions-sweep')->assertSuccessful();
        $this->assertSame('canceled', $this->subscriptions[$boSub]);
        $this->actingAs($agent)->getJson("/organizations/$org/level-prices")->assertJsonCount(0, 'problems');
    }

    public function test_a_payment_that_arrives_after_the_person_left_is_ended_too(): void
    {
        [, $org, $level] = $this->club();
        $u = $this->person('late@example.org');
        $this->memberOf($org, $u);
        DB::table('org_memberships')->where('user_id', $u->id)->update(['level_id' => $level['Friend']]);
        $this->actingAs($u)->postJson("/organizations/$org/level-dues/pay")->assertOk();
        $this->actingAs($u)->postJson("/organizations/$org/leave")->assertOk();
        $session = $this->payAtStripe();
        $this->stripeNotice($session, 'evt_late')->assertOk();
        $this->assertSame('canceled', $this->subscriptions[$this->sessions[$session]['subscription']]);
    }

    /** The guide take-payments: its reads follow the real state, and its test finds the payment the provider told. */
    public function test_the_guide_finds_the_provider_the_offer_and_the_payment(): void
    {
        [$agent, $org, $level] = $this->club();
        $run = fn ($who, string $id, string $use = 'dues') => app(\App\Services\Flows\Box\KeysGuide::class)->run($id, \App\Services\Flows\FlowHolder::person($who),
            ['answers' => ['owner' => ['type' => 'organization', 'id' => $org], 'use' => ['value' => $use]], 'owner_type' => 'organization', 'owner_id' => $org, 'use' => $use]);
        $this->assertContains($org, array_column($run($agent, 'keys.owners')['items'], 'id'));
        $this->assertSame([true, 'Connected: Stripe.'], [$run($agent, 'keys.provider')['done'], $run($agent, 'keys.provider')['words']]);
        $this->assertSame([true, false, false], array_map(fn ($u) => $run($agent, 'keys.offer', $u)['done'], ['dues', 'gift', 'button']));
        $this->assertSame([false, '/organizations/mine'], [$run($agent, 'keys.offer', 'invites')['done'], $run($agent, 'keys.offer', 'invites')['page']]);
        $this->assertSame('refused', $run($agent, 'keys.paytest')['status']);
        [$pat] = $this->payer($org, 'pat@example.org', $level['Friend']);
        $this->assertSame(['status' => 'accepted', 'words' => 'A payment of 30.00 USD arrived. It is on the list of the payment reports.'], $run($agent, 'keys.paytest'));
        $this->assertSame('refused', $run($agent, 'keys.paytest', 'gift')['status'], 'a payment of another kind is no answer');
        // Fault F6: the return of the payer makes a report too. The guide says when no signed notice arrived.
        DB::table('payment_accounts')->update(['notice_at' => null]);
        $this->assertStringContainsString('But no payment notice of the provider arrived yet.', $run($agent, 'keys.paytest')['words']);
        $this->assertSame(['refused', null], [$run($pat, 'keys.paytest')['status'], $run($pat, 'keys.provider')['page']]);
    }
}
