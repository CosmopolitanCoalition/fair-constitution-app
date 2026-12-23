<?php

namespace App\Services\Media\Projects;

use App\Models\User;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Organizations\OrgAssets;
use App\Services\Sharing\Audience;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane media-worker (W-0634). Content projects: a project owned by a person or by an organization.
 *
 * A project holds items: recordings, masters, cuts, caption files and translated caption files.
 * Each item points to a file in the owner's media folder (MediaOwnerFolder). No file leaves that
 * folder, and nothing is copied to another owner.
 *
 * Who sees a project: Audience decides ("media_project"). The owner person sees their own
 * project and may open it to a ring. Every current member of the owning organization sees an
 * organization's project.
 *
 * Who changes a project: the owner person, or an officer of the owning organization
 * (OrgAssets::mayManage). A member who is not an officer only reads.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class ContentProjects
{
    public const TABLE = 'media_projects';

    public const ITEMS = 'media_project_items';

    // Lane raw-recording (W-0635): transcript, takes, audio and thumbnail are the products of a raw recording.
    public const ITEM_KINDS = ['recording', 'master', 'cut', 'captions', 'translated_captions', 'transcript', 'takes', 'audio', 'thumbnail',
        // Lane deck-factory (W-0646): a pitch deck. Its slides are rows of media_deck_slides, not a file (see Decks).
        'deck'];

    private const NOT_FOUND = 'That project was not found.';

    private const MANAGERS_ONLY = 'Only the owner of the project changes it. For an organization that is an officer.';

    /** The most rows one list read takes. */
    private const LIMIT = 200;

    /** The most entries read from one folder of a media library. */
    private const FOLDER_ENTRIES = 500;

    private ?bool $ready = null;

    public function __construct(
        private readonly Audience $audience,
        private readonly OrgAssets $orgs,
        private readonly MediaOwnerFolder $folder,
        private readonly MediaWorker $worker,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE) && Schema::hasTable(self::ITEMS);
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /** The project while it is not deleted, or null. */
    public function find(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->whereNull('deleted_at')->first();
    }

    /** @return array{0: string, 1: string} the owner kind and the owner id of a project */
    public static function owner(object $project): array
    {
        return $project->organization_id !== null
            ? [MediaOwnerFolder::ORGANIZATION, (string) $project->organization_id]
            : [MediaOwnerFolder::PERSON, (string) $project->user_id];
    }

    /** May this person see the project now? Audience decides. */
    public function sees(string $userId, object $project): bool
    {
        return $this->audience->may($userId, 'media_project', (string) $project->id);
    }

    /** May this person change the project now? */
    public function manages(User $user, object $project): bool
    {
        if ($project->organization_id !== null) {
            return $this->orgs->mayManage($user, (string) $project->organization_id);
        }

        return (string) $project->user_id === (string) $user->getKey();
    }

    // ── Lists and pages ──────────────────────────────────────────────────────────────────────

    /**
     * The projects this person sees: their own, those of their organizations and those other
     * people opened to them. Newest change first.
     *
     * @return array{projects: list<array<string, mixed>>, organizations: list<array{id: string, name: string, can_manage: bool}>}
     */
    public function listing(User $user, bool $archived = false): array
    {
        $me = (string) $user->getKey();
        $orgIds = $this->orgs->orgsOf($me);
        $orgs = [];
        if ($orgIds !== []) {
            foreach (DB::table('organizations')->whereIn('id', $orgIds)->orderBy('name')->limit(self::LIMIT)->get(['id', 'name']) as $o) {
                $orgs[] = ['id' => (string) $o->id, 'name' => (string) $o->name, 'can_manage' => $this->orgs->mayManage($user, (string) $o->id)];
            }
        }
        if (! $this->ready()) {
            return ['projects' => [], 'organizations' => $orgs];
        }
        $opened = $this->audience->readable($me, 'media_project');
        $rows = DB::table(self::TABLE)->whereNull('deleted_at')
            ->where('status', $archived ? 'archived' : 'active')
            ->where(function ($q) use ($me, $orgIds, $opened) {
                $q->where('user_id', $me);
                if ($orgIds !== []) {
                    $q->orWhereIn('organization_id', $orgIds);
                }
                if ($opened !== []) {
                    $q->orWhereIn('id', $opened);
                }
            })
            ->orderByDesc('updated_at')->limit(self::LIMIT)->get();
        $names = array_column($orgs, 'name', 'id');
        $manages = array_column($orgs, 'can_manage', 'id');
        $out = [];
        foreach ($rows as $p) {
            $out[] = $this->row($p, $p->organization_id !== null ? (bool) ($manages[(string) $p->organization_id] ?? false) : (string) $p->user_id === $me,
                $p->organization_id !== null ? ($names[(string) $p->organization_id] ?? null) : null);
        }

        return ['projects' => $out, 'organizations' => $orgs];
    }

    /**
     * One project with its items and its jobs. Null when the person does not see it.
     *
     * @return array<string, mixed>|null
     */
    public function view(User $user, string $id): ?array
    {
        $p = $this->find($id);
        if ($p === null || ! $this->sees((string) $user->getKey(), $p)) {
            return null;
        }
        $orgName = $p->organization_id !== null ? DB::table('organizations')->where('id', $p->organization_id)->value('name') : null;
        $items = DB::table(self::ITEMS)->where('project_id', $p->id)->whereNull('deleted_at')->orderBy('created_at')->limit(500)->get()
            ->map(fn ($i) => [
                'id' => (string) $i->id, 'kind' => (string) $i->kind, 'name' => (string) $i->name, 'path' => (string) $i->path,
                'lang' => $i->lang, 'source_item_id' => $i->source_item_id !== null ? (string) $i->source_item_id : null,
                'job_id' => $i->job_id !== null ? (string) $i->job_id : null, 'bytes' => $i->bytes !== null ? (int) $i->bytes : null,
                'added_at' => (string) $i->created_at,
            ])->all();
        [$ownerKind, $ownerId] = self::owner($p);

        return $this->row($p, $this->manages($user, $p), $orgName !== null ? (string) $orgName : null) + [
            'items' => $items,
            'jobs' => $this->worker->forProject((string) $p->id),
            'has_folder' => $this->folder->root($ownerKind, $ownerId) !== null,
            'worker_on' => $this->worker->ready() && $this->worker->on(),
        ];
    }

    /** @return array<string, mixed> one project as a list shows it */
    private function row(object $p, bool $canManage, ?string $orgName): array
    {
        return [
            'id' => (string) $p->id, 'name' => (string) $p->name, 'status' => (string) $p->status, 'folder' => (string) $p->folder,
            'owner_kind' => $p->organization_id !== null ? MediaOwnerFolder::ORGANIZATION : MediaOwnerFolder::PERSON,
            'organization' => $p->organization_id !== null ? ['id' => (string) $p->organization_id, 'name' => $orgName] : null,
            'can_manage' => $canManage, 'created_at' => (string) $p->created_at, 'updated_at' => (string) $p->updated_at,
        ];
    }

    // ── Changing a project ───────────────────────────────────────────────────────────────────

    /**
     * Makes a project. With $organizationId the organization owns it, and the person must be one
     * of its officers. Returns ['id' => ...] or ['error' => one sentence].
     *
     * @return array{id?: string, error?: string}
     */
    public function create(User $user, string $name, ?string $organizationId = null): array
    {
        if (! $this->ready()) {
            return ['error' => __('This box needs a database update before that can be saved.')];
        }
        $name = trim($name);
        if ($name === '') {
            return ['error' => __('Give the project a name first.')];
        }
        if ($organizationId !== null && ! $this->orgs->mayManage($user, $organizationId)) {
            return ['error' => __('Only an officer of the organization makes a project for it.')];
        }
        $id = (string) Str::uuid();
        $now = now();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'user_id' => $organizationId === null ? (string) $user->getKey() : null, 'organization_id' => $organizationId,
            'name' => mb_substr($name, 0, 160), 'status' => 'active',
            'folder' => MediaOwnerFolder::PROJECTS.'/'.MediaOwnerFolder::safeName(mb_substr($name, 0, 60), 'Project').' '.substr($id, 0, 8),
            'created_by' => (string) $user->getKey(), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['id' => $id];
    }

    public function rename(User $user, string $id, string $name): ?string
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return $problem;
        }
        $name = trim($name);
        if ($name === '') {
            return __('Give the project a name first.');
        }
        DB::table(self::TABLE)->where('id', $p->id)->update(['name' => mb_substr($name, 0, 160), 'updated_at' => now()]);

        return null;
    }

    /** Archives a project, or brings it back. An archived project keeps its items and files. */
    public function archive(User $user, string $id, bool $archived = true): ?string
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return $problem;
        }
        DB::table(self::TABLE)->where('id', $p->id)->update([
            'status' => $archived ? 'archived' : 'active', 'archived_at' => $archived ? now() : null, 'updated_at' => now(),
        ]);

        return null;
    }

    /**
     * Adds a recording that is already in the owner's media library.
     * For a person, $choice is a path inside their media folder. For an organization, it is the
     * id of a file in one of its media libraries.
     */
    public function addFromLibrary(User $user, string $id, string $choice): ?string
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return $problem;
        }
        [$ownerKind, $ownerId] = self::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            return $this->noFolder($ownerKind);
        }
        if ($ownerKind === MediaOwnerFolder::ORGANIZATION) {
            $file = Str::isUuid($choice) ? DB::table('organization_files')->where('id', $choice)->where('organization_id', $ownerId)
                ->whereNotNull('library_id')->whereNull('deleted_at')->first(['id', 'name', 'path', 'bytes']) : null;
            if ($file === null) {
                return __('That file is not in a media library of the organization.');
            }
            $prefix = 'organizations/'.$ownerId.'/';
            $rel = str_starts_with((string) $file->path, $prefix) ? substr((string) $file->path, strlen($prefix)) : '';
            $full = $rel === '' ? null : $this->folder->resolve($root, $rel);
            if ($full === null || ! is_file($full)) {
                return __('That file is not in the files folder of the organization.');
            }

            return $this->addItem($user, $p, 'recording', (string) $file->name, $rel, (int) $file->bytes);
        }
        $full = $this->folder->resolve($root, $choice);
        if ($full === null) {
            return __('That file is outside your media folder.');
        }
        if (! is_file($full) || PersonalMediaFolder::kind($full) === null) {
            return __('Choose a sound or video file.');
        }

        return $this->addItem($user, $p, 'recording', basename($full), (string) $this->folder->relative($root, $full), (int) @filesize($full));
    }

    /** Adds a recording by upload. The file is kept in the project folder inside the owner's media folder. */
    public function addUpload(User $user, string $id, UploadedFile $file): ?string
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return $problem;
        }
        [$ownerKind, $ownerId] = self::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            return $this->noFolder($ownerKind);
        }
        $name = MediaOwnerFolder::safeName((string) $file->getClientOriginalName(), 'recording');
        if (PersonalMediaFolder::kind($name) === null) {
            return __('Choose a sound or video file.');
        }
        $bytes = (int) $file->getSize();
        $free = @disk_free_space($root);
        if ($free !== false && $bytes * 2 > $free) {
            return __('The media folder has no room left for this file.');
        }
        $target = $this->folder->target($root, $p->folder.'/Recordings/'.$name);
        if ($target === null) {
            return __('The file cannot be saved in the project folder.');
        }
        if (file_exists($target)) {
            $target = dirname($target).DIRECTORY_SEPARATOR.pathinfo($name, PATHINFO_FILENAME).' '.Str::lower(Str::random(4)).'.'.pathinfo($name, PATHINFO_EXTENSION);
        }
        try {
            $file->move(dirname($target), basename($target));
        } catch (\Throwable) {
            return __('The file could not be saved. Try again.');
        }
        $rel = $this->folder->relative($root, $target);
        if ($rel === null) {
            @unlink($target);

            return __('The file cannot be saved in the project folder.');
        }

        return $this->addItem($user, $p, 'recording', basename($target), $rel, $bytes);
    }

    /** Takes an item off the project. The file stays in the owner's media folder. */
    public function removeItem(User $user, string $id, string $itemId): ?string
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return $problem;
        }
        // Lane post-org-join: a deck goes with its slides through Decks::remove, which asks for a confirmation first.
        if (Str::isUuid($itemId) && DB::table(self::ITEMS)->where('id', $itemId)->where('project_id', $p->id)->where('kind', 'deck')->whereNull('deleted_at')->exists()) {
            return __('Remove a deck with the remove button of the deck. It asks first and removes its slides too.');
        }
        $n = Str::isUuid($itemId) ? DB::table(self::ITEMS)->where('id', $itemId)->where('project_id', $p->id)->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'updated_at' => now()]) : 0;

        return $n === 1 ? null : __('That item was not found.');
    }

    /**
     * What the owner's media library offers to add: for a person, the sound and video files and the
     * folders of one folder of their media folder; for an organization, the files of its media
     * libraries. Null when the person may not change the project.
     *
     * @return array{entries: list<array<string, mixed>>, dir: string, has_folder: bool}|null
     */
    public function libraryChoices(User $user, string $id, string $dir = ''): ?array
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return null;
        }
        [$ownerKind, $ownerId] = self::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            return ['entries' => [], 'dir' => '', 'has_folder' => false];
        }
        if ($ownerKind === MediaOwnerFolder::ORGANIZATION) {
            $entries = DB::table('organization_files')->where('organization_id', $ownerId)->whereNotNull('library_id')->whereNull('deleted_at')
                ->orderBy('name')->limit(self::FOLDER_ENTRIES)->get(['id', 'name', 'bytes'])
                ->filter(fn ($f) => PersonalMediaFolder::kind((string) $f->name) !== null)
                ->map(fn ($f) => ['choice' => (string) $f->id, 'name' => (string) $f->name, 'folder' => false, 'bytes' => (int) $f->bytes])->values()->all();

            return ['entries' => $entries, 'dir' => '', 'has_folder' => true];
        }
        $full = $this->folder->resolve($root, $dir);
        if ($full === null || ! is_dir($full)) {
            return ['entries' => [], 'dir' => '', 'has_folder' => true];
        }
        $rel = $full === $root ? '' : (string) $this->folder->relative($root, $full);
        $names = array_slice(@scandir($full) ?: [], 0, self::FOLDER_ENTRIES + 2);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $entries = [];
        foreach ($names as $name) {
            if ($name === '' || $name[0] === '.' || is_link($full.DIRECTORY_SEPARATOR.$name)) {
                continue;
            }
            $isDir = is_dir($full.DIRECTORY_SEPARATOR.$name);
            if (! $isDir && PersonalMediaFolder::kind($name) === null) {
                continue;
            }
            $entries[] = ['choice' => ltrim($rel.'/'.$name, '/'), 'name' => $name, 'folder' => $isDir, 'bytes' => $isDir ? null : (int) @filesize($full.DIRECTORY_SEPARATOR.$name)];
        }

        return ['entries' => $entries, 'dir' => $rel, 'has_folder' => true];
    }

    // ── Jobs of a project ────────────────────────────────────────────────────────────────────

    /**
     * Queues a job of the media worker for this project. Only a person who changes the project
     * queues work for it. Returns ['id' => ...] or ['error' => one sentence].
     *
     * @param  array<string, mixed>  $input
     * @return array{id?: string, error?: string}
     */
    public function queue(User $user, string $id, string $kind, array $input): array
    {
        [$p, $problem] = $this->managed($user, $id);
        if ($problem !== null) {
            return ['error' => $problem];
        }
        if ($p->status !== 'active') {
            return ['error' => __('Bring the project back from the archive first.')];
        }
        [$ownerKind, $ownerId] = self::owner($p);

        return $this->worker->enqueue($kind, $ownerKind, $ownerId, (string) $p->id, $input, (string) $user->getKey());
    }

    /** Stops, starts or cancels one job of a project. $action is pause, resume or cancel. */
    public function jobAction(User $user, string $jobId, string $action): ?string
    {
        $job = Str::isUuid($jobId) && $this->worker->ready() ? DB::table(MediaWorker::TABLE)->where('id', $jobId)->first(['id', 'project_id']) : null;
        if ($job === null || $job->project_id === null) {
            return __('That job was not found.');
        }
        [, $problem] = $this->managed($user, (string) $job->project_id);
        if ($problem !== null) {
            return $problem;
        }

        return match ($action) {
            'pause' => $this->worker->pause($jobId),
            'resume' => $this->worker->resume($jobId),
            'cancel' => $this->worker->cancel($jobId),
            default => __('That choice does not exist.'),
        };
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** @return array{0: ?object, 1: ?string} the project and null, or null and why the person may not change it */
    private function managed(User $user, string $id): array
    {
        $p = $this->find($id);
        if ($p === null || ! $this->sees((string) $user->getKey(), $p)) {
            return [null, __(self::NOT_FOUND)];
        }
        if (! $this->manages($user, $p)) {
            return [null, __(self::MANAGERS_ONLY)];
        }

        return [$p, null];
    }

    private function addItem(User $user, object $p, string $kind, string $name, string $rel, ?int $bytes): ?string
    {
        if ($rel === '') {
            return __('That file is outside the media folder.');
        }
        $exists = DB::table(self::ITEMS)->where('project_id', $p->id)->where('path', $rel)->where('kind', $kind)->whereNull('deleted_at')->exists();
        if ($exists) {
            return __('That file is already in the project.');
        }
        $now = now();
        DB::table(self::ITEMS)->insert([
            'id' => (string) Str::uuid(), 'project_id' => $p->id, 'kind' => $kind, 'name' => mb_substr($name, 0, 200), 'path' => mb_substr($rel, 0, 1000),
            'bytes' => $bytes, 'added_by' => (string) $user->getKey(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table(self::TABLE)->where('id', $p->id)->update(['updated_at' => $now]);

        return null;
    }

    // Lane project-files: a recording that arrived in pieces (ProjectUploads) becomes an item of the project.
    /** Adds a finished upload as a recording item. The caller checked that the person changes the project. Null, or one sentence. */
    public function addUploadedRecording(User $user, object $project, string $name, string $rel, int $bytes): ?string
    {
        return $this->addItem($user, $project, 'recording', $name, $rel, $bytes);
    }

    private function noFolder(string $ownerKind): string
    {
        return $ownerKind === MediaOwnerFolder::PERSON
            ? __('Connect your media folder first. The files of a project are kept there.')
            : __('The files folder of the organization cannot be used on this box.');
    }
}
