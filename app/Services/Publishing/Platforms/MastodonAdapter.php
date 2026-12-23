<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Integrations\Integrations;
use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Sends a post to a Mastodon server the owner names.
 *
 * Each file goes up first (one call per file; Mastodon takes no upload in pieces). The server may
 * still work on a video after it answers, so the sender looks again until the file is ready. Then the
 * post goes out with the ids of the files. The post's own id is the idempotency key, so a second try
 * of the same post does not make a second post.
 *
 * The server address comes from the connection ("base_url"), or from the details of an
 * organization's credential ("base_url", or "service" when it holds a web address).
 *
 * UNVERIFIED against a real server until a test account is used.
 */
class MastodonAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses, after the server address. */
    private const API = [
        'media' => '/api/v2/media',        // multipart: file. 200 = ready, 202 = the server still works on it
        'media_one' => '/api/v1/media/',   // GET + id: "url" is null while the server works on the file
        'statuses' => '/api/v1/statuses',  // JSON: status, media_ids, visibility
        'file_field' => 'file',
        'visibility' => 'public',
    ];

    public function name(): string
    {
        return 'mastodon';
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $server = $this->server();
        if ($server === null) {
            return PostResult::failed(__('The address of the Mastodon server is missing or not allowed. Check it on the connections page.'), false);
        }
        $ids = [];
        foreach ($draft->attachments as $file) {
            $path = $this->path($draft, $file);
            if ($path === null) {
                return $this->gone($file);
            }
            $r = $this->authed($credential, $token, fn (string $t) => $this->uploader()->withToken($t)
                ->attach(self::API['file_field'], fopen($path, 'rb'), (string) ($file['name'] ?? basename($path)))
                ->post($server.self::API['media']));
            if (! $r->successful() || ! is_scalar($r->json('id'))) {
                return $r->successful() ? $this->noId() : $this->failure($r);
            }
            $id = (string) $r->json('id');
            if ($r->status() === 202 || $r->json('url') === null) {
                $ready = $this->waitFor($credential, $token, $server, $id);
                if ($ready instanceof PostResult) {
                    return $ready;
                }
            }
            $ids[] = $id;
        }
        $body = ['status' => $draft->text, 'visibility' => self::API['visibility']];
        if ($ids !== []) {
            $body['media_ids'] = $ids;
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)
            ->withHeaders(['Idempotency-Key' => (string) ($draft->id ?? sha1($draft->hash()))])
            ->asJson()->post($server.self::API['statuses'], $body));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('id');

        return is_scalar($id) ? PostResult::sent((string) $id, is_string($r->json('url')) ? $r->json('url') : null) : $this->noId();
    }

    /** Looks at an uploaded file until the server is done with it. */
    private function waitFor(PostCredential $credential, string &$token, string $server, string $id): ?PostResult
    {
        for ($i = 0; $i < self::pollTimes(); $i++) {
            $this->pause();
            $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get($server.self::API['media_one'].rawurlencode($id)));
            if ($r->status() === 200 && $r->json('url') !== null) {
                return null;
            }
            if ($r->status() !== 206 && ! $r->successful()) {
                return $this->failure($r);
            }
        }

        return PostResult::failed(__('The Mastodon server did not finish the file in time. The box tries again later.'), true);
    }

    /** The server address: https, a public name, no path. */
    private function server(): ?string
    {
        $url = (string) ($this->settings['base_url'] ?? '');
        if ($url === '' && is_string($this->settings['service'] ?? null) && str_starts_with((string) $this->settings['service'], 'https://')) {
            $url = (string) $this->settings['service'];
        }
        $p = parse_url(trim($url));
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) {
            return null;
        }
        $base = 'https://'.$p['host'].(isset($p['port']) ? ':'.(int) $p['port'] : '');

        return Integrations::safeUrl($base) ? $base : null;
    }

    protected function message(Response $r): ?string
    {
        $said = $r->json('error');

        return is_string($said) ? $said : parent::message($r);
    }

    protected function known(Response $r): ?array
    {
        if ($r->status() === 422 && str_contains(strtolower((string) $r->json('error')), 'too long')) {
            return [__('The Mastodon server says the text is too long for it. This server may allow fewer characters than the rule set says.'), false];
        }

        return null;
    }
}
