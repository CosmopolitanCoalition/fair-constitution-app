<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Uploads one video to the YouTube channel of the owner.
 *
 * The upload is resumable: the first call sends the title, the description (the text of the post)
 * and who can see it, and YouTube answers with an upload address. The file then goes in pieces of a
 * whole number of 256 KiB. YouTube answers 308 after each piece until the last one, which gives the
 * video's id. Only one piece is held in memory at a time.
 *
 * Who can see it is the field "visibility": public, unlisted or private. Empty means private, so a
 * video is never public by mistake. Google keeps every video private that an app uploads before
 * Google has checked the app.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class YouTubeAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'start' => 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status',
        'watch' => 'https://www.youtube.com/watch?v=',
        'category' => '22',                 // "People and blogs", the usual default
        'step' => 262144,                   // pieces are whole numbers of 256 KiB
        'piece_max' => 268435456,           // 256 MiB at most in one piece
    ];

    public const VISIBILITY = ['public', 'unlisted', 'private'];

    public function name(): string
    {
        return 'youtube';
    }

    public function check(PostDraft $draft): array
    {
        $out = parent::check($draft);
        $v = strtolower(trim((string) ($draft->fields['visibility'] ?? '')));
        if ($v !== '' && ! in_array($v, self::VISIBILITY, true)) {
            $out[] = __('Who can see it must be public, unlisted or private.');
        }

        return $out;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $file = $draft->attachments[0] ?? null;
        if (! is_array($file)) {
            return PostResult::failed(__('A YouTube post needs one video.'), false);
        }
        $path = $this->path($draft, $file);
        if ($path === null) {
            return $this->gone($file);
        }
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $total = self::size($path);
        $visibility = strtolower(trim((string) ($draft->fields['visibility'] ?? '')));
        $meta = [
            'snippet' => ['title' => mb_substr(trim((string) ($draft->fields['title'] ?? '')), 0, 100), 'description' => $draft->text, 'categoryId' => self::API['category']],
            'status' => ['privacyStatus' => in_array($visibility, self::VISIBILITY, true) ? $visibility : 'private', 'selfDeclaredMadeForKids' => false],
        ];
        $mime = self::mime($file);
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)
            ->withHeaders(['X-Upload-Content-Length' => (string) $total, 'X-Upload-Content-Type' => $mime])
            ->asJson()->post(self::API['start'], $meta));
        $session = $r->header('Location');
        if (! $r->successful() || ! is_string($session) || ! str_starts_with($session, 'https://')) {
            return $r->successful() ? PostResult::failed(__('YouTube did not give an upload address. The box tries again later.'), true) : $this->failure($r);
        }

        $piece = self::chunkBytes(self::API['step'], self::API['piece_max'], self::API['step']);
        $offset = 0;
        // A bound on the pieces: twice the count needed, so a piece YouTube lost can go again, never without end.
        $left = 2 * (intdiv($total, $piece) + 1) + 2;
        while ($left-- > 0) {
            $length = min($piece, $total - $offset);
            $last = $offset + $length >= $total;
            $range = $total === 0 ? 'bytes */0' : 'bytes '.$offset.'-'.($offset + $length - 1).'/'.$total;
            $r = $this->authed($credential, $token, fn (string $t) => $this->uploader()->withToken($t)
                ->withHeaders(['Content-Range' => $range])
                ->withBody(self::piece($path, $offset, $length), $mime)->put($session));
            if ($r->successful()) {
                $id = $r->json('id');

                return is_string($id) && $id !== '' ? PostResult::sent($id, self::API['watch'].rawurlencode($id)) : $this->noId();
            }
            if ($r->status() !== 308 || $last) {
                return $this->failure($r);
            }
            // YouTube says how much it holds: "Range: bytes=0-N". The next piece starts after N.
            $held = (string) $r->header('Range');
            $offset = preg_match('/bytes=0-(\d+)/', $held, $m) ? (int) $m[1] + 1 : $offset + $length;
        }

        return PostResult::failed(__('YouTube did not take the whole video. The box tries again later.'), true);
    }

    protected function message(Response $r): ?string
    {
        $said = $r->json('error.message');

        return is_string($said) ? $said : parent::message($r);
    }

    protected function known(Response $r): ?array
    {
        return match ((string) $r->json('error.errors.0.reason')) {
            'quotaExceeded' => [__('YouTube says the daily limit of the app is used up. The box tries again later.'), true],
            'uploadLimitExceeded' => [__('YouTube says this channel has uploaded as many videos as it may for now.'), false],
            'youtubeSignupRequired' => [__('This Google account has no YouTube channel yet. Make one at YouTube first.'), false],
            'invalidTitle' => [__('YouTube refused the title. A title cannot be empty or use the signs < and >.'), false],
            'invalidDescription' => [__('YouTube refused the text of the post. It cannot use the signs < and >.'), false],
            'authError', 'invalidCredentials' => [__('YouTube no longer accepts the sign-in of this account. Sign in again on the connections page.'), false],
            default => null,
        };
    }
}
