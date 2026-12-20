<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\Motion;
use App\Models\User;
use App\Services\SessionService;

/**
 * F-LEG-053 Demand That a Question Be Put (operator ruling waiting-question-timer, 2026-12-19,
 * night). A question stays on the waiting pile a set number of days. A significant minority of
 * the members can require that it be put: each serving member files this form once for a
 * question. When the set share of ALL serving members has asked (the amendable setting
 * waiting_question_minority_pct, default one fifth), the question goes to the vote in the same
 * act, with no act of the Speaker. Otherwise the question expires on its day.
 */
class QuestionPutDemand implements FormHandler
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
        return 'motion.put_demanded';
    }

    public function requiredRoles(): array
    {
        return ['R-09'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $motion = Motion::query()->find($payload['motion_id'] ?? null);
        $session = $motion?->session;

        if ($motion === null || $session === null) {
            throw new ConstitutionalViolation(__('Unknown motion.'), 'Art. II §2 · as implemented');
        }

        $member = $this->currentMemberOf($actor, (string) $session->legislature_id);
        $result = $this->sessions->demandQuestion($motion, $member);

        return [
            'motion_id'       => (string) $motion->id,
            'member_id'       => (string) $member->id,
            'demands'         => $result['demands'],
            'needed'          => $result['needed'],
            'forced'          => $result['vote'] !== null,
            'vote_id'         => $result['vote'] !== null ? (string) $result['vote']->id : null,
            'jurisdiction_id' => (string) $session->legislature->jurisdiction_id,
        ];
    }
}
