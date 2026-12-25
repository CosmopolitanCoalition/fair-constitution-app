<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Panel;
use App\Models\PanelJudge;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use Illuminate\Support\Facades\DB;

/**
 * The panel draw + conflict screening + recusal re-draw (PHASE_E_DESIGN_cases_juries
 * §C). Calls PanelSizing::sizeFor (the pure core), seeds the draw, publishes
 * the seed to the audit chain (the same seal as the jury draw), screens each
 * drawn judicial_seats row, recuses + re-runs the draw on a confirmed conflict,
 * and sets the presiding judge.
 *
 * En-banc path: when severity is `constitutional_major`, is_en_banc=true and
 * the panel = every non-recused seated seat (CLK-16 hardened). A same-court
 * appeal (no parent judiciary) is also seated en banc — the full court hears
 * its own appeals (IO-2 operator ruling 2026-09-13, appeals-workflow-rules = B).
 *
 * The seed is published so the draw is REPRODUCIBLE — anyone can verify it.
 */
class PanelService
{
    public function __construct(
        private readonly CaseService $cases,
        private readonly AuditService $audit,
    ) {}

    /**
     * Seat the panel for an ACCEPTED case and advance it to `paneled`. Size is
     * computed from the court's classification (not the filer's), via the pure
     * PanelSizing::sizeFor over the seated-judge pool.
     *
     * @param  array<string,string>  $recusals  judicial_seat_id => reason (screening conflicts)
     */
    public function assignPanel(CourtCase $case, ?string $seed = null, array $recusals = []): Panel
    {
        if ($case->status !== CourtCase::STATUS_ACCEPTED) {
            throw new ConstitutionalViolation(
                __('A panel is seated for an ACCEPTED case (the court has fixed its classification).'),
                'Art. IV §4'
            );
        }

        $severity = (string) $case->court_severity;
        $judiciary = Judiciary::query()->findOrFail((string) $case->judiciary_id);

        // The seated pool the draw runs over (the seat pool is read-only to
        // cases — the §F structure↔cases contract).
        $seatedPool = JudicialSeat::query()
            ->where('judiciary_id', $judiciary->id)
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->orderBy('seat_number')
            ->get();

        $seatedCount = $seatedPool->count();

        if ($seatedCount < 3) {
            throw new ConstitutionalViolation(
                __('A court hears a case with at least three (3) seated judges (Art. IV §4).'),
                'Art. IV §4'
            );
        }

        ['size' => $size, 'en_banc' => $enBanc] = PanelSizing::sizeFor($severity, $seatedCount);

        // IO-2 (operator ruling 2026-09-13, appeals-workflow-rules = B): an
        // appeal heard by the SAME court (no parent judiciary) is decided by the
        // full court EN BANC — never a severity-scaled sub-panel. The ruling,
        // not the accepting judge's classification, governs an appeal panel, so
        // force the full odd bench here (identical to the constitutional_major
        // en-banc sizing). A parent-court appeal is unaffected — it is a normal
        // severity-scaled panel of the parent, as the ruling directs.
        if ($this->isSameCourtAppeal($case)) {
            $size = $seatedCount % 2 === 1 ? $seatedCount : $seatedCount - 1;
            $size = max(3, $size);
            $enBanc = true;
        }

        // Re-assert the hardened invariants at seating (the DB belt is behind).
        ConstitutionalValidator::assertPanelSize($size, $enBanc, $severity, $seatedCount);

        $seed ??= bin2hex(random_bytes(16));

        return DB::transaction(function () use ($case, $judiciary, $seatedPool, $size, $enBanc, $severity, $seed, $recusals): Panel {
            $panel = Panel::create([
                'case_id' => (string) $case->id,
                'judiciary_id' => (string) $judiciary->id,
                'size' => $size,
                'is_en_banc' => $enBanc,
                'severity_basis' => $severity,
                'draw_seed' => $seed,
                'status' => Panel::STATUS_SEATED,
            ]);

            // Deterministic draw over the cleared pool — the seed orders the
            // seats; recused seats drop and the draw advances over the rest.
            $cleared = $this->deterministicOrder($seatedPool->all(), $seed);

            $seatedThisPanel = [];
            $presidingSet = false;

            foreach ($cleared as $seat) {
                if (count($seatedThisPanel) >= $size) {
                    break;
                }

                $reason = $recusals[(string) $seat->id] ?? null;

                if ($reason !== null) {
                    // A confirmed conflict — recuse and SKIP (the draw advances
                    // over the remaining cleared seats; the seed is unchanged,
                    // the screening result attaches to the case record).
                    PanelJudge::create([
                        'panel_id' => (string) $panel->id,
                        'judicial_seat_id' => (string) $seat->id,
                        'user_id' => $seat->user_id !== null ? (string) $seat->user_id : null,
                        'screening_result' => PanelJudge::SCREENING_RECUSED,
                        'recusal_reason' => $reason,
                        'status' => PanelJudge::STATUS_RECUSED,
                    ]);

                    continue;
                }

                $isPresiding = ! $presidingSet;
                $presidingSet = true;

                PanelJudge::create([
                    'panel_id' => (string) $panel->id,
                    'judicial_seat_id' => (string) $seat->id,
                    'user_id' => $seat->user_id !== null ? (string) $seat->user_id : null,
                    'is_presiding' => $isPresiding,
                    'screening_result' => PanelJudge::SCREENING_CLEARED,
                    'status' => PanelJudge::STATUS_SEATED,
                ]);

                $seatedThisPanel[] = $seat;
            }

            if (count($seatedThisPanel) < $size) {
                throw new ConstitutionalViolation(
                    trans_choice('{1} After recusals only :count cleared judge remains. A panel of :size cannot be seated (Art. IV §4).|[2,*] After recusals only :count cleared judges remain. A panel of :size cannot be seated (Art. IV §4).', count($seatedThisPanel), ['count' => count($seatedThisPanel), 'size' => $size]),
                    'Art. IV §4'
                );
            }

            $panel->forceFill(['presiding_judge_seat_id' => (string) $seatedThisPanel[0]->id])->save();

            // Seal the draw seed to the chain (the audit-verifiable draw).
            $this->audit->append(
                module: 'judiciary',
                event: 'panel.drawn',
                payload: [
                    'panel_id' => (string) $panel->id,
                    'case_id' => (string) $case->id,
                    'size' => $size,
                    'is_en_banc' => $enBanc,
                    'severity' => $severity,
                    'draw_seed' => $seed,
                    'recused_seats' => array_keys($recusals),
                ],
                ref: 'F-JDG-001',
                jurisdictionId: (string) $case->jurisdiction_id,
            );

            $this->cases->markPaneled($case->refresh(), (string) $panel->id);

            return $panel;
        });
    }

    // =========================================================================
    // A judge leaves after the panel forms (operator ruling 2026-12-19, rubric
    // panel-odd, row W-0980): "it should never be even".
    // =========================================================================

    /**
     * A judge of the panel whose seat on the court has ended (term ended, removed, retired, court
     * closed) no longer sits on the panel. The open seat is filled at once from the seated judges
     * of the court who are not on the panel and were not recused from it, in the order of the
     * published draw seed, so anyone can reproduce the choice. The panel keeps its size: it is
     * never made smaller, so it never becomes even. When the court has no judge to seat, the seat
     * stays open and `open` says how many: the panel then takes no vote (JudgmentVotes,
     * DoubleJeopardyClaims) until the court seats a judge.
     *
     * Called before every act of a panel judge (JudicialActor::panelSeat) and before every panel
     * vote. It reads the rows of one panel and writes only when a judge has left.
     *
     * @return array{size: int, seated: int, open: int, replaced: int}
     */
    public function fillVacancies(CourtCase $case): array
    {
        $panel = $case->panel_id === null ? null : Panel::query()->whereKey((string) $case->panel_id)->whereNull('deleted_at')->first();

        if ($panel === null) {
            return ['size' => 0, 'seated' => 0, 'open' => 0, 'replaced' => 0];
        }

        $size = (int) $panel->size;
        $rows = PanelJudge::query()->where('panel_id', (string) $panel->id)->whereNull('deleted_at')->get();
        $sitting = $rows->where('status', PanelJudge::STATUS_SEATED)->values();

        // The seats of the court that are seated now.
        $courtSeats = JudicialSeat::query()
            ->where('judiciary_id', (string) $panel->judiciary_id)
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->orderBy('seat_number')
            ->get()
            ->keyBy(fn (JudicialSeat $s) => (string) $s->id);

        $left = $sitting->filter(function (PanelJudge $j) use ($courtSeats): bool {
            $seat = $courtSeats->get((string) $j->judicial_seat_id);

            // The seat ended, or another person holds it now.
            return $seat === null || ($j->user_id !== null && (string) $seat->user_id !== (string) $j->user_id);
        })->values();

        $seatedCount = $sitting->count() - $left->count();

        if ($left->isEmpty() && $seatedCount === $size) {
            return ['size' => $size, 'seated' => $seatedCount, 'open' => 0, 'replaced' => 0];
        }

        // A case that has ended keeps its panel as it was: the record is not rewritten.
        if (! in_array($case->status, CaseService::OPEN_STATUSES, true)) {
            return ['size' => $size, 'seated' => $seatedCount, 'open' => max(0, $size - $seatedCount), 'replaced' => 0];
        }

        return DB::transaction(function () use ($case, $panel, $rows, $sitting, $left, $courtSeats, $size): array {
            $lostPresiding = false;

            foreach ($left as $judge) {
                $lostPresiding = $lostPresiding || (bool) $judge->is_presiding;
                $judge->forceFill(['status' => PanelJudge::STATUS_REPLACED, 'is_presiding' => false])->save();
            }

            $leftIds = $left->map(fn (PanelJudge $j) => (string) $j->id)->all();
            $staying = $sitting->reject(fn (PanelJudge $j) => in_array((string) $j->id, $leftIds, true))->values();

            // A seat that ever had a row on this panel (seated, recused, replaced) is not drawn again.
            $used = $rows->map(fn (PanelJudge $j) => (string) $j->judicial_seat_id)->all();
            $free = $this->deterministicOrder(
                $courtSeats->reject(fn (JudicialSeat $s) => in_array((string) $s->id, $used, true))->values()->all(),
                (string) $panel->draw_seed,
            );

            $added = [];

            foreach ($free as $seat) {
                if ($staying->count() + count($added) >= $size) {
                    break;
                }

                $added[] = PanelJudge::create([
                    'panel_id' => (string) $panel->id,
                    'judicial_seat_id' => (string) $seat->id,
                    'user_id' => $seat->user_id !== null ? (string) $seat->user_id : null,
                    'is_presiding' => false,
                    'screening_result' => PanelJudge::SCREENING_CLEARED,
                    'status' => PanelJudge::STATUS_SEATED,
                ]);
            }

            $now = $staying->concat($added)->values();

            // The presiding judge left: the first judge who stays on the panel presides.
            if (($lostPresiding || $now->where('is_presiding', true)->isEmpty()) && $now->isNotEmpty()) {
                $first = $now->first();
                $first->forceFill(['is_presiding' => true])->save();
                $panel->forceFill(['presiding_judge_seat_id' => (string) $first->judicial_seat_id])->save();
            }

            if ($left->isNotEmpty() || $added !== []) {
                $this->audit->append(
                    module: 'judiciary',
                    event: 'panel.judge_replaced',
                    payload: [
                        'panel_id' => (string) $panel->id,
                        'case_id' => (string) $case->id,
                        'size' => $size,
                        'left_seats' => $left->map(fn (PanelJudge $j) => (string) $j->judicial_seat_id)->all(),
                        'new_seats' => array_map(fn (PanelJudge $j) => (string) $j->judicial_seat_id, $added),
                        'open' => $size - $now->count(),
                        'draw_seed' => (string) $panel->draw_seed,
                    ],
                    ref: 'F-JDG-001',
                    jurisdictionId: (string) $case->jurisdiction_id,
                );
            }

            return ['size' => $size, 'seated' => $now->count(), 'open' => max(0, $size - $now->count()), 'replaced' => count($added)];
        });
    }

    /**
     * Fills the open seats, then refuses with a plain reason when the panel is still not full.
     * Every panel vote calls it first (the judgment, a double jeopardy claim).
     */
    public function assertFull(CourtCase $case): void
    {
        $state = $this->fillVacancies($case);

        if ($state['size'] === 0 || $state['open'] > 0) {
            throw new ConstitutionalViolation(
                $state['size'] === 0
                    ? __('No panel is seated for this case. A panel votes when it is seated.')
                    : trans_choice('{1} The panel of this case is not full: :seated of :size judge is seated, and the court has no other judge to seat. A panel is odd in number, so it does not vote until the court seats a judge in the open seat.|[2,*] The panel of this case is not full: :seated of :size judges are seated, and the court has no other judge to seat. A panel is odd in number, so it does not vote until the court seats a judge in the open seat.', (int) $state['size'], ['seated' => $state['seated'], 'size' => $state['size']]),
                'Art. IV §4'
            );
        }
    }

    /**
     * The state of the panel for the case page, read only: how many seats are open because a judge
     * left the court after the panel formed. No row is written.
     *
     * @return array{size: int, seated: int, open: int}
     */
    public function standing(CourtCase $case): array
    {
        $panel = $case->panel_id === null ? null : Panel::query()->whereKey((string) $case->panel_id)->whereNull('deleted_at')->first();

        if ($panel === null) {
            return ['size' => 0, 'seated' => 0, 'open' => 0];
        }

        $sitting = PanelJudge::query()->where('panel_id', (string) $panel->id)->where('status', PanelJudge::STATUS_SEATED)->whereNull('deleted_at')->get();
        $live = $sitting->isEmpty() ? collect() : JudicialSeat::query()
            ->whereIn('id', $sitting->map(fn (PanelJudge $j) => (string) $j->judicial_seat_id)->all())
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy(fn (JudicialSeat $s) => (string) $s->id);
        $seated = $sitting->filter(function (PanelJudge $j) use ($live): bool {
            $seat = $live->get((string) $j->judicial_seat_id);

            return $seat !== null && ($j->user_id === null || (string) $seat->user_id === (string) $j->user_id);
        })->count();

        return ['size' => (int) $panel->size, 'seated' => $seated, 'open' => max(0, (int) $panel->size - $seated)];
    }

    /**
     * True when this case is an appeal (appeal_of_case_id set) heard by the
     * SAME court that decided the original — i.e. the original's court has no
     * parent judiciary, so the appeal opened at the original's own court. Such
     * an appeal is heard EN BANC (IO-2 operator ruling 2026-09-13). A
     * parent-court appeal (appeal.judiciary_id != original.judiciary_id) is not
     * en banc.
     */
    private function isSameCourtAppeal(CourtCase $case): bool
    {
        if ($case->appeal_of_case_id === null) {
            return false;
        }

        $original = CourtCase::query()
            ->select(['id', 'judiciary_id'])
            ->whereKey((string) $case->appeal_of_case_id)
            ->first();

        return $original !== null
            && (string) $original->judiciary_id === (string) $case->judiciary_id;
    }

    /**
     * The deterministic draw order over the seated pool: the published seed
     * keys a stable sort, so anyone re-running it with the same seed reproduces
     * the exact panel.
     *
     * @param  list<JudicialSeat>  $seats
     * @return list<JudicialSeat>
     */
    private function deterministicOrder(array $seats, string $seed): array
    {
        usort($seats, function (JudicialSeat $a, JudicialSeat $b) use ($seed): int {
            $ha = hash('sha256', $seed.'|'.$a->id);
            $hb = hash('sha256', $seed.'|'.$b->id);

            return $ha <=> $hb;
        });

        return array_values($seats);
    }
}
