<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeCatalog;

/**
 * W-1118: the services of the guide chat-bridges (resources/flows/chat-bridges.json): the owner of the box
 * starts a bridge to WhatsApp, Signal, Telegram or Discord.
 *
 *   bridge.state     (read) which bridges run
 *   bridge.list      (read) the four services
 *   bridge.notice    (read) what the outside service thinks of it, the licence and the source
 *   bridge.console   (read) the page of Telegram where the owner makes the app
 *   bridge.telegram  saves the app number and the app hash (sealed)
 *   bridge.start     asks the box to start the bridge
 *
 * Practice: nothing is saved and nothing is started.
 */
final class BridgesGuide
{
    public function __construct(private readonly BoxBridges $bridges) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $owner = BoxOwner::is($holder);
        $service = BridgeCatalog::find((string) ($p['answers']['pick']['id'] ?? $p['service'] ?? ''));

        return match ($id) {
            'bridge.state' => $this->state($owner),
            'bridge.list' => $this->listing(),
            'bridge.notice' => $service === null ? ['status' => 'read', 'lines' => []] : ['status' => 'read', 'lines' => [
                ['key' => 'cbr_risk', 'args' => ['text' => $service['risk']]],
                ['key' => 'cbr_licence', 'args' => ['name' => $service['name'], 'licence' => BridgeCatalog::LICENCE, 'address' => $service['source']]],
            ]],
            'bridge.console' => ['status' => 'read', 'service' => 'telegram_app', 'records' => [], 'lines' => [],
                'services' => [['id' => 'telegram_app', 'name' => 'Telegram', 'made' => $this->bridges->missing('telegram') === null, 'page' => null, 'console' => BoxBridges::TELEGRAM_PAGE, 'help' => null, 'video' => null]]],
            'bridge.telegram' => $this->telegram($owner, $holder, $p),
            'bridge.start' => $this->start($owner, $holder, $service),
        };
    }

    private function state(bool $owner): array
    {
        $lines = $owner ? [] : [['key' => 'cbr_owner_only']];
        foreach ($this->bridges->all() as $b) {
            $lines[] = ['key' => $b['state'] === 'running' ? 'cbr_runs' : 'cbr_runs_not', 'args' => ['name' => $b['name']]];
        }

        return ['status' => 'read', 'may_act' => $owner, 'offer_practice' => ! $owner, 'lines' => $lines];
    }

    private function listing(): array
    {
        return ['status' => 'read', 'lines' => [], 'items' => array_map(fn ($b) => ['id' => $b['id'], 'name' => $b['name'],
            'line' => ['key' => 'cbr_item', 'args' => ['name' => $b['name']]],
            // The two Telegram steps are on the path only while this box has no Telegram app.
            'keep' => ['app' => Rehearsal::open() ? ($b['id'] === 'telegram' ? 'needed' : 'none') : ($b['lacks'] === null ? 'none' : 'needed')]],
            $this->bridges->all())];
    }

    private function telegram(bool $owner, FlowHolder $holder, array $p): array
    {
        if (! $owner) {
            return ['status' => 'refused', 'reason' => __('Only the owner of this box does that.')];
        }
        $said = Rehearsal::open() ? null : $this->bridges->saveTelegram((string) $holder->userId(), (string) ($p['number'] ?? ''), (string) ($p['token'] ?? ''));

        return $said === null ? ['status' => 'accepted', 'words' => __('The Telegram app is saved in the vault of this box.')] : ['status' => 'refused', 'reason' => $said];
    }

    private function start(bool $owner, FlowHolder $holder, ?array $service): array
    {
        if (! $owner) {
            return ['status' => 'refused', 'reason' => __('Only the owner of this box does that.')];
        }
        if ($service === null) {
            return ['status' => 'refused', 'reason' => __('Which bridge: WhatsApp, Signal, Telegram or Discord?')];
        }
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the sample bridge is on. Nothing was started.')];
        }
        $said = $this->bridges->start((string) $holder->userId(), $service['id'], 'guide');

        return $said === null ? ['status' => 'accepted', 'words' => __('The box starts the :name bridge now. The first start can take some minutes.', ['name' => $service['name']])] : ['status' => 'refused', 'reason' => $said];
    }
}
