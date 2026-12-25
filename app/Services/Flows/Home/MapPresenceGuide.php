<?php

namespace App\Services\Flows\Home;

use App\Services\Atlas\MapChoices;
use App\Services\Atlas\SpokenMapChoice;
use App\Services\Flows\FlowHolder;

/**
 * W-1116: the services of the map guide (resources/flows/map-presence.json).
 *
 *   mapchoice.save  saves the map choice of the person through MapChoices, the owner of every rule.
 *                   The guide offers hidden, counted, and the smallest place of the home that may
 *                   show. The page offers the rest.
 *   mapchoice.read  (read) how the person shows now, in one sentence.
 */
final class MapPresenceGuide
{
    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'mapchoice.save' => $this->save($holder, $payload),
            'mapchoice.read' => ['status' => 'read', 'words' => app(SpokenMapChoice::class)->read((string) $holder->userId())['text']],
        };
    }

    private function save(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $choices = app(MapChoices::class);
        $level = (string) ($p['level'] ?? '');
        $in = ['level' => $level];
        if ($level === 'area') {
            $place = collect($choices->choices('person', $uid))->pluck('uses')->filter()->first();
            $who = ['here' => 'signed_in', 'linked' => 'linked', 'public' => 'public'][$p['who'] ?? ''] ?? '';
            $sure = ($p['sure'] ?? '') === 'yes';
            $in += ['place_id' => $place['id'] ?? null, 'audience' => $who === 'public' && ! $sure ? 'signed_in' : $who, 'confirm_public' => $sure,
                'fields' => ($p['name'] ?? '') === 'yes' ? ['name'] : []];
        }
        $why = $level === 'hidden' ? $choices->hide($holder->user, 'person', $uid) : $choices->choose($holder->user, 'person', $uid, $in);

        return $why !== null ? ['status' => 'refused', 'reason' => $why]
            : ['status' => 'accepted', 'words' => app(SpokenMapChoice::class)->read($uid)['text']];
    }
}
