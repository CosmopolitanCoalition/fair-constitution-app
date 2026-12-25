<?php

namespace App\Services\Matrix\Bridges;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * W-1118 - the sign-in interface of the bridges (the provisioning API of the mautrix programs). It is open
 * inside the box network only, with the secret of the bridge. Every call names the person it is for.
 *
 * WhatsApp, Signal and Telegram have version 3: a sign-in is a row of steps. Discord has version 1: one
 * call with the token of a bot. The caller (BridgeAccounts) makes sentences of the answers. The secret, an
 * answer of the bridge and a token are never in a log or in an error of this class.
 */
class BridgeLoginClient
{
    /** The bridge may need this long to open the connection to the outside service. */
    private const START_SECONDS = 32;

    /** One look at a step that waits. The bridge keeps the step when the app stops to listen. */
    private const LOOK_SECONDS = 4;

    private function http(string $service, string $mxid, int $timeout): PendingRequest
    {
        $c = (array) config('matrix.bridges.'.$service);

        return Http::baseUrl(rtrim((string) ($c['url'] ?? ''), '/').'/_matrix/provision')
            ->withToken((string) ($c['secret'] ?? ''))->withQueryParameters(['user_id' => $mxid])
            ->acceptJson()->connectTimeout(3)->timeout($timeout);
    }

    /** Has the box a secret for this bridge? Without one the bridge was never set up. */
    public function known(string $service): bool
    {
        return (string) config('matrix.bridges.'.$service.'.secret') !== '';
    }

    /**
     * Makes the name of the person on the chat server, so the bridge can invite it. A name that is there is no error.
     */
    public function register(string $mxid): void
    {
        $r = Http::baseUrl(rtrim((string) config('matrix.synapse_url'), '/'))->withToken((string) config('matrix.appservice.as_token'))
            ->acceptJson()->connectTimeout(4)->timeout(15)
            ->post('/_matrix/client/v3/register', ['type' => 'm.login.application_service', 'username' => strtok(ltrim($mxid, '@'), ':'), 'inhibit_login' => true]);
        if (! ($r->status() === 400 && $r->json('errcode') === 'M_USER_IN_USE')) {
            $r->throw();
        }
    }

    // ── Version 3 ────────────────────────────────────────────────────────────────────────────

    /** The accounts of the person and how each one stands. */
    public function whoami(string $service, string $mxid): Response
    {
        return $this->http($service, $mxid, 6)->get('/v3/whoami');
    }

    public function start(string $service, string $mxid, string $flow, ?string $again = null): Response
    {
        $http = $this->http($service, $mxid, self::START_SECONDS);

        return ($again === null ? $http : $http->withQueryParameters(['login_id' => $again]))->post('/v3/login/start/'.rawurlencode($flow), (object) []);
    }

    /**
     * Gives an answer to a step, or asks for the end of a step that waits. A step that still runs when the
     * time is over throws a ConnectionException; the same call later joins it again.
     *
     * @param  array<string, string>  $fields
     */
    public function step(string $service, string $mxid, string $login, string $step, string $txn, string $type, array $fields = []): Response
    {
        return $this->http($service, $mxid, self::LOOK_SECONDS)->withQueryParameters(['txn_id' => $txn])
            ->post('/v3/login/step/'.rawurlencode($login).'/'.rawurlencode($step).'/'.rawurlencode($type), (object) $fields);
    }

    public function cancel(string $service, string $mxid, string $login): void
    {
        $this->http($service, $mxid, 6)->post('/v3/login/cancel/'.rawurlencode($login), (object) []);
    }

    public function logout(string $service, string $mxid, string $account): Response
    {
        return $this->http($service, $mxid, 20)->post('/v3/logout/'.rawurlencode($account), (object) []);
    }

    // ── Version 1 (Discord) ──────────────────────────────────────────────────────────────────

    public function ping(string $mxid): Response
    {
        return $this->http('discord', $mxid, 6)->get('/v1/ping');
    }

    /** Signs a bot in. The word "Bot" in front makes Discord refuse the token of a personal account. */
    public function token(string $mxid, string $token): Response
    {
        return $this->http('discord', $mxid, self::START_SECONDS)->post('/v1/login/token', ['token' => 'Bot '.$token]);
    }

    public function reconnect(string $mxid): Response
    {
        return $this->http('discord', $mxid, 20)->post('/v1/reconnect', (object) []);
    }

    public function leave(string $mxid): Response
    {
        return $this->http('discord', $mxid, 20)->post('/v1/logout', (object) []);
    }

    public function servers(string $mxid): Response
    {
        return $this->http('discord', $mxid, 10)->get('/v1/guilds');
    }

    public function bring(string $mxid, string $server): Response
    {
        return $this->http('discord', $mxid, self::START_SECONDS)->post('/v1/guilds/'.rawurlencode($server), ['auto_create_channels' => true]);
    }
}
