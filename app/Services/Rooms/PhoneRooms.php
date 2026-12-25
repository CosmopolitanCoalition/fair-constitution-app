<?php

namespace App\Services\Rooms;

use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Models\User;
use App\Services\Outside\PhoneAttendant;
use App\Services\Outside\TwilioChannel;
use App\Services\Outside\TwilioVoice;
use App\Support\SecretVault;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - a person joins a call of this box by telephone. The owner of a Twilio number gives it the rule "a caller
 * joins a call with a code" (TelephoneRoutes). Each guest link then has a code of eight digits. The caller keys it
 * in, waits, and the host lets them in as every other guest. The sound goes from Twilio to the phone stream program
 * of the box and from there to the call server. Nothing is recorded and no word is written down.
 *
 * GUARDS
 *   A code belongs to one number and one guest link, and it ends with the link.
 *   A telephone that the host removed or refused does not come back on the same link.
 *   Three wrong codes end a call. After thirty wrong codes in one hour the number asks for no code for a while.
 *   The sound stream carries a mark that is made for one call; the program shows it with each question.
 *   The host sees "Telephone" and the last three digits, never the full number.
 */
class PhoneRooms
{
    /** The action of a telephone rule. */
    public const ACTION = 'room';

    public const DIGITS = 8;

    public const TRIES = 3;

    public const WRONG_PER_HOUR = 30;

    /** A caller waits this long for the host. */
    public const WAIT_MINUTES = 10;

    private const WAIT_SECONDS = 5;

    public function __construct(private readonly GuestCalls $guests, private readonly CallServerPhone $server, private readonly TwilioVoice $voice) {}

    /** Can this box bring a telephone call into a room? The stream needs an outside address, and the call server its key. */
    public static function ready(): bool
    {
        return Schema::hasTable('guest_phone_calls') && Schema::hasTable('guest_call_codes') && GuestCalls::available()
            && PhoneAttendant::streamAddress() !== null && (string) config('matrix.livekit.api_key') !== '';
    }

    /** The number of this person that people call to join, or null. @return array{id: string, number: string}|null */
    public function numberOf(string $uid): ?array
    {
        if (! self::ready() || ! Schema::hasTable('telephone_routes')) {
            return null;
        }
        $channel = DB::table('outside_channels as c')->join('telephone_routes as r', 'r.channel_id', '=', 'c.id')->where('c.user_id', $uid)->where('c.kind', 'telephone')
            ->where('c.enabled', true)->where('r.action', self::ACTION)->where('r.enabled', true)->orderBy('c.created_at')->first(['c.*']);
        $number = $channel === null || ! TwilioChannel::is($channel) ? '' : (string) TwilioChannel::config($channel)['from_number'];

        return $number === '' ? null : ['id' => (string) $channel->id, 'number' => $number];
    }

    /** One line for a message with a guest link: the number and the code. Null when the person has no number for it. */
    public function line(User $user, Invite $invite): ?string
    {
        $number = $this->numberOf((string) $user->id);

        return $number === null ? null : __('Or call :number and key in the code :code.', ['number' => $number['number'], 'code' => $this->code($number['id'], $invite)]);
    }

    /** The code of a guest link on this number. The same link keeps its code. */
    private function code(string $channelId, Invite $invite): string
    {
        $id = (string) $invite->getKey();
        for ($i = 0; $i < 20; $i++) {
            $row = DB::table('guest_call_codes')->where('invite_id', $id)->first();
            if ($row !== null) {
                $code = $row->channel_id === $channelId ? SecretVault::open('guest-call-code:'.$id, (string) $row->code_sealed) : null;
                if ($code !== null && $code !== '') {
                    return $code;
                }
                DB::table('guest_call_codes')->where('id', $row->id)->delete();
            }
            // The codes of links that ended leave, so their digits are free again.
            DB::table('guest_call_codes')->where('expires_at', '<', now())->delete();
            $code = (string) random_int(10 ** (self::DIGITS - 1), 10 ** self::DIGITS - 1);
            DB::table('guest_call_codes')->insertOrIgnore(['id' => (string) Str::uuid(), 'invite_id' => $id, 'channel_id' => $channelId, 'code_hash' => self::hash($channelId, $code),
                'code_sealed' => SecretVault::seal('guest-call-code:'.$id, $code), 'expires_at' => $invite->expires_at ?? now()->addDays(7), 'created_at' => now(), 'updated_at' => now()]);
        }

        throw new \RuntimeException(__('No free code for this guest link.'));
    }

    private static function hash(string $channelId, string $code): string
    {
        return hash_hmac('sha256', $channelId.':'.$code, (string) config('app.key'));
    }

    // ── The call, as Twilio asks ─────────────────────────────────────────────────────────────

    /** A caller reaches the number: it asks for the code. */
    public function ask(object $channel, object $call, bool $again = false): string
    {
        if (RateLimiter::tooManyAttempts(self::wrongKey($channel), self::WRONG_PER_HOUR)) {
            return $this->bye($call, __('This number cannot take a code now. Call again later.'));
        }
        DB::table('guest_phone_calls')->insertOrIgnore(['id' => (string) Str::uuid(), 'call_id' => $call->id, 'channel_id' => $channel->id, 'created_at' => now(), 'updated_at' => now()]);
        $to = TwilioVoice::x(TwilioChannel::hook($channel, 'room-code', (string) $call->id));

        return TwilioVoice::twiml(
            '<Gather input="dtmf" numDigits="'.self::DIGITS.'" timeout="15" action="'.$to.'">'
            .self::say($again ? __('That code is not right. Key in the code of the call again. It has eight digits.') : __('Key in the code of the call. It has eight digits.')).'</Gather>'
            .'<Redirect method="POST">'.$to.'</Redirect>'
        );
    }

    /** The caller keyed in a code. */
    public function key(object $channel, string $callId, array $f): string
    {
        [$call, $rec] = $this->load($channel, $callId);
        if ($call === null || $rec === null) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        if ($rec->seat_id !== null) {
            return $this->wait($channel, $callId); // Twilio asks a second time
        }
        if (RateLimiter::tooManyAttempts(self::wrongKey($channel), self::WRONG_PER_HOUR)) {
            return $this->bye($call, __('This number cannot take a code now. Call again later.'));
        }
        $digits = is_scalar($f['Digits'] ?? null) ? (string) preg_replace('/\D+/', '', (string) $f['Digits']) : '';
        $row = strlen($digits) === self::DIGITS ? DB::table('guest_call_codes')->where('channel_id', $channel->id)->where('code_hash', self::hash((string) $channel->id, $digits))->where('expires_at', '>', now())->first() : null;
        $invite = $row === null ? null : Invite::query()->find($row->invite_id);
        if ($invite === null || ! $invite->isLive()) {
            $digits !== '' && RateLimiter::hit(self::wrongKey($channel), 3600);
            DB::table('guest_phone_calls')->where('id', $rec->id)->update(['tries' => (int) $rec->tries + 1, 'updated_at' => now()]);

            return (int) $rec->tries + 1 >= self::TRIES ? $this->bye($call, __('That code is not right. Goodbye.')) : $this->ask($channel, $call, true);
        }
        if (($no = $this->turnedAway($invite, $call)) !== null) {
            return $this->bye($call, $no);
        }
        $end = substr((string) preg_replace('/\D+/', '', (string) $call->remote), -3);
        $seat = $this->guests->joinByPhone($invite, (string) $call->id, strlen($end) === 3 ? __('Telephone :digits', ['digits' => $end]) : __('Telephone'));
        if (is_string($seat)) {
            return $this->bye($call, $seat);
        }
        DB::table('guest_phone_calls')->where('id', $rec->id)->update(['seat_id' => $seat->getKey(), 'updated_at' => now()]);
        $this->voice->mark($call, 'answered', __('The caller joined a call with a code.'));

        return $seat->isAdmitted() ? $this->connect($channel, $call, $rec) : TwilioVoice::twiml(self::say(__('Please wait. The host lets you in.')).self::later($channel, $call));
    }

    /** The caller waits for the host. Twilio asks again every few seconds. */
    public function wait(object $channel, string $callId): string
    {
        [$call, $rec, $seat] = $this->load($channel, $callId);
        if ($call === null || $seat === null) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        $this->guests->state($seat); // the seat is still there, and ends when its link ended
        if (! $seat->isLive()) {
            return $this->bye($call, $seat->status === GuestCallSeat::STATUS_REFUSED ? __('The host did not admit you.') : __('This call has ended.'));
        }
        if ($seat->isAdmitted()) {
            return $this->connect($channel, $call, $rec);
        }
        if (Carbon::parse($seat->created_at)->lt(now()->subMinutes(self::WAIT_MINUTES))) {
            $this->guests->leave($seat);

            return $this->bye($call, __('The host did not answer. Goodbye.'));
        }

        return TwilioVoice::twiml(self::later($channel, $call));
    }

    /** The sound of the caller goes to the phone stream program of this box. */
    private function connect(object $channel, object $call, object $rec): string
    {
        $stream = PhoneAttendant::streamAddress();
        if ($stream === null) {
            return $this->done($channel, (string) $call->id);
        }
        $mark = Str::random(48);
        DB::table('guest_phone_calls')->where('id', $rec->id)->update(['stream_mark' => hash('sha256', $mark), 'updated_at' => now()]);

        $facts = '';
        foreach (['call' => $call->id, 'mark' => $mark, 'room' => 1, 'seconds' => CallServerPhone::MAX_SECONDS] as $name => $value) {
            $facts .= '<Parameter name="'.$name.'" value="'.TwilioVoice::x((string) $value).'"/>';
        }
        $sound = '<Connect action="'.TwilioVoice::x(TwilioChannel::hook($channel, 'room-done', (string) $call->id)).'">'
            .'<Stream url="'.TwilioVoice::x($stream).'">'.$facts.'</Stream></Connect>';

        return TwilioVoice::twiml(self::say(__('You are in the call now.')).$sound);
    }

    /** The sound stream ended: the host removed the caller, the call ended or the program lost it. */
    public function done(object $channel, string $callId): string
    {
        [$call, , $seat] = $this->load($channel, $callId);
        if ($call === null) {
            return TwilioVoice::twiml('<Hangup/>');
        }
        $brought = $seat !== null && Cache::get(self::inKey($callId)) !== null;
        $this->leave($call);

        return $this->bye($call, $brought || $seat === null ? __('This call has ended.') : __('The call could not be reached. Call again in a minute.'));
    }

    /** Twilio reports the end of the call, or the caller hung up while waiting. */
    public function leave(object $call): void
    {
        $rec = Schema::hasTable('guest_phone_calls') ? DB::table('guest_phone_calls')->where('call_id', $call->id)->first() : null;
        $seat = $rec?->seat_id === null ? null : GuestCallSeat::query()->find($rec->seat_id);
        if ($rec !== null) {
            DB::table('guest_phone_calls')->where('id', $rec->id)->update(['stream_mark' => null, 'updated_at' => now()]);
        }
        Cache::forget(self::inKey((string) $call->id));
        if ($seat !== null && $seat->isLive()) {
            $this->guests->leave($seat);
        }
    }

    // ── The phone stream program of this box, with the mark of the call ──────────────────────

    /**
     * The program holds the sound of the caller and waits under the name $extension. The call server is asked to call it.
     * False: the mark is not right, or the caller is not in.
     */
    public function bring(string $callId, string $mark, string $extension): bool
    {
        $seat = $this->marked($callId, $mark);
        if ($seat === null || ! $seat->isAdmitted() || preg_match('/^[a-f0-9]{16,64}$/D', $extension) !== 1) {
            return false;
        }
        try {
            $this->server->bring($seat, $extension);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        Cache::put(self::inKey($callId), 1, CallServerPhone::MAX_SECONDS);

        return true;
    }

    /** May the caller stay? The program asks every short while, and ends the call at a no. */
    public function stays(string $callId, string $mark): bool
    {
        $seat = $this->marked($callId, $mark);
        if ($seat === null) {
            return false;
        }
        $this->guests->state($seat);

        return $seat->isAdmitted();
    }

    private function marked(string $callId, string $mark): ?GuestCallSeat
    {
        $rec = Str::isUuid($callId) && $mark !== '' && Schema::hasTable('guest_phone_calls') ? DB::table('guest_phone_calls')->where('call_id', $callId)->first() : null;

        return $rec === null || $rec->seat_id === null || $rec->stream_mark === null || ! hash_equals((string) $rec->stream_mark, hash('sha256', $mark))
            ? null : GuestCallSeat::query()->find($rec->seat_id);
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** The host removed or refused this telephone on this link before. The same rule holds for a browser. A hidden number is not known again. */
    private function turnedAway(Invite $invite, object $call): ?string
    {
        if (preg_match('/^\+\d{6,}$/D', (string) $call->remote) !== 1) {
            return null;
        }
        $seats = DB::table('guest_phone_calls as g')->join('telephone_calls as c', 'c.id', '=', 'g.call_id')->where('g.channel_id', $call->channel_id)
            ->where('c.remote', $call->remote)->whereNotNull('g.seat_id')->pluck('g.seat_id');
        $status = GuestCallSeat::query()->whereIn('id', $seats->all())->where('invite_id', $invite->getKey())
            ->whereIn('status', [GuestCallSeat::STATUS_REMOVED, GuestCallSeat::STATUS_REFUSED])->value('status');

        return match ($status) {
            GuestCallSeat::STATUS_REMOVED => __('The host ended your visit.'),
            GuestCallSeat::STATUS_REFUSED => __('The host did not admit you.'),
            default => null,
        };
    }

    /** @return array{0: ?object, 1: ?object, 2: ?GuestCallSeat} the call of this number, its record and its seat */
    private function load(object $channel, string $callId): array
    {
        $call = Str::isUuid($callId) ? DB::table('telephone_calls')->where('id', $callId)->where('channel_id', $channel->id)->where('route_action', self::ACTION)->first() : null;
        $rec = $call === null ? null : DB::table('guest_phone_calls')->where('call_id', $call->id)->first();

        return [$call, $rec, $rec?->seat_id === null ? null : GuestCallSeat::query()->find($rec->seat_id)];
    }

    private function bye(object $call, string $words): string
    {
        if ($call->status === 'ringing') {
            $this->voice->mark($call, 'answered', __('A caller did not get into a call.'));
        }

        return TwilioVoice::twiml(self::say($words).'<Hangup/>');
    }

    private static function say(string $words): string
    {
        return '<Say'.TwilioVoice::lang().'>'.TwilioVoice::x($words).'</Say>';
    }

    private static function later(object $channel, object $call): string
    {
        return '<Pause length="'.self::WAIT_SECONDS.'"/><Redirect method="POST">'.TwilioVoice::x(TwilioChannel::hook($channel, 'room-wait', (string) $call->id)).'</Redirect>';
    }

    private static function wrongKey(object $channel): string
    {
        return 'guest-call-code:'.$channel->id;
    }

    private static function inKey(string $callId): string
    {
        return 'guest-phone-in:'.$callId;
    }
}
