<?php

namespace App\Services\Workouts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane workout-model (W-0626): the exercise library.
 *
 * The library is the shared rows (no user_id, seeded from ExerciseCatalogue) and each person's own
 * entries. A person reads the shared rows and their own rows, never the own rows of another
 * person. Each person can put the address of a public video on any entry they read. The address
 * is kept for that person only (workout_exercise_links) and must start with http:// or https://.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class ExerciseLibrary
{
    public const MEASURES = ['reps', 'time'];

    /** The most own entries one person keeps, and the most rows one list read takes. */
    public const MAX_OWN = 500;

    private const LIST_LIMIT = 800;

    /** True when this node holds the workout tables. */
    public function ready(): bool
    {
        return Schema::hasTable('workout_exercises') && Schema::hasTable('workout_exercise_links');
    }

    /**
     * Writes the shared library from ExerciseCatalogue. A row that is already there by its key is
     * updated, so this can run again without making copies. Returns the number of rows written.
     */
    public function seed(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $n = 0;
        foreach (ExerciseCatalogue::all() as $row) {
            $now = now();
            $id = DB::table('workout_exercises')->where('slug', $row['slug'])->value('id');
            if ($id === null) {
                // Two first page loads can seed at the same moment. The unique key keeps one row; the other insert is skipped.
                DB::table('workout_exercises')->insertOrIgnore($row + ['id' => (string) Str::uuid(), 'user_id' => null, 'created_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('workout_exercises')->where('id', $id)->update($row + ['deleted_at' => null, 'updated_at' => $now]);
            }
            $n++;
        }

        return $n;
    }

    /** Seeds the shared library once, when it has no rows yet. One read by the key column. */
    public function ensureSeeded(): void
    {
        if ($this->ready() && ! DB::table('workout_exercises')->whereNotNull('slug')->exists()) {
            $this->seed();
        }
    }

    /**
     * The entries this person reads: the shared library and their own entries, by name, each
     * with the link the person put on it.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('workout_exercises')->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereNull('user_id')->orWhere('user_id', $userId))
            ->orderBy('name')->limit(self::LIST_LIMIT)->get();
        $links = DB::table('workout_exercise_links')->where('user_id', $userId)->limit(self::LIST_LIMIT + self::MAX_OWN)->pluck('url', 'exercise_id');

        return $rows->map(fn ($r) => $this->shape($r, $links[(string) $r->id] ?? null, $userId))->all();
    }

    /** One entry this person reads, or null. */
    public function get(string $userId, string $id): ?array
    {
        $row = $this->row($userId, $id);
        if ($row === null) {
            return null;
        }
        $url = DB::table('workout_exercise_links')->where('user_id', $userId)->where('exercise_id', $id)->value('url');

        return $this->shape($row, $url !== null ? (string) $url : null, $userId);
    }

    /** The row of an entry this person reads: a shared row or their own. */
    public function row(string $userId, string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table('workout_exercises')->where('id', $id)->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereNull('user_id')->orWhere('user_id', $userId))->first();
    }

    /**
     * The entry this person reads with this name, ignoring case: their own first, then the shared
     * library, whose names a person may give in their own language. Null when no entry has the name.
     */
    public function findByName(string $userId, string $name): ?object
    {
        if (! $this->ready() || trim($name) === '') {
            return null;
        }
        $lower = mb_strtolower(trim($name));
        $library = mb_strtolower(trim(ExerciseCatalogue::stored($name)));
        foreach ([[fn ($q) => $q->where('user_id', $userId), $lower], [fn ($q) => $q->whereNull('user_id'), $library]] as [$scope, $wanted]) {
            $row = DB::table('workout_exercises')->whereNull('deleted_at')->where($scope)
                ->whereRaw('LOWER(name) = ?', [$wanted])->first();
            if ($row !== null) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Adds a person's own entry, or changes one they own when $id is given. Returns the id, or a
     * plain sentence that says why not.
     *
     * @param  array{name?: mixed, muscles?: mixed, equipment?: mixed, measure?: mixed, description?: mixed}  $data
     * @return array{id: ?string, error: ?string}
     */
    public function save(string $userId, array $data, ?string $id = null): array
    {
        if (! $this->ready()) {
            return ['id' => null, 'error' => __('Workouts are not set up on this box yet.')];
        }
        $clean = self::clean($data);
        if ($clean['name'] === '') {
            return ['id' => null, 'error' => __('Give the exercise a name.')];
        }
        $now = now();
        if ($id !== null) {
            $own = DB::table('workout_exercises')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->exists();
            if (! $own) {
                return ['id' => null, 'error' => __('You can change only the exercises you added.')];
            }
            DB::table('workout_exercises')->where('id', $id)->update($clean + ['updated_at' => $now]);

            return ['id' => $id, 'error' => null];
        }
        if (DB::table('workout_exercises')->where('user_id', $userId)->whereNull('deleted_at')->count() >= self::MAX_OWN) {
            return ['id' => null, 'error' => __('You have the most exercises one person can keep. Remove one first.')];
        }
        $id = (string) Str::uuid();
        DB::table('workout_exercises')->insert($clean + ['id' => $id, 'user_id' => $userId, 'slug' => null, 'created_at' => $now, 'updated_at' => $now]);

        return ['id' => $id, 'error' => null];
    }

    /** Removes an entry the person added. Programs and sessions keep the name. */
    public function delete(string $userId, string $id): ?string
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return __('That exercise was not found.');
        }
        $n = DB::table('workout_exercises')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            return __('You can remove only the exercises you added.');
        }
        DB::table('workout_exercise_links')->where('user_id', $userId)->where('exercise_id', $id)->delete();

        return null;
    }

    /**
     * Puts the address of a public video on an entry, for this person only. An empty address
     * removes the link.
     */
    public function setLink(string $userId, string $id, ?string $url): ?string
    {
        if ($this->row($userId, $id) === null) {
            return __('That exercise was not found.');
        }
        $url = trim((string) $url);
        if ($url === '') {
            DB::table('workout_exercise_links')->where('user_id', $userId)->where('exercise_id', $id)->delete();

            return null;
        }
        if (! self::validLink($url)) {
            return __('Use a web address that starts with http:// or https://.');
        }
        $now = now();
        $found = DB::table('workout_exercise_links')->where('user_id', $userId)->where('exercise_id', $id)->value('id');
        if ($found === null) {
            DB::table('workout_exercise_links')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'exercise_id' => $id, 'url' => $url, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            DB::table('workout_exercise_links')->where('id', $found)->update(['url' => $url, 'updated_at' => $now]);
        }

        return null;
    }

    /** True when the address is a web address that starts with http:// or https:// and has a host. */
    public static function validLink(string $url): bool
    {
        if (strlen($url) > 500 || preg_match('/\s/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && (string) ($parts['host'] ?? '') !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * The fields of an entry, cut to their lengths. The measure is "reps" unless it is "time".
     *
     * @return array{name: string, muscles: string, equipment: string, measure: string, description: string}
     */
    public static function clean(array $data): array
    {
        $text = fn ($v, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '') ?? ''), 0, $max);

        return [
            'name' => $text($data['name'] ?? '', 120),
            'muscles' => $text($data['muscles'] ?? '', 200),
            'equipment' => $text($data['equipment'] ?? '', 120),
            'measure' => in_array($data['measure'] ?? null, self::MEASURES, true) ? (string) $data['measure'] : 'reps',
            'description' => $text($data['description'] ?? '', 600),
        ];
    }

    private function shape(object $r, ?string $url, string $userId): array
    {
        // The shared library reads in the language of the person. The muscles and the equipment are lower-case
        // words, so they go through __() itself: Words::of() takes a single lower-case word for a code.
        $say = fn (?string $text) => $r->user_id !== null || (string) $text === '' ? (string) $text : (string) __($text);

        return [
            'id' => (string) $r->id,
            'name' => $say($r->name),
            'muscles' => $say($r->muscles),
            'equipment' => $say($r->equipment),
            'measure' => (string) $r->measure,
            'description' => $say($r->description),
            'own' => $r->user_id !== null && (string) $r->user_id === $userId,
            'link' => $url,
        ];
    }
}
