<?php

namespace App\Services\Display;

use App\Services\Household\Households;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0555 - the one class other code calls to put an alert on a display.
 *
 * An alert has a level (info, warning, urgent), a way to show it (a banner, or the whole screen)
 * and an audience:
 *
 *   person     one person, on every display they are signed in to
 *   household  the active members of one household
 *   guests     the same household, and also its shared display while a guest uses it or it is locked
 *   node       every signed-in person on this node
 *
 * A person reads the alerts that reach them, most urgent first. A dismissal takes an alert out of
 * that person's queue only. The history keeps it. A guest display dismisses nothing on the node:
 * guest mode saves nothing.
 *
 * Examples for callers:
 *   app(DisplayAlerts::class)->toPerson($userId, 'The backup finished');
 *   app(DisplayAlerts::class)->toHousehold($householdId, 'Dinner is ready', guests: true);
 *   app(DisplayAlerts::class)->toNode('The node restarts in ten minutes', level: 'warning');
 */
class DisplayAlerts
{
    public const LEVELS = ['info', 'warning', 'urgent'];

    public const PRESENTATIONS = ['banner', 'full'];

    public const AUDIENCES = ['person', 'household', 'guests', 'node'];

    /** The most alerts one read of the queue returns. */
    private const QUEUE = 20;

    /** Whether the alert table exists. A "yes" is remembered. */
    private ?bool $ready = null;

    /** Lane notifier-join: whether the alert table has its sound column. */
    private ?bool $sound = null;

    public function __construct(private readonly Households $households) {}

    /**
     * Raises one alert. An urgent alert takes the whole screen unless the caller says banner.
     * $minutes is how long it stays in the queue. With none it stays until it is dismissed.
     * Returns the id of the alert.
     */
    public function raise(string $audienceKind, ?string $audienceId, string $title, string $body = '', string $level = 'info', ?string $presentation = null, string $source = 'system', ?string $byUserId = null, ?int $minutes = null): string
    {
        if (! in_array($audienceKind, self::AUDIENCES, true) || ! in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException(__('Unknown alert audience or level.'));
        }
        if ($audienceKind !== 'node' && ($audienceId === null || $audienceId === '')) {
            throw new InvalidArgumentException(__('This alert needs a person or a household.'));
        }
        $title = mb_substr(trim($title), 0, 120);
        if ($title === '') {
            throw new InvalidArgumentException(__('An alert needs a title.'));
        }
        $id = (string) Str::uuid();
        $presentation = in_array($presentation, self::PRESENTATIONS, true) ? $presentation : ($level === 'urgent' ? 'full' : 'banner');
        // Lane assistant-modes (W-0733): taking the whole screen unasked is for a top-priority alert only. Any other alert is a banner.
        if ($presentation === 'full' && ! ScreenGuard::mayTakeScreen($level)) {
            $presentation = 'banner';
        }
        DB::table('display_alerts')->insert([
            'id' => $id, 'level' => $level,
            'presentation' => $presentation,
            'title' => $title, 'body' => trim($body) === '' ? null : mb_substr(trim($body), 0, 2000),
            'audience_kind' => $audienceKind, 'audience_id' => $audienceKind === 'node' ? null : $audienceId,
            'source' => mb_substr(trim($source) !== '' ? trim($source) : 'system', 0, 40), 'created_by' => $byUserId,
            'expires_at' => $minutes !== null && $minutes > 0 ? now()->addMinutes($minutes) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function toPerson(string $userId, string $title, string $body = '', string $level = 'info', ?string $presentation = null, string $source = 'system', ?int $minutes = null): string
    {
        return $this->raise('person', $userId, $title, $body, $level, $presentation, $source, null, $minutes);
    }

    /** With $guests true the alert also shows on the household's display while a guest uses it. */
    public function toHousehold(string $householdId, string $title, string $body = '', string $level = 'info', bool $guests = false, ?string $presentation = null, string $source = 'system', ?int $minutes = null): string
    {
        return $this->raise($guests ? 'guests' : 'household', $householdId, $title, $body, $level, $presentation, $source, null, $minutes);
    }

    public function toNode(string $title, string $body = '', string $level = 'info', ?string $presentation = null, string $source = 'system', ?int $minutes = null): string
    {
        return $this->raise('node', null, $title, $body, $level, $presentation, $source, null, $minutes);
    }

    /**
     * The alerts waiting for one person: they reach the person, they have not ended, and the
     * person has not dismissed them. Most urgent first, then newest.
     *
     * @return list<array<string, mixed>>
     */
    public function queueFor(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = $this->reaching($userId)->where(fn ($w) => $w->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()))
            ->whereNotExists(fn ($q) => $q->from('display_alert_dismissals as d')->whereColumn('d.alert_id', 'a.id')->where('d.user_id', $userId))
            ->orderByRaw("case a.level when 'urgent' then 0 when 'warning' then 1 else 2 end")->orderByDesc('a.created_at')
            ->limit(self::QUEUE)->get($this->queueColumns());

        return $rows->map(fn ($r) => self::shape($r))->all();
    }

    /**
     * The alerts a display of this household shows while a guest uses it or it is locked: only the
     * alerts raised for the household with guests included.
     *
     * @return list<array<string, mixed>>
     */
    public function queueForGuest(string $householdId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('display_alerts as a')->where('a.audience_kind', 'guests')->where('a.audience_id', $householdId)
            ->where(fn ($w) => $w->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()))
            ->orderByRaw("case a.level when 'urgent' then 0 when 'warning' then 1 else 2 end")->orderByDesc('a.created_at')
            ->limit(self::QUEUE)->get($this->queueColumns());

        return $rows->map(fn ($r) => self::shape($r))->all();
    }

    /**
     * The latest alerts that reached one person, with the time the person dismissed each one.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $userId, int $limit = 50): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = $this->reaching($userId)
            ->leftJoin('display_alert_dismissals as d', fn ($j) => $j->on('d.alert_id', '=', 'a.id')->where('d.user_id', '=', $userId))
            ->orderByDesc('a.created_at')->limit(max(1, min(100, $limit)))
            ->get(['a.id', 'a.level', 'a.presentation', 'a.title', 'a.body', 'a.audience_kind', 'a.source', 'a.created_at', 'a.expires_at', 'd.dismissed_at']);

        return $rows->map(fn ($r) => self::shape($r) + [
            'dismissed_at' => $r->dismissed_at === null ? null : self::instant($r->dismissed_at),
            'ended' => $r->expires_at !== null && now()->greaterThanOrEqualTo(\Illuminate\Support\Carbon::parse((string) $r->expires_at)),
        ])->all();
    }

    /** The person dismisses one alert. Returns false when the alert does not reach the person. */
    public function dismiss(string $userId, string $alertId): bool
    {
        if (! $this->ready() || ! $this->reaching($userId)->where('a.id', $alertId)->exists()) {
            return false;
        }
        // Two touches on the same button send two requests. The second one finds the row and adds nothing.
        DB::table('display_alert_dismissals')->insertOrIgnore(['alert_id' => $alertId, 'user_id' => $userId, 'dismissed_at' => now()]);

        return true;
    }

    /** The alerts that reach one person: their own, their households' and the node's. */
    private function reaching(string $userId): Builder
    {
        $homes = $this->households->ids($userId);

        return DB::table('display_alerts as a')->where(function ($w) use ($userId, $homes) {
            $w->where(fn ($p) => $p->where('a.audience_kind', 'person')->where('a.audience_id', $userId))
                ->orWhere('a.audience_kind', 'node');
            if ($homes !== []) {
                $w->orWhere(fn ($h) => $h->whereIn('a.audience_kind', ['household', 'guests'])->whereIn('a.audience_id', $homes));
            }
        });
    }

    /** A box that has not migrated yet has no alert table. It shows no alerts. */
    private function ready(): bool
    {
        if ($this->ready !== true) {
            $this->ready = (bool) rescue(fn () => Schema::hasTable('display_alerts'), false, false);
        }

        return $this->ready;
    }

    /** @return array<string, mixed> */
    private static function shape(object $r): array
    {
        return [
            'id' => (string) $r->id, 'level' => (string) $r->level, 'presentation' => (string) $r->presentation,
            'title' => (string) $r->title, 'body' => (string) ($r->body ?? ''),
            'audience' => (string) $r->audience_kind, 'source' => (string) $r->source, 'at' => self::instant($r->created_at),
            // Lane notifier-join: the sound the display plays once when the alert arrives, or null.
            'sound' => isset($r->sound) && is_string($r->sound) && $r->sound !== '' ? $r->sound : null,
        ];
    }

    /** Lane notifier-join: the columns of a queue read. The sound column is read when the box has it. */
    private function queueColumns(): array
    {
        $columns = ['a.id', 'a.level', 'a.presentation', 'a.title', 'a.body', 'a.audience_kind', 'a.source', 'a.created_at'];
        $this->sound ??= (bool) rescue(fn () => Schema::hasColumn('display_alerts', 'sound'), false, false);

        return $this->sound ? [...$columns, 'a.sound'] : $columns;
    }

    /** A stored time as one instant with its zone, so every browser reads it the same way. */
    private static function instant(mixed $stored): string
    {
        return \Illuminate\Support\Carbon::parse((string) $stored)->toIso8601String();
    }
}
