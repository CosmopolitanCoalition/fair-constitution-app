<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\EngineResult;
use App\Models\AuditEntry;
use App\Models\ResidencyClaim;
use App\Models\User;
use App\Services\ConstitutionalValidator;
use App\Services\Node\FirstRun;
use App\Services\Residency\ResidentVerification;
use App\Services\ResidencyService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-1069 (the desk recommendation of rubric residency-who-verifies): a way to verify a
 * resident. The owner of a box verifies a person of the box. A verified resident vouches for a
 * person who claims a home in the same place, and the person is verified when the vouchers reach
 * the setting. First start verifies the first owner of a box. A person with no verification waits
 * the set days. A verification is never a condition of a right.
 *
 * Runs on the sqlite fixture connection. The engine, its role gate, the validator and the policy
 * class run for real. The confirmation of a home (F-IND-006) needs PostGIS, so the test holds the
 * call and reads which claim it was made for.
 */
class ResidentVerificationTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $otherPlace;

    /** @var list<string> the claims the confirmation was asked for */
    private array $confirmed = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync', 'cga.residency_verification' => 'owner']);
        $this->bootCivic(['constitutional_settings']);
        Schema::dropIfExists('residency_vouches');
        Schema::dropIfExists('resident_verifications');
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2027_01_20_100000_resident_verification.php'))->up();
        // The real resolver: the settings of the place decide (the fixture stands in one that answers defaults).
        $this->app->instance(SettingsResolver::class, new class extends SettingsResolver
        {
            public function warm(string $jurisdictionId, array $columns): void {}
        });

        $this->place = (string) Str::uuid();
        $this->otherPlace = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(6)]);
        DB::table('jurisdictions')->insert(['id' => $this->otherPlace, 'name' => 'Hillside', 'slug' => 'hillside-'.Str::random(6)]);

        $this->confirmed = [];
        $this->mock(ResidencyService::class, function (MockInterface $m) {
            $m->shouldReceive('verify')->andReturnUsing(function (ResidencyClaim $claim) {
                $this->confirmed[] = (string) $claim->id;

                return new EngineResult('F-IND-006', new AuditEntry, []);
            });
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('residency_vouches');
        Schema::dropIfExists('resident_verifications');
        $this->dropCivic();
        parent::tearDown();
    }

    private function owner(string $name): User
    {
        $owner = $this->person($name);
        DB::table('users')->where('id', $owner->id)->update(['is_operator' => true]);

        return $owner->fresh();
    }

    /** A home that waits for confirmation. */
    private function claims(User $person, string $place): ResidencyClaim
    {
        return ResidencyClaim::create(['user_id' => $person->id, 'jurisdiction_id' => $place,
            'status' => ResidencyClaim::STATUS_PING_MONITORING, 'declared_at' => now(), 'ping_consent_at' => now()]);
    }

    /** A verified resident of a place: the proof on the account and the confirmed home. */
    private function verifiedResident(string $name, string $place): User
    {
        $person = $this->person($name);
        DB::table('users')->where('id', $person->id)->update(['identity_verified_at' => now(), 'identity_verified_via' => 'attestation']);
        $this->resident($person, $place);

        return $person->fresh();
    }

    private function resident(User $person, string $place): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $person->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
        app(\App\Services\RoleService::class)->flush();
    }

    private function file(string $form, User $actor, User|string $person): EngineResult
    {
        return app(ConstitutionalEngine::class)->file($form, $actor->fresh(), ['person_id' => $person instanceof User ? (string) $person->id : $person]);
    }

    private function refused(callable $act, string $words): void
    {
        try {
            $act();
            $this->fail('The act was accepted. Expected the refusal: '.$words);
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString($words, $e->getMessage());
        }
    }

    public function test_the_owner_of_the_box_verifies_one_person_and_the_act_is_in_the_record(): void
    {
        $first = $this->owner('Olga');
        DB::table('instance_settings')->update(['first_run_owner_id' => $first->id]);
        $owner = $this->owner('Oscar');
        $paul = $this->person('Paul');
        $claim = $this->claims($paul, $this->place);
        $this->assertFalse(ResidencyService::verifiedPerson($paul));

        // A person who is not the owner does not verify.
        $this->refused(fn () => $this->file('F-IND-030', $this->person('Nina'), $paul), 'Only the owner of this box');
        $this->assertFalse(ResidencyService::verifiedPerson($paul->fresh()));

        $result = $this->file('F-IND-030', $owner, $paul);
        $this->assertSame('owner', $result->recorded['via']);
        $this->assertSame((string) $owner->id, $result->recorded['verified_by']);

        $paul = $paul->fresh();
        $this->assertSame('owner', $paul->identity_verified_via);
        $this->assertNotNull($paul->identity_verified_at);
        $this->assertTrue(ResidencyService::verifiedPerson($paul));
        $row = DB::table('resident_verifications')->where('user_id', $paul->id)->first();
        $this->assertSame('owner', $row->via);
        $this->assertSame((string) $owner->id, (string) $row->verified_by_user_id);

        // The act is in the audit chain, with the owner as the actor. The refused try is there too.
        $entry = DB::table('audit_log')->where('ref', 'F-IND-030')->where('rejected', false)->first();
        $this->assertSame('residency.person_verified', $entry->event);
        $this->assertSame((string) $owner->id, (string) $entry->actor_user_id);
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-030')->where('rejected', true)->count());

        // The home that waited is sent to confirmation at once.
        $this->assertSame([(string) $claim->id], $this->confirmed);

        // The status line of the person names the owner.
        $status = app(ResidentVerification::class)->status($paul);
        $this->assertTrue($status['verified']);
        $this->assertSame('owner', $status['via']);
        $this->assertSame('Oscar', $status['by']);

        // A second verification of the same person is refused. An owner who is not the first owner does not verify their own account.
        $this->refused(fn () => $this->file('F-IND-030', $owner, $paul), 'already verified');
        $this->refused(fn () => $this->file('F-IND-030', $owner, $owner), 'cannot verify your own account');
        $this->assertFalse(ResidencyService::verifiedPerson($owner->fresh()));
    }

    public function test_vouchers_below_the_number_do_not_verify_and_vouchers_at_the_number_do(): void
    {
        $ann = $this->verifiedResident('Ann', $this->place);
        $ben = $this->verifiedResident('Ben', $this->place);
        $paul = $this->person('Paul');
        $claim = $this->claims($paul, $this->place);
        $verification = app(ResidentVerification::class);
        $this->assertSame(2, $verification->vouchersRequired($this->place));

        // The people a verified resident may vouch for: the person who waits in the same place.
        $this->assertSame([(string) $paul->id], array_column($verification->neighbours($ann), 'id'));
        $this->assertSame([], $verification->neighbours($paul), 'a person with no verification sees no list');

        $one = $this->file('F-IND-031', $ann, $paul);
        $this->assertSame(1, $one->recorded['vouchers']);
        $this->assertFalse($one->recorded['verified']);
        $this->assertFalse(ResidencyService::verifiedPerson($paul->fresh()), 'one voucher of two does not verify');
        $this->assertSame([], $this->confirmed);
        $this->assertSame(1, $verification->status($paul->fresh())['vouchers']);

        // One vouch for each voucher and person.
        $this->refused(fn () => $this->file('F-IND-031', $ann, $paul), 'already vouch');

        // The voucher takes the vouch back, and gives it again.
        $back = $this->file('F-IND-032', $ann, $paul);
        $this->assertSame(0, $back->recorded['vouchers']);
        $this->refused(fn () => $this->file('F-IND-032', $ann, $paul), 'no vouch');
        $this->file('F-IND-031', $ann, $paul);
        $this->assertSame(1, DB::table('residency_vouches')->where('subject_user_id', $paul->id)->count(), 'one row for each voucher and person');

        $two = $this->file('F-IND-031', $ben, $paul);
        $this->assertSame(2, $two->recorded['vouchers']);
        $this->assertTrue($two->recorded['verified']);
        $paul = $paul->fresh();
        $this->assertSame('vouch', $paul->identity_verified_via);
        $this->assertTrue(ResidencyService::verifiedPerson($paul));
        $this->assertSame('vouch', DB::table('resident_verifications')->where('user_id', $paul->id)->value('via'));
        $this->assertSame([(string) $claim->id], $this->confirmed);

        // Every vouch and the taking back are in the audit chain.
        $this->assertSame(3, DB::table('audit_log')->where('ref', 'F-IND-031')->where('rejected', false)->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-032')->where('rejected', false)->count());

        // A vouch that was counted stays.
        $this->refused(fn () => $this->file('F-IND-032', $ben, $paul), 'stays in the record');
    }

    public function test_who_may_vouch_and_for_whom(): void
    {
        $ann = $this->verifiedResident('Ann', $this->place);
        $far = $this->verifiedResident('Farid', $this->otherPlace);
        $paul = $this->person('Paul');
        $this->claims($paul, $this->place);

        // Nobody vouches for themselves.
        $waiting = $this->verifiedResident('Wanda', $this->place);
        $this->refused(fn () => $this->file('F-IND-031', $waiting, $waiting), 'Nobody vouches for themselves');

        // A resident with no verification does not vouch.
        $plain = $this->person('Pia');
        $this->resident($plain, $this->place);
        $this->refused(fn () => $this->file('F-IND-031', $plain, $paul), 'Only a verified resident');

        // A verified resident of another place does not vouch.
        $this->refused(fn () => $this->file('F-IND-031', $far, $paul), 'a place where you are a resident');

        // A person with no home that waits gets no vouch.
        $this->refused(fn () => $this->file('F-IND-031', $ann, $this->person('Quinn')), 'no home that waits');

        $this->assertSame(0, DB::table('residency_vouches')->count());
        $this->assertFalse(ResidencyService::verifiedPerson($paul->fresh()));
    }

    public function test_a_voucher_who_leaves_the_place_before_the_number_is_reached_no_longer_counts(): void
    {
        // Work row W-1086.
        $ann = $this->verifiedResident('Ann', $this->place);
        $ben = $this->verifiedResident('Ben', $this->place);
        $paul = $this->person('Paul');
        $this->claims($paul, $this->place);
        $verification = app(ResidentVerification::class);

        $this->assertSame(1, $this->file('F-IND-031', $ann, $paul)->recorded['vouchers']);
        $this->assertSame(1, $verification->status($paul->fresh())['vouchers']);

        // Ann leaves the place before the number is reached. The count falls by one; the row stays.
        DB::table('residency_confirmations')->where('user_id', $ann->id)->where('jurisdiction_id', $this->place)->update(['is_active' => false]);
        $this->assertSame(0, $verification->status($paul->fresh())['vouchers']);
        $this->assertSame(1, DB::table('residency_vouches')->where('subject_user_id', $paul->id)->whereNull('withdrawn_at')->count());

        // One voucher who counts of two does not verify.
        $second = $this->file('F-IND-031', $ben, $paul);
        $this->assertSame(1, $second->recorded['vouchers']);
        $this->assertFalse($second->recorded['verified']);
        $this->assertFalse(ResidencyService::verifiedPerson($paul->fresh()));

        // A third resident vouches: two vouchers count and the person is verified. Ann's vouch is not marked as counted.
        $third = $this->file('F-IND-031', $this->verifiedResident('Cy', $this->place), $paul);
        $this->assertSame(2, $third->recorded['vouchers']);
        $this->assertTrue($third->recorded['verified']);
        $this->assertNull(DB::table('residency_vouches')->where('voucher_user_id', $ann->id)->value('counted_at'));
        $this->assertSame(2, DB::table('residency_vouches')->where('subject_user_id', $paul->id)->whereNotNull('counted_at')->count());
    }

    public function test_the_number_of_vouchers_is_the_setting_of_the_place(): void
    {
        app(ConstitutionalValidator::class)->checkSettingChange(['setting_key' => 'residency_vouchers_required', 'value' => 3]);
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'residency_vouchers_required' => 3]);
        app(SettingsResolver::class)->flush();
        $this->assertSame(3, app(ResidentVerification::class)->vouchersRequired($this->place));
        $this->assertSame(2, app(ResidentVerification::class)->vouchersRequired($this->otherPlace));

        $paul = $this->person('Paul');
        $this->claims($paul, $this->place);
        foreach (['Ann', 'Ben'] as $name) {
            $this->file('F-IND-031', $this->verifiedResident($name, $this->place), $paul);
        }
        $this->assertFalse(ResidencyService::verifiedPerson($paul->fresh()), 'two vouchers of three do not verify');
        $last = $this->file('F-IND-031', $this->verifiedResident('Cy', $this->place), $paul);
        $this->assertTrue($last->recorded['verified']);
        $this->assertTrue(ResidencyService::verifiedPerson($paul->fresh()));
    }

    public function test_first_start_verifies_the_first_owner_of_a_box_as_a_recorded_act(): void
    {
        $owner = $this->owner('Olga');
        $this->assertFalse(ResidencyService::verifiedPerson($owner));

        $this->assertTrue(app(FirstRun::class)->claimOwner((string) $owner->id));

        $owner = $owner->fresh();
        $this->assertSame('first_start', $owner->identity_verified_via);
        $this->assertTrue(ResidencyService::verifiedPerson($owner));
        $entry = DB::table('audit_log')->where('ref', 'F-IND-030')->where('rejected', false)->first();
        $this->assertNotNull($entry, 'the verification of the first owner is in the audit chain');
        $this->assertSame((string) $owner->id, (string) $entry->actor_user_id);
        $this->assertStringContainsString('first_start', (string) $entry->payload);
        $this->assertSame('first_start', app(ResidentVerification::class)->status($owner)['via']);

        // The owner field is written once: a second account does not take it and is not verified.
        $second = $this->owner('Oscar');
        $this->assertFalse(app(FirstRun::class)->claimOwner((string) $second->id));
        $this->assertFalse(ResidencyService::verifiedPerson($second->fresh()));
    }

    public function test_the_mode_of_the_box_decides_which_paths_are_open(): void
    {
        $owner = $this->owner('Olga');
        $ann = $this->verifiedResident('Ann', $this->place);
        $paul = $this->person('Paul');
        $this->claims($paul, $this->place);

        config(['cga.residency_verification' => 'owner_only']);
        $this->refused(fn () => $this->file('F-IND-031', $ann, $paul), 'residents do not vouch');
        $this->assertSame([], app(ResidentVerification::class)->neighbours($ann));
        $this->file('F-IND-030', $owner, $paul);
        $this->assertTrue(ResidencyService::verifiedPerson($paul->fresh()));

        // Nobody verifies: no act is accepted, and a proof of the owner removes no wait.
        foreach (['wait', 'office'] as $mode) {
            config(['cga.residency_verification' => $mode]);
            $this->assertFalse(ResidencyService::verifiedPerson($paul->fresh()), $mode);
            $this->refused(fn () => $this->file('F-IND-030', $owner, $this->person('Rae')), 'nobody verifies a resident');
            $this->assertTrue(ResidencyService::verifiedPerson($ann->fresh()), 'a proof from outside the box stays');
        }

        // An unknown value reads as the default: the operator's answer (work row W-1085).
        config(['cga.residency_verification' => 'something']);
        $this->assertSame('declared', ResidentVerification::mode());
    }

    /**
     * Work row W-1085, the operator's answer to residency-who-verifies (2026-12-20): residency is
     * instant where a person declares their address, and nobody verifies yet.
     */
    public function test_a_declared_home_is_confirmed_at_once_by_default_and_nobody_sees_a_pending_home(): void
    {
        $shipped = (string) file_get_contents(config_path('cga.php'));
        $this->assertStringContainsString("env('CGA_RESIDENCY_VERIFICATION', 'declared')", $shipped, 'the answer is the default of a box');

        $owner = $this->owner('Olga');
        $ann = $this->verifiedResident('Ann', $this->place);
        $paul = $this->person('Paul');
        $claim = $this->claims($paul, $this->place);
        $service = (new \ReflectionClass(ResidencyService::class))->newInstanceWithoutConstructor();

        // A box that verifies: Paul waits, and a verified resident of the place sees the name.
        $this->assertSame(ResidencyService::DEFAULT_THRESHOLD_DAYS, $service->thresholdDays($claim));
        $seen = app(ResidentVerification::class)->neighbours($ann);
        $this->assertSame(['Paul'], array_column($seen, 'name'));
        // The page says what is seen: the name, the place and the vouchers. Nothing else is sent.
        $this->assertSame(['id', 'name', 'place', 'vouchers', 'vouchers_required', 'vouched'], array_keys($seen[0]));

        config(['cga.residency_verification' => 'declared']);
        $this->assertSame(0, $service->thresholdDays($claim), 'a declared home waits for nothing');
        $this->assertSame(['instant' => true, 'days' => 0], $service->rule($this->place, $paul));
        $this->assertSame(['instant' => true, 'days' => 0], $service->rule());
        $this->assertFalse(ResidencyService::verifiedPerson($paul), 'nobody is called verified by a declaration');
        $status = app(ResidentVerification::class)->status($paul);
        $this->assertSame([true, false, false, false], [$status['at_once'], $status['verified'], $status['vouch_path'], $status['owner_path']]);

        // Nobody verifies, and no other resident is shown a pending home.
        $this->assertSame([], app(ResidentVerification::class)->neighbours($ann));
        $this->refused(fn () => $this->file('F-IND-030', $owner, $paul), 'nobody verifies a resident');
        $this->refused(fn () => $this->file('F-IND-031', $ann, $paul), 'residents do not vouch');
        $this->assertFalse(app(ResidentVerification::class)->firstOwner((string) $owner->id));
    }

    /** Work row W-1085: the residency page says who can see a home that waits, on every box. */
    public function test_the_residency_page_says_who_can_see_a_pending_home(): void
    {
        $page = (string) file_get_contents(resource_path('js/Pages/Civic/Residency.vue'));
        $this->assertStringContainsString("verification.vouch_path ? t('c_civic.residency.seen_by_verified') : t('c_civic.residency.seen_by_nobody')", $page);
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_civic.json')), true);
        foreach (['name of the person', 'name of the place', 'number of vouchers', 'do not see the address'] as $part) {
            $this->assertStringContainsString($part, $words['residency.seen_by_verified']);
        }
        $this->assertStringContainsString('only you', $words['residency.seen_by_nobody']);
    }

    public function test_a_person_with_no_verification_waits_the_set_days_and_no_right_asks_for_a_verification(): void
    {
        $service = (new \ReflectionClass(ResidencyService::class))->newInstanceWithoutConstructor();
        $plain = $this->person('Paul');
        $claim = (new ResidencyClaim)->forceFill(['user_id' => $plain->id, 'jurisdiction_id' => $this->place]);
        $this->assertSame(ResidencyService::DEFAULT_THRESHOLD_DAYS, $service->thresholdDays($claim));
        $status = app(ResidentVerification::class)->status($plain);
        $this->assertFalse($status['verified']);
        $this->assertNull($status['via']);

        // Art. I: the roles of a person (the vote, candidacy) are derived from residency alone. No
        // role, no ballot and no candidacy reads the proof.
        foreach (['app/Services/RoleService.php', 'app/Services/VoteCountingService.php', 'app/Services/ElectionLifecycleService.php',
            'app/Domain/Forms/Handlers/CandidacyDeclaration.php', 'app/Domain/Forms/Handlers/BallotCast.php'] as $file) {
            if (! is_file(base_path($file))) {
                continue;
            }
            $source = (string) file_get_contents(base_path($file));
            $this->assertStringNotContainsString('identity_verified', $source, $file);
            $this->assertStringNotContainsString('ResidentVerification', $source, $file);
            $this->assertStringNotContainsString('verifiedPerson', $source, $file);
        }
        $this->assertTrue(is_file(base_path('app/Services/RoleService.php')));

        // An unverified resident has the roles of a resident.
        $this->resident($plain, $this->place);
        $roles = app(\App\Services\RoleService::class)->rolesFor($plain->fresh());
        $this->assertContains('R-03', $roles);
        $this->assertContains('R-04', $roles);
    }
}
