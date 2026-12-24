<?php

namespace App\Services\Music;

use App\Services\Assistant\Voice\CommandWords;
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
    private const IT_WORDS = 'music_it';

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
        $names = array_map(fn ($t) => $t['artist'] ? __(':title by :artist', ['title' => $t['title'], 'artist' => $t['artist']]) : $t['title'], array_slice($found, 0, 5));

        return ['text' => trans_choice('{1} I found :count track: :names.|[2,*] I found :count tracks: :names.', count($found), ['count' => count($found), 'names' => implode('; ', $names)]), 'data' => ['tracks' => $found]];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function play(string $userId, array $args): array
    {
        $what = mb_strtolower(trim((string) ($args['playlist'] ?? $args['what'] ?? '')));
        $where = trim((string) ($args['where'] ?? ''));
        $ids = $this->resolve($userId, $what);
        if ($ids === null) {
            return ['text' => self::isIt($what) ? __('Tell me what to play: a playlist, a title or an artist.') : __('I found no music for ":what".', ['what' => $what]), 'data' => []];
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
        if (self::isIt($what)) {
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
        $lex = CommandWords::current();
        if (($m = $lex->match('music_playlist', $t)) !== null
            && $this->playlists->find($userId, $m['name']) !== null && (($m['place'] ?? '') === '' || $this->rooms->place($userId, $m['place']) !== null)) {
            return ['mus_play', ['playlist' => $m['name'], 'where' => $m['place'] ?? '']];
        }
        if (($m = $lex->match('media_play_in', $t, greedy: true)) !== null && $this->rooms->place($userId, $m['place']) !== null) {
            $what = $m['name'];
            if ($this->rooms->isRoom($userId, $m['place']) || $this->knows($userId, $what)) {
                return ['mus_play', ['what' => $what, 'where' => $m['place']]];
            }

            return null;
        }
        if (($name = $lex->name('music_find', $t)) !== null) {
            return ['mus_find', ['query' => $name]];
        }
        if (($m = $lex->match('music_act_in', $t, ['act' => 'media_acts'])) !== null && $this->rooms->isRoom($userId, $m['place'])) {
            return ['mus_control', ['where' => $m['place'], 'action' => (string) $lex->value('media_acts', $m['act'])]];
        }
        if (($m = $lex->match('media_act', $t, ['act' => 'music_hold_acts'])) !== null && $this->rooms->isRoom($userId, $m['place'])) {
            return ['mus_control', ['where' => $m['place'], 'action' => (string) $lex->value('music_hold_acts', $m['act'])]];
        }
        if (($m = $lex->match('media_skip_in', $t, ['act' => 'media_steps'])) !== null && $this->rooms->isRoom($userId, $m['place'])) {
            return ['mus_control', ['where' => $m['place'], 'action' => (string) $lex->value('media_steps', $m['act'])]];
        }
        if (($m = $lex->match('media_volume_set', $t, ['level' => [null, '\d{1,3}']])) !== null && $this->rooms->isRoom($userId, $m['place'])) {
            return ['mus_control', ['where' => $m['place'], 'action' => 'volume', 'level' => (int) $m['level']]];
        }
        if (($m = $lex->match('media_volume_step', $t, ['way' => 'media_ways'])) !== null && $this->rooms->isRoom($userId, $m['place'])) {
            return ['mus_control', ['where' => $m['place'], 'action' => 'volume_'.$lex->value('media_ways', $m['way'])]];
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
        $lex = CommandWords::current();
        if ($toolId === 'mus_play') {
            if (($m = $lex->match('music_playlist', $t, anywhere: true)) !== null) {
                return ['playlist' => $m['name'], 'where' => $m['place'] ?? ''];
            }
            $m = $lex->match('media_play_in', $t, greedy: true, anywhere: true);

            return $m !== null ? ['what' => $m['name'], 'where' => $m['place']] : [];
        }
        if (($m = $lex->match('music_act_said', $t, ['act' => 'music_all_acts'], anywhere: true)) !== null) {
            return ['where' => $m['place'], 'action' => (string) $lex->value('music_all_acts', $m['act'])];
        }

        return [];
    }

    /** True for no words, and for words that mean the list the person had open last. */
    private static function isIt(string $what): bool
    {
        return $what === '' || CommandWords::current()->isEither(self::IT_WORDS, $what);
    }

    /** True when the words mean the last open list, a playlist, or tracks in the music the person may hear. */
    private function knows(string $userId, string $what): bool
    {
        return self::isIt($what)
            ? $this->last($userId) !== []
            : $this->playlists->find($userId, $what) !== null || $this->library->search($userId, $what, 1) !== [];
    }
}
