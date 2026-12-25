<?php

namespace App\Services\Assistant\Community;

use App\Services\RepresentativesResolver;
use App\Support\ReaderLanguage;

/**
 * W-0599 - "who represents me".
 *
 * The members come from RepresentativesResolver, the service behind the Representatives
 * tab of the person's record page. They are grouped by place and by chamber. A long
 * chamber is cut to a few names with the number of the rest.
 */
final class MyRepresentatives
{
    /** The address of the tab that shows the same list. */
    public const PAGE = '/civic/record?tab=representatives';

    /** The most places one answer names. */
    private const PLACE_CAP = 6;

    /** The most names one chamber line carries. */
    private const NAME_CAP = 5;

    public function __construct(private readonly PersonPlaces $places, private readonly RepresentativesResolver $resolver) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function answer(string $userId): array
    {
        $user = $this->places->person($userId);
        if ($user === null || $this->places->of($userId) === []) {
            return PersonPlaces::missing('representatives');
        }
        $resolved = $this->resolver->resolve($user);
        $rows = $resolved['members'];
        // Chambers where the person's district is not resolved: a count, never a roster.
        $unresolved = array_map(fn (array $c) => '- '.trans_choice('{1} :place: :count member, your district is not resolved. Page: :href|[2,*] :place: :count members, your district is not resolved. Page: :href', (int) $c['members'],
            ['place' => (string) ($c['jurisdiction']['name'] ?? __('A chamber above you')), 'count' => $c['members'], 'href' => $c['href']]), $resolved['chambers']);
        if ($rows === []) {
            $text = $unresolved === []
                ? __('No representative is seated for the places you live in yet. Page: :page', ['page' => self::PAGE])
                : __("Your district is not resolved in these chambers:\n:unresolved\nPage: :page", ['unresolved' => implode("\n", $unresolved), 'page' => self::PAGE]);

            return ['text' => $text, 'data' => ['chambers' => [], 'unresolved' => $resolved['chambers'], 'href' => self::PAGE]];
        }

        // The resolver gives the most local place first. The groups keep that order.
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['legislature_id'].'|'.($row['seat_type'] ?? 'a');
            $groups[$key] ??= ['legislature_id' => $row['legislature_id'], 'place' => (string) ($row['jurisdiction']['name'] ?? __('Your community')),
                'chamber' => ($row['seat_type'] ?? 'a') === 'b' ? 'B' : 'A', 'members' => []];
            $groups[$key]['members'][] = ['member_id' => $row['member_id'], 'name' => (string) ($row['name'] ?? __('A member')), 'is_speaker' => (bool) $row['is_speaker']];
        }

        $lines = [];
        $legislatures = [];
        $left = 0;
        foreach ($groups as $g) {
            $legislatures[$g['legislature_id']] = true;
            if (count($legislatures) > self::PLACE_CAP) {
                $left++;

                continue;
            }
            $names = array_map(fn (array $m) => $m['is_speaker'] ? __(':name (speaker)', ['name' => $m['name']]) : $m['name'], array_slice($g['members'], 0, self::NAME_CAP));
            $more = count($g['members']) - count($names);
            $facts = ['place' => $g['place'], 'chamber' => $g['chamber'], 'names' => ReaderLanguage::list($names), 'more' => $more];
            $lines[] = '- '.($more > 0 ? __(':place, chamber :chamber: :names and :more more.', $facts) : __(':place, chamber :chamber: :names.', $facts));
        }
        if ($left > 0) {
            $lines[] = __('The page lists the chambers of your other places.');
        }
        foreach (array_slice($unresolved, 0, self::PLACE_CAP) as $line) {
            $lines[] = $line;
        }

        return ['text' => __("Your representatives:\n:lines\nPage: :page", ['lines' => implode("\n", $lines), 'page' => self::PAGE]),
            'data' => ['chambers' => array_values($groups), 'unresolved' => $resolved['chambers'], 'href' => self::PAGE]];
    }
}
