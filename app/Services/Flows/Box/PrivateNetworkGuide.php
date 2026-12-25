<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\PrivateNetwork\EntryNode;
use App\Services\PrivateNetwork\PrivateNetwork;

/**
 * W-1112: the services of the private-network guide (resources/flows/private-network.json).
 *
 *   net.state  (read) is this box on the network, which box is the meeting point, who is there
 *   net.ports  (read) the name and the two ports a meeting point needs, each to copy
 *   net.serve  makes this box a meeting point
 *   net.join   brings this box onto the network of a linked box
 *   net.doors  (read) the linked boxes this box can come in through, the nearest first
 *   net.enter  lets the visitors of this box come in through the nearest one
 *
 * Practice: a sample box with two linked boxes. No program starts and no box is asked.
 */
final class PrivateNetworkGuide
{
    private const PAGE = '/node/network';

    public function __construct(private readonly PrivateNetwork $network, private readonly EntryNode $entry) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $act = in_array($id, ['net.serve', 'net.join', 'net.enter'], true);
        if (! BoxOwner::is($holder)) {
            return $act ? ['status' => 'refused', 'reason' => __('Only the owner of this box does that.')]
                : ['status' => 'read', 'may_act' => false, 'offer_practice' => true, 'records' => [], 'lines' => [['key' => 'pn_owner_only']]];
        }
        $practice = Rehearsal::open();
        if ($act) {
            $no = $practice ? null : match ($id) {
                'net.serve' => $this->network->serve($holder->userId()),
                'net.join' => $this->join($holder->userId()),
                'net.enter' => $this->enter($holder->userId()),
            };

            return $no !== null ? ['status' => 'refused', 'reason' => $no]
                : ['status' => 'accepted', 'words' => match ($id) {
                    'net.serve' => __('This box becomes a meeting point. Its programs start in some minutes.'),
                    'net.join' => __('This box comes onto the private network in some minutes.'),
                    'net.enter' => __('This box asks the linked box to let its visitors in. That takes some minutes.'),
                }];
        }
        $s = $practice ? self::sample() : $this->network->state();
        if ($id === 'net.ports') {
            return ['status' => 'read', 'lines' => $this->needs($s), 'records' => $s['host'] ?? null ? [['about' => 'meeting', 'value' => $s['host']]] : [], 'links' => [['key' => 'pn_open_page', 'href' => self::PAGE]]];
        }

        if ($id === 'net.doors') {
            // The sample box of this step is on the network already.
            return ['status' => 'read', 'may_act' => true, 'lines' => $this->doors($practice ? ['role' => 'member'] + $s : $s), 'links' => [['key' => 'pn_open_page', 'href' => self::PAGE]]];
        }

        return ['status' => 'read', 'may_act' => true, 'offer_practice' => ! $practice && ($s['links'] ?? 0) === 0, 'lines' => $this->stand($s)];
    }

    /** With one meeting point on offer the guide uses it. With more, the owner picks on the page. */
    private function join(string $userId): ?string
    {
        $offers = $this->network->state()['offers'];

        return match (count($offers)) {
            0 => __('No linked box offers a meeting point yet.'),
            1 => $this->network->join($userId, $offers[0]['id']),
            default => __('More than one box offers a meeting point. Choose one on the page Private network.'),
        };
    }

    /** The guide takes the nearest box. On the page the owner picks another one. */
    private function enter(string $userId): ?string
    {
        $doors = $this->entry->state()['doors'];

        return $doors === [] ? __('No linked box lets others in now.') : $this->entry->enter($userId, $doors[0]['id']);
    }

    private function doors(array $s): array
    {
        $e = $s['entry'] ?? null;
        if (! $s['ready'] || ! ($e['ready'] ?? false)) {
            return [['key' => 'pn_not_ready']];
        }
        if ($e['way'] !== null) {
            return [['key' => $e['way']['state'] === 'on' ? 'pn_door_now' : 'pn_door_asked', 'args' => ['name' => (string) $e['way']['name']]]];
        }
        if ($s['role'] === 'none' || ! $e['needed']) {
            return [['key' => $e['needed'] ? 'pn_door_off' : 'pn_door_own']];
        }
        $out = $e['names'] === [] ? [['key' => 'pn_door_names']] : [];
        foreach (array_slice($e['doors'], 0, 4) as $i => $d) {
            $out[] = ['key' => $i === 0 ? 'pn_door_first' : 'pn_door_more', 'args' => ['name' => (string) $d['name']]];
        }

        return $e['doors'] === [] ? [...$out, ['key' => 'pn_door_none']] : $out;
    }

    private function stand(array $s): array
    {
        if (! $s['ready']) {
            return [['key' => 'pn_not_ready']];
        }
        $on = count(array_filter($s['members'], fn ($m) => $m['on']));
        $out = match ($s['role']) {
            'in_use' => [['key' => 'pn_is_point'], ['key' => 'pn_on_it', 'args' => ['n' => $on]]],
            'none' => [['key' => 'pn_none']],
            default => [['key' => 'pn_point_is', 'args' => ['name' => (string) $s['primary']['name']]], ['key' => $s['primary']['up'] === false ? 'pn_point_gone' : ($s['client'] === 'on' ? 'pn_here' : 'pn_coming')]],
        };
        if ($s['role'] === 'none' && $s['links'] === 0) {
            $out[] = ['key' => 'pn_no_links'];
        }
        foreach ($s['role'] === 'none' ? array_slice($s['offers'], 0, 6) : [] as $o) {
            $out[] = ['key' => 'pn_offer', 'args' => ['name' => (string) $o['name']]];
        }
        if (($s['entry']['way'] ?? null) !== null) {
            $out[] = $this->doors($s)[0];
        }

        return $out;
    }

    private function needs(array $s): array
    {
        return [
            ['key' => ($s['host'] ?? null) === null ? 'pn_no_name' : 'pn_dns'],
            ['key' => 'pn_port_web'], ['key' => 'pn_port_find'],
            ['key' => ($s['certificate'] ?? false) ? 'pn_cert_ok' : 'pn_cert_none'],
        ];
    }

    private static function sampleEntry(): array
    {
        return ['ready' => true, 'way' => null, 'needed' => true, 'names' => ['box.sample-domain.example'], 'doors' => [['id' => '00000000-0000-4000-8000-000000000001', 'name' => __('Sample box')]]];
    }

    private static function sample(): array
    {
        return ['ready' => true, 'role' => 'none', 'entry' => self::sampleEntry(), 'host' => 'net.box.sample-domain.example', 'certificate' => true, 'client' => 'none', 'links' => 2, 'members' => [], 'primary' => null,
            'offers' => [['id' => '00000000-0000-4000-8000-000000000001', 'name' => __('Sample box'), 'used' => false]]];
    }
}
