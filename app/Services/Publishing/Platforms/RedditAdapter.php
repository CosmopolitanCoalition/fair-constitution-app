<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Submits a post to one Reddit community.
 *
 * The community is the field "subreddit" and the title is the field "title". A post with no file is
 * a text post. A post with one picture is a picture post: the node asks Reddit for an upload place,
 * sends the picture there in one call, then submits the post with the picture's address.
 * Galleries and videos are not built.
 *
 * Reddit answers most refusals with status 200 and a list of errors, each a code and a message.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class RedditAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://oauth.reddit.com',
        'asset' => '/api/media/asset.json',  // form: filepath, mimetype -> args.action, args.fields, asset.asset_id
        'submit' => '/api/submit',           // form: sr, kind (self | image), title, text | url, api_type=json
    ];

    /** Reddit's error codes as plain sentences, and whether a later try can help. */
    private const CODES = [
        'SUBREDDIT_NOEXIST' => ['Reddit has no community with this name.', false],
        'SUBREDDIT_NOTALLOWED' => ['This account may not post in this community.', false],
        'SUBREDDIT_REQUIRED' => ['Choose the Reddit community to post in.', false],
        'NO_SELFS' => ['This community does not take text posts.', false],
        'NO_LINKS' => ['This community does not take picture or link posts.', false],
        'NO_TEXT' => ['This community needs a text with the post.', false],
        'TOO_LONG' => ['Reddit says the title or the text is too long.', false],
        'RATELIMIT' => ['Reddit asks this account to wait before it posts again. The box tries again later.', true],
        'USER_REQUIRED' => ['Reddit no longer accepts the sign-in of this account. Sign in again on the connections page.', false],
        'BAD_SR_NAME' => ['The name of the Reddit community is not valid.', false],
        'SUBMIT_VALIDATION_FLAIR_REQUIRED' => ['This community asks for a flair on each post, which the box does not set yet.', false],
    ];

    public function name(): string
    {
        return 'reddit';
    }

    public function check(PostDraft $draft): array
    {
        $out = parent::check($draft);
        $videos = array_filter($draft->attachments, fn (array $f) => ($f['kind'] ?? '') !== 'image');
        if (count($draft->attachments) > 1 || $videos !== []) {
            $out[] = __('This box sends a text post or a post with one picture to Reddit. Galleries and videos are not built yet.');
        }

        return $out;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $sr = (string) preg_replace('#^/?r/#i', '', trim((string) ($draft->fields['subreddit'] ?? '')));
        if ($sr === '') {
            return PostResult::failed(__('Choose the Reddit community to post in.'), false);
        }
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $form = ['sr' => $sr, 'title' => (string) ($draft->fields['title'] ?? ''), 'api_type' => 'json', 'resubmit' => 'true', 'sendreplies' => 'true'];
        $file = $draft->attachments[0] ?? null;
        if (is_array($file)) {
            $url = $this->picture($draft, $file, $credential, $token);
            if ($url instanceof PostResult) {
                return $url;
            }
            $form += ['kind' => 'image', 'url' => $url];
            if (trim($draft->text) !== '') {
                $form['text'] = $draft->text;
            }
        } else {
            $form += ['kind' => 'self', 'text' => $draft->text];
        }
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asForm()->post(self::API['base'].self::API['submit'], $form));
        if (! $r->successful() || $this->errors($r) !== []) {
            return $this->failure($r);
        }
        $id = $r->json('json.data.name') ?? $r->json('json.data.id') ?? $r->json('json.data.asset_id');
        $link = $r->json('json.data.url');
        if (! is_scalar($id) && is_array($file)) {
            // A picture post is finished by Reddit after the answer. The answer has no post id yet.
            return PostResult::sent('reddit-image-'.substr(sha1((string) ($form['url'] ?? '')), 0, 16));
        }

        return is_scalar($id) ? PostResult::sent((string) $id, is_string($link) ? $link : null) : $this->noId();
    }

    /** Sends one picture to the upload place Reddit gives. Returns the picture's address. */
    private function picture(PostDraft $draft, array $file, PostCredential $credential, string &$token): string|PostResult
    {
        $path = $this->path($draft, $file);
        if ($path === null) {
            return $this->gone($file);
        }
        $name = (string) ($file['name'] ?? basename($path));
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->asForm()
            ->post(self::API['base'].self::API['asset'], ['filepath' => $name, 'mimetype' => self::mime($file)]));
        $action = (string) $r->json('args.action', '');
        if (! $r->successful() || $action === '') {
            return $r->successful() ? PostResult::failed(__('Reddit did not give a place for the picture. The box tries again later.'), true) : $this->failure($r);
        }
        $action = str_starts_with($action, '//') ? 'https:'.$action : $action;
        if (! str_starts_with($action, 'https://')) {
            return PostResult::failed(__('Reddit gave an upload place the box could not use.'), false);
        }
        $fields = [];
        $key = null;
        foreach ((array) $r->json('args.fields', []) as $f) {
            if (is_array($f) && isset($f['name'])) {
                $fields[(string) $f['name']] = (string) ($f['value'] ?? '');
                if ($f['name'] === 'key') {
                    $key = (string) ($f['value'] ?? '');
                }
            }
        }
        if ($key === null || $key === '') {
            return PostResult::failed(__('Reddit gave an upload place the box could not use.'), false);
        }
        // The upload place is a storage address. It takes the fields and the file, and no token.
        $up = $this->uploader()->attach('file', fopen($path, 'rb'), $name)->post($action, $fields);
        if (! $up->successful()) {
            return $this->failure($up);
        }

        return rtrim($action, '/').'/'.$key;
    }

    /** @return list<array<int, mixed>> the errors in Reddit's answer */
    private function errors(Response $r): array
    {
        return array_values(array_filter((array) $r->json('json.errors', []), 'is_array'));
    }

    protected function message(Response $r): ?string
    {
        $first = $this->errors($r)[0] ?? null;
        if (is_array($first) && is_string($first[1] ?? null)) {
            return $first[1];
        }

        return parent::message($r);
    }

    protected function known(Response $r): ?array
    {
        $first = $this->errors($r)[0] ?? null;
        $code = is_array($first) ? (string) ($first[0] ?? '') : '';

        return \App\Support\Words::of(self::CODES[$code] ?? null);
    }

    protected function failure(Response $r): PostResult
    {
        if ($r->successful()) {
            $known = $this->known($r);
            $said = $this->message($r);

            return $known !== null ? PostResult::failed($known[0], $known[1])
                : PostResult::failed(__('Reddit refused the post.:value', ['value' => ($said !== null && $said !== '' ? ' '.__('Reddit said: ":scrub"', ['scrub' => $this->scrub($said)]) : '')]), false);
        }

        return parent::failure($r);
    }
}
