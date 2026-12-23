<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Assistant\Voice\WakeWordReports;
use App\Services\HomeRooms\HomeRooms;
use App\Services\Household\Households;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane voice-sounds (W-0731, W-0743) - the Voice sounds settings page.
 *
 * A person chooses for themselves: confirmation sounds on or off, and sentences after an action on
 * or off. The head or an adult of a household sets the same two choices for each room. Every member
 * reads the rooms' choices. The page also shows which wake words work on each room box.
 * The room loop reports its wake words here, and the browser of a display reads the sound files here.
 *
 * Lane voice-quality: the same page sets how the speech sounds (SpeechStyle). A person picks a speed, a
 * speech volume and a voice for themselves; the head or an adult sets a speed and a volume for a room.
 * "Hear it" says one sentence in the chosen voice; the browser plays it at the chosen speed.
 */
class VoiceSoundsController extends Controller
{
    public function __construct(private readonly VoiceConfirm $confirm, private readonly WakeWordReports $wake, private readonly SpeechStyle $style) {}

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

    /** Lane voice-quality: the person's own speed, speech volume and voice. Null follows the room and the box. */
    public function saveSpeech(Request $r): JsonResponse
    {
        $d = $r->validate([
            'speed' => ['present', 'nullable', Rule::in(array_keys(SpeechStyle::SPEEDS))],
            'volume' => ['present', 'nullable', 'integer', 'between:'.SpeechStyle::VOLUME_MIN.','.SpeechStyle::VOLUME_MAX],
            'voice' => ['present', 'nullable', Rule::in(SpeechStyle::voiceNames())],
        ]);
        $uid = (string) $r->user()->id;
        $this->style->savePerson($uid, $d['speed'], $d['volume'] !== null ? (int) $d['volume'] : null, $d['voice']);

        return response()->json($this->state($uid));
    }

    /** Lane voice-quality: one sample sentence in a voice of the list, as a WAV file. */
    public function hear(Request $r): Response
    {
        $d = $r->validate(['voice' => ['nullable', Rule::in(SpeechStyle::voiceNames())]]);
        try {
            $wav = $this->style->hear($d['voice'] ?? null);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => __('The speech service did not answer. A new voice can take a few minutes to arrive.')], 503);
        }

        return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }

    public function saveRoom(Request $r, string $room): JsonResponse
    {
        $d = $r->validate([
            'sounds' => 'required|boolean', 'speak_confirmations' => 'required|boolean',
            // Lane voice-quality: the room's speed and speech volume. Absent keeps them; null clears them.
            'speed' => ['sometimes', 'nullable', Rule::in(array_keys(SpeechStyle::SPEEDS))],
            'volume' => ['sometimes', 'nullable', 'integer', 'between:'.SpeechStyle::VOLUME_MIN.','.SpeechStyle::VOLUME_MAX],
        ]);
        $uid = (string) $r->user()->id;
        if (! VoiceConfirm::roomsReady()) {
            return response()->json(['message' => __('Rooms are not ready on this box yet.')], 409);
        }
        $row = app(HomeRooms::class)->room($room);
        if ($row === null || ! app(HomeRooms::class)->mayEdit($uid, (string) $row->household_id)) {
            return response()->json(['message' => __('Only the head or an adult of the household changes a room.')], 403);
        }
        $set = ['confirm_sounds' => (bool) $d['sounds'], 'speak_confirmations' => (bool) $d['speak_confirmations'], 'updated_at' => now()];
        if (SpeechStyle::roomsReady()) {
            if (array_key_exists('speed', $d)) {
                $set['speech_speed'] = $d['speed'];
            }
            if (array_key_exists('volume', $d)) {
                $set['speech_volume'] = $d['volume'] !== null ? (int) $d['volume'] : null;
            }
        }
        DB::table('home_rooms')->where('id', $room)->update($set);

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
            // W-0743: the word of the box (a setting of the box) and the words whose files are on it. An older loop sends neither.
            'model' => ['sometimes', 'nullable', 'string', 'max:60', 'regex:/^(|'.substr(WakeWordReports::NAME, 2, -2).')$/'],
            'available' => ['sometimes', 'array', 'max:'.WakeWordReports::MAX_AVAILABLE],
            'available.*.name' => ['required', 'string', 'regex:'.WakeWordReports::NAME],
            'available.*.word' => $word,
        ]);
        $missing = array_map(fn ($m) => ['name' => (string) $m['name'], 'reason' => (string) $m['reason']], $d['missing']);
        $available = array_map(fn ($a) => ['name' => (string) $a['name'], 'word' => (string) $a['word']], $d['available'] ?? []);
        $model = array_key_exists('model', $d) ? (string) ($d['model'] ?? '') : null;
        $ask = $this->wake->put((string) $r->user()->id, (string) $r->attributes->get('api_key_id', ''), array_map('strval', $d['active']), $missing, $model, $available);

        // The word a person chose for this box on the settings page. The box writes it to its own settings.
        return response()->json(['ok' => true] + ($ask !== null ? ['wake_model' => $ask] : []));
    }

    /** W-0743: a person chooses the word of one of their boxes. The box takes it at its next report (one minute or less). */
    public function saveWakeWord(Request $r, string $box): JsonResponse
    {
        $d = $r->validate(['word' => ['present', 'nullable', 'string', 'max:60', 'regex:/^(|'.substr(WakeWordReports::NAME, 2, -2).')$/']]);
        $uid = (string) $r->user()->id;
        if (! $this->wake->ask($uid, $box, (string) ($d['word'] ?? ''))) {
            return response()->json(['message' => __('This box does not hold that wake word. Refresh the list and choose again.')], 422);
        }

        return response()->json($this->state($uid));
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
            'speech' => $this->style->view($uid),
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

        $speech = SpeechStyle::roomsReady();
        $cols = ['id', 'household_id', 'name', 'speak_confirmations', 'confirm_sounds'];

        return DB::table('home_rooms')->whereIn('household_id', $ids)->whereNull('deleted_at')->orderBy('name')->limit(HomeRooms::MAX_ROOMS * 5)
            ->get($speech ? array_merge($cols, ['speech_speed', 'speech_volume']) : $cols)
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'name' => (string) $r->name, 'household' => (string) ($names[(string) $r->household_id] ?? ''),
                'may_edit' => $edit[(string) $r->household_id] ?? false,
                'sounds' => (bool) $r->confirm_sounds, 'speak_confirmations' => (bool) $r->speak_confirmations,
                'speed' => $speech && isset(SpeechStyle::SPEEDS[(string) ($r->speech_speed ?? '')]) ? (string) $r->speech_speed : null,
                'volume' => $speech && $r->speech_volume !== null ? (int) $r->speech_volume : null,
            ])->values()->all();
    }
}
