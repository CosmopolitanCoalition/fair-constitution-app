<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\FormRegistry;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\ChamberVote;
use App\Models\ExecutiveOrder;
use App\Models\LegislatureMember;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ClockService;
use App\Services\EnactmentService;
use App\Services\Executive\OrderStrikeActs;
use App\Services\Legislature\ChamberActService;
use App\Services\Legislature\CommitteeService;
use App\Services\Legislature\ElectionBoardTransitionService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F-LEG-051: the legislature strikes an executive order.
 *
 * Operator ruling 2026-12-19 (rubric `legislature-answers-order`): "I'd say a legislature should
 * have that power too." A serving member of the legislature of the order's place moves the
 * strike. Each chamber decides by the ordinary majority of all its serving members. On adoption
 * the order stops being in force, and the public record says the legislature struck it.
 *
 * Runs on the sqlite fixture connection with the tables the act reads. The form engine, the
 * handler, the strike service and the adoption dispatch of the chamber are the real ones. The
 * chamber vote engine is replaced by one that records which vote type was opened; the lane
 * arithmetic is checked with the real static functions.
 */
class OrderStrikeTest extends TestCase
{
    /** @var list<array{type: string, votable: string}> the votes the fake chamber engine opened */
    public static array $opened = [];

    private string $region;

    private string $town;

    protected function setUp(): void
    {
        parent::setUp();
        self::$opened = [];
        $this->tables();

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function __construct() {}

            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }
                $roles = ['R-01'];
                if (DB::table('legislature_members')->where('user_id', $user->getKey())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->exists()) {
                    $roles[] = 'R-09';
                }

                return $roles;
            }
        });
        $this->app->instance(ChamberVoteService::class, new class extends ChamberVoteService
        {
            public function __construct() {}

            public function open(string $bodyType, string $bodyId, string $voteType, ?Model $votable = null, ?string $stage = null, ?\App\Models\LegislatureSession $session = null, ?LegislatureMember $opener = null, ?string $basisOverride = null, ?\DateTimeInterface $closesAt = null): ChamberVote
            {
                OrderStrikeTest::$opened[] = ['type' => $voteType, 'votable' => (string) $votable?->getKey()];

                return (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'votable_id' => (string) $votable?->getKey()]);
            }
        });
        $this->app->instance(PublicRecordService::class, new class extends PublicRecordService
        {
            public function __construct() {}

            public function publish(string $kind, string $title, ?string $body = null, array $attrs = []): PublicRecord
            {
                $id = (string) Str::uuid();
                DB::table('public_records')->insert(['id' => $id, 'kind' => $kind, 'title' => $title, 'body' => $body,
                    'via_form' => $attrs['via_form'] ?? null, 'subject_type' => $attrs['subject_type'] ?? null, 'subject_id' => $attrs['subject_id'] ?? null,
                    'actor_user_id' => $attrs['actor_user_id'] ?? null, 'jurisdiction_id' => $attrs['jurisdiction_id'] ?? null,
                    'legislature_id' => $attrs['legislature_id'] ?? null]);

                return (new PublicRecord)->forceFill(['id' => $id]);
            }
        });
        $this->app->instance(AchievementService::class, new class extends AchievementService
        {
            public function __construct() {}

            public function awardSelf(User $filer, string $awardKey): bool
            {
                return false;
            }
        });
        $this->app->instance(RoleService::class, $this->createMock(RoleService::class));
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->region = $this->place('Northreach');
        $this->town = $this->place('Millbrook');
    }

    private function tables(): void
    {
        foreach (['education_modules', 'education_tracks', 'public_records', 'executive_orders', 'executives', 'chamber_vote_proposals', 'legislature_members', 'legislatures', 'residency_confirmations',
            'jurisdictions', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->uuid('parent_id')->nullable();
            $t->integer('adm_level')->default(2);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->default(0);
            $t->timestampTz('confirmed_at')->nullable();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->date('term_starts_on')->nullable();
            $t->date('term_ends_on')->nullable();
            $t->integer('type_a_seats')->default(5);
            $t->integer('type_b_seats')->default(0);
            $t->uuid('speaker_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('seat_type')->default('a');
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('chamber_vote_proposals', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('proposal_kind');
            $t->uuid('vote_id')->nullable();
            $t->text('payload')->nullable();
            $t->uuid('proposed_by_member_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampTz('decided_at')->nullable();
            $t->string('result_type')->nullable();
            $t->uuid('result_id')->nullable();
            $t->timestampsTz();
        });
        Schema::create('executives', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('delegated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('executive_orders', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('executive_id');
            $t->string('order_no')->nullable();
            $t->string('title');
            $t->text('body')->nullable();
            $t->string('status');
            $t->uuid('judicial_review_case_id')->nullable();
            $t->string('review_outcome')->nullable();
            $t->timestampTz('issued_at')->nullable();
            $t->timestampTz('struck_at')->nullable();
            $t->timestampTz('suspended_at')->nullable();
            $t->string('struck_by')->nullable();
            $t->uuid('struck_vote_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The training gate reads these. No training is published here, so the gate is not armed.
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('status')->default('draft');
            $t->softDeletesTz();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('status')->default('draft');
            $t->softDeletesTz();
        });
        Schema::create('public_records', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind');
            $t->string('title');
            $t->text('body')->nullable();
            $t->string('via_form')->nullable();
            $t->string('subject_type')->nullable();
            $t->uuid('subject_id')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('legislature_id')->nullable();
        });
    }

    private function place(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A chamber of a place with one serving member. Returns [legislature id, member user]. */
    private function chamber(string $place, string $name): array
    {
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $member = $this->person($name);
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $member->id, 'seat_type' => 'a', 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);

        return [$legislature, $member];
    }

    /** An issued order of the executive of a place. */
    private function order(string $place, string $status = ExecutiveOrder::STATUS_ISSUED): string
    {
        $executive = (string) DB::table('executives')->where('jurisdiction_id', $place)->value('id');
        if ($executive === '') {
            $executive = (string) Str::uuid();
            DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'created_at' => now(), 'updated_at' => now()]);
        }
        $id = (string) Str::uuid();
        DB::table('executive_orders')->insert(['id' => $id, 'executive_id' => $executive, 'order_no' => 'EO-2031-'.random_int(10, 99), 'title' => 'Close the east road',
            'body' => 'The east road closes.', 'status' => $status, 'issued_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function engine(): ConstitutionalEngine
    {
        return app(ConstitutionalEngine::class);
    }

    /** Close an opened proposal vote with an outcome through the real adoption dispatch. */
    private function close(string $proposalId, string $outcome): void
    {
        $acts = new ChamberActService(app(ChamberVoteService::class), $this->createMock(EnactmentService::class), app(PublicRecordService::class),
            $this->createMock(CommitteeService::class), $this->createMock(ElectionBoardTransitionService::class), app(SettingsResolver::class),
            $this->createMock(ClockService::class), app(RoleService::class));
        $voteId = (string) DB::table('chamber_vote_proposals')->where('id', $proposalId)->value('vote_id');
        $vote = (new ChamberVote)->forceFill(['id' => $voteId, 'votable_id' => $proposalId, 'outcome' => $outcome]);
        $acts->resolveProposalVote($vote, $outcome);
    }

    private function refusal(callable $file): string
    {
        try {
            $file();
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }
        $this->fail('The filing was not refused.');
    }

    public function test_the_strike_is_a_registered_form_of_a_serving_member(): void
    {
        $this->assertSame('Executive Order Strike', FormRegistry::FORMS['F-LEG-051']['name']);
        $this->assertSame(['R-09'], FormRegistry::FORMS['F-LEG-051']['roles']);
        $this->assertSame('legislature', config('cga.education.gated_forms')['F-LEG-051']);
    }

    public function test_the_vote_is_the_ordinary_majority_of_all_serving_members_in_each_chamber(): void
    {
        [$legislature, $member] = $this->chamber($this->region, 'Mara');
        $order = $this->order($this->region);

        $filed = $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'The road must stay open.']);
        $proposalId = (string) $filed->recorded['proposal_id'];

        // The vote opens under the vote type of an unstated threshold, one lane for each chamber.
        $this->assertSame([['type' => 'procedural_motion', 'votable' => $proposalId]], self::$opened);
        $config = ChamberVoteService::voteTypeConfig(OrderStrikeActs::VOTE_TYPE);
        $this->assertSame(ChamberVote::BASIS_MAJORITY, $config['basis']);
        $this->assertSame('serving', $config['denominator']);
        $this->assertSame('per_kind', $config['bicameral']);

        // Nine serving members: five yes is a majority of all serving. Four is not, even when only four vote.
        $lane = ChamberVoteService::laneThresholds(9, $config['basis']);
        $this->assertSame(5, $lane['required_yes']);
        $passes = ChamberVoteService::laneResult(9, $lane['quorum_required'], $lane['required_yes'], 9, 5, 4);
        $fails = ChamberVoteService::laneResult(9, $lane['quorum_required'], $lane['required_yes'], 9, 4, 5);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, ChamberVoteService::voteOutcome([$passes, $passes]));
        $this->assertNotSame(ChamberVote::OUTCOME_ADOPTED, ChamberVoteService::voteOutcome([$passes, $fails]), 'Both chambers must agree.');

        // Nothing changes at filing. A second motion on the same order is refused while the vote is open.
        $this->assertSame(ExecutiveOrder::STATUS_ISSUED, DB::table('executive_orders')->where('id', $order)->value('status'));
        $this->assertStringContainsString('open already', $this->refusal(fn () => $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'Again.'])));

        // A failed vote leaves the order in force.
        $this->close($proposalId, ChamberVote::OUTCOME_FAILED);
        $this->assertSame('rejected', DB::table('chamber_vote_proposals')->where('id', $proposalId)->value('status'));
        $row = ExecutiveOrder::query()->findOrFail($order);
        $this->assertTrue($row->inForce());
        $this->assertNull($row->struckBy());
        $this->assertSame(0, DB::table('public_records')->count());
    }

    public function test_an_adopted_vote_ends_the_order_and_the_record_shows_who_struck_it(): void
    {
        [$legislature, $member] = $this->chamber($this->region, 'Mara Venn');
        $order = $this->order($this->region);

        $filed = $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'The road must stay open.']);
        $proposalId = (string) $filed->recorded['proposal_id'];
        $voteId = (string) DB::table('chamber_vote_proposals')->where('id', $proposalId)->value('vote_id');
        $this->close($proposalId, ChamberVote::OUTCOME_ADOPTED);

        // The order has the state a court strike writes: struck, with the moment. It keeps its text and its number.
        $row = ExecutiveOrder::query()->findOrFail($order);
        $this->assertSame(ExecutiveOrder::STATUS_STRUCK, $row->status);
        $this->assertNotNull($row->struck_at);
        $this->assertFalse($row->inForce());
        $this->assertSame('legislature', $row->struckBy());
        $this->assertSame($voteId, (string) DB::table('executive_orders')->where('id', $order)->value('struck_vote_id'));
        $this->assertSame('Close the east road', $row->title);
        $this->assertSame(['adopted', 'executive_orders', $order], array_values((array) DB::table('chamber_vote_proposals')->where('id', $proposalId)->first(['status', 'result_type', 'result_id'])));

        // The public record: an act on the order, by the legislature, naming the member who moved it and the reason.
        $record = DB::table('public_records')->first();
        $this->assertSame(['act', 'F-LEG-051', 'executive_orders', $order, $legislature, $this->region],
            [$record->kind, $record->via_form, $record->subject_type, $record->subject_id, $record->legislature_id, $record->jurisdiction_id]);
        $this->assertStringContainsString('struck by the legislature', $record->title);
        $this->assertStringContainsString('Mara Venn', (string) $record->body);
        $this->assertStringContainsString('The road must stay open.', (string) $record->body);
        $this->assertSame((string) $member->id, (string) $record->actor_user_id);

        // The chain entry is the event a court strike writes, with the legislature and the vote.
        $entry = DB::table('audit_log')->where('event', 'order.struck')->first();
        $this->assertSame('F-LEG-051', $entry->ref);
        $payload = json_decode((string) $entry->payload, true);
        $this->assertSame(['legislature', $legislature, $voteId, $order], [$payload['struck_by'], $payload['legislature_id'], $payload['vote_id'], $payload['order_id']]);

        // A struck order is not struck again.
        $this->assertStringContainsString('in force', $this->refusal(fn () => $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'Again.'])));
    }

    public function test_only_a_member_of_the_legislature_of_the_orders_place_moves_it(): void
    {
        [$legislature, $member] = $this->chamber($this->region, 'Mara');
        [$other, $outsider] = $this->chamber($this->town, 'Odo');
        $order = $this->order($this->region);

        // A member of another place's legislature, through that legislature: refused.
        $this->assertStringContainsString('its own place', $this->refusal(fn () => $this->engine()->file('F-LEG-051', $outsider, ['legislature_id' => $other, 'order_id' => $order, 'reason' => 'No.'])));
        // The same member naming the right legislature: no seat in it, refused.
        $this->refusal(fn () => $this->engine()->file('F-LEG-051', $outsider, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'No.']));
        // A person with no seat anywhere: refused.
        $this->refusal(fn () => $this->engine()->file('F-LEG-051', $this->person('Pip'), ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'No.']));
        // No reason, or no order: refused.
        $this->assertStringContainsString('reason', $this->refusal(fn () => $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => ' '])));
        $this->refusal(fn () => $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => (string) Str::uuid(), 'reason' => 'No.']));
        // An order refused before issue was never in force: nothing to strike.
        $refused = $this->order($this->region, ExecutiveOrder::STATUS_REJECTED_PRE_ISSUANCE);
        $this->assertStringContainsString('in force', $this->refusal(fn () => $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $refused, 'reason' => 'No.'])));

        $this->assertSame(0, DB::table('chamber_vote_proposals')->count());
        $this->assertSame([], self::$opened);
    }

    public function test_an_order_that_ended_while_the_vote_was_open_is_left_as_it_is(): void
    {
        [$legislature, $member] = $this->chamber($this->region, 'Mara');
        $order = $this->order($this->region);
        $filed = $this->engine()->file('F-LEG-051', $member, ['legislature_id' => $legislature, 'order_id' => $order, 'reason' => 'The road must stay open.']);

        // The executive revokes its own order before the vote closes.
        DB::table('executive_orders')->where('id', $order)->update(['status' => ExecutiveOrder::STATUS_REVOKED]);
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);

        $row = ExecutiveOrder::query()->findOrFail($order);
        $this->assertSame(ExecutiveOrder::STATUS_REVOKED, $row->status);
        $this->assertNull($row->struck_at);
        $this->assertSame(0, DB::table('public_records')->count());

        // A court strike is still told apart from a strike by the legislature.
        $court = $this->order($this->region, ExecutiveOrder::STATUS_STRUCK);
        $this->assertSame('court', ExecutiveOrder::query()->findOrFail($court)->struckBy());
    }

    public function test_a_member_moves_the_strike_from_the_page(): void
    {
        [$legislature, $member] = $this->chamber($this->region, 'Mara');
        $order = $this->order($this->region);

        $this->actingAs($member)->post("/executive-orders/{$order}/strike", ['reason' => 'The road must stay open.'])->assertRedirect();
        $proposal = DB::table('chamber_vote_proposals')->first();
        $this->assertSame([OrderStrikeActs::KIND, $legislature, 'open'], [$proposal->proposal_kind, $proposal->legislature_id, $proposal->status]);
        $this->assertSame($order, json_decode((string) $proposal->payload, true)['order_id']);
        $this->assertNotNull(OrderStrikeActs::openProposal(ExecutiveOrder::query()->findOrFail($order)));
    }
}
