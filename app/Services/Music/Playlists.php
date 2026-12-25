<?php

namespace App\Services\Music;

use App\Services\Sharing\Audience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0621 - playlists. A playlist belongs to one person. The owner may share it with one household
 * they are a full member of. The members of that household then read it and play it. Only the
 * owner changes it. Sight gives no right to change.
 *
 * A reader sees only the tracks of a playlist that they may hear themselves. A track of a third
 * person who did not share their music with the reader is left out of the reader's view.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class Playlists
{
    private const TABLE = 'music_playlists';

    private const ITEMS = 'music_playlist_items';

    /** The most playlists one person keeps, and the most tracks one playlist holds. */
    public const MAX_LISTS = 200;

    public const MAX_TRACKS = 1000;

    public const NAME_MAX = 80;

    public function __construct(private readonly Audience $audience, private readonly MusicLibrary $library) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable(self::ITEMS);
    }

    /**
     * The playlists this person may read: their own, and those shared with a household they belong to.
     *
     * @return list<array{id: string, name: string, mine: bool, household_id: ?string, count: int}>
     */
    public function visible(string $viewerId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $households = $this->audience->households($viewerId);
        $rows = DB::table(self::TABLE)->where(fn ($w) => $w->where('user_id', $viewerId)
            ->when($households !== [], fn ($q) => $q->orWhereIn('household_id', $households)))
            ->orderBy('name')->limit(self::MAX_LISTS * 2)->get();
        $rows = $rows->filter(fn ($r) => $this->mayRead($viewerId, $r))->values();
        $counts = $rows->isEmpty() ? collect() : DB::table(self::ITEMS)->whereIn('playlist_id', $rows->pluck('id')->all())
            ->groupBy('playlist_id')->selectRaw('playlist_id, count(*) as n')->pluck('n', 'playlist_id');

        return $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'mine' => (string) $r->user_id === $viewerId,
            'household_id' => $r->household_id !== null ? (string) $r->household_id : null, 'count' => (int) ($counts[$r->id] ?? 0)])->all();
    }

    /**
     * One playlist with the tracks this person may hear, or null when they may not read it.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $viewerId, string $id): ?array
    {
        $row = $this->row($id);
        if ($row === null || ! $this->mayRead($viewerId, $row)) {
            return null;
        }
        $items = DB::table(self::ITEMS)->where('playlist_id', $row->id)->orderBy('position')->limit(self::MAX_TRACKS)->get(['id', 'track_id']);
        $tracks = collect($this->library->audible($viewerId, $items->pluck('track_id')->map(fn ($v) => (string) $v)->all()))->keyBy('id');
        $list = [];
        foreach ($items as $item) {
            $track = $tracks[(string) $item->track_id] ?? null;
            if ($track !== null) {
                $list[] = ['item_id' => (string) $item->id] + $this->library->present($viewerId, [$track])[0];
            }
        }

        return ['id' => (string) $row->id, 'name' => (string) $row->name, 'mine' => (string) $row->user_id === $viewerId,
            'household_id' => $row->household_id !== null ? (string) $row->household_id : null, 'tracks' => $list];
    }

    /** @return list<string> the ids of the tracks of a playlist this person may hear, in order */
    public function trackIds(string $viewerId, string $id): array
    {
        $list = $this->get($viewerId, $id);

        return $list === null ? [] : array_column($list['tracks'], 'id');
    }

    /**
     * The playlist a spoken name means, among those this person may read. An equal name wins over
     * a name that only holds the words.
     *
     * @return array{id: string, name: string}|null
     */
    public function find(string $viewerId, string $spoken): ?array
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $name = $lex->withoutLead('the_my', mb_strtolower(trim($spoken)));
        $want = implode(' ', MusicLibrary::words($lex->withoutLead('music_playlist_words', $name)));
        if ($want === '') {
            return null;
        }
        $best = null;
        foreach ($this->visible($viewerId) as $list) {
            $have = implode(' ', MusicLibrary::words($list['name']));
            // Whole words only: "in" is not the playlist "Dinner".
            $score = $have === $want ? 2 : (\App\Services\Flows\Spoken\SpokenScript::holds($have, $want) ? 1 : 0);
            if ($score > 0 && ($best === null || $score > $best[0])) {
                $best = [$score, ['id' => $list['id'], 'name' => $list['name']]];
            }
        }

        return $best[1] ?? null;
    }

    /** @return array{id: string, name: string}|string the new playlist, or a sentence */
    public function create(string $userId, string $name): array|string
    {
        if (! $this->ready()) {
            return __('Playlists are not set up on this box yet.');
        }
        $name = $this->name($name);
        if ($name === '') {
            return __('Give the playlist a name.');
        }
        if (DB::table(self::TABLE)->where('user_id', $userId)->count() >= self::MAX_LISTS) {
            return __('You have the most playlists one person can keep. Delete one first.');
        }
        if (DB::table(self::TABLE)->where('user_id', $userId)->where('name', $name)->exists()) {
            return __('You already have a playlist with that name.');
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['id' => $id, 'user_id' => $userId, 'name' => $name, 'household_id' => null, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'name' => $name];
    }

    /** The owner renames a playlist. */
    public function rename(string $userId, string $id, string $name): ?string
    {
        $row = $this->own($userId, $id);
        if ($row === null) {
            return __('That playlist was not found.');
        }
        $name = $this->name($name);
        if ($name === '') {
            return __('Give the playlist a name.');
        }
        if (DB::table(self::TABLE)->where('user_id', $userId)->where('name', $name)->where('id', '!=', $id)->exists()) {
            return __('You already have a playlist with that name.');
        }
        DB::table(self::TABLE)->where('id', $id)->update(['name' => $name, 'updated_at' => now()]);

        return null;
    }

    /** The owner shares a playlist with one household they are a full member of, or with nobody (null). */
    public function share(string $userId, string $id, ?string $householdId): ?string
    {
        $row = $this->own($userId, $id);
        if ($row === null) {
            return __('That playlist was not found.');
        }
        if ($householdId !== null && ! in_array($householdId, $this->audience->households($userId, true), true)) {
            return __('Choose a household you belong to. A guest of a household does not share with it.');
        }
        DB::table(self::TABLE)->where('id', $id)->update(['household_id' => $householdId, 'updated_at' => now()]);

        return null;
    }

    public function delete(string $userId, string $id): ?string
    {
        if ($this->own($userId, $id) === null) {
            return __('That playlist was not found.');
        }
        DB::transaction(function () use ($id) {
            DB::table(self::ITEMS)->where('playlist_id', $id)->delete();
            DB::table(self::TABLE)->where('id', $id)->delete();
        });

        return null;
    }

    /**
     * The owner adds tracks at the end of a playlist. Only tracks the owner may hear are added.
     *
     * @param  list<string>  $trackIds
     */
    public function add(string $userId, string $id, array $trackIds): ?string
    {
        if ($this->own($userId, $id) === null) {
            return __('That playlist was not found.');
        }
        $tracks = $this->library->audible($userId, $trackIds);
        if ($tracks === []) {
            return __('Those tracks were not found.');
        }
        $have = DB::table(self::ITEMS)->where('playlist_id', $id)->count();
        if ($have + count($tracks) > self::MAX_TRACKS) {
            return trans_choice('{1} A playlist holds at most :max_tracks track.|[2,*] A playlist holds at most :max_tracks tracks.', self::MAX_TRACKS, ['max_tracks' => self::MAX_TRACKS]);
        }
        $next = (int) DB::table(self::ITEMS)->where('playlist_id', $id)->max('position') + 1;
        $rows = [];
        foreach ($tracks as $i => $track) {
            $rows[] = ['id' => (string) Str::uuid(), 'playlist_id' => $id, 'track_id' => (string) $track->id, 'position' => $next + $i, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table(self::ITEMS)->insert($rows);
        DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);

        return null;
    }

    /** The owner takes one item off a playlist. */
    public function remove(string $userId, string $id, string $itemId): ?string
    {
        if ($this->own($userId, $id) === null) {
            return __('That playlist was not found.');
        }
        $gone = DB::table(self::ITEMS)->where('playlist_id', $id)->where('id', $itemId)->delete();

        return $gone > 0 ? null : __('That track is not on the playlist.');
    }

    /**
     * A reader may read a playlist when it is theirs, or when it is shared with a household that
     * both the reader and the owner belong to now. The owner must still be a full member.
     */
    private function mayRead(string $viewerId, object $row): bool
    {
        if ((string) $row->user_id === $viewerId) {
            return true;
        }
        $household = $row->household_id !== null ? (string) $row->household_id : null;

        return $household !== null
            && in_array($household, $this->audience->households($viewerId), true)
            && in_array($household, $this->audience->households((string) $row->user_id, true), true);
    }

    private function row(string $id): ?object
    {
        return $this->ready() && Str::isUuid($id) ? DB::table(self::TABLE)->where('id', $id)->first() : null;
    }

    private function own(string $userId, string $id): ?object
    {
        $row = $this->row($id);

        return $row !== null && (string) $row->user_id === $userId ? $row : null;
    }

    private function name(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($name))), 0, self::NAME_MAX);
    }
}
