<?php

namespace App\Services\Outside;

use App\Services\Credentials\CredentialAccess;
use App\Services\Node\SelfAddress;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Texts and calls through Twilio (W-0622), behind the channel adapter of W-0547.
 *
 * A Twilio number is a telephone channel whose settings say adapter "twilio". The account is an
 * owned credential (credential type "twilio"): its secret is the auth token, its detail is the
 * Account SID. The token is opened through CredentialAccess at the moment of each call, for the
 * person who set up the channel. So a person who uses an organization's account needs a grant,
 * and a grant withdrawn a second ago refuses.
 *
 * Every request from Twilio is checked with its X-Twilio-Signature. The check uses the raw body,
 * so no middleware has changed a field before it is signed.
 *
 * A cost is never computed here. The provider bills the account and shows the cost there.
 */
class TwilioChannel implements ChannelAdapter
{
    public const API = 'https://api.twilio.com/2010-04-01';

    /** The most devices one number rings. */
    public const MAX_RING = 5;

    public const DEFAULTS = ['adapter' => 'twilio', 'provider' => 'Twilio', 'account_sid' => '', 'from_number' => '', 'ring' => [], 'greeting' => ''];

    /** The events Twilio posts to, each with its own address. */
    public const EVENTS = ['sms', 'sms-status', 'voice', 'dial', 'record', 'recording', 'call-status', 'bridge'];

    public function __construct(private readonly CredentialAccess $access) {}

    public function kind(): string
    {
        return 'telephone';
    }

    /** True when a channel row is a Twilio number. */
    public static function is(?object $channel): bool
    {
        return $channel !== null && ($channel->kind ?? null) === 'telephone' && (self::saved($channel)['adapter'] ?? '') === 'twilio';
    }

    /** A number in E.164 form (a plus, the country code, up to 15 digits), or null. Spaces, dots, dashes and brackets are dropped. */
    public static function e164(string $number): ?string
    {
        $n = (string) preg_replace('/[\s().\-]/', '', trim($number));
        if (str_starts_with($n, '00')) {
            $n = '+'.substr($n, 2);
        }

        return preg_match('/^\+[1-9][0-9]{6,14}$/', $n) ? $n : null;
    }

    /** A SIP address of a phone system, or null. Only the sip: form with a user and a host is taken. */
    public static function sip(string $address): ?string
    {
        $a = trim($address);
        if (! preg_match('/^sip:([A-Za-z0-9._%+\-]{1,64})@([A-Za-z0-9.\-]{1,190})(:[0-9]{1,5})?(;transport=(udp|tcp|tls))?$/i', $a)) {
            return null;
        }

        return 'sip:'.substr($a, 4);
    }

    /** A device to ring: a number in E.164 form or a sip: address. */
    public static function target(string $value): ?string
    {
        return str_starts_with(strtolower(trim($value)), 'sip:') ? self::sip($value) : self::e164($value);
    }

    /** @return array<string, mixed> the channel's saved settings over the defaults */
    public static function config(object $channel): array
    {
        $saved = self::saved($channel);
        $out = self::DEFAULTS;
        foreach (['provider', 'account_sid', 'from_number', 'greeting'] as $key) {
            if (is_scalar($saved[$key] ?? null) && (string) $saved[$key] !== '') {
                $out[$key] = (string) $saved[$key];
            }
        }
        $ring = [];
        foreach (is_array($saved['ring'] ?? null) ? $saved['ring'] : [] as $value) {
            $t = is_string($value) ? self::target($value) : null;
            if ($t !== null && ! in_array($t, $ring, true)) {
                $ring[] = $t;
            }
        }
        $out['ring'] = array_slice($ring, 0, self::MAX_RING);

        return $out;
    }

    /** The settings for a page. The Account SID is not a secret, but only its end is shown. */
    public static function shown(object $channel): array
    {
        $cfg = self::config($channel);
        $cfg['account_sid'] = $cfg['account_sid'] !== '' ? 'AC…'.substr($cfg['account_sid'], -4) : '';

        return $cfg;
    }

    /**
     * The settings a person typed, cleaned. The Account SID is read from the credential's details
     * when it has one. Returns a plain sentence when a setting is wrong.
     *
     * @return array<string, mixed>|string
     */
    public static function settings(array $given, ?object $credential = null): array|string
    {
        $from = self::e164(is_scalar($given['from_number'] ?? null) ? (string) $given['from_number'] : '');
        if ($from === null) {
            return __('Enter your Twilio number in full, with a plus and the country code. For example +15555550100.');
        }
        $sid = $credential ? self::accountOf($credential) : '';
        if ($sid === '') {
            $sid = trim(is_scalar($given['account_sid'] ?? null) ? (string) $given['account_sid'] : '');
        }
        if (! preg_match('/^AC[0-9a-fA-F]{32}$/', $sid)) {
            return __('Enter the Account SID. It starts with AC and is shown on the first page of your Twilio account.');
        }
        $ring = [];
        foreach (is_array($given['ring'] ?? null) ? $given['ring'] : [] as $value) {
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $t = self::target((string) $value);
            if ($t === null) {
                return __('A device to ring must be a full number with a plus, or a phone system address that starts with sip:.');
            }
            if (! in_array($t, $ring, true)) {
                $ring[] = $t;
            }
        }
        if (count($ring) > self::MAX_RING) {
            return __('Ring at most five devices.');
        }
        if (in_array($from, $ring, true)) {
            return __('Your Twilio number cannot ring itself.');
        }
        $greeting = mb_substr(trim((string) preg_replace('/\s+/', ' ', is_scalar($given['greeting'] ?? null) ? (string) $given['greeting'] : '')), 0, 300);

        return ['adapter' => 'twilio', 'provider' => 'Twilio', 'account_sid' => $sid, 'from_number' => $from, 'ring' => $ring, 'greeting' => $greeting];
    }

    /** The address Twilio posts one event of this channel to. */
    public static function hook(object $channel, string $event, ?string $callId = null): string
    {
        $path = '/api/v1/outside/twilio/'.$channel->hook_token.'/'.$event.($callId !== null ? '/'.$callId : '');
        // Twilio reaches this box at its outside address. The page may be open at the home address,
        // so the saved outside address comes first.
        $outside = SelfAddress::saved();

        return $outside !== null ? $outside.$path : url($path);
    }

    /** True when the addresses of this box can be reached by Twilio: an https address with a public name. */
    public static function reachable(object $channel): bool
    {
        $url = self::hook($channel, 'sms');

        return str_starts_with($url, 'https://') && SelfAddress::isPublic($url);
    }

    public function describe(?object $channel = null): array
    {
        $cfg = $channel ? self::config($channel) : self::DEFAULTS;
        $ready = $channel !== null && ! empty($channel->secret_id) && $cfg['from_number'] !== '' && $cfg['account_sid'] !== '';

        return ['kind' => 'telephone', 'webhook' => true, 'calls' => 'twilio', 'ready' => $ready, 'state' => $ready ? 'ready' : 'needs_setup'];
    }

    /**
     * The fields Twilio posted, read from the raw body. The global middleware trims strings and
     * turns empty ones into null, which would break the signature.
     *
     * @return array<string, mixed>
     */
    public static function fields(Request $request): array
    {
        $out = [];
        parse_str((string) $request->getContent(), $out);

        return $out;
    }

    /**
     * Twilio's request signature: HMAC-SHA1 with the auth token over the full address, followed by
     * every posted field sorted by name, each as name then value, encoded in base64.
     */
    public static function signature(string $token, string $url, array $fields): string
    {
        ksort($fields, SORT_STRING);
        $text = $url;
        foreach ($fields as $name => $value) {
            $text .= $name.(is_scalar($value) ? (string) $value : '');
        }

        return base64_encode(hash_hmac('sha1', $text, $token, true));
    }

    public function verify(Request $request, object $channel): bool
    {
        $given = trim((string) $request->header('X-Twilio-Signature', ''));
        if ($given === '') {
            return false;
        }
        $token = $this->secret($channel);
        if ($token === null || $token === '') {
            return false;
        }
        $fields = self::fields($request);
        $sid = self::config($channel)['account_sid'];
        // A request for another account is refused even when it is signed.
        if (isset($fields['AccountSid']) && $sid !== '' && (! is_scalar($fields['AccountSid']) || ! hash_equals($sid, (string) $fields['AccountSid']))) {
            return false;
        }

        // Twilio signs the address it was given. Behind a tunnel or a proxy the box can see another host
        // name or "http", so the saved outside address with the same path is tried too.
        $outside = SelfAddress::saved();
        $urls = array_unique(array_filter([$request->fullUrl(), $outside !== null ? $outside.$request->getRequestUri() : null]));
        foreach ($urls as $url) {
            if (hash_equals(self::signature($token, $url, $fields), $given)) {
                return true;
            }
        }

        return false;
    }

    /** One text from the verified request. A picture or a file is named, not fetched. */
    public function receive(object $channel, ?Request $request = null): array
    {
        if ($request === null) {
            return [];
        }
        $f = self::fields($request);
        $from = trim(is_scalar($f['From'] ?? null) ? (string) $f['From'] : '');
        $body = trim(is_scalar($f['Body'] ?? null) ? (string) $f['Body'] : '');
        $media = is_numeric($f['NumMedia'] ?? null) ? (int) $f['NumMedia'] : 0;
        if ($media > 0) {
            $body = trim(__(":body\n(:media picture or file. Open it in your Twilio account.)", ['body' => $body, 'media' => $media]));
        }
        if ($from === '' || $body === '') {
            return [];
        }
        $id = trim(is_scalar($f['MessageSid'] ?? null) ? (string) $f['MessageSid'] : '');

        return [[
            'address' => $from, 'name' => null, 'subject' => null, 'body' => mb_substr($body, 0, 5000),
            'external_id' => $id === '' ? null : mb_substr($id, 0, 200), 'at' => now(),
        ]];
    }

    /** A text waits on its own row until the owner's yes. */
    public function hold(object $channel, object $thread, object $message): array
    {
        return [];
    }

    public function send(object $channel, object $thread, object $message): array
    {
        $cfg = self::config($channel);
        $token = $this->secret($channel);
        if ($token === null) {
            return ['state' => 'failed', 'error' => __('The Twilio credential of this number cannot be used.')];
        }
        $to = self::e164((string) $thread->address);
        if ($to === null) {
            return ['state' => 'failed', 'error' => __('That number is not in full international form.')];
        }
        try {
            $res = $this->client($cfg['account_sid'], $token)->post('/Accounts/'.rawurlencode($cfg['account_sid']).'/Messages.json', [
                'To' => $to, 'From' => $cfg['from_number'], 'Body' => (string) $message->body,
                'StatusCallback' => self::hook($channel, 'sms-status'),
            ]);
        } catch (\Throwable) {
            return ['state' => 'failed', 'error' => __('Twilio did not answer.')];
        }
        if (! $res->successful()) {
            return ['state' => 'failed', 'error' => self::refusal($res, 'text')];
        }
        $sid = is_scalar($res->json('sid')) ? (string) $res->json('sid') : '';
        if ($sid !== '') {
            // The delivery report names the text by this id. The text already left: a failure to keep
            // the id must not mark the text failed, or the owner would send it a second time.
            try {
                DB::table('outside_messages')->where('id', $message->id)->update(['external_id' => mb_substr($sid, 0, 200)]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['state' => 'sent'];
    }

    public function withdraw(object $message): void
    {
        // Nothing left the box, so there is nothing to take back.
    }

    public function status(object $message): ?string
    {
        return null;
    }

    /**
     * Places a call from a conversation. Twilio rings the person's first device. When the person
     * answers, Twilio dials the other number and joins the two, with the Twilio number as caller id.
     *
     * @return array{state: string, external_id?: string, note?: string, error?: string}
     */
    public function call(object $channel, object $thread): array
    {
        $cfg = self::config($channel);
        $device = $cfg['ring'][0] ?? null;
        if ($device === null) {
            return ['state' => 'needs_device', 'note' => __('Add a device to ring on the Phone numbers page first.')];
        }
        $to = self::e164((string) $thread->address);
        if ($to === null) {
            return ['state' => 'failed', 'note' => __('That number is not in full international form.')];
        }
        $token = $this->secret($channel);
        if ($token === null) {
            return ['state' => 'failed', 'note' => __('The Twilio credential of this number cannot be used.')];
        }
        try {
            $res = $this->client($cfg['account_sid'], $token)->post('/Accounts/'.rawurlencode($cfg['account_sid']).'/Calls.json', [
                'To' => $device, 'From' => $cfg['from_number'], 'Twiml' => TwilioVoice::bridge($cfg['from_number'], $to, self::hook($channel, 'bridge')),
                'StatusCallback' => self::hook($channel, 'call-status'),
            ]);
        } catch (\Throwable) {
            return ['state' => 'failed', 'note' => __('Twilio did not answer.')];
        }
        if (! $res->successful()) {
            return ['state' => 'failed', 'note' => self::refusal($res, 'call')];
        }
        $sid = is_scalar($res->json('sid')) ? (string) $res->json('sid') : '';

        return ['state' => 'calling', 'external_id' => $sid === '' ? null : mb_substr($sid, 0, 200), 'note' => __('Your device rings first. Answer it to be joined.')];
    }

    /** The auth token, opened for the person who set up the channel. Null when it is gone or may not be used. Never sent to a browser. */
    public function secret(object $channel): ?string
    {
        if (empty($channel->secret_id)) {
            return null;
        }
        $row = DB::table('user_secrets')->where('id', $channel->secret_id)->first();

        return $row ? $this->access->open((string) $channel->user_id, $row, 'connect') : null;
    }

    /** A client for Twilio's REST address, signed in with the Account SID and the token. */
    public function client(string $accountSid, string $token): PendingRequest
    {
        return Http::timeout(15)->acceptJson()->asForm()->baseUrl(self::API)->withBasicAuth($accountSid, $token);
    }

    /**
     * The Account SID of a stored credential: its own detail, or the one the person entered with this
     * key on the setup page of their text messages. Empty when neither holds one.
     */
    public static function accountOf(object $credential): string
    {
        $sid = self::detail($credential, 'account_sid');
        if ($sid !== '' || empty($credential->id) || ! Schema::hasTable('user_integrations')) {
            return $sid;
        }
        $rows = DB::table('user_integrations')->where('secret_id', $credential->id)
            ->where(fn ($q) => $q->where('provider', 'texts')->orWhere('provider', 'like', 'texts.%'))->limit(5)->pluck('config');
        foreach ($rows as $config) {
            $sid = trim((string) (json_decode((string) $config, true)['account_sid'] ?? ''));
            if ($sid !== '') {
                return $sid;
            }
        }

        return '';
    }

    /** A non-secret detail of a stored credential, for example its Account SID. */
    public static function detail(object $credential, string $key): string
    {
        $details = $credential->details ?? null;
        $details = is_string($details) ? (json_decode($details, true) ?: []) : (array) $details;
        $value = $details[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function refusal(Response $res, string $what): string
    {
        $code = is_scalar($res->json('code')) ? (string) $res->json('code') : '';

        $number = $code !== '' ? mb_substr($code, 0, 12) : (string) $res->status();

        return $what === 'text'
            ? __('Twilio refused the text. Its answer number is :number.', ['number' => $number])
            : __('Twilio refused the call. Its answer number is :number.', ['number' => $number]);
    }

    /** @return array<string, mixed> */
    private static function saved(object $channel): array
    {
        $c = $channel->config ?? null;

        return is_string($c) ? (json_decode($c, true) ?: []) : (array) $c;
    }
}
