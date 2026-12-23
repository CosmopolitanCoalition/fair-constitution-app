<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Publishes to the Threads profile of the owner.
 *
 * Like Instagram, Threads fetches each file from a web address, so the node gives a short-lived
 * signed link (PostFileLinks) and must be reachable from the internet. A text post needs no file.
 * The steps: one container (text, a picture, a video, or a carousel of several), a look until
 * Threads is done with it, then the publish call.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class ThreadsAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'graph' => 'https://graph.threads.net/v1.0',
        'threads' => '/me/threads',              // media_type TEXT | IMAGE | VIDEO | CAROUSEL; text; image_url | video_url; children
        'status' => '/{id}?fields=status,error_message', // FINISHED | IN_PROGRESS | ERROR | EXPIRED | PUBLISHED
        'publish' => '/me/threads_publish',      // creation_id
    ];

    public function name(): string
    {
        return 'threads';
    }

    public function check(PostDraft $draft): array
    {
        $out = parent::check($draft);
        if ($draft->attachments !== [] && ! PostFileLinks::publicNode()) {
            $out[] = PostFileLinks::notPublic($this->named());
        }
        if ($draft->attachments === [] && trim($draft->text) === '') {
            $out[] = __('A Threads post needs a text or a file.');
        }

        return $out;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        if ($draft->attachments !== [] && ! PostFileLinks::publicNode()) {
            return PostResult::failed(PostFileLinks::notPublic($this->named()), false);
        }
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $url = self::API['graph'].self::API['threads'];
        $several = count($draft->attachments) > 1;
        $children = [];
        foreach ($draft->attachments as $i => $file) {
            if ($this->path($draft, $file) === null) {
                return $this->gone($file);
            }
            $link = PostFileLinks::url($draft, $i);
            if ($link === null) {
                return PostResult::failed(__('The post has no id yet, so Threads cannot fetch its files.'), false);
            }
            $body = ($file['kind'] ?? '') === 'video' ? ['media_type' => 'VIDEO', 'video_url' => $link] : ['media_type' => 'IMAGE', 'image_url' => $link];
            if ($several) {
                $body['is_carousel_item'] = true;
            } else {
                $body['text'] = $draft->text;
            }
            $made = $this->container($credential, $token, $url, $body);
            if ($made instanceof PostResult) {
                return $made;
            }
            $children[] = $made;
        }
        if ($children === []) {
            $made = $this->container($credential, $token, $url, ['media_type' => 'TEXT', 'text' => $draft->text]);
            if ($made instanceof PostResult) {
                return $made;
            }
            $children[] = $made;
        }
        $creation = $children[0];
        if ($several) {
            foreach ($children as $child) {
                $ready = $this->ready($credential, $token, $child);
                if ($ready instanceof PostResult) {
                    return $ready;
                }
            }
            $made = $this->container($credential, $token, $url, ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'text' => $draft->text]);
            if ($made instanceof PostResult) {
                return $made;
            }
            $creation = $made;
        }
        $ready = $this->ready($credential, $token, $creation);
        if ($ready instanceof PostResult) {
            return $ready;
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asJson()->post(self::API['graph'].self::API['publish'], ['creation_id' => $creation]));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('id');

        return is_scalar($id) ? PostResult::sent((string) $id) : $this->noId();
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

    /** Looks at a container until Threads is done with it. */
    private function ready(PostCredential $credential, string &$token, string $id): ?PostResult
    {
        $url = self::API['graph'].str_replace('{id}', rawurlencode($id), self::API['status']);
        for ($i = 0; $i < self::pollTimes(); $i++) {
            $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get($url));
            if (! $r->successful()) {
                return $this->failure($r);
            }
            $state = (string) $r->json('status');
            if ($state === 'FINISHED' || $state === 'PUBLISHED') {
                return null;
            }
            if ($state === 'ERROR' || $state === 'EXPIRED') {
                return PostResult::failed(__('Threads could not use the post or one of its files. Check the format and size of each file.'), false);
            }
            $this->pause();
        }

        return PostResult::failed(__('Threads did not finish the post in time. The box tries again later.'), true);
    }

    protected function known(Response $r): ?array
    {
        return MetaErrors::known($r, $this->named());
    }
}
