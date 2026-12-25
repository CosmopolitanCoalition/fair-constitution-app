<?php

namespace App\Services\Matrix\Bridges;

use App\Models\User;
use App\Services\Messages\ThreadSource;

/** W-1118 - the chats of WhatsApp, Signal, Telegram and Discord in the one list of conversations. "channel" is the name of the service, for its badge. */
class BridgeThreadSource implements ThreadSource
{
    public function __construct(private readonly BridgeChats $chats) {}

    public function threads(User $for, int $limit): array
    {
        return array_map(fn ($c) => [
            'key' => 'bridge:'.$c['id'],
            'channel' => $c['service_name'],
            'kind' => $c['service'],
            'group' => $c['kind'] === 'group',
            'muted' => $c['muted'],
            'title' => $c['title'],
            'preview' => $c['preview'],
            'at_ms' => $c['last_ms'],
            'unread' => $c['unread'],
            'href' => BridgeNotice::path($c['id']),
        ], $this->chats->list((string) $for->id, $limit));
    }
}
