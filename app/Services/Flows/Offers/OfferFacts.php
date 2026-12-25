<?php

namespace App\Services\Flows\Offers;

use App\Models\CaseParty;
use App\Models\Election;
use App\Models\LegislatureMember;
use App\Models\Petition;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF8: the facts an offer rule reads (OfferRules). Every fact is a read of the person's own rows:
 * the roles the RoleService derives, the work open to the person now, and the tools the person has
 * not used yet. Nothing here writes. Nothing here reads another person's rows for that person.
 *
 * Each read answers once per object (one request): the offers, the badge count and the spoken list
 * ask the same facts. A table that is not on this box answers "no fact", so a box that has not run
 * a database update offers nothing for it.
 */
final class OfferFacts
{
    private const CLAIM_GONE = ['superseded', 'lapsed'];

    /**
     * The roles that have no place, each with its reason. Every other role RoleService derives has
     * a case in readRole(), which names the place where the person holds it. OfferRolePlaceTest
     * fails for a role that is in neither.
     */
    public const NO_PLACE = [
        'R-01' => 'An account. A person holds it on the box, not in a place or a body.',
    ];

    /** @var array<string, mixed> */
    private array $memo = [];

    /** @var array<string, bool> */
    private static array $tables = [];

    public function __construct(private readonly RoleService $roles) {}

    /** @return list<string> the role ids the person holds now (derived, never stored) */
    public function roles(User $user): array
    {
        return $this->memo['roles:'.$user->getKey()] ??= array_values(array_filter(
            $this->roles->rolesFor($user), fn ($r) => is_string($r) && preg_match(OfferRules::ROLE, $r)));
    }

    /**
     * Where the person holds a role and since when, when the role's own row says so.
     *
     * @return array{place: ?string, since: ?string}
     */
    public function roleDetail(string $uid, string $role): array
    {
        return $this->memo['role:'.$uid.':'.$role] ??= $this->safe(fn () => $this->readRole($uid, $role), ['place' => null, 'since' => null]);
    }

    /**
     * The person's open work of one kind, newest first, or null.
     *
     * @return array{subject: string, place: ?string, since: ?string}|null
     */
    public function work(string $uid, string $kind): ?array
    {
        $key = 'work:'.$uid.':'.$kind;
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $this->safe(fn () => match ($kind) {
                'open-vote' => $this->openVote($uid),
                'committee-meeting' => $this->committeeMeeting($uid),
                'petition' => $this->petition($uid),
                'open-election' => $this->election($uid, [Election::STATUS_APPROVAL_OPEN, Election::STATUS_RANKED_OPEN], false),
                'candidacy-open' => $this->election($uid, [Election::STATUS_APPROVAL_OPEN], true),
                'appealable-case' => $this->appealableCase($uid),
                'jury-vote' => $this->juryVote($uid),
                default => null,
            }, null);
        }

        return $this->memo[$key];
    }

    /** True when the person has not used the tool yet. A tool whose table is not on this box: false. */
    public function isEmpty(string $uid, string $tool): bool
    {
        return $this->memo['empty:'.$uid.':'.$tool] ??= $this->safe(fn () => match ($tool) {
            // W-1109: no task list of their own.
            'task_list' => self::has('task_projects') && ! DB::table('task_projects')->where('user_id', $uid)->exists(),
            // W-1113: no assistant with a name of their own. A saved chat has none.
            'assistant' => self::has('assistants') && ! DB::table('assistants')->where('owner_kind', 'person')->where('owner_id', $uid)->whereNotNull('name')->exists(),
            'task' => self::has('personal_tasks') && ! DB::table('personal_tasks')->where('user_id', $uid)->whereNull('deleted_at')->exists(),
            'calendar' => self::has('personal_events') && ! DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->exists(),
            'routine' => self::has('routines') && ! DB::table('routines')->where('user_id', $uid)->whereNull('deleted_at')->exists(),
            'screen' => self::has('device_pairings') && ! DB::table('device_pairings')->where('user_id', $uid)->whereIn('status', ['approved', 'paired'])->exists(),
            'household' => $this->householdEmpty($uid),
            'residency' => self::has('residency_claims') && ! DB::table('residency_claims')->where('user_id', $uid)->whereNull('deleted_at')
                ->whereNotIn('status', self::CLAIM_GONE)->exists()
                && ! DB::table('residency_confirmations')->where('user_id', $uid)->where('is_active', true)->exists(),
            'box-people', 'backup', 'map-data', 'box-link', 'mesh-down', 'account', 'voice' => \App\Services\Flows\Box\BoxOffers::empty($uid, $tool),
            default => false,
        }, false);
    }

    /** Forgets what this object read. Tests that change rows between two reads call it. */
    public function forget(): void
    {
        $this->memo = [];
        $this->roles->flush();
    }

    public static function has(string $table): bool
    {
        try {
            // Only a yes is kept, and only on a box. A test run makes and drops tables in one process, so it reads each time.
            if (app()->runningUnitTests()) {
                return Schema::hasTable($table);
            }

            return (self::$tables[$table] ?? false) ?: (self::$tables[$table] = Schema::hasTable($table));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Forgets the table checks. Tests that make or drop a table call it. */
    public static function reset(): void
    {
        self::$tables = [];
    }

    // ------------------------------------------------------------------ the reads

    /** @return array{place: ?string, since: ?string} */
    private function readRole(string $uid, string $role): array
    {
        if (isset(self::NO_PLACE[$role])) {
            return ['place' => null, 'since' => null];
        }
        $current = LegislatureMember::CURRENT_STATUSES;
        $row = match ($role) {
            'R-03', 'R-04', 'R-05' => DB::table('residency_confirmations as r')->join('jurisdictions as j', 'j.id', '=', 'r.jurisdiction_id')
                ->where('r.user_id', $uid)->where('r.is_active', true)->orderBy('r.depth')->orderByDesc('r.confirmed_at')
                ->first(['j.name as place', 'r.confirmed_at as since']),
            'R-09' => DB::table('legislature_members as m')->join('legislatures as l', 'l.id', '=', 'm.legislature_id')
                ->join('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
                ->where('m.user_id', $uid)->whereIn('m.status', $current)->whereNull('m.deleted_at')->whereNull('l.deleted_at')
                ->orderByDesc('m.seated_at')->first(['j.name as place', 'm.seated_at as since']),
            'R-10' => DB::table('legislatures as l')->join('legislature_members as m', 'm.id', '=', 'l.speaker_id')
                ->join('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
                ->where('m.user_id', $uid)->whereIn('m.status', $current)->whereNull('m.deleted_at')->whereNull('l.deleted_at')
                ->first(['j.name as place']),
            'R-11' => DB::table('committee_seats as s')->join('committees as c', 'c.id', '=', 's.committee_id')
                ->join('legislature_members as m', 'm.id', '=', 's.member_id')
                ->where('m.user_id', $uid)->whereIn('m.status', $current)->whereNull('m.deleted_at')
                ->where('s.status', 'seated')->where('c.status', '!=', 'dissolved')->whereNull('c.deleted_at')
                ->orderByDesc('s.seated_at')->first(['c.name as place', 's.seated_at as since']),
            'R-12', 'R-13' => DB::table('committees as c')->join('legislature_members as m', 'm.id', '=', $role === 'R-12' ? 'c.chair_member_id' : 'c.alternate_member_id')
                ->where('m.user_id', $uid)->whereIn('m.status', $current)->whereNull('m.deleted_at')
                ->where('c.status', '!=', 'dissolved')->whereNull('c.deleted_at')->first(['c.name as place']),
            'R-08' => DB::table('election_board_members as m')->join('election_boards as b', 'b.id', '=', 'm.election_board_id')
                ->join('jurisdictions as j', 'j.id', '=', 'b.jurisdiction_id')
                ->where('m.user_id', $uid)->where('m.status', 'seated')->whereNull('m.deleted_at')
                ->where('b.status', 'active')->whereNull('b.deleted_at')
                ->orderByDesc('m.term_starts_on')->first(['j.name as place', 'm.term_starts_on as since']),
            'R-14', 'R-15', 'R-16' => DB::table('executive_members as m')->join('executives as e', 'e.id', '=', 'm.executive_id')
                ->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
                ->where('m.user_id', $uid)->where('m.role', 'principal')->where('m.status', 'seated')->whereNull('m.deleted_at')
                ->whereIn('e.status', ['delegated', 'elected'])->whereNull('e.deleted_at')
                ->orderByDesc('m.joined_at')->first(['j.name as place', 'm.joined_at as since']),
            'R-19', 'R-20' => DB::table('judicial_seats as s')->join('judiciaries as ju', 'ju.id', '=', 's.judiciary_id')
                ->where('s.user_id', $uid)->where('s.status', 'seated')->whereNull('s.deleted_at')
                ->where('ju.type', $role === 'R-19' ? 'appointed' : 'elected')->whereNull('ju.deleted_at')
                ->orderByDesc('s.term_starts_on')->first(['ju.court_name as place', 's.term_starts_on as since']),
            'R-21' => DB::table('advocates as a')->join('judiciaries as ju', 'ju.id', '=', 'a.judiciary_id')
                ->where('a.user_id', $uid)->where('a.status', 'registered')->whereNull('a.deleted_at')->whereNull('ju.deleted_at')
                ->orderByDesc('a.registered_at')->first(['ju.court_name as place', 'a.registered_at as since']),
            'R-22' => DB::table('jury_members as m')->join('juries as ju', 'ju.id', '=', 'm.jury_id')
                ->leftJoin('cases as ca', 'ca.id', '=', 'ju.case_id')->leftJoin('judiciaries as co', 'co.id', '=', 'ca.judiciary_id')
                ->where('m.user_id', $uid)->whereIn('m.screening_status', ['summoned', 'screening', 'cleared', 'empaneled'])
                ->whereNull('m.deleted_at')->whereNull('ju.deleted_at')->orderByDesc('m.created_at')
                ->first(['co.court_name as place', 'm.created_at as since']),
            'R-26', 'R-27', 'R-28' => $this->boardSeat($uid, $role),
            // The roles below had no case before lane xf-gaps. Each read follows the fact RoleService derives the role from.
            'R-02' => DB::table('residency_claims as c')->join('jurisdictions as j', 'j.id', '=', 'c.jurisdiction_id')
                ->where('c.user_id', $uid)->where('c.status', 'active')->whereNull('c.deleted_at')
                ->orderByDesc('c.verified_at')->first(['j.name as place', 'c.verified_at as since']),
            'R-06', 'R-07' => DB::table('candidacies as c')->join('elections as e', 'e.id', '=', 'c.election_id')
                ->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
                ->where('c.user_id', $uid)->whereIn('c.status', RoleService::STANDING_CANDIDACY_STATUSES)->whereNull('c.deleted_at')
                ->whereNotIn('e.status', RoleService::CLOSED_ELECTION_STATUSES)->whereNull('e.deleted_at')
                ->when($role === 'R-07', fn ($q) => $q->whereExists(fn ($x) => $x->from('endorsements as en')
                    ->whereColumn('en.candidate_id', 'c.id')->where('en.endorser_type', 'organization')
                    ->where('en.is_active', true)->whereNull('en.withdrawn_at')))
                ->orderByDesc('c.created_at')->first(['j.name as place', 'c.created_at as since']),
            'R-17' => DB::table('executive_members as m')->join('executives as e', 'e.id', '=', 'm.executive_id')
                ->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
                ->where('m.user_id', $uid)->where('m.role', 'advisor')->where('m.status', 'seated')->whereNull('m.deleted_at')
                ->where('e.status', '!=', 'dissolved')->whereNull('e.deleted_at')
                ->orderByDesc('m.joined_at')->first(['j.name as place', 'm.joined_at as since']),
            // A seat on the board of a department: the place is the department (governor and worker seats both).
            'R-18' => DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')
                ->join('departments as d', 'd.id', '=', 'b.boardable_id')
                ->where('s.holder_user_id', $uid)->where('s.status', 'seated')->whereNull('s.deleted_at')
                ->where('b.boardable_type', 'departments')->where('b.status', '!=', 'dissolved')->whereNull('b.deleted_at')
                ->whereNull('d.deleted_at')->orderByDesc('s.created_at')->first(['d.name as place', 's.created_at as since']),
            'R-23' => DB::table('organizations')->where('agent_user_id', $uid)->where('is_active', true)->whereNull('deleted_at')
                ->orderBy('name')->first(['name as place']),
            'R-24' => DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                ->where('m.user_id', $uid)->where('m.status', 'active')->whereNull('m.deleted_at')
                ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')
                ->orderByDesc('m.accepted_at')->first(['o.name as place', 'm.accepted_at as since'])
                // Holding shares is membership (operator ruling 2026-12-19, rubric shareholder-board-race).
                ?? DB::table('org_ownership_stakes as s')->join('organizations as o', 'o.id', '=', 's.organization_id')
                    ->where('s.holder_type', 'users')->where('s.holder_id', $uid)->whereNull('s.ended_at')
                    ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')
                    ->orderByDesc('s.as_of')->first(['o.name as place', 's.as_of as since']),
            // A worker of an organization or of a department: the employer is the place.
            'R-25' => DB::table('org_workers as w')
                ->leftJoin('organizations as o', fn ($j) => $j->on('o.id', '=', 'w.employer_id')->where('w.employer_type', 'organizations'))
                ->leftJoin('departments as d', fn ($j) => $j->on('d.id', '=', 'w.employer_id')->where('w.employer_type', 'departments'))
                ->where('w.user_id', $uid)->where('w.status', 'active')->whereNull('w.deleted_at')
                ->orderByDesc('w.started_at')->first([DB::raw('coalesce(o.name, d.name) as place'), 'w.started_at as since']),
            // Staff of an administrative office: the office belongs to a legislature, so the place is that legislature's place.
            'R-29' => DB::table('appointments as a')->join('admin_offices as o', 'o.id', '=', 'a.appointable_id')
                ->join('terms as t', 't.id', '=', 'a.term_id')->join('legislatures as l', 'l.id', '=', 'o.legislature_id')
                ->join('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
                ->where('a.appointable_type', 'admin_offices')->where('a.nominee_user_id', $uid)->where('a.status', 'seated')->whereNull('a.deleted_at')
                ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')->where('t.status', 'active')->whereNull('t.deleted_at')
                ->first(['j.name as place']),
            'R-30' => DB::table('appointments as a')->join('terms as t', 't.id', '=', 'a.term_id')
                ->join('departments as d', 'd.id', '=', 'a.appointable_id')
                ->where('a.appointable_type', 'departments')->where('a.nominee_user_id', $uid)->where('a.status', 'seated')->whereNull('a.deleted_at')
                ->where('t.office_kind', 'civil_officer')->where('t.status', 'active')->whereNull('t.deleted_at')
                ->first(['d.name as place']),
            'R-31' => DB::table('org_staff_grants as g')->join('organizations as o', 'o.id', '=', 'g.organization_id')
                ->where('g.grantee_user_id', $uid)->where('g.status', 'active')->whereNull('g.deleted_at')
                ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')
                ->orderByDesc('g.granted_at')->first(['o.name as place', 'g.granted_at as since']),
            // No default arm. A role id with no case here and no line in NO_PLACE is a fault (OfferRolePlaceTest).
        };

        return ['place' => self::text($row->place ?? null), 'since' => self::text($row->since ?? null)];
    }

    private function boardSeat(string $uid, string $role): ?object
    {
        $q = DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')
            ->leftJoin('organizations as o', fn ($j) => $j->on('o.id', '=', 'b.boardable_id')->where('b.boardable_type', 'like', '%rganization%'))
            ->where('s.holder_user_id', $uid)->where('s.status', 'seated')->whereNull('s.deleted_at')
            ->where('b.status', '!=', 'dissolved')->whereNull('b.deleted_at');
        match ($role) {
            'R-26' => $q->where('s.seat_class', 'owner_elected'),
            'R-27' => $q->where('s.seat_class', 'worker_elected'),
            default => $q->where('s.is_chair', true),
        };

        // The chair of a department board (R-28 covers any class): the place is the department.
        if ($role === 'R-28' && self::has('departments')) {
            $q->leftJoin('departments as dp', fn ($j) => $j->on('dp.id', '=', 'b.boardable_id')->where('b.boardable_type', 'departments'));

            return $q->first([DB::raw('coalesce(o.name, dp.name) as place')]);
        }

        return $q->first(['o.name as place']);
    }

    /** @return list<string> the places the person lives in now (active residency confirmations) */
    private function places(string $uid): array
    {
        return $this->memo['places:'.$uid] ??= DB::table('residency_confirmations')->where('user_id', $uid)->where('is_active', true)
            ->limit(100)->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->all();
    }

    private function openVote(string $uid): ?array
    {
        $v = DB::table('chamber_votes as v')
            ->join('legislature_members as m', 'm.legislature_id', '=', 'v.legislature_id')
            ->leftJoin('legislatures as l', 'l.id', '=', 'v.legislature_id')
            ->leftJoin('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
            ->where('m.user_id', $uid)->whereIn('m.status', LegislatureMember::CURRENT_STATUSES)->whereNull('m.deleted_at')
            ->where('v.body_type', 'legislature')->where('v.status', 'open')
            ->whereNotExists(fn ($q) => $q->from('vote_casts as c')->whereColumn('c.vote_id', 'v.id')->whereColumn('c.member_id', 'm.id'))
            ->orderByDesc('v.opened_at')->first(['v.id', 'j.name as place', 'v.opened_at as since']);

        return $v === null ? null : ['subject' => 'vote:'.strtolower((string) $v->id), 'place' => self::text($v->place), 'since' => self::text($v->since)];
    }

    private function committeeMeeting(string $uid): ?array
    {
        $m = DB::table('committee_meetings as cm')->join('committees as c', 'c.id', '=', 'cm.committee_id')
            ->join('legislature_members as m', fn ($j) => $j->on('m.id', '=', 'c.chair_member_id')->orOn('m.id', '=', 'c.alternate_member_id'))
            ->where('m.user_id', $uid)->whereIn('m.status', LegislatureMember::CURRENT_STATUSES)->whereNull('m.deleted_at')
            ->where('c.status', '!=', 'dissolved')->whereNull('c.deleted_at')
            ->whereIn('cm.status', ['scheduled', 'open'])
            ->orderBy('cm.scheduled_for')->first(['c.id', 'c.name as place', 'cm.scheduled_for as since']);

        return $m === null ? null : ['subject' => 'committee:'.strtolower((string) $m->id), 'place' => self::text($m->place), 'since' => self::text($m->since)];
    }

    private function petition(string $uid): ?array
    {
        $places = $this->places($uid);
        if ($places === []) {
            return null;
        }
        $p = DB::table('petitions as p')->join('jurisdictions as j', 'j.id', '=', 'p.jurisdiction_id')
            ->whereIn('p.jurisdiction_id', $places)->whereIn('p.status', Petition::SIGNABLE_STATUSES)->whereNull('p.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('petition_signatures as s')->whereColumn('s.petition_id', 'p.id')
                ->where('s.user_id', $uid)->whereNull('s.revoked_at'))
            ->orderByDesc('p.created_at')->first(['p.id', 'j.name as place', 'p.created_at as since']);

        return $p === null ? null : ['subject' => 'petition:'.strtolower((string) $p->id), 'place' => self::text($p->place), 'since' => self::text($p->since)];
    }

    private function election(string $uid, array $statuses, bool $notStanding): ?array
    {
        $places = $this->places($uid);
        if ($places === []) {
            return null;
        }
        $q = DB::table('elections as e')->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
            ->whereIn('e.jurisdiction_id', $places)->whereIn('e.status', $statuses)->whereNull('e.deleted_at')
            ->whereNotIn('e.kind', [Election::KIND_ORG_BOARD_OWNER, Election::KIND_ORG_BOARD_WORKER]);
        if ($notStanding) {
            $q->whereNotExists(fn ($c) => $c->from('candidacies as c')->whereColumn('c.election_id', 'e.id')
                ->where('c.user_id', $uid)->whereNull('c.deleted_at'));
        }
        $e = $q->orderByDesc('e.updated_at')->first(['e.id', 'j.name as place', 'e.updated_at as since']);

        return $e === null ? null : ['subject' => '', 'place' => self::text($e->place), 'since' => self::text($e->since)];
    }

    /**
     * Work row W-0971: a case in deliberation where the person holds a seat as a juror (seated, not an
     * alternate). Reads the person's own jury rows by their index. It says nothing of a vote.
     */
    private function juryVote(string $uid): ?array
    {
        $c = DB::table('jury_members as m')->join('juries as y', 'y.id', '=', 'm.jury_id')->join('cases as c', 'c.id', '=', 'y.case_id')
            ->leftJoin('judiciaries as ju', 'ju.id', '=', 'c.judiciary_id')
            ->where('m.user_id', $uid)->where('m.seat_kind', \App\Models\JuryMember::SEAT_JUROR)
            ->where('m.screening_status', \App\Models\JuryMember::SCREENING_EMPANELED)->whereNull('m.deleted_at')->whereNull('y.deleted_at')
            ->where('c.status', \App\Models\CourtCase::STATUS_DELIBERATION)->whereNull('c.deleted_at')
            ->orderByDesc('c.updated_at')->first(['c.id', 'ju.court_name as place', 'c.updated_at as since']);

        return $c === null ? null : ['subject' => 'case:'.strtolower((string) $c->id), 'place' => self::text($c->place), 'since' => self::text($c->since)];
    }

    /**
     * A case where the person is an active party, with a verdict and no closing. A closed case can
     * be appealed too (ruling 2026-12-19), and the guide is not offered for it: a closed case would
     * be offered with no end. Reads the person's own party rows by their index.
     */
    private function appealableCase(string $uid): ?array
    {
        $c = DB::table('case_parties as p')->join('cases as c', 'c.id', '=', 'p.case_id')
            ->leftJoin('judiciaries as ju', 'ju.id', '=', 'c.judiciary_id')
            ->where('p.party_user_id', $uid)->where('p.status', CaseParty::STATUS_ACTIVE)->whereNull('p.deleted_at')
            ->whereIn('c.status', [\App\Models\CourtCase::STATUS_DECIDED, \App\Models\CourtCase::STATUS_SENTENCED])->whereNull('c.deleted_at')
            ->orderByDesc('c.updated_at')->first(['c.id', 'ju.court_name as place', 'c.updated_at as since']);

        return $c === null ? null : ['subject' => 'case:'.strtolower((string) $c->id), 'place' => self::text($c->place), 'since' => self::text($c->since)];
    }

    private function householdEmpty(string $uid): bool
    {
        if (! self::has('household_members') || ! self::has('households')) {
            return false;
        }
        $mine = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $uid)->where('m.status', 'active')->limit(20)->pluck('m.household_id')->all();
        if ($mine === []) {
            return true;
        }

        return ! DB::table('household_members')->whereIn('household_id', $mine)->where('status', 'active')
            ->where(fn ($w) => $w->whereNull('user_id')->orWhere('user_id', '!=', $uid))->exists();
    }

    private static function text(mixed $v): ?string
    {
        return is_scalar($v) && (string) $v !== '' ? (string) $v : null;
    }

    /** A read that fails is reported and answers its default: an offer never breaks a page. */
    private function safe(\Closure $read, mixed $default): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            report($e);

            return $default;
        }
    }
}
