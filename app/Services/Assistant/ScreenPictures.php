<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-0566 - a picture of the screen that the person shares with one request.
 *
 * The browser takes the picture only after the person agrees, each time. The node checks it here:
 * its type, its size and how many the person sent this minute. The picture is used for one answer
 * and then dropped. It is stored only when the person says keep it. A kept picture lives on the
 * private disk under people/<person id>/screens/<picture id> and only that person reads it.
 */
class ScreenPictures
{
    /** The picture types the node accepts => the first bytes each one starts with, and the ending of its name. */
    public const TYPES = [
        'image/jpeg' => ['magic' => "\xFF\xD8\xFF", 'ending' => 'jpg'],
        'image/png' => ['magic' => "\x89PNG\r\n\x1A\n", 'ending' => 'png'],
        'image/webp' => ['magic' => 'RIFF', 'ending' => 'webp'],
    ];

    /**
     * Check what the browser sent. The data is base64, with or without a "data:" start.
     *
     * @param  array<string, mixed>  $sent
     * @return array{ok: true, type: string, bytes: string}|array{ok: false, denied: string, text: string}
     */
    public function read(array $sent): array
    {
        $type = (string) ($sent['type'] ?? '');
        if (! isset(self::TYPES[$type])) {
            return $this->no('picture-type', __('That kind of picture is not accepted. Use a JPEG, PNG or WebP picture.'));
        }
        $data = (string) ($sent['data'] ?? '');
        if (str_starts_with($data, 'data:')) {
            $comma = strpos($data, ',');
            // The type named in the data must be the type that was declared.
            if ($comma === false || substr($data, 0, $comma) !== 'data:'.$type.';base64') {
                return $this->no('picture-type', __('That kind of picture is not accepted. Use a JPEG, PNG or WebP picture.'));
            }
            $data = substr($data, $comma + 1);
        }
        $maxKb = max(1, (int) config('assistant.picture.max_kb', 1536));
        // Four base64 characters hold three bytes. A picture over the limit is refused before it is decoded.
        if (strlen($data) > (int) ceil($maxKb * 1024 * 4 / 3) + 4) {
            return $this->no('picture-too-large', __('That picture is too large. The limit is :max_kb KB.', ['max_kb' => $maxKb]));
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') {
            return $this->no('picture-type', __('The picture could not be read. Try again.'));
        }
        if (strlen($bytes) > $maxKb * 1024) {
            return $this->no('picture-too-large', __('That picture is too large. The limit is :max_kb KB.', ['max_kb' => $maxKb]));
        }
        // The bytes must be the declared type: the first bytes, then what the picture itself says.
        $size = str_starts_with($bytes, self::TYPES[$type]['magic']) ? @getimagesizefromstring($bytes) : false;
        if (! is_array($size) || ($size['mime'] ?? '') !== $type) {
            return $this->no('picture-type', __('That kind of picture is not accepted. Use a JPEG, PNG or WebP picture.'));
        }
        $maxEdge = max(1, (int) config('assistant.picture.max_edge', 2048));
        if ((int) $size[0] < 1 || (int) $size[1] < 1 || max((int) $size[0], (int) $size[1]) > $maxEdge) {
            return $this->no('picture-too-large', trans_choice('{1} That picture is too large. The longest side may be :max_edge pixel.|[2,*] That picture is too large. The longest side may be :max_edge pixels.', (int) $maxEdge, ['max_edge' => $maxEdge]));
        }

        return ['ok' => true, 'type' => $type, 'bytes' => $bytes];
    }

    /** Count one picture for this person. False when they sent too many this minute. */
    public function allow(string $userId): bool
    {
        $key = 'assistant-picture:'.$userId;
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('assistant.picture.per_minute', 6)))) {
            return false;
        }
        RateLimiter::hit($key, 60);

        return true;
    }

    /**
     * Keep a checked picture in the person's own private files.
     *
     * @return array{id: string, name: string, url: string}|string the kept picture, or a sentence when it cannot be kept
     */
    public function keep(string $userId, string $type, string $bytes, ?string $page = null): array|string
    {
        if (! isset(self::TYPES[$type])) {
            return __('That kind of picture is not kept.');
        }
        $max = max(1, (int) config('assistant.picture.keep_max', 200));
        if (DB::table('screen_pictures')->where('user_id', $userId)->whereNull('deleted_at')->count() >= $max) {
            return trans_choice('{1} The picture was not kept. You already keep :max picture. Delete some first.|[2,*] The picture was not kept. You already keep :max pictures. Delete some first.', (int) $max, ['max' => $max]);
        }
        $id = (string) Str::uuid();
        $path = "people/{$userId}/screens/{$id}";
        if (! Storage::disk($this->disk())->put($path, $bytes)) {
            return __('The picture could not be kept. Try again.');
        }
        $name = __('Screen :time', ['time' => now()->utc()->format('Y-m-d H.i.s')]).'.'.self::TYPES[$type]['ending'];
        try {
            DB::table('screen_pictures')->insert(['id' => $id, 'user_id' => $userId, 'name' => $name, 'mime' => $type, 'bytes' => strlen($bytes), 'path' => $path,
                'page' => is_string($page) && str_starts_with($page, '/') ? mb_substr($page, 0, 200) : null, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            // No row, so no bytes: a picture with no row is never listed or deleted.
            Storage::disk($this->disk())->delete($path);
            throw $e;
        }

        return ['id' => $id, 'name' => $name, 'url' => "/workspace/screen-pictures/{$id}"];
    }

    /** @return list<array{id: string, name: string, bytes: int, page: ?string, kept_at: string, url: string}> the person's kept pictures, newest first */
    public function list(string $userId): array
    {
        return DB::table('screen_pictures')->where('user_id', $userId)->whereNull('deleted_at')->orderByDesc('created_at')->orderBy('id')
            ->limit(max(1, (int) config('assistant.picture.keep_max', 200)))->get()
            ->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) $p->name, 'bytes' => (int) $p->bytes, 'page' => $p->page,
                'kept_at' => (string) $p->created_at, 'url' => "/workspace/screen-pictures/{$p->id}"])->values()->all();
    }

    /** One kept picture of this person, or null. Another person's picture is never found. */
    public function find(string $userId, string $id): ?object
    {
        return DB::table('screen_pictures')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->first();
    }

    /** Remove a kept picture from the list and from the disk. False when the person has no such picture. */
    public function delete(string $userId, string $id): bool
    {
        $row = $this->find($userId, $id);
        if (! $row) {
            return false;
        }
        DB::table('screen_pictures')->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        Storage::disk($this->disk())->delete((string) $row->path);

        return true;
    }

    public function disk(): string
    {
        return (string) config('assistant.picture.disk', 'local');
    }

    /** @return array{ok: false, denied: string, text: string} */
    private function no(string $denied, string $text): array
    {
        return ['ok' => false, 'denied' => $denied, 'text' => $text];
    }
}
