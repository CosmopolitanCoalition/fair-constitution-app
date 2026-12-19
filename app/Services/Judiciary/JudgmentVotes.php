<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CourtCase;
use App\Models\JudgmentVote;
use App\Models\JudicialSeat;
use App\Models\PanelJudge;
use App\Models\Verdict;
use Illuminate\Support\Facades\DB;

/**
 * Operator ruling 2026-12-19 (rubric panel-votes-per-judge): each judge of a panel records a vote
 * on the judgment. The app counts the votes. The judgment follows the majority of the panel. No
 * person types a count.
 *
 * The one owner of `judgment_votes`. F-JDG-015 (Handlers\JudgmentVote) is the one way in.
 *
 *   - A judge votes while the case is in deliberation, and only a judge seated on its panel.
 *   - A judge votes once (the unique rule on the table is the second hold).
 *   - A case with a jury is decided by its jury, so its judges do not vote on the verdict.
 *   - When every seated judge of the panel has a vote, the votes are counted: the outcomes that
 *     affirm the claim (guilty, liable, for the petitioner) are the votes for, the others are the
 *     votes against. The larger side carries. On that side the outcome most judges chose is the
 *     outcome of the case. When two outcomes of that side tie, the choice of the presiding judge
 *     holds if it is one of them, else the first in the order of Verdict's own list.
 *   - The count goes to CaseService::recordVerdict, which checks it again with its own rules.
 */
class JudgmentVotes
{
    public function __construct(private readonly CaseService $cases) {}

    /**
     * Records the vote of one judge. Returns the state of the vote after it.
     *
     * @return array{vote_id: string, outcome: string, votes_cast: int, panel_size: int, decided: bool,
     *     verdict_id: ?string, verdict_outcome: ?string, votes_for: ?int, votes_against: ?int}
     */
    public function cast(CourtCase $case, JudicialSeat $seat, string $outcome, ?string $reason = null): array
    {
        if ($case->status !== CourtCase::STATUS_DELIBERATION) {
            throw new ConstitutionalViolation(
                'A judge votes on the judgment while the case is in deliberation.',
                'Art. IV §4'
            );
        }

        if ($case->jury_id !== null) {
            throw new ConstitutionalViolation(
                'The jury decides this case. The judges of its panel do not vote on the verdict.',
                'Art. IV §4'
            );
        }

        $this->cases->assertActorOnPanel($case, $seat);

        // The panel is full: a judgment needs every seat of the panel filled, so the count can
        // never tie and never misses a judge.
        $seated = PanelJudge::query()
            ->where('panel_id', (string) $case->panel_id)
            ->where('status', PanelJudge::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->count();
        $size = (int) ($case->panel?->size ?? 0);

        if ($seated !== $size) {
            throw new ConstitutionalViolation(
                sprintf('The panel of this case is not full: %d of %d judges are seated. The court seats the missing judge before the judgment.', $seated, $size),
                'Art. IV §4'
            );
        }

        if (! in_array($outcome, CaseService::lawfulOutcomes($case), true)) {
            throw new ConstitutionalViolation(
                sprintf('Outcome [%s] is not a lawful %s verdict.', $outcome, $case->kind),
                'Art. IV §4'
            );
        }

        return DB::transaction(function () use ($case, $seat, $outcome, $reason): array {
            // The case row is locked, so two last votes cannot both count the panel.
            CourtCase::query()->whereKey($case->getKey())->lockForUpdate()->first();

            $already = JudgmentVote::query()
                ->where('case_id', (string) $case->id)
                ->where('judicial_seat_id', (string) $seat->id)
                ->exists();

            if ($already) {
                throw new ConstitutionalViolation(
                    'A judge votes once on a judgment. Your vote is on the record.',
                    'Art. IV §4'
                );
            }

            $vote = JudgmentVote::create([
                'case_id' => (string) $case->id,
                'panel_id' => (string) $case->panel_id,
                'judicial_seat_id' => (string) $seat->id,
                'user_id' => $seat->user_id !== null ? (string) $seat->user_id : null,
                'outcome' => $outcome,
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'voted_at' => now(),
            ]);

            $count = $this->count($case->refresh());
            $verdict = $count['complete'] ? $this->decide($case, $count) : null;

            return [
                'vote_id' => (string) $vote->id,
                'outcome' => $outcome,
                'votes_cast' => $count['cast'],
                'panel_size' => $count['size'],
                'decided' => $verdict !== null,
                'verdict_id' => $verdict !== null ? (string) $verdict->id : null,
                'verdict_outcome' => $verdict !== null ? (string) $verdict->outcome : null,
                'votes_for' => $verdict !== null ? $count['for'] : null,
                'votes_against' => $verdict !== null ? $count['against'] : null,
            ];
        });
    }

    /**
     * The votes of the seated judges of the panel, counted.
     *
     * @return array{size: int, cast: int, complete: bool, for: int, against: int, outcome: ?string,
     *     reasons: list<string>, rows: list<array{seat_id: string, user_id: ?string, presiding: bool, outcome: ?string, reason: ?string, voted_at: mixed}>}
     */
    public function count(CourtCase $case): array
    {
        $judges = $case->panel_id === null ? collect() : PanelJudge::query()
            ->where('panel_id', (string) $case->panel_id)
            ->where('status', PanelJudge::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->orderByDesc('is_presiding')
            ->orderBy('id')
            ->get();

        $votes = JudgmentVote::query()
            ->where('case_id', (string) $case->id)
            ->get()
            ->keyBy(fn (JudgmentVote $v) => (string) $v->judicial_seat_id);

        $rows = [];
        $for = 0;
        $against = 0;
        $tally = [];
        $presidingChoice = null;

        foreach ($judges as $judge) {
            $vote = $votes->get((string) $judge->judicial_seat_id);
            $rows[] = [
                'seat_id' => (string) $judge->judicial_seat_id,
                'user_id' => $judge->user_id !== null ? (string) $judge->user_id : null,
                'presiding' => (bool) $judge->is_presiding,
                'outcome' => $vote?->outcome,
                'reason' => $vote?->reason,
                'voted_at' => $vote?->voted_at,
            ];

            if ($vote === null) {
                continue;
            }

            CaseService::affirms((string) $vote->outcome) ? $for++ : $against++;
            $tally[(string) $vote->outcome] = ($tally[(string) $vote->outcome] ?? 0) + 1;

            if ($judge->is_presiding) {
                $presidingChoice = (string) $vote->outcome;
            }
        }

        $size = $judges->count();
        $cast = $for + $against;
        $complete = $size > 0 && $cast === $size && $for !== $against;

        $outcome = null;
        $reasons = [];

        if ($complete) {
            $affirm = $for > $against;
            $side = array_filter($tally, fn (string $o) => CaseService::affirms($o) === $affirm, ARRAY_FILTER_USE_KEY);
            $top = max($side);
            $leaders = array_keys(array_filter($side, fn (int $n) => $n === $top));

            if (count($leaders) === 1) {
                $outcome = $leaders[0];
            } elseif ($presidingChoice !== null && in_array($presidingChoice, $leaders, true)) {
                $outcome = $presidingChoice;
            } else {
                $outcome = collect(CaseService::lawfulOutcomes($case))->first(fn (string $o) => in_array($o, $leaders, true));
            }

            foreach ($rows as $row) {
                if ($row['outcome'] !== null && CaseService::affirms($row['outcome']) === $affirm && $row['reason'] !== null) {
                    $reasons[] = $row['reason'];
                }
            }
        }

        return ['size' => $size, 'cast' => $cast, 'complete' => $complete, 'for' => $for, 'against' => $against,
            'outcome' => $outcome, 'reasons' => $reasons, 'rows' => $rows];
    }

    /** Every seated judge has voted: the counted judgment goes on the record. */
    private function decide(CourtCase $case, array $count): Verdict
    {
        return $this->cases->recordVerdict($case, [
            'decided_by' => Verdict::BY_PANEL,
            'outcome' => (string) $count['outcome'],
            'panel_vote_for' => (int) $count['for'],
            'panel_vote_against' => (int) $count['against'],
            'summary' => $count['reasons'] === [] ? null : implode("\n\n", $count['reasons']),
        ]);
    }
}
