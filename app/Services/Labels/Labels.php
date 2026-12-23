<?php

namespace App\Services\Labels;

use App\Services\Credentials\CredentialAccess;
use App\Services\Sharing\Audience;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Labels, tags and projects (W-0604). One model for all three.
 *
 * A label belongs to one person or to one organization. A person reads their own labels and the
 * labels of the organizations they belong to. A person changes their own labels. The agent of an
 * organization changes the labels of that organization.
 *
 * A label never opens an item to anybody. Every read of items goes through the same owner rule
 * as the list of that kind, in the query. A label only narrows what the person already sees.
 */
class Labels
{
    /** The kinds of label. A project is a label that also holds a description and two dates. */
    public const KINDS = ['label', 'tag', 'project'];

    /** The kinds of item a label goes on. */
    public const ITEM_KINDS = ['note', 'contact', 'task', 'mail', 'media'];

    /** The most labels one person reads in one list. */
    public const MAX_LABELS = 500;

    /** The most items of one kind the project page reads. */
    public const PAGE = 50;

    /** The most item keys one lookup accepts. */
    public const MAX_KEYS = 200;

    private const NOBODY = '00000000-0000-0000-0000-000000000000';

    private const AUDIO = ['mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac'];

    private const IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private ?bool $ready = null;

    /** @var array<string, array{read: list<string>, manage: list<string>}> the organizations of a person, read once per request */
    private array $orgs = [];

    public function __construct(private readonly CredentialAccess $access, private readonly Audience $audience) {}

    /** True when the label tables exist on this box. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('labels') && Schema::hasTable('label_items');
    }

    // ── Labels ───────────────────────────────────────────────────────────────────────────────

    /**
     * Every label the person reads: their own, and those of their organizations. One bounded query.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, ?string $kind = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = $this->visible($userId)
            ->when($kind !== null && in_array($kind, self::KINDS, true), fn ($q) => $q->where('kind', $kind))
            ->orderBy('kind')->orderBy('name')->limit(self::MAX_LABELS)->get();
        $names = [];

        return $rows->map(function ($row) use ($userId, &$names) {
            $ownerKey = $row->owner_type.':'.$row->owner_id;
            // The name of an organization is read once for all of its labels.
            if ($row->owner_type === 'organization' && ! isset($names[$ownerKey])) {
                $names[$ownerKey] = $this->access->ownerLabel('organization', (string) $row->owner_id);
            }

            return $this->shape($row, $userId) + ['owner_label' => $row->owner_type === 'organization' ? $names[$ownerKey] : null];
        })->all();
    }

    /** One label the person reads, or null. */
    public function find(string $userId, ?string $id): ?object
    {
        if (! $this->ready() || $id === null || ! Str::isUuid($id)) {
            return null;
        }

        return $this->visible($userId)->where('id', $id)->first();
    }

    /** May this person change or remove this label? */
    public function manages(string $userId, object $label): bool
    {
        if ($label->owner_type === 'user') {
            return (string) $label->owner_id === $userId;
        }

        return $label->owner_type === 'organization' && in_array((string) $label->owner_id, $this->orgsOf($userId)['manage'], true);
    }

    /**
     * The owners the person can make a label for: the person, and each organization they are the agent of.
     *
     * @return list<array{type: string, id: string, label: ?string}>
     */
    public function owners(string $userId): array
    {
        $out = [['type' => 'user', 'id' => $userId, 'label' => null]];
        foreach ($this->orgsOf($userId)['manage'] as $orgId) {
            $out[] = ['type' => 'organization', 'id' => $orgId, 'label' => $this->access->ownerLabel('organization', $orgId)];
        }

        return $out;
    }

    /**
     * Makes a label. Returns the new row, or a sentence that says why it was refused.
     *
     * @param  array<string, mixed>  $data  kind, name, color, description, starts_on, ends_on, owner_type, owner_id
     */
    public function create(string $userId, array $data): object|string
    {
        if (! $this->ready()) {
            return __('Labels are not set up on this box yet.');
        }
        $ownerType = (string) ($data['owner_type'] ?? 'user');
        $ownerId = $ownerType === 'user' ? $userId : (string) ($data['owner_id'] ?? '');
        if ($ownerType === 'organization' && ! in_array($ownerId, $this->orgsOf($userId)['manage'], true)) {
            return __('Only the agent of an organization makes labels for it.');
        }
        if (! in_array($ownerType, ['user', 'organization'], true)) {
            return __('Choose yourself or one of your organizations.');
        }
        $kind = (string) ($data['kind'] ?? 'label');
        $name = trim((string) ($data['name'] ?? ''));
        if (! in_array($kind, self::KINDS, true) || $name === '') {
            return __('Give the label a name.');
        }
        if ($this->taken($ownerType, $ownerId, $kind, $name, null)) {
            return __('There is already one with that name.');
        }
        $id = (string) Str::uuid();
        DB::table('labels')->insert([
            'id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'kind' => $kind, 'name' => $name,
            'color' => $data['color'] ?? null,
            // Only a project holds a description and dates.
            'description' => $kind === 'project' ? ($data['description'] ?? null) : null,
            'starts_on' => $kind === 'project' ? ($data['starts_on'] ?? null) : null,
            'ends_on' => $kind === 'project' ? ($data['ends_on'] ?? null) : null,
            'status' => 'active', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('labels')->where('id', $id)->first();
    }

    /**
     * Changes a label the person manages. Returns the row, or a sentence, or null when there is no such label.
     *
     * @param  array<string, mixed>  $data  any of name, color, description, starts_on, ends_on, status
     */
    public function update(string $userId, string $id, array $data): object|string|null
    {
        $label = $this->find($userId, $id);
        if ($label === null) {
            return null;
        }
        if (! $this->manages($userId, $label)) {
            return __('You cannot change this one.');
        }
        $set = [];
        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                return __('Give the label a name.');
            }
            if ($this->taken((string) $label->owner_type, (string) $label->owner_id, (string) $label->kind, $name, (string) $label->id)) {
                return __('There is already one with that name.');
            }
            $set['name'] = $name;
        }
        foreach (['color', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $set[$field] = $data[$field];
            }
        }
        if ($label->kind === 'project') {
            foreach (['description', 'starts_on', 'ends_on'] as $field) {
                if (array_key_exists($field, $data)) {
                    $set[$field] = $data[$field];
                }
            }
        }
        // The end date of a project is never before its start date. Both dates are year-month-day text.
        $starts = array_key_exists('starts_on', $set) ? $set['starts_on'] : $label->starts_on;
        $ends = array_key_exists('ends_on', $set) ? $set['ends_on'] : $label->ends_on;
        if ($starts && $ends && substr((string) $ends, 0, 10) < substr((string) $starts, 0, 10)) {
            return __('The end date is before the start date.');
        }
        // A label always has a status. An empty one is left as it was.
        if (array_key_exists('status', $set) && ! in_array($set['status'], ['active', 'archived'], true)) {
            unset($set['status']);
        }
        if ($set !== []) {
            DB::table('labels')->where('id', $label->id)->update($set + ['updated_at' => now()]);
        }

        return DB::table('labels')->where('id', $label->id)->first();
    }

    /** Removes a label and takes it off every item. The items stay. Returns a sentence when refused, null when there is no such label, true when done. */
    public function remove(string $userId, string $id): bool|string|null
    {
        $label = $this->find($userId, $id);
        if ($label === null) {
            return null;
        }
        if (! $this->manages($userId, $label)) {
            return __('You cannot remove this one.');
        }
        DB::transaction(function () use ($label) {
            DB::table('label_items')->where('label_id', $label->id)->delete();
            DB::table('labels')->where('id', $label->id)->delete();
        });

        return true;
    }

    // ── A label on an item ───────────────────────────────────────────────────────────────────

    /**
     * Puts a label on an item. The person must read the label and must see the item.
     * Returns a sentence when refused, null when the label or the item is not found, true when done.
     */
    public function attach(string $userId, string $labelId, string $kind, string $key): bool|string|null
    {
        $label = $this->find($userId, $labelId);
        if ($label === null || ! in_array($kind, self::ITEM_KINDS, true)) {
            return null;
        }
        if ($label->status !== 'active') {
            return __('This one is put away. Bring it back first.');
        }
        $row = ['label_id' => $label->id, 'item_kind' => $kind];
        if ($kind === 'media') {
            $path = $this->cleanPath($key);
            if ($path === null) {
                return __('That file was not found.');
            }
            $row += ['item_key' => hash('sha256', $path), 'item_id' => null, 'item_path' => $path];
        } else {
            if (! Str::isUuid($key) || ! $this->sees($userId, $kind, $key)) {
                return null;
            }
            $row += ['item_key' => strtolower($key), 'item_id' => strtolower($key), 'item_path' => null];
        }
        // The unique key of the table keeps one row for each label and item. A second add at the same moment changes nothing.
        DB::table('label_items')->insertOrIgnore($row + ['id' => (string) Str::uuid(), 'added_by' => $userId, 'created_at' => now()]);

        return true;
    }

    /**
     * Takes a label off an item. The person who put it there does this, and so does a person who
     * manages the label. Returns null when there is nothing to take off.
     */
    public function detach(string $userId, string $labelId, string $kind, string $key): ?bool
    {
        $label = $this->find($userId, $labelId);
        if ($label === null || ! in_array($kind, self::ITEM_KINDS, true)) {
            return null;
        }
        $itemKey = $this->itemKey($kind, $key);
        if ($itemKey === null) {
            return null;
        }
        $n = DB::table('label_items')->where('label_id', $label->id)->where('item_kind', $kind)->where('item_key', $itemKey)
            ->when(! $this->manages($userId, $label), fn ($q) => $q->where('added_by', $userId))->delete();

        return $n > 0 ? true : null;
    }

    /**
     * The labels on each of the given items, for the rows a list shows. One query for the whole list.
     * Only labels the person reads are in the answer. A media file shows the labels the person put on it.
     *
     * @param  list<string>  $keys  item ids, or media paths
     * @return array<string, list<string>> label ids by the key that was asked
     */
    public function lookup(string $userId, string $kind, array $keys): array
    {
        if (! $this->ready() || ! in_array($kind, self::ITEM_KINDS, true)) {
            return [];
        }
        $asked = [];
        foreach (array_slice(array_values($keys), 0, self::MAX_KEYS) as $key) {
            $itemKey = is_string($key) ? $this->itemKey($kind, $key) : null;
            if ($itemKey !== null) {
                $asked[$itemKey] = $key;
            }
        }
        if ($asked === []) {
            return [];
        }
        $orgs = $this->orgsOf($userId)['read'] ?: [self::NOBODY];
        $rows = DB::table('label_items as li')->join('labels as l', 'l.id', '=', 'li.label_id')
            ->where('li.item_kind', $kind)->whereIn('li.item_key', array_keys($asked))
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('l.owner_type', 'user')->where('l.owner_id', $userId))
                ->orWhere(fn ($w) => $w->where('l.owner_type', 'organization')->whereIn('l.owner_id', $orgs)))
            ->when($kind === 'media', fn ($q) => $q->where('li.added_by', $userId))
            ->limit(self::MAX_KEYS * 20)->get(['li.item_key', 'li.label_id']);
        $out = [];
        foreach ($rows as $row) {
            $out[$asked[$row->item_key]][] = (string) $row->label_id;
        }

        return $out;
    }

    // ── The filter of a list ─────────────────────────────────────────────────────────────────

    /**
     * Narrows a list query to the items that carry one label. The list query keeps its own owner
     * rule, so this never shows an item the person could not see before. No label id: no change.
     * A label the person does not read gives an empty list.
     */
    public function narrow(Builder $query, string $userId, mixed $labelId, string $kind, string $column = 'id'): Builder
    {
        if ($labelId === null || $labelId === '') {
            return $query;
        }
        $label = is_string($labelId) ? $this->find($userId, $labelId) : null;
        if ($label === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($column, fn ($sub) => $sub->select('item_id')->from('label_items')
            ->where('label_id', $label->id)->where('item_kind', $kind)->whereNotNull('item_id'));
    }

    /**
     * The media files the person put under one label, in the shape the media list shows.
     *
     * @return list<array<string, mixed>>
     */
    public function media(string $userId, ?string $labelId, int $limit = 200): array
    {
        $label = $this->find($userId, $labelId);
        if ($label === null) {
            return [];
        }

        // W-0607: a file in a locked library is left out while the locked area is closed.
        $locked = app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck($userId);

        return DB::table('label_items')->where('label_id', $label->id)->where('item_kind', 'media')->where('added_by', $userId)
            ->orderBy('item_path')->limit(max(1, min($limit, 500)))->pluck('item_path')
            ->reject(fn ($path) => $locked((string) $path))->values()
            ->map(fn ($path) => $this->mediaItem((string) $path))->all();
    }

    // ── The project page ─────────────────────────────────────────────────────────────────────

    /**
     * The items of all five kinds under one label. One bounded query per kind, each with the
     * owner rule of that kind in the query.
     *
     * @return array{notes: list<object>, tasks: list<object>, contacts: list<object>, mail: list<object>, media: list<array<string, mixed>>}
     */
    public function items(string $userId, object $label, int $perKind = self::PAGE): array
    {
        $perKind = max(1, min($perKind, 200));
        $households = $this->audience->households($userId);
        $openNotes = $this->audience->readable($userId, 'note');
        $openLists = $this->audience->readable($userId, 'task_list');
        $openContacts = $this->audience->readable($userId, 'contact');
        $under = fn (string $kind) => DB::table('label_items as li')->where('li.label_id', $label->id)->where('li.item_kind', $kind);

        return [
            'notes' => $under('note')->join('personal_notes as n', 'n.id', '=', 'li.item_id')->whereNull('n.deleted_at')
                ->where(fn ($w) => $w->where('n.user_id', $userId)->orWhereIn('n.household_id', $households)->orWhereIn('n.id', $openNotes))
                // W-0607: a locked note, or a note in a locked folder, is left out while the locked area is closed.
                ->tap(fn ($q) => \App\Support\LockedArea::exclude($q, request(), $userId, 'note', 'n.id', 'n.user_id'))
                ->orderByDesc('n.updated_at')->limit($perKind)->get(['n.id', 'n.title', 'n.body', 'n.section', 'n.status', 'n.updated_at'])->all(),
            'tasks' => $under('task')->join('personal_tasks as t', 't.id', '=', 'li.item_id')->whereNull('t.deleted_at')
                ->where(fn ($w) => $w->where('t.user_id', $userId)->orWhereIn('t.project_id', $openLists))
                ->orderBy('t.status')->orderBy('t.priority')->limit($perKind)->get(['t.id', 't.title', 't.status', 't.priority', 't.due_at'])->all(),
            'contacts' => $under('contact')->join('crm_contacts as c', 'c.id', '=', 'li.item_id')->whereNull('c.deleted_at')
                ->where(fn ($w) => $w->where('c.user_id', $userId)->orWhereIn('c.id', $openContacts))
                ->orderBy('c.name')->limit($perKind)->get(['c.id', 'c.name', 'c.organization', 'c.email', 'c.phone'])->all(),
            'mail' => $under('mail')->join('mail_messages as m', 'm.id', '=', 'li.item_id')->whereNull('m.deleted_at')
                ->where('m.user_id', $userId)
                ->orderByDesc('m.received_at')->limit($perKind)->get(['m.id', 'm.account', 'm.from_name', 'm.from_email', 'm.subject', 'm.preview', 'm.received_at', 'm.is_read'])->all(),
            'media' => $this->media($userId, (string) $label->id, $perKind),
        ];
    }

    /** One label in the shape the pages read. */
    public function shape(object $row, string $userId): array
    {
        return [
            'id' => (string) $row->id, 'kind' => (string) $row->kind, 'name' => (string) $row->name, 'color' => $row->color,
            'description' => $row->description, 'starts_on' => $row->starts_on ? substr((string) $row->starts_on, 0, 10) : null,
            'ends_on' => $row->ends_on ? substr((string) $row->ends_on, 0, 10) : null, 'status' => (string) $row->status,
            'owner_type' => (string) $row->owner_type, 'owner_id' => (string) $row->owner_id, 'can_edit' => $this->manages($userId, $row),
        ];
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** The labels the person reads: their own, and those of the organizations they belong to. */
    private function visible(string $userId): Builder
    {
        $orgs = $this->orgsOf($userId)['read'] ?: [self::NOBODY];

        return DB::table('labels')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('owner_type', 'user')->where('owner_id', $userId))
            ->orWhere(fn ($w) => $w->where('owner_type', 'organization')->whereIn('owner_id', $orgs)));
    }

    /** @return array{read: list<string>, manage: list<string>} */
    private function orgsOf(string $userId): array
    {
        return $this->orgs[$userId] ??= [
            'read' => $this->access->organizationsOf($userId),
            'manage' => $this->access->organizationsManagedBy($userId),
        ];
    }

    private function taken(string $ownerType, string $ownerId, string $kind, string $name, ?string $exceptId): bool
    {
        return DB::table('labels')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('kind', $kind)->where('name', $name)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }

    /** Does the person see this item? The same rule as the list of that kind. */
    private function sees(string $userId, string $kind, string $id): bool
    {
        if ($kind === 'mail') {
            return DB::table('mail_messages')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->exists();
        }
        $table = ['note' => 'personal_notes', 'task' => 'personal_tasks', 'contact' => 'crm_contacts'][$kind] ?? null;
        if ($table === null) {
            return false;
        }
        $row = DB::table($table)->where('id', $id)->whereNull('deleted_at')->first();
        if ($row === null) {
            return false;
        }
        if ((string) $row->user_id === $userId) {
            return true;
        }

        return match ($kind) {
            'note' => $this->audience->may($userId, 'note', $id),
            'contact' => $this->audience->may($userId, 'contact', $id),
            'task' => ! empty($row->project_id) && $this->audience->may($userId, 'task_list', (string) $row->project_id),
            default => false,
        };
    }

    /** The stored key of an item: the id in lower case, or the SHA-256 of a media path. Null when the key is not valid. */
    private function itemKey(string $kind, string $key): ?string
    {
        if ($kind === 'media') {
            $path = $this->cleanPath($key);

            return $path === null ? null : hash('sha256', $path);
        }

        return Str::isUuid($key) ? strtolower($key) : null;
    }

    /** A path inside the media folder, without a leading slash. Null for an empty path or one that climbs out. */
    private function cleanPath(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '' || strlen($path) > 1000 || str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return null;
        }

        return $path;
    }

    /** One media file in the shape of the media list. The kind comes from the file ending. */
    private function mediaItem(string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return ['art' => null, 'name' => basename($path), 'dir' => false, 'path' => $path,
            'kind' => in_array($ext, self::AUDIO, true) ? 'audio' : (in_array($ext, self::IMAGE, true) ? 'image' : 'video')];
    }
}
