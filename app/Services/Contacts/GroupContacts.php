<?php

namespace App\Services\Contacts;

use App\Http\Controllers\Personal\Api\CrmApiController;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Node\NodeKits;
use App\Services\Organizations\OrgAssets;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0682 - the contact lists of a household and of an organization.
 *
 * A contact of a group list is a row of crm_contacts, the table a person's own contacts live in.
 * Its household_id or organization_id names the owner and its user_id is empty. This is the rail
 * the calendars, task lists and notes of a household and an organization use (OrgAssets). There is
 * no second ownership table.
 *
 * Who reads: a person who belongs to the group at the moment of the read. For a household that is
 * an active member in any role. For an organization that is an active member, the agent, or a
 * holder of the documents task (OrgAssets::orgsOf). Nothing is remembered, so a person who leaves
 * loses sight at the next read.
 *
 * Who changes: for a household, an active member who is not a guest. That is the rule the shared
 * calendars and lists of a household follow. For an organization, an officer: the agent or a
 * person the agent gave the documents task (OrgAssets::mayManage).
 *
 * A person outside the group gets the same answer for a contact that does not exist. Nothing here
 * tells an outsider that a list exists.
 *
 * Copies: a person copies a group contact to their own list, and offers one of their own contacts
 * to a group. Both make a new row with the same fields. The new row notes where it came from in
 * plain words. It never follows the row it was copied from.
 */
class GroupContacts
{
    /** The types of group that own a contact list. */
    public const TYPES = ['household', 'organization'];

    /** The fields a contact has, in a personal list and in a group list alike. */
    public const FIELDS = ['name', 'organization', 'email', 'phone', 'contact_class', 'tags'];

    public const NOT_FOUND = 'That contact was not found.';

    private const LIST_NOT_FOUND = 'That contact list was not found.';

    private const HOUSEHOLD_READS_ONLY = 'A guest of the household reads the list. A guest does not change it.';

    private const OFFICERS_ONLY = 'Only an officer of the organization changes its contact list.';

    /** The most rows one read takes. */
    private const LIMIT = 200;

    /** Which tables and columns this node has. */
    private array $schema = [];

    /** The households and organizations of each person, read once for each object. */
    private array $memo = [];

    public function __construct(
        private readonly Households $households,
        private readonly OrgAssets $orgs,
    ) {}

    /** True when this node holds the columns a group list needs. */
    public function ready(): bool
    {
        return $this->has('crm_contacts', 'household_id') && $this->has('crm_contacts', 'organization_id');
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /**
     * The households and organizations whose contact lists this person reads right now.
     *
     * @return array{household: list<string>, organization: list<string>}
     */
    public function owners(string $userId): array
    {
        if (isset($this->memo[$userId])) {
            return $this->memo[$userId];
        }
        $out = ['household' => [], 'organization' => []];
        if ($this->ready() && Str::isUuid($userId)) {
            // W-0533: a kit the node operator switched off has no contact lists here. The same answer
            // serves the pages, the access-key routes (/api/v1/group-contacts) and the assistant.
            $kits = app(NodeKits::class);
            if ($kits->on('household') && $this->has('households') && $this->has('household_members')) {
                $out['household'] = $this->households->ids($userId);
            }
            if ($kits->on('organization')) {
                $out['organization'] = $this->orgs->orgsOf($userId);
            }
        }

        return $this->memo[$userId] = $out;
    }

    /** Does this person read the list of this group right now? */
    public function reads(string $userId, string $type, string $id): bool
    {
        return in_array($type, self::TYPES, true) && in_array($id, $this->owners($userId)[$type], true);
    }

    /** Does this person change the list of this group right now? */
    public function edits(User $user, string $type, string $id): bool
    {
        if (! $this->reads((string) $user->getKey(), $type, $id)) {
            return false;
        }
        if ($type === 'household') {
            return in_array($id, $this->households->ids((string) $user->getKey(), true), true);
        }

        return $this->orgs->mayManage($user, $id);
    }

    /**
     * The sources the contact pages show: the person's own list first, then each household and
     * each organization by name, with whether the person changes that list.
     *
     * @return list<array{key: string, type: string, id: ?string, name: string, can_edit: bool}>
     */
    public function sources(User $user): array
    {
        $uid = (string) $user->getKey();
        $out = [['key' => 'mine', 'type' => 'mine', 'id' => null, 'name' => '', 'can_edit' => true]];
        $owners = $this->owners($uid);
        $names = $this->names($owners);
        foreach (self::TYPES as $type) {
            foreach ($owners[$type] as $id) {
                $out[] = ['key' => $type.':'.$id, 'type' => $type, 'id' => $id, 'name' => $names[$type][$id] ?? '',
                    'can_edit' => $this->edits($user, $type, $id)];
            }
        }

        return $out;
    }

    // ── What a read uses ─────────────────────────────────────────────────────────────────────

    /**
     * Adds the group lists the person reads to a where group. Call it inside where(fn ($w) => ...),
     * after the person's own rule, so the lists join it with "or".
     */
    public function orGroups(Builder $w, string $userId): Builder
    {
        if (! $this->ready()) {
            return $w;
        }
        $owners = $this->owners($userId);
        if ($owners['household'] !== []) {
            $w->orWhereIn('household_id', $owners['household']);
        }
        if ($owners['organization'] !== []) {
            $w->orWhereIn('organization_id', $owners['organization']);
        }

        return $w;
    }

    /**
     * W-0533: takes the rows of a kit that is off out of a list of contacts. A household row or an
     * organization row can reach a list by another rule (Audience). This closes that way, so a kit
     * that is off shows no contact list on any route. The rows stay stored.
     */
    public function withoutOffKits(Builder $q): Builder
    {
        if (! $this->ready()) {
            return $q;
        }
        $kits = app(NodeKits::class);
        foreach (self::TYPES as $type) {
            if (! $kits->on($type)) {
                $q->whereNull($type.'_id');
            }
        }

        return $q;
    }

    /** Is this contact row owned by a kit that is off? */
    public function ofOffKit(object $row): bool
    {
        $kits = app(NodeKits::class);
        foreach (self::TYPES as $type) {
            if (($row->{$type.'_id'} ?? null) !== null && ! $kits->on($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Narrows a list of contacts to one source. "mine" is the person's own list. "household:<id>"
     * and "organization:<id>" are one group list. No value, or "all", changes nothing. A source the
     * person does not read gives no row.
     */
    public function narrow(Builder $q, string $userId, ?string $source): Builder
    {
        if ($source === null || $source === '' || $source === 'all') {
            return $q;
        }
        if ($source === 'mine') {
            return $q->where('user_id', $userId);
        }
        [$type, $id] = array_pad(explode(':', $source, 2), 2, '');
        if (! $this->ready() || ! $this->reads($userId, $type, $id)) {
            return $q->whereRaw('1 = 0');
        }

        return $q->where($type.'_id', $id);
    }

    /**
     * The contacts of every source the person reads that match the words, in one bounded query.
     *
     * @return list<array<string, mixed>>
     */
    public function search(User $user, string $words, ?string $source = null, int $limit = 50): array
    {
        $uid = (string) $user->getKey();
        $q = DB::table('crm_contacts')->whereNull('deleted_at')
            ->where(fn ($w) => $this->orGroups($w->where('user_id', $uid), $uid));
        $this->narrow($q, $uid, $source);
        self::matching($q, $words);

        return $this->annotate($user, $q->orderBy('name')->limit(max(1, min(self::LIMIT, $limit)))->get());
    }

    /** Narrows a query on crm_contacts to the rows whose name, organization or email holds the words. */
    public static function matching(Builder $q, string $words): Builder
    {
        $words = trim($words);
        if ($words === '') {
            return $q;
        }
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($words)).'%';

        return $q->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(organization) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]));
    }

    /**
     * Writes the source of each row on it: source ("mine", "household:<id>", "organization:<id>",
     * or "shared" for a card another person opened), source_type, source_name and can_edit.
     *
     * @param  iterable<object>  $rows
     * @return list<array<string, mixed>>
     */
    public function annotate(User $user, iterable $rows): array
    {
        $uid = (string) $user->getKey();
        $owners = $this->owners($uid);
        $names = $this->names($owners);
        $editable = [];
        $out = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $hh = isset($r['household_id']) && $r['household_id'] !== null ? (string) $r['household_id'] : null;
            $org = isset($r['organization_id']) && $r['organization_id'] !== null ? (string) $r['organization_id'] : null;
            if ($hh !== null || $org !== null) {
                $type = $hh !== null ? 'household' : 'organization';
                $id = (string) ($hh ?? $org);
                $key = $type.':'.$id;
                $editable[$key] ??= $this->edits($user, $type, $id);
                $r += ['source' => $key, 'source_type' => $type, 'source_name' => $names[$type][$id] ?? '', 'can_edit' => $editable[$key]];
            } elseif ((string) ($r['user_id'] ?? '') === $uid) {
                $r += ['source' => 'mine', 'source_type' => 'mine', 'source_name' => '', 'can_edit' => true];
            } else {
                $r += ['source' => 'shared', 'source_type' => 'shared', 'source_name' => '', 'can_edit' => false];
            }
            $out[] = $r;
        }

        return $out;
    }

    /** One group contact the person reads now, or null. A row of a person is never returned here. */
    public function find(string $userId, string $contactId): ?object
    {
        if (! $this->ready() || ! Str::isUuid($contactId)) {
            return null;
        }
        $owners = $this->owners($userId);
        if ($owners['household'] === [] && $owners['organization'] === []) {
            return null;
        }

        // Each side joins only when the person has a group of that type, so no empty id reaches a uuid column.
        return DB::table('crm_contacts')->where('id', $contactId)->whereNull('deleted_at')->whereNull('user_id')
            ->where(function ($w) use ($owners) {
                if ($owners['household'] !== []) {
                    $w->orWhereIn('household_id', $owners['household']);
                }
                if ($owners['organization'] !== []) {
                    $w->orWhereIn('organization_id', $owners['organization']);
                }
            })
            ->first();
    }

    // ── What a member does ───────────────────────────────────────────────────────────────────

    /**
     * Adds a contact to the list of a group.
     *
     * @param  array<string, mixed>  $d  the fields of a contact
     * @return array{status: int, message: string}|array{id: string}
     */
    public function add(User $user, string $type, string $groupId, array $d): array
    {
        if ($no = $this->refusal($user, $type, $groupId)) {
            return $no;
        }
        $id = (string) Str::uuid();
        DB::table('crm_contacts')->insert($this->clean($d) + ['id' => $id, 'user_id' => null, $type.'_id' => $groupId,
            'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id];
    }

    /**
     * Changes the fields of one group contact.
     *
     * @param  array<string, mixed>  $d  the fields to change
     * @return array{status: int, message: string}|null
     */
    public function change(User $user, string $contactId, array $d): ?array
    {
        $row = $this->find((string) $user->getKey(), $contactId);
        if ($row === null) {
            return ['status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        [$type, $groupId] = self::ownerOf($row);
        if ($no = $this->refusal($user, $type, $groupId)) {
            return $no;
        }
        $fields = $this->clean($d);
        if ($fields !== []) {
            DB::table('crm_contacts')->where('id', $row->id)->update($fields + ['updated_at' => now()]);
        }

        return null;
    }

    /**
     * Takes one contact out of the list of a group.
     *
     * @return array{status: int, message: string}|null
     */
    public function remove(User $user, string $contactId): ?array
    {
        $row = $this->find((string) $user->getKey(), $contactId);
        if ($row === null) {
            return ['status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        [$type, $groupId] = self::ownerOf($row);
        if ($no = $this->refusal($user, $type, $groupId)) {
            return $no;
        }
        DB::table('crm_contacts')->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /**
     * Copies one group contact to the person's own list. The copy is the person's own row. It
     * stays when the person leaves the group, and it does not change when the group row changes.
     *
     * @return array{status: int, message: string}|array{id: string}
     */
    public function copyToMine(User $user, string $contactId): array
    {
        $uid = (string) $user->getKey();
        $row = $this->find($uid, $contactId);
        if ($row === null) {
            return ['status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        [$type, $groupId] = self::ownerOf($row);
        $id = (string) Str::uuid();
        DB::table('crm_contacts')->insert($this->fieldsOf($row) + ['id' => $id, 'user_id' => $uid,
            'copied_from_id' => (string) $row->id, 'copied_from_label' => mb_substr($this->names($this->owners($uid))[$type][$groupId] ?? '', 0, 200),
            'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id];
    }

    /**
     * Offers one of the person's own contacts to the list of a group. The group gets a copy. The
     * copy names the person who offered it and never points at the private row.
     *
     * @return array{status: int, message: string}|array{id: string}
     */
    public function offer(User $user, string $ownContactId, string $type, string $groupId): array
    {
        $uid = (string) $user->getKey();
        $own = Str::isUuid($ownContactId) ? DB::table('crm_contacts')->where('id', $ownContactId)->where('user_id', $uid)->whereNull('deleted_at')->first() : null;
        if ($own === null) {
            return ['status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        if ($no = $this->refusal($user, $type, $groupId)) {
            return $no;
        }
        // One row read by its key. The users table is never scanned.
        $person = DB::table('users')->where('id', $uid)->first(['name', 'display_name']);
        $by = trim((string) (($person->display_name ?? null) ?: ($person->name ?? '')));
        $id = (string) Str::uuid();
        DB::table('crm_contacts')->insert($this->fieldsOf($own) + ['id' => $id, 'user_id' => null, $type.'_id' => $groupId,
            'copied_from_id' => null, 'copied_from_label' => $by !== '' ? mb_substr($by, 0, 200) : null,
            'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id];
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /**
     * Why this person cannot change the list of this group, or null when they can. A person who
     * does not read the list gets the same answer as for a list that does not exist.
     *
     * @return array{status: int, message: string}|null
     */
    private function refusal(User $user, string $type, string $groupId): ?array
    {
        if (! $this->ready() || ! $this->reads((string) $user->getKey(), $type, $groupId)) {
            return ['status' => 404, 'message' => __(self::LIST_NOT_FOUND)];
        }
        if (! $this->edits($user, $type, $groupId)) {
            return ['status' => 403, 'message' => $type === 'household' ? __(self::HOUSEHOLD_READS_ONLY) : __(self::OFFICERS_ONLY)];
        }

        return null;
    }

    /** @return array{0: string, 1: string} the type and the id of the group that owns a row */
    private static function ownerOf(object $row): array
    {
        return ($row->household_id ?? null) !== null ? ['household', (string) $row->household_id] : ['organization', (string) $row->organization_id];
    }

    /**
     * The fields of a contact as they are stored: the phone as + and digits, the tags as JSON.
     * Only the fields of a contact pass.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function clean(array $d): array
    {
        $d = array_intersect_key($d, array_flip(self::FIELDS));
        if (array_key_exists('phone', $d)) {
            $d['phone'] = ! empty($d['phone']) ? CrmApiController::phone((string) $d['phone']) : null;
        }
        if (array_key_exists('tags', $d)) {
            $d['tags'] = is_array($d['tags']) ? json_encode(array_values($d['tags'])) : null;
        }
        if (array_key_exists('contact_class', $d) && $d['contact_class'] === null) {
            $d['contact_class'] = 'standard';
        }

        return $d;
    }

    /**
     * The fields of a stored row, ready to store again. The tags are already JSON.
     *
     * @return array<string, mixed>
     */
    private function fieldsOf(object $row): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = $row->{$field} ?? null;
        }
        $out['contact_class'] = $out['contact_class'] ?? 'standard';

        return $out;
    }

    /**
     * The names of the households and organizations, by id. One read for each type, by key.
     *
     * @param  array{household: list<string>, organization: list<string>}  $owners
     * @return array{household: array<string, string>, organization: array<string, string>}
     */
    private function names(array $owners): array
    {
        $out = ['household' => [], 'organization' => []];
        if ($owners['household'] !== [] && $this->has('households')) {
            foreach (DB::table('households')->whereIn('id', $owners['household'])->pluck('name', 'id') as $id => $name) {
                $out['household'][(string) $id] = (string) $name;
            }
        }
        if ($owners['organization'] !== [] && $this->has('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', $owners['organization'])->pluck('name', 'id') as $id => $name) {
                $out['organization'][(string) $id] = (string) $name;
            }
        }

        return $out;
    }

    /** True when the table exists, and the column when one is named. The answer is kept for the life of this object. */
    private function has(string $table, ?string $column = null): bool
    {
        $key = $table.':'.($column ?? '');

        return $this->schema[$key] ??= $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }
}
