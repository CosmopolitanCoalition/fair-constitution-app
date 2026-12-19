<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\EndorsementGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Lane GF12: the guided flow `endorse-candidate` (a person endorses a checked candidacy, F-IND-025,
 * and withdraws it, F-IND-026; an organization's agent grants a candidate's request, F-ORG-002, and
 * withdraws it).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, three walks: the person endorses in public and withdraws; the person tries a
 *     candidacy the election board has not checked and the engine refuses; the agent grants for the
 *     sample party and withdraws. Then nothing stays;
 *   - real mode: an unchecked real candidacy is refused with the reason;
 *   - a person who endorses for real still practises, and the practice adds nothing.
 */
class EndorseCandidateFlowTest extends TestCase
{
    use OrgFlowSupport;

    private const P = '?mode=practice';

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

    private function pick(string $step, int $n = 0): \Closure
    {
        return fn (array $reads) => ['id' => $reads[$step]['items'][$n]['id'], 'name' => $reads[$step]['items'][$n]['name']] + ($reads[$step]['items'][$n]['keep'] ?? []);
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('endorse-candidate');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(EndorsementGuide::KEYS);
    }

    public function test_practice_endorses_as_a_person_and_for_an_organization_refuses_an_unchecked_candidacy_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('endorse-candidate', self::P, ['as' => ['value' => 'me'], 'candidacy' => $this->pick('candidacy'),
            'seen' => ['value' => 'public'], 'keep' => ['value' => 'withdraw'], 'check' => $this->checks('endorse-candidate')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertSame([true, false], array_column(array_column($walk['reads']['candidacy']['items'], 'keep'), 'checked'));
        $this->assertSame('accepted', $walk['acts']['endorse']['status'], $this->told($walk['acts']['endorse']));
        $this->assertSame('F-IND-025', $walk['acts']['endorse']['form']);
        $this->assertSame('accepted', $walk['acts']['withdraw']['status'], $this->told($walk['acts']['withdraw']));
        $this->assertContains('en_rec_mine_none', $this->keys($walk['reads']['record']));

        DB::table('flow_runs')->delete();
        $unchecked = $this->walkMore('endorse-candidate', self::P, ['as' => ['value' => 'me'], 'candidacy' => $this->pick('candidacy', 1),
            'seen' => ['value' => 'private']], 'check');
        $this->assertSame('refused', $unchecked['acts']['endorse']['status'], $this->told($unchecked['acts']['endorse']));
        $this->assertStringContainsString('board validation', (string) $unchecked['acts']['endorse']['reason']);

        DB::table('flow_runs')->delete();
        $org = $this->walkMore('endorse-candidate', self::P, ['as' => ['value' => 'org'], 'request' => $this->pick('request'),
            'org-keep' => ['value' => 'keep']], 'check');
        $this->assertSame('accepted', $org['acts']['grant']['status'], $this->told($org['acts']['grant']));
        $this->assertContains('en_rec_org', $this->keys($org['reads']['record']));

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
    }

    public function test_real_mode_refuses_a_candidacy_the_election_board_has_not_checked_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $cy = $this->person('Cy');
        $place = $this->realPlace('Riverton', [$ann, $cy]);
        $candidacy = $this->realCandidacy($place, $cy, false);
        $this->actingAs($ann);
        $walk = $this->walkMore('endorse-candidate', '?subject=candidacy:'.$candidacy, ['as' => ['value' => 'me'], 'candidacy' => $this->pick('candidacy'),
            'seen' => ['value' => 'private']], 'record');
        $this->assertContains('en_item_unchecked', array_column($walk['reads']['candidacy']['items'][0]['lines'], 'key'));
        $act = $walk['acts']['endorse'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertStringContainsString('board validation', (string) $act['reason']);
        $this->assertSame(0, DB::table('endorsements')->count());
    }

    public function test_a_person_who_endorses_for_real_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $cy = $this->person('Cy');
        $place = $this->realPlace('Riverton', [$ann, $cy]);
        $candidacy = $this->realCandidacy($place, $cy, true);
        $this->actingAs($ann);
        $real = $this->walkMore('endorse-candidate', '?subject=candidacy:'.$candidacy, ['as' => ['value' => 'me'], 'candidacy' => $this->pick('candidacy'),
            'seen' => ['value' => 'private']], 'keep');
        $this->assertSame('accepted', $real['acts']['endorse']['status'], $this->told($real['acts']['endorse']));
        $this->assertSame(1, DB::table('endorsements')->where('endorser_id', $ann->id)->count());
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('endorse-candidate', self::P, ['as' => ['value' => 'me'], 'candidacy' => $this->pick('candidacy'),
            'seen' => ['value' => 'public']], 'keep');
        $this->assertSame('accepted', $walk['acts']['endorse']['status'], $this->told($walk['acts']['endorse']));
        $this->assertNotSame($candidacy, $walk['reads']['candidacy']['items'][0]['id'], 'practice endorses a sample candidacy');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
