<?php

namespace App\Domain\Forms\Support;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Executive;
use App\Models\ExecutiveMember;
use App\Models\User;

/**
 * Shared executive-actor resolution for the Phase D F-EXE handlers: a
 * filing acts THROUGH the actor's seated member row of the named
 * executive (the R-14/15/16 role gates prove a seat on SOME executive;
 * the filing must come from THIS one) — the ChamberActor pattern.
 */
class ExecutiveActor
{
    /** The actor's SEATED member row on the executive, or throw. */
    public static function member(?User $actor, string $executiveId, string $formId): ExecutiveMember
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(
                __(':form_id is filed by a seated executive member. System filings name no member.', ['form_id' => $formId]),
                'CGA Roles & Forms Chart'
            );
        }

        $member = self::seatOf((string) $actor->getKey(), $executiveId);

        if ($member === null) {
            throw new ConstitutionalViolation(
                __(':form_id must be filed by a seated member of THIS executive.', ['form_id' => $formId]),
                'CGA Roles & Forms Chart (R-14/R-15/R-16)'
            );
        }

        return $member;
    }

    /**
     * The person's own SEATED member row on the executive, or null. The one owner of this read:
     * the F-EXE handlers, the Actions page (ExecutiveActionController) and the executive-order
     * guide (Flows/Civic/ExecutiveOrderGuide) find the acting seat here. A principal seat comes
     * before an advisor seat (rank order).
     */
    public static function seatOf(string $userId, string $executiveId): ?ExecutiveMember
    {
        return ExecutiveMember::query()
            ->where('executive_id', $executiveId)
            ->where('user_id', $userId)
            ->where('status', ExecutiveMember::STATUS_SEATED)
            ->orderBy('rank')
            ->first();
    }

    /** The executive named in the payload, or throw. */
    public static function executive(array $payload, string $formId): Executive
    {
        $id = $payload['executive_id'] ?? null;

        $executive = is_string($id) ? Executive::query()->find($id) : null;

        if ($executive === null) {
            throw new ConstitutionalViolation(
                __(':form_id requires a valid executive_id.', ['form_id' => $formId]),
                'CGA Forms Catalog'
            );
        }

        return $executive;
    }
}
