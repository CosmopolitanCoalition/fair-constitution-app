<?php

namespace App\Services\Flows\Civic;

use App\Domain\Forms\Handlers\BallotSubmission;
use App\Models\BallotEnvelope;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\OrgWorker;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Organizations\CoDeterminationService;
use App\Services\Organizations\OrgElectorateService;
use App\Services\SettingsResolver;
use App\Services\TabulationRecorder;
use App\Services\VoteCountingService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF12: the services of the flow `board-election` (resources/flows/board-election.json). An
 * organization's board has an owner side and a worker side. Each side elects its own seats in its own
 * board election (kind org_board_owner or org_board_worker, OrgBoardElectionService): one ballot per
 * person of the class, ranked and secret, through the same ballot form as a public election
 * (F-IND-007, BallotSubmission, BallotBox). The count is the protected STV count; the agent certifies
 * (F-ORG-003 / F-ORG-004 certify) and the seats fill.
 *
 *   boardvote.races   (read) the open board races where the person is in the electorate and has not
 *                     voted: the run's organization (its subject), else every organization where the
 *                     person is an active member or worker.
 *   boardvote.seats   (read) the board of the chosen race: its owner seats, its worker seats by the
 *                     rule of the place (CoDeterminationService with the settings in force), the side
 *                     and seats this race fills, who votes, the candidates.
 *   boardvote.ballot  (read) the candidates to rank. The ranking goes to the cast step sealed.
 *   boardvote.tally   a sample count officer's move in practice: the protected count of the sample
 *                     race, as the count job runs it when the window closes. Never on a real race.
 */
final class BoardElectionGuide
{
    public const KEYS = [
        'be_none', 'be_voted', 'gate_practice', 'be_race_item', 'be_side_owner', 'be_side_worker', 'be_seats_org', 'be_seats_rule',
        'be_seats_race', 'be_seats_who_owners', 'be_seats_who_workers', 'be_seats_candidates', 'be_ballot_closed', 'be_ballot_lines',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'boardvote.races' => $this->races($holder, $payload),
            'boardvote.seats' => $this->seats((string) ($payload['answers']['race']['id'] ?? '')),
            'boardvote.ballot' => self::ballot($holder, (string) ($payload['answers']['race']['id'] ?? '')),
            'boardvote.tally' => $this->tally((string) ($payload['race_id'] ?? '')),
        };
    }

    private function races(FlowHolder $holder, array $payload): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $subject = (array) ($payload['subject'] ?? []);
        $org = $subject['id'] ?? null;
        $org = is_string($org) && Str::isUuid($org) && (! isset($subject['kind']) || $subject['kind'] === 'organization') ? $org : null;
        if ($uid === null || ($org === null && isset($subject['kind']))) {
            return $this->none('none', 'be_none');
        }
        $orgs = $org !== null ? [$org] : self::orgsOf($uid);
        $rows = $orgs === [] ? collect() : DB::table('elections as e')->join('election_races as r', 'r.election_id', '=', 'e.id')
            ->join('boards as b', 'b.id', '=', 'e.board_id')->join('organizations as o', 'o.board_id', '=', 'b.id')
            ->whereIn('o.id', $orgs)->whereColumn('b.boardable_id', 'o.id')->where('o.status', Organization::STATUS_ACTIVE)
            ->whereIn('e.kind', [Election::KIND_ORG_BOARD_OWNER, Election::KIND_ORG_BOARD_WORKER])->where('e.status', Election::STATUS_RANKED_OPEN)
            ->whereNull('e.deleted_at')->whereNull('r.deleted_at')->orderBy('o.name')->orderBy('r.id')->limit(20)
            ->get(['r.id', 'r.election_id', 'r.jurisdiction_id', 'r.seats', 'r.electorate_type', 'o.name']);
        $items = [];
        $voted = false;
        foreach ($rows as $r) {
            $race = ElectionRace::query()->find($r->id);
            if ($race === null || ! app(OrgElectorateService::class)->isEligible($uid, $race)) {
                continue;
            }
            if (BallotEnvelope::query()->where('race_id', $r->id)->where('user_id', $uid)->where('kind', 'ranked')->exists()) {
                $voted = true;

                continue;
            }
            $items[] = ['id' => (string) $r->id, 'name' => (string) $r->name,
                'line' => self::line('be_race_item', ['org' => (string) $r->name, 'seats' => (int) $r->seats, 'count' => (int) $r->seats], ['side' => self::sideKey((string) $r->electorate_type)]),
                'keep' => ['jurisdiction_id' => (string) $r->jurisdiction_id, 'election_id' => (string) $r->election_id]];
        }
        if ($items === []) {
            return $voted ? $this->none('voted', 'be_voted') : $this->none('none', 'be_none');
        }

        return ['status' => 'read', 'words' => '', 'who' => ['R-24', 'R-25'], 'found' => true, 'may_act' => true, 'open' => true,
            'items' => $items, 'lines' => []];
    }

    /** @return list<string> the organizations where the person is an active member or worker, or holds shares */
    public static function orgsOf(string $uid): array
    {
        $members = DB::table('org_memberships')->where('user_id', $uid)->where('status', OrgMembership::STATUS_ACTIVE)->whereNull('deleted_at')
            ->pluck('organization_id')->all();
        $workers = DB::table('org_workers')->where('user_id', $uid)->where('employer_type', OrgWorker::EMPLOYER_ORGANIZATIONS)
            ->where('status', OrgWorker::STATUS_ACTIVE)->whereNull('deleted_at')->pluck('employer_id')->all();

        // Holding shares is membership (operator ruling 2026-12-19, rubric shareholder-board-race).
        $holders = DB::table('org_ownership_stakes')->where('holder_type', 'users')->where('holder_id', $uid)->whereNull('ended_at')
            ->pluck('organization_id')->all();

        return array_values(array_unique(array_map('strval', [...$members, ...$workers, ...$holders])));
    }

    private function none(string $why, string $key): array
    {
        return ['status' => 'read', 'words' => '', 'who' => ['R-24', 'R-25'], 'found' => $why !== 'none', 'may_act' => false, 'open' => false,
            'offer_practice' => true, 'why' => $why, 'items' => [], 'lines' => [self::line($key), self::line('gate_practice')]];
    }

    private function seats(string $raceId): array
    {
        $race = Str::isUuid($raceId) ? DB::table('election_races')->where('id', $raceId)->first() : null;
        $e = $race !== null ? DB::table('elections')->where('id', $race->election_id)->first(['board_id']) : null;
        $board = $e?->board_id !== null ? DB::table('boards')->where('id', $e->board_id)->first() : null;
        // By its own id: organizations has no index on board_id, and the table is large on a full box.
        $org = $board !== null ? DB::table('organizations')->where('id', $board->boardable_id)->where('board_id', $board->id)->first(['name', 'jurisdiction_id']) : null;
        if ($race === null || $board === null || $org === null) {
            return ['status' => 'read', 'lines' => [self::line('be_none')]];
        }
        [$min, $par] = self::thresholds((string) $org->jurisdiction_id);
        $workerSeats = CoDeterminationService::workerSeats((int) $board->worker_headcount, (int) $board->owner_seats, $min, $par);
        $side = (string) $race->electorate_type;

        return ['status' => 'read', 'lines' => [
            self::line('be_seats_org', ['org' => (string) $org->name, 'owners' => (int) $board->owner_seats, 'count' => (int) $board->owner_seats, 'workers' => $workerSeats]),
            self::line('be_seats_rule', ['n' => (int) $board->worker_headcount, 'min' => $min, 'par' => $par]),
            self::line('be_seats_race', ['seats' => (int) $race->seats, 'count' => (int) $race->seats], ['side' => self::sideKey($side)]),
            self::line($side === ElectionRace::ELECTORATE_WORKERS ? 'be_seats_who_workers' : 'be_seats_who_owners'),
            self::line('be_seats_candidates', ['names' => ReaderLanguage::list(array_column(self::candidates($raceId), 'name'))]),
        ]];
    }

    /**
     * The candidates of a board race as the rank screen shows them, and whether the person may cast now.
     */
    public static function ballot(FlowHolder $holder, string $raceId): array
    {
        $race = Str::isUuid($raceId) ? ElectionRace::query()->find($raceId) : null;
        $status = $race !== null ? DB::table('elections')->where('id', $race->election_id)->value('status') : null;
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $open = $race !== null && $status === Election::STATUS_RANKED_OPEN && $uid !== null
            && ! BallotEnvelope::query()->where('race_id', $raceId)->where('user_id', $uid)->where('kind', 'ranked')->exists();
        if (! $open) {
            return ['status' => 'read', 'open' => false, 'candidates' => [], 'lines' => [self::line('be_ballot_closed')]];
        }

        return ['status' => 'read', 'open' => true, 'race_id' => $raceId, 'seats' => (int) $race->seats, 'candidates' => self::candidates($raceId),
            'lines' => [self::line('be_ballot_lines', ['seats' => (int) $race->seats])]];
    }

    /** @return list<array{id: string, name: string}> */
    public static function candidates(string $raceId): array
    {
        return DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id')->where('c.race_id', $raceId)
            ->whereIn('c.status', BallotSubmission::RANKABLE_STATUSES)->whereNull('c.deleted_at')
            ->orderBy('c.validated_at')->orderBy('c.id')->get(['c.id', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name)])->values()->all();
    }

    /** The protected count of a sample board race, inside the rehearsal only. */
    private function tally(string $raceId): array
    {
        $race = Rehearsal::open() && Str::isUuid($raceId) ? ElectionRace::query()->find($raceId) : null;
        $sample = $race !== null && DB::table('elections as e')->join('boards as b', 'b.id', '=', 'e.board_id')
            ->join('organizations as o', fn ($j) => $j->on('o.id', '=', 'b.boardable_id')->on('o.board_id', '=', 'b.id'))
            ->where('e.id', $race->election_id)->where('o.slug', 'like', 'practice-%')->exists();
        if (! $sample) {
            return ['status' => 'refused', 'reason' => __('The count runs when the board election closes. A guide counts only a sample election in practice.')];
        }
        $names = array_column(self::candidates((string) $race->id), 'name', 'id');
        // The ballots are read by the tabulation recorder, the one lawful reader for a count. This file never opens a ballot.
        $result = app(VoteCountingService::class)->countStv(app(TabulationRecorder::class)->countInput($race));

        return ['status' => 'accepted', 'count' => CivicFiling::displayOf($result, $names)];
    }

    /** @return array{0: int, 1: int} the first worker seat and parity thresholds in force for the place */
    public static function thresholds(string $place): array
    {
        $s = app(SettingsResolver::class);

        return [$s->resolveInt($place, 'worker_rep_min_employees', 100), $s->resolveInt($place, 'worker_rep_parity_employees', 2000)];
    }

    public static function sideKey(string $electorate): string
    {
        return $electorate === ElectionRace::ELECTORATE_WORKERS ? 'be_side_worker' : 'be_side_owner';
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
