<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\ChamberVote;
use App\Models\Legislature;
use App\Models\User;
use App\Services\ChamberVoteService;

/**
 * F-SPK-012 Vote Closing (operator ruling speaker-puts-question, 2026-12-19). The Speaker
 * closes a vote of their chamber when its closing time has passed, or when every member able
 * to vote has voted. The constitutional clock (CLK-23) does the same with no person. The result
 * is computed by the one rule of the vote service, against all serving members. A vote that is
 * not due is refused: the Speaker has no power to end a vote early.
 */
class VoteClosing implements FormHandler
{
    use ResolvesLegislativeActor;

    public function __construct(private readonly ChamberVoteService $votes)
    {
    }

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'vote.closing_filed';
    }

    public function requiredRoles(): array
    {
        return ['R-10'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $vote = ChamberVote::query()->find($payload['vote_id'] ?? null);

        if ($vote === null || $vote->body_type !== ChamberVote::BODY_LEGISLATURE) {
            throw new ConstitutionalViolation(__('The Speaker closes a floor vote of the chamber. No such vote was named.'), 'Art. II §3');
        }

        $legislature = Legislature::query()->findOrFail($vote->legislature_id);
        $member = $this->currentMemberOf($actor, (string) $legislature->id);

        if ((string) $legislature->speaker_id !== (string) $member->id) {
            throw new ConstitutionalViolation(__('Only the Speaker of this chamber closes its vote.'), 'Art. II §3');
        }

        if ($vote->status !== ChamberVote::STATUS_OPEN) {
            throw new ConstitutionalViolation(__('This vote is closed already.'), 'Art. II §2 · as implemented');
        }

        $closed = $this->votes->closeDue($vote, 'F-SPK-012', $member);

        if ($closed === null) {
            throw new ConstitutionalViolation(
                __('This vote is not due to close. A vote closes at its closing time, or when every member has voted.'),
                'Art. II §2 · as implemented'
            );
        }

        return [
            'vote_id'         => (string) $closed->id,
            'outcome'         => (string) $closed->outcome,
            'closed_by'       => 'F-SPK-012',
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ];
    }
}
