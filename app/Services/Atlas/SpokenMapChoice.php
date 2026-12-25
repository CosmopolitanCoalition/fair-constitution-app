<?php

namespace App\Services\Atlas;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\Spoken\SpokenScript;
use App\Support\ReaderLanguage;

/**
 * W-1116: the map choice of a person as two assistant tools, spoken or typed. "How do I show on the
 * map", "Hide me on the map", "Count me on the map", "Show me on the map as my area with my name". A third one reads the map itself: "Who is on the map in Riverton".
 *
 * The words become plain values first (prepared). The approval card says in one sentence what the
 * map will show and who sees it, and the change runs only after a yes. MapChoices checks every rule
 * again. A closer square is picked by hand on the page, because it is a place on a picture. For this
 * box the operator can hear the choice and hide it by voice; the rest is on the page.
 */
class SpokenMapChoice
{
    public const READ = 'mpc_read';

    public const SET = 'mpc_set';

    public const WHO = 'mpc_who';

    /** The most names one spoken answer says. */
    private const NAMES = 8;

    public const PAGE = '/settings/map';

    public const MAP = '/atlas';

    /** Who a spoken choice can name. A person picks any other group on the page. */
    public const AUDIENCES = ['signed_in', 'household', 'linked', 'public'];

    public function __construct(private readonly MapChoices $choices) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function read(string $userId): array
    {
        $user = User::query()->find($userId);
        if ($user === null || ! $this->choices->ready()) {
            return ['text' => __('The map is not ready on this node yet.'), 'data' => []];
        }
        $said = [$this->words((array) $this->choices->state($user, 'person', $userId))];
        if ($user->is_operator ?? false) {
            $said[] = __('This box: :state', ['state' => $this->words((array) $this->choices->state($user, 'node', MapChoices::SELF))]);
        }

        return ['text' => implode(' ', $said), 'data' => ['href' => self::PAGE]];
    }

    /**
     * Who shows on the map, as this person sees it: how many of each kind, and the names that were
     * opened. The words may name a place of the map, and then only that area is told.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function who(string $userId, array $args): array
    {
        if (! $this->choices->ready()) {
            return ['text' => __('The map is not ready on this node yet.'), 'data' => []];
        }
        $entries = app(MapLayer::class)->read(MapViewer::person($userId), null, MapChoices::MAX_ENTRIES)['entries'];
        $asked = trim((string) ($args['place'] ?? ''));
        $words = ' '.CommandWords::norm($asked !== '' ? $asked : (string) ($args['text'] ?? '')).' ';
        $names = array_unique(array_filter(array_map(fn ($e) => $e['place']['name'] ?? null, $entries)));
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a)); // "New Riverton" before "Riverton"
        $place = null;
        foreach ($names as $name) {
            if (SpokenScript::holds($words, CommandWords::norm($name))) {
                $place = $name;
                break;
            }
        }
        if ($place !== null || $asked !== '') {
            $entries = array_values(array_filter($entries, fn ($e) => $place !== null && ($e['place']['name'] ?? null) === $place));
        }
        $data = ['page' => ['title' => __('Map'), 'link' => self::MAP]];
        if ($entries === []) {
            return ['text' => $asked !== '' ? __('Nobody shows on the map to you in :place.', ['place' => $asked]) : __('Nobody shows on the map to you now.'), 'data' => $data];
        }
        $count = array_count_values(array_column($entries, 'type'));
        $said = [$place === null
            ? __('On the map you can see this. People: :people. Organizations: :organizations. Boxes: :boxes.', ['people' => $count['person'] ?? 0, 'organizations' => $count['organization'] ?? 0, 'boxes' => $count['node'] ?? 0])
            : __('In :place you can see this. People: :people. Organizations: :organizations. Boxes: :boxes.', ['place' => $place, 'people' => $count['person'] ?? 0, 'organizations' => $count['organization'] ?? 0, 'boxes' => $count['node'] ?? 0])];
        $open = array_slice(array_values(array_unique(array_filter(array_column($entries, 'name')))), 0, self::NAMES);
        if ($open !== []) {
            $said[] = __('Names: :list.', ['list' => ReaderLanguage::list($open)]);
        }

        return ['text' => implode(' ', $said), 'data' => $data];
    }

    /**
     * The values of a change: whose, level, and for an area the place, the audience and the name.
     *
     * @return array<string, mixed>
     */
    public function prepared(string $userId, array $args): array
    {
        $whose = ($args['whose'] ?? '') === 'box' ? 'box' : 'me';
        $level = (string) ($args['level'] ?? '');
        $place = (string) ($args['place'] ?? '');
        $who = (string) ($args['who'] ?? '');
        $name = filter_var($args['with_name'] ?? false, FILTER_VALIDATE_BOOL);
        if (($text = (string) ($args['text'] ?? '')) !== '') {
            $lex = CommandWords::current();
            $words = CommandWords::norm($text);
            $whose = $lex->holds('map_box', $words) ? 'box' : 'me';
            $level = (string) $lex->heldValue('map_levels', $words);
            $who = (string) $lex->heldValue('map_readers', $words);
            $name = $lex->holds('map_named', $words);
            $place = $text;
        }
        $level = in_array($level, MapChoices::LEVELS, true) ? $level : '';
        if ($whose === 'box' || $level !== 'area') {
            return ['whose' => $whose, 'level' => $level];
        }
        $uses = $this->placeNamed($userId, $place);

        return ['whose' => 'me', 'level' => 'area', 'place' => $uses['name'] ?? '', 'who' => in_array($who, self::AUDIENCES, true) ? $who : 'signed_in', 'with_name' => $name];
    }

    /** Why the change cannot start, in words, or null. Asked before the card. */
    public function missing(string $userId, array $args): ?string
    {
        $a = $this->prepared($userId, $args);
        $user = User::query()->find($userId);

        return match (true) {
            $user === null || ! $this->choices->ready() => __('The map is not ready on this node yet.'),
            $a['level'] === '' => __('Say how to show you on the map: hidden, counted without a name, or as an area.'),
            $a['whose'] === 'box' && ! ($user->is_operator ?? false) => __('Only the operator of this node can change this.'),
            $a['whose'] === 'box' && $a['level'] !== 'hidden' => __('Open the Map settings to show this box on the map. There you choose its place and see the shape first.'),
            $a['level'] === 'square' => __('Open the Map settings to pick a closer square. You tap it on a map there.'),
            default => $this->refusal($user, $a),
        };
    }

    /** The one sentence of the card: what the map shows after a yes. */
    public function sentence(string $userId, array $args): string
    {
        $a = $this->prepared($userId, $args);
        if ($a['whose'] === 'box') {
            return __('This box is hidden on the map.');
        }

        return match ($a['level']) {
            'hidden' => __('You are hidden on the map. Nobody sees you there.'),
            'counted' => __('You are counted on the map without a name.'),
            default => trim(__($a['with_name'] ? 'The map shows you as the area :place, with your name.' : 'The map shows you as the area :place, without your name.', ['place' => $a['place']])
                .' '.self::reader($a['who'])),
        };
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, array $args): array
    {
        if (($no = $this->missing($userId, $args)) !== null) {
            return ['text' => $no, 'data' => ['page' => ['title' => __('Map'), 'link' => self::PAGE]]];
        }
        $a = $this->prepared($userId, $args);
        $user = User::query()->findOrFail($userId);
        $why = match (true) {
            $a['whose'] === 'box' => $this->choices->hide($user, 'node', MapChoices::SELF),
            $a['level'] === 'hidden' => $this->choices->hide($user, 'person', $userId),
            default => $this->choices->choose($user, 'person', $userId, $this->values($userId, $a)),
        };

        return ['text' => $why ?? $this->sentence($userId, $a), 'data' => ['href' => self::PAGE]];
    }

    /** The rules of a save, asked before the card, so the card never promises what is refused. */
    private function refusal(User $user, array $a): ?string
    {
        if ($a['whose'] === 'box' || $a['level'] === 'hidden') {
            return null;
        }
        $answer = $this->choices->preview($user, 'person', (string) $user->id, $this->values((string) $user->id, $a));

        return is_string($answer) ? $answer : null;
    }

    /** @return array<string, mixed> */
    private function values(string $userId, array $a): array
    {
        if ($a['level'] !== 'area') {
            return ['level' => $a['level']];
        }
        $homes = $a['who'] === 'household' ? array_keys($this->choices->groupsFor($userId, 'household')) : [];

        return ['level' => 'area', 'place_id' => $this->placeNamed($userId, (string) $a['place'])['id'] ?? null, 'audience' => $a['who'],
            // One household needs no name. With more than one the person picks it on the page.
            'audience_ref' => count($homes) === 1 ? (string) $homes[0] : null,
            'fields' => $a['with_name'] ? ['name'] : [], 'confirm_public' => true];
    }

    /** The place the words name, or the smallest one that may show. @return array{id: string, name: string}|null */
    private function placeNamed(string $userId, string $words): ?array
    {
        $words = ' '.CommandWords::norm($words).' ';
        $first = null;
        foreach ($this->choices->choices('person', $userId) as $p) {
            if ($p['uses'] === null) {
                continue;
            }
            $first ??= $p['uses'];
            if (SpokenScript::holds($words, CommandWords::norm($p['name']))) {
                return $p['uses'];
            }
        }

        return $first;
    }

    private function words(array $s): string
    {
        $reader = ($s['audience'] ?? null) !== null ? ' '.self::reader((string) $s['audience']) : '';

        return match (true) {
            (bool) ($s['held'] ?? false) => __('Hidden on the map, because the home place changed. Choose again to show.'),
            (bool) ($s['legacy'] ?? false) => __('One point in a large square, with the name. Everybody sees it.'),
            ($s['level'] ?? '') === 'counted' => __('Counted on the map without a name.'),
            ($s['level'] ?? '') === 'area' => __('Shown on the map as the area :place.', ['place' => $s['place']['name'] ?? '']).$reader,
            ($s['level'] ?? '') === 'square' => trans_choice('{1} Shown on the map as a square of :km kilometre.|[2,*] Shown on the map as a square of :km kilometres.', (int) ($s['square']['km'] ?? 2), ['km' => $s['square']['km'] ?? '']).$reader,
            default => __('Hidden on the map. Nobody sees it.'),
        };
    }

    private static function reader(string $audience): string
    {
        return match ($audience) {
            'public' => __('Anybody on the internet can see and copy this.'),
            'linked' => __('People signed in on this box and the linked boxes see this.'),
            'signed_in' => __('People signed in on this box see this.'),
            'household' => __('Your household sees this.'),
            'organization' => __('The members of one organization see this.'),
            'circle' => __('One of your circles sees this.'),
            default => '',
        };
    }
}
