<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export "Your archive" of X.
 *
 * data/tweets.js (and tweets-part1.js, or tweet.js in an older archive) is a program line with a
 * list of {tweet: {id_str, created_at, full_text, extended_entities}}. The files are in
 * data/tweets_media, named "<id of the post>-<name of the file>". The full text of a long post is in
 * note-tweet.js. A repost of another person ("RT @") is that person's text.
 */
class XExport extends ExportReader
{
    private string $account = '';

    /** @var array<string, string> time of a long post => its full text */
    private array $notes = [];

    public function platform(): string
    {
        return 'x';
    }

    public function prepare(ExportSource $source): void
    {
        foreach ($source->matching('#(^|/)data/account\.js$#i') as $entry) {
            $this->account = self::text(self::script($source->text($entry))[0]['account']['accountId'] ?? null);
        }
        foreach ($source->matching('#(^|/)data/note-tweet(-part\d+)?\.js$#i') as $entry) {
            foreach (self::script($source->text($entry, 67108864)) as $n) {
                $at = self::date($n['noteTweet']['createdAt'] ?? null);
                if ($at !== null) {
                    $this->notes[$at->getTimestamp()] = self::text($n['noteTweet']['core']['text'] ?? null);
                }
            }
        }
    }

    /** An older archive names the folder of the files "tweet_media". */
    public function locate(ExportSource $source, ?string $path, ?string $title): ?string
    {
        return $path === null ? null : $source->find($path) ?? $source->find(str_replace('/tweets_media/', '/tweet_media/', $path));
    }

    /** The value of a program line, "window.YTD.account.part0 = [...]". */
    private static function script(?string $text): array
    {
        $cut = $text !== null ? strpos($text, '=') : false;

        return $cut === false ? [] : self::many(json_decode(substr((string) $text, $cut + 1), true));
    }

    public function parts(ExportSource $source): array
    {
        $in = fn (string $file, string $role, ?string $needs = null) => array_map(fn ($e) => self::part($e, $role, [''], $needs, 'js'), $source->matching('#(^|/)data/'.$file.'(-part\d+)?\.js$#i'));

        return [...$in('tweets?', 'post'), ...$in('direct-messages(-group)?', 'message', 'messages')];
    }

    public function read(array $part, array $item, ?string $key): array
    {
        if ($part['role'] === 'message') {
            return $this->messages($item);
        }
        $t = self::many($item['tweet'] ?? $item);
        $id = self::text($t['id_str'] ?? $t['id'] ?? null);
        if ($id === '') {
            return [];
        }
        $at = self::date($t['created_at'] ?? null);
        $raw = self::text($t['full_text'] ?? $t['text'] ?? null);
        $repost = preg_match('/^RT @(\w+):/', $raw, $m) === 1;
        $files = [];
        foreach (self::many($t['extended_entities']['media'] ?? $t['entities']['media'] ?? null) as $f) {
            $raw = str_replace(self::text($f['url'] ?? null) ?: "\0", '', $raw);
            $name = $this->fileName($f);
            if ($name !== null && ! $repost) {
                $about = self::text($f['ext_alt_text'] ?? null);
                $files[] = ['path' => 'data/tweets_media/'.$id.'-'.$name] + ($about !== '' ? ['description' => $about] : []);
            }
        }
        $shared = null;
        foreach (self::many($t['entities']['urls'] ?? null) as $u) {
            $full = self::link($u['expanded_url'] ?? null);
            if ($full !== null) {
                $raw = str_replace(self::text($u['url'] ?? null) ?: "\0", $full, $raw);
                $shared ??= $full;
            }
        }
        $text = self::text(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $note = $at !== null ? ($this->notes[$at->getTimestamp()] ?? '') : '';
        if ($note !== '' && mb_substr($note, 0, 40) === mb_substr($text, 0, 40)) {
            $text = $note;
        }

        return [new ArchivedPost(
            basis: 'post'."\0".$id, at: $at, text: $text, kind: self::text($t['in_reply_to_status_id_str'] ?? $t['in_reply_to_status_id'] ?? null) !== '' ? 'answer' : 'post',
            media: $files, outsideId: $id, link: 'https://x.com/i/web/status/'.rawurlencode($id), sharedLink: $shared, byOther: $repost, author: $repost ? $m[1] : null,
        )];
    }

    /** The name of a file in the archive: the last part of its address. A video has its best MP4 form. */
    private function fileName(mixed $f): ?string
    {
        $address = self::text($f['media_url_https'] ?? $f['media_url'] ?? null);
        $best = -1;
        foreach (self::many($f['video_info']['variants'] ?? null) as $v) {
            if (($v['content_type'] ?? '') === 'video/mp4' && (int) ($v['bitrate'] ?? 0) > $best) {
                $best = (int) ($v['bitrate'] ?? 0);
                $address = self::text($v['url'] ?? null);
            }
        }
        $name = basename((string) parse_url($address, PHP_URL_PATH));

        return preg_match('/^[\w-]+\.\w{2,4}$/', $name) === 1 ? $name : null;
    }

    /** One conversation with its messages. */
    private function messages(array $item): array
    {
        $c = self::many($item['dmConversation'] ?? null);
        $place = self::text($c['name'] ?? null) ?: self::text($c['conversationId'] ?? null);
        $out = [];
        foreach (self::many($c['messages'] ?? null) as $m) {
            $m = $m['messageCreate'] ?? null;
            if (! is_array($m)) {
                continue;
            }
            $id = self::text($m['id'] ?? null);
            $from = self::text($m['senderId'] ?? null);
            $mine = $this->account !== '' && $from === $this->account;
            $files = [];
            foreach (self::many($m['mediaUrls'] ?? null) as $u) {
                $name = basename((string) parse_url(self::text($u), PHP_URL_PATH));
                if ($id !== '' && preg_match('/^[\w-]+\.\w{2,4}$/', $name) === 1) {
                    $files[] = ['path' => 'data/direct_messages_media/'.$id.'-'.$name];
                }
            }
            $at = self::date($m['createdAt'] ?? null);
            $text = self::text($m['text'] ?? null);
            $out[] = new ArchivedPost(basis: $id !== '' ? 'message'."\0".$id : self::basis('message', $at, $from."\0".$text), at: $at, text: $text, kind: 'message', media: $files,
                outsideId: $id !== '' ? $id : null, place: $place, byOther: ! $mine, author: $mine ? null : $from);
        }

        return $out;
    }
}
