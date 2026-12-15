<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\Committee;
use App\Models\CommitteeSeat;
use App\Models\Legislature;
use App\Services\AuditService;
use App\Services\Legislature\CommitteeAssignmentService;
use App\Services\Legislature\CommitteeService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\AchievementSchema;
use Tests\TestCase;

/**
 * Lane committee-ratio (W-0701, ruling committee-split-law 2026-12-14).
 *
 * A committee of a two-chamber legislature holds district members and panel
 * members in the same proportion as the two chambers hold serving members.
 * CommitteeService::kindSplit is the one method. Nearest rounding, an exact
 * half to the district side, the panel side is the size minus the district
 * side, no floor. Runs on the sqlite fixture connection with hand-made tables.
 */
class CommitteeSplitLawTest extends TestCase
{
    use AchievementSchema;

    private const TABLES = ['users', 'legislatures', 'legislature_members', 'committees', 'committee_seats', 'committee_preferences'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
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
        Schema::create('legislatures', function ($t) {
            $t->string('id')->primary();
            $t->string('jurisdiction_id')->nullable();
            $t->string('status')->nullable();
            $t->integer('total_seats')->nullable();
            $t->integer('type_a_seats')->nullable();
            $t->integer('type_b_seats')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_members', function ($t) {
            $t->string('id')->primary();
            $t->string('legislature_id');
            $t->string('user_id')->nullable();
            $t->string('status');
            $t->string('seat_type')->nullable();
            $t->integer('seat_no')->nullable();
            $t->decimal('vote_share_norm', 8, 4)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('committees', function ($t) {
            $t->string('id')->primary();
            $t->string('legislature_id');
            $t->string('name');
            $t->text('purpose')->nullable();
            $t->integer('seats');
            $t->integer('type_a_seats')->nullable();
            $t->integer('type_b_seats')->nullable();
            $t->string('created_by_vote_id')->nullable();
            $t->string('created_by_law_id')->nullable();
            $t->string('chair_member_id')->nullable();
            $t->string('alternate_member_id')->nullable();
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('committee_seats', function ($t) {
            $t->string('id')->primary();
            $t->string('committee_id');
            $t->string('member_id');
            $t->string('seat_kind')->nullable();
            $t->string('status');
            $t->string('assigned_via')->nullable();
            $t->integer('preference_rank_honored')->nullable();
            $t->timestamp('seated_at')->nullable();
            $t->timestamp('vacated_at')->nullable();
            $t->string('vacated_reason')->nullable();
            $t->timestamps();
        });
        Schema::create('committee_preferences', function ($t) {
            $t->string('id')->primary();
            $t->string('legislature_id');
            $t->string('member_id');
            $t->text('rankings')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
        });
        (require base_path('database/migrations/2027_01_08_110000_add_split_basis_to_committees.php'))->up();
        $this->createAchievementTables();
        $this->app->instance(AuditService::class, Mockery::mock(AuditService::class)->shouldIgnoreMissing());
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    /** A legislature with the given serving members per side. Returns its id. */
    private function chamber(int $servingA, int $servingB, bool $bicameral = true): string
    {
        $id = (string) Str::uuid();
        DB::table('legislatures')->insert([
            'id' => $id, 'jurisdiction_id' => 'place', 'status' => 'active',
            'total_seats' => $servingA + $servingB,
            'type_a_seats' => $bicameral ? $servingA : $servingA + $servingB,
            'type_b_seats' => $bicameral ? $servingB : 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $no = 0;
        foreach (['a' => $servingA, 'b' => $servingB] as $kind => $count) {
            for ($i = 0; $i < $count; $i++) {
                $no++;
                DB::table('legislature_members')->insert([
                    'id' => sprintf('%s-m%02d', substr($id, 0, 8), $no), 'legislature_id' => $id, 'user_id' => (string) Str::uuid(),
                    'status' => 'seated', 'seat_type' => $bicameral ? $kind : 'a', 'seat_no' => $no,
                    'vote_share_norm' => 1.0 + $no / 100, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $id;
    }

    private function committee(string $legislatureId, string $name, int $seats, ?int $a, ?int $b, string $status = 'created'): string
    {
        $id = (string) Str::uuid();
        DB::table('committees')->insert([
            'id' => $id, 'legislature_id' => $legislatureId, 'name' => $name, 'seats' => $seats,
            'type_a_seats' => $a, 'type_b_seats' => $b, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_two_to_one_chambers_and_a_committee_of_nine_give_six_and_three(): void
    {
        $this->assertSame(['type_a' => 6, 'type_b' => 3], CommitteeService::kindSplit(9, 60, 30));
        $this->assertSame(['type_a' => 6, 'type_b' => 3], CommitteeService::kindSplit(9, 2, 1));
        // San Marino stays as it was: 32 to 9 and five seats give 4 and 1.
        $this->assertSame(['type_a' => 4, 'type_b' => 1], CommitteeService::kindSplit(5, 32, 9));
    }

    public function test_equal_chambers_give_equal_halves_and_the_odd_seat_goes_to_the_district_side(): void
    {
        $this->assertSame(['type_a' => 4, 'type_b' => 4], CommitteeService::kindSplit(8, 10, 10));
        $this->assertSame(['type_a' => 5, 'type_b' => 4], CommitteeService::kindSplit(9, 10, 10));
        $this->assertSame(['type_a' => 3, 'type_b' => 2], CommitteeService::kindSplit(5, 7, 7));
        $this->assertSame(['type_a' => 1, 'type_b' => 0], CommitteeService::kindSplit(1, 3, 3));
    }

    public function test_the_split_always_sums_to_the_size_and_rounds_to_nearest(): void
    {
        for ($seats = 1; $seats <= 15; $seats++) {
            for ($a = 0; $a <= 40; $a++) {
                for ($b = 0; $b <= 40; $b++) {
                    if ($a + $b === 0) {
                        continue;
                    }
                    $split = CommitteeService::kindSplit($seats, $a, $b);
                    $total = $a + $b;
                    $this->assertSame($seats, $split['type_a'] + $split['type_b'], "size {$seats} over {$a}:{$b}");
                    $this->assertGreaterThanOrEqual(0, $split['type_b']);
                    // Nearest with half up: 2·T·a − 2·seats·A lies in (−T, T].
                    $gap = 2 * $total * $split['type_a'] - 2 * $seats * $a;
                    $this->assertTrue($gap > -$total && $gap <= $total, "nearest rounding for size {$seats} over {$a}:{$b}");
                }
            }
        }
    }

    public function test_a_share_that_rounds_to_zero_gets_zero_and_no_floor(): void
    {
        // An exact half goes to the district side, so 3 to 1 and two seats give 2 and 0.
        $this->assertSame(['type_a' => 2, 'type_b' => 0], CommitteeService::kindSplit(2, 3, 1));
        $this->assertSame(['type_a' => 5, 'type_b' => 0], CommitteeService::kindSplit(5, 9, 1));
        $this->assertSame(['type_a' => 4, 'type_b' => 1], CommitteeService::kindSplit(5, 8, 1));
    }

    public function test_a_one_chamber_legislature_is_unchanged(): void
    {
        $leg = $this->chamber(5, 0, false);
        $id = $this->committee($leg, 'Roads', 5, null, null);
        $service = app(CommitteeAssignmentService::class);

        $service->resplitUnseated(Legislature::findOrFail($leg), Committee::query()->whereKey($id)->get(), 5, 0);
        $this->assertNull(Committee::findOrFail($id)->type_a_seats);

        $snapshot = $service->run(Legislature::findOrFail($leg));
        $this->assertSame(['all' => 5], $snapshot['committees'][$id]);
        $this->assertCount(5, $snapshot['placements']);
        $this->assertNull(Committee::findOrFail($id)->type_b_seats);
    }

    public function test_assignment_applies_the_split_and_an_existing_committee_is_not_reseated(): void
    {
        $leg = $this->chamber(6, 3);
        // A seated committee keeps its old split and its members.
        $old = $this->committee($leg, 'Budget', 3, 1, 2, 'seated');
        $members = DB::table('legislature_members')->where('legislature_id', $leg)->orderBy('id')->pluck('id')->all();
        $oldSeats = [];
        foreach ([[$members[0], 'type_a'], [$members[6], 'type_b'], [$members[7], 'type_b']] as [$member, $kind]) {
            $oldSeats[] = $seat = (string) Str::uuid();
            DB::table('committee_seats')->insert([
                'id' => $seat, 'committee_id' => $old, 'member_id' => $member, 'seat_kind' => $kind,
                'status' => 'seated', 'assigned_via' => 'algorithm', 'seated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $before = DB::table('committee_seats')->where('committee_id', $old)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        // A created committee carries a split made by an older rule.
        $new = $this->committee($leg, 'Health', 9, 5, 4);

        $snapshot = app(CommitteeAssignmentService::class)->run(Legislature::findOrFail($leg));

        $fresh = Committee::findOrFail($new);
        $this->assertSame([6, 3], [$fresh->type_a_seats, $fresh->type_b_seats]);
        $this->assertSame([6, 3], [$fresh->split_basis_a, $fresh->split_basis_b]);
        $this->assertSame(['type_a' => 6, 'type_b' => 3], $snapshot['committees'][$new]);
        $this->assertArrayNotHasKey($old, $snapshot['committees']);
        $this->assertSame(6, CommitteeSeat::query()->where('committee_id', $new)->where('seat_kind', 'type_a')->count());
        $this->assertSame(3, CommitteeSeat::query()->where('committee_id', $new)->where('seat_kind', 'type_b')->count());

        $kept = Committee::findOrFail($old);
        $this->assertSame([1, 2], [$kept->type_a_seats, $kept->type_b_seats]);
        $this->assertNull($kept->split_basis_a);
        $after = DB::table('committee_seats')->where('committee_id', $old)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame($before, $after);
    }

    public function test_a_created_committee_with_a_live_seat_keeps_its_split(): void
    {
        $leg = $this->chamber(6, 3);
        $id = $this->committee($leg, 'Water', 3, 1, 2);
        DB::table('committee_seats')->insert([
            'id' => (string) Str::uuid(), 'committee_id' => $id, 'member_id' => 'someone', 'seat_kind' => 'type_a',
            'status' => 'seated', 'seated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(CommitteeAssignmentService::class)->resplitUnseated(Legislature::findOrFail($leg), Committee::query()->whereKey($id)->get(), 6, 3);

        $this->assertSame([1, 2], [Committee::findOrFail($id)->type_a_seats, Committee::findOrFail($id)->type_b_seats]);
    }

    public function test_every_caller_uses_the_one_method(): void
    {
        $definitions = [];
        $validatorCallers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match('/function\s+kindSplit\s*\(/', $code)) {
                $definitions[] = $path;
            }
            if (str_contains($code, 'assertCommitteeKindSplit(') && ! str_ends_with($path, 'Services/ConstitutionalValidator.php')) {
                $validatorCallers[] = $path;
                $this->assertStringContainsString('kindSplit(', $code, "{$path} checks a committee split it did not get from kindSplit");
            }
            // No second computation of a committee split by share of serving members.
            if (! str_ends_with($path, 'Services/Legislature/CommitteeService.php')) {
                $this->assertDoesNotMatchRegularExpression('/\$seats\s*\*\s*\$serving[AB]\b/', $code, "{$path} computes a committee split of its own");
            }
        }

        $this->assertCount(1, $definitions, 'exactly one kindSplit method');
        $this->assertStringEndsWith('Services/Legislature/CommitteeService.php', $definitions[0]);
        $this->assertNotEmpty($validatorCallers);
        $this->assertStringContainsString(
            'CommitteeService::kindSplit(',
            (string) file_get_contents(app_path('Services/Legislature/CommitteeAssignmentService.php'))
        );
        $this->assertStringContainsString(
            'CommitteeService::kindSplit(',
            (string) file_get_contents(app_path('Services/Executive/ExecutiveFormationService.php'))
        );
    }
}
