<?php

namespace App\Services\Publishing\Platforms;

/**
 * Lane platform-posts (W-0643). Which connected service posts to which platform.
 *
 * Most services post to the platform of the same name. Discord takes posts through a bot or a
 * webhook the owner sets, so both of those services post to "discord". The Discord account sign-in
 * only says who a person is and cannot post, so it posts to no platform.
 */
final class PlatformServices
{
    /** Service => platform, for every service whose platform is not its own name. Null: posts nowhere. */
    private const MAP = [
        'discord_bot' => 'discord',
        'discord_hook' => 'discord',
        'discord' => null,
    ];

    /** The platform a service posts to, or null when it posts to none. */
    public static function platformOf(string $service): ?string
    {
        return array_key_exists($service, self::MAP) ? self::MAP[$service] : ($service !== '' ? $service : null);
    }
}
