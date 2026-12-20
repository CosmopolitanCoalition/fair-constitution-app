<?php

namespace App\Domain\Forms\Handlers\Concerns;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Committee;
use App\Models\LegislatureMember;
use App\Models\User;

/**
 * Shared F-CHR actor resolution (chamber ops §C.5): the committee's CHAIR
 * (R-12) files; the ALTERNATE (R-13) files when the chair is absent —
 * attested by `chair_unavailable: true` on the filing (recorded; the
 * live-meeting attendance check refines this when committee attendance
 * lands with meetings tooling).
 */
trait ResolvesChairActor
{
    protected function chairActor(?User $actor, Committee $committee, array $payload, string $formId): LegislatureMember
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(
                __(':formId is filed by the committee chair (or the alternate when the chair is absent).', ['formId' => $formId]),
                'CGA Roles & Forms Chart (R-12/R-13)'
            );
        }

        $member = LegislatureMember::query()
            ->where('legislature_id', $committee->legislature_id)
            ->where('user_id', (string) $actor->getKey())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->first();

        if ($member === null) {
            throw new ConstitutionalViolation(
                __(':formId must be filed by a currently serving member of the committee\'s chamber.', ['formId' => $formId]),
                'CGA Roles & Forms Chart (R-09)'
            );
        }

        $isChair = $committee->chair_member_id !== null
            && (string) $committee->chair_member_id === (string) $member->id;

        if ($isChair) {
            return $member;
        }

        $isAlternate = $committee->alternate_member_id !== null
            && (string) $committee->alternate_member_id === (string) $member->id;

        if ($isAlternate) {
            if (! (bool) ($payload['chair_unavailable'] ?? false)) {
                throw new ConstitutionalViolation(
                    __('The alternate acts only when the chair is absent. Attest chair_unavailable on the filing.'),
                    'CGA Roles & Forms Chart (R-13) · as implemented'
                );
            }

            return $member;
        }

        // Ruling committee-no-chair (operator, 2026-12-19, night): the member who opened the
        // meeting as chair for the day holds the chair until that meeting closes.
        if (\App\Services\Legislature\CommitteeService::chairForTheDayOf((string) $committee->id) === (string) $member->id) {
            return $member;
        }

        throw new ConstitutionalViolation(
            __(':formId is filed by THIS committee\'s chair or alternate.', ['formId' => $formId]),
            'CGA Roles & Forms Chart (R-12/R-13)'
        );
    }

    protected function committeeFrom(array $payload, string $formId): Committee
    {
        $committee = Committee::query()->find($payload['committee_id'] ?? null);

        if ($committee === null) {
            throw new ConstitutionalViolation(__(':formId requires a valid committee_id.', ['formId' => $formId]), 'CGA Forms Catalog');
        }

        return $committee;
    }
}
