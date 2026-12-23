<?php

namespace App\Services\Household;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files a household shares. Every active member reads them. A member who is not a guest adds one.
 * The person who added a file, or the head, renames or deletes it.
 *
 * The bytes are stored under households/<household id>/<file id>. The name a person gives is kept
 * in the row only, so no name can point outside that folder.
 */
class HouseholdFiles
{
    public function __construct(private readonly Households $households) {}

    /** The ending of a name in lower case, or '' when it has none. */
    public static function ending(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 ? '' : strtolower(substr($name, $dot + 1));
    }

    /** The type a download is sent as, or null when the household does not keep this kind of file. */
    public static function typeOf(string $name): ?string
    {
        $types = (array) config('household.files.types', []);

        return $types[self::ending($name)] ?? null;
    }

    /**
     * A name that is safe to show and to send as a download name: the last part of any path,
     * with no control characters, quotes or leading dots.
     */
    public static function safeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = (string) substr($name, (int) strrpos('/'.$name, '/'));
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F"<>:|?*%;]+/u', '', $name));
        $name = ltrim($name, '. ');
        $name = rtrim($name, '. ');
        if (mb_strlen($name) > 180) {
            $end = self::ending($name);
            $name = $end !== '' && strlen($end) <= 10 ? mb_substr($name, 0, 179 - strlen($end)).'.'.$end : mb_substr($name, 0, 180);
        }

        return $name === '' ? 'file' : $name;
    }

    /** @return list<array<string, mixed>> the household's files, newest first, as the page shows them */
    public function list(string $userId, string $householdId): array
    {
        $me = $this->households->membership($userId, $householdId);
        if (! $me) {
            return [];
        }
        // Lane audience-rings: the audience class (W-0504) says whether the person reads what this household owns.
        if (! in_array($householdId, app(\App\Services\Sharing\Audience::class)->households($userId), true)) {
            return [];
        }
        $rows = DB::table('household_files')->where('household_id', $householdId)->whereNull('deleted_at')->orderByDesc('created_at')->orderBy('name')->limit(500)->get();
        $people = DB::table('users')->whereIn('id', $rows->pluck('user_id')->filter()->unique()->values())->get(['id', 'name', 'display_name'])->keyBy('id');

        return $rows->map(fn ($f) => [
            'id' => (string) $f->id, 'name' => $f->name, 'mime' => $f->mime, 'bytes' => (int) $f->bytes,
            'added_at' => (string) $f->created_at,
            'added_by' => $f->user_id && isset($people[$f->user_id]) ? (($people[$f->user_id]->display_name ?: $people[$f->user_id]->name) ?: '') : '',
            'can_change' => $this->mayChange($me, $f),
            'url' => "/household/{$householdId}/files/{$f->id}",
        ])->values()->all();
    }

    /** One file of the household, or null. */
    public function find(string $householdId, string $fileId): ?object
    {
        return DB::table('household_files')->where('household_id', $householdId)->where('id', $fileId)->whereNull('deleted_at')->first();
    }

    /** Store an uploaded file. Returns a sentence when it cannot be kept. */
    public function add(string $userId, string $householdId, UploadedFile $file, ?string $name = null): ?string
    {
        $me = $this->households->membership($userId, $householdId);
        if (! $me || $me->role === 'guest') {
            return __('Guests read the files. They do not add files.');
        }
        $name = self::safeName($name !== null && trim($name) !== '' ? $name : (string) $file->getClientOriginalName());
        $mime = self::typeOf($name);
        if ($mime === null) {
            return __('This kind of file is not kept here. Use a document, a picture, a sheet, a sound or video file, or a zip file.');
        }
        $bytes = (int) $file->getSize();
        if ($bytes > ((int) config('household.files.max_mb', 25)) * 1024 * 1024) {
            return __('This file is too large. The limit is :value MB.', ['value' => (int) config('household.files.max_mb', 25)]);
        }
        $used = (int) DB::table('household_files')->where('household_id', $householdId)->whereNull('deleted_at')->sum('bytes');
        if ($used + $bytes > ((int) config('household.files.max_total_mb', 2048)) * 1024 * 1024) {
            return __('The household has no room left for this file. Delete files you no longer need first.');
        }
        $id = (string) Str::uuid();
        $stored = $file->storeAs("households/{$householdId}", $id, ['disk' => $this->disk()]);
        if (! is_string($stored) || $stored === '') {
            return __('The file could not be saved. Try again.');
        }
        try {
            DB::table('household_files')->insert(['id' => $id, 'household_id' => $householdId, 'user_id' => $userId, 'name' => $name, 'mime' => $mime,
                'bytes' => $bytes, 'path' => $stored, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            // No row, so no bytes: a file with no row is never listed, counted or deleted.
            Storage::disk($this->disk())->delete($stored);
            throw $e;
        }

        return null;
    }

    /** Give a file a new name. The ending stays, so the file stays the kind it was. */
    public function rename(string $userId, string $householdId, string $fileId, string $name): ?string
    {
        $me = $this->households->membership($userId, $householdId);
        $file = $me ? $this->find($householdId, $fileId) : null;
        if (! $file || ! $this->mayChange($me, $file)) {
            return __('Only the person who added this file, or the head of the household, changes it.');
        }
        $name = self::safeName($name);
        $end = self::ending((string) $file->name);
        if ($end !== '' && self::ending($name) !== $end) {
            $name = mb_substr($name, 0, 179 - strlen($end)).'.'.$end;
        }
        DB::table('household_files')->where('id', $file->id)->update(['name' => $name, 'updated_at' => now()]);

        return null;
    }

    /** Remove a file from the list and from the disk. */
    public function delete(string $userId, string $householdId, string $fileId): ?string
    {
        $me = $this->households->membership($userId, $householdId);
        $file = $me ? $this->find($householdId, $fileId) : null;
        if (! $file || ! $this->mayChange($me, $file)) {
            return __('Only the person who added this file, or the head of the household, deletes it.');
        }
        DB::table('household_files')->where('id', $file->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        Storage::disk($this->disk())->delete((string) $file->path);

        return null;
    }

    public function disk(): string
    {
        return (string) config('household.files.disk', 'local');
    }

    /** The head changes any file. Another member who is not a guest changes the files they added. */
    private function mayChange(object $member, object $file): bool
    {
        return $member->role === 'head' || ($member->role !== 'guest' && (string) $file->user_id === (string) $member->user_id);
    }
}
