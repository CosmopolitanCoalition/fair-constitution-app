<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Advocate;
use App\Models\CaseAdvocateJoinder;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\PanelJudge;
use App\Models\User;

/**
 * Operator ruling 2026-12-19 (rubric advocate-files-on-any-case): only an advocate joined to a
 * case acts for a party in it. An advocate may ask to join. A party may invite an advocate. Each
 * has an accept and a decline.
 *
 * An advocate is joined to a case when one of three facts holds, all read at the time of the act:
 *
 *   - the case names the advocate (the advocate opened it: `cases.advocate_id`);
 *   - a party of the case names the advocate (`case_parties.represented_by_advocate_id`);
 *   - a request or an invitation of the advocate for the case is accepted.
 *
 * The one owner of `case_advocate_joinders`. F-ADV-005 (the advocate's side) and F-IND-028 (the
 * side of a party or of a judge of the case) are the two ways in.
 */
class AdvocateJoinders
{
    private const OPEN_ENDED = [CourtCase::STATUS_CLOSED, CourtCase::STATUS_DISMISSED];

    public function isJoined(CourtCase $case, Advocate $advocate): bool
    {
        if ($case->advocate_id !== null && (string) $case->advocate_id === (string) $advocate->id) {
            return true;
        }

        $named = CaseParty::query()
            ->where('case_id', (string) $case->id)
            ->where('represented_by_advocate_id', (string) $advocate->id)
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->exists();

        return $named || CaseAdvocateJoinder::query()
            ->where('case_id', (string) $case->id)
            ->where('advocate_id', (string) $advocate->id)
            ->where('status', CaseAdvocateJoinder::STATUS_ACCEPTED)
            ->exists();
    }

    public function assertJoined(CourtCase $case, Advocate $advocate, string $formId): void
    {
        if (! $this->isJoined($case, $advocate)) {
            throw new ConstitutionalViolation(
                __(':form_id is filed by an advocate joined to THIS case. Ask to join the case, or accept the invitation of a party (Art. IV §4).', ['form_id' => $formId]),
                'Art. IV §4'
            );
        }
    }

    /** The advocate asks to join the case, for one party of it when the advocate names one. */
    public function request(CourtCase $case, Advocate $advocate, ?string $partyId = null, ?string $note = null): CaseAdvocateJoinder
    {
        $party = $this->partyOf($case, $partyId);

        return $this->open($case, $advocate, CaseAdvocateJoinder::ORIGIN_REQUEST, (string) $advocate->user_id, $party, $note);
    }

    /** A party of the case invites an advocate registered with its court. */
    public function invite(CourtCase $case, User $actor, Advocate $advocate, ?string $note = null): CaseAdvocateJoinder
    {
        $party = $this->partyRow($case, $actor);

        if ($party === null) {
            throw new ConstitutionalViolation(__('A party of the case invites an advocate to it.'), 'Art. IV §4');
        }

        if ((string) $advocate->judiciary_id !== (string) $case->judiciary_id || $advocate->status !== Advocate::STATUS_REGISTERED) {
            throw new ConstitutionalViolation(__('The advocate is not registered with the court of this case.'), 'Art. IV §4');
        }

        return $this->open($case, $advocate, CaseAdvocateJoinder::ORIGIN_INVITATION, (string) $actor->getKey(), $party, $note);
    }

    /**
     * The answer. A request is answered by a party of the case or by a judge of the case. An
     * invitation is answered by the advocate it names.
     */
    public function answer(CaseAdvocateJoinder $joinder, User $actor, bool $accept): CaseAdvocateJoinder
    {
        if ($joinder->status !== CaseAdvocateJoinder::STATUS_PENDING) {
            throw new ConstitutionalViolation(__('This request is answered. A new request starts a new answer.'), 'Art. IV §4');
        }

        $case = CourtCase::query()->findOrFail((string) $joinder->case_id);
        $as = $this->mayAnswer($joinder, $case, $actor);

        if ($as === null) {
            throw new ConstitutionalViolation(
                $joinder->origin === CaseAdvocateJoinder::ORIGIN_INVITATION
                    ? __('The advocate the invitation names answers it.')
                    : __('A party of the case or a judge of the case answers the request of an advocate.'),
                'Art. IV §4'
            );
        }

        $joinder->forceFill([
            'status' => $accept ? CaseAdvocateJoinder::STATUS_ACCEPTED : CaseAdvocateJoinder::STATUS_DECLINED,
            'answered_by_user_id' => (string) $actor->getKey(),
            'answered_as' => $as,
            'answered_at' => now(),
        ])->save();

        // The party the request or the invitation names takes the advocate when it has none.
        if ($accept && $joinder->party_id !== null) {
            CaseParty::query()
                ->whereKey((string) $joinder->party_id)
                ->whereNull('represented_by_advocate_id')
                ->update(['represented_by_advocate_id' => (string) $joinder->advocate_id]);
        }

        return $joinder->refresh();
    }

    /** `party`, `judge` or `advocate` when the person may answer, else null. */
    public function mayAnswer(CaseAdvocateJoinder $joinder, CourtCase $case, ?User $actor): ?string
    {
        if ($actor === null || $joinder->status !== CaseAdvocateJoinder::STATUS_PENDING) {
            return null;
        }

        if ($joinder->origin === CaseAdvocateJoinder::ORIGIN_INVITATION) {
            return (string) $joinder->advocate_user_id === (string) $actor->getKey() ? 'advocate' : null;
        }

        $party = $this->partyRow($case, $actor);

        if ($party !== null && ($joinder->party_id === null || (string) $joinder->party_id === (string) $party->id)) {
            return 'party';
        }

        return $this->isJudgeOfCase($case, $actor) ? 'judge' : null;
    }

    /** The active party row of a person in a case, or null. */
    public function partyRow(CourtCase $case, ?User $actor): ?CaseParty
    {
        return $actor === null ? null : CaseParty::query()
            ->where('case_id', (string) $case->id)
            ->where('party_user_id', (string) $actor->getKey())
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->first();
    }

    /** A judge of the case: on its panel when a panel is seated, else a seated judge of its court. */
    public function isJudgeOfCase(CourtCase $case, User $actor): bool
    {
        $seat = JudicialSeat::query()
            ->where('judiciary_id', (string) $case->judiciary_id)
            ->where('user_id', (string) $actor->getKey())
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->first();

        if ($seat === null) {
            return false;
        }

        $panel = $case->panel;

        return $panel === null || PanelJudge::query()
            ->where('panel_id', (string) $panel->id)
            ->where('judicial_seat_id', (string) $seat->id)
            ->where('status', PanelJudge::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function open(CourtCase $case, Advocate $advocate, string $origin, string $openedBy, ?CaseParty $party, ?string $note): CaseAdvocateJoinder
    {
        if (in_array($case->status, self::OPEN_ENDED, true)) {
            throw new ConstitutionalViolation(__('This case has ended. No advocate joins it.'), 'Art. IV §4');
        }

        if ($this->isJoined($case, $advocate)) {
            throw new ConstitutionalViolation(__('The advocate is joined to this case.'), 'Art. IV §4');
        }

        $waiting = CaseAdvocateJoinder::query()
            ->where('case_id', (string) $case->id)
            ->where('advocate_id', (string) $advocate->id)
            ->where('status', CaseAdvocateJoinder::STATUS_PENDING)
            ->exists();

        if ($waiting) {
            throw new ConstitutionalViolation(__('A request for this advocate and this case waits for its answer.'), 'Art. IV §4');
        }

        return CaseAdvocateJoinder::create([
            'case_id' => (string) $case->id,
            'advocate_id' => (string) $advocate->id,
            'advocate_user_id' => (string) $advocate->user_id,
            'party_id' => $party !== null ? (string) $party->id : null,
            'origin' => $origin,
            'status' => CaseAdvocateJoinder::STATUS_PENDING,
            'opened_by_user_id' => $openedBy,
            'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
        ]);
    }

    private function partyOf(CourtCase $case, ?string $partyId): ?CaseParty
    {
        if ($partyId === null || $partyId === '') {
            return null;
        }

        $party = CaseParty::query()
            ->whereKey($partyId)
            ->where('case_id', (string) $case->id)
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->first();

        if ($party === null) {
            throw new ConstitutionalViolation(__('The party named is not a party of this case.'), 'Art. IV §4');
        }

        return $party;
    }
}
