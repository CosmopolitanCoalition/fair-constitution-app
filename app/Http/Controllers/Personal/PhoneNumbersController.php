<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Outside\OutsideThreads;
use App\Services\Outside\PhoneAttendant;
use App\Services\Outside\TelephoneRoutes;
use App\Services\Outside\TwilioChannel;
use App\Services\Outside\TwilioNumbers;
use App\Services\Outside\TwilioVoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Phone numbers (W-0622), a part of the page People outside the mesh: add, change and remove a
 * Twilio number, set the rules for an incoming call, set up the phone assistant of a number, read
 * the words of a call it answered, and play a voicemail. Everything here is the
 * signed-in person's own. Each change answers with the numbers part of the page (TwilioNumbers).
 */
class PhoneNumbersController extends Controller
{
    /** Adds a Twilio number or changes one. The credential must be one this person may use. */
    public function save(Request $request)
    {
        $d = $request->validate([
            'id' => 'nullable|uuid', 'label' => 'nullable|string|max:80', 'secret_id' => 'required|uuid',
            'from_number' => 'required|string|max:30', 'account_sid' => 'nullable|string|max:40',
            'ring' => 'nullable|array|max:'.TwilioChannel::MAX_RING, 'ring.*' => 'nullable|string|max:200',
            'greeting' => 'nullable|string|max:300', 'enabled' => 'nullable|boolean',
        ]);
        $uid = (string) $request->user()->id;
        $threads = app(OutsideThreads::class);
        if (! empty($d['id'])) {
            $existing = $this->channel($uid, (string) $d['id']);
            abort_unless(TwilioChannel::is($existing), 404);
            // A change that leaves the Account SID empty keeps the one the number has.
            if (trim((string) ($d['account_sid'] ?? '')) === '') {
                $d['account_sid'] = TwilioChannel::config($existing)['account_sid'];
            }
        }
        $saved = $threads->saveChannel($uid, [
            'id' => $d['id'] ?? null, 'kind' => 'telephone', 'label' => $d['label'] ?? null, 'secret_id' => $d['secret_id'],
            'signing_secret_id' => null, 'enabled' => $d['enabled'] ?? true,
            'config' => ['adapter' => 'twilio', 'from_number' => $d['from_number'], 'account_sid' => $d['account_sid'] ?? '', 'ring' => $d['ring'] ?? [], 'greeting' => $d['greeting'] ?? ''],
        ]);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return response()->json($this->view($uid));
    }

    public function remove(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        abort_unless(TwilioChannel::is($this->channel($uid, $id)), 404);
        if (Schema::hasTable('telephone_routes')) {
            DB::table('telephone_routes')->where('channel_id', $id)->delete();
        }
        if (Schema::hasTable('phone_assistants')) {
            DB::table('phone_assistants')->where('channel_id', $id)->delete();
        }
        // The kept words and summaries of the calls of this number go with it.
        if (Schema::hasTable('phone_assistant_calls')) {
            DB::table('phone_assistant_calls')->where('channel_id', $id)->delete();
        }
        abort_unless(app(OutsideThreads::class)->removeChannel($uid, $id), 404);

        return response()->json($this->view($uid));
    }

    /** Reads the number at Twilio, or sets the addresses of this box on it. The answer goes with the numbers part. */
    public function provider(Request $request, string $id, string $act)
    {
        $uid = (string) $request->user()->id;
        $channel = $this->channel($uid, $id);
        abort_unless(TwilioChannel::is($channel), 404);
        $setup = app(\App\Services\Outside\TwilioSetup::class);

        return response()->json($this->view($uid) + ['provider' => ['id' => $id] + ($act === 'connect' ? $setup->point($channel) : $setup->check($channel))]);
    }

    /** Replaces the rules for incoming calls on one number. */
    public function routes(Request $request, string $id)
    {
        $d = $request->validate(['rules' => 'present|array|max:'.TelephoneRoutes::MAX, 'rules.*' => 'array']);
        $uid = (string) $request->user()->id;
        $channel = $this->channel($uid, $id);
        abort_unless(TwilioChannel::is($channel), 404);
        $saved = app(TelephoneRoutes::class)->save($uid, $channel, $d['rules']);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return response()->json($this->view($uid));
    }

    /** Saves how the phone assistant of one number speaks, what each kind of caller may ask for, and the limits of a call. */
    public function assistant(Request $request, string $id)
    {
        $d = $request->validate([
            'enabled' => 'required|boolean', 'greeting' => 'nullable|string|max:300', 'instructions' => 'nullable|string|max:4000',
            'acts' => 'nullable|array', 'acts.*' => 'array|max:3', 'acts.*.*' => 'string|in:'.implode(',', PhoneAttendant::ACTS),
            'transfer_target' => 'nullable|string|max:255',
            'days' => 'nullable|array|max:7', 'days.*' => 'integer|between:0,6', 'starts' => 'nullable|string|max:5', 'ends' => 'nullable|string|max:5',
            'languages' => 'nullable|array|max:'.PhoneAttendant::MAX_LANGUAGES, 'languages.*' => 'string|max:12',
            'speech' => 'nullable|string|in:'.implode(',', PhoneAttendant::SPEECH), 'brain' => 'nullable|string|in:main,local',
            'keep_words' => 'nullable|boolean', 'max_minutes' => 'nullable|integer|between:1,'.PhoneAttendant::MINUTES_MAX,
            'minute_price' => 'nullable|string|max:12', 'cost_limit' => 'nullable|string|max:12',
        ]);
        $uid = (string) $request->user()->id;
        $channel = $this->channel($uid, $id);
        abort_unless(TwilioChannel::is($channel), 404);
        $saved = app(PhoneAttendant::class)->save($uid, $channel, $d);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return response()->json($this->view($uid));
    }

    /** The words of one call the phone assistant answered, for the owner of the number only. */
    public function words(Request $request, string $id)
    {
        $lines = app(PhoneAttendant::class)->words((string) $request->user()->id, $id);
        abort_if($lines === null, 404);

        return response()->json(['lines' => $lines])->header('Cache-Control', 'private, no-store');
    }

    /** One voicemail, for the owner of the number only. The id is the call's or its row on the thread. */
    public function voicemail(Request $request, string $id)
    {
        $uid = (string) $request->user()->id;
        $call = DB::table('telephone_calls')->where('user_id', $uid)->where(fn ($q) => $q->where('id', $id)->orWhere('message_id', $id))->first();
        abort_unless($call && $call->recording_path && Storage::disk(TwilioVoice::DISK)->exists($call->recording_path), 404);

        return Storage::disk(TwilioVoice::DISK)->response($call->recording_path, 'voicemail.mp3', [
            'Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, no-store',
        ]);
    }

    private function channel(string $uid, string $id): ?object
    {
        return DB::table('outside_channels')->where('id', $id)->where('user_id', $uid)->where('kind', 'telephone')->first();
    }

    /** @return array<string, mixed> the numbers part of the page. No secret is in it. */
    private function view(string $uid): array
    {
        return app(TwilioNumbers::class)->view($uid);
    }
}
