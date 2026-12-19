<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\AuditService;
use App\Services\PublicFinance\BudgetDrafts;
use App\Services\PublicFinance\PublicFinancePage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane xf-gaps: the public finance page drafts a budget and moves it to a vote.
 *
 * The page posts to the two budget doors (BudgetController). Each door files F-LEG-039, the same
 * form the guided flow `budget-act` files: one write path. This test walks the doors as the page
 * does (a JSON call) on real rows:
 *
 *   - a member with no training is told to take it, and nothing is written (the training gate now
 *     covers F-LEG-039);
 *   - a trained member saves a draft with two lines, the total is the sum, and the draft is listed;
 *   - the member moves it to a vote: its state is "in a vote", and a second vote is refused;
 *   - a person with no seat is refused at both doors, and still reads the budgets.
 *
 * The other cards of the page need the money tables of later migrations. They are read by
 * PublicFinanceTest. Here the page is the budgets part only, read by the real BudgetDrafts.
 *
 * Runs on the sqlite fixture connection (Concerns/RoleFlowSupport).
 */
class BudgetDraftPageTest extends TestCase
{
    use RoleFlowSupport;

    private string $legislature;

    private string $place;

    private string $currency;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRole();
        $this->app->instance(PublicFinancePage::class, new class extends PublicFinancePage
        {
            public function __construct() {}

            public function build(object $place, ?User $viewer): array
            {
                $budgets = app(BudgetDrafts::class);

                return ['place' => ['id' => (string) $place->id], 'budget' => [
                    'drafts' => $budgets->forPlace((string) $place->id),
                    'departments' => $budgets->departments((string) $place->id),
                ]];
            }
        });
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    /** A real chamber of a real root place with an executive and a currency. @return array{User, User} */
    private function chamber(): array
    {
        $ann = $this->person('Ann');
        $di = $this->person('Di');
        [$this->legislature, $this->place] = $this->realChamber([$ann, $di]);
        DB::table('executives')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $this->legislature, 'delegated_member_count' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->currency = (string) Str::uuid();
        DB::table('currencies')->insert(['id' => $this->currency, 'jurisdiction_id' => $this->place, 'name' => 'Credit', 'code' => 'CR', 'symbol' => 'C',
            'precision' => 2, 'created_at' => now(), 'updated_at' => now()]);

        return [$ann, $di];
    }

    /** The member passed the training of the legislature track (a filed completion, as the gate reads it). */
    private function train(User $user): void
    {
        app(AuditService::class)->append('education', 'education.training_completed',
            ['track_key' => config('cga.education.gated_forms')['F-LEG-039']], 'F-EDU-001', (string) $user->id);
    }

    private function draft(array $lines = [['line' => 'Roads', 'amount' => '1200.50'], ['line' => 'Parks', 'amount' => '300']]): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/legislatures/{$this->legislature}/budgets", ['fiscal_label' => '2027', 'lines' => $lines, 'currency_id' => $this->currency]);
    }

    public function test_a_member_with_no_training_is_told_to_take_it_and_nothing_is_written(): void
    {
        [$ann] = $this->chamber();
        $this->actingAs($ann);

        $refused = $this->draft()->assertStatus(422);
        $this->assertSame('legislature', $refused->json('training_required.track'));
        $this->assertSame('/learn/legislature', $refused->json('training_required.lesson_href'));
        $this->assertSame(0, DB::table('budgets')->count());
    }

    public function test_a_trained_member_saves_a_draft_and_moves_it_to_a_vote_once(): void
    {
        [$ann] = $this->chamber();
        $this->train($ann);
        $this->actingAs($ann);

        $saved = $this->draft()->assertOk();
        $this->assertTrue($saved->json('ok'));
        $this->assertSame('budget_drafted', $saved->json('recorded'));
        $budget = $saved->json('finance.budget.drafts.0');
        $this->assertSame('2027', $budget['fiscal_label']);
        $this->assertSame('draft', $budget['state']);
        $this->assertSame($this->legislature, $budget['legislature_id']);
        $this->assertSame(0, bccomp('1500.5', (string) $budget['total'], 6), (string) $budget['total']);
        $this->assertSame(['Parks', 'Roads'], array_column($budget['lines'], 'line'), 'the lines are listed by purpose');
        $this->assertNull($budget['vote_id']);
        $this->assertSame(1, DB::table('budgets')->where('status', 'draft')->count());
        $this->assertSame(0, DB::table('appropriations')->count(), 'a draft sets no money aside');

        $moved = $this->postJson("/legislatures/{$this->legislature}/budgets/{$budget['id']}/enact")->assertOk();
        $this->assertSame('budget_enactment_proposed', $moved->json('recorded'));
        $this->assertSame('in_vote', $moved->json('finance.budget.drafts.0.state'));
        $this->assertNotNull($moved->json('finance.budget.drafts.0.vote_id'));
        $this->assertTrue(app(BudgetDrafts::class)->inVote($this->legislature, $budget['id']));
        $this->assertSame(1, DB::table('chamber_votes')->where('status', 'open')->count());

        // One open vote for one budget.
        $again = $this->postJson("/legislatures/{$this->legislature}/budgets/{$budget['id']}/enact")->assertStatus(422);
        $this->assertSame('A vote on this budget is open now.', $again->json('message'));
        $this->assertSame(1, DB::table('chamber_vote_proposals')->count());

        // A vote that did not adopt the budget leaves a draft that may be moved again.
        DB::table('chamber_vote_proposals')->update(['status' => 'rejected']);
        $this->assertFalse(app(BudgetDrafts::class)->inVote($this->legislature, $budget['id']));
        $this->assertSame('vote_failed', app(BudgetDrafts::class)->forPlace($this->place)[0]['state']);
    }

    public function test_a_draft_with_a_bad_line_is_refused_with_the_reason(): void
    {
        [$ann] = $this->chamber();
        $this->train($ann);
        $this->actingAs($ann);

        $this->draft([['line' => 'Roads', 'amount' => '0']])->assertStatus(422)->assertJsonPath('message', 'A budget line carries a positive amount.');
        $this->draft([['line' => 'Roads', 'amount' => 'ten']])->assertStatus(422);
        $this->draft([])->assertStatus(422);
        $this->assertSame(0, DB::table('budgets')->count());
    }

    public function test_a_person_with_no_seat_is_refused_at_both_doors_and_still_reads_the_budgets(): void
    {
        [$ann] = $this->chamber();
        $this->train($ann);
        $this->actingAs($ann);
        $id = $this->draft()->assertOk()->json('finance.budget.drafts.0.id');

        $bo = $this->person('Bo');
        $this->train($bo);
        $this->actingAs($bo);
        $refused = $this->draft()->assertStatus(422);
        $this->assertNotSame('', trim((string) $refused->json('message')));
        $this->postJson("/legislatures/{$this->legislature}/budgets/{$id}/enact")->assertStatus(422);
        $this->assertSame(1, DB::table('budgets')->count());
        $this->assertSame(0, DB::table('chamber_vote_proposals')->count());

        // Everyone reads the budgets and their state.
        $seen = app(BudgetDrafts::class)->forPlace($this->place);
        $this->assertSame([$id], array_column($seen, 'id'));
        $this->assertSame('draft', $seen[0]['state']);
    }
}
