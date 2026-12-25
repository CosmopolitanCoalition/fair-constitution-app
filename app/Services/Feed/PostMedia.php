<?php

namespace App\Services\Feed;

use App\Services\Household\HouseholdFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane posts-reach (W-0541): the pictures, the video and the sound file of a post.
 *
 * The author adds files to their own post. A post carries up to the set number of pictures and
 * one video or sound file. The limits are in config/posts.php and can be changed in the .env file.
 *
 * The bytes are on the private disk under posts/<post id>/<file id>. The name a person gave is kept
 * in the row only, so no name can point outside that folder. A file has no audience of its own:
 * whoever reads the post reads its files, and nobody else. Posts::mayRead() decides that at each read.
 *
 * Methods that change something answer like Posts: ['missing' => true], ['problem' => sentence],
 * or ['id' => id].
 */
class PostMedia
{
    public const KINDS = ['picture', 'video', 'sound'];

    private const MISSING = ['missing' => true];

    /** True when this node holds the table. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('feed_post_files');
    }

    /**
     * The kind and the type of a file, from the ending of its name. Null when a post does not keep it.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function typeOf(string $name): ?array
    {
        $type = ((array) config('posts.files.types', []))[HouseholdFiles::ending($name)] ?? null;

        return is_array($type) && count($type) === 2 && in_array($type[0], self::KINDS, true) ? [(string) $type[0], (string) $type[1]] : null;
    }

    /** The types a post keeps, as the page lists them. */
    public static function endings(): array
    {
        return array_keys((array) config('posts.files.types', []));
    }

    /** The limits the page shows. */
    public static function limits(): array
    {
        return [
            'max_pictures' => max(0, (int) config('posts.files.max_pictures', 6)),
            'picture_max_mb' => max(1, (int) config('posts.files.picture_max_mb', 10)),
            'media_max_mb' => max(1, (int) config('posts.files.media_max_mb', 50)),
            'endings' => self::endings(),
        ];
    }

    /**
     * The author adds one file to their own post. Lane post-kinds: $facts holds what the author's
     * browser read of a video (seconds, width, height). The kind of the post is written again.
     */
    public function add(string $userId, string $postId, UploadedFile $file, array $facts = []): array
    {
        if (! $this->ready() || ! Str::isUuid($postId)) {
            return self::MISSING;
        }
        $post = DB::table('feed_posts')->where('id', $postId)->where('author_id', $userId)->whereNull('parent_id')->whereNull('deleted_at')->first();
        if (! $post) {
            return self::MISSING;
        }
        // Lane age-and-article: the files of an article published to a community do not change.
        if (\App\Services\Articles\CommunityArticles::isFixed($post)) {
            return ['problem' => __(\App\Services\Articles\CommunityArticles::FIXED)];
        }
        $name = HouseholdFiles::safeName((string) $file->getClientOriginalName());
        $type = self::typeOf($name);
        if ($type === null) {
            return ['problem' => __('A post keeps pictures, one video or one sound file. This kind of file is not kept.')];
        }
        [$kind, $mime] = $type;
        $limits = self::limits();
        $bytes = (int) $file->getSize();
        $maxMb = $kind === 'picture' ? $limits['picture_max_mb'] : $limits['media_max_mb'];
        if ($bytes <= 0 || $bytes > $maxMb * 1024 * 1024) {
            return ['problem' => __('This file is too large. The limit is :max_mb MB.', ['max_mb' => $maxMb])];
        }
        $have = DB::table('feed_post_files')->where('post_id', $postId)->whereNull('deleted_at')->pluck('kind')->map(fn ($k) => (string) $k)->all();
        if ($kind === 'picture' && count(array_filter($have, fn ($k) => $k === 'picture')) >= $limits['max_pictures']) {
            return ['problem' => __('This post has the most pictures a post can carry.')];
        }
        if ($kind !== 'picture' && array_intersect($have, ['video', 'sound']) !== []) {
            return ['problem' => __('A post carries one video or one sound file. Remove the one it has first.')];
        }
        $real = $file->getRealPath();
        $sha = is_string($real) && $real !== '' ? hash_file('sha256', $real) : false;
        if (! is_string($sha)) {
            return ['problem' => __('The file could not be read. Try again.')];
        }

        $id = (string) Str::uuid();
        $stored = $file->storeAs("posts/{$postId}", $id, ['disk' => $this->disk()]);
        if (! is_string($stored) || $stored === '') {
            return ['problem' => __('The file could not be saved. Try again.')];
        }
        try {
            DB::table('feed_post_files')->insert([
                'id' => $id, 'post_id' => $postId, 'user_id' => $userId, 'kind' => $kind, 'name' => $name, 'mime' => $mime,
                'bytes' => $bytes, 'sha256' => $sha, 'path' => $stored, 'position' => count($have), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // No row, so no bytes: a file with no row is never listed or served.
            Storage::disk($this->disk())->delete($stored);
            throw $e;
        }
        // Lane post-kinds: the length and shape of a video, then the kind of the post.
        app(PostKinds::class)->keepFacts($id, $facts);
        app(PostKinds::class)->refresh($postId);
        \App\Services\OpenSocial\SocialPosts::changed($postId); // W-1114

        return ['id' => $id];
    }

    /** The author removes one file from their own post. */
    public function remove(string $userId, string $postId, string $fileId): array
    {
        if (! $this->ready() || ! Str::isUuid($postId) || ! Str::isUuid($fileId)) {
            return self::MISSING;
        }
        $mine = DB::table('feed_posts')->where('id', $postId)->where('author_id', $userId)->whereNull('deleted_at')->exists();
        $row = $mine ? $this->find($postId, $fileId) : null;
        if (! $row) {
            return self::MISSING;
        }
        if (\App\Services\Articles\CommunityArticles::fixedId($postId)) { // Lane age-and-article: a fixed article keeps its files.
            return ['problem' => __(\App\Services\Articles\CommunityArticles::FIXED)];
        }
        DB::table('feed_post_files')->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        Storage::disk($this->disk())->delete((string) $row->path);
        app(PostKinds::class)->refresh($postId); // Lane post-kinds: the post may now be another kind.
        \App\Services\OpenSocial\SocialPosts::changed($postId); // W-1114

        return ['id' => $fileId];
    }

    /** One file of a post, or null. */
    public function find(string $postId, string $fileId): ?object
    {
        if (! $this->ready() || ! Str::isUuid($postId) || ! Str::isUuid($fileId)) {
            return null;
        }

        return DB::table('feed_post_files')->where('post_id', $postId)->where('id', $fileId)->whereNull('deleted_at')->first();
    }

    /**
     * The files of these posts, in the order they were added. $withHash adds the SHA-256 and leaves
     * out the address on this node: a linked node checks the bytes it is sent against it.
     *
     * @param  list<string>  $postIds
     * @return array<string, list<array<string, mixed>>> post id => files
     */
    public function forPosts(array $postIds, bool $withHash = false): array
    {
        $postIds = array_values(array_filter(array_map('strval', $postIds), fn ($id) => Str::isUuid($id)));
        if ($postIds === [] || ! $this->ready()) {
            return [];
        }
        $out = [];
        $rows = DB::table('feed_post_files')->whereIn('post_id', $postIds)->whereNull('deleted_at')
            ->orderBy('position')->orderBy('created_at')->limit(count($postIds) * (self::limits()['max_pictures'] + 1))->get();
        foreach ($rows as $f) {
            $file = ['id' => (string) $f->id, 'kind' => (string) $f->kind, 'mime' => (string) $f->mime, 'bytes' => (int) $f->bytes, 'name' => (string) $f->name];
            $file += $withHash ? ['sha256' => (string) $f->sha256] : ['url' => '/posts/'.$f->post_id.'/files/'.$f->id];
            // Lane post-kinds: the length and shape of a video, when known, for the short video view.
            if (! $withHash && isset($f->duration_ms)) {
                $file += ['seconds' => round(((int) $f->duration_ms) / 1000, 1), 'width' => (int) ($f->width ?? 0), 'height' => (int) ($f->height ?? 0)];
            }
            $out[(string) $f->post_id][] = $file;
        }

        return $out;
    }

    /** Removes every file of a post, rows and bytes. Called when the post is deleted. */
    public function forget(string $postId): void
    {
        if (! $this->ready() || ! Str::isUuid($postId)) {
            return;
        }
        $rows = DB::table('feed_post_files')->where('post_id', $postId)->whereNull('deleted_at')->limit(64)->get(['id', 'path']);
        if ($rows->isEmpty()) {
            return;
        }
        DB::table('feed_post_files')->whereIn('id', $rows->pluck('id')->all())->update(['deleted_at' => now(), 'updated_at' => now()]);
        foreach ($rows as $row) {
            Storage::disk($this->disk())->delete((string) $row->path);
        }
    }

    public function disk(): string
    {
        return (string) config('posts.files.disk', 'local');
    }
}
