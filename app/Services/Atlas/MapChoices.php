<?php

namespace App\Services\Atlas;

use App\Models\User;
use App\Services\Account\AccountPictures;
use App\Services\Credentials\AssetOwners;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\Node\NodeKits;
use App\Services\Node\ReachDocument;
use App\Services\Node\SelfAddress;
use App\Services\ProfileCard\ProfileCard;
use App\Support\NodeCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1116: the one owner of the map choices and of their privacy rules.
 *
 * A person, an organization and this node each choose one level:
 *
 *   hidden    nobody sees them. Everybody starts here.
 *   counted   a person stands in the nameless count of an area (AtlasPeople). People only.
 *   area      the shape of a place that holds at least AREA_FLOOR people.
 *   square    a square of the world grid, at least MapSquare::MIN_KM wide, with room for about
 *             SQUARE_FLOOR people at the average density of the place.
 *
 * The rules, all checked here and nowhere else:
 *
 *   - A person picks from the places of their own confirmed residence. An organization picks its own
 *     place or a larger one that holds it. The operator picks any place for the node, by name.
 *   - A place with fewer people than the floor, or with an unknown number, is too small. The next
 *     larger place is used.
 *   - A child of a household is hidden or counted. A named entry is not offered and not shown.
 *   - After a move of the home the entry is hidden until the owner chooses again (MapChoiceMove).
 *   - Every read goes through entry() or layer(). A reader outside the audience gets the same answer
 *     as for somebody who never chose: nothing.
 *
 * No position goes in and none comes out: a square arrives as three whole numbers (MapSquare).
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class MapChoices
{
    public const TABLE = MapChoiceMove::TABLE;

    public const SELF = AtlasPoints::SELF;

    public const TYPES = ['person', 'organization', 'node'];

    public const LEVELS = ['hidden', 'counted', 'area', 'square'];

    /** The fewest people a shown place holds. */
    public const AREA_FLOOR = 5000;

    /** The fewest people a square is made for, and the fewest a place holds that a square is measured by. */
    public const SQUARE_FLOOR = 500;

    public const AUDIENCES = [
        'person' => ['household', 'organization', 'circle', 'signed_in', 'linked', 'public'],
        'organization' => ['organization', 'signed_in', 'linked', 'public'],
        'node' => ['signed_in', 'linked', 'public'],
    ];

    /** What an entry can show. Nothing shows until it is ticked. */
    public const FIELDS = [
        'person' => ['name', 'picture', 'card', 'languages', 'note'],
        'organization' => ['name', 'kind', 'card', 'note'],
        'node' => ['name', 'kind', 'community', 'services', 'address', 'note'],
    ];

    public const NOTE_LENGTH = 160;

    /** The page asks for a look at the choice after this many months. */
    public const REVIEW_MONTHS = 12;

    /** The most entries one read of the map takes. */
    public const MAX_ENTRIES = 2000;

    /** @var array<string, array<string, string>> the groups that one read asked about, so a long list asks once for each person */
    private array $asked = [];

    public function __construct(
        private readonly PlaceFacts $places,
        private readonly AtlasPeople $people,
        private readonly AtlasPoints $points,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Who may choose ───────────────────────────────────────────────────────────────────────

    /** May this person choose for the subject? */
    public function mayChoose(User $by, string $type, string $id): bool
    {
        return match ($type) {
            'person' => $id === (string) $by->id,
            'organization' => Str::isUuid($id) && app(AssetOwners::class)->manages($by, 'organization', $id),
            'node' => $id === self::SELF && (bool) ($by->is_operator ?? false),
            default => false,
        };
    }

    // ── The state of one choice, for its owner ───────────────────────────────────────────────

    /**
     * What the settings page and the assistant read about one choice. Only its owner gets it.
     *
     * @return array<string, mixed>|null null when the person may not choose for the subject
     */
    public function state(User $by, string $type, string $id): ?array
    {
        if (! $this->mayChoose($by, $type, $id)) {
            return null;
        }
        $row = $this->row($type, $id);
        $child = $type === 'person' && $this->children([$id]) !== [];
        if ($child && $row !== null && in_array($row->level, ['area', 'square'], true)) {
            $row = null; // chosen before the household said "child": nobody sees it, so it is not told as shown
        }
        $held = $row !== null && $this->held($row);
        $legacy = false;
        $level = $row === null ? 'hidden' : (string) $row->level;
        if ($type === 'person' && ($row === null || $level === 'hidden') && $this->people->isOn($id)) {
            $level = 'counted';
        }
        if ($type !== 'person' && $this->points->isListed($type, $id)) {
            $legacy = true; // the older switch: one point at a coarse grid
        }
        $place = $row?->place_id === null ? null : ($this->places->places([(string) $row->place_id])[(string) $row->place_id] ?? null);
        $square = $row === null ? null : MapSquare::of($row->square_km, $row->square_row, $row->square_col);

        return [
            'type' => $type,
            'id' => $id,
            'level' => $level,
            'held' => $held,
            'legacy' => $legacy,
            'child' => $child,
            'place' => $place === null ? null : ['id' => $place['id'], 'name' => $place['name']],
            'square' => $level === 'square' ? $square?->shape() : null,
            'audience' => $row?->audience,
            'audience_ref' => $row?->audience_ref,
            'fields' => $row === null ? [] : self::fieldsOf($type, $row->fields),
            'note' => (string) ($row?->note ?? ''),
            'review_at' => $row?->review_at === null ? null : (string) \Illuminate\Support\Carbon::parse($row->review_at)->toDateString(),
            'review_due' => $row?->review_at !== null && in_array($level, ['area', 'square'], true) && \Illuminate\Support\Carbon::parse($row->review_at)->isPast(),
            'levels' => $child ? ['hidden', 'counted'] : ($type === 'person' ? self::LEVELS : ['hidden', 'area', 'square']),
            'audiences' => self::AUDIENCES[$type],
            'all_fields' => self::FIELDS[$type],
            'places' => $child ? [] : $this->choices($type, $id),
        ];
    }

    /**
     * The places the owner picks an area from, the smallest first. `uses` is the place that is shown:
     * the place itself, or the next larger one when it holds too few people. The node has no list,
     * its operator searches a place by name.
     *
     * @return list<array{id: string, name: string, uses: array{id: string, name: string}|null}>
     */
    public function choices(string $type, string $id): array
    {
        $chain = $this->chainOf($type, $id, null);
        $out = [];
        foreach ($chain as $i => $place) {
            $uses = self::firstLargeEnough(array_slice($chain, $i));
            $out[] = ['id' => $place['id'], 'name' => $place['name'], 'uses' => $uses === null ? null : ['id' => $uses['id'], 'name' => $uses['name']]];
        }

        return $out;
    }

    /** The groups of one kind a person can show to. @return array<string, string> id => name */
    public function groupsFor(string $userId, string $audience): array
    {
        return match ($audience) {
            'household' => $this->scopes()->households($userId, true),
            'organization' => $this->scopes()->organizations($userId),
            'circle' => Schema::hasTable('feed_circles')
                ? DB::table('feed_circles')->where('owner_id', $userId)->whereNull('deleted_at')->orderBy('name')->limit(50)->pluck('name', 'id')->all() : [],
            default => [],
        };
    }

    // ── A choice before it is saved ──────────────────────────────────────────────────────────

    /**
     * The square the rules make of a tapped one. The answer names the size and the shape.
     *
     * @return array<string, mixed>|string the shape, or one plain sentence
     */
    public function square(User $by, string $type, string $id, array $in): array|string
    {
        if (! $this->mayChoose($by, $type, $id)) {
            return self::refusal($type);
        }
        if ($type === 'person' && $this->children([$id]) !== []) {
            return self::childText();
        }
        $base = $this->squareBase($type, $id, $in['place_id'] ?? null);
        if (is_string($base)) {
            return $base;
        }
        $asked = MapSquare::of($in['square']['km'] ?? null, $in['square']['row'] ?? null, $in['square']['col'] ?? null);
        if ($asked === null) {
            // Nothing tapped yet: the square over the public middle of the place.
            $middle = $this->places->middle($base['id']);
            if ($middle === null) {
                return __('This place has no point on the map. Show your area.');
            }
            $asked = MapSquare::at($middle[0], $middle[1], $base['km']);
        } else {
            $asked = $asked->widened($base['km']);
            if (! $this->places->touches($base['id'], $asked)) {
                return __('That square is outside :place. Pick a square inside it.', ['place' => $base['name']]);
            }
        }

        return $asked->shape() + ['least_km' => $base['km'], 'place' => ['id' => $base['id'], 'name' => $base['name']]];
    }

    /**
     * What each kind of reader would see of a choice that is not saved yet.
     *
     * @return array<string, mixed>|string
     */
    public function preview(User $by, string $type, string $id, array $in): array|string
    {
        $values = $this->checked($by, $type, $id, ['confirm_public' => true] + $in);
        if (is_string($values)) {
            return $values;
        }
        $row = (object) ($values + ['id' => (string) Str::uuid(), 'subject_type' => $type, 'subject_id' => $id, 'held_at' => null, 'revision' => 1]);
        $open = in_array($values['level'], ['area', 'square'], true);
        $show = fn (bool $sees, MapViewer $as) => $open && $sees ? $this->shape([$row], $as)[0] ?? null : null;
        $audience = (string) $values['audience'];

        return [
            'level' => $values['level'],
            'stranger' => $show($audience === 'public', MapViewer::stranger()),
            'signed_in' => $show(in_array($audience, ['public', 'linked', 'signed_in'], true), MapViewer::person((string) Str::uuid())),
            'linked' => $show(in_array($audience, ['public', 'linked'], true), MapViewer::box('preview')),
            'chosen' => $show($open, MapViewer::person((string) Str::uuid())),
        ];
    }

    // ── Changes ──────────────────────────────────────────────────────────────────────────────

    /** Save a choice. */
    public function choose(User $by, string $type, string $id, array $in): ?string
    {
        $values = $this->checked($by, $type, $id, $in);
        if (is_string($values)) {
            return $values;
        }
        if ($type === 'person') {
            if ($values['level'] === 'counted') {
                // A new count follows the home of today, so an older one is taken back first.
                $row = $this->row($type, $id);
                if ($row !== null && $this->held($row)) {
                    $this->people->optOut($id);
                }
                $problem = $this->people->optIn($id);
            } else {
                $problem = $this->people->optOut($id);
            }
            if ($problem !== null) {
                return $problem;
            }
        }
        $this->write($type, $id, $values, (string) $by->id);
        if ($type !== 'person') {
            // The older point of this subject goes: an area or a square is the whole of what shows.
            $this->points->drop($type, $id);
        }

        return null;
    }

    /** Hide the subject. It works for every level and for the older switches too. */
    public function hide(User $by, string $type, string $id): ?string
    {
        if (! $this->mayChoose($by, $type, $id)) {
            return self::refusal($type);
        }
        $this->quiet($type, $id, (string) $by->id);
        if ($type === 'person') {
            $this->people->optOut($id);
        } else {
            $this->points->drop($type, $id);
        }

        return null;
    }

    /** The older switch of an organization or the node was used: the newer entry of it is hidden, so the two never show together. */
    public function quiet(string $type, string $id, ?string $by = null): void
    {
        if (! $this->ready() || $this->row($type, $id) === null) {
            return;
        }
        $this->write($type, $id, self::blank('hidden'), $by);
    }

    /** The account of a person is closed: nothing of the person stays on the map. */
    public function accountClosed(string $userId): void
    {
        $this->quiet('person', $userId);
        $this->people->optOut($userId);
    }

    // ── What a reader sees ───────────────────────────────────────────────────────────────────

    /**
     * One entry as this reader sees it, or null. Null says nothing about the reason: an unknown
     * subject, a hidden one and one kept from this reader give the same answer.
     *
     * @return array<string, mixed>|null
     */
    public function entry(MapViewer $viewer, string $type, string $id): ?array
    {
        $row = in_array($type, self::TYPES, true) ? $this->row($type, $id) : null;

        return $row === null ? null : ($this->read($viewer, [$row])[0] ?? null);
    }

    /**
     * Every entry this reader sees, the newest choice first.
     *
     * @return list<array<string, mixed>>
     */
    public function layer(MapViewer $viewer, int $limit = self::MAX_ENTRIES, ?MapView $view = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        $q = DB::table(self::TABLE)->whereIn('level', ['area', 'square'])->whereNull('held_at');
        if ($viewer->kind === 'person') {
            $refs = $this->groupsOf((string) $viewer->id);
            $q->where(fn ($w) => $w->whereIn('audience', ['signed_in', 'linked', 'public'])
                ->orWhere(fn ($own) => $own->where('subject_type', 'person')->where('subject_id', (string) $viewer->id))
                ->when($refs !== [], fn ($g) => $g->orWhereIn('audience_ref', $refs)));
        } else {
            $q->whereIn('audience', $viewer->kind === 'box' ? ['linked', 'public'] : ['public']);
        }
        $view?->narrow($q);

        return $this->read($viewer, $q->orderByDesc('updated_at')->limit(max(1, min(self::MAX_ENTRIES, $limit)))->get()->all());
    }

    /**
     * The entries a linked box may keep, in the order of their ids: `after` for one page of them, or
     * `ids` for these only. Each one names its audience, linked or public, so the other box shows a
     * linked one to its signed-in people only. MapExchange carries them.
     *
     * @param  list<string>|null  $ids
     * @return array{entries: array<string, array<string, mixed>>, last: ?string}
     */
    public function forBoxes(?array $ids = null, ?string $after = null, int $limit = 200): array
    {
        if (! $this->ready() || $ids === []) {
            return ['entries' => [], 'last' => null];
        }
        $rows = DB::table(self::TABLE)->whereIn('level', ['area', 'square'])->whereNull('held_at')->whereIn('audience', ['linked', 'public'])
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->when($after !== null, fn ($q) => $q->where('id', '>', $after))
            ->orderBy('id')->limit(max(1, min(500, $limit)))->get()->all();
        $audience = array_column($rows, 'audience', 'id');
        $out = [];
        foreach ($this->read(MapViewer::box('any'), $rows) as $entry) {
            $out[$entry['id']] = $entry + ['audience' => (string) $audience[$entry['id']]];
        }

        return ['entries' => $out, 'last' => $rows === [] ? null : (string) end($rows)->id];
    }

    // ── The rules of a save ──────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|string the values of the row, or one plain sentence */
    private function checked(User $by, string $type, string $id, array $in): array|string
    {
        if (! $this->ready()) {
            return __('The map is not ready on this node yet.');
        }
        if (! $this->mayChoose($by, $type, $id)) {
            return self::refusal($type);
        }
        $level = (string) ($in['level'] ?? '');
        if (! in_array($level, self::LEVELS, true) || ($level === 'counted' && $type !== 'person')) {
            return __('Choose one of the ways to show on the map.');
        }
        $child = $type === 'person' && $this->children([$id]) !== [];
        if ($child && ! in_array($level, ['hidden', 'counted'], true)) {
            return self::childText();
        }
        $values = self::blank($level);
        if ($level === 'hidden') {
            return $values;
        }
        $values['residence_mark'] = $this->marks($type, [$id])[$id] ?? null;
        if ($type === 'person' && $values['residence_mark'] === null) {
            return __('Confirm where you live first. The map uses your home place to find your area.');
        }
        if ($level === 'counted') {
            return $values;
        }

        if ($level === 'area') {
            $place = $this->areaPlace($type, $id, (string) ($in['place_id'] ?? ''));
            if (is_string($place)) {
                return $place;
            }
            $values['place_id'] = $place['id'];
            $edges = $this->places->bounds([$place['id']])[$place['id']] ?? [];
        } else {
            if (MapSquare::of($in['square']['km'] ?? null, $in['square']['row'] ?? null, $in['square']['col'] ?? null) === null) {
                return __('Pick a square on the map first.');
            }
            $square = $this->square($by, $type, $id, $in);
            if (is_string($square)) {
                return $square;
            }
            $values['square_km'] = $square['km'];
            $values['square_row'] = $square['row'];
            $values['square_col'] = $square['col'];
            // The operator named this place for the node. The place of a person is not written here.
            $values['place_id'] = $type === 'node' ? $square['place']['id'] : null;
            $edges = $square['bounds'];
        }
        $values = $edges + $values;

        $audience = (string) ($in['audience'] ?? '');
        if (! in_array($audience, self::AUDIENCES[$type], true)) {
            return __('Choose who can see this.');
        }
        $ref = null;
        if (in_array($audience, ['household', 'organization', 'circle'], true)) {
            $ref = $type === 'organization' ? $id : (string) ($in['audience_ref'] ?? '');
            if ($type === 'person' && ! $this->mayOpenTo($id, $audience, $ref)) {
                return __('Choose a group you belong to.');
            }
        }
        if ($type === 'person' && $audience === 'public' && empty($in['confirm_public'])) {
            return __('Say that you understand first: anybody on the internet can see and copy what is public.');
        }
        $values['audience'] = $audience;
        $values['audience_ref'] = $ref;
        $values['fields'] = array_values(array_intersect(self::FIELDS[$type], array_map('strval', (array) ($in['fields'] ?? []))));
        $note = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($in['note'] ?? '')));
        if (mb_strlen($note) > self::NOTE_LENGTH) {
            return trans_choice('{1} Keep the note under :count character.|[2,*] Keep the note under :count characters.', self::NOTE_LENGTH + 1, ['count' => self::NOTE_LENGTH + 1]);
        }
        $values['note'] = $note === '' ? null : $note;
        $values['review_at'] = now()->addMonths(self::REVIEW_MONTHS);

        return $values;
    }

    /** @return array{id: string, name: string}|string */
    private function areaPlace(string $type, string $id, string $placeId): array|string
    {
        if (! Str::isUuid($placeId)) {
            return __('Choose a place first.');
        }
        $chain = $this->chainOf($type, $id, $placeId);
        $from = array_search($placeId, array_column($chain, 'id'), true);
        if ($from === false) {
            return $type === 'person'
                ? __('Choose one of the places of your confirmed home.')
                : __('Choose the place of the organization, or a larger place that holds it.');
        }

        return self::firstLargeEnough(array_slice($chain, $from))
            ?? __('No place here holds enough people to show an area. You can be counted without a name, or stay hidden.');
    }

    /**
     * The place a square is measured by, and the smallest size the rules allow there: the size
     * doubles until the average density gives room for SQUARE_FLOOR people.
     *
     * @return array{id: string, name: string, km: int}|string
     */
    private function squareBase(string $type, string $id, mixed $placeId): array|string
    {
        if ($type === 'node' && ! Str::isUuid((string) $placeId)) {
            return __('Choose a place first.');
        }
        foreach ($this->chainOf($type, $id, $type === 'node' ? (string) $placeId : null) as $place) {
            if (($place['population'] ?? 0) < self::SQUARE_FLOOR) {
                continue; // too few people, or an unknown number: the next larger place is used
            }
            $area = $this->places->areaKm2($place['id']);
            if ($area === null) {
                continue;
            }
            foreach (MapSquare::sizes() as $km) {
                if ($place['population'] / $area * min($km * $km, $area) >= self::SQUARE_FLOOR) {
                    return ['id' => $place['id'], 'name' => $place['name'], 'km' => $km];
                }
            }

            return __('Too few people live around :place for a square. Show your area.', ['place' => $place['name']]);
        }

        return $type === 'person' && $this->places->chain($id) === []
            ? __('Confirm where you live first. The map uses your home place to find your area.')
            : __('The size of this place is not known, so a square is not offered. Show your area.');
    }

    /**
     * The places a subject may use, the smallest first.
     *
     * @return list<array{id: string, name: string, parent_id: ?string, population: ?int}>
     */
    private function chainOf(string $type, string $id, ?string $placeId): array
    {
        if ($type === 'person') {
            $ids = $this->places->chain($id);
            if ($placeId !== null) {
                // Up from the named place, and only through places of the person's own residence.
                return array_values(array_filter($this->places->upward($placeId), fn ($p) => in_array($p['id'], $ids, true)));
            }
            $known = $this->places->places($ids);

            return array_values(array_filter(array_map(fn ($i) => $known[$i] ?? null, $ids)));
        }
        if ($type === 'organization') {
            $home = $this->organizationHomes([$id])[$id] ?? null;

            return $home === null ? [] : $this->places->upward($home);
        }

        return $placeId === null ? [] : $this->places->upward($placeId);
    }

    /** @param list<array{id: string, name: string, population: ?int}> $chain */
    private static function firstLargeEnough(array $chain): ?array
    {
        foreach ($chain as $place) {
            if (($place['population'] ?? 0) >= self::AREA_FLOOR) {
                return $place;
            }
        }

        return null;
    }

    private function mayOpenTo(string $uid, string $audience, string $ref): bool
    {
        return match ($audience) {
            'household' => array_key_exists($ref, $this->scopes()->households($uid, true)),
            'organization' => array_key_exists($ref, $this->scopes()->organizations($uid)),
            'circle' => Str::isUuid($ref) && Schema::hasTable('feed_circles')
                && DB::table('feed_circles')->where('id', $ref)->where('owner_id', $uid)->whereNull('deleted_at')->exists(),
            default => false,
        };
    }

    // ── The rules of a read ──────────────────────────────────────────────────────────────────

    /**
     * The entries of these rows this reader sees. The rules are asked again at each read: the
     * audience, the home, the household role and the size of the place can change after a save.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function read(MapViewer $viewer, array $rows): array
    {
        $this->asked = [];
        $rows = array_values(array_filter($rows, fn ($r) => in_array($r->level, ['area', 'square'], true) && $r->held_at === null && $this->sees($viewer, $r)));
        $of = fn (string $type) => array_values(array_map(fn ($r) => (string) $r->subject_id, array_filter($rows, fn ($r) => $r->subject_type === $type)));
        $marks = ['person' => $this->marks('person', $of('person')), 'organization' => $this->marks('organization', $of('organization'))];
        $children = array_flip($this->children($of('person')));
        $rows = array_filter($rows, fn ($r) => $r->subject_type === 'node'
            || (! isset($children[(string) $r->subject_id]) && self::sameHome($r, $marks[$r->subject_type][(string) $r->subject_id] ?? null)));

        return $this->shape(array_values($rows), $viewer);
    }

    private function sees(MapViewer $viewer, object $row): bool
    {
        if ($viewer->kind === 'person' && $row->subject_type === 'person' && (string) $row->subject_id === $viewer->id) {
            return true;
        }
        $ref = (string) ($row->audience_ref ?? '');

        return match ((string) $row->audience) {
            'public' => true,
            'linked' => $viewer->kind !== 'stranger',
            'signed_in' => $viewer->kind === 'person',
            // The owner has to be in the group still, and so has the reader.
            'household' => $viewer->kind === 'person' && array_key_exists($ref, $this->inGroups('households', (string) $viewer->id))
                && array_key_exists($ref, $this->inGroups('households', (string) $row->subject_id, true)),
            'organization' => $viewer->kind === 'person' && array_key_exists($ref, $this->inGroups('organizations', (string) $viewer->id))
                && ($row->subject_type === 'organization' || array_key_exists($ref, $this->inGroups('organizations', (string) $row->subject_id))),
            'circle' => $viewer->kind === 'person' && array_key_exists($ref, $this->inGroups('circles', (string) $viewer->id))
                && $this->mayOpenTo((string) $row->subject_id, 'circle', $ref),
            default => false,
        };
    }

    /**
     * Rows as entries. An entry names its own row and what was ticked, never the person behind it
     * when the name, the picture and the card are not ticked.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function shape(array $rows, MapViewer $viewer): array
    {
        $of = fn (string $type) => array_values(array_map(fn ($r) => (string) $r->subject_id, array_filter($rows, fn ($r) => $r->subject_type === $type)));
        $users = $of('person') === [] ? collect() : User::query()->whereIn('id', $of('person'))->get()->keyBy(fn ($u) => (string) $u->id);
        $orgs = $of('organization') === [] ? collect() : DB::table('organizations')->whereIn('id', $of('organization'))->whereNull('deleted_at')->get()->keyBy(fn ($o) => (string) $o->id);
        $pictures = $viewer->kind === 'person' && $of('person') !== [] ? app(AccountPictures::class)->urls($of('person')) : [];
        $places = $this->places->places(array_map(fn ($r) => (string) $r->place_id, array_filter($rows, fn ($r) => $r->level === 'area' && $r->place_id !== null)));

        $out = [];
        foreach ($rows as $r) {
            $id = (string) $r->subject_id;
            $entry = ['id' => (string) $r->id, 'type' => (string) $r->subject_type, 'level' => (string) $r->level];
            if ($r->level === 'area') {
                $place = $places[(string) $r->place_id] ?? null;
                if ($place === null || ($place['population'] ?? 0) < self::AREA_FLOOR) {
                    continue;
                }
                $entry['place'] = ['id' => $place['id'], 'name' => $place['name']];
            } else {
                $square = MapSquare::of($r->square_km, $r->square_row, $r->square_col);
                if ($square === null) {
                    continue;
                }
                $entry['square'] = $square->shape();
            }
            $facts = match ((string) $r->subject_type) {
                'person' => ($u = $users->get($id)) === null ? null : [
                    'name' => ProfileCard::publicName($u),
                    'picture' => $pictures[$id] ?? null,
                    'card' => ProfileCard::cardUrl($id),
                    'languages' => array_values(array_filter((array) ($u->languages ?? []), 'is_string')) ?: (filled($u->locale ?? null) ? [(string) $u->locale] : null),
                ],
                'organization' => ($o = $orgs->get($id)) === null ? null : [
                    'name' => (string) $o->name, 'kind' => $o->type ?? null, 'card' => url('/organizations/'.$id),
                ],
                default => $this->nodeFacts(),
            };
            if ($facts === null) {
                continue;
            }
            $facts['note'] = $r->note ?? null;
            foreach (self::fieldsOf((string) $r->subject_type, $r->fields) as $field) {
                if (filled($facts[$field] ?? null)) {
                    $entry[$field] = $facts[$field];
                }
            }
            $out[] = $entry;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function nodeFacts(): array
    {
        $reach = app(ReachDocument::class);
        try {
            $name = DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name');
        } catch (\Throwable) {
            $name = null;
        }
        $kits = rescue(fn () => app(NodeKits::class)->state()['hosted'], [], false);
        // An open service is a store that is public by design and that this node serves.
        $open = array_column(array_filter(NodeCatalog::datastores(), fn ($s) => $s['audience'] === 'public'), 'name', 'id');
        $served = rescue(fn () => $reach->datastores(), [], false);

        return [
            'name' => $name ?: $reach->treeName(),
            'kind' => array_values(array_intersect(['household', 'organization', 'community'], $kits)) ?: ['individual'],
            'community' => $reach->treeName(),
            'services' => array_values(array_map(fn ($s) => (string) $open[$s], array_filter($served, fn ($s) => isset($open[$s])))),
            'address' => SelfAddress::url(),
        ];
    }

    // ── Small reads ──────────────────────────────────────────────────────────────────────────

    /** @return list<string> the ids of the groups that hold this reader */
    private function groupsOf(string $uid): array
    {
        return array_values(array_map('strval', array_merge(
            array_keys($this->scopes()->households($uid)), array_keys($this->scopes()->organizations($uid)), $this->circlesOf($uid))));
    }

    /** @return array<string, string> the groups of a person, asked once in one read */
    private function inGroups(string $kind, string $uid, bool $writable = false): array
    {
        return $this->asked[$kind.($writable ? ':w:' : ':').$uid] ??= match ($kind) {
            'households' => $this->scopes()->households($uid, $writable),
            'organizations' => $this->scopes()->organizations($uid),
            default => array_fill_keys($this->circlesOf($uid), ''),
        };
    }

    /** @return list<string> */
    private function circlesOf(string $uid): array
    {
        if (! Schema::hasTable('feed_circles') || ! Schema::hasTable('feed_circle_members')) {
            return [];
        }

        return DB::table('feed_circle_members')->where('user_id', $uid)->limit(200)->pluck('circle_id')->map(fn ($v) => (string) $v)->all();
    }

    /**
     * Which of these people are a child in a household.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    private function children(array $userIds): array
    {
        if ($userIds === [] || ! Schema::hasTable('household_members')) {
            return [];
        }
        $minor = Schema::hasColumn('household_members', 'is_minor');

        return DB::table('household_members')->whereIn('user_id', $userIds)->where('status', 'active')
            ->where(fn ($q) => $q->where('role', 'child')->when($minor, fn ($m) => $m->orWhere('is_minor', true)))
            ->distinct()->pluck('user_id')->map(fn ($v) => (string) $v)->all();
    }

    /**
     * The keyed hash of the home of each of these subjects. It says "the same home" or "another
     * home" and nothing more.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function marks(string $type, array $ids): array
    {
        $homes = match ($type) {
            'person' => array_map(fn ($chain) => $chain[0], array_filter($this->places->chains($ids))),
            'organization' => $this->organizationHomes($ids),
            default => [],
        };

        return array_map(fn ($place) => hash_hmac('sha256', 'map-choice:'.$place, (string) config('app.key')), $homes);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function organizationHomes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('organizations')->whereIn('id', $ids)->whereNull('deleted_at')->whereNotNull('jurisdiction_id')
            ->pluck('jurisdiction_id', 'id')->map(fn ($v) => (string) $v)->all();
    }

    private function held(object $row): bool
    {
        if (! in_array($row->level, ['counted', 'area', 'square'], true)) {
            return false;
        }

        return $row->held_at !== null
            || ($row->subject_type !== 'node' && ! self::sameHome($row, $this->marks((string) $row->subject_type, [(string) $row->subject_id])[(string) $row->subject_id] ?? null));
    }

    private static function sameHome(object $row, ?string $mark): bool
    {
        return $mark !== null && $row->residence_mark !== null && hash_equals((string) $row->residence_mark, $mark);
    }

    private function row(string $type, string $id): ?object
    {
        return $this->ready() ? DB::table(self::TABLE)->where('subject_type', $type)->where('subject_id', $id)->first() : null;
    }

    /** @return array<string, mixed> the values of a level with nothing else chosen */
    private static function blank(string $level): array
    {
        return ['level' => $level, 'place_id' => null, 'square_km' => null, 'square_row' => null, 'square_col' => null, 'residence_mark' => null,
            'south' => null, 'west' => null, 'north' => null, 'east' => null,
            'audience' => null, 'audience_ref' => null, 'fields' => [], 'note' => null, 'review_at' => null];
    }

    private function write(string $type, string $id, array $values, ?string $by): void
    {
        $now = now();
        $values = ['fields' => json_encode(array_values($values['fields'])), 'held_at' => null, 'chosen_by' => $by, 'updated_at' => $now] + $values;
        $row = $this->row($type, $id);
        // A person gets a new id with each save. Somebody who kept the name of an older entry cannot find
        // the same person again under an entry with no name, or at a new home.
        $rowId = $row === null || $type === 'person' ? (string) Str::uuid() : (string) $row->id;
        if ($row === null) {
            DB::table(self::TABLE)->insert($values + ['id' => $rowId, 'subject_type' => $type, 'subject_id' => $id,
                'user_id' => $type === 'person' ? $id : null, 'revision' => 1, 'created_at' => $now]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update($values + ['id' => $rowId, 'revision' => (int) $row->revision + 1]);
        }
        if ($type === 'node') {
            app(ReachDocument::class)->forgetEnvelope();
        }
        // The linked boxes hear of it at once: a new entry, or that this one is gone.
        app(MapExchange::class)->changed(array_values(array_unique(array_filter([$row?->id, $rowId]))));
    }

    /** @return list<string> */
    private static function fieldsOf(string $type, mixed $kept): array
    {
        $list = is_string($kept) ? json_decode($kept, true) : $kept;

        return array_values(array_intersect(self::FIELDS[$type] ?? [], is_array($list) ? $list : []));
    }

    private static function refusal(string $type): string
    {
        return match ($type) {
            'organization' => __('Only the person who acts for the organization can change this.'),
            'node' => __('Only the operator of this node can change this.'),
            default => __('Only you can change how you show on the map.'),
        };
    }

    private static function childText(): string
    {
        return __('A child of a household can be hidden or counted without a name.');
    }

    private function scopes(): ScopeReader
    {
        return app()->bound(ScopeReader::class) ? app(ScopeReader::class) : app(LocalScopes::class);
    }
}
