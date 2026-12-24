<?php

namespace App\Services\Organizations;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Household\HouseholdFiles;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Tasks\TaskActor;
use App\Services\Tasks\TaskBook;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-0603 - what an organization owns: calendars, task lists, notes, files and media libraries.
 *
 * A calendar, a task list or a note of an organization is a row of the same table a person's
 * own rows live in. Its organization_id names the owner and its user_id is empty, so no read of
 * "my rows" returns it. The events of such a calendar and the tasks of such a list have an empty
 * user_id too. Files and media libraries have their own two tables.
 *
 * Who sees: a person who belongs to the organization at the moment of the read. That is an active
 * member, the agent, or a person who holds the documents task for it. Every answer here is read
 * from the tables at that moment and nothing is remembered, so a person who leaves loses sight at once.
 *
 * Who changes: an officer. That is the agent of the organization, or a person the agent gave the
 * documents task (OrgDelegationService::mayPerform decides).
 *
 * A sub-organization is an organization of its own here. The members of its parent do not see
 * what it owns unless they are also its members.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class OrgAssets
{
    public const KINDS = ['calendar', 'task_list', 'note', 'file', 'media_library'];

    /** The table of each kind that lives beside a person's own rows, and whether its rows are soft-deleted. */
    private const OWNED = [
        'calendar' => ['personal_calendars', false],
        'task_list' => ['task_projects', false],
        'note' => ['personal_notes', true],
        // Lane group-contacts (W-0682): the contact list of an organization. GroupContacts adds and changes its rows.
        'contact' => ['crm_contacts', true],
    ];

    /** The source a calendar of an organization carries. It is never picked as a person's own default calendar. */
    public const CALENDAR_SOURCE = 'organization';

    /** The folder an import on the box fills, inside the folder of the organization. */
    private const IMPORTED = 'Imported/';

    /** The most rows one list read takes, and the most organizations read for one person. */
    private const LIMIT = 500;

    private const ORG_LIMIT = 200;

    private const OFFICERS_ONLY = 'Only an officer of the organization does this.';

    private const NOT_FOUND = 'That item was not found.';

    /** Which tables and columns this node has. */
    private array $schema = [];

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /**
     * The organizations whose assets this person sees right now.
     *
     * @return list<string>
     */
    public function orgsOf(string $userId): array
    {
        return $this->belongs($userId, null);
    }

    /** Does this person belong to this organization right now? */
    public function sees(string $userId, string $organizationId): bool
    {
        return Str::isUuid($organizationId) && $this->belongs($userId, $organizationId) !== [];
    }

    /** Is this person an officer of this organization right now? */
    public function mayManage(User $user, string $organizationId): bool
    {
        $org = $this->org($organizationId);
        if ($org === null) {
            return false;
        }
        if (($org->agent_user_id ?? null) !== null && (string) $org->agent_user_id === (string) $user->getKey()) {
            return true;
        }
        if (! $this->has('org_staff_grants')) {
            return false;
        }

        return app(OrgDelegationService::class)->mayPerform($organizationId, $user, StaffTask::DOCUMENTS);
    }

    // ── What the normal lists read ───────────────────────────────────────────────────────────

    /**
     * The ids of the calendars, task lists or notes that the person's organizations own.
     * Audience::readable() adds them to what other people let the person see.
     *
     * @return list<string>
     */
    public function readable(string $userId, string $kind): array
    {
        $def = self::OWNED[$kind] ?? null;
        if ($def === null || ! $this->has($def[0], 'organization_id')) {
            return [];
        }
        $orgs = $this->orgsOf($userId);
        if ($orgs === []) {
            return [];
        }

        return DB::table($def[0])->whereIn('organization_id', $orgs)
            ->when($def[1], fn ($q) => $q->whereNull('deleted_at'))
            ->limit(self::LIMIT)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    /**
     * The person's organizations by name, with the files and media libraries they own. The pages
     * that list calendars, tasks and notes use the names to say who owns a row.
     *
     * @return array{organizations: list<array{id: string, name: string}>, files: list<array<string, mixed>>, media_libraries: list<array<string, mixed>>}
     */
    public function mine(string $userId): array
    {
        $out = ['organizations' => [], 'files' => [], 'media_libraries' => []];
        $orgs = $this->orgsOf($userId);
        if ($orgs === []) {
            return $out;
        }
        $names = DB::table('organizations')->whereIn('id', $orgs)->orderBy('name')->pluck('name', 'id');
        foreach ($names as $id => $name) {
            $out['organizations'][] = ['id' => (string) $id, 'name' => (string) $name];
        }
        if (! $this->has('organization_files') || ! $this->has('organization_media_libraries')) {
            return $out;
        }
        $files = DB::table('organization_files')->whereIn('organization_id', $orgs)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderBy('name')->limit(self::LIMIT)->get();
        $libraries = DB::table('organization_media_libraries')->whereIn('organization_id', $orgs)->whereNull('deleted_at')
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'organization_id', 'name']);
        $inLibrary = $files->whereNotNull('library_id')->groupBy('library_id');
        foreach ($files->whereNull('library_id') as $f) {
            $out['files'][] = $this->fileRow($f) + ['owner' => (string) ($names[$f->organization_id] ?? '')];
        }
        foreach ($libraries as $l) {
            $out['media_libraries'][] = ['id' => (string) $l->id, 'name' => (string) $l->name, 'organization_id' => (string) $l->organization_id,
                'owner' => (string) ($names[$l->organization_id] ?? ''),
                'items' => collect($inLibrary->get($l->id, []))->map(fn ($f) => $this->fileRow($f))->values()->all()];
        }

        return $out;
    }

    /**
     * Everything one organization owns, as its page shows it. Null when the person does not
     * belong to the organization, or the organization does not stand.
     *
     * @return array<string, mixed>|null
     */
    public function view(User $user, string $organizationId): ?array
    {
        $org = $this->org($organizationId);
        if ($org === null || ! $this->sees((string) $user->getKey(), $organizationId)) {
            return null;
        }
        $out = [
            'organization' => ['id' => (string) $org->id, 'name' => (string) $org->name],
            'can_manage' => $this->mayManage($user, $organizationId),
            'max_mb' => (int) config('household.files.max_mb', 25),
            'types' => array_keys((array) config('household.files.types', [])),
            'media_types' => $this->mediaEndings(),
            'calendars' => [], 'task_lists' => [], 'notes' => [], 'files' => [], 'media_libraries' => [],
        ];
        if (! $this->ready()) {
            return $out;
        }
        $calendars = DB::table('personal_calendars')->where('organization_id', $organizationId)->orderBy('name')->limit(100)->get(['id', 'name']);
        $events = $calendars->isEmpty() ? collect() : DB::table('personal_events')->whereIn('calendar_id', $calendars->pluck('id')->all())
            ->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('ends_at', '>=', CarbonImmutable::now('UTC')->subDay()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->limit(self::LIMIT)->get(['id', 'calendar_id', 'title', 'starts_at', 'ends_at', 'location'])->groupBy('calendar_id');
        foreach ($calendars as $c) {
            $out['calendars'][] = ['id' => (string) $c->id, 'name' => (string) $c->name,
                'items' => collect($events->get($c->id, []))->map(fn ($e) => ['id' => (string) $e->id, 'title' => (string) $e->title,
                    'starts_at' => (string) $e->starts_at, 'ends_at' => (string) $e->ends_at, 'location' => $e->location])->values()->all()];
        }
        $lists = DB::table('task_projects')->where('organization_id', $organizationId)->orderBy('name')->limit(100)->get(['id', 'name']);
        $tasks = $lists->isEmpty() ? collect() : DB::table('personal_tasks')->whereIn('project_id', $lists->pluck('id')->all())
            ->whereNull('deleted_at')->where('status', 'open')
            ->orderBy('created_at')->limit(self::LIMIT)->get(['id', 'project_id', 'title', 'due_at'])->groupBy('project_id');
        foreach ($lists as $l) {
            $out['task_lists'][] = ['id' => (string) $l->id, 'name' => (string) $l->name,
                'items' => collect($tasks->get($l->id, []))->map(fn ($t) => ['id' => (string) $t->id, 'title' => (string) $t->title,
                    'due_at' => $t->due_at !== null ? (string) $t->due_at : null])->values()->all()];
        }
        $out['notes'] = DB::table('personal_notes')->where('organization_id', $organizationId)->whereNull('deleted_at')->where('status', 'active')
            ->orderByDesc('updated_at')->limit(200)->get(['id', 'title', 'body', 'updated_at'])
            ->map(fn ($n) => ['id' => (string) $n->id, 'title' => $n->title, 'body' => (string) $n->body, 'updated_at' => (string) $n->updated_at])->all();
        $files = DB::table('organization_files')->where('organization_id', $organizationId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderBy('name')->limit(self::LIMIT)->get();
        $out['files'] = $files->whereNull('library_id')->map(fn ($f) => $this->fileRow($f))->values()->all();
        $inLibrary = $files->whereNotNull('library_id')->groupBy('library_id');
        $libraries = DB::table('organization_media_libraries')->where('organization_id', $organizationId)->whereNull('deleted_at')
            ->orderBy('name')->limit(100)->get(['id', 'name']);
        foreach ($libraries as $l) {
            $out['media_libraries'][] = ['id' => (string) $l->id, 'name' => (string) $l->name,
                'items' => collect($inLibrary->get($l->id, []))->map(fn ($f) => $this->fileRow($f))->values()->all()];
        }

        return $out;
    }

    /** One file of the organization, or null. The caller checks that the person sees the organization. */
    public function file(string $organizationId, string $fileId): ?object
    {
        if (! $this->has('organization_files') || ! Str::isUuid($fileId)) {
            return null;
        }

        return DB::table('organization_files')->where('organization_id', $organizationId)->where('id', $fileId)->whereNull('deleted_at')->first();
    }

    public function disk(): string
    {
        return (string) config('household.files.disk', 'local');
    }

    // ── What an officer does ─────────────────────────────────────────────────────────────────

    /**
     * An officer makes one asset of the organization: a calendar, a task list, a note, a file or
     * a media library.
     *
     * @param  array<string, mixed>  $d  name for a calendar, a list or a library; title and body for a note; name for a file (optional)
     */
    public function add(User $user, string $organizationId, string $kind, array $d, ?UploadedFile $file = null): ?string
    {
        if (! in_array($kind, self::KINDS, true)) {
            return __('Choose a calendar, a task list, a note, a file or a media library.');
        }
        if ($problem = $this->refusal($user, $organizationId)) {
            return $problem;
        }
        $now = now();
        $name = trim((string) ($d['name'] ?? ''));
        if ($kind === 'file') {
            return $file === null ? __('Choose a file first.') : $this->store($user, $organizationId, null, $file, $name);
        }
        if ($kind === 'note') {
            $body = trim((string) ($d['body'] ?? ''));
            if ($body === '') {
                return __('Write the note first.');
            }
            $title = trim((string) ($d['title'] ?? ''));
            DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => null, 'organization_id' => $organizationId, 'section' => 'note',
                'title' => $title !== '' ? mb_substr($title, 0, 200) : null, 'body' => mb_substr($body, 0, 20000), 'created_at' => $now, 'updated_at' => $now]);

            return null;
        }
        if ($name === '') {
            return __('Give it a name first.');
        }
        $row = ['id' => (string) Str::uuid(), 'organization_id' => $organizationId, 'created_at' => $now, 'updated_at' => $now];
        match ($kind) {
            'calendar' => DB::table('personal_calendars')->insert($row + ['user_id' => null, 'name' => mb_substr($name, 0, 80), 'source' => self::CALENDAR_SOURCE]),
            'task_list' => DB::table('task_projects')->insert($row + ['user_id' => null, 'name' => mb_substr($name, 0, 120)]),
            'media_library' => DB::table('organization_media_libraries')->insert($row + ['name' => mb_substr($name, 0, 120), 'created_by' => (string) $user->getKey()]),
        };

        return null;
    }

    /**
     * An officer puts one thing into an asset: an event into a calendar, a task into a task list,
     * or a sound or video file into a media library.
     *
     * @param  array<string, mixed>  $d  title, starts_at, ends_at and location for an event; title and due_at for a task; name for a media file (optional)
     */
    public function addItem(User $user, string $organizationId, string $kind, string $parentId, array $d, ?UploadedFile $file = null): ?string
    {
        if (! in_array($kind, ['calendar', 'task_list', 'media_library'], true)) {
            return __('Nothing is added to this kind of item.');
        }
        if ($problem = $this->refusal($user, $organizationId)) {
            return $problem;
        }
        if (! $this->owns($organizationId, $kind, $parentId)) {
            return __(self::NOT_FOUND);
        }
        if ($kind === 'media_library') {
            if ($file === null) {
                return __('Choose a file first.');
            }
            $name = HouseholdFiles::safeName(trim((string) ($d['name'] ?? '')) !== '' ? (string) $d['name'] : (string) $file->getClientOriginalName());
            if (PersonalMediaFolder::kind($name) === null) {
                return __('A media library keeps sound and video files only.');
            }

            return $this->store($user, $organizationId, $parentId, $file, $name);
        }
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '') {
            return __('Give it a title first.');
        }
        $now = now();
        if ($kind === 'task_list') {
            $due = $this->stamp($d['due_at'] ?? null);
            $task = (string) Str::uuid();
            DB::table('personal_tasks')->insert(['id' => $task, 'user_id' => null, 'project_id' => $parentId, 'title' => mb_substr($title, 0, 240),
                'due_at' => $due, 'created_at' => $now, 'updated_at' => $now]);
            // W-1109: the task takes the next number of its list, and its history names who added it.
            app(TaskBook::class)->number($parentId, $task);
            app(TaskBook::class)->log($task, $parentId, TaskActor::person((string) $user->getKey()), [['f' => 'added']], null);

            return null;
        }
        $starts = $this->stamp($d['starts_at'] ?? null);
        $ends = $this->stamp($d['ends_at'] ?? null);
        if ($starts === null || $ends === null || $ends <= $starts) {
            return __('Give a start and an end. The end must be after the start.');
        }
        $location = trim((string) ($d['location'] ?? ''));
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => null, 'calendar_id' => $parentId, 'title' => mb_substr($title, 0, 200),
            'starts_at' => $starts, 'ends_at' => $ends, 'location' => $location !== '' ? mb_substr($location, 0, 200) : null,
            'created_at' => $now, 'updated_at' => $now]);

        return null;
    }

    /**
     * An officer removes one asset, or one thing inside an asset. $kind is one of KINDS, or
     * "event" or "task". A calendar leaves with its events, a task list with its tasks, and a
     * media library with its files.
     */
    public function remove(User $user, string $organizationId, string $kind, string $id): ?string
    {
        if ($problem = $this->refusal($user, $organizationId)) {
            return $problem;
        }
        if (! Str::isUuid($id)) {
            return __(self::NOT_FOUND);
        }
        $now = now();
        if ($kind === 'event' || $kind === 'task') {
            [$table, $parentTable, $column] = $kind === 'event' ? ['personal_events', 'personal_calendars', 'calendar_id'] : ['personal_tasks', 'task_projects', 'project_id'];
            $done = DB::table($table)->where('id', $id)->whereNull('deleted_at')
                ->whereIn($column, fn ($q) => $q->select('id')->from($parentTable)->where('organization_id', $organizationId))
                ->update(['deleted_at' => $now, 'updated_at' => $now]);

            return $done > 0 ? null : __(self::NOT_FOUND);
        }
        if ($kind === 'file') {
            $row = $this->file($organizationId, $id);
            if ($row === null) {
                return __(self::NOT_FOUND);
            }
            $this->dropFiles([$row]);

            return null;
        }
        if (! in_array($kind, self::KINDS, true) || ! $this->owns($organizationId, $kind, $id)) {
            return __(self::NOT_FOUND);
        }
        if ($kind === 'note') {
            DB::table('personal_notes')->where('id', $id)->update(['deleted_at' => $now, 'updated_at' => $now]);
        } elseif ($kind === 'calendar') {
            DB::transaction(function () use ($id) {
                DB::table('personal_events')->where('calendar_id', $id)->delete();
                DB::table('personal_calendars')->where('id', $id)->delete();
            });
        } elseif ($kind === 'task_list') {
            DB::transaction(function () use ($id, $now) {
                DB::table('personal_tasks')->where('project_id', $id)->whereNull('deleted_at')->update(['deleted_at' => $now, 'updated_at' => $now]);
                DB::table('task_projects')->where('id', $id)->delete();
            });
        } else {
            // A media library. Its files leave the list and the disk with it.
            $this->dropFiles(DB::table('organization_files')->where('organization_id', $organizationId)->where('library_id', $id)
                ->whereNull('deleted_at')->limit(self::LIMIT)->get()->all());
            DB::table('organization_media_libraries')->where('id', $id)->update(['deleted_at' => $now, 'updated_at' => $now]);
        }

        return null;
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /**
     * The organizations this person belongs to right now: as an active member, as the agent, or
     * as a holder of the documents task. With $organizationId the answer is about that one only.
     * An organization that was dissolved or deleted is never in the answer.
     *
     * @return list<string>
     */
    private function belongs(string $userId, ?string $organizationId): array
    {
        if (! Str::isUuid($userId) || ! $this->has('organizations')) {
            return [];
        }
        $ids = [];
        $one = fn (Builder $q) => $q->when($organizationId !== null, fn ($w) => $w->where('o.id', $organizationId));
        if ($this->has('org_memberships')) {
            $q = DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                ->where('m.user_id', $userId)->where('m.status', 'active')
                ->when($this->has('org_memberships', 'deleted_at'), fn ($w) => $w->whereNull('m.deleted_at'));
            $ids = $this->standing($one($q))->limit(self::ORG_LIMIT)->pluck('o.id')->all();
        }
        if ($this->has('organizations', 'agent_user_id')) {
            $q = DB::table('organizations as o')->where('o.agent_user_id', $userId);
            $ids = array_merge($ids, $this->standing($one($q))->limit(self::ORG_LIMIT)->pluck('o.id')->all());
        }
        if ($this->has('org_staff_grants')) {
            $q = DB::table('org_staff_grants as g')->join('organizations as o', 'o.id', '=', 'g.organization_id')
                ->where('g.grantee_user_id', $userId)->where('g.task', StaffTask::DOCUMENTS)->where('g.status', 'active')
                ->when($this->has('org_staff_grants', 'deleted_at'), fn ($w) => $w->whereNull('g.deleted_at'));
            $ids = array_merge($ids, $this->standing($one($q))->limit(self::ORG_LIMIT)->pluck('o.id')->all());
        }

        return array_values(array_unique(array_map(fn ($v) => (string) $v, $ids)));
    }

    /** Narrows a query on organizations (named "o") to the ones that stand. */
    private function standing(Builder $q): Builder
    {
        return $q->when($this->has('organizations', 'status'), fn ($w) => $w->where('o.status', '!=', 'dissolved'))
            ->when($this->has('organizations', 'deleted_at'), fn ($w) => $w->whereNull('o.deleted_at'));
    }

    /** The organization while it stands, or null. */
    private function org(string $organizationId): ?object
    {
        if (! Str::isUuid($organizationId) || ! $this->has('organizations')) {
            return null;
        }

        return $this->standing(DB::table('organizations as o')->where('o.id', $organizationId))->first(['o.*']);
    }

    /** Why this person cannot change the assets of this organization, or null when they can. */
    private function refusal(User $user, string $organizationId): ?string
    {
        if (! $this->ready()) {
            return __('Organization assets are not set up on this box yet.');
        }

        return $this->mayManage($user, $organizationId) ? null : __(self::OFFICERS_ONLY);
    }

    /** Does this organization own this calendar, task list, note or media library? */
    private function owns(string $organizationId, string $kind, string $id): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }
        if ($kind === 'media_library') {
            return DB::table('organization_media_libraries')->where('id', $id)->where('organization_id', $organizationId)->whereNull('deleted_at')->exists();
        }
        $def = self::OWNED[$kind] ?? null;

        return $def !== null && DB::table($def[0])->where('id', $id)->where('organization_id', $organizationId)
            ->when($def[1], fn ($q) => $q->whereNull('deleted_at'))->exists();
    }

    /** Keeps an uploaded file for the organization. The rules of size and type are the ones household files use. */
    private function store(User $user, string $organizationId, ?string $libraryId, UploadedFile $file, string $name): ?string
    {
        $name = HouseholdFiles::safeName($name !== '' ? $name : (string) $file->getClientOriginalName());
        $mime = HouseholdFiles::typeOf($name);
        if ($mime === null) {
            return __('This kind of file is not kept here. Use a document, a picture, a sheet, a sound or video file, or a zip file.');
        }
        $maxMb = (int) config('household.files.max_mb', 25);
        $bytes = (int) $file->getSize();
        if ($bytes > $maxMb * 1024 * 1024) {
            return __('This file is too large. The limit is :max_mb MB.', ['max_mb' => $maxMb]);
        }
        $used = (int) DB::table('organization_files')->where('organization_id', $organizationId)->whereNull('deleted_at')
            // Files brought in on the box itself have the disk as their limit, not this one.
            ->where('path', 'not like', "organizations/{$organizationId}/".self::IMPORTED.'%')->sum('bytes');
        if ($used + $bytes > ((int) config('household.files.max_total_mb', 2048)) * 1024 * 1024) {
            return __('The organization has no room left for this file. Delete files it no longer needs first.');
        }
        $id = (string) Str::uuid();
        $stored = $file->storeAs("organizations/{$organizationId}", $id, ['disk' => $this->disk()]);
        if (! is_string($stored) || $stored === '') {
            return __('The file could not be saved. Try again.');
        }
        try {
            DB::table('organization_files')->insert(['id' => $id, 'organization_id' => $organizationId, 'library_id' => $libraryId, 'user_id' => (string) $user->getKey(),
                'name' => $name, 'mime' => $mime, 'bytes' => $bytes, 'path' => $stored, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            // No row, so no bytes: a file with no row is never listed, counted or deleted.
            Storage::disk($this->disk())->delete($stored);
            throw $e;
        }

        return null;
    }

    /** W-1037: the media library an import fills: the one with this name, or a new one. */
    public function importLibrary(string $organizationId, string $name, ?string $byId): string
    {
        $name = mb_substr($name, 0, 120);
        $id = DB::table('organization_media_libraries')->where('organization_id', $organizationId)->where('name', $name)->whereNull('deleted_at')->value('id');
        if ($id === null) {
            $id = (string) Str::uuid();
            DB::table('organization_media_libraries')->insert(['id' => $id, 'organization_id' => $organizationId, 'name' => $name, 'created_by' => $byId, 'created_at' => now(), 'updated_at' => now()]);
        }

        return (string) $id;
    }

    /** W-1037: lists one file an import copied into the folder of the organization. Answers the id of its row. */
    public function keepImported(string $organizationId, string $libraryId, ?string $byId, string $name, int $bytes, string $rel): string
    {
        $path = "organizations/{$organizationId}/".$rel;
        $id = DB::table('organization_files')->where('organization_id', $organizationId)->where('path', $path)->whereNull('deleted_at')->value('id');
        if ($id === null) {
            $id = (string) Str::uuid();
            $name = HouseholdFiles::safeName($name);
            DB::table('organization_files')->insert(['id' => $id, 'organization_id' => $organizationId, 'library_id' => $libraryId, 'user_id' => $byId,
                'name' => $name, 'mime' => HouseholdFiles::typeOf($name) ?? 'application/octet-stream', 'bytes' => $bytes, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);
        }

        return (string) $id;
    }

    /**
     * Takes files out of the list and off the disk.
     *
     * @param  list<object>  $rows
     */
    private function dropFiles(array $rows): void
    {
        foreach ($rows as $row) {
            DB::table('organization_files')->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
            Storage::disk($this->disk())->delete((string) $row->path);
        }
    }

    /** @return array<string, mixed> one file as a page shows it */
    private function fileRow(object $f): array
    {
        $base = "/organizations/{$f->organization_id}/assets/files/{$f->id}";

        return ['id' => (string) $f->id, 'name' => (string) $f->name, 'mime' => (string) $f->mime, 'bytes' => (int) $f->bytes,
            'added_at' => (string) $f->created_at, 'url' => $base,
            'kind' => $f->library_id !== null ? (PersonalMediaFolder::kind((string) $f->name) ?? 'audio') : 'file',
            'play_url' => $f->library_id !== null ? $base.'?play=1' : null];
    }

    /** @return list<string> the endings of the sound and video files a media library keeps */
    private function mediaEndings(): array
    {
        return array_values(array_filter(array_keys((array) config('household.files.types', [])), fn ($e) => PersonalMediaFolder::kind('x.'.$e) !== null));
    }

    /** A time as it is stored: UTC with no zone suffix. Null when the words are not a time. */
    private function stamp(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /** True when this node holds every table and column the assets of an organization need. */
    private function ready(): bool
    {
        return $this->has('personal_calendars', 'organization_id') && $this->has('task_projects', 'organization_id')
            && $this->has('personal_notes', 'organization_id') && $this->has('organization_files') && $this->has('organization_media_libraries');
    }

    /** True when the table exists, and the column when one is named. The answer is kept for the life of this object. */
    private function has(string $table, ?string $column = null): bool
    {
        $key = $table.':'.($column ?? '');

        return $this->schema[$key] ??= $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }
}
