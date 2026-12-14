<?php

namespace App\Support;

/** Navigation only: callers retain each page's existing read and action permissions. */
final class LegislatureWorkspace
{
    // The third argument remains compatible with existing callers. Speaker
    // navigation now opens a public preview; office actions keep their own gates.
    public static function for(object $legislature, ?object $place, bool $canReadSpeaker): array
    {
        $id = (string) $legislature->id;
        $base = '/legislatures/'.$id;

        return [
            'id' => $id,
            'hasSpeaker' => ($legislature->speaker_id ?? null) !== null,
            'place' => $place ? [
                'name' => $place->name,
                'href' => '/jurisdictions/'.rawurlencode($place->slug),
            ] : null,
            'overview' => '/legislatures/'.rawurlencode($place?->slug ?: $id),
            'chamber' => $base.'/chamber',
            'session' => $base.'/session',
            'sessions' => $base.'/sessions',
            'speaker' => $base.'/speaker',
            'maps' => $base.'/districts',
            'bills' => $base.'/bills',
            'institutions' => $base.'/institution-acts',
            'committees' => $base.'/committees',
            'oversight' => $base.'/oversight',
            'referendums' => $base.'/referendums',
            'settings' => $base.'/settings',
            'rooms' => '/rooms/chamber/'.$id,
            // Lane place-links: the additional articles of the place and the chamber's standing rooms. Both pages are open to read.
            'articles' => $place && ($place->slug ?? '') !== '' ? '/jurisdictions/'.rawurlencode($place->slug).'/articles' : null,
            'standing_rooms' => '/rooms/institution/legislature/'.$id,
        ];
    }
}
