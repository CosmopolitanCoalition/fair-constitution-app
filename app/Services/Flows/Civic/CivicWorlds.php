<?php

namespace App\Services\Flows\Civic;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\Election;
use App\Models\Organization;
use App\Models\User;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Organizations\CoDeterminationService;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF3-B: the practice worlds of the civic flows, the `election` and `board` builders of
 * Practice\Scenarios. Each is built inside the rehearsal on every practice request and rolled
 * back with it. Nothing here runs outside a rehearsal.
 *
 *   election  a sample place, a sample election in its ranked window, one at-large race of
 *             `seats` (a Type B race: the 5 to 9 district band does not bind it, so a small sample
 *             race is lawful), the cast `candidates` as finalists, and an active residency in the
 *             place for the person practising and every candidate and voter. The ballots of the
 *             others are the scenario's moves: each files F-IND-007 through the real engine.
 *   board     a sample place, a sample organization with `workers` workers and its board: one
 *             owner-elected seat per cast name in `owners`, one worker-elected seat per name in
 *             `worker_side`. The worker side must hold exactly the seats the Art. III section 6
 *             math gives (CoDeterminationService::workerSeats at the default thresholds).
 *
 * Ids are the same on every request of one person and one scenario (a name-based UUID), so a
 * candidacy or seat id the screen holds from one request is the same id in the next one.
 * `orders` maps an order name to a ranking of cast names; the world answers it as ids, which a
 * scenario move reads as world.<as>.orders.<name>.
 */
final class CivicWorlds
{
    /** @var array<string, true> the elections the scenario of the open rehearsal made */
    private static array $elections = [];

    /** @var array<string, true> the boards the scenario of the open rehearsal made */
    private static array $boards = [];

    public static function reset(): void
    {
        self::$elections = [];
        self::$boards = [];
    }

    /** @return list<string> */
    public static function practiceElections(): array
    {
        return Rehearsal::open() ? array_keys(self::$elections) : [];
    }

    /** @return list<string> */
    public static function practiceBoards(): array
    {
        return Rehearsal::open() ? array_keys(self::$boards) : [];
    }

    /**
     * The faults of a builder's values beyond the generic checks of Scenarios::validate.
     *
     * @param  list<string>  $cast
     * @return list<string>
     */
    public static function faults(string $make, array $with, array $cast): array
    {
        if (! in_array($make, ['election', 'board'], true)) {
            return [];
        }
        $out = [];
        $people = [...$cast, 'holder'];
        foreach (\App\Services\Flows\Practice\Scenarios::BUILDERS[$make]['casts'] as $k) {
            $v = $with[$k] ?? [];
            if (! is_array($v) || ! array_is_list($v) || array_diff($v, $people) !== [] || count(array_unique($v)) !== count($v)) {
                $out[] = __(':value is a list of cast names (or holder), each once.', ['value' => $k]);
            }
        }
        $orders = $with['orders'] ?? [];
        $rankable = $make === 'election' ? (array) ($with['candidates'] ?? []) : [...(array) ($with['owners'] ?? []), ...(array) ($with['worker_side'] ?? [])];
        if (! is_array($orders) || ($orders !== [] && array_is_list($orders))) {
            $out[] = 'orders is a map of rankings.';
        } else {
            foreach ($orders as $name => $order) {
                if (! preg_match('/^[a-z0-9_]{1,20}$/', (string) $name) || ! is_array($order) || ! array_is_list($order) || $order === []
                    || array_diff($order, $rankable) !== [] || count(array_unique($order)) !== count($order)) {
                    $out[] = 'order '.$name.' ranks each '.($make === 'election' ? 'candidate' : 'board member').' once, by cast name.';
                }
            }
        }
        if ($make === 'election') {
            $seats = $with['seats'] ?? null;
            if (! is_int($seats) || $seats < 1 || $seats >= count((array) ($with['candidates'] ?? []))) {
                $out[] = 'seats is a whole number below the number of candidates, so the count has a contest.';
            }
        } else {
            $owners = count((array) ($with['owners'] ?? []));
            $workers = $with['workers'] ?? null;
            if (! is_int($workers) || $workers < 0 || $owners < 1) {
                $out[] = 'a board has owner seats and a whole number of workers.';
            } elseif (($need = CoDeterminationService::workerSeats($workers, $owners)) !== count((array) ($with['worker_side'] ?? []))) {
                $out[] = 'the worker side holds '.$need.' seats for '.$workers.' workers and '.$owners.' owner seats (Art. III section 6 math).';
            }
        }

        return $out;
    }

    /**
     * Builds one thing. Only inside a rehearsal.
     *
     * @param  array<string, array{user: User, name: string}>  $cast
     */
    public function build(string $make, array $with, FlowHolder $holder, array $cast, string $scenario, string $as): array
    {
        if (! Rehearsal::open()) {
            throw new \LogicException('A practice world is built only inside a rehearsal.');
        }
        $key = fn (string $part): string => Uuid::uuid5(Uuid::NAMESPACE_URL,
            'statecraft-practice:'.$scenario.':'.$holder->key.':'.$as.':'.$part)->toString();
        $person = fn (string $ref): ?User => $ref === 'holder' ? $holder->user : ($cast[$ref]['user'] ?? null);

        return $make === 'election'
            ? $this->election($with, $key, $person)
            : $this->board($with, $key, $person);
    }

    private function place(string $id, string $name): void
    {
        DB::table('jurisdictions')->insert([
            'id' => $id, 'name' => $name, 'slug' => 'practice-'.$id, 'adm_level' => 4, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function election(array $with, \Closure $key, \Closure $person): array
    {
        $place = $key('place');
        $this->place($place, (string) ($with['place'] ?? __('Sample town')));
        $election = $key('election');
        $race = $key('race');
        DB::table('elections')->insert([
            'id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled',
            'ranked_opens_at' => now(), 'ranked_closes_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        // The step that opens a vote makes its ballot key (W-0762).
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(Election::query()->findOrFail($election));
        DB::table('election_races')->insert([
            'id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_b',
            'seats' => (int) $with['seats'], 'finalist_count' => count((array) $with['candidates']),
            'electorate_type' => 'residents', 'status' => Election::STATUS_RANKED_OPEN, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $residents = array_values(array_unique(['holder', ...(array) $with['candidates'], ...(array) ($with['voters'] ?? [])]));
        foreach ($residents as $ref) {
            $this->resident($person($ref), $place);
        }
        $candidacies = [];
        foreach ((array) $with['candidates'] as $i => $ref) {
            $u = $person($ref);
            if ($u === null) {
                continue;
            }
            $candidacies[$ref] = $key('candidacy:'.$ref);
            DB::table('candidacies')->insert([
                'id' => $candidacies[$ref], 'election_id' => $election, 'race_id' => $race, 'user_id' => (string) $u->getKey(),
                'status' => 'finalist', 'residency_attested_at' => now(), 'validated_at' => now()->subMinutes(60 - $i),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        self::$elections[$election] = true;

        return ['election_id' => $election, 'race_id' => $race, 'jurisdiction_id' => $place,
            'candidacies' => $candidacies, 'orders' => self::orders($with, $candidacies)];
    }

    private function board(array $with, \Closure $key, \Closure $person): array
    {
        $place = $key('place');
        $this->place($place, (string) ($with['place'] ?? __('Sample town')));
        $org = $key('organization');
        $board = $key('board');
        $owners = (array) ($with['owners'] ?? []);
        $workerSide = (array) ($with['worker_side'] ?? []);
        // The co-determination snapshot (boards.worker_seats) keeps its zero-init: only
        // CoDeterminationService writes it (Art. III section 6 pin). The flow reads the worker side
        // through the formula and the seated board_seats rows, never through this column.
        DB::table('boards')->insert([
            'id' => $board, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org,
            'owner_seats' => count($owners), 'worker_seats' => 0, 'worker_headcount' => (int) $with['workers'],
            'composition_valid' => true, 'status' => Board::STATUS_ACTIVE, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('organizations')->insert([
            'id' => $org, 'jurisdiction_id' => $place, 'type' => 'business', 'name' => (string) ($with['name'] ?? __('Sample organization')),
            'slug' => 'practice-'.$org, 'worker_count' => (int) $with['workers'], 'is_active' => true, 'is_registered' => true,
            'status' => Organization::STATUS_ACTIVE, 'board_id' => $board, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $seats = [];
        // A seat number is unique on the whole board (board_seats_one_seat_no), not per side: one count runs over both sides.
        $seatNo = 0;
        foreach ([[BoardSeat::CLASS_OWNER_ELECTED, $owners], [BoardSeat::CLASS_WORKER_ELECTED, $workerSide]] as [$class, $refs]) {
            foreach ($refs as $ref) {
                $seatNo++;
                $u = $person($ref);
                $seats[$ref] = $key('seat:'.$ref);
                DB::table('board_seats')->insert([
                    'id' => $seats[$ref], 'board_id' => $board, 'seat_class' => $class, 'seat_no' => $seatNo,
                    'holder_user_id' => $u !== null ? (string) $u->getKey() : null, 'is_chair' => false,
                    'status' => BoardSeat::STATUS_SEATED, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($u !== null) {
                    $this->flushRoles($u);
                }
            }
        }
        self::$boards[$board] = true;

        return ['organization_id' => $org, 'board_id' => $board, 'seats' => $seats, 'orders' => self::orders($with, $seats)];
    }

    private function resident(?User $u, string $place): void
    {
        if ($u === null) {
            return;
        }
        DB::table('residency_confirmations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) $u->getKey(), 'jurisdiction_id' => $place, 'days_confirmed' => 30,
            'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true,
            'depth' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->flushRoles($u);
    }

    /** The roles of a person are cached per request; the practice world changes them. */
    private function flushRoles(User $u): void
    {
        if (app()->resolved(RoleService::class)) {
            app(RoleService::class)->flushUser((string) $u->getKey());
        }
    }

    /** @return array<string, list<string>> order name => ids */
    private static function orders(array $with, array $ids): array
    {
        $out = [];
        foreach ((array) ($with['orders'] ?? []) as $name => $order) {
            $out[(string) $name] = array_values(array_filter(array_map(fn ($ref) => $ids[$ref] ?? null, (array) $order)));
        }

        return $out;
    }
}
