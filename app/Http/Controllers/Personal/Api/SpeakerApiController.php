<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Display\SpeakerGate;
use App\Services\Display\VoicePrints;
use App\Services\Household\Households;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0538 - the room loop and speaker identification.
 *
 * The room loop holds a voice key of one member of the household. It sends the print of a heard
 * voice (a list of numbers its own model made on the room box; never audio). This node proposes
 * the closest member and says what the display must ask first. The proposal changes no sign-in and
 * opens nothing. The loop also hands in the phrases of a person who started an enrolment.
 *
 * A room box with no speaker model sends no print. The display then asks who is speaking when the
 * household has two or more people. In a household of one person nobody is asked, and the loop is
 * told to ask again only after AGAIN_SECONDS.
 *
 * No answer here holds a print. The household is the key owner's own household.
 */
class SpeakerApiController extends Controller
{
    /** A room box with no speaker model in a household of one person asks the node again after this time. */
    public const AGAIN_SECONDS = 600;

    public function __construct(private readonly SpeakerGate $gate, private readonly VoicePrints $prints, private readonly Households $households) {}

    /** A heard voice: the proposed person, the strength, what the display asks, and the sentence to say. */
    public function propose(Request $r): JsonResponse
    {
        $d = $r->validate([
            'vector' => 'nullable|array|min:'.VoicePrints::MIN_DIMS.'|max:'.VoicePrints::MAX_DIMS, 'vector.*' => 'numeric',
            'act' => 'nullable|string|max:16', 'model' => 'nullable|string|max:60',
        ]);
        $household = $this->household($r);
        if (! isset($d['vector'])) {
            // The room box has no speaker model. One person in the household: nobody else can be meant,
            // so the question "who is speaking" is left out. Every other question stays (a private act asks to unlock).
            if (SpeakerGate::ask('none', (string) ($d['act'] ?? 'open')) === 'who' && count(app(\App\Services\Household\SharedDisplay::class)->people($household)) < 2) {
                return response()->json(['proposed' => null, 'strength' => 'none', 'act' => (string) ($d['act'] ?? 'open'), 'ask' => 'none', 'say' => '', 'again_s' => self::AGAIN_SECONDS]);
            }
            $proposal = ['user_id' => null, 'name' => null, 'strength' => 'none'];
        } else {
            $proposal = $this->gate->propose($household, array_map('floatval', $d['vector']), (string) ($d['model'] ?? ''));
        }
        $entry = $this->gate->heard($household, $proposal, (string) ($d['act'] ?? 'open'));

        return response()->json([
            'proposed' => $proposal['user_id'] !== null ? ['user_id' => $proposal['user_id'], 'name' => $proposal['name']] : null,
            'strength' => $proposal['strength'], 'act' => $entry['act'], 'ask' => $entry['ask'],
            'say' => SpeakerGate::say($entry['ask'], $proposal['name']),
        ]);
    }

    /** The person a member tapped on the display for an open act, or null. */
    public function answered(Request $r): JsonResponse
    {
        return response()->json(['answer' => $this->gate->answered($this->household($r))]);
    }

    /** Whether a person waits to enrol their voice here, with their name. */
    public function pending(Request $r): JsonResponse
    {
        $household = $this->household($r);
        $uid = $this->gate->pendingEnrol($household);
        $name = null;
        if ($uid !== null) {
            foreach (app(\App\Services\Household\SharedDisplay::class)->people($household) as $p) {
                $name = $p['user_id'] === $uid ? $p['name'] : $name;
            }
        }

        return response()->json(['pending' => $uid !== null, 'name' => $name]);
    }

    /** The phrases of the waiting person. They become that person's sealed print. */
    public function enrol(Request $r): JsonResponse
    {
        $d = $r->validate(['samples' => 'required|array', 'model' => 'nullable|string|max:60']);
        $household = $this->household($r);
        $uid = $this->gate->pendingEnrol($household);
        abort_if($uid === null, 409, __('Nobody started a voice enrolment. Start it on your own settings page first.'));
        abort_unless($this->prints->ready(), 422, __('This box cannot keep voice prints yet.'));
        $problem = $this->prints->problem($d['samples']);
        abort_if($problem !== null, 422, (string) $problem);
        $this->prints->enrol($uid, $d['samples'], (string) ($d['model'] ?? ''));
        $this->gate->endEnrol($uid, $this->households->ids($uid));

        return response()->json(['enrolled' => true, 'say' => __('Done. I will know your voice now. You can delete it on your settings page.')], 201);
    }

    private function household(Request $r): string
    {
        return (string) $this->households->home((string) $r->user()->id)->id;
    }
}
