<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\OrganizationMeetingGuide;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Proceedings\BodyProceedings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0898: a member of an organization files a real internal motion through the flow
 * `organization-meeting` at an open meeting.
 *
 *   - the flow file is sound, every line key has its words, and the flow names the four forms
 *     F-ORG-013, F-ORG-012, F-ORG-014 and F-ORG-009; the journey board-meeting names its forms;
 *   - real mode, a meeting is open: the member's motion joins that meeting, and the member votes on it;
 *   - real mode, no meeting is open: the flow opens one first, and closes it with its minutes;
 *   - real mode: a dispute about one member, and an owner's change of structure that a second owner agrees to;
 *   - a person who is no member gets no organization, and nothing is written.
 */
class OrganizationMeetingFlowTest extends TestCase
{
    use OrgFlowSupport;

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

    public function test_the_flow_is_sound_and_names_the_four_forms(): void
    {
        $def = app(FlowRegistry::class)->get('organization-meeting');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame(['R-24'], $def['audience']);
        $this->assertKeysHaveWords(OrganizationMeetingGuide::KEYS);
        $forms = [];
        foreach ($def['steps'] as $step) {
            array_push($forms, ...(FlowActs::SERVICES[$step['act']['service'] ?? '']['forms'] ?? []));
        }
        $forms = array_values(array_unique($forms));
        sort($forms);
        $this->assertSame(['F-ORG-009', 'F-ORG-012', 'F-ORG-013', 'F-ORG-014'], $forms);
        $journey = config('cga.journeys.board-meeting') ?? (require config_path('cga/journeys.php'))['board-meeting'];
        $this->assertSame(['F-ORG-013', null, 'F-ORG-012', 'F-ORG-012', 'F-ORG-013'], array_column($journey['steps'], 'form'));
        $this->assertNotNull(app(FlowRegistry::class)->get($journey['flow']));
    }

    public function test_a_member_files_a_real_motion_at_an_open_meeting(): void
    {
        [$org, $ann, $bo] = $this->realMembers();
        // Bo opened the meeting on the proceedings page.
        $meeting = app(BodyProceedings::class)->openMeeting($bo, BodyProceedings::ORGANIZATION, $org, 'Spring meeting', ['Tools'])['meeting_id'];
        $this->actingAs($ann);
        $walk = $this->walkMore('organization-meeting', '?subject=organization:'.$org, [
            'org' => fn (array $reads) => $this->pick($reads['org']['items'][0]),
            'do' => ['value' => 'motion'],
            'text' => ['text' => 'We buy a new oven.'],
            'value' => ['value' => 'yes'],
        ]);
        $this->assertContains('om_org_open', array_column($walk['reads']['org']['items'][0]['lines'], 'key'));
        $this->assertSame(['propose', 'cast'], array_keys($walk['acts']), 'a meeting is open, so the flow opens none');
        foreach ($walk['acts'] as $act) {
            $this->assertSame(['accepted', 'F-ORG-012'], [$act['status'], $act['form']], $this->told($act));
            $this->assertArrayNotHasKey('practice', $act);
        }
        $motion = DB::table('body_motions')->sole();
        $this->assertSame(['organization', $org, $meeting, 'We buy a new oven.', (string) $ann->id, 'open', 1],
            [$motion->body_type, $motion->body_id, $motion->meeting_id, $motion->text, $motion->proposed_by, $motion->status, (int) $motion->yes]);
        $this->assertSame('om_next_wait', $walk['reads']['result']['next']);
        $this->assertSame(2, DB::table('audit_log')->where('ref', 'F-ORG-012')->where('rejected', false)->count());
        $this->assertSame([], $this->reported);
    }

    public function test_with_no_meeting_open_the_flow_opens_one_and_closes_it_with_its_minutes(): void
    {
        [$org, $ann, $bo] = $this->realMembers();
        $this->actingAs($ann);
        $walk = $this->walkMore('organization-meeting', '?subject=organization:'.$org, [
            'org' => fn (array $reads) => $this->pick($reads['org']['items'][0]),
            'do' => ['value' => 'motion'],
            'plan' => ['title' => 'Summer meeting', 'agenda' => 'Holidays'],
            'text' => ['text' => 'We close for one week.'],
            'value' => ['value' => 'yes'],
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertSame(['open' => 'F-ORG-013', 'propose' => 'F-ORG-012', 'cast' => 'F-ORG-012', 'close' => 'F-ORG-013'], array_map(fn ($a) => $a['form'], $walk['acts']));
        $this->assertSame(['accepted'], array_values(array_unique(array_column($walk['acts'], 'status'))));
        $this->assertStringContainsString('We close for one week.', $walk['reads']['minutes']['minutes']);
        $this->assertSame('adjourned', DB::table('body_meetings')->sole()->status);
        $this->assertSame([], $this->reported);
    }

    public function test_a_member_files_a_real_dispute_and_an_owner_asks_for_a_new_structure(): void
    {
        [$org, $ann, $bo] = $this->realMembers();
        $q = '?subject=organization:'.$org;
        $this->actingAs($ann);
        $walk = $this->walkMore('organization-meeting', $q, [
            'org' => fn (array $reads) => $this->pick($reads['org']['items'][0]),
            'do' => ['value' => 'dispute'],
            'words' => ['title' => 'The shared van', 'statement' => 'The van comes back empty.'],
            'about' => ['value' => 'person'],
            'person' => fn (array $reads) => $this->pick(collect($reads['person']['items'])->firstWhere('id', (string) $bo->id)),
        ]);
        $this->assertSame(['accepted', 'F-ORG-014'], [$walk['acts']['file']['status'], $walk['acts']['file']['form']], $this->told($walk['acts']['file']));
        $case = DB::table('body_cases')->sole();
        $this->assertSame([$org, (string) $ann->id, (string) $bo->id, 'filed'], [$case->body_id, $case->filed_by, $case->against_user_id, $case->status]);
        $this->assertContains('om_case_court', $this->keys($walk['reads']['case']));

        // Three owners; more than half of them must agree. Ann asks, Bo agrees.
        foreach ([$ann, $bo, $this->person('Third owner')] as $owner) {
            DB::table('org_ownership_stakes')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'holder_type' => 'users', 'holder_id' => $owner->id,
                'units' => '1', 'acquired_via' => 'founding', 'as_of' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('flow_runs')->delete();
        $walk = $this->walkMore('organization-meeting', $q, [
            'org' => fn (array $reads) => $this->pick($reads['org']['items'][0]),
            'do' => ['value' => 'structure'],
            'to' => ['value' => 'equal-partnership'],
        ]);
        $this->assertSame(['accepted', 'F-ORG-009'], [$walk['acts']['ask']['status'], $walk['acts']['ask']['form']], $this->told($walk['acts']['ask']));
        $this->assertSame(['proposed', 'equal_partnership'], [DB::table('org_restructures')->value('status'), DB::table('org_restructures')->value('to_structure')]);
        $this->actingAs($bo);
        $walk = $this->walkMore('organization-meeting', $q, [
            'org' => fn (array $reads) => $this->pick($reads['org']['items'][0]),
            'do' => ['value' => 'structure'],
        ]);
        $this->assertArrayNotHasKey('to', $walk['reads']);
        $this->assertSame('accepted', $walk['acts']['ask']['status'], $this->told($walk['acts']['ask']));
        $this->assertContains('om_change_adopted', $this->keys($walk['reads']['changed']));
        $this->assertSame('equal_partnership', DB::table('organizations')->where('id', $org)->value('structure'));
        $this->assertSame([], $this->reported);
    }

    public function test_a_person_who_is_no_member_gets_no_organization_and_the_practice_acts_stay_in_practice(): void
    {
        [$org, $ann, $bo] = $this->realMembers();
        $dee = $this->person('Dee');
        $this->actingAs($dee);
        $got = $this->getJson('/api/flows/organization-meeting/steps/org?subject=organization:'.$org)->assertOk()->json();
        $this->assertSame([[], false, true], [$got['items'], $got['may_act'], $got['offer_practice']]);
        // Naming a hearer and writing an outcome from the guide is for the sample people only.
        $guide = app(OrganizationMeetingGuide::class);
        $holder = \App\Services\Flows\FlowHolder::person($ann);
        foreach (['om.hear' => ['hearer_id' => (string) $bo->id], 'om.decide' => ['outcome' => 'x']] as $svc => $more) {
            $this->assertSame('refused', $guide->run($svc, $holder, ['organization_id' => $org] + $more)['status']);
        }
        // A motion with no meeting open is refused in plain words, and nothing is written.
        $refused = $guide->run('om.propose', $holder, ['organization_id' => $org, 'text' => 'x']);
        $this->assertSame(['refused', 'No meeting of this organization is open now. Open one first.'], [$refused['status'], $refused['reason']]);
        $this->assertSame(0, DB::table('body_motions')->count());
    }

    private function pick(array $item): array
    {
        return ['id' => $item['id'], 'name' => $item['name']] + ($item['keep'] ?? []);
    }

    /** @return array{string, \App\Models\User, \App\Models\User} */
    private function realMembers(): array
    {
        [$ann, $bo] = [$this->person('Ann'), $this->person('Bo')];
        $place = $this->realPlace('Riverton', [$ann, $bo]);
        $org = $this->realOrg($place, null, 'member_owned');
        $this->member($org, $ann);
        $this->member($org, $bo);

        return [$org, $ann, $bo];
    }
}
