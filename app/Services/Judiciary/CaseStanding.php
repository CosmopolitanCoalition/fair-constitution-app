<?php

namespace App\Services\Judiciary;

use App\Models\CourtCase;
use App\Models\DoubleJeopardyClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1058. The status of a case as a reader sees it. One owner for the list of cases,
 * the case page, the advocate pages and the assistant.
 *
 * Since wave Q the end of an appeal with the verdict in force sets the first case to the status
 * verdict_stands (CaseService::recordAppealEffectOnOriginal). A case whose appeal ended before
 * that change keeps the stored status appealed. No stored row is rewritten: the right status is
 * derived here when the case is read.
 *
 * The rule is the rule of the writer. A first case with the status appealed reads as
 * verdict_stands when it has an appeal, every appeal against it has ended, and each one ended
 * with the verdict in force: its opinion affirmed the verdict, or the panel sustained a double
 * jeopardy claim on it. Every other status reads as stored.
 */
final class CaseStanding
{
    /** The statuses of an appeal case that has ended. */
    private const ENDED = [CourtCase::STATUS_CLOSED, CourtCase::STATUS_DISMISSED, CourtCase::STATUS_VERDICT_STANDS];

    /** The status to show for one case. */
    public static function of(string $id, ?string $status): string
    {
        return self::shown([$id => (string) $status])[$id];
    }

    /**
     * The status to show for each case of a page. A bounded read: only the cases of the page that
     * have the status appealed are looked at.
     *
     * @param  array<string, string>  $statusById  case id => stored status
     * @return array<string, string> case id => status to show
     */
    public static function shown(array $statusById): array
    {
        $appealed = array_keys(array_filter($statusById, fn ($status) => $status === CourtCase::STATUS_APPEALED));

        foreach (array_chunk(array_map('strval', $appealed), 200) as $ids) {
            $appeals = DB::table('cases')->whereIn('appeal_of_case_id', $ids)->whereNull('deleted_at')->get(['id', 'appeal_of_case_id', 'status']);
            if ($appeals->isEmpty()) {
                continue;
            }
            $ended = $appeals->filter(fn ($a) => in_array((string) $a->status, self::ENDED, true))->pluck('id')->map(fn ($id) => (string) $id)->all();
            $inForce = self::endedWithTheVerdictInForce($ended);

            foreach ($appeals->groupBy(fn ($a) => (string) $a->appeal_of_case_id) as $original => $rows) {
                if ($rows->every(fn ($a) => isset($inForce[(string) $a->id]))) {
                    $statusById[$original] = CourtCase::STATUS_VERDICT_STANDS;
                }
            }
        }

        return $statusById;
    }

    /**
     * @param  list<string>  $appealIds  appeal cases that have ended
     * @return array<string, true> the ones that ended with the verdict in force
     */
    private static function endedWithTheVerdictInForce(array $appealIds): array
    {
        if ($appealIds === []) {
            return [];
        }
        $out = [];
        // The last opinion of the appeal names its outcome.
        $opinions = DB::table('opinions')->whereIn('case_id', $appealIds)->whereNotNull('appeal_outcome')->whereNull('deleted_at')
            ->orderBy('published_at')->get(['case_id', 'appeal_outcome']);
        $last = [];
        foreach ($opinions as $o) {
            $last[(string) $o->case_id] = (string) $o->appeal_outcome;
        }
        foreach ($last as $caseId => $outcome) {
            if (in_array($outcome, CaseService::VERDICT_IN_FORCE_OUTCOMES, true)) {
                $out[$caseId] = true;
            }
        }
        $left = array_values(array_diff($appealIds, array_keys($last)));
        if ($left !== [] && Schema::hasTable('double_jeopardy_claims')) {
            foreach (DB::table('double_jeopardy_claims')->whereIn('case_id', $left)->where('status', DoubleJeopardyClaim::STATUS_SUSTAINED)->pluck('case_id') as $caseId) {
                $out[(string) $caseId] = true;
            }
        }

        return $out;
    }
}
