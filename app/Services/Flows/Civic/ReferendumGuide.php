<?php

namespace App\Services\Flows\Civic;

use App\Models\BallotEnvelope;
use App\Models\Election;
use App\Models\ReferendumQuestion;
use App\Domain\Forms\Support\RaceFootprint;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF9: the read services of the flow `vote-referendum` (resources/flows/vote-referendum.json).
 * The vote itself is the form act F-IND-008 of the flow, with the choice sealed: it goes with the
 * act request only and the run never keeps it.
 *
 *   rf.question  (read) the question the run is about: the run's subject, else the person's first
 *                open question (scheduled, its election's vote open, the person an active resident
 *                of its place, no ballot of the person yet). Where it came from, what it needs to
 *                pass, whether the person may vote. Answers may_act and why not.
 *   rf.ballot    (read) the two answers of the ballot and the question id the screen keeps.
 *   rf.result    (read) whether the person's ballot is in the box, how many ballots are in, and
 *                how the count works: yes against the votes cast (yes plus no). A resident who
 *                does not vote is not counted (ruling 2026-12-19, `referendum-non-voter`). A question
 *                that is certified shows its result: the yes share, the yes votes it needed, and
 *                why it passed or failed (work row W-0873). In practice the result screen also
 *                shows the sample supermajority question that was certified in the sample town.
 *
 * "Resident" here is the election owner's rule (RaceFootprint::userAssociatedWith): an active
 * association with the question's place, which a resident of any place inside it holds
 * (ruling 2026-12-19, `referendum-residency-level`).
 */
final class ReferendumGuide
{
    public const KEYS = [
        'rf_none', 'gate_practice', 'rf_place', 'rf_text', 'rf_from_petition', 'rf_from_chamber', 'rf_need_majority',
        'rf_need_super', 'rf_open_until', 'rf_closed', 'rf_you_voted', 'rf_you_resident', 'rf_you_not_resident', 'rf_yes', 'rf_no',
        'rf_ballot_text', 'rf_in_box', 'rf_not_in_box', 'rf_count_ballots', 'rf_count_need', 'rf_count_absent', 'rf_count_pass',
        'rf_count_shield', 'rf_count_secret',
        // Work row W-0873: the result of a counted question, and why it passed or failed.
        'rf_out_other', 'rf_out_text', 'rf_out_count', 'rf_out_need_majority', 'rf_out_need_super', 'rf_out_passed', 'rf_out_failed',
        'rf_out_failed_super',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $q = $this->question($payload, $holder);

        return match ($id) {
            'rf.question' => $this->overview($q, $holder),
            'rf.ballot' => $this->ballot($q, $holder),
            'rf.result' => $this->result($q, $holder),
        };
    }

    /** The question of the run: its subject, else the person's first open question. */
    private function question(array $payload, FlowHolder $holder): ?ReferendumQuestion
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = ! isset($subject['kind']) || $subject['kind'] === 'referendum' ? ($subject['id'] ?? null) : null;
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return ReferendumQuestion::query()->find($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $uid = (string) $holder->userId();
        $id = DB::table('referendum_questions as q')->join('elections as e', 'e.id', '=', 'q.election_id')
            ->where('q.status', ReferendumQuestion::STATUS_SCHEDULED)->where('e.status', Election::STATUS_RANKED_OPEN)
            ->whereIn('q.jurisdiction_id', RaceFootprint::associationsOf($uid))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('ballot_envelopes as b')->whereColumn('b.referendum_question_id', 'q.id')
                ->where('b.user_id', $uid)->where('b.kind', BallotEnvelope::KIND_REFERENDUM))
            ->orderBy('q.created_at')->orderBy('q.id')->value('q.id');

        return $id !== null ? ReferendumQuestion::query()->find((string) $id) : null;
    }

    /** @return array{open: bool, resident: bool, voted: bool} */
    private function state(ReferendumQuestion $q, FlowHolder $holder): array
    {
        $election = $q->election_id !== null ? DB::table('elections')->where('id', $q->election_id)->first(['status', 'ranked_closes_at']) : null;
        $open = $q->status === ReferendumQuestion::STATUS_SCHEDULED && ($election->status ?? null) === Election::STATUS_RANKED_OPEN;
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $resident = $uid !== null && RaceFootprint::userAssociatedWith($uid, (string) $q->jurisdiction_id);
        $voted = $uid !== null && BallotEnvelope::query()->where('user_id', $uid)->where('kind', BallotEnvelope::KIND_REFERENDUM)
            ->where('referendum_question_id', $q->id)->exists();

        return ['open' => $open, 'resident' => $resident, 'voted' => $voted, 'closes' => $election->ranked_closes_at ?? null];
    }

    private function overview(?ReferendumQuestion $q, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-04']];
        if ($q === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('rf_none'), self::line('gate_practice')]];
        }
        $st = $this->state($q, $holder);
        $lines = [];
        $place = DB::table('jurisdictions')->where('id', $q->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('rf_place', ['place' => (string) $place]);
        }
        $lines[] = self::line('rf_text', ['text' => (string) $q->question]);
        $lines[] = self::line($q->origin === ReferendumQuestion::ORIGIN_PETITION ? 'rf_from_petition' : 'rf_from_chamber');
        $lines[] = self::line($q->threshold === ReferendumQuestion::THRESHOLD_SUPERMAJORITY ? 'rf_need_super' : 'rf_need_majority');
        $lines[] = $st['open'] && $st['closes'] !== null
            ? self::line('rf_open_until', ['date' => substr((string) $st['closes'], 0, 10)])
            : self::line('rf_closed');
        $lines[] = self::line($st['voted'] ? 'rf_you_voted' : ($st['resident'] ? 'rf_you_resident' : 'rf_you_not_resident'));
        $may = $st['open'] && $st['resident'] && ! $st['voted'];
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($st['voted'] ? 'voted' : (! $st['open'] ? 'closed' : 'not_resident')),
            'question_id' => (string) $q->id, 'lines' => $lines];
    }

    private function ballot(?ReferendumQuestion $q, FlowHolder $holder): array
    {
        if ($q === null) {
            return ['status' => 'read', 'open' => false, 'items' => [], 'lines' => [self::line('rf_none')]];
        }
        $st = $this->state($q, $holder);

        return ['status' => 'read', 'open' => $st['open'] && ! $st['voted'], 'question_id' => (string) $q->id,
            'items' => [
                ['id' => 'yes', 'name' => 'yes', 'line' => self::line('rf_yes')],
                ['id' => 'no', 'name' => 'no', 'line' => self::line('rf_no')],
            ],
            'lines' => [self::line('rf_ballot_text', ['text' => (string) $q->question])]];
    }

    private function result(?ReferendumQuestion $q, FlowHolder $holder): array
    {
        if ($q === null) {
            return ['status' => 'read', 'lines' => [self::line('rf_none')]];
        }
        $st = $this->state($q, $holder);
        $ballots = BallotEnvelope::query()->where('kind', BallotEnvelope::KIND_REFERENDUM)->where('referendum_question_id', $q->id)->count();

        $outcome = $this->outcome($q);
        $other = $this->otherOutcome($q);
        $lines = [
            self::line($st['voted'] ? 'rf_in_box' : 'rf_not_in_box'),
            self::line('rf_count_secret'),
            self::line('rf_count_ballots', ['n' => $ballots]),
            self::line('rf_count_need'),
            self::line($q->threshold === ReferendumQuestion::THRESHOLD_SUPERMAJORITY ? 'rf_need_super' : 'rf_need_majority'),
            self::line('rf_count_absent'),
            self::line('rf_count_pass'),
            self::line('rf_count_shield'),
        ];
        // The screen says the result and why: the question's own, then in practice the sample supermajority question.
        foreach ([$outcome, $other['other'] ?? null] as $o) {
            if ($o !== null) {
                array_push($lines, ...$o['lines']);
            }
        }

        return ['status' => 'read', 'voted' => $st['voted'], 'lines' => $lines, 'outcome' => $outcome] + $other;
    }

    /** Work row W-0873: in practice, the sample supermajority question that the sample town already certified. */
    private function otherOutcome(ReferendumQuestion $q): array
    {
        if (! \App\Services\Flows\Practice\Rehearsal::open()) {
            return [];
        }
        $other = ReferendumQuestion::query()->where('jurisdiction_id', (string) $q->jurisdiction_id)->where('id', '!=', (string) $q->id)
            ->whereIn('status', [ReferendumQuestion::STATUS_PASSED, ReferendumQuestion::STATUS_FAILED])->orderBy('created_at')->first();
        $out = $other !== null ? $this->outcome($other) : null;

        return $out === null ? [] : ['other' => ['lines' => array_merge([self::line('rf_out_other')], $out['lines'])] + $out];
    }

    /**
     * The result of a certified question: the count, the share of yes, the yes votes it needed of the
     * votes cast (the same two PROTECTED functions as the certification, ReferendumService::requiredOfVotesCast)
     * and why it passed or failed. Null while the question is not certified.
     *
     * @return array{passed: bool, threshold: string, yes: int, no: int, pct: int, required: int, cast: int, lines: list<array>}|null
     */
    private function outcome(ReferendumQuestion $q): ?array
    {
        if (! in_array($q->status, [ReferendumQuestion::STATUS_PASSED, ReferendumQuestion::STATUS_FAILED], true)) {
            return null;
        }
        $yes = (int) $q->yes_count;
        $no = (int) $q->no_count;
        $settings = app(\App\Services\SettingsResolver::class);
        $needs = \App\Services\ReferendumService::requiredOfVotesCast($yes, $no,
            $settings->resolveInt((string) $q->jurisdiction_id, 'supermajority_numerator', 2),
            $settings->resolveInt((string) $q->jurisdiction_id, 'supermajority_denominator', 3));
        $super = $q->threshold === ReferendumQuestion::THRESHOLD_SUPERMAJORITY;
        $required = $super ? $needs['supermajority'] : $needs['majority'];
        $passed = $q->status === ReferendumQuestion::STATUS_PASSED;
        $pct = $needs['cast'] > 0 ? (int) round($yes * 100 / $needs['cast']) : 0;
        $lines = [
            self::line('rf_out_text', ['text' => (string) $q->question]),
            self::line('rf_out_count', ['yes' => $yes, 'no' => $no, 'pct' => $pct]),
            self::line($super ? 'rf_out_need_super' : 'rf_out_need_majority', ['required' => $required, 'cast' => $needs['cast'], 'count' => $needs['cast']]),
            self::line($passed ? 'rf_out_passed' : ($super && $yes >= $needs['majority'] ? 'rf_out_failed_super' : 'rf_out_failed'),
                ['yes' => $yes, 'required' => $required, 'count' => $yes]),
        ];

        return ['passed' => $passed, 'threshold' => (string) $q->threshold, 'yes' => $yes, 'no' => $no, 'pct' => $pct,
            'required' => $required, 'cast' => $needs['cast'], 'lines' => $lines];
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
