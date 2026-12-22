<?php

namespace App\Services\Legislature;

use App\Models\Candidacy;
use App\Models\ClockTimer;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\Vacancy;
use App\Services\AuditService;
use App\Services\ClockService;
use App\Services\ElectionLifecycleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0712, operator ruling 2026-12-20 (rubric zero-panel-seats-serving-members):
 * a place voted for no panel seats (Type B, equal seats per member place) while panel
 * members serve. They keep their seats until the next general election of the chamber.
 * Then the seats end.
 *
 *   - onSettingApplied: the day the amendment passes. Nobody loses a seat. A general
 *     election that still takes candidates loses its panel races. Its candidates go back
 *     to "registered" with no race, so the board can place them in another race of the
 *     same election: the right to stand is kept (Art. I). An election past its finalist
 *     cutoff has a fixed ballot and runs as published; the panel members it elects serve
 *     until the general election after it.
 *   - atGeneralElection: the certification of a general election, after the outgoing
 *     members left. No panel member serves any more: the open vacancies of panel seats
 *     close, a special election for one is cancelled, and the chamber is sized to its
 *     district seats, before the next election is opened.
 *   - The way back: when the place votes for panel seats again before the general election,
 *     the panel races return to the election.
 *
 * One chamber is read and written. No other legislature is touched.
 */
final class PanelSeatsEnd
{
    /** A general election in one of these phases still takes candidates. */
    private const TAKES_CANDIDATES = [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN];

    /** An election in one of these phases holds no ballots and can be cancelled. */
    private const BEFORE_BALLOTS = [Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN, Election::STATUS_FINALIST_CUTOFF];

    public function __construct(
        private readonly TypeBResize $resize,
        private readonly ElectionLifecycleService $lifecycle,
        private readonly ClockService $clocks,
        private readonly AuditService $audit,
    ) {}

    /**
     * The setting type_b_seats_per_child of a place changed: its chamber is sized again and
     * the panel races of its open general election follow.
     *
     * @return array<string, mixed> the answer of TypeBResize
     */
    public function onSettingApplied(string $jurisdictionId): array
    {
        return DB::transaction(function () use ($jurisdictionId) {
            $legislature = Legislature::query()
                ->where('jurisdiction_id', $jurisdictionId)
                ->where('status', '!=', 'dissolved')
                ->orderByDesc('created_at')
                ->first();
            if ($legislature === null) {
                return ['status' => 'none', 'reason' => 'no_legislature'];
            }

            if (TypeBResize::choseZero($jurisdictionId)) {
                $this->withdrawRaces($legislature);

                return $this->resize->resize((string) $legislature->id);
            }

            $result = $this->resize->resize((string) $legislature->id);
            $this->returnRaces($legislature->refresh());

            return $result;
        });
    }

    /**
     * The term boundary of a chamber whose place chose no panel seats.
     *
     * @return array<string, mixed>|null the answer of TypeBResize, or null when nothing ends here
     */
    public function atGeneralElection(Legislature $legislature): ?array
    {
        if ((int) $legislature->type_b_seats === 0 || ! TypeBResize::choseZero((string) $legislature->jurisdiction_id)) {
            return null;
        }

        // The ballot of this election was fixed before the amendment: its panel members serve this term.
        $serving = LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->where('seat_type', 'b')
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->exists();
        if ($serving) {
            return ['status' => 'waiting', 'reason' => 'serving_members', 'legislature_id' => (string) $legislature->id];
        }

        $before = (int) $legislature->type_b_seats;
        $closed = $this->closeVacancies($legislature);
        $result = $this->resize->resize((string) $legislature->id);
        $legislature->refresh();

        $this->audit->append(
            module: 'legislature',
            event: 'panel_seats.ended',
            payload: [
                'legislature_id'   => (string) $legislature->id,
                'type_b_before'    => $before,
                'type_b_after'     => (int) $legislature->type_b_seats,
                'vacancies_closed' => $closed,
                'citation'         => 'Art. V §3',
            ],
            ref: 'F-ELB-004',
            jurisdictionId: (string) $legislature->jurisdiction_id,
        );

        return $result;
    }

    /** The panel races of the general election that still takes candidates are taken out. */
    private function withdrawRaces(Legislature $legislature): void
    {
        foreach ($this->openGenerals($legislature) as $election) {
            $races = $election->races()->where('seat_kind', ElectionRace::SEAT_KIND_TYPE_B)->get();
            if ($races->isEmpty()) {
                continue;
            }
            $ids = $races->pluck('id')->all();

            // The candidates stay in the election. The board places each one in a race again.
            $moved = Candidacy::query()
                ->whereIn('race_id', $ids)
                ->whereIn('status', [Candidacy::STATUS_REGISTERED, Candidacy::STATUS_VALIDATED, Candidacy::STATUS_IN_POOL])
                ->update([
                    'race_id' => null,
                    'status' => Candidacy::STATUS_REGISTERED,
                    'validated_at' => null,
                    'validated_by_member_id' => null,
                    'updated_at' => now(),
                ]);

            ElectionRace::query()->whereIn('id', $ids)->update(['status' => Election::STATUS_CANCELLED, 'updated_at' => now()]);
            ElectionRace::query()->whereIn('id', $ids)->delete();

            $this->record($election, 'election.panel_races_withdrawn', ['race_ids' => $ids, 'candidates_kept' => $moved]);
        }
    }

    /**
     * The place chose panel seats again. A general election that lost its panel races gets
     * them back, in the shape of the race plan of the chamber as it is now.
     */
    private function returnRaces(Legislature $legislature): void
    {
        foreach ($this->openGenerals($legislature) as $election) {
            $withdrawn = ElectionRace::onlyTrashed()
                ->where('election_id', $election->id)
                ->where('seat_kind', ElectionRace::SEAT_KIND_TYPE_B)
                ->where('status', Election::STATUS_CANCELLED)
                ->get()
                ->keyBy(fn (ElectionRace $r) => (string) ($r->type_b_panel_id ?? $r->jurisdiction_id));
            if ($withdrawn->isEmpty() || $election->races()->where('seat_kind', ElectionRace::SEAT_KIND_TYPE_B)->exists()) {
                continue;
            }

            $spec = $this->lifecycle->racePlan($legislature)['kinds']['type_b'] ?? null;
            $units = match ($spec['mode'] ?? null) {
                'children' => collect($spec['children'])->map(fn ($c) => ['panel' => null, 'place' => (string) $c->jurisdiction_id, 'seats' => (int) $c->seats]),
                'panels' => collect($spec['panels'])->map(fn ($p) => ['panel' => (string) $p->id, 'place' => (string) $legislature->jurisdiction_id, 'seats' => (int) $p->seats]),
                default => collect(),
            };
            if ($units->isEmpty()) {
                continue;
            }

            // The number of finalists per seat is the one the withdrawn races published.
            $first = $withdrawn->first();
            $perSeat = max(1, intdiv((int) $first->finalist_count, max(1, (int) $first->seats)));

            $ids = [];
            foreach ($units as $unit) {
                $race = $withdrawn->get($unit['panel'] ?? $unit['place']) ?? new ElectionRace([
                    'election_id' => $election->id,
                    'type_b_panel_id' => $unit['panel'],
                    'jurisdiction_id' => $unit['place'],
                    'seat_kind' => ElectionRace::SEAT_KIND_TYPE_B,
                    'electorate_type' => ElectionRace::ELECTORATE_RESIDENTS,
                ]);
                $race->forceFill([
                    'seats' => $unit['seats'],
                    'finalist_count' => $perSeat * $unit['seats'],
                    'status' => $election->status,
                    'deleted_at' => null,
                ])->save();
                $ids[] = (string) $race->id;
            }

            $this->record($election, 'election.panel_races_returned', ['race_ids' => $ids]);
        }
    }

    /** @return Collection<int, Election> */
    private function openGenerals(Legislature $legislature): Collection
    {
        return Election::query()
            ->where('legislature_id', $legislature->id)
            ->where('kind', Election::KIND_GENERAL)
            ->whereIn('status', self::TAKES_CANDIDATES)
            ->lockForUpdate()
            ->get();
    }

    /**
     * The vacancies of the panel seats close: there is no seat to fill. A special election
     * that holds ballots already cannot be cancelled; its certification seats nobody
     * (CertificationService reads the status of the vacancy).
     *
     * @return list<string> the vacancies that closed
     */
    private function closeVacancies(Legislature $legislature): array
    {
        $open = Vacancy::query()
            ->where('legislature_id', $legislature->id)
            ->whereNotIn('status', [Vacancy::STATUS_FILLED, Vacancy::STATUS_SEAT_ENDED])
            ->get();
        $closed = [];

        foreach ($open as $vacancy) {
            $panelSeat = $vacancy->seat_type === 'legislature_members'
                ? LegislatureMember::query()->whereKey($vacancy->seat_id)->value('seat_type') === 'b'
                : ElectionRace::query()->whereKey($vacancy->seat_id)->value('seat_kind') === ElectionRace::SEAT_KIND_TYPE_B;
            if (! $panelSeat) {
                continue;
            }

            $special = $vacancy->special_election_id !== null ? Election::query()->find($vacancy->special_election_id) : null;
            if ($special !== null && in_array($special->status, self::BEFORE_BALLOTS, true)) {
                $this->lifecycle->cancel($special, 'the panel seats of the chamber ended at its general election');
            }

            $timers = ClockTimer::query()->armed()
                ->where('clock_id', 'CLK-04')
                ->where('subject_type', 'vacancy')
                ->where('subject_id', $vacancy->id)
                ->get();
            foreach ($timers as $timer) {
                $this->clocks->cancel($timer, 'the panel seat ended');
            }

            $vacancy->forceFill(['status' => Vacancy::STATUS_SEAT_ENDED])->save();
            $closed[] = (string) $vacancy->id;
        }

        return $closed;
    }

    private function record(Election $election, string $event, array $payload): void
    {
        $this->audit->append(
            module: 'elections',
            event: $event,
            payload: ['election_id' => (string) $election->id, 'citation' => 'Art. V §3'] + $payload,
            ref: 'F-LEG-031',
            jurisdictionId: (string) $election->jurisdiction_id,
        );
    }
}
