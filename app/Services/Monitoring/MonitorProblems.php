<?php

namespace App\Services\Monitoring;

use App\Services\Notifier\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane monitoring (W-0724): one Zabbix problem becomes one signal and one task, once.
 *
 * The problem row is written with insertOrIgnore on (source, problem id). Only the call that wrote
 * the row raises the signal and opens the task, so a repeat poll, or a push and a poll of the same
 * problem, never make a second task. The host is the correlation key of the signal, so the
 * notifier folds a flood of problems from one machine into one summary.
 *
 * When the problem ends, the task is closed (or noted when someone closed it already) and a
 * priority 3 signal says it is fixed.
 */
class MonitorProblems
{
    public function __construct(private readonly Notifier $notifier, private readonly MonitorTasks $tasks) {}

    /**
     * Records one open problem. Returns true when it was new.
     *
     * "since" is the time Zabbix opened the problem. A push does not carry it: then the time the node heard
     * of the problem stands until the next poll, which corrects it.
     *
     * @param  array{id: string, host: string, name: string, severity: int, since?: ?int}  $p
     */
    public function seen(object $source, array $p, string $heardBy = 'poll'): bool
    {
        $priority = MonitorSources::priorities($source)[(string) $p['severity']] ?? 2;
        $host = $p['host'] !== '' ? $p['host'] : __('Unknown machine');
        $name = $p['name'] !== '' ? $p['name'] : __('A problem');
        $id = (string) Str::uuid();
        $since = ($p['since'] ?? null) !== null && $p['since'] < now()->getTimestamp() ? Carbon::createFromTimestamp((int) $p['since'], 'UTC') : null;
        $wrote = DB::table('monitor_problems')->insertOrIgnore([
            'id' => $id, 'source_id' => $source->id, 'external_id' => mb_substr($p['id'], 0, 64), 'host' => mb_substr($host, 0, 160),
            'name' => mb_substr($name, 0, 240), 'severity' => $p['severity'], 'priority' => $priority, 'status' => 'open',
            'heard_by' => $heardBy, 'opened_at' => $since ?? now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($wrote !== 1) {
            if ($since !== null) {
                DB::table('monitor_problems')->where('source_id', $source->id)->where('external_id', mb_substr($p['id'], 0, 64))
                    ->where('opened_at', '>', $since)->update(['opened_at' => $since, 'updated_at' => now()]);
            }

            return false;
        }
        if ($priority === 0) {
            // The owner ignores this level: the problem is listed on the page, with no signal and no task.
            return true;
        }
        $title = mb_substr($host.': '.$name, 0, 160);
        $signal = self::raise($this->notifier, $source, $priority, $title, fn () => __('Zabbix reports a problem on :host.', ['host' => $host]), 'host:'.mb_substr($host, 0, 100));
        // The task stays on the list of the person who made the connection, so it is in the language of that person.
        $task = \App\Support\ReaderLanguage::as((string) $source->user_id, fn () => $this->tasks->open($source, __('Fix: :problem on :host', ['problem' => $name, 'host' => $host]), __('Zabbix reported this problem. The task closes when Zabbix says it is resolved.'), $priority));
        DB::table('monitor_problems')->where('id', $id)->update(['task_id' => $task, 'signal_id' => $signal, 'updated_at' => now()]);

        return true;
    }

    /**
     * Zabbix says an open problem is acknowledged: by a person in Zabbix itself, or by an
     * acknowledgement of this box whose answer came too late. The problem is marked on the node
     * and its task gets a line. Returns true when the mark is new.
     */
    public function acknowledgedThere(object $source, string $externalId): bool
    {
        if (! self::ackColumns()) {
            return false;
        }
        $row = DB::table('monitor_problems')->where('source_id', $source->id)->where('external_id', $externalId)->where('status', 'open')
            ->whereNull('acknowledged_at')->first(['id', 'task_id']);
        if (! $row || DB::table('monitor_problems')->where('id', $row->id)->whereNull('acknowledged_at')->update(['acknowledged_at' => now(), 'updated_at' => now()]) !== 1) {
            return false;
        }
        if ($row->task_id) {
            $this->tasks->note((string) $row->task_id, __('Zabbix says this problem was acknowledged. Seen at :to_iso8601_string.', ['to_iso8601_string' => now()->toIso8601String()]));
        }

        return true;
    }

    /** Are the acknowledgement columns there? Only a yes is kept; a no is read again. */
    private static function ackColumns(): bool
    {
        static $there = false;

        return $there ?: ($there = Schema::hasColumn('monitor_problems', 'acknowledged_at'));
    }

    /** Marks one problem as ended. Returns true when it was open. */
    public function ended(object $source, string $externalId): bool
    {
        $row = DB::table('monitor_problems')->where('source_id', $source->id)->where('external_id', $externalId)->where('status', 'open')->first();
        if (! $row) {
            return false;
        }
        $changed = DB::table('monitor_problems')->where('id', $row->id)->where('status', 'open')
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
        if ($changed !== 1) {
            return false;
        }
        if ($row->task_id) {
            $this->tasks->close((string) $row->task_id, __('Zabbix says this problem was resolved at :to_iso8601_string.', ['to_iso8601_string' => now()->toIso8601String()]));
        }
        if ((int) $row->priority > 0) {
            self::raise($this->notifier, $source, 3, fn () => mb_substr(__('Fixed: :host: :problem', ['host' => $row->host, 'problem' => $row->name]), 0, 160), '', 'host:'.mb_substr((string) $row->host, 0, 100));
        }

        return true;
    }

    /**
     * Raises one signal to the owner of a source. Lane notifier-join: a household's signal reaches its
     * adults, and an organization's signal reaches its officers, through the notifier's audience rules.
     * When that body has nobody to reach, the signal goes to the person who made the connection.
     * A person's source signals that person. Lane reader-language: a title or body given as a function
     * is made in the language of each person who gets the signal.
     */
    public static function raise(Notifier $notifier, object $source, int $priority, string|\Closure $title, string|\Closure $body, string $key): ?string
    {
        if ($priority < 1 || $priority > 3) {
            return null;
        }
        $type = (string) $source->owner_type;
        if (in_array($type, ['household', 'organization'], true) && Str::isUuid((string) $source->owner_id)
            && app(\App\Services\Notifier\AudienceMembers::class)->of($type, (string) $source->owner_id, 'officers') !== []) {
            return $notifier->signal('monitoring', $type, (string) $source->owner_id, $priority, $title, $body, $key, ['members' => 'officers']);
        }

        return $notifier->signal('monitoring', 'person', (string) $source->user_id, $priority, $title, $body, $key);
    }
}
