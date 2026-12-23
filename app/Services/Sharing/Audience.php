<?php

namespace App\Services\Sharing;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Links\JoinLinks;
use App\Services\Node\NodeKits;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0504 - who sees one item. This is the one class that answers that question.
 *
 * An item is a calendar, an event, a task list, a note, a contact card, or one field of a
 * person's profile. Its owner always sees it. Everybody else sees it only through a ring the
 * owner opened:
 *
 *   household     the members of one named household
 *   organization  the members of one organization
 *   people        the people the owner named, one row for each
 *   community     the people of the community this node hosts
 *   public        everyone, signed in or not
 *
 * An item with no ring is seen by its owner only. That is the default.
 *
 * A calendar, a task list or a note that a household owns (its household_id column) is read
 * through this class too. Every active member of that household sees it, as before.
 *
 * Every answer is worked out at the moment of the read, from the facts as they are then:
 *  - A person who left a household does not see what is shared with that household.
 *  - An owner who left a household or an organization no longer shares with it.
 *  - A person named through a join link loses sight when the link ends (JoinLinks::allows).
 *  - A person named as a member of a household of the owner loses sight when they share no household.
 *  - A person who is not a member, and who holds a join link to a household, counts as a guest of it.
 *
 * A ring gives sight. It never gives the right to change the item.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class Audience
{
    // relationship-roles lane (W-0492): "relationship" opens an item to the people the owner names with one word (Ties).
    public const RINGS = ['household', 'organization', 'people', 'community', 'public', 'relationship'];

    // Lane workout-model (W-0627): "program" is a workout program a person owns (App\Services\Workouts\WorkoutPrograms).
    public const KINDS = ['calendar', 'event', 'task_list', 'note', 'contact', 'profile_field', 'file', 'data_class', 'program',
        // Lane media-worker (W-0634): a content project. A person or an organization owns it (App\Services\Media\Projects\ContentProjects).
        'media_project',
        // Lane pay-connections (W-0750): a payment handle a person shows (App\Services\Payments\PaymentHandles).
        'payment_handle'];

    /**
     * Lane audience-rings: the classes of a person's data. A ring set on a class opens every item
     * of that class that the person owns. The id of a class is "<person id>:<class>" (classKey).
     * "kinds" names the item kinds the class covers. "rings" names the rings a class can be opened
     * to. It is the most that page 8 of the mesh diagram allows for the class as a whole. A class
     * with no ring in the list is fixed: mail stays with its owner, a file belongs to a household,
     * and a conversation is read by the people in it.
     */
    public const CLASSES = [
        'notes' => ['kinds' => ['note'], 'rings' => ['household', 'people']],
        'tasks' => ['kinds' => ['task_list'], 'rings' => ['household', 'people']],
        'calendar' => ['kinds' => ['calendar'], 'rings' => ['household', 'people']],
        'free_busy' => ['kinds' => [], 'rings' => ['household', 'people', 'organization', 'community']],
        'contacts' => ['kinds' => ['contact'], 'rings' => ['household', 'people']],
        'profile' => ['kinds' => ['profile_field'], 'rings' => ['household', 'people', 'organization', 'community', 'public']],
        'mail' => ['kinds' => [], 'rings' => []],
        'files' => ['kinds' => [], 'rings' => []],
        'room_messages' => ['kinds' => [], 'rings' => []],
        // Lane music-library (W-0621): the music in a person's media folder. A ring opens all of it to hear and to search.
        'music' => ['kinds' => [], 'rings' => ['household', 'people']],
    ];

    /** The fields of a person's profile that have an audience. The public name of a person is not one of them. */
    public const PROFILE_FIELDS = ['name', 'email', 'timezone'];

    /** Where each kind of item is kept. "household" marks a table whose rows a household can own. */
    private const ITEMS = [
        'calendar' => ['table' => 'personal_calendars', 'soft' => false, 'household' => true, 'parent' => null],
        'event' => ['table' => 'personal_events', 'soft' => true, 'household' => false, 'parent' => ['calendar', 'calendar_id']],
        'task_list' => ['table' => 'task_projects', 'soft' => false, 'household' => true, 'parent' => null],
        'note' => ['table' => 'personal_notes', 'soft' => true, 'household' => true, 'parent' => null],
        // Lane group-contacts (W-0682): a contact belongs to a person, a household or an organization. A household's members read it.
        'contact' => ['table' => 'crm_contacts', 'soft' => true, 'household' => true, 'parent' => null],
        // Lane audience-rings: a file belongs to a household. Its members read it.
        'file' => ['table' => 'household_files', 'soft' => true, 'household' => true, 'parent' => null],
        // Lane workout-model (W-0627): a workout program. Its owner opens it to a household or to named people.
        'program' => ['table' => 'workout_programs', 'soft' => true, 'household' => false, 'parent' => null],
        // Lane media-worker (W-0634): a content project. user_id or organization_id names its owner.
        'media_project' => ['table' => 'media_projects', 'soft' => true, 'household' => false, 'parent' => null],
        // Lane pay-connections (W-0750): a person's payment handle. user_id names the person. A handle of a household, an
        // organization or the community has no user_id, and PaymentHandles decides who sees it.
        'payment_handle' => ['table' => 'payment_handles', 'soft' => true, 'household' => false, 'parent' => null],
    ];

    /** Rings that are never open for a kind. A contact card holds another person's details, so it is never published. */
    private const CLOSED = ['contact' => ['community', 'public']];

    /** What a join link must allow before it gives sight of a kind. Every other kind needs "datastore". */
    private const LINK_SCOPES = ['calendar' => 'calendar', 'event' => 'calendar', 'profile_field' => 'members'];

    /** Lane audience-rings: what a join link must allow before it gives sight of a class. Every other class needs "datastore". */
    private const CLASS_LINK_SCOPES = ['calendar' => 'calendar', 'free_busy' => 'calendar', 'profile' => 'members'];

    /** The most named people one item can have, and the most rows one list read takes. */
    private const MAX_PEOPLE = 50;

    private const LIST_LIMIT = 500;

    /** Facts read once for each call from outside, so one read of a list does not ask the same question twice. */
    private array $memo = [];

    /** Which tables and columns this node has. */
    private array $schema = [];

    public function __construct(private readonly Households $households) {}

    // ── The question ─────────────────────────────────────────────────────────────────────────

    /**
     * May this person see this item right now? A null viewer is a person who is not signed in.
     * An unknown kind, an unknown item and a missing table all answer no.
     */
    public function may(?string $viewerId, string $kind, string $id): bool
    {
        $this->memo = [];

        return $this->sees($viewerId, $kind, $id);
    }

    /**
     * May a guest on the shared display of this household see this item? A guest has no account.
     * A guest sees what the household owns, and what a member opened to the household with guests included.
     */
    public function mayGuest(string $householdId, string $kind, string $id): bool
    {
        $this->memo = [];

        return in_array($id, $this->guestItems($householdId, $kind), true);
    }

    /**
     * The ids of the items of one kind that other people let this person see, through a household,
     * an organization, or by name. The person's own items are not in the list.
     *
     * $only narrows household sight to these households, and then leaves out the organization ring
     * and the named-people ring. The assistant passes the households its permit names.
     *
     * @param  list<string>|null  $only
     * @return list<string>
     */
    public function readable(string $viewerId, string $kind, ?array $only = null): array
    {
        $this->memo = [];
        if (! isset(self::ITEMS[$kind])) {
            return [];
        }
        $households = $this->memberOf($viewerId);
        if ($only !== null) {
            $households = array_values(array_intersect($households, $only));
        }
        $ids = [];
        // What a household owns: every active member reads it.
        if (self::ITEMS[$kind]['household'] && $households !== [] && $this->has(self::ITEMS[$kind]['table'], 'household_id')) {
            $ids = DB::table(self::ITEMS[$kind]['table'])->whereIn('household_id', $households)
                ->when(self::ITEMS[$kind]['soft'], fn ($q) => $q->whereNull('deleted_at'))
                ->limit(self::LIST_LIMIT)->pluck('id')->map(fn ($v) => (string) $v)->all();
        }
        // Lane org-assets (W-0603): what the person's organizations own. Membership is read now, so a
        // person who left sees none of it. The assistant's narrowed read ($only) leaves these out.
        if ($only === null) {
            $ids = array_merge($ids, app(\App\Services\Organizations\OrgAssets::class)->readable($viewerId, $kind));
        }
        if (! $this->ready()) {
            return $ids;
        }
        $orgs = $only === null ? $this->orgsOf($viewerId) : [];
        $linked = $only === null ? $this->linkedTargets($viewerId, 'household') : [];
        // relationship-roles lane (W-0492): the people who name this person now. opens() still checks the word.
        $namers = $only === null ? $this->namers($viewerId) : [];
        $match = function ($w) use ($households, $linked, $orgs, $viewerId, $only, $namers) {
            $w->where(fn ($q) => $q->where('ring', 'household')->whereIn('ring_id', array_merge($households, $linked)));
            if ($only === null) {
                $w->orWhere(fn ($q) => $q->where('ring', 'organization')->whereIn('ring_id', $orgs))
                    ->orWhere(fn ($q) => $q->where('ring', 'people')->where('ring_id', $viewerId));
                if ($namers !== []) {
                    $w->orWhere(fn ($q) => $q->where('ring', 'relationship')->whereIn('owner_user_id', $namers));
                }
            }
        };
        $rows = DB::table('item_audiences')->where('kind', $kind)->where('owner_user_id', '!=', $viewerId)
            ->where($match)->limit(self::LIST_LIMIT)->get();
        foreach ($rows as $row) {
            if ($this->opens($row, $viewerId)) {
                $ids[] = (string) $row->item_id;
            }
        }
        // Lane audience-rings: the items of the owners who opened the whole class of this kind to the person.
        $class = self::classOf($kind);
        if ($class !== null) {
            $owners = [];
            // Only the rows of this class are read, so the rows of the other classes do not use up the limit.
            foreach (DB::table('item_audiences')->where('kind', 'data_class')->where('item_id', 'like', '%:'.$class)->where('owner_user_id', '!=', $viewerId)
                ->where($match)->limit(self::LIST_LIMIT)->get() as $row) {
                if (str_ends_with((string) $row->item_id, ':'.$class) && $this->opens($row, $viewerId)) {
                    $owners[(string) $row->owner_user_id] = true;
                }
            }
            if ($owners !== []) {
                // One read by the owner ids. A row a household owns is not part of a person's class.
                $ids = array_merge($ids, DB::table(self::ITEMS[$kind]['table'])->whereIn('user_id', array_keys($owners))
                    ->when(self::ITEMS[$kind]['household'] && $this->has(self::ITEMS[$kind]['table'], 'household_id'), fn ($q) => $q->whereNull('household_id'))
                    ->when(self::ITEMS[$kind]['soft'], fn ($q) => $q->whereNull('deleted_at'))
                    ->limit(self::LIST_LIMIT)->pluck('id')->map(fn ($v) => (string) $v)->all());
            }
        }

        return array_values(array_unique($ids));
    }

    // ── Lane audience-rings: the classes ─────────────────────────────────────────────────────

    /** The id of a class of one person's data as this class keys it. */
    public static function classKey(string $userId, string $class): string
    {
        return $userId.':'.$class;
    }

    /**
     * May this person see this whole class of the owner's data right now? The owner always may.
     * Everybody else may only through a ring the owner opened on the class. An unknown class answers no.
     */
    public function mayClass(?string $viewerId, string $ownerId, string $class): bool
    {
        $this->memo = [];

        return $this->sees($viewerId, 'data_class', self::classKey($ownerId, $class));
    }

    /**
     * The classes other people opened to this person right now, by owner. Named people, households
     * and organizations are found. The community ring and the public ring are not listed here.
     *
     * @return array<string, list<string>> owner id => classes
     */
    public function classesOpenTo(string $viewerId): array
    {
        $this->memo = [];
        if (! $this->ready()) {
            return [];
        }
        $households = $this->memberOf($viewerId);
        $orgs = $this->orgsOf($viewerId);
        // relationship-roles lane (W-0492): the people who name this person now.
        $namers = $this->namers($viewerId);
        $rows = DB::table('item_audiences')->where('kind', 'data_class')->where('owner_user_id', '!=', $viewerId)
            ->where(fn ($w) => $w->where(fn ($q) => $q->where('ring', 'household')->whereIn('ring_id', $households))
                ->orWhere(fn ($q) => $q->where('ring', 'organization')->whereIn('ring_id', $orgs))
                ->orWhere(fn ($q) => $q->where('ring', 'people')->where('ring_id', $viewerId))
                ->orWhere(fn ($q) => $q->where('ring', 'relationship')->whereIn('owner_user_id', $namers)))
            ->limit(self::LIST_LIMIT)->get();
        $out = [];
        foreach ($rows as $row) {
            $class = (string) substr((string) $row->item_id, (int) strpos((string) $row->item_id, ':') + 1);
            if (isset(self::CLASSES[$class]) && $this->opens($row, $viewerId)) {
                $out[(string) $row->owner_user_id][$class] = true;
            }
        }

        // The classes of each owner, in the order of the list of classes.
        return array_map(fn ($set) => array_values(array_filter(array_keys(self::CLASSES), fn ($class) => isset($set[$class]))), $out);
    }

    /** The class that covers a kind of item, or null when no class does. */
    private static function classOf(string $kind): ?string
    {
        foreach (self::CLASSES as $class => $def) {
            if (in_array($kind, $def['kinds'], true)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The rings that are never open for this item. For a class: every ring its list does not name.
     *
     * @return list<string>
     */
    private function closedRings(string $kind, ?string $id): array
    {
        if ($kind !== 'data_class') {
            return self::CLOSED[$kind] ?? [];
        }
        $class = $id === null ? '' : (string) substr($id, (int) strpos($id, ':') + 1);
        $open = self::CLASSES[$class]['rings'] ?? [];
        // relationship-roles lane (W-0492): a class open to named people is open to a relationship word too.
        if (in_array('people', $open, true)) {
            $open[] = 'relationship';
        }

        return array_values(array_diff(self::RINGS, $open));
    }

    /**
     * The households whose own notes, calendars and lists this person reads now. With $writable,
     * only the households where the person is not a guest.
     *
     * @return list<string>
     */
    public function households(string $viewerId, bool $writable = false): array
    {
        $this->memo = [];

        return $this->memberOf($viewerId, $writable);
    }

    /**
     * The ids of the items of one kind that a guest on the shared display of this household sees.
     *
     * @return list<string>
     */
    public function guestItems(string $householdId, string $kind): array
    {
        $this->memo = [];
        if (! isset(self::ITEMS[$kind])) {
            return [];
        }
        $ids = [];
        if (self::ITEMS[$kind]['household'] && $this->has(self::ITEMS[$kind]['table'], 'household_id')) {
            $ids = DB::table(self::ITEMS[$kind]['table'])->where('household_id', $householdId)
                ->when(self::ITEMS[$kind]['soft'], fn ($q) => $q->whereNull('deleted_at'))
                ->limit(self::LIST_LIMIT)->pluck('id')->map(fn ($v) => (string) $v)->all();
        }
        if ($this->ready()) {
            $rows = DB::table('item_audiences')->where('kind', $kind)->where('ring', 'household')->where('ring_id', $householdId)
                ->where('guests', true)->limit(self::LIST_LIMIT)->get(['item_id', 'owner_user_id']);
            foreach ($rows as $row) {
                // The owner still has to be a full member of the household.
                if (in_array($householdId, $this->memberOf((string) $row->owner_user_id, true), true)) {
                    $ids[] = (string) $row->item_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The profile fields of one person that this viewer sees, with their values.
     * The person sees all of their own fields.
     *
     * @return array<string, string>
     */
    public function profile(?string $viewerId, string $ownerId): array
    {
        $this->memo = [];
        if (! Str::isUuid($ownerId)) {
            return [];
        }
        $seen = [];
        foreach (self::PROFILE_FIELDS as $field) {
            if ($this->sees($viewerId, 'profile_field', $ownerId.':'.$field)) {
                $seen[] = $field;
            }
        }
        if ($seen === []) {
            return [];
        }
        // One row, read by its key. The users table is never scanned.
        $row = DB::table('users')->where('id', $ownerId)->whereNull('deleted_at')->first($seen);
        $out = [];
        foreach ($seen as $field) {
            if ($row !== null && isset($row->{$field}) && (string) $row->{$field} !== '') {
                $out[$field] = (string) $row->{$field};
            }
        }

        return $out;
    }

    // ── What the owner sets ──────────────────────────────────────────────────────────────────

    /**
     * The rings of one item, for its owner, in the shape set() takes.
     *
     * @return list<array{ring: string, ring_id: ?string, guests: bool}>
     */
    public function rings(string $kind, string $id): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('item_audiences')->where('kind', $kind)->where('item_id', $id)->orderBy('created_at')->limit(self::MAX_PEOPLE + 20)->get()
            ->map(fn ($r) => ['ring' => (string) $r->ring, 'ring_id' => $r->ring_id !== null ? (string) $r->ring_id : null, 'guests' => (bool) $r->guests]
                // relationship-roles lane (W-0492): the word of a relationship ring.
                + ((string) $r->ring === 'relationship' ? ['word' => (string) ($r->ring_word ?? '')] : []))->all();
    }

    /**
     * What the owner sees in the "Who can see this" control: the rings set now, and the rings to
     * pick from. Null when the person is not the owner of the item.
     *
     * @return array<string, mixed>|null
     */
    public function describe(string $ownerId, string $kind, string $id): ?array
    {
        $this->memo = [];
        $item = $this->item($kind, $id);
        if ($item === null) {
            return null;
        }
        if ($item['household'] !== null) {
            // A household owns this item. Its members see it, and nobody sets another audience.
            if (! in_array($item['household'], $this->memberOf($ownerId), true)) {
                return null;
            }

            return ['kind' => $kind, 'id' => $id, 'fixed' => true, 'household' => $this->householdNames([$item['household']])[0]['name'] ?? '',
                'rings' => [], 'options' => $this->options($ownerId, $kind, $id)];
        }
        if ($item['owner'] !== $ownerId) {
            return null;
        }

        return ['kind' => $kind, 'id' => $id, 'fixed' => false, 'household' => null, 'rings' => $this->rings($kind, $id), 'options' => $this->options($ownerId, $kind, $id)];
    }

    /**
     * The rings this person can open for a kind of item: their households, their organizations,
     * the people they can name, and whether the community and public rings are open.
     *
     * @return array{households: list<array{id: string, name: string}>, organizations: list<array{id: string, name: string}>, people: list<array{id: string, name: string}>, community: bool, public: bool}
     */
    public function options(string $ownerId, string $kind, ?string $id = null): array
    {
        $this->memo = [];
        // Lane audience-rings: a class names its own closed rings, so the id is read too.
        $closed = $this->closedRings($kind, $id);

        return [
            'households' => in_array('household', $closed, true) ? [] : $this->householdNames($this->memberOf($ownerId, true)),
            'organizations' => in_array('organization', $closed, true) ? [] : $this->orgNames($this->orgsOf($ownerId)),
            'people' => in_array('people', $closed, true) ? [] : array_values(array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], $this->nameable($ownerId))),
            'community' => ! in_array('community', $closed, true) && $this->communityOn(),
            'public' => ! in_array('public', $closed, true),
            // relationship-roles lane (W-0492): the words the owner can open the item to.
            'relationships' => in_array('relationship', $closed, true) || ! $this->has('item_audiences', 'ring_word') ? [] : app(\App\Services\Relationships\Ties::class)->words($ownerId),
        ];
    }

    /**
     * The owner sets who sees one item. The list replaces what was set before. An empty list
     * makes the item private again.
     *
     * @param  list<array{ring?: mixed, ring_id?: mixed, guests?: mixed}>  $rings
     */
    public function set(string $ownerId, string $kind, string $id, array $rings): ?string
    {
        $this->memo = [];
        if (! $this->ready()) {
            return __('Sharing by item is not set up on this box yet.');
        }
        $item = $this->item($kind, $id);
        if ($item === null || ($item['household'] === null && $item['owner'] !== $ownerId)
            || ($item['household'] !== null && ! in_array($item['household'], $this->memberOf($ownerId), true))) {
            return __('That item was not found.');
        }
        if ($item['household'] !== null) {
            return __('This belongs to the household. Every member of the household sees it.');
        }
        $nameable = $this->nameable($ownerId);
        $rows = [];
        foreach ($rings as $ring) {
            $name = is_array($ring) ? (string) ($ring['ring'] ?? '') : '';
            $ringId = is_array($ring) && isset($ring['ring_id']) && is_string($ring['ring_id']) ? $ring['ring_id'] : null;
            if (! in_array($name, self::RINGS, true) || in_array($name, $this->closedRings($kind, $id), true)) {
                return __('That choice is not open for this kind of item.');
            }
            $row = ['ring' => $name, 'ring_id' => null, 'guests' => false, 'link_id' => null];
            if ($name === 'household') {
                if ($ringId === null || ! in_array($ringId, $this->memberOf($ownerId, true), true)) {
                    return __('Choose a household you belong to. A guest of a household does not share with it.');
                }
                $row['ring_id'] = $ringId;
                // A whole class is never opened to the guests of a household. A guest sees single items only.
                $row['guests'] = $kind !== 'data_class' && ! empty($ring['guests']);
            } elseif ($name === 'organization') {
                if ($ringId === null || ! in_array($ringId, $this->orgsOf($ownerId), true)) {
                    return __('Choose an organization you are a member of.');
                }
                $row['ring_id'] = $ringId;
            } elseif ($name === 'people') {
                if ($ringId === null || ! isset($nameable[$ringId])) {
                    return __('Choose a person from your households or from your links.');
                }
                $row['ring_id'] = $ringId;
                $row['link_id'] = $nameable[$ringId]['link_id'];
            } elseif ($name === 'community' && ! $this->communityOn()) {
                return __('This box does not host a community.');
            } elseif ($name === 'relationship') {
                // relationship-roles lane (W-0492): one word from the owner's list. Who it names is read at each look.
                $word = \App\Services\Relationships\Ties::clean(is_array($ring) && isset($ring['word']) && is_string($ring['word']) ? $ring['word'] : null);
                if (! $this->has('item_audiences', 'ring_word')) {
                    return __('Sharing by relationship is not set up on this box yet.');
                }
                if ($word === null || ! app(\App\Services\Relationships\Ties::class)->known($ownerId, $word)) {
                    return __('Choose a relationship word from your list.');
                }
                $row['ring_word'] = $word;
            }
            // The same ring named twice is kept once.
            $rows[$name.':'.($row['ring_id'] ?? ($row['ring_word'] ?? ''))] = $row;
        }
        if (count($rows) > self::MAX_PEOPLE + 20) {
            return __('That is too many choices for one item.');
        }
        DB::transaction(function () use ($rows, $kind, $id, $ownerId) {
            DB::table('item_audiences')->where('kind', $kind)->where('item_id', $id)->delete();
            foreach ($rows as $row) {
                DB::table('item_audiences')->insert($row + ['id' => (string) Str::uuid(), 'kind' => $kind, 'item_id' => $id,
                    'owner_user_id' => $ownerId, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        return null;
    }

    /** Removes every ring of an item. Call it when the item is deleted. */
    public function forget(string $kind, string $id): void
    {
        if ($this->ready()) {
            DB::table('item_audiences')->where('kind', $kind)->where('item_id', $id)->delete();
        }
    }

    /** The id of a profile field as this class keys it. */
    public static function fieldKey(string $userId, string $field): string
    {
        return $userId.':'.$field;
    }

    // ── The decision ─────────────────────────────────────────────────────────────────────────

    private function sees(?string $viewerId, string $kind, string $id): bool
    {
        $item = $this->item($kind, $id);
        if ($item === null) {
            return false;
        }
        // Lane org-assets (W-0603): an organization owns this item. Belonging to it at this moment
        // gives sight, and nothing else does.
        if (($item['organization'] ?? null) !== null) {
            return $viewerId !== null && app(\App\Services\Organizations\OrgAssets::class)->sees($viewerId, $item['organization']);
        }
        if ($viewerId !== null) {
            if ($item['household'] !== null) {
                if (in_array($item['household'], $this->memberOf($viewerId), true)) {
                    return true;
                }
            } elseif ($item['owner'] === $viewerId) {
                return true;
            }
        }
        // An event is seen by whoever sees its calendar.
        if ($item['parent'] !== null && $this->sees($viewerId, $item['parent'][0], $item['parent'][1])) {
            return true;
        }
        if (! $this->ready()) {
            return false;
        }
        foreach (DB::table('item_audiences')->where('kind', $kind)->where('item_id', $id)->limit(self::MAX_PEOPLE + 20)->get() as $row) {
            if ($this->opens($row, $viewerId)) {
                return true;
            }
        }
        // Lane audience-rings: a ring the owner opened on the whole class of this item. A household's own item has no class.
        $class = self::classOf($kind);

        return $class !== null && $item['household'] === null && $this->sees($viewerId, 'data_class', self::classKey($item['owner'], $class));
    }

    /** Does this one ring row let this viewer see the item right now? */
    private function opens(object $row, ?string $viewerId): bool
    {
        $kind = (string) $row->kind;
        $ring = (string) $row->ring;
        if (in_array($ring, $this->closedRings($kind, (string) $row->item_id), true)) {
            return false;
        }
        if ($ring === 'public') {
            return true;
        }
        if ($viewerId === null) {
            return false;
        }
        $owner = (string) $row->owner_user_id;
        $scope = $kind === 'data_class'
            ? (self::CLASS_LINK_SCOPES[(string) substr((string) $row->item_id, (int) strpos((string) $row->item_id, ':') + 1)] ?? 'datastore')
            : (self::LINK_SCOPES[$kind] ?? 'datastore');
        $target = $row->ring_id !== null ? (string) $row->ring_id : '';

        return match ($ring) {
            // A person named as a household member keeps sight only while both are still in one household.
            // A person named through a join link keeps sight only while the link stands and allows it.
            'people' => $target === $viewerId && ($row->link_id === null
                ? array_intersect($this->memberOf($owner), $this->memberOf($viewerId)) !== []
                : $this->linkAllows((string) $row->link_id, $scope)),
            // The owner has to be a full member still. A full member sees it. A guest sees it when guests are included.
            'household' => in_array($target, $this->memberOf($owner, true), true)
                && (in_array($target, $this->memberOf($viewerId, true), true)
                    || ((bool) $row->guests && (in_array($target, $this->memberOf($viewerId), true) || $this->linked($viewerId, 'household', $target, $scope)))),
            'organization' => in_array($target, $this->orgsOf($owner), true)
                && (in_array($target, $this->orgsOf($viewerId), true) || $this->linked($viewerId, 'organization', $target, $scope)),
            'community' => $this->communityOn() && $this->inCommunity($viewerId, $scope),
            // relationship-roles lane (W-0492): the owner names the viewer with the word now. A word from a person link counts while the link allows the scope.
            'relationship' => ($row->ring_word ?? null) !== null && app(\App\Services\Relationships\Ties::class)->is($owner, $viewerId, (string) $row->ring_word, $scope),
            default => false,
        };
    }

    /**
     * The owner of an item, the household that owns it when one does, and the item it sits in.
     *
     * @return array{owner: string, household: ?string, parent: ?array{0: string, 1: string}}|null
     */
    private function item(string $kind, string $id): ?array
    {
        if ($kind === 'profile_field') {
            [$owner, $field] = array_pad(explode(':', $id, 2), 2, '');

            return Str::isUuid($owner) && in_array($field, self::PROFILE_FIELDS, true) ? ['owner' => $owner, 'household' => null, 'parent' => null] : null;
        }
        // Lane audience-rings: a class of one person's data. Its owner is the person in its id.
        if ($kind === 'data_class') {
            [$owner, $class] = array_pad(explode(':', $id, 2), 2, '');

            return Str::isUuid($owner) && isset(self::CLASSES[$class]) ? ['owner' => $owner, 'household' => null, 'parent' => null] : null;
        }
        $def = self::ITEMS[$kind] ?? null;
        if ($def === null || ! Str::isUuid($id)) {
            return null;
        }
        $key = 'item:'.$kind.':'.$id;
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $row = $this->has($def['table']) ? DB::table($def['table'])->where('id', $id)->when($def['soft'], fn ($q) => $q->whereNull('deleted_at'))->first() : null;
        if ($row === null) {
            return $this->memo[$key] = null;
        }
        $parentId = $def['parent'] !== null ? ($row->{$def['parent'][1]} ?? null) : null;

        return $this->memo[$key] = [
            'owner' => (string) $row->user_id,
            'household' => $def['household'] && ($row->household_id ?? null) !== null ? (string) $row->household_id : null,
            // Lane org-assets (W-0603): the organization that owns the row, when one does.
            'organization' => ($row->organization_id ?? null) !== null ? (string) $row->organization_id : null,
            'parent' => $parentId !== null ? [$def['parent'][0], (string) $parentId] : null,
        ];
    }

    // ── The facts, read now ──────────────────────────────────────────────────────────────────

    /**
     * The households a person is an active member of. With $full, the guest role does not count.
     * Households owns this fact.
     *
     * @return list<string>
     */
    private function memberOf(string $userId, bool $full = false): array
    {
        $key = 'hh:'.$userId.':'.($full ? '1' : '0');
        if (! isset($this->memo[$key])) {
            $this->memo[$key] = $this->has('household_members') && $this->has('households') ? $this->households->ids($userId, $full) : [];
        }

        return $this->memo[$key];
    }

    /**
     * The organizations a person is an active member of now.
     *
     * @return list<string>
     */
    private function orgsOf(string $userId): array
    {
        $key = 'org:'.$userId;
        if (! isset($this->memo[$key])) {
            $this->memo[$key] = [];
            if ($this->has('org_memberships') && $this->has('organizations')) {
                $this->memo[$key] = DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                    ->where('m.user_id', $userId)->where('m.status', 'active')
                    ->when($this->has('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('m.deleted_at'))
                    ->when($this->has('organizations', 'status'), fn ($q) => $q->where('o.status', '!=', 'dissolved'))
                    ->when($this->has('organizations', 'deleted_at'), fn ($q) => $q->whereNull('o.deleted_at'))
                    ->limit(200)->pluck('o.id')->map(fn ($v) => (string) $v)->unique()->values()->all();
            }
        }

        return $this->memo[$key];
    }

    /** True when this node hosts a community. A node that cannot say answers no. */
    private function communityOn(): bool
    {
        if (! isset($this->memo['community'])) {
            try {
                $this->memo['community'] = app(NodeKits::class)->on('community');
            } catch (\Throwable) {
                $this->memo['community'] = false;
            }
        }

        return $this->memo['community'];
    }

    /**
     * Is this person part of the community of this node right now? Yes when they hold the resident
     * role (R-03, derived from facts on each call), or a join link to the community that allows
     * the scope. When neither can be read, the answer is no.
     */
    private function inCommunity(string $userId, string $scope): bool
    {
        $key = 'com:'.$userId.':'.$scope;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $in = false;
        try {
            // The remembered roles are dropped first, so a role that ended is not used.
            app(RoleService::class)->flushUser($userId);
            $user = User::query()->find($userId);
            $in = $user !== null && in_array('R-03', app(ResolvesRoles::class)->rolesFor($user), true);
        } catch (\Throwable) {
            $in = false;
        }

        return $this->memo[$key] = $in || $this->linked($userId, 'community', null, $scope);
    }

    /** Does this person hold a join link, as the one who asked, to this target, that allows the scope now? */
    private function linked(string $userId, string $kind, ?string $targetId, string $scope): bool
    {
        foreach ($this->linkRows($userId, $kind) as $link) {
            if (($link->target_id === null ? null : (string) $link->target_id) === $targetId && $this->linkAllows((string) $link->id, $scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The targets of one kind that this person holds an active link to.
     *
     * @return list<string>
     */
    private function linkedTargets(string $userId, string $kind): array
    {
        $out = [];
        foreach ($this->linkRows($userId, $kind) as $link) {
            if ($link->target_id !== null) {
                $out[] = (string) $link->target_id;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The candidate links of a person to targets on this node. This only finds the rows.
     * JoinLinks::allows() decides whether a link gives anything.
     *
     * @return list<object>
     */
    private function linkRows(string $userId, string $kind): array
    {
        $key = 'links:'.$userId.':'.$kind;
        if (! isset($this->memo[$key])) {
            $this->memo[$key] = $this->has('peer_links')
                ? DB::table('peer_links')->where('requester_user_id', $userId)->where('status', 'active')->where('kind', $kind)->where('direction', 'local')
                    ->limit(200)->get(['id', 'target_id'])->all()
                : [];
        }

        return $this->memo[$key];
    }

    /** JoinLinks owns the answer. When it cannot be asked, the answer is no. */
    private function linkAllows(string $linkId, string $scope): bool
    {
        $key = 'allow:'.$linkId.':'.$scope;
        if (! isset($this->memo[$key])) {
            try {
                $this->memo[$key] = app(JoinLinks::class)->allows($linkId, $scope);
            } catch (\Throwable) {
                $this->memo[$key] = false;
            }
        }

        return $this->memo[$key];
    }

    /**
     * The people an owner can name: the other members of their households, and the people they
     * hold an active person link with. A person reached only through a link carries that link's id.
     *
     * @return array<string, array{id: string, name: string, link_id: ?string}>
     */
    private function nameable(string $ownerId): array
    {
        $ids = [];
        $mine = $this->memberOf($ownerId);
        if ($mine !== []) {
            foreach (DB::table('household_members')->whereIn('household_id', $mine)->where('status', 'active')->where('user_id', '!=', $ownerId)
                ->limit(self::LIST_LIMIT)->pluck('user_id') as $userId) {
                $ids[(string) $userId] = null;
            }
        }
        if ($this->has('peer_links')) {
            $links = DB::table('peer_links')->where('kind', 'person')->where('direction', 'local')->where('status', 'active')
                ->where(fn ($w) => $w->where('requester_user_id', $ownerId)->orWhere('target_id', $ownerId))->limit(200)->get(['id', 'requester_user_id', 'target_id']);
            foreach ($links as $link) {
                $other = (string) $link->requester_user_id === $ownerId ? (string) $link->target_id : (string) $link->requester_user_id;
                // A household member is named as a member. The link is kept only for a person outside the households.
                if ($other !== '' && $other !== $ownerId && ! array_key_exists($other, $ids)) {
                    $ids[$other] = (string) $link->id;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $out = [];
        // The people are read by their keys. The users table is never scanned.
        foreach (DB::table('users')->whereIn('id', array_keys($ids))->whereNull('deleted_at')->get(['id', 'name', 'display_name']) as $person) {
            $out[(string) $person->id] = ['id' => (string) $person->id, 'name' => (string) (($person->display_name ?? null) ?: $person->name), 'link_id' => $ids[(string) $person->id]];
        }

        return $out;
    }

    /**
     * relationship-roles lane (W-0492): the ids of the people who name this person with a word now.
     *
     * @return list<string>
     */
    private function namers(string $viewerId): array
    {
        $key = 'namers:'.$viewerId;
        if (! isset($this->memo[$key])) {
            try {
                $this->memo[$key] = $this->has('item_audiences', 'ring_word') ? array_map('strval', array_keys(app(\App\Services\Relationships\Ties::class)->namers($viewerId))) : [];
            } catch (\Throwable) {
                $this->memo[$key] = [];
            }
        }

        return $this->memo[$key];
    }

    /** @return list<array{id: string, name: string}> */
    private function householdNames(array $ids): array
    {
        return $ids === [] ? [] : DB::table('households')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('created_at')->get(['id', 'name'])
            ->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name])->all();
    }

    /** @return list<array{id: string, name: string}> */
    private function orgNames(array $ids): array
    {
        return $ids === [] ? [] : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->all();
    }

    /** True when this node holds the audience table. A box before its database update has none, and every item is private. */
    private function ready(): bool
    {
        return $this->has('item_audiences');
    }

    /** True when the table exists, and the column when one is named. The answer is kept for the life of this object. */
    private function has(string $table, ?string $column = null): bool
    {
        $key = $table.':'.($column ?? '');

        return $this->schema[$key] ??= $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }
}
