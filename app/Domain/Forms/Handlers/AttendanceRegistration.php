<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\SessionService;

/**
 * F-LEG-002 — Attendance Registration (R-09).
 *
 * The member flips their own attendance row to 'present' on an open
 * session. Attendance feeds the quorum CALL and the public record only —
 * never a vote denominator (hardened framing, PHASE_C_DESIGN_votes_laws
 * §A C-2).
 */
class AttendanceRegistration implements FormHandler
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
        return 'session.attendance';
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
        // Ruling committee-no-chair (operator, 2026-12-19, night): a member of a committee marks
        // presence at it for today. A majority present meets with the next member in rank order
        // as chair for the day (F-CHR-005).
        if (($payload['session_id'] ?? null) === null && ($payload['committee_id'] ?? null) !== null) {
            $committee = \App\Models\Committee::query()->find($payload['committee_id']);

            if ($committee === null) {
                throw new ConstitutionalViolation(__('Unknown committee.'), 'Art. II §4 · as implemented');
            }

            $member = $this->currentMemberOf($actor, (string) $committee->legislature_id);
            $committees = app(\App\Services\Legislature\CommitteeService::class);
            $committees->markPresent($committee, $member);

            return [
                'committee_id'    => (string) $committee->id,
                'member_id'       => (string) $member->id,
                'status'          => 'present',
                'present_on'      => now()->toDateString(),
                'present_today'   => count($committees->presentToday($committee)),
                'jurisdiction_id' => (string) $committee->legislature()->value('jurisdiction_id'),
            ];
        }

        $session = LegislatureSession::query()->find($payload['session_id'] ?? null);

        if ($session === null) {
            throw new ConstitutionalViolation(__('Unknown session.'), 'Art. II §2 · as implemented');
        }

        $member = $this->currentMemberOf($actor, (string) $session->legislature_id);

        $row = $this->sessions->registerAttendance($session, $member);

        if ($actor !== null) {
            app(\App\Services\AchievementService::class)->awardSelf($actor, 'ACH-LEG-002');
        }

        return [
            'session_id'      => (string) $session->id,
            'session_no'      => $session->session_no,
            'member_id'       => (string) $member->id,
            'status'          => $row->status,
            'jurisdiction_id' => (string) $session->legislature->jurisdiction_id,
        ];
    }
}
