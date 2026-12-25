<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\Judiciary;
use App\Models\User;
use App\Services\Judiciary\CaseService;
use App\Services\Judiciary\CourtChain;

/**
 * F-IND-027 — Appeal Filing (IO-2; operator ruling 2026-09-13,
 * appeals-workflow-rules = B).
 *
 * A party to a DECIDED or SENTENCED case appeals the judgement. The appeal is a
 * NEW `cases` row linked by appeal_of_case_id, heard by the parent judiciary
 * (judiciaries.parent_judiciary_id) or, when there is no parent, by the same
 * court en banc. The original moves decided|sentenced → appealed and is never
 * otherwise mutated — its verdict, opinion and sentencing rows stay untouched.
 *
 * Standing is association-only (Art. I — the same R-03 / R-21 gate a case
 * filing uses), plus the handler's own check that the actor is a PARTY to the
 * original case. Double jeopardy is untouched: an appeal is not a new
 * prosecution (Art. II §8), and a criminal appeal may only affirm or vacate,
 * never order a re-trial — no new criminal filing is created here, so
 * ConstitutionalValidator::checkCaseFiling is never engaged and never lifted.
 */
class AppealFiling implements FormHandler
{
    public function __construct(
        private readonly CaseService $cases,
    ) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.appealed';
    }

    public function requiredRoles(): array
    {
        // The association-standing gate a case filing uses (F-IND-017).
        return ['R-03', 'R-21'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('F-IND-027 is filed by a party to the original case.'), 'Art. I');
        }

        $caseId = $payload['case_id'] ?? null;

        // Load the original under a row lock inside the engine transaction so a
        // concurrent second appeal sees the moved status, not a stale one.
        $original = is_string($caseId) && $caseId !== ''
            ? CourtCase::query()->whereKey($caseId)->lockForUpdate()->first()
            : null;

        if ($original === null) {
            throw new ConstitutionalViolation(__('F-IND-027 requires a valid case_id (the original case).'), 'CGA Forms Catalog');
        }

        // Only a decided, sentenced or closed case may be appealed (a closed case since the
        // operator ruling of 2026-12-19). A dismissed or already-appealed case is not a live
        // judgement to overturn ("All other Judgements can be overturned only by proven
        // contradictions in law and errors found in the cases…": Art. II §8).
        if (! in_array($original->status, CaseService::APPEALABLE_STATUSES, true)) {
            throw new ConstitutionalViolation(
                __('Only a decided, sentenced or closed judgement can be appealed. This case is :status.', ['status' => $original->status]),
                'Art. II §8'
            );
        }

        // Operator ruling 2026-12-19 (rubric appeal-time-limit): the time to appeal a closed case
        // is an amendable setting. With no value in force there is no limit.
        app(\App\Services\Judiciary\AppealPeriod::class)->assertOpen($original);

        // Standing beyond association: the appellant must be a PARTY to the
        // original case (Art. I association standing, like a case filing).
        $isParty = CaseParty::query()
            ->where('case_id', (string) $original->id)
            ->where('party_user_id', (string) $actor->getKey())
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->exists();

        if (! $isParty) {
            throw new ConstitutionalViolation(__('An appeal is filed by a party to the original case.'), 'Art. I');
        }

        $grounds = trim((string) ($payload['grounds'] ?? ''));

        if ($grounds === '') {
            throw new ConstitutionalViolation(
                __('F-IND-027 states the grounds: the contradiction in law or the error in the case (Art. II §8).'),
                'Art. II §8'
            );
        }

        $statement = trim((string) ($payload['statement'] ?? ''));
        $claim = $statement === '' ? $grounds : $grounds."\n\n".$statement;

        // The appellate court: the parent judiciary, else the same court en banc.
        $original->loadMissing('judiciary');
        $court = $original->judiciary;

        if ($court === null) {
            throw new ConstitutionalViolation(__('The original case names no court, so there is no decision to appeal from.'), 'Art. IV §4');
        }

        // Court chain lane (W-0707): the appeal goes to the court of the
        // nearest ancestor jurisdiction with a seated court. CourtChain reads
        // the stored parent_judiciary_id when that court is seated, else walks
        // up the jurisdiction tree (bounded) and stores the link it finds.
        // With no seated court above, the same court hears it en banc, as the
        // operator ruling appeals-workflow-rules (B, 2026-09-13) says.
        $parent = app(CourtChain::class)->appellateCourt($court);
        $enBanc = $parent === null || ! in_array((string) $parent->status, Judiciary::OPERATING_STATUSES, true);
        $appellateJudiciaryId = $enBanc ? (string) $court->id : (string) $parent->id;

        $appeal = $this->cases->openAppeal($original, [
            'judiciary_id' => $appellateJudiciaryId,
            'jurisdiction_id' => (string) $original->jurisdiction_id,
            'kind' => (string) $original->kind,
            'title' => __('Appeal of :docket_no', ['docket_no' => $original->docket_no]),
            'statement_of_claim' => $claim,
            'filed_via_form' => 'F-IND-027',
            'filed_by_user_id' => (string) $actor->getKey(),
            'en_banc' => $enBanc,
            'parties' => $this->carryParties($original),
        ]);

        return [
            'case_id' => (string) $appeal->id,
            'docket_no' => (string) $appeal->docket_no,
            'appeal_of_case_id' => (string) $original->id,
            'appeal_of_docket_no' => (string) $original->docket_no,
            'kind' => (string) $appeal->kind,
            'appellate_judiciary_id' => $appellateJudiciaryId,
            'en_banc' => $enBanc,
            // Court chain lane (W-0707): a plain sentence for where the appeal went.
            'heard_by' => $enBanc
                ? __('No seated court is above this one, so the same court hears the appeal as a full bench.')
                : __('The appeal goes to :court, the court of the jurisdiction above.', ['court' => (string) ($parent->court_name ?? $parent->id)]),
        ];
    }

    /**
     * Carry the original's active party set onto the appeal case so the same
     * parties stand before the appellate court. Advocate retainers are not
     * carried — an appeal is a fresh appearance.
     *
     * @return list<array<string,mixed>>
     */
    private function carryParties(CourtCase $original): array
    {
        return CaseParty::query()
            ->where('case_id', (string) $original->id)
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->get()
            ->map(fn (CaseParty $p) => [
                'party_role' => $p->party_role,
                'party_type' => $p->party_type,
                'party_user_id' => $p->party_user_id,
                'party_ref_type' => $p->party_ref_type,
                'party_ref_id' => $p->party_ref_id,
            ])
            ->all();
    }
}
