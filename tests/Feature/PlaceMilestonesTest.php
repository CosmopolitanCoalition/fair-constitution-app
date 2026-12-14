<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Milestones\EconomyAchievements;
use App\Services\Milestones\PlaceMilestones;
use App\Services\Milestones\PlaceMilestoneSweep;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane milestones (W-0706): place milestones, the milestone wall, personal economy
 * achievements and the backfill. Runs on the sqlite fixture connection with hand-made
 * minimal tables. The audit chain is a recording double: its real append is PostgreSQL SQL.
 */
class PlaceMilestonesTest extends TestCase
{
    private object $audit;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['place_milestones', 'economy_achievements', 'achievement_sweep_cursors', 'marketplace_listings', 'economic_account_bindings',
            'legitimacy_snapshots', 'ubi_disbursements', 'legislatures', 'elections', 'jurisdictions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->unique();
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('kind')->default('general');
            $t->string('status')->default('certified');
            $t->timestampTz('certified_at')->nullable();
            $t->uuid('legislature_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('forming');
            $t->date('term_starts_on')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('ubi_disbursements', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestampTz('ran_at');
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('legitimacy_snapshots', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->date('as_of_date');
            $t->integer('verified_residents')->nullable();
            $t->boolean('suppressed')->default(false);
        });
        Schema::create('economic_account_bindings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id')->unique();
            $t->string('owner_type', 16);
            $t->uuid('owner_id');
            $t->timestampsTz();
        });
        Schema::create('marketplace_listings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('seller_account_id');
            $t->string('title');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_09_13_182000_achievement_sweep_cursors', '2027_01_04_190000_create_place_milestones_and_economy_achievements'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        $this->audit = new class extends AuditService {
            /** @var list<array<string, mixed>> */
            public array $entries = [];

            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $this->entries[] = ['module' => $module, 'event' => $event, 'payload' => $payload, 'actor' => $actorId, 'jurisdiction' => $jurisdictionId];

                return (new AuditEntry)->forceFill(['module' => $module, 'event' => $event, 'seq' => count($this->entries), 'hash' => '', 'rejected' => $rejected]);
            }
        };
        $this->app->instance(AuditService::class, $this->audit);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function place(string $slug, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => ucfirst($slug), 'slug' => $slug, 'parent_id' => $parent, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function election(string $place, string $certifiedAt, string $kind = 'general', ?string $legislature = null): string
    {
        $id = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $id, 'jurisdiction_id' => $place, 'kind' => $kind, 'status' => 'certified', 'certified_at' => $certifiedAt, 'legislature_id' => $legislature, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function milestones(): PlaceMilestones
    {
        return app(PlaceMilestones::class);
    }

    public function test_certifying_the_first_election_of_a_place_awards_its_milestone_with_no_user_id(): void
    {
        $earth = $this->place('earth');
        $town = $this->place('town', $earth);
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $town, 'status' => 'active', 'term_starts_on' => '2027-01-04', 'created_at' => now(), 'updated_at' => now()]);
        $election = $this->election($town, '2027-01-04 12:00:00', 'general', $legislature);

        $this->assertSame(['ACH-JUR-005', 'ACH-JUR-006'], $this->milestones()->afterCertification($election));

        $row = DB::table('place_milestones')->where('jurisdiction_id', $town)->where('milestone_key', 'ACH-JUR-005')->first();
        $this->assertNotNull($row);
        $this->assertSame($earth, (string) $row->parent_jurisdiction_id);
        $this->assertSame($election, (string) $row->source_id);
        $this->assertFalse(Schema::hasColumn('place_milestones', 'user_id'), 'A place milestone never names a person.');
        foreach ($this->audit->entries as $entry) {
            $this->assertNull($entry['actor']);
            $this->assertArrayNotHasKey('user_id', $entry['payload']);
        }

        // The F-ELB-004 handler calls this method once the certification is written.
        $handler = file_get_contents(base_path('app/Domain/Forms/Handlers/ElectionResultsCertification.php'));
        $this->assertStringContainsString('->afterCertification(', $handler);

        // The public wall shows it, with no person in the reply.
        $json = $this->getJson('/jurisdictions/town/milestones/data')->assertOk()->json();
        $this->assertSame(['ACH-JUR-005', 'ACH-JUR-006'], collect($json['items'])->pluck('id')->sort()->values()->all());
        $this->assertStringNotContainsString('user', json_encode($json));
        // The parent's wall of child places shows the same milestones with the place named.
        $children = $this->getJson('/jurisdictions/earth/milestones/data?list=children')->assertOk()->json();
        $this->assertSame('Town', $children['items'][0]['place']['name']);
        $this->get('/jurisdictions/town/milestones', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Social/PlaceMilestones');
        $this->getJson('/jurisdictions/nowhere/milestones/data')->assertNotFound();
    }

    public function test_a_second_certification_awards_nothing(): void
    {
        $town = $this->place('town');
        $first = $this->election($town, '2027-01-04 12:00:00');
        $this->assertSame(['ACH-JUR-005'], $this->milestones()->afterCertification($first));
        $entries = count($this->audit->entries);

        $second = $this->election($town, '2032-01-04 12:00:00');
        $this->assertSame([], $this->milestones()->afterCertification($second));
        $this->assertSame([], $this->milestones()->afterCertification($first));
        $this->assertSame(1, DB::table('place_milestones')->where('jurisdiction_id', $town)->count());
        $this->assertSame($entries, count($this->audit->entries), 'Nothing new is sealed.');

        // An organization board election is not a public first.
        $other = $this->place('other');
        $this->assertSame([], $this->milestones()->afterCertification($this->election($other, '2027-02-01 00:00:00', 'org_board_owner')));
    }

    public function test_a_stipend_run_awards_the_first_stipend_milestone(): void
    {
        $town = $this->place('town');
        $this->assertFalse($this->milestones()->afterStipendRun($town), 'No run, no milestone.');
        DB::table('ubi_disbursements')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'ran_at' => '2027-01-04 10:00:00', 'created_at' => now()]);

        $this->assertTrue($this->milestones()->afterStipendRun($town));
        $this->assertFalse($this->milestones()->afterStipendRun($town), 'Once per place.');
        $this->assertTrue(DB::table('place_milestones')->where('jurisdiction_id', $town)->where('milestone_key', 'ACH-JUR-024')->exists());

        // A run written by another path is found by the sweep.
        $village = $this->place('village');
        DB::table('ubi_disbursements')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $village, 'ran_at' => '2027-01-05 10:00:00', 'created_at' => now()]);
        $this->artisan('milestones:sweep', ['--source' => 'stipend_runs'])->assertExitCode(0);
        $this->assertTrue(DB::table('place_milestones')->where('jurisdiction_id', $village)->where('milestone_key', 'ACH-JUR-024')->exists());
    }

    public function test_the_first_resident_milestone_waits_for_the_privacy_floor(): void
    {
        $town = $this->place('town');
        $snap = fn (string $date, ?int $n, bool $suppressed = false) => DB::table('legitimacy_snapshots')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'as_of_date' => $date, 'verified_residents' => $n, 'suppressed' => $suppressed]);
        $sweep = app(PlaceMilestoneSweep::class);
        $quiet = function (): void {};

        $snap('2027-01-01', 1);
        $snap('2027-01-02', 3);
        $snap('2027-01-03', 120, true);
        $sweep->runSource('resident_counts', 100, null, $quiet);
        $this->assertFalse(DB::table('place_milestones')->where('jurisdiction_id', $town)->exists(), 'Below the floor or suppressed: nothing is published.');
        $this->assertSame([], $this->getJson('/jurisdictions/town/milestones/data')->json('items'));

        $snap('2027-01-04', 5);
        $snap('2027-01-09', 150);
        $sweep->runSource('resident_counts', 100, null, $quiet);
        $first = DB::table('place_milestones')->where('jurisdiction_id', $town)->where('milestone_key', 'ACH-JUR-001')->first();
        $this->assertNotNull($first);
        $this->assertStringStartsWith('2027-01-04', (string) $first->earned_at, 'Dated by the first count at the floor.');
        $this->assertTrue(DB::table('place_milestones')->where('jurisdiction_id', $town)->where('milestone_key', 'MLS-RES-100')->exists());
        $this->assertFalse(DB::table('place_milestones')->where('jurisdiction_id', $town)->where('milestone_key', 'MLS-RES-1000')->exists());
    }

    public function test_a_personal_economy_achievement_is_private_until_shown(): void
    {
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $account = (string) Str::uuid();
        DB::table('economic_account_bindings')->insert(['id' => (string) Str::uuid(), 'account_id' => $account, 'owner_type' => 'users', 'owner_id' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('marketplace_listings')->insert(['id' => (string) Str::uuid(), 'seller_account_id' => $account, 'title' => 'Bread', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('milestones:sweep', ['--source' => 'listings'])->assertExitCode(0);
        $this->assertTrue(DB::table('economy_achievements')->where('user_id', $ann->id)->where('award_key', 'ACH-ECO-005')->exists());
        $this->assertFalse(Schema::hasTable('achievements') && DB::table('achievements')->where('user_id', $ann->id)->exists(), 'Never written to the federating ledger.');

        // Ann sees it, private by default. Bo has nothing and cannot change Ann's.
        $mine = $this->actingAs($ann)->getJson('/settings/economy-achievements/data')->assertOk()->json('earned');
        $this->assertSame('ACH-ECO-005', $mine[0]['award_key']);
        $this->assertFalse($mine[0]['shown']);
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/economy-achievements/data')->assertOk()->json('earned'));
        $this->actingAs($bo)->putJson('/settings/economy-achievements/ACH-ECO-005', ['shown' => true])->assertNotFound();

        $eco = app(EconomyAchievements::class);
        $this->assertSame([], $eco->mergeForProfile([], (string) $ann->id, false), 'Others do not see a private achievement.');
        $this->assertCount(1, $eco->mergeForProfile([], (string) $ann->id, true), 'The person sees their own.');

        $this->actingAs($ann)->putJson('/settings/economy-achievements/ACH-ECO-005', ['shown' => true])->assertOk()->assertJsonPath('earned.0.shown', true);
        $shown = $eco->mergeForProfile([], (string) $ann->id, false);
        $this->assertSame(['ACH-ECO-005'], array_column($shown, 'award_key'));

        $this->actingAs($ann)->putJson('/settings/economy-achievements/ACH-ECO-005', ['shown' => false])->assertOk();
        $this->assertSame([], $eco->mergeForProfile([], (string) $ann->id, false));

        // A second sweep writes nothing new.
        $this->artisan('milestones:sweep', ['--source' => 'listings'])->assertExitCode(0);
        $this->assertSame(1, DB::table('economy_achievements')->count());
    }

    public function test_the_backfill_reads_in_batches_and_resumes(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $slug) {
            $this->election($this->place($slug), '2027-01-0'.($i + 1).' 12:00:00');
        }
        $key = PlaceMilestoneSweep::cursorKey('elections');

        $this->artisan('milestones:sweep', ['--source' => 'elections', '--batch' => 2, '--max-batches' => 1])->assertExitCode(0);
        $this->assertSame(2, DB::table('place_milestones')->count());
        $saved = DB::table('achievement_sweep_cursors')->where('key', $key)->value('cursor');
        $this->assertNotNull($saved, 'The cursor is saved after the batch.');

        $this->artisan('milestones:sweep', ['--source' => 'elections', '--batch' => 2, '--max-batches' => 1])->assertExitCode(0);
        $this->assertSame(4, DB::table('place_milestones')->count(), 'The second run starts after the saved cursor.');

        $this->artisan('milestones:sweep', ['--source' => 'elections', '--batch' => 2])->assertExitCode(0);
        $this->assertSame(5, DB::table('place_milestones')->count());
        $this->assertNull(DB::table('achievement_sweep_cursors')->where('key', $key)->value('cursor'), 'A finished source starts from the beginning next time.');

        // A full re-run writes nothing new and seals nothing new.
        $entries = count($this->audit->entries);
        $this->artisan('milestones:sweep', ['--source' => 'elections', '--fresh' => true])->assertExitCode(0);
        $this->assertSame(5, DB::table('place_milestones')->count());
        $this->assertSame($entries, count($this->audit->entries));

        // The wall of the place pages by cursor.
        $root = $this->place('root');
        foreach (['f', 'g', 'h'] as $i => $slug) {
            $this->milestones()->award($this->place($slug, $root), 'ACH-JUR-005', '2027-02-0'.($i + 1).' 00:00:00');
        }
        $first = $this->milestones()->childWall($root, 2);
        $this->assertCount(2, $first['items']);
        $this->assertNotNull($first['next']);
        $rest = $this->milestones()->childWall($root, 2, $first['next']);
        $this->assertCount(1, $rest['items']);
        $this->assertNull($rest['next']);
        $this->assertSame('F', $rest['items'][0]['place']['name'], 'Newest first: the oldest comes last.');
    }

    public function test_every_catalog_id_matches_the_achievement_catalog(): void
    {
        foreach (array_keys(\App\Domain\Milestones\PlaceMilestoneCatalog::MILESTONES) as $key) {
            $this->assertTrue(\App\Domain\Milestones\PlaceMilestoneCatalog::matchesAchievementCatalog($key), "$key is not a jurisdiction entry of the K-2 catalog.");
        }
        $this->assertFalse(\App\Domain\Achievements\AchievementCatalog::get('ACH-JUR-024')['awaiting_ui'], 'The stipend page exists.');
        $this->assertTrue(\App\Domain\Achievements\AchievementCatalog::get('ACH-ECO-001')['awaiting_ui'], 'No page files a tax return yet.');
    }
}
