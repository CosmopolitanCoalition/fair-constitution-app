<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Display\DisplayPlaces;
use App\Services\Display\SpeakerGate;
use App\Services\Display\VoicePrints;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0538 - several people at one screen.
 *
 * The place: each person's page and open tab group on a display, kept while they use it and given
 * back when they take the display again. The speaker: the display shows who the room loop thinks
 * is speaking and asks before it acts. The voice print: a person enrols their own voice, or deletes
 * it, by their own choice.
 *
 * Nothing here signs a person in. Taking the display stays with the PIN or the passkey of the picker.
 */
class PeopleAtScreenController extends Controller
{
    public function __construct(
        private readonly DisplayPlaces $places,
        private readonly SpeakerGate $gate,
        private readonly VoicePrints $prints,
        private readonly SharedDisplay $display,
        private readonly Households $households,
    ) {}

    /** The person's own place on this display. A guest or a locked display has none. */
    public function place(Request $r)
    {
        if (DisplaySession::mode($r) !== null) {
            return ['place' => null];
        }

        return ['place' => $this->places->get($this->me($r), DisplaySession::key($r))];
    }

    /** Keeps the person's place on this display. A guest keeps nothing. */
    public function savePlace(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['path' => 'required|string|max:320', 'group_id' => 'nullable|uuid']);
        abort_unless($this->places->put($this->me($r), DisplaySession::key($r), $d['path'], $d['group_id'] ?? null), 422, __('That page is not kept as a place.'));

        return ['place' => $this->places->get($this->me($r), DisplaySession::key($r))];
    }

    /** Who the room loop thinks is speaking at this display, and what the display asks. Names only. */
    public function speaker(Request $r)
    {
        $this->kiosk($r);

        return ['speaker' => $this->gate->current($this->display->household($r))];
    }

    /**
     * A person at the display says who is speaking. For an open act the room loop goes on. For a
     * private act the display asks for that person's PIN or passkey on the picker. A locked area,
     * a payment or a vote is never done on a shared display by voice.
     */
    public function answer(Request $r)
    {
        $this->kiosk($r);
        $d = $r->validate(['user_id' => 'required|uuid', 'act' => 'required|string|max:16']);
        $household = $this->display->household($r);
        abort_unless($this->display->isMember($household, $d['user_id']), 404);
        $ask = SpeakerGate::ask('strong', $d['act']);
        // The act the room loop heard decides too: the display cannot name a private or refused act as an open one.
        $heard = $this->gate->current($household);
        if ($heard !== null) {
            $rank = ['none' => 0, 'unlock' => 1, 'refuse' => 2];
            $heardAsk = SpeakerGate::ask('strong', (string) $heard['act']);
            $ask = $rank[$heardAsk] > $rank[$ask] ? $heardAsk : $ask;
        }
        if ($ask === 'refuse') {
            return response()->json(['ask' => 'refuse', 'message' => SpeakerGate::say('refuse', null)], 403);
        }
        if ($ask === 'unlock') {
            // The tap names the person only. Their private items wait for their PIN or passkey.
            return response()->json(['ask' => 'unlock', 'user_id' => $d['user_id'], 'message' => SpeakerGate::say('unlock', null)], 409);
        }
        $this->gate->answer($household, $d['user_id']);

        return ['ask' => 'none'];
    }

    /** The voice print settings page. */
    public function page(Request $r)
    {
        return Inertia::render('Personal/VoicePrint', $this->printState($r));
    }

    public function printData(Request $r)
    {
        return $this->printState($r);
    }

    /**
     * The person asks to enrol their voice. The room loop of their household takes it for a few
     * minutes: the person says "learn my voice" and reads three short phrases. It is refused on a
     * display a PIN opened, so a person who only knows a PIN cannot enrol a voice for someone else.
     */
    public function start(Request $r)
    {
        abort_if(DisplaySession::mode($r) !== null || DisplaySession::openedByPin($r), 403, __('Enrol your voice from your own device, or after you unlock the display with your passkey.'));
        abort_unless($this->prints->ready(), 422, __('This box cannot keep voice prints yet. Ask the operator to update it.'));
        $uid = $this->me($r);
        $this->gate->startEnrol($uid, $this->households->ids($uid));

        return $this->printState($r);
    }

    /**
     * Work row W-1119: the person agrees that meetings use the own voice print to write the own name, or takes that back.
     * The agreement is given on the person's own device, as the enrolment is. Taking it back works everywhere.
     */
    public function meetings(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $agree = (bool) $r->validate(['on' => 'required|boolean'])['on'];
        abort_if($agree && (DisplaySession::mode($r) !== null || DisplaySession::openedByPin($r)), 403, __('Do this from your own device, or after you unlock the display with your passkey.'));
        abort_unless($this->prints->setMeetings($this->me($r), $agree) || ! $agree, 422, __('Teach this box your voice first.'));

        return $this->printState($r);
    }

    /** The person deletes their voice print. A waiting enrolment ends too. */
    public function delete(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $uid = $this->me($r);
        $this->prints->delete($uid);
        $this->gate->endEnrol($uid, $this->households->ids($uid));

        return $this->printState($r);
    }

    /** @return array{print: array<string, mixed>, waiting: bool, can_enrol: bool} */
    private function printState(Request $r): array
    {
        if (DisplaySession::mode($r) !== null) {
            return ['print' => ['meetings' => false, 'enrolled' => false, 'samples' => 0, 'model' => '', 'updated_at' => null], 'waiting' => false, 'can_enrol' => false];
        }
        $uid = $this->me($r);
        $waiting = false;
        foreach ($this->households->ids($uid) as $h) {
            $waiting = $waiting || $this->gate->pendingEnrol($h) === $uid;
        }

        return ['print' => $this->prints->status($uid), 'waiting' => $waiting, 'can_enrol' => ! DisplaySession::openedByPin($r) && $this->prints->ready()];
    }

    private function kiosk(Request $r): void
    {
        abort_unless(DisplaySession::isKiosk($r), 403, __('Only a shared display can do this.'));
    }

    private function me(Request $r): string
    {
        return (string) $r->user()->id;
    }
}
