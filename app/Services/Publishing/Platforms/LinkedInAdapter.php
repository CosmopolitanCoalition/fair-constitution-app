<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Posts to the LinkedIn profile of the person who signed in.
 *
 * The author is the person of the token ("sub" of the user information). Pictures and a document
 * go up in one piece each. A video goes up in the pieces LinkedIn names, and is then finished with
 * the tag of each piece. The post carries one file, several pictures, or none.
 *
 * The sign-in asks only for "w_member_social" (with "openid profile" to know the author). Posting
 * as an organization's LinkedIn Page needs a wider permission that LinkedIn gives only to approved
 * apps, so it is not asked for.
 *
 * The version of the interface is the setting outside_platforms.linkedin_version. LinkedIn retires
 * a version about one year after it starts.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class LinkedInAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://api.linkedin.com',
        'me' => '/v2/userinfo',
        'images' => '/rest/images?action=initializeUpload',
        'videos' => '/rest/videos?action=initializeUpload',
        'videos_done' => '/rest/videos?action=finalizeUpload',
        'documents' => '/rest/documents?action=initializeUpload',
        'posts' => '/rest/posts',
        'id_header' => 'x-restli-id',
        'post_url' => 'https://www.linkedin.com/feed/update/',
    ];

    public function name(): string
    {
        return 'linkedin';
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get(self::API['base'].self::API['me']));
        $sub = $r->json('sub');
        if (! $r->successful() || ! is_string($sub) || $sub === '') {
            return $r->successful() ? PostResult::failed(__('LinkedIn did not say who the account is. Sign in again on the connections page.'), false) : $this->failure($r);
        }
        $author = 'urn:li:person:'.$sub;

        $urns = [];
        $document = null;
        foreach ($draft->attachments as $file) {
            $urn = $this->upload($draft, $file, $author, $credential, $token);
            if ($urn instanceof PostResult) {
                return $urn;
            }
            $urns[] = $urn;
            if (($file['kind'] ?? '') === 'document') {
                $document = mb_substr((string) ($file['name'] ?? __('Document')), 0, 200);
            }
        }
        $body = [
            'author' => $author,
            'commentary' => self::escape($draft->text),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ];
        if (count($urns) === 1) {
            $body['content'] = ['media' => array_filter(['id' => $urns[0], 'title' => $document], fn ($v) => $v !== null)];
        } elseif (count($urns) > 1) {
            $body['content'] = ['multiImage' => ['images' => array_map(fn (string $u) => ['id' => $u], $urns)]];
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->rest($t)->asJson()->post(self::API['base'].self::API['posts'], $body));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->header(self::API['id_header']);
        $id = $id !== '' ? $id : $r->json('id');

        return is_string($id) && $id !== '' ? PostResult::sent($id, self::API['post_url'].$id) : $this->noId();
    }

    /** One file. Returns the name LinkedIn gave it (a urn). */
    private function upload(PostDraft $draft, array $file, string $author, PostCredential $credential, string &$token): string|PostResult
    {
        $path = $this->path($draft, $file);
        if ($path === null) {
            return $this->gone($file);
        }
        $kind = (string) ($file['kind'] ?? '');
        $total = self::size($path);
        $mime = self::mime($file);
        if ($kind === 'video') {
            $r = $this->authed($credential, $token, fn (string $t) => $this->rest($t)->asJson()->post(self::API['base'].self::API['videos'], [
                'initializeUploadRequest' => ['owner' => $author, 'fileSizeBytes' => $total, 'uploadCaptions' => false, 'uploadThumbnail' => false],
            ]));
            $urn = $r->json('value.video');
            if (! $r->successful() || ! is_string($urn)) {
                return $r->successful() ? $this->noId() : $this->failure($r);
            }
            $tags = [];
            foreach ((array) $r->json('value.uploadInstructions', []) as $part) {
                $first = (int) ($part['firstByte'] ?? 0);
                $last = (int) ($part['lastByte'] ?? -1);
                $to = (string) ($part['uploadUrl'] ?? '');
                if (! str_starts_with($to, 'https://') || $last < $first) {
                    return PostResult::failed(__('LinkedIn gave an upload address the box could not use.'), false);
                }
                $up = $this->authed($credential, $token, fn (string $t) => $this->uploader()->withToken($t)
                    ->withBody(self::piece($path, $first, $last - $first + 1), 'application/octet-stream')->put($to));
                if (! $up->successful()) {
                    return $this->failure($up);
                }
                $tags[] = trim((string) $up->header('ETag'), '"');
            }
            $done = $this->authed($credential, $token, fn (string $t) => $this->rest($t)->asJson()->post(self::API['base'].self::API['videos_done'], [
                'finalizeUploadRequest' => ['video' => $urn, 'uploadToken' => (string) $r->json('value.uploadToken', ''), 'uploadedPartIds' => $tags],
            ]));

            return $done->successful() ? $urn : $this->failure($done);
        }
        $start = $kind === 'document' ? self::API['documents'] : self::API['images'];
        $r = $this->authed($credential, $token, fn (string $t) => $this->rest($t)->asJson()->post(self::API['base'].$start, ['initializeUploadRequest' => ['owner' => $author]]));
        $to = (string) $r->json('value.uploadUrl', '');
        $urn = $r->json($kind === 'document' ? 'value.document' : 'value.image');
        if (! $r->successful() || ! is_string($urn) || ! str_starts_with($to, 'https://')) {
            return $r->successful() ? $this->noId() : $this->failure($r);
        }
        $up = $this->authed($credential, $token, fn (string $t) => $this->uploader()->withToken($t)->withBody(self::stream($path), $mime)->put($to));

        return $up->successful() ? $urn : $this->failure($up);
    }

    /** A client with the headers of LinkedIn's versioned interface. */
    private function rest(string $token): \Illuminate\Http\Client\PendingRequest
    {
        return $this->client()->withToken($token)->withHeaders([
            'LinkedIn-Version' => (string) (config('outside_platforms.linkedin_version') ?: now()->subMonthNoOverflow()->format('Ym')),
            'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    /** LinkedIn reads some signs in the text as markup. A backslash before each makes it plain text. */
    public static function escape(string $text): string
    {
        return (string) preg_replace('/([\\\\|{}@\[\]()<>#*_~])/u', '\\\\$1', $text);
    }

    protected function known(Response $r): ?array
    {
        $said = strtolower((string) $r->json('message'));
        if (str_contains($said, 'duplicate')) {
            return [__('LinkedIn refuses a post that repeats an earlier post of this account.'), false];
        }
        if ((int) $r->json('serviceErrorCode') === 65601 || str_contains($said, 'expired')) {
            return [__('LinkedIn no longer accepts the sign-in of this account. Sign in again on the connections page.'), false];
        }

        return null;
    }
}
