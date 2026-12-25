<?php

namespace App\Services\Flows\Civic;

use App\Models\BallotEnvelope;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Organization;
use App\Models\OrgWorker;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Organizations\CoDeterminationService;
use App\Services\Organizations\OrgElectorateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF12: the services of the flow `worker-representation`
 * (resources/flows/worker-representation.json). Art. III section 6: the workers of an organization
 * elect part of its board. The first worker seat comes at the place's setting
 * worker_rep_min_employees, equal sides at worker_rep_parity_employees, in step between the two
 * (CoDeterminationService::workerSeats, the protected math: called here, never changed). The two
 * numbers are read from the settings in force for the organization's place; no text holds them.
 *
 *   workers.employers  (read) the organizations where the person is an active worker: the run's
 *                      subject, else all of them. Each says whether a worker-side ballot is open
 *                      for the person now (the race the rank and cast steps use).
 *   workers.seats      (read) the worker side of the chosen organization's board by the rule.
 *   workers.election   (read) the worker-side election: open or not, who opens it, who votes.
 *   workers.ballot     (read) the candidates of the open worker-side race. The ranking goes sealed.
 *
 * Work row W-0895, practice only: a second sample employer crosses the first threshold.
 *   workers.small      (read) the small sample employer of the practice world now: its workers by
 *                      count, the worker seats on its board (the rows of the board, not a formula),
 *                      and the worker-side election the box opened, when there is one.
 *   workers.grow       the small sample employer hires one sample person, and the box counts again:
 *                      CoDeterminationService::recompute, the same call the headcount job makes for
 *                      a real employer. It adds the seat by the rule and opens the worker-side
 *                      election by itself. Outside a rehearsal the service changes nothing and says so.
 */
final class WorkerSeatGuide
{
    public const KEYS = [
        'wr_none', 'gate_practice', 'wr_employer', 'wr_vote_open', 'wr_vote_none', 'wr_seats_now', 'wr_seats_first', 'wr_seats_parity',
        'wr_seats_between', 'wr_seats_rule_now', 'wr_seats_next', 'wr_seats_equal', 'wr_seats_none_yet', 'wr_seats_place', 'wr_seats_no_board',
        'wr_el_open', 'wr_el_none', 'wr_el_opens', 'wr_el_who',
        'wr_small_now', 'wr_small_first', 'wr_small_no_seat', 'wr_small_seats', 'wr_small_counted', 'wr_small_election', 'wr_small_none',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $org = (string) ($payload['answers']['employer']['id'] ?? '');

        return match ($id) {
            'workers.employers' => $this->employers($holder, $payload),
            'workers.seats' => $this->seats($org),
            'workers.election' => $this->election($org),
            'workers.ballot' => BoardElectionGuide::ballot($holder, (string) ($payload['answers']['employer']['race_id'] ?? '')),
            'workers.small' => $this->small((string) ($payload['subject']['small'] ?? '')),
            'workers.grow' => $this->grow((string) ($payload['employer'] ?? '')),
        };
    }

    private function employers(FlowHolder $holder, array $payload): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $subject = (array) ($payload['subject'] ?? []);
        $only = $subject['id'] ?? null;
        $only = is_string($only) && Str::isUuid($only) && (! isset($subject['kind']) || $subject['kind'] === 'organization') ? $only : null;
        if ($uid === null || ($only === null && isset($subject['kind']))) {
            return $this->none();
        }
        $q = DB::table('org_workers as w')->join('organizations as o', 'o.id', '=', 'w.employer_id')
            ->where('w.employer_type', OrgWorker::EMPLOYER_ORGANIZATIONS)->where('w.user_id', $uid)->where('w.status', OrgWorker::STATUS_ACTIVE)
            ->whereNull('w.deleted_at')->where('o.status', Organization::STATUS_ACTIVE)->whereNull('o.deleted_at');
        if ($only !== null) {
            $q->where('o.id', $only);
        }
        $rows = $q->orderBy('o.name')->orderBy('o.id')->limit(20)->get(['o.id', 'o.name']);
        if ($rows->isEmpty()) {
            return $this->none();
        }
        $items = [];
        foreach ($rows as $o) {
            $race = $this->openRace($uid, (string) $o->id);
            $items[] = ['id' => (string) $o->id, 'name' => (string) $o->name, 'line' => self::line('wr_employer', ['org' => (string) $o->name]),
                'lines' => [self::line($race !== null ? 'wr_vote_open' : 'wr_vote_none')],
                'keep' => ['vote' => $race !== null, 'race_id' => $race?->id, 'jurisdiction_id' => $race?->jurisdiction_id]];
        }

        return ['status' => 'read', 'words' => '', 'who' => ['R-25'], 'found' => true, 'may_act' => true, 'open' => true, 'items' => $items, 'lines' => []];
    }

    /** The open worker-side race of the organization where the person may vote and has not. */
    private function openRace(string $uid, string $org): ?object
    {
        $races = DB::table('elections as e')->join('election_races as r', 'r.election_id', '=', 'e.id')->join('organizations as o', 'o.board_id', '=', 'e.board_id')
            ->where('o.id', $org)->where('e.kind', Election::KIND_ORG_BOARD_WORKER)->where('e.status', Election::STATUS_RANKED_OPEN)
            ->whereNull('e.deleted_at')->whereNull('r.deleted_at')->orderBy('r.id')->get(['r.id', 'r.jurisdiction_id']);
        foreach ($races as $r) {
            $race = ElectionRace::query()->find($r->id);
            if ($race !== null && app(OrgElectorateService::class)->isEligible($uid, $race)
                && ! BallotEnvelope::query()->where('race_id', $r->id)->where('user_id', $uid)->where('kind', 'ranked')->exists()) {
                return (object) ['id' => (string) $r->id, 'jurisdiction_id' => (string) $r->jurisdiction_id];
            }
        }

        return null;
    }

    private function none(): array
    {
        return ['status' => 'read', 'words' => '', 'who' => ['R-25'], 'found' => false, 'may_act' => false, 'open' => false, 'offer_practice' => true,
            'why' => 'none', 'items' => [], 'lines' => [self::line('wr_none'), self::line('gate_practice')]];
    }

    /** @return array{0: ?object, 1: ?object} the organization and its board */
    private function orgAndBoard(string $org): array
    {
        $o = Str::isUuid($org) ? DB::table('organizations')->where('id', $org)->first(['id', 'name', 'jurisdiction_id', 'board_id', 'worker_count']) : null;
        $b = $o?->board_id !== null ? DB::table('boards')->where('id', $o->board_id)->first(['owner_seats', 'worker_headcount']) : null;

        return [$o, $b];
    }

    private function seats(string $org): array
    {
        [$o, $b] = $this->orgAndBoard($org);
        if ($o === null) {
            return ['status' => 'read', 'lines' => [self::line('wr_none')]];
        }
        [$min, $par] = BoardElectionGuide::thresholds((string) $o->jurisdiction_id);
        $place = (string) (DB::table('jurisdictions')->where('id', $o->jurisdiction_id)->value('name') ?? '?');
        $workers = $b !== null ? (int) $b->worker_headcount : (int) $o->worker_count;
        $lines = [
            self::line('wr_seats_now', ['org' => (string) $o->name, 'n' => $workers]),
            self::line('wr_seats_first', ['min' => $min]),
            self::line('wr_seats_parity', ['par' => $par]),
            self::line('wr_seats_between'),
        ];
        if ($b === null) {
            $lines[] = self::line('wr_seats_no_board');
        } else {
            $owners = (int) $b->owner_seats;
            $seats = CoDeterminationService::workerSeats($workers, $owners, $min, $par);
            $next = CoDeterminationService::nextStep($seats, $owners, $min, $par);
            $lines[] = self::line('wr_seats_rule_now', ['seats' => $seats, 'count' => $seats, 'owners' => $owners]);
            $lines[] = $next !== null ? self::line($seats === 0 ? 'wr_seats_none_yet' : 'wr_seats_next', ['next' => $next]) : self::line('wr_seats_equal');
        }
        $lines[] = self::line('wr_seats_place', ['place' => $place]);

        return ['status' => 'read', 'first_worker_seat_at' => $min, 'parity_at' => $par, 'lines' => $lines];
    }

    /** The small sample employer of a practice world, or null: an organization that is a sample and has a board. */
    private function smallEmployer(string $org): ?object
    {
        if (! Rehearsal::open() || ! Str::isUuid($org)) {
            return null;
        }
        $o = DB::table('organizations')->where('id', $org)->where('slug', 'like', 'practice-%')->whereNotNull('board_id')
            ->first(['id', 'name', 'jurisdiction_id', 'board_id']);

        return $o;
    }

    private function small(string $org): array
    {
        $o = $this->smallEmployer($org);
        if ($o === null) {
            return ['status' => 'read', 'lines' => [self::line('wr_small_none')]];
        }
        [$min] = BoardElectionGuide::thresholds((string) $o->jurisdiction_id);
        $b = DB::table('boards')->where('id', $o->board_id)->first(['owner_seats', 'worker_headcount']);
        $workers = (int) ($b->worker_headcount ?? 0);
        $owners = (int) ($b->owner_seats ?? 0);
        // The worker seats are the rows of the board: the seats the box made, never the formula.
        $seats = DB::table('board_seats')->where('board_id', $o->board_id)->where('seat_class', \App\Models\BoardSeat::CLASS_WORKER_ELECTED)
            ->whereIn('status', [\App\Models\BoardSeat::STATUS_VACANT, \App\Models\BoardSeat::STATUS_NOMINATED, \App\Models\BoardSeat::STATUS_SEATED])
            ->whereNull('deleted_at')->count();
        $election = DB::table('elections')->where('board_id', $o->board_id)->where('kind', Election::KIND_ORG_BOARD_WORKER)
            ->whereNotIn('status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED])->whereNull('deleted_at')->exists();
        $lines = [
            self::line('wr_small_now', ['org' => (string) $o->name, 'n' => $workers]),
            self::line('wr_small_first', ['min' => $min]),
        ];
        if ($seats === 0) {
            $lines[] = self::line('wr_small_no_seat', ['owners' => $owners]);
        } else {
            $lines[] = self::line('wr_small_seats', ['seats' => $seats, 'owners' => $owners]);
            $lines[] = self::line('wr_small_counted');
            if ($election) {
                $lines[] = self::line('wr_small_election');
            }
        }

        return ['status' => 'read', 'workers' => $workers, 'worker_side_seats' => $seats, 'owner_seats' => $owners, 'first_worker_seat_at' => $min,
            'election_open' => $election, 'lines' => $lines];
    }

    /** Practice only: the small sample employer hires one sample person and the box counts its workers again. */
    private function grow(string $org): array
    {
        $o = $this->smallEmployer($org);
        if ($o === null) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        $now = now();
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => __('Sample new worker'), 'email' => 'practice-'.$id.'@practice.invalid',
            'password' => Scenarios::NO_SIGN_IN, 'created_at' => $now, 'updated_at' => $now]
            + (\Illuminate\Support\Facades\Schema::hasColumn('users', 'terms_accepted_at') ? ['terms_accepted_at' => $now] : []));
        DB::table('org_workers')->insert(['id' => (string) Str::uuid(), 'employer_type' => OrgWorker::EMPLOYER_ORGANIZATIONS, 'employer_id' => (string) $o->id,
            'user_id' => $id, 'status' => OrgWorker::STATUS_ACTIVE, 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        // The protected Art. III section 6 service counts the workers and adds the seats: called, never changed.
        $snap = app(CoDeterminationService::class)->recompute(OrgWorker::EMPLOYER_ORGANIZATIONS, (string) $o->id);

        return ['status' => 'accepted', 'workers' => (int) $snap['active_workers'], 'worker_side_seats' => (int) ($snap['required_worker_seats'] ?? 0)];
    }

    private function election(string $org): array
    {
        [$o] = $this->orgAndBoard($org);
        $race = $o !== null && $o->board_id !== null ? DB::table('elections as e')->join('election_races as r', 'r.election_id', '=', 'e.id')
            ->where('e.board_id', $o->board_id)->where('e.kind', Election::KIND_ORG_BOARD_WORKER)
            ->whereNotIn('e.status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED])->whereNull('e.deleted_at')
            ->orderByDesc('e.created_at')->first(['r.seats']) : null;

        return ['status' => 'read', 'lines' => [
            $race !== null ? self::line('wr_el_open', ['seats' => (int) $race->seats]) : self::line('wr_el_none'),
            self::line('wr_el_opens'),
            self::line('wr_el_who'),
        ]];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
