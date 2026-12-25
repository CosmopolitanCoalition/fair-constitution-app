<?php

namespace Tests\Feature\Flows;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\BoardChairElection;
use App\Http\Middleware\AuthenticateApiKey;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenCarry;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenRoom;
use App\Services\Flows\Spoken\SpokenSatellite;
use App\Services\Flows\Spoken\SpokenScreens;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\Feature\Flows\Concerns\SpokenWalk;
use Tests\TestCase;

/**
 * Lane F29-W1: the guided flows by voice (app/Services/Flows/Spoken).
 *
 *   - the spoken answers: a number, a name, first words; an answer that fits nothing or two things
 *     is never a guess;
 *   - the words that open a flow, and a list of guides is answered by number;
 *   - add-task and chamber-vote in practice, walked to the end by text answers: the words said are
 *     the words of the catalogue the page shows, the answers go through the same owners as the page
 *     (FlowRuns, FlowActs), an act runs only after a spoken yes, and nothing is saved;
 *   - ranked-ballot in practice: the spoken ranking contract ("say the names in your order", read
 *     back, yes), and the SECRECY of the order: no part of it is in the run, in any table, in the
 *     cache, in a log line, or readable in the token of the voice loop;
 *   - one run, one position: a run moved on a screen is taken up by voice, a run moved by voice is
 *     what the page reads, and a step that needs a screen says so and opens the flow there;
 *   - real mode (rulings of 2026-12-19): an act is read back, and only a clear yes to that read-back
 *     does it, by voice alone; "next", "okay", a no, a late yes and a yes with no read-back do
 *     nothing; the card on the person's screen still does it when approved there;
 *   - the linter asks every own step for its spoken form;
 *   - the address of the voice loop (POST /api/v1/assistant/flows) and the names of the guides
 *     it reads (GET /api/v1/assistant/flows);
 *   - EVERY practice flow walked by voice with the answers of its proof walks (Concerns\SpokenWalk):
 *     each one finishes by voice, or stops at a step that needs a screen and opens it there. The
 *     home flows are walked the same way in FlowHomeTest, on their own tables.
 *
 * Lane F29-W4:
 *   - the spoken words come from ONE source (SpokenLexicon, keys spoken_words_* of c_flow), and the
 *     room voice loop's fixture is what the node serves for English;
 *   - a language with its own words is honoured (a tiny made-up language "xx"), with its own option
 *     labels; a language with no list reads English control words and digits;
 *   - an act needs a clear yes of the closed list; "okay" or a sound is asked again;
 *   - a satellite runs a flow by voice: the node writes the words down, runs the flow turn, and the
 *     ranking of a ballot is kept nowhere on that path either; a step that needs a screen opens the
 *     screen in the satellite's room, never a screen elsewhere.
 *
 * Runs on the sqlite fixture connection, on the fixture of the practice proof (every practice flow
 * of the box with its sample world). The F-ORG-010 handler is a stub, as there.
 */
class SpokenFlowsTest extends TestCase
{
    use CivicFlowFixture;
    use SpokenWalk;

    /** Work row W-1028: the tables of the meeting-transcript migration, as TourGateFlowsTest makes them. */
    private const TRANSCRIPT_TABLES = ['meeting_caption_choices', 'meeting_transcript_translations', 'meeting_transcript_chunks', 'meeting_transcript_segments', 'meeting_transcripts'];

    private ?string $carry = null;

    private User $ann;

    /** Every log line written during the test. */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Work row W-1085: the practice of become-resident waits here. The default confirms a declared home at once, and
        // that confirmation reads the places above with PostgreSQL only (BecomeResidentLiveTest proves it on a box).
        config(['cga.residency_verification' => 'owner']);
        Schema::dropIfExists('personal_tasks');
        Schema::dropIfExists('assistant_approvals');
        $this->bootCivic([
            'legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions', 'chamber_votes', 'chamber_vote_tallies', 'vote_casts',
            'matrix_identities', // work rows W-0889, W-0891: the floor of a sitting and of a court room
            'cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts',
            'election_races', 'ballot_envelopes', 'ballots', 'legislature_district_jurisdictions',
            // The citizen and legislature flows walked by voice (as FlowPracticeProofTest boots them).
            'constitutional_settings', 'clock_timers', 'committee_meetings', 'committee_reports', 'petitions', 'petition_signatures',
            // Lane GF6-B: the executive, election board, organization and bill flows.
            'laws', 'law_versions', 'executive_orders', 'departments', 'emergency_powers', 'tabulations', 'tabulation_rounds', 'race_results',
            'election_audits', 'election_certifications', 'vacancies', 'legislature_district_maps', 'legislature_districts',
            'org_ownership_stakes', 'org_contracts', 'org_document_packages', 'referendum_questions',
            // Work row W-0875: the public hall of speak-in-hall.
            'social_spaces', 'social_subforums', 'social_threads', 'social_posts', 'social_profiles',
        ], foreignKeys: true);
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        \Tests\Feature\Flows\Concerns\ExoFlowSupport::pgLocks(); // lane GF6-B: the order number lock on sqlite
        Schema::create('personal_tasks', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->uuid('project_id')->nullable();
            $t->string('title');
            $t->string('status')->default('open');
            $t->integer('priority')->default(3);
            $t->timestampTz('due_at')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_09_120000_create_assistant_approvals_table.php'))->up();
        (require base_path('database/migrations/2026_12_13_130000_assistant_approvals_carry_a_tool.php'))->up();
        (require base_path('database/migrations/2026_12_23_160000_assistant_approvals_carry_a_seal.php'))->up();
        // Work row W-1028: the meeting-transcript guide has a practice mode; its act reads the caption table.
        foreach (self::TRANSCRIPT_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2027_01_17_100000_create_meeting_transcripts_tables.php'))->up();
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        $this->app->instance(BoardChairElection::class, new class implements FormHandler
        {
            public function module(): string
            {
                return 'organizations';
            }

            public function event(): string
            {
                return 'board.chair.participation';
            }

            public function requiredRoles(): array
            {
                return ['R-01'];
            }

            public function systemOnly(): bool
            {
                return false;
            }

            public function handle(?User $actor, array $payload): array
            {
                return ['action' => $payload['action'] ?? null];
            }
        });
        Cache::flush();
        $this->ann = $this->person('Ann');
        $this->publishTraining('F-LEG-004');
        $this->carry = null;
        $this->logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = $e->level.' '.$e->message.' '.json_encode($e->context);
        });
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        Schema::dropIfExists('personal_tasks');
        Schema::dropIfExists('assistant_approvals');
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        foreach (self::TRANSCRIPT_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $this->dropCivic();
        parent::tearDown();
    }

    /** One spoken turn of Ann, with the token of the turn before, as the voice loop sends it. */
    private function hear(string $words): array
    {
        $out = app(SpokenFlows::class)->turn($this->ann, $words, $this->carry);
        $this->carry = $out['carry'];
        $this->assertSame([], $this->reported, $words.': '.json_encode($this->reported));

        return $out;
    }

    /** Says the words and checks the step the run is on after them. */
    private function on(string $words, ?string $step, string $wants = ''): array
    {
        $out = $this->hear($words);
        $this->assertSame('flow', $out['mode'], $words);
        $this->assertSame($step, $out['step'], $words.' -> '.$out['speech']);
        if ($wants !== '') {
            $this->assertSame($wants, $out['wants'], $words.' -> '.$out['speech']);
        }
        $this->assertNotSame('', $out['speech'], $words);
        $this->assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/', $out['speech'], 'no unfilled name: '.$out['speech']);
        $this->assertDoesNotMatchRegularExpression('/\b(spoken|rb|bc|leg|add_task|practice|check|act|count)_[a-z_]+/', $out['speech'], 'no raw key: '.$out['speech']);

        return $out;
    }

    private function t(string $catalogue, string $key, array $args = []): string
    {
        $text = app(SpokenWords::class)->t(['catalogue' => $catalogue], $key, $args);
        $this->assertNotSame('', $text, $catalogue.'.'.$key);

        return $text;
    }

    private function flowRun(string $flow, string $mode = 'practice'): ?object
    {
        return DB::table('flow_runs')->where('flow_id', $flow)->where('mode', $mode)->first();
    }

    private function answersOf(string $flow, string $mode = 'practice'): array
    {
        return json_decode((string) $this->flowRun($flow, $mode)->answers, true) ?: [];
    }

    /** True when the run holds an act record of this pass. */
    private function acted(string $flow, string $mode = 'practice'): bool
    {
        return str_contains((string) $this->flowRun($flow, $mode)->acts, '"status"');
    }

    // ------------------------------------------------------------------ the spoken answers

    public function test_a_spoken_answer_is_read_by_number_name_or_first_words_and_is_never_a_guess(): void
    {
        $labels = ['Yes', 'No', 'Abstain'];
        $values = ['yes', 'no', 'abstain'];
        foreach (['two' => 1, '2' => 1, 'the second one' => 1, 'number two.' => 1, 'option 3' => 2, 'to' => 1, 'the last one' => 2,
            'Abstain.' => 2, 'I abstain' => 2, 'yeah' => 0, 'nope' => 1, 'No.' => 1] as $said => $want) {
            $this->assertSame(['one', [$want]], SpokenAnswers::option((string) $said, $labels, $values), (string) $said);
        }
        foreach (['four', 'maybe', 'blue', '', 'not yes', '0'] as $said) {
            $this->assertSame('none', SpokenAnswers::option($said, $labels, $values)[0], $said);
        }
        // First words, then words only one label holds. Words of two labels are asked again.
        $long = ['All members are present', 'Too few members are present'];
        $this->assertSame(['one', [0]], SpokenAnswers::option('all members', $long));
        $this->assertSame(['one', [1]], SpokenAnswers::option('too few', $long));
        $this->assertSame(['one', [1]], SpokenAnswers::option('the one with too few', $long));
        $this->assertSame('many', SpokenAnswers::option('members are present', $long)[0]);
        $this->assertSame('many', SpokenAnswers::option('all or few', $long)[0]);
        $this->assertSame(['one', [0, 2]], SpokenAnswers::options('yes and abstain', $labels, $values));
        $this->assertSame('none', SpokenAnswers::options('yes and maybe', $labels, $values)[0]);

        $this->assertSame('next', SpokenAnswers::control('Next.'));
        $this->assertSame('back', SpokenAnswers::control('go back please'));
        $this->assertSame('repeat', SpokenAnswers::control('Say that again'));
        $this->assertSame('stop', SpokenAnswers::control('stop'));
        $this->assertSame('screen', SpokenAnswers::control('show me'));
        $this->assertNull(SpokenAnswers::control('buy milk next week'));
        $this->assertTrue(SpokenAnswers::yesNo('Yes.'));
        $this->assertFalse(SpokenAnswers::yesNo('no thanks'));
        $this->assertNull(SpokenAnswers::yesNo('next'), 'next is never a yes');
        $this->assertNull(SpokenAnswers::yesNo('yes but not today'));
        $this->assertSame('none', SpokenAnswers::option('yes but not today', $labels, $values)[0], 'a label with other words after it is not taken');

        // A time of day, as HH:MM. A time with no am or pm is on the 24 hour clock.
        foreach (['seven thirty' => '07:30', '7:30' => '07:30', '7:30 pm' => '19:30', 'Seven thirty p.m.' => '19:30', '18:30' => '18:30', '9 am' => '09:00',
            '9am' => '09:00', 'nine in the morning' => '09:00', 'six in the evening' => '18:00', 'half past seven' => '07:30', 'quarter past six pm' => '18:15',
            'a quarter to eight' => '07:45', 'quarter to one pm' => '12:45', 'ten to nine' => '08:50', 'twenty one fifteen' => '21:15', 'seven oh five' => '07:05',
            'noon' => '12:00', 'midnight' => '00:00', 'at 7 oclock' => '07:00', "seven o'clock in the evening" => '19:00', '1930' => '19:30', 'twelve am' => '00:00'] as $said => $want) {
            $this->assertSame($want, SpokenAnswers::time((string) $said), (string) $said);
        }
        foreach (['', 'later', 'twenty five hundred', '25:00', '7:61', 'thirteen pm', 'half to seven', 'sometime tomorrow'] as $said) {
            $this->assertNull(SpokenAnswers::time($said), $said);
        }

        // A spoken order of names.
        $names = ['Sample candidate A', 'Sample candidate B', 'Sample candidate C'];
        $this->assertSame([1, 0], SpokenAnswers::names('Sample candidate B, then sample candidate A.', $names)['order']);
        $this->assertSame([2, 0, 1], SpokenAnswers::names('C then A then B', $names)['order']);
        $this->assertSame([1, 0], SpokenAnswers::names('bee and then a', $names)['order']);
        $this->assertSame([2, 1], SpokenAnswers::names('my order is three, two', $names)['order']);
        $people = ['Zarah Okafor', 'Bram Okafor', 'Li Wei'];
        $this->assertSame([1, 2, 0], SpokenAnswers::names('First Bram, then Li Wei, last Zarah Okafor', $people)['order']);
        $this->assertSame(['okafor'], SpokenAnswers::names('Okafor then Li', $people)['two'], 'a word of two names is asked again');
        $this->assertSame(['milo'], SpokenAnswers::names('Bram then Milo', $people)['unknown'], 'a name that is not on the list is asked again');
        $this->assertSame([1], SpokenAnswers::names('Bram then Bram', $people)['twice']);
    }

    public function test_the_words_that_open_a_flow_and_a_list_answered_by_number(): void
    {
        $this->assertSame(['kind' => 'start', 'name' => 'a chamber vote', 'mode' => 'practice'], SpokenIntents::parse('Practice a chamber vote.'));
        $this->assertSame(['kind' => 'start', 'name' => 'vote', 'mode' => 'practice'], SpokenIntents::parse('Teach me to vote'));
        $this->assertSame(['kind' => 'start', 'name' => 'hearing', 'mode' => 'real'], SpokenIntents::parse('Start the hearing guide'));
        $this->assertSame(['kind' => 'list'], SpokenIntents::parse('What can I practice?'));
        $this->assertSame(['kind' => 'resume'], SpokenIntents::parse('Continue the guide.'));
        $this->assertNull(SpokenIntents::parse('turn on the kitchen lights'));
        $this->assertNull(SpokenIntents::parse('next'));

        $flows = app(SpokenFlows::class)->spokenFlows();
        $words = app(SpokenWords::class);
        $this->assertSame(['add-person', 'add-task', 'advocate-first-case', 'back-up-box', 'become-resident', 'bluetooth-speaker', 'board-chair-vote', 'board-election', 'board-meeting-chair', 'board-meeting-member', 'box-certificates', 'bring-posts', 'budget-act', 'calendar-event', 'certify-election', 'chamber-vote', 'chat-bridges', 'close-box', 'committee-meeting', 'committee-preferences', 'connect-account', 'court-hearing', 'department-governors', 'department-report', 'discord-roles', 'discord-rooms', 'emergency-powers', 'endorse-candidate', 'executive-order', 'file-appeal', 'file-case', 'first-broadcast', 'first-live-room', 'first-start', 'home-names', 'invite-household', 'issue-trade-shares', 'join-mesh', 'join-organization', 'judge-challenge', 'judge-verdict', 'jury-service', 'leave-mesh', 'link-outside-chat', 'make-agreement', 'make-assistant', 'make-routine', 'manage-domain', 'map-data', 'map-presence', 'meeting-transcript', 'mesh-status', 'move-site', 'nominate-judge', 'open-accounts', 'open-profile', 'organization-meeting', 'own-device', 'own-domain', 'own-mail', 'pair-screen', 'phone-assistant', 'private-network', 'promote-post', 'propose-bill', 'ranked-ballot', 'reach-box', 'schedule-election', 'second-account', 'set-up-bundle', 'sign-document', 'sign-petition', 'signing-program', 'site-search', 'sitting-clerk', 'sitting-member', 'speak-in-hall', 'speaker-session', 'stand-for-office', 'start-organization', 'start-petition', 'take-payments', 'toolkit-printing', 'union-vote', 'voice-setup', 'vote-referendum', 'witness-testimony', 'work-list', 'worker-representation'], array_keys($flows));
        $this->assertSame(['one', ['chamber-vote']], SpokenIntents::resolve('a chamber vote', $flows, $words));
        $this->assertSame(['one', [14]], SpokenAnswers::option('fifteen', array_fill(0, 15, 'x')), 'a list of fifteen guides is answered by number');
        $this->assertSame(['one', ['ranked-ballot']], SpokenIntents::resolve('vote', $flows, $words));
        $this->assertSame(['one', ['court-hearing']], SpokenIntents::resolve('hearing', $flows, $words));
        $this->assertSame(['one', ['add-task']], SpokenIntents::resolve('add a task', $flows, $words));
        $this->assertSame(['one', ['add-task']], SpokenIntents::resolve('adding tasks', $flows, $words));
        $this->assertSame(['one', ['board-chair-vote']], SpokenIntents::resolve('the board chair vote', $flows, $words));
        $this->assertSame('none', SpokenIntents::resolve('the piano piece', $flows, $words)[0]);
        // Every flow is named by natural words: its spoken_names.
        foreach (['a committee meeting' => 'committee-meeting', 'sign a petition' => 'sign-petition', 'make a routine' => 'make-routine', 'pair a screen' => 'pair-screen',
            'become a resident' => 'become-resident', 'stand for office' => 'stand-for-office', 'run for office' => 'stand-for-office', 'the speaker session' => 'speaker-session',
            'add a calendar event' => 'calendar-event', 'make a task list' => 'work-list', 'make an assistant' => 'make-assistant', 'invite someone to my household' => 'invite-household', 'be an advocate' => 'advocate-first-case'] as $name => $id) {
            $this->assertSame(['one', [$id]], SpokenIntents::resolve($name, $flows, $words), $name);
        }
        foreach ($flows as $id => $def) {
            foreach ($def['spoken_names'] ?? [] as $name) {
                $this->assertSame(['one', [$id]], SpokenIntents::resolve($name, $flows, $words), $id.': '.$name.' names one flow');
            }
        }
        // The words people say for them.
        $this->assertSame(['kind' => 'start', 'name' => 'a committee meeting', 'mode' => 'practice'], SpokenIntents::parse('Practice a committee meeting.'));
        $this->assertSame(['kind' => 'start', 'name' => 'sign a petition', 'mode' => 'practice'], SpokenIntents::parse('Teach me to sign a petition'));
        $this->assertSame(['kind' => 'start', 'name' => 'make a routine', 'mode' => 'practice', 'loose' => true], SpokenIntents::parse('Help me make a routine.'));
        $this->assertSame(['kind' => 'start', 'name' => 'pair a screen', 'mode' => 'practice', 'loose' => true], SpokenIntents::parse('How do I pair a screen?'));
        // Loose words open a guide only by a whole name. Else they are for the assistant.
        $this->assertSame(['one', ['pair-screen']], SpokenIntents::resolve('pair a screen', $flows, $words, true));
        $this->assertSame('none', SpokenIntents::resolve('with my calendar', $flows, $words, true)[0]);
        $this->assertSame('pass', $this->hear('help me with my calendar')['mode']);
        $this->assertSame('pass', $this->hear('how do I get to the station')['mode']);
        $this->assertSame(0, DB::table('flow_runs')->count());
        $routine = $this->on('How do I make a routine?', 'what', 'next');
        $this->assertSame('make-routine', $routine['flow']);
        $this->on('stop', null);
        DB::table('flow_runs')->delete();

        // Words that are not the name of a guide go to the assistant.
        $this->assertSame('pass', $this->hear('practice the piano piece')['mode']);
        $this->assertSame('pass', $this->hear('what time is it')['mode']);
        $this->assertSame('pass', $this->hear('next')['mode'], 'no flow is open: next is not for a flow');
        $this->assertSame(0, DB::table('flow_runs')->count());

        // The list, then a pick by number. A wrong number is asked again.
        $list = $this->on('What can I practice?', null, 'option');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_list'), $list['speech']);
        $this->assertStringContainsString('16: '.$this->t('c_flow_civic_a', 'leg_title'), $list['speech']);
        $this->assertTrue($list['follow']);
        $again = $this->on((string) (count($flows) + 1), null, 'option'); // a number past the last guide
        $this->assertStringContainsString($this->t('c_flow', 'spoken_again_option'), $again['speech']);
        $this->assertSame(0, DB::table('flow_runs')->count(), 'nothing started on an answer that fits nothing');
        $started = $this->on('sixteen', 'floor'); // add-person, bring-posts (W-1114), back-up-box, bluetooth-speaker (lane display), board-election, the two board meeting guides (W-0892), box-certificates (wave Q) and budget-act come before it
        $this->assertSame('chamber-vote', $started['flow']);
        $this->assertSame('practice', $this->flowRun('chamber-vote')->mode);
    }

    // ------------------------------------------------------------------ add-task, practice

    public function test_add_task_in_practice_is_walked_to_the_end_by_voice(): void
    {
        $before = $this->everything();
        $head = $this->chainHead();
        $start = $this->on('Practice adding a task.', 'title', 'text');
        $this->assertTrue($start['follow'] && $start['active']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_start_practice', ['title' => 'Add a task and hear it back']), $start['speech']);
        $def = app(FlowRegistry::class)->get('add-task');
        $say = fn (string $step) => $this->t('c_flow', collect($def['steps'])->firstWhere('id', $step)['say']);
        $this->assertStringContainsString($say('title'), $start['speech'], 'the caption of the page is what is said');

        // "Next" with no title is refused by the rule of the page. A repeat says the step again.
        $this->assertStringContainsString($this->t('c_flow', 'spoken_needed'), $this->on('next', 'title')['speech']);
        $this->assertStringContainsString($say('title'), $this->on('repeat', 'title')['speech']);

        $day = $this->on('Buy milk.', 'day', 'option');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_have', ['text' => 'Buy milk']), $day['speech']);
        $this->assertStringContainsString('1: No day. 2: Yes, a day.', $day['speech']);
        $this->assertSame(['title' => 'Buy milk'], $this->answersOf('add-task')['title']);

        // An answer that fits nothing changes nothing and is asked again with the options.
        $unsure = $this->on('maybe later', 'day', 'option');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_again_option'), $unsure['speech']);
        $this->assertArrayNotHasKey('day', $this->answersOf('add-task'));

        $which = $this->on('Yes.', 'which-day', 'option');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_chose', ['label' => 'Yes, a day']), $which['speech']);
        // Back follows the branch; the answer is still there, and next goes on with it.
        $this->on('go back', 'day');
        $this->on('next', 'which-day');
        $file = $this->on('the second one', 'file', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_have', ['text' => 'Buy milk, Tomorrow']), $file['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_confirm_act', ['label' => 'Save the task']), $file['speech']);

        // "Next" is never a yes to an act. A no does nothing.
        $this->on('next', 'file', 'yes');
        $no = $this->on('no', 'file', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_not_done'), $no['speech']);
        $this->assertFalse($this->acted('add-task'));

        $this->on('yes', 'heard', 'next');
        $this->assertStringContainsString('"status":"accepted"', (string) $this->flowRun('add-task')->acts);
        $this->assertSame(0, DB::table('personal_tasks')->count(), 'a practice saves no task');

        $check = $this->on('next', 'check', 'option');
        $this->assertStringContainsString('Question 1 of 2.', $check['speech']);
        $this->assertStringContainsString("1: On your own list. 2: On everyone's list.", $check['speech']);
        $q2 = $this->on('on my own list', 'check', 'option');
        $this->assertStringContainsString('Question 2 of 2.', $q2['speech']);
        // "Nothing" is an option of this question. It is not read as "skip".
        $done = $this->on('Nothing.', null);
        $this->assertStringContainsString($this->t('c_flow', 'check_score', ['right' => 2, 'of' => 2]), $done['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'practice_completed_pass'), $done['speech']);
        $this->assertFalse($done['follow']);
        $this->assertFalse($done['active']);
        $this->assertNull($done['carry']);
        $this->assertTrue($done['finished']);

        $this->assertNotNull($this->flowRun('add-task')->finished_at);
        $this->assertSame(1, DB::table('flow_completions')->where('user_id', $this->ann->id)->where('flow_id', 'add-task')->where('passed', true)->count());
        $this->assertSame($before, $this->everything(), 'the practice left no row beside its run and its completion');
        $this->assertSame($head, $this->chainHead());

        // The same practice again starts a new pass from the first step. Stop keeps the place.
        $this->on('practice add a task', 'title', 'text');
        $this->assertSame(2, (int) $this->flowRun('add-task')->pass);
        $stopped = $this->on('stop', null);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_stopped'), $stopped['speech']);
        $this->assertFalse($stopped['follow']);
        $this->assertNull($this->flowRun('add-task')->finished_at);
    }

    // ------------------------------------------------------------------ chamber-vote, practice

    public function test_chamber_vote_in_practice_is_walked_to_the_end_by_voice(): void
    {
        $before = $this->everything();
        $head = $this->chainHead();
        $floor = $this->on('Practice a chamber vote.', 'floor', 'next');
        $this->assertStringContainsString('Vote in your chamber', $floor['speech']);
        // The words of the read service are said, as the page shows them: more than the caption and "say next".
        $def = app(FlowRegistry::class)->get('chamber-vote');
        $caption = $this->t('c_flow_civic_a', collect($def['steps'])->firstWhere('id', 'floor')['say']);
        $fixed = mb_strlen($caption.$this->t('c_flow', 'spoken_next').$this->t('c_flow', 'spoken_start_practice', ['title' => 'Vote in your chamber']));
        $this->assertGreaterThan($fixed + 40, mb_strlen($floor['speech']), $floor['speech']);
        $this->assertStringNotContainsString($this->t('c_flow', 'spoken_read_failed'), $floor['speech']);

        $this->on('next', 'quorum', 'next');
        $this->on('Next.', 'threshold', 'next');
        // Ruling flow-founding-text (2026-12-19): "why" reads the source note of the step. The setting
        // is off by default: the step then has no source note. The run stays on its step.
        $this->assertFalse((bool) config('flows.founding_citations'), 'the setting is off by default');
        $none = $this->on('Why?', 'threshold', 'next');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_why_none'), $none['speech']);
        $this->assertStringNotContainsString('Founding text', $none['speech']);
        config(['flows.founding_citations' => true]);
        $said = $this->on('why is that', 'threshold', 'next');
        $this->assertStringContainsString($this->t('c_flow_civic_a', 'src_threshold').' Founding text, Article II, Section 2: Legislatures: Basic Duties. '
            .$this->t('c_flow', 'cite_advisory'), $said['speech']);
        config(['flows.founding_citations' => false]);
        $branch = $this->on('next', 'branch', 'option');
        $this->assertStringContainsString('1: All members vote. 2: Too few members vote.', $branch['speech']);
        $two = $this->on('members vote', 'branch', 'option');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_again_two'), $two['speech'], 'words of two options are asked again');
        $this->assertArrayNotHasKey('branch', $this->answersOf('chamber-vote'));
        $this->on('all members vote', 'value', 'option');
        $why = $this->on('Yes.', 'why', 'text');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_chose', ['label' => 'Yes']), $why['speech']);
        $cast = $this->on('skip', 'cast', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_confirm_act', ['label' => 'Cast my vote']), $cast['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_have', ['text' => 'Yes']), $cast['speech'], 'the choice is said by its label before the act');
        $this->assertFalse($this->acted('chamber-vote'));

        $result = $this->on('yes', 'result', 'next');
        $this->assertStringContainsString('Practice:', $result['speech']);
        $this->assertStringContainsString('"status":"accepted"', (string) $this->flowRun('chamber-vote')->acts);
        $this->assertSame(0, DB::table('vote_casts')->count(), 'a practice vote is not kept');

        $q = $this->on('next', 'check', 'option');
        $this->assertStringContainsString('Question 1 of 4.', $q['speech']);
        $this->on('one', 'check', 'option');
        $this->on('2', 'check', 'option');
        $this->on('The vote fails on quorum.', 'check', 'option');
        $done = $this->on('when both chambers pass it', null);
        $this->assertStringContainsString($this->t('c_flow', 'check_score', ['right' => 4, 'of' => 4]), $done['speech']);
        $this->assertTrue($done['finished']);
        $this->assertSame(1, DB::table('flow_completions')->where('flow_id', 'chamber-vote')->where('passed', true)->count());
        $this->assertSame($before, $this->everything());
        $this->assertSame($head, $this->chainHead());
    }

    // ------------------------------------------------------------------ ranked-ballot, practice: the ranking contract and its secrecy

    public function test_the_ranked_ballot_in_practice_takes_a_spoken_order_and_keeps_no_part_of_it(): void
    {
        $before = $this->everything();
        $head = $this->chainHead();
        $this->on('Teach me to vote.', 'what', 'next');
        $this->on('next', 'lower', 'next');
        $this->on('next', 'secret', 'next');
        $race = $this->on('next', 'race', 'next');
        $this->assertStringContainsString($this->t('c_flow_civic_b', 'rb_race_open', ['place' => 'Sample town', 'seats' => 2]), $race['speech']);
        $this->assertStringContainsString($this->t('c_flow_civic_b', 'rb_race_candidates', ['n' => 5]), $race['speech']);
        $this->assertSame('open', $this->answersOf('ranked-ballot')['race']['why'], 'the answer the race screen keeps');

        $rank = $this->on('next', 'rank', 'names');
        $this->assertTrue($rank['sealed'], 'the next words are the order of a ballot');
        $this->assertFalse($rank['private']);
        $this->assertStringContainsString('1: Sample candidate A. 2: Sample candidate B.', $rank['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_rank_how'), $rank['speech']);

        // The ids of the sample candidates, as the page reads them. The same on each request.
        $this->actingAs($this->ann);
        $read = $this->getJson('/api/flows/ranked-ballot/steps/rank?mode=practice')->assertOk()->json();
        $ids = array_column($read['candidates'], 'id', 'name');
        $this->assertCount(5, $ids);
        $mine = [$ids['Sample candidate B'], $ids['Sample candidate D'], $ids['Sample candidate A']];

        // A name that is not on the ballot: nothing is kept, the order is asked again.
        $wrong = $this->on('Sample candidate B then Milo', 'rank', 'names');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_rank_unknown', ['word' => 'milo']), $wrong['speech']);
        $this->assertTrue($wrong['sealed']);
        $this->assertArrayNotHasKey('rank', $this->answersOf('ranked-ballot'));

        $back = $this->on('Sample candidate B, then sample candidate D, then sample candidate A.', 'rank', 'yes');
        $this->assertTrue($back['private'], 'the answer reads the order back: the loop shows it nowhere');
        $this->assertTrue($back['sealed']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_rank_back').' 1: Sample candidate B. 2: Sample candidate D. 3: Sample candidate A.', $back['speech']);
        $this->assertArrayNotHasKey('rank', $this->answersOf('ranked-ballot'), 'nothing is kept before the yes');
        $token = $this->carry;

        // A no drops the order. Then the order again, by letters, and a yes.
        $this->on('no', 'rank', 'names');
        $this->on('bee, dee, then a', 'rank', 'yes');
        $cast = $this->on('yes', 'cast', 'yes');
        $this->assertTrue($cast['private'], 'the cast step reads the order once more');
        $this->assertFalse($cast['sealed']);
        $this->assertStringContainsString('1: Sample candidate B. 2: Sample candidate D. 3: Sample candidate A.', $cast['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_confirm_act', ['label' => 'Cast my ballot']), $cast['speech']);
        $this->assertSame(['ready' => true], $this->answersOf('ranked-ballot')['rank'], 'the run keeps only that an order is ready');
        $held = $this->carry;

        // THE SECRECY, before the cast: the order is in the closed token of the voice loop and nowhere else.
        $this->assertNoPartOfTheOrder($ids, $mine, $before, $head);
        foreach ([$token, $held] as $closed) {
            $raw = (string) base64_decode(strtr((string) $closed, '-_', '+/'));
            foreach ($ids as $name => $id) {
                $this->assertStringNotContainsString($id, (string) $closed);
                $this->assertStringNotContainsString($id, $raw, 'the token is closed');
                $this->assertStringNotContainsString($name, $raw);
            }
            $this->assertStringNotContainsString('rankings', $raw);
        }
        $this->assertSame(strlen((string) $token), strlen((string) $held), 'the length of the token does not tell how many were ranked');
        $this->assertSame($mine, SpokenCarry::open((string) $this->ann->id, $held)['held']['rankings'], 'the order the person said, as ids, for the act');
        $eve = $this->person('Eve');
        $this->assertNull(SpokenCarry::open((string) $eve->id, $held), 'the token of one person opens for no other');
        $this->assertSame('pass', app(SpokenFlows::class)->turn($eve, 'yes', $held)['mode'], 'another person casts nothing with it');
        $before = $this->everything();

        $count = $this->on('Yes.', 'count', 'next');
        $this->assertFalse($count['private']);
        $this->assertStringContainsString('Practice:', $count['speech']);
        $this->assertStringContainsString($this->t('c_flow_civic_b', 'count_quota', ['total' => 10, 'seats' => 2, 'quota' => 4]), $count['speech'], 'ten ballots were counted: nine samples and the one said');
        $this->assertStringContainsString('Elected: ', $count['speech']);
        $this->assertSame([], SpokenCarry::open((string) $this->ann->id, $this->carry)['held'], 'the token holds the order no more after the cast');
        $this->assertStringContainsString('"status":"accepted"', (string) $this->flowRun('ranked-ballot')->acts);
        $this->assertNoPartOfTheOrder($ids, $mine, $before, $head);
        $this->assertSame(0, DB::table('ballots')->count() + DB::table('ballot_pool')->count());
        $this->assertSame(0, DB::table('ballot_envelopes')->count());

        $this->on('next', 'check', 'option');
        $this->on('1', 'check', 'option');
        $this->on('as many as you want', 'check', 'option');
        $this->on('that you voted', 'check', 'option');
        $done = $this->on('they move to the next choice', null);
        $this->assertTrue($done['finished']);
        $this->assertStringContainsString($this->t('c_flow', 'practice_completed_pass'), $done['speech']);
        $this->assertNoPartOfTheOrder($ids, $mine, $before, $head);
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsStringIgnoringCase('sample candidate', $line, 'no log line holds a name of the ballot');
        }
    }

    /**
     * No candidate id is in the run or in a log line; the order is not in the cache (a kept practice
     * read may hold the list of candidates, never an order); no other table changed.
     */
    private function assertNoPartOfTheOrder(array $ids, array $mine, array $before, array $head): void
    {
        $rows = json_encode(DB::table('flow_runs')->get()).json_encode(DB::table('flow_completions')->get());
        $this->assertStringNotContainsString('rankings', $rows, 'the run holds no ranking');
        $cache = '';
        $store = Cache::getStore();
        if ($store instanceof \Illuminate\Cache\ArrayStore) {
            $cache = serialize((fn () => $this->storage)->call($store));
        }
        // The ids of the order, one after the other with only separators between them.
        $inOrder = '/'.implode('.{0,40}', array_map(fn ($id) => preg_quote($id, '/'), $mine)).'/s';
        $this->assertDoesNotMatchRegularExpression($inOrder, $cache, 'the cache holds the order');
        $this->assertStringNotContainsString('rankings', $cache);
        foreach ($ids as $id) {
            $this->assertStringNotContainsString($id, $rows, 'the run holds a part of the ballot');
            foreach ($this->logged as $line) {
                $this->assertStringNotContainsString($id, $line, 'a log line holds a part of the ballot');
            }
        }
        $this->assertSame($before, $this->everything(), 'no other table took a row');
        $this->assertSame($head, $this->chainHead());
    }

    public function test_an_order_that_is_not_held_is_asked_again_and_never_cast_empty(): void
    {
        foreach (['teach me to vote', 'next', 'next', 'next', 'next'] as $words) {
            $this->hear($words);
        }
        $this->on('B then A', 'rank', 'yes');
        $this->on('yes', 'cast', 'yes');
        // The loop lost its token (a restart, another room). The run is at the cast step; the order is gone.
        $this->carry = null;
        $lost = $this->on('continue the guide', 'cast', 'back');
        $this->assertStringContainsString('I do not hold your order now.', $lost['speech']);
        $again = $this->on('yes', 'cast');
        $this->assertStringContainsString('I do not hold your order now.', $again['speech']);
        $this->assertFalse($this->acted('ranked-ballot'), 'no ballot was cast');
        $this->on('back', 'rank', 'names');
    }

    // ------------------------------------------------------------------ one run, one position

    public function test_voice_and_screen_work_on_one_run(): void
    {
        $this->on('practice add a task', 'title', 'text');
        $this->on('Buy milk', 'day', 'option');
        $this->actingAs($this->ann);
        // The page reads the run the voice moved: the same step, the same answer.
        $page = $this->getJson('/api/flows/add-task?mode=practice')->assertOk()->json();
        $this->assertSame('day', $page['at']);
        $this->assertSame(['title' => 'Buy milk'], $page['answers']['title']);

        // The person goes on at the screen: an answer and Next.
        $this->putJson('/api/flows/add-task/answer?mode=practice', ['step' => 'day', 'answer' => ['value' => 'no']])->assertOk();
        $this->postJson('/api/flows/add-task/next?mode=practice', ['from' => 'day'])->assertOk()->assertJsonPath('at', 'file');

        // The next words by voice were for the old step. Nothing is applied; the step the run is on is said.
        $moved = $this->on('yes', 'file', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_moved'), $moved['speech']);
        $this->assertSame(['value' => 'no'], $this->answersOf('add-task')['day']);
        $this->assertFalse($this->acted('add-task'), 'the yes for the old step did no act');
        $this->on('yes', 'heard', 'next');

        // A new voice session takes up the open run where it is.
        $this->carry = null;
        $resumed = $this->on('Continue the guide.', 'heard', 'next');
        $this->assertSame('add-task', $resumed['flow']);
        // "Show me" opens the run on the paired screen.
        $shown = $this->on('show me', 'heard');
        $this->assertTrue($shown['needs_screen']);
        $sent = (array) Cache::get('jarvis:act:'.$this->ann->id);
        $this->assertSame(['nav', '/flows/add-task?mode=practice'], [$sent['act'] ?? null, $sent['arg'] ?? null]);
    }

    public function test_an_own_step_that_needs_a_screen_says_so_and_opens_the_flow_there(): void
    {
        // The ranked ballot with its rank step marked "screen".
        $dir = storage_path('framework/testing/spoken-flows-'.uniqid());
        File::ensureDirectoryExists($dir);
        $def = json_decode((string) file_get_contents(resource_path('flows/ranked-ballot.json')), true);
        foreach ($def['steps'] as &$s) {
            if ($s['id'] === 'rank') {
                $s['spoken'] = SpokenScreens::SCREEN;
            }
        }
        unset($s);
        file_put_contents($dir.'/ranked-ballot.json', json_encode($def));
        $this->app->instance(FlowRegistry::class, new FlowRegistry($dir));
        $this->app->forgetInstance(SpokenFlows::class);
        try {
            $this->assertSame([], app(FlowValidator::class)->validate($def, 'ranked-ballot.json'));
            foreach (['teach me to vote', 'next', 'next', 'next'] as $words) {
                $this->hear($words);
            }
            $needs = $this->on('next', 'rank', 'next');
            $this->assertTrue($needs['needs_screen']);
            $this->assertFalse($needs['sealed']);
            $this->assertStringContainsString('This step needs a screen. Open it on your phone or TV.', $needs['speech']);
            $this->assertSame('/flows/ranked-ballot?mode=practice', Cache::get('jarvis:act:'.$this->ann->id)['arg'], 'the paired screen is sent to the flow');
            // Words for the step do nothing by voice.
            $still = $this->on('B then A', 'rank');
            $this->assertTrue($still['needs_screen']);
            $this->assertArrayNotHasKey('rank', $this->answersOf('ranked-ballot'));
            // "Next" before the screen did the step: the rule of the page refuses.
            $wait = $this->on('next', 'rank');
            $this->assertStringContainsString($this->t('c_flow', 'spoken_screen_wait'), $wait['speech']);
            // With a screen of the person live, the words say it was opened there.
            Cache::put('jarvis:ui:'.$this->ann->id, ['at' => time()], 60);
            $this->assertStringContainsString($this->t('c_flow', 'spoken_opened'), $this->on('repeat', 'rank')['speech']);
            // The person ranks on the screen. The voice follows.
            $this->actingAs($this->ann);
            $this->putJson('/api/flows/ranked-ballot/answer?mode=practice', ['step' => 'rank', 'answer' => ['ready' => true]])->assertOk();
            $this->on('next', 'cast');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    // ------------------------------------------------------------------ real mode

    /** Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19). Before them a real act ended on a screen card only. */
    public function test_a_real_act_is_read_back_and_only_a_clear_yes_to_the_read_back_or_its_card_does_it(): void
    {
        $start = $this->on('Start the add a task guide.', 'title', 'text');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_start_real', ['title' => 'Add a task and hear it back']), $start['speech']);
        $this->assertNotNull($this->flowRun('add-task', 'real'));
        $this->on('Call the dentist', 'day', 'option');
        // The read-back: the act, what it sends, and the question. No screen is needed.
        $read = $this->on('no', 'file', 'yes');
        $this->assertFalse($read['needs_screen']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_act', ['label' => 'Save the task']), $read['speech']);
        $this->assertStringContainsString('Call the dentist', $read['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_confirm_card'), $read['speech']);
        // The card is on the screen too, for a person who uses a screen.
        $uid = (string) $this->ann->id;
        $rows = DB::table('assistant_approvals')->where('user_id', $uid)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(['flow', 'high', 'pending'], [$rows[0]->kind, $rows[0]->risk, $rows[0]->status]);
        $this->assertStringContainsString('Save the task', $rows[0]->title);
        $this->assertStringContainsString('Call the dentist', (string) $rows[0]->detail);
        $this->assertNull($rows[0]->tool, 'the card runs no tool by itself');

        // "Next", "okay" and other words are not a yes. Nothing is filed. A repeat makes no second card.
        foreach (['next', 'okay', 'sure', 'maybe later'] as $words) {
            $this->assertStringContainsString($this->t('c_flow', 'spoken_real_yes_or_no'), $this->on($words, 'file', 'yes')['speech'], $words);
        }
        $this->on('repeat', 'file', 'yes');
        $this->assertSame(1, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertFalse($this->acted('add-task', 'real'));

        // A spoken no closes the card as refused by voice. Nothing is filed.
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_no'), $this->on('no', 'file')['speech']);
        $this->assertSame(['rejected', 'voice'], [DB::table('assistant_approvals')->value('status'), DB::table('assistant_approvals')->value('decided_via')]);
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // A yes with no read-back before it files nothing: the act is read back again, with a new card.
        $again = $this->on('yes', 'file', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_act', ['label' => 'Save the task']), $again['speech']);
        $this->assertSame(2, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // A card approved by voice on another path had no read-back here. It does not count.
        DB::table('assistant_approvals')->where('status', 'pending')->update(['status' => 'approved', 'decided_via' => 'voice']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_card_no'), $this->on('yes', 'file')['speech']);
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // A new card, refused on the screen: nothing is filed.
        $this->on('repeat', 'file', 'yes');
        $this->assertSame(3, DB::table('assistant_approvals')->count());
        $third = (string) DB::table('assistant_approvals')->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($uid, $third, false, 'screen'));
        $this->assertStringContainsString($this->t('c_flow', 'spoken_card_no'), $this->on('yes', 'file')['speech']);
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // The card path still works: approved on the screen, the act runs once, through the owner of acts.
        $this->on('repeat', 'file', 'yes');
        $fourth = (string) DB::table('assistant_approvals')->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($uid, $fourth, true, 'screen'));
        $done = $this->on('next', 'heard', 'next');
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $uid)->count());
        $this->assertStringContainsStringIgnoringCase('dentist', (string) DB::table('personal_tasks')->value('title'));
        $this->assertFalse($done['needs_screen']);
        $finished = $this->on('next', null);
        $this->assertTrue($finished['finished']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_done'), $finished['speech']);
        $this->assertSame(1, DB::table('personal_tasks')->count(), 'the act ran once');
    }

    /**
     * Work row W-0867: typed words to the assistant start a guide and open it on the person's screen;
     * the typed chat reads each step with the closed token; a real act goes to the card, a typed yes
     * files nothing, and the card approved on the screen files it once; a secret ballot opens its page.
     */
    public function test_typed_words_start_a_guide_and_a_real_act_is_filed_with_the_card(): void
    {
        $typed = app(\App\Services\Flows\Spoken\TypedGuides::class);
        $this->assertNull($typed->turn($this->ann, 'what is the weather tomorrow'), 'words that are not for a guide go on to the assistant');

        // "Show me how" opens the practice on the screen.
        $start = $typed->turn($this->ann, 'Practice adding a task.');
        $this->assertSame(['flw_guide', 'command', '/flows/add-task?mode=practice', 'add-task'], [$start['tool'], $start['mode'], $start['open'], $start['flow']]);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_start_practice', ['title' => 'Add a task and hear it back']), $start['text']);
        $this->assertIsString($start['guide']);
        $this->assertNotNull($this->flowRun('add-task'));
        // The next typed answer goes to the same run, with the token; the page is not opened again.
        $day = $typed->turn($this->ann, 'Buy milk.', $start['guide']);
        $this->assertSame('day', $day['step']);
        $this->assertArrayNotHasKey('open', $day);
        $this->assertSame(['title' => 'Buy milk'], $this->answersOf('add-task')['title']);
        $this->assertNull($typed->turn($this->ann, 'stop', $day['guide'])['guide'], 'stop ends the guide');

        // The real run: the act is read back and its card goes with the answer.
        $real = $typed->turn($this->ann, 'Start the add a task guide.');
        $this->assertSame('/flows/add-task', $real['open']);
        $guide = $typed->turn($this->ann, 'Call the dentist', $real['guide'])['guide'];
        $read = $typed->turn($this->ann, 'no', $guide);
        $this->assertSame('approval-pending', $read['denied']);
        $card = $read['approval'];
        $this->assertSame('high', $card['risk']);
        $this->assertStringContainsString('Save the task', $card['title']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_act', ['label' => 'Save the task']), $read['text']);
        // A typed yes is not a spoken yes: nothing is filed, the answer points to the card.
        $yes = $typed->turn($this->ann, 'yes', $read['guide']);
        $this->assertSame($this->t('c_flow', 'typed_use_card'), $yes['text']);
        $this->assertSame($card['id'], $yes['approval']['id']);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $card['id'])->value('status'));
        // The card approved on the screen: the next typed turn files the act once, through the owner of acts.
        $this->assertTrue(app(Approvals::class)->decide((string) $this->ann->id, $card['id'], true, 'screen'));
        $typed->turn($this->ann, 'next', $yes['guide']);
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $this->ann->id)->count());
        $this->assertTrue($this->acted('add-task', 'real'));

        // A secret ballot never runs in the chat: its page opens and no token is kept.
        $ballot = $typed->turn($this->ann, 'Teach me to vote.');
        $this->assertSame($this->t('c_flow', 'typed_ballot_page'), $ballot['text']);
        $this->assertNull($ballot['guide']);
        $this->assertSame('/flows/ranked-ballot?mode=practice', $ballot['open']);

        // The tool name of the answer is in the tool catalog, built, with a handler that runs the same code.
        $tool = \App\Services\Assistant\ToolCatalog::find(\App\Services\Flows\Spoken\TypedGuides::TOOL);
        $this->assertNotNull($tool, 'flw_guide is in the tool catalog');
        $this->assertSame(['built', 'guides', 'W'], [$tool['status'], $tool['toolkit'], $tool['class']]);
        $this->assertTrue(\App\Services\Assistant\AssistantTools::has('flw_guide'));
        $permit = new \App\Services\Assistant\Permit((string) $this->ann->id, 'flw_guide', 'write', [], [], false, \App\Services\Assistant\Locked\LockedView::sealed(null));
        $run = app(\App\Services\Assistant\AssistantTools::class)->run($permit, ['words' => 'Practice adding a task.']);
        $this->assertSame(['add-task', '/flows/add-task?mode=practice'], [$run['data']['flow'], $run['data']['open']]);
        $this->assertSame('Those words name no guide. Say for example: practice voting.', app(\App\Services\Assistant\AssistantTools::class)->run($permit, ['words' => 'what is the weather'])['text']);
    }

    public function test_a_clear_spoken_yes_does_a_real_act_with_no_screen_and_closes_its_card_as_decided_by_voice(): void
    {
        $this->on('Start the add a task guide.', 'title', 'text');
        $this->on('Buy milk', 'day', 'option');
        $this->on('no', 'file', 'yes');
        $uid = (string) $this->ann->id;
        // A yes long after the read-back is not a yes to it: the act is read back again.
        $this->travel(SpokenFlows::CONFIRM_SECONDS + 5)->seconds();
        $late = $this->on('yes', 'file', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_act', ['label' => 'Save the task']), $late['speech']);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame(1, DB::table('assistant_approvals')->count());

        $done = $this->on('Yes.', 'heard', 'next');
        $this->assertFalse($done['needs_screen']);
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $uid)->count());
        $this->assertStringContainsStringIgnoringCase('milk', (string) DB::table('personal_tasks')->value('title'));
        $card = DB::table('assistant_approvals')->sole();
        $this->assertSame(['approved', 'voice'], [$card->status, $card->decided_via]);
        // A second yes does nothing more.
        $this->on('yes', null);
        $this->assertSame(1, DB::table('personal_tasks')->count(), 'the act ran once');
    }

    public function test_a_real_act_is_confirmed_by_voice_on_a_box_with_no_approval_path(): void
    {
        Schema::dropIfExists('assistant_approvals');
        $this->on('Start the add a task guide.', 'title', 'text');
        $this->on('Buy bread', 'day', 'option');
        $read = $this->on('no', 'file', 'yes');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_confirm'), $read['speech']);
        $this->assertStringNotContainsString('card', $read['speech']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_real_yes_or_no'), $this->on('okay', 'file', 'yes')['speech']);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->on('yes', 'heard', 'next');
        $this->assertSame(1, DB::table('personal_tasks')->count());
    }

    public function test_the_gate_of_an_act_by_voice(): void
    {
        $flows = app(SpokenFlows::class);
        $reg = app(FlowRegistry::class);
        $step = fn (string $flow, string $id) => collect($reg->get($flow)['steps'])->firstWhere('id', $id);
        $real = (object) ['mode' => 'real'];
        $practice = (object) ['mode' => 'practice'];
        // Rulings of 2026-12-19: an act that files a civic form is read back and confirmed in real mode, whatever the step says;
        // by voice in practice.
        $this->assertSame('confirm', $flows->gate($reg->get('chamber-vote'), $real, $step('chamber-vote', 'cast')));
        $this->assertSame('confirm', $flows->gate($reg->get('chamber-vote'), $real, ['handsFree' => true] + $step('chamber-vote', 'cast')));
        $this->assertSame('voice', $flows->gate($reg->get('chamber-vote'), $practice, $step('chamber-vote', 'cast')));
        // A sealed act (a real ballot) is cast by voice after its private read-back, as in practice.
        $this->assertSame('voice', $flows->gate($reg->get('ranked-ballot'), $real, $step('ranked-ballot', 'cast')));
        $this->assertSame('voice', $flows->gate($reg->get('ranked-ballot'), $practice, $step('ranked-ballot', 'cast')));
        // A service act that files no form: read back and confirmed unless its step is marked hands-free.
        $this->assertSame('confirm', $flows->gate($reg->get('add-task'), $real, $step('add-task', 'file')));
        $this->assertSame('voice', $flows->gate($reg->get('add-task'), $real, ['handsFree' => true] + $step('add-task', 'file')));
        // With no approval path on the box, a real act is still confirmed by voice.
        Schema::dropIfExists('assistant_approvals');
        $this->assertSame('confirm', $flows->gate($reg->get('add-task'), $real, $step('add-task', 'file')));
    }

    // ------------------------------------------------------------------ the linter and the address

    public function test_the_linter_asks_every_own_step_for_its_spoken_form(): void
    {
        $v = app(FlowValidator::class);
        $base = app(FlowRegistry::class)->get('ranked-ballot');
        $own = array_search('own', array_column($base['steps'], 'kind'), true);
        $info = array_search('info', array_column($base['steps'], 'kind'), true);
        $broken = function (callable $mutate) use ($base, $v): string {
            $d = $base;
            $mutate($d);

            return implode("\n", $v->validate($d));
        };
        $this->assertSame('', $broken(function (&$d) {}));
        $this->assertMatchesRegularExpression('/an own step names its spoken form/', $broken(function (&$d) use ($own) { unset($d['steps'][$own]['spoken']); }));
        $this->assertMatchesRegularExpression('/is not a spoken contract/', $broken(function (&$d) use ($own) { $d['steps'][$own]['spoken'] = 'no-such-contract'; }));
        $this->assertSame('', $broken(function (&$d) use ($own) { $d['steps'][$own]['spoken'] = 'screen'; }));
        $this->assertMatchesRegularExpression('/spoken is for an own step/', $broken(function (&$d) use ($info) { $d['steps'][$info]['spoken'] = 'screen'; }));
        $this->assertMatchesRegularExpression('/spoken_names is a list of short names/', $broken(function (&$d) { $d['spoken_names'] = ['Vote!']; }));
        foreach (app(SpokenFlows::class)->spokenFlows() as $id => $def) {
            foreach ($def['steps'] as $s) {
                if (($s['kind'] ?? null) === 'own' && empty($s['overlay'])) { // an overlay is no step of the path
                    $this->assertTrue(SpokenScreens::known($s['spoken'] ?? null), $id.' '.$s['id']);
                }
            }
        }
        // Lane GF7: the first start is a flow like the others, with a spoken contract or "screen" on every step.
        $this->assertSame([], $v->validate(app(FlowRegistry::class)->get('first-start'), 'first-start.json'));
    }

    public function test_the_address_of_the_voice_loop(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/v1/assistant/flows', 'POST'));
        $this->assertContains('api.key:assistant:voice', $route->gatherMiddleware(), 'the address takes the key of a voice loop only');

        $this->withoutMiddleware(AuthenticateApiKey::class);
        $this->actingAs($this->ann);
        $this->postJson('/api/v1/assistant/flows', ['message' => 'what time is it'])->assertOk()->assertJsonPath('mode', 'pass');
        $this->postJson('/api/v1/assistant/flows', [])->assertStatus(422);
        $res = $this->postJson('/api/v1/assistant/flows', ['message' => 'Practice a chamber vote'])->assertOk()
            ->assertJsonPath('mode', 'flow')->assertJsonPath('flow', 'chamber-vote')->assertJsonPath('step', 'floor')
            ->assertJsonPath('follow', true)->assertJsonPath('sealed', false)->assertJsonPath('private', false);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $carry = $res->json('carry');
        $this->assertIsString($carry);
        $this->postJson('/api/v1/assistant/flows', ['message' => 'next', 'carry' => $carry])->assertOk()->assertJsonPath('step', 'quorum');
        // A token that is not the node's opens nothing: the words are not for a flow.
        $this->postJson('/api/v1/assistant/flows', ['message' => 'next', 'carry' => 'not-a-token'])->assertOk()->assertJsonPath('mode', 'pass');

        // The names of the guides, for the loose words of the loop ("how do I pair a screen"). A new flow file needs no change in the loop.
        $get = Route::getRoutes()->match(Request::create('/api/v1/assistant/flows', 'GET'));
        $this->assertContains('api.key:assistant:voice', $get->gatherMiddleware());
        $list = $this->getJson('/api/v1/assistant/flows')->assertOk();
        $this->assertStringContainsString('no-store', (string) $list->headers->get('Cache-Control'));
        $byId = array_column($list->json('flows'), null, 'id');
        $this->assertSame(array_keys(app(SpokenFlows::class)->spokenFlows()), array_keys($byId));
        $this->assertContains('pair a screen', $byId['pair-screen']['names']);
        $this->assertContains('make a routine', $byId['make-routine']['names']);
        $this->assertContains('vote', $byId['ranked-ballot']['names']);
        $this->assertSame(['real', 'practice'], $byId['committee-meeting']['modes']);
        $this->assertSame('Vote in your chamber', $byId['chamber-vote']['title']);
        $this->assertSame([], $this->reported);
    }

    // ------------------------------------------------------------------ every practice flow by voice

    public function test_every_practice_flow_is_walked_by_voice_to_its_end_or_to_a_screen(): void
    {
        foreach (['F-JDG-011', 'F-ADV-002'] as $form) {
            $track = config('cga.education.gated_forms')[$form] ?? null;
            if ($track !== null && ! DB::table('education_tracks')->where('key', $track)->exists()) {
                $this->publishTraining($form);
            }
        }
        // Every practice flow file is walked by voice: these here, the home flows in FlowHomeTest (their tables).
        $practice = array_keys(array_filter(app(SpokenFlows::class)->spokenFlows(), fn ($d) => in_array('practice', (array) ($d['modes'] ?? []), true)));
        $here = array_values(array_diff($practice, FlowHomeTest::WALKS, CourtRoomFlowsProofTest::WALKS, MoreFlowsProofTest::WALKS, OrgFlowsProofTest::WALKS, FlowBoxTest::WALKS, FlowSetupTest::WALKS, FlowKeysTest::WALKS, RoleFlowsProofTest::WALKS, TourGateFlowsTest::WALKS)); // W-1028: the gate flows of the tour walk in their own test
        $this->assertSame([], array_values(array_diff(FlowHomeTest::WALKS, $practice)));
        $before = $this->everything();
        $head = $this->chainHead();
        $walked = $this->walkFlowsByVoice($this->ann, $here);
        fwrite(STDERR, "\n".$this->voiceTable($walked)."\n");
        $this->assertSame([], $this->reported);
        $this->assertSame($before, $this->everything(), 'a practice by voice leaves no row beside its run and its completion');
        $this->assertSame($head, $this->chainHead());
        $ends = [];
        foreach ($walked as $id => $walks) {
            $ends[$id] = array_values(array_unique(array_map(fn ($w) => $w['end'] === 'finished' ? 'finishes' : 'stops at '.$w['at'], $walks)));
        }
        $this->assertSame([
            'add-task' => ['finishes'], 'advocate-first-case' => ['finishes'], 'become-resident' => ['finishes'], 'bluetooth-speaker' => ['finishes'], 'board-chair-vote' => ['finishes'],
            'certify-election' => ['finishes'], 'chamber-vote' => ['finishes'], 'committee-meeting' => ['finishes'], 'court-hearing' => ['finishes'],
            'executive-order' => ['finishes'], 'propose-bill' => ['finishes'], 'ranked-ballot' => ['finishes'],
            'sign-petition' => ['finishes'], 'speaker-session' => ['finishes'], 'stand-for-office' => ['finishes'], 'start-organization' => ['finishes'],
        ], $ends);
        foreach ($here as $id) {
            $this->assertSame(1, DB::table('flow_completions')->where('user_id', $this->ann->id)->where('flow_id', $id)->where('passed', true)->count(), $id.': passed by voice');
        }
    }

    public function test_a_real_run_of_the_place_step_needs_the_search_on_a_screen(): void
    {
        $this->on('Start the become a resident guide.', 'what', 'next');
        $this->on('next', 'private', 'next');
        $this->on('next', 'rule', 'next');
        $place = $this->on('next', 'place', 'next');
        $this->assertTrue($place['needs_screen'], 'a search over the real places of the box is done on a screen');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_needs_screen'), $place['speech']);
        $this->assertSame('/flows/become-resident?mode=real', Cache::get('jarvis:act:'.$this->ann->id)['arg']);
        $again = $this->on('Sample town', 'place');
        $this->assertTrue($again['needs_screen']);
        $this->assertArrayNotHasKey('place', $this->answersOf('become-resident', 'real'));
    }

    // ------------------------------------------------------------------ lane F29-W4: one source of spoken words, other languages

    public function test_the_spoken_words_come_from_one_source_and_the_loop_reads_them(): void
    {
        $served = SpokenLexicon::for('en')->served();
        $fixture = json_decode((string) file_get_contents(base_path('voice-assistant/tests/fixtures/spoken_words_en.json')), true);
        $this->assertEquals($fixture, $served, 'the fixture of the voice loop tests is what the node serves for English');
        $this->assertSame(['next', 'back', 'repeat', 'stop', 'skip', 'help', 'screen', 'restart', 'why'], array_keys($served['control']));
        $this->withoutMiddleware(AuthenticateApiKey::class);
        $this->actingAs($this->ann);
        $this->assertEquals($served, $this->getJson('/api/v1/assistant/flows')->assertOk()->json('words'), 'served with the list of guides');
        // Every pattern holds words, spaces and groups only: it reads the same in PHP and in Python.
        $all = array_merge(array_values($served['control']), [$served['yes'], $served['no'], $served['act_yes'], $served['list'], $served['resume']],
            array_column($served['start'], 0), array_column($served['loose'], 0));
        foreach ($all as $pattern) {
            $this->assertMatchesRegularExpression('/^\^[\p{L}\p{M}\p{N} ()?:|.+!$]*\$$/u', $pattern);
        }
    }

    public function test_a_language_with_its_own_words_is_honoured_and_one_without_reads_english(): void
    {
        $dir = storage_path('framework/testing/spoken-words-'.uniqid());
        File::copyDirectory(resource_path('js/i18n/locales/en'), $dir.'/en');
        File::ensureDirectoryExists($dir.'/xx');
        // A tiny made-up language, for this test only. It holds some lists and not others.
        file_put_contents($dir.'/xx/c_flow.json', json_encode([
            'spoken_words_next' => 'weiter; geh weiter',
            'spoken_words_yes' => 'jo; jawohl',
            'spoken_words_act_yes' => 'jo',
            'spoken_words_no' => 'nee',
            'spoken_words_numbers' => 'eins; zwei; drei',
            'spoken_words_start_practice' => '(uebe|ueb) [mal] {name}',
            'add_task_day_no' => 'Kein Tag',
            'add_task_day_yes' => 'Jo, ein Tag',
            'spoken_act_yes_or_no' => 'Sag jo oder nee.',
        ]));
        $this->app->instance(SpokenWords::class, new SpokenWords($dir));
        $this->app->forgetInstance(SpokenFlows::class);
        SpokenLexicon::forget();
        try {
            $xx = SpokenLexicon::for('xx');
            $this->assertTrue($xx->owns('next'));
            $this->assertFalse($xx->owns('stop'), 'a list the language does not hold reads English');
            $this->assertSame('stop', $xx->control('stop'));
            $this->assertNull($xx->control('next'), 'the language holds its own word for next');
            $this->assertSame(2, $xx->number('zwei'));

            $this->ann->forceFill(['locale' => 'xx']);
            $this->on('Uebe mal add a task', 'title', 'text');
            $day = $this->on('Milch kaufen', 'day', 'option');
            $this->assertStringContainsString('1: Kein Tag. 2: Jo, ein Tag.', $day['speech'], 'the option labels of the language');
            $this->on('kein Tag', 'file', 'yes');
            $this->assertStringContainsString('Sag jo oder nee.', $this->on('yes', 'file', 'yes')['speech'], 'the English yes is not this language\'s');
            $this->assertFalse($this->acted('add-task'));
            $this->on('jo', 'heard', 'next');
            $this->assertTrue($this->acted('add-task'));
            $this->assertStringContainsString($this->t('c_flow', 'spoken_help_next'), $this->on('next', 'heard')['speech']);
            $this->on('weiter', 'check', 'option');
            $this->on('eins', 'check', 'option');
            $this->on('stop', null);

            // A language with no list at all: English control words and digits.
            DB::table('flow_runs')->delete();
            $this->carry = null;
            $this->ann->forceFill(['locale' => 'yy']);
            $this->on('practice add a task', 'title', 'text');
            $this->on('Buy milk', 'day', 'option');
            $this->on('2', 'which-day', 'option');
            $this->on('back', 'day');
            $this->on('stop', null);
        } finally {
            $this->ann->forceFill(['locale' => null]);
            File::deleteDirectory($dir);
        }
    }

    // ------------------------------------------------------------------ lane F29-W4: short answers and the yes to an act

    public function test_an_act_needs_a_clear_yes_and_a_step_that_tells_goes_on_with_okay(): void
    {
        $this->on('practice add a task', 'title', 'text');
        $this->on('Buy milk', 'day', 'option');
        $this->on('yeah', 'which-day', 'option');
        $this->on('one', 'file', 'yes');
        foreach (['okay', 'sure', 'right', 'you', 'next', 'hmm'] as $said) {
            $again = $this->on($said, 'file', 'yes');
            $this->assertStringContainsString($this->t('c_flow', 'spoken_act_yes_or_no'), $again['speech'], $said);
            $this->assertFalse($this->acted('add-task'), $said.' is not a yes to an act');
        }
        $this->assertStringContainsString($this->t('c_flow', 'spoken_not_done'), $this->on('nope', 'file', 'yes')['speech']);
        $this->assertTrue(SpokenAnswers::actYes('Yeah.'));
        $this->assertFalse(SpokenAnswers::actYes('Okay.'));
        $this->on('Yeah.', 'heard', 'next');
        $this->assertTrue($this->acted('add-task'));
        // A step that only tells goes on with okay, as with next.
        $this->on('okay', 'check', 'option');
    }

    // ------------------------------------------------------------------ lane F29-W4: a satellite in another room

    /** A satellite as the node sees it: its sound comes in, a fake recognizer writes the words down. */
    private function fakeSatellite(\ArrayObject $queue): void
    {
        $this->app->instance(\App\Services\Assistant\Voice\SatelliteVoice::class, new class($queue) extends \App\Services\Assistant\Voice\SatelliteVoice
        {
            public function __construct(private \ArrayObject $queue) {}

            public function device(string $userId, string $apiKeyId, ?string $claimedRoom): array
            {
                return [(object) ['id' => 'a-satellite-of-this-test', 'status' => 'paired', 'user_id' => $userId], null];
            }

            public function seen(object $row): void {}

            /** The fake audio frames of the next request. */
            public function take(string $apiKeyId, string $utterance): ?array
            {
                return ['pcm' => (string) $this->queue['frames'], 'rate' => 16000];
            }

            /** The fake recognizer: the words of those frames. */
            public function transcribe(string $pcm, int $rate): string
            {
                return (string) ($this->queue['words'][$pcm] ?? '');
            }
        });
    }

    /** One request from the satellite: its sound, and the token it holds. */
    private function fromSatellite(\ArrayObject $queue, string $words): array
    {
        $frames = str_repeat(chr(count($queue['words']) % 250 + 1)."\0", 800);
        $queue['words'] = [$frames => $words] + $queue['words'];
        $queue['frames'] = $frames;
        $out = $this->postJson('/api/v1/assistant/satellite/turn', array_filter(['utterance' => str_repeat('ab', 16), 'carry' => $this->carry]))->assertOk()->json();
        $this->assertSame('flow', $out['mode'] ?? null, $words);
        $this->carry = $out['carry'];

        return $out;
    }

    public function test_a_satellite_runs_a_flow_by_voice_and_keeps_no_part_of_a_ranking(): void
    {
        $this->withoutMiddleware(AuthenticateApiKey::class);
        $this->actingAs($this->ann);
        $queue = new \ArrayObject(['words' => [], 'frames' => '']);
        $this->fakeSatellite($queue);
        $before = $this->everything();
        $head = $this->chainHead();

        $first = $this->fromSatellite($queue, 'Teach me to vote.');
        $this->assertSame(['what', 'Teach me to vote.', true], [$first['step'], $first['heard'], $first['follow']]);
        foreach (['next', 'next', 'next'] as $w) {
            $this->fromSatellite($queue, $w);
        }
        $rank = $this->fromSatellite($queue, 'next');
        $this->assertSame(['rank', true], [$rank['step'], $rank['sealed']]);

        $back = $this->fromSatellite($queue, 'Sample candidate B, then sample candidate D, then sample candidate A.');
        $this->assertSame('', $back['heard'], 'the words of a sealed step do not come back');
        $this->assertTrue($back['private']);
        $this->assertStringContainsString('1: Sample candidate B. 2: Sample candidate D. 3: Sample candidate A.', $back['speech'], 'said aloud in the room');
        $cast = $this->fromSatellite($queue, 'yes');
        $this->assertSame('cast', $cast['step']);
        $this->assertSame('', $cast['heard'], 'the step was still sealed');
        $this->assertFalse($cast['sealed']);

        $this->actingAs($this->ann);
        $ids = array_column($this->getJson('/api/flows/ranked-ballot/steps/rank?mode=practice')->assertOk()->json('candidates'), 'id', 'name');
        $mine = [$ids['Sample candidate B'], $ids['Sample candidate D'], $ids['Sample candidate A']];
        $this->assertNoPartOfTheOrder($ids, $mine, $before, $head);
        $count = $this->fromSatellite($queue, 'Yes.');
        $this->assertSame('count', $count['step']);
        $this->assertSame('Yes.', $count['heard'], 'the words of a step that is not sealed come back as before');
        $this->assertStringContainsString('"status":"accepted"', (string) $this->flowRun('ranked-ballot')->acts);
        $this->assertNoPartOfTheOrder($ids, $mine, $this->everything(), $this->chainHead());
        $this->assertSame(0, DB::table('ballots')->count() + DB::table('ballot_pool')->count());

        $store = Cache::getStore();
        $cache = $store instanceof \Illuminate\Cache\ArrayStore ? serialize((fn () => $this->storage)->call($store)) : '';
        $this->assertStringNotContainsStringIgnoringCase('then sample candidate', $cache, 'no presence or state holds the words said');
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsStringIgnoringCase('sample candidate', $line, 'no log line holds a name of the ballot');
        }
        $this->assertSame([], $this->reported);
    }

    public function test_a_satellite_opens_the_screen_in_its_own_room_and_no_screen_elsewhere(): void
    {
        $opened = new \ArrayObject;
        $rooms = new \ArrayObject(['kitchen-board' => ['room' => true, 'screen' => 'screen-in-the-same-room'], 'hall-board' => ['room' => true, 'screen' => null]]);
        $this->app->instance(SpokenRoom::class, new class($rooms, $opened) extends SpokenRoom
        {
            public function __construct(private \ArrayObject $rooms, private \ArrayObject $opened) {}

            public function of(string $userId, string $keyId): array
            {
                return $this->rooms[$keyId] ?? ['room' => false, 'screen' => null];
            }

            public function open(string $userId, string $screenId, string $href): bool
            {
                $this->opened[] = [$screenId, $href];

                return true;
            }
        });
        $sat = app(SpokenSatellite::class);
        $say = function (string $key, string $words) use ($sat) {
            $out = $sat->turn($this->ann, $key, $words, $this->carry);
            $this->carry = $out['carry'] ?? null;

            return $out;
        };
        $this->assertNull($sat->turn($this->ann, 'kitchen-board', 'what time is it', null), 'words not for a flow go to the assistant');
        $this->assertSame('title', $say('kitchen-board', 'practice add a task')['step']);
        $shown = $say('kitchen-board', 'show me');
        $this->assertTrue($shown['needs_screen']);
        $this->assertStringContainsString($this->t('c_flow', 'spoken_opened'), $shown['speech']);
        $this->assertSame([['screen-in-the-same-room', '/flows/add-task?mode=practice']], $opened->getArrayCopy());
        $this->assertNull(Cache::get('jarvis:act:'.$this->ann->id), 'no screen elsewhere was sent the flow');

        // The same run from a board in a room with no screen: no screen anywhere, and it says so.
        $hall = $say('hall-board', 'show me');
        $this->assertStringContainsString($this->t('c_flow', 'spoken_needs_screen'), $hall['speech']);
        $this->assertCount(1, $opened);
        $this->assertNull(Cache::get('jarvis:act:'.$this->ann->id));

        // A box in no room (the main box's own loop) sends it to the person's display, as before.
        $say('', 'show me');
        $this->assertSame('/flows/add-task?mode=practice', Cache::get('jarvis:act:'.$this->ann->id)['arg'] ?? null);
    }
}
