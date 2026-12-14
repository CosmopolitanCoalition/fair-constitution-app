<?php

namespace App\Services\Notifier;

use App\Services\Display\DisplayAlerts;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifier\Rules\FloodRule;
use App\Services\Notifier\Rules\LiveActivityRule;
use App\Services\Notifier\Rules\PresenceRule;
use App\Services\Notifier\Rules\QuietHoursRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Lane notifier (W-0736) - the one entry point for a signal to people.
 *
 * Other code raises a signal with one call:
 *
 *   app(Notifier::class)->signal('backup', 'person', $userId, 2, 'The backup finished', 'All files are saved.', 'backup:nightly');
 *   app(Notifier::class)->toPerson($userId, 'watch', 1, 'The front door is open');
 *
 * A signal has a source, an audience (person, household, guests or node, as DisplayAlerts uses
 * them), a priority, a correlation key, a title and a body as plain text.
 *
 *   P1  interrupts. It may take the whole screen (ScreenTake::mayTakeScreen) and goes at once.
 *   P2  is announced once: a banner, one spoken line for the room loop, and the phone when set.
 *   P3  waits for the next digest at the times the person set.
 *
 * Four rules change each signal for each person, always in this order (RULES): quiet hours,
 * presence, dictation or a live call, and flood collapse. Every decision is recorded in
 * notifier_deliveries: what, to whom, by which channel, when, held or sent, and why. The person
 * reads that record on the Notifier page of Settings. The release pass (notifier:release, once a
 * minute) sends what was held, the flood summaries and the digests.
 */
class Notifier
{
    public const PRIORITIES = [1, 2, 3];

    /** The rules, in the fixed order they apply. */
    public const RULES = [QuietHoursRule::class, PresenceRule::class, LiveActivityRule::class, FloodRule::class];

    /** @var array<string, bool> */
    private static array $ready = [];

    public function __construct(
        private readonly AudienceMembers $members,
        private readonly NotifierSettings $settings,
        private readonly NotifierPresence $presence,
        private readonly NotifierBusy $busy,
        private readonly ScreenTake $screen,
    ) {}

    /** True when the notifier tables exist. Read once for each process and connection. */
    public static function ready(): bool
    {
        return self::$ready[DB::getDefaultConnection()] ??= Schema::hasTable('notifier_signals') && Schema::hasTable('notifier_deliveries');
    }

    /** Forgets what was read about the tables. Tests that build the tables call this. */
    public static function reset(): void
    {
        self::$ready = [];
        NotifierSettings::reset();
    }

    /**
     * Raises one signal. Returns the signal id, or null on a box that has no notifier tables yet.
     * $options: room_id (the room the signal is about, for the room's quiet hours), by (the person who raised it).
     */
    public function signal(string $source, string $audienceKind, ?string $audienceId, int $priority, string $title, string $body = '', ?string $key = null, array $options = []): ?string
    {
        if (! in_array($audienceKind, AudienceMembers::KINDS, true) || ! in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Unknown signal audience or priority.');
        }
        if ($audienceKind !== 'node' && ! Str::isUuid((string) $audienceId)) {
            throw new InvalidArgumentException('This signal needs a person or a household.');
        }
        $title = mb_substr(trim($title), 0, 160);
        if ($title === '') {
            throw new InvalidArgumentException('A signal needs a title.');
        }
        if (! self::ready()) {
            return null;
        }
        $key = $key !== null && trim($key) !== '' ? mb_substr(trim($key), 0, 120) : null;
        $roomId = isset($options['room_id']) && Str::isUuid((string) $options['room_id']) ? (string) $options['room_id'] : null;
        $signal = $this->store([
            'kind' => 'signal', 'source' => mb_substr(trim($source) !== '' ? trim($source) : 'system', 0, 40),
            'audience_kind' => $audienceKind, 'audience_id' => $audienceKind === 'node' ? null : $audienceId,
            'priority' => $priority, 'correlation_key' => $key, 'title' => $title,
            'body' => trim($body) === '' ? null : mb_substr(trim($body), 0, 2000), 'room_id' => $roomId,
            'created_by' => isset($options['by']) && Str::isUuid((string) $options['by']) ? (string) $options['by'] : null,
        ]);
        $people = $this->members->of($audienceKind, $audienceKind === 'node' ? null : $audienceId);
        if ($people === []) {
            return $signal->id;
        }
        $states = array_values($this->presence->states($people));
        $home = in_array('home', $states, true) ? 'home' : (count(array_unique($states)) === 1 && $states[0] === 'away' ? 'away' : 'unknown');
        foreach ($people as $userId) {
            $case = new NotifierCase($signal->id, $userId, $priority, $title, $key, $roomId, $this->settings->channels($userId, $priority), $home);
            foreach (self::RULES as $rule) {
                app($rule)->apply($case);
            }
            $this->decide($signal, $case);
        }

        return $signal->id;
    }

    /** A signal to one person. */
    public function toPerson(string $userId, string $source, int $priority, string $title, string $body = '', ?string $key = null, array $options = []): ?string
    {
        return $this->signal($source, 'person', $userId, $priority, $title, $body, $key, $options);
    }

    /** What happens to one signal for one person after the rules. */
    private function decide(object $signal, NotifierCase $c): void
    {
        $base = ['signal_id' => $signal->id, 'user_id' => $c->userId, 'priority' => $c->priority, 'correlation_key' => $c->key];
        if ($c->collapsed) {
            $this->write($base + ['channel' => 'none', 'decision' => 'collapsed', 'reason' => 'flood', 'steps' => $c->steps]);
            $this->openSummary($signal, $c);

            return;
        }
        if ($c->priority === 3) {
            $this->write($base + ['channel' => 'digest', 'decision' => 'held', 'reason' => 'waits_for_digest', 'steps' => $c->steps,
                'release_at' => $this->settings->nextDigest($c->userId)]);

            return;
        }
        if ($c->channels === []) {
            $this->write($base + ['channel' => 'none', 'decision' => 'dropped', 'reason' => 'no_channel', 'steps' => $c->steps]);

            return;
        }
        foreach ($c->channels as $channel) {
            if ($c->holdUntil !== null) {
                $this->write($base + ['channel' => $channel, 'decision' => 'held', 'reason' => $c->holdReason, 'steps' => $c->steps, 'release_at' => $c->holdUntil]);
            } else {
                $this->send($signal, $c->userId, $channel, $c->steps, 'sent', $c->key);
            }
        }
    }

    /**
     * Sends one signal to one person by one channel and records it. Only a plain P1 signal may
     * take the whole screen. A summary or a digest shows as a banner.
     */
    private function send(object $signal, string $userId, string $channel, array $steps, string $reason, ?string $key): void
    {
        $base = ['signal_id' => $signal->id, 'user_id' => $userId, 'priority' => (int) $signal->priority, 'correlation_key' => $key, 'channel' => $channel];
        if ($channel === 'screen') {
            if (! Schema::hasTable('display_alerts')) {
                $this->write($base + ['decision' => 'dropped', 'reason' => 'no_screen', 'steps' => $steps]);

                return;
            }
            $take = (int) $signal->priority === 1 && $signal->kind === 'signal' && $this->screen->mayTakeScreen($userId, 1);
            $steps[] = ['rule' => 'screen', 'outcome' => $take ? 'takes_screen' : 'banner'];
            $level = (int) $signal->priority === 1 ? 'urgent' : ((int) $signal->priority === 2 && $signal->kind === 'signal' ? 'warning' : 'info');
            $alert = app(DisplayAlerts::class)->toPerson($userId, (string) $signal->title, (string) ($signal->body ?? ''), $level, $take ? 'full' : 'banner', 'notifier');
            $this->write($base + ['decision' => 'sent', 'reason' => $take ? 'takes_screen' : $reason, 'steps' => $steps, 'ref' => $alert]);

            return;
        }
        if ($channel === 'speech') {
            // The room loop takes it once through unspoken().
            $this->write($base + ['decision' => 'sent', 'reason' => $reason, 'steps' => $steps]);

            return;
        }
        if ($channel === 'push') {
            if (! Schema::hasTable('web_push_subscriptions')) {
                $this->write($base + ['decision' => 'dropped', 'reason' => 'no_phone', 'steps' => $steps]);

                return;
            }
            $id = $this->write($base + ['decision' => 'sent', 'reason' => $reason, 'steps' => $steps]);
            $phones = app(AppNotificationService::class)->toPerson($userId, 'notifier', 'ntf:'.$id, ['delivery_id' => $id],
                (int) $signal->priority === 1 ? now()->addHour() : now()->addDay());
            DB::table('notifier_deliveries')->where('id', $id)->update($phones > 0
                ? ['ref' => (string) $phones, 'updated_at' => now()] : ['decision' => 'dropped', 'reason' => 'no_phone', 'ref' => '0', 'updated_at' => now()]);

            return;
        }
        $this->write($base + ['decision' => 'dropped', 'reason' => 'no_channel', 'steps' => $steps]);
    }

    /** One open summary row for one person and one key. It is sent when the flood window ends. */
    private function openSummary(object $signal, NotifierCase $c): void
    {
        $open = DB::table('notifier_deliveries')->where('user_id', $c->userId)->where('correlation_key', $c->key)->where('channel', 'summary')
            ->where('decision', 'held')->whereNull('closed_at')->exists();
        if ($open) {
            return;
        }
        $window = $this->settings->of($c->userId)['flood_window_minutes'];
        $this->write(['signal_id' => $signal->id, 'user_id' => $c->userId, 'priority' => $c->priority, 'correlation_key' => $c->key,
            'channel' => 'summary', 'decision' => 'held', 'reason' => 'flood_summary', 'steps' => $c->steps, 'release_at' => now()->addMinutes($window)]);
    }

    /**
     * The release pass: held signals whose time came, flood summaries whose window ended, and the
     * digests that are due. Bounded by the release_batch setting. Returns the number of rows it handled.
     */
    public function releaseDue(): int
    {
        if (! self::ready()) {
            return 0;
        }
        $rows = DB::table('notifier_deliveries')->where('decision', 'held')->whereNull('closed_at')->where('release_at', '<=', now())
            ->orderBy('release_at')->orderBy('id')->limit(max(1, (int) config('notifier.release_batch', 200)))->get();
        $digests = [];
        $done = 0;
        foreach ($rows as $row) {
            if ($row->channel === 'digest') {
                $digests[(string) $row->user_id][] = (string) $row->id;

                continue;
            }
            $done += $row->channel === 'summary' ? $this->releaseSummary($row) : $this->releaseHeld($row);
        }
        foreach ($digests as $userId => $ids) {
            $done += $this->releaseDigest($userId, $ids);
        }
        $this->prune();

        return $done;
    }

    /** A P2 held for quiet hours, dictation or a call. While the person is still busy it waits again. */
    private function releaseHeld(object $row): int
    {
        $steps = self::stepsOf($row);
        $kind = $this->busy->busy((string) $row->user_id);
        if ($kind !== null) {
            $steps[] = ['rule' => 'release', 'outcome' => 'still_'.$kind];
            DB::table('notifier_deliveries')->where('id', $row->id)->whereNull('closed_at')->update([
                'release_at' => now()->addSeconds(max(5, (int) config('notifier.busy_recheck_seconds', 30))), 'reason' => $kind,
                'steps' => json_encode($steps), 'updated_at' => now(),
            ]);

            return 0;
        }
        if (! $this->claim([(string) $row->id])) {
            return 0;
        }
        $signal = DB::table('notifier_signals')->where('id', $row->signal_id)->first();
        if (! $signal) {
            return 0;
        }
        $steps[] = ['rule' => 'release', 'outcome' => 'after_'.$row->reason];
        $this->send($signal, (string) $row->user_id, (string) $row->channel, $steps, 'released', $row->correlation_key);

        return 1;
    }

    /** The flood window of one person and one key ended: one summary with the count. */
    private function releaseSummary(object $row): int
    {
        if (! $this->claim([(string) $row->id])) {
            return 0;
        }
        $userId = (string) $row->user_id;
        $window = $this->settings->of($userId)['flood_window_minutes'];
        $count = DB::table('notifier_deliveries')->where('user_id', $userId)->where('correlation_key', $row->correlation_key)
            ->where('channel', '!=', 'summary')->where('created_at', '>=', Carbon::parse((string) $row->created_at)->subMinutes($window))
            ->distinct()->count('signal_id');
        DB::table('notifier_deliveries')->where('user_id', $userId)->where('correlation_key', $row->correlation_key)
            ->where('decision', 'collapsed')->whereNull('closed_at')->update(['closed_at' => now(), 'updated_at' => now()]);
        $first = DB::table('notifier_signals')->where('id', $row->signal_id)->first();
        $summary = $this->store([
            'kind' => 'summary', 'source' => $first ? (string) $first->source : 'notifier', 'audience_kind' => 'person', 'audience_id' => $userId,
            'priority' => (int) $row->priority, 'correlation_key' => null, 'title' => $first ? (string) $first->title : __('Many alerts'),
            'body' => __('This happened :count times in :minutes minutes.', ['count' => $count, 'minutes' => $window]),
            'room_id' => null, 'count' => $count, 'created_by' => null,
        ]);
        DB::table('notifier_deliveries')->where('id', $row->id)->update(['ref' => $summary->id, 'updated_at' => now()]);
        $steps = [['rule' => 'flood', 'outcome' => 'summary of '.$count]];
        if ((int) $row->priority === 3) {
            $this->write(['signal_id' => $summary->id, 'user_id' => $userId, 'priority' => 3, 'correlation_key' => null, 'channel' => 'digest',
                'decision' => 'held', 'reason' => 'waits_for_digest', 'steps' => $steps, 'release_at' => $this->settings->nextDigest($userId)]);

            return 1;
        }
        foreach ($this->settings->channels($userId, (int) $row->priority) as $channel) {
            $this->send($summary, $userId, $channel, $steps, 'summary', null);
        }

        return 1;
    }

    /** The P3 signals of one person that wait for this digest become one digest. */
    private function releaseDigest(string $userId, array $ids): int
    {
        $signalIds = DB::table('notifier_deliveries')->whereIn('id', $ids)->pluck('signal_id')->all();
        if (! $this->claim($ids)) {
            return 0;
        }
        $titles = DB::table('notifier_signals')->whereIn('id', $signalIds)->orderBy('created_at')->limit(10)->pluck('title')->all();
        $count = count($ids);
        $body = implode("\n", array_map(fn ($t) => '- '.$t, $titles)).($count > count($titles) ? "\n".__('And :count more.', ['count' => $count - count($titles)]) : '');
        $digest = $this->store([
            'kind' => 'digest', 'source' => 'notifier', 'audience_kind' => 'person', 'audience_id' => $userId, 'priority' => 3,
            'correlation_key' => null, 'title' => trans_choice('{1} Your digest: one item|[2,*] Your digest: :count items', $count, ['count' => $count]),
            'body' => $body, 'room_id' => null, 'count' => $count, 'created_by' => null,
        ]);
        DB::table('notifier_deliveries')->whereIn('id', $ids)->update(['ref' => $digest->id, 'updated_at' => now()]);
        foreach ($this->settings->channels($userId, 3) as $channel) {
            $this->send($digest, $userId, $channel, [['rule' => 'digest', 'outcome' => 'items '.$count]], 'digest', null);
        }

        return $count;
    }

    /** Closes the held rows. Only one release pass wins each row. */
    private function claim(array $ids): bool
    {
        return DB::table('notifier_deliveries')->whereIn('id', $ids)->whereNull('closed_at')->update(['closed_at' => now(), 'updated_at' => now()]) > 0;
    }

    /**
     * The spoken signals of the person that no room loop took yet. Each is handed out once. A
     * line older than the speech_late_minutes setting is never spoken.
     *
     * @return list<array{said: string, priority: int}>
     */
    public function unspoken(string $userId): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('notifier_deliveries as d')->join('notifier_signals as s', 's.id', '=', 'd.signal_id')
            ->where('d.user_id', $userId)->where('d.channel', 'speech')->where('d.decision', 'sent')->whereNull('d.spoken_at')
            ->where('d.created_at', '>=', now()->subMinutes(max(1, (int) config('notifier.speech_late_minutes', 10))))
            ->orderBy('d.priority')->orderBy('d.created_at')->limit(5)->get(['d.id', 'd.priority', 's.title', 's.body', 's.kind']);
        $out = [];
        foreach ($rows as $row) {
            // The mark is set only where it is still empty, so two rooms never say the same line.
            if (DB::table('notifier_deliveries')->where('id', $row->id)->whereNull('spoken_at')->update(['spoken_at' => now(), 'updated_at' => now()]) === 1) {
                $said = (string) $row->title;
                if ($row->kind === 'summary' && $row->body) {
                    $said .= '. '.$row->body;
                }
                $out[] = ['said' => $said, 'priority' => (int) $row->priority];
            }
        }

        return $out;
    }

    /**
     * The record the person reads: each decision about a signal to them, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function record(string $userId, int $limit = 100): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('notifier_deliveries as d')->join('notifier_signals as s', 's.id', '=', 'd.signal_id')->where('d.user_id', $userId)
            ->orderByDesc('d.created_at')->orderByDesc('d.id')->limit(max(1, min(200, $limit)))
            ->get(['d.id', 'd.channel', 'd.decision', 'd.reason', 'd.steps', 'd.priority', 'd.release_at', 'd.closed_at', 'd.spoken_at', 'd.created_at',
                's.title', 's.source', 's.kind', 's.count']);

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id, 'title' => (string) $r->title, 'source' => (string) $r->source, 'kind' => (string) $r->kind,
            'count' => (int) $r->count, 'priority' => (int) $r->priority, 'channel' => (string) $r->channel, 'decision' => (string) $r->decision,
            'reason' => $r->reason !== null ? (string) $r->reason : null, 'steps' => self::stepsOf($r),
            'at' => self::instant($r->created_at), 'release_at' => self::instant($r->release_at),
            'closed_at' => self::instant($r->closed_at), 'spoken_at' => self::instant($r->spoken_at),
        ])->all();
    }

    /** Writes one row of the record. Returns its id. */
    private function write(array $row): string
    {
        $id = (string) Str::uuid();
        $steps = $row['steps'] ?? [];
        DB::table('notifier_deliveries')->insert([
            'id' => $id, 'signal_id' => $row['signal_id'], 'user_id' => $row['user_id'], 'priority' => (int) $row['priority'],
            'channel' => $row['channel'], 'decision' => $row['decision'], 'reason' => $row['reason'] ?? null,
            'steps' => json_encode(array_values($steps)), 'correlation_key' => $row['correlation_key'] ?? null,
            'release_at' => $row['release_at'] ?? null, 'ref' => $row['ref'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Stores one signal row and returns it. */
    private function store(array $fields): object
    {
        $row = ['id' => (string) Str::uuid()] + $fields + ['count' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('notifier_signals')->insert($row);

        return (object) $row;
    }

    /** Old rows of the record go after the record_days setting, a bounded batch each pass. */
    private function prune(): void
    {
        $before = now()->subDays(max(1, (int) config('notifier.record_days', 30)));
        $ids = DB::table('notifier_deliveries')->where('created_at', '<', $before)->orderBy('created_at')->limit(500)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('notifier_deliveries')->whereIn('id', $ids)->delete();
        }
        $signals = DB::table('notifier_signals')->where('created_at', '<', $before)->orderBy('created_at')->limit(500)->pluck('id');
        if ($signals->isNotEmpty()) {
            DB::table('notifier_signals')->whereIn('id', $signals)->delete();
        }
    }

    /** @return list<array{rule: string, outcome: string}> */
    private static function stepsOf(object $row): array
    {
        $steps = json_decode((string) ($row->steps ?? '[]'), true);

        return is_array($steps) ? array_values($steps) : [];
    }

    private static function instant(mixed $stored): ?string
    {
        return $stored === null ? null : Carbon::parse((string) $stored)->toIso8601String();
    }
}
