<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Operator ruling 2026-12-19 (rubric advocate-files-on-any-case, work row W-0953): only an
 * advocate joined to a case acts for a party in it. An advocate may ask to join. A party may
 * invite an advocate. Each has an accept and a decline.
 *
 *   - a registered advocate who is not joined files F-ADV-002, F-ADV-003 and F-ADV-004: each is
 *     refused. The advocate asks to join (F-ADV-005); a party accepts (F-IND-028); each filing is
 *     then accepted;
 *   - a judge of the case accepts a request; a judge of the court who is not on the panel cannot;
 *   - a party invites an advocate (F-IND-028); the advocate declines, is invited again, accepts
 *     (F-ADV-005) and is joined; a person who is not a party cannot invite;
 *   - opening a new case as an advocate is unchanged: the advocate the case names is joined.
 *
 * Runs on the sqlite fixture connection (Flows/Concerns/CivicFlowFixture) through the real engine.
 */
class AdvocateJoinderTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $court;

    private string $case;

    private string $partyRow;

    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, string> */
    private array $advocates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts']);

        $this->place = (string) Str::uuid();
        $this->court = (string) Str::uuid();
        $this->case = (string) Str::uuid();
        $panel = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton', 'adm_level' => 4]);
        DB::table('judiciaries')->insert(['id' => $this->court, 'jurisdiction_id' => $this->place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        DB::table('cases')->insert(['id' => $this->case, 'docket_no' => 'case-2027-001', 'judiciary_id' => $this->court, 'jurisdiction_id' => $this->place,
            'kind' => 'civil', 'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-IND-017', 'status' => 'paneled', 'panel_id' => $panel]);
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $this->case, 'judiciary_id' => $this->court, 'size' => 3, 'severity_basis' => 'minor', 'status' => 'seated']);

        // Ann, Bo and Cy sit on the panel. Di is a judge of the court and is not on the panel.
        foreach (['ann', 'bo', 'cy', 'di'] as $i => $name) {
            $this->people[$name] = $this->person(ucfirst($name));
            $seat = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seat, 'judiciary_id' => $this->court, 'user_id' => $this->people[$name]->id, 'seat_number' => $i + 1, 'status' => 'seated']);
            if ($name !== 'di') {
                DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $seat,
                    'user_id' => $this->people[$name]->id, 'is_presiding' => $name === 'ann', 'status' => 'seated']);
            }
        }
        // Hale is a party of the case and a resident. Zed is a resident and no party.
        foreach (['hale', 'zed'] as $name) {
            $this->people[$name] = $this->person(ucfirst($name));
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->people[$name]->id, 'jurisdiction_id' => $this->place,
                'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0]);
        }
        $this->partyRow = (string) Str::uuid();
        DB::table('case_parties')->insert(['id' => $this->partyRow, 'case_id' => $this->case, 'party_role' => 'plaintiff', 'party_type' => 'individual',
            'party_user_id' => $this->people['hale']->id, 'status' => 'active']);
        // Bea, Cal and Dee are advocates registered with the court. None is joined to the case.
        foreach (['bea', 'cal', 'dee'] as $name) {
            $this->people[$name] = $this->person(ucfirst($name));
            $this->advocates[$name] = (string) Str::uuid();
            DB::table('advocates')->insert(['id' => $this->advocates[$name], 'user_id' => $this->people[$name]->id, 'judiciary_id' => $this->court,
                'jurisdiction_id' => $this->place, 'status' => 'registered', 'registered_at' => now()]);
        }
        app(RoleService::class)->flush();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    /** Files a form. Returns the record, or the words of the refusal under `refused`. */
    private function file(string $form, string $who, array $payload): array
    {
        try {
            return app(ConstitutionalEngine::class)->file($form, $this->people[$who], ['case_id' => $this->case] + $payload)->recorded;
        } catch (\Throwable $e) {
            return ['refused' => $e->getMessage()];
        }
    }

    public function test_an_advocate_who_is_not_joined_is_refused_then_asks_a_party_accepts_and_the_filings_are_taken(): void
    {
        $filings = ['F-ADV-002' => 'motion', 'F-ADV-003' => 'evidence', 'F-ADV-004' => 'brief'];
        foreach ($filings as $form => $kind) {
            $refused = $this->file($form, 'bea', ['title' => 'A '.$kind, 'body' => 'Text.']);
            $this->assertStringContainsString('joined to THIS case', $refused['refused'] ?? json_encode($refused), $form);
        }
        $this->assertSame(0, DB::table('case_filings')->count());

        // Bea asks to join. One request waits at a time.
        $asked = $this->file('F-ADV-005', 'bea', ['action' => 'request', 'party_id' => $this->partyRow]);
        $this->assertSame(['request', 'pending'], [$asked['origin'] ?? null, $asked['status'] ?? null], json_encode($asked));
        $this->assertStringContainsString('waits for its answer', $this->file('F-ADV-005', 'bea', ['action' => 'request'])['refused']);
        // A request is not a joinder: the filing is still refused.
        $this->assertArrayHasKey('refused', $this->file('F-ADV-002', 'bea', ['title' => 'A motion']));
        // A person who is no party and no judge of the case cannot answer. Nor can the advocate.
        $this->assertStringContainsString('A party of the case or a judge of the case', $this->file('F-IND-028', 'zed', ['action' => 'accept', 'joinder_id' => $asked['joinder_id']])['refused']);
        $this->assertArrayHasKey('refused', $this->file('F-ADV-005', 'bea', ['action' => 'accept', 'joinder_id' => $asked['joinder_id']]));

        // The party accepts. The party the request named takes the advocate.
        $accepted = $this->file('F-IND-028', 'hale', ['action' => 'accept', 'joinder_id' => $asked['joinder_id']]);
        $this->assertSame(['accepted', 'party'], [$accepted['status'] ?? null, $accepted['answered_as'] ?? null], json_encode($accepted));
        $this->assertSame($this->advocates['bea'], DB::table('case_parties')->where('id', $this->partyRow)->value('represented_by_advocate_id'));

        foreach ($filings as $form => $kind) {
            $filed = $this->file($form, 'bea', ['title' => 'A '.$kind, 'body' => 'Text.']);
            $this->assertSame($kind, $filed['filing_kind'] ?? null, json_encode($filed));
        }
        $this->assertSame(3, DB::table('case_filings')->where('advocate_id', $this->advocates['bea'])->count());
        // An answered request takes no second answer. A joined advocate does not ask again.
        $this->assertStringContainsString('is answered', $this->file('F-IND-028', 'hale', ['action' => 'decline', 'joinder_id' => $asked['joinder_id']])['refused']);
        $this->assertStringContainsString('is joined', $this->file('F-ADV-005', 'bea', ['action' => 'request'])['refused']);
    }

    public function test_a_judge_of_the_case_accepts_a_request_and_a_judge_off_the_panel_cannot(): void
    {
        $asked = $this->file('F-ADV-005', 'cal', []);
        $this->assertSame('pending', $asked['status'] ?? null, json_encode($asked));

        $this->assertArrayHasKey('refused', $this->file('F-IND-028', 'di', ['action' => 'accept', 'joinder_id' => $asked['joinder_id']]));
        $accepted = $this->file('F-IND-028', 'bo', ['action' => 'accept', 'joinder_id' => $asked['joinder_id']]);
        $this->assertSame(['accepted', 'judge'], [$accepted['status'] ?? null, $accepted['answered_as'] ?? null], json_encode($accepted));
        $this->assertSame('brief', $this->file('F-ADV-004', 'cal', ['title' => 'A brief'])['filing_kind'] ?? null);

        // A declined request does not join: Dee asks, the party declines, the filing is refused.
        $dee = $this->file('F-ADV-005', 'dee', []);
        $this->assertSame('declined', $this->file('F-IND-028', 'hale', ['action' => 'decline', 'joinder_id' => $dee['joinder_id']])['status'] ?? null);
        $this->assertStringContainsString('joined to THIS case', $this->file('F-ADV-002', 'dee', ['title' => 'A motion'])['refused']);
    }

    public function test_a_party_invites_an_advocate_who_declines_or_accepts(): void
    {
        // A person who is not a party of the case cannot invite.
        $this->assertStringContainsString('A party of the case invites', $this->file('F-IND-028', 'zed', ['action' => 'invite', 'advocate_id' => $this->advocates['dee']])['refused']);

        $invited = $this->file('F-IND-028', 'hale', ['action' => 'invite', 'advocate_id' => $this->advocates['dee']]);
        $this->assertSame(['invitation', 'pending'], [$invited['origin'] ?? null, $invited['status'] ?? null], json_encode($invited));
        // The party does not answer its own invitation. Another advocate does not answer it.
        $this->assertArrayHasKey('refused', $this->file('F-IND-028', 'hale', ['action' => 'accept', 'joinder_id' => $invited['joinder_id']]));
        $this->assertStringContainsString('The advocate the invitation names', $this->file('F-ADV-005', 'cal', ['action' => 'accept', 'joinder_id' => $invited['joinder_id']])['refused']);

        $this->assertSame('declined', $this->file('F-ADV-005', 'dee', ['action' => 'decline', 'joinder_id' => $invited['joinder_id']])['status'] ?? null);
        $this->assertArrayHasKey('refused', $this->file('F-ADV-003', 'dee', ['title' => 'A letter']));

        $again = $this->file('F-IND-028', 'hale', ['action' => 'invite', 'advocate_id' => $this->advocates['dee']]);
        $joined = $this->file('F-ADV-005', 'dee', ['action' => 'accept', 'joinder_id' => $again['joinder_id']]);
        $this->assertSame('accepted', $joined['status'] ?? null, json_encode($joined));
        $this->assertSame('evidence', $this->file('F-ADV-003', 'dee', ['title' => 'A letter'])['filing_kind'] ?? null);
        // The record of each step is on the chain.
        $this->assertSame(4, DB::table('audit_log')->where('event', 'case.advocate_joinder')->where('rejected', false)->count());
    }

    public function test_the_advocate_a_case_names_is_joined_with_no_request(): void
    {
        // Opening a new case as an advocate is unchanged: the case names its advocate.
        DB::table('cases')->where('id', $this->case)->update(['advocate_id' => $this->advocates['cal']]);
        $this->assertSame('motion', $this->file('F-ADV-002', 'cal', ['title' => 'A motion'])['filing_kind'] ?? null);
        $this->assertSame(0, DB::table('case_advocate_joinders')->count());
        // An ended case takes no new advocate.
        DB::table('cases')->where('id', $this->case)->update(['status' => 'closed']);
        $this->assertStringContainsString('has ended', $this->file('F-ADV-005', 'bea', [])['refused']);
    }
}
