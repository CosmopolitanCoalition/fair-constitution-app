<?php

namespace App\Services\Flows\Civic;

use App\Models\Appointment;
use App\Models\ChamberVote;
use App\Models\JudicialNomination;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\Flows\FlowHolder;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF14: the services of the flow `nominate-judge` (resources/flows/nominate-judge.json). The
 * seats of an appointed court are shared equally among the places directly below the court's place
 * (constituent nomination, Art. IV §2). Any serving member of the legislature of such a place may
 * propose a resident of the court's place for a vacant seat of that place (F-LEG-037,
 * JudicialNominationService::propose). A majority of ALL the members of that legislature authorizes
 * the nomination (vote type judicial_nominate). Then the legislature that created the court consents
 * by a majority of ALL its members (vote type bog_consent). Consent seats the judge for the judicial
 * appointment term (setting judicial_appointment_years, 10). Both votes are cast with F-LEG-004.
 *
 *   jn.court    (read) the court, the vacant seats of the person's place, the person's seat.
 *               Answers may_act and why not.
 *   jn.people   (read) residents of the court's place who hold no seat of this court.
 *   jn.propose  files F-LEG-037 for the first vacant seat of the place and the picked resident.
 *   jn.cast     files F-LEG-004 on the open vote: `which` authorize (the place's legislature) or
 *               consent (the creating legislature).
 *   jn.seated   (read) the newest nomination of the place's seats: the two votes, the seat and term.
 *
 * Work row W-0881: the committee path (ruling 2026-09-13). A court whose place has no places below
 * it takes its judges from a committee. The legislature that created the court names the committee by
 * a supermajority act (F-LEG-038). Any serving member of that committee proposes a person in the
 * committee (F-LEG-037); the committee authorizes by a supermajority (cast with F-LEG-005 in an open
 * meeting); the creating legislature then consents. The practice shows it on the sample town court.
 *
 *   jn.committee  (read) the committee-mode court, its vacant seats, the designated committee.
 *   jn.designate  files F-LEG-038: the creating legislature names its committee for the court.
 *   jn.cseated    (read) the newest nomination of the committee-mode court.
 *   jn.propose and jn.cast with `path` committee act on the committee-mode court. jn.cast takes
 *   `which` designate (the designation vote) and committee (the vote in the committee) as well.
 */
final class JudgeNominationGuide
{
    public const KEYS = [
        'jn_none', 'gate_practice', 'jn_court', 'jn_place', 'jn_yours', 'jn_vacant', 'jn_you_member', 'jn_you_not', 'jn_consent_by',
        'jn_term', 'jn_people_none', 'jn_people_some', 'jn_person', 'jn_nom_none', 'jn_nom_auth_open', 'jn_nom_auth_failed',
        'jn_nom_consent_open', 'jn_nom_seated', 'jn_nom_rejected',
        'jn_c_none', 'jn_c_court', 'jn_c_why', 'jn_c_vacant', 'jn_c_committee', 'jn_c_committee_none', 'jn_c_designation_open',
        'jn_c_you_on', 'jn_c_you_off', 'jn_c_rule', 'jn_c_nom_committee_open', 'jn_c_nom_committee_failed',
    ];

    /** The services and the path value that act on the committee-mode court of the run. */
    private const COMMITTEE = ['jn.committee', 'jn.designate', 'jn.cseated'];

    public const WHO = ['R-09'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $committee = in_array($id, self::COMMITTEE, true) || ($payload['path'] ?? null) === 'committee';
        [$court, $leg] = $committee ? $this->findCommitteeCourt($payload) : $this->find($payload, $holder);

        return match ($id) {
            'jn.committee' => $this->committeeCourt($court, $leg, $holder),
            'jn.designate' => $this->designate($court, $leg, $holder),
            'jn.cseated' => $this->seated($court, $leg),
            'jn.court' => $this->court($court, $leg, $holder),
            'jn.people' => $this->people($court),
            'jn.propose' => CivicFiling::file('F-LEG-037', $holder->user, [
                'judiciary_id' => $court !== null ? (string) $court->id : null,
                'legislature_id' => $leg !== null ? (string) $leg->id : null,
                'seat_id' => $court !== null && $leg !== null ? $this->vacantSeats($court, $leg)->first()?->id : null,
                'nominee_user_id' => $this->nominee($court, (string) ($payload['nominee'] ?? '')),
                'statement' => mb_substr(trim((string) ($payload['statement'] ?? '')), 0, 10000),
            ]),
            'jn.cast' => $this->cast($court, $leg, $holder, (string) ($payload['which'] ?? ''), (string) ($payload['value'] ?? '')),
            'jn.seated' => $this->seated($court, $leg),
        };
    }

    /**
     * The court and the nominating legislature of the run. The court: the act's court, else the
     * subject. The legislature: the act's, else the person's chamber in a place directly below the
     * court's place. With no court named, the first court above a chamber of the person that takes
     * nominations from that chamber's place.
     *
     * @return array{?Judiciary, ?Legislature}
     */
    private function find(array $payload, FlowHolder $holder): array
    {
        $subject = (array) ($payload['subject'] ?? []);
        $courtId = $payload['judiciary_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'judiciary' ? ($subject['id'] ?? null) : null);
        $court = is_string($courtId) && preg_match('/^[0-9a-f-]{36}$/i', $courtId) ? Judiciary::query()->find($courtId) : null;
        $legId = $payload['legislature_id'] ?? null;
        if (is_string($legId) && preg_match('/^[0-9a-f-]{36}$/i', $legId)) {
            return [$court, Legislature::query()->find($legId)];
        }
        if (! $holder->isPerson() || ($court === null && isset($subject['kind']))) {
            return [$court, null];
        }
        $mine = DB::table('legislature_members as m')->join('legislatures as l', 'l.id', '=', 'm.legislature_id')
            ->join('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
            ->where('m.user_id', (string) $holder->userId())->whereIn('m.status', LegislatureMember::CURRENT_STATUSES)->whereNull('m.deleted_at')
            ->whereIn('l.status', ['active', 'forming'])->orderBy('l.id')->limit(8)->get(['l.id', 'j.parent_id']);
        foreach ($mine as $row) {
            if ($row->parent_id === null) {
                continue;
            }
            $here = $court ?? Judiciary::query()->general()->where('jurisdiction_id', (string) $row->parent_id)->where('nomination_mode', Judiciary::NOMINATION_CONSTITUENT)
                ->whereIn('status', Judiciary::OPERATING_STATUSES)->whereNull('deleted_at')->orderBy('id')->first();
            if ($here !== null && (string) $here->jurisdiction_id === (string) $row->parent_id) {
                return [$here, Legislature::query()->find((string) $row->id)];
            }
        }

        return [$court, null];
    }

    /**
     * The committee-mode court of the run and the legislature that created it. The court: the act's
     * court, else the key committee_court of the subject (the practice world names it).
     *
     * @return array{?Judiciary, ?Legislature}
     */
    private function findCommitteeCourt(array $payload): array
    {
        $subject = (array) ($payload['subject'] ?? []);
        $courtId = $payload['judiciary_id'] ?? $subject['committee_court'] ?? null;
        $court = is_string($courtId) && preg_match('/^[0-9a-f-]{36}$/i', $courtId) ? Judiciary::query()->find($courtId) : null;
        if ($court === null || $court->nomination_mode !== Judiciary::NOMINATION_COMMITTEE || $court->source_legislature_id === null) {
            return [null, null];
        }

        return [$court, Legislature::query()->find((string) $court->source_legislature_id)];
    }

    /** The vacant seats of the court that the legislature nominates to: its place's seats, or the committee's seats of a committee-mode court. */
    private function vacantSeats(Judiciary $court, Legislature $leg): \Illuminate\Support\Collection
    {
        $q = JudicialSeat::query()->where('judiciary_id', $court->id)->where('status', JudicialSeat::STATUS_VACANT)->whereNull('deleted_at');
        if ($court->nomination_mode === Judiciary::NOMINATION_COMMITTEE) {
            return $q->where('seat_class', JudicialSeat::CLASS_COMMITTEE_NOMINATED)->orderBy('seat_number')->get();
        }

        return $q->where('seat_class', JudicialSeat::CLASS_CONSTITUENT_NOMINATED)
            ->where('nominating_jurisdiction_id', $leg->jurisdiction_id)->orderBy('seat_number')->get();
    }

    /** The committee the creating legislature named for the court, or null. */
    private function designated(Judiciary $court): ?object
    {
        return $court->judicial_committee_id === null ? null
            : DB::table('committees')->where('id', (string) $court->judicial_committee_id)->whereNull('deleted_at')->first(['id', 'name']);
    }

    /** The newest designation proposal of the court. */
    private function designation(Judiciary $court, Legislature $leg): ?object
    {
        return DB::table('chamber_vote_proposals')->where('proposal_kind', 'judicial_committee_designation')->where('legislature_id', $leg->id)
            ->where('payload->judiciary_id', (string) $court->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** The first committee of the legislature where the person holds a live seat; else its first committee. */
    private function committeeOf(Legislature $leg, FlowHolder $holder): ?object
    {
        $base = fn () => DB::table('committees as c')->where('c.legislature_id', $leg->id)->where('c.status', '!=', 'dissolved')->whereNull('c.deleted_at');
        $mine = ! $holder->isPerson() ? null : $base()->join('committee_seats as s', 's.committee_id', '=', 'c.id')
            ->join('legislature_members as m', 'm.id', '=', 's.member_id')->where('m.user_id', (string) $holder->userId())
            ->where('s.status', 'seated')->orderBy('c.name')->orderBy('c.id')->first(['c.id', 'c.name']);

        return $mine ?? $base()->orderBy('c.name')->orderBy('c.id')->first(['c.id', 'c.name']);
    }

    private function onCommittee(?object $committee, ?Legislature $leg, FlowHolder $holder): bool
    {
        return $committee !== null && $leg !== null && $holder->isPerson() && DB::table('committee_seats as s')
            ->join('legislature_members as m', 'm.id', '=', 's.member_id')->where('s.committee_id', (string) $committee->id)
            ->where('s.status', 'seated')->where('m.legislature_id', $leg->id)->where('m.user_id', (string) $holder->userId())
            ->whereIn('m.status', LegislatureMember::CURRENT_STATUSES)->exists();
    }

    /** jn.committee: the committee-mode court, its vacancy, the committee and the rule. */
    private function committeeCourt(?Judiciary $court, ?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($court === null || $leg === null) {
            return $base + ['found' => false, 'lines' => [self::line('jn_c_none')]];
        }
        $lines = [self::line('jn_c_court', ['court' => (string) $court->court_name]), self::line('jn_c_why'),
            self::line('jn_c_vacant', ['n' => $this->vacantSeats($court, $leg)->count()])];
        $committee = $this->designated($court);
        if ($committee !== null) {
            $lines[] = self::line('jn_c_committee', ['name' => (string) $committee->name]);
            $lines[] = self::line($this->onCommittee($committee, $leg, $holder) ? 'jn_c_you_on' : 'jn_c_you_off');
        } else {
            $open = $this->designation($court, $leg);
            $vote = $open !== null && $open->vote_id !== null ? ChamberVote::query()->find((string) $open->vote_id) : null;
            $lines[] = $vote !== null && $vote->status === ChamberVote::STATUS_OPEN
                ? self::line('jn_c_designation_open', $this->tally((string) $vote->id)) : self::line('jn_c_committee_none');
        }
        $lines[] = self::line('jn_c_rule');

        return $base + ['found' => true, 'judiciary_id' => (string) $court->id, 'designated' => $committee !== null, 'lines' => $lines];
    }

    /** jn.designate: F-LEG-038 for the committee of the creating legislature. */
    private function designate(?Judiciary $court, ?Legislature $leg, FlowHolder $holder): array
    {
        $committee = $leg !== null ? $this->committeeOf($leg, $holder) : null;

        return CivicFiling::file('F-LEG-038', $holder->user, [
            'judiciary_id' => $court !== null ? (string) $court->id : null,
            'legislature_id' => $leg !== null ? (string) $leg->id : null,
            'committee_id' => $committee !== null ? (string) $committee->id : null,
            'statement' => $court !== null && $committee !== null
                ? __('The committee ":name" nominates the judges of :court_name.', ['name' => $committee->name, 'court_name' => $court->court_name]) : '',
        ]);
    }

    private function member(?Legislature $leg, FlowHolder $holder): bool
    {
        return $leg !== null && $holder->isPerson() && LegislatureMember::query()->where('legislature_id', $leg->id)
            ->where('user_id', (string) $holder->userId())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();
    }

    private function court(?Judiciary $court, ?Legislature $leg, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($court === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'no_seat',
                'lines' => [self::line('jn_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('jn_court', ['court' => (string) $court->court_name])];
        $place = DB::table('jurisdictions')->where('id', $court->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('jn_place', ['place' => (string) $place]);
        }
        $vacant = 0;
        if ($leg !== null) {
            $lines[] = self::line('jn_yours', ['place' => (string) (DB::table('jurisdictions')->where('id', $leg->jurisdiction_id)->value('name') ?? ''),
                'n' => JudicialSeat::query()->where('judiciary_id', $court->id)->where('nominating_jurisdiction_id', $leg->jurisdiction_id)->whereNull('deleted_at')->count()]);
            $vacant = $this->vacantSeats($court, $leg)->count();
            $lines[] = self::line('jn_vacant', ['n' => $vacant]);
        }
        $member = $this->member($leg, $holder);
        $lines[] = self::line($member ? 'jn_you_member' : 'jn_you_not');
        $lines[] = self::line('jn_consent_by');
        $lines[] = self::line('jn_term', ['years' => app(SettingsResolver::class)->resolveInt((string) $court->jurisdiction_id, 'judicial_appointment_years', 10)]);
        $may = $member && $vacant > 0 && $court->nomination_mode === Judiciary::NOMINATION_CONSTITUENT;
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($member ? 'not_now' : 'no_seat'), 'judiciary_id' => (string) $court->id, 'lines' => $lines];
    }

    private function people(?Judiciary $court): array
    {
        if ($court === null) {
            return ['status' => 'read', 'items' => [], 'lines' => [self::line('jn_none')]];
        }
        $taken = DB::table('judicial_seats as s')->leftJoin('appointments as a', 'a.id', '=', 's.appointment_id')
            ->where('s.judiciary_id', $court->id)->whereNull('s.deleted_at')
            ->selectRaw('coalesce(s.user_id, a.nominee_user_id) as uid')->pluck('uid')->filter()->map(fn ($u) => (string) $u)->all();
        // A bounded read: the first 30 residents the index gives, sorted by name here.
        $items = DB::table('residency_confirmations as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.jurisdiction_id', $court->jurisdiction_id)->where('r.is_active', true)->whereNotIn('r.user_id', $taken)
            ->limit(30)->get(['r.id', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name),
                'line' => self::line('jn_person', ['name' => (string) ($r->display_name ?: $r->name)])])
            ->sortBy(fn ($i) => $i['name']."\0".$i['id'])->values()->all();

        return ['status' => 'read', 'items' => $items, 'lines' => [$items === [] ? self::line('jn_people_none') : self::line('jn_people_some', ['n' => count($items)])]];
    }

    /** The person behind a picked residency row of the court's place, or null. */
    private function nominee(?Judiciary $court, string $residency): ?string
    {
        if ($court === null || ! preg_match('/^[0-9a-f-]{36}$/i', $residency)) {
            return null;
        }
        $uid = DB::table('residency_confirmations')->where('id', $residency)->where('jurisdiction_id', $court->jurisdiction_id)->value('user_id');
        if ($uid === null && $court->nomination_mode === Judiciary::NOMINATION_COMMITTEE) {
            // The committee path of the practice keeps the person picked for the first court: the same
            // person, when the person also has an active association in this court's place.
            $other = DB::table('residency_confirmations')->where('id', $residency)->value('user_id');
            $uid = $other !== null && DB::table('residency_confirmations')->where('user_id', (string) $other)
                ->where('jurisdiction_id', $court->jurisdiction_id)->where('is_active', true)->exists() ? $other : null;
        }

        return $uid !== null ? (string) $uid : null;
    }

    /** The newest nomination proposal of this court filed in this legislature. */
    private function proposal(Judiciary $court, Legislature $leg): ?object
    {
        return DB::table('chamber_vote_proposals')->where('proposal_kind', 'judicial_nomination')->where('legislature_id', $leg->id)
            ->where('payload->judiciary_id', (string) $court->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** The nomination the proposal's adoption made, by its seat and nominee. */
    private function nomination(Judiciary $court, object $proposal): ?JudicialNomination
    {
        $p = json_decode((string) $proposal->payload, true) ?: [];

        return JudicialNomination::query()->where('judiciary_id', $court->id)->where('seat_id', (string) ($p['seat_id'] ?? ''))
            ->where('nominee_user_id', (string) ($p['nominee_user_id'] ?? ''))->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function cast(?Judiciary $court, ?Legislature $leg, FlowHolder $holder, string $which, string $value): array
    {
        $proposal = $court !== null && $leg !== null ? $this->proposal($court, $leg) : null;
        $voteId = null;
        $form = 'F-LEG-004';
        if ($which === 'designate') {
            $voteId = $court !== null && $leg !== null ? $this->designation($court, $leg)?->vote_id : null;
        } elseif ($proposal !== null && $which === 'committee') {
            // The vote in the designated committee is a committee vote (F-LEG-005).
            $voteId = $proposal->vote_id;
            $form = 'F-LEG-005';
        } elseif ($proposal !== null && $which === 'authorize') {
            $voteId = $proposal->vote_id;
        } elseif ($proposal !== null && $which === 'consent') {
            $nomination = $this->nomination($court, $proposal);
            $voteId = $nomination?->appointment_id !== null ? Appointment::query()->whereKey($nomination->appointment_id)->value('consent_vote_id') : null;
        }
        $vote = $voteId !== null ? ChamberVote::query()->find((string) $voteId) : null;
        if ($vote === null || $vote->status !== ChamberVote::STATUS_OPEN) {
            return ['form' => $form, 'status' => 'refused', 'reason' => __('No vote on this nomination is open now.'), 'citation' => 'Art. IV §2'];
        }

        return CivicFiling::file($form, $holder->user, ['vote_id' => (string) $vote->id, 'value' => $value]);
    }

    private function tally(?string $voteId): array
    {
        $t = $voteId !== null
            ? DB::table('chamber_vote_tallies')->where('vote_id', $voteId)->selectRaw('sum(yes) as yes, sum(no) as no, sum(required_yes) as need')->first()
            : null;

        return ['yes' => (int) ($t->yes ?? 0), 'no' => (int) ($t->no ?? 0), 'need' => (int) ($t->need ?? 0)];
    }

    private function seated(?Judiciary $court, ?Legislature $leg): array
    {
        $proposal = $court !== null && $leg !== null ? $this->proposal($court, $leg) : null;
        if ($proposal === null) {
            return ['status' => 'read', 'lines' => [self::line('jn_nom_none')]];
        }
        $p = json_decode((string) $proposal->payload, true) ?: [];
        $name = (string) (DB::table('users')->where('id', (string) ($p['nominee_user_id'] ?? ''))->selectRaw('coalesce(display_name, name) as n')->value('n') ?? '');
        $auth = ChamberVote::query()->find((string) $proposal->vote_id);
        $inCommittee = ($p['mode'] ?? null) === Judiciary::NOMINATION_COMMITTEE;
        if ($auth === null || $auth->status === ChamberVote::STATUS_OPEN) {
            return ['status' => 'read', 'seated' => false, 'authorization' => 'open', 'vote_id' => (string) $proposal->vote_id,
                'lines' => [self::line($inCommittee ? 'jn_c_nom_committee_open' : 'jn_nom_auth_open', ['name' => $name] + $this->tally($proposal->vote_id))]];
        }
        if ($auth->outcome !== ChamberVote::OUTCOME_ADOPTED) {
            return ['status' => 'read', 'seated' => false, 'authorization' => 'failed',
                'lines' => [self::line($inCommittee ? 'jn_c_nom_committee_failed' : 'jn_nom_auth_failed', ['name' => $name] + $this->tally($proposal->vote_id))]];
        }
        $nomination = $this->nomination($court, $proposal);
        $a = $nomination?->appointment_id !== null ? Appointment::query()->find($nomination->appointment_id) : null;
        if ($a === null) {
            return ['status' => 'read', 'seated' => false, 'lines' => [self::line('jn_nom_auth_open', ['name' => $name] + $this->tally($proposal->vote_id))]];
        }
        $tally = $this->tally($a->consent_vote_id);
        if ($a->status === Appointment::STATUS_SEATED && $a->term_id !== null) {
            $ends = DB::table('terms')->where('id', $a->term_id)->value('ends_on');

            return ['status' => 'read', 'seated' => true, 'lines' => [self::line('jn_nom_seated', ['name' => $name, 'date' => substr((string) $ends, 0, 10)] + $tally)]];
        }

        return ['status' => 'read', 'seated' => false, 'lines' => [self::line($a->status === Appointment::STATUS_NOMINATED ? 'jn_nom_consent_open' : 'jn_nom_rejected',
            ['name' => $name] + $tally)]];
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
