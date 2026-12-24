<?php

namespace App\Services\Organizations\Discord;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * W-1106: gives and takes a role of a member of a Discord server through a bot of the organization.
 *
 *   PUT    /guilds/{server}/members/{member}/roles/{role}    gives the role
 *   DELETE /guilds/{server}/members/{member}/roles/{role}    takes the role
 *   GET    /users/@me/guilds                                 the servers the bot is in
 *   GET    /guilds/{server}/roles                            the roles of one server
 *
 * The bot token goes in the Authorization header. The node sends the three ids and nothing else:
 * no name, no email address. The bot needs the right "Manage Roles", and its own role must stand
 * above the role it gives.
 *
 * UNVERIFIED against the real service until the organization's own bot is used on a real server.
 */
class HttpDiscordRoleApi implements DiscordRoleApi
{
    private const BASE = 'https://discord.com/api/v10';

    private const REASON = 'Membership level';

    /** Discord's error codes as plain sentences: the sentence, is nothing left to take, is a later try useful. */
    private const CODES = [
        10004 => ['Discord did not find this server. Check the server ID, and that the bot is on the server.', false, false],
        10007 => ['This person is not on the Discord server.', true, false],
        10011 => ['Discord did not find this role. Check the role ID.', true, false],
        10013 => ['Discord did not find this person. Check the Discord user ID.', true, false],
        50001 => ['The bot cannot reach this server. Invite the bot to the server.', false, false],
        50013 => ['The bot lacks the permission. Give the bot the right "Manage Roles" and put its own role above this role.', false, false],
        50028 => ['Discord refused this role. Check the role ID.', false, false],
    ];

    public function give(string $botToken, string $guildId, string $discordUserId, string $roleId): array
    {
        return $this->send('put', $botToken, $guildId, $discordUserId, $roleId);
    }

    public function take(string $botToken, string $guildId, string $discordUserId, string $roleId): array
    {
        return $this->send('delete', $botToken, $guildId, $discordUserId, $roleId);
    }

    public function servers(string $botToken): array
    {
        return $this->list($botToken, '/users/@me/guilds', fn (array $g) => true);
    }

    public function roles(string $botToken, string $guildId): array
    {
        if (preg_match('/^[0-9]{15,20}$/', $guildId) !== 1) {
            return ['items' => [], 'message' => __('An ID of Discord is a number of 15 to 20 digits.')];
        }

        // The role with the ID of the server is the role of everyone. A "managed" role belongs to an app. A bot gives neither.
        return $this->list($botToken, '/guilds/'.$guildId.'/roles', fn (array $r) => (string) $r['id'] !== $guildId && empty($r['managed']));
    }

    /** One read of a list of things with an id and a name. @return array{items: list<array{id: string, name: string}>, message: string} */
    private function list(string $botToken, string $path, callable $keep): array
    {
        try {
            $r = Http::timeout(10)->acceptJson()->withHeaders(['Authorization' => 'Bot '.$botToken])
                ->withUserAgent((string) config('app.name', 'Statecraft').' node')->get(self::BASE.$path);
        } catch (\Throwable) {
            return ['items' => [], 'message' => __('Discord did not answer.')];
        }
        if (! $r->successful()) {
            return ['items' => [], 'message' => self::read($r)['message']];
        }
        $items = collect((array) $r->json())->filter(fn ($i) => is_array($i) && is_scalar($i['id'] ?? null) && is_scalar($i['name'] ?? null) && $keep($i))
            ->sortByDesc(fn ($i) => (int) ($i['position'] ?? 0))->map(fn ($i) => ['id' => (string) $i['id'], 'name' => (string) $i['name']])->values()->all();

        return ['items' => $items, 'message' => self::NOTHING_TO_SAY];
    }

    private function send(string $method, string $botToken, string $guildId, string $discordUserId, string $roleId): array
    {
        foreach ([$guildId, $discordUserId, $roleId] as $id) {
            if (preg_match('/^[0-9]{15,20}$/', $id) !== 1) {
                return ['ok' => false, 'gone' => false, 'retry' => false, 'message' => __('An ID of Discord is a number of 15 to 20 digits.')];
            }
        }
        try {
            $r = Http::timeout(10)->acceptJson()->withHeaders(['Authorization' => 'Bot '.$botToken, 'X-Audit-Log-Reason' => self::REASON])
                ->withUserAgent((string) config('app.name', 'Statecraft').' node')
                ->{$method}(self::BASE.'/guilds/'.$guildId.'/members/'.$discordUserId.'/roles/'.$roleId);
        } catch (\Throwable) {
            return ['ok' => false, 'gone' => false, 'retry' => true, 'message' => __('Discord did not answer.')];
        }

        return self::read($r);
    }

    /** A good answer carries no sentence for a person. */
    private const NOTHING_TO_SAY = '';

    private static function read(Response $r): array
    {
        if ($r->successful()) {
            return ['ok' => true, 'gone' => false, 'retry' => false, 'message' => self::NOTHING_TO_SAY];
        }
        $code = (int) $r->json('code', 0);
        if (isset(self::CODES[$code])) {
            return ['ok' => false, 'gone' => self::CODES[$code][1], 'retry' => self::CODES[$code][2], 'message' => __(self::CODES[$code][0])];
        }
        if ($r->status() === 401) {
            return ['ok' => false, 'gone' => false, 'retry' => false, 'message' => __('Discord refused the bot token. An officer adds the bot account again.')];
        }
        if ($r->status() === 429 || $r->serverError()) {
            return ['ok' => false, 'gone' => false, 'retry' => true, 'message' => __('Discord is busy. The box tries again later.')];
        }

        return ['ok' => false, 'gone' => $r->status() === 404, 'retry' => false, 'message' => __('Discord refused the change (answer :status).', ['status' => $r->status()])];
    }
}
