<?php

namespace App\Services\Maps;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\InstitutionMap;
use App\Models\Judiciary;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\Organization;
use App\Models\User;
use App\Services\ChamberVoteService;
use App\Services\Organizations\OrgDelegationService;
use App\Services\PublicRecordService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Maps as a general feature (work row W-0711, operator ruling subject-courts = A): a legislature, a court,
 * a municipal area of a place and an organization may each hold maps, each with its purpose.
 *
 * What a map is: named areas, each a list of whole places. No boundary is cut or drawn and no map data
 * is changed. A place is in one area of a map, and a map never holds a place and a place inside it.
 * A map changes no election district and no seat.
 *
 * Who decides: a member of the legislature of the place moves the map of a court, of the legislature or of a
 * municipal area (F-LEG-054). The map of a court's areas is adopted by two thirds of all serving members in
 * each chamber (operator ruling 2026-12-23, court-map-votes). The map of the legislature or of a municipal
 * area is adopted by the ordinary majority of all serving members in each chamber. The agent of an
 * organization records the map of the organization (F-ORG-015), and it holds at once. An adopted map takes
 * the place of the active map of the same holder with the same purpose. The earlier map stays on record as
 * archived. An adopted map is a public record only (ruling court-map-effect): it changes no district, no
 * seat and no assignment of a case.
 */
class InstitutionMaps
{
    public const FORM = 'F-LEG-054';

    public const ORG_FORM = 'F-ORG-015';

    public const KIND = 'institution_map';

    public const VOTE_TYPE = 'procedural_motion';

    /**
     * The basis of the vote by holder. A court map takes two thirds of all serving members in each chamber
     * (operator ruling 2026-12-23, court-map-votes). Every other holder keeps the basis of the vote type.
     */
    public const BASIS_BY_HOLDER = [InstitutionMap::HOLDER_COURT => 'supermajority'];

    /** Bounds of one map. */
    public const MAX_AREAS = 60;

    public const MAX_PLACES = 1000;

    /** The levels a walk up the places may take. */
    private const MAX_LEVELS = 32;

    public function __construct(
        private readonly ChamberVoteService $votes,
        private readonly PublicRecordService $records,
        private readonly OrgDelegationService $delegation,
    ) {}

    // ── the two acts ─────────────────────────────────────────────────────────

    /**
     * F-LEG-054: a member moves a map. A chamber vote opens; the map is not in force before it is adopted.
     *
     * @param  array<string, mixed>  $payload  holder_type, holder_id, purpose, name, description?, areas
     * @return array{map_id: string, proposal_id: string, vote_id: string}
     */
    public function propose(Legislature $legislature, LegislatureMember $proposer, array $payload): array
    {
        $place = (string) $legislature->jurisdiction_id;
        $type = (string) ($payload['holder_type'] ?? '');
        $holder = $this->uuid($payload['holder_id'] ?? null);
        $of = match ($type) {
            InstitutionMap::HOLDER_COURT => $holder !== null ? $this->courtPlace($holder) : null,
            InstitutionMap::HOLDER_LEGISLATURE => $holder === (string) $legislature->id ? $place : null,
            InstitutionMap::HOLDER_PLACE => $holder,
            default => null,
        };
        if ($of === null || $of !== $place) {
            throw $this->refuse(__('A legislature decides on the maps of its own place: its court, itself, or a municipal area.'), self::FORM);
        }

        $map = $this->write($payload, $type, (string) $holder, $place, (string) $proposer->user_id, InstitutionMap::STATUS_PROPOSED, self::FORM);
        $proposal = ChamberVoteProposal::create([
            'legislature_id' => $legislature->id,
            'proposal_kind' => self::KIND,
            'payload' => ['map_id' => (string) $map->id, 'name' => $map->name, 'purpose' => $map->purpose],
            'proposed_by_member_id' => $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);
        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: self::VOTE_TYPE,
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
            basisOverride: self::BASIS_BY_HOLDER[$type] ?? null,
        );
        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();
        $map->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['map_id' => (string) $map->id, 'proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id];
    }

    /**
     * The effect of an adopted vote (ChamberActService::applyProposalAdoption).
     *
     * @return array{0: string, 1: string}
     */
    public function adopt(ChamberVoteProposal $proposal, ChamberVote $vote): array
    {
        $map = InstitutionMap::query()->whereKey((string) (((array) $proposal->payload)['map_id'] ?? ''))->lockForUpdate()->firstOrFail();
        if ($map->status !== InstitutionMap::STATUS_PROPOSED) {
            return ['institution_maps', (string) $map->id];
        }
        $this->activate($map);
        $this->records->publish(
            kind: 'act',
            title: 'Map adopted: '.$map->name,
            body: 'Purpose: '.$map->purpose.'. Adopted by a vote of the legislature (F-LEG-054).',
            attrs: [
                'jurisdiction_id' => $map->jurisdiction_id !== null ? (string) $map->jurisdiction_id : null,
                'legislature_id' => (string) $proposal->legislature_id,
                'via_form' => self::FORM,
                'subject_type' => 'institution_maps',
                'subject_id' => (string) $map->id,
            ],
        );

        return ['institution_maps', (string) $map->id];
    }

    /** The vote failed: the map never holds. */
    public function reject(ChamberVoteProposal $proposal): void
    {
        InstitutionMap::query()->whereKey((string) (((array) $proposal->payload)['map_id'] ?? ''))
            ->where('status', InstitutionMap::STATUS_PROPOSED)->update(['status' => InstitutionMap::STATUS_REJECTED, 'updated_at' => now()]);
    }

    /**
     * F-ORG-015: the agent of an organization records where the organization works. It holds at once.
     *
     * @param  array<string, mixed>  $payload  organization_id, purpose, name, description?, areas
     * @return array{map_id: string}
     */
    public function record(User $actor, array $payload): array
    {
        $id = $this->uuid($payload['organization_id'] ?? null);
        $org = $id !== null ? Organization::query()->find($id) : null;
        if ($org === null) {
            throw $this->refuse(__('Name the organization of the map.'), self::ORG_FORM);
        }
        if (! $this->mayRecord($actor, $org)) {
            throw $this->refuse(__('Only the agent of the organization records its map.'), self::ORG_FORM);
        }
        $map = $this->write($payload, InstitutionMap::HOLDER_ORGANIZATION, (string) $org->id, null, (string) $actor->getKey(), InstitutionMap::STATUS_PROPOSED, self::ORG_FORM);
        $this->activate($map);

        return ['map_id' => (string) $map->id];
    }

    /** The agent of a working organization. No task bucket covers a map, so a staff grant does not. */
    public function mayRecord(?User $actor, Organization $org): bool
    {
        return $actor !== null && (string) $org->status !== Organization::STATUS_DISSOLVED && $this->delegation->mayPerform($org, $actor, 'maps');
    }

    // ── reading ──────────────────────────────────────────────────────────────

    /**
     * The maps of one holder, the active ones first. At most 40, with every area and place of each.
     *
     * @return list<array<string, mixed>>
     */
    public function of(string $type, string $holderId): array
    {
        $maps = InstitutionMap::query()->where('holder_type', $type)->where('holder_id', $holderId)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'proposed' THEN 1 ELSE 2 END")->orderByDesc('created_at')->limit(40)->get();
        $ids = $maps->pluck('id')->all();
        $areas = $ids === [] ? collect() : DB::table('institution_map_areas')->whereIn('map_id', $ids)->orderBy('position')->get(['id', 'map_id', 'name'])->groupBy('map_id');
        $places = $ids === [] ? collect() : DB::table('institution_map_places as p')->join('jurisdictions as j', 'j.id', '=', 'p.jurisdiction_id')
            ->whereIn('p.map_id', $ids)->orderBy('j.name')->get(['p.area_id', 'j.id', 'j.name', 'j.slug'])->groupBy('area_id');

        return $maps->map(fn (InstitutionMap $m) => [
            'id' => (string) $m->id, 'name' => $m->name, 'purpose' => $m->purpose, 'description' => $m->description, 'status' => $m->status,
            'adopted_at' => $m->adopted_at?->toIso8601String(), 
            'areas' => ($areas[(string) $m->id] ?? collect())->map(fn ($a) => [
                'id' => (string) $a->id, 'name' => $a->name,
                'places' => ($places[(string) $a->id] ?? collect())->map(fn ($p) => ['id' => (string) $p->id, 'name' => $p->name, 'href' => '/jurisdictions/'.$p->slug])->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function write(array $payload, string $type, string $holder, ?string $place, string $by, string $status, string $form): InstitutionMap
    {
        $purpose = $this->line($payload['purpose'] ?? null, 120);
        $name = $this->line($payload['name'] ?? null, 160);
        if ($purpose === '' || $name === '') {
            throw $this->refuse(__('A map states its name and its purpose.'), $form);
        }
        $areas = $this->areas($payload['areas'] ?? null, $place, $form);

        return DB::transaction(function () use ($payload, $type, $holder, $place, $by, $status, $purpose, $name, $areas) {
            $map = InstitutionMap::create([
                'holder_type' => $type, 'holder_id' => $holder, 'jurisdiction_id' => $place, 'purpose' => $purpose, 'name' => $name,
                'description' => $this->text($payload['description'] ?? null), 'status' => $status, 'created_by_user_id' => $by,
            ]);
            $areaRows = $placeRows = [];
            foreach ($areas as $i => $area) {
                $areaId = (string) Str::uuid();
                $areaRows[] = ['id' => $areaId, 'map_id' => (string) $map->id, 'name' => $area['name'], 'position' => $i + 1];
                foreach ($area['places'] as $id) {
                    $placeRows[] = ['id' => (string) Str::uuid(), 'map_id' => (string) $map->id, 'area_id' => $areaId, 'jurisdiction_id' => $id];
                }
            }
            DB::table('institution_map_areas')->insert($areaRows);
            foreach (array_chunk($placeRows, 200) as $chunk) {
                DB::table('institution_map_places')->insert($chunk);
            }

            return $map;
        });
    }

    /**
     * The areas of the filing, checked: named, not empty, real places, each place once, no place inside
     * another place of the map, and (for a map of a place) every place at or inside that place.
     *
     * @return list<array{name: string, places: list<string>}>
     */
    private function areas(mixed $given, ?string $within, string $form): array
    {
        $out = $seen = [];
        foreach (is_array($given) ? array_values($given) : [] as $area) {
            $name = is_array($area) ? $this->line($area['name'] ?? null, 160) : '';
            $ids = [];
            foreach (is_array($area) && is_array($area['places'] ?? null) ? $area['places'] : [] as $raw) {
                $id = $this->uuid($raw);
                if ($id === null) {
                    throw $this->refuse(__('A place of this map is not on this box.'), $form);
                }
                if (isset($seen[$id])) {
                    throw $this->refuse(__('A place is in one area of a map only.'), $form);
                }
                $seen[$id] = true;
                $ids[] = $id;
            }
            if ($name === '' || $ids === []) {
                throw $this->refuse(__('Each area of a map has a name and at least one place.'), $form);
            }
            $out[] = ['name' => $name, 'places' => $ids];
        }
        if ($out === []) {
            throw $this->refuse(__('A map has at least one area.'), $form);
        }
        if (count($out) > self::MAX_AREAS || count($seen) > self::MAX_PLACES) {
            throw $this->refuse(trans_choice('{1} A map has at most :areas area and :places places.|[2,*] A map has at most :areas areas and :places places.', self::MAX_AREAS, ['areas' => self::MAX_AREAS, 'places' => self::MAX_PLACES]), $form);
        }
        $this->assertPlaces(array_keys($seen), $within, $form);

        return $out;
    }

    /** One read for each level up, over the places of the map only. */
    private function assertPlaces(array $ids, ?string $within, string $form): void
    {
        $chosen = array_fill_keys(array_map('strval', $ids), true);
        /** @var array<string, ?string> $parent */
        $parent = [];
        $level = array_keys($chosen);
        for ($i = 0; $level !== [] && $i < self::MAX_LEVELS; $i++) {
            $rows = [];
            foreach (array_chunk($level, 500) as $chunk) {
                foreach (DB::table('jurisdictions')->whereIn('id', $chunk)->whereNull('deleted_at')->get(['id', 'parent_id']) as $row) {
                    $rows[(string) $row->id] = $row->parent_id !== null ? (string) $row->parent_id : null;
                }
            }
            if ($i === 0 && count($rows) !== count($chosen)) {
                throw $this->refuse(__('A place of this map is not on this box.'), $form);
            }
            $parent += $rows;
            $level = array_values(array_unique(array_filter($rows, fn ($p) => $p !== null && ! array_key_exists($p, $parent))));
        }
        foreach (array_keys($chosen) as $id) {
            $inside = $within === null || $id === $within;
            for ($at = $parent[$id] ?? null, $i = 0; $at !== null && $i < self::MAX_LEVELS; $at = $parent[$at] ?? null, $i++) {
                if (isset($chosen[$at])) {
                    throw $this->refuse(__('A map does not hold a place and a place inside it.'), $form);
                }
                $inside = $inside || $at === $within;
            }
            if (! $inside) {
                throw $this->refuse(__('Every place of this map is at or inside the place that decides on it.'), $form);
            }
        }
    }

    private function activate(InstitutionMap $map): void
    {
        DB::transaction(function () use ($map) {
            InstitutionMap::query()->where('holder_type', $map->holder_type)->where('holder_id', $map->holder_id)
                ->where('status', InstitutionMap::STATUS_ACTIVE)->whereRaw('lower(purpose) = lower(?)', [$map->purpose])
                ->update(['status' => InstitutionMap::STATUS_ARCHIVED, 'archived_at' => now(), 'updated_at' => now()]);
            $map->forceFill(['status' => InstitutionMap::STATUS_ACTIVE, 'adopted_at' => now()])->save();
        });
    }

    private function courtPlace(string $courtId): ?string
    {
        $court = Judiciary::query()->whereKey($courtId)->where('status', '!=', Judiciary::STATUS_DISSOLVED)->first(['id', 'jurisdiction_id']);

        return $court !== null ? (string) $court->jurisdiction_id : null;
    }

    private function uuid(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    private function line(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), 0, $max) : '';
    }

    private function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? mb_substr(trim((string) $value), 0, 4000) : '';

        return $text !== '' ? $text : null;
    }

    private function refuse(string $message, string $form): ConstitutionalViolation
    {
        return new ConstitutionalViolation($message, 'CGA Forms Catalog ('.$form.')');
    }
}
