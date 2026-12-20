<?php

namespace Tests\Feature;

use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\CivicSignals;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierJoinSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0918: civic events reach the person.
 *
 * A ballot window opening, a chamber vote called, a committee meeting called, a hearing set, a jury
 * order and a petition threshold each raise one signal to the people it concerns, and to nobody
 * else. Quiet hours apply. Each civic service calls the one hook at its event (pinned by source).
 *
 * Runs on the sqlite fixture connection with the smallest form of each civic table.
 */
class CivicSignalsTest extends TestCase
{
    /** @var array<string, string> name => user id */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'users', 'elections', 'residency_confirmations',
            'chamber_votes', 'legislature_members', 'committee_seats', 'committee_meetings', 'cases', 'case_parties', 'panel_judges', 'juries', 'jury_members',
            'petitions', 'petition_signatures'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', fn ($t) => $t->uuid('id')->primary());
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status');
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('voting_right_active')->default(true);
            $t->boolean('is_active')->default(true);
        });
        Schema::create('chamber_votes', function ($t) {
            $t->uuid('id')->primary();
            $t->string('body_type');
            $t->uuid('body_id')->nullable();
            $t->uuid('legislature_id')->nullable();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('status');
            $t->softDeletes();
        });
        Schema::create('committee_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->uuid('member_id');
            $t->string('status');
        });
        Schema::create('committee_meetings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->timestampTz('scheduled_for');
        });
        Schema::create('cases', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('panel_id')->nullable();
            $t->uuid('filed_by_user_id')->nullable();
            $t->uuid('filed_on_behalf_of_user_id')->nullable();
        });
        Schema::create('case_parties', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id');
            $t->uuid('party_user_id')->nullable();
            $t->string('status')->default('active');
            $t->softDeletes();
        });
        Schema::create('panel_judges', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('panel_id');
            $t->uuid('user_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('juries', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id');
        });
        Schema::create('jury_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jury_id');
            $t->uuid('user_id');
            $t->softDeletes();
        });
        Schema::create('petitions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('creator_user_id');
        });
        Schema::create('petition_signatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('petition_id');
            $t->uuid('user_id');
            $t->timestampTz('revoked_at')->nullable();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_13_120000_create_households',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_190000_notifier_join'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Cache::flush();
        Queue::fake();
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
        foreach (['ann', 'bo', 'cy', 'di', 'ed', 'outsider'] as $name) {
            $this->p[$name] = $this->person($name.'@example.test');
        }
        // A simulated person of a demo box is never reached.
        $this->p['sim'] = $this->person('sim@people.invalid');
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        parent::tearDown();
    }

    private function person(string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id] + $values);

        return $id;
    }

    /** The one signal of a source, and the people it reached. */
    private function reached(string $source): array
    {
        $signals = DB::table('notifier_signals')->where('source', CivicSignals::SOURCES[$source])->get();
        $this->assertCount(1, $signals, "one signal for the $source event");
        $this->assertSame(2, (int) $signals[0]->priority);
        $who = DB::table('notifier_deliveries')->where('signal_id', $signals[0]->id)->distinct()->pluck('user_id')->map(fn ($v) => (string) $v)->sort()->values()->all();

        return [$signals[0], $who];
    }

    private function names(array $who): array
    {
        $names = array_flip($this->p);

        return collect($who)->map(fn ($id) => $names[$id])->sort()->values()->all();
    }

    public function test_a_ballot_window_reaches_the_residents_who_may_vote(): void
    {
        $place = (string) Str::uuid();
        foreach (['ann', 'bo', 'sim'] as $n) {
            $this->row('residency_confirmations', ['user_id' => $this->p[$n], 'jurisdiction_id' => $place]);
        }
        $this->row('residency_confirmations', ['user_id' => $this->p['cy'], 'jurisdiction_id' => $place, 'voting_right_active' => false]);
        $this->row('residency_confirmations', ['user_id' => $this->p['outsider'], 'jurisdiction_id' => (string) Str::uuid()]);
        $e = $this->row('elections', ['jurisdiction_id' => $place, 'status' => 'ranked_open']);
        app(CivicSignals::class)->ballotOpened($e);
        [$signal, $who] = $this->reached('ballot');
        $this->assertSame(['ann', 'bo'], $this->names($who));
        $this->assertSame('/elections/'.$e.'/ranked-ballot', json_decode($signal->route, true)['open']);
        // A closed election raises nothing.
        app(CivicSignals::class)->ballotOpened($this->row('elections', ['jurisdiction_id' => $place, 'status' => 'certified']));
        $this->assertSame(1, DB::table('notifier_signals')->count());
    }

    public function test_a_chamber_vote_and_a_committee_vote_reach_the_serving_members(): void
    {
        $leg = (string) Str::uuid();
        $members = [];
        foreach (['ann' => 'seated', 'bo' => 'elected', 'cy' => 'vacated'] as $n => $status) {
            $members[$n] = $this->row('legislature_members', ['legislature_id' => $leg, 'user_id' => $this->p[$n], 'status' => $status]);
        }
        $this->row('legislature_members', ['legislature_id' => (string) Str::uuid(), 'user_id' => $this->p['outsider'], 'status' => 'seated']);
        app(CivicSignals::class)->voteCalled($this->row('chamber_votes', ['body_type' => 'legislature', 'legislature_id' => $leg]));
        [$signal, $who] = $this->reached('vote');
        $this->assertSame(['ann', 'bo'], $this->names($who));
        $this->assertSame('/legislatures/'.$leg, json_decode($signal->route, true)['open']);

        DB::table('notifier_signals')->delete();
        $committee = (string) Str::uuid();
        $this->row('committee_seats', ['committee_id' => $committee, 'member_id' => $members['bo'], 'status' => 'assigned']);
        $this->row('committee_seats', ['committee_id' => $committee, 'member_id' => $members['ann'], 'status' => 'vacated']);
        app(CivicSignals::class)->voteCalled($this->row('chamber_votes', ['body_type' => 'committee', 'body_id' => $committee, 'legislature_id' => $leg]));
        $this->assertSame(['bo'], $this->names($this->reached('vote')[1]));
    }

    public function test_a_called_committee_meeting_reaches_the_members_seated_on_it(): void
    {
        $leg = (string) Str::uuid();
        $committee = (string) Str::uuid();
        foreach (['di', 'ed'] as $n) {
            $m = $this->row('legislature_members', ['legislature_id' => $leg, 'user_id' => $this->p[$n], 'status' => 'seated']);
            $this->row('committee_seats', ['committee_id' => $committee, 'member_id' => $m, 'status' => 'assigned']);
        }
        $meeting = $this->row('committee_meetings', ['committee_id' => $committee, 'scheduled_for' => '2027-01-05 10:00:00']);
        app(CivicSignals::class)->meetingCalled($meeting);
        [$signal, $who] = $this->reached('meeting');
        $this->assertSame(['di', 'ed'], $this->names($who));
        $this->assertSame('/rooms/committee/'.$meeting, json_decode($signal->route, true)['open']);
        $this->assertStringContainsString('2027-01-05 10:00', (string) $signal->body);
    }

    public function test_a_set_hearing_reaches_the_parties_the_filer_and_the_panel(): void
    {
        $panel = (string) Str::uuid();
        $case = $this->row('cases', ['panel_id' => $panel, 'filed_by_user_id' => $this->p['ann']]);
        $this->row('case_parties', ['case_id' => $case, 'party_user_id' => $this->p['bo']]);
        $this->row('case_parties', ['case_id' => $case, 'party_user_id' => $this->p['outsider'], 'status' => 'withdrawn']);
        $this->row('panel_judges', ['panel_id' => $panel, 'user_id' => $this->p['cy']]);
        app(CivicSignals::class)->hearingSet($case);
        [$signal, $who] = $this->reached('hearing');
        $this->assertSame(['ann', 'bo', 'cy'], $this->names($who));
        $this->assertSame('/cases/'.$case, json_decode($signal->route, true)['open']);
    }

    public function test_a_jury_order_reaches_the_people_it_summons(): void
    {
        $case = $this->row('cases', []);
        $jury = $this->row('juries', ['case_id' => $case]);
        foreach (['di', 'ed', 'sim'] as $n) {
            $this->row('jury_members', ['jury_id' => $jury, 'user_id' => $this->p[$n]]);
        }
        app(CivicSignals::class)->juryOrdered($jury);
        [$signal, $who] = $this->reached('jury');
        $this->assertSame(['di', 'ed'], $this->names($who));
        $this->assertSame('/cases/'.$case, json_decode($signal->route, true)['open']);
    }

    public function test_a_petition_threshold_reaches_its_maker_and_signers_and_quiet_hours_hold_it(): void
    {
        app(NotificationSettings::class)->save($this->p['bo'], ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);
        $petition = $this->row('petitions', ['creator_user_id' => $this->p['ann']]);
        $this->row('petition_signatures', ['petition_id' => $petition, 'user_id' => $this->p['bo']]);
        $this->row('petition_signatures', ['petition_id' => $petition, 'user_id' => $this->p['outsider'], 'revoked_at' => now()]);
        app(CivicSignals::class)->petitionThreshold($petition);
        [$signal, $who] = $this->reached('petition');
        $this->assertSame(['ann', 'bo'], $this->names($who));
        $this->assertSame('/civic/petitions/'.$petition, json_decode($signal->route, true)['open']);
        // Quiet hours apply: Bo's signal waits; Ann's goes.
        $bo = DB::table('notifier_deliveries')->where('signal_id', $signal->id)->where('user_id', $this->p['bo'])->get();
        $this->assertTrue($bo->every(fn ($r) => $r->decision === 'held' && $r->reason === 'quiet_hours'));
        $ann = DB::table('notifier_deliveries')->where('signal_id', $signal->id)->where('user_id', $this->p['ann'])->get();
        $this->assertTrue($ann->isNotEmpty() && $ann->every(fn ($r) => $r->decision !== 'held'));
        $this->assertSame('sent', $ann->firstWhere('channel', 'screen')->decision);
    }

    public function test_each_civic_service_calls_the_hook_at_its_event(): void
    {
        $pins = [
            'app/Services/ElectionLifecycleService.php' => "CivicSignals::after('ballotOpened', (string) \$fresh->id)",
            'app/Services/ChamberVoteService.php' => "CivicSignals::after('voteCalled', (string) \$vote->id)",
            'app/Domain/Forms/Handlers/CommitteeMeetingCall.php' => "CivicSignals::after('meetingCalled', (string) \$meeting->id)",
            'app/Services/Legislature/CommitteeService.php' => "CivicSignals::after('meetingCalled', (string) \$meeting->id)",
            'app/Domain/Forms/Handlers/HearingOrder.php' => "CivicSignals::after('hearingSet', (string) \$case->id)",
            'app/Domain/Forms/Handlers/JurySelectionOrder.php' => "CivicSignals::after('juryOrdered', (string) \$jury->id)",
            'app/Services/PetitionService.php' => "CivicSignals::after('petitionThreshold', (string) \$petition->id)",
        ];
        foreach ($pins as $file => $call) {
            $this->assertStringContainsString($call, (string) file_get_contents(base_path($file)), $file);
        }
        // The ballot hook fires only for the two ballot windows.
        $this->assertMatchesRegularExpression('/in_array\(\$to, \[Election::STATUS_APPROVAL_OPEN, Election::STATUS_RANKED_OPEN\], true\)\) \{\s*\\\\App\\\\Services\\\\Notifier\\\\CivicSignals::after/',
            (string) file_get_contents(base_path('app/Services/ElectionLifecycleService.php')));
        // The hook runs after the commit and never stops the civic act.
        DB::beginTransaction();
        CivicSignals::after('hearingSet', (string) Str::uuid());
        DB::commit();
        $this->assertSame(0, DB::table('notifier_signals')->count());
    }
}
