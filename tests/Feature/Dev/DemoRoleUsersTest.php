<?php

namespace Tests\Feature\Dev;

use App\Models\User;
use App\Services\Dev\RoleUsers;
use App\Services\RoleService;
use App\Support\GameMode;
use App\Support\InstanceClass;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Plan item PLAN-user-types (row W-0795): demo:role-users takes one made-up person per role.
 *
 *   - a person is taken only when RoleService gives the role, only when made up, and only once;
 *   - --fill makes the missing offices through the real forms: a Speaker by ballot, a committee with
 *     its chair, an administrative office, an organization with a delegate, an advocate, a guest of
 *     a household. A second run makes nothing new;
 *   - a live box refuses the command and changes nothing; a chamber with a real account is left alone;
 *   - the sign-in lines go to a new file of mode 600 and never to the output.
 *
 * Runs on the sqlite fixture tables made from the baseline (Flows/Concerns).
 */
class DemoRoleUsersTest extends TestCase
{
    use MoreFlowSupport;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
        $this->pgTables(['endorsement_requests']);
        Schema::dropIfExists('invites');
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['household_link_invites', 'household_members', 'households'] as $t) {
            Schema::dropIfExists($t);
        }
        foreach (['2026_12_13_120000_create_households', '2026_12_15_110000_household_relationship_roles_and_link_invites'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The migration after the baseline: a replacement on a board serves the rest of the term (W-1056).
        foreach (['terms' => 'replaces_term_id'] as $table => $column) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, fn ($t) => $t->uuid($column)->nullable());
            }
        }
        // The published training of the two tracks as a box holds it, so the gate asks for it and the people pass it.
        Schema::dropIfExists('education_progress');
        Schema::create('education_progress', function ($t) {
            $t->uuid('user_id');
            $t->uuid('module_id');
            $t->string('state');
            $t->integer('score_pct')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'module_id']);
        });
        foreach (DB::table('education_tracks')->get() as $track) {
            DB::table('education_modules')->where('track_id', $track->id)->update(['key' => config("cga.education.content.{$track->key}.modules.0.key")]);
        }
        InstanceClass::override(InstanceClass::SCALE_DEMO);
        $this->out = sys_get_temp_dir().'/role-users-'.Str::random(12);
    }

    protected function tearDown(): void
    {
        @unlink($this->out);
        InstanceClass::flush();
        $this->dropCivic();
        parent::tearDown();
    }

    private function madeUp(string $name): User
    {
        $user = $this->person($name);
        DB::table('users')->where('id', $user->id)->update(['email' => 'sim-'.Str::random(20).'@demo.invalid']);

        return $user->refresh();
    }

    /** @return array{string, string, list<User>} legislature, place, members: a chamber of five with sixteen more residents and a court */
    private function town(?User $extraMember = null): array
    {
        $members = array_map(fn ($n) => $this->madeUp("Member $n"), range(1, $extraMember ? 4 : 5));
        $residents = array_map(fn ($n) => $this->madeUp("Resident $n"), range(1, 16));
        $members = $extraMember ? [...$members, $extraMember] : $members;
        $place = $this->realPlace('Riverton', [...$members, ...$residents]);
        [$legislature] = $this->realChamber($members, $place);
        DB::table('judiciaries')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'type' => 'appointed', 'status' => 'appointed',
            'created_at' => now(), 'updated_at' => now()]);

        return [$legislature, $place, $members];
    }

    public function test_every_kind_names_a_role_the_derivation_can_give_and_every_lookup_runs(): void
    {
        $this->assertSame([], array_diff(array_values(RoleUsers::KINDS), RoleService::derivableRoles()));
        // R-01 to R-03 and R-05 come with every resident, so no kind of their own.
        $this->assertSame(['R-01', 'R-02', 'R-03', 'R-05'], array_values(array_diff(RoleService::derivableRoles(), array_values(RoleUsers::KINDS))));
        [, $place] = $this->town();
        $people = app(RoleUsers::class);
        $this->assertSame(['member', 'resident'], array_keys($people->adopt(RoleUsers::kinds(), $place)));
        $this->assertSame('nobody on this box holds it', $people->why['juror']);
        $this->assertCount(count(RoleUsers::kinds()) - 2, $people->why);
    }

    public function test_fill_makes_the_missing_offices_through_the_forms_and_each_person_holds_the_role(): void
    {
        [$legislature, $place, $members] = $this->town();
        // One member stands in an open election, so there is a candidate to endorse.
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'kind' => 'general', 'status' => 'approval_open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'election_id' => $election, 'user_id' => $members[4]->id, 'status' => 'registered', 'created_at' => now(), 'updated_at' => now()]);
        $people = app(RoleUsers::class);
        $people->fill(RoleUsers::FILLABLE, $place);
        $found = $people->adopt([...RoleUsers::FILLABLE, 'member', 'resident'], $place);

        foreach (RoleUsers::FILLABLE as $kind) {
            $this->assertArrayHasKey($kind, $found, $kind.': '.($people->why[$kind] ?? '').' '.json_encode($this->reported));
            $this->assertTrue($people->holds($found[$kind], $kind), $kind);
        }
        $this->assertCount(count($found), array_unique(array_map(fn (User $u) => (string) $u->id, $found)), 'no person twice');
        // The records came through the forms: each act stands on the chain.
        foreach (['F-LEG-008', 'F-LEG-009', 'F-SPK-005', 'F-LEG-011', 'F-LEG-012', 'F-LEG-013', 'F-IND-012', 'F-IND-013', 'F-ORG-001', 'F-ORG-002', 'F-ORG-011', 'F-IND-015'] as $form) {
            $this->assertTrue(DB::table('audit_log')->where('ref', $form)->where('rejected', false)->exists(), $form);
        }
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-EDU-001')->exists(), 'the training gate was armed');
        $this->assertFalse(DB::table('audit_log')->where('rejected', true)->exists());

        $count = fn () => [DB::table('committees')->count(), DB::table('organizations')->count(), DB::table('households')->count(), DB::table('chamber_votes')->count(), DB::table('advocates')->count()];
        $before = $count();
        $speaker = DB::table('legislatures')->where('id', $legislature)->value('speaker_id');
        $this->assertSame(0, Artisan::call('demo:role-users', ['--fill' => true, '--place' => $place, '--out' => $this->out,
            '--kinds' => implode(',', RoleUsers::FILLABLE)]), Artisan::output());
        $this->assertSame($before, $count(), 'a second run makes nothing new');
        $this->assertSame($speaker, DB::table('legislatures')->where('id', $legislature)->value('speaker_id'));
    }

    public function test_the_sign_in_lines_go_to_a_new_file_of_mode_600_and_never_to_the_output(): void
    {
        [, , $members] = $this->town();
        $this->assertSame(0, Artisan::call('demo:role-users', ['--out' => $this->out]));
        $text = Artisan::output();
        $this->assertStringContainsString("member\tfound\t", $text);
        $this->assertStringContainsString("total\t2 of ".count(RoleUsers::kinds()), $text);
        $lines = array_map(fn ($l) => explode("\t", $l), file($this->out, FILE_IGNORE_NEW_LINES));
        $this->assertSame(['member', 'resident'], array_column($lines, 0));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('600', decoct(fileperms($this->out) & 0777));
        }
        foreach ($lines as [$kind, $login, $secret, $roles]) {
            $user = User::query()->where('email', $login)->firstOrFail();
            $this->assertTrue(Hash::check($secret, $user->password), $kind);
            $this->assertContains(RoleUsers::KINDS[$kind], explode(',', $roles));
            $this->assertStringNotContainsString($login, $text);
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertContains($lines[0][1], array_map(fn (User $u) => $u->email, $members));
        // The file is never written over.
        $this->assertSame(1, Artisan::call('demo:role-users', ['--out' => $this->out]));
    }

    public function test_a_live_box_refuses_and_changes_nothing(): void
    {
        [, $place] = $this->town();
        InstanceClass::override(InstanceClass::PRODUCTION);
        $this->assertFalse(GameMode::isSandbox());
        $before = $this->everything();
        $this->assertSame(1, Artisan::call('demo:role-users', ['--fill' => true, '--place' => $place, '--out' => $this->out]));
        $this->assertStringContainsString('REFUSED', Artisan::output());
        $this->assertSame($before, $this->everything());
        $this->assertFileDoesNotExist($this->out);
    }

    public function test_a_real_account_is_never_taken_and_nobody_votes_in_its_name(): void
    {
        $real = $this->person('Ann'); // an address that is not .invalid
        [$legislature, $place] = $this->town($real);
        $people = app(RoleUsers::class);
        $people->fill(['speaker'], $place);
        $this->assertStringContainsString('real account', $people->why['speaker']);
        $this->assertNull(DB::table('legislatures')->where('id', $legislature)->value('speaker_id'));
        $this->assertSame(0, DB::table('vote_casts')->count());
        DB::table('users')->where('id', '!=', $real->id)->update(['is_operator' => true]);
        $this->assertSame([], $people->adopt(['member', 'resident'], $place));
        // With no place named, a chamber with a real account is passed over.
        $this->assertNull($people->place(null));
    }
}
