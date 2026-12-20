<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\Motion;
use App\Models\User;
use App\Services\SessionService;

/**
 * F-SPK-013 Waiting Questions Arrangement (operator ruling waiting-question-timer, 2026-12-19,
 * night): "The referee may queue by priority and consolidate similar questions." The Speaker
 * joins two or more waiting questions into one (`join`: the motion ids), or sets the order of
 * the waiting pile (`order`: the motion ids, first to last), or both in one act. The Speaker
 * cannot change the text of a question and cannot remove one: this form holds no such field.
 * Each original of a joined question stays on the record with its mover.
 */
class WaitingQuestionsArrangement implements FormHandler
{
    use ResolvesLegislativeActor;

    public function __construct(private readonly SessionService $sessions)
    {
    }

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'motion.waiting_arranged';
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
        $join = array_values(array_filter(array_map('strval', (array) ($payload['join'] ?? []))));
        $order = array_values(array_filter(array_map('strval', (array) ($payload['order'] ?? []))));

        if ($join === [] && $order === []) {
            throw new ConstitutionalViolation(__('Name the waiting questions to join, or the order to set.'), 'Art. II §3 · as implemented');
        }

        $motion = Motion::query()->find($join[0] ?? $order[0]);
        $session = $motion?->session;

        if ($motion === null || $session === null) {
            throw new ConstitutionalViolation(__('Unknown motion.'), 'Art. II §2 · as implemented');
        }

        $member = $this->currentMemberOf($actor, (string) $session->legislature_id);

        if ((string) $session->legislature->speaker_id !== (string) $member->id) {
            throw new ConstitutionalViolation(__('Only the Speaker joins the waiting questions and sets their order.'), 'Art. II §3');
        }

        $out = [
            'arranged_by_member_id' => (string) $member->id,
            'jurisdiction_id'       => (string) $session->legislature->jurisdiction_id,
        ];

        if ($join !== []) {
            $joined = $this->sessions->joinQuestions($join, $member);
            $out += [
                'joined_motion_id' => (string) $joined->id,
                'joined_from'      => $join,
                'vote_id'          => $joined->vote_id !== null ? (string) $joined->vote_id : null,
            ];
        }

        if ($order !== []) {
            $out['order'] = $this->sessions->orderQuestions($order, $member);
        }

        return $out;
    }
}
