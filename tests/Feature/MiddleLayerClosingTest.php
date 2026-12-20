<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\DisintermediationProcess;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Jurisdictions\DisintermediationService;
use App\Services\Jurisdictions\LayerClosure\ClosedLayerGate;
use App\Services\Jurisdictions\LayerClosure\LayerClosureRunner;
use App\Services\Jurisdictions\LayerClosure\LayerClosures;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane middle-layer (W-0710): the closing of a dissolved middle layer.
 *
 * A small test tree: Top holds Middle, Middle holds North and South. Middle has a legislature with a
 * committee, an executive with orders, a court with five judges, an open case and a closed case,
 * and one law. North has a working court. South has none. The dissolution passes through
 * DisintermediationService::finalize, and the closing then runs in batches.
 *
 * Runs on the sqlite fixture connection. The audit chain is a PostgreSQL statement, so here an
 * append writes one plain row.
 */
class MiddleLayerClosingTest extends TestCase
{
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'instance_settings', 'audit_log', 'jurisdictions', 'legislatures', 'executives', 'judiciaries', 'judicial_seats',
            'appointments', 'terms', 'cases', 'case_filings', 'committees', 'committee_meetings', 'committee_reports', 'executive_orders',
            'laws', 'law_versions', 'law_merge_resolutions', 'disintermediation_processes', 'multi_jurisdiction_votes', 'constituent_consents',
            'union_processes', 'jurisdiction_maps'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->tables();
        (require base_path('database/migrations/2027_01_04_150000_create_layer_closures.php'))->up();
        (require base_path('database/migrations/2027_01_24_100000_layer_closure_steps_source_jurisdiction.php'))->up();
        config(['cga.layer_closure.dispatch' => false]);

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->tree();
    }

    private function tables(): void
    {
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
            $t->text('blocked_reason')->nullable();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable();
            $t->string('lifecycle_status')->nullable();
            $t->bigInteger('population')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['legislatures', 'executives'] as $name) {
            Schema::create($name, function ($t) use ($name) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->string('status');
                if ($name === 'legislatures') {
                    $t->integer('type_a_seats')->nullable();
                    $t->integer('type_b_seats')->nullable();
                    $t->integer('total_seats')->nullable();
                    $t->integer('quorum_required')->nullable();
                    $t->integer('type_b_rep_floor')->nullable();
                    $t->boolean('type_b_needs_districting')->default(false);
                }
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('judiciaries', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('court_name')->default('Superior Court');
            $t->string('status');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('judicial_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('judiciary_id');
            $t->uuid('user_id')->nullable();
            $t->integer('seat_number');
            $t->date('term_ends_on')->nullable();
            $t->string('status');
            $t->uuid('appointment_id')->nullable();
            $t->uuid('term_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('appointments', function ($t) {
            $t->uuid('id')->primary();
            $t->string('appointable_type');
            $t->uuid('appointable_id');
            $t->uuid('nominee_user_id');
            $t->string('status');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('terms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('status');
            $t->date('ends_on');
            $t->timestampsTz();
        });
        Schema::create('cases', function ($t) {
            $t->uuid('id')->primary();
            $t->string('docket_no');
            $t->uuid('judiciary_id');
            $t->uuid('jurisdiction_id');
            $t->string('kind')->default('civil');
            $t->string('title');
            $t->string('status');
            $t->timestampTz('accepted_at')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampTz('closed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('case_filings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id');
            $t->string('filing_form');
            $t->string('filing_kind');
            $t->text('title')->nullable();
            $t->text('body')->nullable();
            $t->string('ruling')->nullable();
            $t->text('ruling_reason')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('committees', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('name');
            $t->text('purpose')->nullable();
            $t->integer('seats')->default(5);
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('committee_meetings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->timestampTz('scheduled_for');
            $t->timestampTz('opened_at')->nullable();
            $t->timestampTz('adjourned_at')->nullable();
            $t->string('status')->default('scheduled');
            $t->text('agenda')->nullable();
            $t->uuid('minutes_record_id')->nullable();
            $t->timestampsTz();
        });
        Schema::create('committee_reports', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->uuid('bill_id')->nullable();
            $t->uuid('report_record_id');
            $t->timestampsTz();
        });
        Schema::create('executive_orders', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('executive_id');
            $t->string('order_no')->nullable();
            $t->string('title');
            $t->text('body');
            $t->string('status');
            $t->timestampTz('issued_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id');
            $t->string('act_number');
            $t->string('title');
            $t->string('kind');
            $t->text('scale');
            $t->uuid('scope_judiciary_id')->nullable();
            $t->string('origin');
            $t->uuid('enacting_bill_id')->nullable();
            $t->string('origin_ref_type')->nullable();
            $t->uuid('origin_ref_id')->nullable();
            $t->boolean('referendum_passed_by_supermajority')->nullable();
            $t->uuid('shield_expires_with_election_id')->nullable();
            $t->string('status')->default('in_force');
            $t->integer('current_version_no')->default(1);
            $t->timestampTz('effective_at');
            $t->timestampTz('enacted_at');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('law_versions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('law_id');
            $t->integer('version_no');
            $t->text('text');
            $t->string('text_hash');
            $t->string('source');
            $t->string('source_ref_type')->nullable();
            $t->uuid('source_ref_id')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('law_merge_resolutions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('process_id');
            $t->uuid('law_id');
            $t->uuid('target_jurisdiction_id')->nullable();
            $t->string('decision');
            $t->uuid('resulting_law_id')->nullable();
            $t->uuid('resolved_by')->nullable();
            $t->timestampsTz();
        });
        Schema::create('disintermediation_processes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('intermediary_jurisdiction_id');
            $t->uuid('encompassing_jurisdiction_id');
            $t->uuid('constituent_process_id')->nullable();
            $t->boolean('encompassing_consent')->default(false);
            $t->uuid('encompassing_consent_vote_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('multi_jurisdiction_votes', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind');
            $t->string('subject_type')->nullable();
            $t->uuid('subject_id')->nullable();
            $t->uuid('initiating_legislature_id');
            $t->string('basis');
            $t->integer('constituent_total');
            $t->integer('required');
            $t->integer('yes_count')->default(0);
            $t->integer('no_count')->default(0);
            $t->string('status')->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('union_processes', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind');
            $t->text('applicant_jurisdiction_ids');
            $t->uuid('union_jurisdiction_id')->nullable();
            $t->text('compatibility_diff')->nullable();
            $t->text('codified_variables')->nullable();
            $t->uuid('applicant_referendum_election_id')->nullable();
            $t->boolean('applicant_supermajority_met')->default(false);
            $t->uuid('constituent_process_id')->nullable();
            $t->string('status')->default('open');
            $t->uuid('resulting_jurisdiction_id')->nullable();
            $t->uuid('initiating_legislature_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdiction_maps', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('root_jurisdiction_id');
            $t->string('name')->nullable();
            $t->text('description')->nullable();
            $t->string('status');
            $t->integer('version_no');
            $t->string('origin')->nullable();
            $t->uuid('origin_process_id')->nullable();
            $t->date('effective_start')->nullable();
            $t->date('effective_end')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('constituent_consents', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('process_id');
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('chamber_vote_id')->nullable();
            $t->string('result')->default('pending');
            $t->timestampTz('decided_at')->nullable();
        });
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id] + $values);

        return $id;
    }

    /** The test tree and the middle layer's institutions and records. */
    private function tree(): void
    {
        $now = now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $top = $this->row('jurisdictions', ['name' => 'Top', 'population' => 3000] + $stamp);
        $middle = $this->row('jurisdictions', ['name' => 'Middle', 'parent_id' => $top, 'population' => 3000] + $stamp);
        $north = $this->row('jurisdictions', ['name' => 'North', 'parent_id' => $middle, 'population' => 1000] + $stamp);
        $south = $this->row('jurisdictions', ['name' => 'South', 'parent_id' => $middle, 'population' => 2000] + $stamp);
        // The level above: Type A 14 (the cube root of 3,000), Type B 5 for its one constituent, Middle.
        $topLeg = $this->row('legislatures', ['jurisdiction_id' => $top, 'status' => 'active', 'type_a_seats' => 14, 'type_b_seats' => 5,
            'total_seats' => 19, 'quorum_required' => 10, 'type_b_rep_floor' => 5] + $stamp);

        $leg = $this->row('legislatures', ['jurisdiction_id' => $middle, 'status' => 'active'] + $stamp);
        $exe = $this->row('executives', ['jurisdiction_id' => $middle, 'status' => 'delegated'] + $stamp);
        $court = $this->row('judiciaries', ['jurisdiction_id' => $middle, 'status' => 'appointed'] + $stamp);
        $northCourt = $this->row('judiciaries', ['jurisdiction_id' => $north, 'status' => 'appointed'] + $stamp);

        $judges = [];
        for ($i = 1; $i <= 5; $i++) {
            $judge = $this->user("judge{$i}@example.test");
            $judges[] = $judge->id;
            $term = $this->row('terms', ['status' => 'active', 'ends_on' => $now->copy()->addYears(9)->toDateString()] + $stamp);
            $seat = (string) Str::uuid();
            $appointment = $this->row('appointments', ['appointable_type' => 'judicial_seats', 'appointable_id' => $seat, 'nominee_user_id' => $judge->id, 'status' => 'seated'] + $stamp);
            DB::table('judicial_seats')->insert(['id' => $seat, 'judiciary_id' => $court, 'user_id' => $judge->id, 'seat_number' => $i, 'status' => 'seated',
                'appointment_id' => $appointment, 'term_id' => $term, 'term_ends_on' => $now->copy()->addYears(9)->toDateString()] + $stamp);
        }

        $committee = $this->row('committees', ['legislature_id' => $leg, 'name' => 'Roads committee', 'purpose' => 'Roads and bridges'] + $stamp);
        $this->row('committee_meetings', ['committee_id' => $committee, 'scheduled_for' => $now->copy()->subDays(20), 'status' => 'adjourned', 'agenda' => '[]'] + $stamp);
        $this->row('committee_reports', ['committee_id' => $committee, 'report_record_id' => (string) Str::uuid()] + $stamp);
        $this->row('executive_orders', ['executive_id' => $exe, 'order_no' => 'EO-1', 'title' => 'Road repairs', 'body' => 'Repair the roads.', 'status' => 'issued', 'issued_at' => $now->copy()->subDays(5)] + $stamp);
        $this->row('executive_orders', ['executive_id' => $exe, 'order_no' => 'EO-2', 'title' => 'Draft order', 'body' => 'Not issued.', 'status' => 'drafted'] + $stamp);

        $open = $this->row('cases', ['docket_no' => 'case-2026-001', 'judiciary_id' => $court, 'jurisdiction_id' => $middle, 'title' => 'Open dispute', 'status' => 'accepted', 'accepted_at' => $now] + $stamp);
        $this->row('case_filings', ['case_id' => $open, 'filing_form' => 'F-IND-017', 'filing_kind' => 'case_filing', 'title' => 'Claim', 'body' => 'A claim.', 'created_at' => $now]);
        $closed = $this->row('cases', ['docket_no' => 'case-2026-002', 'judiciary_id' => $court, 'jurisdiction_id' => $middle, 'title' => 'Old dispute', 'status' => 'closed', 'closed_at' => $now] + $stamp);

        $law = $this->row('laws', ['jurisdiction_id' => $middle, 'legislature_id' => $leg, 'act_number' => 'A-1', 'title' => 'Parks act', 'kind' => 'ordinary',
            'scale' => '{}', 'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1, 'effective_at' => $now, 'enacted_at' => $now] + $stamp);
        $this->row('law_versions', ['law_id' => $law, 'version_no' => 1, 'text' => 'Parks stay open.', 'text_hash' => hash('sha256', 'Parks stay open.'), 'source' => 'enactment', 'created_at' => $now]);

        $mjv = $this->row('multi_jurisdiction_votes', ['kind' => 'disintermediation', 'subject_type' => 'disintermediation_processes', 'initiating_legislature_id' => $leg,
            'basis' => 'unanimity', 'constituent_total' => 2, 'required' => 2, 'yes_count' => 2, 'status' => 'passed'] + $stamp);
        foreach ([$north, $south] as $child) {
            $this->row('constituent_consents', ['process_id' => $mjv, 'jurisdiction_id' => $child, 'result' => 'yes', 'decided_at' => $now]);
        }
        $process = $this->row('disintermediation_processes', ['intermediary_jurisdiction_id' => $middle, 'encompassing_jurisdiction_id' => $top,
            'constituent_process_id' => $mjv, 'encompassing_consent' => true, 'status' => 'open'] + $stamp);
        DB::table('multi_jurisdiction_votes')->where('id', $mjv)->update(['subject_id' => $process]);

        $this->ids = compact('topLeg', 'top', 'middle', 'north', 'south', 'leg', 'exe', 'court', 'northCourt', 'judges', 'committee', 'open', 'closed', 'law', 'process');
    }

    /** Passes the dissolution. Returns the closing id. */
    private function pass(): string
    {
        app(DisintermediationService::class)->finalize(DisintermediationProcess::query()->findOrFail($this->ids['process']));
        $closure = app(LayerClosures::class)->forProcess($this->ids['process']);
        $this->assertNotNull($closure, 'Passing the dissolution opens its closing.');

        return (string) $closure->id;
    }

    private function judge(int $i = 0): User
    {
        return User::query()->findOrFail($this->ids['judges'][$i]);
    }

    public function test_after_the_pass_the_institutions_are_closed_appointments_ended_and_each_child_holds_marked_copies(): void
    {
        $closure = $this->pass();
        $result = app(LayerClosureRunner::class)->advance($closure);
        $this->assertSame('waiting', $result['status'], 'Only the justices can finish what is left.');

        // The legislature, the executive and the court are closed, with the date and the process.
        foreach (['legislatures' => 'leg', 'executives' => 'exe', 'judiciaries' => 'court'] as $table => $key) {
            $this->assertSame('dissolved', DB::table($table)->where('id', $this->ids[$key])->value('status'));
        }
        $this->assertSame(3, DB::table('layer_closure_marks')->where('closure_id', $closure)->whereIn('subject_type', ['legislature', 'executive', 'judiciary'])->count());
        $this->assertSame($this->ids['process'], DB::table('layer_closures')->where('id', $closure)->value('process_id'));
        $this->assertSame('appointed', DB::table('judiciaries')->where('id', $this->ids['northCourt'])->value('status'), 'A former child keeps its own court.');

        // They refuse new business with a plain sentence. Voting is never gated.
        $gate = ClosedLayerGate::instance();
        $this->assertStringContainsString('This legislature closed on', (string) $gate->refusal('F-LEG-039', ['legislature_id' => $this->ids['leg']]));
        $this->assertStringContainsString('This executive closed on', (string) $gate->refusal('F-EXE-005', ['executive_id' => $this->ids['exe']]));
        $this->assertStringContainsString('This court closed on', (string) $gate->refusal('F-JDG-013', ['case_id' => $this->ids['open']]));
        $this->assertStringContainsString('This legislature', (string) $gate->refusal('F-CHR-001', ['committee_id' => $this->ids['committee']]));
        $this->assertNull($gate->refusal('F-IND-007', ['legislature_id' => $this->ids['leg']]));
        $this->assertNull($gate->refusal('F-IND-011', ['legislature_id' => $this->ids['leg']]));
        $this->assertNull($gate->refusal('F-JDG-013', ['judiciary_id' => $this->ids['northCourt']]));
        try {
            app(ConstitutionalEngine::class)->file('F-LEG-001', null, ['legislature_id' => $this->ids['leg']]);
            $this->fail('A closed legislature took new business.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('takes no new business', $e->getMessage());
        }
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-LEG-001')->where('rejected', true)->count(), 'The refusal is on the record.');

        // The judges' appointments end on the closing date.
        $on = (string) DB::table('layer_closures')->where('id', $closure)->value('closed_on');
        $this->assertSame(5, DB::table('judicial_seats')->where('judiciary_id', $this->ids['court'])->where('status', 'term_ended')->where('term_ends_on', $on)->count());
        $this->assertSame(5, DB::table('appointments')->where('status', 'ended')->count());
        // CLK-10: the expiry written at creation is unchanged; the status and the seat's date record the early end.
        $this->assertSame(5, DB::table('terms')->where('status', 'completed')->count());
        $this->assertSame(0, DB::table('terms')->where('ends_on', $on)->count());

        // Each former child holds a copy of each record, with its history and its source.
        foreach (['north', 'south'] as $child) {
            $copies = DB::table('layer_record_copies')->where('target_jurisdiction_id', $this->ids[$child]);
            $this->assertSame(1, (clone $copies)->where('source_type', 'committee')->count());
            $this->assertSame(1, (clone $copies)->where('source_type', 'executive_order')->count(), 'Only orders in force are copied.');
            $this->assertSame(2, (clone $copies)->where('source_type', 'court_case')->count());
            $committee = json_decode((string) (clone $copies)->where('source_type', 'committee')->value('snapshot'), true);
            $this->assertTrue($committee['source']['mirrored']);
            $this->assertSame($this->ids['middle'], $committee['source']['jurisdiction_id']);
            $this->assertSame($this->ids['committee'], $committee['source']['id']);
            $this->assertSame(['meeting', 'report'], array_column($committee['history'], 'event'));
            $case = json_decode((string) (clone $copies)->where('source_id', $this->ids['open'])->value('snapshot'), true);
            $this->assertSame('filing', $case['history'][0]['event']);

            // The law fold gave the child its own law, with the history and the inheritance mark.
            $copyId = DB::table('law_merge_resolutions')->where('law_id', $this->ids['law'])->where('target_jurisdiction_id', $this->ids[$child])->value('resulting_law_id');
            $this->assertNotNull($copyId);
            $this->assertSame(['enactment', 'merge_incorporation'], DB::table('law_versions')->where('law_id', $copyId)->orderBy('version_no')->pluck('source')->all());
        }

        // The originals stay readable under the closed layer.
        $this->assertSame('Roads committee', DB::table('committees')->where('id', $this->ids['committee'])->value('name'));
        $this->assertSame(2, DB::table('executive_orders')->where('executive_id', $this->ids['exe'])->count());
        $this->assertSame($this->ids['middle'], DB::table('laws')->where('id', $this->ids['law'])->value('jurisdiction_id'));
        $this->assertSame(2, DB::table('cases')->where('judiciary_id', $this->ids['court'])->count());

        // The open case waits. The closed one is not listed.
        $this->assertSame(['waiting'], DB::table('layer_closure_cases')->where('closure_id', $closure)->pluck('state')->all());
        $this->assertSame($this->ids['open'], DB::table('layer_closure_cases')->where('closure_id', $closure)->value('case_id'));
        $this->assertSame('waiting', DB::table('layer_closure_steps')->where('closure_id', $closure)->where('kind', 'list_cases')->value('state'));
        $this->assertGreaterThan(0, DB::table('audit_log')->where('ref', 'F-LEG-048')->where('rejected', false)->count(), 'Each batch is a recorded act.');
    }

    public function test_an_open_case_moves_only_by_a_justices_order(): void
    {
        $closure = $this->pass();
        app(LayerClosureRunner::class)->advance($closure);
        $url = "/jurisdictions/disintermediation/closing-cases/{$this->ids['open']}/venue";

        // The job did not move it.
        $this->assertSame($this->ids['court'], DB::table('cases')->where('id', $this->ids['open'])->value('judiciary_id'));

        $stranger = $this->user('stranger@example.test');
        $this->actingAs($stranger)->postJson($url, ['to_jurisdiction_id' => $this->ids['north']])->assertStatus(422);
        $this->actingAs($this->judge())->postJson($url, ['to_jurisdiction_id' => $this->ids['south']])->assertStatus(422)
            ->assertJsonPath('message', 'That place has no working court yet. The case waits until it has one.');
        $this->actingAs($this->judge())->postJson($url, ['to_jurisdiction_id' => $this->ids['top']])->assertStatus(422);
        $this->assertSame('waiting', DB::table('layer_closure_cases')->where('case_id', $this->ids['open'])->value('state'));

        $this->actingAs($this->judge(2))->postJson($url, ['to_jurisdiction_id' => $this->ids['north'], 'reason' => 'North holds the parties.'])->assertOk();
        $moved = DB::table('cases')->where('id', $this->ids['open'])->first();
        $this->assertSame($this->ids['northCourt'], $moved->judiciary_id);
        $this->assertSame($this->ids['north'], $moved->jurisdiction_id);
        $this->assertStringStartsWith('mv-', $moved->docket_no);
        $venue = DB::table('layer_closure_cases')->where('case_id', $this->ids['open'])->first();
        $this->assertSame('moved', $venue->state);
        $this->assertSame('case-2026-001', $venue->from_docket_no);
        $this->assertSame($this->judge(2)->id, $venue->ordered_by_user_id);
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-JDG-021')->where('rejected', false)->count());
        $this->assertSame('done', DB::table('layer_closures')->where('id', $closure)->value('status'));

        // A moved case does not move again.
        $this->actingAs($this->judge())->postJson($url, ['to_jurisdiction_id' => $this->ids['north']])->assertStatus(422);
    }

    public function test_the_job_resumes_after_a_stop_and_does_not_copy_twice(): void
    {
        config(['cga.layer_closure.batch' => 1]);
        $closure = $this->pass();
        $runner = app(LayerClosureRunner::class);

        // A stop after three batches leaves the closing running.
        $first = $runner->advance($closure, 3);
        $this->assertSame(3, $first['batches']);
        $this->assertSame('running', $first['status']);
        $this->assertTrue($runner->hasWork($closure));

        // A second start finishes it.
        $runner->advance($closure);
        $this->assertFalse($runner->hasWork($closure));
        $copies = DB::table('layer_record_copies')->count();
        $marks = DB::table('layer_closure_marks')->count();
        $this->assertSame(8, $copies, 'Two children, four records each.');
        $this->assertSame(8, $marks, 'Three institutions and five seats.');

        // A step that lost its place runs again and copies nothing twice.
        DB::table('layer_closure_steps')->where('closure_id', $closure)->where('kind', 'copy_cases')
            ->update(['state' => 'pending', 'cursor' => null, 'done_count' => 0]);
        DB::table('layer_closure_steps')->where('closure_id', $closure)->where('kind', 'list_cases')->update(['state' => 'pending', 'cursor' => null]);
        $runner->advance($closure);
        $this->assertSame($copies, DB::table('layer_record_copies')->count());
        $this->assertSame(1, DB::table('layer_closure_cases')->count());

        // Opening the closing again returns the same closing with the same steps.
        $steps = DB::table('layer_closure_steps')->count();
        $this->assertSame($closure, app(LayerClosures::class)->begin(DisintermediationProcess::query()->findOrFail($this->ids['process'])));
        $this->assertSame($steps, DB::table('layer_closure_steps')->count());
    }

    public function test_the_page_shows_each_step_its_count_its_state_and_what_waits(): void
    {
        $closure = $this->pass();
        app(LayerClosureRunner::class)->advance($closure);
        $url = "/jurisdictions/disintermediation/{$this->ids['process']}/closing";

        $page = $this->actingAs($this->user('reader@example.test'))->get($url, ['X-Inertia' => 'true'])->assertOk();
        $page->assertJsonPath('component', 'Jurisdictions/LayerClosing');
        $props = $page->json('props');
        $this->assertSame('waiting', $props['closure']['status']);
        $this->assertSame(['close_legislature', 'close_executive', 'close_judiciary', 'end_appointments', 'resize_type_b'], array_slice(array_column($props['steps'], 'kind'), 0, 5));
        $this->assertSame(5 + 2 * 4 + 1, count($props['steps']));
        $this->assertSame(5, $props['judges_ended']);
        $this->assertSame(1, $props['cases']['waiting']);
        $this->assertFalse($props['viewer_may_order']);
        $north = collect($props['children'])->firstWhere('id', $this->ids['north']);
        $this->assertSame(['laws' => 1, 'committees' => 1, 'orders' => 1, 'court_records' => 2, 'has_court' => true],
            ['laws' => $north['laws'], 'committees' => $north['committees'], 'orders' => $north['orders'], 'court_records' => $north['court_records'], 'has_court' => $north['has_court']]);

        $judgeView = $this->actingAs($this->judge())->get($url.'?child='.$this->ids['north'], ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertTrue($judgeView['viewer_may_order']);
        $this->assertCount(4, $judgeView['copies']['rows']);
    }

    public function test_the_level_above_counts_its_type_b_seats_again_over_the_former_children(): void
    {
        $closure = $this->pass();
        app(LayerClosureRunner::class)->advance($closure);

        // Top now holds North and South as its constituents. The one ladder gives 5 each: 10, within Type A 14.
        $top = DB::table('legislatures')->where('id', $this->ids['topLeg'])->first();
        $this->assertSame([14, 10, 24, 12, 5, 0], [(int) $top->type_a_seats, (int) $top->type_b_seats, (int) $top->total_seats,
            (int) $top->quorum_required, (int) $top->type_b_rep_floor, (int) $top->type_b_needs_districting]);
        $this->assertSame(\App\Services\Legislature\TypeBSeatLadder::apportion(14, [1000, 2000], 5, 3000)['seats'], (int) $top->type_b_seats);
        $this->assertSame('done', DB::table('layer_closure_steps')->where('closure_id', $closure)->where('kind', 'resize_type_b')->value('state'));

        // The batch is a recorded act that names the change.
        $entry = DB::table('audit_log')->where('ref', 'F-LEG-048')->where('payload', 'like', '%type_b_after%')->first();
        $this->assertNotNull($entry);
        $payload = json_decode((string) $entry->payload, true);
        $detail = $payload['detail'] ?? ($payload['recorded']['detail'] ?? null);
        $this->assertSame([5, 10, 2], [$detail['type_b_before'], $detail['type_b_after'], $detail['constituents']]);
    }

    /** A place with a legislature, an executive and a court, and one record of each kind. */
    private function memberWithRecords(string $name, string $parent): array
    {
        $now = now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $place = $this->row('jurisdictions', ['name' => $name, 'parent_id' => $parent, 'population' => 500] + $stamp);
        $leg = $this->row('legislatures', ['jurisdiction_id' => $place, 'status' => 'active'] + $stamp);
        $exe = $this->row('executives', ['jurisdiction_id' => $place, 'status' => 'elected'] + $stamp);
        $court = $this->row('judiciaries', ['jurisdiction_id' => $place, 'status' => 'appointed'] + $stamp);
        $committee = $this->row('committees', ['legislature_id' => $leg, 'name' => "$name water committee"] + $stamp);
        $this->row('committee_meetings', ['committee_id' => $committee, 'scheduled_for' => $now->copy()->subDays(3), 'status' => 'adjourned', 'agenda' => '[]'] + $stamp);
        $this->row('executive_orders', ['executive_id' => $exe, 'order_no' => 'EO-9', 'title' => "$name wells", 'body' => 'Dig wells.', 'status' => 'issued', 'issued_at' => $now] + $stamp);
        $case = $this->row('cases', ['docket_no' => 'case-2026-090', 'judiciary_id' => $court, 'jurisdiction_id' => $place, 'title' => "$name dispute", 'status' => 'accepted', 'accepted_at' => $now] + $stamp);
        $this->row('case_filings', ['case_id' => $case, 'filing_form' => 'F-IND-017', 'filing_kind' => 'case_filing', 'title' => 'Claim', 'body' => 'A claim.', 'created_at' => $now]);

        return compact('place', 'leg', 'exe', 'court', 'committee', 'case');
    }

    public function test_a_union_copies_each_members_records_up_to_the_union_and_closes_nothing(): void
    {
        $now = now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $alliance = $this->row('jurisdictions', ['name' => 'Alliance', 'parent_id' => $this->ids['top']] + $stamp);
        $lake = $this->memberWithRecords('Lake', $this->ids['top']);
        $hill = $this->memberWithRecords('Hill', $this->ids['top']);

        $mjv = $this->row('multi_jurisdiction_votes', ['kind' => 'union', 'subject_type' => 'union_processes', 'initiating_legislature_id' => $lake['leg'],
            'basis' => 'supermajority', 'constituent_total' => 2, 'required' => 2, 'yes_count' => 2, 'status' => 'passed'] + $stamp);
        $process = \App\Models\UnionProcess::create(['kind' => 'formation', 'applicant_jurisdiction_ids' => [$lake['place'], $hill['place']],
            'union_jurisdiction_id' => $alliance, 'constituent_process_id' => $mjv, 'initiating_legislature_id' => $lake['leg'],
            'applicant_supermajority_met' => true, 'status' => 'open']);
        DB::table('multi_jurisdiction_votes')->where('id', $mjv)->update(['subject_id' => $process->id]);

        app(\App\Services\Jurisdictions\UnionService::class)->finalize($process);
        $this->assertSame('passed', $process->refresh()->status);
        $closure = app(LayerClosures::class)->forProcess((string) $process->id);
        $this->assertNotNull($closure, 'A passed union opens its record copy.');
        $this->assertSame('done', app(LayerClosureRunner::class)->advance((string) $closure->id)['status']);

        // The same copy in reverse: each member's records are held by the union, with history and source.
        foreach ([$lake, $hill] as $member) {
            $copies = DB::table('layer_record_copies')->where('target_jurisdiction_id', $alliance)->where('source_jurisdiction_id', $member['place']);
            $this->assertSame(['committee' => 1, 'court_case' => 1, 'executive_order' => 1],
                (clone $copies)->select('source_type', DB::raw('count(*) as n'))->groupBy('source_type')->orderBy('source_type')->pluck('n', 'source_type')->map(fn ($n) => (int) $n)->all());
            $committee = json_decode((string) (clone $copies)->where('source_type', 'committee')->value('snapshot'), true);
            $this->assertTrue($committee['source']['mirrored']);
            $this->assertSame($member['place'], $committee['source']['jurisdiction_id']);
            $this->assertSame(['meeting'], array_column($committee['history'], 'event'));
            $case = json_decode((string) (clone $copies)->where('source_type', 'court_case')->value('snapshot'), true);
            $this->assertSame('filing', $case['history'][0]['event']);
            // The originals stay with the member and its institutions stay open.
            $this->assertSame('active', DB::table('legislatures')->where('id', $member['leg'])->value('status'));
            $this->assertSame($member['court'], DB::table('cases')->where('id', $member['case'])->value('judiciary_id'));
        }
        $this->assertSame(0, DB::table('layer_closure_marks')->where('closure_id', $closure->id)->count(), 'A union closes nothing.');
        $this->assertSame(0, DB::table('layer_closure_cases')->where('closure_id', $closure->id)->count());
        // Each step counts only its own member's copies.
        $this->assertSame([1], DB::table('layer_closure_steps')->where('closure_id', $closure->id)->pluck('done_count')->unique()->values()->all());

        // The union page shows the copy for each member.
        $props = $this->get('/jurisdictions/union-formation', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $row = collect($props['processes'])->firstWhere('id', (string) $process->id);
        $this->assertSame('Alliance', $row['record_copies']['union']);
        $lakeRow = collect($row['record_copies']['members'])->firstWhere('id', $lake['place']);
        $this->assertSame(['Lake', 1, 1, 1], [$lakeRow['name'], $lakeRow['committees'], $lakeRow['orders'], $lakeRow['court_records']]);

        // Opening it again returns the same closing.
        $this->assertSame((string) $closure->id, app(LayerClosures::class)->beginUnion($process->refresh()));
    }
}
