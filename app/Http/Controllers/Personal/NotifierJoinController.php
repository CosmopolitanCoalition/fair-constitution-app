<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Notifier\NotifierJoinSettings;
use App\Services\Notifier\NotifierPresence;
use App\Services\Notifier\PresenceFromHome;
use Illuminate\Http\Request;

/**
 * Lane notifier-join: two more choices on the Notifier page of Settings, about the signed-in person only.
 *
 *   PUT  /settings/notifier/join            timers and alarms in quiet hours, and the Home Assistant entity that says who is home
 *   POST /settings/notifier/presence/auto   the hand switch goes back to automatic, so the entity decides again
 */
class NotifierJoinController extends Controller
{
    public function __construct(
        private readonly NotifierJoinSettings $settings,
        private readonly PresenceFromHome $home,
        private readonly NotifierPresence $presence,
    ) {}

    public function save(Request $r)
    {
        $d = $r->validate([
            'alarms_in_quiet' => 'sometimes|boolean',
            'presence_entity' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $saved = $this->settings->save((string) $r->user()->id, $d);
        if (is_string($saved)) {
            return response()->json(['message' => $saved, 'errors' => ['presence_entity' => [$saved]]], 422);
        }

        return ['join' => $saved, 'presence' => $this->presence->state((string) $r->user()->id)];
    }

    public function automatic(Request $r)
    {
        $uid = (string) $r->user()->id;
        $this->home->automatic($uid);

        return ['join' => $this->settings->of($uid), 'presence' => $this->presence->state($uid)];
    }
}
