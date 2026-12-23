<?php

namespace App\Services\Jurisdictions\LayerClosure;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Judiciary;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lane middle-layer (W-0710): the justices move a waiting case of a closed court.
 *
 * The closing job never moves a case. It lists each open case as waiting. A justice of the closed
 * court then files F-JDG-021 and names one former child of the closed place. The case moves to that
 * child's working court with its docket, filings and history. Its old docket number is kept on the
 * venue row; it takes a new one in the receiving court ("mv-" numbers, so it never collides with
 * that court's own numbering). The order is recorded in the audit log by the engine.
 *
 * Who may order: a judge whose seat on the closed court ended with the closing, or a judge still
 * seated on it. Their role (R-19, R-20) ended with the seat, so the handler checks the closing marks
 * instead of the role.
 */
class CaseVenue
{
    public function __construct(private readonly LayerClosures $closures) {}

    /** @return array{case_id: string, from_judiciary_id: string, to_jurisdiction_id: string, to_judiciary_id: string, docket_no: string, closure: string} */
    public function move(?User $actor, string $caseId, string $toJurisdictionId, ?string $reason): array
    {
        if (! LayerClosures::ready()) {
            throw new ConstitutionalViolation(__('No middle layer has closed on this box.'), 'Art. V §8');
        }

        $waiting = DB::table('layer_closure_cases')->where('case_id', $caseId)->lockForUpdate()->first();
        if ($waiting === null || $waiting->state !== 'waiting') {
            throw new ConstitutionalViolation(__('This case is not waiting to move.'), 'Art. IV §1');
        }
        $closure = $this->closures->find((string) $waiting->closure_id);
        if ($closure === null) {
            throw new ConstitutionalViolation(__('This case is not waiting to move.'), 'Art. IV §1');
        }

        if (! $this->mayOrder($actor, (string) $waiting->from_judiciary_id)) {
            throw new ConstitutionalViolation(__('Only a justice of the closed court may move its cases.'), 'Art. IV §1');
        }

        if (! in_array($toJurisdictionId, LayerClosures::children($closure), true)) {
            throw new ConstitutionalViolation(__('A case moves only to the court of a place that was part of the closed layer.'), 'Art. V §8');
        }

        $court = Judiciary::onlyGeneral(DB::table('judiciaries'))->where('jurisdiction_id', $toJurisdictionId)->whereNull('deleted_at')
            ->whereIn('status', Judiciary::OPERATING_STATUSES)->orderBy('created_at')->first(['id']);
        if ($court === null) {
            throw new ConstitutionalViolation(__('That place has no working court yet. The case waits until it has one.'), 'Art. IV §1');
        }

        $docket = $this->newDocket((string) $court->id);
        DB::table('cases')->where('id', $caseId)->update([
            'judiciary_id' => (string) $court->id,
            'jurisdiction_id' => $toJurisdictionId,
            'docket_no' => $docket,
            'updated_at' => now(),
        ]);
        DB::table('layer_closure_cases')->where('id', $waiting->id)->update([
            'state' => 'moved',
            'to_jurisdiction_id' => $toJurisdictionId,
            'to_judiciary_id' => (string) $court->id,
            'new_docket_no' => $docket,
            'ordered_by_user_id' => $actor !== null ? (string) $actor->getKey() : null,
            'ordered_at' => now(),
            'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'updated_at' => now(),
        ]);

        // The waiting step finishes when its last case moves.
        $left = DB::table('layer_closure_cases')->where('closure_id', $closure->id)->where('state', 'waiting')->count();
        $all = DB::table('layer_closure_cases')->where('closure_id', $closure->id)->count();
        DB::table('layer_closure_steps')->where('closure_id', $closure->id)->where('kind', LayerClosures::LAST_STEP)
            ->where('state', LayerClosures::STATE_WAITING)
            ->update([
                'done_count' => $all - $left,
                'state' => $left === 0 ? LayerClosures::STATE_DONE : LayerClosures::STATE_WAITING,
                'finished_at' => $left === 0 ? now() : null,
                'updated_at' => now(),
            ]);

        return [
            'case_id' => $caseId,
            'from_judiciary_id' => (string) $waiting->from_judiciary_id,
            'from_docket_no' => (string) $waiting->from_docket_no,
            'to_jurisdiction_id' => $toJurisdictionId,
            'to_judiciary_id' => (string) $court->id,
            'docket_no' => $docket,
            'closure_id' => (string) $closure->id,
            'closure' => $this->closures->settle((string) $closure->id),
        ];
    }

    /** True when the person held a seat on the closed court that the closing ended, or still sits on it. */
    public function mayOrder(?User $actor, string $judiciaryId): bool
    {
        if ($actor === null) {
            return false;
        }
        $id = (string) $actor->getKey();

        // Only a seat that was held (seated, or seated with a removal pending) when the court closed.
        // A nominee whose seat ended before confirmation never sat on the court and may not order.
        return DB::table('layer_closure_marks')->where('subject_type', 'judicial_seat')->where('parent_id', $judiciaryId)
            ->where('user_id', $id)->whereIn('previous_status', ['seated', 'removal_requested'])->exists()
            || DB::table('judicial_seats')->where('judiciary_id', $judiciaryId)->where('user_id', $id)
                ->where('status', 'seated')->whereNull('deleted_at')->exists();
    }

    /** The next "mv-" docket number of the receiving court. Moved cases never take its own case- numbers. */
    private function newDocket(string $judiciaryId): string
    {
        $year = now()->year;
        $taken = DB::table('cases')->where('judiciary_id', $judiciaryId)->where('docket_no', 'like', "mv-{$year}-%")->count();
        do {
            $taken++;
            $docket = sprintf('mv-%d-%03d', $year, $taken);
        } while (DB::table('cases')->where('judiciary_id', $judiciaryId)->where('docket_no', $docket)->exists());

        return $docket;
    }
}
