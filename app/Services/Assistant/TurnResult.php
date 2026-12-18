<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Voice\VoiceBox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lane wi-voice-state-card: the record an assistant turn made or changed, for a confirmation card.
 *
 * A handler that writes a task, a note, an event, a timer, an alarm or a watch calls made(). The
 * turn reads the newest one and sends it with the answer as "result":
 *   {kind, id, title, list, link}
 * kind is one of KINDS, id the id of the record, title its words, list where it went (a list, a
 * notes section, a calendar) or null, link the page that shows it. A record made on the person's
 * main box and relayed here carries remote: true. The id then names a record on the main box, so
 * this box shows the card with no Open and no Undo.
 *
 * A spoken turn also puts the card on the screen of the box it was spoken at (show()), and the
 * overlay reads it from there (forScreen()). The card is held for one minute in the cache, never
 * stored. Bound as one instance for each request (AppServiceProvider).
 */
class TurnResult
{
    public const KINDS = ['task', 'note', 'event', 'timer', 'alarm', 'watch'];

    /** The page that shows each kind. */
    public const LINKS = [
        'task' => '/workspace/tasks', 'note' => '/workspace/notes', 'event' => '/workspace/calendar',
        'timer' => '/workspace/timers', 'alarm' => '/workspace/timers', 'watch' => '/settings/watches',
    ];

    /** How long a card waits on the screen channel. The screen closes it after 30 seconds. */
    public const HOLD_SECONDS = 60;

    private const PREFIX = 'jarvis:result';

    /** @var array{kind: string, id: string, title: string, list: ?string, link: string}|null */
    private ?array $last = null;

    /** A new turn starts: no record is made yet. */
    public function reset(): void
    {
        $this->last = null;
    }

    /** A handler made or changed one record. An unknown kind or an empty id is ignored. */
    public function made(string $kind, string $id, string $title, ?string $list = null): void
    {
        if (! in_array($kind, self::KINDS, true) || ! Str::isUuid($id)) {
            return;
        }
        $list = $list !== null ? trim($list) : null;
        $this->last = [
            'kind' => $kind, 'id' => strtolower($id), 'title' => mb_substr(trim($title), 0, 240),
            'list' => $list !== null && $list !== '' ? mb_substr($list, 0, 120) : null, 'link' => self::LINKS[$kind],
        ];
    }

    /** @return array{kind: string, id: string, title: string, list: ?string, link: string}|null the newest record made in this request */
    public function last(): ?array
    {
        return $this->last;
    }

    /**
     * A result that came from another box, checked field by field. Anything else is dropped.
     *
     * @return array{kind: string, id: string, title: string, list: ?string, link: string, remote: bool}|null
     */
    public static function clean(mixed $r, bool $remote): ?array
    {
        if (! is_array($r) || ! in_array($r['kind'] ?? null, self::KINDS, true) || ! is_string($r['id'] ?? null) || ! Str::isUuid($r['id'])
            || ! is_string($r['title'] ?? null)) {
            return null;
        }
        $list = is_string($r['list'] ?? null) && trim($r['list']) !== '' ? mb_substr(trim($r['list']), 0, 120) : null;

        return ['kind' => $r['kind'], 'id' => strtolower($r['id']), 'title' => mb_substr(trim($r['title']), 0, 240), 'list' => $list,
            'link' => self::LINKS[$r['kind']], 'remote' => $remote || ! empty($r['remote'])];
    }

    /**
     * Puts the card on the screen of the box a spoken turn came from (VoiceBox::ofKey).
     *
     * @param  array<string, mixed>  $result
     */
    public function show(string $userId, string $apiKeyId, array $result): void
    {
        $card = self::clean($result, ! empty($result['remote']));
        if ($card === null) {
            return;
        }
        $card += ['n' => (string) Str::uuid(), 'at' => time()];
        foreach (VoiceBox::writeKeys(self::PREFIX, $userId, VoiceBox::ofKey($userId, $apiKeyId)) as $key) {
            Cache::put($key, $card, self::HOLD_SECONDS);
        }
    }

    /**
     * The card this screen shows, or null. n names the card, so the screen shows each card once.
     *
     * @return array<string, mixed>|null
     */
    public function forScreen(string $userId, ?Request $request): ?array
    {
        foreach (VoiceBox::readKeys(self::PREFIX, $userId, VoiceBox::ofScreen($request)) as $key) {
            $card = Cache::get($key);
            if (is_array($card)) {
                return $card + ['age' => max(0, time() - (int) ($card['at'] ?? 0))];
            }
        }

        return null;
    }
}
