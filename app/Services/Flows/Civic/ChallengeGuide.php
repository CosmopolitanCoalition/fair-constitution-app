<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ConstitutionalChallenge;
use App\Models\CourtCase;
use App\Models\Judiciary;
use App\Models\Law;
use App\Models\LegislatureMember;
use App\Services\ChamberVoteService;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Judiciary\CaseService;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0874: the constitutional challenge path of the flow `file-case`
 * (resources/flows/file-case.json). A resident challenges a law in force (F-IND-016,
 * Handlers\ConstitutionalChallengeFiling, ConstitutionalChallengeService::file). The right is
 * absolute (Art. I, Art. IV §5.1): the engine's role gate asks for R-03 and nothing else.
 *
 *   ch.laws      (read) the laws in force of the court's place, as the items of the pick screen.
 *   ch.file      (act) files F-IND-016 against the picked law in the court's place, with the
 *                person's statement of the contradiction.
 *   ch.court     (read) the person's newest challenge: the court that hears it, the case the
 *                court opened, and its state.
 *   ch.finding   (read) the court's finding (F-JDG-004): a contradiction or none, and the opinion.
 *   ch.remedy    (read) the court's remedy (F-JDG-005): its kind, the legislature's window to act
 *                and the veto window.
 *   ch.override  (read) the legislature's override vote (F-LEG-035): the yes votes against the
 *                supermajority of all serving members, and what it did to the finding.
 *   ch.bench     (write; a scripted move of a practice world only) the sample court hears the
 *                challenge through the real forms and services: the case accepted with its panel
 *                (F-JDG-001), the hearing and deliberation (CaseService, as the hearing and
 *                deliberation orders move it), the finding (F-JDG-004) and the remedy (F-JDG-005).
 *   ch.overrule  (write; a scripted move of a practice world only) a sample member proposes the
 *                override (F-LEG-035), every sample member votes yes (F-LEG-004), and the vote
 *                closes (ChamberVoteService::close, as the closing time closes it).
 *
 * A real court and a real chamber act in their own time on their own pages: the two writing
 * moves refuse outside a rehearsal.
 */
final class ChallengeGuide
{
    /** Every catalogue key a line may carry. The tests hold each to the English catalogue. */
    public const KEYS = [
        'chg_law_item', 'chg_law_none', 'chg_law_version', 'chg_none', 'chg_court', 'chg_case', 'chg_parked', 'chg_status', 'chg_st_filed',
        'chg_st_under_review', 'chg_st_finding_issued', 'chg_st_legislative_window_open', 'chg_st_closed', 'chg_st_dismissed',
        'chg_st_overridden', 'chg_st_other', 'chg_f_none', 'chg_f_yes', 'chg_f_no', 'chg_f_opinion', 'chg_r_none', 'chg_r_modify', 'chg_r_remove',
        'chg_r_other', 'chg_r_windows', 'chg_o_none', 'chg_o_count', 'chg_o_adopted', 'chg_o_failed', 'chg_o_open',
    ];

    public const WHO = ['R-03'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'ch.laws' => $this->laws($this->court($payload)),
            'ch.file' => $this->file($holder, $this->court($payload), $payload),
            'ch.court' => $this->courtRead($this->mine($holder)),
            'ch.finding' => $this->finding($this->mine($holder)),
            'ch.remedy' => $this->remedy($this->mine($holder)),
            'ch.override' => $this->override($this->mine($holder)),
            'ch.bench' => $this->bench($holder),
            'ch.overrule' => $this->overrule($holder),
        };
    }

    /** The court of the run: the act's court, else the subject. */
    private function court(array $payload): ?Judiciary
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['judiciary_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'judiciary' ? ($subject['id'] ?? null) : null);

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? Judiciary::query()->find($id) : null;
    }

    private function laws(?Judiciary $court): array
    {
        if ($court === null) {
            return ['status' => 'read', 'items' => [], 'lines' => [self::line('chg_law_none')]];
        }
        $laws = Law::query()->where('jurisdiction_id', (string) $court->jurisdiction_id)->whereNull('deleted_at')
            ->whereIn('status', [Law::STATUS_IN_FORCE, Law::STATUS_AMENDED])->orderBy('act_number')->limit(50)
            ->get(['id', 'act_number', 'title', 'current_version_no']);
        if ($laws->isEmpty()) {
            return ['status' => 'read', 'items' => [], 'lines' => [self::line('chg_law_none')]];
        }

        return ['status' => 'read', 'lines' => [], 'items' => $laws->map(fn (Law $l) => [
            'id' => (string) $l->id, 'name' => (string) $l->title,
            'line' => self::line('chg_law_item', ['act' => (string) $l->act_number, 'title' => (string) $l->title]),
            'lines' => [self::line('chg_law_version', ['n' => (int) $l->current_version_no])],
        ])->values()->all()];
    }

    private function file(FlowHolder $holder, ?Judiciary $court, array $payload): array
    {
        return CivicFiling::file('F-IND-016', $holder->user, [
            'challenged_law_id' => is_string($payload['law_id'] ?? null) ? $payload['law_id'] : null,
            'jurisdiction_id' => $court !== null ? (string) $court->jurisdiction_id : null,
            'claim_text' => trim((string) ($payload['statement'] ?? '')),
            'claimed_basis' => ConstitutionalChallenge::BASIS_CONSTITUTION,
        ]);
    }

    /** The person's newest challenge. */
    private function mine(FlowHolder $holder): ?ConstitutionalChallenge
    {
        return $holder->isPerson() ? ConstitutionalChallenge::query()->where('filed_by_user_id', (string) $holder->userId())
            ->orderByDesc('filed_at')->orderByDesc('id')->first() : null;
    }

    private function courtRead(?ConstitutionalChallenge $c): array
    {
        if ($c === null) {
            return ['status' => 'read', 'lines' => [self::line('chg_none')]];
        }
        $court = Judiciary::query()->find((string) $c->judiciary_id);
        $lines = [self::line('chg_court', ['court' => (string) ($court->court_name ?? ''), 'act' => (string) Law::query()->whereKey($c->challenged_law_id)->value('act_number')])];
        $case = $c->case_id !== null ? CourtCase::query()->find((string) $c->case_id) : null;
        $lines[] = $case !== null ? self::line('chg_case', ['no' => (string) $case->docket_no]) : self::line('chg_parked');
        $lines[] = self::line('chg_status', [], ['state' => in_array('chg_st_'.$c->status, self::KEYS, true) ? 'chg_st_'.$c->status : 'chg_st_other']);
        $links = [];
        if (! Rehearsal::open() && $court !== null) {
            $links[] = ['key' => 'chg_link_court', 'href' => '/judiciaries/'.$court->id];
        }

        return ['status' => 'read', 'challenge_id' => (string) $c->id, 'court' => (string) ($court->court_name ?? ''),
            'judiciary_id' => (string) $c->judiciary_id, 'case_id' => $case?->id !== null ? (string) $case->id : null,
            'state' => (string) $c->status, 'lines' => $lines, 'links' => $links];
    }

    private function finding(?ConstitutionalChallenge $c): array
    {
        $f = $c === null ? null : DB::table('constitutional_findings')->where('challenge_id', $c->id)->orderByDesc('created_at')->first();
        if ($f === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('chg_f_none')]];
        }

        return ['status' => 'read', 'found' => true, 'contradiction' => (bool) $f->finds_contradiction, 'lines' => [
            self::line($f->finds_contradiction ? 'chg_f_yes' : 'chg_f_no'),
            self::line('chg_f_opinion', ['text' => (string) $f->opinion_text]),
        ]];
    }

    private function remedy(?ConstitutionalChallenge $c): array
    {
        $r = $c === null ? null : DB::table('remedy_recommendations')->where('challenge_id', $c->id)->orderByDesc('created_at')->first();
        if ($r === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('chg_r_none')]];
        }
        $kind = in_array($r->remedy_kind, ['modify', 'remove'], true) ? 'chg_r_'.$r->remedy_kind : 'chg_r_other';

        return ['status' => 'read', 'found' => true, 'kind' => (string) $r->remedy_kind, 'lines' => [
            self::line($kind),
            self::line('chg_r_windows', ['remedy' => (int) $r->remedy_timeframe_days, 'veto' => (int) $r->veto_window_days]),
        ]];
    }

    private function override(?ConstitutionalChallenge $c): array
    {
        $proposal = $c === null ? null : ChamberVoteProposal::query()->where('proposal_kind', ChamberVoteProposal::KIND_JUDICIARY_OVERRIDE)
            ->where('payload->challenge_id', (string) $c->id)->orderByDesc('created_at')->first();
        $vote = $proposal?->vote_id !== null ? ChamberVote::query()->find((string) $proposal->vote_id) : null;
        if ($vote === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('chg_o_none')]];
        }
        $yes = DB::table('vote_casts')->where('vote_id', $vote->id)->where('value', 'yes')->count();
        $serving = (int) $vote->serving_snapshot;
        $required = \App\Services\ConstitutionalValidator::supermajority($serving);
        $lines = [self::line('chg_o_count', ['yes' => $yes, 'serving' => $serving, 'required' => $required])];
        // The challenge closes on the override: its status is `overridden`, or `closed` with the override as its path
        // when the finding names its laws one row each (MultiLawFindings::closeIfDone).
        $fresh = $c->fresh();
        $overridden = $fresh->status === ConstitutionalChallenge::STATUS_OVERRIDDEN
            || $fresh->resolution_path === ConstitutionalChallenge::PATH_LEGISLATURE_OVERRIDE;
        $lines[] = self::line($vote->status === ChamberVote::STATUS_OPEN ? 'chg_o_open' : ($overridden ? 'chg_o_adopted' : 'chg_o_failed'));

        return ['status' => 'read', 'found' => true, 'yes' => $yes, 'serving' => $serving, 'required' => $required,
            'overridden' => $overridden, 'outcome' => (string) $vote->outcome, 'lines' => $lines];
    }

    /** The newest challenge of the sample world that waits for the court (a practice world holds one). */
    private function practiceChallenge(string $status): ?ConstitutionalChallenge
    {
        return ConstitutionalChallenge::query()->where('status', $status)->orderByDesc('filed_at')->first();
    }

    private function refusedOutside(): array
    {
        return ['status' => 'refused', 'reason' => 'A real court and a real chamber act on their own pages, in their own time.'];
    }

    private function bench(FlowHolder $holder): array
    {
        if (! Rehearsal::open()) {
            return $this->refusedOutside();
        }
        $c = $this->practiceChallenge(ConstitutionalChallenge::STATUS_UNDER_REVIEW);
        if ($c === null || $c->case_id === null) {
            return ['status' => 'refused', 'reason' => 'No challenge waits for the sample court.'];
        }
        $judge = $holder->user;
        $steps = [];
        $steps[] = CivicFiling::file('F-JDG-001', $judge, ['case_id' => (string) $c->case_id, 'court_severity' => CourtCase::SEVERITY_MODERATE]);
        if (end($steps)['status'] !== 'accepted') {
            return end($steps);
        }
        $cases = app(CaseService::class);
        $cases->advanceToHearing(CourtCase::query()->findOrFail((string) $c->case_id));
        $cases->enterDeliberation(CourtCase::query()->findOrFail((string) $c->case_id));
        foreach ([
            ['F-JDG-004', ['challenge_id' => (string) $c->id, 'finds_contradiction' => true, 'constitutional_citation' => 'Art. I',
                'opinion_text' => 'Sample opinion. A permit to speak in the town square limits the freedom of expression of Art. I. The act contradicts the Constitution.']],
            ['F-JDG-005', ['challenge_id' => (string) $c->id, 'remedy_kind' => 'modify',
                'recommended_text' => 'Sample corrected text. A resident may speak in the town square without a permit. It has no effect.',
                'rationale_text' => 'Sample reason. Removing the permit removes the contradiction.', 'remedy_timeframe_days' => 60, 'veto_window_days' => 30]],
        ] as [$form, $payload]) {
            $r = CivicFiling::file($form, $judge, $payload);
            if ($r['status'] !== 'accepted') {
                return $r;
            }
        }

        return ['status' => 'accepted', 'forms' => ['F-JDG-001', 'F-JDG-004', 'F-JDG-005']];
    }

    private function overrule(FlowHolder $holder): array
    {
        if (! Rehearsal::open()) {
            return $this->refusedOutside();
        }
        $c = $this->practiceChallenge(ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN);
        if ($c === null) {
            return ['status' => 'refused', 'reason' => 'No finding waits for the sample chamber.'];
        }
        $r = CivicFiling::file('F-LEG-035', $holder->user, ['challenge_id' => (string) $c->id,
            'dissent_text' => 'Sample dissent. The sample chamber reads the act as a rule of order, not a limit on speech.']);
        if ($r['status'] !== 'accepted') {
            return $r;
        }
        $proposal = ChamberVoteProposal::query()->where('proposal_kind', ChamberVoteProposal::KIND_JUDICIARY_OVERRIDE)
            ->where('payload->challenge_id', (string) $c->id)->orderByDesc('created_at')->firstOrFail();
        $vote = ChamberVote::query()->findOrFail((string) $proposal->vote_id);
        $members = LegislatureMember::query()->where('legislature_id', (string) $vote->body_id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->orderBy('seat_no')->with('user')->get();
        foreach ($members as $m) {
            if ($m->user === null) {
                continue;
            }
            $cast = CivicFiling::file('F-LEG-004', $m->user, ['vote_id' => (string) $vote->id, 'value' => 'yes']);
            if ($cast['status'] !== 'accepted') {
                return $cast;
            }
        }
        $vote->refresh();
        if ($vote->status === ChamberVote::STATUS_OPEN) {
            app(ChamberVoteService::class)->close($vote);
        }

        return ['status' => 'accepted', 'forms' => ['F-LEG-035', 'F-LEG-004'], 'votes' => $members->count()];
    }

    /** @return array{key: string, args: object, keys: object} */
    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
