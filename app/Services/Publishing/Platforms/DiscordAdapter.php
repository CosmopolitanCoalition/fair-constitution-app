<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Posts a message to a Discord channel through a webhook or a bot the
 * owner sets.
 *
 *   webhook  the secret is the webhook address Discord gives (service "discord_hook"). The address
 *            itself carries Discord's key: that is Discord's design. The node never logs it, and
 *            sends only to Discord's own hosts.
 *   bot      the secret is the bot token (service "discord_bot"). It goes in the Authorization
 *            header. The channel is the field "channel" of the post, or "channel_id" of the account.
 *
 * Files go in the same call. The message never mentions everyone or a role: Discord is told to
 * make no mention, so a post cannot call a whole server by mistake.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class DiscordAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://discord.com/api/v10',
        'messages' => '/channels/{channel}/messages',
        'hosts' => ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'],
        'hook_path' => '/api/webhooks/',
        'message_url' => 'https://discord.com/channels/{guild}/{channel}/{id}',
    ];

    /** Discord's error codes as plain sentences. */
    private const CODES = [
        10003 => ['Discord did not find this channel. Check the channel ID.', false],
        10015 => ['Discord did not find this webhook. It may have been removed. Make a new one and paste it on the connections page.', false],
        50001 => ['The bot cannot see this channel. Give the bot access to the channel at Discord.', false],
        50013 => ['The bot lacks the permission to post in this channel. Give it the right to send messages and attach files.', false],
        40005 => ['The files are too large for this Discord server.', false],
        50035 => ['Discord refused a value of the message. Check the text and the files.', false],
    ];

    public function name(): string
    {
        return 'discord';
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $hook = str_starts_with($token, 'https://');
        if ($hook) {
            $p = parse_url($token);
            if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || ! in_array(strtolower((string) ($p['host'] ?? '')), self::API['hosts'], true)
                || ! str_starts_with((string) ($p['path'] ?? ''), self::API['hook_path'])) {
                return PostResult::failed(__('The webhook is not a Discord webhook address. Paste the address Discord gave on the connections page.'), false);
            }
            $url = $token.(str_contains($token, '?') ? '&' : '?').'wait=true';
            $channel = null;
        } else {
            $given = trim((string) ($draft->fields['channel'] ?? ''));
            $channel = (string) preg_replace('/[^0-9]/', '', $given !== '' ? $given : (string) ($this->settings['channel_id'] ?? ''));
            if ($channel === '') {
                return PostResult::failed(__('Enter the ID of the Discord channel the bot posts to.'), false);
            }
            $url = self::API['base'].str_replace('{channel}', $channel, self::API['messages']);
        }
        $payload = ['content' => $draft->text, 'allowed_mentions' => ['parse' => []]];
        $req = $this->uploader();
        if (! $hook) {
            $req = $req->withHeaders(['Authorization' => 'Bot '.$token]);
        }
        if ($draft->attachments === []) {
            $r = $req->asJson()->post($url, $payload);
        } else {
            $payload['attachments'] = [];
            foreach ($draft->attachments as $i => $file) {
                $path = $this->path($draft, $file);
                if ($path === null) {
                    return $this->gone($file);
                }
                $name = (string) ($file['name'] ?? basename($path));
                $req = $req->attach('files['.$i.']', fopen($path, 'rb'), $name);
                $payload['attachments'][] = ['id' => $i, 'filename' => $name];
            }
            $r = $req->post($url, ['payload_json' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        }
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('id');
        if (! is_scalar($id)) {
            return $this->noId();
        }
        $guild = $r->json('guild_id');
        $in = $r->json('channel_id') ?? $channel;
        $link = is_scalar($guild) && is_scalar($in)
            ? str_replace(['{guild}', '{channel}', '{id}'], [(string) $guild, (string) $in, (string) $id], self::API['message_url']) : null;

        return PostResult::sent((string) $id, $link);
    }

    protected function known(Response $r): ?array
    {
        $code = $r->json('code');

        return is_numeric($code) ? \App\Support\Words::of(self::CODES[(int) $code] ?? null) : null;
    }
}
