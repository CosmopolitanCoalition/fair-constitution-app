<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\ScreenPictures;
use App\Services\Assistant\ThisItem;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0523 - the drawer posts what the person said. The reply comes from AssistantService.
 * W-0588 - the words and the reply are stored in the person's one conversation on the node, so
 * every screen of the person shows the same thread. A guest display stores nothing.
 */
class AssistantChatController extends Controller
{
    public function chat(Request $request, AssistantService $assistant, ScreenPictures $pictures, OneConversation $one): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'history' => ['nullable', 'array', 'max:40'],
            'history.*.role' => ['nullable', 'string', 'max:12'],
            'history.*.text' => ['nullable', 'string', 'max:4000'],
            // The page the person asks from. Used for this answer only, never stored.
            'screen' => ['nullable', 'array'],
            'screen.path' => ['required_with:screen', 'string', 'max:200'],
            'screen.title' => ['nullable', 'string', 'max:200'],
            'screen.text' => ['nullable', 'string', 'max:4000'],
            'screen.trail' => ['nullable', 'array', 'max:8'],
            'screen.trail.*' => ['string', 'max:200'],
            // The one item in front on that page, when the page declares one. ScreenContext checks it.
            'screen.item' => ['nullable', 'array'],
            'screen.item.kind' => ['nullable', 'string', 'max:16'],
            'screen.item.id' => ['nullable', 'string', 'max:64'],
            // Work row W-1027: the labelled controls of the page in front, each a name and a kind (Voice\PageVoice). Held one minute, never stored.
            'screen.voice' => ['nullable', 'array'],
            'screen.voice.sealed' => ['nullable', 'boolean'],
            'screen.voice.controls' => ['nullable', 'array', 'max:'.\App\Services\Assistant\Voice\PageVoice::MAX],
            'screen.voice.controls.*.n' => ['required', 'string', 'max:120'],
            'screen.voice.controls.*.k' => ['required', 'string', 'max:12'],
            'screen.voice.controls.*.x' => ['nullable', 'boolean'],
            // Work row W-1119: what runs in this browser, a call or a stream (Voice\CallWindowVoice). Never stored.
            'screen.live' => ['nullable', 'array', 'max:2'],
            'screen.live.*' => ['string', \Illuminate\Validation\Rule::in(\App\Services\Assistant\Voice\CallWindowVoice::LIVE)],
            // A picture of the screen (W-0566). The browser takes it only after the person agrees, each time.
            // The consent mark must come with it. ScreenPictures checks the type and the size.
            'picture' => ['nullable', 'array'],
            'picture.data' => ['required_with:picture', 'string', 'max:12000000'],
            'picture.type' => ['required_with:picture', 'string', 'max:40'],
            'picture.consent' => ['exclude_without:picture', 'accepted'],
            'picture.keep' => ['nullable', 'boolean'],
            // Where the turn came from (W-0588): typed or spoken, and the device's own random id and its kind.
            'channel' => ['nullable', 'string', 'in:typed,spoken'],
            'device' => ['nullable', 'array'],
            'device.id' => ['nullable', 'string', 'max:64'],
            'device.kind' => ['nullable', 'string', 'max:16'],
            // Work row W-0867: the closed token of the guide the typed chat runs (TypedGuides). Never stored.
            'guide' => ['nullable', 'string', 'max:24000'],
        ]);
        $sent = $data['picture'] ?? null;
        // Work row W-1027: a page that shows a ballot is sealed. Its words never reach the assistant.
        if (isset($data['screen']) && \App\Services\Assistant\Voice\PageVoice::sealed(['path' => (string) ($data['screen']['path'] ?? ''), 'voice' => $data['screen']['voice'] ?? null])) {
            $data['screen']['text'] = '';
        }

        // A guest on a shared display gets the read-only assistant: shared household items only, no screen, nothing saved.
        if (DisplaySession::isGuest($request)) {
            // A guest display never shares a picture. The picture is dropped and no model is asked.
            if ($sent !== null) {
                return response()->json(['text' => __('Guest mode does not share a picture of the screen.'), 'mode' => 'router', 'tool' => null, 'denied' => 'guest-no-picture']);
            }

            // W-0597 - a guest asks for a page. A page a guest may read opens. Any other page is refused. Nothing is kept.
            if (($page = rescue(fn () => app(\App\Services\Devices\ScreenActs::class)->guestAnswer($data['message']), null, false)) !== null) {
                return response()->json($page);
            }

            return response()->json($assistant->reply((string) $request->user()->id, $data['message'], $data['history'] ?? [], ['guest_household' => app(SharedDisplay::class)->household($request)]));
        }

        $uid = (string) $request->user()->id;
        // The turn joins the person's one conversation. A locked display stores nothing: it is not a person's own screen.
        $keeps = DisplaySession::mode($request) === null;
        $channel = ($data['channel'] ?? null) === 'spoken' ? 'spoken' : 'typed';
        $device = DisplaySession::isKiosk($request) ? $one->device(null, 'display', DisplaySession::key($request)) : $one->device($data['device'] ?? null);
        $turn = $keeps ? $one->begin($uid, $data['message'], $channel, $device, $sent !== null ? ['pictured' => true] : [])
            : ['conversation' => null, 'history' => [], 'ballot' => false, 'said' => $data['message']];
        // The thread on the node is the history. A box that stores no conversation uses what the drawer sent.
        $history = $turn['conversation'] !== null ? $turn['history'] : ($data['history'] ?? []);
        $carried = $one->carried($turn);
        // Work row W-0917: in the car a card of normal risk is answered by a spoken yes inside a window; a high-risk card goes to the phone.
        $car = app(\App\Services\Assistant\Voice\CarApprovals::class);
        $done = fn (array $out): JsonResponse => response()->json($one->finish($turn, $uid, $car->after($uid, $device, $out), $channel, $device));
        if (($answered = $car->answer($uid, $device, $channel, $data['message'])) !== null) {
            return $done($answered);
        }

        // W-0552 - the node owner asks for a maintenance action by name. It comes from the fixed catalogue, never from command text.
        if (($admin = app(\App\Services\Admin\AdminCommands::class)->chat($request, $data['message'])) !== null) {
            return $done($admin);
        }

        if ($sent === null) {
            // A member who took a shared display over keeps their own assistant. The household's tool switches for the display apply too.
            $display = DisplaySession::isKiosk($request) ? rescue(fn () => app(SharedDisplay::class)->household($request), null, false) : null;

            // Work row W-0867: typed words that name a guide start it, and a running guide takes the next typed answer.
            // Only on the person's own screen: a shared display and a locked display run no guide.
            // The guide tool (flw_guide) follows the switches of the tool catalog like every other tool.
            if ($display === null && $keeps
                && rescue(fn () => (bool) app(\App\Services\Assistant\AssistantAccess::class)->decide((string) $request->user()->getKey(), \App\Services\Flows\Spoken\TypedGuides::TOOL)['allowed'], false, false)
                && ($guide = rescue(fn () => app(\App\Services\Flows\Spoken\TypedGuides::class)->turn($request->user(), $data['message'], $data['guide'] ?? null, $data['screen'] ?? null, $channel === 'spoken'), null)) !== null) {
                return $done($guide);
            }

            // W-0598 - "what is this?" and "save this" about the election, bill, petition, case, organization or place in front.
            $front = app(ThisItem::class);
            if (($about = $front->chat($uid, $data['message'], $data['screen'] ?? null, $display)) !== null) {
                return $done($about);
            }

            // Lane typed-relay: on a satellite with no model for the person, a question the rules cannot answer may go to
            // the person's main node (AssistantService::relaysToMain). Only the words and the short history go. A locked
            // display ($keeps false) never sends one. A guest turn returned above. A turn with a picture does not reach this line.
            // An approval card of any tool that acts on the item in front names that item.
            // Lane wj-typed-acts: the turn runs the fixed commands first ('commands'), through the one owner the spoken turn uses.
            return $done($front->card($uid, $data['screen'] ?? null, $assistant->reply($uid, $data['message'], $history, ['screen' => $data['screen'] ?? null, 'display_household' => $display, 'relay' => $keeps, 'commands' => true] + $carried)));
        }

        // A locked display shares no picture either.
        if (DisplaySession::mode($request) !== null) {
            return $done(['text' => __('This display does not share a picture of the screen.'), 'mode' => 'router', 'tool' => null, 'denied' => 'guest-no-picture']);
        }
        if (! $pictures->allow($uid)) {
            return $done(['text' => __('You shared several pictures just now. Wait a minute and try again.'), 'mode' => 'router', 'tool' => null, 'denied' => 'picture-throttled']);
        }
        $picture = $pictures->read($sent);
        if (! $picture['ok']) {
            return $done(['text' => $picture['text'], 'mode' => 'router', 'tool' => null, 'denied' => $picture['denied']]);
        }
        $out = $assistant->reply($uid, $data['message'], $history, ['screen' => $data['screen'] ?? null,
            'picture' => ['type' => $picture['type'], 'data' => base64_encode($picture['bytes'])]] + $carried);
        // The picture is kept only when the person said so. Otherwise it ends with this request.
        $kept = ! empty($sent['keep']) ? $pictures->keep($uid, $picture['type'], $picture['bytes'], $data['screen']['path'] ?? null) : null;
        $out['picture'] = ['seen' => ($out['denied'] ?? null) !== 'no-vision' && ($out['mode'] ?? '') === 'model',
            'kept' => is_array($kept) ? $kept : null, 'keep_problem' => is_string($kept) ? $kept : null];

        return $done($out);
    }

    /** The longest reply the drawer reads aloud in one request. A longer reply is cut at a sentence end before this. */
    public const SPEAK_MAX = 2000;

    /**
     * W-0524 - reads one reply aloud on request. Answers a WAV made by the box's speech service, in the
     * voice of the language of the screens (FlowSpeech). A box with no speech service answers 503 and a
     * language with no box voice answers 409: in both cases the drawer reads with the browser's own voice.
     * Nothing is stored. The text is the reply the drawer already shows.
     */
    public function speak(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $d = $request->validate([
            'text' => ['required', 'string', 'max:'.self::SPEAK_MAX],
            'lang' => ['nullable', 'string', 'max:16'],
        ]);
        $text = trim((string) preg_replace('/\s+/', ' ', $d['text']));
        if ($text === '') {
            return response()->json(['message' => __('There is nothing to read.')], 422);
        }
        try {
            $wav = app(\App\Services\Flows\FlowSpeech::class)->wav($text, false, null, $d['lang'] ?? null);
        } catch (\App\Services\Assistant\Voice\NoBoxVoice $e) {
            return response()->json(['no_voice' => true, 'lang' => $e->lang, 'message' => $e->plain()], 409);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => __('The speech service of this box did not answer.')], 503);
        }

        return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }
}
