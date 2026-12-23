<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Posts to the X account of the owner.
 *
 * Each file goes up in pieces first (start, one call per piece, finish, then a look until X is done
 * with a video). Then the post goes out with the ids of the files.
 *
 * X counts every web address as 23 characters, whatever its length. The check counts the text the
 * same way, so a long address does not count against the limit. X also counts some letters (for
 * example Chinese, Japanese and Korean) as two; that is not counted here.
 *
 * The sign-in asks for "media.write" so files can go up. An account connected before this asks
 * again for that permission when it signs in again.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class XAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://api.x.com/2',
        'init' => '/media/upload/initialize',        // JSON: media_type, total_bytes, media_category
        'append' => '/media/upload/{id}/append',     // multipart: media, segment_index
        'finalize' => '/media/upload/{id}/finalize',
        'status' => '/media/upload?command=STATUS&media_id={id}',
        'tweets' => '/tweets',                        // JSON: text, media.media_ids
        'post_url' => 'https://x.com/i/web/status/',
        'link_length' => 23,
        'piece_min' => 1048576,
        'piece_max' => 4194304,
    ];

    public function name(): string
    {
        return 'x';
    }

    /** The rules are checked on the text as X counts it: each web address as 23 characters. */
    public function check(PostDraft $draft): array
    {
        $counted = (string) preg_replace('#https?://\S+#i', str_repeat('x', self::API['link_length']), $draft->text);
        if ($counted === $draft->text) {
            return parent::check($draft);
        }

        return parent::check(new PostDraft($draft->id, $draft->ownerType, $draft->ownerId, $draft->platform, $counted, $draft->fields,
            $draft->attachments, $draft->publishAt, $draft->accountKind, $draft->accountRef));
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $ids = [];
        foreach ($draft->attachments as $file) {
            $id = $this->upload($draft, $file, $credential, $token);
            if ($id instanceof PostResult) {
                return $id;
            }
            $ids[] = $id;
        }
        $body = ['text' => $draft->text];
        if ($ids !== []) {
            $body['media'] = ['media_ids' => $ids];
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()->post(self::API['base'].self::API['tweets'], $body));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('data.id');

        return is_scalar($id) ? PostResult::sent((string) $id, self::API['post_url'].rawurlencode((string) $id)) : $this->noId();
    }

    /** One file in pieces. Returns the id X gave the file. */
    private function upload(PostDraft $draft, array $file, PostCredential $credential, string &$token): string|PostResult
    {
        $path = $this->path($draft, $file);
        if ($path === null) {
            return $this->gone($file);
        }
        $total = self::size($path);
        $mime = self::mime($file);
        $kind = (string) ($file['kind'] ?? '');
        $category = $kind === 'video' ? 'tweet_video' : (strtolower((string) ($file['ext'] ?? '')) === 'gif' ? 'tweet_gif' : 'tweet_image');
        $at = fn (string $key, string $id = '') => self::API['base'].str_replace('{id}', rawurlencode($id), self::API[$key]);

        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()
            ->post($at('init'), ['media_type' => $mime, 'total_bytes' => $total, 'media_category' => $category]));
        $id = $r->json('data.id');
        if (! $r->successful() || ! is_scalar($id)) {
            return $r->successful() ? $this->noId() : $this->failure($r);
        }
        $id = (string) $id;
        $piece = self::chunkBytes(self::API['piece_min'], self::API['piece_max']);
        for ($offset = 0, $index = 0; $offset < $total; $offset += $piece, $index++) {
            $bytes = self::piece($path, $offset, min($piece, $total - $offset));
            $segment = (string) $index;
            $r = $this->authed($credential, $token, fn (string $t) => $this->uploader()->withToken($t)
                ->attach('media', $bytes, 'piece')->post($at('append', $id), ['segment_index' => $segment]));
            if (! $r->successful()) {
                return $this->failure($r);
            }
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->post($at('finalize', $id)));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $state = (string) $r->json('data.processing_info.state');
        for ($i = 0; $state !== '' && $state !== 'succeeded' && $i < self::pollTimes(); $i++) {
            if ($state === 'failed') {
                return PostResult::failed(__('X could not use the file :name. Check its format and length.', ['name' => mb_substr((string) ($file['name'] ?? ''), 0, 120)]), false);
            }
            $this->pause();
            $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get($at('status', $id)));
            if (! $r->successful()) {
                return $this->failure($r);
            }
            $state = (string) $r->json('data.processing_info.state');
        }
        if ($state !== '' && $state !== 'succeeded') {
            return PostResult::failed(__('X did not finish the file in time. The box tries again later.'), true);
        }

        return $id;
    }

    protected function message(Response $r): ?string
    {
        $said = $r->json('detail') ?? $r->json('errors.0.message') ?? $r->json('title');

        return is_string($said) ? $said : parent::message($r);
    }

    protected function known(Response $r): ?array
    {
        $said = strtolower((string) ($r->json('detail') ?? $r->json('errors.0.message') ?? ''));
        if (str_contains($said, 'duplicate')) {
            return [__('X refuses a post that repeats an earlier post of this account.'), false];
        }
        if ($r->status() === 402 || str_contains((string) $r->json('title'), 'CreditsDepleted') || str_contains($said, 'client-not-enrolled')) {
            return [__('The X app of this account has no access to posting. Check the access level of the app at X.'), false];
        }

        return null;
    }
}
