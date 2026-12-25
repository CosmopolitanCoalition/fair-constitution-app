<?php

namespace App\Services\Activation;

use App\Models\Jurisdiction;
use App\Models\Legislature;
use App\Models\User;
use App\Services\ActivationService;
use App\Services\AuditService;
use App\Services\SettingsResolver;
use App\Support\CivicPopulation;
use App\Support\CommunityMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1094 (ruling chamber-size-few-residents, 2026-12-20).
 *
 * A place has two numbers of people. The map population is the real-world count of the map
 * data. The people on the mesh are the confirmed residents of the place on this mesh. The
 * maps made from the map population stay: they are the ideal maps and the founding maps.
 * A place with no active government shows them marked as a simulation.
 *
 * When the people of a forming government reach a number that needs more seats, districts or
 * a panel, the place gets one notice per need. The notice names the suggested founding map
 * (the map of the legislature made from the map data). The place accepts it, or says it makes
 * its own map through its election board.
 *
 * This class reads the seat law and writes no seat, no district and no map row. The number of
 * seats for a number of people is ActivationService::cubeRootSeats, the one owner of that law.
 */
class FoundingNotices
{
    public const TABLE = 'place_founding_notices';

    public const NEED_SEATS = 'seats';
    public const NEED_DISTRICTS = 'districts';
    public const NEED_PANEL = 'panel';

    public const STATUS_OPEN = 'open';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_OWN_MAP = 'own_map';

    /** Activation states of a government that forms. */
    private const FORMING_STATES = ['critical_population', 'bootstrapping'];

    public function __construct(
        private readonly AuditService $audit,
        private readonly SettingsResolver $settings,
    ) {}

    /**
     * The needs of a number of people, in the order they arrive.
     *
     * seats: the seat law gives the people more seats than the smallest chamber.
     * districts: the seat law gives the people more seats than one district may hold.
     * panel: people are confirmed in two or more of the places directly inside.
     *
     * @return list<string>
     */
    public static function needs(int $people, int $childrenWithPeople, int $floor, int $ceiling): array
    {
        $seats = ActivationService::cubeRootSeats($people, $floor);
        $needs = [];
        if ($childrenWithPeople >= 2) {
            $needs[] = self::NEED_PANEL;
        }
        if ($seats > $floor) {
            $needs[] = self::NEED_SEATS;
        }
        if ($seats > $ceiling) {
            $needs[] = self::NEED_DISTRICTS;
        }

        return $needs;
    }

    /** True when the place has a government in office: its maps are in use, not a simulation. */
    public function hasActiveGovernment(string $jurisdictionId): bool
    {
        $state = DB::table('jurisdiction_activations')
            ->where('jurisdiction_id', $jurisdictionId)->whereNull('deleted_at')->value('state');
        if ($state === 'self_governing') {
            return true;
        }

        return Legislature::ofPlace($jurisdictionId, seatedOnly: true) !== null;
    }

    /** True when a government of the place forms: it has started and is not yet in office. */
    public function isForming(string $jurisdictionId): bool
    {
        if ($this->hasActiveGovernment($jurisdictionId)) {
            return false;
        }
        $state = DB::table('jurisdiction_activations')
            ->where('jurisdiction_id', $jurisdictionId)->whereNull('deleted_at')->value('state');

        return in_array($state, self::FORMING_STATES, true)
            || Legislature::ofPlace($jurisdictionId)?->status === Legislature::STATUS_FORMING;
    }

    /**
     * Look at the people of a forming place and file each notice that is due and not yet filed.
     * Safe to call again: one row per place and need. $people is the exact count when the
     * caller has it; with none, the figure a page shows is read (one primary-key read).
     *
     * @return list<string> the needs filed by this call
     */
    public function evaluate(string $jurisdictionId, ?int $people = null): array
    {
        if (! $this->isForming($jurisdictionId)) {
            return [];
        }

        $people ??= CivicPopulation::forDisplay($jurisdictionId);
        if ($people < 2) {
            return [];
        }

        $floor = $this->settings->resolveInt($jurisdictionId, 'legislature_min_seats', 5);
        $ceiling = $this->settings->resolveInt($jurisdictionId, 'legislature_max_seats', 9);
        $due = self::needs($people, $this->childrenWithPeople($jurisdictionId), $floor, $ceiling);
        if ($due === []) {
            return [];
        }

        $filed = DB::table(self::TABLE)->where('jurisdiction_id', $jurisdictionId)->pluck('need')->all();
        $new = array_values(array_diff($due, $filed));
        if ($new === []) {
            return [];
        }

        $legislature = Legislature::ofPlace($jurisdictionId);
        $mapId = $legislature !== null ? $this->suggestedMapId((string) $legislature->id) : null;
        $seats = ActivationService::cubeRootSeats($people, $floor);
        $made = [];

        foreach ($new as $need) {
            $inserted = DB::table(self::TABLE)->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'jurisdiction_id' => $jurisdictionId,
                'legislature_id' => $legislature !== null ? (string) $legislature->id : null,
                'need' => $need,
                'people_at_notice' => $people,
                'seats_for_people' => $seats,
                'suggested_map_id' => $mapId,
                'status' => self::STATUS_OPEN,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                continue; // another request filed it first
            }
            $made[] = $need;
            $this->audit->append(
                module: 'activation',
                event: 'founding_notice.filed',
                payload: ['need' => $need, 'people' => $people, 'seats_for_people' => $seats, 'suggested_map_id' => $mapId],
                ref: 'CLK-06',
                jurisdictionId: $jurisdictionId,
            );
        }

        return $made;
    }

    /** The place accepts the suggested founding map. The map itself is not changed. */
    public function accept(string $noticeId, User $actor): object
    {
        return $this->decide($noticeId, $actor, self::STATUS_ACCEPTED);
    }

    /** The place makes its own map through its election board. The notice closes. */
    public function ownMap(string $noticeId, User $actor): object
    {
        return $this->decide($noticeId, $actor, self::STATUS_OWN_MAP);
    }

    private function decide(string $noticeId, User $actor, string $status): object
    {
        $row = DB::table(self::TABLE)->where('id', $noticeId)->first();
        abort_if($row === null, 404);
        abort_unless($this->mayDecide($actor, (string) $row->jurisdiction_id), 403, __('Only a member of the election board or of the legislature of this place answers this notice.'));
        abort_unless($row->status === self::STATUS_OPEN, 409, __('This notice has its answer already.'));
        abort_if($status === self::STATUS_ACCEPTED && $row->suggested_map_id === null, 422, __('No founding map is drawn for this place yet.'));

        $changed = DB::table(self::TABLE)->where('id', $noticeId)->where('status', self::STATUS_OPEN)->update([
            'status' => $status, 'decided_by' => (string) $actor->getKey(), 'decided_at' => now(), 'updated_at' => now(),
        ]);
        abort_if($changed === 0, 409, __('This notice has its answer already.'));

        $this->audit->append(
            module: 'activation',
            event: $status === self::STATUS_ACCEPTED ? 'founding_notice.accepted' : 'founding_notice.own_map',
            payload: ['notice_id' => $noticeId, 'need' => (string) $row->need, 'suggested_map_id' => $row->suggested_map_id],
            ref: 'CLK-06',
            jurisdictionId: (string) $row->jurisdiction_id,
        );

        return DB::table(self::TABLE)->where('id', $noticeId)->first();
    }

    /**
     * Who answers a notice for the place: a seated member of its active election board, a
     * current member of its legislature, or the operator while the board of the place is the
     * temporary first board (that board has no person as a member).
     */
    public function mayDecide(?User $actor, string $jurisdictionId): bool
    {
        if ($actor === null) {
            return false;
        }
        $userId = (string) $actor->getKey();

        $onBoard = DB::table('election_board_members as m')
            ->join('election_boards as b', 'b.id', '=', 'm.election_board_id')
            ->where('b.jurisdiction_id', $jurisdictionId)->where('b.status', 'active')->whereNull('b.deleted_at')
            ->where('m.user_id', $userId)->where('m.status', 'seated')->whereNull('m.deleted_at')
            ->exists();
        if ($onBoard) {
            return true;
        }

        $inChamber = DB::table('legislature_members as lm')
            ->join('legislatures as l', 'l.id', '=', 'lm.legislature_id')
            ->where('l.jurisdiction_id', $jurisdictionId)->whereNull('l.deleted_at')
            ->where('lm.user_id', $userId)->whereIn('lm.status', ['elected', 'seated'])->whereNull('lm.deleted_at')
            ->exists();
        if ($inChamber) {
            return true;
        }

        return (bool) $actor->is_operator && DB::table('election_boards')
            ->where('jurisdiction_id', $jurisdictionId)->where('is_bootstrap', true)
            ->where('status', 'active')->whereNull('deleted_at')
            ->exists();
    }

    /**
     * What the place page shows: the two numbers, the simulation mark and the open notices.
     * The words are made here, so the page holds none of its own.
     */
    public function forPlacePage(Jurisdiction $place, ?User $viewer, bool $hasDistrictMap): array
    {
        $id = (string) $place->id;
        $active = $this->hasActiveGovernment($id);
        $legislature = Legislature::ofPlace($id);
        $mapHref = $legislature !== null && $hasDistrictMap ? '/legislatures/'.$legislature->id.'/districts' : null;
        $may = $this->mayDecide($viewer, $id);

        $notices = DB::table(self::TABLE)->where('jurisdiction_id', $id)->orderBy('created_at')->orderBy('need')->get()
            ->map(fn ($n) => [
                'id' => (string) $n->id,
                'need' => (string) $n->need,
                'status' => (string) $n->status,
                'title' => $this->title((string) $n->need),
                'text' => $this->text($n),
                'answer' => match ((string) $n->status) {
                    self::STATUS_ACCEPTED => __('The place accepted the suggested founding map.'),
                    self::STATUS_OWN_MAP => __('The place makes its own map through its election board.'),
                    default => null,
                },
                'map_href' => $n->suggested_map_id !== null && $n->legislature_id !== null ? '/legislatures/'.$n->legislature_id.'/districts' : null,
                'can_accept' => $may && $n->status === self::STATUS_OPEN && $n->suggested_map_id !== null,
                'can_own' => $may && $n->status === self::STATUS_OPEN,
                'accept_url' => '/api/jurisdictions/'.$id.'/founding-notices/'.$n->id.'/accept',
                'own_url' => '/api/jurisdictions/'.$id.'/founding-notices/'.$n->id.'/own-map',
            ])->all();

        return [
            'title' => __('People here'),
            'fail_label' => __('The answer was not saved. Try again.'),
            'map_population' => $place->population !== null ? (int) $place->population : null,
            'mesh_people' => CivicPopulation::forDisplay($id),
            'map_label' => __('people in the map data'),
            'mesh_label' => __('people on the mesh here'),
            'simulation' => $active ? null : [
                'mark' => __('Simulation'),
                'text' => __('No government is active here. The maps of this place come from the real-world population. They are the founding maps and show as a simulation until a government is in office.'),
                'map_href' => $mapHref,
                'map_label' => __('Open the simulated maps'),
            ],
            'notices_title' => __('Notices for the government that forms'),
            'accept_label' => __('Accept the suggested founding map'),
            'own_label' => __('Make our own map through the election board'),
            'open_map_label' => __('Open the suggested founding map'),
            'notices' => $notices,
        ];
    }

    private function title(string $need): string
    {
        return match ($need) {
            self::NEED_SEATS => __('This place needs more seats'),
            self::NEED_DISTRICTS => __('This place needs districts'),
            default => __('This place needs a panel'),
        };
    }

    private function text(object $n): string
    {
        $values = ['people' => \App\Support\ReaderLanguage::number((int) $n->people_at_notice), 'seats' => \App\Support\ReaderLanguage::number((int) $n->seats_for_people)];

        return match ((string) $n->need) {
            self::NEED_SEATS => trans_choice('{1} With :people person on the mesh here, the seat rule gives :seats representatives. A suggested founding map from the real-world map is ready.|[2,*] With :people people on the mesh here, the seat rule gives :seats representatives. A suggested founding map from the real-world map is ready.', (int) $n->people_at_notice, $values),
            self::NEED_DISTRICTS => trans_choice('{1} With :people person on the mesh here, the seat rule gives :seats representatives. That is more than one district holds, so the place needs districts. A suggested founding map from the real-world map is ready.|[2,*] With :people people on the mesh here, the seat rule gives :seats representatives. That is more than one district holds, so the place needs districts. A suggested founding map from the real-world map is ready.', (int) $n->people_at_notice, $values),
            default => __('People are confirmed in two or more places inside this place. Each of those places gets equal seats on a panel. A suggested founding map from the real-world map is ready.'),
        };
    }

    /** The founding map of a legislature: its active map, else its newest draft that has districts. */
    private function suggestedMapId(string $legislatureId): ?string
    {
        $maps = DB::table('legislature_district_maps')
            ->where('legislature_id', $legislatureId)->whereNull('deleted_at')
            ->whereIn('status', ['active', 'draft'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->limit(5)
            ->pluck('id');

        foreach ($maps as $mapId) {
            if (DB::table('legislature_districts')->where('map_id', $mapId)->whereNull('deleted_at')->exists()) {
                return (string) $mapId;
            }
        }

        return null;
    }

    /** How many of the places directly inside have a confirmed resident. The read stops at two. */
    private function childrenWithPeople(string $jurisdictionId): int
    {
        return DB::table('jurisdictions as c')
            ->where('c.parent_id', $jurisdictionId)->whereNull('c.deleted_at')
            ->whereExists(fn ($q) => CommunityMode::people($q->selectRaw('1')->from('residency_confirmations as rc')
                ->whereColumn('rc.jurisdiction_id', 'c.id')->where('rc.is_active', true), 'rc.user_id'))
            ->limit(2)
            ->pluck('c.id')
            ->count();
    }
}
