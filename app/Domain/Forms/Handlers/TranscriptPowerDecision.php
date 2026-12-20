<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Transcripts\TranscriptPower;

/**
 * F-CHR-007 — Transcript Power Decision (work row W-1076; operator ruling 2026-12-19, night,
 * rubric public-transcript-off: the presiding person stops the transcript of a public body only
 * when the body gave that power).
 *
 * A committee, a court and a public board decide by their own recorded act:
 *   action open   a seated member of a committee or of a public board opens the vote of the body
 *                 (`body_kind` committee | board, `body_id`, `give` true | false). A committee
 *                 member casts with F-LEG-005.
 *   action cast   a seated member of the board casts on the open vote (`question_id`, `value`).
 *   action order  the presiding judge of a seated panel orders for the court of the case
 *                 (`case_id`, `give`).
 * The form has no role at the engine: TranscriptPower checks the seat of the filer in the body.
 * A legislature decides by a motion (F-LEG-007), not by this form.
 */
class TranscriptPowerDecision implements FormHandler
{
    public function __construct(private readonly TranscriptPower $power) {}

    public function module(): string
    {
        return 'records';
    }

    public function event(): string
    {
        return 'transcript.power_decision';
    }

    public function requiredRoles(): array
    {
        return [];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $action = (string) ($payload['action'] ?? '');
        $give = filter_var($payload['give'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (in_array($action, ['open', 'order'], true) && $give === null) {
            throw new ConstitutionalViolation(__('Say whether the body gives the power or takes it back.'), 'CGA Forms Catalog (F-CHR-007)');
        }

        return ['action' => $action] + match ($action) {
            'open' => $this->power->openVote($actor, (string) ($payload['body_kind'] ?? ''), (string) ($payload['body_id'] ?? ''), $give),
            'cast' => $this->power->castBoard($actor, (string) ($payload['question_id'] ?? ''), (string) ($payload['value'] ?? ''),
                isset($payload['board_seat_id']) ? (string) $payload['board_seat_id'] : null),
            'order' => $this->power->orderByJudge($actor, (string) ($payload['case_id'] ?? ''), $give),
            default => throw new ConstitutionalViolation(__('Choose one: open the vote, cast a vote, or file the order of the court.'), 'CGA Forms Catalog (F-CHR-007)'),
        };
    }
}
