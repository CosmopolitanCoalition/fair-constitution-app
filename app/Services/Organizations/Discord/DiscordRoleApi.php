<?php

namespace App\Services\Organizations\Discord;

/**
 * W-1106: the calls of Discord that give and take a role of a server member, and the two reads that
 * name the servers and the roles, so an officer chooses by name and types no ID. One small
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
}
