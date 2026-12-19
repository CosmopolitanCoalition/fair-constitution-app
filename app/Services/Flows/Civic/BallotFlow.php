<?php

namespace App\Services\Flows\Civic;

use App\Domain\Ballots\BallotBox;
use App\Domain\Counting\BallotSet;
use App\Domain\Counting\CountInput;
use App\Models\BallotEnvelope;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\VoteCountingService;
use App\Support\CommunityMode;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF3-B: the services of the ranked-ballot flow (resources/flows/ranked-ballot.json).
 *
 *   ballot.race   (read) the race the person may vote in now: an election in its ranked window
 *                 whose race footprint holds an active residency of the person, matched as the
 *                 ballot page matches it (RaceFootprint: deepest residency first, a district race
 *                 before an at-large one). Answers the race, its seats and its finalists, or why
 *                 there is nothing to cast: none open, or already voted (one person, one vote).
 *                 In practice it sees only the scenario's sample election. With several races
 *                 open it answers the race chosen on the which-race step, or `many` before that.
 *   ballot.races  (read) every race open to the person now, for the which-race step.
 *   ballot.tally  (practice only) the count of the sample race, as the count at the end of an
 *                 election runs it: the ballots decrypted by BallotBox::decryptForCount and counted
 *                 by VoteCountingService::countStv (Droop quota, Gregory transfers). It refuses
 *                 outside a rehearsal and for any race the scenario did not make. A real count runs
 *                 only when an election closes (ElectionLifecycleService), never from a flow.
 *
 * The ranking itself never passes through here: the cast step files F-IND-007 with the rankings
 * sealed (FlowActs::sealedValues), and the run keeps only that the step was done.
 */
final class BallotFlow
{
    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'ballot.race' => $this->race($holder, $payload),
            'ballot.races' => $this->races($holder),
            'ballot.tally' => $this->tally($payload),
        };
    }

    /**
     * The race of the run. One open race: that race. Several: the race the person chose on the
     * which-race step (answers.which.race_id), when it is one of them; before the choice the answer
     * says `many` and names no race. A race the person already voted in is not open to them.
     */
    private function race(FlowHolder $holder, array $payload): array
    {
        $practice = Rehearsal::open();
        $tag = $practice ? ['practice' => true] : [];
        $all = $this->footprint($holder);
        if ($all === null) {
            return ['status' => 'read', 'open' => false, 'why' => 'none'] + $tag;
        }
        $open = array_values(array_filter($all, fn ($r) => ! $r->voted));
        if ($open === []) {
            return $all === [] ? ['status' => 'read', 'open' => false, 'why' => 'none'] + $tag
                : $this->describe($all[0], $practice) + ['open' => false, 'why' => 'voted'];
        }
        $chosen = $payload['answers']['which']['race_id'] ?? null;
        $race = count($open) === 1 ? $open[0] : (array_values(array_filter($open, fn ($r) => (string) $r->id === $chosen))[0] ?? null);
        if ($race === null) {
            return ['status' => 'read', 'open' => true, 'many' => true, 'count' => count($open)] + $tag;
        }

        return $this->describe($race, $practice) + ['open' => true, 'many' => count($open) > 1,
            'candidates' => $this->finalists((string) $race->id, $practice)];
    }

    /** The races open to the person now, for the which-race step: place, seats and close, no candidates. */
    private function races(FlowHolder $holder): array
    {
        $practice = Rehearsal::open();
        $open = array_values(array_filter($this->footprint($holder) ?? [], fn ($r) => ! $r->voted));

        return ['status' => 'read', 'races' => array_map(fn ($r) => $this->describe($r, $practice), $open)] + ($practice ? ['practice' => true] : []);
    }

    /**
     * Every race the person may vote in now: an election in its ranked window whose race footprint
     * holds an active residency of the person, as the ballot page matches it (RaceFootprint: deepest
     * residency first, a district race before an at-large one), each once. Null in a practice world
     * that holds no sample election.
     *
     * @return list<object>|null
     */
    private function footprint(FlowHolder $holder): ?array
    {
        $only = Rehearsal::open() ? CivicWorlds::practiceElections() : null;
        if ($only === []) {
            return null;
        }
        $uid = (string) $holder->userId();
        $q = DB::table('election_races as er')
            ->join('elections as e', 'e.id', '=', 'er.election_id')
            ->leftJoin('legislature_district_jurisdictions as ldj', 'ldj.district_id', '=', 'er.district_id')
            ->leftJoin('legislature_type_b_panel_jurisdictions as ltbpj', 'ltbpj.panel_id', '=', 'er.type_b_panel_id')
            ->join('residency_confirmations as rc', function ($j) use ($uid) {
                $j->where('rc.user_id', '=', $uid)->where('rc.is_active', '=', true)
                    ->whereRaw('rc.jurisdiction_id = COALESCE(ldj.jurisdiction_id, ltbpj.jurisdiction_id, er.jurisdiction_id)');
            })
            ->where('e.status', Election::STATUS_RANKED_OPEN)
            ->whereNull('er.deleted_at')->whereNull('e.deleted_at');
        if ($only !== null) {
            $q->whereIn('e.id', $only);
        }
        $rows = $q->orderByRaw('rc.depth ASC NULLS LAST')->orderByRaw('(er.district_id IS NULL) ASC')->orderBy('er.id')
            ->get(['er.id', 'er.election_id', 'er.jurisdiction_id', 'er.seats', 'e.ranked_closes_at'])
            ->unique('id')->values()->all();
        $voted = $rows === [] ? [] : BallotEnvelope::query()->whereIn('race_id', array_map(fn ($r) => (string) $r->id, $rows))
            ->where('user_id', $uid)->where('kind', BallotEnvelope::KIND_RANKED)->pluck('race_id')->map(fn ($v) => (string) $v)->all();
        foreach ($rows as $r) {
            $r->voted = in_array((string) $r->id, $voted, true);
        }

        return $rows;
    }

    /** The plain facts of a race: its ids, place, seats and close. */
    private function describe(object $race, bool $practice): array
    {
        $place = (string) (DB::table('jurisdictions')->where('id', $race->jurisdiction_id)->value('name') ?? '');

        return ['status' => 'read', 'race_id' => (string) $race->id, 'election_id' => (string) $race->election_id,
            'jurisdiction_id' => (string) $race->jurisdiction_id, 'place' => $place, 'seats' => (int) $race->seats,
            'closes_at' => $race->ranked_closes_at !== null ? (string) $race->ranked_closes_at : null] + ($practice ? ['practice' => true] : []);
    }

    /**
     * The finalists in the order the ballot page lists them when no standings are frozen. A real
     * community lists real people only (CommunityMode, as on the ballot page); a sample election
     * lists its sample candidates.
     *
     * @return list<array{id: string, name: string}>
     */
    private function finalists(string $raceId, bool $practice): array
    {
        $q = DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id');
        if (! $practice) {
            $q = CommunityMode::joinedUsers($q, 'u');
        }

        return $q->where('c.race_id', $raceId)->where('c.status', Candidacy::STATUS_FINALIST)->whereNull('c.deleted_at')
            ->orderBy('c.validated_at')->orderBy('c.id')->get(['c.id', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name)])->values()->all();
    }

    private function tally(array $payload): array
    {
        $raceId = $payload['race_id'] ?? null;
        $race = is_string($raceId) ? ElectionRace::query()->find($raceId) : null;
        if ($race === null || ! in_array((string) $race->election_id, CivicWorlds::practiceElections(), true)) {
            return ['status' => 'refused', 'reason' => 'The count runs when an election closes. A flow counts only a sample election in practice.'];
        }
        $names = DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id')->where('c.race_id', (string) $race->id)
            ->whereIn('c.status', [Candidacy::STATUS_FINALIST])->get(['c.id', 'u.name', 'u.display_name'])
            ->mapWithKeys(fn ($r) => [(string) $r->id => (string) ($r->display_name ?: $r->name)])->all();
        $ids = array_keys($names);
        sort($ids, SORT_STRING);
        $ballots = BallotSet::fromRankings(app(BallotBox::class)->decryptForCount($race));
        $result = app(VoteCountingService::class)->countStv(new CountInput($ids, (int) $race->seats, $ballots, [],
            hash('sha256', 'practice|'.$race->id)));

        return ['status' => 'accepted', 'count' => CivicFiling::displayOf($result, $names)];
    }
}
