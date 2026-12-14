<?php

namespace App\Services\PublicFinance;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Appropriation;
use App\Models\ExecutiveMember;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Economy\AccountService;
use App\Services\Executive\GrantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane public-finance (W-0703): open grant programmes, applications, decisions and payments.
 *
 * Built on the existing grant code. An appropriation is a budget line an enacted act created.
 * The executive opens a programme inside one line (F-TRE-008). A person, or the agent of an
 * organization, applies (F-TRE-007). A seated member of the administering executive awards or
 * declines with a reason, and pays within the award (F-TRE-008). GrantService keeps the rules it
 * already had: an award never exceeds what remains on the line, and payments never exceed the
 * award. This class adds the money: each payment moves from the jurisdiction's treasury to the
 * applicant's account through AccountService and the one ledger.
 *
 * A department board does not award grants here. GrantService records the decider as an
 * executive member, so a delegation to a department needs a change in GrantService first.
 */
class GrantDesk
{
    public const APPLY_FORM = 'F-TRE-007';

    public const DECIDE_FORM = 'F-TRE-008';

    private const CITATION = 'Art. II §9 · as implemented';

    public function __construct(
        private readonly GrantService $grants,
        private readonly AccountService $accounts,
        private readonly TreasuryOffice $office,
        private readonly PublicFinanceEvents $events,
    ) {}

    /** @return array<string, mixed> */
    public function openProgramme(User $actor, string $appropriationId, string $name, ?string $description): array
    {
        $appropriation = $this->appropriation($appropriationId);
        $member = $this->decider($actor, $appropriation);

        if ($appropriation->status !== Appropriation::STATUS_ACTIVE) {
            throw new ConstitutionalViolation(__('This budget line has nothing left to give.'), self::CITATION);
        }

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new ConstitutionalViolation(__('A grant programme has a name (up to 160 letters).'), self::CITATION);
        }

        $id = (string) Str::uuid();
        DB::table('grant_programmes')->insert([
            'id'                  => $id,
            'jurisdiction_id'     => (string) $appropriation->jurisdiction_id,
            'appropriation_id'    => (string) $appropriation->id,
            'name'                => $name,
            'description'         => $description !== null && trim($description) !== '' ? trim($description) : null,
            'status'              => 'open',
            'opened_by_member_id' => (string) $member->id,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return ['action' => 'programme_opened', 'programme_id' => $id, 'appropriation_id' => (string) $appropriation->id,
            'jurisdiction_id' => (string) $appropriation->jurisdiction_id];
    }

    /** @return array<string, mixed> */
    public function closeProgramme(User $actor, string $programmeId): array
    {
        $programme = $this->programme($programmeId);
        $this->decider($actor, $this->appropriation((string) $programme->appropriation_id));

        DB::table('grant_programmes')->where('id', $programme->id)->update(['status' => 'closed', 'updated_at' => now()]);

        return ['action' => 'programme_closed', 'programme_id' => (string) $programme->id, 'jurisdiction_id' => (string) $programme->jurisdiction_id];
    }

    /** @return array<string, mixed> */
    public function apply(User $actor, string $programmeId, mixed $amount, string $purpose, ?string $organizationId = null): array
    {
        $programme = $this->programme($programmeId);
        if ($programme->status !== 'open') {
            throw new ConstitutionalViolation(__('This grant programme is closed.'), self::CITATION);
        }

        $appropriation = $this->appropriation((string) $programme->appropriation_id);
        $amount = TreasuryOffice::money($amount);
        if (bccomp($amount, bcadd($amount, '0', 2), 6) !== 0) {
            throw new ConstitutionalViolation(__('A grant amount has at most two decimal places.'), self::CITATION);
        }
        $purpose = trim($purpose);
        if ($purpose === '') {
            throw new ConstitutionalViolation(__('An application says what the money is for.'), self::CITATION);
        }

        $currencyId = $this->currencyFor($appropriation);
        $organizationId = trim((string) $organizationId);

        if ($organizationId !== '') {
            $agent = DB::table('organizations')->where('id', $organizationId)->whereNull('deleted_at')->value('agent_user_id');
            if ($agent === null || (string) $agent !== (string) $actor->getKey()) {
                throw new ConstitutionalViolation(__('Only the agent of an organization applies for it.'), self::CITATION);
            }
            $payee = $this->accounts->open('organizations', $organizationId, $currencyId, 'organization');
        } else {
            $payee = $this->accounts->open('users', (string) $actor->getKey(), $currencyId, 'user');
        }

        $application = new GrantApplication();
        $application->forceFill([
            'appropriation_id'  => (string) $appropriation->id,
            'applicant_org_id'  => $organizationId !== '' ? $organizationId : null,
            'applicant_user_id' => $organizationId === '' ? (string) $actor->getKey() : null,
            'programme_id'      => (string) $programme->id,
            'payee_account_id'  => (string) $payee->id,
            'amount'            => $amount,
            'purpose'           => $purpose,
            'status'            => GrantApplication::STATUS_SUBMITTED,
        ])->save();

        return ['action' => 'grant_applied', 'application_id' => (string) $application->id, 'programme_id' => (string) $programme->id,
            'jurisdiction_id' => (string) $appropriation->jurisdiction_id, 'applicant' => $organizationId !== '' ? 'organization' : 'person'];
    }

    /** @return array<string, mixed> */
    public function award(User $actor, string $applicationId): array
    {
        [$application, $appropriation] = $this->application($applicationId);
        $member = $this->decider($actor, $appropriation);

        // GrantService refuses an award above what remains on the line.
        $this->grants->award($application, $member);

        return ['action' => 'grant_awarded', 'application_id' => (string) $application->id, 'jurisdiction_id' => (string) $appropriation->jurisdiction_id];
    }

    /** @return array<string, mixed> */
    public function decline(User $actor, string $applicationId, string $reason): array
    {
        [$application, $appropriation] = $this->application($applicationId);
        $member = $this->decider($actor, $appropriation);

        $reason = trim($reason);
        if ($reason === '') {
            throw new ConstitutionalViolation(__('A declined application is given a reason.'), self::CITATION);
        }

        $this->grants->decline($application, $member);
        DB::table('grant_applications')->where('id', $application->id)->update(['decision_reason' => mb_substr($reason, 0, 2000), 'updated_at' => now()]);

        return ['action' => 'grant_declined', 'application_id' => (string) $application->id, 'jurisdiction_id' => (string) $appropriation->jurisdiction_id];
    }

    /** @return array<string, mixed> */
    public function disburse(User $actor, string $applicationId, mixed $amount): array
    {
        [$application, $appropriation] = $this->application($applicationId);
        $member = $this->decider($actor, $appropriation);
        $amount = TreasuryOffice::money($amount);
        // Grant amounts carry two decimal places, as the grant tables store them.
        if (bccomp($amount, bcadd($amount, '0', 2), 6) !== 0) {
            throw new ConstitutionalViolation(__('A grant payment has at most two decimal places.'), self::CITATION);
        }

        $currencyId = $this->currencyFor($appropriation);
        $treasury = $this->office->treasuryAccountId((string) $appropriation->jurisdiction_id, $currencyId);
        if (bccomp($this->office->lockedBalance($treasury), $amount, 6) === -1) {
            throw new ConstitutionalViolation(__('The treasury does not hold this amount.'), self::CITATION);
        }

        $payee = $application->payee_account_id;
        if ($payee === null && $application->applicant_org_id !== null) {
            $payee = (string) $this->accounts->open('organizations', (string) $application->applicant_org_id, $currencyId, 'organization')->id;
        }
        if ($payee === null) {
            throw new ConstitutionalViolation(__('This application names no account to pay.'), self::CITATION);
        }

        // GrantService refuses a payment above the award and records the payment row.
        $disbursement = $this->grants->disburse($application, $member, (float) $amount);
        $entryGroup = $this->accounts->creditFromTreasury($treasury, (string) $payee, $currencyId, $amount, 'grant');
        $event = $this->events->record((string) $appropriation->jurisdiction_id, $currencyId, 'grant_payment',
            'grant_programmes', (string) ($application->programme_id ?? $appropriation->id), 'grant_disbursements', (string) $disbursement->id,
            $amount, $entryGroup, self::DECIDE_FORM);

        return ['action' => 'grant_paid', 'application_id' => (string) $application->id, 'disbursement_id' => (string) $disbursement->id,
            'jurisdiction_id' => (string) $appropriation->jurisdiction_id, 'amount' => $amount, 'entry_group' => $entryGroup,
            'finance_event_ids' => [$event]];
    }

    /** The currency of the budget behind a line, or the root currency. */
    public function currencyFor(Appropriation $appropriation): string
    {
        $currency = DB::table('budget_lines as l')
            ->join('budgets as b', 'b.id', '=', 'l.budget_id')
            ->where('l.appropriation_id', (string) $appropriation->id)
            ->value('b.currency_id');

        $currency ??= $this->office->rootCurrencyId();

        if ($currency === null) {
            throw new ConstitutionalViolation(__('This world has no currency yet. The root jurisdiction defines one first.'), 'Art. V §5');
        }

        return (string) $currency;
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function decider(User $actor, Appropriation $appropriation): ExecutiveMember
    {
        $seat = $this->office->seatOn($actor, (string) $appropriation->executive_id);

        if ($seat === null) {
            throw new ConstitutionalViolation(
                __('Grant decisions are made by a seated member of the executive that administers this budget line.'),
                self::CITATION
            );
        }

        return $seat;
    }

    private function appropriation(string $id): Appropriation
    {
        $appropriation = $id === '' ? null : Appropriation::query()->find($id);
        if ($appropriation === null) {
            throw new ConstitutionalViolation(__('Unknown budget line.'), self::CITATION);
        }

        return $appropriation;
    }

    private function programme(string $id): object
    {
        $programme = $id === '' ? null : DB::table('grant_programmes')->where('id', $id)->first();
        if ($programme === null) {
            throw new ConstitutionalViolation(__('Unknown grant programme.'), self::CITATION);
        }

        return $programme;
    }

    /** @return array{0:GrantApplication, 1:Appropriation} */
    private function application(string $id): array
    {
        $application = $id === '' ? null : GrantApplication::query()->find($id);
        if ($application === null) {
            throw new ConstitutionalViolation(__('Unknown grant application.'), self::CITATION);
        }

        return [$application, $this->appropriation((string) $application->appropriation_id)];
    }
}
