<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Assistant\Voice\WakeWordReports;
use App\Services\HomeRooms\HomeRooms;
use App\Services\Household\Households;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * Lane voice-sounds (W-0731, W-0743) - the Voice sounds settings page.
 *
 * A person chooses for themselves: confirmation sounds on or off, and sentences after an action on
 * or off. The head or an adult of a household sets the same two choices for each room. Every member
 * reads the rooms' choices. The page also shows which wake words work on each room box.
 * The room loop reports its wake words here, and the browser of a display reads the sound files here.
 */
class VoiceSoundsController extends Controller
{
    public function __construct(private readonly VoiceConfirm $confirm, private readonly WakeWordReports $wake) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/VoiceSounds', $this->state((string) $r->user()->id));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state((string) $r->user()->id));
    }

    public function savePerson(Request $r): JsonResponse
    {
        $d = $r->validate(['sounds' => 'required|boolean', 'speak_confirmations' => 'required|boolean']);
        $uid = (string) $r->user()->id;
        $this->confirm->savePerson($uid, (bool) $d['sounds'], (bool) $d['speak_confirmations']);

        return response()->json($this->state($uid));
    }

    public function saveRoom(Request $r, string $room): JsonResponse
    {
        $d = $r->validate(['sounds' => 'required|boolean', 'speak_confirmations' => 'required|boolean']);
        $uid = (string) $r->user()->id;
        if (! VoiceConfirm::roomsReady()) {
            return response()->json(['message' => 'Rooms are not ready on this node yet.'], 409);
        }
        $row = app(HomeRooms::class)->room($room);
        if ($row === null || ! app(HomeRooms::class)->mayEdit($uid, (string) $row->household_id)) {
            return response()->json(['message' => 'Only the head or an adult of the household changes a room.'], 403);
        }
        DB::table('home_rooms')->where('id', $room)->update([
            'confirm_sounds' => (bool) $d['sounds'], 'speak_confirmations' => (bool) $d['speak_confirmations'], 'updated_at' => now(),
        ]);

        return response()->json($this->state($uid));
    }

    /** The room loop reports the wake words it loaded and the ones that do not work. */
    public function reportWakeWords(Request $r): JsonResponse
    {
        $word = ['required', 'string', 'max:60', 'regex:/^[\pL\pN _\-\.\']+$/u'];
        $d = $r->validate([
            'active' => ['present', 'array', 'max:10'], 'active.*' => $word,
            'missing' => ['present', 'array', 'max:10'], 'missing.*.name' => $word,
            'missing.*.reason' => ['required', 'in:'.implode(',', WakeWordReports::REASONS)],
        ]);
        $missing = array_map(fn ($m) => ['name' => (string) $m['name'], 'reason' => (string) $m['reason']], $d['missing']);
        $this->wake->put((string) $r->user()->id, (string) $r->attributes->get('api_key_id', ''), array_map('strval', $d['active']), $missing);

        return response()->json(['ok' => true]);
    }

    /** One of the made sounds, for the browser of a display. */
    public function sound(string $name)
    {
        $path = base_path('voice-assistant/sounds/'.$name.'.wav');
        if (! in_array($name, VoiceConfirm::SOUNDS, true) || ! is_file($path)) {
            abort(404);
        }

        return response()->file($path, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'public, max-age=86400']);
    }

    /** @return array<string, mixed> */
    private function state(string $uid): array
    {
        return [
            'mine' => $this->confirm->person($uid),
            'rooms' => $this->rooms($uid),
            'boxes' => $this->wake->view($uid),
            'sounds' => VoiceConfirm::SOUNDS,
        ];
    }

    /**
     * The rooms of the person's households with their two choices. Bounded: one person's households.
     *
     * @return list<array<string, mixed>>
     */
    private function rooms(string $uid): array
    {
        if (! VoiceConfirm::roomsReady() || ! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }
        $households = app(Households::class);
        $ids = $households->ids($uid);
        if ($ids === []) {
            return [];
        }
        $names = DB::table('households')->whereIn('id', $ids)->pluck('name', 'id')->all();
        $edit = [];
        foreach ($ids as $id) {
            $edit[$id] = app(HomeRooms::class)->mayEdit($uid, $id);
        }

        return DB::table('home_rooms')->whereIn('household_id', $ids)->whereNull('deleted_at')->orderBy('name')->limit(HomeRooms::MAX_ROOMS * 5)
            ->get(['id', 'household_id', 'name', 'speak_confirmations', 'confirm_sounds'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'name' => (string) $r->name, 'household' => (string) ($names[(string) $r->household_id] ?? ''),
                'may_edit' => $edit[(string) $r->household_id] ?? false,
                'sounds' => (bool) $r->confirm_sounds, 'speak_confirmations' => (bool) $r->speak_confirmations,
            ])->values()->all();
    }
}
