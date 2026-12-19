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
use App\Services\Flows\FlowHolder;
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
        (require base_path('database/migrations/2027_01_14_100000_create_flow_offer_marks_table.php'))->up();
        (require base_path('database/migrations/2027_01_14_100100_add_first_try_to_flow_completions.php'))->up();
        $this->resetOffers();
    }

    protected function tearDown(): void
    {
        foreach (['legislature_type_b_panel_jurisdictions', 'flow_offer_marks', 'routines', 'households', 'household_members', 'web_push_subscriptions', 'currencies'] as $t) {
            Schema::dropIfExists($t);
        }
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
        Schema::table('education_modules', fn ($t) => $t->string('key')->nullable());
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
