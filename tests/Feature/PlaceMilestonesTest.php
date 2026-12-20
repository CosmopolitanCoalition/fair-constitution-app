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
        $this->assertFalse(\App\Domain\Achievements\AchievementCatalog::get('ACH-ECO-001')['awaiting_ui'], 'The public finance page files a tax return.');
    }

    /**
     * W-0706: a tax return found by the sweep earns the person's achievement (the filing itself awards
     * at once, PublicFinanceTest). The other economy acts and the two public finance milestones that
     * had no award now have one.
     */
    public function test_a_tax_return_a_work_posting_a_budget_vote_and_a_budget_draft_earn_their_achievements(): void
    {
        $this->economyTables();
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $account = (string) Str::uuid();
        DB::table('economic_account_bindings')->insert(['id' => (string) Str::uuid(), 'account_id' => $account, 'owner_type' => 'users', 'owner_id' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);

        // A tax return of Ann's account.
        DB::table('tax_filings')->insert(['id' => (string) Str::uuid(), 'account_id' => $account, 'period' => '2027', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('milestones:sweep', ['--source' => 'tax_filings'])->assertExitCode(0);
        $this->assertTrue(DB::table('economy_achievements')->where('user_id', $ann->id)->where('award_key', 'ACH-ECO-001')->exists());

        // A work posting of the organization Ann is the agent of.
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Bakery', 'agent_user_id' => $ann->id]);
        DB::table('work_postings')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'title' => 'Baker', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('milestones:sweep', ['--source' => 'work_postings'])->assertExitCode(0);
        $this->assertTrue(DB::table('economy_achievements')->where('user_id', $ann->id)->where('award_key', 'ACH-ECO-007')->exists());

        // Bo, a member, votes on a budget enactment. A vote on another kind of act earns nothing.
        $member = (string) Str::uuid();
        DB::table('legislature_members')->insert(['id' => $member, 'user_id' => $bo->id]);
        [$budgetVote, $otherVote] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('chamber_vote_proposals')->insert([
            ['id' => (string) Str::uuid(), 'kind' => 'budget_enactment', 'vote_id' => $budgetVote],
            ['id' => (string) Str::uuid(), 'kind' => 'committee_creation', 'vote_id' => $otherVote],
        ]);
        DB::table('vote_casts')->insert(['id' => (string) Str::uuid(), 'vote_id' => $otherVote, 'member_id' => $member, 'value' => 'yes', 'cast_at' => now()]);
        $this->artisan('milestones:sweep', ['--source' => 'budget_votes'])->assertExitCode(0);
        $this->assertFalse(DB::table('economy_achievements')->where('user_id', $bo->id)->exists());
        DB::table('vote_casts')->insert(['id' => (string) Str::uuid(), 'vote_id' => $budgetVote, 'member_id' => $member, 'value' => 'no', 'cast_at' => now()]);
        $this->artisan('milestones:sweep', ['--source' => 'budget_votes'])->assertExitCode(0);
        $this->assertSame(['ACH-ECO-002'], DB::table('economy_achievements')->where('user_id', $bo->id)->pluck('award_key')->all());
        // The row holds the fact only: it does not say how the member voted.
        $this->assertFalse(Schema::hasColumn('economy_achievements', 'value'));

        // The F-LEG-039 handler awards the member who drafts a budget.
        $handler = (string) file_get_contents(base_path('app/Domain/Forms/Handlers/BudgetAct.php'));
        $this->assertStringContainsString("'draft' => \$this->introduced(\$actor, \$this->draft(\$legislature, \$payload))", $handler);
        $this->assertTrue(app(EconomyAchievements::class)->awardOne('ACH-ECO-003', (string) $bo->id));
        $this->assertFalse(app(EconomyAchievements::class)->awardOne('ACH-ECO-003', (string) $bo->id), 'Once per person.');

        // Every achievement stays private: nobody else sees one until the person shows it.
        $this->assertSame([], app(EconomyAchievements::class)->mergeForProfile([], (string) $ann->id, false));
        $this->assertCount(2, app(EconomyAchievements::class)->mergeForProfile([], (string) $ann->id, true));
    }

    public function test_the_first_revenue_stream_and_the_first_answered_public_request_are_place_milestones(): void
    {
        $this->economyTables();
        $town = $this->place('town');
        $stream = (string) Str::uuid();
        DB::table('revenue_streams')->insert([
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'status' => 'proposed', 'enacting_act_id' => null, 'created_at' => '2027-01-02 00:00:00'],
            ['id' => $stream, 'jurisdiction_id' => $town, 'status' => 'active', 'enacting_act_id' => (string) Str::uuid(), 'created_at' => '2027-01-05 00:00:00'],
        ]);
        DB::table('assistance_requests')->insert([
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'privacy' => 'private', 'status' => 'resolved', 'updated_at' => '2027-01-03 00:00:00'],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'privacy' => 'public', 'status' => 'open', 'updated_at' => '2027-01-04 00:00:00'],
        ]);
        $this->artisan('milestones:sweep', ['--source' => 'revenue_streams'])->assertExitCode(0);
        $this->artisan('milestones:sweep', ['--source' => 'aid_requests'])->assertExitCode(0);
        $this->assertSame(['ACH-JUR-025'], DB::table('place_milestones')->where('jurisdiction_id', $town)->pluck('milestone_key')->all(),
            'A proposed stream, a private request and an open request earn nothing.');
        $this->assertSame($stream, (string) DB::table('place_milestones')->where('jurisdiction_id', $town)->value('source_id'));

        DB::table('assistance_requests')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'privacy' => 'public', 'status' => 'resolved', 'updated_at' => '2027-01-06 00:00:00']);
        $this->artisan('milestones:sweep', ['--source' => 'aid_requests'])->assertExitCode(0);
        $json = $this->getJson('/jurisdictions/town/milestones/data')->assertOk()->json();
        $this->assertSame(['ACH-JUR-025', 'ACH-JUR-026'], collect($json['items'])->pluck('id')->sort()->values()->all());
        $this->assertStringNotContainsString('user', json_encode($json));
        $this->assertStringNotContainsString('account', json_encode($json));
        // The direct door for a revenue act: once per place.
        $village = $this->place('village');
        $this->assertTrue($this->milestones()->afterRevenueStream($village, (string) Str::uuid()));
        $this->assertFalse($this->milestones()->afterRevenueStream($village, (string) Str::uuid()));
    }

    /** W-0706: the stipend clock job calls the door after it pays a place, and the milestone shows on the public wall with no person. */
    public function test_the_stipend_job_awards_the_first_stipend_milestone_and_the_wall_shows_it(): void
    {
        $job = (string) file_get_contents(base_path('app/Jobs/Clocks/RunCivicStipendJob.php'));
        $this->assertMatchesRegularExpression('/if \(\$this->payJurisdiction\(\$jurisdictionId, \$periodDays\)\) \{.*?->afterStipendRun\(\$jurisdictionId\)/s', $job);

        $town = $this->place('town');
        DB::table('ubi_disbursements')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'ran_at' => '2027-01-04 10:00:00', 'created_at' => now()]);
        $this->assertTrue($this->milestones()->afterStipendRun($town));
        $json = $this->getJson('/jurisdictions/town/milestones/data')->assertOk()->json();
        $this->assertSame(['ACH-JUR-024'], array_column($json['items'], 'id'));
        $this->assertStringNotContainsString('user', json_encode($json));
    }

    /** No catalog entry waits for a page, every entry marked earnable has an award path, and the place page links to the wall. */
    public function test_no_catalog_entry_waits_for_a_page_and_each_economy_entry_has_an_award(): void
    {
        $waiting = array_keys(array_filter(\App\Domain\Achievements\AchievementCatalog::AWARDS, fn (array $a): bool => ($a['awaiting_ui'] ?? false) === true));
        $this->assertSame([], $waiting, 'No catalog entry carries awaiting_ui = true.');
        foreach (['ACH-ECO-001' => 'public-finance.show', 'ACH-JUR-025' => 'public-finance.show', 'ACH-JUR-024' => 'milestones.place'] as $key => $route) {
            $this->assertNotNull(app('router')->getRoutes()->getByName($route), "The page of $key exists.");
        }

        // Personal economy entries: the sweep sources and the two direct awards cover all eight.
        $awarded = array_values(array_unique(array_column(EconomyAchievements::SOURCES, 0)));
        $awarded[] = 'ACH-ECO-003'; // the F-LEG-039 handler
        sort($awarded);
        $this->assertSame(['ACH-ECO-001', 'ACH-ECO-002', 'ACH-ECO-003', 'ACH-ECO-004', 'ACH-ECO-005', 'ACH-ECO-006', 'ACH-ECO-007', 'ACH-ECO-008'], $awarded);
        $this->assertStringContainsString("awardOne('ACH-ECO-001'", (string) file_get_contents(base_path('app/Services/PublicFinance/TaxReturns.php')));
        // Place economy entries ACH-JUR-023 to 026 are all in the place catalog with a source the sweep reads.
        foreach (['ACH-JUR-023', 'ACH-JUR-024', 'ACH-JUR-025', 'ACH-JUR-026'] as $key) {
            $entry = \App\Domain\Milestones\PlaceMilestoneCatalog::get($key);
            $this->assertContains($entry['source'], \App\Domain\Milestones\PlaceMilestoneCatalog::SOURCES);
        }
        // Each milestone name and description is in the English catalogue.
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        foreach (\App\Domain\Milestones\PlaceMilestoneCatalog::MILESTONES as $key => $m) {
            foreach ([$m['name'], $m['description']] as $k) {
                $this->assertArrayHasKey(substr($k, strlen('c_personal.')), $words, "$key: $k");
            }
        }
        // The place page offers the wall.
        $home = (string) file_get_contents(resource_path('js/Pages/Jurisdictions/Home.vue'));
        $this->assertStringContainsString("'milestones'", $home);
        $this->assertStringContainsString('"/jurisdictions/{$slug}/milestones"', (string) file_get_contents(base_path('app/Support/JurisdictionContext.php')));
    }

    /** The economy tables the new sources read, with the columns those reads use. */
    private function economyTables(): void
    {
        $make = function (string $name, \Closure $columns): void {
            Schema::dropIfExists($name);
            Schema::create($name, $columns);
        };
        $make('tax_filings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id');
            $t->string('period')->nullable();
            $t->timestampsTz();
        });
        $make('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
        });
        $make('work_postings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('title');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
        });
        $make('chamber_vote_proposals', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind');
            $t->uuid('vote_id')->nullable();
        });
        $make('vote_casts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('vote_id');
            $t->uuid('member_id');
            $t->string('value');
            $t->timestampTz('cast_at')->nullable();
        });
        $make('revenue_streams', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status');
            $t->uuid('enacting_act_id')->nullable();
            $t->timestampTz('created_at')->nullable();
            $t->softDeletesTz();
        });
        $make('assistance_requests', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('privacy');
            $t->string('status');
            $t->timestampTz('updated_at')->nullable();
            $t->softDeletesTz();
        });
    }
}
