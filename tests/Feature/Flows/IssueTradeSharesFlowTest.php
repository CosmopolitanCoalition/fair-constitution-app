<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\ShareGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0897: the guided flow `issue-trade-shares`. The agent of a stock organization issues
 * shares (F-ORG-008), offers shares for sale (F-IND-021), and a buyer takes the offer (F-IND-021).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice on the sample company: the shares are issued by the real form, the offer is made by
 *     the real form, the sample buyer buys it by the real form with the money leg, and the last
 *     read shows the trade and the change on the owner side of the board (the buyer joins the
 *     people who vote for the owner seats, and after the owners' election sits in one). Then nothing stays: no share, no offer, no money row,
 *     no account, no currency, no audit row;
 *   - practice where the person sells every share: the person leaves the owner side;
 *   - real mode: the agent of a real stock organization issues shares and makes an offer, and the
 *     rows are there; the read then says the offer waits for a buyer;
 *   - real mode refuses a person who is not the agent, with the reason, and writes nothing;
 *   - the buyer's two steps are practice steps only.
 */
class IssueTradeSharesFlowTest extends TestCase
{
    use OrgFlowSupport;

    private const P = '?mode=practice';

    /** The tables a share trade writes. */
    private const WRITTEN = ['org_ownership_stakes', 'org_memberships', 'share_offers', 'market_transactions', 'ledger_entries',
        'economic_accounts', 'economic_account_bindings', 'currencies', 'organizations', 'boards', 'board_seats', 'elections', 'candidacies',
        'ballot_envelopes', 'ballots', 'tabulations', 'terms'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOrg();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    private function pick(): \Closure
    {
        return fn (array $reads) => ['id' => $reads['company']['items'][0]['id'], 'name' => $reads['company']['items'][0]['name']];
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('issue-trade-shares');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(ShareGuide::KEYS);
        $this->assertSame(['R-23'], $def['audience']);
        $this->assertSame('organization', $def['space']);
        $acts = array_column(array_filter($def['steps'], fn ($s) => $s['kind'] === 'act'), 'act', 'id');
        $this->assertSame(['issue' => 'shares.issue', 'offer' => 'shares.offer'], array_map(fn ($a) => $a['service'], $acts));
    }

    public function test_practice_issues_shares_and_shows_the_trade_and_the_owner_side_change_and_nothing_is_written(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $walk = $this->walkMore('issue-trade-shares', self::P, [
            'company' => $this->pick(), 'amount' => ['units' => 50], 'price' => ['units' => 50, 'price' => 2],
            'check' => $this->checks('issue-trade-shares'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');

        // Before: the person owns all 100 shares and is the one owner who votes for the three owner seats.
        $this->assertCount(1, $walk['reads']['company']['items'], 'practice shows the sample company only');
        $table = $walk['reads']['table'];
        $this->assertSame('100', $table['total']);
        $this->assertSame([['name' => 'Ann', 'units' => '100', 'pct' => '100']], $table['holders']);
        $this->assertSame([3, ['Ann'], []], [$table['owner_seats'], $table['voters'], $table['seated']]);
        $this->assertContains('sh_seats_empty', $this->keys($table));

        // The agent issues 50 shares by the real form.
        $issue = $walk['acts']['issue'];
        $this->assertSame('accepted', $issue['status'], $this->told($issue));
        $this->assertSame('F-ORG-008', $issue['form']);
        $this->assertTrue($issue['practice']);
        $this->assertSame('150', $walk['reads']['issued']['total']);
        $this->assertSame([['name' => 'Ann', 'units' => '150', 'pct' => '100']], $walk['reads']['issued']['holders']);

        // The holder offers 50 shares by the real form, and the sample buyer buys the offer by the real form.
        $offer = $walk['acts']['offer'];
        $this->assertSame('accepted', $offer['status'], $this->told($offer));
        $this->assertSame('F-IND-021', $offer['form']);
        $this->assertCount(2, $offer['others']);
        $this->assertSame('accepted', $offer['others'][0]['status'] ?? null, $this->told($offer));
        $this->assertSame('F-IND-021', $offer['others'][0]['form'] ?? null);

        // After: the trade, and the change on the owner side of the board.
        $after = $walk['reads']['after'];
        $this->assertSame('filled', $after['trade']['status'], json_encode($after));
        $this->assertSame(['Sample buyer', '50', '100'], [$after['trade']['buyer'], $after['trade']['units'], $after['trade']['total']]);
        $this->assertSame('150', $after['total']);
        $this->assertSame([['name' => 'Ann', 'units' => '100', 'pct' => '66.66'], ['name' => 'Sample buyer', 'units' => '50', 'pct' => '33.33']], $after['holders']);
        $this->assertSame(3, $after['owner_seats'], 'the number of owner seats does not follow the shares');
        $this->assertSame(['Ann', 'Sample buyer'], $after['voters'], 'the buyer votes for the owner seats now');
        $this->assertSame(['buyer' => 'Sample buyer', 'units' => '50', 'count' => '50', 'total' => '100', 'code' => $after['trade']['code']], $this->line($after, 'sh_sold')['args']);
        $this->assertSame(['owners' => 3, 'count' => 3, 'names' => 'Ann, Sample buyer', 'n' => 2], $this->line($after, 'sh_owner_side')['args']);
        $this->assertContains('sh_new_owner', $this->keys($after));
        $this->assertContains('sh_you_stay', $this->keys($after));
        $this->assertNotContains('sh_you_left', $this->keys($after));

        // The owner seats change: empty before the sale, and after the owners' election the buyer sits in one.
        $this->assertSame('accepted', $offer['others'][1]['status'] ?? null, json_encode($offer['others'][1] ?? null));
        $this->assertSame('F-ORG-003', $offer['others'][1]['form'] ?? null);
        $this->assertSame(['Ann', 'Sample buyer'], $after['seated']);
        $this->assertSame(['names' => 'Ann, Sample buyer'], $this->line($after, 'sh_seats_held')['args']);

        // Nothing is written.
        $this->assertSame($before, $this->everything());
        foreach (self::WRITTEN as $t) {
            $this->assertSame(0, DB::table($t)->count(), $t);
        }
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
    }

    public function test_practice_where_the_person_sells_every_share_shows_the_person_leave_the_owner_side(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $walk = $this->walkMore('issue-trade-shares', self::P, [
            'company' => $this->pick(), 'amount' => ['units' => 20], 'price' => ['units' => 120, 'price' => 1],
        ], 'buy');
        $after = $walk['reads']['after'];
        $this->assertSame('filled', $after['trade']['status'], json_encode($walk['acts']));
        $this->assertSame([['name' => 'Sample buyer', 'units' => '120', 'pct' => '100']], $after['holders']);
        $this->assertSame(['Sample buyer'], $after['voters'], 'the seller of every share has no vote for the owner seats');
        $this->assertSame(['Sample buyer'], $after['seated'], 'the buyer sits on the owner side, the seller does not');
        $this->assertContains('sh_you_left', $this->keys($after));
        $this->assertNotContains('sh_you_stay', $this->keys($after));
        $this->assertSame($before, $this->everything());
    }

    public function test_practice_refuses_an_offer_of_more_shares_than_the_person_holds_and_no_trade_shows(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $walk = $this->walkMore('issue-trade-shares', self::P, [
            'company' => $this->pick(), 'amount' => ['units' => 10], 'price' => ['units' => 500, 'price' => 1],
        ], 'buy');
        $this->assertSame('refused', $walk['acts']['offer']['status'], $this->told($walk['acts']['offer']));
        $this->assertNull($walk['reads']['after']['trade']);
        $this->assertContains('sh_offer_none', $this->keys($walk['reads']['after']));
        $this->assertSame(['Ann'], $walk['reads']['after']['voters']);
        $this->assertSame([], $walk['reads']['after']['seated']);
        $this->assertSame($before, $this->everything());
        $this->reported = [];
    }

    public function test_real_mode_the_agent_issues_shares_and_makes_an_offer_that_waits_for_a_buyer(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $ann, 'stock', 'business', 'Riverton Mill');
        DB::table('currencies')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'jurisdiction_id' => $place, 'name' => 'Riverton credit',
            'code' => 'RVC', 'symbol' => 'R', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann);
        $walk = $this->walkMore('issue-trade-shares', '?subject=organization:'.$org, [
            'company' => $this->pick(), 'amount' => ['units' => 40], 'price' => ['units' => 10, 'price' => 3],
        ], 'buy');
        $this->assertSame($org, $walk['reads']['company']['items'][0]['id']);
        $this->assertSame('accepted', $walk['acts']['issue']['status'], $this->told($walk['acts']['issue']));
        $this->assertArrayNotHasKey('practice', $walk['acts']['issue']);
        $this->assertSame('accepted', $walk['acts']['offer']['status'], $this->told($walk['acts']['offer']));
        $this->assertSame('40', $walk['reads']['issued']['total']);
        $after = $walk['reads']['after'];
        $this->assertSame(['status' => 'open', 'units' => '10', 'price' => '3', 'code' => 'RVC'], $after['trade']);
        $this->assertContains('sh_offer_wait', $this->keys($after));
        $this->assertSame(['Ann'], $after['voters']);
        // The rows are there: the shares under the agent's name, and one open offer.
        $this->assertSame(40.0, (float) DB::table('org_ownership_stakes')->where('organization_id', $org)->where('holder_id', $ann->id)->whereNull('ended_at')->sum('units'));
        $this->assertSame(1, DB::table('share_offers')->where('organization_id', $org)->where('status', 'open')->count());
        $this->assertSame(0, DB::table('market_transactions')->count(), 'no buyer, no money moved');
    }

    public function test_real_mode_refuses_a_person_who_is_not_the_agent_and_writes_nothing(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $place = $this->realPlace('Riverton', [$ann, $bo]);
        $org = $this->realOrg($place, $bo, 'stock', 'business', 'Riverton Mill');
        $this->actingAs($ann);
        // The read finds no organization the person acts for, and offers the practice.
        $read = app(ShareGuide::class)->run('shares.companies', FlowHolder::person($ann), ['subject' => ['kind' => 'organization', 'id' => $org], 'answers' => []]);
        $this->assertFalse($read['found']);
        $this->assertTrue($read['offer_practice']);
        // The form itself refuses the person, with the reason.
        $before = $this->everything();
        $out = app(ShareGuide::class)->run('shares.issue', FlowHolder::person($ann), ['organization' => $org, 'units' => 5]);
        $this->assertSame('refused', $out['status'], json_encode($out));
        $this->assertNotSame('', (string) ($out['reason'] ?? ''));
        $this->assertSame(0, DB::table('org_ownership_stakes')->count());
        $this->assertSame(0, DB::table('share_offers')->count());
        unset($before['audit_log']);
        $now = $this->everything();
        unset($now['audit_log']);
        $this->assertSame($before, $now);
        $this->reported = [];
    }

    public function test_the_steps_of_the_buyer_are_practice_steps_only(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $place = $this->realPlace('Riverton', [$ann, $bo]);
        $org = $this->realOrg($place, $bo, 'stock', 'business', 'Riverton Mill');
        $before = $this->everything();
        foreach (['shares.take', 'shares.elect'] as $service) {
            $out = app(ShareGuide::class)->run($service, FlowHolder::person($ann), ['organization' => $org]);
            $this->assertSame('refused', $out['status'], $service);
        }
        $this->assertSame($before, $this->everything());
    }
}
