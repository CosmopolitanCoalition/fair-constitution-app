<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierBusy;
use App\Services\Notifier\NotifierPresence;
use App\Services\Notifier\NotifierSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane notifier (W-0736): the Notifier page of Settings.
 *
 * A person sets their quiet hours, digest times, channels for each priority and flood window, says
 * whether they are at home, sends themselves a test signal and reads the record of every decision
 * about signals to them. Every action is about the signed-in person only.
 */
class NotifierController extends Controller
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly NotifierSettings $settings,
        private readonly NotifierPresence $presence,
        private readonly NotifierBusy $busy,
    ) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/Notifier', $this->state($r));
    }

    public function data(Request $r)
    {
        return $this->state($r);
    }

    public function save(Request $r)
    {
        $d = $r->validate([
            'digest_times' => 'sometimes|array|max:'.NotifierSettings::MAX_DIGESTS,
            'digest_times.*' => ['string', 'regex:/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/'],
            'p1_channels' => 'sometimes|array|max:3', 'p1_channels.*' => 'string|in:'.implode(',', NotifierSettings::CHANNELS),
            'p2_channels' => 'sometimes|array|max:3', 'p2_channels.*' => 'string|in:'.implode(',', NotifierSettings::CHANNELS),
            'p3_channels' => 'sometimes|array|max:2', 'p3_channels.*' => 'string|in:'.implode(',', NotifierSettings::DIGEST_CHANNELS),
            'flood_window_minutes' => 'sometimes|integer|between:1,240',
            'flood_count' => 'sometimes|integer|between:1,50',
            'quiet_on' => 'sometimes|boolean',
            'quiet_from' => ['sometimes', 'string', 'regex:/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/'],
            'quiet_until' => ['sometimes', 'string', 'regex:/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/'],
        ]);
        $this->settings->save((string) $r->user()->id, $d);

        return $this->state($r);
    }

    /** The person sends a test signal to themselves, at the priority they pick. */
    public function test(Request $r)
    {
        $d = $r->validate(['priority' => 'required|integer|in:1,2,3']);
        $p = (int) $d['priority'];
        $title = [1 => __('Test signal: urgent'), 2 => __('Test signal: announced once'), 3 => __('Test signal: waits for your digest')][$p];
        $this->notifier->toPerson((string) $r->user()->id, 'test', $p, $title, __('You sent this test from the Notifier page.'));

        return $this->state($r);
    }

    /** The person says they are at home or away. */
    public function presence(Request $r)
    {
        $d = $r->validate(['state' => 'required|string|in:'.implode(',', NotifierPresence::STATES)]);
        $this->presence->mark((string) $r->user()->id, $d['state'], 'person');

        return $this->state($r);
    }

    /** The display says a live call or a dictation of the person started or ended. */
    public function busy(Request $r)
    {
        $d = $r->validate(['kind' => 'required|string|in:'.implode(',', NotifierBusy::KINDS), 'on' => 'required|boolean']);
        $this->busy->mark((string) $r->user()->id, $d['kind'], (bool) $d['on']);

        return ['busy' => $this->busy->busy((string) $r->user()->id)];
    }

    /** The room voice loop takes the lines it should say. Each line is handed out once. */
    public function unspoken(Request $r)
    {
        return ['data' => $this->notifier->unspoken((string) $r->user()->id)];
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = (string) $r->user()->id;

        return [
            'settings' => $this->settings->of($uid),
            'record' => $this->notifier->record($uid),
            'presence' => $this->presence->state($uid),
            'channels' => NotifierSettings::CHANNELS,
            'digest_channels' => NotifierSettings::DIGEST_CHANNELS,
            'max_digests' => NotifierSettings::MAX_DIGESTS,
            'timezone' => (string) ($r->user()->timezone ?: config('app.timezone')),
            // Lane notifier-join: timers in quiet hours and the Home Assistant entity that says who is home.
            'join' => app(\App\Services\Notifier\NotifierJoinSettings::class)->of($uid),
        ];
    }
}
