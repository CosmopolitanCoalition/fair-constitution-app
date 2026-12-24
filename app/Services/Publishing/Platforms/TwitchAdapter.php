<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). The channel information and a going-live notice on Twitch.
 *
 * A Twitch post is a message in the chat of the owner's own channel, sent as the owner: for example
 * "We go live at eight." When the field "title" has a value, the title of the channel changes to
 * it first. Video goes to Twitch through a broadcast of a room, not here.
 *
 * The sign-in asks for "user:write:chat" (the message) and "channel:manage:broadcast" (the title).
 * Twitch wants the app's client ID in a header beside the token.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class TwitchAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://api.twitch.tv/helix',
        'me' => '/users',                                 // data.0.id, data.0.login
        'channel' => '/channels?broadcaster_id={id}',     // PATCH: title
        'chat' => '/chat/messages',                       // broadcaster_id, sender_id, message
        'channel_url' => 'https://www.twitch.tv/',
    ];

    public function name(): string
    {
        return 'twitch';
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $client = trim((string) ($this->settings['client_id'] ?? ''));
        if ($client === '') {
            return PostResult::failed(__('The client ID of the Twitch app is missing. Enter it on the connections page.'), false);
        }
        $call = fn (string $t) => $this->client()->withToken($t)->withHeaders(['Client-Id' => $client]);

        $r = $this->authed($credential, $token, fn (string $t) => $call($t)->get(self::API['base'].self::API['me']));
        $me = $r->json('data.0.id');
        if (! $r->successful() || ! is_scalar($me)) {
            return $r->successful() ? PostResult::failed(__('Twitch did not say who the account is. Sign in again on the connections page.'), false) : $this->failure($r);
        }
        $me = (string) $me;
        $login = (string) $r->json('data.0.login', '');

        $title = trim((string) ($draft->fields['title'] ?? ''));
        if ($title !== '') {
            $r = $this->authed($credential, $token, fn (string $t) => $call($t)->asJson()
                ->patch(self::API['base'].str_replace('{id}', rawurlencode($me), self::API['channel']), ['title' => $title]));
            if (! $r->successful()) {
                return $this->failure($r);
            }
        }
        $r = $this->authed($credential, $token, fn (string $t) => $call($t)->asJson()
            ->post(self::API['base'].self::API['chat'], ['broadcaster_id' => $me, 'sender_id' => $me, 'message' => $draft->text]));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        if ($r->json('data.0.is_sent') === false) {
            $why = $r->json('data.0.drop_reason.message');

            return PostResult::failed(__('Twitch did not post the message.:value', ['value' => (is_string($why) && $why !== '' ? ' '.__('Twitch said: ":scrub"', ['scrub' => $this->scrub($why)]) : '')]), false);
        }
        $id = $r->json('data.0.message_id');

        return is_scalar($id) ? PostResult::sent((string) $id, $login !== '' ? self::API['channel_url'].rawurlencode($login) : null) : $this->noId();
    }
}
