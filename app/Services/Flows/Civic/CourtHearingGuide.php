<?php

namespace App\Services\Flows\Civic;

use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\PanelJudge;
use App\Models\User;
use App\Models\Verdict;
use App\Services\Judiciary\JudgmentVotes;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF3-A: what the flow `court-hearing` reads about one case.
 *
 *   court.docket   reads the case: its stage, its panel, the last docket entries, the votes of the
 *                  panel, the decision, the next step, and where the person sits (panel, court, or
 *                  neither). Lines of the catalogue c_flow_civic_a (Pages/Flows/screens/CourtFacts.vue).
 *
 * The orders of the hearing and the vote of a judge on the judgment are forms and go through the
 * engine (F-JDG-011, 012, 014, 015). Ruling 2026-12-19: each judge of the panel records a vote and
 * the app counts the votes, so this guide has no act of its own.
 */
final class CourtHearingGuide
{
    /** Every catalogue key a line may carry. The lane's test holds each to the English catalogue. */
    public const KEYS = [
        'court_none', 'court_case', 'court_court', 'court_state_filed', 'court_state_accepted', 'court_state_paneled',
        'court_state_jury_empaneled', 'court_state_heard', 'court_state_deliberation', 'court_state_decided',
        'court_state_sentenced', 'court_state_closed', 'court_state_dismissed', 'court_state_appealed', 'court_state_verdict_stands', 'court_panel',
        'court_panel_none', 'court_docket_count', 'court_docket_entry', 'court_docket_ruling', 'court_verdict',
        'court_outcome_guilty', 'court_outcome_not_guilty', 'court_outcome_liable', 'court_outcome_not_liable',
        'court_outcome_dismissed', 'court_outcome_for_petitioner', 'court_outcome_for_respondent', 'court_ruling_granted',
        'court_ruling_denied', 'court_ruling_admitted', 'court_ruling_excluded', 'court_next_paneled', 'court_next_heard',
        'court_next_deliberation', 'court_next_decided', 'court_votes_cast', 'court_seat_panel', 'court_seat_court', 'court_seat_no',
        'gate_practice',
    ];

    public const STATES = [
        CourtCase::STATUS_FILED, CourtCase::STATUS_ACCEPTED, CourtCase::STATUS_PANELED, CourtCase::STATUS_JURY_EMPANELED,
        CourtCase::STATUS_HEARD, CourtCase::STATUS_DELIBERATION, CourtCase::STATUS_DECIDED, CourtCase::STATUS_SENTENCED,
        CourtCase::STATUS_CLOSED, CourtCase::STATUS_DISMISSED, CourtCase::STATUS_APPEALED, CourtCase::STATUS_VERDICT_STANDS,
    ];

    /** The docket entries one screen lists, newest last. */
    public const ENTRIES = 4;

    /**
     * @param  array{subject?: array<string, mixed>}  $payload
     * @return array<string, mixed>
     */
    public function read(?User $user, array $payload): array
    {
        $case = $this->caseOf($payload['subject']['id'] ?? null);
        $base = ['service' => 'court.docket', 'status' => 'read', 'words' => '', 'found' => $case !== null, 'who' => ['R-19', 'R-20']];
        if ($case === null) {
            return $base + ['lines' => [ChamberVoteGuide::line('court_none'), ChamberVoteGuide::line('gate_practice')], 'may_act' => false, 'offer_practice' => true];
        }
        $line = [ChamberVoteGuide::class, 'line'];
        $lines = [$line('court_case', ['title' => (string) $case->title, 'docket' => (string) $case->docket_no])];
        $court = DB::table('judiciaries')->where('id', $case->judiciary_id)->value('court_name');
        if ($court !== null) {
            $lines[] = $line('court_court', ['court' => (string) $court]);
        }
        if (in_array($case->status, self::STATES, true)) {
            $lines[] = $line('court_state_'.$case->status);
        }

        $panel = $case->panel;
        $lines[] = $panel !== null ? $line('court_panel', ['n' => (int) $panel->size]) : $line('court_panel_none');

        $count = CaseFiling::query()->where('case_id', (string) $case->id)->count();
        $lines[] = $line('court_docket_count', ['n' => $count]);
        $last = CaseFiling::query()->where('case_id', (string) $case->id)->orderByDesc('seq')->limit(self::ENTRIES)->get()->reverse();
        foreach ($last as $f) {
            $lines[] = $f->ruling !== null && in_array($f->ruling, ['granted', 'denied', 'admitted', 'excluded'], true)
                ? $line('court_docket_ruling', ['title' => (string) ($f->title ?? $f->filing_kind)], ['ruling' => 'court_ruling_'.$f->ruling])
                : $line('court_docket_entry', ['title' => (string) ($f->title ?? $f->filing_kind)]);
        }

        $verdict = Verdict::query()->where('case_id', (string) $case->id)->first();
        if ($verdict !== null && defined(Verdict::class.'::OUTCOME_'.strtoupper((string) $verdict->outcome))) {
            $lines[] = $line('court_verdict', ['for' => (int) $verdict->panel_vote_for, 'count' => (int) $verdict->panel_vote_for, 'against' => (int) $verdict->panel_vote_against],
                ['outcome' => 'court_outcome_'.$verdict->outcome]);
        }
        // Ruling 2026-12-19: each judge of the panel records a vote; the app counts them.
        if ($case->status === CourtCase::STATUS_DELIBERATION && $case->jury_id === null) {
            $votes = app(JudgmentVotes::class)->count($case);
            $lines[] = $line('court_votes_cast', ['cast' => $votes['cast'], 'n' => $votes['size']]);
        }
        $next = ['filed' => 'court_next_filed', 'paneled' => 'court_next_paneled', 'jury_empaneled' => 'court_next_paneled', 'heard' => 'court_next_heard',
            'deliberation' => 'court_next_deliberation', 'decided' => 'court_next_decided'][$case->status] ?? null;
        if ($next !== null) {
            $lines[] = $line($next);
        }

        $where = $this->where($case, $user);
        $lines[] = $line(['panel' => 'court_seat_panel', 'court' => 'court_seat_court', 'none' => 'court_seat_no'][$where]);
        if ($where === 'none') {
            $lines[] = $line('gate_practice');
        }

        // Work row W-0863: a filed case waits for a judge of its court to accept it and form its panel
        // (F-JDG-001). A judge of the court may act on it before any panel exists.
        $mayAct = $where === 'panel' || ($where === 'court' && $case->status === CourtCase::STATUS_FILED);

        return $base + ['lines' => $lines, 'may_act' => $mayAct, 'on_panel' => $where === 'panel',
            'offer_practice' => $where === 'none', 'case_status' => (string) $case->status, 'panel_size' => $panel !== null ? (int) $panel->size : null];
    }

    private function caseOf(mixed $id): ?CourtCase
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? CourtCase::query()->find($id) : null;
    }

    /** Where the person sits for this case: on its panel, on its court only, or on neither. */
    private function where(CourtCase $case, ?User $user): string
    {
        if ($user === null) {
            return 'none';
        }
        $seat = JudicialSeat::query()->where('judiciary_id', (string) $case->judiciary_id)->where('user_id', (string) $user->getKey())
            ->where('status', JudicialSeat::STATUS_SEATED)->whereNull('deleted_at')->first();
        if ($seat === null) {
            return 'none';
        }
        $panel = $case->panel;
        $on = $panel !== null && PanelJudge::query()->where('panel_id', (string) $panel->id)->where('judicial_seat_id', (string) $seat->id)
            ->where('status', PanelJudge::STATUS_SEATED)->whereNull('deleted_at')->exists();

        return $on ? 'panel' : 'court';
    }
}
