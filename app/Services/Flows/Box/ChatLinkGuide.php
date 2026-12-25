<?php

namespace App\Services\Flows\Box;

use App\Models\User;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Matrix\Bridges\BridgeAccounts;
use App\Services\Matrix\Bridges\BridgeCatalog;

/**
 * W-1118: the services of the guide link-outside-chat (resources/flows/link-outside-chat.json): a person
 * links an own WhatsApp, Signal or Telegram account or an own Discord bot. All of them only read. The link
 * itself is made on the page Outside chats, where the QR code and the questions of the service are.
 *
 *   chatlink.list    the four services, and which bridge runs on this box
 *   chatlink.notice  what the outside service thinks of it, and who can read the chats
 *   chatlink.page    the page that makes the link, and if this person has one
 *   chatlink.state   how the link stands
 *
 * Practice: the sample link is there. No bridge is asked and no account of the person is read.
 */
final class ChatLinkGuide
{
    public function __construct(private readonly BridgeAccounts $accounts) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $service = BridgeCatalog::find((string) ($p['answers']['pick']['id'] ?? ''));

        return ['status' => 'read'] + match ($id) {
            'chatlink.list' => ['lines' => [], 'items' => array_map(fn ($s) => ['id' => $s, 'name' => BridgeCatalog::SERVICES[$s]['name'],
                'line' => ['key' => 'lc_item', 'args' => ['name' => BridgeCatalog::SERVICES[$s]['name']]],
                'lines' => Rehearsal::open() || $this->accounts->runs($s) ? [] : [['key' => 'lc_item_off']]], array_keys(BridgeCatalog::SERVICES))],
            'chatlink.notice' => ['lines' => $service === null ? [] : [['key' => 'lc_risk', 'args' => ['text' => $service['risk']]], ['key' => 'lc_reads']]],
            'chatlink.page' => ['lines' => [], 'records' => [], 'services' => $service === null ? [] : [['id' => $service['id'], 'name' => $service['name'],
                'made' => Rehearsal::open() || $this->linked($holder, $service['id']),
                // Practice opens no real page: a link made there would be a real one.
                'page' => Rehearsal::open() ? null : BridgeAccounts::PAGE.'?service='.$service['id'].'&back='.rawurlencode('/flows/link-outside-chat'),
                'console' => null, 'help' => null, 'video' => null]]],
            'chatlink.state' => ['lines' => $service === null ? [] : $this->state($holder, $service)],
        };
    }

    private function linked(FlowHolder $holder, string $service): bool
    {
        return $this->accounts->linked((string) $holder->userId(), $service);
    }

    private function state(FlowHolder $holder, array $service): array
    {
        if (Rehearsal::open()) {
            return [['key' => 'lc_state_practice', 'args' => ['name' => $service['name']]]];
        }
        $user = User::query()->find($holder->userId());

        return $user === null ? [] : array_map(fn ($line) => ['key' => 'lc_line', 'args' => ['text' => $line]], $this->accounts->words($user, $service['id']));
    }
}
