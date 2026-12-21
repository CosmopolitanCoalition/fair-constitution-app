<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ConstitutionalChallenge;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\Law;
use App\Models\LegislatureMember;
use App\Models\RemedyRecommendation;
use App\Services\ChamberVoteService;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Judiciary\CaseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0886: the services of the flow `judge-challenge` (resources/flows/judge-challenge.json).
 * The judge's side of a challenge of a law (Art. IV §5). The court hears the challenge, a judge
 * records the finding (F-JDG-004) and the remedy with its two windows (F-JDG-005). The legislature
 * may amend the law or override the finding by a supermajority of all serving members (F-LEG-035)
 * inside the windows. When it does neither, the judiciary applies its own remedy to the law
 * (F-JDG-006, JudicialRemedyService): a new version of the law with the source judicial_remedy.
 * The earlier version stays in the record.
 *
 *   jc.docket   (read) the challenge of the run: the law, its text in force, the claim, the state,
 *               and whether the person sits on the court. Answers may_act and why not.
 *   jc.hear     files F-JDG-001: the court accepts the case of the challenge and names its panel.
 *               In practice the sample hearing and the sample deliberation then pass (CaseService,
 *               as the hearing order and the deliberation order move a real case).
 *   jc.finding  files F-JDG-004: a contradiction or none, the citation and the opinion.
 *   jc.remedy   files F-JDG-005: the corrected text, the reason, the days the legislature has to
 *               act and the days it has to override.
 *   jc.window   (read) the remedy, the two closing dates and the override vote of the legislature.
 *   jc.chamber  a practice move only: a sample member proposes the override (F-LEG-035) and every
 *               sample member votes no (F-LEG-004). The override fails. Refused outside a rehearsal.
 *   jc.apply    files F-JDG-006. In practice the clock of the request first stands one second after
 *               both windows (a practice run has no days to wait). A real act is refused by the
 *               engine until both windows have closed.
 *   jc.law      (read) every version of the law, in order, each with its source.
 *
 * The challenge of the run: the one the run names (subject challenge:<id>); in practice the sample
 * challenge of the practice world.
 */
final class JudgeChallengeGuide
{
    public const KEYS = [
        'jc_none', 'gate_practice', 'jc_court', 'jc_law', 'jc_text', 'jc_claim', 'jc_state', 'jc_st_under_review', 'jc_st_finding_issued',
        'jc_st_legislative_window_open', 'jc_st_closed', 'jc_st_dismissed', 'jc_st_overridden', 'jc_st_other', 'jc_you_judge', 'jc_you_not',
        'jc_w_none', 'jc_w_kind_modify', 'jc_w_kind_remove', 'jc_w_remedy_due', 'jc_w_veto_closes', 'jc_w_rule', 'jc_w_override_none',
        'jc_w_override_open', 'jc_w_override_failed', 'jc_w_override_adopted', 'jc_w_applied', 'jc_v_count', 'jc_v_version', 'jc_v_text',
        'jc_src_enactment', 'jc_src_judicial_remedy', 'jc_src_legislative_amendment', 'jc_src_other', 'jc_v_kept', 'jc_v_no_remedy',
    ];

    public const WHO = ['R-19', 'R-20'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $c = $this->challenge($payload);

        return match ($id) {
            'jc.docket' => $this->docket($c, $holder),
            'jc.hear' => $this->hear($c, $holder),
            'jc.finding' => CivicFiling::file('F-JDG-004', $holder->user, [
                'challenge_id' => $c?->id !== null ? (string) $c->id : null,
                'finds_contradiction' => ($payload['contradiction'] ?? null) === 'yes',
                'constitutional_citation' => mb_substr(trim((string) ($payload['citation'] ?? '')), 0, 200),
                'opinion_text' => mb_substr(trim((string) ($payload['opinion'] ?? '')), 0, 20000),
            ]),
            'jc.remedy' => CivicFiling::file('F-JDG-005', $holder->user, [
                'challenge_id' => $c?->id !== null ? (string) $c->id : null,
                'remedy_kind' => RemedyRecommendation::KIND_MODIFY,
                'recommended_text' => mb_substr(trim((string) ($payload['text'] ?? '')), 0, 20000),
                'rationale_text' => mb_substr(trim((string) ($payload['rationale'] ?? '')), 0, 10000),
                'remedy_timeframe_days' => (int) ($payload['remedy_days'] ?? 0),
                'veto_window_days' => (int) ($payload['veto_days'] ?? 0),
            ]),
            'jc.window' => $this->window($c),
            'jc.chamber' => $this->chamber($c, $holder),
            'jc.apply' => $this->apply($c, $holder),
            'jc.law' => $this->law($c),
        };
    }

    /** The challenge of the run. */
    private function challenge(array $payload): ?ConstitutionalChallenge
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['challenge_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'challenge' ? ($subject['id'] ?? null) : null);

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? ConstitutionalChallenge::query()->find($id) : null;
    }

    private function seated(?ConstitutionalChallenge $c, FlowHolder $holder): bool
    {
        return $c !== null && $holder->isPerson() && JudicialSeat::query()->where('judiciary_id', (string) $c->judiciary_id)
            ->where('user_id', (string) $holder->userId())->where('status', JudicialSeat::STATUS_SEATED)->whereNull('deleted_at')->exists();
    }

    private function docket(?ConstitutionalChallenge $c, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($c === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('jc_none'), self::line('gate_practice')]];
        }
        $law = Law::query()->find((string) $c->challenged_law_id);
        $lines = [self::line('jc_court', ['court' => (string) (DB::table('judiciaries')->where('id', (string) $c->judiciary_id)->value('court_name') ?? '')])];
        if ($law !== null) {
            $lines[] = self::line('jc_law', ['act' => (string) $law->act_number, 'title' => (string) $law->title]);
            $text = DB::table('law_versions')->where('law_id', (string) $law->id)->where('version_no', (int) $law->current_version_no)->value('text');
            $lines[] = self::line('jc_text', ['text' => mb_substr((string) $text, 0, 600)]);
        }
        $lines[] = self::line('jc_claim', ['text' => mb_substr((string) $c->claim_text, 0, 600)]);
        $lines[] = self::line('jc_state', [], ['state' => in_array('jc_st_'.$c->status, self::KEYS, true) ? 'jc_st_'.$c->status : 'jc_st_other']);
        $judge = $this->seated($c, $holder);
        $lines[] = self::line($judge ? 'jc_you_judge' : 'jc_you_not');
        if (! $judge) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $judge, 'offer_practice' => ! $judge, 'why' => $judge ? null : 'no_seat',
            'challenge_id' => (string) $c->id, 'state' => (string) $c->status, 'lines' => $lines];
    }

    /** The court accepts the case of the challenge. In practice the hearing and the deliberation pass. */
    private function hear(?ConstitutionalChallenge $c, FlowHolder $holder): array
    {
        $out = CivicFiling::file('F-JDG-001', $holder->user, ['case_id' => $c?->case_id !== null ? (string) $c->case_id : null,
            'court_severity' => CourtCase::SEVERITY_MODERATE]);
        if ($out['status'] === 'accepted' && Rehearsal::open()) {
            $cases = app(CaseService::class);
            $cases->advanceToHearing(CourtCase::query()->findOrFail((string) $c->case_id));
            $cases->enterDeliberation(CourtCase::query()->findOrFail((string) $c->case_id));
        }

        return $out;
    }

    private function recommendation(?ConstitutionalChallenge $c): ?RemedyRecommendation
    {
        return $c === null ? null : RemedyRecommendation::query()->where('challenge_id', (string) $c->id)->orderByDesc('created_at')->first();
    }

    private function overrideVote(ConstitutionalChallenge $c): ?ChamberVote
    {
        $proposal = ChamberVoteProposal::query()->where('proposal_kind', ChamberVoteProposal::KIND_JUDICIARY_OVERRIDE)
            ->where('payload->challenge_id', (string) $c->id)->orderByDesc('created_at')->first();

        return $proposal?->vote_id !== null ? ChamberVote::query()->find((string) $proposal->vote_id) : null;
    }

    private function window(?ConstitutionalChallenge $c): array
    {
        $r = $this->recommendation($c);
        if ($c === null || $r === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('jc_w_none')]];
        }
        $lines = [self::line($r->remedy_kind === RemedyRecommendation::KIND_REMOVE ? 'jc_w_kind_remove' : 'jc_w_kind_modify'),
            self::line('jc_w_remedy_due', ['date' => $r->remedy_due_at->toDateString(), 'days' => (int) $r->remedy_timeframe_days]),
            self::line('jc_w_veto_closes', ['date' => $r->veto_closes_at->toDateString(), 'days' => (int) $r->veto_window_days]),
            self::line('jc_w_rule')];
        $vote = $this->overrideVote($c);
        $override = 'none';
        if ($vote === null) {
            $lines[] = self::line('jc_w_override_none');
        } else {
            $yes = DB::table('vote_casts')->where('vote_id', $vote->id)->where('value', 'yes')->count();
            $args = ['yes' => $yes, 'serving' => (int) $vote->serving_snapshot,
                'required' => \App\Services\ConstitutionalValidator::supermajority((int) $vote->serving_snapshot)];
            $override = $vote->status === ChamberVote::STATUS_OPEN ? 'open' : ($vote->outcome === ChamberVote::OUTCOME_ADOPTED ? 'adopted' : 'failed');
            $lines[] = self::line('jc_w_override_'.$override, $args);
        }
        $applied = $c->resolution_path === ConstitutionalChallenge::PATH_JUDICIAL_REMEDY;
        if ($applied) {
            $lines[] = self::line('jc_w_applied');
        }
        $latest = $r->veto_closes_at->greaterThan($r->remedy_due_at) ? $r->veto_closes_at : $r->remedy_due_at;

        return ['status' => 'read', 'found' => true, 'override' => $override, 'applied' => $applied, 'state' => (string) $c->status,
            'remedy_due' => $r->remedy_due_at->toDateString(), 'veto_closes' => $r->veto_closes_at->toDateString(),
            'windows_closed' => now()->greaterThanOrEqualTo($latest), 'lines' => $lines];
    }

    /** The practice move of the sample legislature: it tries to override and fails. */
    private function chamber(?ConstitutionalChallenge $c, FlowHolder $holder): array
    {
        if (! Rehearsal::open()) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        if ($c === null) {
            return ['status' => 'refused', 'reason' => __('No finding waits for the sample chamber.')];
        }
        $r = CivicFiling::file('F-LEG-035', $holder->user, ['challenge_id' => (string) $c->id,
            'dissent_text' => 'Sample dissent. The sample member reads the act as a rule of order, not a limit on speech.']);
        if ($r['status'] !== 'accepted') {
            return $r;
        }
        $vote = $this->overrideVote($c);
        if ($vote === null) {
            return ['status' => 'refused', 'reason' => __('The override vote did not open.')];
        }
        $members = LegislatureMember::query()->where('legislature_id', (string) $vote->body_id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->orderBy('seat_no')->with('user')->get();
        foreach ($members as $m) {
            if ($m->user === null) {
                continue;
            }
            $cast = CivicFiling::file('F-LEG-004', $m->user, ['vote_id' => (string) $vote->id, 'value' => 'no']);
            if ($cast['status'] !== 'accepted') {
                return $cast;
            }
        }
        $vote->refresh();
        if ($vote->status === ChamberVote::STATUS_OPEN) {
            app(ChamberVoteService::class)->close($vote);
        }

        return ['status' => 'accepted', 'forms' => ['F-LEG-035', 'F-LEG-004'], 'votes' => $members->count(), 'outcome' => (string) $vote->fresh()->outcome];
    }

    /** F-JDG-006. In practice the request's clock first moves past both windows. */
    private function apply(?ConstitutionalChallenge $c, FlowHolder $holder): array
    {
        $payload = ['challenge_id' => $c?->id !== null ? (string) $c->id : null];
        $r = Rehearsal::open() ? $this->recommendation($c) : null;
        if ($r === null) {
            return CivicFiling::file('F-JDG-006', $holder->user, $payload);
        }
        $latest = $r->veto_closes_at->greaterThan($r->remedy_due_at) ? $r->veto_closes_at : $r->remedy_due_at;
        $was = Carbon::getTestNow();
        Carbon::setTestNow($latest->copy()->addSecond());
        try {
            return CivicFiling::file('F-JDG-006', $holder->user, $payload) + ['applied_on' => $latest->toDateString()];
        } finally {
            Carbon::setTestNow($was);
        }
    }

    /** Every version of the challenged law, oldest first. */
    private function law(?ConstitutionalChallenge $c): array
    {
        $law = $c === null ? null : Law::query()->find((string) $c->challenged_law_id);
        if ($law === null) {
            return ['status' => 'read', 'found' => false, 'versions' => [], 'lines' => [self::line('jc_none')]];
        }
        $rows = DB::table('law_versions')->where('law_id', (string) $law->id)->orderBy('version_no')->limit(20)->get(['version_no', 'source', 'text']);
        $lines = [self::line('jc_law', ['act' => (string) $law->act_number, 'title' => (string) $law->title]), self::line('jc_v_count', ['n' => $rows->count()])];
        $versions = [];
        foreach ($rows as $v) {
            $src = in_array('jc_src_'.$v->source, self::KEYS, true) ? 'jc_src_'.$v->source : 'jc_src_other';
            $lines[] = self::line('jc_v_version', ['n' => (int) $v->version_no], ['source' => $src]);
            $lines[] = self::line('jc_v_text', ['text' => mb_substr((string) $v->text, 0, 600)]);
            $versions[] = ['version_no' => (int) $v->version_no, 'source' => (string) $v->source, 'in_force' => (int) $v->version_no === (int) $law->current_version_no];
        }
        $remedied = $rows->contains(fn ($v) => $v->source === \App\Models\LawVersion::SOURCE_JUDICIAL_REMEDY);
        $lines[] = self::line($remedied ? 'jc_v_kept' : 'jc_v_no_remedy');

        return ['status' => 'read', 'found' => true, 'law_id' => (string) $law->id, 'law_status' => (string) $law->status,
            'current_version_no' => (int) $law->current_version_no, 'remedied' => $remedied, 'versions' => $versions, 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
