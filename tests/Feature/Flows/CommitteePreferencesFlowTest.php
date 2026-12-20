<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CommitteePreferenceGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Practice\Worlds\MoreWorlds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Lane GF9: the guided flow `committee-preferences` (a member ranks the committees of the chamber).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end in the sample two-chamber legislature: the ranking files through the real
 *     form (F-LEG-010) and its gates, the sample Speaker runs the real assignment (F-SPK-005), and the
 *     person sees the seat it gave. Then nothing stays;
 *   - real mode: a person with no seat in the chamber is told so, and the engine refuses the ranking
 *     with the reason;
 *   - a member who holds a real seat and a real ranking still practises, and the practice adds nothing;
 *   - work row W-0877: the flow is offered on gaining R-09. A newly certified member takes the oath
 *     (F-LEG-001) through it, ranks the committees, and is sent to the legislature training; after
 *     the training passes, the ranking files. The member ends seated, with ranks filed and the
 *     training passed. The practice seats the newly elected person by the oath too.
 */
class CommitteePreferencesFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
        $this->publishTraining('F-LEG-010');
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('committee-preferences');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(CommitteePreferenceGuide::KEYS);
    }

    public function test_practice_ranks_the_sample_committees_the_speaker_assigns_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('committee-preferences', self::P, [
            'rank' => fn (array $reads) => ['rankings' => array_column($reads['rank']['items'], 'id'), 'names' => array_column($reads['rank']['items'], 'name')],
            'check' => $this->checks('committee-preferences'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $chamber = $walk['reads']['chamber'];
        $this->assertTrue($chamber['may_act'], json_encode($chamber));
        // Work row W-0877: the person is newly elected; the oath seats them, and the sample training is passed.
        $this->assertContains('cp_you_elected', $this->keys($chamber));
        $oath = $walk['acts']['oath'];
        $this->assertSame('accepted', $oath['status'], $this->told($oath));
        $this->assertSame('F-LEG-001', $oath['form']);
        $this->assertTrue($oath['practice']);
        $this->assertTrue($walk['reads']['training']['passed'], json_encode($walk['reads']['training']));
        $this->assertContains('cp_split', $this->keys($chamber));
        $this->assertSame(MoreWorlds::COMMITTEES, array_column($walk['reads']['rank']['items'], 'name'));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-LEG-010', $act['form']);
        $this->assertTrue($act['practice']);
        $assigned = $walk['reads']['assigned'];
        $this->assertTrue($assigned['seated'] ?? false, json_encode($assigned));
        $this->assertContains('cp_seat', $this->keys($assigned));
        $this->postJson('/api/flows/committee-preferences/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('committee_preferences')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann]);
        $committee = $this->realCommittee($legislature);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=legislature.committees.preferences&subject=legislature:'.$legislature)->assertOk()->json('flows.0');
        $this->assertSame('committee-preferences', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('committee-preferences', '?subject=legislature:'.$legislature, [
            'rank' => ['rankings' => [$committee], 'names' => ['Works committee']],
        ], 'assigned');
        $this->assertContains('cp_you_no_seat', $this->keys($walk['reads']['chamber']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('committee_preferences')->count());
    }

    public function test_a_member_with_a_real_seat_and_ranking_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann, $this->person('Bo')]);
        $committee = $this->realCommittee($legislature);
        $member = (string) DB::table('legislature_members')->where('user_id', $ann->id)->value('id');
        DB::table('committee_preferences')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'member_id' => $member,
            'rankings' => json_encode([$committee]), 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann);
        $this->assertTrue($this->getJson('/api/flows?surface=legislature.committees.preferences&subject=legislature:'.$legislature)->assertOk()->json('flows.0.may_act'));

        $before = $this->everything();
        $walk = $this->walkMore('committee-preferences', self::P, [
            'rank' => fn (array $reads) => ['rankings' => array_column($reads['rank']['items'], 'id'), 'names' => array_column($reads['rank']['items'], 'name')],
        ], 'check');
        $this->assertSame('accepted', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertNotSame($legislature, $walk['reads']['chamber']['legislature_id'], 'practice ranks in the sample chamber');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }

    /**
     * Work row W-0877: a newly certified member opens the flow the box offers for the new seat. The
     * oath seats the member. The ranking waits for the legislature training; the training step sends
     * the member to it; the member passes it by the practice of its guide; the ranking then files.
     */
    public function test_a_newly_certified_member_takes_the_oath_ranks_and_passes_the_training_through_the_flow(): void
    {
        $ann = $this->person('Ann');
        // The offers keep what a person held at the first check; a role gained after it is offered.
        foreach (['flow_offer_marks'] as $t) {
            \Illuminate\Support\Facades\Schema::dropIfExists($t);
        }
        (require base_path('database/migrations/2027_01_14_100000_create_flow_offer_marks_table.php'))->up();
        (require base_path('database/migrations/2027_01_14_100100_add_first_try_to_flow_completions.php'))->up();
        $this->mock(\App\Services\Notifier\Notifier::class, fn ($m) => $m->shouldReceive('toPerson')->andReturn((string) Str::uuid()));
        \App\Services\Flows\Offers\OfferFacts::reset();
        $this->actingAs($ann);
        $offers = fn () => collect($this->getJson('/api/flows/offers')->assertOk()->json('offers'))->keyBy('flow');
        $this->assertFalse($offers()->has('committee-preferences'));
        // Ann is certified to a seat: elected, not yet seated.
        [$legislature] = $this->realChamber([$this->person('Bo'), $ann]);
        DB::table('legislature_members')->where('legislature_id', $legislature)->where('user_id', $ann->id)
            ->update(['status' => 'elected', 'seated_at' => null]);
        app(\App\Services\RoleService::class)->flush();
        \App\Services\Flows\Offers\OfferFacts::reset();
        $committee = $this->realCommittee($legislature);
        // The legislature training as a box publishes it: one lesson whose practice part is this guide.
        \Illuminate\Support\Facades\Schema::table('education_modules', fn ($t) => $t->string('key')->nullable());
        \Illuminate\Support\Facades\Schema::table('education_modules', fn ($t) => $t->unsignedSmallInteger('ordering')->default(0));
        (require base_path('database/migrations/2027_01_14_100200_add_practice_flow_to_education_modules.php'))->up();
        \App\Services\Flows\Offers\LessonPractice::reset();
        DB::table('education_modules')->update(['key' => 'committees', 'practice_flow' => 'committee-preferences']);
        // The resume latch the completion writes (a table of migration 2026_07_29_190000, made here without its PostgreSQL statements).
        \Illuminate\Support\Facades\Schema::dropIfExists('education_progress');
        \Illuminate\Support\Facades\Schema::create('education_progress', function ($t) {
            $t->uuid('id')->nullable();
            $t->uuid('user_id');
            $t->uuid('module_id');
            $t->string('state', 16)->default('in_progress');
            $t->unsignedSmallInteger('score_pct')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'module_id']);
        });
        $this->actingAs($ann);

        // The box offers the guide for the new seat.
        $offer = $offers()->get('committee-preferences');
        $this->assertNotNull($offer, 'the guide is offered on gaining R-09');
        $this->assertSame(['role', 'R-09'], [$offer['kind'], $offer['fact']]);

        $q = '?subject=legislature:'.$legislature;
        $walk = $this->walkMore('committee-preferences', $q, ['rank' => ['rankings' => [$committee], 'names' => ['Works committee']]], 'assigned');
        $this->assertContains('cp_you_elected', $this->keys($walk['reads']['chamber']));
        $oath = $walk['acts']['oath'];
        $this->assertSame('accepted', $oath['status'], $this->told($oath));
        $this->assertArrayNotHasKey('practice', $oath);
        $this->assertSame('seated', DB::table('legislature_members')->where('user_id', $ann->id)->value('status'));
        // The ranking waits for the training, and the training step sends the member to it.
        $this->assertSame('refused', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertSame('legislature', $walk['acts']['file']['training']['track'] ?? $walk['acts']['file']['training'] ?? null, json_encode($walk['acts']['file']));
        $training = $walk['reads']['training'];
        $this->assertFalse($training['passed']);
        $this->assertSame('/flows/committee-preferences?mode=practice', $training['link']['href']);

        // The member practises the guide with every check answer right: the training passes (F-EDU-001).
        $this->walkMore('committee-preferences', self::P, [
            'rank' => fn (array $reads) => ['rankings' => array_column($reads['rank']['items'], 'id'), 'names' => array_column($reads['rank']['items'], 'name')],
            'check' => $this->checks('committee-preferences'),
        ]);
        $this->postJson('/api/flows/committee-preferences/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-EDU-001')->where('event', 'education.training_completed')->where('rejected', false)
            ->where('actor_user_id', $ann->id)->where('payload', 'like', '%"track_key":"legislature"%')->count(), json_encode(DB::table('audit_log')->where('ref', 'F-EDU-001')->get(['event', 'payload'])));

        // Back in the flow: the ranking files and the training reads as passed.
        $again = $this->postJson('/api/flows/committee-preferences/acts/file'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $again['status'], $this->told($again));
        $this->assertTrue($this->getJson('/api/flows/committee-preferences/steps/training'.$q)->assertOk()->json('passed'));
        $member = (string) DB::table('legislature_members')->where('user_id', $ann->id)->value('id');
        $this->assertSame([$committee], json_decode((string) DB::table('committee_preferences')->where('member_id', $member)->value('rankings'), true));
        $this->assertSame('seated', DB::table('legislature_members')->where('id', $member)->value('status'));
    }

    private function realCommittee(string $legislature): string
    {
        $id = (string) Str::uuid();
        DB::table('committees')->insert(['id' => $id, 'legislature_id' => $legislature, 'name' => 'Works committee', 'purpose' => 'Public works.',
            'seats' => 2, 'status' => 'created', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
