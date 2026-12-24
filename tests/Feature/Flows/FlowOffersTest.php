<?php

namespace Tests\Feature\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Models\AuditEntry;
use App\Models\Bill;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\BillService;
use App\Services\Education\GradingService;
use App\Domain\Engine\TrainingRequired;
use App\Http\Middleware\StartOfficeTraining;
use App\Services\Education\TrainingGateService;
use App\Services\Education\TrainingStart;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeTraining;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Offers\FlowOffers;
use App\Services\Flows\Offers\FlowProgress;
use App\Services\Flows\Offers\LessonPractice;
use App\Services\Flows\Offers\OfferFacts;
use App\Services\Flows\Offers\OfferRules;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Notifier\Notifier;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF8: the box offers the right guide at the right moment (App\Services\Flows\Offers\FlowOffers).
 *
 *   - a role gained: its guide is offered with the place, and one notice goes out, never repeated;
 *   - open work: an open vote offers the chamber vote with the vote as its subject;
 *   - an empty tool: no routine yet offers the routine guide, until the person makes one;
 *   - Not now hides for a time, Do not show again for good; an offer shows as new once;
 *   - a finished guide, in practice or for real, is not offered again;
 *   - privacy: one person never reads another's offers or progress, a household head included;
 *   - the spoken list leads with the offers and their reasons;
 *   - the progress: practised, done for real, right the first time (two counts), the paths;
 *   - a lesson that names a guide as its practice part passes only with that practice all right;
 *   - the linter checks the offer key; a flow with no key degrades to no offer.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class FlowOffersTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'election_races', 'legislature_district_jurisdictions',
            'ballot_envelopes', 'cases', 'case_parties', 'panels', 'panel_judges', 'petitions', 'petition_signatures', 'committee_meetings',
            // Lane GF9: the first reads of the referendum, committee, emergency and governor guides.
            'referendum_questions', 'committee_preferences', 'emergency_powers', 'chamber_vote_proposals', 'departments']);
        if (! Schema::hasColumn('election_races', 'type_b_panel_id')) {
            Schema::table('election_races', fn ($t) => $t->uuid('type_b_panel_id')->nullable());
        }
        foreach (['legislature_type_b_panel_jurisdictions', 'flow_offer_marks', 'routines', 'households', 'household_members', 'web_push_subscriptions', 'currencies'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        // Lane GF14: the first read of the budget guide looks for the currency of the root place.
        Schema::create('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name', 64);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // W-0527: the first read of the set-up-bundle guide asks which tools a person has on.
        Schema::dropIfExists('node_choices');
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        // The first read of the first-broadcast guide asks for the stream accounts of the person.
        Schema::dropIfExists('user_integrations');
        (require base_path('database/migrations/2026_12_03_140000_create_user_integrations_table.php'))->up();
        (require base_path('database/migrations/2027_01_14_100000_create_flow_offer_marks_table.php'))->up();
        (require base_path('database/migrations/2027_01_14_100100_add_first_try_to_flow_completions.php'))->up();
        $this->resetOffers();
    }

    protected function tearDown(): void
    {
        foreach (['legislature_type_b_panel_jurisdictions', 'flow_offer_marks', 'routines', 'households', 'household_members', 'web_push_subscriptions', 'currencies'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::dropIfExists('user_integrations');
        Schema::dropIfExists('node_choices');
        $this->dropCivic();
        $this->resetOffers();
        parent::tearDown();
    }

    private function resetOffers(): void
    {
        OfferFacts::reset();
        FlowProgress::reset();
        LessonPractice::reset();
        app(RoleService::class)->flush();
    }

    /** @return array<string, array> the person's offers by flow id, read through the page's own address */
    private function offers(User $user): array
    {
        app(RoleService::class)->flush();
        $this->actingAs($user);

        return collect($this->getJson('/api/flows/offers')->assertOk()->json('offers'))->keyBy('flow')->all();
    }

    public function test_a_role_gained_offers_its_guide_with_the_place_and_one_notice_goes_out(): void
    {
        $ann = $this->person('Ann');
        $sent = [];
        $this->mock(Notifier::class, function (MockInterface $m) use (&$sent) {
            $m->shouldReceive('toPerson')->andReturnUsing(function (...$args) use (&$sent) {
                $sent[] = $args;

                return (string) Str::uuid();
            });
        });
        // The first check keeps the roles and says nothing: a role held before is not news.
        $this->assertArrayNotHasKey('speaker-session', $this->offers($ann));
        $this->assertSame([], $sent);

        // Ann takes a seat and becomes Speaker of Riverton's chamber.
        [, $members, $legislature] = $this->realChamber(['ann' => $ann]);
        DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members['ann']['member']]);

        $offers = $this->offers($ann);
        $this->assertSame('role', $offers['speaker-session']['kind']);
        $this->assertSame('R-10', $offers['speaker-session']['fact']);
        $this->assertSame('Riverton', $offers['speaker-session']['place']);
        $this->assertSame('You became Speaker of the chamber of Riverton.', $offers['speaker-session']['reason_text']);
        $this->assertTrue($offers['speaker-session']['new']);
        $this->assertNull($offers['speaker-session']['start_href'], 'a role alone offers the practice');
        $this->assertSame('/flows/speaker-session?mode=practice', $offers['speaker-session']['practice_href']);

        // One notice for each role gained: the seat (R-09) and the Speaker's chair (R-10). Each names its guide.
        $this->assertCount(2, $sent, json_encode($sent));
        foreach ($sent as $s) {
            $this->assertSame($ann->id, $s[0], 'the notice goes to the person who gained the role');
            $this->assertSame(2, $s[2]);
        }
        $bodies = implode(' | ', array_column($sent, 4));
        $this->assertStringContainsString('You became Speaker of the chamber of Riverton.', $bodies);
        $this->assertStringContainsString('You hold a seat in the chamber of Riverton.', $bodies);

        // Never repeated: the next checks send nothing.
        $this->offers($ann);
        $this->offers($ann);
        $this->assertCount(2, $sent);
        $this->assertNotNull(DB::table('flow_offer_marks')->where('user_id', $ann->id)->where('flow_id', 'speaker-session')->value('notified_at'));

        // The pass for people who are away reaches a person with a notice device, once.
        $bea = $this->person('Bea');
        Schema::create('web_push_subscriptions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
        });
        OfferFacts::reset();
        DB::table('web_push_subscriptions')->insert(['id' => (string) Str::uuid(), 'user_id' => $bea->id]);
        $this->artisan('flows:role-notices')->assertSuccessful();
        $this->assertCount(2, $sent, 'Bea\'s first check keeps her roles');
        $this->assertSame([], $this->reported);
    }

    public function test_open_work_offers_the_act_with_its_subject_and_a_person_without_a_seat_gets_none(): void
    {
        [$vote, $members] = $this->realChamber();
        $offers = $this->offers($members['bo']['user']);
        $this->assertSame('work', $offers['chamber-vote']['kind'], 'open work outranks the seat');
        $this->assertSame('open-vote', $offers['chamber-vote']['fact']);
        $this->assertSame('vote:'.$vote, $offers['chamber-vote']['subject']);
        $this->assertSame('/flows/chamber-vote?subject='.rawurlencode('vote:'.$vote), $offers['chamber-vote']['start_href']);
        $this->assertSame('Riverton', $offers['chamber-vote']['place']);
        $this->assertSame('chamber-vote', array_key_first($offers), 'open work comes first');

        $this->assertArrayNotHasKey('chamber-vote', $this->offers($this->person('Zed')), 'no seat: no chamber guide');
        $this->assertSame([], $this->reported);
    }

    public function test_an_empty_tool_offers_its_guide_until_the_person_uses_the_tool(): void
    {
        $ann = $this->person('Ann');
        $this->assertArrayNotHasKey('make-routine', $this->offers($ann), 'a box without the routines table offers nothing for it');
        $this->routines();
        $offer = $this->offers($ann)['make-routine'];
        $this->assertSame('empty', $offer['kind']);
        $this->assertSame('/flows/make-routine', $offer['start_href']);
        $this->assertSame('You have no routine yet. A routine does several things with one phrase.', $offer['reason_text']);

        DB::table('routines')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'name' => 'Morning', 'steps' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertArrayNotHasKey('make-routine', $this->offers($ann));
        $this->assertSame([], $this->reported);
    }

    public function test_new_once_not_now_for_a_time_and_do_not_show_again_for_good(): void
    {
        $ann = $this->person('Ann');
        $this->routines();
        $this->actingAs($ann);
        $this->assertGreaterThanOrEqual(1, $this->getJson('/api/flows/offers')->assertOk()->json('new'));
        $this->assertTrue($this->offers($ann)['make-routine']['new']);
        $this->postJson('/api/flows/offers/seen', ['flows' => ['make-routine', 'no-such-flow']])->assertOk()->assertJsonPath('marked', 1);
        $this->assertFalse($this->offers($ann)['make-routine']['new'], 'shown once as new');
        $this->assertSame(count(array_filter($this->offers($ann), fn ($o) => $o['new'])), app(FlowOffers::class)->newCount($ann));

        // Not now: hidden for a time, back after it.
        $this->postJson('/api/flows/offers/make-routine/dismiss', ['forever' => false])->assertOk();
        $this->assertArrayNotHasKey('make-routine', $this->offers($ann));
        $this->travel(FlowOffers::SNOOZE_DAYS + 1)->days();
        $this->assertArrayHasKey('make-routine', $this->offers($ann));

        // Do not show again: hidden for good.
        $this->postJson('/api/flows/offers/make-routine/dismiss', ['forever' => true])->assertOk();
        $this->travel(400)->days();
        $this->assertArrayNotHasKey('make-routine', $this->offers($ann));
        $this->postJson('/api/flows/offers/no-such-flow/dismiss')->assertNotFound();

        // A guest has no offers and may mark nothing.
        auth()->logout();
        $this->getJson('/api/flows/offers')->assertOk()->assertJsonPath('offers', [])->assertJsonPath('new', 0);
        $this->postJson('/api/flows/offers/seen', ['flows' => ['make-routine']])->assertUnauthorized();
    }

    public function test_a_finished_guide_is_not_offered_again_in_practice_or_for_real(): void
    {
        $ann = $this->person('Ann');
        $bea = $this->person('Bea');
        $this->routines();
        $this->assertArrayHasKey('make-routine', $this->offers($ann));
        DB::table('flow_completions')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'flow_id' => 'make-routine',
            'flow_version' => 1, 'passed' => true, 'right_count' => 2, 'question_count' => 2, 'finished_at' => now(), 'passed_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
        $this->assertArrayNotHasKey('make-routine', $this->offers($ann), 'practised');

        $this->assertArrayHasKey('make-routine', $this->offers($bea));
        DB::table('flow_runs')->insert(['id' => (string) Str::uuid(), 'flow_id' => 'make-routine', 'flow_version' => 1,
            'holder' => FlowHolder::person($bea)->key, 'user_id' => $bea->id, 'mode' => 'real', 'subject_ref' => '', 'at' => null,
            'answers' => '{}', 'acts' => '{}', 'pass' => 1, 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertArrayNotHasKey('make-routine', $this->offers($bea), 'done for real');
        // The Learn by doing page still lists it: a person who asks gets it.
        $this->assertContains('make-routine', array_column($this->getJson('/api/flows')->json('flows'), 'id'));
    }

    public function test_privacy_one_person_never_reads_another_persons_offers_or_progress_a_household_head_included(): void
    {
        $this->routines();
        [, $members] = $this->realChamber();
        $bo = $members['bo']['user'];
        $head = $this->person('Hal');
        // Hal heads a household that Bo belongs to.
        $this->households();
        $house = (string) Str::uuid();
        DB::table('households')->insert(['id' => $house, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$bo, 'adult']] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $house, 'user_id' => $u->id, 'role' => $role, 'status' => 'active']);
        }
        DB::table('flow_completions')->insert(['id' => (string) Str::uuid(), 'user_id' => $bo->id, 'flow_id' => 'court-hearing',
            'flow_version' => 1, 'passed' => true, 'right_count' => 3, 'question_count' => 4, 'first_right_count' => 2, 'first_question_count' => 4,
            'finished_at' => now(), 'passed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        // Bo's own offers: his open vote. The head's: none of Bo's, and no way to ask for Bo's.
        $this->assertArrayHasKey('chamber-vote', $this->offers($bo));
        $this->actingAs($head);
        app(RoleService::class)->flush();
        $theirs = collect($this->getJson('/api/flows/offers?user='.$bo->id.'&user_id='.$bo->id)->assertOk()->json('offers'))->keyBy('flow');
        $this->assertArrayNotHasKey('chamber-vote', $theirs->all(), 'the head never sees a member\'s civic offer');
        $this->assertArrayNotHasKey('invite-household', $theirs->all(), 'the head has a member: the household guide is not offered');

        // Progress: the head's page holds the head's own rows only.
        $page = $this->get('/learn/flows?user='.$bo->id, ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertFalse($page['progress']['flows']['court-hearing']['practised'], 'the member\'s practice is not the head\'s');
        $this->assertNull($page['progress']['flows']['court-hearing']['first_of']);
        $this->assertNotContains('chamber-vote', array_column($page['offers'], 'flow'));

        // Bo's own page shows his.
        $this->actingAs($bo);
        app(RoleService::class)->flush();
        $mine = $this->get('/learn/flows', ['X-Inertia' => 'true'])->assertOk()->json('props.progress');
        $this->assertTrue($mine['flows']['court-hearing']['practised']);
        $this->assertSame(2, $mine['flows']['court-hearing']['first_right'], 'right the first time: two counts, no answer');
        $this->assertSame(4, $mine['flows']['court-hearing']['first_of']);
        $legislator = collect($mine['paths'])->firstWhere('group', 'legislator');
        $this->assertTrue($legislator['mine'], 'Bo holds a seat: the legislator path is his');
        $this->assertSame(0, $legislator['done']);
        $this->assertSame(count($legislator['flows']), $legislator['of']);
        $this->assertNotNull($legislator['next']);
        $judge = collect($mine['paths'])->firstWhere('group', 'judge');
        $this->assertSame(1, $judge['done']);
        $this->assertSame([], $this->reported);
    }

    public function test_the_first_practice_keeps_its_score_once_as_two_counts(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $def = app(FlowRegistry::class)->get('add-task');
        $runs = app(\App\Services\Flows\FlowRuns::class);
        $row = $runs->row($def, FlowHolder::person($ann), 'practice');
        $runs->finish($row, $def, FlowHolder::person($ann));
        $c = DB::table('flow_completions')->where('user_id', $ann->id)->where('flow_id', 'add-task')->first();
        $this->assertNotNull($c);
        $this->assertSame((int) $c->right_count, (int) $c->first_right_count);
        $this->assertSame((int) $c->question_count, (int) $c->first_question_count);
        // A later finish moves the last score; the first stays.
        DB::table('flow_completions')->where('id', $c->id)->update(['first_right_count' => 7]);
        $runs->finish($runs->restart($runs->fresh($row)), $def, FlowHolder::person($ann));
        $this->assertSame(7, (int) DB::table('flow_completions')->where('id', $c->id)->value('first_right_count'));
        $this->assertSame(['first_question_count', 'first_right_count'], collect(Schema::getColumnListing('flow_completions'))
            ->filter(fn ($c) => str_starts_with($c, 'first_'))->sort()->values()->all(), 'no answer column');
    }

    public function test_the_spoken_list_leads_with_the_offers_and_their_reasons(): void
    {
        [, $members] = $this->realChamber();
        $bo = $members['bo']['user'];
        $this->offers($bo); // the first check keeps Bo's roles
        app(RoleService::class)->flush();
        $speech = app(SpokenFlows::class)->turn($bo, 'What can I practice?')['speech'];
        $title = 'Vote in your chamber';
        $this->assertStringContainsString('1: '.$title.'. A vote is open in the chamber of Riverton, and you have not voted yet.', $speech);
        // A guide not offered keeps its plain line.
        $this->assertMatchesRegularExpression('/\d+: Add a task and hear it back\./', $speech);
    }

    public function test_a_lesson_with_a_practice_part_passes_only_when_that_practice_is_all_right(): void
    {
        $ann = $this->person('Ann');
        (require base_path('database/migrations/2027_01_14_100200_add_practice_flow_to_education_modules.php'))->up();
        LessonPractice::reset();
        $track = (string) Str::uuid();
        DB::table('education_tracks')->insert(['id' => $track, 'key' => 'leg-basics', 'status' => 'live']);
        DB::table('education_modules')->insert(['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'floor', 'status' => 'live', 'practice_flow' => 'chamber-vote']);
        DB::table('education_modules')->insert(['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'plain', 'status' => 'live']);

        $lp = app(LessonPractice::class);
        $this->assertSame('chamber-vote', $lp->flowOf('leg-basics', 'floor'));
        $this->assertNull($lp->flowOf('leg-basics', 'plain'));
        $this->assertFalse($lp->met($ann, 'chamber-vote'));

        $this->mock(GradingService::class, fn (MockInterface $m) => $m->shouldReceive('grade')->andReturn(['passed' => true, 'score_pct' => 100, 'explain' => []]));
        $filed = 0;
        $this->mock(ConstitutionalEngine::class, function (MockInterface $m) use (&$filed) {
            $m->shouldReceive('file')->andReturnUsing(function (string $form) use (&$filed) {
                $filed++;

                return new EngineResult($form, new AuditEntry, ['ok' => true]);
            });
        });
        $this->actingAs($ann);
        // No practice yet: the lesson does not pass, nothing is filed, and the page says where to practise.
        $this->post('/learn/leg-basics/floor/check', ['answers' => ['q1' => 'a']])->assertRedirect()
            ->assertSessionHas('quiz', fn ($q) => $q['passed'] === false && $q['practice_needed'] === true && $q['practice_flow'] === 'chamber-vote');
        $this->assertSame(0, $filed);
        // A practice with a wrong check answer is not enough.
        $c = (string) Str::uuid();
        DB::table('flow_completions')->insert(['id' => $c, 'user_id' => $ann->id, 'flow_id' => 'chamber-vote', 'flow_version' => 1,
            'passed' => true, 'right_count' => 3, 'question_count' => 4, 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse($lp->met($ann, 'chamber-vote'));
        DB::table('flow_completions')->where('id', $c)->update(['right_count' => 4]);
        $this->assertTrue($lp->met($ann, 'chamber-vote'));
        $this->post('/learn/leg-basics/floor/check', ['answers' => ['q1' => 'a']])->assertRedirect()
            ->assertSessionHas('quiz', fn ($q) => $q['passed'] === true && $q['practice_needed'] === false);
        $this->assertSame(1, $filed, 'the completion files as before');
        // A lesson with no practice part is graded as before.
        $this->post('/learn/leg-basics/plain/check', ['answers' => ['q1' => 'a']])->assertRedirect()
            ->assertSessionHas('quiz', fn ($q) => $q['passed'] === true && $q['practice_flow'] === null);
        $this->assertSame(2, $filed);
    }

    public function test_the_court_executive_board_and_bill_guides_are_offered_by_their_rules(): void
    {
        $now = now();
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        $court = (string) Str::uuid();
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        $case = fn (string $status) => tap((string) Str::uuid(), fn ($id) => DB::table('cases')->insert(['id' => $id, 'docket_no' => 'C-'.Str::random(6),
            'judiciary_id' => $court, 'jurisdiction_id' => $place, 'kind' => 'civil', 'title' => 'Case '.$status, 'filed_via_form' => 'F-IND-017',
            'status' => $status, 'created_at' => $now, 'updated_at' => $now]));
        $party = fn (string $caseId, User $u, string $status = 'active') => DB::table('case_parties')->insert(['id' => (string) Str::uuid(),
            'case_id' => $caseId, 'party_role' => 'plaintiff', 'party_type' => 'individual', 'party_user_id' => $u->id, 'status' => $status]);

        // A party to a case with a verdict and an appeal open: the appeal guide, with the case as its subject.
        $ann = $this->person('Ann');
        $decided = $case('decided');
        $party($decided, $ann);
        $offer = $this->offers($ann)['file-appeal'] ?? null;
        $this->assertNotNull($offer, 'a party with a verdict is offered the appeal guide');
        $this->assertSame('work', $offer['kind']);
        $this->assertSame('appealable-case', $offer['fact']);
        $this->assertSame('case:'.$decided, $offer['subject']);
        $this->assertSame('Riverton Court', $offer['place']);
        $this->assertSame('/flows/file-appeal?subject='.rawurlencode('case:'.$decided), $offer['start_href']);
        $this->assertSame('Your case at Riverton Court has a verdict, and an appeal is open now.', $offer['reason_text']);
        // A closed case, a case without a verdict, a party who withdrew: no appeal guide.
        foreach ([['closed', 'active'], ['heard', 'active'], ['sentenced', 'withdrawn']] as [$status, $as]) {
            $u = $this->person('P'.$status);
            $party($case($status), $u, $as);
            $this->assertArrayNotHasKey('file-appeal', $this->offers($u), $status.' / '.$as);
        }

        // A juror with an open summons: the jury guide (R-22). A discharged jury: none.
        $jurors = [];
        foreach (['empaneled' => 'Jo', 'discharged' => 'Kai'] as $juryStatus => $name) {
            $jury = (string) Str::uuid();
            DB::table('juries')->insert(['id' => $jury, 'case_id' => $case('heard'), 'pool_size' => 12, 'eligible_jurisdiction_id' => $place,
                'draw_seed' => 'x', 'status' => $juryStatus]);
            $jurors[$juryStatus] = $this->person($name);
            DB::table('jury_members')->insert(['id' => (string) Str::uuid(), 'jury_id' => $jury, 'user_id' => $jurors[$juryStatus]->id,
                'seat_kind' => 'juror', 'screening_status' => 'summoned', 'created_at' => $now]);
        }
        $this->assertSame('R-22', $this->offers($jurors['empaneled'])['jury-service']['fact'] ?? null);
        $this->assertArrayNotHasKey('jury-service', $this->offers($jurors['discharged']));

        // A seated judge: the verdict guide (R-19), at the court.
        $judge = $this->person('Jude');
        DB::table('judicial_seats')->insert(['id' => (string) Str::uuid(), 'judiciary_id' => $court, 'user_id' => $judge->id, 'seat_number' => 1, 'status' => 'seated',
            'term_starts_on' => $now->toDateString()]);
        $verdict = $this->offers($judge)['judge-verdict'] ?? null;
        $this->assertSame('R-19', $verdict['fact'] ?? null, json_encode($this->reported));
        $this->assertSame('You sit as a judge at Riverton Court. This guide takes you through a verdict.', $verdict['reason_text']);

        // A seated principal of a delegated executive: the order guide (R-14), with the place.
        $exe = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $exe, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1, 'status' => 'delegated',
            'delegated_member_count' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $eve = $this->person('Eve');
        DB::table('executive_members')->insert(['id' => (string) Str::uuid(), 'executive_id' => $exe, 'user_id' => $eve->id, 'role' => 'principal',
            'rank' => 0, 'joined_at' => $now->toDateString(), 'selection' => 'delegated_proportional', 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        $order = $this->offers($eve)['executive-order'] ?? null;
        $this->assertSame('R-14', $order['fact'] ?? null, json_encode($this->reported));
        $this->assertSame('You hold a seat on the executive of Riverton.', $order['reason_text']);
        $this->assertNull($order['start_href'], 'a role alone offers the practice');

        // A seated member of an active election board: the certification guide (R-08), with the place.
        $board = (string) Str::uuid();
        DB::table('election_boards')->insert(['id' => $board, 'jurisdiction_id' => $place, 'is_bootstrap' => false, 'status' => 'active']);
        $cy = $this->person('Cy');
        DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $board, 'user_id' => $cy->id, 'status' => 'seated']);
        $cert = $this->offers($cy)['certify-election'] ?? null;
        $this->assertSame('R-08', $cert['fact'] ?? null, json_encode($this->reported));
        $this->assertSame('You hold a seat on the election board of Riverton.', $cert['reason_text']);

        // A legislator: the bill guide (R-09), beside the chamber guides.
        [, $members] = $this->realChamber();
        $this->assertSame('R-09', $this->offers($members['cy']['user'])['propose-bill']['fact'] ?? null);

        // No rule: the witness guide (no row records a person called as a witness) and the organization guide.
        foreach (['witness-testimony', 'start-organization'] as $id) {
            $this->assertArrayNotHasKey('offer', app(FlowRegistry::class)->get($id), $id);
            foreach ([$ann, $jurors['empaneled'], $judge, $eve, $cy, $members['cy']['user']] as $u) {
                $this->assertArrayNotHasKey($id, $this->offers($u), $id);
            }
        }
        // A person with none of these facts gets none of these guides.
        $none = array_keys($this->offers($this->person('Zed')));
        $this->assertSame([], array_values(array_intersect($none, ['file-appeal', 'jury-service', 'judge-verdict', 'executive-order', 'certify-election', 'propose-bill'])));
        $this->assertSame([], $this->reported);
    }

    public function test_the_linter_checks_the_offer_key_and_a_flow_without_it_is_never_offered(): void
    {
        $v = app(FlowValidator::class);
        $def = app(FlowRegistry::class)->get('speaker-session');
        $this->assertSame([], $v->validate($def, 'speaker-session.json'));
        $bad = $def;
        $bad['offer'] = [['role' => 'Speaker', 'reason' => 'sp_offer_role'], ['work' => 'open-vote', 'reason' => 'no_such_key'], ['empty' => 'garden', 'reason' => 'sp_offer_role', 'when' => 'x']];
        $faults = implode("\n", $v->validate($bad, 'speaker-session.json'));
        $this->assertStringContainsString('offer 1: role is a role id', $faults);
        $this->assertStringContainsString('offer 2 reason: key c_flow_leg.no_such_key is not in the English catalogue', $faults);
        $this->assertStringContainsString('offer 3: empty is one of', $faults);
        $this->assertStringContainsString('offer 3: an offer rule has no key when', $faults);

        // A fixture flow without the key, or with a key this box does not know: no offer, no error.
        $fixture = ['id' => 'fixture-no-offer', 'runs' => 'flow_runs', 'holders' => ['person'], 'modes' => ['real', 'practice'],
            'catalogue' => 'c_flow_leg', 'title' => 'leg_title', 'steps' => []];
        $this->assertSame([], OfferRules::of($fixture));
        $this->assertFalse(FlowOffers::offerable($fixture));
        $this->assertTrue(FlowOffers::offerable($fixture + ['offer' => [['role' => 'R-10', 'reason' => 'sp_offer_role']]]));
        $this->assertSame([], OfferRules::of(['offer' => [['role' => 'R-10', 'reason' => 'x', 'when' => 'later'], 'R-10']]));
        // Every flow file that carries the key: each rule is sound and kept, and the linter finds no offer fault.
        // A flow file without the key is lawful (it is never offered); no list of flow files is kept here.
        foreach (app(FlowRegistry::class)->all() as $id => $d) {
            if (array_key_exists('offer', $d)) {
                $this->assertIsList($d['offer'], $id);
                $this->assertCount(count($d['offer']), OfferRules::of($d), $id.': every rule is sound');
                $this->assertSame([], array_values(array_filter($v->validate($d, $id.'.json'), fn ($m) => str_contains($m, 'offer'))), $id);
            }
        }
    }

    // ------------------------------------------------------------------

    /** The two education tables with the columns the training reads (ruling 2026-12-19). */
    private function lessons(array $flowsByModule, string $track = 'legislature'): void
    {
        Schema::dropIfExists('education_modules');
        Schema::dropIfExists('education_tracks');
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('status');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('key');
            $t->string('status');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->string('practice_flow', 40)->nullable();
            $t->timestampTz('deleted_at')->nullable();
        });
        LessonPractice::reset();
        $id = (string) Str::uuid();
        DB::table('education_tracks')->insert(['id' => $id, 'key' => $track, 'status' => 'live']);
        $n = 0;
        foreach ($flowsByModule as $module => $flow) {
            DB::table('education_modules')->insert(['id' => (string) Str::uuid(), 'track_id' => $id, 'key' => $module, 'status' => 'live',
                'ordering' => $n++, 'practice_flow' => $flow]);
        }
    }

    private function practised(User $user, string $flow, int $right, int $of): void
    {
        DB::table('flow_completions')->where('user_id', $user->id)->where('flow_id', $flow)->delete();
        DB::table('flow_completions')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'flow_id' => $flow, 'flow_version' => 1,
            'passed' => $right === $of, 'right_count' => $right, 'question_count' => $of, 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Ruling 2026-12-19 (flow-practice-training): a wrong answer is asked again until it is right. */
    public function test_a_graded_check_names_the_questions_to_ask_again_and_never_the_right_option(): void
    {
        $step = ['id' => 'check', 'kind' => 'check', 'questions' => [
            ['id' => 'a', 'answer' => 'x', 'options' => [['value' => 'x'], ['value' => 'y']]],
            ['id' => 'b', 'answer' => 'y', 'options' => [['value' => 'x'], ['value' => 'y']]],
        ]];
        $wrong = FlowRuns::grade($step, ['values' => ['a' => 'x', 'b' => 'x']]);
        $this->assertSame(['b'], $wrong['again']);
        $this->assertFalse($wrong['passed']);
        $this->assertSame(['values', 'right', 'of', 'passed', 'again'], array_keys($wrong), 'the right option is not in the answer');
        $right = FlowRuns::grade($step, ['values' => ['a' => 'x', 'b' => 'y']]);
        $this->assertSame([], $right['again']);
        $this->assertTrue($right['passed']);
    }

    /**
     * Ruling 2026-12-19 (flow-practice-training): a finished practice with every check question
     * right completes the lessons that name the flow, through the one completion path: F-EDU-001
     * filed by the person through the engine. A track that names several flows needs each one.
     */
    public function test_a_practice_with_every_answer_right_files_the_training_of_its_track_and_a_track_needs_each_named_flow(): void
    {
        $ann = $this->person('Ann');
        $this->lessons(['floor' => 'chamber-vote', 'bills' => 'propose-bill', 'reading' => null]);
        $filed = [];
        $this->mock(ConstitutionalEngine::class, function (MockInterface $m) use (&$filed, $ann) {
            $m->shouldReceive('file')->andReturnUsing(function (string $form, ?User $actor, array $payload) use (&$filed, $ann) {
                $this->assertSame((string) $ann->id, (string) $actor?->id, 'the person files the completion');
                $filed[] = [$form, $payload];

                return new EngineResult($form, new AuditEntry, ['ok' => true]);
            });
        });
        $start = app(TrainingStart::class);
        $training = app(PracticeTraining::class);
        $this->assertSame(['chamber-vote', 'propose-bill'], $start->open($ann, 'legislature'));
        $this->assertSame('/flows/chamber-vote?mode=practice', $start->href($ann, 'legislature'));

        // One of the two named flows, every answer right: the track still needs the other.
        $this->practised($ann, 'chamber-vote', 4, 4);
        $this->assertSame([], $training->completed($ann, 'chamber-vote'));
        $this->assertSame([], $filed);
        $this->assertSame('/flows/propose-bill?mode=practice', $start->href($ann, 'legislature'));

        // The other flow with one wrong answer is not enough.
        $this->practised($ann, 'propose-bill', 2, 3);
        $this->assertSame([], $training->completed($ann, 'propose-bill'));
        $this->assertSame([], $filed);

        // Asked again until right: now each lesson that names a flow is filed, once, as F-EDU-001.
        $this->practised($ann, 'propose-bill', 3, 3);
        $this->assertSame(['legislature'], $training->completed($ann, 'propose-bill'));
        $this->assertSame([
            ['F-EDU-001', ['track_key' => 'legislature', 'module_key' => 'floor', 'passed' => true, 'score_pct' => 100]],
            ['F-EDU-001', ['track_key' => 'legislature', 'module_key' => 'bills', 'passed' => true, 'score_pct' => 100]],
        ], $filed);
        // With every named flow done the start is the lesson page.
        $this->assertSame('/learn/legislature', $start->href($ann, 'legislature'));
        // A flow no lesson names files nothing.
        $this->practised($ann, 'add-task', 2, 2);
        $this->assertSame([], $training->completed($ann, 'add-task'));
        $this->assertCount(2, $filed);
    }

    /** Ruling 2026-12-19 (flow-office-offer): the refusal of the gate carries the link that starts the training. */
    public function test_the_refusal_of_the_gate_carries_the_link_that_starts_the_training_flow(): void
    {
        $ann = $this->person('Ann');
        $this->lessons(['floor' => 'chamber-vote']);
        try {
            app(TrainingGateService::class)->assertMayAct($ann, 'F-LEG-003');
            $this->fail('An untrained person is refused.');
        } catch (TrainingRequired $e) {
            $this->assertSame('/flows/chamber-vote?mode=practice', $e->lessonHref);
            $this->assertSame('/flows/chamber-vote?mode=practice', $e->trainingRequired()['lesson_href']);
        }
        // A track whose lesson names no flow lands on the lesson page, as before.
        $this->lessons(['floor' => null]);
        try {
            app(TrainingGateService::class)->assertMayAct($ann, 'F-LEG-003');
            $this->fail('An untrained person is refused.');
        } catch (TrainingRequired $e) {
            $this->assertSame('/learn/legislature', $e->lessonHref);
        }
    }

    /**
     * Ruling 2026-12-19 (flow-office-offer): a person who gains an office gets a notice to complete
     * the training, and the pages of the office's tools start the training at once.
     */
    public function test_a_new_office_holder_gets_the_training_notice_and_the_office_page_starts_the_training(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $this->lessons(['floor' => 'chamber-vote']);
        $sent = [];
        $this->mock(Notifier::class, function (MockInterface $m) use (&$sent) {
            $m->shouldReceive('toPerson')->andReturnUsing(function (...$args) use (&$sent) {
                $sent[] = $args;

                return (string) Str::uuid();
            });
        });
        $this->offers($ann);
        $this->assertSame([], $sent, 'the first check keeps the roles and says nothing');
        $this->realChamber(['ann' => $ann]);
        $this->offers($ann);
        $this->assertCount(1, $sent, json_encode($sent));
        $this->assertSame($ann->id, $sent[0][0]);
        $this->assertSame('Complete the training of your new office', $sent[0][3]);
        $this->assertStringContainsString('It starts when you open the tools of the office.', $sent[0][4]);
        $this->assertStringStartsWith('office-training:legislature:', $sent[0][5]);
        // Work row W-0963: the notice carries the address of the training, and says that a tap opens it.
        $this->assertSame(['open' => '/flows/chamber-vote?mode=practice'], $sent[0][6]);
        $this->assertSame('/flows/chamber-vote?mode=practice', app(\App\Services\Education\TrainingStart::class)->href($ann, 'legislature'));
        $this->assertSame($sent[0][6]['open'], Notifier::localPath($sent[0][6]['open']), 'the notifier keeps the address: it is a page of this node');
        $this->assertStringContainsString('Open this notice to start the training.', $sent[0][4]);

        // The office page: the first visit of the untrained member starts the training.
        $visit = function (User $user, \Illuminate\Contracts\Session\Session $session, string $track = 'legislature') {
            app(RoleService::class)->flush();
            $request = \Illuminate\Http\Request::create('/legislature', 'GET');
            $request->setUserResolver(fn () => $user);
            $request->setLaravelSession($session);

            return app(StartOfficeTraining::class)->handle($request, fn () => new \Illuminate\Http\Response('page'), $track);
        };
        $session = app('session')->driver('array');
        $first = $visit($ann, $session);
        $this->assertSame(302, $first->getStatusCode());
        $this->assertStringEndsWith('/flows/chamber-vote?mode=practice', (string) $first->headers->get('Location'));
        // The second visit of the same session opens the page: a role gates acts, never the page.
        $this->assertSame('page', $visit($ann, $session)->getContent());
        // A person with no seat, and an office of another track, pass unchanged.
        $this->assertSame('page', $visit($bo, app('session')->driver('array'))->getContent());
        $this->assertSame('page', $visit($ann, app('session')->driver('array'), 'judiciary')->getContent());
        // A trained member passes: the completion is the accepted F-EDU-001 entry.
        app(\App\Services\AuditService::class)->append('education', 'education.training_completed',
            ['track_key' => 'legislature', 'module_key' => 'floor', 'passed' => true], 'F-EDU-001', (string) $ann->id);
        $this->assertSame('page', $visit($ann, app('session')->driver('array'))->getContent());
    }

    /**
     * Work row W-0963: the page where a governor files rules and reports (/departments/{department}/reporting) starts
     * the training of an untrained governor, and the notice of the new seat carries the address of the training.
     */
    public function test_the_governors_tools_page_starts_the_training_of_an_untrained_governor(): void
    {
        $gia = $this->person('Gia');
        $bo = $this->person('Bo');
        $this->lessons(['board' => 'department-report'], 'board_of_governors');
        $sent = [];
        $this->mock(Notifier::class, function (MockInterface $m) use (&$sent) {
            $m->shouldReceive('toPerson')->andReturnUsing(function (...$args) use (&$sent) {
                $sent[] = $args;

                return (string) Str::uuid();
            });
        });
        $this->offers($gia);
        // Gia takes a seat on the board of a department.
        $department = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'departments', 'boardable_id' => $department, 'owner_seats' => 3,
            'worker_seats' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $board, 'seat_class' => 'governor', 'seat_no' => 1,
            'holder_user_id' => $gia->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        app(RoleService::class)->flush();
        $this->assertContains('R-18', app(RoleService::class)->rolesFor($gia));
        $this->offers($gia);
        $this->assertCount(1, $sent, json_encode($sent));
        $this->assertStringStartsWith('office-training:board_of_governors:', $sent[0][5]);
        $this->assertSame(['open' => '/flows/department-report?mode=practice'], $sent[0][6]);

        // The route of the page carries the start of the training for the governors' track.
        $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName('departments.reporting');
        $this->assertSame('departments/{department}/reporting', $route->uri());
        $this->assertContains('office.training:board_of_governors', $route->gatherMiddleware());
        $this->assertContains('auth', $route->excludedMiddleware(), 'the page stays a public read');

        $visit = function (?User $user, \Illuminate\Contracts\Session\Session $session) use ($department) {
            app(RoleService::class)->flush();
            $request = \Illuminate\Http\Request::create('/departments/'.$department.'/reporting', 'GET');
            $request->setUserResolver(fn () => $user);
            $request->setLaravelSession($session);

            return app(StartOfficeTraining::class)->handle($request, fn () => new \Illuminate\Http\Response('page'), 'board_of_governors');
        };
        $session = app('session')->driver('array');
        $first = $visit($gia, $session);
        $this->assertSame(302, $first->getStatusCode());
        $this->assertStringEndsWith('/flows/department-report?mode=practice', (string) $first->headers->get('Location'));
        // The second visit of the session opens the page. A person with no seat and a visitor read the page.
        $this->assertSame('page', $visit($gia, $session)->getContent());
        $this->assertSame('page', $visit($bo, app('session')->driver('array'))->getContent());
        $this->assertSame('page', $visit(null, app('session')->driver('array'))->getContent());
        // A trained governor passes.
        app(\App\Services\AuditService::class)->append('education', 'education.training_completed',
            ['track_key' => 'board_of_governors', 'module_key' => 'board', 'passed' => true], 'F-EDU-001', (string) $gia->id);
        $this->assertSame('page', $visit($gia, app('session')->driver('array'))->getContent());
    }


    private function routines(): void
    {
        Schema::create('routines', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('name', 80);
            $t->text('steps');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        OfferFacts::reset();
    }

    private function households(): void
    {
        Schema::create('households', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name', 120);
            $t->uuid('created_by');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('household_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('household_id');
            $t->uuid('user_id');
            $t->string('role', 8)->default('adult');
            $t->string('status', 8)->default('invited');
            $t->timestampsTz();
        });
        OfferFacts::reset();
    }

    /**
     * One open floor vote in Riverton's chamber of five seated members (as FlowLaunchTest makes it).
     *
     * @param  array<string, User>  $people  people to seat by name in place of new ones
     * @return array{0: string, 1: array<string, array{user: User, member: string}>, 2: string}
     */
    private function realChamber(array $people = []): array
    {
        $now = now();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $members = [];
        foreach (['ann', 'bo', 'cy', 'di', 'eve'] as $i => $name) {
            $user = $people[$name] ?? $this->person(ucfirst($name));
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
            $members[$name] = ['user' => $user, 'member' => $id];
        }
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1, 'status' => 'open',
            'opened_at' => $now, 'serving_at_open' => 5, 'quorum_required' => 3, 'agenda' => '[]']);
        foreach ($members as $m) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $m['member'], 'status' => 'present']);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $members['ann']['member'],
            'title' => 'Clean Water Act', 'act_type' => 'ordinary', 'scale' => json_encode([$place]), 'status' => 'introduced']);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Water is kept clean.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->moveToFloor(Bill::query()->findOrFail($bill), LegislatureSession::query()->findOrFail($session),
            LegislatureMember::query()->findOrFail($members['ann']['member']));
        app(RoleService::class)->flush();

        return [strtolower((string) $vote->id), $members, $legislature];
    }
}
