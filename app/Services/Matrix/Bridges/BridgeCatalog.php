<?php

namespace App\Services\Matrix\Bridges;

use App\Support\Words;

/**
 * W-1118 - the bridges a box can run beside its chat server, one per outside chat service.
 *
 * A bridge is a program of the mautrix family. It signs in to an outside service as the person and
 * copies the chats of that person into rooms of this box's chat server, and the replies back. Each
 * runs as the unchanged container of its makers, at a fixed version, in its own container, with its
 * own database and its own database user. It is off until the owner of the box starts it.
 *
 * This class is the one owner of the facts that the compose file, the setup command, the programs
 * list, the pages and the message reader share. A test checks the image and the port against
 * docker-compose.yml.
 *
 *   program   the id in BundlePrograms        service   the compose service and its name on the box network
 *   port      where the bridge answers inside the box network; it is published on no address
 *   database  the database and the database user of the bridge
 *   prefix    the start of the chat name of each outside person ("@whatsapp_123:box")
 *   bot       the chat name of the bridge itself
 *   api       'v3' (/_matrix/provision/v3, all but Discord) or 'v1' (the older interface of the Discord bridge)
 */
final class BridgeCatalog
{
    /** The name of the shared registration that lets a bridge act as a person of this box. */
    public const PUPPET = 'puppet';

    public const LICENCE = 'AGPL-3.0';

    public const SERVICES = [
        'whatsapp' => [
            'name' => 'WhatsApp', 'program' => 'bridge_whatsapp', 'service' => 'bridge-whatsapp', 'port' => 29318,
            'image' => 'dock.mau.dev/mautrix/whatsapp:v26.12', 'version' => 'v26.12', 'source' => 'https://github.com/mautrix/whatsapp',
            'database' => 'bridge_whatsapp', 'prefix' => 'whatsapp_', 'bot' => 'whatsappbot', 'api' => 'v3',
            'risk' => 'WhatsApp does not support this way in. It can close an account that uses it. The phone with the account must come online at least once in two weeks.',
        ],
        'signal' => [
            'name' => 'Signal', 'program' => 'bridge_signal', 'service' => 'bridge-signal', 'port' => 29328,
            'image' => 'dock.mau.dev/mautrix/signal:v26.12', 'version' => 'v26.12', 'source' => 'https://github.com/mautrix/signal',
            'database' => 'bridge_signal', 'prefix' => 'signal_', 'bot' => 'signalbot', 'api' => 'v3',
            'risk' => 'Signal does not support this way in. The box is linked like a computer, and the phone can remove it at any time.',
        ],
        'telegram' => [
            'name' => 'Telegram', 'program' => 'bridge_telegram', 'service' => 'bridge-telegram', 'port' => 29317,
            'image' => 'dock.mau.dev/mautrix/telegram:v26.12', 'version' => 'v26.12', 'source' => 'https://github.com/mautrix/telegram',
            'database' => 'bridge_telegram', 'prefix' => 'telegram_', 'bot' => 'telegrambot', 'api' => 'v3',
            'risk' => 'Telegram permits other programs. It can close an account that sends many messages in a short time.',
        ],
        'discord' => [
            'name' => 'Discord', 'program' => 'bridge_discord', 'service' => 'bridge-discord', 'port' => 29334,
            'image' => 'dock.mau.dev/mautrix/discord:v0.7.8', 'version' => 'v0.7.8', 'source' => 'https://github.com/mautrix/discord',
            'database' => 'bridge_discord', 'prefix' => 'discord_', 'bot' => 'discordbot', 'api' => 'v1',
            'risk' => 'Use a bot of your own for a Discord server. Discord forbids other programs on a personal account and can close it.',
        ],
    ];

    /** @return array<string, mixed>|null one service with its id and its words in the language of the reader */
    public static function find(string $id): ?array
    {
        return isset(self::SERVICES[$id]) ? ['id' => $id] + Words::of(self::SERVICES[$id], ['risk']) : null;
    }

    /** The service whose bridge is this program of BundlePrograms, or null. */
    public static function ofProgram(string $programId): ?string
    {
        foreach (self::SERVICES as $id => $s) {
            if ($s['program'] === $programId) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The service a chat name belongs to: "@whatsapp_123:box" is WhatsApp, and so is its bot.
     * Null for a person of this box and for every other name.
     */
    public static function ofChatName(string $mxid): ?string
    {
        $local = strtolower(strtok(ltrim($mxid, '@'), ':') ?: '');
        foreach (self::SERVICES as $id => $s) {
            if ($local === $s['bot'] || str_starts_with($local, $s['prefix'])) {
                return $id;
            }
        }

        return null;
    }

    /** The service named in the words of a person, for example "start the WhatsApp bridge". Null when none or two are named. */
    public static function named(string $words): ?string
    {
        $found = array_values(array_filter(array_keys(self::SERVICES), fn ($id) => preg_match('/\b'.($id === 'whatsapp' ? "whats\\s?app" : $id).'\b/iu', $words) === 1));

        return count($found) === 1 ? $found[0] : null;
    }
}
