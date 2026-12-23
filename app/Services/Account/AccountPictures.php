<?php

namespace App\Services\Account;

use App\Models\User;
use App\Services\Feed\PostMedia;
use App\Services\Sites\SiteRefused;
use App\Support\PictureResizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-1103: the picture a person sets for their own account. It shows where the person is named:
 * the profile card, the member list of an organization, and the header of the person who is
 * signed in.
 *
 * The picture is a JPEG or PNG file. The box keeps the middle square of it, 256 pixels on each
 * side: the file a person sent is not kept. People who are signed in on this box see it. The
 * address of a picture carries its version, so a new picture shows at once.
 */
class AccountPictures
{
    /** Pixels on each side of the kept picture. */
    public const SIDE = 256;

    private static bool $ready = false;

    /** Only a true answer is kept. */
    public function ready(): bool
    {
        if (self::$ready && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$ready = Schema::hasTable('account_pictures');
    }

    /** Keeps this picture for the account. Answers its address. */
    public function set(User $u, UploadedFile $file): string
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for account pictures yet.'));
        }
        $maxMb = PostMedia::limits()['picture_max_mb'];
        $bytes = (int) $file->getSize();
        if ($bytes <= 0 || $bytes > $maxMb * 1024 * 1024) {
            throw new SiteRefused(__('This picture is too large. The limit is :max_mb MB.', ['max_mb' => $maxMb]));
        }
        $real = (string) $file->getRealPath();
        $facts = $real !== '' ? PictureResizer::facts($real) : null;
        if ($facts === null) {
            throw new SiteRefused(__('An account picture is a JPEG or PNG picture.'));
        }
        $square = PictureResizer::square($real, self::SIDE);
        if ($square === null) {
            throw new SiteRefused(__('This box could not work on that picture. Try a smaller one.'));
        }
        $uid = (string) $u->getKey();
        $path = 'account-pictures/'.$uid;
        $disk = Storage::disk($this->disk());
        if (! $disk->put($path, $square)) {
            throw new SiteRefused(__('The picture could not be saved. Try again.'));
        }
        $version = substr(hash('sha256', $square), 0, 12);
        $row = ['path' => $path, 'mime' => $facts[2], 'version' => $version, 'updated_at' => now()];
        if (DB::table('account_pictures')->where('user_id', $uid)->exists()) {
            DB::table('account_pictures')->where('user_id', $uid)->update($row);
        } else {
            DB::table('account_pictures')->insert($row + ['user_id' => $uid, 'created_at' => now()]);
        }

        return self::address($uid, $version);
    }

    public function remove(User $u): void
    {
        if (! $this->ready()) {
            return;
        }
        $uid = (string) $u->getKey();
        $row = DB::table('account_pictures')->where('user_id', $uid)->first(['path']);
        if ($row !== null) {
            Storage::disk($this->disk())->delete((string) $row->path);
            DB::table('account_pictures')->where('user_id', $uid)->delete();
        }
    }

    /** The address of the picture of one person, or null. One read by the key. */
    public function url(string $userId): ?string
    {
        return $this->urls([$userId])[$userId] ?? null;
    }

    /**
     * The addresses of the pictures of these people. One read by the keys; a person with no picture is not in the answer.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function urls(array $userIds): array
    {
        $userIds = array_values(array_filter(array_unique($userIds), fn ($id) => is_string($id) && Str::isUuid($id)));
        if ($userIds === [] || ! $this->ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table('account_pictures')->whereIn('user_id', array_slice($userIds, 0, 500))->get(['user_id', 'version']) as $r) {
            $out[(string) $r->user_id] = self::address((string) $r->user_id, (string) $r->version);
        }

        return $out;
    }

    /** The picture file of one person, or "not found". */
    public function send(string $userId): Response
    {
        $row = $this->ready() && Str::isUuid($userId) ? DB::table('account_pictures')->where('user_id', strtolower($userId))->first() : null;
        $disk = Storage::disk($this->disk());
        if ($row === null || ! $disk->exists((string) $row->path)) {
            return response('', 404);
        }

        return $disk->response((string) $row->path, null, [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // The address carries the version of the picture, so a kept copy is never an old picture.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public static function address(string $userId, string $version): string
    {
        return '/people/'.$userId.'/picture?v='.$version;
    }

    private function disk(): string
    {
        return (string) config('posts.files.disk', 'local');
    }
}
