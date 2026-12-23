<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Publishes to an Instagram professional account linked to a Page.
 *
 * Instagram takes no file in the call. It fetches each file from a web address: the node gives a
 * short-lived signed link to the file (PostFileLinks). So the node must be reachable from the
 * internet. The steps: one container per file (a picture, or a video as a reel), a carousel
 * container when there are several files, a look at each container until Instagram is done with
 * it, then the publish call. The text of the post is the caption.
 *
 * The account is "ig_user_id" of the connection, or else the first Instagram account linked to a
 * Page the person manages.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class InstagramAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'graph' => 'https://graph.facebook.com/v21.0',
        'accounts' => '/me/accounts?fields=instagram_business_account',
        'media' => '/{ig}/media',             // image_url | media_type=REELS + video_url | media_type=CAROUSEL + children; caption
        'status' => '/{id}?fields=status_code', // FINISHED | IN_PROGRESS | ERROR | EXPIRED
        'publish' => '/{ig}/media_publish',   // creation_id
    ];

    public function name(): string
    {
        return 'instagram';
    }

    public function check(PostDraft $draft): array
    {
        $out = parent::check($draft);
        if ($draft->attachments !== [] && ! PostFileLinks::publicNode()) {
            $out[] = PostFileLinks::notPublic($this->named());
        }

        return $out;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        if (! PostFileLinks::publicNode()) {
            return PostResult::failed(PostFileLinks::notPublic($this->named()), false);
        }
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $ig = $this->account($credential, $token);
        if ($ig instanceof PostResult) {
            return $ig;
        }
        $at = fn (string $key, string $id = '') => self::API['graph'].str_replace(['{ig}', '{id}'], [$ig, $id], self::API[$key]);
        $several = count($draft->attachments) > 1;
        $children = [];
        foreach ($draft->attachments as $i => $file) {
            if ($this->path($draft, $file) === null) {
                return $this->gone($file);
            }
            $link = PostFileLinks::url($draft, $i);
            if ($link === null) {
                return PostResult::failed(__('The post has no id yet, so Instagram cannot fetch its files.'), false);
            }
            $body = ($file['kind'] ?? '') === 'video'
                ? ['media_type' => $several ? 'VIDEO' : 'REELS', 'video_url' => $link]
                : ['image_url' => $link];
            if ($several) {
                $body['is_carousel_item'] = true;
            } else {
                $body['caption'] = $draft->text;
            }
            $made = $this->container($credential, $token, $at('media'), $body);
            if ($made instanceof PostResult) {
                return $made;
            }
            $children[] = $made;
        }
        if ($children === []) {
            return PostResult::failed(__('An Instagram post needs at least one picture or video.'), false);
        }
        $creation = $children[0];
        if ($several) {
            $made = $this->container($credential, $token, $at('media'), ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $draft->text]);
            if ($made instanceof PostResult) {
                return $made;
            }
            $creation = $made;
        }
        foreach ($several ? array_merge($children, [$creation]) : [$creation] as $id) {
            $ready = $this->ready($credential, $token, $at('status', $id));
            if ($ready instanceof PostResult) {
                return $ready;
            }
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()->post($at('publish'), ['creation_id' => $creation]));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('id');

        return is_scalar($id) ? PostResult::sent((string) $id) : $this->noId();
    }

    /** The Instagram account to post as. */
    private function account(PostCredential $credential, string &$token): string|PostResult
    {
        $set = preg_replace('/[^0-9]/', '', (string) ($this->settings['ig_user_id'] ?? ''));
        if ($set !== '') {
            return $set;
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get(self::API['graph'].self::API['accounts']));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        foreach ((array) $r->json('data', []) as $page) {
            $id = is_array($page) ? ($page['instagram_business_account']['id'] ?? null) : null;
            if (is_scalar($id) && (string) $id !== '') {
                return (string) $id;
            }
        }

        return PostResult::failed(__('No Instagram professional account is linked to a Page of this account. Link one at Meta, or enter its ID on the connections page.'), false);
    }

    /** Makes one container. Returns its id. */
    private function container(PostCredential $credential, string &$token, string $url, array $body): string|PostResult
    {
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()->post($url, $body));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('id');

        return is_scalar($id) && (string) $id !== '' ? (string) $id : $this->noId();
    }

    /** Looks at a container until Instagram is done with it. */
    private function ready(PostCredential $credential, string &$token, string $url): ?PostResult
    {
        for ($i = 0; $i < self::pollTimes(); $i++) {
            $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get($url));
            if (! $r->successful()) {
                return $this->failure($r);
            }
            $state = (string) $r->json('status_code');
            if ($state === 'FINISHED' || $state === 'PUBLISHED') {
                return null;
            }
            if ($state === 'ERROR' || $state === 'EXPIRED') {
                return PostResult::failed(__('Instagram could not use one of the files. Check its format and size.'), false);
            }
            $this->pause();
        }

        return PostResult::failed(__('Instagram did not finish the files in time. The box tries again later.'), true);
    }

    protected function known(Response $r): ?array
    {
        return MetaErrors::known($r, $this->named());
    }
}
