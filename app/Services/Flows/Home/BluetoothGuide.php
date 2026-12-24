<?php

namespace App\Services\Flows\Home;

use App\Services\Display\BoxDevices;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use Illuminate\Support\Facades\Cache;

/**
 * Lane display (W-0741, W-0730): the services of the bluetooth-speaker flow (resources/flows/bluetooth-speaker.json).
 *
 *   bluetooth.look  (read) the Bluetooth devices near this display. Practice shows two sample devices and
 *                   never asks the box, so a practice run finds and pairs nothing.
 *   bluetooth.pair  pairs the picked device, trusts it and connects it, with the rights of the Display box
 *                   page (BoxDevices). A paired device is connected only.
 *
 * A device that asks for a number is paired on the page: its pairing agent shows the number.
 */
final class BluetoothGuide
{
    /** The sample devices of a practice run. Addresses of the locally administered range: no real device has them. */
    public const SAMPLES = ['02:00:00:00:00:01' => 'speaker', '02:00:00:00:00:02' => 'headset'];

    /** Seconds one search answers for: the screen and the spoken runner read the step more than once. */
    private const KEEP = 45;

    public function __construct(private readonly BoxDevices $box) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'bluetooth.look' => $this->look((string) $holder->userId()),
            'bluetooth.pair' => $this->pair((string) $holder->userId(), strtoupper(trim((string) ($payload['address'] ?? '')))),
        };
    }

    private static function sample(string $kind): string
    {
        return $kind === 'headset' ? __('Sample headset') : __('Sample speaker');
    }

    private function look(string $uid): array
    {
        if (Rehearsal::open()) {
            $items = [];
            foreach (self::SAMPLES as $address => $kind) {
                $items[] = $this->item(['address' => $address, 'name' => self::sample($kind), 'kind' => $kind]);
            }

            return ['status' => 'read', 'practice' => true, 'items' => $items, 'lines' => []];
        }
        $key = 'dbx:look:'.$this->box->caller($uid)['display'].':'.$uid;
        $found = Cache::get($key);
        if ($found === null) {
            [$found, $no] = $this->box->bluetooth($uid, true);
            if ($no !== null) {
                return ['status' => 'read', 'items' => [], 'offer_practice' => true, 'lines' => [['key' => 'bs_pick_why', 'args' => ['why' => $no]]]];
            }
            if ($found !== []) {
                Cache::put($key, $found, self::KEEP);
            }
        }
        // Devices to pair first, then the paired ones that are not connected.
        $found = array_values(array_filter($found, fn ($d) => empty($d['connected'])));
        usort($found, fn ($a, $b) => (int) ! empty($a['paired']) <=> (int) ! empty($b['paired']));

        return ['status' => 'read', 'items' => array_map($this->item(...), array_slice($found, 0, 12)),
            'lines' => $found === [] ? [['key' => 'bs_pick_none']] : []];
    }

    private function item(array $d): array
    {
        $lines = [['key' => 'bs_pick_kind', 'args' => ['kind' => BoxDevices::kindName((string) ($d['kind'] ?? ''))]]];
        if (! empty($d['paired'])) {
            $lines[] = ['key' => 'bs_pick_known'];
        }

        return ['id' => (string) $d['address'], 'name' => (string) $d['name'], 'line' => ['key' => 'bs_pick_item', 'args' => ['name' => (string) $d['name']]], 'lines' => $lines];
    }

    private function pair(string $uid, string $address): array
    {
        if (Rehearsal::open()) {
            $sample = self::SAMPLES[$address] ?? null;

            return $sample === null ? ['status' => 'refused', 'reason' => __('Pick a device of the list.')]
                : ['status' => 'accepted', 'words' => __(':name is connected.', ['name' => self::sample($sample)])];
        }
        [$known, $no] = $this->box->bluetooth($uid);
        if ($no !== null) {
            return ['status' => 'refused', 'reason' => $no];
        }
        $paired = array_filter($known, fn ($d) => strtoupper((string) ($d['address'] ?? '')) === $address && ! empty($d['paired'])) !== [];
        $d = null;
        // A trusted device connects again by itself when it is turned on.
        foreach ($paired ? ['connect'] : ['pair', 'trust', 'connect'] as $action) {
            // A game controller or a keyboard connects while it pairs. Only a speaker or a headset is connected again, for its sound.
            if ($action === 'connect' && ! empty($d['connected']) && ! in_array($d['kind'] ?? '', ['speaker', 'headset'], true)) {
                break;
            }
            [$d, $no] = $this->box->act($uid, $action, $address);
            if ($no !== null) {
                return ['status' => 'refused', 'reason' => $no];
            }
        }
        Cache::forget('dbx:look:'.$this->box->caller($uid)['display'].':'.$uid);
        $name = (string) ($d['name'] ?? '') ?: __('device');

        return ['status' => 'accepted', 'words' => ($d['sound'] ?? null) === true
            ? __(':name is connected. The sound plays on it.', ['name' => $name]) : __(':name is connected.', ['name' => $name])];
    }
}
