<?php

namespace App\Services\Dev;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Organizations\StaffTask;
use App\Models\Committee;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\Education\SeatedMemberTrainingService;
use App\Services\Household\Households;
use App\Services\RoleService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One made-up person per role, for the test harness of the desk (plan item PLAN-user-types, row W-0795).
 *
 * A role is never stored: RoleService derives it from records. So a test user "speaker" is a person
 * who IS the Speaker of a chamber. find() looks that person up, first in one place, then on the whole
 * box, and accepts only a person whose roles RoleService gives as asked. fill() makes the missing
 * records through the real forms (a Speaker election, a committee, an organization ...), filed by the
 * made-up people of the place. Nothing is written past a form, so a role that no form can give yet
 * stays empty and is reported.
 *
 * Made-up people only: an address that ends in .invalid, never an operator. The caller
 * (demo:role-users) refuses a box that is not a demo class box.
 *
 * Every read is bounded: a lookup returns at most ROSTER persons and, on PostgreSQL, stops after
 * LOOKUP_MS. A demo box can hold tens of millions of people.
 */
class RoleUsers
{
    /** kind of test user => the role RoleService must give. The special offices stand first, so they get their person first. */
    public const KINDS = [
        'speaker' => 'R-10', 'committee-chair' => 'R-12', 'alternate-chair' => 'R-13', 'committee-member' => 'R-11',
        'elected-executive' => 'R-16', 'elected-committee-executive' => 'R-15', 'executive-advisor' => 'R-17', 'executive' => 'R-14',
        'board-chair' => 'R-28', 'governor' => 'R-18', 'owner-board' => 'R-26', 'worker-board' => 'R-27',
        'judge' => 'R-19', 'elected-judge' => 'R-20', 'advocate' => 'R-21', 'juror' => 'R-22',
        'election-board' => 'R-08', 'endorsed-candidate' => 'R-07', 'candidate' => 'R-06',
        'admin-staff' => 'R-29', 'civil-officer' => 'R-30',
        'org-agent' => 'R-23', 'org-delegate' => 'R-31', 'org-member' => 'R-24', 'worker' => 'R-25',
        'member' => 'R-09', 'resident' => 'R-04',
    ];

    /** A guest of a household is a membership, not a role of RoleService. */
    public const GUEST = 'household-guest';

    /** The kinds fill() can make through forms. */
    public const FILLABLE = ['speaker', 'committee-chair', 'alternate-chair', 'committee-member', 'admin-staff', 'org-agent', 'org-delegate', 'advocate', self::GUEST];

    private const ROSTER = 60;

    private const LOOKUP_MS = 15000;

    private const PLACES = 200;

    /** The names of what fill() makes: plainly a test, and the same on a second run. */
    private const COMMITTEE = 'Desk test committee';

    private const ORGANIZATION = 'Desk test organization';

    private const HOUSEHOLD = 'Desk test household';

    /** @var array<string, string> kind => why the lookup or the form gave no person */
    public array $why = [];

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly RoleService $roles,
        private readonly SeatedMemberTrainingService $training,
        private readonly Households $households,
    ) {}

    /** @return list<string> */
    public static function kinds(): array
    {
        return [...array_keys(self::KINDS), self::GUEST];
    }

    /** A made-up person: the reserved address ending, never an operator. */
    public static function madeUp(User $user): bool
    {
        return str_ends_with(mb_strtolower((string) $user->email), '.invalid') && ! $user->is_operator;
    }

    /**
     * The place the test users come from: the named one, or the first small chamber (5 to 9 seats,
     * one chamber) whose serving members are all made-up people.
     */
    public function place(?string $slugOrId): ?object
    {
        $read = fn () => DB::table('jurisdictions')->whereNull('deleted_at');
        if ($slugOrId !== null && $slugOrId !== '') {
            return $read()->where(Str::isUuid($slugOrId) ? 'id' : 'slug', $slugOrId)->first(['id', 'name', 'slug']);
        }
        $rows = $this->bounded(fn () => DB::table('legislatures')->where('status', 'active')->whereNull('deleted_at')
            ->whereBetween('type_a_seats', [5, 9])->where('type_b_seats', 0)->orderBy('id')->limit(self::PLACES)->get(['id', 'jurisdiction_id', 'type_a_seats'])) ?? collect();
        foreach ($rows as $row) {
            $people = $this->members((string) $row->id)->map(fn ($m) => User::query()->find($m->user_id));
            if ($people->count() >= (int) $row->type_a_seats && $people->every(fn ($u) => $u !== null && self::madeUp($u))) {
                return $read()->where('id', $row->jurisdiction_id)->first(['id', 'name', 'slug']);
            }
        }

        return null;
    }

    /**
     * One person per kind, no person twice.
     *
     * @param  list<string>  $kinds
     * @return array<string, User>
     */
    public function adopt(array $kinds, string $placeId): array
    {
        $out = [];
        $taken = [];
        // The order of KINDS, not of the caller: the rare offices choose first.
        foreach (array_values(array_intersect(self::kinds(), $kinds)) as $kind) {
            $user = $this->find($kind, $placeId, $taken);
            if ($user !== null) {
                $out[$kind] = $user;
                $taken[] = (string) $user->getKey();
                unset($this->why[$kind]);
            }
        }

        return $out;
    }

    /**
     * The person of one kind, or null with the reason in $why. Of several, the one with the fewest
     * roles: a plain resident is not also a judge.
     *
     * @param  list<string>  $not  persons that are taken
     */
    public function find(string $kind, string $placeId, array $not = []): ?User
    {
        $slow = false;
        $held = false;
        foreach ([$placeId, null] as $where) {
            $ids = [];
            foreach ($this->sources($kind) as [$query, $person, $place]) {
                if ($where !== null && $place === null) {
                    continue;
                }
                $found = $this->bounded(fn () => $query()->when($where !== null, fn (Builder $q) => $q->where($place, $where))
                    ->whereNotNull($person)->limit(self::ROSTER)->pluck($person));
                $slow = $slow || $found === null;
                $ids = [...$ids, ...($found?->map(fn ($id) => (string) $id)->all() ?? [])];
            }
            $people = User::query()->whereIn('id', array_values(array_unique($ids)))->orderBy('id')->get()
                ->filter(fn (User $u) => self::madeUp($u) && ! in_array((string) $u->status, ['closed', 'deceased'], true) && $this->holds($u, $kind));
            $held = $held || $people->isNotEmpty();
            $free = $people->reject(fn (User $u) => in_array((string) $u->getKey(), $not, true))
                ->sortBy(fn (User $u) => sprintf('%03d-%s', count($this->roles->rolesFor($u)), $u->getKey()));
            if ($free->isNotEmpty()) {
                return $free->first();
            }
        }
        $this->why[$kind] ??= match (true) {
            $held => 'each person of this kind that was found is already the test user of another kind',
            $slow => 'the lookup took too long on this box',
            default => 'nobody on this box holds it',
        };

        return null;
    }

    public function holds(User $user, string $kind): bool
    {
        if ($kind === self::GUEST) {
            return DB::table('household_members')->where('user_id', $user->getKey())->where('role', 'guest')->where('status', 'active')->exists();
        }
        $this->roles->flushUser((string) $user->getKey());

        return in_array(self::KINDS[$kind], $this->roles->rolesFor($user), true);
    }

    /**
     * Makes the records of the kinds that have no person, through the forms. A form that refuses
     * leaves its reason in $why and the next kind goes on.
     *
     * @param  list<string>  $kinds
     */
    public function fill(array $kinds, string $placeId): void
    {
        $want = fn (string ...$k): bool => array_intersect($k, $kinds) !== [];
        $leg = Legislature::query()->where('jurisdiction_id', $placeId)->first();
        $try = function (array $for, callable $make) use ($want, $kinds): void {
            if (! $want(...$for)) {
                return;
            }
            try {
                $make();
            } catch (Throwable $e) {
                foreach (array_intersect($for, $kinds) as $kind) {
                    $this->why[$kind] = Str::limit(trim(explode("\n", $e->getMessage())[0]), 240);
                }
            }
        };

        // The committee offices need a Speaker: the Speaker files the assignment (F-SPK-005).
        $try(['speaker', 'committee-chair', 'alternate-chair', 'committee-member'], fn () => $this->speaker($this->chamber($leg)));
        $try(['committee-chair', 'alternate-chair', 'committee-member'], fn () => $this->committee($this->chamber($leg)));
        $try(['admin-staff'], fn () => $this->adminOffice($this->chamber($leg), $placeId));
        $try(['org-agent', 'org-delegate'], fn () => $this->organization($placeId, $want('org-delegate')));
        $try(['advocate'], fn () => $this->advocate($placeId));
        $try([self::GUEST], fn () => $this->guest($placeId));
        $this->roles->flush();
    }

    // ------------------------------------------------------------------ the records, through the forms

    /** Every member of a small chamber must be a made-up person: the chamber votes below are cast in their names. */
    private function chamber(?Legislature $leg): Legislature
    {
        if ($leg === null) {
            throw new RuntimeException('the place has no legislature');
        }
        $members = $this->members((string) $leg->id);
        if ($members->isEmpty() || $members->count() > self::ROSTER) {
            throw new RuntimeException('the chamber of the place is empty or has more than '.self::ROSTER.' members. Name a smaller place');
        }
        foreach ($members as $member) {
            if (! self::madeUp(User::query()->findOrFail($member->user_id))) {
                throw new RuntimeException('a member of this chamber is a real account, and nobody votes in the name of a real person');
            }
        }

        return $leg->refresh();
    }

    private function speaker(Legislature $leg): void
    {
        if ($leg->speaker_id !== null) {
            return;
        }
        $ballotOpen = app(\App\Services\Legislature\SpeakerService::class)->openBallotFor($leg) !== null;
        if (! $ballotOpen) {
            $this->engine->file('F-LEG-008', null, ['legislature_id' => (string) $leg->id, 'action' => 'open']);
        }
        $this->rank($leg, 'F-LEG-008', ['legislature_id' => (string) $leg->id], $this->members((string) $leg->id)->pluck('id')->all(),
            fn () => $leg->refresh()->speaker_id !== null);
        if ($leg->refresh()->speaker_id === null) {
            throw new RuntimeException('the ballot for the Speaker closed with no Speaker');
        }
    }

    private function committee(Legislature $leg): void
    {
        $committee = Committee::query()->where('legislature_id', $leg->id)->where('name', self::COMMITTEE)->live()->first();
        $speaker = $this->userOf(LegislatureMember::query()->findOrFail($leg->speaker_id));
        if ($committee === null) {
            $vote = $this->act('F-LEG-009', $this->floor($leg)[0], ['legislature_id' => (string) $leg->id, 'name' => self::COMMITTEE,
                'purpose' => 'A committee of made-up people for the tests of the desk.', 'seats' => min(5, count($this->floor($leg)) + 1)])['vote_id'];
            $this->carry($leg, (string) $vote);
            $committee = Committee::query()->where('legislature_id', $leg->id)->where('name', self::COMMITTEE)->live()->first()
                ?? throw new RuntimeException('the chamber did not adopt the test committee');
        }
        if ($committee->status === Committee::STATUS_CREATED) {
            foreach ($this->floor($leg) as $user) {
                $this->act('F-LEG-010', $user, ['legislature_id' => (string) $leg->id, 'rankings' => [(string) $committee->id]]);
            }
            $this->act('F-SPK-005', $speaker, ['legislature_id' => (string) $leg->id, 'committee_ids' => [(string) $committee->id]]);
            $committee->refresh();
        }
        if ($committee->chair_member_id === null) {
            if (app(\App\Services\Legislature\CommitteeService::class)->openChairBallotFor($committee) === null) {
                $this->engine->file('F-LEG-011', null, ['committee_id' => (string) $committee->id, 'action' => 'open']);
            }
            $seated = DB::table('committee_seats')->where('committee_id', $committee->id)->where('status', 'seated')->whereNull('vacated_at')->orderBy('id')->pluck('member_id')
                // The Speaker comes last, so the chair, the alternate and the Speaker are three people.
                ->sortBy(fn ($id) => (string) $id === (string) $leg->speaker_id ? 1 : 0)->values()->all();
            $this->rank($leg, 'F-LEG-011', ['committee_id' => (string) $committee->id], $seated, fn () => $committee->refresh()->chair_member_id !== null);
        }
    }

    private function adminOffice(Legislature $leg, string $placeId): void
    {
        $staff = $this->residents($placeId, 1)[0] ?? throw new RuntimeException('the place has no free made-up resident');
        $made = $this->act('F-LEG-013', $this->floor($leg)[0], ['legislature_id' => (string) $leg->id, 'nominees' => [(string) $staff->getKey()]]);
        $this->carry($leg, (string) $made['vote_id']);
        // The adopted act opens one consent vote for each person it names.
        $open = DB::table('appointments as a')->join('admin_offices as o', 'o.id', '=', 'a.appointable_id')->where('a.appointable_type', 'admin_offices')
            ->where('o.legislature_id', $leg->id)->where('a.nominee_user_id', $staff->getKey())->where('a.status', 'nominated')->whereNotNull('a.consent_vote_id')->pluck('a.consent_vote_id');
        foreach ($open as $vote) {
            $this->carry($leg, (string) $vote);
        }
    }

    private function organization(string $placeId, bool $delegate): void
    {
        $org = DB::table('organizations')->where('jurisdiction_id', $placeId)->where('name', self::ORGANIZATION)->where('status', 'active')->whereNull('deleted_at')->first(['id', 'agent_user_id']);
        if ($org === null) {
            $agent = $this->residents($placeId, 1)[0] ?? throw new RuntimeException('the place has no free made-up resident');
            $this->act('F-IND-012', $agent, ['type' => 'nonprofit', 'name' => self::ORGANIZATION, 'jurisdiction_id' => $placeId, 'purpose' => 'An organization of made-up people for the tests of the desk.']);
            $org = DB::table('organizations')->where('jurisdiction_id', $placeId)->where('name', self::ORGANIZATION)->whereNull('deleted_at')->first(['id', 'agent_user_id']);
        }
        if ($delegate && ! DB::table('org_staff_grants')->where('organization_id', $org->id)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            $staff = $this->residents($placeId, 1)[0] ?? throw new RuntimeException('the place has no free made-up resident');
            $agent = User::query()->findOrFail($org->agent_user_id);
            if (! self::madeUp($agent)) {
                throw new RuntimeException('the agent of the test organization is a real account');
            }
            $this->act('F-ORG-011', $agent, ['action' => 'grant_task', 'organization_id' => (string) $org->id, 'grantee_user_id' => (string) $staff->getKey(), 'bucket' => StaffTask::PROFILE]);
        }
    }

    private function advocate(string $placeId): void
    {
        $court = DB::table('judiciaries')->where('jurisdiction_id', $placeId)->where('status', '!=', 'dissolved')->whereNull('deleted_at')->value('id')
            ?? throw new RuntimeException('the place has no court');
        $user = $this->residents($placeId, 1)[0] ?? throw new RuntimeException('the place has no free made-up resident');
        $this->act('F-IND-015', $user, ['judiciary_id' => (string) $court, 'qualifications_note' => 'A made-up advocate for the tests of the desk.']);
    }

    /** A guest comes into a household by the link the head passes on. The household is a new one of two made-up people. */
    private function guest(string $placeId): void
    {
        [$head, $guest] = $this->residents($placeId, 2) + [null, null];
        if ($head === null || $guest === null) {
            throw new RuntimeException('the place has no two free made-up residents');
        }
        DB::transaction(function () use ($head, $guest): void {
            $home = $this->households->create((string) $head->getKey(), self::HOUSEHOLD);
            $refused = $this->households->linkInvite((string) $head->getKey(), (string) $home->id, 'Desk test guest', 'desk-guest-'.Str::lower(Str::random(10)).'@example.org', 'guest', null);
            if ($refused !== null) {
                throw new RuntimeException($refused);
            }
            $invite = (string) DB::table('household_link_invites')->where('household_id', $home->id)->where('status', 'pending')->value('invite_id');
            if (! $this->households->joinByLink($invite, (string) $guest->getKey())) {
                throw new RuntimeException('the guest link did not open');
            }
        });
    }

    // ------------------------------------------------------------------ the hands of the made-up people

    /** @return array<string, mixed> what the form recorded. The person is trained for the act first, as every seated demo person is. */
    private function act(string $form, User $by, array $payload): array
    {
        $this->roles->flushUser((string) $by->getKey());
        $this->training->trainForAct($by, $form);

        return $this->engine->file($form, $by, $payload)->recorded;
    }

    /** Every member ranks the same list until $done. */
    private function rank(Legislature $leg, string $form, array $payload, array $rankings, callable $done): void
    {
        foreach ($this->members((string) $leg->id) as $member) {
            if ($done()) {
                return;
            }
            if ($this->hasCast($member, $payload, $form)) {
                continue;
            }
            $this->act($form, $this->userOf($member), $payload + ['rankings' => array_map('strval', $rankings)]);
        }
    }

    /** A run that stopped halfway goes on: a member who has cast in the open ballot does not cast again. */
    private function hasCast(LegislatureMember $member, array $payload, string $form): bool
    {
        $vote = $form === 'F-LEG-008'
            ? app(\App\Services\Legislature\SpeakerService::class)->openBallotFor(Legislature::query()->findOrFail($payload['legislature_id']))
            : app(\App\Services\Legislature\CommitteeService::class)->openChairBallotFor(Committee::query()->findOrFail($payload['committee_id']));

        return $vote !== null && DB::table('vote_casts')->where('vote_id', $vote->id)->where('member_id', $member->id)->exists();
    }

    /** The members on the floor vote yes until the vote closes. The Speaker does not vote. */
    private function carry(Legislature $leg, string $voteId): void
    {
        foreach ($this->floor($leg) as $user) {
            if (DB::table('chamber_votes')->where('id', $voteId)->value('status') !== 'open') {
                return;
            }
            $this->act('F-LEG-004', $user, ['vote_id' => $voteId, 'value' => 'yes']);
        }
    }

    /** @return list<User> the members without the Speaker */
    private function floor(Legislature $leg): array
    {
        return $this->members((string) $leg->id)->reject(fn ($m) => (string) $m->id === (string) $leg->speaker_id)->map(fn ($m) => $this->userOf($m))->values()->all();
    }

    private function members(string $legislatureId): \Illuminate\Support\Collection
    {
        return LegislatureMember::query()->where('legislature_id', $legislatureId)->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->whereNotNull('user_id')->orderBy('seat_no')->orderBy('id')->limit(self::ROSTER + 1)->get();
    }

    private function userOf(LegislatureMember $member): User
    {
        return User::query()->findOrFail($member->user_id);
    }

    /** @return list<User> made-up residents of the place who hold no office: only the roles of a resident */
    private function residents(string $placeId, int $n): array
    {
        $this->roles->flush();
        $ids = $this->bounded(fn () => DB::table('residency_confirmations')->where('jurisdiction_id', $placeId)->where('is_active', true)->limit(self::ROSTER * 5)->pluck('user_id')) ?? collect();

        return User::query()->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (User $u) => self::madeUp($u) && array_diff($this->roles->rolesFor($u), ['R-01', 'R-02', 'R-03', 'R-04', 'R-05']) === []
                && ! DB::table('household_members')->where('user_id', $u->getKey())->exists())
            ->take($n)->values()->all();
    }

    // ------------------------------------------------------------------ where each role is recorded

    /**
     * The records that give a role: a query, its person column and its place column (null: the record
     * names no place). RoleService has the last word on each person, so a filter here only has to
     * come near.
     *
     * @return list<array{0: callable(): Builder, 1: string, 2: ?string}>
     */
    private function sources(string $kind): array
    {
        $seat = fn (callable $more) => fn () => $more(DB::table('legislature_members as m')->whereIn('m.status', ['elected', 'seated'])->whereNull('m.deleted_at'));
        $exec = fn (string $role, string $status, ?string $type) => [fn () => DB::table('executive_members as em')->join('executives as e', 'e.id', '=', 'em.executive_id')
            ->where('em.role', $role)->where('em.status', 'seated')->whereNull('em.deleted_at')->where('e.status', $status)->when($type !== null, fn ($q) => $q->where('e.type', $type)), 'em.user_id', 'e.jurisdiction_id'];
        $board = fn (string $of, callable $more) => [fn () => $more(DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')->join($of.' as o', 'o.id', '=', 'b.boardable_id')
            ->where('b.boardable_type', $of)->where('b.status', '!=', 'dissolved')->where('s.status', 'seated')->whereNull('s.deleted_at')), 's.holder_user_id', 'o.jurisdiction_id'];
        $judge = fn (string $type) => [fn () => DB::table('judicial_seats as s')->join('judiciaries as j', 'j.id', '=', 's.judiciary_id')->where('j.type', $type)
            ->where('s.status', 'seated')->whereNull('s.deleted_at'), 's.user_id', 'j.jurisdiction_id'];
        $chair = fn (string $column) => [$seat(fn ($q) => $q->join('committees as c', "c.{$column}", '=', 'm.id')->join('legislatures as l', 'l.id', '=', 'c.legislature_id')
            ->where('c.status', '!=', 'dissolved')), 'm.user_id', 'l.jurisdiction_id'];
        $candidate = fn (bool $endorsed) => [fn () => DB::table('candidacies as c')->join('elections as e', 'e.id', '=', 'c.election_id')
            ->whereIn('c.status', RoleService::STANDING_CANDIDACY_STATUSES)->whereNotIn('e.status', RoleService::CLOSED_ELECTION_STATUSES)->whereNull('c.deleted_at')
            ->when($endorsed, fn ($q) => $q->join('endorsements as en', 'en.candidate_id', '=', 'c.id')->where('en.endorser_type', 'organization')->where('en.is_active', true)), 'c.user_id', 'e.jurisdiction_id'];
        $orgs = fn (string $table, string $key) => fn (): Builder => DB::table($table.' as x')->join('organizations as o', 'o.id', '=', $key)->whereNull('o.deleted_at');

        return match ($kind) {
            'resident' => [[fn () => DB::table('residency_confirmations as rc')->where('rc.is_active', true), 'rc.user_id', 'rc.jurisdiction_id']],
            'candidate' => [$candidate(false)],
            'endorsed-candidate' => [$candidate(true)],
            'election-board' => [[fn () => DB::table('election_board_members as m')->join('election_boards as b', 'b.id', '=', 'm.election_board_id')
                ->where('m.status', 'seated')->whereNull('m.deleted_at')->where('b.status', 'active'), 'm.user_id', 'b.jurisdiction_id']],
            'member' => [[$seat(fn ($q) => $q->join('legislatures as l', 'l.id', '=', 'm.legislature_id')), 'm.user_id', 'l.jurisdiction_id']],
            'speaker' => [[$seat(fn ($q) => $q->join('legislatures as l', 'l.speaker_id', '=', 'm.id')), 'm.user_id', 'l.jurisdiction_id']],
            'committee-member' => [[$seat(fn ($q) => $q->join('committee_seats as cs', 'cs.member_id', '=', 'm.id')->join('committees as c', 'c.id', '=', 'cs.committee_id')
                ->join('legislatures as l', 'l.id', '=', 'c.legislature_id')->where('cs.status', 'seated')->whereNull('cs.vacated_at')), 'm.user_id', 'l.jurisdiction_id']],
            'committee-chair' => [$chair('chair_member_id')],
            'alternate-chair' => [$chair('alternate_member_id')],
            'executive' => [$exec('principal', 'delegated', null)],
            'elected-committee-executive' => [$exec('principal', 'elected', 'committee')],
            'elected-executive' => [$exec('principal', 'elected', 'individual')],
            'executive-advisor' => [$exec('advisor', 'elected', null), $exec('advisor', 'delegated', null)],
            'governor' => [$board('departments', fn ($q) => $q)],
            'owner-board' => [$board('organizations', fn ($q) => $q->where('s.seat_class', 'owner_elected'))],
            'worker-board' => [$board('organizations', fn ($q) => $q->where('s.seat_class', 'worker_elected')), $board('departments', fn ($q) => $q->where('s.seat_class', 'worker_elected'))],
            'board-chair' => [$board('organizations', fn ($q) => $q->where('s.is_chair', true)), $board('departments', fn ($q) => $q->where('s.is_chair', true))],
            'judge' => [$judge('appointed')],
            'elected-judge' => [$judge('elected')],
            'advocate' => [[fn () => DB::table('advocates as a')->join('judiciaries as j', 'j.id', '=', 'a.judiciary_id')->where('a.status', 'registered')->whereNull('a.deleted_at'), 'a.user_id', 'j.jurisdiction_id']],
            'juror' => [[fn () => DB::table('jury_members as m')->whereIn('m.screening_status', ['summoned', 'screening', 'cleared', 'empaneled'])->whereNull('m.deleted_at'), 'm.user_id', null]],
            'org-agent' => [[fn () => DB::table('organizations as o')->where('o.is_active', true)->whereNull('o.deleted_at'), 'o.agent_user_id', 'o.jurisdiction_id']],
            'org-delegate' => [[fn () => $orgs('org_staff_grants', 'x.organization_id')()->where('x.status', 'active')->whereNull('x.deleted_at'), 'x.grantee_user_id', 'o.jurisdiction_id']],
            'org-member' => [[fn () => $orgs('org_memberships', 'x.organization_id')()->where('x.status', 'active')->whereNull('x.deleted_at'), 'x.user_id', 'o.jurisdiction_id'],
                [fn () => $orgs('org_ownership_stakes', 'x.organization_id')()->where('x.holder_type', 'users')->whereNull('x.ended_at'), 'x.holder_id', 'o.jurisdiction_id']],
            'worker' => [[fn () => $orgs('org_workers', 'x.employer_id')()->where('x.employer_type', 'organizations')->where('x.status', 'active')->whereNull('x.deleted_at'), 'x.user_id', 'o.jurisdiction_id']],
            'admin-staff' => [[fn () => DB::table('appointments as a')->join('admin_offices as o', 'o.id', '=', 'a.appointable_id')->join('legislatures as l', 'l.id', '=', 'o.legislature_id')
                ->where('a.appointable_type', 'admin_offices')->where('a.status', 'seated')->whereNull('a.deleted_at'), 'a.nominee_user_id', 'l.jurisdiction_id']],
            'civil-officer' => [[fn () => DB::table('appointments as a')->join('departments as d', 'd.id', '=', 'a.appointable_id')
                ->where('a.appointable_type', 'departments')->where('a.status', 'seated')->whereNull('a.deleted_at'), 'a.nominee_user_id', 'd.jurisdiction_id']],
            self::GUEST => Schema::hasTable('household_members')
                ? [[fn () => DB::table('household_members as h')->where('h.role', 'guest')->where('h.status', 'active'), 'h.user_id', null]] : [],
            default => throw new RuntimeException("unknown kind of test user: {$kind}"),
        };
    }

    /** One read with a time bound. Null: it took too long (PostgreSQL stopped it). */
    private function bounded(callable $read): mixed
    {
        if (DB::getDriverName() !== 'pgsql') {
            return $read();
        }
        try {
            return DB::transaction(function () use ($read) {
                DB::statement('SET LOCAL statement_timeout = '.self::LOOKUP_MS);

                return $read();
            });
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '57014') {
                return null;
            }
            throw $e;
        }
    }
}
