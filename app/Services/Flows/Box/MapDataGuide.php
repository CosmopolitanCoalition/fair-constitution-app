<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\MapBundleShare;
use App\Services\Node\MapFilesKeeper;

/**
 * W-0779, W-0793: the services of the map-data guide (resources/flows/map-data.json), with the
 * calls of the card "Map data and communities of Earth" on the page Tools to add.
 *
 *   mapdata.state  (read) what this box holds, in words
 *   mapdata.get    the owner asks for the files (MapFilesKeeper::ask). The box finds another box
 *                  that has them and downloads in the background.
 *   mapdata.share  the owner lets every box download them here (MapBundleShare::allow)
 *
 * Practice: the owner's job is practised. A practice box can lack the files, or hold them already,
 * so the answer of the act is shown and nothing starts.
 */
final class MapDataGuide
{
    public const PAGE = '/node/bundles';

    public function __construct(private readonly MapFilesKeeper $keeper, private readonly MapBundleShare $share) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $owner = BoxOwner::is($holder);

        return match ($id) {
            'mapdata.state' => $this->state($owner),
            'mapdata.get' => $this->made($this->keeper->ask($owner), __('This box looks for a box that has the files, and downloads them in the background. You can go on.')),
            'mapdata.share' => $this->made($this->share->allow($owner, true), __('Other boxes may download the files here. This box checks the files first, and that takes some time.')),
        };
    }

    private function state(bool $owner): array
    {
        $words = $this->keeper->words().(Rehearsal::open() ? ' '.__('This is practice. Nothing starts.') : '');
        $address = $this->share->address();

        return ['status' => 'read', 'may_act' => $owner, 'page' => self::PAGE,
            'words' => $words.($owner && $address !== null && $this->share->open() ? ' '.__('The address is :address.', ['address' => $address]) : '')]
            + ($owner ? [] : ['why' => 'owner']);
    }

    private function made(?string $refused, string $words): array
    {
        if ($refused !== null && Rehearsal::open() && in_array($refused, ['no_files', 'already_here', 'busy', 'chosen'], true)) {
            $refused = null;
        }

        return $refused !== null ? ['status' => 'refused', 'reason' => (string) MapFilesKeeper::refusal($refused)] : ['status' => 'accepted', 'words' => $words];
    }
}
