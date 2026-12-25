<?php

namespace App\Services\Assistant\Modes;

use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Display\DisplayPlaces;
use App\Services\Display\TabGroups;
use App\Services\Household\Households;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0733 - the modes one person can use. A mode is data: a name, a screen layout, primed words
 * for the speech recognition, the toolkits tried first and, for dictation, the words that end it.
 *
 * Three layers, the later one wins for the same key:
 *   1. the modes that ship with the node (default_modes.json)
 *   2. the modes a household of the person made or changed
 *   3. the modes the person made or changed
 *
 * A person edits their own modes. An adult or the head of a household edits the household's modes.
 */
class ModeBook
{
    /** The most modes one owner keeps. */
    public const MAX_MODES = 24;

    /** The most primed words or phrases in one mode. */
    public const MAX_PRIMED = 60;

    /** Seconds one read of a person's modes is reused. A save clears it. */
    private const REUSE_SECONDS = 10;

    public function __construct(private readonly Households $households) {}

    /**
     * The modes that ship with the node, as stored in the data file.
     *
     * @return list<array<string, mixed>>
     */
    public static function defaults(): array
    {
        $raw = json_decode((string) file_get_contents(__DIR__.'/default_modes.json'), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $m) {
            $clean = self::clean(is_array($m) ? $m : []);
            if ($clean !== null) {
                $out[] = $clean + ['source' => 'default'];
            }
        }

        return $out;
    }

    /**
     * Every mode the person can use, in the order: shipped modes first, then added ones by name.
     *
     * @return list<array<string, mixed>>
     */
    public function forPerson(string $userId): array
    {
        return Cache::remember(self::cacheKey($userId), self::REUSE_SECONDS, function () use ($userId) {
            $byKey = [];
            foreach (self::defaults() as $m) {
                $byKey[$m['key']] = $m;
            }
            if ($this->ready()) {
                // A node with no household tables has no household modes.
                $homes = rescue(fn () => $this->households->ids($userId), [], false);
                $rows = DB::table('assistant_modes')
                    ->where(fn ($w) => $w->where(fn ($p) => $p->where('owner_kind', 'person')->where('owner_id', $userId))
                        ->when($homes !== [], fn ($q) => $q->orWhere(fn ($h) => $h->where('owner_kind', 'household')->whereIn('owner_id', $homes))))
                    ->orderByRaw("case owner_kind when 'household' then 0 else 1 end")->orderBy('name')
                    ->limit(self::MAX_MODES * (count($homes) + 1))->get();
                foreach ($rows as $r) {
                    $clean = self::clean([
                        'key' => $r->mode_key, 'name' => $r->name, 'layout' => json_decode((string) $r->layout, true),
                        'primed' => json_decode((string) $r->primed, true), 'toolkits' => json_decode((string) $r->toolkits, true),
                        'dictation' => (bool) $r->dictation, 'end_words' => json_decode((string) ($r->end_words ?? '[]'), true),
                    ]);
                    if ($clean !== null) {
                        $byKey[$clean['key']] = $clean + ['source' => (string) $r->owner_kind, 'owner_id' => (string) $r->owner_id];
                    }
                }
            }

            return array_values($byKey);
        });
    }

    /** One mode of the person by its key, or null. */
    public function find(string $userId, string $key): ?array
    {
        foreach ($this->forPerson($userId) as $m) {
            if ($m['key'] === $key) {
                return $m;
            }
        }

        return null;
    }

    /**
     * The mode a person named in speech: "network", "network ops", "the network". Matched against
     * the key and the name of each mode. Null when no mode has that name.
     */
    public function named(string $userId, string $said): ?array
    {
        $want = self::words($said);
        if ($want === '') {
            return null;
        }
        foreach ($this->forPerson($userId) as $m) {
            if ($want === self::words($m['key']) || $want === self::words($m['name'])) {
                return $m;
            }
        }
        // The names of the modes that come with the box, in the language of the person: "red" is the Network mode.
        $key = CommandWords::current()->value('mode_names', $want);
        if ($key !== null && ($found = $this->find($userId, $key)) !== null) {
            return $found;
        }
        // "network ops" names the Network mode: the first word of the name is enough when only one mode starts with it.
        $hits = array_values(array_filter($this->forPerson($userId), fn ($m) => \App\Services\Flows\Spoken\SpokenScript::starts($want, self::words($m['name'])) || \App\Services\Flows\Spoken\SpokenScript::starts(self::words($m['name']), $want)));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Saves a mode for the person or for one of their households. Returns a sentence when it cannot
     * be done, else null.
     *
     * @param  array<string, mixed>  $data  name, layout (open, tabs), primed, toolkits, dictation, end_words
     */
    public function save(string $userId, string $key, array $data, string $scope = 'person', ?string $householdId = null): ?string
    {
        if (! $this->ready()) {
            return __('Modes cannot be saved on this box yet.');
        }
        $owner = $this->owner($userId, $scope, $householdId);
        if (is_string($owner)) {
            return $owner;
        }
        $clean = self::clean(['key' => $key] + $data);
        // "idle" and "data" are addresses of the settings page itself, so a mode cannot be saved under them.
        if ($clean === null || in_array($clean['key'], ['idle', 'data'], true)) {
            return __('Give the mode a short name made of letters.');
        }
        $where = ['owner_kind' => $owner[0], 'owner_id' => $owner[1], 'mode_key' => $clean['key']];
        $exists = DB::table('assistant_modes')->where($where)->exists();
        if (! $exists && DB::table('assistant_modes')->where('owner_kind', $owner[0])->where('owner_id', $owner[1])->count() >= self::MAX_MODES) {
            return __('There are as many modes as can be kept. Remove one first.');
        }
        $row = [
            'name' => $clean['name'], 'layout' => json_encode($clean['layout']), 'primed' => json_encode($clean['primed']),
            'toolkits' => json_encode($clean['toolkits']), 'dictation' => $clean['dictation'], 'end_words' => json_encode($clean['end_words']),
            'updated_by' => $userId, 'updated_at' => now(),
        ];
        $exists ? DB::table('assistant_modes')->where($where)->update($row)
            : DB::table('assistant_modes')->insert($where + $row + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        $this->forget($userId, $owner);

        return null;
    }

    /**
     * Removes the person's or the household's version of a mode. A shipped mode then comes back as it
     * shipped. Returns a sentence when it cannot be done, else null.
     */
    public function remove(string $userId, string $key, string $scope = 'person', ?string $householdId = null): ?string
    {
        if (! $this->ready()) {
            return __('Modes cannot be changed on this box yet.');
        }
        $owner = $this->owner($userId, $scope, $householdId);
        if (is_string($owner)) {
            return $owner;
        }
        $gone = DB::table('assistant_modes')->where(['owner_kind' => $owner[0], 'owner_id' => $owner[1], 'mode_key' => $key])->delete();
        $this->forget($userId, $owner);

        return $gone > 0 ? null : __('There is no such mode to remove.');
    }

    /**
     * The households whose modes the person may edit: the ones they are an adult or the head of.
     *
     * @return list<array{id: string, name: string}>
     */
    public function editableHouseholds(string $userId): array
    {
        $out = [];
        foreach (rescue(fn () => $this->households->ids($userId), [], false) as $id) {
            if ($this->mayEditHousehold($userId, $id)) {
                $out[] = ['id' => $id, 'name' => (string) DB::table('households')->where('id', $id)->value('name')];
            }
        }

        return $out;
    }

    /**
     * Puts the layout of a mode in the display shell's own terms for one person on one display:
     * a tab group named after the mode holds its tabs, and the person's place on the display is
     * the page the mode opens. A display without those tables keeps only the mode.
     *
     * @param  array<string, mixed>  $mode
     */
    public static function applyLayout(string $userId, string $shellKey, array $mode): void
    {
        $tabs = $mode['layout']['tabs'] ?? [];
        $open = $mode['layout']['open'] ?? null;
        rescue(function () use ($userId, $shellKey, $mode, $tabs, $open) {
            $groupId = null;
            if ($tabs !== [] && Schema::hasTable('display_tab_groups')) {
                $groups = app(TabGroups::class);
                $mine = collect($groups->list($userId, $shellKey))->firstWhere('name', $mode['name']);
                if ($mine) {
                    $groups->update($userId, $shellKey, $mine['id'], null, $tabs);
                } else {
                    $groups->create($userId, $shellKey, $mode['name'], $tabs);
                }
                $groupId = collect($groups->list($userId, $shellKey))->firstWhere('name', $mode['name'])['id'] ?? null;
            }
            if (is_string($open) && $open !== '') {
                app(DisplayPlaces::class)->put($userId, $shellKey, $open, $groupId);
            }
        }, null, false);
    }

    /**
     * Keeps only lawful values. Null when the key or the name is not usable.
     *
     * @param  array<string, mixed>  $m
     * @return array<string, mixed>|null
     */
    public static function clean(array $m): ?array
    {
        $key = strtolower(trim((string) ($m['key'] ?? '')));
        if (! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $key)) {
            return null;
        }
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($m['name'] ?? ''))), 0, 60);
        if ($name === '') {
            $name = ucfirst(str_replace('_', ' ', $key));
        }
        $layout = is_array($m['layout'] ?? null) ? $m['layout'] : [];
        $open = is_string($layout['open'] ?? null) ? DisplayPlaces::cleanPath($layout['open']) : null;
        $toolkits = array_values(array_unique(array_filter(is_array($m['toolkits'] ?? null) ? $m['toolkits'] : [],
            fn ($k) => is_string($k) && array_key_exists($k, ToolCatalog::TOOLKITS))));
        $dictation = (bool) ($m['dictation'] ?? false);

        return [
            'key' => $key, 'name' => $name,
            'layout' => ['open' => $open, 'tabs' => TabGroups::cleanTabs($layout['tabs'] ?? [])],
            'primed' => self::phrases($m['primed'] ?? [], self::MAX_PRIMED),
            'toolkits' => $toolkits,
            'dictation' => $dictation,
            // A dictation mode always has a way out.
            'end_words' => $dictation ? (self::phrases($m['end_words'] ?? [], 12) ?: ['end dictation']) : [],
        ];
    }

    /**
     * The words that end a dictation in the language of the request. The words a person wrote for the mode
     * come first; the English words of the mode that comes with the box still end it, after the list.
     *
     * @param  array<string, mixed>  $mode
     * @return list<string>
     */
    public static function endWords(array $mode): array
    {
        $own = array_values((array) ($mode['end_words'] ?? []));
        $list = CommandWords::current()->said('mode_dictation_end');

        $shipped = array_merge(...array_column(self::defaults(), 'end_words'));

        return array_values(array_unique($own === [] || in_array($own[0], $shipped, true) ? [...$list, ...$own] : [...$own, ...$list]));
    }

    /** Lower case words with single spaces, for matching what was said. */
    public static function words(string $s): string
    {
        return \App\Services\Assistant\Voice\CommandWords::current()->withoutLead('the_my', \App\Services\Assistant\Voice\CommandWords::norm($s));
    }

    /** @return list<string> short distinct phrases */
    private static function phrases(mixed $list, int $max): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $p) {
            $p = is_string($p) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $p)), 0, 60) : '';
            if ($p !== '' && ! in_array(mb_strtolower($p), array_map('mb_strtolower', $out), true)) {
                $out[] = $p;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    private function mayEditHousehold(string $userId, string $householdId): bool
    {
        $member = $this->households->membership($userId, $householdId);

        return $member !== null && in_array((string) $member->role, ['head', 'adult'], true) && empty($member->is_minor);
    }

    /** @return array{0: string, 1: string}|string the owner kind and id, or the reason it is refused */
    private function owner(string $userId, string $scope, ?string $householdId): array|string
    {
        if ($scope === 'person') {
            return ['person', $userId];
        }
        if ($scope !== 'household' || $householdId === null || ! $this->mayEditHousehold($userId, $householdId)) {
            return __('Only an adult of the household changes the household modes.');
        }

        return ['household', $householdId];
    }

    /** @param  array{0: string, 1: string}  $owner */
    private function forget(string $userId, array $owner): void
    {
        Cache::forget(self::cacheKey($userId));
        if ($owner[0] === 'household') {
            // The members of the household read the household's modes. Their copies end now too.
            foreach (DB::table('household_members')->where('household_id', $owner[1])->limit(200)->pluck('user_id') as $member) {
                Cache::forget(self::cacheKey((string) $member));
            }
        }
    }

    private static function cacheKey(string $userId): string
    {
        return 'amd:book:'.$userId;
    }

    private function ready(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable('assistant_modes'), false, false);
    }
}
