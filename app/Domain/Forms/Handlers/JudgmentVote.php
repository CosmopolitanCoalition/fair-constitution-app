<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\User;
use App\Services\Judiciary\JudgmentVotes;

/**
 * F-JDG-015: Judgment Vote (operator ruling 2026-12-19, rubric panel-votes-per-judge).
 *
 * Actor R-19/R-20, seated on the panel of the case. Each judge of the panel files one vote: the
 * outcome the judge votes for, with an optional written reason. The vote is public record (the
 * audit entry of this form names the judge and the outcome). When every seated judge of the panel
 * has voted, JudgmentVotes counts the votes and CaseService::recordVerdict records the judgment
 * the majority carried: deliberation to decided. No person types a count.
 */
class JudgmentVote implements FormHandler
{
    public function __construct(
        private readonly JudgmentVotes $votes,
    ) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.judgment_vote';
    }

    public function requiredRoles(): array
    {
        return ['R-19', 'R-20'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $case = JudicialActor::case($payload, 'F-JDG-015');
        $seat = JudicialActor::seat($actor, (string) $case->judiciary_id, 'F-JDG-015');

        // A choice value of a guided flow is kebab-case; a verdict outcome is snake_case.
        $outcome = str_replace('-', '_', (string) ($payload['outcome'] ?? ''));
        $reason = isset($payload['reason']) && is_string($payload['reason']) ? $payload['reason'] : null;

        $out = $this->votes->cast($case, $seat, $outcome, $reason);

        return [
            'case_id' => (string) $case->id,
            'judicial_seat_id' => (string) $seat->id,
            'judge_user_id' => (string) $actor->getKey(),
            'outcome' => $out['outcome'],
            'votes_cast' => $out['votes_cast'],
            'panel_size' => $out['panel_size'],
            'decided' => $out['decided'],
            'verdict_id' => $out['verdict_id'],
            'verdict_outcome' => $out['verdict_outcome'],
            'votes_for' => $out['votes_for'],
            'votes_against' => $out['votes_against'],
            'status' => (string) $case->refresh()->status,
        ];
    }
}
