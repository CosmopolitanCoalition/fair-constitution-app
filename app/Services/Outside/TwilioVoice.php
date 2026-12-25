<?php

namespace App\Services\Outside;

use App\Services\Rooms\PhoneRooms;
use App\Support\ReaderLanguage;
use App\Jobs\FetchVoicemail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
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
 * Work row W-0532: with the rule "the assistant answers my own call" a call from the owner's own
 * telephone reaches the assistant. The caller number alone opens nothing (a caller number can be
 * faked): the caller keys in the owner's display PIN first. Three wrong PINs end the call. Wrong
 * PINs are also counted over all calls (the limits of the display), so new calls give no new tries. After the
 * PIN each thing the caller says is one spoken turn through the same door as a room microphone
 * (SpokenDoor), as the owner. Nothing of the call is recorded. The words go to the conversation of
 * the owner like every spoken turn.
 *
 * The rule "the phone assistant answers" sends every caller to PhoneAttendant: the assistant of the
 * person, or the receptionist of the organization that owns the number. A caller there is a stranger
 * and never reaches the owner's own assistant.
 *
 * A voicemail is fetched from Twilio, stored on the private disk under the owner's id, and then
 * deleted at Twilio. Only the owner reads it. Every method here runs after the request signature
 * was checked.
 */
class TwilioVoice
{
    public const DISK = 'local';

    private const MAX_RECORD_SECONDS = 120;

    /** The final states Twilio reports, in the words of the store. */
    private const FINAL = ['completed' => 'completed', 'answered' => 'completed', 'busy' => 'busy', 'no-answer' => 'no_answer', 'failed' => 'failed', 'canceled' => 'canceled'];

    private const MAX_RECORDING_BYTES = 20 * 1024 * 1024;

    private const GREETING = 'The person you called cannot answer now. Leave a message after the tone.';

    /** Work row W-0677: the words of the spoken menu after the name, and the seconds it waits for a key. */
    private const MENU = 'Press 1 to ring. Press 2 to leave a message.';

    private const MENU_SECONDS = 6;

    /** Work row W-0532: wrong PINs that end a call, the most turns of one call, and how long a call may talk to the assistant. */
    public const PIN_TRIES = 3;

    /** Wrong PINs over all calls, in 15 minutes and in one day. After that no call is asked for a PIN and none is taken: it goes to voicemail. */
    public const PIN_TRIES_SHORT = 5;

    public const PIN_TRIES_DAY = 20;

    public const ASSISTANT_TURNS = 40;

    public const ASSISTANT_MINUTES = 30;

    public function __construct(
        private readonly OutsideThreads $threads,
        private readonly TelephoneRoutes $routes,
        private readonly TwilioChannel $twilio,
    ) {}

    /**
     * Lane reader-language: the languages Twilio speaks and hears, by the language code of this app.
     * The spoken menu, the answers of the assistant and the speech it listens for use the language of
     * the owner of the number. A language that is not in this list gets no attribute: Twilio then uses
     * its own default, English, as before.
     */
    public const LANGUAGES = [
        'ca' => 'ca-ES', 'da' => 'da-DK', 'de' => 'de-DE', 'es' => 'es-ES', 'fi' => 'fi-FI', 'fr' => 'fr-FR', 'it' => 'it-IT',
        'ja' => 'ja-JP', 'ko' => 'ko-KR', 'nb' => 'nb-NO', 'nl' => 'nl-NL', 'pl' => 'pl-PL', 'pt' => 'pt-BR', 'pt-BR' => 'pt-BR',
        'pt-PT' => 'pt-PT', 'ru' => 'ru-RU', 'sv' => 'sv-SE', 'zh-Hans' => 'zh-CN', 'zh-Hant' => 'zh-TW',
    ];

    /** The language attribute of a Say or a speech Gather for the language in use, or nothing for English and for a language Twilio lacks. */
    public static function lang(?string $locale = null): string
    {
        $locale = $locale ?? (string) app()->getLocale();
        $code = self::LANGUAGES[$locale] ?? self::LANGUAGES[ReaderLanguage::speechCode($locale)] ?? null;

        return $code === null ? '' : ' language="'.$code.'"';
    }

    public static function twiml(string $inner = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<Response>'.$inner.'</Response>';
    }

    public static function x(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * The instructions of an outgoing call: once the person's device answers, dial the other number.
     * $report is the address Twilio tells whether the other person answered.
     */
    public static function bridge(string $from, string $to, string $report): string
    {
        return self::twiml('<Dial callerId="'.self::x($from).'" action="'.self::x($report).'">'.self::noun($to).'</Dial>');
    }

    /** The other side of a call placed from a conversation ended. Its state is the state of the call. */
    public function bridgeDone(object $channel, array $f): string
    {
        $sid = self::callSid($f['CallSid'] ?? null);
        $state = self::FINAL[is_scalar($f['DialCallStatus'] ?? null) ? (string) $f['DialCallStatus'] : ''] ?? null;
        if ($sid !== null && $state !== null) {
            DB::table('outside_messages')->where('channel_id', $channel->id)->where('external_id', $sid)->where('kind', 'call')->where('direction', 'out')
                ->update(['status' => $state, 'updated_at' => now()]);
        }

        return self::twiml('<Hangup/>');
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
        $route = $this->routes->choose($channel, null, $address);
        $call = $sid !== null ? DB::table('telephone_calls')->where('channel_id', $channel->id)->where('external_id', $sid)->first() : null;
        $call ??= $this->start($channel, $sid, $address, $card, $route);

        if ($route['action'] === 'voicemail') {
            return $this->voicemail($channel, $call);
        }
        if ($route['action'] === 'assistant') {
            // No display PIN, or too many wrong PINs before this call: the call goes to voicemail.
            return app(\App\Services\Household\SharedDisplay::class)->hasPin($uid) && ! self::pinHeld($uid) ? $this->askPin($channel, $call, false) : $this->voicemail($channel, $call);
        }

        if ($route['action'] === 'menu') {
            return $this->menu($channel, $call);
        }
        if ($route['action'] === PhoneAttendant::ACTION) {
            // The phone assistant of the person, or the receptionist of the organization, answers the caller.
            return app(PhoneAttendant::class)->answer($channel, $call, $card);
        }
        if ($route['action'] === PhoneRooms::ACTION) {
            // W-1118: the caller keys in the code of a guest link and joins that call.
            return app(PhoneRooms::class)->ask($channel, $call);
        }

        return $this->dial($channel, $call, self::rounds($route['targets'])[0] ?? [], $route['ring_seconds']);
    }

    /**
     * Work row W-0677: the spoken menu of a call. The caller hears who they reached and two choices.
     * With no key the call goes on to voicemail.
     */
    private function menu(object $channel, object $call): string
    {
        $owner = DB::table('users')->where('id', $channel->user_id)->first();
        $name = trim((string) ($owner->display_name ?? '')) ?: trim((string) ($owner->name ?? ''));
        $say = ($name !== '' ? __('You have reached :name.', ['name' => $name]).' ' : '').__(self::MENU);
        $voicemail = $this->voicemail($channel, $call);

        return self::twiml(
            '<Gather input="dtmf" numDigits="1" timeout="'.self::MENU_SECONDS.'" action="'.self::x(TwilioChannel::hook($channel, 'menu', (string) $call->id)).'">'
            .'<Say'.self::lang().'>'.self::x($say).'</Say></Gather>'
            // No key: the instructions go on with the voicemail of the number.
            .(string) preg_replace('#^.*?<Response>|</Response>\s*$#s', '', $voicemail)
        );
    }

    /** The caller pressed a key of the menu. Key 1 rings the owner's devices. Every other key goes to voicemail. */
    public function menuKey(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        if (! $call || (string) $call->route_action !== 'menu') {
            return self::twiml('<Hangup/>');
        }
        $key = is_scalar($f['Digits'] ?? null) ? trim((string) $f['Digits']) : '';
        if ($key === '1' && (int) $call->stage === 0) {
            $targets = array_values(array_filter((array) json_decode((string) $call->route_targets, true), 'is_string'));

            // The menu set the state for a voicemail. The devices ring now, so the call says that.
            $this->mark($call, 'ringing', __('Incoming call.'));

            return $this->dial($channel, $call, self::rounds($targets)[0] ?? [], (int) $call->ring_seconds);
        }

        return $this->voicemail($channel, $call);
    }

    /** The caller keyed in digits. A right PIN opens the assistant for this call. Three wrong PINs end the call. */
    public function assistantPin(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        if (! $call || (string) $call->route_action !== 'assistant') {
            return self::twiml('<Hangup/>');
        }
        $uid = (string) $channel->user_id;
        $triesKey = 'twl:assistant:tries:'.$call->id;
        if (self::pinHeld($uid) || (int) Cache::get($triesKey, 0) >= self::PIN_TRIES) {
            return self::twiml('<Say'.self::lang().'>'.self::x(__('That PIN is not right. Goodbye.')).'</Say><Hangup/>');
        }
        $digits = is_scalar($f['Digits'] ?? null) ? preg_replace('/\D+/', '', (string) $f['Digits']) : '';
        if ($digits !== '' && app(\App\Services\Household\SharedDisplay::class)->checkPin($uid, (string) $digits)) {
            Cache::forget($triesKey);
            RateLimiter::clear(self::pinKeys($uid)[0]);
            RateLimiter::clear(self::pinKeys($uid)[1]);
            Cache::put('twl:assistant:open:'.$call->id, 0, now()->addMinutes(self::ASSISTANT_MINUTES));
            $this->mark($call, 'answered', __('Answered by the assistant.'));

            return $this->listen($channel, $call, __('Yes? Say what you need.'));
        }
        $tries = (int) Cache::get($triesKey, 0) + 1;
        Cache::put($triesKey, $tries, now()->addMinutes(self::ASSISTANT_MINUTES));
        RateLimiter::hit(self::pinKeys($uid)[0], 900);
        RateLimiter::hit(self::pinKeys($uid)[1], 86400);
        if ($tries >= self::PIN_TRIES) {
            $this->mark($call, 'missed', __('A caller from your own number gave a wrong PIN three times.'), true);

            return self::twiml('<Say'.self::lang().'>'.self::x(__('That PIN is not right. Goodbye.')).'</Say><Hangup/>');
        }

        return $this->askPin($channel, $call, true);
    }

    /** The counters of wrong PINs by telephone of one person. They are not the counters of the display, so a caller cannot lock the display. */
    private static function pinKeys(string $uid): array
    {
        return ['twl-pin:'.$uid, 'twl-pin-day:'.$uid];
    }

    private static function pinHeld(string $uid): bool
    {
        [$short, $day] = self::pinKeys($uid);

        return RateLimiter::tooManyAttempts($short, self::PIN_TRIES_SHORT) || RateLimiter::tooManyAttempts($day, self::PIN_TRIES_DAY);
    }

    /** The caller said something after the PIN. It is one spoken turn of the owner. */
    public function assistantTurn(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        $openKey = $call ? 'twl:assistant:open:'.$call->id : '';
        $turns = $call ? Cache::get($openKey) : null;
        if (! $call || (string) $call->route_action !== 'assistant' || $turns === null) {
            // No PIN was given for this call: nothing is heard.
            return self::twiml('<Hangup/>');
        }
        $words = is_scalar($f['SpeechResult'] ?? null) ? trim(mb_substr((string) $f['SpeechResult'], 0, \App\Services\Assistant\Voice\SpokenDoor::WORDS_MAX)) : '';
        $plain = trim((string) preg_replace('/[^\p{L}\p{M} ]+/u', '', mb_strtolower($words)));
        if ($words === '' || \App\Services\Assistant\Voice\CommandWords::current()->is('phone_goodbye', $plain) || (int) $turns >= self::ASSISTANT_TURNS) {
            Cache::forget($openKey);

            return self::twiml('<Say'.self::lang().'>'.self::x(__('Goodbye.')).'</Say><Hangup/>');
        }
        Cache::put($openKey, (int) $turns + 1, now()->addMinutes(self::ASSISTANT_MINUTES));
        $owner = \App\Models\User::query()->find($channel->user_id);
        if (! $owner || in_array((string) $owner->status, ['closed', 'deceased'], true)) {
            Cache::forget($openKey);

            return self::twiml('<Hangup/>');
        }
        try {
            $reply = app(\App\Services\Assistant\Voice\SpokenDoor::class)->turn($owner, '', $words, 'phone-'.$call->id);
            $speech = $reply['speech'] !== '' ? $reply['speech'] : __('Done.');
        } catch (\Throwable $e) {
            report($e);
            $speech = __('The assistant cannot answer now. Try again later.');
        }

        return $this->listen($channel, $call, mb_substr($speech, 0, 1200));
    }

    private function askPin(object $channel, object $call, bool $again): string
    {
        $say = $again ? __('That PIN is not right. Enter your PIN, then press the hash key.') : __('Enter your PIN, then press the hash key.');

        return self::twiml(
            '<Gather input="dtmf" finishOnKey="#" timeout="10" numDigits="8" action="'.self::x(TwilioChannel::hook($channel, 'assistant-pin', (string) $call->id)).'">'
            .'<Say'.self::lang().'>'.self::x($say).'</Say></Gather><Hangup/>'
        );
    }

    /** Says one answer and listens for the next words of the caller. Silence ends the call. */
    private function listen(object $channel, object $call, string $say): string
    {
        return self::twiml(
            '<Gather input="speech"'.self::lang().' speechTimeout="auto" timeout="8" action="'.self::x(TwilioChannel::hook($channel, 'assistant', (string) $call->id)).'">'
            .'<Say'.self::lang().'>'.self::x($say).'</Say></Gather>'
            .'<Say'.self::lang().'>'.self::x(__('Goodbye.')).'</Say><Hangup/>'
        );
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
            $this->mark($call, 'answered', __('Answered.'));

            return self::twiml('<Hangup/>');
        }
        if ($status === 'canceled') {
            // The caller hung up while it rang.
            $this->mark($call, 'missed', __('Missed call.'));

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
        $this->mark($call, 'missed', __('Missed call.'));

        return self::twiml('<Hangup/>');
    }

    /** The caller finished speaking. The recording itself arrives by its own report. */
    public function recorded(object $channel, string $callId, array $f): string
    {
        $call = $this->call($channel, $callId);
        if ($call && $call->status === 'recording' && (int) ($f['RecordingDuration'] ?? 0) <= 0) {
            $this->mark($call, 'missed', __('Missed call.'));
        }

        return self::twiml('<Say'.self::lang().'>'.self::x(__('Thank you. Goodbye.')).'</Say><Hangup/>');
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
        // Lane reader-language: a queue worker fetches the recording. The line is in the language of the owner of the number.
        $body = ReaderLanguage::as((string) $call->user_id, fn () => $seconds ? trans_choice('{1} Voicemail, :seconds second.|[2,*] Voicemail, :seconds seconds.', (int) $seconds, ['seconds' => $seconds]) : __('Voicemail.'));
        $this->mark(DB::table('telephone_calls')->where('id', $call->id)->first(), 'voicemail', $body, ! $counted);
        if ($counted && $call->thread_id) {
            DB::table('outside_threads')->where('id', $call->thread_id)->update(['last_at' => now(), 'last_preview' => $body, 'updated_at' => now()]);
            app(OutsideNotice::class)->raise((string) $call->user_id, (string) $call->thread_id, (string) $call->message_id, null, 'voicemail');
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
        $final = self::FINAL[$status] ?? null;
        $duration = is_numeric($f['CallDuration'] ?? null) ? (int) $f['CallDuration'] : null;
        if ($final !== null) {
            // A call placed from a conversation. This report is about the person's own device. When the other
            // side was dialled, bridgeDone wrote its state already, and that state stays.
            DB::table('outside_messages')->where('channel_id', $channel->id)->where('external_id', $sid)->where('kind', 'call')->where('direction', 'out')->where('status', 'calling')
                ->update(['status' => $final, 'updated_at' => now()]);
        }
        $call = DB::table('telephone_calls')->where('channel_id', $channel->id)->where('external_id', $sid)->first();
        if ($call && $final !== null) {
            DB::table('telephone_calls')->where('id', $call->id)->update(['duration_seconds' => $duration, 'ended_at' => now(), 'updated_at' => now()]);
            if (in_array($call->status, ['ringing', 'recording'], true)) {
                $this->mark($call, 'missed', __('Missed call.'));
            }
            if ((string) $call->route_action === PhoneAttendant::ACTION) {
                // A call the phone assistant answered is closed, and its summary is written for the owner.
                app(PhoneAttendant::class)->ended($call, $duration);
            }
            if ((string) $call->route_action === PhoneRooms::ACTION) {
                app(PhoneRooms::class)->leave($call);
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
                    'status' => 'failed', 'error' => $code !== '' ? __('Twilio could not deliver this text. Its error number is :number.', ['number' => $code]) : __('Twilio could not deliver this text.'), 'updated_at' => now(),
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
                'direction' => 'in', 'kind' => 'call', 'body' => __('Incoming call.'), 'external_id' => $sid,
                'status' => 'ringing', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('outside_threads')->where('id', $threadId)->update(['last_at' => now(), 'last_preview' => __('Incoming call.'), 'updated_at' => now()]);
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

    public function voicemail(object $channel, object $call): string
    {
        $cfg = TwilioChannel::config($channel);
        $this->mark($call, 'recording', __('Incoming call. The caller may leave a voicemail.'));

        return self::twiml(
            '<Say'.self::lang().'>'.self::x($cfg['greeting'] !== '' ? $cfg['greeting'] : __(self::GREETING)).'</Say>'
            .'<Record maxLength="'.self::MAX_RECORD_SECONDS.'" playBeep="true"'
            .' action="'.self::x(TwilioChannel::hook($channel, 'record', (string) $call->id)).'"'
            .' recordingStatusCallback="'.self::x(TwilioChannel::hook($channel, 'recording', (string) $call->id)).'"/>'
        );
    }

    /** Sets the state of a call and of its row on the thread. A missed call or a voicemail counts as unread. */
    public function mark(object $call, string $status, string $body, bool $unread = false): void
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
            // W-0548: a missed call or a voicemail is told on the owner's devices, one time for each call.
            app(OutsideNotice::class)->raise((string) $call->user_id, (string) $call->thread_id, (string) $call->message_id);
        }
    }
}
