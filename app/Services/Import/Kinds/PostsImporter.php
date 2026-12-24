<?php

namespace App\Services\Import\Kinds;

use App\Models\User;
use App\Services\Feed\Posts;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use Illuminate\Support\Carbon;

/**
 * W-0827. A person's own posts from another platform, each one at its original date.
 *
 * The file is the outbox file of a Mastodon account export (outbox.json). The same file form is
 * used by the other programs that speak ActivityPub. It is a JSON object with the list
 * "orderedItems". An item of type "Create" with an object of type "Note" is one post the person
 * wrote: "content" is its text as HTML and "published" is the date it was posted.
 *
 * What comes in: the person's own posts that are not an answer to another post. A boost of
 * another person's post ("Announce") and an answer ("inReplyTo") are left out and counted.
 * The text is kept as plain text. Pictures and videos of the export are not brought in.
 *
 * Each post is written by Posts::bringIn with the date of the original post, so the feed shows it
 * at that date. The audience is "only me" unless the run says "everyone on this box". The source
 * key of a post is its address on the platform, so a second run of the same file writes nothing new.
 *
 * $ctx->memo: 'audience' ('me' or 'public'), 'max_new' (stop after this many new posts, 0 = no
 * bound), and after the read 'more' (true when the bound stopped the read) and 'left_out'.
 */
class PostsImporter implements FileImporter
{
    /** Who reads the posts of this run when the run does not say: 'me' or 'public'. */
    public string $audience = 'me';

    public function __construct(private readonly Posts $posts) {}

    public function kind(): string
    {
        return 'posts';
    }

    public function endings(): array
    {
        return ['json'];
    }

    public function maxBytes(): int
    {
        return max(1, (int) config('posts.import.max_mb', 64)) * 1048576;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        $doc = json_decode($text, true);
        if (! is_array($doc) || ! isset($doc['orderedItems']) || ! is_array($doc['orderedItems'])) {
            return __('this is not the outbox file of an account export (outbox.json).');
        }
        $audience = ($ctx->memo['audience'] ?? $this->audience) === 'public' ? 'public' : 'me';
        $bound = max(0, (int) ($ctx->memo['max_new'] ?? 0));
        $new = 0;
        $n = 0;
        $ctx->memo['left_out'] = (int) ($ctx->memo['left_out'] ?? 0);
        foreach ($doc['orderedItems'] as $item) {
            $n++;
            $note = is_array($item) && ($item['type'] ?? null) === 'Create' && is_array($item['object'] ?? null) ? $item['object'] : null;
            if ($note === null || ($note['type'] ?? null) !== 'Note' || ($note['inReplyTo'] ?? null) !== null) {
                $ctx->memo['left_out']++;

                continue;
            }
            $label = __(':file post :number', ['file' => $rel, 'number' => $n]);
            $body = self::plain((string) ($note['content'] ?? ''));
            $at = self::date($note['published'] ?? ($item['published'] ?? null));
            if ($body === '' || $at === null) {
                $ctx->refuse($label.': '.($body === '' ? __('the post has no text.') : __('the post has no date that can be read.')));

                continue;
            }
            $key = hash('sha256', 'activitypub'."\0".(string) ($note['id'] ?? $item['id'] ?? ($at->toIso8601String()."\0".$body)));
            if ($bound > 0 && $new >= $bound && ! $ctx->known($key)) {
                $ctx->memo['more'] = true;
                break;
            }
            $result = $ctx->item($key, $label, function () use ($user, $body, $at, $audience) {
                $out = $this->posts->bringIn($user, $body, $at, $audience);

                return isset($out['id']) ? ['id' => $out['id']] : (string) ($out['problem'] ?? __('The post was not saved.'));
            });
            if (in_array($result, ['written', 'would'], true)) {
                $new++;
            }
        }

        return $n === 0 ? __('the file holds no post.') : null;
    }

    /** The text of a post without its HTML: a line break stays a line break, a link stays its address or its words. */
    public static function plain(string $html): string
    {
        $text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/p>\s*<p[^>]*>/i', "\n\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;

        return mb_substr(trim($text), 0, Posts::MAX_BODY);
    }

    /** The date of a post, or null when it cannot be read or is in the future. */
    public static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $at = Carbon::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }

        return $at->isFuture() || $at->year < 1990 ? null : $at;
    }
}
