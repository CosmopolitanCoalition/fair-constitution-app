<?php

namespace App\Services\Home;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0557 - the dashboards of a person: the day, the tasks, the routines and the community,
 * each worked out from the records this node keeps. Nothing is stored and nothing comes from outside.
 *
 * Every read is by the person's own id (the community part by the short list of places the person
 * lives in, through HomeNow), and every list has a limit. "Today" is the day in the person's own
 * time zone. A read that fails gives the empty value, so the page still opens and the other
 * dashboards still show. Only the signed-in person receives the answer.
 */
class Dashboards
{
    /** The dashboards, in the order the page shows them. */
    public const IDS = ['day', 'tasks', 'routines', 'community'];

    /** The most rows one dashboard lists. */
    public const ROWS = 5;

    /** The days the "this week" figures look back or ahead. */
    public const WEEK_DAYS = 7;

    public function __construct(private readonly HomeNow $home) {}

    /**
     * Every dashboard of one person. Each is `id`, `figures` (a list of key, n and the id of the page that
     * holds the records, as the page registry names it) and `rows` (the short list below the figures).
     *
     * @return list<array{id: string, figures: list<array{key: string, n: int, page: string}>, rows: list<array<string, mixed>>}>
     */
    public function all(User $user, ?CarbonImmutable $now = null): array
    {
        $uid = (string) $user->getKey();
        $zone = $this->zone((string) ($user->timezone ?? ''));
        $now = ($now ?? CarbonImmutable::now())->setTimezone($zone);

        return [
            $this->day($uid, $now),
            $this->tasks($uid, $now),
            $this->routines($uid, $now),
            $this->community($user),
        ];
    }

    /** One dashboard by id, or null for an id that is not a dashboard. */
    public function one(User $user, string $id, ?CarbonImmutable $now = null): ?array
    {
        foreach ($this->all($user, $now) as $board) {
            if ($board['id'] === $id) {
                return $board;
            }
        }

        return null;
    }

    /** The local calendar: what is on today and in the days ahead. */
    private function day(string $uid, CarbonImmutable $now): array
    {
        $dayEnd = $now->endOfDay()->utc();
        $weekEnd = $now->addDays(self::WEEK_DAYS)->endOfDay()->utc();
        $events = fn () => DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled');

        return [
            'id' => 'day',
            'figures' => [
                $this->figure('events_today', fn () => $events()->where('ends_at', '>=', $now->utc())->where('starts_at', '<=', $dayEnd)->count(), 'workspace-calendar'),
                $this->figure('events_week', fn () => $events()->where('ends_at', '>=', $now->utc())->where('starts_at', '<=', $weekEnd)->count(), 'workspace-calendar'),
                $this->figure('calendars', fn () => DB::table('personal_calendars')->where('user_id', $uid)->count(), 'workspace-calendar'),
            ],
            'rows' => $this->part(fn () => $events()->where('ends_at', '>=', $now->utc())->where('starts_at', '<=', $weekEnd)->orderBy('starts_at')->limit(self::ROWS)
                ->get(['id', 'title', 'starts_at', 'location'])
                ->map(fn ($e) => ['id' => (string) $e->id, 'title' => (string) $e->title, 'at' => self::instant($e->starts_at), 'note' => (string) ($e->location ?? '')])->all(), []),
        ];
    }

    /** The one task system: what is open, what is late, what is due today and what was finished. */
    private function tasks(string $uid, CarbonImmutable $now): array
    {
        $open = fn () => DB::table('personal_tasks')->where('user_id', $uid)->whereNull('deleted_at')->where('status', 'open');
        $dayStart = $now->startOfDay()->utc();
        $dayEnd = $now->endOfDay()->utc();

        return [
            'id' => 'tasks',
            'figures' => [
                $this->figure('tasks_open', fn () => $open()->count(), 'workspace-tasks'),
                $this->figure('tasks_late', fn () => $open()->whereNotNull('due_at')->where('due_at', '<', $dayStart)->count(), 'workspace-tasks'),
                $this->figure('tasks_today', fn () => $open()->whereNotNull('due_at')->where('due_at', '>=', $dayStart)->where('due_at', '<=', $dayEnd)->count(), 'workspace-tasks'),
                $this->figure('tasks_done_week', fn () => DB::table('personal_tasks')->where('user_id', $uid)->whereNull('deleted_at')->where('status', 'done')
                    ->where('completed_at', '>=', $now->subDays(self::WEEK_DAYS)->utc())->count(), 'workspace-tasks'),
            ],
            'rows' => $this->part(fn () => $open()->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('priority')->limit(self::ROWS)->get(['id', 'title', 'due_at'])
                ->map(fn ($t) => ['id' => (string) $t->id, 'title' => (string) $t->title, 'at' => self::instant($t->due_at),
                    'note' => $t->due_at !== null && CarbonImmutable::parse((string) $t->due_at, 'UTC')->lt($dayStart) ? 'late' : ''])->all(), []),
        ];
    }

    /** The routine catalogue: how many routines the person keeps, how they ran, and which run waits. */
    private function routines(string $uid, CarbonImmutable $now): array
    {
        $since = $now->subDays(self::WEEK_DAYS)->utc();
        $runs = fn () => DB::table('routine_runs')->where('user_id', $uid)->where('created_at', '>=', $since);

        return [
            'id' => 'routines',
            'figures' => [
                $this->figure('routines_kept', fn () => DB::table('routines')->where('user_id', $uid)->whereNull('deleted_at')->count(), 'workspace-routines'),
                $this->figure('routines_timed', fn () => DB::table('routines')->where('user_id', $uid)->whereNull('deleted_at')->where('enabled', true)
                    ->where(fn ($q) => $q->whereNotNull('run_at')->orWhereNotNull('repeat_minutes'))->count(), 'workspace-routines'),
                $this->figure('runs_week', fn () => $runs()->count(), 'workspace-routines'),
                $this->figure('runs_waiting', fn () => DB::table('routine_runs')->where('user_id', $uid)->where('status', 'waiting')->count(), 'workspace-routines'),
            ],
            'rows' => $this->part(fn () => DB::table('routine_runs as x')->join('routines as r', 'r.id', '=', 'x.routine_id')->where('x.user_id', $uid)
                ->where('x.created_at', '>=', $since)->orderByDesc('x.created_at')->limit(self::ROWS)->get(['x.id', 'r.name', 'x.via', 'x.status', 'x.created_at'])
                ->map(fn ($x) => ['id' => (string) $x->id, 'title' => (string) $x->name, 'at' => self::instant($x->created_at), 'note' => (string) $x->status, 'via' => (string) $x->via])->all(), []),
        ];
    }

    /** What the community of the person has open. Public facts only, read through the home page service. */
    private function community(User $user): array
    {
        $c = $this->part(fn () => $this->home->community($user), null);
        $items = is_array($c) ? ($c['items'] ?? []) : [];
        $count = fn (string $type) => count(array_filter($items, fn ($i) => ($i['type'] ?? '') === $type));

        return [
            'id' => 'community',
            'place' => is_array($c) && is_array($c['place'] ?? null) ? (string) $c['place']['name'] : null,
            'figures' => [
                ['key' => 'elections_open', 'n' => $count('election'), 'page' => 'home'],
                ['key' => 'petitions_open', 'n' => $count('petition'), 'page' => 'home'],
            ],
            'rows' => array_map(fn ($i) => ['id' => (string) $i['id'], 'title' => (string) ($i['title'] ?? ''), 'at' => self::instant($i['closes_at'] ?? null),
                'note' => (string) ($i['place'] ?? ''), 'type' => (string) $i['type'], 'phase' => (string) ($i['phase'] ?? ''), 'href' => (string) $i['href']], array_slice($items, 0, self::ROWS)),
        ];
    }

    /** @return array{key: string, n: int, page: string} */
    private function figure(string $key, callable $count, string $page): array
    {
        return ['key' => $key, 'n' => (int) $this->part($count, 0), 'page' => $page];
    }

    /** One read. A read that fails gives the empty value and the other reads still run. */
    private function part(callable $read, mixed $empty): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    private function zone(string $tz): string
    {
        return $tz !== '' && in_array($tz, timezone_identifiers_list(), true) ? $tz : (string) config('app.timezone', 'UTC');
    }

    /** A stored time as an ISO instant in UTC, or null. */
    private static function instant(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value, 'UTC')->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
