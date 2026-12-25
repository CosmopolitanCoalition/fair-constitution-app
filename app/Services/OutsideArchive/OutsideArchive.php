<?php

namespace App\Services\OutsideArchive;

use App\Models\User;
use App\Services\Feed\PostMedia;
use App\Services\Feed\Posts;
use App\Services\Household\HouseholdFiles;
use App\Services\Import\ImportLedger;
use App\Services\Organizations\OrgAssets;
use App\Services\OutsideArchive\Connected\AccountReaders;
use App\Services\OutsideArchive\Connected\ConnectedPosts;
use App\Services\Publishing\OrgPublishing;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-1114. The archive of own posts from other platforms: one record for each post with its
 * platform, its id there, its original date, its text and its files.
 *
 * An archive belongs to a person or to an organization. Only the owner reads it: the person, or the
 * people who publish for the organization (OrgPublishing). The owner opens a post to more readers one
 * by one. A person's post then stands in the home feed at its original date. A post of an
 * organization is opened to its members or to everyone on this box.
 *
 * A private message, and a text another person wrote, stays with the owner and is never opened.
 *
 * Methods that change something answer ['missing' => true] when the person may not see the post,
 * ['problem' => sentence], or the result.
 */
class OutsideArchive
{
    public const POSTS = 'outside_archive_posts';

    public const MEDIA = 'outside_archive_media';

    public const KINDS = ['post', 'video', 'story', 'answer', 'message'];

    public const VISIBILITY = ['user' => ['owner', 'public'], 'organization' => ['owner', 'members', 'public']];

    public const PAGE = 30;

    /** The longest text one record keeps. */
    public const MAX_TEXT = 200000;

    private const MISSING = ['missing' => true];

    private ?bool $ready = null;

    public function __construct(private readonly ImportLedger $ledger, private readonly OrgPublishing $publishing, private readonly OrgAssets $orgs) {}

    /** @return list<string> the platforms an archive can hold: from an export file or from a connected account */
    public static function platforms(): array
    {
        return array_values(array_unique([...ExportReaders::platforms(), ...array_keys(AccountReaders::ALL)]));
    }

    public function ready(): bool
    {
        return $this->ready ?: ($this->ready = Schema::hasTable(self::MEDIA) && $this->ledger->ready());
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /** May this person bring posts in for this owner, read all of them and open them to others? */
    public function manages(User $user, string $ownerType, string $ownerId): bool
    {
        return $ownerType === 'organization' ? $this->publishing->may($user, $ownerId) : $ownerType === 'user' && $ownerId === (string) $user->getKey();
    }

    /** @return array{0: string, 1: string}|null the owner for "me" or the id of an organization, when the person manages its archive */
    public function managed(User $user, ?string $owner): ?array
    {
        $who = $this->owner($user, $owner);

        return $who !== null && $this->manages($user, ...$who) ? $who : null;
    }

    /** @return array{0: string, 1: string}|null */
    private function owner(User $user, ?string $owner): ?array
    {
        if ($owner === null || $owner === '' || $owner === 'me') {
            return ['user', (string) $user->getKey()];
        }

        return Str::isUuid($owner) ? ['organization', strtolower($owner)] : null;
    }

    /** @return list<string> the visibilities of an owner's posts that this person reads */
    private function reads(User $user, string $ownerType, string $ownerId): array
    {
        if ($this->manages($user, $ownerType, $ownerId)) {
            return ['owner', 'members', 'public'];
        }
        if ($ownerType !== 'organization') {
            return []; // another person's opened posts are read in the home feed
        }

        return $this->orgs->sees((string) $user->getKey(), $ownerId) ? ['members', 'public'] : ['public'];
    }

    // ── Files on the disk ────────────────────────────────────────────────────────────────────

    public static function disk(): string
    {
        return (string) config('outside_archive.disk', 'local');
    }

    /** The place of a file on the archive disk. A few folders for each owner, whatever the number of posts. */
    public static function place(string $ownerId, string $mediaId): string
    {
        return 'outside-archive/'.$ownerId.'/'.substr($mediaId, -2).'/'.$mediaId;
    }

    public static function full(string $rel): string
    {
        return Storage::disk(self::disk())->path($rel);
    }

    /** @return array{0: string, 1: string}|null the kind and the type of a file an archive keeps, from the ending of its name */
    public static function typeOf(string $name): ?array
    {
        $type = ((array) config('outside_archive.types', []))[HouseholdFiles::ending(basename($name))] ?? null;

        return is_array($type) && count($type) === 2 ? [(string) $type[0], (string) $type[1]] : null;
    }

    // ── Writing ──────────────────────────────────────────────────────────────────────────────

    /**
     * Saves one post that came from another platform, once. False when it was brought in before, also
     * when the owner removed it since. Only the owner reads it. The export readers call this, and a
     * read by connection calls it with no export file.
     */
    public function keep(string $ownerType, string $ownerId, string $platform, ArchivedPost $post, ?string $fileId = null, ?string $runId = null): bool
    {
        $key = ArchiveReader::key($platform, $post->basis);
        if ($post->at === null || $this->ledger->has($ownerId, ArchiveReader::LEDGER, $key)) {
            return false;
        }
        $twin = $this->twin($ownerType, $ownerId, $platform, $post, $fileId !== null);
        if ($twin !== null) {
            $this->ledger->remember($ownerId, ArchiveReader::LEDGER, $key, $twin, null, $runId);

            return false;
        }
        $id = (string) Str::uuid();
        $now = now();
        $cut = fn (?string $v, int $max) => $v === null || $v === '' ? null : mb_substr($v, 0, $max);

        return DB::transaction(function () use ($ownerType, $ownerId, $platform, $post, $fileId, $runId, $key, $id, $now, $cut): bool {
            $new = DB::table(self::POSTS)->insertOrIgnore([
                'id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'platform' => $platform, 'source_key' => $key,
                'outside_id' => $cut($post->outsideId, 250), 'kind' => in_array($post->kind, self::KINDS, true) ? $post->kind : 'post', 'by_other' => $post->byOther,
                'author' => $cut($post->author, 200), 'place' => $cut($post->place, 200), 'body' => mb_substr($post->text, 0, self::MAX_TEXT), 'title' => $cut($post->title, 500),
                'link' => $cut($post->link, 2000), 'shared_link' => $cut($post->sharedLink, 2000), 'outside_audience' => $cut($post->audience, 40),
                'posted_at' => $post->at, 'visibility' => 'owner', 'file_id' => $fileId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($new === 0) {
                return false;
            }
            $rows = [];
            foreach (array_values($post->media) as $i => $m) {
                $path = $cut($m['path'] ?? null, 1000);
                $title = $cut($m['title'] ?? null, 500);
                $rows[] = [
                    'id' => (string) Str::uuid(), 'post_id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'platform' => $platform, 'position' => $i,
                    'state' => $path !== null || $title !== null ? 'waiting' : (isset($m['fetch']) ? 'fetch' : 'link'), 'source_path' => $path, 'source_title' => $title,
                    'link' => $cut($m['fetch'] ?? $m['link'] ?? null, 2000),
                    'description' => $cut($m['description'] ?? null, 1000), 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 100) as $some) {
                DB::table(self::MEDIA)->insert($some);
            }
            foreach (array_unique([$key, ...array_map(fn ($b) => ArchiveReader::key($platform, $b), $post->covers)]) as $k) {
                $this->ledger->remember($ownerId, ArchiveReader::LEDGER, $k, $id, null, $runId);
            }

            return true;
        });
    }

    /**
     * The same post that came the other way. Facebook, Instagram and Threads name no id in the export file,
     * so a post an export brought and the same post of a connected account are matched by their date and text.
     */
    private function twin(string $ownerType, string $ownerId, string $platform, ArchivedPost $post, bool $fromFile): ?string
    {
        if ($post->kind === 'message' || $post->byOther) {
            return null;
        }
        $text = mb_substr($post->text, 0, self::MAX_TEXT);
        $near = $text !== '' ? 60 : 1; // the two ways can round the time of one post in another way
        $id = DB::table(self::POSTS)->where('owner_type', $ownerType)->where('owner_id', $ownerId)
            ->whereBetween('posted_at', [$post->at->copy()->subSeconds($near), $post->at->copy()->addSeconds($near)])
            ->where('platform', $platform)->where('body', $text)->where('by_other', false)->where('kind', '!=', 'message')
            ->when($fromFile, fn ($q) => $q->whereNull('file_id'), fn ($q) => $q->whereNotNull('file_id'))->value('id');

        return $id !== null ? (string) $id : null;
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * One page of an archive, newest first by the original date. Null when there is no such owner.
     *
     * @param  array{platform?: ?string, kind?: ?string, q?: ?string, cursor?: ?string}  $filter
     */
    public function listing(User $user, ?string $owner, array $filter = []): ?array
    {
        $who = $this->owner($user, $owner);
        if ($who === null || ! $this->ready() || ($who[0] === 'organization' && ! Schema::hasTable('organizations'))) {
            return null;
        }
        $manages = $this->manages($user, ...$who);
        $base = fn () => DB::table(self::POSTS)->where('owner_type', $who[0])->where('owner_id', $who[1])
            ->when(! $manages, fn ($q) => $q->whereIn('visibility', $this->reads($user, ...$who)));
        $after = self::cursor($filter['cursor'] ?? null);
        $words = trim((string) ($filter['q'] ?? ''));
        $rows = $base()
            ->when($filter['platform'] ?? null, fn ($q, $p) => $q->where('platform', $p))
            ->when($filter['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($words !== '', fn ($q) => $q->whereRaw("lower(body) like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($words)).'%']))
            ->when($after !== null, fn ($q) => $q->where(fn ($w) => $w->where('posted_at', '<', $after[0])->orWhere(fn ($x) => $x->where('posted_at', $after[0])->where('id', '<', $after[1]))))
            ->orderByDesc('posted_at')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);
        $last = $rows->last();

        return [
            'owner' => $who[0] === 'user' ? 'me' : $who[1], 'can_manage' => $manages, 'platforms' => self::platforms(), 'choices' => self::VISIBILITY[$who[0]],
            'have' => $base()->groupBy('platform')->selectRaw('platform, count(*) as n')->pluck('n', 'platform')->map(fn ($n) => (int) $n)->all(),
            'data' => $this->present($rows->all(), $manages),
            'next' => $more && $last !== null ? rtrim(strtr(base64_encode($last->posted_at.'|'.$last->id), '+/', '-_'), '=') : null,
        ];
    }

    /** One post, or null when the person may not read it. The repost and the page of one post read this. */
    public function show(User $user, string $id): ?array
    {
        $row = $this->row($user, $id);

        return $row !== null ? $this->present([$row], $this->manages($user, (string) $row->owner_type, (string) $row->owner_id))[0] : null;
    }

    /** The row of a post whose archive this person manages, or null. The repost reads it. */
    public function own(User $user, string $id): ?object
    {
        $row = $this->row($user, $id);

        return $row !== null && $this->manages($user, (string) $row->owner_type, (string) $row->owner_id) ? $row : null;
    }

    /** The text of a post with the address it shared. A post with no text gives its title. */
    public static function wholeText(object $row): string
    {
        $text = trim((string) $row->body) !== '' ? (string) $row->body : (string) $row->title;
        $link = (string) $row->shared_link;

        return $link !== '' && ! str_contains($text, $link) ? trim($text."\n\n".$link) : $text;
    }

    /** One kept file of a post this person reads, or null. */
    public function file(User $user, string $postId, string $mediaId): ?object
    {
        if (! Str::isUuid($mediaId) || $this->row($user, $postId) === null) {
            return null;
        }

        return DB::table(self::MEDIA)->where('id', $mediaId)->where('post_id', $postId)->where('state', 'kept')->first();
    }

    private function row(User $user, string $id): ?object
    {
        $row = Str::isUuid($id) && $this->ready() ? DB::table(self::POSTS)->where('id', $id)->first() : null;

        return $row !== null && in_array($row->visibility, $this->reads($user, (string) $row->owner_type, (string) $row->owner_id), true) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    private function present(array $rows, bool $manages): array
    {
        $files = [];
        $ids = array_map(fn ($r) => (string) $r->id, $rows);
        foreach ($ids !== [] ? DB::table(self::MEDIA)->whereIn('post_id', $ids)->orderBy('position')->get() : [] as $f) {
            $files[(string) $f->post_id][] = [
                'id' => (string) $f->id, 'state' => (string) $f->state, 'kind' => $f->kind, 'name' => $f->name, 'mime' => $f->mime, 'bytes' => $f->bytes !== null ? (int) $f->bytes : null,
                'description' => $f->description, 'link' => $manages ? $f->link : null, 'url' => $f->state === 'kept' ? '/posts/archive/'.$f->post_id.'/files/'.$f->id : null,
            ];
        }

        return array_map(fn ($r) => [
            'id' => (string) $r->id, 'platform' => (string) $r->platform, 'kind' => (string) $r->kind, 'text' => (string) $r->body, 'title' => $r->title,
            'posted_at' => Carbon::parse((string) $r->posted_at)->utc()->toIso8601String(), 'link' => $r->link, 'shared_link' => $r->shared_link, 'place' => $r->place,
            'by_other' => (bool) $r->by_other, 'author' => $r->author, 'files' => $files[(string) $r->id] ?? [],
        ] + ($manages ? [
            'visibility' => (string) $r->visibility, 'outside_audience' => $r->outside_audience, 'feed_post_id' => $r->feed_post_id, 'can_open' => self::mayOpen($r),
        ] : []), array_values($rows));
    }

    /** A private message, and a text of another person, is never opened to others. */
    public static function mayOpen(object $row): bool
    {
        return $row->kind !== 'message' && ! $row->by_other;
    }

    /** @return array{0: string, 1: string}|null */
    private static function cursor(?string $cursor): ?array
    {
        $raw = $cursor !== null && strlen($cursor) <= 200 ? base64_decode(strtr($cursor, '-_', '+/')) : '';
        [$at, $id] = array_pad(explode('|', (string) $raw, 2), 2, '');

        // Only a plain timestamp, as the database writes it, goes into the query.
        return Str::isUuid($id) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}(:?\d{2})?)?$/', $at) === 1 ? [$at, $id] : null;
    }

    // ── Opening and removing ─────────────────────────────────────────────────────────────────

    /**
     * The owner chooses who reads one post. A person's post that everyone may read is put in the home
     * feed at its original date with its files; "owner" takes it out again.
     *
     * @return array<string, mixed> the post, with 'files_left' when the feed did not take every file
     */
    public function open(User $user, string $id, string $visibility): array
    {
        $row = $this->row($user, $id);
        if ($row === null || ! $this->manages($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return self::MISSING;
        }
        if (! in_array($visibility, self::VISIBILITY[$row->owner_type], true)) {
            return ['problem' => __('Choose who reads the post.')];
        }
        if ($visibility !== 'owner' && ! self::mayOpen($row)) {
            return ['problem' => $row->kind === 'message' ? __('A private message stays with you. It cannot be opened to others.')
                : __('Another person wrote this. It stays with you and cannot be opened to others.')];
        }
        $left = 0;
        if ($row->owner_type === 'user') {
            $result = $visibility === 'public' ? $this->toFeed($user, $row) : $this->outOfFeed($user, $row);
            if (isset($result['problem'])) {
                return $result;
            }
            $left = (int) ($result['files_left'] ?? 0);
        }
        DB::table(self::POSTS)->where('id', $id)->update(['visibility' => $visibility, 'updated_at' => now()]);

        return $this->show($user, $id) + ['files_left' => $left];
    }

    private function toFeed(User $user, object $row): array
    {
        if ($row->feed_post_id !== null && DB::table('feed_posts')->where('id', $row->feed_post_id)->whereNull('deleted_at')->exists()) {
            return [];
        }
        $files = DB::table(self::MEDIA)->where('post_id', $row->id)->where('state', 'kept')->orderBy('position')->get();
        $text = self::wholeText($row);
        $made = app(Posts::class)->bringIn($user, $text, Carbon::parse((string) $row->posted_at), 'public', $files->isNotEmpty());
        if (! isset($made['id'])) {
            return ['problem' => (string) ($made['problem'] ?? __('The post was not saved.'))];
        }
        DB::table(self::POSTS)->where('id', $row->id)->update(['feed_post_id' => $made['id'], 'updated_at' => now()]);
        $left = 0;
        $why = null;
        foreach ($files as $f) {
            $full = self::full((string) $f->path);
            $out = is_file($full) ? app(PostMedia::class)->add((string) $user->getKey(), $made['id'], new UploadedFile($full, (string) $f->name, (string) $f->mime, null, true)) : [];
            if (! isset($out['id'])) {
                $left++;
                $why ??= $out['problem'] ?? __('The file could not be read. Try again.');
            }
        }
        // A post that is only files, of which the feed took none, would stand there empty.
        if (trim($text) === '' && $left === $files->count()) {
            app(Posts::class)->delete((string) $user->getKey(), $made['id']);
            DB::table(self::POSTS)->where('id', $row->id)->update(['feed_post_id' => null]);

            return ['problem' => (string) $why];
        }

        return ['files_left' => $left];
    }

    private function outOfFeed(User $user, object $row): array
    {
        if ($row->feed_post_id !== null) {
            $gone = app(Posts::class)->delete((string) $user->getKey(), (string) $row->feed_post_id);
            if (isset($gone['problem'])) {
                return $gone;
            }
            DB::table(self::POSTS)->where('id', $row->id)->update(['feed_post_id' => null]);
        }

        return [];
    }

    /** The owner removes one post and its files. A later read of the same export does not bring it back. A post in the home feed stays there. */
    public function remove(User $user, string $id): array
    {
        $row = $this->row($user, $id);
        if ($row === null || ! $this->manages($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return self::MISSING;
        }
        $this->forget([$id]);

        return ['id' => $id];
    }

    /**
     * The owner removes everything of one platform, in bounded steps. The memory of it goes too, so
     * the same export can be brought in again. 'more' says that the call must be made again.
     *
     * @return array{missing?: bool, removed?: int, more?: bool}
     */
    public function removePlatform(User $user, ?string $owner, string $platform, float $seconds = 20.0): array
    {
        $who = $this->managed($user, $owner);
        if ($who === null || ! $this->ready()) {
            return self::MISSING;
        }
        $until = microtime(true) + $seconds;
        $removed = 0;
        do {
            $ids = DB::table(self::POSTS)->where('owner_type', $who[0])->where('owner_id', $who[1])->where('platform', $platform)->orderBy('id')->limit(200)->pluck('id')->all();
            if ($ids === []) {
                app(ConnectedPosts::class)->startFromNow($who[0], $who[1], $platform); // a connected account does not bring them back

                return ['removed' => $removed, 'more' => false];
            }
            DB::table(ImportLedger::ITEMS)->where('user_id', $who[1])->where('kind', ArchiveReader::LEDGER)->whereIn('item_id', $ids)->delete();
            $this->forget($ids);
            $removed += count($ids);
        } while (microtime(true) < $until);

        return ['removed' => $removed, 'more' => true];
    }

    /** Removes these posts with their files, rows and bytes. @param  list<string>  $ids */
    public function forget(array $ids): void
    {
        $paths = DB::table(self::MEDIA)->whereIn('post_id', $ids)->whereNotNull('path')->pluck('path')->all();
        DB::transaction(function () use ($ids): void {
            DB::table(self::MEDIA)->whereIn('post_id', $ids)->delete();
            DB::table(self::POSTS)->whereIn('id', $ids)->delete();
        });
        foreach ($paths as $path) {
            @unlink(self::full((string) $path));
        }
    }
}
