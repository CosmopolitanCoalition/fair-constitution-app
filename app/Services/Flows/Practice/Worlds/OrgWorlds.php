<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\OrgWorker;
use App\Models\User;
use App\Services\Organizations\CoDeterminationService;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF12: the sample worlds of the flows inside an organization: join-organization,
 * board-election, worker-representation, make-agreement and endorse-candidate (scenario builders
 * `org2-join`, `org2-board`, `org2-workers`, `org2-agreement`, `org2-endorse` of Practice\Scenarios).
 * Each is built inside the rehearsal's rolled-back transaction on every practice request. Nothing
 * here runs outside a rehearsal. The rows are real rows of the real tables; every act on them goes
 * through the real engine and its gates.
 *
 * A sample organization has a slug that starts with "practice-". The services of the lane count only
 * such an organization in practice (Civic\BoardElectionGuide::tally reads it). Ids are name-based
 * UUIDs of the person and the part, so an id a screen keeps from one request is the same in the next.
 * Every row of the person practising is in a sample place or a sample organization, so no rule of
 * "one per person" meets a row the person holds for real.
 *
 *   org2-join       a sample workshop owned by its members. Cast `agent` is its agent. No one else.
 *   org2-board      a sample workshop with a board of two owner seats and one worker seat, all
 *                   vacant, and its owner-side election in its ranked window: one race of two seats.
 *                   The person, the cast `members` (the candidates) and `voters` are active members;
 *                   the person and the voters live in the sample place (the ballot form asks for a
 *                   residency, see the lane report). Cast `agent` is its agent.
 *   org2-workers    a sample workshop of `workers` workers by headcount, its board of three owner
 *                   seats and the worker seats the Art. III section 6 math gives (all vacant), and its
 *                   worker-side election in its ranked window: one race for the worker seats. The
 *                   person, the cast `members` (the candidates) and `voters` are active workers.
 *                   With `small` (a sample name, work row W-0895) a second sample employer too: its
 *                   board of three owner seats and no worker seat, and one active worker fewer than
 *                   the first-seat threshold of the place (each a sample person, at most 99: the
 *                   threshold has a ceiling of 100). Civic\WorkerSeatGuide lets it hire one more.
 *   org2-exchange   (work row W-0897) a sample company owned by shares. The person is its agent and
 *                   holds its 100 founding shares, so the person is its one owner. Its board has
 *                   three owner seats, all vacant. The person and the cast `buyer` live in the sample
 *                   place. The buyer holds sample money to buy shares with. A box whose widest place
 *                   has no currency yet gets a sample currency for the length of the request.
 *   org2-agreement  nothing but the cast: the other party of the agreement is a sample person.
 *   org2-endorse    a sample place where the person and the cast `members` live, a general election
 *                   open for candidates with one race, the first member's candidacy checked by the
 *                   election board (bound to the race), the second member's not checked yet. A sample
 *                   party whose agent is the person holds a request of the first candidate to endorse.
 *   org2-board-meeting  (work row W-0892) a sample workshop with a full board of owner seats: the
 *                   person and the cast `members`. With `seat` chair the person is the chair and no
 *                   meeting is open. With `seat` member the first cast member is the chair and has
 *                   opened a meeting through the real form.
 *   org2-meeting    (work row W-0898) a sample workshop owned by its workers. The person and the cast
 *                   `members` are active members and own one equal part each. Cast `agent` is its agent.
 *                   No meeting is open and no change of structure waits.
 */
final class OrgWorlds
{
    /** The headcount of the sample workshop of org2-board. */
    public const BOARD_WORKERS = 450;

    /**
     * @param  array<string, array{user: User, name: string, acts?: bool}>  $cast
     * @return array<string, mixed>
     */
    public function build(string $make, ?User $holder, array $cast, array $with): array
    {
        SampleOffices::assertRehearsal();
        if ($holder === null) {
            return [];
        }
        $names = fn (string $key) => array_values(array_filter((array) ($with[$key] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));
        $one = fn (string $key): ?User => is_string($with[$key] ?? null) && isset($cast[$with[$key]]) ? $cast[$with[$key]]['user'] : null;
        $key = fn (string $part): string => Uuid::uuid5(Uuid::NAMESPACE_URL, 'statecraft-practice:'.$make.':'.$holder->getKey().':'.$part)->toString();

        return match ($make) {
            'org2-join' => $this->join($one('agent'), $key),
            'org2-board' => $this->board($holder, $cast, $names('members'), $names('voters'), $one('agent'), $key),
            'org2-workers' => $this->workers($holder, $cast, $names('members'), $names('voters'), $one('agent'), (int) ($with['workers'] ?? 0), $key,
                is_string($with['small'] ?? null) ? $with['small'] : null),
            'org2-agreement' => $this->agreement($one('party')),
            'org2-exchange' => $this->exchange($holder, $one('buyer'), $key),
            'org2-endorse' => $this->endorse($holder, $cast, $names('members'), $key),
            'org2-board-meeting' => $this->boardMeeting($holder, $cast, $names('members'), (string) ($with['seat'] ?? 'member'), $key),
            'org2-meeting' => $this->members($holder, $cast, $names('members'), $one('agent'), $key),
        };
    }

    private function join(?User $agent, \Closure $key): array
    {
        $place = $this->place($key('place'));
        $org = $this->organization($key('organization'), $place, __('Sample workshop'), Organization::STRUCTURE_WORKER_OWNED, $agent, 0);

        return ['id' => $org, 'organization_id' => $org, 'jurisdiction_id' => $place];
    }

    private function board(User $holder, array $cast, array $candidates, array $voters, ?User $agent, \Closure $key): array
    {
        $place = $this->place($key('place'));
        $org = $this->organization($key('organization'), $place, __('Sample workshop'), Organization::STRUCTURE_WORKER_OWNED, $agent, self::BOARD_WORKERS);
        [$min, $par] = \App\Services\Flows\Civic\BoardElectionGuide::thresholds($place);
        $board = $this->boardOf($org, 2, self::BOARD_WORKERS, CoDeterminationService::workerSeats(self::BOARD_WORKERS, 2, $min, $par), $key);
        $people = ['holder' => $holder] + $this->users($cast, [...$candidates, ...$voters]);
        foreach ($people as $ref => $user) {
            DB::table('org_memberships')->insert(['id' => $key('membership:'.$ref), 'organization_id' => $org, 'user_id' => (string) $user->getKey(),
                'kind' => OrgMembership::KIND_MEMBER, 'status' => OrgMembership::STATUS_ACTIVE, 'applied_at' => now()->subDay(),
                'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->residents($place, ['holder' => $holder] + $this->users($cast, $voters), $key);
        [$election, $race, $candidacies] = $this->election($key, $place, $board, Election::KIND_ORG_BOARD_OWNER, 'owners', 2, $this->users($cast, $candidates));

        return ['id' => $org, 'organization_id' => $org, 'board_id' => $board, 'election_id' => $election, 'race_id' => $race,
            'jurisdiction_id' => $place, 'orders' => $this->orders($candidacies)];
    }

    private function workers(User $holder, array $cast, array $candidates, array $voters, ?User $agent, int $workers, \Closure $key, ?string $small = null): array
    {
        $place = $this->place($key('place'));
        $org = $this->organization($key('organization'), $place, __('Sample workshop'), Organization::STRUCTURE_STOCK, $agent, $workers);
        [$min, $par] = \App\Services\Flows\Civic\BoardElectionGuide::thresholds($place);
        $seats = CoDeterminationService::workerSeats($workers, 3, $min, $par);
        $board = $this->boardOf($org, 3, $workers, $seats, $key);
        $people = ['holder' => $holder] + $this->users($cast, [...$candidates, ...$voters]);
        foreach ($people as $ref => $user) {
            DB::table('org_workers')->insert(['id' => $key('worker:'.$ref), 'employer_type' => OrgWorker::EMPLOYER_ORGANIZATIONS, 'employer_id' => $org,
                'user_id' => (string) $user->getKey(), 'status' => OrgWorker::STATUS_ACTIVE, 'started_at' => now()->subMonth(),
                'created_at' => now(), 'updated_at' => now()]);
        }
        $this->residents($place, ['holder' => $holder] + $this->users($cast, $voters), $key);
        [$election, $race, $candidacies] = $seats > 0
            ? $this->election($key, $place, $board, Election::KIND_ORG_BOARD_WORKER, 'workers', $seats, $this->users($cast, $candidates))
            : [null, null, []];

        return ['id' => $org, 'organization_id' => $org, 'board_id' => $board, 'election_id' => $election, 'race_id' => $race,
            'jurisdiction_id' => $place, 'orders' => $this->orders($candidacies)]
            + ($small !== null ? ['small_id' => $this->smallEmployer($small, $place, $agent, $min, $key)] : []);
    }

    /**
     * Work row W-0895: a second sample employer one worker below the first-seat threshold. Each
     * worker is a real row of a sample person (CoDeterminationService::recompute counts rows). The
     * people and their worker rows go in as two statements.
     */
    private function smallEmployer(string $name, string $place, ?User $agent, int $min, \Closure $key): string
    {
        $n = max(0, min(99, $min - 1));
        $org = $this->organization($key('small'), $place, $name, Organization::STRUCTURE_STOCK, $agent, $n);
        $this->boardOf($org, 3, $n, 0, $key, 'small:');
        $now = now();
        $terms = \Illuminate\Support\Facades\Schema::hasColumn('users', 'terms_accepted_at');
        $people = [];
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $id = $key('small:person:'.$i);
            $people[] = ['id' => $id, 'name' => __('Sample worker :number of the small employer', ['number' => $i]), 'email' => 'practice-'.$id.'@practice.invalid',
                'password' => \App\Services\Flows\Practice\Scenarios::NO_SIGN_IN, 'created_at' => $now, 'updated_at' => $now]
                + ($terms ? ['terms_accepted_at' => $now] : []);
            $rows[] = ['id' => $key('small:worker:'.$i), 'employer_type' => OrgWorker::EMPLOYER_ORGANIZATIONS, 'employer_id' => $org,
                'user_id' => $id, 'status' => OrgWorker::STATUS_ACTIVE, 'started_at' => $now->copy()->subMonth(), 'created_at' => $now, 'updated_at' => $now];
        }
        if ($people !== []) {
            DB::table('users')->insert($people);
            DB::table('org_workers')->insert($rows);
        }

        return $org;
    }

    private function exchange(User $holder, ?User $buyer, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'));
        $org = $this->organization($key('organization'), $place, __('Sample company'), Organization::STRUCTURE_STOCK, $holder, 0);
        $this->boardOf($org, 3, 0, 0, $key);
        $this->residents($place, ['holder' => $holder] + ($buyer !== null ? ['buyer' => $buyer] : []), $key);
        // The founding shares: the person owns all of the sample company, and is its one owner.
        DB::table('org_ownership_stakes')->insert(['id' => $key('stake'), 'organization_id' => $org, 'holder_type' => 'users',
            'holder_id' => (string) $holder->getKey(), 'units' => '100', 'pct' => '100', 'acquired_via' => 'founding', 'as_of' => $now,
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('org_memberships')->insert(['id' => $key('membership'), 'organization_id' => $org, 'user_id' => (string) $holder->getKey(),
            'kind' => OrgMembership::KIND_SHAREHOLDER, 'status' => OrgMembership::STATUS_ACTIVE, 'applied_at' => $now, 'accepted_at' => $now,
            'created_at' => $now, 'updated_at' => $now]);
        // A trade is priced in the currency of the widest place (ShareTradeService reads a place with
        // no place above it). Each such place with no currency gets a sample one, and the sample
        // buyer gets sample money in each: the account the real service opens, with a sample balance.
        $accounts = app(\App\Services\Economy\AccountService::class);
        $roots = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->orderBy('id')->limit(20)->pluck('id');
        foreach ($roots as $i => $root) {
            $currency = DB::table('currencies')->where('jurisdiction_id', $root)->whereNull('deleted_at')->value('id');
            if ($currency === null) {
                $currency = $key('currency:'.$root);
                DB::table('currencies')->insert(['id' => $currency, 'jurisdiction_id' => $root, 'name' => __('Sample credit'), 'code' => 'SMPL'.$i,
                    'symbol' => 'S', 'precision' => 2, 'unit_kind' => 'abstract', 'created_at' => $now, 'updated_at' => $now]);
            }
            if ($buyer !== null) {
                $account = $accounts->open('users', (string) $buyer->getKey(), (string) $currency);
                DB::table('economic_accounts')->where('id', $account->id)->update(['balance' => '100000']);
            }
        }

        return ['id' => $org, 'organization_id' => $org, 'jurisdiction_id' => $place, 'buyer_id' => $buyer !== null ? (string) $buyer->getKey() : null];
    }

    private function agreement(?User $party): array
    {
        return ['party_id' => $party !== null ? (string) $party->getKey() : null];
    }

    private function endorse(User $holder, array $cast, array $members, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'));
        $people = $this->users($cast, $members);
        $this->residents($place, ['holder' => $holder] + $people, $key);
        $election = $key('election');
        $race = $key('race');
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => Election::KIND_GENERAL, 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_APPROVAL_OPEN, 'trigger' => 'scheduled', 'approval_opens_at' => $now->copy()->subDay(),
            'finalist_cutoff_at' => $now->copy()->addDays(7), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_b',
            'seats' => 1, 'finalist_count' => 3, 'electorate_type' => 'residents', 'status' => Election::STATUS_APPROVAL_OPEN,
            'created_at' => $now, 'updated_at' => $now]);
        $candidacies = [];
        foreach (array_values($people) as $i => $user) {
            $checked = $i === 0;
            $id = $key('candidacy:'.$i);
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election, 'race_id' => $checked ? $race : null,
                'user_id' => (string) $user->getKey(), 'status' => $checked ? Candidacy::STATUS_VALIDATED : Candidacy::STATUS_REGISTERED,
                'residency_attested_at' => $now, 'validated_at' => $checked ? $now : null, 'created_at' => $now->copy()->addSeconds($i), 'updated_at' => $now]);
            $candidacies[] = $id;
        }
        $org = $this->organization($key('organization'), $place, __('Sample party'), null, $holder, 0, Organization::TYPE_POLITICAL_PARTY);
        if ($candidacies !== []) {
            DB::table('endorsement_requests')->insert(['id' => $key('request'), 'candidacy_id' => $candidacies[0], 'organization_id' => $org,
                'message' => __('Sample request: please endorse my candidacy.'), 'status' => 'pending', 'requested_at' => $now,
                'created_at' => $now, 'updated_at' => $now]);
        }
        SampleOffices::forget($holder);

        return ['id' => $election, 'election_id' => $election, 'race_id' => $race, 'organization_id' => $org, 'jurisdiction_id' => $place,
            'candidacies' => $candidacies];
    }

    /** A seated board that meets (work row W-0892). */
    private function boardMeeting(User $holder, array $cast, array $members, string $seat, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'));
        $org = $this->organization($key('organization'), $place, __('Sample workshop'), Organization::STRUCTURE_WORKER_OWNED, null, 0);
        $others = $this->users($cast, $members);
        $people = $seat === 'chair' ? [$holder, ...array_values($others)] : [...array_values($others), $holder];
        $board = $this->boardOf($org, count($people), 0, 0, $key);
        foreach ($people as $i => $user) {
            DB::table('board_seats')->where('id', $key('seat:'.($i + 1)))->update(['holder_user_id' => (string) $user->getKey(),
                'status' => BoardSeat::STATUS_SEATED, 'is_chair' => $i === 0, 'updated_at' => $now]);
            SampleOffices::forget($user);
        }
        DB::table('boards')->where('id', $board)->update(['chair_seat_id' => $key('seat:1'), 'status' => Board::STATUS_ACTIVE, 'updated_at' => $now]);
        if ($seat !== 'chair') {
            app(\App\Services\Flows\Civic\BoardMeetingGuide::class)->run('bm.open', \App\Services\Flows\FlowHolder::person($people[0]),
                ['board_id' => $board, 'title' => __('Sample board meeting'), 'agenda' => __('Sample item: the workshop room')]);
        }

        return ['id' => $org, 'organization_id' => $org, 'board_id' => $board, 'jurisdiction_id' => $place];
    }

    /** An organization whose members meet and own it in equal parts (work row W-0898). */
    private function members(User $holder, array $cast, array $members, ?User $agent, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'));
        $org = $this->organization($key('organization'), $place, __('Sample workshop'), Organization::STRUCTURE_WORKER_OWNED, $agent, 0);
        foreach (['holder' => $holder] + $this->users($cast, $members) as $ref => $user) {
            DB::table('org_memberships')->insert(['id' => $key('membership:'.$ref), 'organization_id' => $org, 'user_id' => (string) $user->getKey(),
                'kind' => OrgMembership::KIND_MEMBER, 'status' => OrgMembership::STATUS_ACTIVE, 'applied_at' => $now, 'accepted_at' => $now,
                'created_at' => $now, 'updated_at' => $now]);
            DB::table('org_ownership_stakes')->insert(['id' => $key('stake:'.$ref), 'organization_id' => $org, 'holder_type' => 'users',
                'holder_id' => (string) $user->getKey(), 'units' => '1', 'acquired_via' => 'founding', 'as_of' => $now, 'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::forget($user);
        }

        return ['id' => $org, 'organization_id' => $org, 'jurisdiction_id' => $place];
    }

    /** A sample place with an id that is the same on every request of the person. */
    private function place(string $id): string
    {
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => __('Sample town'), 'slug' => 'practice-'.$id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A sample organization, active, its slug marked "practice-". */
    private function organization(string $id, string $place, string $name, ?string $structure, ?User $agent, int $workers,
        string $type = Organization::TYPE_BUSINESS): string
    {
        DB::table('organizations')->insert(['id' => $id, 'jurisdiction_id' => $place, 'type' => $type, 'name' => $name, 'slug' => 'practice-'.$id,
            'structure' => $structure, 'worker_count' => $workers, 'is_active' => true, 'is_registered' => true, 'registered_at' => now(),
            'status' => Organization::STATUS_ACTIVE, 'agent_user_id' => $agent !== null ? (string) $agent->getKey() : null,
            'purpose' => __('A sample organization of a practice run.'), 'created_at' => now(), 'updated_at' => now()]);
        SampleOffices::forget($agent);

        return $id;
    }

    /** The board of a sample organization: its owner seats and worker seats, every seat vacant. */
    private function boardOf(string $org, int $owners, int $workers, int $workerSeats, \Closure $key, string $part = ''): string
    {
        $board = $key($part.'board');
        // The co-determination snapshot (boards.worker_seats) keeps its zero-init: only
        // CoDeterminationService writes it (Art. III section 6 pin). The flow reads the worker side
        // through the formula and the board_seats rows.
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org,
            'owner_seats' => $owners, 'worker_seats' => 0, 'worker_headcount' => $workers, 'composition_valid' => true,
            'status' => Board::STATUS_FORMING, 'created_at' => now(), 'updated_at' => now()]);
        $no = 0;
        foreach ([[BoardSeat::CLASS_OWNER_ELECTED, $owners], [BoardSeat::CLASS_WORKER_ELECTED, $workerSeats]] as [$class, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $no++;
                DB::table('board_seats')->insert(['id' => $key($part.'seat:'.$no), 'board_id' => $board, 'seat_class' => $class, 'seat_no' => $no,
                    'is_chair' => false, 'status' => BoardSeat::STATUS_VACANT, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('organizations')->where('id', $org)->update(['board_id' => $board]);

        return $board;
    }

    /**
     * A board election of one side in its ranked window: one race, the candidates as finalists.
     *
     * @param  array<string, User>  $candidates
     * @return array{0: string, 1: string, 2: array<string, string>} the election, the race, the candidacy id by cast name
     */
    private function election(\Closure $key, string $place, string $board, string $kind, string $electorate, int $seats, array $candidates): array
    {
        $now = now();
        $election = $key('election');
        $race = $key('race');
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => $kind, 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled', 'board_id' => $board, 'ranked_opens_at' => $now->copy()->subDay(),
            'ranked_closes_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now]);
        // The step that opens a vote makes its ballot key (W-0762).
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(Election::query()->findOrFail($election));
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_a',
            'seats' => $seats, 'finalist_count' => max(1, count($candidates)), 'electorate_type' => $electorate, 'status' => Election::STATUS_RANKED_OPEN,
            'created_at' => $now, 'updated_at' => $now]);
        $out = [];
        $i = 0;
        foreach ($candidates as $ref => $user) {
            $out[$ref] = $key('candidacy:'.$ref);
            DB::table('candidacies')->insert(['id' => $out[$ref], 'election_id' => $election, 'race_id' => $race, 'user_id' => (string) $user->getKey(),
                'status' => Candidacy::STATUS_FINALIST, 'residency_attested_at' => $now, 'validated_at' => $now->copy()->subMinutes(60 - $i++),
                'created_at' => $now, 'updated_at' => $now]);
        }

        return [$election, $race, $out];
    }

    /** An active residency in the place for each person. */
    private function residents(string $place, array $people, \Closure $key): void
    {
        $now = now();
        foreach ($people as $ref => $user) {
            DB::table('residency_confirmations')->insert(['id' => $key('residency:'.$ref), 'user_id' => (string) $user->getKey(),
                'jurisdiction_id' => $place, 'days_confirmed' => 30, 'confirmed_at' => $now, 'voting_right_active' => true,
                'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0, 'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::forget($user);
        }
    }

    /** @return array<string, User> the users of the named cast members, by name */
    private function users(array $cast, array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $out[$n] = $cast[$n]['user'];
            SampleOffices::forget($cast[$n]['user']);
        }

        return $out;
    }

    /**
     * Two orders of the candidates a scripted voter files: first to last, and last to first.
     *
     * @param  array<string, string>  $candidacies
     * @return array<string, list<string>>
     */
    private function orders(array $candidacies): array
    {
        $ids = array_values($candidacies);

        return ['first' => $ids, 'last' => array_reverse($ids)];
    }
}
