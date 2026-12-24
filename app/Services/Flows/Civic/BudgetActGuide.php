<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\Executive;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF14: the services of the flow `budget-act` (resources/flows/budget-act.json). A member of a
 * legislature drafts a budget and moves it to enactment (F-LEG-039, Handlers\BudgetAct). The chamber
 * adopts it by a majority of ALL its serving members (vote type procedural_motion, cast with
 * F-LEG-004). On adoption the enacting act is written and each budget line becomes an appropriation
 * that the executive of the place administers (ChamberActService::enactBudgetFromProposal,
 * BudgetService::enact). A budget needs an executive in the place and a currency of the root place.
 *
 *   bg.chamber  (read) the chamber of the run, the person's seat, the executive, the currency.
 *               Answers may_act and why not.
 *   bg.draft    files F-LEG-039 (draft) with one line: its purpose and amount, and the period.
 *   bg.enact    files F-LEG-039 (enact) on the newest draft budget of this chamber.
 *   bg.cast     files F-LEG-004 on the open enactment vote of the chamber's newest budget.
 *   bg.result   (read) the newest budget of the chamber: its vote, or the act and appropriations.
 */
final class BudgetActGuide
{
    public const KEYS = [
        'bg_none', 'gate_practice', 'bg_chamber', 'bg_place', 'bg_serving', 'bg_you_member', 'bg_you_not', 'bg_exec', 'bg_no_exec',
        'bg_currency', 'bg_no_currency', 'bg_need', 'bg_res_none', 'bg_res_draft', 'bg_res_open', 'bg_res_enacted', 'bg_res_lines',
        'bg_res_failed',
    ];

    public const WHO = ['R-09'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $leg = $this->legislature($payload, $holder);

        return match ($id) {
            'bg.chamber' => $this->chamber($leg, $holder),
            'bg.draft' => CivicFiling::file('F-LEG-039', $holder->user, [
                'action' => 'draft',
                'legislature_id' => $leg !== null ? (string) $leg->id : null,
                'fiscal_label' => mb_substr(trim((string) ($payload['period'] ?? '')), 0, 64),
                'lines' => [['line' => mb_substr(trim((string) ($payload['purpose'] ?? '')), 0, 160),
                    'amount' => is_numeric($payload['amount'] ?? null) ? (string) $payload['amount'] : '']],
            ] + (($c = $this->currency($leg)) !== null ? ['currency_id' => $c] : [])),
            'bg.enact' => CivicFiling::file('F-LEG-039', $holder->user, [
                'action' => 'enact',
                'legislature_id' => $leg !== null ? (string) $leg->id : null,
                'budget_id' => $leg !== null ? $this->newest($leg, 'draft')?->id : null,
            ]),
            'bg.cast' => $this->cast($leg, $holder, (string) ($payload['value'] ?? '')),
            'bg.result' => $this->result($leg),
        };
    }

    /**
     * The chamber of the run: the act's chamber (an act names the run's subject, a chamber or a place),
     * the subject, else the first chamber where the person holds a seat.
     */
    private function legislature(array $payload, FlowHolder $holder): ?Legislature
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['legislature_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'legislature' ? ($subject['id'] ?? null) : null);
        // The public finance page names its place: the run's subject is then a place, and the
        // chamber is the serving chamber of that place.
        if (($subject['kind'] ?? null) === 'jurisdiction') {
            $id = $subject['id'] ?? null;
        }
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return Legislature::query()->find($id) ?? Legislature::ofPlace($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $mine = DB::table('legislature_members')->where('user_id', (string) $holder->userId())
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->orderBy('legislature_id')->value('legislature_id');

        return $mine !== null ? Legislature::query()->find((string) $mine) : null;
    }

    private function member(Legislature $leg, FlowHolder $holder): bool
    {
        return $holder->isPerson() && LegislatureMember::query()->where('legislature_id', $leg->id)
            ->where('user_id', (string) $holder->userId())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();
    }

    private function executive(Legislature $leg): ?object
    {
        return DB::table('executives')->where('jurisdiction_id', $leg->jurisdiction_id)->whereNull('deleted_at')
            ->whereNotIn('status', [Executive::STATUS_DISSOLVED, Executive::STATUS_REVERTED])->orderBy('created_at')->first();
    }

    /** The currency of the topmost place above the chamber's place (Art. V §5: the root issues). Bounded walk. */
    private function currency(?Legislature $leg): ?string
    {
        if ($leg === null) {
            return null;
        }
        $at = (string) $leg->jurisdiction_id;
        for ($i = 0; $i < 16; $i++) {
            $parent = DB::table('jurisdictions')->where('id', $at)->value('parent_id');
            if ($parent === null) {
                break;
            }
            $at = (string) $parent;
        }
        $id = DB::table('currencies')->where('jurisdiction_id', $at)->whereNull('deleted_at')->orderBy('created_at')->value('id');

        return $id !== null ? (string) $id : null;
    }

    private function chamber(?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($leg === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('bg_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('bg_chamber')];
        $place = DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('bg_place', ['place' => (string) $place]);
        }
        $lines[] = self::line('bg_serving', ['n' => LegislatureMember::query()->where('legislature_id', $leg->id)->current()->count()]);
        $member = $this->member($leg, $holder);
        $lines[] = self::line($member ? 'bg_you_member' : 'bg_you_not');
        $exec = $this->executive($leg) !== null;
        $lines[] = self::line($exec ? 'bg_exec' : 'bg_no_exec');
        $currency = $this->currency($leg);
        $lines[] = $currency !== null
            ? self::line('bg_currency', ['name' => (string) DB::table('currencies')->where('id', $currency)->value('name')])
            : self::line('bg_no_currency');
        $lines[] = self::line('bg_need');
        $may = $member && $exec && $currency !== null;
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($member ? 'not_now' : 'no_seat'), 'legislature_id' => (string) $leg->id, 'lines' => $lines];
    }

    /** The newest budget of the chamber, of one status when given. */
    private function newest(Legislature $leg, ?string $status = null): ?object
    {
        return DB::table('budgets')->where('legislature_id', $leg->id)->whereNull('deleted_at')
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** The newest enactment vote of a budget. */
    private function vote(object $budget): ?ChamberVote
    {
        $id = DB::table('chamber_vote_proposals')->where('proposal_kind', 'budget_enactment')
            ->where('legislature_id', $budget->legislature_id)->where('payload->budget_id', (string) $budget->id)
            ->orderByDesc('created_at')->orderByDesc('id')->value('vote_id');

        return $id !== null ? ChamberVote::query()->find((string) $id) : null;
    }

    private function cast(?Legislature $leg, FlowHolder $holder, string $value): array
    {
        $budget = $leg !== null ? $this->newest($leg) : null;
        $vote = $budget !== null ? $this->vote($budget) : null;
        if ($vote === null || $vote->status !== ChamberVote::STATUS_OPEN) {
            return ['form' => 'F-LEG-004', 'status' => 'refused', 'reason' => __('No vote on a budget of this chamber is open now.'), 'citation' => 'Art. II §9'];
        }

        return CivicFiling::file('F-LEG-004', $holder->user, ['vote_id' => (string) $vote->id, 'value' => $value]);
    }

    private function result(?Legislature $leg): array
    {
        $budget = $leg !== null ? $this->newest($leg) : null;
        if ($budget === null) {
            return ['status' => 'read', 'lines' => [self::line('bg_res_none')]];
        }
        $label = (string) $budget->fiscal_label;
        $total = \App\Support\ReaderLanguage::number((float) $budget->total, 2, false, true);
        $vote = $this->vote($budget);
        $t = $vote !== null
            ? DB::table('chamber_vote_tallies')->where('vote_id', $vote->id)->selectRaw('sum(yes) as yes, sum(no) as no, sum(required_yes) as need')->first()
            : null;
        $tally = ['yes' => (int) ($t->yes ?? 0), 'no' => (int) ($t->no ?? 0), 'need' => (int) ($t->need ?? 0)];
        if ($budget->status === 'enacted') {
            $n = DB::table('budget_lines')->where('budget_id', $budget->id)->whereNotNull('appropriation_id')->count();

            return ['status' => 'read', 'enacted' => true, 'lines' => [
                self::line('bg_res_enacted', ['label' => $label, 'total' => $total] + $tally),
                self::line('bg_res_lines', ['n' => $n]),
            ]];
        }
        if ($vote === null) {
            return ['status' => 'read', 'enacted' => false, 'lines' => [self::line('bg_res_draft', ['label' => $label, 'total' => $total])]];
        }

        return ['status' => 'read', 'enacted' => false, 'lines' => [self::line($vote->status === ChamberVote::STATUS_OPEN ? 'bg_res_open' : 'bg_res_failed',
            ['label' => $label, 'total' => $total] + $tally)]];
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
