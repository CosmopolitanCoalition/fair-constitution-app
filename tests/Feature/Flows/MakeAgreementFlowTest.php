<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\AgreementGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Lane GF12: the guided flow `make-agreement` (F-IND-020: a person offers an agreement to another
 * resident, decides on the change the other party proposes, and both sign).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, both answers to the change: the offer, the decision and the signature go through the
 *     real form and its party gate; the sample neighbour proposes the change and signs. Accepting
 *     clears every signature, so both sign again and the agreement comes in force. Then nothing stays;
 *   - real mode: an agreement with no other party is refused by the engine with the reason;
 *   - a person with a real offered agreement still practises; practice lists sample people only and
 *     adds nothing.
 */
class MakeAgreementFlowTest extends TestCase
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

    private function answers(string $decide): array
    {
        return [
            'draft' => ['title' => 'Garden share', 'terms' => 'We share the garden tools.'],
            'find' => ['name' => 'Sample'],
            'party' => fn (array $reads) => ['id' => $reads['party']['items'][0]['id'], 'name' => $reads['party']['items'][0]['name']],
            'change' => function (array $reads) {
                $this->assertNotEmpty($reads['change']['items'] ?? [], json_encode(['change' => $reads['change'] ?? null, 'runs' => DB::table('flow_runs')->where('mode', 'practice')->value('acts'), 'reported' => $this->reported]));

                return ['id' => $reads['change']['items'][0]['id'], 'name' => $reads['change']['items'][0]['name']];
            },
            'decide' => ['value' => $decide],
        ];
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('make-agreement');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(AgreementGuide::KEYS);
    }

    public function test_practice_offers_decides_and_signs_with_the_sample_neighbour_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('make-agreement', self::P, $this->answers('accept') + ['check' => $this->checks('make-agreement')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertSame(['Sample neighbour'], array_column($walk['reads']['party']['items'], 'name'));
        $offer = $walk['acts']['offer'];
        $this->assertSame('accepted', $offer['status'], $this->told($offer));
        $this->assertSame('accepted', $offer['others'][0]['status'] ?? null, $this->told($offer));
        $this->assertCount(1, $walk['reads']['change']['items']);
        $this->assertSame('accepted', $walk['acts']['resolve']['status'], $this->told($walk['acts']['resolve']));
        $sign = $walk['acts']['sign'];
        $this->assertSame('accepted', $sign['status'], $this->told($sign));
        $this->assertSame('accepted', $sign['others'][0]['status'] ?? null, $this->told($sign));
        $this->assertContains('ag_kept_status_active', $this->keys($walk['reads']['kept']));

        DB::table('flow_runs')->delete();
        $reject = $this->walkMore('make-agreement', self::P, $this->answers('reject'), 'check');
        $this->assertSame('accepted', $reject['acts']['resolve']['status'], $this->told($reject['acts']['resolve']));
        $this->assertArrayNotHasKey('sign', $reject['acts'], 'a rejected change leaves the signatures as they were');
        $this->assertContains('ag_kept_status_offered', $this->keys($reject['reads']['kept']));

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
    }

    public function test_real_mode_refuses_an_agreement_with_no_other_party_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $walk = $this->walkMore('make-agreement', '', [
            'draft' => ['title' => 'Garden share', 'terms' => 'We share the garden tools.'],
            'find' => ['name' => 'Ann'],
            'party' => ['id' => $ann->id, 'name' => 'Ann'],
        ], 'kept');
        $this->assertSame([], $walk['reads']['party']['items'], 'the list never offers the person themself');
        $act = $walk['acts']['offer'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertStringContainsString('other party', (string) $act['reason']);
        $this->assertSame(0, DB::table('resident_agreements')->count());
    }

    public function test_a_person_with_a_real_agreement_still_practises_with_sample_people_only_and_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo Sampleford');
        $this->actingAs($ann);
        $real = $this->walkMore('make-agreement', '', [
            'draft' => ['title' => 'Garden share', 'terms' => 'We share the garden tools.'],
            'find' => ['name' => 'Bo'],
            'party' => fn (array $reads) => ['id' => $reads['party']['items'][0]['id'], 'name' => $reads['party']['items'][0]['name']],
        ], 'change');
        $this->assertSame($bo->id, $real['reads']['party']['items'][0]['id']);
        $this->assertSame('accepted', $real['acts']['offer']['status'], $this->told($real['acts']['offer']));
        $this->assertSame(1, DB::table('resident_agreements')->where('initiator_user_id', $ann->id)->count());
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('make-agreement', self::P, $this->answers('accept'), 'check');
        $this->assertNotContains($bo->id, array_column($walk['reads']['party']['items'], 'id'), 'practice lists sample people only');
        $this->assertSame('accepted', $walk['acts']['sign']['status'], $this->told($walk['acts']['sign']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
