<?php

namespace App\Services\Judiciary;

use App\Models\JuryMember;
use App\Models\User;
use App\Services\AuditService;

/**
 * The voir-dire answers of one summoned juror (Art. IV §4). The one owner of the record that the
 * juror page (JurorController::screening) and the guided flow `jury-service`
 * (Flows\Civic\CourtRoomGuide) write.
 *
 * The answers are a record the court reads, not a constitutional instrument: they ride the
 * append-only audit chain (event jury.screening_answered), never ConstitutionalEngine::file().
 * Recording advances the member summoned → screening. It never excuses the juror: the excusal is
 * the panel judge's act (JuryService::excuseAndReplace), for a conflict or a hardship only.
 */
final class JurorScreening
{
    /** The five conflict questions, by id. Their words are JurorController::questions(). */
    public const IDS = ['q1', 'q2', 'q3', 'q4', 'q5'];

    /** The screening statuses in which the juror may still answer. */
    public const OPEN = [JuryMember::SCREENING_SUMMONED, JuryMember::SCREENING_SCREENING];

    public function __construct(private readonly AuditService $audit) {}

    /** True when the person holds this summons. */
    public function holds(JuryMember $member, ?User $user): bool
    {
        return $user !== null && (string) $member->user_id === (string) $user->getKey();
    }

    public function isOpen(JuryMember $member): bool
    {
        return in_array($member->screening_status, self::OPEN, true);
    }

    /**
     * Each question as "yes" or "no". Anything but "yes" is "no".
     *
     * @param  array<string, mixed>  $given
     * @return array<string, string>
     */
    public static function normalize(array $given): array
    {
        $out = [];
        foreach (self::IDS as $id) {
            $out[$id] = ($given[$id] ?? null) === 'yes' ? 'yes' : 'no';
        }

        return $out;
    }

    /**
     * Records the answers of the holder of the summons. The caller has checked holds() and isOpen().
     *
     * @param  array<string, mixed>  $given
     * @return array{answers: array<string, string>, flagged: bool}
     */
    public function record(JuryMember $member, User $actor, array $given): array
    {
        $answers = self::normalize($given);
        $flagged = in_array('yes', array_values($answers), true);

        if ($member->screening_status === JuryMember::SCREENING_SUMMONED) {
            $member->forceFill(['screening_status' => JuryMember::SCREENING_SCREENING])->save();
        }

        $this->audit->append(
            module: 'judiciary',
            event: 'jury.screening_answered',
            payload: [
                'jury_member_id' => (string) $member->id,
                'jury_id' => (string) $member->jury_id,
                'answers' => $answers,
                'flagged' => $flagged,
            ],
            ref: 'F-JDG-002',
            actorId: (string) $actor->getKey(),
        );

        return ['answers' => $answers, 'flagged' => $flagged];
    }
}
