<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BundlePrograms;
use App\Services\Node\Bundles;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0526 - install, remove and check bundles. Everyone signed in reads the page (NodeController::bundles).
 * A person adds or removes a bundle for themselves. The node operator adds it for everyone, blocks it,
 * or leaves the choice to each person. The check reports what works and what is missing.
 */
class NodeBundlesController extends Controller
{
    public function __construct(private readonly Bundles $bundles) {}

    public function set(Request $request): JsonResponse
    {
        // A guest on a shared display changes nothing.
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'bundle' => ['required', 'string', 'max:40'],
            'scope' => ['required', 'string', 'in:me,node'],
            'action' => ['required', 'string', 'in:install,remove,block,open'],
        ]);
        $userId = (string) $request->user()->id;
        $bundle = Bundles::find($data['bundle']);
        abort_if($bundle === null, 404);
        // Lane bundle-check (W-0747): the names of the programs whose start the install check holds.
        $held = [];

        if ($data['scope'] === 'node') {
            // Only an operator who signed in fully chooses for the whole node.
            abort_unless(DisplaySession::operator($request), 403);
            abort_if($data['action'] === 'remove', 422, __('For the whole box, choose to block the bundle or to leave it to each person.'));
            $state = ['install' => 'installed', 'block' => 'blocked', 'open' => 'open'][$data['action']];
            $problem = $this->bundles->setNode($data['bundle'], $state, $userId);
            // Lane bundles (W-0526): adding a bundle for everyone asks the host to start its programs.
            // Blocking it asks the host to stop them. Their data stays. The host step carries the request out.
            if ($problem === null && $state !== 'open') {
                $programs = app(BundlePrograms::class);
                foreach (BundlePrograms::forBundle($data['bundle']) as $programId) {
                    // Lane bundle-check (W-0747): a program its install check holds is not started until the operator confirms the check.
                    if ($state === 'installed' && ! app(\App\Services\Node\BundleCheck\BundleChecks::class)->cleared($programId)) {
                        $held[] = \App\Support\Words::of((string) BundlePrograms::PROGRAMS[$programId]['name']);

                        continue;
                    }
                    $problem ??= $programs->ready() ? $programs->request($programId, $state === 'installed' ? 'start' : 'stop', $userId, 'bundle') : null;
                }
            }
        } else {
            abort_unless(in_array($data['action'], ['install', 'remove'], true), 422, __('Choose to add or to remove the bundle.'));
            $problem = $data['action'] === 'install'
                ? $this->bundles->install($userId, $data['bundle'])
                : $this->bundles->remove($userId, $data['bundle']);
        }
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json([
            'sets' => $this->bundles->listing($userId),
            // After a removal the page says what stays on the node.
            'keeps' => $data['action'] === 'remove' ? $bundle['keeps'] : null,
            // Lane bundles: the programs with any request the choice above filed.
            'programs' => app(BundlePrograms::class)->listing(),
            // Lane bundle-check (W-0747): programs not started because their check holds them.
            'held' => $held,
        ]);
    }

    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['bundle' => ['nullable', 'string', 'max:40']]);
        $bundleId = $data['bundle'] ?? null;
        abort_if($bundleId !== null && Bundles::find($bundleId) === null, 404);
        $userId = (string) $request->user()->id;

        // The check asks each connected service of an installed bundle. A guest display reads the last results only.
        return response()->json([
            'checks' => $this->bundles->check($userId, $bundleId, DisplaySession::mode($request) === null),
            'sets' => $this->bundles->listing($userId),
        ]);
    }
}
