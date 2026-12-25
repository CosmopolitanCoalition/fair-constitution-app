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
 *   GET    /guilds/{server}?with_counts=true                 the name of the server and how many people it has (W-1114)
 *   GET    /guilds/{server}/channels                         its channels and categories (W-1114)
 *   GET    /guilds/{server}/members/{member}                 the roles of one linked person (W-1114)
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

    public function server(string $botToken, string $guildId): array
    {
        if (preg_match('/^[0-9]{15,20}$/', $guildId) !== 1) {
            return ['server' => null, 'message' => __('An ID of Discord is a number of 15 to 20 digits.')];
        }
        $answers = [];
        foreach (['about' => '?with_counts=true', 'roles' => '/roles', 'channels' => '/channels'] as $what => $path) {
            $r = $this->get($botToken, '/guilds/'.$guildId.$path);
            if ($r === null) {
                return ['server' => null, 'message' => __('Discord did not answer.')];
            }
            if (! $r->successful() || ! is_array($r->json())) {
                return ['server' => null, 'message' => self::read($r)['message'] ?: __('Discord did not answer.')];
            }
            $answers[$what] = $r->json();
        }
        $things = fn (string $what, int $most) => array_slice(array_values(array_filter($answers[$what], fn ($i) => is_array($i) && is_scalar($i['id'] ?? null) && is_scalar($i['name'] ?? null))), 0, $most);

        return ['message' => self::NOTHING_TO_SAY, 'server' => [
            'id' => $guildId, 'name' => mb_substr((string) ($answers['about']['name'] ?? $guildId), 0, 100),
            'people' => is_numeric($answers['about']['approximate_member_count'] ?? null) ? (int) $answers['about']['approximate_member_count'] : null,
            'roles' => array_map(fn ($i) => ['id' => (string) $i['id'], 'name' => mb_substr((string) $i['name'], 0, 100), 'position' => (int) ($i['position'] ?? 0),
                'managed' => ! empty($i['managed']), 'rights' => (int) ($i['permissions'] ?? 0)], $things('roles', self::MOST_ROLES)),
            'channels' => array_map(fn ($i) => ['id' => (string) $i['id'], 'name' => mb_substr((string) $i['name'], 0, 100), 'type' => (int) ($i['type'] ?? -1), 'position' => (int) ($i['position'] ?? 0),
                'parent' => is_scalar($i['parent_id'] ?? null) ? (string) $i['parent_id'] : null, 'topic' => is_string($i['topic'] ?? null) && $i['topic'] !== '' ? mb_substr($i['topic'], 0, 300) : null,
                'rules' => array_values(array_map(fn ($o) => ['id' => (string) $o['id'], 'person' => (int) ($o['type'] ?? 0) === 1, 'allow' => (int) ($o['allow'] ?? 0), 'deny' => (int) ($o['deny'] ?? 0)],
                    array_filter((array) ($i['permission_overwrites'] ?? []), fn ($o) => is_array($o) && is_scalar($o['id'] ?? null))))], $things('channels', self::MOST_CHANNELS)),
        ]];
    }

    public function member(string $botToken, string $guildId, string $discordUserId): array
    {
        $no = ['ok' => false, 'here' => false, 'retry' => false, 'roles' => [], 'names' => [], 'message' => self::NOTHING_TO_SAY];
        foreach ([$guildId, $discordUserId] as $id) {
            if (preg_match('/^[0-9]{15,20}$/', $id) !== 1) {
                return ['message' => __('An ID of Discord is a number of 15 to 20 digits.')] + $no;
            }
        }
        $r = $this->get($botToken, '/guilds/'.$guildId.'/members/'.$discordUserId);
        if ($r === null) {
            return ['retry' => true, 'message' => __('Discord did not answer.')] + $no;
        }
        if (! $r->successful()) {
            $why = self::read($r);

            // Only the two clear words of Discord mean "not on the server". Any other answer leaves things as they are.
            return ['ok' => in_array((int) $r->json('code', 0), [10007, 10013], true), 'retry' => $why['retry'], 'message' => $why['message']] + $no;
        }
        if (! is_array($r->json('roles'))) {
            return ['retry' => true, 'message' => __('Discord did not answer.')] + $no;
        }

        return ['ok' => true, 'here' => true, 'roles' => array_values(array_map('strval', array_filter($r->json('roles'), 'is_scalar'))),
            'names' => array_values(array_filter([$r->json('nick'), $r->json('user.global_name'), $r->json('user.username')], fn ($n) => is_string($n) && $n !== ''))] + $no;
    }

    /** Discord allows 250 roles and 500 channels on a server. */
    private const MOST_ROLES = 260;

    private const MOST_CHANNELS = 520;

    /** One read. Null when no answer came. */
    private function get(string $botToken, string $path): ?Response
    {
        try {
            return Http::timeout(10)->acceptJson()->withHeaders(['Authorization' => 'Bot '.$botToken])
                ->withUserAgent((string) config('app.name', 'Statecraft').' node')->get(self::BASE.$path);
        } catch (\Throwable) {
            return null;
        }
    }

    /** One read of a list of things with an id and a name. @return array{items: list<array{id: string, name: string}>, message: string} */
    private function list(string $botToken, string $path, callable $keep): array
    {
        $r = $this->get($botToken, $path);
        if ($r === null) {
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
