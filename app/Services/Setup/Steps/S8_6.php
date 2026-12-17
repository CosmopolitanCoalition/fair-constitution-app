<?php

namespace App\Services\Setup\Steps;

use App\Models\Legislature;
use App\Models\User;
use App\Services\ResidencyService;
use App\Services\Rooms\GuestCalls;
use App\Services\Setup\SetupProgress;
use App\Support\SetupRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S8.6 (W-0788): walk the community tools. Every person, offered.
 *
 * Three short pages built from the stops of the guided tour (COMMUNITY_WALK in
 * resources/js/registry/surfaces.js), starting from the person's own place:
 *   1 your place, its districts, its panel and the wake-up tracker;
 *   2 the election board, candidacy, ranked ballots and the chamber, with the room,
 *     'Invite a guest' (the person's own call room with the guest panel open, made once through
 *     POST /api/setup/walk/guest-room) and, when the owner lets a person with no link join a
 *     public meeting (instance_settings.guest_walk_in), 'Join as a guest' to the chamber of the
 *     person's place (/guest-call/walk-in/legislature/{id});
 *   3 courts, organizations, petitions and public finance, with the market and S8.4a.
 * Back and Next on each page, 'Go deeper' to a journey or a Learn track. 'Finish' goes to
 * /workspace.
 *
 * The progress of the walk is kept in setup_progress with the other steps: each page the person
 * reaches is stored as 'running' with 'Page n of 3' (POST /api/setup/walk/progress, the same
 * address the guided tour reports its stops to). Finish saves the step through the one save
 * address, which stores it done. The save also gives the medal of the journey 'community-walk'
 * when that journey exists in config/cga/journeys.php (SetupProgress::award skips it otherwise).
 */
class S8_6 extends BaseStepPage
{
    public const PAGES = 3;

    public const JOURNEY = 'community-walk';

    /** POST: makes the person's call room once and answers its address with the guest panel open. */
    public const GUEST_ROOM_URL = '/api/setup/walk/guest-room';

    public function component(): string
    {
        return S8_1::COMPONENT;
    }

    public function part(): string
    {
        return 'walk';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();
        $place = null;
        if ($user !== null) {
            $checkIn = rescue(fn () => app(ResidencyService::class)->checkIn($user), null, false);
            $id = $checkIn['place']['id'] ?? null;
            if ($id !== null) {
                $row = rescue(fn () => DB::table('jurisdictions')->where('id', $id)->first(['id', 'name', 'slug']), null, false);
                $place = $row === null ? null : ['id' => (string) $row->id, 'name' => (string) $row->name, 'slug' => $row->slug === null ? null : (string) $row->slug];
            }
        }

        return $this->shape($this->page($request), $place, $user === null ? 'not_started' : app(SetupProgress::class)->state('S8.6', $user))
            + ['guests' => self::guests($place['id'] ?? null)];
    }

    /**
     * The guest controls of page 2: whether calls work on this box, the address that opens the
     * person's call room, and the walk-in address of the chamber of the person's place (null when
     * the owner allows no walk-in or the place has no chamber that meets).
     *
     * @return array{calls_ready: bool, room_url: string, walk_in_href: ?string}
     */
    public static function guests(?string $placeId): array
    {
        $walkIn = null;
        if ($placeId !== null && GuestCalls::walkInAllowed()) {
            $id = rescue(fn () => Legislature::query()->where('jurisdiction_id', $placeId)
                ->where('status', '!=', Legislature::STATUS_DISSOLVED)->orderBy('created_at')->value('id'), null, false);
            $walkIn = $id === null ? null : '/guest-call/walk-in/legislature/'.$id;
        }

        return ['calls_ready' => S7_4a::callsReady(), 'room_url' => self::GUEST_ROOM_URL, 'walk_in_href' => $walkIn];
    }

    public function sample(array $ctx): array
    {
        return $this->shape(1, ['id' => '00000000-0000-0000-0000-000000000001', 'name' => 'Riverside', 'slug' => 'riverside'], 'not_started')
            + ['guests' => ['calls_ready' => true, 'room_url' => self::GUEST_ROOM_URL, 'walk_in_href' => null]];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['finished' => ['required', 'accepted']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $user = $request->user();
        if ($user !== null) {
            app(SetupProgress::class)->award($user, self::JOURNEY);
        }

        return ['next' => SetupRun::DONE_URL, 'summary' => __('Walk finished'), 'reload' => false];
    }

    /**
     * The walk has no state outside setup_progress, so the stored row decides (null). A person
     * who finished the journey of the walk before reads done.
     */
    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $finished = (bool) rescue(function () use ($user) {
            if (! Schema::hasTable('journey_progress')) {
                return false;
            }

            return DB::table('journey_progress')->where('user_id', (string) $user->id)
                ->where('journey_id', self::JOURNEY)->whereNotNull('completed_at')->exists();
        }, false, false);

        return $finished ? 'done' : null;
    }

    /** The page of the walk the address asks for: 1 to 3. */
    private function page(Request $request): int
    {
        $page = (int) $request->query('page', 1);

        return max(1, min(self::PAGES, $page));
    }

    private function shape(int $page, ?array $place, string $state): array
    {
        return [
            'part' => 'walk',
            'page' => $page,
            'pages' => self::PAGES,
            'place' => $place,
            'state' => $state,
            'progress_url' => '/api/setup/walk/progress',
            'finish_url' => SetupRun::DONE_URL,
        ];
    }
}
