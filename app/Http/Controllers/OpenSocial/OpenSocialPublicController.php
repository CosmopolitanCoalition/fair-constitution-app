<?php

namespace App\Http\Controllers\OpenSocial;

use App\Http\Controllers\Controller;
use App\Services\Account\AccountPictures;
use App\Services\Feed\PostMedia;
use App\Services\OpenSocial\OpenSocial;
use App\Services\OpenSocial\SocialInbox;
use App\Services\OpenSocial\SocialPosts;
use App\Services\OpenSocial\SocialWire;
use App\Services\Sites\Sites;
use App\Services\Sites\SitePublic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-1114. The public addresses of the open profiles (ActivityPub), under /ap. No session and no sign-in.
 *
 * One address serves two readers: a server that asks for the protocol gets the document, and a person with a
 * browser gets a plain page. Both show only posts that SocialPosts lets out at that moment.
 */
class OpenSocialPublicController extends Controller
{
    public function __construct(private readonly OpenSocial $profiles, private readonly SocialPosts $posts) {}

    public function profile(Request $r, string $profile): Response
    {
        $p = OpenSocial::live($profile);
        if ($p === null) {
            return $this->gone($r, OpenSocial::ready() && DB::table(OpenSocial::TABLE)->where('id', $profile)->exists());
        }
        if ($this->program($r)) {
            return $this->document($this->profiles->document($p));
        }
        $page = $this->posts->page($p, $this->text($r, 'after'));

        return $this->page('open-social.profile', ['about' => $p->about, 'posts' => array_map(fn ($row) => $this->shown($p, $row), $page['posts']), 'next' => $page['next']], $p);
    }

    public function outbox(Request $r, string $profile): Response
    {
        $p = OpenSocial::live($profile);
        if ($p === null) {
            return $this->gone($r);
        }
        $at = $p->base.'/ap/profiles/'.$p->id.'/outbox';
        if ($r->query('page') === null) {
            return $this->document(['id' => $at, 'type' => 'OrderedCollection', 'totalItems' => $this->posts->count($p), 'first' => $at.'?page=1']);
        }
        $after = $this->text($r, 'after');
        $page = $this->posts->page($p, $after);
        $items = array_map(function ($row) use ($p) {
            $doc = $this->posts->document($p, $row);

            return ['id' => $doc['id'].'/activity', 'type' => 'Create', 'actor' => $doc['attributedTo'], 'published' => $doc['published'], 'to' => $doc['to'], 'cc' => $doc['cc'], 'object' => $doc];
        }, $page['posts']);

        return $this->document(array_filter(['id' => $at.'?page=1'.($after !== null ? '&after='.rawurlencode($after) : ''), 'type' => 'OrderedCollectionPage', 'partOf' => $at,
            'next' => $page['next'] !== null ? $at.'?page=1&after='.$page['next'] : null, 'orderedItems' => $items], fn ($v) => $v !== null));
    }

    /** The number of followers. Who they are is for the owner only. An open profile follows nobody. */
    public function people(Request $r, string $profile, string $list): Response
    {
        $p = OpenSocial::live($profile);
        if ($p === null) {
            return $this->gone($r);
        }

        return $this->document(['id' => $p->base.'/ap/profiles/'.$p->id.'/'.$list, 'type' => 'OrderedCollection',
            'totalItems' => $list === 'followers' ? DB::table('open_social_followers')->where('profile_id', $p->id)->where('state', 'on')->count() : 0]);
    }

    public function picture(Request $r, string $profile, AccountPictures $pictures): Response
    {
        $p = OpenSocial::live($profile);

        return $p !== null && OpenSocial::pictureOf($p) !== null ? $pictures->send((string) $p->owner_id) : $this->gone($r);
    }

    public function post(Request $r, string $post): Response
    {
        [$p, $row, $state] = $this->find($post);
        if ($p === null) {
            // The servers that have the post read here that it is gone.
            return $this->gone($r, $state !== null && $state->withdrawn_at !== null);
        }
        if ($this->program($r)) {
            return $this->document($this->posts->document($p, $row, $state));
        }
        if (($row->kind ?? null) === 'article' && ($row->article_slug ?? null) !== null) {
            return redirect('/articles/'.$row->article_slug);
        }

        return $this->page('open-social.post', ['post' => $this->shown($p, $row)], $p);
    }

    /** A picture, video or sound file of a post that is out. */
    public function file(Request $r, string $post, string $file): Response
    {
        $f = $this->find($post)[0] !== null ? app(PostMedia::class)->find($post, $file) : null;
        $disk = Storage::disk(app(PostMedia::class)->disk());
        if ($f === null || ! $disk->exists((string) $f->path)) {
            return $this->gone($r);
        }
        $answer = response()->file($disk->path((string) $f->path), ['Content-Type' => (string) $f->mime, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox"]);

        return $answer->setPublic()->setMaxAge(300);
    }

    /** Messages of outside servers: for one profile, or for all of this box. */
    public function inbox(Request $r, SocialInbox $inbox, ?string $profile = null): Response
    {
        return response('', OpenSocial::ready() ? $inbox->take($r) : 404);
    }

    // ── Internals ────────────────────────────────────────────────────────────────────────────

    /** @return array{0: ?object, 1: ?object, 2: ?object} the profile and the post when it is out now, and its row in any case */
    private function find(string $post): array
    {
        $row = OpenSocial::ready() ? DB::table('feed_posts')->where('id', $post)->whereNull('parent_id')->first() : null;
        if ($row === null) {
            return [null, null, null];
        }
        [$type, $id] = $this->posts->ownerOf($row);
        $p = DB::table(OpenSocial::TABLE)->where('owner_type', $type)->where('owner_id', $id)->whereNull('ended_at')->first();
        $state = $p !== null ? $this->posts->find($p, $post)[1] : null;

        return $p !== null && $this->posts->open($p, $row, $state) ? [$p, $row, $state] : [null, null, $state];
    }

    /** What a page shows of one post. */
    private function shown(object $p, object $row): array
    {
        $doc = $this->posts->document($p, $row);

        return ['title' => $doc['name'] ?? null, 'html' => SocialPosts::html((string) $row->body), 'link' => (string) parse_url($doc['url'], PHP_URL_PATH), 'day' => substr($doc['published'], 0, 10),
            'files' => array_map(fn ($f) => ['kind' => $f['type'], 'url' => (string) parse_url($f['url'], PHP_URL_PATH)], $doc['attachment'])];
    }

    /** Does the reader ask for the document of the protocol? A browser asks for a page. */
    private function program(Request $r): bool
    {
        $accept = strtolower((string) $r->headers->get('Accept', ''));

        return str_contains($accept, 'application/activity+json') || str_contains($accept, 'application/ld+json') || (str_contains($accept, 'json') && ! str_contains($accept, 'text/html'));
    }

    private function text(Request $r, string $key): ?string
    {
        $v = $r->query($key);

        return is_string($v) && $v !== '' ? substr($v, 0, 64) : null;
    }

    private function document(array $doc, int $status = 200): Response
    {
        return response(json_encode((isset($doc['@context']) ? [] : ['@context' => 'https://www.w3.org/ns/activitystreams']) + $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status,
            ['Content-Type' => SocialWire::TYPE.'; charset=utf-8', 'Vary' => 'Accept', 'Cache-Control' => 'private, max-age=60', 'Access-Control-Allow-Origin' => '*', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function gone(Request $r, bool $was = false): Response
    {
        $status = $was ? 410 : 404;
        if ($this->program($r)) {
            return $this->document($was ? ['id' => $r->url(), 'type' => 'Tombstone'] : ['error' => 'not_found'], $status);
        }

        return app(SitePublic::class)->missing()->setStatusCode($status);
    }

    private function page(string $view, array $with, object $p): Response
    {
        $nonce = base64_encode(random_bytes(16));
        $html = view($view, $with + ['nonce' => $nonce, 'accent' => Sites::ACCENTS['purple'], 'name' => SocialPosts::nameOf($p), 'at' => '@'.OpenSocial::nameAt($p), 'home' => '/ap/profiles/'.$p->id,
            'picture' => ($pic = OpenSocial::pictureOf($p)) !== null ? '/ap/profiles/'.$p->id.'/picture?v='.$pic->version : null])->render();

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Vary' => 'Accept, Accept-Language', 'Cache-Control' => 'private, max-age=60', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"]);
    }
}
