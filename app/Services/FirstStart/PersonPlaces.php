<?php

namespace App\Services\FirstStart;

use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Node\FirstRun;
use App\Services\ResidencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * First start, "Where is this box" and "Your places": the places a person names. The one writer of
 * person_places.
 *
 * A place comes in one of five ways (MODES):
 *   current   the device's location (browser geolocation, after the person agreed); lat and lng
 *   coords    coordinates the person typed; lat and lng
 *   address   a typed address that the address service turned into a point; lat and lng
 *   place     a place picked from the name matches; jurisdiction_id
 *   move      on the move: a car or travel box with no fixed place
 * A point is resolved to the smallest place that holds it (PlaceChain) and then dropped: no
 * coordinates are stored.
 *
 * The first fixed place is the home. Its residency is filed through the one residency path,
 * ResidencyService::declareHome (F-IND-003, and F-IND-006 at once when the person carries an accepted
 * identity proof, a window of 0 days). A home that already holds the person's open claim is not filed again.
 * When the person is the box owner, the first place is also where the box is (first_run.box_place).
 */
class PersonPlaces
{
    public const MODES = ['current', 'coords', 'address', 'place', 'move'];

    /** The most places one person keeps here. */
    public const MAX = 8;

    public function __construct(
        private readonly PlaceChain $chains,
        private readonly ResidencyService $residency,
    ) {}

    public static function available(): bool
    {
        try {
            return Schema::hasTable('person_places');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Replaces the person's places with the given list, in the given order.
     *
     * @param  list<array{label: string, mode: string, lat?: mixed, lng?: mixed, jurisdiction_id?: ?string}>  $places
     * @return array{places: list<array<string, mixed>>, residency: string, rule: ?array{instant: bool, days: int}, unplaced: list<int>}
     *               residency: 'confirmed', 'waiting', 'kept' (the claim was already there), 'none' (no fixed home),
     *               or 'not_recorded' (the claim could not be filed; the places are still saved).
     *               rule: what ResidencyService::rule gives for the home and this person (instant: the
     *               person is verified; days: the check-in days the place asks for), or null with no
     *               fixed home. The page shows it as given.
     *               unplaced: the positions whose point no loaded boundary holds. They are not saved.
     */
    public function save(User $user, array $places): array
    {
        $rows = [];
        $chains = [];
        $unplaced = [];
        foreach (array_slice(array_values($places), 0, self::MAX) as $i => $place) {
            $mode = (string) ($place['mode'] ?? '');
            $label = mb_substr(trim((string) ($place['label'] ?? '')), 0, 60);
            if (! in_array($mode, self::MODES, true) || $label === '') {
                continue;
            }
            $resolved = null;
            if ($mode === 'place') {
                $resolved = $this->chains->forJurisdiction((string) ($place['jurisdiction_id'] ?? ''));
            } elseif ($mode !== 'move') {
                $resolved = $this->chains->locate((float) ($place['lat'] ?? 0), (float) ($place['lng'] ?? 0));
            }
            if ($mode !== 'move' && $resolved === null) {
                $unplaced[] = $i;

                continue;
            }
            $id = (string) Str::uuid();
            $rows[] = [
                'id' => $id,
                'user_id' => (string) $user->id,
                'label' => $label,
                'mode' => $mode,
                'jurisdiction_id' => $resolved['place']['id'] ?? null,
                'is_home' => false,
                'position' => count($rows),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $chains[$id] = $resolved['chain'] ?? null;
        }

        // The first fixed place is the home.
        $homeIndex = null;
        foreach ($rows as $i => $row) {
            if ($row['jurisdiction_id'] !== null) {
                $homeIndex = $i;
                $rows[$i]['is_home'] = true;
                break;
            }
        }

        // The home saved before. The same home saved again (Back, then on) files no second residency claim.
        $before = DB::table('person_places')->where('user_id', (string) $user->id)->where('is_home', true)->value('jurisdiction_id');

        DB::transaction(function () use ($user, $rows) {
            DB::table('person_places')->where('user_id', (string) $user->id)->delete();
            if ($rows !== []) {
                DB::table('person_places')->insert($rows);
            }
        });

        $this->rememberBoxPlace($user, $rows[0] ?? null);
        $home = $homeIndex === null ? null : (string) $rows[$homeIndex]['jurisdiction_id'];
        $residency = match (true) {
            $home === null => 'none',
            $before !== null && (string) $before === $home => 'kept',
            default => $this->fileHome($user, $home),
        };

        return [
            'places' => array_map(fn ($r) => $this->shape($r, $chains[$r['id']] ?? null), $rows),
            'residency' => $residency,
            'rule' => $home === null ? null : rescue(fn () => $this->residency->rule($home, $user->fresh() ?? $user), null, false),
            // Work row W-1069: how the person was verified ('first_start' for the first owner of the box,
            // 'owner', 'vouch'), or null. The page states the first owner's line only on this answer.
            'verified_via' => rescue(function () use ($user) {
                $fresh = $user->fresh() ?? $user;

                return \App\Services\Residency\ResidentVerification::verified($fresh) ? (string) $fresh->identity_verified_via : null;
            }, null, false),
            'unplaced' => $unplaced,
        ];
    }

    /**
     * The person's places with their chains, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $user): array
    {
        if (! self::available()) {
            return [];
        }

        return DB::table('person_places')->where('user_id', (string) $user->id)->orderBy('position')->limit(self::MAX)->get()
            ->map(fn ($r) => $this->shape((array) $r, $r->jurisdiction_id ? ($this->chains->forJurisdiction((string) $r->jurisdiction_id)['chain'] ?? null) : null))
            ->all();
    }

    /** Files the home through the one residency path. */
    private function fileHome(User $user, string $jurisdictionId): string
    {
        try {
            $open = $this->residency->openClaimFor($user);
            if ($open !== null && (string) $open->jurisdiction_id === $jurisdictionId) {
                return 'kept';
            }

            return $this->residency->declareHome($user, $jurisdictionId) ? 'confirmed' : 'waiting';
        } catch (\Throwable $e) {
            report($e);

            return 'not_recorded';
        }
    }

    /** The box owner's first place is where the box is. "On the move" is a place too. */
    private function rememberBoxPlace(User $user, ?array $first): void
    {
        if (! FirstRun::available()) {
            return;
        }
        $settings = InstanceSettings::current();
        if ((string) $settings->first_run_owner_id !== (string) $user->id) {
            return;
        }
        app(FirstRun::class)->remember(['box_place' => $first === null ? null : [
            'mode' => $first['mode'],
            'label' => $first['label'],
            'jurisdiction_id' => $first['jurisdiction_id'],
        ]]);
    }

    /** @return array<string, mixed> */
    private function shape(array $row, ?array $chain): array
    {
        return [
            'id' => (string) $row['id'],
            'label' => (string) $row['label'],
            'mode' => (string) $row['mode'],
            'jurisdiction_id' => $row['jurisdiction_id'] === null ? null : (string) $row['jurisdiction_id'],
            'is_home' => (bool) $row['is_home'],
            'chain' => $chain,
        ];
    }
}
