<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Posts to one Facebook Page the owner manages.
 *
 * The Page is the "page_id" of the connection. The sender asks Facebook for the Page's own token
 * with the account's token, and posts as the Page:
 *   - text only: one post on the Page's feed;
 *   - pictures: each picture goes up unpublished, then one feed post carries them all;
 *   - one video: an upload in pieces (start, one call per piece, finish). The text is the description.
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class FacebookAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'graph' => 'https://graph.facebook.com/v21.0',
        'video' => 'https://graph-video.facebook.com/v21.0',
        'page_token' => '/{page}?fields=access_token',
        'feed' => '/{page}/feed',              // message, attached_media
        'photos' => '/{page}/photos',          // multipart: source, published=false
        'videos' => '/{page}/videos',          // upload_phase start | transfer | finish
        'post_url' => 'https://www.facebook.com/',
    ];

    public function name(): string
    {
        return 'facebook';
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        $page = preg_replace('/[^0-9]/', '', (string) ($this->settings['page_id'] ?? ''));
        if ($page === '') {
            return PostResult::failed(__('Choose the Page to post to: enter its Page ID on the connections page.'), false);
        }
        $at = fn (string $key) => str_replace('{page}', $page, self::API[$key]);

        // The Page's own token, asked for with the account's token.
        $r = $this->authed($credential, $token, fn (string $t) => $this->client()->withToken($t)->get(self::API['graph'].$at('page_token')));
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $pageToken = $r->json('access_token');
        if (! is_string($pageToken) || $pageToken === '') {
            return PostResult::failed(__('The account does not manage this Page, or it lacks the permission to post on it.'), false);
        }
        $this->hide($pageToken);

        $videos = array_values(array_filter($draft->attachments, fn (array $f) => ($f['kind'] ?? '') === 'video'));
        if ($videos !== []) {
            return $this->video($draft, $videos[0], $pageToken, $at('videos'));
        }
        $media = [];
        foreach ($draft->attachments as $file) {
            $path = $this->path($draft, $file);
            if ($path === null) {
                return $this->gone($file);
            }
            $r = $this->uploader()->withToken($pageToken)->attach('source', fopen($path, 'rb'), (string) ($file['name'] ?? basename($path)))
                ->post(self::API['graph'].$at('photos'), ['published' => 'false']);
            if (! $r->successful() || ! is_scalar($r->json('id'))) {
                return $r->successful() ? $this->noId() : $this->failure($r);
            }
            $media[] = ['media_fbid' => (string) $r->json('id')];
        }
        $body = ['message' => $draft->text];
        if ($media !== []) {
            $body['attached_media'] = $media;
        }
        $r = $this->client()->withToken($pageToken)->asJson()->post(self::API['graph'].$at('feed'), $body);
        if (! $r->successful()) {
            return $this->failure($r);
        }
        $id = $r->json('id');

        return is_scalar($id) ? PostResult::sent((string) $id, self::API['post_url'].rawurlencode((string) $id)) : $this->noId();
    }

    /** One video in pieces: start, the pieces, finish. */
    private function video(PostDraft $draft, array $file, string $pageToken, string $path): PostResult
    {
        $full = $this->path($draft, $file);
        if ($full === null) {
            return $this->gone($file);
        }
        $url = self::API['video'].$path;
        $total = self::size($full);
        $r = $this->client()->withToken($pageToken)->asForm()->post($url, ['upload_phase' => 'start', 'file_size' => $total]);
        $session = $r->json('upload_session_id');
        $video = $r->json('video_id');
        if (! $r->successful() || ! is_scalar($session) || ! is_scalar($video)) {
            return $r->successful() ? $this->noId() : $this->failure($r);
        }
        $start = (int) $r->json('start_offset', 0);
        $end = (int) $r->json('end_offset', 0);
        // Facebook names each piece it wants (start to end). A bound on the count keeps the loop finite.
        $left = 2 * (intdiv($total, 1048576) + 1) + 2;
        while ($start < $end && $left-- > 0) {
            $length = $end - $start;
            $r = $this->uploader()->withToken($pageToken)
                ->attach('video_file_chunk', self::piece($full, $start, $length), 'chunk')
                ->post($url, ['upload_phase' => 'transfer', 'upload_session_id' => (string) $session, 'start_offset' => (string) $start]);
            if (! $r->successful()) {
                return $this->failure($r);
            }
            $start = (int) $r->json('start_offset', $end);
            $end = (int) $r->json('end_offset', $end);
        }
        if ($start < $end) {
            return PostResult::failed(__('Facebook did not take the whole video. The box tries again later.'), true);
        }
        $r = $this->client()->withToken($pageToken)->asForm()->post($url, [
            'upload_phase' => 'finish', 'upload_session_id' => (string) $session, 'description' => $draft->text,
        ]);
        if (! $r->successful() || $r->json('success') === false) {
            return $r->successful() ? PostResult::failed(__('Facebook did not finish the video.'), true) : $this->failure($r);
        }

        return PostResult::sent((string) $video, self::API['post_url'].rawurlencode((string) $video));
    }

    protected function known(Response $r): ?array
    {
        return MetaErrors::known($r, $this->named());
    }
}
