<?php

namespace App\Services\Assistant\Publish;

use App\Services\Media\Decks\DeckShape;

/**
 * Lane publish-tools (W-0647). The one strict shape of the post drafts a model returns, and the
 * fitting of one draft to the rule set of its platform.
 *
 * The model must answer with one JSON object and nothing else (a single code fence around it is
 * allowed):
 *
 *   {"posts": [{"platform": "mastodon", "text": "...", "tags": ["word", ...], "title": "..."}, ...]}
 *
 * Exactly one post for each platform that was asked, and no other. "platform" and "text" are
 * needed; "tags" and "title" may be left out. No other key is allowed anywhere. Every value has its
 * type and stays within its length. A tag is one word of letters, digits and underscores, with or
 * without a # in front. Any other answer is refused as a whole: read() returns null.
 *
 * The text from the model is data. It is kept as plain text, shown escaped, and never read as an
 * instruction.
 */
class PostDraftShape
{
    /** The most characters of a model answer that are read at all. */
    public const ANSWER_MAX = 60000;

    /** The most characters of one text the model may give. The text is then cut to the platform's limit. */
    public const TEXT_MAX = 6000;

    public const TITLE_MAX = 300;

    public const TAGS_MAX = 30;

    public const TAG_MAX = 50;

    /** The mark added where a text is cut. */
    private const CUT = '…';

    /**
     * The drafts in a model answer, by platform, or null when the answer does not have the exact shape.
     *
     * @param  list<string>  $platforms  the platforms that were asked, each once
     * @return array<string, array{text: string, tags: list<string>, title: string}>|null
     */
    public static function read(string $content, array $platforms): ?array
    {
        if (strlen($content) > self::ANSWER_MAX || $platforms === []) {
            return null;
        }
        $text = trim($content);
        if (preg_match('/^```(?:json)?\s*\n(.*)\n```$/s', $text, $m) === 1) {
            $text = trim($m[1]);
        }
        if ($text === '' || $text[0] !== '{' || substr($text, -1) !== '}') {
            return null;
        }
        $data = json_decode($text, true, 6);
        if (! is_array($data) || array_is_list($data) || array_keys($data) !== ['posts'] || ! is_array($data['posts']) || ! array_is_list($data['posts'])) {
            return null;
        }
        if (count($data['posts']) !== count($platforms)) {
            return null;
        }
        $out = [];
        foreach ($data['posts'] as $post) {
            if (! is_array($post) || array_is_list($post)) {
                return null;
            }
            foreach (array_keys($post) as $key) {
                if (! in_array($key, ['platform', 'text', 'tags', 'title'], true)) {
                    return null;
                }
            }
            $platform = $post['platform'] ?? null;
            if (! is_string($platform) || ! in_array($platform, $platforms, true) || isset($out[$platform])) {
                return null;
            }
            $body = self::text($post['text'] ?? null, self::TEXT_MAX, true);
            $title = array_key_exists('title', $post) ? self::text($post['title'], self::TITLE_MAX, false) : '';
            $tags = self::tags($post['tags'] ?? []);
            if ($body === null || $title === null || $tags === null) {
                return null;
            }
            $out[$platform] = ['text' => $body, 'tags' => $tags, 'title' => $title];
        }

        return count($out) === count($platforms) ? $out : null;
    }

    /**
     * The text of one post fitted to a length: the text, then a line of tags. Tags are left out from
     * the last one while the post is too long. When the text alone is too long it is cut at a word
     * and ends with a mark. The result never has more than $max characters.
     *
     * @param  list<string>  $tags  plain words, without the #
     */
    public static function fit(string $text, array $tags, ?int $max, int $tagsMax): string
    {
        $text = trim(DeckShape::clean($text));
        $tags = array_slice(array_values(array_unique($tags)), 0, max(0, $tagsMax));
        $max = $max !== null && $max > 0 ? $max : null;
        while (true) {
            $line = $tags === [] ? '' : implode(' ', array_map(fn ($t) => '#'.$t, $tags));
            $whole = $line === '' ? $text : ($text === '' ? $line : $text."\n\n".$line);
            if ($max === null || mb_strlen($whole) <= $max || $tags === []) {
                break;
            }
            array_pop($tags);
        }
        if ($max === null || mb_strlen($whole) <= $max) {
            return $whole;
        }

        return self::cut($text, $max);
    }

    /** A text cut to at most $max characters, at the last space when there is one, with a mark at the end. */
    public static function cut(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        if ($max <= 1) {
            return mb_substr($text, 0, max(0, $max));
        }
        $part = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($part, ' ');
        if ($space !== false && $space > (int) ($max / 2)) {
            $part = mb_substr($part, 0, $space);
        }

        return rtrim($part, " \t\n.,;:").self::CUT;
    }

    /** The cleaned string, or null when the value is not a string, is too long, or is empty when words are needed. */
    private static function text(mixed $value, int $max, bool $needsWords): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $text = trim(DeckShape::clean($value));
        if (mb_strlen($text) > $max || ($needsWords && $text === '')) {
            return null;
        }

        return $text;
    }

    /**
     * The tags as plain words without the #, or null when a tag does not have the shape of one word.
     *
     * @return list<string>|null
     */
    private static function tags(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::TAGS_MAX) {
            return null;
        }
        $out = [];
        foreach ($value as $tag) {
            if (! is_string($tag) || preg_match('/^#?([\p{L}\p{N}_]{1,'.self::TAG_MAX.'})$/u', trim($tag), $m) !== 1) {
                return null;
            }
            $out[] = $m[1];
        }

        return array_values(array_unique($out));
    }
}
