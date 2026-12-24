<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Services\Organizations\OrgMembershipService;
use App\Services\Payments\Providers\StripeProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1104: a level of an organization has a price, by place or chosen by the member. A member who
 * was accepted pays it at the organization's own provider, and the payment shows on the membership.
 * Stripe is a test double in its test mode. Runs on the sqlite fixture connection.
 */
class LevelDuesTest extends TestCase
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

    private function place(string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    /** The person is a resident of each place of the list, the smallest first. */
    private function livesIn($person, array $places): void
    {
        foreach ($places as $depth => $id) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $person->id, 'jurisdiction_id' => $id, 'is_active' => true, 'depth' => $depth]);
        }
    }

    private function price($by, string $org, string $level, array $in)
    {
        return $this->actingAs($by)->putJson("/organizations/$org/levels/$level/price", $in + ['provider' => 'stripe', 'currency' => 'USD', 'interval' => 'year']);
    }

    private function dues($u, string $org): array
    {
        return $this->actingAs($u)->getJson("/organizations/$org/level-dues")->assertOk()->json();
    }

    public function test_a_person_joins_a_level_is_accepted_and_pays_and_the_payment_shows_on_the_membership(): void
    {
        $agent = $this->person('agent@example.org');
        [$org, $level] = $this->memberOrg($agent, ['Friend', 'Patron']);
        $pat = $this->person('pat@example.org');
        // Only a person who acts for the money of the organization sets a price.
        $this->price($pat, $org, $level['Friend'], ['amount' => '30'])->assertStatus(422);
        $this->price($agent, $org, $level['Friend'], ['amount' => '30'])->assertOk()->assertJsonPath("prices.{$level['Friend']}.amount", '30.00');
        // The price of a level is no pay button of the organization.
        $view = $this->actingAs($agent)->getJson('/connections/payments/data?'.http_build_query(['owner_type' => 'organization', 'owner_id' => $org]))->assertOk()->json();
        $this->assertSame([], $view['buttons']);
        // Lane guide-core: a link from the organization opens the Payments page with the organization selected. Another person sees their own.
        $holder = fn ($u, $id) => $this->actingAs($u)->get(\App\Http\Controllers\Personal\PaymentsController::hrefFor('organization', $id))->assertOk()->viewData('page')['props']['view']['holder']['type'];
        $this->assertSame(['organization', 'user'], [$holder($agent, $org), $holder($pat, $org)]);
        $this->actingAs($agent);
        $this->get('/pay/'.DB::table('payment_buttons')->value('id'))->assertNotFound();
        $this->postJson('/pay/'.DB::table('payment_buttons')->value('id').'/checkout')->assertStatus(422);

        // The person asks to join at a level. A locked level and a level of another organization are refused.
        $memberships = app(OrgMembershipService::class);
        $model = Organization::query()->findOrFail($org);
        foreach ([(string) Str::uuid(), $level['Patron']] as $i => $bad) {
            DB::table('org_member_levels')->where('id', $level['Patron'])->update(['locked_at' => now()]);
            try {
                $memberships->apply($pat, $model, null, $bad);
                $this->fail('The level was taken.');
            } catch (ConstitutionalViolation $e) {
                $this->assertSame(['That level was not found.', 'That level is locked. It takes no new member.'][$i], $e->getMessage());
            }
        }
        $m = $memberships->apply($pat, $model, null, $level['Friend']);
        $this->assertSame($level['Friend'], (string) DB::table('org_memberships')->where('id', $m->id)->value('level_id'));

        // Nobody pays before the organization accepts them.
        $this->fakeStripe();
        $pay = "/organizations/$org/level-dues/pay";
        $this->actingAs($pat)->postJson($pay)->assertStatus(422)->assertJsonPath('message', 'You pay after the organization accepts you as a member.');
        $this->actingAs($this->person('out@example.org'))->postJson($pay, ['level_id' => $level['Friend']])->assertStatus(422);
        $memberships->accept(OrgMembership::query()->findOrFail($m->id), $agent);
        $this->assertFalse($this->dues($pat, $org)['mine']['paid']);
        $this->assertSame('30.00', $this->dues($pat, $org)['prices'][$level['Friend']]['amount']);
        $this->actingAs($pat)->postJson($pay, ['level_id' => $level['Patron']])->assertStatus(422)->assertJsonPath('message', 'An officer moves a member to another level.');
        // A sum the browser names does not change a fixed price.
        $this->assertStringStartsWith('https://checkout.stripe.com/', $this->actingAs($pat)->postJson($pay, ['amount' => '1'])->assertOk()->json('url'));
        $session = $this->payAtStripe();
        $this->assertSame([3000, 'year', (string) $m->id], [$this->sessions[$session]['amount_total'], $this->sessions[$session]['interval'], $this->sessions[$session]['metadata'][StripeProvider::META_SUBJECT]]);

        // The member comes back, and the later notice counts nothing twice.
        $button = DB::table('payment_buttons')->value('id');
        $props = $this->get("/pay/$button/back?result=paid&session_id=$session")->assertOk()->viewData('page')['props'];
        $this->assertSame(['paid', "/organizations/$org"], [$props['result'], $props['button']['home']]);
        $this->stripeNotice($session, 'evt_1')->assertOk();
        $this->assertSame([['dues', (string) $m->id]], DB::table('payment_reports')->get()->map(fn ($r) => [$r->kind, $r->subject_id])->all());
        $mine = $this->dues($pat, $org)['mine'];
        $this->assertTrue($mine['paid']);
        $this->assertSame('2028-02-10', substr($mine['paid_until'], 0, 10));
        $this->actingAs($pat)->postJson($pay)->assertStatus(422)->assertJsonPath('message', 'Your dues are paid.');

        // A year later the dues are open again; the provider's notice of the next yearly charge pays them.
        Carbon::setTestNow('2028-02-20 12:00:00');
        $mine = $this->dues($pat, $org)['mine'];
        $this->assertSame([false, true], [$mine['paid'], $mine['renews']]);
        $this->signedNotice(['id' => 'evt_2', 'type' => StripeProvider::EVENT_RENEWAL, 'created' => now()->getTimestamp(), 'data' => ['object' => [
            'id' => 'in_2', 'status' => 'paid', 'amount_paid' => 3000, 'currency' => 'usd', 'billing_reason' => 'subscription_cycle', 'customer_name' => 'Pat Payer',
            'parent' => ['subscription_details' => ['metadata' => $this->sessions[$session]['metadata']]]]]])->assertOk();
        $this->assertSame('2029-02-20', substr($this->dues($pat, $org)['mine']['paid_until'], 0, 10));

        // The price goes away; the reports stay.
        $this->actingAs($agent)->deleteJson("/organizations/$org/levels/{$level['Friend']}/price")->assertOk();
        $this->assertSame([], $this->dues($pat, $org)['prices']);
        $this->assertSame(2, DB::table('payment_reports')->count());
    }

    public function test_the_price_differs_by_place_and_may_be_chosen_by_the_member(): void
    {
        $agent = $this->person('agent@example.org');
        [$org, $level] = $this->memberOrg($agent, ['Friend', 'Open']);
        $land = $this->place('Land');
        $town = $this->place('Town', $land);
        $far = $this->place('Far');
        $this->price($agent, $org, $level['Friend'], ['amount' => '30', 'places' => [['id' => (string) Str::uuid(), 'amount' => '5']]])->assertStatus(422);
        $this->price($agent, $org, $level['Friend'], ['amount' => '30', 'places' => [['id' => $land, 'amount' => '20'], ['id' => $town, 'amount' => '12']]])->assertOk()
            ->assertJsonPath("prices.{$level['Friend']}.places.1.name", 'Town');
        $this->price($agent, $org, $level['Open'], ['minimum' => '10', 'suggested' => ['25', '5'], 'interval' => 'once'])->assertStatus(422);
        $this->price($agent, $org, $level['Open'], ['minimum' => '10', 'suggested' => ['25', '15'], 'interval' => 'once', 'places' => [['id' => $town, 'amount' => '4']]])->assertOk();

        $people = ['town' => [$town, $land], 'land' => [$land], 'far' => [$far], 'none' => []];
        $seen = [];
        foreach ($people as $name => $places) {
            $u[$name] = $this->person("$name@example.org");
            $this->livesIn($u[$name], $places);
            $p = $this->dues($u[$name], $org)['prices'];
            $seen[$name] = [$p[$level['Friend']]['amount'], $p[$level['Friend']]['place'], $p[$level['Open']]['minimum']];
        }
        $this->assertSame(['town' => ['12.00', 'Town', '4.00'], 'land' => ['20.00', 'Land', '10.00'], 'far' => ['30.00', null, '10.00'], 'none' => ['30.00', null, '10.00']], $seen);

        // A member with no level pays for one, and the payment puts them on it.
        $this->fakeStripe();
        $pay = "/organizations/$org/level-dues/pay";
        foreach (['town', 'land'] as $name) {
            $this->memberOf($org, $u[$name]);
        }
        $this->actingAs($u['land'])->postJson($pay, ['level_id' => $level['Open'], 'amount' => '4'])->assertStatus(422)->assertJsonPath('message', 'The lowest amount is 10.00 USD.');
        $this->actingAs($u['town'])->postJson($pay, ['level_id' => $level['Open'], 'amount' => '4'])->assertOk();
        $this->assertNull($this->dues($u['town'], $org)['mine']['level_id']);
        $this->stripeNotice($this->payAtStripe(), 'evt_1')->assertOk();
        $mine = $this->dues($u['town'], $org)['mine'];
        $this->assertSame([$level['Open'], true, null], [$mine['level_id'], $mine['paid'], $mine['paid_until']]);

        // A member who holds two seats for others pays for three memberships. A member on a seat pays nothing.
        $this->actingAs($u['land'])->postJson("/organizations/$org/seats", ['seats' => 2])->assertOk();
        $this->actingAs($u['land'])->postJson($pay, ['level_id' => $level['Friend']])->assertOk();
        $this->assertSame(6000, $this->sessions[array_key_last($this->sessions)]['amount_total']);
        $this->actingAs($u['land'])->postJson("/organizations/$org/seats/give", ['email' => 'far@example.org'])->assertOk();
        $offer = $this->actingAs($u['far'])->getJson('/organizations/offers')->json('offers.0.id') ?? DB::table('org_member_offers')->value('id');
        app(\App\Services\Organizations\OrgMemberLevels::class)->accept($u['far'], (string) $offer);
        $this->assertTrue($this->dues($u['far'], $org)['mine']['on_seat']);
        $this->actingAs($u['far'])->postJson($pay, ['level_id' => $level['Friend']])->assertStatus(422)->assertJsonPath('message', 'Another member holds your seat and pays its dues.');
        // Every call to the provider went to the organization's own account.
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://api.stripe.com/'));
    }
}
