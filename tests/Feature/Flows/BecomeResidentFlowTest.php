<?php

namespace Tests\Feature\Flows;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF5-B: the guided flow `become-resident`.
 *
 *   - practice, end to end: the rule of the box, the sample town as the only place, consent, the
 *     declaration through the real F-IND-003, the civic home read back, the check questions and the
 *     completion. Then nothing stays: no sample place, no claim, no chain entry;
 *   - real mode: a declaration without consent is refused by the engine with its reason, and no
 *     claim is made; with consent the claim is made and the home screen says it waits for check-ins.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture). The instant posture confirms a
 * home through PostGIS (ResidencyService::confirmVerification), so these tests run the check-in
 * posture; `flows:prove-practice` walks the flow on PostgreSQL under the box's own posture.
 */
class BecomeResidentFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.residency_instant' => false]);
        $this->bootCivic(['constitutional_settings', 'location_pings']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_practice_declares_a_home_in_the_sample_town_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $next = fn (string $from, string $at) => $this->postJson('/api/flows/become-resident/next'.self::P, ['from' => $from])->assertOk()->assertJsonPath('at', $at);
        $answer = fn (string $step, array $a) => $this->putJson('/api/flows/become-resident/answer'.self::P, ['step' => $step, 'answer' => $a])->assertOk();

        $next('what', 'private');
        $next('private', 'rule');
        $rule = $this->getJson('/api/flows/become-resident/steps/rule'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($rule['may_act']);
        $this->assertSame(['n' => 30], $this->line($rule, 'res_rule_days')['args']);
        $this->assertContains('res_rule_practice', $this->keys($rule));

        $next('rule', 'place');
        $places = $this->getJson('/api/flows/become-resident/steps/place'.self::P)->assertOk()->json('places');
        $this->assertCount(1, $places);
        $this->assertSame(['Sample town', 'Sample region'], [$places[0]['name'], $places[0]['parent']]);
        // The place screen does not go on until a place is chosen.
        $this->postJson('/api/flows/become-resident/next'.self::P, ['from' => 'place'])->assertStatus(422);
        $answer('place', ['jurisdiction_id' => $places[0]['id'], 'name' => $places[0]['name']]);
        $next('place', 'consent');
        $answer('consent', ['value' => 'yes']);
        $next('consent', 'declare');

        $act = $this->postJson('/api/flows/become-resident/acts/declare'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-003', $act['form']);
        $this->assertFalse($act['confirmed']);

        $next('declare', 'home');
        $home = $this->getJson('/api/flows/become-resident/steps/home'.self::P)->assertOk()->json();
        $this->assertSame('waiting', $home['state']);
        $this->assertSame(['place' => 'Sample town', 'days' => 0, 'window' => 30], $this->line($home, 'res_home_waiting')['args']);
        $this->assertContains('res_home_practice', $this->keys($home));

        $next('home', 'check');
        $answer('check', ['values' => ['more' => 'nothing', 'public' => 'count', 'after' => 'deleted', 'places' => 'every']])
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/become-resident/next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/become-resident/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        // Nothing stays: no sample place, no claim, no chain entry.
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('residency_claims')->count());
        $this->assertSame(0, DB::table('jurisdictions')->count());
    }

    public function test_practice_refuses_a_place_that_is_not_the_sample_town(): void
    {
        $this->actingAs($this->person('Ann'));
        $real = $this->place('Riverton');
        $this->putJson('/api/flows/become-resident/answer'.self::P, ['step' => 'place', 'answer' => ['jurisdiction_id' => $real, 'name' => 'Riverton']])->assertOk();
        $this->putJson('/api/flows/become-resident/answer'.self::P, ['step' => 'consent', 'answer' => ['value' => 'yes']])->assertOk();
        $act = $this->postJson('/api/flows/become-resident/acts/declare'.self::P)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertSame(0, DB::table('residency_claims')->count());
    }

    public function test_real_mode_refuses_a_declaration_without_consent_with_the_reason_and_makes_a_claim_with_it(): void
    {
        $zed = $this->person('Zed');
        $place = $this->place('Riverton');
        $this->actingAs($zed);
        $answer = fn (string $step, array $a) => $this->putJson('/api/flows/become-resident/answer', ['step' => $step, 'answer' => $a])->assertOk();

        $rule = $this->getJson('/api/flows/become-resident/steps/rule')->assertOk()->json();
        $this->assertContains('res_state_none', $this->keys($rule));
        // A real run searches the places of the box; the read itself offers none.
        $this->getJson('/api/flows/become-resident/steps/place')->assertOk()->assertJsonPath('search', true)->assertJsonPath('places', []);

        $answer('place', ['jurisdiction_id' => $place, 'name' => 'Riverton']);
        $answer('consent', ['value' => 'no']);
        $act = $this->postJson('/api/flows/become-resident/acts/declare')->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertStringContainsString('consent', $act['reason']);
        $this->assertSame(['R-01'], $act['who']);
        $this->assertSame(0, DB::table('residency_claims')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-003')->where('rejected', true)->count());
        $this->postJson('/api/flows/become-resident/next', ['from' => 'declare'])->assertOk()->assertJsonPath('at', 'not-declared');

        // With consent the claim is made. The rule here asks for check-in days, so the home waits.
        $answer('consent', ['value' => 'yes']);
        $act = $this->postJson('/api/flows/become-resident/acts/declare')->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $claim = DB::table('residency_claims')->where('user_id', $zed->id)->sole();
        $this->assertSame([$place, 'ping_monitoring'], [(string) $claim->jurisdiction_id, (string) $claim->status]);
        $home = $this->getJson('/api/flows/become-resident/steps/home')->assertOk()->json();
        $this->assertSame('waiting', $home['state']);
        $this->assertContains('res_home_checkin', $this->keys($home));
        $this->assertNotContains('res_home_practice', $this->keys($home));
        // No location was asked for and none is kept.
        $this->assertSame(0, DB::table('location_pings')->count());
    }

    private function place(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => 4]);

        return $id;
    }
}
