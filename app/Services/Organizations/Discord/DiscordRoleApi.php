<?php

namespace App\Services\Organizations\Discord;

/**
 * W-1106: the calls of Discord that give and take a role of a server member, and the two reads that
 * name the servers and the roles, so an officer chooses by name and types no ID. One small
 * W-1114 adds two reads: the roles and channels of a server, and the roles of one linked person. One small
 * interface, so a test gives a made-up Discord and the real one (HttpDiscordRoleApi) stays behind it.
 */
interface DiscordRoleApi
{
    /** @return array{ok: bool, gone: bool, retry: bool, message: string} */
    public function give(string $botToken, string $guildId, string $discordUserId, string $roleId): array;

    /** @return array{ok: bool, gone: bool, retry: bool, message: string} "gone": the member or the role is not there, so nothing is left to take */
    public function take(string $botToken, string $guildId, string $discordUserId, string $roleId): array;

    /** The servers the bot is in. @return array{items: list<array{id: string, name: string}>, message: string} */
    public function servers(string $botToken): array;

    /** The roles of one server that a bot can give, the highest first. @return array{items: list<array{id: string, name: string}>, message: string} */
    public function roles(string $botToken, string $guildId): array;

    /**
     * W-1114: one reading of a server: its name, how many people it has, every role with its rights, and
     * every channel and category with who may see it. It names no person. Null with a message when it fails.
     *
     * @return array{server: ?array{id: string, name: string, people: ?int, roles: list<array{id: string, name: string, position: int, managed: bool, rights: int}>,
     *     channels: list<array{id: string, name: string, type: int, position: int, parent: ?string, topic: ?string, rules: list<array{id: string, person: bool, allow: int, deny: int}>}>}, message: string}
     */
    public function server(string $botToken, string $guildId): array;

    /**
     * W-1114: the roles and the shown names of one person on a server. "here": false when the person is not
     * on it. "ok": false when Discord did not say, so nothing may be concluded.
     *
     * @return array{ok: bool, here: bool, retry: bool, roles: list<string>, names: list<string>, message: string}
     */
    public function member(string $botToken, string $guildId, string $discordUserId): array;
}
