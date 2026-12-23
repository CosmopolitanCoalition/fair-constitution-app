<?php

namespace App\Services\Organizations\Discord;

/**
 * W-1106: the two calls of Discord that give and take a role of a server member. One small
 * interface, so a test gives a made-up Discord and the real one (HttpDiscordRoleApi) stays behind it.
 */
interface DiscordRoleApi
{
    /** @return array{ok: bool, gone: bool, retry: bool, message: string} */
    public function give(string $botToken, string $guildId, string $discordUserId, string $roleId): array;

    /** @return array{ok: bool, gone: bool, retry: bool, message: string} "gone": the member or the role is not there, so nothing is left to take */
    public function take(string $botToken, string $guildId, string $discordUserId, string $roleId): array;
}
