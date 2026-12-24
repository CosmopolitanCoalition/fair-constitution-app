<?php

namespace App\Services\Outside;

use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\Schema;

/**
 * W-0548, W-0547: calls through the person's own softphone service (the connection "phone").
 *
 * This is the one place that dials it. The phone page, a conversation with a telephone number, the
 * assistant's phone tool and the spoken "call Ann" all come here. A call to a full international
 * number is written in the conversation with that number, so it stands in the list of recent calls.
 */
class Softphone
{
    public function __construct(private readonly Integrations $integrations) {}

    public function connected(string $userId): bool
    {
        return Schema::hasTable('user_integrations') && $this->integrations->load($userId, 'phone') !== null;
    }

    /** The SIP domain calls go out through, or an empty string when it is not set. */
    public function domain(string $userId): string
    {
        return (string) preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($this->integrations->load($userId, 'phone')['config']['sip_domain'] ?? ''));
    }

    /**
     * Dials one number.
     *
     * @param  bool  $log  write the call in the conversation with that number
     * @return string ok, setup (the service is not fully set up), silent (no answer) or refused
     */
    public function dial(string $userId, string $number, ?string $name = null, bool $log = true): string
    {
        $number = (string) preg_replace('/[^0-9+]/', '', $number);
        $domain = $this->domain($userId);
        $client = $this->integrations->client($userId, 'phone');
        if ($client === null || $domain === '' || ltrim($number, '+') === '') {
            return 'setup';
        }
        try {
            $state = $client->post('/dial', ['uri' => 'sip:'.ltrim($number, '+').'@'.$domain])->successful() ? 'ok' : 'refused';
        } catch (\Throwable) {
            return 'silent';
        }
        $address = $log && $state === 'ok' ? TwilioChannel::e164($number) : null;
        if ($address !== null && Schema::hasTable('outside_messages')) {
            // A call that was placed stays placed when its line in the conversation cannot be written.
            rescue(function () use ($userId, $address, $name) {
                $threads = app(OutsideThreads::class);
                $threads->noteCall($userId, $threads->open($userId, 'telephone', $address, $name), null, ['state' => 'placed']);
            });
        }

        return $state;
    }
}
