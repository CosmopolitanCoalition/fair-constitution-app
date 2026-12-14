<?php

namespace App\Services\Outside;

use App\Jobs\FetchVoicemail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The call instructions (TwiML) a Twilio number gets, and the record of each incoming call (W-0622).
 *
 * An incoming call follows the owner's rules (TelephoneRoutes): it rings the owner's devices,
 * forwards to a second number, goes to a PBX address, or goes to voicemail. Devices of two kinds
 * ring in two rounds: first the sip: addresses, then the numbers. One round holds one kind only.
 * A call nobody answers goes to voicemail when the rule allows it.
 *
 * A voicemail is fetched from Twilio, stored on the private disk under the owner's id, and then
 * deleted at Twilio. Only the owner reads it. Every method here runs after the request signature
 * was checked.
 */
class TwilioVoice
{
    public const DISK = 'local';

    private const MAX_RECORD_SECONDS = 120;

    private const MAX_RECORDING_BYTES = 20 * 1024 * 1024;

    private const GREETING = 'The person you called cannot answer now. Leave a message after the tone.';

    public function __construct(
        private readonly OutsideThreads $threads,
        private readonly TelephoneRoutes $routes,
        private readonly TwilioChannel $twilio,
    ) {}

    public static function twiml(string $inner = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<Response>'.$inner.'</Response>';
    }

    public static function x(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** The instructions of an outgoing call: once the person's device answers, dial the other number. */
    public static function bridge(string $from, string $to): string
    {
        return self::twiml('<Dial callerId="'.self::x($from).'">'.self::noun($to).'</Dial>');
    }

    public static function noun(string $target): string
    {
        return str_starts_with($target, 'sip:') ? '<Sip>'.self::x($target).'</Sip>' : '<Number>'.self::x($target).'</Number>';
    }

    /**
     * The targets in ringing rounds: sip: addresses first, then numbers. A round holds one kind only.
     *
     * @param  list<string>  $targets
     * @return list<list<string>>
     */
    public static function rounds(array $targets): array
    {
        $sip = array_values(array_filter($targets, fn ($t) => str_starts_with($t, 'sip:')));
        $numbers = array_values(array_filter($targets, fn ($t) => ! str_starts_with($t, 'sip:')));

        return array_values(array_filter([$sip, $numbers], fn ($r) => $r !== []));
    }

    /** A call arrives. A blocked caller is turned away. Every other call follows the owner's rules. */
    public function incoming(object $channel, array $f): string
    {
        $uid = (string) $channel->user_id;
        $sid = self::callSid($f['CallSid'] ?? null);
        $address = OutsideThreads::normalize('telephone', is_scalar($f['From'] ?? null) ? (string) $f['From'] : '');
        $card = $address !== null ? $this->threads->contact($uid, 'telephone', $address) : null;
        if ($card && $card->contact_class === 'blocked') {
            return self::twiml('<Reject reason="busy"/>');
        }
        $route = $this->routes->choose($channel);
        $call = $sid !== null ? DB::table('telephone_calls')->where('channel_id', $channel->id)->where('external_id', $sid)->first() : null;
        $call ??= $this->start($channel, $sid, $address, $card, $route);

        if ($route['action'] === 'voicemail') {
            return $this->voicemail($channel, $call);
        }

        return $this->dial($channel, $call, self::rounds($route['targets'])[0] ?? [], $route['ring_seconds']);
    }

    /** The ringing round ended. Answered: done. Not answered: the next round, then voicemail when the rule allows it. */
    public function dialDone(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        if (! $call) {
            return self::twiml('<Hangup/>');
        }
        $status = is_scalar($f['DialCallStatus'] ?? null) ? (string) $f['DialCallStatus'] : '';
        if (in_array($status, ['completed', 'answered'], true)) {
            $this->mark($call, 'answered', 'Answered.');

            return self::twiml('<Hangup/>');
        }
        if ($status === 'canceled') {
            // The caller hung up while it rang.
            $this->mark($call, 'missed', 'Missed call.');

            return self::twiml('<Hangup/>');
        }
        $targets = json_decode((string) $call->route_targets, true) ?: [];
        $rounds = self::rounds(is_array($targets) ? array_values(array_filter($targets, 'is_string')) : []);
        $next = (int) $call->stage + 1;
        if (isset($rounds[$next])) {
            DB::table('telephone_calls')->where('id', $call->id)->update(['stage' => $next, 'updated_at' => now()]);

            return $this->dial($channel, $call, $rounds[$next], (int) $call->ring_seconds);
        }
        if ((bool) $call->voicemail_after) {
            return $this->voicemail($channel, $call);
        }
        $this->mark($call, 'missed', 'Missed call.');

        return self::twiml('<Hangup/>');
    }

    /** The caller finished speaking. The recording itself arrives by its own report. */
    public function recorded(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        if ($call && $call->status === 'recording' && (int) ($f['RecordingDuration'] ?? 0) <= 0) {
            $this->mark($call, 'missed', 'Missed call.');
        }

        return self::twiml('<Say>Thank you. Goodbye.</Say><Hangup/>');
    }

    /** Twilio reports that the recording is ready. It is fetched for the owner. */
    public function recordingReady(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        $url = is_scalar($f['RecordingUrl'] ?? null) ? (string) $f['RecordingUrl'] : '';
        $state = is_scalar($f['RecordingStatus'] ?? null) ? (string) $f['RecordingStatus'] : 'completed';
        if ($call && $state === 'completed' && self::recordingUrl($url, TwilioChannel::config($channel)['account_sid'])) {
            $seconds = is_numeric($f['RecordingDuration'] ?? null) ? (int) $f['RecordingDuration'] : null;
            FetchVoicemail::dispatch((string) $call->id, $url, $seconds);
        }

        return self::twiml();
    }

    /**
     * Fetches a voicemail, stores it for the owner, and deletes it at Twilio.
     * Returns false when it should be tried again later.
     */
    public function fetchRecording(string $callId, string $url, ?int $seconds): bool
    {
        $call = DB::table('telephone_calls')->where('id', $callId)->first();
        $channel = $call ? DB::table('outside_channels')->where('id', $call->channel_id)->first() : null;
        if (! $call || ! TwilioChannel::is($channel) || $call->recording_path) {
            return true;
        }
        $sid = TwilioChannel::config($channel)['account_sid'];
        // The token is sent only to Twilio's own address for this account.
        if (! self::recordingUrl($url, $sid)) {
            return true;
        }
        $token = $this->twilio->secret($channel);
        if ($token === null) {
            return true;
        }
        try {
            $res = Http::timeout(30)->withBasicAuth($sid, $token)->get($url.'.mp3');
        } catch (\Throwable) {
            return false;
        }
        if (! $res->successful()) {
            return false;
        }
        $audio = $res->body();
        if ($audio === '' || strlen($audio) > self::MAX_RECORDING_BYTES) {
            return true;
        }
        $path = 'voicemail/'.$call->user_id.'/'.$call->id.'.mp3';
        Storage::disk(self::DISK)->put($path, $audio);
        DB::table('telephone_calls')->where('id', $call->id)->update([
            'recording_path' => $path, 'recording_seconds' => $seconds, 'status' => 'voicemail', 'updated_at' => now(),
        ]);
        // The end-of-call report may have counted this call as missed already. It is counted as unread once.
        $counted = $call->status === 'missed';
        $body = 'Voicemail'.($seconds ? ', '.$seconds.' seconds' : '').'.';
        $this->mark(DB::table('telephone_calls')->where('id', $call->id)->first(), 'voicemail', $body, ! $counted);
        if ($counted && $call->thread_id) {
            DB::table('outside_threads')->where('id', $call->thread_id)->update(['last_at' => now(), 'last_preview' => $body, 'updated_at' => now()]);
        }
        try {
            // The copy at Twilio is removed, so the recording is kept for the owner only.
            Http::timeout(15)->withBasicAuth($sid, $token)->delete($url.'.json');
        } catch (\Throwable) {
            // The recording stays at Twilio. The owner can delete it in their Twilio account.
        }

        return true;
    }

    /** The final state of a call: its length, and the end of a call that nobody picked up. */
    public function callStatus(object $channel, array $f): string
    {
        $sid = self::callSid($f['CallSid'] ?? null);
        if ($sid === null) {
            return self::twiml();
        }
        $status = is_scalar($f['CallStatus'] ?? null) ? (string) $f['CallStatus'] : '';
        $final = ['completed' => 'completed', 'busy' => 'busy', 'no-answer' => 'no_answer', 'failed' => 'failed', 'canceled' => 'canceled'][$status] ?? null;
        $duration = is_numeric($f['CallDuration'] ?? null) ? (int) $f['CallDuration'] : null;
        if ($final !== null) {
            // A call placed from a conversation.
            DB::table('outside_messages')->where('channel_id', $channel->id)->where('external_id', $sid)->where('kind', 'call')->where('direction', 'out')
                ->update(['status' => $final, 'updated_at' => now()]);
        }
        $call = DB::table('telephone_calls')->where('channel_id', $channel->id)->where('external_id', $sid)->first();
        if ($call && $final !== null) {
            DB::table('telephone_calls')->where('id', $call->id)->update(['duration_seconds' => $duration, 'ended_at' => now(), 'updated_at' => now()]);
            if (in_array($call->status, ['ringing', 'recording'], true)) {
                $this->mark($call, 'missed', 'Missed call.');
            }
        }

        return self::twiml();
    }

    /** A delivery report of a text. A text that could not be delivered is marked failed, so it can be sent again. */
    public function messageStatus(object $channel, array $f): string
    {
        $sid = is_scalar($f['MessageSid'] ?? null) ? (string) $f['MessageSid'] : '';
        $status = is_scalar($f['MessageStatus'] ?? null) ? (string) $f['MessageStatus'] : '';
        if ($sid !== '' && in_array($status, ['failed', 'undelivered'], true)) {
            $code = is_scalar($f['ErrorCode'] ?? null) ? mb_substr((string) $f['ErrorCode'], 0, 12) : '';
            DB::table('outside_messages')->where('channel_id', $channel->id)->where('external_id', mb_substr($sid, 0, 200))->where('direction', 'out')
                ->where('kind', 'message')->update([
                    'status' => 'failed', 'error' => 'Twilio could not deliver this text'.($code !== '' ? ' (error '.$code.')' : '').'.', 'updated_at' => now(),
                ]);
        }

        return self::twiml();
    }

    /** True when an address is a recording of this account at Twilio's own REST address. */
    public static function recordingUrl(string $url, string $accountSid): bool
    {
        return $accountSid !== '' && (bool) preg_match('#^https://api\.twilio\.com/2010-04-01/Accounts/'.preg_quote($accountSid, '#').'/Recordings/RE[0-9a-fA-F]{32}$#', $url);
    }

    /** A provider call id (CA and 32 hex digits), or null. */
    public static function callSid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^CA[0-9a-fA-F]{32}$/', $value) ? $value : null;
    }

    /** One incoming call of this channel by its id, or null. */
    private function call(object $channel, string $callId): ?object
    {
        return Str::isUuid($callId) ? DB::table('telephone_calls')->where('id', $callId)->where('channel_id', $channel->id)->first() : null;
    }

    /** Records a new incoming call: on the caller's thread when the number is known, and in telephone_calls. */
    private function start(object $channel, ?string $sid, ?string $address, ?object $card, array $route): object
    {
        $uid = (string) $channel->user_id;
        $threadId = null;
        $messageId = null;
        if ($address !== null) {
            $thread = $this->threads->open($uid, 'telephone', $address, null, $card);
            $threadId = (string) $thread->id;
            $messageId = (string) Str::uuid();
            DB::table('outside_messages')->insertOrIgnore([
                'id' => $messageId, 'thread_id' => $threadId, 'user_id' => $uid, 'channel_id' => $channel->id,
                'direction' => 'in', 'kind' => 'call', 'body' => 'Incoming call.', 'external_id' => $sid,
                'status' => 'ringing', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('outside_threads')->where('id', $threadId)->update(['last_at' => now(), 'last_preview' => 'Incoming call', 'updated_at' => now()]);
        }
        $id = (string) Str::uuid();
        DB::table('telephone_calls')->insert([
            'id' => $id, 'channel_id' => $channel->id, 'user_id' => $uid, 'thread_id' => $threadId, 'message_id' => $messageId,
            'direction' => 'in', 'external_id' => $sid, 'remote' => $address,
            'route_action' => $route['action'], 'route_targets' => json_encode(array_values($route['targets'])),
            'ring_seconds' => $route['ring_seconds'], 'voicemail_after' => $route['voicemail_after'], 'stage' => 0,
            'status' => 'ringing', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('telephone_calls')->where('id', $id)->first();
    }

    /** @param  list<string>  $round */
    private function dial(object $channel, object $call, array $round, int $seconds): string
    {
        if ($round === []) {
            return $this->voicemail($channel, $call);
        }
        $nouns = implode('', array_map(fn ($t) => self::noun($t), $round));

        return self::twiml('<Dial timeout="'.max(5, min(60, $seconds)).'" action="'.self::x(TwilioChannel::hook($channel, 'dial', (string) $call->id)).'">'.$nouns.'</Dial>');
    }

    private function voicemail(object $channel, object $call): string
    {
        $cfg = TwilioChannel::config($channel);
        $this->mark($call, 'recording', 'Incoming call. The caller may leave a voicemail.');

        return self::twiml(
            '<Say>'.self::x($cfg['greeting'] !== '' ? $cfg['greeting'] : self::GREETING).'</Say>'
            .'<Record maxLength="'.self::MAX_RECORD_SECONDS.'" playBeep="true"'
            .' action="'.self::x(TwilioChannel::hook($channel, 'record', (string) $call->id)).'"'
            .' recordingStatusCallback="'.self::x(TwilioChannel::hook($channel, 'recording', (string) $call->id)).'"/>'
        );
    }

    /** Sets the state of a call and of its row on the thread. A missed call or a voicemail counts as unread. */
    private function mark(object $call, string $status, string $body, bool $unread = false): void
    {
        DB::table('telephone_calls')->where('id', $call->id)->update(['status' => $status, 'updated_at' => now()]);
        if (! $call->message_id) {
            return;
        }
        DB::table('outside_messages')->where('id', $call->message_id)->update(['status' => $status, 'body' => $body, 'updated_at' => now()]);
        if ($call->thread_id && ($unread || $status === 'missed')) {
            DB::table('outside_threads')->where('id', $call->thread_id)->update([
                'last_at' => now(), 'last_preview' => mb_substr($body, 0, 200), 'unread' => DB::raw('unread + 1'), 'updated_at' => now(),
            ]);
        }
    }
}
