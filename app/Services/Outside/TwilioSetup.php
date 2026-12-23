<?php

namespace App\Services\Outside;

use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0622: the setup of one Twilio number, so the person pastes no address by hand.
 *
 *   ensure  makes the number of the text message setup (/connections/services/texts/setup) a telephone
 *           channel of the page People outside the mesh. The account and the number are entered once.
 *   check   reads the settings of the number at Twilio. It changes nothing there.
 *   point   sets the three addresses of this box on the number at Twilio. Only the owner's press runs it.
 *
 * The token goes to Twilio's own address only. No answer of this class holds it.
 */
class TwilioSetup
{
    /** The three address fields of a number at Twilio, and the event of this box each one names. */
    private const FIELDS = ['sms' => ['SmsUrl', 'sms_url'], 'voice' => ['VoiceUrl', 'voice_url'], 'status' => ['StatusCallback', 'status_callback']];

    private const EVENTS = ['sms' => 'sms', 'voice' => 'voice', 'status' => 'call-status'];

    public function __construct(private readonly TwilioChannel $twilio, private readonly OutsideThreads $threads) {}

    /**
     * Makes the channel of a saved text message service, or gives it the new key. A number that is a
     * channel already keeps its devices, its greeting, its rules and its on or off state.
     */
    public function ensure(string $uid, string $provider): ?object
    {
        if (Integrations::base($provider) !== 'texts' || ! Schema::hasTable('outside_channels')) {
            return null;
        }
        $row = DB::table('user_integrations')->where('user_id', $uid)->where('provider', $provider)->first(['config', 'secret_id', 'enabled']);
        $config = $row ? (json_decode((string) $row->config, true) ?: []) : [];
        $from = TwilioChannel::e164((string) ($config['from_number'] ?? ''));
        if ($row === null || empty($row->secret_id) || $from === null) {
            return null;
        }
        $have = DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'telephone')->limit(20)->get()
            ->first(fn ($c) => TwilioChannel::is($c) && TwilioChannel::config($c)['from_number'] === $from);
        $old = $have ? TwilioChannel::config($have) : ['ring' => [], 'greeting' => ''];
        $saved = $this->threads->saveChannel($uid, [
            'id' => $have->id ?? null, 'kind' => 'telephone', 'label' => $have->label ?? $from, 'secret_id' => (string) $row->secret_id, 'signing_secret_id' => null,
            'enabled' => $have ? (bool) $have->enabled : (bool) $row->enabled,
            'config' => ['adapter' => 'twilio', 'from_number' => $from, 'account_sid' => (string) ($config['account_sid'] ?? ''), 'ring' => $old['ring'], 'greeting' => $old['greeting']],
        ]);

        return is_object($saved) ? $saved : null;
    }

    /**
     * What Twilio says about the number: whether the account holds it, what it can do, and whether each
     * address there is the one of this box.
     *
     * @return array{ok: bool, message: string, sms?: bool, voice?: bool, set?: array<string, bool>, reachable?: bool}
     */
    public function check(object $channel): array
    {
        $number = $this->number($channel);
        if (is_string($number)) {
            return ['ok' => false, 'message' => $number];
        }
        $set = [];
        foreach (self::FIELDS as $key => [, $field]) {
            $set[$key] = (string) ($number[$field] ?? '') === TwilioChannel::hook($channel, self::EVENTS[$key]);
        }
        $can = (array) ($number['capabilities'] ?? []);

        return [
            'ok' => true, 'sms' => (bool) ($can['sms'] ?? false), 'voice' => (bool) ($can['voice'] ?? false), 'set' => $set, 'reachable' => TwilioChannel::reachable($channel),
            'message' => in_array(false, $set, true)
                ? __('Twilio answered and your account holds this number. Twilio does not send its texts and calls to this box yet.')
                : __('Twilio answered. Your account holds this number, and its texts and calls come to this box.'),
        ];
    }

    /** Sets the addresses of this box on the number at Twilio, then reads the number again. */
    public function point(object $channel): array
    {
        if (! TwilioChannel::reachable($channel)) {
            return ['ok' => false, 'message' => __('Twilio cannot reach this box yet. Give the box an outside address on the page Reach this box, then press this again.')];
        }
        $number = $this->number($channel);
        if (is_string($number)) {
            return ['ok' => false, 'message' => $number];
        }
        $id = (string) ($number['sid'] ?? '');
        if (preg_match('/^PN[0-9a-fA-F]{32}$/', $id) !== 1) {
            return ['ok' => false, 'message' => __('Twilio gave no id for this number.')];
        }
        $form = ['SmsMethod' => 'POST', 'VoiceMethod' => 'POST', 'StatusCallbackMethod' => 'POST'];
        foreach (self::FIELDS as $key => [$field]) {
            $form[$field] = TwilioChannel::hook($channel, self::EVENTS[$key]);
        }
        $sid = TwilioChannel::config($channel)['account_sid'];
        try {
            $res = $this->twilio->client($sid, (string) $this->twilio->secret($channel))->post('/Accounts/'.rawurlencode($sid).'/IncomingPhoneNumbers/'.$id.'.json', $form);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => __('Twilio did not answer.')];
        }
        if (! $res->successful()) {
            return ['ok' => false, 'message' => __('Twilio did not accept the addresses. Its answer number is :number.', ['number' => $res->status()])];
        }

        return $this->check($channel);
    }

    /** @return array<string, mixed>|string the number as Twilio holds it, or a plain sentence */
    private function number(object $channel): array|string
    {
        $cfg = TwilioChannel::config($channel);
        $token = $this->twilio->secret($channel);
        if ($token === null || $token === '') {
            return __('The Twilio credential of this number cannot be used.');
        }
        try {
            $res = $this->twilio->client($cfg['account_sid'], $token)->get('/Accounts/'.rawurlencode($cfg['account_sid']).'/IncomingPhoneNumbers.json', ['PhoneNumber' => $cfg['from_number'], 'PageSize' => 5]);
        } catch (\Throwable) {
            return __('Twilio did not answer.');
        }
        if (in_array($res->status(), [401, 403], true)) {
            return __('Twilio did not accept the Account SID and the auth token.');
        }
        if (! $res->successful()) {
            return __('Twilio did not give the number. Its answer number is :number.', ['number' => $res->status()]);
        }
        foreach ((array) $res->json('incoming_phone_numbers') as $n) {
            if (is_array($n) && ($n['phone_number'] ?? '') === $cfg['from_number']) {
                return $n;
            }
        }

        return __('This Twilio account does not hold the number :number.', ['number' => $cfg['from_number']]);
    }
}
