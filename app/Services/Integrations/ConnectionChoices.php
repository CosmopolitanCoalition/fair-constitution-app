<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Personal\ChangeFeed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-1108. What a person answered for a connection of the list (ConnectionList): "later", with
 * the time of the reminder, or "no". "Now" is no answer: the person opens the guide, and the saved
 * connection says the rest.
 *
 * LATER makes one task of the person with remind_at (personal_tasks, external_source "connection").
 * The task carries the link of the guide. At that time the reminder sweep of the tasks raises it: a
 * notice on the screens, one spoken line in the room, and the phone (NoticeBridge::taskDue reads
 * reminder() here). The task is the reminder; a new time moves the same task.
 *
 * A connection that is made closes its answer and its task (settle()).
 */
final class ConnectionChoices
{
    public const TABLE = 'connection_choices';

    /** The words a person picks for "later". "date" is a day the person names. */
    public const WHENS = ['tonight', 'tomorrow', 'weekend', 'week', 'date'];

    /** The mark of a reminder task in personal_tasks.external_source. */
    public const SOURCE = 'connection';

    /** The minutes the sweep of the tasks still raises a reminder after its time (AppNotificationService::prepareTaskReminders). */
    private const RETRY_MINUTES = 30;

    public function __construct(private readonly ConnectionList $list) {}

    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * The answers of one person for one owner, by the id of the connection. A "later" stands until its
     * reminder has come: when the time is over (RETRY_MINUTES after it), or when the person finished or
     * removed the task, the connection is offered again.
     *
     * @return array<string, object>
     */
    public function of(string $userId, string $ownerType, string $ownerId): array
    {
        if (! self::ready()) {
            return [];
        }

        $rows = DB::table(self::TABLE)->where('user_id', $userId)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->limit(200)->get();
        $tasks = $rows->pluck('task_id')->filter()->all();
        $open = $tasks === [] ? [] : array_flip(DB::table('personal_tasks')->whereIn('id', $tasks)->where('status', 'open')->whereNull('deleted_at')->pluck('id')->all());

        return $rows->filter(fn ($r) => $r->choice !== 'later'
            || (Carbon::parse((string) $r->remind_at)->gt(now()->subMinutes(self::RETRY_MINUTES)) && ($r->task_id === null || isset($open[$r->task_id]))))
            ->keyBy('service')->all();
    }

    /**
     * The moment of a reminder in the time zone of the person. Null for a day that is over or not a day.
     *
     *   tonight   19:00 today. After 18:30 it is two hours from now.
     *   tomorrow  09:00 tomorrow
     *   weekend   10:00 on the next Saturday. On a Saturday after that hour it is Sunday.
     *   week      09:00 in seven days
     *   date      09:00 on the named day. Today it is one hour from now.
     */
    public static function whenAt(string $when, ?string $date, string $tz, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        try {
            $now = ($now ?? CarbonImmutable::now())->setTimezone($tz);
        } catch (\Throwable) {
            $now = ($now ?? CarbonImmutable::now())->setTimezone('UTC');
        }
        switch ($when) {
            case 'tonight':
                return $now->lt($now->setTime(18, 30)) ? $now->setTime(19, 0) : $now->addHours(2)->startOfMinute();
            case 'tomorrow':
                return $now->addDay()->setTime(9, 0);
            case 'weekend':
                $day = $now->isSaturday() ? $now : $now->next(CarbonImmutable::SATURDAY);
                $at = $day->setTime(10, 0);

                return $at->gt($now) ? $at : $now->addDay()->setTime(10, 0);
            case 'week':
                return $now->addDays(7)->setTime(9, 0);
            case 'date':
                if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
                    return null;
                }
                try {
                    $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $now->getTimezone());
                } catch (\Throwable) {
                    return null;
                }
                if ($day === false || $day->format('Y-m-d') !== $date || $day->lt($now->startOfDay()) || $day->gt($now->addYears(2))) {
                    return null;
                }

                return $day->isSameDay($now) ? $now->addHour()->startOfMinute() : $day->setTime(9, 0);
            default:
                return null;
        }
    }

    /**
     * The person puts a connection off. A task with the reminder is made, or the task of an earlier
     * "later" moves to the new time.
     *
     * @return array{ok: bool, message: string, remind_at?: string}
     */
    public function later(User $by, string $ownerType, string $ownerId, string $service, string $when, ?string $date = null): array
    {
        if (($refused = $this->refusal($by, $ownerType, $ownerId, $service)) !== null) {
            return ['ok' => false, 'message' => $refused];
        }
        $at = in_array($when, self::WHENS, true) ? self::whenAt($when, $date, (string) ($by->timezone ?: config('app.timezone', 'UTC'))) : null;
        if ($at === null) {
            return ['ok' => false, 'message' => __('Choose a day that is still to come.')];
        }
        $uid = (string) $by->id;
        $task = DB::transaction(function () use ($uid, $ownerType, $ownerId, $service, $when, $at) {
            $task = $this->task($uid, $ownerType, $ownerId, $service, $at);
            $this->keep($uid, $ownerType, $ownerId, $service, ['choice' => 'later', 'when_word' => $when, 'remind_at' => $at->utc(), 'task_id' => $task]);

            return $task;
        });
        if ($task !== null) {
            rescue(fn () => app(ChangeFeed::class)->record($uid, 'task', $task, 'changed'), null, false);
        }

        return ['ok' => true, 'remind_at' => $at->toIso8601String(),
            'message' => __('I will remind you to connect :name on :day.', ['name' => ConnectionList::nameOf($service), 'day' => $at->locale(app()->getLocale())->isoFormat('dddd D MMMM, HH:mm')])];
    }

    /** The person does not want a connection. It is offered no more, and a reminder of it ends. */
    public function no(User $by, string $ownerType, string $ownerId, string $service): array
    {
        if (($refused = $this->refusal($by, $ownerType, $ownerId, $service)) !== null) {
            return ['ok' => false, 'message' => $refused];
        }
        $uid = (string) $by->id;
        DB::transaction(function () use ($uid, $ownerType, $ownerId, $service) {
            $this->endTask($uid, $ownerType, $ownerId, $service, 'cancelled');
            $this->keep($uid, $ownerType, $ownerId, $service, ['choice' => 'no', 'when_word' => null, 'remind_at' => null, 'task_id' => null]);
        });

        return ['ok' => true, 'message' => __(':name is not offered any more. You find it under Settings when you change your mind.', ['name' => ConnectionList::nameOf($service)])];
    }

    /** Did the person answer for this connection? An answer whose reminder is over counts too. */
    public function answered(string $userId, string $ownerType, string $ownerId, string $service): bool
    {
        return self::ready() && DB::table(self::TABLE)->where('user_id', $userId)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('service', $service)->exists();
    }

    /** The person takes an answer back. The connection is offered again, and a reminder of it ends. */
    public function clear(User $by, string $ownerType, string $ownerId, string $service): array
    {
        if (($refused = $this->refusal($by, $ownerType, $ownerId, $service)) !== null) {
            return ['ok' => false, 'message' => $refused];
        }
        $uid = (string) $by->id;
        DB::transaction(function () use ($uid, $ownerType, $ownerId, $service) {
            $this->endTask($uid, $ownerType, $ownerId, $service, 'cancelled');
            DB::table(self::TABLE)->where('user_id', $uid)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('service', $service)->delete();
        });

        return ['ok' => true, 'message' => __(':name is offered again.', ['name' => ConnectionList::nameOf($service)])];
    }

    /**
     * The answers for connections that are made now end: the row goes and the reminder task is done.
     *
     * @param  list<string>  $connected
     */
    public function settle(string $userId, string $ownerType, string $ownerId, array $connected): void
    {
        if ($connected === [] || ! self::ready()) {
            return;
        }
        $rows = DB::table(self::TABLE)->where('user_id', $userId)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->whereIn('service', $connected)->limit(200)->get();
        foreach ($rows as $row) {
            DB::transaction(function () use ($row, $userId, $ownerType, $ownerId) {
                $this->endTask($userId, $ownerType, $ownerId, (string) $row->service, 'done');
                DB::table(self::TABLE)->where('id', $row->id)->delete();
            });
        }
    }

    // ── The reminder ─────────────────────────────────────────────────────────────────────────

    /** The mark of the reminder task of one connection of one owner (personal_tasks.external_id). */
    public static function mark(string $ownerType, string $ownerId, string $service): string
    {
        return $ownerType.':'.$ownerId.':'.$service;
    }

    /**
     * What the reminder sweep needs for a task that came due. Null: the task is no reminder of a
     * connection. "skip": the connection is made by now, so the task is done and nothing is said.
     *
     * @return array{skip: bool, open: ?string, service: string}|null
     */
    public function reminder(string $taskId): ?array
    {
        $task = Str::isUuid($taskId) && Schema::hasTable('personal_tasks')
            ? DB::table('personal_tasks')->where('id', $taskId)->where('external_source', self::SOURCE)->first(['id', 'user_id', 'external_id', 'title']) : null;
        $parts = $task === null ? [] : explode(':', (string) $task->external_id, 3);
        if (count($parts) !== 3 || ! in_array($parts[0], ConnectionList::OWNERS, true) || ConnectionList::find($parts[2]) === null) {
            return null;
        }
        [$type, $owner, $service] = $parts;
        if (in_array($service, $this->list->connected($type, $owner), true)) {
            $this->settle((string) $task->user_id, $type, $owner, [$service]);

            return ['skip' => true, 'open' => null, 'service' => $service];
        }

        return ['skip' => false, 'open' => ConnectionList::href($service, $type, $owner), 'service' => $service];
    }

    /**
     * The words of a reminder, in the language of the request: the title and the body. The notifier makes
     * them for each reader. The room says the title only, so the title names the connection.
     *
     * @return array{0: string, 1: string}
     */
    public static function words(string $service): array
    {
        return [__('Reminder: connect :name', ['name' => ConnectionList::nameOf($service)]), __('You put this off in the setup. Its guide opens from this notice.')];
    }

    /** The page a reminder task opens: the guide of its connection. Null for any other task. */
    public static function linkOfTask(string $taskId): ?string
    {
        return rescue(fn () => app(self::class)->reminder($taskId)['open'] ?? null, null, false);
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    private function refusal(User $by, string $ownerType, string $ownerId, string $service): ?string
    {
        if (! self::ready()) {
            return __('This box needs its database update first.');
        }

        return $this->list->may($by, $service, $ownerType, $ownerId) ? null : __('You cannot set up this connection for this owner.');
    }

    private function keep(string $uid, string $ownerType, string $ownerId, string $service, array $values): void
    {
        $where = ['user_id' => $uid, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'service' => $service];
        $changed = DB::table(self::TABLE)->where($where)->update($values + ['updated_at' => now()]);
        if ($changed === 0) {
            DB::table(self::TABLE)->insert($where + $values + ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The reminder task of one connection: a new task, or the earlier one opened again at the new time. */
    private function task(string $uid, string $ownerType, string $ownerId, string $service, CarbonImmutable $at): ?string
    {
        if (! Schema::hasTable('personal_tasks')) {
            return null;
        }
        $name = ConnectionList::nameOf($service);
        $values = [
            'title' => Str::limit(__('Connect :name', ['name' => $name]), 240, ''),
            'notes' => __('Open the guide: :link', ['link' => (string) ConnectionList::href($service, $ownerType, $ownerId)]),
            'status' => 'open', 'due_at' => $at->utc(), 'remind_at' => $at->utc(), 'completed_at' => null, 'deleted_at' => null, 'updated_at' => now(),
        ];
        $mark = ['user_id' => $uid, 'external_source' => self::SOURCE, 'external_id' => self::mark($ownerType, $ownerId, $service)];
        $id = DB::table('personal_tasks')->where($mark)->value('id');
        if ($id !== null) {
            DB::table('personal_tasks')->where('id', $id)->update($values);

            return (string) $id;
        }
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert($mark + $values + ['id' => $id, 'priority' => 3, 'created_at' => now()]);

        return $id;
    }

    private function endTask(string $uid, string $ownerType, string $ownerId, string $service, string $status): void
    {
        if (! Schema::hasTable('personal_tasks')) {
            return;
        }
        DB::table('personal_tasks')->where('user_id', $uid)->where('external_source', self::SOURCE)->where('external_id', self::mark($ownerType, $ownerId, $service))
            ->where('status', 'open')->update(['status' => $status, 'remind_at' => null, 'completed_at' => $status === 'done' ? now() : null, 'updated_at' => now()]);
    }
}
