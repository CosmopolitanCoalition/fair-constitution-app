<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesLegislativeActor;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\SessionService;

/**
 * F-LEG-007 — Motion Submission (R-09). ESM-08.
 *
 * Creates the motion and opens its procedural_motion chamber vote in the
 * same filing (majority of ALL serving — the unstated-threshold owner
 * ruling). Referral kinds must name a bill. The vote's adoption applies
 * the ESM-08 consequence (direct_to_floor → bill on_floor + floor vote,
 * referral, table, amendment version) inside the closing transaction.
 */
class MotionSubmission implements FormHandler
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
        return 'motion.submitted';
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
        $session = LegislatureSession::query()->find($payload['session_id'] ?? null);

        if ($session === null) {
            throw new ConstitutionalViolation(__('Unknown session.'), 'Art. II §2 · as implemented');
        }

        $member = $this->currentMemberOf($actor, (string) $session->legislature_id);

        // Work row W-1020 (ruling transcript-outside-service): a motion that sets the transcript
        // services of the community names accounts volunteers offered to this community, or none.
        $rule = null;
        if (($payload['kind'] ?? null) === \App\Models\Motion::KIND_TRANSCRIPT_SERVICE) {
            try {
                $rule = app(\App\Services\Transcripts\ServiceChoices::class)->checkMotion((string) $session->legislature->jurisdiction_id, [
                    'speech_offer_id' => $payload['speech_offer_id'] ?? null,
                    'translation_offer_id' => $payload['translation_offer_id'] ?? null,
                ]);
            } catch (\RuntimeException $e) {
                throw new ConstitutionalViolation($e->getMessage(), 'Art. II §2 · as implemented');
            }
        }

        $motion = $this->sessions->submitMotion(
            session: $session,
            movedBy: $member,
            kind: (string) ($payload['kind'] ?? ''),
            text: (string) ($payload['text'] ?? ''),
            billId: isset($payload['bill_id']) ? (string) $payload['bill_id'] : null,
            amendmentText: isset($payload['amendment_text']) ? (string) $payload['amendment_text'] : null,
            // FE-C4: referral motions name their target committee — the
            // pointer is stamped at filing; the STATUS transition still
            // happens only on adoption (SessionService::resolveMotionVote).
            committeeId: isset($payload['committee_id']) ? (string) $payload['committee_id'] : null,
            // Ruling speaker-puts-question (2026-12-19): the vote opens at once unless the mover
            // asks that the question wait. The Speaker then puts it to the vote (F-SPK-011).
            openVote: ! array_key_exists('open_vote', $payload) || filter_var($payload['open_vote'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false,
            // Ruling speaker-early-close (2026-12-19, night): a motion of kind end_vote or move_vote
            // names an open floor vote, and move_vote names its new closing time.
            targetVoteId: isset($payload['target_vote_id']) && $payload['target_vote_id'] !== '' ? (string) $payload['target_vote_id'] : null,
            targetClosesAt: isset($payload['target_closes_at']) && $payload['target_closes_at'] !== '' ? \Illuminate\Support\Carbon::parse((string) $payload['target_closes_at']) : null,
            rule: $rule,
        );

        if ($actor !== null) {
            app(\App\Services\AchievementService::class)->awardSelf($actor, 'ACH-LEG-006');
        }

        return [
            'motion_id'       => (string) $motion->id,
            'session_id'      => (string) $session->id,
            'kind'            => $motion->kind,
            'bill_id'         => $motion->bill_id !== null ? (string) $motion->bill_id : null,
            'vote_id'         => $motion->vote_id !== null ? (string) $motion->vote_id : null,
            'expires_at'      => $motion->expires_at?->toIso8601String(),
            'moved_by'        => (string) $member->id,
            'status'          => $motion->status,
            'jurisdiction_id' => (string) $session->legislature->jurisdiction_id,
        ];
    }
}
