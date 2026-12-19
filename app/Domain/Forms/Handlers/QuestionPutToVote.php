<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\Motion;
use App\Models\User;
use App\Services\SessionService;
use Illuminate\Support\Carbon;

/**
 * F-SPK-011 Question Put to the Vote (operator ruling speaker-puts-question, 2026-12-19).
 * The Speaker is the neutral referee of procedure. A member's motion starts a question
 * (F-LEG-007). A motion filed without its vote waits; the Speaker moves it to its vote here.
 * The Speaker may set the closing time of the vote, inside the bounds of the floor vote setting.
 * The Speaker cannot change the question and cannot refuse it: this form holds no such field.
 */
class QuestionPutToVote implements FormHandler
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
        return 'motion.question_put';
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
        $motion = Motion::query()->find($payload['motion_id'] ?? null);
        $session = $motion?->session;

        if ($motion === null || $session === null) {
            throw new ConstitutionalViolation(__('Unknown motion.'), 'Art. II §2 · as implemented');
        }

        $member = $this->currentMemberOf($actor, (string) $session->legislature_id);

        if ((string) $session->legislature->speaker_id !== (string) $member->id) {
            throw new ConstitutionalViolation(__('Only the Speaker puts a waiting question to the vote.'), 'Art. II §3');
        }

        $closesAt = isset($payload['closes_at']) && $payload['closes_at'] !== ''
            ? Carbon::parse((string) $payload['closes_at'])
            : null;

        $vote = $this->sessions->putQuestion($motion, $member, $closesAt);

        return [
            'motion_id'       => (string) $motion->id,
            'session_id'      => (string) $session->id,
            'vote_id'         => (string) $vote->id,
            'closes_at'       => $vote->closes_at?->toIso8601String(),
            'jurisdiction_id' => (string) $session->legislature->jurisdiction_id,
        ];
    }
}
