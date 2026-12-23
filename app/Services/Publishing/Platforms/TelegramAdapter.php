<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). Posts to a Telegram channel or chat through a bot the owner sets.
 *
 * The channel is the field "chat" of the post (for example @yourchannel). The bot must be an admin
 * of the channel. Telegram puts the bot token in the address of each call: that is Telegram's own
 * design. The node never logs that address.
 *
 *   no file      sendMessage with the text
 *   one file     sendPhoto, sendVideo, sendAudio or sendDocument, the text as the caption
 *   several      sendMediaGroup: pictures and videos together, or all sounds, or all documents
 *
 * UNVERIFIED against the real service until a test account is used.
 */
class TelegramAdapter extends HttpPlatformAdapter
{
    /** Every address and field this sender uses. */
    private const API = [
        'base' => 'https://api.telegram.org/bot',
        'text' => 'sendMessage',
        'group' => 'sendMediaGroup',
        'one' => ['image' => ['sendPhoto', 'photo'], 'video' => ['sendVideo', 'video'], 'audio' => ['sendAudio', 'audio'], 'document' => ['sendDocument', 'document']],
        'group_type' => ['image' => 'photo', 'video' => 'video', 'audio' => 'audio', 'document' => 'document'],
        'post_url' => 'https://t.me/',
    ];

    public function name(): string
    {
        return 'telegram';
    }

    public function check(PostDraft $draft): array
    {
        $out = parent::check($draft);
        if (count($draft->attachments) > 1 && ! self::groupable($draft->attachments)) {
            $out[] = __('Telegram sends several files together only when they are all pictures and videos, all sounds, or all documents.');
        }

        return $out;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $chat = trim((string) ($draft->fields['chat'] ?? ''));
        if ($chat === '') {
            return PostResult::failed(__('Enter the Telegram channel or chat to post to.'), false);
        }
        $token = $this->begin($credential);
        if ($token instanceof PostResult) {
            return $token;
        }
        if (! preg_match('/^\d+:[A-Za-z0-9_-]+$/', $token)) {
            return PostResult::failed(__('The bot token is not in the form Telegram gives. Paste the token from BotFather on the connections page.'), false);
        }
        $base = self::API['base'].$token.'/';
        $files = $draft->attachments;
        $req = $this->uploader();
        if ($files === []) {
            $r = $req->asJson()->post($base.self::API['text'], ['chat_id' => $chat, 'text' => $draft->text]);
        } elseif (count($files) === 1) {
            $file = $files[0];
            $path = $this->path($draft, $file);
            if ($path === null) {
                return $this->gone($file);
            }
            [$method, $field] = self::API['one'][(string) ($file['kind'] ?? '')] ?? self::API['one']['document'];
            $data = ['chat_id' => $chat];
            if (trim($draft->text) !== '') {
                $data['caption'] = $draft->text;
            }
            $r = $req->attach($field, fopen($path, 'rb'), (string) ($file['name'] ?? basename($path)))->post($base.$method, $data);
        } else {
            if (! self::groupable($files)) {
                return PostResult::failed(__('Telegram sends several files together only when they are all pictures and videos, all sounds, or all documents.'), false);
            }
            $media = [];
            foreach ($files as $i => $file) {
                $path = $this->path($draft, $file);
                if ($path === null) {
                    return $this->gone($file);
                }
                $req = $req->attach('f'.$i, fopen($path, 'rb'), (string) ($file['name'] ?? basename($path)));
                $item = ['type' => self::API['group_type'][(string) ($file['kind'] ?? '')] ?? 'document', 'media' => 'attach://f'.$i];
                if ($i === 0 && trim($draft->text) !== '') {
                    $item['caption'] = $draft->text;
                }
                $media[] = $item;
            }
            $r = $req->post($base.self::API['group'], ['chat_id' => $chat, 'media' => (string) json_encode($media, JSON_UNESCAPED_UNICODE)]);
        }
        if (! $r->successful() || $r->json('ok') !== true) {
            return $this->failure($r);
        }
        $id = $r->json('result.message_id') ?? $r->json('result.0.message_id');
        if (! is_scalar($id)) {
            return $this->noId();
        }
        $link = str_starts_with($chat, '@') ? self::API['post_url'].rawurlencode(substr($chat, 1)).'/'.$id : null;

        return PostResult::sent((string) $id, $link);
    }

    /** True when Telegram can send these files as one group. */
    private static function groupable(array $files): bool
    {
        $kinds = array_values(array_unique(array_map(fn (array $f) => (string) ($f['kind'] ?? ''), $files)));
        if (count($kinds) === 1) {
            return in_array($kinds[0], ['image', 'video', 'audio', 'document'], true);
        }

        return array_diff($kinds, ['image', 'video']) === [];
    }

    protected function known(Response $r): ?array
    {
        $said = strtolower((string) $r->json('description'));
        $code = (int) $r->json('error_code', $r->status());
        if ($code === 401 || str_contains($said, 'unauthorized')) {
            return [__('Telegram refused the bot token. Paste a new token from BotFather on the connections page.'), false];
        }
        if (str_contains($said, 'chat not found')) {
            return [__('Telegram did not find this channel or chat. Check its name, and add the bot to it.'), false];
        }
        if ($code === 403 || str_contains($said, 'not a member') || str_contains($said, 'kicked') || str_contains($said, 'not enough rights')) {
            return [__('The bot may not post in this channel. Make the bot an admin of the channel.'), false];
        }
        if ($code === 429) {
            return [__('Telegram asked the box to wait. The box tries again later.'), true];
        }
        if (str_contains($said, 'too big') || $code === 413) {
            return [__('The file is too large for a Telegram bot.'), false];
        }

        return null;
    }
}
