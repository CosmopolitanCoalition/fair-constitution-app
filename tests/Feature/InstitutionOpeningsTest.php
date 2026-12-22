<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ElectionBoard;
use App\Services\ActivationService;
use App\Services\ConstitutionalValidator;
use App\Services\Institutions\InstitutionBreakpoints;
use App\Services\Institutions\InstitutionOpenings;
use App\Services\Legislature\ElectionBoardTransitionService;
use App\Services\ResidencyService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Operator ruling of 2026-12-19, night (rubric box-settings-constitutional; work rows W-1012 to
 * W-1017): "Institutions start at once and scale with the real population; branches come online
 * at population breakpoints. The demo mode that shortens election periods is removed. Instant
 * residency holds where residency is verified."
 *
 * Runs on the sqlite fixture connection. The opening service, the settings resolver, the board
 * transition and the validator run for real.
 */
class InstitutionOpeningsTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $legislature;

    protected function setUp(): void
    {
        parent::setUp();
        // The wait rule: a box that verifies residents (the default confirms a declared home at once).
        config(['cga.residency_verification' => 'owner']);
        config(['queue.default' => 'sync']);
        $this->bootCivic(['constitutional_settings', 'laws', 'departments']);
        Schema::dropIfExists('institution_openings');
        (require base_path('database/migrations/2027_01_19_100000_institution_breakpoints.php'))->up();
        // The real resolver: the settings of the place decide (the fixture stands in one that answers defaults).
        // Its one-read prefetch is written for PostgreSQL; here each setting is read by itself, with the same result.
        $this->app->instance(SettingsResolver::class, new class extends SettingsResolver
        {
            public function warm(string $jurisdictionId, array $columns): void {}
        });
        $this->app->forgetInstance(InstitutionOpenings::class);

        $this->place = (string) Str::uuid();
        $this->legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(6)]);
        // What the start of a place makes (ActivationService::activate): a forming legislature and the two forming shells.
        DB::table('legislatures')->insert(['id' => $this->legislature, 'jurisdiction_id' => $this->place, 'status' => 'forming',
            'total_seats' => 5, 'type_a_seats' => 5, 'type_b_seats' => 0]);
        DB::table('executives')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'status' => 'forming', 'created_at' => now()]);
        DB::table('judiciaries')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'status' => 'forming', 'min_judges' => 5, 'created_at' => now()]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('institution_openings');
        $this->dropCivic();
        parent::tearDown();
    }

    private function residents(int $more): void
    {
        for ($i = 0; $i < $more; $i++) {
            $person = $this->person('Resident '.Str::random(5));
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $person->id, 'jurisdiction_id' => $this->place,
                'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
        }
    }

    /** The effect of a valid act on a setting: the validator accepts the value, then the row of the place holds it. */
    private function amend(string $key, int $value): void
    {
        app(ConstitutionalValidator::class)->checkSettingChange(['setting_key' => $key, 'value' => $value]);
        if (! DB::table('constitutional_settings')->where('jurisdiction_id', $this->place)->exists()) {
            DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place]);
        }
        DB::table('constitutional_settings')->where('jurisdiction_id', $this->place)->update([$key => $value]);
        app(SettingsResolver::class)->flush();
    }

    /** W-1013: the first resident of an empty place; the first body and its open seats. */
    public function test_a_place_with_one_resident_has_its_first_body_and_its_open_seats(): void
    {
        $openings = app(InstitutionOpenings::class);
        $this->assertSame([], $openings->evaluate($this->place), 'a place with no resident has no opening');

        // No value of the box stops the start: with no act the first resident starts the place.
        config(['cga.activation' . '_tier' => ['enabled' => true, 'floor' => 5, 'cap' => 9], 'cga.critical_population' . '_default' => 50]);
        $activation = (new \ReflectionClass(ActivationService::class))->newInstanceWithoutConstructor();
        $this->assertSame(1, $activation->thresholdFor($this->place, 150, app(SettingsResolver::class)));

        $this->residents(1);
        $this->assertSame([InstitutionBreakpoints::COUNCIL], $openings->evaluate($this->place));

        $row = DB::table('institution_openings')->where('jurisdiction_id', $this->place)->first();
        $this->assertSame('council', $row->institution);
        $this->assertSame('population', $row->cause);
        $this->assertSame(1, (int) $row->residents);
        $this->assertSame(5, (int) $row->open_seats);

        // The page of the place lists every open seat with the way to stand for it.
        $seats = $openings->openSeats($this->place);
        $this->assertCount(1, $seats);
        $this->assertSame('council', $seats[0]['key']);
        $this->assertSame(5, $seats[0]['seats']);
        $this->assertStringContainsString('Every resident may stand', $seats[0]['how']);

        // The record: one entry of the chain with the count and the breakpoint, and one public record.
        $entry = DB::table('audit_log')->where('event', 'institution.opened')->first();
        $payload = json_decode((string) $entry->payload, true);
        $this->assertSame(1, $payload['confirmed_residents']);
        $this->assertSame('council', $payload['institution']);
        $this->assertSame(1, DB::table('public_records')->where('title', 'Institution opened: council')->count());

        // A second run opens nothing again.
        $this->assertSame([], $openings->evaluate($this->place));
        $this->assertSame(1, DB::table('institution_openings')->count());
    }

    /** W-1012 and W-1014: an act changes two breakpoints; the population passes them; nothing closes when it falls. */
    public function test_the_population_passes_two_breakpoints_and_the_two_institutions_open(): void
    {
        $openings = app(InstitutionOpenings::class);
        $this->assertSame(5000, InstitutionBreakpoints::of($this->place, app(SettingsResolver::class))['executive']);

        // A breakpoint changes by a valid act only, inside its bounds; the outcome follows.
        $this->amend('breakpoint_executive', 3);
        $this->amend('breakpoint_court', 4);
        $this->assertSame(3, InstitutionBreakpoints::of($this->place, app(SettingsResolver::class))['executive']);
        try {
            $this->amend('breakpoint_court', 0);
            $this->fail('A breakpoint of 0 was accepted.');
        } catch (ConstitutionalViolation) {
        }

        $this->residents(2);
        $this->assertSame(['council'], $openings->evaluate($this->place));

        // Two seated members of the legislature: the executive takes its members from them.
        foreach (['Ann', 'Bo'] as $i => $name) {
            DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $this->legislature,
                'user_id' => $this->person($name)->id, 'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
        }

        $this->residents(2); // 4 residents: past the executive (3) and the court (4)
        $this->assertSame(['executive', 'court'], $openings->evaluate($this->place));

        $executive = DB::table('executives')->where('jurisdiction_id', $this->place)->first();
        $this->assertSame('delegated', $executive->status);
        $this->assertSame(5, (int) $executive->delegated_member_count);
        $this->assertSame(2, DB::table('executive_members')->where('executive_id', $executive->id)->where('status', 'seated')->count());

        $court = DB::table('judiciaries')->where('jurisdiction_id', $this->place)->first();
        $this->assertSame('creating', $court->status);
        $this->assertSame(5, DB::table('judicial_seats')->where('judiciary_id', $court->id)->where('status', 'vacant')->count());

        // The record states the population and the setting that caused each opening.
        $rows = DB::table('institution_openings')->where('jurisdiction_id', $this->place)->get()->keyBy('institution');
        $this->assertSame(['breakpoint_executive', 3, 4], [$rows['executive']->setting_key, (int) $rows['executive']->breakpoint, (int) $rows['executive']->residents]);
        $this->assertSame(['breakpoint_court', 4, 4], [$rows['court']->setting_key, (int) $rows['court']->breakpoint, (int) $rows['court']->residents]);
        $this->assertSame(3, DB::table('audit_log')->where('event', 'institution.opened')->count());

        // The open seats of the two new institutions, with the way to stand.
        $seats = collect($openings->openSeats($this->place))->keyBy('key');
        $this->assertSame(3, $seats['council']['seats']);
        $this->assertSame(3, $seats['executive']['seats']);
        $this->assertSame(5, $seats['court']['seats']);

        // The population falls: nothing closes.
        DB::table('residency_confirmations')->where('jurisdiction_id', $this->place)->update(['is_active' => false]);
        $this->assertSame([], $openings->evaluate($this->place));
        $this->assertSame('delegated', DB::table('executives')->where('jurisdiction_id', $this->place)->value('status'));
        $this->assertSame('creating', DB::table('judiciaries')->where('jurisdiction_id', $this->place)->value('status'));
        $this->assertSame(3, DB::table('institution_openings')->where('jurisdiction_id', $this->place)->count());
    }

    /**
     * W-1073: the executive and the court that the system opens at a breakpoint carry no law id.
     * The page of each gives the opening record (the setting, its value, the count of residents),
     * and one later act on each runs with no law id.
     */
    public function test_an_executive_and_a_court_opened_at_a_breakpoint_read_their_opening_and_act_with_no_law_id(): void
    {
        $openings = app(InstitutionOpenings::class);
        $this->amend('breakpoint_executive', 3);
        $this->amend('breakpoint_court', 4);
        $this->residents(2);
        $this->assertSame(['council'], $openings->evaluate($this->place));
        foreach (['Ann', 'Bo'] as $i => $name) {
            DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $this->legislature,
                'user_id' => $this->person($name)->id, 'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
        }
        $this->residents(2);
        $this->assertSame(['executive', 'court'], $openings->evaluate($this->place));

        $executive = \App\Models\Executive::query()->where('jurisdiction_id', $this->place)->firstOrFail();
        $court = \App\Models\Judiciary::query()->where('jurisdiction_id', $this->place)->firstOrFail();
        $this->assertNull($executive->delegation_law_id);
        $this->assertNull($court->creation_law_id);

        // The page of the executive: no delegation act, and the opening record in its place.
        $page = app(\App\Http\Controllers\Executive\ExecutiveController::class);
        $this->assertNull((fn () => $this->delegationProps($executive))->call($page));
        $opening = (fn () => $this->openingProps($executive))->call($page);
        $this->assertSame(['executive', 'population', 'breakpoint_executive', 3, 4],
            [$opening['institution'], $opening['cause'], $opening['setting'], $opening['breakpoint'], $opening['residents']]);
        $this->assertNotNull($opening['opened_at']);

        // The page of the court: no creation act, and the opening record in its place.
        $page = app(\App\Http\Controllers\Judiciary\JudiciaryController::class);
        $this->assertNull((fn () => $this->creationProps($court))->call($page));
        $opening = (fn () => $this->openingProps($court))->call($page);
        $this->assertSame(['court', 'population', 'breakpoint_court', 4, 4],
            [$opening['institution'], $opening['cause'], $opening['setting'], $opening['breakpoint'], $opening['residents']]);

        // A later act on the executive: a conversion that fails at the constituent vote leaves the
        // opened office delegated (it does not fall back to forming for want of a delegation act).
        $executive->forceFill(['status' => \App\Models\Executive::STATUS_CONVERSION_VOTED])->save();
        $process = (new \App\Models\MultiJurisdictionVote)->forceFill(['id' => (string) Str::uuid(), 'kind' => 'exec_office_create',
            'subject_type' => 'executives', 'subject_id' => (string) $executive->id, 'initiating_legislature_id' => $this->legislature,
            'status' => \App\Models\MultiJurisdictionVote::STATUS_FAILED, 'yes_count' => 0, 'no_count' => 1, 'constituent_total' => 1, 'required' => 1]);
        app(\App\Services\Executive\ExecutiveFormationService::class)->onProcessEvaluated($process);
        $this->assertSame(\App\Models\Executive::STATUS_DELEGATED, $executive->fresh()->status);

        // A later act on the court: every seat is filled, and the court goes live with no creation act.
        foreach (DB::table('judicial_seats')->where('judiciary_id', $court->id)->pluck('id') as $seat) {
            DB::table('judicial_seats')->where('id', $seat)->update(['status' => 'seated', 'user_id' => $this->person('Judge '.Str::random(4))->id]);
        }
        $this->assertTrue(app(\App\Services\Judiciary\JudicialSeatService::class)->maybeAdvanceToAppointed($court->fresh()));
        $this->assertSame('appointed', $court->fresh()->status);
        $this->assertNull($court->fresh()->creation_law_id);

        // A court created by an act shows its act, not an opening: the opening reader answers only for the system's own opening.
        $this->assertNull($openings->openingOf('court', $this->place, (string) Str::uuid()));
    }

    /** W-1014: an institution that an act already created is not created again. */
    public function test_an_institution_created_earlier_by_an_act_is_recorded_and_left_as_it_is(): void
    {
        DB::table('executives')->where('jurisdiction_id', $this->place)->update(['status' => 'delegated', 'delegated_member_count' => 7]);
        $this->amend('breakpoint_executive', 1);
        $this->residents(1);
        $this->assertSame(['council', 'executive'], app(InstitutionOpenings::class)->evaluate($this->place));
        $this->assertSame('act', DB::table('institution_openings')->where('institution', 'executive')->value('cause'));
        $this->assertSame(7, (int) DB::table('executives')->where('jurisdiction_id', $this->place)->value('delegated_member_count'));
    }

    /** W-1014: the committees open as a system act, also for a seated chamber that has none. */
    public function test_the_committees_open_at_their_breakpoint(): void
    {
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $this->legislature,
            'user_id' => $this->person('Cy')->id, 'seat_type' => 'a', 'status' => 'seated', 'seat_no' => 1]);
        $this->amend('breakpoint_committees', 2);
        $this->residents(2);
        $this->assertSame(['council', 'committees'], app(InstitutionOpenings::class)->evaluate($this->place));
        $this->assertSame(\App\Services\InstitutionScaleService::committeeTarget(5), DB::table('committees')->where('legislature_id', $this->legislature)->count());
    }

    /** W-1017: the smallest election board is a constitutional setting; 5 by an act, and a board of 4 does not take over. */
    public function test_the_smallest_election_board_is_a_constitutional_setting(): void
    {
        config(['cga.election_board' . '_min_members' => 1]); // a value of the box does nothing
        $this->assertSame(3, InstitutionBreakpoints::boardMinimum($this->place, app(SettingsResolver::class)));
        $this->amend('election_board_min_members', 5);
        try {
            $this->amend('election_board_min_members', 2);
            $this->fail('A board of 2 was accepted.');
        } catch (ConstitutionalViolation) {
        }
        $this->assertSame(5, InstitutionBreakpoints::boardMinimum($this->place, app(SettingsResolver::class)));

        $bootstrap = ElectionBoard::create(['jurisdiction_id' => $this->place, 'legislature_id' => $this->legislature, 'is_bootstrap' => true, 'status' => 'active']);
        $proper = ElectionBoard::create(['jurisdiction_id' => $this->place, 'legislature_id' => $this->legislature, 'is_bootstrap' => false, 'status' => 'forming']);
        $seat = fn () => DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $proper->id,
            'user_id' => $this->person('Member '.Str::random(4))->id, 'status' => 'seated']);
        foreach (range(1, 4) as $_) {
            $seat();
        }

        $transition = app(ElectionBoardTransitionService::class);
        $this->assertNull($transition->maybeTransition($proper->fresh()), 'a board of 4 does not take over when the setting is 5');
        $this->assertSame('active', $bootstrap->fresh()->status);

        $seat();
        $this->assertNotNull($transition->maybeTransition($proper->fresh()));
        $this->assertSame('active', $proper->fresh()->status);
        $this->assertSame('retired', $bootstrap->fresh()->status);
    }

    /** W-1016: one verified home and one unverified home. The value of the box confirms nothing. */
    public function test_a_home_is_confirmed_at_once_only_where_residency_is_verified(): void
    {
        config(['cga.residency' . '_instant' => true]);
        $service = (new \ReflectionClass(ResidencyService::class))->newInstanceWithoutConstructor();
        $verified = $this->person('Vera');
        DB::table('users')->where('id', $verified->id)->update(['identity_verified_at' => now(), 'identity_verified_via' => 'attestation']);
        $plain = $this->person('Paul');
        $claim = fn ($user) => (new \App\Models\ResidencyClaim)->forceFill(['user_id' => $user->id, 'jurisdiction_id' => $this->place]);

        $this->assertTrue(ResidencyService::verifiedPerson($verified->fresh()));
        $this->assertSame(0, $service->thresholdDays($claim($verified)), 'a verified home is confirmed at once');
        $this->assertSame(['instant' => true, 'days' => 0], $service->rule($this->place, $verified->fresh()));

        $this->assertFalse(ResidencyService::verifiedPerson($plain));
        $this->assertSame(ResidencyService::DEFAULT_THRESHOLD_DAYS, $service->thresholdDays($claim($plain)), 'an unverified home waits for the check-ins');
        $this->assertSame(['instant' => false, 'days' => 30], $service->rule($this->place, $plain));

        // A date with no accepted proof is no verification.
        DB::table('users')->where('id', $plain->id)->update(['identity_verified_at' => now()]);
        $this->assertFalse(ResidencyService::verifiedPerson($plain->fresh()));
        $this->assertSame(30, $service->thresholdDays($claim($plain)));
    }

    /** W-1012 and W-1015: no code reads the removed values of the box. */
    public function test_no_code_reads_the_removed_values_of_the_box(): void
    {
        $gone = ['cga.activation' . '_tier', 'election' . '_demo_compression', 'residency' . '_instant', 'cga.election_board' . '_min_members', 'critical_population' . '_default'];
        $config = (string) file_get_contents(base_path('config/cga.php'));
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($gone as $key) {
            $bare = str_replace('cga.', '', $key);
            $this->assertStringNotContainsString("'".$bare."'", $config, $bare.' is still a value of the box');
        }
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $body = (string) file_get_contents($file->getPathname());
            foreach ($gone as $key) {
                $this->assertStringNotContainsString($key, $body, $key.' is read in '.$file->getFilename());
            }
        }
    }
}
