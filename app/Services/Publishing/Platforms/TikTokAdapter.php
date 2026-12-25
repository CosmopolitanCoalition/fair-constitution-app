<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use App\Support\ReaderLanguage;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Publishes one video to the TikTok account of the owner.
 *
 * The steps: ask TikTok who may see posts of this account, start the post with the size of the
 * file and the count of pieces, send the pieces to the upload address TikTok gives, then look until
 * TikTok says the post is done. TikTok asks for pieces of 5 to 64 MB; the last piece takes the rest.
 * A file under 5 MB goes in one piece.
 *
 * Who can see it is the field "privacy": public, friends, followers or private. Empty means
 * private. TikTok lets an app it has not reviewed post only privately.
 *
 * Photo posts are not sent: TikTok fetches photos only from a web address of a domain it has
 * checked for the app, which is not built.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class TikTokAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://open.tiktokapis.com/v2',
        'creator' => '/post/publish/creator_info/query/',   // privacy_level_options
        'init' => '/post/publish/video/init/',              // post_info, source_info (FILE_UPLOAD)
        'status' => '/post/publish/status/fetch/',          // publish_id
        'piece_min' => 5242880,
        'piece_max' => 67108864,
    ];

    /** The words of the field "privacy" and TikTok's names for them. */
    public const PRIVACY = [
        'public' => 'PUBLIC_TO_EVERYONE',
        'friends' => 'MUTUAL_FOLLOW_FRIENDS',
        'followers' => 'FOLLOWER_OF_CREATOR',
        'private' => 'SELF_ONLY',
    ];

    public function name(): string
    {
        return 'tiktok';
    }

    public function check(PostDraft $draft): array
    {
        $out = parent::check($draft);
        foreach ($draft->attachments as $file) {
            if (($file['kind'] ?? '') === 'image') {
                $out[] = __('This box sends videos to TikTok. Photo posts need a web address that TikTok has checked, which is not built yet.');
                break;
            }
        }
        $p = strtolower(trim((string) ($draft->fields['privacy'] ?? '')));
        if ($p !== '' && ! isset(self::PRIVACY[$p])) {
            $out[] = __('Who can see it must be public, friends, followers or private.');
        }

        return $out;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $file = $draft->attachments[0] ?? null;
        if (! is_array($file) || ($file['kind'] ?? '') !== 'video') {
            return PostResult::failed(__('A TikTok post needs one video.'), false);
        }
        $path = $this->path($draft, $file);
        if ($path === null) {
            return $this->gone($file);
        }
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $word = strtolower(trim((string) ($draft->fields['privacy'] ?? ''))) ?: 'private';
        $privacy = self::PRIVACY[$word] ?? 'SELF_ONLY';

        // The body is an empty object. An empty PHP array would go out as a list, and TikTok refuses a list.
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->withBody('{}', 'application/json')->post(self::API['base'].self::API['creator']));
        if ($this->refused($r)) {
            return $this->failure($r);
        }
        $allowed = (array) $r->json('data.privacy_level_options', []);
        if ($allowed !== [] && ! in_array($privacy, $allowed, true)) {
            $words = array_keys(array_intersect(self::PRIVACY, $allowed));

            return PostResult::failed(__('TikTok does not allow ":word" for this account.:value', ['word' => $word, 'value' => ($words !== [] ? ' '.__('It allows: :words.', ['words' => ReaderLanguage::list($words)]) : '')]), false);
        }

        $total = self::size($path);
        $piece = self::chunkBytes(self::API['piece_min'], self::API['piece_max']);
        if ($total < self::API['piece_min'] || $total <= $piece) {
            // A file that fits in one piece goes whole, with the piece size equal to the file size.
            // TikTok counts the pieces as the size divided by the piece size, rounded down, so a piece
            // larger than the file would give a count of zero.
            $piece = max(1, $total);
            $count = 1;
        } else {
            $count = max(1, intdiv($total, $piece));
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()->post(self::API['base'].self::API['init'], [
            'post_info' => ['title' => $draft->text, 'privacy_level' => $privacy, 'disable_comment' => false, 'disable_duet' => false, 'disable_stitch' => false],
            'source_info' => ['source' => 'FILE_UPLOAD', 'video_size' => $total, 'chunk_size' => $piece, 'total_chunk_count' => $count],
        ]));
        $publish = $r->json('data.publish_id');
        $to = (string) $r->json('data.upload_url', '');
        if ($this->refused($r) || ! is_string($publish) || ! str_starts_with($to, 'https://')) {
            return $this->refused($r) ? $this->failure($r) : $this->noId();
        }
        $mime = self::mime($file);
        for ($i = 0; $i < $count; $i++) {
            $start = $i * $piece;
            // The last piece takes the rest of the file.
            $length = $i === $count - 1 ? $total - $start : $piece;
            $up = $this->uploader()->withHeaders(['Content-Range' => 'bytes '.$start.'-'.($start + $length - 1).'/'.$total])
                ->withBody(self::piece($path, $start, $length), $mime)->put($to);
            if (! $up->successful()) {
                return $this->failure($up);
            }
        }

        for ($i = 0; $i < self::pollTimes(); $i++) {
            $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()->post(self::API['base'].self::API['status'], ['publish_id' => $publish]));
            if ($this->refused($r)) {
                return $this->failure($r);
            }
            $state = (string) $r->json('data.status');
            if ($state === 'PUBLISH_COMPLETE') {
                $post = $r->json('data.publicaly_available_post_id.0');

                return PostResult::sent(is_scalar($post) ? (string) $post : $publish);
            }
            if ($state === 'FAILED') {
                return PostResult::failed(__('TikTok could not publish the video:value.', ['value' => (is_string($r->json('data.fail_reason')) ? ' ('.$this->scrub($r->json('data.fail_reason')).')' : '')]), false);
            }
            $this->pause();
        }

        // TikTok has the whole file and keeps working on it. The post counts as sent; TikTok's own id names it.
        return PostResult::sent($publish);
    }

    /** True when TikTok refused the call: an error status, or an error code other than "ok". */
    private function refused(Response $r): bool
    {
        $code = $r->json('error.code');

        return ! $r->successful() || (is_string($code) && $code !== 'ok');
    }

    protected function known(Response $r): ?array
    {
        return match ((string) $r->json('error.code')) {
            'access_token_invalid' => [__('TikTok no longer accepts the sign-in of this account. Sign in again on the connections page.'), false],
            'scope_not_authorized' => [__('TikTok says the account did not allow posting videos. Sign in again and allow every permission the box asks for.'), false],
            'spam_risk_too_many_posts' => [__('TikTok says this account has posted as many times as it may today.'), false],
            'spam_risk_user_banned_from_posting' => [__('TikTok does not let this account post now.'), false],
            'unaudited_client_can_only_post_to_private_accounts' => [__('TikTok has not reviewed the app yet, so it posts only to a private account. Set the account to private at TikTok, or ask TikTok to review the app.'), false],
            'privacy_level_option_mismatch' => [__('TikTok does not allow this choice of who can see it for this account.'), false],
            'rate_limit_exceeded' => [__('TikTok asked the box to wait. The box tries again later.'), true],
            default => null,
        };
    }

    /** A failure for an answer with an error code and a good status. */
    protected function failure(Response $r): PostResult
    {
        if ($r->successful()) {
            $known = $this->known($r);
            $said = $this->message($r);

            return $known !== null ? PostResult::failed($known[0], $known[1])
                : PostResult::failed(__('TikTok refused the post.:value', ['value' => ($said !== null && $said !== '' ? ' '.__('TikTok said: ":scrub"', ['scrub' => $this->scrub($said)]) : '')]), false);
        }

        return parent::failure($r);
    }
}
