<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\SonosSpeaker;
use App\Services\Media\SoundChoices;
use App\Services\Media\SpeakerOutput;
use App\Services\Music\MusicLibrary;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * W-0554 - where sound plays, and the track choices of the player.
 *
 * A person chooses this screen or one of their speakers and speaker groups. The speakers come
 * from the speaker output interface. The person's choice of sound language and caption language
 * is kept here too, so the player opens every film the same way.
 * Everyone signed in reads the page. A shared display in guest mode or locked does not reach these
 * addresses (ScopeSharedDisplay). Every write also refuses such a display itself.
 */
class SoundController extends Controller
{
    /** Songs sent to a speaker in one call. */
    private const SONGS = 25;

    public function __construct(private readonly SpeakerOutput $output, private readonly SoundChoices $choices) {}

    public function page()
    {
        return Inertia::render('Personal/Sound');
    }

    /** The speakers, the person's choices, and whether this session may change them. */
    public function state(Request $request): JsonResponse
    {
        return response()->json($this->view($request));
    }

    /** What plays on the chosen speaker now. With this screen chosen, no speaker is asked. */
    public function now(Request $request): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $mine = $this->choices->get($uid);
        if ($mine['output'] === SoundChoices::SCREEN) {
            return response()->json(['output' => SoundChoices::SCREEN, 'speaker' => null]);
        }
        $speaker = $this->output->byId($uid, $mine['output']);

        return response()->json(['output' => $mine['output'], 'speaker' => $speaker ?? ['id' => $mine['output'], 'name' => $mine['outputName'], 'state' => null, 'title' => null, 'volume' => null]]);
    }

    /** Keep the person's sound language, caption language and whether captions show. */
    public function saveChoices(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'audio' => ['sometimes', 'nullable', 'string', 'max:35'],
            'cap' => ['sometimes', 'nullable', 'string', 'max:35'],
            'captionsOn' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['choices' => $this->choices->put((string) $request->user()->id, $data)]);
    }

    /** Choose where sound plays: this screen, or one of the person's speakers. */
    public function saveOutput(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $id = (string) $request->validate(['speaker' => ['required', 'string', 'max:200']])['speaker'];
        $name = null;
        if ($id !== SoundChoices::SCREEN) {
            $speaker = $this->output->byId($uid, $id);
            abort_unless($speaker !== null, 422, __('That speaker was not found. Check that its service is connected.'));
            $name = (string) $speaker['name'];
        }
        $this->choices->put($uid, ['output' => $id, 'outputName' => $name]);

        return response()->json($this->view($request));
    }

    /** Play, pause, skip or volume on a speaker. With no speaker named, the chosen one is used. */
    public function act(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $data = $request->validate([
            'action' => ['required', Rule::in(SpeakerOutput::ACTIONS)],
            'speaker' => ['sometimes', 'nullable', 'string', 'max:200'],
            'value' => ['sometimes', 'nullable', 'integer', 'between:0,100'],
        ]);
        $id = $this->speakerId($uid, $data['speaker'] ?? null);
        $said = $this->output->act($uid, $id, (string) $data['action'], isset($data['value']) ? (int) $data['value'] : null);

        return response()->json(['ok' => $said === '', 'message' => $said], $said === '' ? 200 : 422);
    }

    /** The owner of the box asks it to look for Sonos speakers at home one time. Each room becomes a connection of the owner. */
    public function find(Request $request, SonosSpeaker $sonos): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box can look at the home network. Add a device by its address.'));
        $found = $sonos->find((string) $request->user()->id);
        abort_if($found === null, 422, __('This box does not know its home network address. Add the speaker by its address.'));

        return response()->json($this->view($request) + ['found' => $found]);
    }

    /** Send one sound file of the person's media folder, or songs of the music library, to a speaker. */
    public function play(Request $request, PersonalMediaFolder $folder, MusicLibrary $library): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        if ($request->has('tracks')) {
            $data = $request->validate(['tracks' => ['required', 'array', 'max:'.self::SONGS], 'tracks.*' => ['uuid'], 'speaker' => ['sometimes', 'nullable', 'string', 'max:200']]);
            $id = $this->speakerId($uid, $data['speaker'] ?? null);
            $said = __('There is nothing to play.');
            $sent = 0;
            foreach ($library->audible($uid, $data['tracks']) as $track) {
                $url = $library->speakerAddress($uid, $track);
                if ($url === null) {
                    continue;
                }
                $said = $this->output->playMedia($uid, $id, $url, $track->title.'.'.pathinfo((string) $track->path, PATHINFO_EXTENSION), $sent > 0);
                if ($said !== '') {
                    break;
                }
                $sent++;
            }

            // A speaker that keeps no queue plays the first song. The page then sends the next one.
            return response()->json(['ok' => $sent > 0, 'sent' => $sent, 'message' => $sent > 0 ? '' : $said], $sent > 0 ? 200 : 422);
        }
        $data = $request->validate([
            'path' => ['required', 'string', 'max:2000'],
            'speaker' => ['sometimes', 'nullable', 'string', 'max:200'],
            'queue' => ['sometimes', 'boolean'],
        ]);
        $id = $this->speakerId($uid, $data['speaker'] ?? null);
        $root = $folder->root($uid);
        abort_unless($root !== null, 409, __('Your media folder is not connected. Connect it under Connected services.'));
        $file = $folder->resolve($root, (string) $data['path']);
        abort_unless($file !== null && is_file($file) && PersonalMediaFolder::kind($file) === 'audio', 422, __('A speaker plays sound files only.'));
        // W-0607: a file in a locked library plays only while the locked area is open in this session.
        abort_if(app(\App\Services\Personal\Groupings::class)->mediaHidden($uid, (string) $data['path']), 404, __('File not found.'));
        $said = $this->output->playMedia($uid, $id, $folder->outAddress($uid, trim((string) $data['path'], '/')), basename($file), (bool) ($data['queue'] ?? false));

        return response()->json(['ok' => $said === '', 'message' => $said], $said === '' ? 200 : 422);
    }

    /** The speaker a call means: the one named, else the one the person chose. */
    private function speakerId(string $uid, ?string $given): string
    {
        $id = $given !== null && $given !== '' ? $given : $this->choices->get($uid)['output'];
        abort_if($id === SoundChoices::SCREEN, 422, __('Sound plays on this screen. Choose a speaker first.'));

        return $id;
    }

    /** @return array<string, mixed> */
    private function view(Request $request): array
    {
        $uid = (string) $request->user()->id;

        return [
            'connected' => $this->output->connected($uid),
            'speakers' => $this->output->speakers($uid),
            'choices' => $this->choices->get($uid),
            'can_change' => DisplaySession::mode($request) === null,
            'can_find' => DisplaySession::operator($request),
        ];
    }
}
