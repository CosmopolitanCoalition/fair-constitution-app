<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\EngineResult;
use App\Domain\Forms\FormRegistry;
use App\Domain\Forms\Handlers\BorrowingAction;
use App\Domain\Forms\Handlers\GrantApplicationFiling;
use App\Domain\Forms\Handlers\GrantDecision;
use App\Domain\Forms\Handlers\TaxReturn;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Bill;
use App\Models\Law;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\AuditService;
use App\Services\BillService;
use App\Services\Economy\LedgerService;
use App\Services\PublicFinance\FinanceActSchedules;
use App\Services\PublicFinance\PublicFinanceEvents;
use App\Services\PublicFinance\TaxReturns;
use App\Services\PublicFinance\TreasuryOffice;
use App\Services\PublicRecordService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Lane public-finance (W-0703): revenue acts, tax returns, borrowing and grants on the one ledger.
 *
 * Runs on the sqlite fixture connection with hand-made tables shaped like the real ones. The
 * ledger writer is replaced by a recorder that keeps treasury balances, because the real one
 * takes a Postgres advisory lock. The account code above it is the real AccountService.
 */
class PublicFinanceTest extends TestCase
{
    private string $root;

    private string $place;

    private string $currency;

    private string $executive;

    private PublicFinanceLedgerRecorder $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('users');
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
        $this->tables();
        (require base_path('database/migrations/2027_01_04_100000_public_finance_actions.php'))->up();

        $this->ledger = new PublicFinanceLedgerRecorder();
        $this->app->instance(LedgerService::class, $this->ledger);
        $audit = Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry());
        $this->app->instance(AuditService::class, $audit);
        $records = Mockery::mock(PublicRecordService::class);
        $records->shouldReceive('publish')->andReturnUsing(fn () => new PublicRecord());
        $this->app->instance(PublicRecordService::class, $records);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->root = (string) Str::uuid();
        $this->place = (string) Str::uuid();
        $this->currency = (string) Str::uuid();
        $this->executive = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            ['id' => $this->root, 'parent_id' => null, 'name' => 'Root', 'slug' => 'root', 'created_at' => now(), 'updated_at' => now()],
            ['id' => $this->place, 'parent_id' => $this->root, 'name' => 'Riverton', 'slug' => 'riverton', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('currencies')->insert(['id' => $this->currency, 'jurisdiction_id' => $this->root, 'name' => 'Credit', 'code' => 'CR', 'symbol' => 'C', 'precision' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('executives')->insert(['id' => $this->executive, 'jurisdiction_id' => $this->place, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ── 1. A revenue act creates its stream and levy only when enacted ──

    public function test_a_revenue_act_creates_its_stream_and_levy_only_when_the_bill_is_enacted(): void
    {
        $schedules = $this->schedules();
        $member = $this->member();
        $legislature = (new Legislature())->forceFill(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place]);
        $input = ['name' => 'Road fund', 'base' => 'income', 'rate_percent' => '2.5', 'payer_kind' => 'residents', 'period_kind' => 'year', 'starts_on' => '2027-01-01'];

        $failed = $schedules->propose($legislature, $member, 'revenue', $input);
        $this->assertSame(0, DB::table('revenue_streams')->count(), 'A proposed act writes nothing.');
        $this->assertSame(0, DB::table('levies')->count());

        // The bill fails: the schedule lapses and still nothing exists.
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $failed['bill_id'], 'status' => Bill::STATUS_FAILED]), null);
        $this->assertSame('lapsed', DB::table('finance_act_schedules')->where('id', $failed['schedule_id'])->value('status'));
        $this->assertSame(0, DB::table('revenue_streams')->count());

        // A passed bill without a law is not enacted either.
        $second = $schedules->propose($legislature, $member, 'revenue', $input);
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $second['bill_id'], 'status' => Bill::STATUS_PASSED]), null);
        $this->assertSame(0, DB::table('revenue_streams')->count());

        // Enacted: the stream and the levy exist under the enacting act.
        $third = $schedules->propose($legislature, $member, 'revenue', $input);
        $law = (new Law())->forceFill(['id' => (string) Str::uuid()]);
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $third['bill_id'], 'status' => Bill::STATUS_ENACTED]), $law);

        $stream = DB::table('revenue_streams')->first();
        $this->assertSame('active', $stream->status);
        $this->assertSame((string) $law->id, (string) $stream->enacting_act_id);
        $levy = DB::table('levies')->first();
        $this->assertSame('0.025', rtrim(rtrim(bcadd((string) $levy->rate, '0', 6), '0'), '.'));
        $this->assertSame('residents', $levy->payer_kind);
        $this->assertSame('in_force', DB::table('finance_act_schedules')->where('id', $third['schedule_id'])->value('status'));

        // Resolving the same bill again writes nothing more.
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $third['bill_id'], 'status' => Bill::STATUS_ENACTED]), $law);
        $this->assertSame(1, DB::table('revenue_streams')->count());
    }

    public function test_the_bill_path_calls_the_schedule_hook_and_a_borrowing_act_authorises_only_on_enactment(): void
    {
        // The enactment hook sits in the one bill resolution path.
        $source = file_get_contents(app_path('Services/BillService.php'));
        $this->assertStringContainsString('FinanceActSchedules::class)->onBillResolved(', $source);

        $schedules = $this->schedules();
        $legislature = (new Legislature())->forceFill(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place]);
        $proposed = $schedules->propose($legislature, $this->member(), 'borrowing', ['amount' => '1000', 'term_months' => 24, 'purpose' => 'A new bridge']);
        $this->assertSame(0, DB::table('borrowings')->count());

        $schedules->onBillResolved((new Bill())->forceFill(['id' => $proposed['bill_id'], 'status' => Bill::STATUS_ENACTED]), (new Law())->forceFill(['id' => (string) Str::uuid()]));
        $borrowing = DB::table('borrowings')->first();
        $this->assertSame('authorised', $borrowing->status);
        $this->assertSame(0, bccomp((string) $borrowing->principal, '1000', 6));
        $this->assertSame(24, (int) $borrowing->term_months);
    }

    // ── 2. Tax returns ─────────────────────────────────────────────────────

    public function test_a_return_computes_the_amount_from_the_enacted_rate_and_posts_it_to_the_treasury(): void
    {
        $levy = $this->levy(rate: '0.1');
        $resident = $this->user('resident@example.test');
        $this->fund('users', $resident->id, '500');

        $result = app(TaxReturn::class)->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared_sealed' => TaxReturns::seal('1200')]);

        $filing = DB::table('tax_filings')->where('id', $result['filing_id'])->first();
        $this->assertSame(0, bccomp((string) $filing->assessed, '120', 6), 'The amount is the declared base times the enacted rate.');
        $this->assertSame(0, bccomp((string) $filing->paid, '120', 6));
        $this->assertSame('settled', $filing->status);
        $this->assertSame('person', $filing->filer_kind);

        // One balanced posting from the filer's account into the place's treasury.
        $this->assertCount(1, $this->ledger->posts);
        $legs = $this->ledger->posts[0]['legs'];
        $this->assertSame(['economic_accounts', 'debit'], [$legs[0]['account_type'], $legs[0]['direction']]);
        $this->assertSame(['treasury_accounts', 'credit'], [$legs[1]['account_type'], $legs[1]['direction']]);
        $this->assertSame(0, bccomp($this->treasuryBalance(), '120', 6));
        $this->assertSame(0, bccomp((string) DB::table('economic_accounts')->where('id', $filing->account_id)->value('balance'), '380', 6));

        // The recorded payload names the return, never an amount.
        $this->assertArrayNotHasKey('assessed', $result);
        $this->assertArrayNotHasKey('declared', $result);
        $this->assertTrue((bool) DB::table('public_finance_events')->where('subject_id', $result['filing_id'])->value('private'));
    }

    public function test_a_second_return_for_the_same_period_is_refused_and_an_amendment_settles_the_difference(): void
    {
        $levy = $this->levy(rate: '0.1');
        $resident = $this->user('resident@example.test');
        $this->fund('users', $resident->id, '500');
        $handler = app(TaxReturn::class);
        $first = $handler->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared' => '1000']);

        try {
            $handler->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared' => '2000']);
            $this->fail('A second return for the same period is refused.');
        } catch (ConstitutionalViolation $refusal) {
            $this->assertStringContainsString('already filed', $refusal->getMessage());
        }
        $this->assertSame(1, DB::table('tax_filings')->count());

        // An amendment lowers the base: the treasury refunds the difference.
        $amended = $handler->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared' => '600', 'amend' => true]);
        $this->assertSame($first['filing_id'], $amended['filing_id']);
        $filing = DB::table('tax_filings')->where('id', $first['filing_id'])->first();
        $this->assertSame(1, (int) $filing->amendments);
        $this->assertSame(0, bccomp((string) $filing->assessed, '60', 6));
        $this->assertSame(0, bccomp((string) $filing->paid, '60', 6));
        $this->assertSame(0, bccomp($this->treasuryBalance(), '60', 6));
        $this->assertSame(1, DB::table('tax_filings')->count());

        // A period before the levy starts, or in the wrong shape, is refused.
        $this->expectException(ConstitutionalViolation::class);
        $handler->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2026', 'declared' => '10']);
    }

    // ── 3. Borrowing ───────────────────────────────────────────────────────

    public function test_borrowing_is_never_drawn_beyond_what_the_act_authorised_and_only_an_officer_draws(): void
    {
        $borrowing = (string) Str::uuid();
        DB::table('borrowings')->insert(['id' => $borrowing, 'jurisdiction_id' => $this->place, 'currency_id' => $this->currency, 'principal' => '1000',
            'terms' => '24 months. A new bridge', 'status' => 'authorised', 'enacting_act_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $lender = $this->user('lender@example.test');
        $officer = $this->officer('officer@example.test');
        $stranger = $this->user('stranger@example.test');
        $handler = app(BorrowingAction::class);

        $this->assertRefused(fn () => $handler->handle($lender, ['action' => 'lend', 'borrowing_id' => $borrowing, 'amount' => '1200']), 'more than the act');
        $handler->handle($lender, ['action' => 'lend', 'borrowing_id' => $borrowing, 'amount' => '1000']);
        $this->fund('users', $lender->id, '2000');

        $this->assertRefused(fn () => $handler->handle($stranger, ['action' => 'draw', 'borrowing_id' => $borrowing, 'amount' => '100']), 'seated member of the executive');
        $this->assertRefused(fn () => $handler->handle($lender, ['action' => 'draw', 'borrowing_id' => $borrowing, 'amount' => '100']), 'seated member of the executive');

        $handler->handle($officer, ['action' => 'draw', 'borrowing_id' => $borrowing, 'amount' => '600']);
        $this->assertRefused(fn () => $handler->handle($officer, ['action' => 'draw', 'borrowing_id' => $borrowing, 'amount' => '500']), 'the act authorised');
        $handler->handle($officer, ['action' => 'draw', 'borrowing_id' => $borrowing, 'amount' => '400']);
        $this->assertSame(0, bccomp((string) DB::table('borrowings')->where('id', $borrowing)->value('drawn'), '1000', 6));
        $this->assertSame(0, bccomp($this->treasuryBalance(), '1000', 6));

        $this->assertRefused(fn () => $handler->handle($officer, ['action' => 'repay', 'borrowing_id' => $borrowing, 'amount' => '1500']), 'still owed');
        $handler->handle($officer, ['action' => 'repay', 'borrowing_id' => $borrowing, 'amount' => '1000']);
        $this->assertSame('repaid', DB::table('borrowings')->where('id', $borrowing)->value('status'));
        $this->assertSame(0, bccomp($this->treasuryBalance(), '0', 6));
    }

    // ── 4. Grants ──────────────────────────────────────────────────────────

    public function test_an_award_beyond_the_budget_line_is_refused_and_a_person_without_office_cannot_award_or_pay(): void
    {
        $line = $this->line('300');
        $officer = $this->officer('officer@example.test');
        $resident = $this->user('resident@example.test');
        $other = $this->user('other@example.test');
        $decide = app(GrantDecision::class);
        $apply = app(GrantApplicationFiling::class);

        $this->assertRefused(fn () => $decide->handle($resident, ['action' => 'open_programme', 'appropriation_id' => $line, 'name' => 'Gardens']), 'seated member');
        $programme = $decide->handle($officer, ['action' => 'open_programme', 'appropriation_id' => $line, 'name' => 'Gardens'])['programme_id'];

        $big = $apply->handle($resident, ['programme_id' => $programme, 'amount' => '500', 'purpose' => 'A community garden'])['application_id'];
        $small = $apply->handle($other, ['programme_id' => $programme, 'amount' => '200', 'purpose' => 'Seeds and tools'])['application_id'];

        $this->assertRefused(fn () => $decide->handle($officer, ['action' => 'award', 'application_id' => $big]), 'exceeds');
        $this->assertRefused(fn () => $decide->handle($resident, ['action' => 'award', 'application_id' => $small]), 'seated member');
        $decide->handle($officer, ['action' => 'award', 'application_id' => $small]);
        $this->assertSame(0, bccomp((string) DB::table('appropriations')->where('id', $line)->value('remaining'), '100', 2));

        $this->assertRefused(fn () => $decide->handle($officer, ['action' => 'decline', 'application_id' => $big, 'reason' => '']), 'reason');
        $decide->handle($officer, ['action' => 'decline', 'application_id' => $big, 'reason' => 'Larger than the line.']);
        $this->assertSame('Larger than the line.', DB::table('grant_applications')->where('id', $big)->value('decision_reason'));

        // Payment comes from the treasury, within the award, by an officer only.
        DB::table('treasury_accounts')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'jurisdictions', 'owner_id' => $this->place, 'currency_id' => $this->currency,
            'balance' => '1000', 'public' => true, 'label' => 'Treasury', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertRefused(fn () => $decide->handle($other, ['action' => 'disburse', 'application_id' => $small, 'amount' => '50']), 'seated member');
        $this->assertRefused(fn () => $decide->handle($officer, ['action' => 'disburse', 'application_id' => $small, 'amount' => '250']), 'exceed the award');
        $paid = $decide->handle($officer, ['action' => 'disburse', 'application_id' => $small, 'amount' => '200']);
        $this->assertSame('grant_paid', $paid['action']);
        $this->assertSame(0, bccomp($this->treasuryBalance(), '800', 6));
        $payee = DB::table('grant_applications')->where('id', $small)->value('payee_account_id');
        $this->assertSame(0, bccomp((string) DB::table('economic_accounts')->where('id', $payee)->value('balance'), '200', 6));
    }

    // ── 5. The public page ────────────────────────────────────────────────

    public function test_the_public_page_shows_streams_lines_borrowings_and_grants_but_never_a_return(): void
    {
        $levy = $this->levy(rate: '0.1');
        $resident = $this->user('resident@example.test');
        $this->fund('users', $resident->id, '500');
        $filing = app(TaxReturn::class)->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared' => '1234.5'])['filing_id'];
        $this->line('300');

        $visitor = $this->getJson("/public-finance/{$this->place}")->assertOk();
        $body = $visitor->getContent();
        $this->assertSame('Road fund', $visitor->json('streams.0.name'));
        $this->assertSame('123.45', $visitor->json('streams.0.collected'), 'The stream total is public.');
        $this->assertSame('Parks', $visitor->json('lines.0.line'));
        $this->assertSame([], $visitor->json('my_returns'));
        $this->assertNull($visitor->json('office'));
        $this->assertStringNotContainsString($filing, $body, 'No return appears on the public page.');
        $this->assertStringNotContainsString('1234.5', $body, 'A declared base never appears.');
        $this->assertStringNotContainsString('levy_payment', $body);

        // Another signed-in person sees no return either. The slug works too.
        $other = $this->user('other@example.test');
        $seen = $this->actingAs($other)->getJson('/public-finance/riverton')->assertOk();
        $this->assertStringNotContainsString($filing, $seen->getContent());

        // The filer sees their own return. A treasury officer sees the returns of the place.
        $own = $this->actingAs($resident)->getJson("/public-finance/{$this->place}")->assertOk();
        $this->assertSame($filing, $own->json('my_returns.0.id'));
        $officer = $this->officer('officer@example.test');
        $office = $this->actingAs($officer)->getJson("/public-finance/{$this->place}")->assertOk();
        $this->assertSame($filing, $office->json('office.returns.0.id'));
    }

    /** Lane xf-gaps: everyone reads the budgets of the place with their state; only a member gets the chamber to draft in. */
    public function test_the_public_page_shows_the_budgets_with_their_state_to_everyone(): void
    {
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $this->place, 'created_at' => now(), 'updated_at' => now()]);
        $department = (string) Str::uuid();
        DB::table('departments')->insert(['id' => $department, 'jurisdiction_id' => $this->place, 'name' => 'Works', 'created_at' => now(), 'updated_at' => now()]);
        $budget = function (string $label, string $status, ?string $proposal, int $age) use ($legislature, $department): string {
            $id = (string) Str::uuid();
            DB::table('budgets')->insert(['id' => $id, 'jurisdiction_id' => $this->place, 'legislature_id' => $legislature, 'currency_id' => $this->currency,
                'fiscal_label' => $label, 'total' => '150.5', 'status' => $status, 'created_at' => now()->subMinutes($age), 'updated_at' => now()]);
            DB::table('budget_lines')->insert([
                ['id' => (string) Str::uuid(), 'budget_id' => $id, 'line' => 'Roads', 'amount' => '100.5', 'department_id' => $department, 'created_at' => now(), 'updated_at' => now()],
                ['id' => (string) Str::uuid(), 'budget_id' => $id, 'line' => 'Parks', 'amount' => '50', 'department_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ]);
            if ($proposal !== null) {
                DB::table('chamber_vote_proposals')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'proposal_kind' => 'budget_enactment',
                    'vote_id' => (string) Str::uuid(), 'payload' => json_encode(['budget_id' => $id]), 'status' => $proposal, 'created_at' => now(), 'updated_at' => now()]);
            }

            return $id;
        };
        $budget('2030', 'draft', null, 1);
        $budget('2029', 'draft', 'open', 2);
        $budget('2028', 'draft', 'rejected', 3);
        $budget('2027', 'enacted', 'adopted', 4);
        // A budget of another place is not on this page.
        DB::table('budgets')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->root, 'currency_id' => $this->currency,
            'fiscal_label' => 'Root 2030', 'total' => '9', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

        $visitor = $this->getJson("/public-finance/{$this->place}")->assertOk();
        $this->assertSame(['2030', '2029', '2028', '2027'], array_column($visitor->json('budget.drafts'), 'fiscal_label'));
        $this->assertSame(['draft', 'in_vote', 'vote_failed', 'enacted'], array_column($visitor->json('budget.drafts'), 'state'));
        $this->assertSame('150.5', $visitor->json('budget.drafts.0.total'));
        // The lines are listed by purpose.
        $this->assertSame(['line' => 'Parks', 'amount' => '50', 'department' => null], collect($visitor->json('budget.drafts.0.lines.0'))->except('id')->all());
        $this->assertSame(['line' => 'Roads', 'amount' => '100.5', 'department' => 'Works'], collect($visitor->json('budget.drafts.0.lines.1'))->except('id')->all());
        $this->assertNull($visitor->json('budget.drafts.0.vote_id'));
        $this->assertNotNull($visitor->json('budget.drafts.1.vote_id'), 'an open vote is named');
        $this->assertNull($visitor->json('budget.drafts.2.vote_id'));
        $this->assertSame([['id' => $department, 'name' => 'Works']], $visitor->json('budget.departments'));
        $this->assertTrue($visitor->json('budget.has_executive'));
        $this->assertNull($visitor->json('viewer.legislature_id'), 'a visitor gets no chamber to draft in');

        // A signed-in person with no seat reads the same budgets and gets no chamber either.
        $other = $this->actingAs($this->user('reader@example.test'))->getJson("/public-finance/{$this->place}")->assertOk();
        $this->assertCount(4, $other->json('budget.drafts'));
        $this->assertNull($other->json('viewer.legislature_id'));

        // A serving member of the place's legislature gets the chamber: the page shows the draft form.
        $member = $this->user('member@example.test');
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $member->id,
            'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        $seat = $this->actingAs($member)->getJson("/public-finance/{$this->place}")->assertOk();
        $this->assertSame($legislature, $seat->json('viewer.legislature_id'));
    }

    // ── 6. The whole chain on one place (the done-when of W-0703) ───────────

    /**
     * A revenue act with a levy is enacted, a resident files a return against it, a borrowing act
     * is enacted and drawn, and an officer awards and pays a grant. The page then shows the levy,
     * the return, the borrowing and the grant payment, each with its ledger entry group and the
     * audit number of the filing that moved the money. No row is seeded by hand except the budget
     * line (the budget act has its own test) and the lender's funds.
     */
    public function test_one_place_runs_the_whole_chain_and_the_page_shows_each_movement_with_its_ledger_entry_and_audit_number(): void
    {
        // The engine writes the audit number onto the movements of every finance filing, on every channel.
        $engine = file_get_contents(app_path('Domain/Engine/ConstitutionalEngine.php'));
        $this->assertStringContainsString('PublicFinanceEvents::class)->stamp(new EngineResult($canonical, $entry, $recorded))', $engine);
        // What the engine does once it sealed a filing with this audit number.
        $seal = fn (array $recorded, int $seq) => app(PublicFinanceEvents::class)
            ->stamp(new EngineResult('F-TRE-000', (new AuditEntry())->forceFill(['seq' => $seq]), $recorded));

        $schedules = $this->schedules();
        $legislature = (new Legislature())->forceFill(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place]);
        $officer = $this->officer('officer@example.test');

        // 1. The legislature enacts a revenue stream with a levy of ten percent on income.
        $revenue = $schedules->propose($legislature, $this->member(), 'revenue', ['name' => 'Road fund', 'base' => 'income', 'rate_percent' => '10',
            'payer_kind' => 'residents', 'period_kind' => 'year', 'starts_on' => '2027-01-01']);
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $revenue['bill_id'], 'status' => Bill::STATUS_ENACTED]), (new Law())->forceFill(['id' => (string) Str::uuid()]));
        $levy = (string) DB::table('levies')->value('id');
        $this->assertNotSame('', $levy);

        // 2. A resident files a return against the levy.
        $resident = $this->user('resident@example.test');
        $this->fund('users', $resident->id, '500');
        $filed = app(TaxReturn::class)->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared' => '1000']);
        $seal($filed, 11);

        // 3. The legislature authorises a borrowing; a lender commits it and an officer draws part of it.
        $borrowAct = $schedules->propose($legislature, $this->member(), 'borrowing', ['amount' => '1000', 'term_months' => 24, 'purpose' => 'A new bridge']);
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $borrowAct['bill_id'], 'status' => Bill::STATUS_ENACTED]), (new Law())->forceFill(['id' => (string) Str::uuid()]));
        $borrowing = (string) DB::table('borrowings')->value('id');
        $lender = $this->user('lender@example.test');
        app(BorrowingAction::class)->handle($lender, ['action' => 'lend', 'borrowing_id' => $borrowing, 'amount' => '1000']);
        $this->fund('users', $lender->id, '2000');
        $drawn = app(BorrowingAction::class)->handle($officer, ['action' => 'draw', 'borrowing_id' => $borrowing, 'amount' => '400']);
        $seal($drawn, 12);

        // 4. An officer opens a programme on a budget line, awards an open application and pays it.
        $line = $this->line('300');
        $decide = app(GrantDecision::class);
        $programme = $decide->handle($officer, ['action' => 'open_programme', 'appropriation_id' => $line, 'name' => 'Gardens'])['programme_id'];
        $application = app(GrantApplicationFiling::class)->handle($resident, ['programme_id' => $programme, 'amount' => '200', 'purpose' => 'A community garden'])['application_id'];
        $decide->handle($officer, ['action' => 'award', 'application_id' => $application]);
        $paid = $decide->handle($officer, ['action' => 'disburse', 'application_id' => $application, 'amount' => '200']);
        $seal($paid, 13);

        // The treasury holds the tax and the draw, less the grant: 100 + 400 - 200.
        $this->assertSame(0, bccomp($this->treasuryBalance(), '300', 6));

        // The page, as the treasury officer reads it.
        $page = $this->actingAs($officer)->getJson("/public-finance/{$this->place}")->assertOk();
        $this->assertSame('Road fund', $page->json('streams.0.name'));
        $this->assertSame('100', $page->json('streams.0.collected'), 'The levy shows what it collected.');
        $this->assertSame('400', $page->json('borrowings.0.drawn'));
        $this->assertSame('200', $page->json('grants.0.paid'));
        $this->assertSame($filed['filing_id'], $page->json('office.returns.0.id'), 'The return shows to the officer.');

        $public = collect($page->json('events'))->keyBy('kind');
        $private = collect($page->json('office.payments'))->keyBy('kind');
        foreach ([[$private, 'levy_payment', 11], [$public, 'borrowing_draw', 12], [$public, 'grant_payment', 13]] as [$rows, $kind, $seq]) {
            $this->assertTrue($rows->has($kind), "The page lists the $kind movement.");
            $this->assertNotSame('', (string) $rows[$kind]['entry_group'], "The $kind movement names its ledger entry.");
            $this->assertSame($seq, $rows[$kind]['audit_seq'], "The $kind movement carries the audit number of its filing.");
        }
        $this->assertFalse($public->has('levy_payment'), 'A tax payment is never a public movement.');

        // Every movement named a ledger posting that exists: one per money movement, none more.
        $this->assertCount(3, $this->ledger->posts);
    }

    public function test_the_five_forms_are_registered_and_never_ask_a_fee(): void
    {
        foreach (['F-TRE-005', 'F-IND-018', 'F-TRE-006', 'F-TRE-007', 'F-TRE-008'] as $id) {
            $this->assertArrayHasKey($id, FormRegistry::FORMS);
            $this->assertArrayHasKey($id, FormRegistry::HANDLERS);
        }
        // Filing a return is never a condition of voting or candidacy: no election or residency code reads it.
        foreach (['app/Services/ElectionLifecycleService.php', 'app/Services/VoteCountingService.php'] as $path) {
            if (is_file(base_path($path))) {
                $this->assertStringNotContainsString('tax_filings', file_get_contents(base_path($path)));
            }
        }
    }

    // ── Fixtures ───────────────────────────────────────────────────────────

    private function tables(): void
    {
        $make = function (string $name, \Closure $columns): void {
            Schema::dropIfExists($name);
            Schema::create($name, $columns);
        };
        $make('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable()->unique();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name', 64);
            $t->string('code', 8);
            $t->string('symbol', 8);
            $t->smallInteger('precision')->default(2);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('treasury_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('owner_type', 24);
            $t->uuid('owner_id');
            $t->uuid('currency_id');
            $t->decimal('balance', 24, 6)->default(0);
            $t->boolean('public')->default(true);
            $t->string('label', 128)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('economic_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind', 16);
            $t->uuid('currency_id');
            $t->decimal('balance', 24, 6)->default(0);
            $t->string('status', 16)->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('economic_account_bindings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id')->unique();
            $t->string('owner_type', 16);
            $t->uuid('owner_id');
            $t->timestampsTz();
        });
        $make('executives', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status', 16)->default('forming');
            $t->timestamps();
            $t->softDeletes();
        });
        $make('executive_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('executive_id');
            $t->uuid('user_id')->nullable();
            $t->string('role', 16)->default('principal');
            $t->string('status', 16)->default('seated');
            $t->timestamps();
            $t->softDeletes();
        });
        $make('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestamps();
            $t->softDeletes();
        });
        $make('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id')->nullable();
            $t->string('status', 16);
            $t->timestamps();
            $t->softDeletes();
        });
        $make('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Lane xf-gaps: the budgets card of the page also reads these two tables (budgets and budget_lines are made below).
        $make('departments', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name');
            $t->string('status', 24)->default('operating');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('chamber_vote_proposals', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('proposal_kind', 32);
            $t->uuid('vote_id')->nullable();
            $t->text('payload');
            $t->string('status', 12)->default('open');
            $t->timestampsTz();
        });
        $make('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->string('act_number');
            $t->string('title');
            $t->uuid('enacting_bill_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('revenue_streams', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('currency_id');
            $t->string('name', 160);
            $t->string('kind', 16);
            $t->string('status', 16)->default('proposed');
            $t->uuid('enacting_act_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('levies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('revenue_stream_id');
            $t->string('base', 24);
            $t->decimal('rate', 9, 6);
            $t->boolean('civic_exempt')->default(true);
            $t->uuid('enacting_act_id')->nullable();
            $t->timestampsTz();
        });
        $make('tax_filings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id');
            $t->uuid('levy_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('period', 32);
            $t->decimal('declared', 24, 6)->default(0);
            $t->decimal('assessed', 24, 6)->default(0);
            $t->string('status', 16)->default('filed');
            $t->uuid('entry_group')->nullable();
            $t->timestampsTz();
        });
        $make('borrowings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('currency_id');
            $t->uuid('lender_account_id')->nullable();
            $t->decimal('principal', 24, 6);
            $t->text('terms');
            $t->string('status', 16)->default('authorised');
            $t->uuid('enacting_act_id')->nullable();
            $t->timestampsTz();
        });
        $make('appropriations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('law_id');
            $t->uuid('jurisdiction_id');
            $t->uuid('executive_id');
            $t->string('line');
            $t->decimal('amount', 18, 2);
            $t->decimal('remaining', 18, 2);
            $t->string('status', 12)->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('grant_applications', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('appropriation_id');
            // Nullable here as the migration makes it on Postgres: a person may apply.
            $t->uuid('applicant_org_id')->nullable();
            $t->decimal('amount', 18, 2);
            $t->text('purpose');
            $t->string('status', 12)->default('submitted');
            $t->uuid('decided_by_member_id')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('grant_disbursements', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('application_id');
            $t->decimal('amount', 18, 2);
            $t->uuid('disbursed_by_member_id');
            $t->timestampTz('disbursed_at');
            $t->timestampTz('created_at')->nullable();
        });
        // Lane xf-gaps: the budgets card of the page reads the place, the chamber, the label, the total
        // and the state of a budget, and the purpose, the amount and the department of a line.
        $make('budgets', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('currency_id');
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('legislature_id')->nullable();
            $t->string('fiscal_label', 64)->nullable();
            $t->decimal('total', 24, 6)->default(0);
            $t->string('status', 16)->default('draft');
            $t->timestampTz('enacted_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('budget_lines', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('budget_id');
            $t->uuid('appropriation_id')->nullable();
            $t->string('line', 160)->nullable();
            $t->decimal('amount', 24, 6)->nullable();
            $t->uuid('department_id')->nullable();
            $t->timestampsTz();
        });
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function officer(string $email): User
    {
        $user = $this->user($email);
        DB::table('executive_members')->insert(['id' => (string) Str::uuid(), 'executive_id' => $this->executive, 'user_id' => $user->id,
            'role' => 'principal', 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    }

    private function member(): LegislatureMember
    {
        return (new LegislatureMember())->forceFill(['id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'seated']);
    }

    /** The schedule service with a bill path that introduces a bill and nothing more. */
    private function schedules(): FinanceActSchedules
    {
        $bills = Mockery::mock(BillService::class);
        $bills->shouldReceive('introduce')->andReturnUsing(fn () => (new Bill())->forceFill(['id' => (string) Str::uuid(), 'status' => 'introduced']));

        return new FinanceActSchedules($bills, app(TreasuryOffice::class));
    }

    /** An enacted revenue stream with one levy on income, owed by residents each year from 2027. */
    private function levy(string $rate): string
    {
        $stream = (string) Str::uuid();
        $levy = (string) Str::uuid();
        $act = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $act, 'act_number' => 'A-1', 'title' => 'Revenue act: Road fund', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('revenue_streams')->insert(['id' => $stream, 'jurisdiction_id' => $this->place, 'currency_id' => $this->currency, 'name' => 'Road fund',
            'kind' => 'levy', 'status' => 'active', 'enacting_act_id' => $act, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('levies')->insert(['id' => $levy, 'revenue_stream_id' => $stream, 'base' => 'income', 'rate' => $rate, 'civic_exempt' => true,
            'enacting_act_id' => $act, 'payer_kind' => 'residents', 'period_kind' => 'year', 'starts_on' => '2027-01-01', 'created_at' => now(), 'updated_at' => now()]);

        return $levy;
    }

    /** An enacted budget line of the place's executive. */
    private function line(string $amount): string
    {
        $id = (string) Str::uuid();
        DB::table('appropriations')->insert(['id' => $id, 'law_id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'executive_id' => $this->executive,
            'line' => 'Parks', 'amount' => $amount, 'remaining' => $amount, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Give an owner an account with this balance. */
    private function fund(string $ownerType, string $ownerId, string $balance): void
    {
        $account = app(\App\Services\Economy\AccountService::class)->open($ownerType, $ownerId, $this->currency, $ownerType === 'users' ? 'user' : 'organization');
        DB::table('economic_accounts')->where('id', $account->id)->update(['balance' => $balance]);
    }

    private function treasuryBalance(): string
    {
        return bcadd((string) (DB::table('treasury_accounts')->where('owner_type', 'jurisdictions')->where('owner_id', $this->place)->value('balance') ?? '0'), '0', 6);
    }

    private function assertRefused(\Closure $filing, string $words): void
    {
        try {
            $filing();
            $this->fail("Expected a refusal containing \"$words\".");
        } catch (ConstitutionalViolation $refusal) {
            $this->assertStringContainsString($words, $refusal->getMessage());
        }
    }
}

/**
 * Records ledger postings and keeps treasury balances, as the real ledger does, without the
 * Postgres advisory lock. Economic account balances stay with AccountService.
 */
class PublicFinanceLedgerRecorder extends LedgerService
{
    /** @var list<array{kind:string, legs:array, ref_type:?string, ref_id:?string}> */
    public array $posts = [];

    public function post(string $kind, array $legs, ?string $refType = null, ?string $refId = null, bool $allowUnbalanced = false): string
    {
        $this->posts[] = ['kind' => $kind, 'legs' => $legs, 'ref_type' => $refType, 'ref_id' => $refId];

        foreach ($legs as $leg) {
            if ($leg['account_type'] !== 'treasury_accounts') {
                continue;
            }
            $current = (string) (DB::table('treasury_accounts')->where('id', $leg['account_id'])->value('balance') ?? '0');
            $next = $leg['direction'] === self::DIRECTION_CREDIT
                ? bcadd($current, (string) $leg['amount'], 6)
                : bcsub($current, (string) $leg['amount'], 6);
            DB::table('treasury_accounts')->where('id', $leg['account_id'])->update(['balance' => $next]);
        }

        return (string) Str::uuid();
    }

    // ── Lane milestones (W-0706): the awards that public finance earns at once ──

    public function test_a_filed_return_earns_the_private_achievement_and_an_enacted_revenue_act_puts_the_milestone_on_the_wall(): void
    {
        foreach (['2026_09_13_182000_achievement_sweep_cursors', '2027_01_04_190000_create_place_milestones_and_economy_achievements'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        // A revenue act is enacted: the first-revenue milestone of the place is on its public wall, with no person.
        $schedules = $this->schedules();
        $legislature = (new Legislature())->forceFill(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place]);
        $input = ['name' => 'Road fund', 'base' => 'income', 'rate_percent' => '10', 'payer_kind' => 'residents', 'period_kind' => 'year', 'starts_on' => '2027-01-01'];
        $act = $schedules->propose($legislature, $this->member(), 'revenue', $input);
        $this->assertSame([], $this->getJson('/jurisdictions/riverton/milestones/data')->assertOk()->json('items'), 'A proposed act earns nothing.');
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $act['bill_id'], 'status' => Bill::STATUS_ENACTED]), (new Law())->forceFill(['id' => (string) Str::uuid()]));
        $wall = $this->getJson('/jurisdictions/riverton/milestones/data')->assertOk()->json();
        $this->assertSame(['ACH-JUR-025'], array_column($wall['items'], 'id'));
        $this->assertStringNotContainsString('user', json_encode($wall));
        $row = DB::table('place_milestones')->where('jurisdiction_id', $this->place)->first();
        $this->assertSame((string) DB::table('revenue_streams')->value('id'), (string) $row->source_id);
        // A second stream of the same place earns nothing more.
        $again = $schedules->propose($legislature, $this->member(), 'revenue', ['name' => 'School fund'] + $input);
        $schedules->onBillResolved((new Bill())->forceFill(['id' => $again['bill_id'], 'status' => Bill::STATUS_ENACTED]), (new Law())->forceFill(['id' => (string) Str::uuid()]));
        $this->assertSame(1, DB::table('place_milestones')->count());

        // A resident files a tax return: the personal economy achievement is earned at once.
        $levy = (string) DB::table('levies')->value('id');
        $resident = $this->user('resident@example.test');
        $this->fund('users', $resident->id, '500');
        $this->assertSame(0, DB::table('economy_achievements')->count());
        app(TaxReturn::class)->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared_sealed' => TaxReturns::seal('1200')]);
        $earned = DB::table('economy_achievements')->where('user_id', $resident->id)->get();
        $this->assertSame(['ACH-ECO-001'], $earned->pluck('award_key')->all());
        $this->assertFalse((bool) $earned[0]->shown_on_profile, 'Private until the person shows it.');
        // The row keeps the fact only: no base, no amount.
        $this->assertSame([], array_values(array_intersect(array_keys((array) $earned[0]), ['declared', 'assessed', 'paid', 'amount'])));
        // The person sees it on their own page. An amended return earns nothing more.
        $this->assertSame('ACH-ECO-001', $this->actingAs($resident)->getJson('/settings/economy-achievements/data')->assertOk()->json('earned.0.award_key'));
        app(TaxReturn::class)->handle($resident, ['action' => 'file', 'levy_id' => $levy, 'period' => '2027', 'declared_sealed' => TaxReturns::seal('1500'), 'amend' => true]);
        $this->assertSame(1, DB::table('economy_achievements')->count());
        // The page that files a return exists, so the catalog entry no longer waits for a page.
        $this->assertFalse(\App\Domain\Achievements\AchievementCatalog::get('ACH-ECO-001')['awaiting_ui']);
        $this->assertNotNull(app('router')->getRoutes()->getByName('public-finance.show'));
    }
}
