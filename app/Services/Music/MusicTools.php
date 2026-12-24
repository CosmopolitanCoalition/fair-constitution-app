<?php

namespace App\Services\Music;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * W-0621 - the assistant's music tools and the spoken music commands.
 *
 *   mus_find     find tracks in the music the person may hear
 *   mus_play     play a playlist, found tracks, or "it" (the list the person last had open) in a room
 *   mus_control  play, pause, next, previous and volume in a room
 *
 * run() is called by AssistantTools after the permission check gave a permit. phrase() takes
 * spoken words and asks the same permission check before it runs a tool. Spoken words that name
 * no room, no playlist and no known track are left for the other sound commands (SoundTools).
 */
class MusicTools
{
    public const TOOLS = ['mus_find', 'mus_play', 'mus_control'];

    /** Words that mean the list the person had open last. */
    private const IT_WORDS = ['', 'it', 'that', 'this', 'music', 'the music', 'some music', 'the queue', 'my queue', 'the playlist', 'my playlist', 'this playlist', 'that playlist'];

    /** The most tracks one "play" takes from a search. */
    private const FROM_SEARCH = 25;

    /** Hours the last open list is kept for "play it". */
    private const LAST_HOURS = 24;

    public function __construct(
        private readonly MusicLibrary $library,
        private readonly Playlists $playlists,
        private readonly MusicRooms $rooms,
    ) {}

    /**
     * Keeps the list the person has open now, so "play it in the kitchen" knows what "it" is.
     * It is kept for this person only, for a short time, and holds track ids only.
     *
     * @param  list<string>  $trackIds
     */
    public function remember(string $userId, array $trackIds): void
    {
        $ids = array_values(array_filter(array_map('strval', $trackIds), fn ($id) => Str::isUuid($id)));
        Cache::put('mus:last:'.$userId, array_slice($ids, 0, 500), now()->addHours(self::LAST_HOURS));
    }

    /** @return list<string> */
    private function last(string $userId): array
    {
        $ids = Cache::get('mus:last:'.$userId);

        return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
    }

    /**
     * Runs one music tool for a person. The caller holds a permit for it.
     *
     * @param  array<string, mixed>  $args  query, what, playlist, where, action, level
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args = []): array
    {
        if (! $this->library->ready()) {
            return ['text' => __('The music library is not set up on this box yet.'), 'data' => []];
        }

        return match ($toolId) {
            'mus_find' => $this->find($userId, trim((string) ($args['query'] ?? $args['what'] ?? ''))),
            'mus_play' => $this->play($userId, $args),
            'mus_control' => $this->rooms->control($userId, trim((string) ($args['where'] ?? '')), (string) ($args['action'] ?? ''),
                is_numeric($args['level'] ?? null) ? (int) $args['level'] : null),
            default => ['text' => __('That tool is not built yet.'), 'data' => []],
        };
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function find(string $userId, string $query): array
    {
        if ($query === '') {
            return ['text' => __('Say what to look for: a title, an artist or an album.'), 'data' => []];
        }
        $found = $this->library->search($userId, $query);
        if ($found === []) {
            return ['text' => __('I found no music for ":query".', ['query' => $query]), 'data' => ['tracks' => []]];
        }
        $this->remember($userId, array_column($found, 'id'));
        $names = array_map(fn ($t) => $t['title'].($t['artist'] ? ' by '.$t['artist'] : ''), array_slice($found, 0, 5));

        return ['text' => count($found) === 1 ? __('I found :count track: :names.', ['count' => count($found), 'names' => implode('; ', $names)]) : __('I found :count tracks: :names.', ['count' => count($found), 'names' => implode('; ', $names)]), 'data' => ['tracks' => $found]];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function play(string $userId, array $args): array
    {
        $what = strtolower(trim((string) ($args['playlist'] ?? $args['what'] ?? '')));
        $where = trim((string) ($args['where'] ?? ''));
        $ids = $this->resolve($userId, $what);
        if ($ids === null) {
            return ['text' => in_array($what, self::IT_WORDS, true) ? __('Tell me what to play: a playlist, a title or an artist.') : __('I found no music for ":what".', ['what' => $what]), 'data' => []];
        }
        $this->remember($userId, $ids);

        return $this->rooms->play($userId, $ids, $where);
    }

    /**
     * The tracks words mean: the last open list, a playlist, or the tracks a search finds.
     * Null when the words mean nothing the person may hear.
     *
     * @return list<string>|null
     */
    private function resolve(string $userId, string $what): ?array
    {
        if (in_array($what, self::IT_WORDS, true)) {
            $ids = $this->last($userId);

            return $ids === [] ? null : $ids;
        }
        $list = $this->playlists->find($userId, $what);
        if ($list !== null) {
            $ids = $this->playlists->trackIds($userId, $list['id']);

            return $ids === [] ? null : $ids;
        }
        $found = $this->library->search($userId, $what, self::FROM_SEARCH);

        return $found === [] ? null : array_column($found, 'id');
    }

    /**
     * Spoken words that mean a music tool, run after the permission check. Null when the words are
     * not such a command, so another command can take them. $t is lower case with no marks.
     */
    public function phrase(string $userId, string $t): ?string
    {
        if (! $this->library->ready() || ! $this->rooms->ready()) {
            return null;
        }
        $call = $this->parse($userId, $t);
        if ($call === null) {
            return null;
        }
        [$toolId, $args] = $call;
        // The one permission check decides, and it records a refusal.
        $d = app(AssistantAccess::class)->call($userId, $toolId, 'voice');
        if (! $d['allowed']) {
            return (string) $d['text'];
        }
        $r = app(AssistantTools::class)->run($d['permit'], $args);

        // A pause, a skip or a volume that worked needs no answer. A play is named.
        return $toolId === 'mus_control' && isset($r['data']['action']) ? '' : (string) $r['text'];
    }

    /**
     * The tool and its arguments for spoken words, or null.
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public function parse(string $userId, string $t): ?array
    {
        if (preg_match('/^play (?:my |the )?playlist (.+?)(?: (?:in|on) (?:the |my )?(.+))?$/', $t, $m)
            && $this->playlists->find($userId, $m[1]) !== null && (($m[2] ?? '') === '' || $this->rooms->place($userId, $m[2]) !== null)) {
            return ['mus_play', ['playlist' => $m[1], 'where' => $m[2] ?? '']];
        }
        if (preg_match('/^play (.+) (?:in|on) (?:the |my )?(.+)$/', $t, $m) && $this->rooms->place($userId, $m[2]) !== null) {
            $what = $m[1];
            if ($this->rooms->isRoom($userId, $m[2]) || $this->knows($userId, $what)) {
                return ['mus_play', ['what' => $what, 'where' => $m[2]]];
            }

            return null;
        }
        if (preg_match('/^find (?:the |my )?(?:song|songs|track|tracks|music|album|artist) (.+)$/', $t, $m)) {
            return ['mus_find', ['query' => $m[1]]];
        }
        if (preg_match('/^(pause|stop|resume|play) (?:the )?(?:music )?(?:in|on) (?:the |my )?(.+)$/', $t, $m) && $this->rooms->isRoom($userId, $m[2])) {
            return ['mus_control', ['where' => $m[2], 'action' => $m[1] === 'resume' ? 'play' : $m[1]]];
        }
        if (preg_match('/^(pause|stop|resume) (?:the |my )?(.+)$/', $t, $m) && $this->rooms->isRoom($userId, $m[2])) {
            return ['mus_control', ['where' => $m[2], 'action' => $m[1] === 'resume' ? 'play' : $m[1]]];
        }
        if (preg_match('/^(next|skip|previous)(?: song| track)? (?:in|on) (?:the |my )?(.+)$/', $t, $m) && $this->rooms->isRoom($userId, $m[2])) {
            return ['mus_control', ['where' => $m[2], 'action' => $m[1] === 'previous' ? 'previous' : 'next']];
        }
        if (preg_match('/^(?:set )?(?:the |my )?(.+?) volume (?:to )?(\d{1,3})(?: percent)?$/', $t, $m) && $this->rooms->isRoom($userId, $m[1])) {
            return ['mus_control', ['where' => $m[1], 'action' => 'volume', 'level' => (int) $m[2]]];
        }
        if ((preg_match('/^(?:the |my )?(.+?) volume (up|down)$/', $t, $m) || preg_match('/^turn (?:the |my )?(.+?) (up|down)$/', $t, $m)) && $this->rooms->isRoom($userId, $m[1])) {
            return ['mus_control', ['where' => $m[1], 'action' => 'volume_'.$m[2]]];
        }

        return null;
    }

    /**
     * The arguments of one music tool, read from the words a person typed to the assistant.
     * Words that parse() knows give its answer. Other words give the place and the title as they
     * were said, so the tool can answer that it does not know the room or the music.
     *
     * @return array<string, mixed>
     */
    public function words(string $userId, string $toolId, string $t, string $rest = ''): array
    {
        $call = rescue(fn () => $this->library->ready() && $this->rooms->ready() ? $this->parse($userId, $t) : null, null, false);
        if (is_array($call) && $call[0] === $toolId) {
            return $call[1];
        }
        if ($toolId === 'mus_find') {
            return ['query' => $rest];
        }
        if ($toolId === 'mus_play') {
            if (preg_match('/\bplay (?:my |the )?playlist (.+?)(?: (?:in|on) (?:the |my )?(.+))?$/', $t, $m)) {
                return ['playlist' => $m[1], 'where' => $m[2] ?? ''];
            }

            return preg_match('/\bplay (.+) (?:in|on) (?:the |my )?(.+)$/', $t, $m) ? ['what' => $m[1], 'where' => $m[2]] : [];
        }
        if (preg_match('/\b(pause|stop|resume|play|next|skip|previous)\b.*? (?:in|on) (?:the |my )?(.+)$/', $t, $m)) {
            return ['where' => $m[2], 'action' => ['resume' => 'play', 'skip' => 'next'][$m[1]] ?? $m[1]];
        }

        return [];
    }

    /** True when the words mean the last open list, a playlist, or tracks in the music the person may hear. */
    private function knows(string $userId, string $what): bool
    {
        return in_array($what, self::IT_WORDS, true)
            ? $this->last($userId) !== []
            : $this->playlists->find($userId, $what) !== null || $this->library->search($userId, $what, 1) !== [];
    }
}
