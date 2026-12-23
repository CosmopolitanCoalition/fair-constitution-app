<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Links\NodeConnect;

/**
 * Lane GF11: the services of the join-mesh guide (resources/flows/join-mesh.json). Every write is a
 * call of NodeConnect, the service of the Links page (ConnectNodeController), with the same owner
 * right (BoxOwner). The guide adds no path of its own.
 *
 *   mesh.state    (read) the links of this box in words: how many other boxes it is linked to, and
 *                 how many requests wait. may_act is the owner right.
 *   mesh.allow    the owner switches on links to other boxes (NodeConnect::allow). The box makes
 *                 its own key when it has none. The key never leaves the box and is never shown.
 *   mesh.ask      asks the box at an address to link (NodeConnect::start).
 *   mesh.digits   (read) the newest request that waits, with its six groups of numbers. The two
 *                 owners compare the numbers, by phone or face to face.
 *   mesh.confirm  the owner says the numbers match (NodeConnect::confirm). The link starts when the
 *                 other owner says the same.
 *   mesh.refuse   the owner says the numbers do not match (NodeConnect::refuse). Nothing is linked.
 *
 * How a link ends is told, not run: the owner ends it on the Links page.
 */
final class MeshGuide
{
    public const PAGE = '/settings/sharing?part=links';

    public function __construct(private readonly NodeConnect $connect) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $owner = BoxOwner::is($holder);

        return match ($id) {
            'mesh.state' => $this->state($owner),
            'mesh.allow' => $this->done($this->connect->allow($owner), __('Links to other boxes are on.')),
            'mesh.ask' => $this->done($this->connect->start($holder->user, $owner, (string) ($payload['address'] ?? '')), __('The request is sent. The other box shows the same numbers now.')),
            'mesh.digits' => $this->digits($owner, $payload),
            'mesh.confirm' => $this->done($this->connect->confirm($holder->user, $owner, (string) ($payload['id'] ?? '')), __('You said the numbers match. The link starts when the other owner says the same.')),
            'mesh.refuse' => $this->done($this->connect->refuse($owner, (string) ($payload['id'] ?? ''), true), __('The request is ended. Nothing is linked.')),
        };
    }

    private function state(bool $owner): array
    {
        if (! $owner) {
            return ['status' => 'read', 'may_act' => false, 'why' => 'owner', 'page' => self::PAGE,
                'words' => __('Only the owner of this box links it to other boxes.')];
        }
        $view = $this->connect->view(true);
        if (! $view['ready']) {
            return ['status' => 'read', 'may_act' => false, 'why' => 'not_ready', 'page' => self::PAGE, 'words' => __('This box is not ready for links yet.')];
        }
        $rows = (array) $view['connections'];
        $linked = count(array_filter($rows, fn ($r) => $r['status'] === 'approved'));
        $waiting = count(array_filter($rows, fn ($r) => $r['status'] === 'pending'));
        $words = ($linked === 0 ? __('This box is not linked to another box yet.') : ($linked === 1 ? __('This box is linked to one other box.') : __('This box is linked to :linked other boxes.', ['linked' => $linked])))
            .($waiting === 0 ? '' : ($waiting === 1 ? ' '.__('One request waits.') : __(' :waiting requests wait.', ['waiting' => $waiting])))
            .($view['enabled'] ? '' : ' '.__('Links to other boxes are off now.'));

        return ['status' => 'read', 'may_act' => true, 'enabled' => (bool) $view['enabled'], 'linked' => $linked, 'waiting' => $waiting, 'page' => self::PAGE, 'words' => $words];
    }

    /** The newest request that waits for this owner: one this box sent (side ask) or one it got (side answer). */
    private function digits(bool $owner, array $p): array
    {
        if (! $owner) {
            return ['status' => 'read', 'id' => null, 'page' => self::PAGE];
        }
        $side = (string) ($p['answers']['side']['value'] ?? 'answer');
        $want = $side === 'ask' && ! Rehearsal::open() ? 'outgoing' : 'incoming';
        foreach ((array) $this->connect->view($owner)['connections'] as $r) {
            if ($r['status'] === 'pending' && $r['direction'] === $want && ! $r['confirmed_here']) {
                return ['status' => 'read', 'id' => (string) $r['id'], 'box' => (string) $r['node'], 'digits' => (string) $r['fingerprint'],
                    'can_confirm' => (bool) $r['can_confirm'], 'page' => self::PAGE];
            }
        }

        return ['status' => 'read', 'id' => null, 'page' => self::PAGE];
    }

    private function done(?string $refused, string $words): array
    {
        return $refused !== null ? ['status' => 'refused', 'reason' => $refused] : ['status' => 'accepted', 'words' => $words];
    }
}
