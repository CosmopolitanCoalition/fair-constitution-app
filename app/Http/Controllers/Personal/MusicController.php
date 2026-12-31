<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\SpeakerOutput;
use App\Services\Music\MusicLibrary;
use App\Services\Music\MusicRooms;
use App\Services\Music\MusicTools;
use App\Services\Music\Playlists;
use App\Services\Sharing\Audience;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * W-0621 and W-0554 - the music page: the library and its scan, search, playlists, rooms, the
 * play queue of each room, and the stream of one track.
 *
 * Every signed-in person reads the page. A person hears their own music and the music other
 * people opened to them (the audience class "music"). A shared display in guest mode changes
 * nothing: every write refuses it.
 */
class MusicController extends Controller
{
    public function __construct(
        private readonly MusicLibrary $library,
        private readonly Playlists $playlists,
        private readonly MusicRooms $rooms,
        private readonly MusicTools $tools,
    ) {}

    public function page()
    {
        return Inertia::render('Personal/Music');
    }

    /** The scan, the playlists, the rooms, the speakers and the households of the person. */
    public function state(Request $request, SpeakerOutput $output): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $households = app(Audience::class)->households($uid, true);
        $names = $households === [] || ! Schema::hasTable('households') ? [] : DB::table('households')->whereIn('id', $households)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name])->all();

        return response()->json([
            'library' => $this->library->status($uid),
            'shared_with' => $this->library->ready() ? $this->library->sharedHouseholds($uid) : [],
            'households' => $names,
            'playlists' => $this->playlists->visible($uid),
            'rooms' => $this->rooms->rooms($uid),
            'speakers' => array_map(fn ($s) => ['id' => (string) $s['id'], 'name' => (string) $s['name']], $output->speakers($uid)),
            'can_change' => DisplaySession::mode($request) === null,
        ]);
    }

    /** Starts reading the tags of the person's media folder in the background. */
    public function scan(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $said = $this->library->startScan($uid);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['library' => $this->library->status($uid)]);
    }

    /** Tracks of the music the person may hear that hold every word of the search. */
    public function search(Request $request): JsonResponse
    {
        $q = (string) $request->validate(['q' => ['required', 'string', 'max:120']])['q'];
        $uid = (string) $request->user()->id;
        $found = $this->library->search($uid, $q);
        $this->tools->remember($uid, array_column($found, 'id'));

        return response()->json(['tracks' => $found]);
    }

    /**
     * One track's file, for the player of a person who may hear it. Anyone else gets "not found",
     * so the answer does not tell whether the track exists.
     */
    public function stream(Request $request, string $track): BinaryFileResponse
    {
        $row = $this->library->track($track);
        abort_unless($row !== null && $this->library->mayHear((string) $request->user()->id, $row), 404, __('Track not found.'));
        $file = $this->library->file($row);
        abort_unless($file !== null, 404, __('The file of this track is gone. Scan the library again.'));

        return response()->file($file); // the framework answers Range requests, so seeking works
    }

    /** The owner opens or closes their music to one household. */
    public function share(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['household_id' => ['required', 'uuid'], 'on' => ['required', 'boolean']]);
        $uid = (string) $request->user()->id;
        $said = $this->library->shareWith($uid, (string) $data['household_id'], (bool) $data['on']);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['shared_with' => $this->library->sharedHouseholds($uid)]);
    }

    // ── Playlists ────────────────────────────────────────────────────────────────────────────

    public function playlist(Request $request, string $id): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $list = $this->playlists->get($uid, $id);
        abort_if($list === null, 404, __('That playlist was not found.'));
        $this->tools->remember($uid, array_column($list['tracks'], 'id'));

        return response()->json($list);
    }

    public function createPlaylist(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:'.Playlists::NAME_MAX], 'tracks' => ['sometimes', 'array', 'max:'.Playlists::MAX_TRACKS], 'tracks.*' => ['uuid']]);
        $uid = (string) $request->user()->id;
        // Tracks the person may not hear are refused before anything is made.
        abort_if(! empty($data['tracks']) && $this->library->audible($uid, array_values($data['tracks'])) === [], 422, __('Those tracks were not found.'));
        $made = $this->playlists->create($uid, (string) $data['name']);
        abort_if(is_string($made), 422, is_string($made) ? $made : '');
        if (! empty($data['tracks'])) {
            $said = $this->playlists->add($uid, $made['id'], array_values($data['tracks']));
            abort_if($said !== null, 422, (string) $said);
        }

        return $this->playlist($request, $made['id']);
    }

    public function updatePlaylist(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:'.Playlists::NAME_MAX], 'household_id' => ['sometimes', 'nullable', 'uuid']]);
        $uid = (string) $request->user()->id;
        if (array_key_exists('name', $data)) {
            $said = $this->playlists->rename($uid, $id, (string) $data['name']);
            abort_if($said !== null, 422, (string) $said);
        }
        if (array_key_exists('household_id', $data)) {
            $said = $this->playlists->share($uid, $id, $data['household_id'] !== null ? (string) $data['household_id'] : null);
            abort_if($said !== null, 422, (string) $said);
        }

        return $this->playlist($request, $id);
    }

    public function deletePlaylist(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $said = $this->playlists->delete((string) $request->user()->id, $id);
        abort_if($said !== null, 404, (string) $said);

        return response()->json(['ok' => true]);
    }

    public function addTracks(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['tracks' => ['required', 'array', 'min:1', 'max:'.Playlists::MAX_TRACKS], 'tracks.*' => ['uuid']]);
        $said = $this->playlists->add((string) $request->user()->id, $id, array_values($data['tracks']));
        abort_if($said !== null, 422, (string) $said);

        return $this->playlist($request, $id);
    }

    public function removeTrack(Request $request, string $id, string $item): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $said = $this->playlists->remove((string) $request->user()->id, $id, $item);
        abort_if($said !== null, 422, (string) $said);

        return $this->playlist($request, $id);
    }

    // ── Rooms and play ───────────────────────────────────────────────────────────────────────

    public function saveRoom(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'id' => ['sometimes', 'nullable', 'uuid'],
            'name' => ['required', 'string', 'max:60'],
            'speaker_id' => ['sometimes', 'nullable', 'string', 'max:160'],
            'household_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $room = $this->rooms->save((string) $request->user()->id, $data['id'] ?? null, (string) $data['name'],
            isset($data['speaker_id']) && $data['speaker_id'] !== '' ? (string) $data['speaker_id'] : null, $data['household_id'] ?? null);
        abort_if(is_string($room), 422, is_string($room) ? $room : '');

        return response()->json(['room' => $room, 'rooms' => $this->rooms->rooms((string) $request->user()->id)]);
    }

    public function deleteRoom(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $said = $this->rooms->delete((string) $request->user()->id, $id);
        abort_if($said !== null, 404, (string) $said);

        return response()->json(['rooms' => $this->rooms->rooms((string) $request->user()->id)]);
    }

    /** Plays a playlist or chosen tracks in a room, on a speaker, or on this screen. */
    public function play(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'tracks' => ['sometimes', 'array', 'max:500'], 'tracks.*' => ['uuid'],
            'playlist_id' => ['sometimes', 'nullable', 'uuid'],
            'where' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $uid = (string) $request->user()->id;
        $ids = ! empty($data['playlist_id']) ? $this->playlists->trackIds($uid, (string) $data['playlist_id']) : array_values($data['tracks'] ?? []);
        abort_if($ids === [], 422, __('There is nothing to play.'));
        $this->tools->remember($uid, $ids);
        $r = $this->rooms->play($uid, $ids, (string) ($data['where'] ?? ''));

        return response()->json(['message' => $r['text'], 'data' => $r['data']], isset($r['data']['where']) ? 200 : 422);
    }

    /** Play, pause, next, previous or volume in a room, on a speaker, or on this screen. */
    public function control(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'action' => ['required', Rule::in(MusicRooms::ACTIONS)],
            'where' => ['sometimes', 'nullable', 'string', 'max:120'],
            'level' => ['sometimes', 'nullable', 'integer', 'between:0,100'],
        ]);
        $r = $this->rooms->control((string) $request->user()->id, (string) ($data['where'] ?? ''), (string) $data['action'], isset($data['level']) ? (int) $data['level'] : null);

        return response()->json(['message' => $r['text'], 'data' => $r['data']], isset($r['data']['action']) ? 200 : 422);
    }

    /** What plays in one place. "screen" means the display of the person. */
    public function queue(Request $request): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $key = (string) ($request->validate(['room' => ['sometimes', 'nullable', 'string', 'max:220']])['room'] ?? '');
        $key = $key === '' || $key === 'screen' ? 'screen:'.$uid : $key;
        $q = $this->rooms->queue($uid, $key);
        abort_if($q === null, 404, __('That room was not found.'));

        return response()->json($q);
    }

    /** The display tells where it is in the screen queue and whether it plays. */
    public function report(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['position' => ['required', 'integer', 'min:0', 'max:100000'], 'state' => ['required', Rule::in(['playing', 'paused', 'stopped'])],
            'volume' => ['sometimes', 'nullable', 'integer', 'between:0,100']]);
        $said = $this->rooms->report((string) $request->user()->id, (int) $data['position'], (string) $data['state'], isset($data['volume']) ? (int) $data['volume'] : null);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['ok' => true]);
    }
}
