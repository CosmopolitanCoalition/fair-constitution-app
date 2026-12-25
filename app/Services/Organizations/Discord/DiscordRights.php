<?php

namespace App\Services\Organizations\Discord;

/**
 * W-1114: who sees a channel of a Discord server. Arithmetic only, in the order Discord documents:
 * the rights of everyone and of the role, then what the channel takes from and gives to everyone, then
 * what it takes from and gives to the role. A role with the right "Administrator" sees everything.
 */
final class DiscordRights
{
    public const ADMINISTRATOR = 1 << 3;

    public const VIEW = 1 << 10;

    public const SEND = 1 << 11;

    public const CONNECT = 1 << 20;

    /** The kinds of channel that become a room: text, voice, announcement, stage, forum, media. */
    public const TEXT = 0;

    public const VOICE = 2;

    public const CATEGORY = 4;

    public const NEWS = 5;

    public const STAGE = 13;

    public const FORUM = 15;

    public const MEDIA = 16;

    public const ROOMS = [self::TEXT, self::VOICE, self::NEWS, self::STAGE, self::FORUM, self::MEDIA];

    /**
     * @param  array  $server  the server as DiscordRoleApi::server gives it
     * @return array{everyone: bool, roles: list<string>, people: int, all_write: bool}  roles: the ones that see
     *     it although not everyone does, without administrators and bots; people: single people with a rule of their own
     */
    public static function of(array $server, array $channel): array
    {
        $guild = (string) $server['id'];
        $base = 0;
        foreach ($server['roles'] as $r) {
            $base = $r['id'] === $guild ? (int) $r['rights'] : $base;
        }
        $rules = [];
        $people = 0;
        foreach ($channel['rules'] as $o) {
            if ($o['person']) {
                $people++;
            } else {
                $rules[$o['id']] = $o;
            }
        }
        $need = in_array($channel['type'], [self::VOICE, self::STAGE], true) ? self::VIEW | self::CONNECT : self::VIEW;
        $apply = fn (int $rights, ?array $o) => $o === null ? $rights : ($rights & ~$o['deny']) | $o['allow'];
        $all = $apply($base, $rules[$guild] ?? null);
        $everyone = ($base & self::ADMINISTRATOR) !== 0 || ($all & $need) === $need;
        $roles = [];
        foreach ($everyone ? [] : $server['roles'] as $r) {
            if ($r['id'] === $guild || $r['managed'] || ($r['rights'] & self::ADMINISTRATOR) !== 0) {
                continue;
            }
            $has = $apply($apply($base | $r['rights'], $rules[$guild] ?? null), $rules[$r['id']] ?? null);
            if (($has & $need) === $need) {
                $roles[] = $r['id'];
            }
        }

        return ['everyone' => $everyone, 'roles' => $roles, 'people' => $people, 'all_write' => ($all & self::SEND) !== 0 || in_array($channel['type'], [self::VOICE, self::STAGE], true)];
    }
}
