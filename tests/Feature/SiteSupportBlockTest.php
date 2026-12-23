<?php

namespace Tests\Feature;

use App\Services\Payments\Providers\StripeProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * W-0750: a pay button on a person's site opens the provider's payment page, and a test payment
 * shows as received, also on a box the provider cannot reach. Stripe is a test double. Runs on the
 * sqlite fixture connection.
 */
class SiteSupportBlockTest extends TestCase
{
    use MoneyFixture, SiteBuildHelpers, SitesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moneyTables();
    }

    public function test_the_site_shows_the_listed_pay_buttons_and_the_public_handles_only(): void
    {
        $ann = $this->person('ann@example.org');
        $site = $this->madeSite($ann, 'ann', 'Ann');
        $this->saveBlocks($ann, $site, $site['front_page_id'], [['kind' => 'support', 'data' => ['title' => 'Support my work', 'text' => 'Thank you.']]])->assertOk();
        $this->publishMade($ann, $site);
        // Nothing to show yet: the block is left out.
        $this->signOut();
        $this->get('/site/ann')->assertOk()->assertDontSee('Support my work');

        $this->connectStripe($ann, 'user', $ann->id);
        $coffee = $this->payButton($ann, 'user', $ann->id, ['name' => 'Coffee', 'amount' => '5']);
        $hidden = $this->payButton($ann, 'user', $ann->id, ['name' => 'Invoice 7', 'amount' => '90', 'listed' => false]);
        foreach ([['Tips', '$annpays', 'public'], ['Private tag', '$annhome', 'private']] as [$label, $value, $audience]) {
            $this->actingAs($ann)->postJson('/connections/payments/handles', ['owner_type' => 'user', 'owner_id' => $ann->id, 'kind' => 'cash_app', 'label' => $label, 'value' => $value, 'audience' => $audience])->assertOk();
        }

        // The page holds what everyone may see, also when the owner reads it.
        foreach ([$ann, null] as $viewer) {
            $viewer === null ? $this->signOut() : $this->actingAs($viewer);
            $html = $this->get('/site/ann')->assertOk()->assertSee('Support my work')->assertSee('$annpays')->assertSee('5.00 USD')->getContent();
            $this->assertStringContainsString('href="/pay/'.$coffee.'"', $html);
            $this->assertStringNotContainsString($hidden, $html);
            $this->assertStringNotContainsString('annhome', $html);
        }
        $this->get('/pay/'.$coffee)->assertOk();
        // On the owner's own host name the button names the address of the node.
        $context = new \App\Services\Sites\SiteContext($site['id'], 'user', $ann->id);
        $this->assertSame('https://node.example.net/pay/'.$coffee, app(\App\Services\Sites\Blocks\SupportBlock::class)->present(['title' => '', 'text' => ''], $context)['buttons'][0]['url']);
    }

    public function test_a_test_payment_shows_as_received_when_the_payer_comes_back_and_the_notice_counts_it_no_second_time(): void
    {
        $ann = $this->person('ann@example.org');
        $this->connectStripe($ann, 'user', $ann->id);
        $coffee = $this->payButton($ann, 'user', $ann->id, ['name' => 'Coffee', 'amount' => '5']);
        $other = $this->payButton($ann, 'user', $ann->id, ['name' => 'Tea', 'amount' => '3']);
        $this->fakeStripe();
        $this->signOut();

        $this->assertStringStartsWith('https://checkout.stripe.com/', $this->postJson("/pay/$coffee/checkout")->assertOk()->json('url'));
        // Stripe is asked to send the payer back with the id of the session.
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r['success_url'], "/pay/$coffee/back?result=paid&session_id={CHECKOUT_SESSION_ID}"));
        $session = (string) array_key_last($this->sessions);
        $result = fn (string $query, ?string $button = null) => $this->get('/pay/'.($button ?? $coffee)."/back?result=paid$query")->assertOk()->viewData('page')['props']['result'];

        // Coming back is no proof of a payment: Stripe says the session is not paid, or no session is named.
        $this->assertSame('waiting', $result("&session_id=$session"));
        $this->assertSame('waiting', $result(''));
        $this->assertSame('failed', $result('&session_id=../account'));
        $this->assertSame(0, DB::table('payment_reports')->count());

        $this->payAtStripe();
        // A paid session of another button is not this payment.
        $this->assertSame('failed', $result("&session_id=$session", $other));
        $this->assertSame(0, DB::table('payment_reports')->count());
        // Stripe confirms the payment. No notice has reached the box.
        $this->assertSame('paid', $result("&session_id=$session"));
        $reports = $this->actingAs($ann)->getJson('/connections/payments/data?'.http_build_query(['owner_type' => 'user', 'owner_id' => $ann->id]))->assertOk()->json('reports');
        $this->assertSame([['5.00 USD', 'Coffee']], array_map(fn ($r) => [$r['amount'], $r['button']], $reports));

        // The same payment again, by the payer and by the notice: still one record.
        $this->assertSame('paid', $result("&session_id=$session"));
        $this->stripeNotice($session, 'evt_1')->assertOk();
        $this->assertSame(1, DB::table('payment_reports')->count());

        // The other order: the notice first, then the payer.
        $this->postJson("/pay/$coffee/checkout")->assertOk();
        $second = $this->payAtStripe();
        $this->stripeNotice($second, 'evt_2')->assertOk();
        $this->assertSame('paid', $result("&session_id=$second"));
        $this->assertSame(2, DB::table('payment_reports')->count());

        // A payment that arrives some days later (a bank debit) is reported by its own event.
        $this->postJson("/pay/$coffee/checkout")->assertOk();
        $third = $this->payAtStripe();
        $this->signedNotice(['id' => 'evt_3', 'type' => StripeProvider::EVENT_LATER, 'created' => time(), 'data' => ['object' => $this->sessions[$third]]])->assertOk();
        $this->assertSame(3, DB::table('payment_reports')->count());
    }
}
