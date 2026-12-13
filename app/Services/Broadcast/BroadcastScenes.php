<?php

namespace App\Services\Broadcast;

use App\Models\UserMediaPref;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A person's scenes for a room broadcast. A scene is a layout, a title strip, a name strip and the
 * choice to show the person's overlay picture. The browser draws the scenes; this class only keeps
 * them. They live in the person's one media preferences document (user_media_prefs) under the key
 * "broadcastScenes". The overlay picture is a file on the private disk, in a folder per person.
 * The same limits are in resources/js/lib/broadcastScenes.js.
 */
class BroadcastScenes
{
    public const KEY = 'broadcastScenes';

    public const DISK = 'local';

    public const MAX_SCENES = 8;

    public const LAYOUTS = ['speaker', 'grid', 'screen'];

    public const CORNERS = ['top_left', 'top_right', 'bottom_left', 'bottom_right'];

    public const SIZES = ['small', 'medium', 'large'];

    /** The largest overlay picture, in kilobytes. */
    public const PICTURE_MAX_KB = 2048;

    /** The longest side of an overlay picture, in pixels. */
    public const PICTURE_MAX_SIDE = 4096;

    /** The picture types a person may upload, and the file ending each one is stored with. */
    public const PICTURE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    /** True when the preferences table is present. A fresh install or a test fixture may lack it. */
    public static function ready(): bool
    {
        return Schema::hasTable('user_media_prefs');
    }

    /**
     * The person's saved scenes, the scene that is on, and the overlay picture.
     *
     * @return array{scenes: list<array<string, mixed>>, active: string|null, picture: array<string, mixed>|null}
     */
    public function read(string $userId): array
    {
        $doc = self::ready() ? (UserMediaPref::documentFor($userId)[self::KEY] ?? null) : null;
        $doc = is_array($doc) ? $doc : [];
        $scenes = array_values(array_filter($doc['scenes'] ?? [], 'is_array'));
        $picture = is_array($doc['picture'] ?? null) && is_string($doc['picture']['path'] ?? null) ? $doc['picture'] : null;

        return ['scenes' => $scenes, 'active' => is_string($doc['active'] ?? null) ? $doc['active'] : null, 'picture' => $picture];
    }

    /**
     * Save the person's scenes. The caller has validated the fields; this keeps only the known
     * ones. The scene that is on must be one of the saved scenes, else the first scene is on.
     *
     * @param  list<array<string, mixed>>  $scenes
     * @return array{scenes: list<array<string, mixed>>, active: string|null, picture: array<string, mixed>|null}
     */
    public function save(string $userId, array $scenes, ?string $active): array
    {
        $clean = [];
        foreach (array_slice($scenes, 0, self::MAX_SCENES) as $s) {
            $clean[] = [
                'id' => (string) $s['id'],
                'name' => self::text($s['name'] ?? '', 40),
                'layout' => in_array($s['layout'] ?? null, self::LAYOUTS, true) ? $s['layout'] : 'grid',
                'title' => self::text($s['title'] ?? '', 80),
                'lower_name' => self::text($s['lower_name'] ?? '', 60),
                'lower_note' => self::text($s['lower_note'] ?? '', 80),
                'picture' => (bool) ($s['picture'] ?? false),
                'picture_corner' => in_array($s['picture_corner'] ?? null, self::CORNERS, true) ? $s['picture_corner'] : 'top_right',
                'picture_size' => in_array($s['picture_size'] ?? null, self::SIZES, true) ? $s['picture_size'] : 'small',
            ];
        }
        $ids = array_column($clean, 'id');
        $this->write($userId, ['scenes' => $clean, 'active' => in_array($active, $ids, true) ? $active : ($ids[0] ?? null)]);

        return $this->read($userId);
    }

    /**
     * Keep an uploaded overlay picture and remove the one it replaces. Returns null when the file
     * is not a picture of an allowed type or its sides are too long. The type is read from the
     * file's content, never from the name the browser sent.
     *
     * @return array<string, mixed>|null
     */
    public function storePicture(string $userId, UploadedFile $file): ?array
    {
        // The picture reader names the type from the bytes. That type decides the stored ending and the type served.
        $size = @getimagesize((string) $file->getRealPath());
        $mime = is_array($size) ? (string) ($size['mime'] ?? '') : '';
        $ext = self::PICTURE_TYPES[$mime] ?? null;
        if (! $ext || ! $size || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > self::PICTURE_MAX_SIDE) {
            return null;
        }
        $old = $this->read($userId)['picture'];
        $name = Str::lower(Str::random(24)).'.'.$ext;
        $path = Storage::disk(self::DISK)->putFileAs(self::folder($userId), $file, $name);
        if (! is_string($path)) {
            return null;
        }
        $picture = ['path' => $path, 'mime' => $mime, 'bytes' => (int) $file->getSize(), 'width' => (int) $size[0], 'height' => (int) $size[1], 'v' => Str::lower(Str::random(8))];
        $this->write($userId, ['picture' => $picture]);
        if ($old && $old['path'] !== $path) {
            Storage::disk(self::DISK)->delete($old['path']);
        }

        return $picture;
    }

    /** Remove the person's overlay picture: the file and its record. */
    public function removePicture(string $userId): void
    {
        $old = $this->read($userId)['picture'];
        if ($old) {
            Storage::disk(self::DISK)->delete($old['path']);
        }
        $this->write($userId, ['picture' => null]);
    }

    /** The folder on the private disk that holds one person's overlay picture. */
    public static function folder(string $userId): string
    {
        return 'broadcast-scenes/'.$userId;
    }

    /**
     * What the browser needs to know about the overlay picture. The storage path stays on the server.
     *
     * @param  array<string, mixed>|null  $picture
     * @return array<string, mixed>|null
     */
    public static function pictureView(?array $picture): ?array
    {
        return $picture ? [
            'url' => '/broadcasts/scenes/picture?v='.($picture['v'] ?? ''),
            'width' => $picture['width'] ?? null, 'height' => $picture['height'] ?? null, 'bytes' => $picture['bytes'] ?? null,
        ] : null;
    }

    /**
     * Merge the given parts into the person's scenes record. The other keys of the preferences
     * document (the video player's choices) are left as they are.
     *
     * @param  array<string, mixed>  $parts
     */
    private function write(string $userId, array $parts): void
    {
        $pref = UserMediaPref::firstOrNew(['user_id' => $userId]);
        $prefs = $pref->prefs ?? [];
        $prefs[self::KEY] = array_merge(is_array($prefs[self::KEY] ?? null) ? $prefs[self::KEY] : [], $parts);
        $pref->prefs = $prefs;
        $pref->save();
    }

    /** One line of text: runs of white space become one space, then the text is cut to the limit. */
    private static function text(mixed $v, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), 0, $max);
    }
}
