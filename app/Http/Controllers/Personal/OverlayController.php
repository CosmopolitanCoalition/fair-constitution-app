<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Approvals;
use App\Services\Auth\Passkeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The on-screen layer of the Jarvis shell: live words, the reply, approval and question cards. */
class OverlayController extends Controller
{
    public function state(Request $r, Approvals $approvals)
    {
        $uid = (string) $r->user()->id;
        if ($r->boolean('film')) {
            \App\Support\Clock\ScreenFilm::mark();
        }
        $a = $approvals->pending($uid);
        // A shared display cannot decide a maintenance request, so it does not show one.
        if (\App\Support\DisplaySession::isKiosk($r)) {
            $a = $a->reject(fn ($x) => $x->kind === 'admin')->values();
        }
        $card = $a->first() ? ['type' => 'approval'] + (array) $a->first() : null;
        if (! $card) {
            $q = DB::table('assistant_questions')->where('user_id', $uid)->where('status', 'open')
                ->where('created_at', '>', now()->subMinutes(\Illuminate\Support\Facades\Cache::has('jarvis:ask:'.$uid) ? 525600 : 30))->orderByDesc('created_at')->first(['id', 'question', 'options']);
            $card = $q ? ['type' => 'question', 'id' => $q->id, 'title' => $q->question, 'options' => json_decode($q->options ?? 'null', true) ?: []] : null;
        }

        // Lane V1 (W-0973): a press of a control that files, approved by the person, goes to the page now, once.
        rescue(fn () => app(\App\Services\Assistant\Voice\PageVoice::class)->due($uid), null, false);
        // Lane wi-voice-state-card: a screen bound to a box shows the voice loop of its own box. A browser that is not bound shows the newest loop.
        $screen = \App\Services\Assistant\Voice\VoiceBox::ofScreen($r);

        return ['presence' => $approvals->presence($uid, $screen), 'card' => $card, 'pending' => $a->count(),
            // Lane voice-loop (W-0551): the true state of the room voice loop and its microphone.
            'voice' => rescue(fn () => app(\App\Services\Assistant\Voice\VoiceLoopState::class)->view($uid, $screen), null, false),
            // Lane wi-voice-state-card: the record the last spoken turn made at this box, for the confirmation card.
            'result' => rescue(fn () => app(\App\Services\Assistant\TurnResult::class)->forScreen($uid, $r), null, false),
            'act' => \App\Services\Assistant\VoiceCommands::screenAct($uid),
            // W-0591: the next act sent to this screen by name, or asked from this screen. It is given once.
            'screen_act' => rescue(fn () => app(\App\Services\Devices\ScreenActs::class)->next($r), null, false),
            // Work row W-0923: the keys and the text a phone sent to this screen as a remote. Each is given once, in order.
            'screen_keys' => rescue(fn () => app(\App\Services\Devices\ScreenActs::class)->remoteNext($r), [], false),
            // Lane assistant-modes (W-0733): the mode of this display, its layout, the modes to pick from and dictated words to type.
            'display_mode' => rescue(fn () => app(\App\Services\Assistant\Modes\DisplayModes::class)->forScreen($r), null, false),
            'phone' => DB::table('user_integrations')->where('user_id', $uid)->where('provider', 'phone')->where('enabled', true)->exists()];
    }

    /** The display says what it shows, so "what is on my screen" has an answer. Held one minute, never stored. */
    public function screen(Request $r)
    {
        $d = $r->validate(['path' => 'required|string|max:200', 'title' => 'nullable|string|max:200', 'text' => 'nullable|string|max:4000',
            // Work row W-1119: what runs on the display, a call or a stream (Voice\CallWindowVoice).
            'live' => 'nullable|array|max:2', 'live.*' => 'string|in:'.implode(',', \App\Services\Assistant\Voice\CallWindowVoice::LIVE),
            // Lane V1 (W-0973): the labelled controls of the page in front, each a name and a kind (Voice\PageVoice).
            'voice' => 'nullable|array', 'voice.sealed' => 'nullable|boolean', 'voice.controls' => 'nullable|array|max:'.\App\Services\Assistant\Voice\PageVoice::MAX,
            'voice.controls.*.n' => 'required|string|max:120', 'voice.controls.*.k' => 'required|string|max:12', 'voice.controls.*.x' => 'nullable|boolean']);
        if (array_key_exists('voice', $d)) {
            $d['voice'] = \App\Services\Assistant\Voice\PageVoice::clean($d['voice'], $d['path']);
            if ($d['voice']['sealed']) {
                // A page that shows a ballot reports no words of it.
                $d['text'] = '';
            }
        }
        if ($r->session()->get('kiosk')) {
            \Illuminate\Support\Facades\Cache::put('jarvis:ui:'.$r->user()->id, $d, 60);
            app(\App\Services\Assistant\ScreenContext::class)->saw((string) $r->user()->id, $d['path']);
        }

        return response()->noContent();
    }

    /**
     * Work row W-0916: one waiting card of the person, by its id, for the drawer the phone notice opens.
     * Another person's card, a decided card and a card past its time are not found. A shared display
     * does not show a maintenance request.
     */
    public function card(Request $r, Approvals $approvals, string $id)
    {
        $a = $approvals->pending((string) $r->user()->id)->firstWhere('id', $id);
        abort_if($a === null || (\App\Support\DisplaySession::isKiosk($r) && $a->kind === 'admin'), 404);

        return ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail, 'risk' => (string) $a->risk, 'expires_at' => (string) $a->expires_at];
    }

    public function decide(Request $r, Approvals $approvals)
    {
        // "conversation" is the conversation of a named or shared assistant whose card this is (W-1113).
        $d = $r->validate(['id' => 'required|uuid', 'approve' => 'required|boolean', 'conversation' => 'nullable|uuid']);

        return $this->decided($r, $approvals, $d['id'], (bool) $d['approve'], 'screen');
    }

    /** Work row W-1080: the options of a passkey step that must check the person on the device. Only the person's own passkeys. */
    public function passkeyOptions(Request $r, Passkeys $passkeys)
    {
        return response()->json($passkeys->assertionOptions($r, (string) $r->user()->id, true));
    }

    /**
     * Work row W-1080: the person approves the request with their own passkey, and the device
     * checked the person (user verification). The act the request runs is recorded at the level
     * biometric. A passkey of another person, or an answer with no check of the person, is refused.
     */
    public function decidePasskey(Request $r, Approvals $approvals, Passkeys $passkeys)
    {
        $d = $r->validate([
            'id' => 'required|uuid', 'credential' => 'required|string|max:1400', 'clientDataJSON' => 'required|string|max:4000',
            'authenticatorData' => 'required|string|max:4000', 'signature' => 'required|string|max:4000',
        ]);
        $userId = $passkeys->assert($r, $d['credential'], $d['clientDataJSON'], $d['authenticatorData'], $d['signature']);
        abort_unless($userId !== null && $userId === (string) $r->user()->id, 422, __('That passkey was not accepted.'));
        abort_unless(Passkeys::userVerified($d['authenticatorData']), 422, __('The device did not check that it is you. Use a passkey with a fingerprint, a face or the PIN of the device.'));

        return $this->decided($r, $approvals, $d['id'], true, Approvals::VIA_BIOMETRIC);
    }

    private function decided(Request $r, Approvals $approvals, string $id, bool $approve, string $via)
    {
        $d = ['id' => $id, 'approve' => $approve];
        // A request for a maintenance action is decided only by the node owner on their own signed-in session, never on a shared display.
        $admin = app(\App\Services\Admin\AdminCommands::class);
        $isAdmin = $admin->owns((string) $r->user()->id, $d['id']);
        abort_if($isAdmin && ! $admin->mayUse($r), 403, __('Only the box owner decides this, from their own signed-in device.'));
        abort_unless($approvals->decide((string) $r->user()->id, $d['id'], (bool) $d['approve'], $via), 409);
        // An approved request that stands for an assistant tool or a maintenance action runs now, once.
        $ran = $isAdmin
            ? $admin->decided((string) $r->user()->id, $d['id'], (bool) $d['approve'])
            : ($d['approve'] ? app(\App\Services\Assistant\AssistantService::class)->runApproved((string) $r->user()->id, $d['id']) : null);

        if (is_string($ran) && $ran !== '') {
            // The tool's answer joins the person's one conversation, so their other screens show it too (W-0588).
            rescue(function () use ($r, $d, $ran) {
                $tool = \Illuminate\Support\Facades\Schema::hasColumn('assistant_approvals', 'tool')
                    ? \Illuminate\Support\Facades\DB::table('assistant_approvals')->where('id', $d['id'])->where('user_id', $r->user()->id)->value('tool') : null;
                app(\App\Services\Assistant\OneConversation::class)->noteRan((string) $r->user()->id, $ran, is_string($tool) ? $tool : null, $d['id'], $r->input('conversation') === null ? null : (string) $r->input('conversation'));
            }, null, false);
        }

        // Work row W-1027: a press of a control that files, asked in the drawer, goes back to that drawer now, once.
        $pageAct = rescue(fn () => app(\App\Services\Assistant\Voice\PageVoice::class)->drawerDue((string) $r->user()->id, $d['id']), null, false);

        // Lane wi-voice-state-card: the record the approved tool made, for the confirmation card.
        return $this->state($r, $approvals) + ['ran' => $ran, 'ran_result' => $ran !== null ? app(\App\Services\Assistant\TurnResult::class)->last() : null, 'page_act' => $pageAct];
    }
}
