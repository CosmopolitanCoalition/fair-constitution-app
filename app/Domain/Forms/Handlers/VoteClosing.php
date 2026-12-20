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
 * is computed by the one rule of the vote service, against all serving members.
 *
 * Operator ruling speaker-early-close (2026-12-19, night): "Either the Speaker or a vote of the
 * legislature may end or move an open vote. A legislature may vote to change that power." With
 * `action` 'end' the Speaker ends an open vote before its time. With `action` 'move' and
 * `closes_at` the Speaker sets a new closing time. The power is the amendable setting
 * speaker_open_vote_power (ChamberVoteService::speakerPower); when the legislature limits or
 * removes it, the act is refused. With no `action` the old rule holds: a vote that is not due
 * is refused. A vote of the legislature does the same by a motion (F-LEG-007, kinds end_vote
 * and move_vote).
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

        $action = (string) ($payload['action'] ?? '');

        if (! in_array($action, ['', 'close', 'end', 'move'], true)) {
            throw new ConstitutionalViolation(__('The Speaker closes a vote that is due, ends an open vote, or moves its closing time.'), 'Art. II §3');
        }

        if ($action === 'move') {
            $this->assertPower((string) $legislature->jurisdiction_id, ChamberVoteService::SPEAKER_POWER_MOVE);

            if (($payload['closes_at'] ?? '') === '' || $payload['closes_at'] === null) {
                throw new ConstitutionalViolation(__('Name the new closing time of the vote.'), 'Art. II §3');
            }

            $moved = $this->votes->moveClosingTime($vote, \Illuminate\Support\Carbon::parse((string) $payload['closes_at']), 'F-SPK-012', $member);

            return [
                'vote_id'            => (string) $moved->id,
                'action'             => 'move',
                'closes_at'          => $moved->closes_at->toIso8601String(),
                'moved_by'           => 'F-SPK-012',
                'moved_by_member_id' => (string) $member->id,
                'moved_at'           => now()->toIso8601String(),
                'jurisdiction_id'    => (string) $legislature->jurisdiction_id,
            ];
        }

        if ($action === 'end') {
            $this->assertPower((string) $legislature->jurisdiction_id, ChamberVoteService::SPEAKER_POWER_END_AND_MOVE);
            $closed = $this->votes->endNow($vote, 'F-SPK-012', $member);

            return [
                'vote_id'             => (string) $closed->id,
                'action'              => 'end',
                'outcome'             => (string) $closed->outcome,
                'closed_by'           => 'F-SPK-012',
                'closed_by_member_id' => (string) $member->id,
                'closed_at'           => now()->toIso8601String(),
                'jurisdiction_id'     => (string) $legislature->jurisdiction_id,
            ];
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

    /** The legislature may limit or remove the power of the Speaker over an open vote. */
    private function assertPower(string $jurisdictionId, int $needed): void
    {
        if ($this->votes->speakerPower($jurisdictionId) < $needed) {
            throw new ConstitutionalViolation(
                $needed === ChamberVoteService::SPEAKER_POWER_END_AND_MOVE
                    ? __('This legislature set a rule: the Speaker does not end an open vote. A vote of the legislature ends it, or it closes at its closing time.')
                    : __('This legislature set a rule: the Speaker does not move the closing time of an open vote. A vote of the legislature moves it.'),
                'Art. II §3 · as implemented'
            );
        }
    }
}
