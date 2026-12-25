<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeCatalog;

/**
 * W-1118: the bridges to outside chats (WhatsApp, Signal, Telegram, Discord), by the assistant and by voice.
 *
 *   brg_status  says which bridge runs and what one lacks. Everyone on the box may ask.
 *   brg_start   asks the box to start one bridge
 *   brg_stop    asks the box to stop one bridge. Its chats stay.
 *
 * Only the owner of the box starts and stops one, each time after an approval card. No key is ever an argument.
 */
class BridgeTools
{
    public const TOOLS = ['brg_status', 'brg_start', 'brg_stop'];

    public function __construct(private readonly BoxBridges $bridges) {}

    /** The service in the words of the person, for example "start the WhatsApp bridge". */
    public static function words(string $message): array
    {
        $id = BridgeCatalog::named($message);

        return $id === null ? [] : ['service' => $id];
    }

    /** What is missing before the card, or null. A request that cannot be done files no card. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if ($toolId === 'brg_status') {
            return null;
        }
        if (! User::query()->whereKey($userId)->where('is_operator', true)->exists()) {
            return __('Only the owner of this box does that.');
        }
        $id = (string) ($args['service'] ?? '');
        if (BridgeCatalog::find($id) === null) {
            return __('Which bridge: WhatsApp, Signal, Telegram or Discord?');
        }

        return $toolId === 'brg_start' ? $this->bridges->missing($id) : null;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $id = (string) ($args['service'] ?? '');
        if ($toolId === 'brg_status') {
            return ['text' => implode(' ', $this->bridges->words(BridgeCatalog::find($id) === null ? null : $id)), 'data' => []];
        }
        $name = BridgeCatalog::SERVICES[$id]['name'];
        $said = $toolId === 'brg_start' ? $this->bridges->start($userId, $id, 'assistant') : $this->bridges->stop($userId, $id, 'assistant');

        return ['text' => $said ?? ($toolId === 'brg_start'
            ? __('The box starts the :name bridge now. The first start can take some minutes.', ['name' => $name])
            : __('The box stops the :name bridge now. Its chats stay on this box.', ['name' => $name])), 'data' => []];
    }
}
