<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Judiciary;
use Illuminate\Support\Str;

/**
 * Work row W-0711 (operator ruling subject-courts = A): the ONE owner of a new court row beside the
 * general court of a place.
 *
 * The general court of a place is one row that evolves (ESM-18): its creation, its conversion and its
 * certification never make a second row. A court for one subject is a different court, so it has its
 * own row. Only this class makes that row, and only with a subject. A call with no subject is refused,
 * so no path makes a second general court.
 */
final class SubjectCourts
{
    /** The new court row of one subject, in the state that waits for its creation act to apply. */
    public static function open(string $jurisdictionId, string $subject, string $courtName, int $minJudges, int $termYears): Judiciary
    {
        $subject = JudiciaryFormationService::subject($subject);
        if ($subject === null) {
            throw new ConstitutionalViolation(__('A second court of a place names its subject.'), 'Art. IV §1');
        }

        return Judiciary::query()->create([
            'id' => (string) Str::uuid(),
            'jurisdiction_id' => $jurisdictionId,
            'court_name' => $courtName,
            'subject' => $subject,
            'type' => Judiciary::TYPE_APPOINTED,
            'min_judges' => $minJudges,
            'term_years' => $termYears,
            'status' => Judiciary::STATUS_FORMING,
        ]);
    }
}
