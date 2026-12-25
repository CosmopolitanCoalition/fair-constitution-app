<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Mesh\MeshHealth;
use App\Services\Mesh\MeshStatusTools;

/**
 * W-1116 - the services of the mesh-status guide (resources/flows/mesh-status.json). The words and
 * the check are those of the assistant (MeshStatusTools) and of the page (MeshHealth).
 *
 *   meshstatus.read   which linked box answers and what needs attention, in words
 *   meshstatus.check  asks every linked box now and sends again what waits. Owner only.
 *
 * Practice: the guide tells about one sample box that stopped and comes back. No real box is asked
 * and no name of a real box is said.
 */
final class MeshStatusGuide
{
    public function __construct(private readonly MeshStatusTools $tools) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $owner = BoxOwner::is($holder);
        $practice = Rehearsal::open();

        return match ($id) {
            'meshstatus.read' => ['status' => 'read', 'may_act' => $owner, 'page' => MeshHealth::PAGE, 'words' => $practice
                ? __('This is an example. 1 of 2 linked boxes answers. This needs your attention: Sample box does not answer.')
                : $this->tools->words($owner, $holder->user)] + ($owner ? [] : ['why' => 'owner']),
            'meshstatus.check' => match (true) {
                ! $owner => ['status' => 'refused', 'reason' => __(MeshStatusTools::NOT_OWNER)],
                $practice => ['status' => 'accepted', 'words' => __('This is practice. No box was asked. In the example, Sample box answers again, and its entry is gone from the list.')],
                default => ['status' => 'accepted', 'words' => $this->tools->check($holder->user)],
            },
        };
    }
}
